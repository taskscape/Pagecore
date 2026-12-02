<?php
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$pagecoreDocumentRoot = dirname(__DIR__);
require_once $pagecoreDocumentRoot . '/cms/request-guard.php';
$path = pagecore_request_path($_SERVER['REQUEST_URI']);

if ($path === false || pagecore_request_is_denied(
    $_SERVER['REQUEST_URI'],
    array('/sample-site/config.php', '/sample-site/fixtures', '/sample-site/working-content'),
    array('/sample-site/working-uploads')
)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}

// Let physical sample PHP pages execute directly. Loading the CMS solely to
// inspect a title-derived route would otherwise make PHP's built-in server
// dispatch the same script after the engine has already bootstrapped.
if (preg_match('~^/sample-site/[^/]+\.php$~', $path)
    && pagecore_public_file($pagecoreDocumentRoot, $path) !== false) {
    return false;
}

if ($path === '/sample-site' || strncmp($path, '/sample-site/', 13) === 0) {
    // Page titles can create a friendly public URL without rewriting the site's
    // configuration file. Resolve that URL to the existing template route first.
    if (!defined('CMS_CONFIG_FILE')) {
        $routerConfig = getenv('PAGECORE_CONFIG');
        if (!$routerConfig && isset($_SERVER['PAGECORE_CONFIG'])) { $routerConfig = (string) $_SERVER['PAGECORE_CONFIG']; }
        define('CMS_CONFIG_FILE', $routerConfig ?: __DIR__ . '/config.php');
        unset($routerConfig);
    }
    require dirname(__DIR__) . '/cms/engine.php';
    $pageSource = cms_page_source_url($path);
    if ($pageSource !== null) { $path = $pageSource; }
}

if ($path === '/sample-site' || $path === '/sample-site/') {
    require __DIR__ . '/index.php';
    return true;
}

if ($path === '/sample-site/news' || $path === '/sample-site/news/') {
    require __DIR__ . '/news/index.php';
    return true;
}

if ($path === '/sample-site/showcase' || $path === '/sample-site/showcase/') {
    require __DIR__ . '/showcase.php';
    return true;
}

if ($path === '/sample-site/search' || $path === '/sample-site/search/') {
    require __DIR__ . '/search/index.php';
    return true;
}

if (preg_match('~^/sample-site/post/([a-z0-9-]+)/?$~', $path, $m)) {
    $_GET['slug'] = $m[1];
    require __DIR__ . '/post.php';
    return true;
}

if (is_string($uri) && preg_match('~^/sample-site/working-uploads/(.+)$~D', $uri, $match)) {
    // Mirror the production rewrite without re-decoding a literal percent in the filename.
    $_GET['path'] = rawurldecode($match[1]);
    require $pagecoreDocumentRoot . '/cms/media-file.php';
    return true;
}

if ($path === '/sample-site/search-index.json' || $path === '/sample-site/sitemap.xml') {
    $config = require __DIR__ . '/config.php';
    $file = pagecore_public_file($config['generated_dir'], basename($path));
    if ($file !== false) {
        header('Content-Type: ' . (substr($path, -5) === '.json' ? 'application/json' : 'application/xml') . '; charset=UTF-8');
        readfile($file);
        return true;
    }
    http_response_code(404); echo 'Not found'; return true;
}

$file = pagecore_public_file($pagecoreDocumentRoot, $path);
if ($file !== false) {
    return false;
}

http_response_code(404);
echo 'Not found';
return true;
