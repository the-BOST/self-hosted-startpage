<?php
/**
 * Configuration de l'application.
 * Les chemins sont absolus et dérivés de l'emplacement du projet.
 */
declare(strict_types=1);

return [
    // Dossier de données (fichiers JSON, favicons, fonds). Les .php commencent par « exit » : illisibles en HTTP.
    'data_dir'        => dirname(__DIR__) . '/data',

    // Récupération distante (favicons, RSS, fonds par URL)
    'http_timeout'    => 5,            // secondes (connexion + transfert)
    'http_max_redirects' => 5,
    'http_driver'     => 'auto',       // auto (curl si disponible) | curl | stream
    'user_agent'      => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',

    // Protection SSRF : laisser à false. Passer à true UNIQUEMENT si vous voulez
    // récupérer les favicons de services de votre réseau local (Proxmox, NAS...).
    'allow_private_fetch' => false,

    // Favicons
    'favicon_max_age' => 7 * 86400,    // rafraîchissement si plus vieux que 7 jours
    'favicon_max_bytes' => 1024 * 1024,

    // RSS
    'rss_ttl'         => 30 * 60,      // 30 minutes
    'rss_max_bytes'   => 3 * 1024 * 1024,

    // Images de fond
    'bg_max_bytes'    => 10 * 1024 * 1024,
];
