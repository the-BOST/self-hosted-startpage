<?php
/**
 * Self-hosted Startpage — page d'accueil.
 *
 * Fichier de lancement : rend la coquille HTML avec l'état complet injecté en JSON,
 * et sert aussi l'API JSON (index.php?action=...).
 * Aucun appel externe n'est fait ici (favicons en cache local), d'où un affichage quasi instantané.
 */
declare(strict_types=1);

use StartMe\App;
use StartMe\Csrf;
use StartMe\Repository;
use StartMe\Util;
use StartMe\WidgetTypes;

if (PHP_VERSION_ID < 80000) {
    http_response_code(500);
    exit('Self-hosted Startpage nécessite PHP 8.0 ou plus récent (version actuelle : ' . PHP_VERSION . ').');
}

try {
    require __DIR__ . '/src/bootstrap.php';

    // API JSON : index.php?action=... (même point d'entrée que la page)
    if (isset($_GET['action'])) {
        (new StartMe\Api())->handle();
        exit;
    }

    $repo = new Repository(App::store());
    $state = $repo->state();
} catch (\Throwable $e) {
    error_log('[startme] ' . $e);
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Erreur</title><body style="font-family:sans-serif;padding:2rem">'
        . '<h1>Self-hosted Startpage ne peut pas démarrer</h1><p>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p>Vérifiez que PHP peut écrire dans le dossier <code>data/</code> (à côté de index.php) : '
        . 'droits 755 ou 775 sur le dossier, propriétaire = utilisateur du serveur web.</p>';
    exit;
}

// Page active : ?page=slug, sinon la dernière consultée, sinon la première
$pages = $state['pages'];
$active = null;
$slug = isset($_GET['page']) ? (string) $_GET['page'] : '';
foreach ($pages as $p) {
    if (($slug !== '' && $p['slug'] === $slug) || ($slug === '' && $p['id'] === $state['settings']['last_page'])) {
        $active = $p;
        break;
    }
}
$active ??= $pages[0];

// Version des assets (cache-busting à chaque modification)
$v = static fn(string $f): string => $f . '?v=' . substr(md5((string) @filemtime(__DIR__ . '/' . $f)), 0, 8);

// Style initial calculé côté serveur pour éviter tout « flash » au chargement
$bodyStyle = sprintf(
    '--cols:%d;--w-alpha:%.2f;--w-blur:%dpx;--bg-dim:%.2f;',
    $active['columns'],
    $active['widget_opacity'] / 100,
    $active['widget_blur'],
    $active['bg_dim'] / 100
);
$bgStyle = $active['bg_type'] === 'image'
    ? sprintf("background-image:url('%s')", $active['bg_url'])
    : 'background-color:' . $active['bg_value'];

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self' https://search.brave.com");
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= Util::e(Csrf::token()) ?>">
    <meta name="color-scheme" content="light dark">
    <title><?= Util::e($active['title']) ?> · Start</title>
    <link rel="icon" href="assets/img/icon.svg" type="image/svg+xml">
    <link rel="preload" href="assets/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= Util::e($v('assets/css/app.css')) ?>">
</head>
<body class="theme-<?= Util::e($active['theme']) ?>" style="<?= Util::e($bodyStyle) ?>">
    <div id="bg" class="bg bg-<?= Util::e($active['bg_size']) ?>" style="<?= Util::e($bgStyle) ?>"></div>
    <div class="bg-dim"></div>

    <header class="topbar">
        <nav id="tabs" class="tabs" aria-label="Pages">
            <?php foreach ($pages as $p): ?>
                <a class="tab<?= $p['id'] === $active['id'] ? ' active' : '' ?>" href="?page=<?= Util::e(rawurlencode($p['slug'])) ?>"><?= Util::e($p['title']) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="edit-zone">
            <button type="button" id="settings-btn" class="tool-btn edit-only" title="Réglages de la page" aria-label="Réglages"></button>
            <button type="button" id="edit-btn" class="edit-btn">Edit</button>
        </div>
    </header>

    <div class="search-wrap">
        <form id="search-form" class="search" role="search" action="https://search.brave.com/search" method="get">
            <span class="search-icon" aria-hidden="true"></span>
            <input id="search" name="q" type="search" placeholder="Rechercher sur Brave…" autocomplete="off" spellcheck="false" autofocus aria-label="Rechercher">
        </form>
    </div>

    <main id="board" class="board" data-cols="<?= (int) $active['columns'] ?>" aria-live="polite"></main>

    <div id="toasts" class="toasts" aria-live="polite"></div>

    <noscript><p class="noscript">JavaScript est nécessaire pour afficher vos widgets.</p></noscript>

    <script type="application/json" id="initial-state"><?= Util::jsonForScript([
        'state'       => $state,
        'activePage'  => $active['id'],
        'widgetTypes' => WidgetTypes::forClient(),
    ]) ?></script>
    <script src="<?= Util::e($v('assets/js/vendor/Sortable.min.js')) ?>"></script>
    <script type="module" src="<?= Util::e($v('assets/js/app.js')) ?>"></script>
</body>
</html>
