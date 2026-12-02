<?php

require_once __DIR__ . '/engine.php';

$rel = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
$ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
$types = array(
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
    'pdf' => 'application/pdf',
);
if (!isset($types[$ext])) {
    http_response_code(404);
    exit;
}

$path = cms_media_path($rel, true);
if (!$path) {
    http_response_code(404);
    exit;
}

$filename = basename($path);
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . filesize($path));
if ($ext === 'pdf') {
    header('Content-Disposition: inline; filename="download.pdf"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header("Content-Security-Policy: sandbox; default-src 'none'; frame-ancestors 'self'");
} else {
    header('Content-Disposition: inline; filename*=UTF-8\'\'' . rawurlencode($filename));
    header("Content-Security-Policy: sandbox; default-src 'none'; frame-ancestors 'none'");
}
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');
readfile($path);
