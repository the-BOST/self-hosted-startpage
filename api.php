<?php
/**
 * API JSON interne : api.php?action=...
 * Voir src/Api.php pour la liste des actions.
 */
declare(strict_types=1);

try {
    require __DIR__ . '/src/bootstrap.php';
} catch (\Throwable $e) {
    error_log('[startme] ' . $e);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

(new StartMe\Api())->handle();
