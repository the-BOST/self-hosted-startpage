<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Fonctions utilitaires : échappement, validation, normalisation.
 */
final class Util
{
    /** Échappement HTML pour toute sortie dans un template. */
    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** JSON sûr à injecter dans une balise <script>. */
    public static function jsonForScript(mixed $data): string
    {
        return json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Valide et normalise une URL http(s). Ajoute "https://" si aucun schéma.
     * Retourne null si l'URL est invalide ou utilise un autre schéma.
     */
    public static function normalizeUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || mb_strlen($url) > 2048 || preg_match('/[\x00-\x1F\x7F\s]/', $url)) {
            return null;
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            // "javascript:", "data:"… ne contiennent pas "//" : on refuse tout schéma explicite non http(s)
            if (preg_match('#^[a-z][a-z0-9+.-]*:(?!\d)#i', $url)) {
                return null;
            }
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower($parts['host']);
        if (!preg_match('/^(\[[0-9a-f:.]+\]|[\p{L}\p{N}._-]+)$/iu', $host)) {
            return null;
        }
        // Reconstruit l'URL avec le schéma en minuscules
        return $scheme . substr($url, strlen($parts['scheme']));
    }

    /** Domaine (hôte en minuscules, sans "www.") d'une URL valide. */
    public static function domain(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = trim($host, '[]');
        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    /** Couleur hexadécimale #rrggbb valide, sinon $default. */
    public static function color(?string $c, string $default): string
    {
        $c = strtolower(trim((string) $c));
        return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : $default;
    }

    /** Chaîne nettoyée, longueur limitée. */
    public static function str(mixed $s, int $max = 200): string
    {
        $s = is_scalar($s) ? (string) $s : '';
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        return mb_substr(trim($s), 0, $max);
    }

    public static function int(mixed $v, int $min, int $max, int $default): int
    {
        if (!is_numeric($v)) {
            return $default;
        }
        return max($min, min($max, (int) $v));
    }

    /** Convertit en UTF-8 un texte qui ne l'est pas (supposé ISO-8859-1 / Windows-1252). */
    public static function toUtf8(string $s): string
    {
        if (preg_match('//u', $s)) {
            return $s;
        }
        return preg_replace_callback('/[\x80-\xFF]/', static fn($m) => chr(0xC0 | (ord($m[0]) >> 6)) . chr(0x80 | (ord($m[0]) & 0x3F)), $s) ?? '';
    }

    /** Slug ASCII pour l'URL (?page=travail). */
    public static function slugify(string $s): string
    {
        static $map = [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
            'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a', 'Æ' => 'ae', 'Ç' => 'c',
            'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e', 'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'Ñ' => 'n', 'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o', 'Ø' => 'o', 'Œ' => 'oe',
            'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u', 'Ý' => 'y',
        ];
        $s = strtolower(strtr(trim($s), $map));
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        return $s !== '' ? substr($s, 0, 60) : 'page';
    }

    /**
     * Type réel d'une image d'après sa signature (« magic bytes »), sans dépendre
     * de l'extension fileinfo. Retourne null si ce n'est pas une image reconnue.
     */
    public static function sniffImage(string $data): ?string
    {
        $head = substr($data, 0, 16);
        return match (true) {
            str_starts_with($head, "\x89PNG\r\n\x1a\n")                         => 'image/png',
            str_starts_with($head, "\xFF\xD8\xFF")                              => 'image/jpeg',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a')  => 'image/gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP'    => 'image/webp',
            str_starts_with($head, "\x00\x00\x01\x00")                          => 'image/x-icon',
            (bool) preg_match('/^(\xEF\xBB\xBF)?\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*|<!DOCTYPE[^>]*>\s*)*<svg[\s>]/is', substr($data, 0, 4096)) => 'image/svg+xml',
            default => null,
        };
    }
}
