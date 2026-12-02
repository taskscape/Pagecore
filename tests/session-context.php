<?php

require dirname(__DIR__) . '/cms/modules/session-context.php';
require dirname(__DIR__) . '/cms/modules/statistics-integration.php';

function session_check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}

$root = sys_get_temp_dir() . '/pagecore-session-' . bin2hex(random_bytes(6));
mkdir($root . '/host', 0700, true);
$config = array('content_dir' => $root . '/content', 'login_rate_limit_dir' => $root . '/private-state',
    'session_name' => 'PAGECORE_SESSION_TEST', 'session_hours' => 8, 'statistics_enabled' => true);
$now = time();
try {
    ini_set('session.save_handler', 'files');
    ini_set('session.save_path', $root . '/host');
    ini_set('session.gc_maxlifetime', '1440');
    ini_set('session.gc_probability', '0');
    session_check(PagecoreSessionContext::configureFileStorage($config), 'Could not configure file-session storage.');
    $siteDirectory = session_save_path();
    $lifetime = (int) ini_get('session.gc_maxlifetime');
    session_check(PagecorePathPolicy::isWithin($siteDirectory, $config['login_rate_limit_dir'])
        && !PagecorePathPolicy::isWithin($siteDirectory, $root . '/host'), 'The site still shares the PHP host save path.');
    session_check($lifetime > PagecoreStatistics::TICKET_LIFETIME_SECONDS
        && (int) ini_get('session.gc_probability') > 0, 'The private site storage has no matching collection policy.');
    $anotherSite = $config;
    $anotherSite['content_dir'] = $root . '/other-content';
    session_check(PagecoreSessionContext::configureFileStorage($anotherSite) && session_save_path() !== $siteDirectory,
        'Separate sites sharing one state directory still share PHP GC.');
    $publicRoot = $root . '/host';
    $publicState = $publicRoot . '/public-state';
    $misconfiguredSite = array_replace($config, array('login_rate_limit_dir' => $publicState));
    session_check(!PagecoreSessionContext::configureFileStorage($misconfiguredSite, $publicRoot) && !file_exists($publicState),
        'Configuring a site tried to create session storage in its document root.');
    session_check(PagecoreSessionContext::configureFileStorage($config), 'Could not return to first site storage.');
    ini_set('session.gc_probability', '0');

    session_check(session_start(), 'Could not start the fixture session.');
    $id = session_id();
    $secret = bin2hex(random_bytes(32));
    $_SESSION['cms_auth'] = true;
    $_SESSION['cms_auth_at'] = $now - 1441;
    $_SESSION['cms_statistics_secret'] = $secret;
    session_write_close();
    $file = $siteDirectory . '/sess_' . $id;
    session_check(touch($file, $now - 1441), 'Could not age the fixture session.');

    $collect = static function (): void {
        session_id('');
        session_check(session_start(), 'Could not start a collecting session.');
        session_check(session_gc() !== false, 'Could not run deterministic session GC.');
        session_write_close();
        clearstatcache();
    };
    $collect();
    session_check(is_file($file), 'GC removed an administrator session before the configured lifetime.');
    session_id($id);
    session_check(session_start() && !empty($_SESSION['cms_auth']), 'Administrator state did not survive reload.');
    $payload = base64_encode(json_encode(array('issued' => $now - 1441), JSON_THROW_ON_ERROR));
    $ticket = $payload . '.' . hash_hmac('sha256', $payload, $secret);
    $storedSecret = $_SESSION['cms_statistics_secret'] ?? '';
    session_check(cms_statistics_read_ticket($ticket, $storedSecret, $now) !== null, 'A valid reader ticket lost its session secret.');
    session_check(cms_statistics_read_ticket($ticket, $storedSecret, $now - 1441 + PagecoreStatistics::TICKET_LIFETIME_SECONDS + 1) === null,
        'The ticket stayed valid after its explicit lifetime.');
    session_write_close();

    session_check(touch($file, $now - $lifetime - 5), 'Could not expire the fixture session.');
    $collect();
    session_check(!is_file($file), 'GC retained an expired session.');
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
echo "Session retention checks passed.\n";
