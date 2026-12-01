<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Accès aux données : pages, widgets, liens et réglages globaux.
 * Le tout est un seul document JSON (voir Store) :
 *
 *   { version, next_id: {page, widget, link}, settings: {...},
 *     pages: [...], widgets: [...], links: [...] }
 */
final class Repository
{
    public const GLOBAL_DEFAULTS = [
        'links_new_tab'  => true,   // ouvrir les liens dans un nouvel onglet
        'search_new_tab' => false,  // ouvrir la recherche dans un nouvel onglet
        'last_page'      => null,   // id de la dernière page consultée
    ];

    public function __construct(private Store $store)
    {
    }

    public static function emptyDocument(): array
    {
        return [
            'version'  => 1,
            'next_id'  => ['page' => 1, 'widget' => 1, 'link' => 1],
            'settings' => [],
            'pages'    => [],
            'widgets'  => [],
            'links'    => [],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Outils sur les tableaux                                             */
    /* ------------------------------------------------------------------ */

    private static function nextId(array &$d, string $kind): int
    {
        $id = (int) ($d['next_id'][$kind] ?? 1);
        $d['next_id'][$kind] = $id + 1;
        return $id;
    }

    /** Index de l'élément $id dans $list, ou null. */
    private static function idx(array $list, int $id): ?int
    {
        foreach ($list as $i => $row) {
            if ((int) $row['id'] === $id) {
                return $i;
            }
        }
        return null;
    }

    /** Trie des lignes selon plusieurs clés numériques. */
    private static function sortRows(array $rows, string ...$keys): array
    {
        usort($rows, static function (array $a, array $b) use ($keys): int {
            foreach ($keys as $k) {
                $c = (int) $a[$k] <=> (int) $b[$k];
                if ($c !== 0) {
                    return $c;
                }
            }
            return 0;
        });
        return $rows;
    }

    private static function nextPosition(array $rows, callable $filter): int
    {
        $max = -1;
        foreach ($rows as $r) {
            if ($filter($r)) {
                $max = max($max, (int) $r['position']);
            }
        }
        return $max + 1;
    }

    /* ------------------------------------------------------------------ */
    /* État complet (chargé une seule fois par index.php)                 */
    /* ------------------------------------------------------------------ */

    public function state(): array
    {
        $d = $this->store->read();
        $favicons = [];
        foreach (App::favicons()->read() as $domain => $f) {
            $favicons[$domain] = self::faviconUrl($f['file'], $f['checksum']);
        }
        return [
            'settings' => $this->settings(),
            'pages'    => array_map([self::class, 'formatPage'], self::sortRows($d['pages'], 'position', 'id')),
            'widgets'  => array_map([self::class, 'formatWidget'], self::sortRows($d['widgets'], 'page_id', 'col', 'position', 'id')),
            'links'    => array_map([self::class, 'formatLink'], self::sortRows($d['links'], 'widget_id', 'position', 'id')),
            'favicons' => $favicons,
        ];
    }

    /** Document brut (export). */
    public function document(): array
    {
        return $this->store->read();
    }

    public static function faviconUrl(string $file, string $checksum): string
    {
        return 'data/favicons/' . rawurlencode($file) . '?v=' . substr($checksum, 0, 10);
    }

    public static function formatPage(array $p): array
    {
        return [
            'id'             => (int) $p['id'],
            'slug'           => $p['slug'],
            'title'          => $p['title'],
            'position'       => (int) $p['position'],
            'columns'        => (int) $p['columns'],
            'theme'          => $p['theme'],
            'bg_type'        => $p['bg_type'],
            'bg_value'       => $p['bg_value'],
            'bg_url'         => $p['bg_type'] === 'image' ? 'data/backgrounds/' . rawurlencode($p['bg_value']) : null,
            'bg_size'        => $p['bg_size'],
            'bg_dim'         => (int) $p['bg_dim'],
            'widget_opacity' => (int) $p['widget_opacity'],
            'widget_blur'    => (int) $p['widget_blur'],
        ];
    }

    public static function formatWidget(array $w): array
    {
        $settings = is_array($w['settings'] ?? null) ? $w['settings'] : [];
        return [
            'id'        => (int) $w['id'],
            'page_id'   => (int) $w['page_id'],
            'type'      => $w['type'],
            'title'     => $w['title'],
            'color'     => $w['color'],
            'col'       => (int) $w['col'],
            'position'  => (int) $w['position'],
            'collapsed' => (bool) $w['collapsed'],
            'settings'  => WidgetTypes::exists($w['type']) ? WidgetTypes::sanitize($w['type'], $settings, $settings) : $settings,
        ];
    }

    public static function formatLink(array $l): array
    {
        return [
            'id'        => (int) $l['id'],
            'widget_id' => (int) $l['widget_id'],
            'title'     => $l['title'],
            'url'       => $l['url'],
            'domain'    => $l['domain'],
            'position'  => (int) $l['position'],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Réglages globaux                                                    */
    /* ------------------------------------------------------------------ */

    public function settings(): array
    {
        $saved = $this->store->read()['settings'];
        return array_intersect_key($saved, self::GLOBAL_DEFAULTS) + self::GLOBAL_DEFAULTS;
    }

    public function setSetting(string $key, mixed $value): void
    {
        if (!array_key_exists($key, self::GLOBAL_DEFAULTS)) {
            throw new ApiException('Réglage inconnu : ' . $key);
        }
        $this->store->write(static function (array &$d) use ($key, $value) {
            $d['settings'][$key] = $value;
        });
    }

    /* ------------------------------------------------------------------ */
    /* Pages                                                               */
    /* ------------------------------------------------------------------ */

    public function page(int $id): array
    {
        $d = $this->store->read();
        $i = self::idx($d['pages'], $id);
        if ($i === null) {
            throw new ApiException('Page introuvable', 404);
        }
        return $d['pages'][$i];
    }

    private static function uniqueSlug(array $d, string $title, ?int $exceptId = null): string
    {
        $taken = [];
        foreach ($d['pages'] as $p) {
            if ((int) $p['id'] !== $exceptId) {
                $taken[$p['slug']] = true;
            }
        }
        $base = Util::slugify($title);
        $slug = $base;
        for ($i = 2; isset($taken[$slug]); $i++) {
            $slug = $base . '-' . $i;
        }
        return $slug;
    }

    public function createPage(string $title, array $opts = []): array
    {
        $title = Util::str($title, 60) ?: 'Nouvelle page';
        return $this->store->write(static function (array &$d) use ($title, $opts) {
            $isImage = ($opts['bg_type'] ?? 'color') === 'image';
            $row = [
                'id'             => self::nextId($d, 'page'),
                'slug'           => self::uniqueSlug($d, $title),
                'title'          => $title,
                'position'       => self::nextPosition($d['pages'], static fn() => true),
                'columns'        => Util::int($opts['columns'] ?? 4, 1, 6, 4),
                'theme'          => in_array($opts['theme'] ?? '', ['light', 'dark'], true) ? $opts['theme'] : 'dark',
                'bg_type'        => $isImage ? 'image' : 'color',
                'bg_value'       => $isImage ? (string) $opts['bg_value'] : Util::color($opts['bg_value'] ?? null, '#2b3a4a'),
                'bg_size'        => in_array($opts['bg_size'] ?? '', ['cover', 'center', 'repeat'], true) ? $opts['bg_size'] : 'cover',
                'bg_dim'         => Util::int($opts['bg_dim'] ?? 20, 0, 90, 20),
                'widget_opacity' => Util::int($opts['widget_opacity'] ?? 80, 0, 100, 80),
                'widget_blur'    => Util::int($opts['widget_blur'] ?? 10, 0, 30, 10),
                'created_at'     => time(),
                'updated_at'     => time(),
            ];
            $d['pages'][] = $row;
            return self::formatPage($row);
        });
    }

    /** Met à jour les champs autorisés d'une page. Retourne la page + ses widgets (les colonnes peuvent changer). */
    public function updatePage(int $id, array $data): array
    {
        $oldImage = $this->store->write(static function (array &$d) use ($id, $data) {
            $i = self::idx($d['pages'], $id) ?? throw new ApiException('Page introuvable', 404);
            $p = &$d['pages'][$i];
            $oldImage = null;

            if (array_key_exists('title', $data)) {
                $p['title'] = Util::str($data['title'], 60) ?: $p['title'];
                $p['slug'] = self::uniqueSlug($d, $p['title'], $id);
            }
            if (array_key_exists('columns', $data)) {
                $p['columns'] = Util::int($data['columns'], 1, 6, (int) $p['columns']);
            }
            if (in_array($data['theme'] ?? null, ['light', 'dark'], true)) {
                $p['theme'] = $data['theme'];
            }
            if (in_array($data['bg_size'] ?? null, ['cover', 'center', 'repeat'], true)) {
                $p['bg_size'] = $data['bg_size'];
            }
            foreach (['bg_dim' => [0, 90], 'widget_opacity' => [0, 100], 'widget_blur' => [0, 30]] as $f => [$min, $max]) {
                if (array_key_exists($f, $data)) {
                    $p[$f] = Util::int($data[$f], $min, $max, (int) $p[$f]);
                }
            }
            if (array_key_exists('bg_color', $data)) {
                if ($p['bg_type'] === 'image') {
                    $oldImage = $p['bg_value'];
                }
                $p['bg_type'] = 'color';
                $p['bg_value'] = Util::color($data['bg_color'], '#2b3a4a');
            }
            $p['updated_at'] = time();
            $columns = (int) $p['columns'];
            unset($p);

            if (array_key_exists('columns', $data)) {
                self::compactColumns($d, $id, $columns);
            }
            return $oldImage;
        });
        if ($oldImage !== null) {
            Backgrounds::deleteIfUnused($oldImage);
        }
        return $this->pagePayload($id);
    }

    /** Remplace le fond par une image déjà stockée dans data/backgrounds. */
    public function setPageImage(int $id, string $file): array
    {
        $old = $this->store->write(static function (array &$d) use ($id, $file) {
            $i = self::idx($d['pages'], $id) ?? throw new ApiException('Page introuvable', 404);
            $old = $d['pages'][$i]['bg_type'] === 'image' ? $d['pages'][$i]['bg_value'] : null;
            $d['pages'][$i]['bg_type'] = 'image';
            $d['pages'][$i]['bg_value'] = $file;
            $d['pages'][$i]['updated_at'] = time();
            return $old;
        });
        if ($old !== null && $old !== $file) {
            Backgrounds::deleteIfUnused($old);
        }
        return $this->pagePayload($id);
    }

    public function pagePayload(int $id): array
    {
        $page = $this->page($id);
        $widgets = array_filter($this->store->read()['widgets'], static fn($w) => (int) $w['page_id'] === $id);
        return [
            'page'    => self::formatPage($page),
            'widgets' => array_map([self::class, 'formatWidget'], self::sortRows($widgets, 'col', 'position', 'id')),
        ];
    }

    /** Ramène dans la dernière colonne les widgets situés au-delà du nombre de colonnes. */
    private static function compactColumns(array &$d, int $pageId, int $columns): void
    {
        $last = $columns - 1;
        $pos = self::nextPosition($d['widgets'], static fn($w) => (int) $w['page_id'] === $pageId && (int) $w['col'] === $last);
        $overflow = array_filter($d['widgets'], static fn($w) => (int) $w['page_id'] === $pageId && (int) $w['col'] > $last);
        foreach (self::sortRows($overflow, 'col', 'position') as $w) {
            $i = self::idx($d['widgets'], (int) $w['id']);
            $d['widgets'][$i]['col'] = $last;
            $d['widgets'][$i]['position'] = $pos++;
        }
    }

    public function deletePage(int $id): void
    {
        $image = $this->store->write(static function (array &$d) use ($id) {
            $i = self::idx($d['pages'], $id) ?? throw new ApiException('Page introuvable', 404);
            if (count($d['pages']) <= 1) {
                throw new ApiException('Impossible de supprimer la dernière page.');
            }
            $page = $d['pages'][$i];
            array_splice($d['pages'], $i, 1);
            self::removeWidgets($d, static fn($w) => (int) $w['page_id'] === $id);
            return $page['bg_type'] === 'image' ? $page['bg_value'] : null;
        });
        if ($image !== null) {
            Backgrounds::deleteIfUnused($image);
        }
    }

    /** Supprime les widgets qui satisfont $filter, ainsi que leurs liens. */
    private static function removeWidgets(array &$d, callable $filter): void
    {
        $removed = [];
        $d['widgets'] = array_values(array_filter($d['widgets'], static function ($w) use ($filter, &$removed) {
            if ($filter($w)) {
                $removed[(int) $w['id']] = true;
                return false;
            }
            return true;
        }));
        $d['links'] = array_values(array_filter($d['links'], static fn($l) => !isset($removed[(int) $l['widget_id']])));
    }

    public function reorderPages(array $ids): void
    {
        $this->store->write(static function (array &$d) use ($ids) {
            foreach (array_values($ids) as $pos => $id) {
                $i = self::idx($d['pages'], (int) $id);
                if ($i !== null) {
                    $d['pages'][$i]['position'] = $pos;
                }
            }
        });
    }

    /* ------------------------------------------------------------------ */
    /* Widgets                                                             */
    /* ------------------------------------------------------------------ */

    public function widget(int $id): array
    {
        $d = $this->store->read();
        $i = self::idx($d['widgets'], $id);
        if ($i === null) {
            throw new ApiException('Widget introuvable', 404);
        }
        return $d['widgets'][$i];
    }

    public function createWidget(int $pageId, string $type, ?string $title = null, ?int $col = null, array $settings = [], ?string $color = null): array
    {
        if (!WidgetTypes::exists($type)) {
            throw new ApiException('Type de widget inconnu');
        }
        $def = WidgetTypes::TYPES[$type];
        return $this->store->write(static function (array &$d) use ($pageId, $type, $title, $col, $settings, $color, $def) {
            $pi = self::idx($d['pages'], $pageId) ?? throw new ApiException('Page introuvable', 404);
            $col = Util::int($col ?? 0, 0, (int) $d['pages'][$pi]['columns'] - 1, 0);
            $row = [
                'id'        => self::nextId($d, 'widget'),
                'page_id'   => $pageId,
                'type'      => $type,
                'title'     => Util::str($title ?? '', 80) ?: $def['title'],
                'color'     => Util::color($color, $def['color']),
                'col'       => $col,
                // Nouveau widget en bas de la colonne
                'position'  => self::nextPosition($d['widgets'], static fn($w) => (int) $w['page_id'] === $pageId && (int) $w['col'] === $col),
                'collapsed' => false,
                'settings'  => WidgetTypes::sanitize($type, $settings),
            ];
            $d['widgets'][] = $row;
            return self::formatWidget($row);
        });
    }

    public function updateWidget(int $id, array $data): array
    {
        return $this->store->write(static function (array &$d) use ($id, $data) {
            $i = self::idx($d['widgets'], $id) ?? throw new ApiException('Widget introuvable', 404);
            $w = &$d['widgets'][$i];
            if (array_key_exists('title', $data)) {
                $w['title'] = Util::str($data['title'], 80);
            }
            if (array_key_exists('color', $data)) {
                $w['color'] = Util::color($data['color'], $w['color']);
            }
            if (array_key_exists('collapsed', $data)) {
                $w['collapsed'] = filter_var($data['collapsed'], FILTER_VALIDATE_BOOL);
            }
            if (isset($data['settings']) && is_array($data['settings'])) {
                $w['settings'] = WidgetTypes::sanitize($w['type'], $data['settings'], is_array($w['settings']) ? $w['settings'] : []);
            }
            return self::formatWidget($w);
        });
    }

    /** Position et état replié (import). */
    public function placeWidget(int $id, int $col, int $position, bool $collapsed): void
    {
        $this->store->write(static function (array &$d) use ($id, $col, $position, $collapsed) {
            $i = self::idx($d['widgets'], $id) ?? throw new ApiException('Widget introuvable', 404);
            $pi = self::idx($d['pages'], (int) $d['widgets'][$i]['page_id']);
            $d['widgets'][$i]['col'] = Util::int($col, 0, (int) $d['pages'][$pi]['columns'] - 1, 0);
            $d['widgets'][$i]['position'] = max(0, $position);
            $d['widgets'][$i]['collapsed'] = $collapsed;
        });
    }

    public function deleteWidget(int $id): void
    {
        $this->store->write(static function (array &$d) use ($id) {
            self::idx($d['widgets'], $id) ?? throw new ApiException('Widget introuvable', 404);
            self::removeWidgets($d, static fn($w) => (int) $w['id'] === $id);
        });
    }

    /**
     * Enregistre la disposition complète d'une page : $columns = [[id, id], [id], ...]
     * Seuls les widgets appartenant à la page sont modifiés.
     */
    public function saveLayout(int $pageId, array $columns): void
    {
        $this->store->write(static function (array &$d) use ($pageId, $columns) {
            $pi = self::idx($d['pages'], $pageId) ?? throw new ApiException('Page introuvable', 404);
            $max = (int) $d['pages'][$pi]['columns'] - 1;
            foreach (array_values($columns) as $col => $ids) {
                if (!is_array($ids)) {
                    continue;
                }
                foreach (array_values($ids) as $pos => $id) {
                    $i = self::idx($d['widgets'], (int) $id);
                    if ($i !== null && (int) $d['widgets'][$i]['page_id'] === $pageId) {
                        $d['widgets'][$i]['col'] = min($col, $max);
                        $d['widgets'][$i]['position'] = $pos;
                    }
                }
            }
        });
    }

    /* ------------------------------------------------------------------ */
    /* Liens                                                               */
    /* ------------------------------------------------------------------ */

    public function link(int $id): array
    {
        $d = $this->store->read();
        $i = self::idx($d['links'], $id);
        if ($i === null) {
            throw new ApiException('Lien introuvable', 404);
        }
        return $d['links'][$i];
    }

    private static function assertBookmarksWidget(array $d, int $widgetId): void
    {
        $i = self::idx($d['widgets'], $widgetId) ?? throw new ApiException('Widget introuvable', 404);
        if ($d['widgets'][$i]['type'] !== 'bookmarks') {
            throw new ApiException('Ce widget ne contient pas de liens');
        }
    }

    public function createLink(int $widgetId, string $title, string $url): array
    {
        $url = Util::normalizeUrl($url) ?? throw new ApiException('URL invalide (http ou https uniquement)');
        $title = Util::str($title, 200) ?: Util::domain($url);
        return $this->store->write(static function (array &$d) use ($widgetId, $title, $url) {
            self::assertBookmarksWidget($d, $widgetId);
            $row = [
                'id'        => self::nextId($d, 'link'),
                'widget_id' => $widgetId,
                'title'     => $title,
                'url'       => $url,
                'domain'    => Util::domain($url),
                'position'  => self::nextPosition($d['links'], static fn($l) => (int) $l['widget_id'] === $widgetId),
            ];
            $d['links'][] = $row;
            return self::formatLink($row);
        });
    }

    public function updateLink(int $id, array $data): array
    {
        $url = null;
        if (array_key_exists('url', $data)) {
            $url = Util::normalizeUrl((string) $data['url']) ?? throw new ApiException('URL invalide (http ou https uniquement)');
        }
        return $this->store->write(static function (array &$d) use ($id, $data, $url) {
            $i = self::idx($d['links'], $id) ?? throw new ApiException('Lien introuvable', 404);
            $l = &$d['links'][$i];
            if ($url !== null) {
                $l['url'] = $url;
                $l['domain'] = Util::domain($url);
            }
            if (array_key_exists('title', $data)) {
                $l['title'] = Util::str($data['title'], 200) ?: Util::domain($l['url']);
            }
            return self::formatLink($l);
        });
    }

    public function deleteLink(int $id): void
    {
        $this->store->write(static function (array &$d) use ($id) {
            $i = self::idx($d['links'], $id) ?? throw new ApiException('Lien introuvable', 404);
            array_splice($d['links'], $i, 1);
        });
    }

    /** Ordre des liens d'un widget ; les liens peuvent venir d'un autre widget (drag & drop). */
    public function reorderLinks(int $widgetId, array $ids): void
    {
        $this->store->write(static function (array &$d) use ($widgetId, $ids) {
            self::assertBookmarksWidget($d, $widgetId);
            foreach (array_values($ids) as $pos => $id) {
                $i = self::idx($d['links'], (int) $id);
                if ($i !== null) {
                    $d['links'][$i]['widget_id'] = $widgetId;
                    $d['links'][$i]['position'] = $pos;
                }
            }
        });
    }

    /** Domaines utilisés par au moins un lien. */
    public function domains(): array
    {
        $out = [];
        foreach ($this->store->read()['links'] as $l) {
            $out[$l['domain']] = true;
        }
        ksort($out);
        return array_map('strval', array_keys($out));
    }

    /** Première URL connue pour un domaine (null si aucun lien ne l'utilise). */
    public function urlForDomain(string $domain): ?string
    {
        foreach (self::sortRows($this->store->read()['links'], 'id') as $l) {
            if ($l['domain'] === $domain) {
                return $l['url'];
            }
        }
        return null;
    }

    /** L'image de fond est-elle utilisée par une page ? */
    public function backgroundUsed(string $file): bool
    {
        foreach ($this->store->read()['pages'] as $p) {
            if ($p['bg_type'] === 'image' && $p['bg_value'] === $file) {
                return true;
            }
        }
        return false;
    }

    /** Regroupe plusieurs opérations en une seule écriture (tout ou rien). */
    public function transaction(callable $fn): mixed
    {
        return $this->store->write(fn(array &$d) => $fn($this));
    }

    /** Vide pages, widgets et liens (import « Tout remplacer »). Retourne les images de fond libérées. */
    public function clearAll(): array
    {
        return $this->store->write(static function (array &$d) {
            $images = [];
            foreach ($d['pages'] as $p) {
                if ($p['bg_type'] === 'image') {
                    $images[] = $p['bg_value'];
                }
            }
            $d['pages'] = [];
            $d['widgets'] = [];
            $d['links'] = [];
            return $images;
        });
    }

    /* ------------------------------------------------------------------ */
    /* Données d'exemple                                                   */
    /* ------------------------------------------------------------------ */

    public function seed(): void
    {
        $this->transaction(function () {
            $home = $this->createPage('Accueil', ['columns' => 3, 'theme' => 'dark', 'bg_value' => '#2b3a4a']);
            $pid = $home['id'];

            $this->createWidget($pid, 'bookmarks', 'Favoris', 0);
            $this->createWidget($pid, 'clock', 'Horloge', 1);
            $this->createWidget($pid, 'notes', 'Notes', 2, ['text' => 'test note']);

            $this->setSetting('last_page', $pid);
        });
    }
}
