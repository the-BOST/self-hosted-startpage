<?php
/**
 * Point d'entrée commun : chargement automatique des classes, configuration,
 * gestion des erreurs et initialisation de la base.
 */
declare(strict_types=1);

namespace StartMe;

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/compat.php';

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

App::init(require __DIR__ . '/config.php');
