<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Conteneur minimal : configuration, chemins et accès aux services partagés.
 */
final class App
{
    private static array $config = [];
    private static ?Store $store = null;
    private static ?Store $favicons = null;

    /**
     * Protection Apache des dossiers de données (recréée si elle manque, par exemple
     * après une restauration partielle) : tout est interdit sauf les images.
     */
    private const HTACCESS_DENY = "# Généré par Self-hosted Startpage — ne pas supprimer\nRequire all denied\n";
    private const HTACCESS_IMAGES = <<<'HT'
# Généré par Self-hosted Startpage — ne pas supprimer
# Seules les images sont servies, en statique, avec un cache HTTP d'un an.
Options -Indexes
Require all denied
<FilesMatch "^[a-f0-9]+\.(png|ico|gif|jpg|webp|svg)$">
    Require all granted
</FilesMatch>
AddType image/x-icon .ico
AddType image/webp .webp
AddType image/svg+xml .svg
<IfModule mod_headers.c>
    Header set Cache-Control "public, max-age=31536000, immutable"
    Header set X-Content-Type-Options "nosniff"
    # Un SVG ouvert directement ne peut exécuter aucun script
    Header set Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; sandbox"
</IfModule>
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresDefault "access plus 1 year"
</IfModule>
HT;

    public static function init(array $config): void
    {
        self::$config = $config;
        $dirs = ['' => self::HTACCESS_DENY, '/favicons' => self::HTACCESS_IMAGES, '/backgrounds' => self::HTACCESS_IMAGES, '/cache' => self::HTACCESS_DENY];
        foreach ($dirs as $sub => $htaccess) {
            $dir = $config['data_dir'] . $sub;
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("Impossible de créer le dossier $dir (vérifiez les permissions).");
            }
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', $htaccess);
            }
        }
    }

    public static function config(string $key): mixed
    {
        return self::$config[$key] ?? null;
    }

    public static function path(string $sub = ''): string
    {
        return self::$config['data_dir'] . ($sub !== '' ? '/' . ltrim($sub, '/') : '');
    }

    /** Données principales : réglages, pages, widgets, liens (data/startme.php). */
    public static function store(): Store
    {
        if (self::$store === null) {
            self::$store = new Store(self::path('startme.php'), Repository::emptyDocument());
            if (!self::$store->exists()) {
                (new Repository(self::$store))->seed();
            }
        }
        return self::$store;
    }

    /** Index du cache de favicons : domaine => fichier, empreinte, source, date (data/favicons.php). */
    public static function favicons(): Store
    {
        return self::$favicons ??= new Store(self::path('favicons.php'));
    }

    /** Secret local (généré au premier lancement) utilisé pour le jeton CSRF. */
    public static function secret(): string
    {
        $file = self::path('secret.php');
        if (!is_file($file)) {
            file_put_contents($file, "<?php exit; ?>\n" . bin2hex(random_bytes(32)), LOCK_EX);
            @chmod($file, 0600);
        }
        $raw = (string) file_get_contents($file);
        return trim(substr($raw, (int) strpos($raw, "\n") + 1));
    }
}
