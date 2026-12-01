<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Récupération, cache et actualisation des favicons (un fichier par domaine
 * dans data/favicons, nommé d'après le hash du domaine).
 *
 * Ordre de recherche :
 *   1. <link rel="icon" | "shortcut icon" | "apple-touch-icon"> de la page (meilleure taille ≥ 32 px) ;
 *   2. https://domaine/favicon.ico ;
 *   3. avatar SVG généré (première lettre, couleur dérivée du hash du domaine).
 */
final class Favicons
{
    private const MIME_EXT = [
        'image/png'                => 'png',
        'image/x-icon'             => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'image/gif'                => 'gif',
        'image/jpeg'               => 'jpg',
        'image/webp'               => 'webp',
        'image/svg+xml'            => 'svg',
    ];

    /** Durée maximale totale d'une recherche de favicon (toutes requêtes confondues). */
    private const BUDGET = 10.0;

    /** Taille cible des favicons redimensionnés (affichés en 16 px, 32 px en grille, ×2 pour écrans HiDPI). */
    private const TARGET = 64;

    private Store $index;

    public function __construct()
    {
        $this->index = App::favicons();
    }

    public function row(string $domain): ?array
    {
        $row = $this->index->read()[$domain] ?? null;
        return is_array($row) ? $row : null;
    }

    private function saveRow(string $domain, array $row): void
    {
        $this->index->write(static function (array &$d) use ($domain, $row) {
            $d[$domain] = $row;
        });
    }

    /**
     * Garantit qu'un favicon existe pour le domaine. Avec $force, le re-télécharge.
     * Retourne ['url' => URL publique du favicon, 'title' => titre de la page ou null].
     */
    public function ensure(string $domain, ?string $pageUrl = null, bool $force = false): array
    {
        $domain = strtolower(trim($domain));
        if ($domain === '') {
            throw new ApiException('Domaine invalide');
        }
        $row = $this->row($domain);
        if ($row && !$force && is_file(App::path('favicons/' . $row['file']))) {
            return ['url' => Repository::faviconUrl($row['file'], $row['checksum']), 'title' => null];
        }

        // Réseau hors de tout verrou : peut prendre quelques secondes
        [$data, $ext, $source, $title] = $this->fetch($domain, $pageUrl);

        if ($source === 'generated' && $row && $row['source'] !== 'generated' && is_file(App::path('favicons/' . $row['file']))) {
            // Échec temporaire : on garde le favicon existant plutôt qu'un avatar
            $this->saveRow($domain, ['fetched_at' => time()] + $row);
            return ['url' => Repository::faviconUrl($row['file'], $row['checksum']), 'title' => $title];
        }

        $checksum = sha1($data);
        $file = sha1($domain) . '.' . $ext;
        if (!$row || $row['checksum'] !== $checksum || $row['file'] !== $file || !is_file(App::path('favicons/' . $file))) {
            $tmp = App::path('favicons/.' . $file . '.' . bin2hex(random_bytes(4)));
            file_put_contents($tmp, $data);
            @chmod($tmp, 0664);
            rename($tmp, App::path('favicons/' . $file));
            if ($row && $row['file'] !== $file) {
                @unlink(App::path('favicons/' . basename($row['file'])));
            }
        }
        $this->saveRow($domain, ['file' => $file, 'checksum' => $checksum, 'source' => $source, 'fetched_at' => time()]);
        return ['url' => Repository::faviconUrl($file, $checksum), 'title' => $title];
    }

    /** Re-télécharge le favicon si le cache a plus de 7 jours (appelé au clic sur un lien). */
    public function refreshIfStale(string $domain, ?string $pageUrl = null): bool
    {
        $row = $this->row($domain);
        if ($row && time() - (int) $row['fetched_at'] < (int) App::config('favicon_max_age')) {
            return false;
        }
        $this->ensure($domain, $pageUrl, true);
        return true;
    }

    /** Supprime les favicons des domaines qui ne sont plus utilisés par aucun lien. */
    public function purgeUnused(array $usedDomains): int
    {
        $used = array_flip($usedDomains);
        return $this->index->write(static function (array &$d) use ($used) {
            $n = 0;
            foreach ($d as $domain => $row) {
                if (!isset($used[(string) $domain])) {
                    @unlink(App::path('favicons/' . basename((string) $row['file'])));
                    unset($d[$domain]);
                    $n++;
                }
            }
            return $n;
        });
    }

    /* ------------------------------------------------------------------ */

    /** @return array{0:string,1:string,2:string,3:?string} [données, extension, source, titre] */
    private function fetch(string $domain, ?string $pageUrl): array
    {
        $title = null;
        $deadline = microtime(true) + self::BUDGET;
        $pageUrl = $pageUrl && Util::domain($pageUrl) === $domain ? $pageUrl : 'https://' . $domain . '/';
        $base = $pageUrl;
        $maxBytes = (int) App::config('favicon_max_bytes');

        // 1. Balises <link> de la page HTML
        try {
            $page = Http::get($pageUrl, 2 * 1024 * 1024, 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8');
            $base = $page['url'];
            if (str_contains($page['type'], 'html') || stripos(substr($page['body'], 0, 1024), '<html') !== false) {
                [$candidates, $title] = $this->parseHtml($page['body'], $base);
                foreach (array_slice($candidates, 0, 4) as $href) {
                    if (microtime(true) > $deadline) {
                        break;
                    }
                    $icon = $this->download($href, $maxBytes);
                    if ($icon) {
                        return [$icon[0], $icon[1], 'html', $title];
                    }
                }
            }
        } catch (FetchException) {
            // silencieux : on passe à l'étape suivante
        }

        // 2. /favicon.ico (sur l'hôte final après redirections, puis sur le domaine)
        $hosts = array_unique([
            parse_url($base, PHP_URL_SCHEME) . '://' . parse_url($base, PHP_URL_HOST) . (parse_url($base, PHP_URL_PORT) ? ':' . parse_url($base, PHP_URL_PORT) : ''),
            'https://' . $domain,
        ]);
        foreach ($hosts as $origin) {
            if (microtime(true) > $deadline) {
                break;
            }
            $icon = $this->download($origin . '/favicon.ico', $maxBytes);
            if ($icon) {
                return [$icon[0], $icon[1], 'ico', $title];
            }
        }

        // 3. Avatar généré
        return [self::avatar($domain), 'svg', 'generated', $title];
    }

    /**
     * Extrait les icônes candidates (triées de la meilleure à la moins bonne) et le titre.
     * Analyse par expressions régulières : ne dépend pas de l'extension DOM.
     * @return array{0: string[], 1: ?string}
     */
    private function parseHtml(string $html, string $base): array
    {
        $html = Util::toUtf8($html);
        // Seul l'en-tête nous intéresse (et limite le travail sur les grosses pages)
        $head = ($p = stripos($html, '</head>')) !== false ? substr($html, 0, $p) : substr($html, 0, 300000);
        $head = preg_replace('/<!--.*?-->|<script\b.*?<\/script>/is', '', $head) ?? $head;

        if (preg_match('/<base\b[^>]*>/i', $head, $m) && ($href = self::attr($m[0], 'href')) !== '') {
            $base = Http::resolveUrl($base, $href);
        }

        $scored = [];
        preg_match_all('/<link\b[^>]*>/i', $head, $tags);
        foreach ($tags[0] as $tag) {
            $rel = ' ' . strtolower(preg_replace('/\s+/', ' ', self::attr($tag, 'rel'))) . ' ';
            $href = trim(self::attr($tag, 'href'));
            if ($href === '') {
                continue;
            }
            $isApple = str_contains($rel, ' apple-touch-icon');
            if (!$isApple && !str_contains($rel, ' icon ')) {
                continue; // "icon" et "shortcut icon"
            }
            $size = $this->parseSizes(self::attr($tag, 'sizes'), $isApple);
            $type = strtolower(self::attr($tag, 'type'));
            if ($size === 0 && ($type === 'image/svg+xml' || preg_match('/\.svg(\?|$)/i', $href))) {
                $size = -1; // SVG : vectoriel
            }
            $score = match (true) {
                $size === -1   => 1900,                              // SVG
                $size === 0    => 1500,                              // taille inconnue
                $size >= 32    => 2000 - abs($size - self::TARGET),  // ≥ 32 px, au plus proche de 64
                default        => 1000 + $size,                      // trop petit, en dernier recours
            };
            $url = str_starts_with(strtolower($href), 'data:') ? $href : Http::resolveUrl($base, $href);
            $scored[$url] = max($scored[$url] ?? 0, $score);
        }
        arsort($scored);

        $title = null;
        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $head, $m)) {
            $t = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $title = Util::str(preg_replace('/\s+/u', ' ', $t), 200) ?: null;
        }
        return [array_map('strval', array_keys($scored)), $title];
    }

    /** Valeur décodée d'un attribut HTML dans une balise (guillemets doubles, simples ou absents). */
    private static function attr(string $tag, string $name): string
    {
        if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m)) {
            return html_entity_decode($m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    private function parseSizes(string $sizes, bool $isApple): int
    {
        $sizes = strtolower(trim($sizes));
        if ($sizes === 'any') {
            return -1;
        }
        $max = 0;
        foreach (preg_split('/\s+/', $sizes) ?: [] as $s) {
            if (preg_match('/^(\d+)x(\d+)$/', $s, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        return $max ?: ($isApple ? 180 : 0);
    }

    /** Télécharge et valide une image. @return array{0:string,1:string}|null [données, extension] */
    private function download(string $url, int $maxBytes): ?array
    {
        try {
            if (preg_match('#^data:(image/[a-z0-9.+-]+)?(;base64)?,(.*)$#is', $url, $m)) {
                $data = $m[2] !== '' ? base64_decode($m[3], true) : rawurldecode($m[3]);
                if ($data === false || strlen($data) > $maxBytes) {
                    return null;
                }
            } else {
                if (Util::normalizeUrl($url) === null) {
                    return null;
                }
                $data = Http::get($url, $maxBytes, 'image/avif,image/webp,image/png,image/svg+xml,image/*;q=0.8,*/*;q=0.5')['body'];
            }
        } catch (FetchException) {
            return null;
        }
        return self::validateImage($data);
    }

    /** Vérifie le type réel (signature), nettoie les SVG et réduit les grandes images. */
    private static function validateImage(string $data): ?array
    {
        if (strlen($data) < 32) {
            return null;
        }
        $mime = Util::sniffImage($data) ?? '';
        $ext = self::MIME_EXT[$mime] ?? null;
        if ($ext === null) {
            return null;
        }
        if ($ext === 'svg') {
            // Refuse tout SVG actif (scripts, gestionnaires d'événements, contenu externe)
            if (preg_match('/<script|<foreignobject|\son[a-z]+\s*=|javascript:|<!entity|xlink:href\s*=\s*["\'](?!#)|href\s*=\s*["\'](?!#)/i', $data)) {
                return null;
            }
            return [$data, 'svg'];
        }
        if ($ext !== 'ico' && function_exists('imagecreatefromstring')) {
            $img = @imagecreatefromstring($data);
            if ($img === false) {
                return null; // pas une image décodable
            }
            $w = imagesx($img);
            $h = imagesy($img);
            if ($w > self::TARGET || $h > self::TARGET) {
                $ratio = min(self::TARGET / $w, self::TARGET / $h);
                $nw = max(1, (int) round($w * $ratio));
                $nh = max(1, (int) round($h * $ratio));
                $dst = imagecreatetruecolor($nw, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                ob_start();
                imagepng($dst, null, 9);
                $data = (string) ob_get_clean();
                $ext = 'png';
                imagedestroy($dst);
            }
            imagedestroy($img);
        }
        return [$data, $ext];
    }

    /** Avatar SVG : première lettre du domaine sur une couleur déterministe. */
    public static function avatar(string $domain): string
    {
        $name = preg_replace('/^www\./', '', $domain) ?? $domain;
        $letter = mb_strtoupper(mb_substr($name, 0, 1)) ?: '?';
        if (!preg_match('/^[\p{L}\p{N}]$/u', $letter)) {
            $letter = '#';
        }
        $hue = hexdec(substr(sha1($domain), 0, 4)) % 360;
        $letter = htmlspecialchars($letter, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="hsl($hue,55%,45%)"/><text x="32" y="43" font-family="Inter,Segoe UI,Helvetica,Arial,sans-serif" font-size="34" font-weight="600" fill="#fff" text-anchor="middle">$letter</text></svg>
SVG;
    }
}
