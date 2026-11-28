<?php
declare(strict_types=1);

// Die Rewrite-Regel für .../monitor/ landet hier, damit die Weiterleitung nur den Pfad schickt.
require_once __DIR__ . '/src/monitor_redirect.php';

$target = monitor_redirect_target((string)($_SERVER['REQUEST_URI'] ?? ''));
if ($target === null) {
    http_response_code(404);
    exit;
}
header('Location: ' . $target, true, 308);
