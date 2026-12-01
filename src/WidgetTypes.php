<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Registre des types de widgets.
 *
 * Pour ajouter un type de widget :
 *   1. ajouter une entrée dans TYPES ci-dessous (libellé + schéma des réglages) ;
 *   2. créer assets/js/widgets/<type>.js (voir les widgets existants).
 *
 * Schéma des réglages : nom => [type, ...options, défaut]
 *   ['enum', [valeurs], défaut] | ['bool', défaut] | ['int', min, max, défaut]
 *   ['string', longueurMax, défaut] | ['url', défaut]
 */
final class WidgetTypes
{
    public const TYPES = [
        'bookmarks' => [
            'label'    => 'Favoris',
            'title'    => 'Favoris',
            'color'    => '#4a6fa5',
            'settings' => [
                'display' => ['enum', ['list', 'grid'], 'list'],
            ],
        ],
        'notes' => [
            'label'    => 'Notes',
            'title'    => 'Notes',
            'color'    => '#c89b3c',
            'settings' => [
                'text' => ['string', 20000, ''],
            ],
        ],
        'rss' => [
            'label'    => 'Flux RSS',
            'title'    => 'Actualités',
            'color'    => '#c0504d',
            'settings' => [
                'url'       => ['url', ''],
                'count'     => ['int', 1, 30, 8],
                'show_date' => ['bool', true],
            ],
        ],
        'clock' => [
            'label'    => 'Horloge',
            'title'    => 'Horloge',
            'color'    => '#5b8a72',
            'settings' => [
                'format24'  => ['bool', true],
                'seconds'   => ['bool', false],
                'show_date' => ['bool', true],
                'timezone'  => ['string', 64, ''],
            ],
        ],
    ];

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /** Liste exposée au JavaScript (type => libellé, titre, couleur par défaut). */
    public static function forClient(): array
    {
        $out = [];
        foreach (self::TYPES as $type => $def) {
            $out[] = ['type' => $type, 'label' => $def['label'], 'title' => $def['title'], 'color' => $def['color']];
        }
        return $out;
    }

    public static function defaults(string $type): array
    {
        return self::sanitize($type, []);
    }

    /**
     * Valide les réglages selon le schéma du type. Les clés inconnues sont
     * ignorées ; les valeurs manquantes/invalides prennent la valeur de $base
     * puis la valeur par défaut.
     */
    public static function sanitize(string $type, array $input, array $base = []): array
    {
        $schema = self::TYPES[$type]['settings'] ?? [];
        $out = [];
        foreach ($schema as $key => $rule) {
            $default = $base[$key] ?? end($rule);
            $has = array_key_exists($key, $input);
            $v = $input[$key] ?? null;
            $out[$key] = match ($rule[0]) {
                'enum'   => $has && in_array($v, $rule[1], true) ? $v : $default,
                'bool'   => $has ? filter_var($v, FILTER_VALIDATE_BOOL) : (bool) $default,
                'int'    => $has ? Util::int($v, $rule[1], $rule[2], (int) $default) : (int) $default,
                'string' => $has ? self::text($v, $rule[1]) : (string) $default,
                'url'    => $has ? (($v === '' || $v === null) ? '' : (Util::normalizeUrl((string) $v) ?? (string) $default)) : (string) $default,
                default  => $default,
            };
        }
        return $out;
    }

    /** Texte multi-ligne (notes) : conserve les retours à la ligne. */
    private static function text(mixed $v, int $max): string
    {
        $s = is_scalar($v) ? (string) $v : '';
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        return mb_substr($s, 0, $max);
    }
}
