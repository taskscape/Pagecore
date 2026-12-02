<?php

require_once __DIR__ . '/path-policy.php';
require_once __DIR__ . '/statistics.php';

final class PagecoreSessionContext {
    public static function start(array $config, array $transport) {
        if (session_status() !== PHP_SESSION_NONE || PHP_SAPI === 'cli') { return; }
        $documentRoot = getenv('PAGECORE_DEVELOPMENT') === '1' ? '' : ($_SERVER['DOCUMENT_ROOT'] ?? '');
        if (!self::configureFileStorage($config, $documentRoot)) {
            error_log('Pagecore could not prepare private file-session storage. Check the permissions and PHP session settings for this site.');
        }
        session_name($config['session_name']);
        session_set_cookie_params(array(
            'lifetime' => 0, 'path' => '/', 'secure' => $transport['cookie_secure'],
            'httponly' => true, 'samesite' => 'Lax',
        ));
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_start();
        if (!empty($_SESSION['cms_auth'])) {
            $maxAge = self::authenticationLifetime($config);
            if (empty($_SESSION['cms_auth_at']) || time() - $_SESSION['cms_auth_at'] > $maxAge) {
                unset($_SESSION['cms_auth'], $_SESSION['cms_auth_at'], $_SESSION['cms_csrf']);
            }
        }
    }

    public static function configureFileStorage(array $config, string $documentRoot = ''): bool {
        if (ini_get('session.save_handler') !== 'files') { return true; }
        $retention = max(self::authenticationLifetime($config),
            empty($config['statistics_enabled']) ? 0 : PagecoreStatistics::TICKET_LIFETIME_SECONDS) + 1;
        if ((int) ini_get('session.gc_maxlifetime') < $retention
            && ini_set('session.gc_maxlifetime', (string) $retention) === false) {
            return false;
        }

        // PHP file GC ignores cookie names. A distinct private directory keeps
        // other sites and host sweeps of the shared save path from pruning it.
        $content = $config['content_dir'];
        $state = $config['login_rate_limit_dir'] ?? $content . '/.state';
        if ($documentRoot !== '') {
            $ancestor = $state;
            while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) { $ancestor = dirname($ancestor); }
            if (PagecorePathPolicy::isWithin($state, $documentRoot) || PagecorePathPolicy::isWithin($ancestor, $documentRoot)) {
                return false;
            }
        }
        if (!is_dir($state) && !@mkdir($state, 0700, true) && !is_dir($state)) { return false; }
        $site = hash('sha256', PagecorePathPolicy::normalize($content) . ':' . $config['session_name']);
        $relative = 'sessions-' . $site;
        $directory = PagecorePathPolicy::resolveWithin($state, $relative, false);
        if ($directory === null || is_link($state . '/' . $relative)
            || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || !is_writable($directory)) {
            return false;
        }
        if ((int) ini_get('session.gc_probability') === 0 && ini_set('session.gc_probability', '1') === false) {
            return false;
        }
        return ini_set('session.save_path', $directory) !== false;
    }

    private static function authenticationLifetime(array $config): int {
        return min($config['session_hours'], intdiv(PHP_INT_MAX - 1, 3600)) * 3600;
    }
}
