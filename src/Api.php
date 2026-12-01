<?php
declare(strict_types=1);

namespace StartMe;

/**
 * API JSON interne : index.php?action=... (ou api.php?action=...)
 * Lecture en GET, écriture en POST (JSON, ou multipart pour les fichiers et sendBeacon).
 */
final class Api
{
    /** Actions accessibles en GET (lecture seule). */
    private const READ = ['state', 'rss', 'export', 'favicons_domains'];

    private Repository $repo;
    private array $in = [];

    public function __construct()
    {
        $this->repo = new Repository(App::store());
    }

    public function handle(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        try {
            $action = (string) ($_GET['action'] ?? '');
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $handler = 'do' . str_replace('_', '', ucwords($action, '_'));
            if ($action === '' || !preg_match('/^[a-z_]+$/', $action) || !method_exists($this, $handler)) {
                throw new ApiException('Action inconnue', 404);
            }

            if (in_array($action, self::READ, true)) {
                $this->in = $_GET;
            } else {
                if ($method !== 'POST') {
                    throw new ApiException('Méthode non autorisée', 405);
                }
                $this->in = $this->readBody();
                Csrf::check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($this->in['_csrf'] ?? null));
            }

            $result = $this->$handler();
            if ($result !== null) {
                echo json_encode(['ok' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } catch (ApiException $e) {
            http_response_code($e->status());
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[startme] ' . $e);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Erreur interne du serveur'], JSON_UNESCAPED_UNICODE);
        }
    }

    private function readBody(): array
    {
        $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        if (str_starts_with($type, 'application/json')) {
            $raw = file_get_contents('php://input');
            $data = json_decode((string) $raw, true);
            if (!is_array($data)) {
                throw new ApiException('Corps JSON invalide');
            }
            return $data;
        }
        // multipart/form-data (fichiers, navigator.sendBeacon) ou x-www-form-urlencoded
        return $_POST;
    }

    private function id(string $key = 'id'): int
    {
        $v = $this->in[$key] ?? null;
        if (!is_numeric($v) || (int) $v < 1) {
            throw new ApiException("Paramètre « $key » manquant");
        }
        return (int) $v;
    }

    private function ids(string $key = 'ids'): array
    {
        $v = $this->in[$key] ?? null;
        if (!is_array($v)) {
            throw new ApiException("Paramètre « $key » manquant");
        }
        return array_map('intval', array_values($v));
    }

    /* ------------------------------------------------------------------ */
    /* État et réglages                                                    */
    /* ------------------------------------------------------------------ */

    private function doState(): array
    {
        return ['state' => $this->repo->state()];
    }

    private function doSettingsUpdate(): array
    {
        foreach (['links_new_tab', 'search_new_tab'] as $k) {
            if (array_key_exists($k, $this->in)) {
                $this->repo->setSetting($k, filter_var($this->in[$k], FILTER_VALIDATE_BOOL));
            }
        }
        return ['settings' => $this->repo->settings()];
    }

    /** Mémorise la dernière page consultée (envoyé par sendBeacon). */
    private function doPageVisit(): array
    {
        $id = $this->id();
        $this->repo->page($id);
        $this->repo->setSetting('last_page', $id);
        return [];
    }

    /* ------------------------------------------------------------------ */
    /* Pages                                                               */
    /* ------------------------------------------------------------------ */

    private function doPageCreate(): array
    {
        $page = $this->repo->createPage((string) ($this->in['title'] ?? ''));
        // Une page neuve contient un widget Favoris vide, comme sur start.me
        $widget = $this->repo->createWidget($page['id'], 'bookmarks');
        return ['page' => $page, 'widgets' => [$widget]];
    }

    private function doPageUpdate(): array
    {
        $data = $this->in;
        unset($data['id'], $data['_csrf']);
        return $this->repo->updatePage($this->id(), $data);
    }

    private function doPageDelete(): array
    {
        $this->repo->deletePage($this->id());
        return [];
    }

    private function doPageReorder(): array
    {
        $this->repo->reorderPages($this->ids());
        return [];
    }

    private function doPageBgUpload(): array
    {
        $id = $this->id();
        $this->repo->page($id);
        $file = Backgrounds::fromUpload($_FILES['file'] ?? []);
        return $this->repo->setPageImage($id, $file);
    }

    private function doPageBgUrl(): array
    {
        $id = $this->id();
        $this->repo->page($id);
        $file = Backgrounds::fromUrl((string) ($this->in['url'] ?? ''));
        return $this->repo->setPageImage($id, $file);
    }

    /* ------------------------------------------------------------------ */
    /* Widgets                                                             */
    /* ------------------------------------------------------------------ */

    private function doWidgetCreate(): array
    {
        $widget = $this->repo->createWidget(
            $this->id('page_id'),
            (string) ($this->in['type'] ?? ''),
            isset($this->in['title']) ? (string) $this->in['title'] : null,
            isset($this->in['col']) ? (int) $this->in['col'] : 0,
            is_array($this->in['settings'] ?? null) ? $this->in['settings'] : [],
            isset($this->in['color']) ? (string) $this->in['color'] : null
        );
        return ['widget' => $widget];
    }

    private function doWidgetUpdate(): array
    {
        $data = array_intersect_key($this->in, array_flip(['title', 'color', 'collapsed', 'settings']));
        return ['widget' => $this->repo->updateWidget($this->id(), $data)];
    }

    private function doWidgetDelete(): array
    {
        $this->repo->deleteWidget($this->id());
        return [];
    }

    private function doWidgetLayout(): array
    {
        $columns = $this->in['columns'] ?? null;
        if (!is_array($columns)) {
            throw new ApiException('Paramètre « columns » manquant');
        }
        $this->repo->saveLayout($this->id('page_id'), $columns);
        return [];
    }

    /* ------------------------------------------------------------------ */
    /* Liens                                                               */
    /* ------------------------------------------------------------------ */

    private function doLinkCreate(): array
    {
        $title = Util::str($this->in['title'] ?? '', 200);
        $link = $this->repo->createLink($this->id('widget_id'), $title, (string) ($this->in['url'] ?? ''));
        return $this->withFavicon($link, $title === '');
    }

    private function doLinkUpdate(): array
    {
        $data = array_intersect_key($this->in, array_flip(['title', 'url']));
        $link = $this->repo->updateLink($this->id(), $data);
        return $this->withFavicon($link, array_key_exists('title', $data) && Util::str($data['title']) === '');
    }

    /**
     * Récupère (côté serveur) le favicon du domaine du lien s'il n'est pas en cache,
     * et le titre de la page si l'utilisateur n'en a pas saisi.
     */
    private function withFavicon(array $link, bool $wantTitle): array
    {
        $fav = new Favicons();
        $res = $fav->ensure($link['domain'], $link['url']);
        if ($wantTitle) {
            $title = $res['title'] ?? self::fetchTitle($link['url']);
            if ($title) {
                $link = $this->repo->updateLink($link['id'], ['title' => $title]);
            }
        }
        return ['link' => $link, 'favicon' => ['domain' => $link['domain'], 'url' => $res['url']]];
    }

    private static function fetchTitle(string $url): ?string
    {
        try {
            $body = Http::get($url, 512 * 1024, 'text/html')['body'];
        } catch (FetchException) {
            return null;
        }
        if (!preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m)) {
            return null;
        }
        $t = Util::toUtf8($m[1]);
        return Util::str(preg_replace('/\s+/u', ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 200) ?: null;
    }

    private function doLinkDelete(): array
    {
        $this->repo->deleteLink($this->id());
        return [];
    }

    private function doLinksReorder(): array
    {
        $this->repo->reorderLinks($this->id('widget_id'), $this->ids());
        return [];
    }

    /* ------------------------------------------------------------------ */
    /* Favicons                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Appelé par navigator.sendBeacon au clic sur un lien : re-télécharge le favicon
     * si le cache a plus de 7 jours. Le navigateur n'attend pas la réponse.
     */
    private function doFaviconRefresh(): array
    {
        $url = Util::normalizeUrl((string) ($this->in['url'] ?? ''));
        if ($url === null) {
            return [];
        }
        $domain = Util::domain($url);
        // Uniquement pour des domaines réellement utilisés par un lien
        if ($this->repo->urlForDomain($domain) === null) {
            return [];
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            echo json_encode(['ok' => true]);
            fastcgi_finish_request();
            (new Favicons())->refreshIfStale($domain, $url);
            return null;
        }
        return ['refreshed' => (new Favicons())->refreshIfStale($domain, $url)];
    }

    /** Récupère (ou force la mise à jour) du favicon d'un domaine. */
    private function doFaviconFetch(): array
    {
        $domain = strtolower(Util::str($this->in['domain'] ?? '', 255));
        $url = $this->repo->urlForDomain($domain);
        if ($url === null) {
            throw new ApiException('Aucun lien pour ce domaine', 404);
        }
        $force = filter_var($this->in['force'] ?? false, FILTER_VALIDATE_BOOL);
        $res = (new Favicons())->ensure($domain, $url, $force);
        return ['domain' => $domain, 'url' => $res['url']];
    }

    private function doFaviconsDomains(): array
    {
        return ['domains' => $this->repo->domains()];
    }

    private function doFaviconsPurge(): array
    {
        return ['purged' => (new Favicons())->purgeUnused($this->repo->domains())];
    }

    /* ------------------------------------------------------------------ */
    /* RSS                                                                 */
    /* ------------------------------------------------------------------ */

    private function doRss(): array
    {
        $widget = $this->repo->widget($this->id('widget_id'));
        if ($widget['type'] !== 'rss') {
            throw new ApiException('Ce widget n\'est pas un flux RSS');
        }
        $settings = Repository::formatWidget($widget)['settings'];
        if ($settings['url'] === '') {
            return ['feed' => ['title' => '', 'items' => [], 'fetched_at' => 0, 'error' => null]];
        }
        $feed = (new Rss())->get($settings['url'], !empty($this->in['force']));
        $feed['items'] = array_slice($feed['items'], 0, $settings['count']);
        return ['feed' => $feed];
    }

    /* ------------------------------------------------------------------ */
    /* Import / export                                                     */
    /* ------------------------------------------------------------------ */

    private function doExport(): ?array
    {
        $withBg = ($this->in['backgrounds'] ?? '1') !== '0';
        $json = json_encode((new ImportExport($this->repo))->export($withBg), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="startme-export-' . date('Y-m-d') . '.json"');
        echo $json;
        return null;
    }

    private function uploadedText(int $maxBytes): string
    {
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new ApiException('Aucun fichier reçu (ou fichier trop volumineux)');
        }
        if (filesize($f['tmp_name']) > $maxBytes) {
            throw new ApiException('Fichier trop volumineux');
        }
        return (string) file_get_contents($f['tmp_name']);
    }

    private function doImportJson(): array
    {
        $mode = ($this->in['mode'] ?? 'append') === 'replace' ? 'replace' : 'append';
        $stats = (new ImportExport($this->repo))->importJson($this->uploadedText(200 * 1024 * 1024), $mode);
        return ['stats' => $stats, 'state' => $this->repo->state()];
    }

    private function doImportBookmarks(): array
    {
        $html = $this->uploadedText(20 * 1024 * 1024);
        $stats = (new ImportExport($this->repo))->importBookmarksHtml($html, Util::str($this->in['title'] ?? '', 60));
        return ['stats' => $stats, 'state' => $this->repo->state()];
    }
}
