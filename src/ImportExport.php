<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Export / import de la configuration (JSON) et import de fichiers de favoris
 * HTML au format « Netscape Bookmark File » (Chrome, Firefox, Edge, start.me…).
 */
final class ImportExport
{
    public const FORMAT = 'startme-local';
    public const VERSION = 1;

    public function __construct(private Repository $repo)
    {
    }

    /* ------------------------------------------------------------------ */
    /* Export JSON                                                         */
    /* ------------------------------------------------------------------ */

    public function export(bool $withBackgrounds = true): array
    {
        $settings = $this->repo->settings();
        unset($settings['last_page']);
        $state = $this->repo->state();

        $pages = [];
        $backgrounds = [];
        foreach ($state['pages'] as $p) {
            $widgets = [];
            foreach ($state['widgets'] as $w) {
                if ($w['page_id'] !== $p['id']) {
                    continue;
                }
                $links = [];
                foreach ($state['links'] as $l) {
                    if ($l['widget_id'] === $w['id']) {
                        $links[] = ['title' => $l['title'], 'url' => $l['url']];
                    }
                }
                $widgets[] = [
                    'type'      => $w['type'],
                    'title'     => $w['title'],
                    'color'     => $w['color'],
                    'col'       => $w['col'],
                    'position'  => $w['position'],
                    'collapsed' => $w['collapsed'],
                    'settings'  => $w['settings'] ?: new \stdClass(),
                    'links'     => $links,
                ];
            }
            if ($withBackgrounds && $p['bg_type'] === 'image' && ($name = Backgrounds::safeName($p['bg_value']))) {
                $file = App::path('backgrounds/' . $name);
                if (is_file($file)) {
                    $backgrounds[$name] = base64_encode((string) file_get_contents($file));
                }
            }
            $pages[] = [
                'title'          => $p['title'],
                'columns'        => $p['columns'],
                'theme'          => $p['theme'],
                'bg_type'        => $p['bg_type'],
                'bg_value'       => $p['bg_value'],
                'bg_size'        => $p['bg_size'],
                'bg_dim'         => $p['bg_dim'],
                'widget_opacity' => $p['widget_opacity'],
                'widget_blur'    => $p['widget_blur'],
                'widgets'        => $widgets,
            ];
        }

        return [
            'format'      => self::FORMAT,
            'version'     => self::VERSION,
            'exported_at' => date(DATE_ATOM),
            'settings'    => $settings,
            'pages'       => $pages,
            'backgrounds' => $backgrounds ?: new \stdClass(),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Import JSON                                                         */
    /* ------------------------------------------------------------------ */

    /** @param string $mode "replace" (remplace tout) ou "append" (ajoute les pages) */
    public function importJson(string $json, string $mode): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT || !is_array($data['pages'] ?? null)) {
            throw new ApiException('Fichier JSON non reconnu (export Self-hosted Startpage attendu)');
        }
        if (!$data['pages']) {
            throw new ApiException('Le fichier ne contient aucune page');
        }

        // Les images sont validées et écrites avant la mise à jour des données
        $bgMap = [];
        foreach ((array) ($data['backgrounds'] ?? []) as $name => $b64) {
            $raw = is_string($b64) ? base64_decode($b64, true) : false;
            if ($raw !== false) {
                try {
                    $bgMap[(string) $name] = Backgrounds::store($raw);
                } catch (ApiException) {
                    // image invalide : la page aura un fond uni
                }
            }
        }

        $stats = ['pages' => 0, 'widgets' => 0, 'links' => 0, 'skipped' => 0];
        $oldBackgrounds = [];
        // Une seule écriture : tout ou rien
        $firstPageId = $this->repo->transaction(function (Repository $repo) use ($data, $mode, $bgMap, &$stats, &$oldBackgrounds) {
            if ($mode === 'replace') {
                $oldBackgrounds = $repo->clearAll();
                foreach ((array) ($data['settings'] ?? []) as $k => $v) {
                    if (in_array($k, ['links_new_tab', 'search_new_tab'], true)) {
                        $repo->setSetting($k, (bool) $v);
                    }
                }
            }
            $first = null;
            foreach ($data['pages'] as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $isImage = ($p['bg_type'] ?? '') === 'image' && isset($bgMap[$p['bg_value'] ?? '']);
                $page = $repo->createPage((string) ($p['title'] ?? 'Page'), [
                    'columns'        => $p['columns'] ?? 4,
                    'theme'          => $p['theme'] ?? 'dark',
                    'bg_type'        => $isImage ? 'image' : 'color',
                    'bg_value'       => $isImage ? $bgMap[$p['bg_value']] : ($p['bg_value'] ?? null),
                    'bg_size'        => $p['bg_size'] ?? 'cover',
                    'bg_dim'         => $p['bg_dim'] ?? 20,
                    'widget_opacity' => $p['widget_opacity'] ?? 80,
                    'widget_blur'    => $p['widget_blur'] ?? 10,
                ]);
                $first ??= $page['id'];
                $stats['pages']++;
                foreach ((array) ($p['widgets'] ?? []) as $w) {
                    $this->importWidget($repo, $page['id'], (array) $w, $stats);
                }
            }
            if ($mode === 'replace') {
                $repo->setSetting('last_page', $first);
            }
            return $first;
        });

        // Nettoyage : anciens fonds remplacés et images importées mais inutilisées
        foreach (array_merge($oldBackgrounds, array_values($bgMap)) as $name) {
            Backgrounds::deleteIfUnused((string) $name);
        }
        return $stats + ['page_id' => $firstPageId];
    }

    private function importWidget(Repository $repo, int $pageId, array $w, array &$stats): void
    {
        $type = (string) ($w['type'] ?? '');
        if (!WidgetTypes::exists($type)) {
            $stats['skipped']++;
            return;
        }
        $widget = $repo->createWidget(
            $pageId, $type, (string) ($w['title'] ?? ''), 0,
            is_array($w['settings'] ?? null) ? $w['settings'] : [],
            isset($w['color']) ? (string) $w['color'] : null
        );
        // On restaure la position d'origine
        $repo->placeWidget($widget['id'], (int) ($w['col'] ?? 0), (int) ($w['position'] ?? 0), !empty($w['collapsed']));
        $stats['widgets']++;
        if ($type === 'bookmarks') {
            foreach ((array) ($w['links'] ?? []) as $l) {
                self::tryLink($repo, $widget['id'], (string) ($l['title'] ?? ''), (string) ($l['url'] ?? ''), $stats);
            }
        }
    }

    private static function tryLink(Repository $repo, int $widgetId, string $title, string $url, array &$stats): void
    {
        try {
            $repo->createLink($widgetId, $title, $url);
            $stats['links']++;
        } catch (ApiException) {
            $stats['skipped']++;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Import de favoris HTML (Netscape Bookmark File)                     */
    /* ------------------------------------------------------------------ */

    /** Crée une nouvelle page ; chaque dossier contenant des liens devient un widget. */
    public function importBookmarksHtml(string $html, string $pageTitle = ''): array
    {
        $folders = self::parseBookmarks(Util::toUtf8($html));
        if (!$folders) {
            throw new ApiException('Aucun favori trouvé dans ce fichier');
        }

        $stats = ['pages' => 1, 'widgets' => 0, 'links' => 0, 'skipped' => 0];
        $pageId = $this->repo->transaction(function (Repository $repo) use ($folders, $pageTitle, &$stats) {
            $columns = max(1, min(4, count($folders)));
            $page = $repo->createPage($pageTitle ?: 'Import ' . date('d/m/Y'), ['columns' => $columns]);

            // Répartition « masonry » : chaque dossier va dans la colonne la moins chargée
            $load = array_fill(0, $columns, 0);
            foreach ($folders as $folder) {
                $col = array_keys($load, min($load))[0];
                $widget = $repo->createWidget($page['id'], 'bookmarks', $folder['title'], $col);
                $stats['widgets']++;
                foreach ($folder['links'] as [$title, $url]) {
                    self::tryLink($repo, $widget['id'], $title, $url, $stats);
                }
                $load[$col] += 2 + count($folder['links']); // en-tête ≈ 2 lignes
            }
            return $page['id'];
        });
        return $stats + ['page_id' => $pageId];
    }

    /**
     * Analyse le format Netscape. Le HTML étant mal formé (DT jamais fermés),
     * on le parcourt comme une suite de jetons H3 / A / DL / /DL.
     * @return array<int, array{title:string, links:array<int, array{0:string,1:string}>}>
     */
    public static function parseBookmarks(string $html): array
    {
        preg_match_all(
            '#<h3\b[^>]*>(.*?)</h3>|<a\b([^>]*)>(.*?)</a>|<dl\b[^>]*>|</dl\s*>#is',
            $html,
            $tokens,
            PREG_SET_ORDER
        );

        $decode = static fn(string $s): string =>
            Util::str(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 200);

        $folders = [];      // clé = chemin du dossier
        $stack = [];        // pile des noms de dossiers ouverts
        $pending = null;    // nom du dernier H3, en attente de son <DL>
        foreach ($tokens as $t) {
            $tag = strtolower(substr($t[0], 0, 3));
            if ($tag === '<h3') {
                $pending = $decode($t[1]) ?: 'Dossier';
            } elseif ($tag === '<dl') {
                $stack[] = $pending;
                $pending = null;
            } elseif ($tag === '</d') {
                array_pop($stack);
            } else { // <a ...>
                if (!preg_match('#\bhref\s*=\s*(["\'])(.*?)\1#is', $t[2], $m)) {
                    continue;
                }
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $named = array_values(array_filter($stack, static fn($s) => $s !== null));
                $key = $named ? implode("\x1F", $named) : '';
                $folders[$key] ??= ['title' => $named ? end($named) : 'Favoris', 'links' => []];
                $folders[$key]['links'][] = [$decode($t[3]), $url];
            }
        }
        return array_values($folders);
    }
}
