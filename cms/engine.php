<?php
/**
 * CMS engine — the reusable, database-free editing layer.
 *
 * Install into any PHP site:
 *   1. copy the cms/ directory next to your document-root files
 *   2. adjust cms/config.php
 *   3. require __DIR__ . '/cms/engine.php';  in your bootstrap
 *   4. replace editable fragments with  <?= cms_editable('page/region') ?>
 *   5. (posts) call cms_posts('category') in listings and cms_post($slug)
 *      in a post template; emit cms_assets() before </body>
 *
 * Content lives in content/pages/<page>/<region>.md and
 * content/posts/<slug>.md — the engine never modifies PHP templates.
 *
 * PHP 8.3+; the supported-version policy is enforced before bootstrapping.
 */

if (defined('CMS_LOADED')) { return; }
define('CMS_LOADED', 1);

define('CMS_DIR', __DIR__);
require_once __DIR__ . '/runtime.php';
define('PAGECORE_VERSION', '2.59.0');
$cmsConfigFile = defined('CMS_CONFIG_FILE') ? CMS_CONFIG_FILE : getenv('PAGECORE_CONFIG');
// Shared hosts set these with `SetEnv` in .htaccess, which reaches getenv()
// under mod_php/CGI but only $_SERVER under PHP-FPM. Read both so one
// deployment recipe works across SAPIs.
if (!$cmsConfigFile && isset($_SERVER['PAGECORE_CONFIG'])) { $cmsConfigFile = (string) $_SERVER['PAGECORE_CONFIG']; }
if (!$cmsConfigFile) {
    // Direct CMS entry points bypass a site's shared bootstrap. In the standard
    // public/cms + sibling pagecore-private layout, discover the private config
    // first so those requests do not fatally require a deliberately absent
    // public cms/config.php. Explicit configuration sources still take priority.
    $privateConfigFile = dirname(__DIR__, 2) . '/pagecore-private/config.php';
    $cmsConfigFile = is_file($privateConfigFile) ? $privateConfigFile : __DIR__ . '/config.php';
}
// Deliberately getenv() only: the development switch must stay easy to turn
// off. $_SERVER keeps a startup snapshot that putenv() cannot clear, so
// honouring it here would let a stale value hold the engine in development.
$cmsDevelopment = getenv('PAGECORE_DEVELOPMENT') === '1';
// Boot diagnostics stay off so production responses never name configuration
// keys. Development implies them. PAGECORE_DISPLAY_ERRORS turns them on
// without skipping production validation, so a rejected production profile
// can be read on the page. SetEnv on PHP-FPM reaches only $_SERVER; this
// flag reads both. Unlike PAGECORE_DEVELOPMENT it is not a fail-open
// security switch — getenv() still wins when the variable is present, so
// tests can turn it off with putenv().
$cmsDisplayErrorsEnv = getenv('PAGECORE_DISPLAY_ERRORS');
$cmsDisplayErrors = $cmsDevelopment || $cmsDisplayErrorsEnv === '1'
    || ($cmsDisplayErrorsEnv === false && isset($_SERVER['PAGECORE_DISPLAY_ERRORS']) && $_SERVER['PAGECORE_DISPLAY_ERRORS'] === '1');
define('PAGECORE_DISPLAY_ERRORS', $cmsDisplayErrors);
if (PAGECORE_DISPLAY_ERRORS) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    ini_set('html_errors', '1');
    error_reporting(E_ALL);
}
require_once __DIR__ . '/config-schema.php';
require_once __DIR__ . '/modules/path-policy.php';
require_once __DIR__ . '/modules/session-context.php';
require_once __DIR__ . '/modules/content-policy.php';
require_once __DIR__ . '/modules/front-matter.php';
require_once __DIR__ . '/modules/routes.php';
require_once __DIR__ . '/modules/media-references.php';
require_once __DIR__ . '/modules/template-discovery.php';
require_once __DIR__ . '/modules/content-cache.php';
require_once __DIR__ . '/modules/json-policy.php';
require_once __DIR__ . '/modules/operational-boundary.php';
require_once __DIR__ . '/modules/time-policy.php';
require_once __DIR__ . '/modules/slug-policy.php';
require_once __DIR__ . '/modules/update-policy.php';
require_once __DIR__ . '/modules/update-state.php';
require_once __DIR__ . '/modules/statistics-integration.php';
list($cmsConfig, $cmsConfigErrors) = cms_validate_config(require $cmsConfigFile, !$cmsDevelopment);
if ($cmsConfigErrors) {
    error_log('Pagecore configuration invalid: ' . implode('; ', $cmsConfigErrors));
    // The reasons name configuration keys, so they stay out of the response
    // unless diagnostics were explicitly enabled for this deployment.
    throw new RuntimeException('Pagecore configuration is invalid. ' . (PAGECORE_DISPLAY_ERRORS
        ? implode('; ', $cmsConfigErrors)
        : 'Check the server error log.'));
}
$GLOBALS['CMS_CONFIG'] = $cmsConfig;
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/transport.php';

/** True when a path is the root itself or is nested below it. */
function cms_path_within_root($path, $root) {
    return PagecorePathPolicy::isWithin($path, $root);
}

/** List security-sensitive storage paths that remain inside the document root. */
function cms_private_storage_violations($documentRoot, $configFile) {
    $violations = array();
    if (!$documentRoot) { return $violations; }
    foreach (array(
        'configuration' => $configFile,
        'content_dir' => cms_cfg('content_dir'),
        'backup_dir' => cms_cfg('backup_dir'),
        'uploads_dir' => cms_cfg('uploads_dir'),
        'login_rate_limit_dir' => cms_cfg('login_rate_limit_dir', cms_cfg('content_dir') . '/.state'),
    ) as $label => $path) {
        if (!$path || cms_path_within_root($path, $documentRoot)) { $violations[] = $label; }
    }
    return $violations;
}

// Demo/local servers opt in explicitly. Production fails closed until secrets,
// source Markdown, drafts, backups, and uploads are outside the public root.
if (cms_cfg('demo_credentials', false) === true && cms_cfg('development_only', false) !== true) {
    cms_audit_event('config.demo_credentials', 'failure', array('reason' => 'production_profile'));
    throw new RuntimeException('Demo credentials are allowed only in an explicitly development-only Pagecore configuration.');
}
if (cms_cfg('development_only', false) === true) {
    $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $loopback = PHP_SAPI === 'cli' || $remote === '127.0.0.1' || $remote === '::1';
    if (!$cmsDevelopment || !$loopback) {
        cms_audit_event('config.development_only', 'failure', array('reason' => 'unsafe_runtime'));
        throw new RuntimeException('This Pagecore configuration is development-only and requires an explicit loopback development runtime.');
    }
}
if (PHP_SAPI !== 'cli' && !$cmsDevelopment) {
    $storageViolations = cms_private_storage_violations(
        isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '',
        $cmsConfigFile
    );
    if ($storageViolations) {
        cms_audit_event('config.private_storage', 'failure', array('reason' => 'document_root_overlap'));
        throw new RuntimeException('Pagecore private storage must be outside DOCUMENT_ROOT: ' . implode(', ', $storageViolations));
    }
}

$cmsTransport = cms_transport_policy($_SERVER, $GLOBALS['CMS_CONFIG'], $cmsDevelopment);
if (PHP_SAPI !== 'cli' && $cmsTransport['reject']) {
    http_response_code(400);
    header('Cache-Control: no-store');
    echo 'HTTPS is required.';
    exit;
}
if (PHP_SAPI !== 'cli' && $cmsTransport['hsts']) {
    $hsts = 'max-age=' . $cmsTransport['hsts_max_age'];
    if ($cmsTransport['hsts_include_subdomains']) { $hsts .= '; includeSubDomains'; }
    header('Strict-Transport-Security: ' . $hsts);
}

function cms_csp_nonce() {
    if (empty($GLOBALS['CMS_CSP_NONCE'])) {
        $GLOBALS['CMS_CSP_NONCE'] = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
    return $GLOBALS['CMS_CSP_NONCE'];
}

function cms_send_security_headers() {
    if (PHP_SAPI === 'cli' || headers_sent()) { return; }
    $nonce = cms_csp_nonce();
    $policy = array(
        "default-src 'self'",
        "base-uri 'self'",
        "connect-src 'self'",
        "font-src 'self' https://fonts.gstatic.com data:",
        "form-action 'self'",
        "frame-ancestors 'none'",
        "frame-src 'none'",
        "img-src 'self' data: blob: https:",
        "object-src 'self'",
        "script-src 'self' 'nonce-$nonce'",
        "script-src-attr 'none'",
        "style-src 'self' https://fonts.googleapis.com 'nonce-$nonce'",
        "style-src-attr 'none'",
    );
    header('Content-Security-Policy: ' . implode('; ', $policy));
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('X-Request-ID: ' . cms_correlation_id());
}

cms_send_security_headers();

/* ---------------------------------------------------------------- session */
PagecoreSessionContext::start($GLOBALS['CMS_CONFIG'], $cmsTransport);

/* ----------------------------------------------------------------- config */
function cms_cfg($key, $default = null) {
    $c = $GLOBALS['CMS_CONFIG'];
    return array_key_exists($key, $c) ? $c[$key] : $default;
}

function cms_version() {
    return PAGECORE_VERSION;
}

/**
 * The build this installation actually runs: the textual version, the main
 * commit it was packaged from, and that commit's time. Releases carry
 * cms/build.json; a hand-copied install has no stamp and reports a null
 * commit, which blocks unattended updates but not the notice.
 */
function cms_build_identity() {
    if (isset($GLOBALS['CMS_BUILD_IDENTITY'])) { return $GLOBALS['CMS_BUILD_IDENTITY']; }
    $identity = null;
    $stamp = CMS_DIR . '/build.json';
    if (is_file($stamp)) {
        $decoded = PagecoreJsonPolicy::decodeObject((string) @file_get_contents($stamp));
        if ($decoded->ok) { $identity = PagecoreUpdatePolicy::normalizeBuild($decoded->value); }
    }
    // A stamp that disagrees with the engine constant describes a different
    // build than the one running, so it is discarded rather than trusted.
    if ($identity === null || $identity['version'] !== PAGECORE_VERSION) {
        $identity = PagecoreUpdatePolicy::unstampedBuild(PAGECORE_VERSION);
    }
    $GLOBALS['CMS_BUILD_IDENTITY'] = $identity;
    return $identity;
}

/**
 * Cache-busting token for versioned admin assets. Commit-level updates change
 * cms/assets/* without moving PAGECORE_VERSION, and .htaccess serves those
 * files as immutable for a year, so the token has to follow the build.
 */
function cms_build_id() {
    return PagecoreUpdatePolicy::buildId(cms_build_identity());
}

/** Private directory holding update state, the lock, and the maintenance flag. */
function cms_update_state_dir() {
    $configured = cms_cfg('update_state_dir');
    if (is_string($configured) && $configured !== '') { return rtrim($configured, '/\\'); }
    return rtrim(cms_cfg('login_rate_limit_dir', cms_cfg('content_dir') . '/.state'), '/\\');
}

/** True only during the brief directory swap an update performs. */
function cms_update_maintenance_active() {
    return PagecoreUpdateState::maintenanceActive(cms_update_state_dir());
}

/**
 * The cached update decision an admin screen renders. This reads state written
 * by cron or by the asynchronous refresh and performs no network I/O: a page
 * render must never depend on the update host being reachable.
 */
function cms_update_notice() {
    if (cms_cfg('update_channel', 'main') === 'off') { return null; }
    $state = PagecoreUpdateState::read(cms_update_state_dir());
    if ($state['decision'] !== 'available' || !is_array($state['latest'])) { return null; }
    return array(
        'version' => $state['latest']['version'],
        'identity' => PagecoreUpdatePolicy::describe($state['latest']),
        'url' => cms_admin_url('update.php'),
    );
}

/** True when the cached check is old enough for the admin panel to refresh it. */
function cms_update_check_due() {
    if (cms_cfg('update_channel', 'main') === 'off' || !cms_cfg('update_check_on_admin', true)) { return false; }
    $state = PagecoreUpdateState::read(cms_update_state_dir());
    return PagecoreUpdateState::isStale($state, (int) cms_cfg('update_check_ttl_seconds', 21600));
}

/**
 * Hold admin traffic while the engine directory is being replaced. Public
 * pages keep serving: content is untouched and served by loaded code.
 */
function cms_require_no_maintenance($json = false) {
    if (!cms_update_maintenance_active()) { return; }
    http_response_code(503);
    header('Retry-After: 15');
    header('Cache-Control: no-store');
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"Pagecore is installing an update. Try again in a few seconds."}';
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Pagecore is installing an update. Try again in a few seconds.\n";
    }
    exit;
}

function cms_is_logged_in() {
    return !empty($_SESSION['cms_auth']);
}

function cms_csrf_token() {
    return isset($_SESSION['cms_csrf']) ? $_SESSION['cms_csrf'] : '';
}

/* ------------------------------------------------------------- key safety */
/**
 * Validate a region key ("page/region", up to 3 segments) and resolve it to
 * an absolute path inside content/pages. Returns null for anything unsafe.
 */
function cms_region_path($key, $mustExist = false) {
    if (!preg_match('~^[a-z0-9-]+(/[a-z0-9-]+){0,2}$~', $key)) { return null; }
    return PagecorePathPolicy::resolveWithin(cms_cfg('content_dir'), 'pages/' . $key . '.md', $mustExist);
}

/** Validate a post slug and resolve to content/posts/<slug>.md. */
function cms_post_path($slug, $mustExist = false) {
    if (!PagecoreSlugPolicy::isLegacyContentSlug($slug)) { return null; }
    return PagecorePathPolicy::resolveWithin(cms_cfg('content_dir'), 'posts/' . $slug . '.md', $mustExist);
}

/* -------------------------------------------------------- atomic file I/O */
/** Return a stable optimistic-concurrency token for a file or a missing target. */
function cms_content_revision($path) {
    if ($path === null) { return null; }
    if (!is_file($path)) { return 'missing'; }
    $hash = @hash_file('sha256', $path);
    return $hash === false ? null : $hash;
}

function cms_site_url($path = '') { return PagecoreRoutes::join(cms_cfg('base_url', '/'), $path); }
function cms_admin_url($path = '') { return PagecoreRoutes::join(cms_cfg('cms_url', '/cms'), $path); }
function cms_asset_url($filename) {
    return cms_admin_url('assets/' . ltrim((string) $filename, '/')) . '?v=' . rawurlencode(cms_build_id());
}

/** Run a mutation while holding an advisory lock scoped to one logical resource. */
function cms_with_resource_lock($resource, callable $callback) {
    $dir = cms_cfg('content_dir') . '/.locks';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the content lock directory.');
    }
    $path = $dir . '/' . hash('sha256', (string) $resource) . '.lock';
    $handle = fopen($path, 'c+b');
    if ($handle === false) { throw new RuntimeException('Could not open a content lock.'); }
    try {
        if (!flock($handle, LOCK_EX)) { throw new RuntimeException('Could not acquire a content lock.'); }
        return $callback();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Write atomically while retaining a complete recoverable target on Windows failures. */
function cms_atomic_write($path, $data, ?int $mode = null) {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { return false; }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $handle = fopen($tmp, 'xb');
    if ($handle === false) { return false; }
    try {
        try {
            if ($mode !== null && DIRECTORY_SEPARATOR !== '\\' && !chmod($tmp, $mode)) { return false; }
            $written = fwrite($handle, $data);
            if ($written === false || $written !== strlen($data) || !fflush($handle)) { return false; }
            if (function_exists('fsync')) { @fsync($handle); }
        } finally {
            fclose($handle);
        }
        if (!empty($GLOBALS['PAGECORE_WRITE_FAILURES']) && is_array($GLOBALS['PAGECORE_WRITE_FAILURES'])) {
            $match = array_search(basename($path), $GLOBALS['PAGECORE_WRITE_FAILURES'], true);
            if ($match !== false) {
                unset($GLOBALS['PAGECORE_WRITE_FAILURES'][$match]);
                return false;
            }
        }
        $existing = is_file($path);
        if (empty($GLOBALS['PAGECORE_FORCE_RECOVERABLE_REPLACE']) && ($existing ? @rename($tmp, $path) : rename($tmp, $path))) { return true; }
        if (!$existing) { return false; }

        // Windows cannot always replace an existing target with rename().
        // Keep a complete backup until the new file is known to be in place.
        $recovery = $path . '.replace-' . bin2hex(random_bytes(4)) . '.bak';
        if (!copy($path, $recovery)) { return false; }
        if (($GLOBALS['PAGECORE_ATOMIC_WRITE_FAILURE'] ?? '') === 'after-recovery') { return false; }
        if (!unlink($path)) { return false; }
        try {
            if (rename($tmp, $path)) {
                PagecoreOperationalBoundary::delete($recovery, 'atomic.recovery_remove');
                return true;
            }
            return false;
        } finally {
            // Retain the recovery copy if a failing filesystem prevents restoration.
            if (!is_file($path)) { @rename($recovery, $path); }
        }
    } finally {
        PagecoreOperationalBoundary::delete($tmp, 'atomic.cleanup');
    }
}

/** Capture complete file values so a multi-file mutation can be rolled back. */
function cms_file_snapshot(array $paths) {
    $snapshot = array();
    foreach (array_unique($paths) as $path) {
        $exists = is_file($path);
        $data = $exists ? file_get_contents($path) : null;
        if ($exists && $data === false) { return null; }
        $snapshot[$path] = array('exists' => $exists, 'data' => $data);
    }
    return $snapshot;
}

/** Restore a snapshot; return false if any file cannot be restored completely. */
function cms_restore_file_snapshot(array $snapshot) {
    $ok = true;
    foreach ($snapshot as $path => $state) {
        try {
            if ($state['exists']) {
                if (is_file($path) && @file_get_contents($path) === $state['data']) { continue; }
                if (!cms_atomic_write($path, $state['data'])) { $ok = false; }
            } elseif (is_file($path) && !PagecoreOperationalBoundary::delete($path, 'snapshot.restore.delete', false)->ok) {
                $ok = false;
            }
        } catch (Throwable $error) {
            error_log('CMS: could not restore ' . basename($path) . ': ' . $error->getMessage());
            $ok = false;
        }
    }
    return $ok;
}

/** Back up captured bytes before changing the source. */
function cms_backup($relKey, $data) {
    $bdir = cms_cfg('backup_dir') . '/' . dirname($relKey);
    $name = basename($relKey) . '.' . PagecoreTimePolicy::now(cms_cfg('timezone', 'UTC'))->format('Ymd-His') . '.' . bin2hex(random_bytes(8)) . '.md';
    $backup = $bdir . '/' . $name;
    return cms_atomic_write($backup, $data) ? $backup : false;
}

/** Prune only after commit, keeping the backup created by the operation. */
function cms_prune_backups($relKey, $backup) {
    $keep = (int) cms_cfg('backup_keep', 20);
    $files = glob(dirname($backup) . '/' . basename($relKey) . '.*.md');
    if ($files && count($files) > $keep) {
        sort($files); // timestamped names sort chronologically
        $candidates = array_values(array_diff($files, array($backup)));
        foreach (array_slice($candidates, 0, count($files) - $keep) as $old) {
            PagecoreOperationalBoundary::delete($old, 'backup.prune');
        }
    }
}

function cms_target_rel_key($kind, $id) {
    return $kind === 'post' ? 'posts/' . $id : 'pages/' . $id;
}

function cms_draft_region_path($key, $mustExist = false) {
    if (!preg_match('~^[a-z0-9-]+(/[a-z0-9-]+){0,2}$~', $key)) { return null; }
    return PagecorePathPolicy::resolveWithin(cms_cfg('content_dir'), '.drafts/pages/' . $key . '.md', $mustExist);
}

function cms_draft_post_path($slug, $mustExist = false) {
    if (!preg_match('~^[a-z0-9-]+$~', $slug)) { return null; }
    return PagecorePathPolicy::resolveWithin(cms_cfg('content_dir'), '.drafts/posts/' . $slug . '.md', $mustExist);
}

function cms_draft_path($kind, $id, $mustExist = false) {
    return $kind === 'post'
        ? cms_draft_post_path($id, $mustExist)
        : cms_draft_region_path($id, $mustExist);
}

/** The configured public page that owns an editable region, if any. */
function cms_page_definition($key) {
    foreach (cms_cfg('search_pages', array()) as $url => $definition) {
        if (isset($definition[2]) && (string) $definition[2] === (string) $key) {
            return array('source_url' => (string) $url, 'definition' => $definition);
        }
    }
    return null;
}

/** Read page front matter while falling back to its configured title. */
function cms_page_meta($key, $path = null) {
    $definition = cms_page_definition($key);
    if ($definition === null) { return array(); }
    if ($path === null) { $path = cms_region_path($key, false); }
    $meta = array();
    if ($path && is_file($path)) { list($meta, ) = cms_parse_front_matter(file_get_contents($path)); }
    if (empty($meta['title'])) {
        $meta['title'] = isset($definition['definition'][0]) ? (string) $definition['definition'][0] : $definition['source_url'];
    }
    return $meta;
}

/** The current public URL for a configured page, including its saved title-derived URL. */
function cms_page_url($key, $fallback = '', ?array $routes = null) {
    $definition = cms_page_definition($key);
    if ($definition === null) { return $fallback; }
    $meta = $routes['meta'][$key] ?? cms_page_meta($key);
    if (!empty($meta['url']) && cms_page_route_available($key, $meta['url'], $routes)) { return $meta['url']; }
    return $definition['source_url'];
}

function cms_same_site_route_key(string $url): ?string {
    $site = PagecoreRoutes::origin(cms_cfg('site_url', ''));
    $absolute = cms_absolute_url($url);
    return $site !== null && PagecoreRoutes::origin($absolute) === $site
        ? PagecoreRoutes::routeKey($absolute) : null;
}

/** Read the page routes once for callers that compare or render several of them. */
function cms_page_route_reservations(): array {
    $fixed = cms_cfg('sitemap_extra_routes', array());
    foreach (cms_cfg('categories', array()) as $category) { $fixed[] = $category[1]; }
    $sources = $aliases = $meta = array();
    foreach (cms_cfg('search_pages', array()) as $source => $page) {
        $key = $page[2] ?? '';
        if ($key === '') {
            $fixed[] = $source;
            continue;
        }
        $sourceRoute = cms_same_site_route_key($source);
        if ($sourceRoute !== null) { $sources[$sourceRoute][$key] = true; }
        $meta[$key] ??= cms_page_meta($key);
        $alias = $meta[$key]['url'] ?? '';
        if (PagecoreRoutes::isLocalRoute($alias) && strpbrk($alias, '?#') === false) {
            $aliasRoute = cms_same_site_route_key($alias);
            if ($aliasRoute !== null) { $aliases[$aliasRoute][$key] = true; }
        }
    }
    $fixedRoutes = array();
    foreach ($fixed as $reserved) {
        $route = cms_same_site_route_key($reserved);
        if ($route !== null) { $fixedRoutes[$route] = true; }
    }
    return array('fixed' => $fixedRoutes, 'sources' => $sources, 'aliases' => $aliases, 'meta' => $meta);
}

/** Source routes, public features, and page aliases share the same URL space. */
function cms_page_route_available($key, string $url, ?array $routes = null): bool {
    if (!PagecoreRoutes::isLocalRoute($url) || strpbrk($url, '?#') !== false) { return false; }
    $route = cms_same_site_route_key($url);
    if ($route === null) { return false; }
    $routes ??= cms_page_route_reservations();
    $owners = array($key => true);
    if (isset($routes['fixed'][$route])
        || array_diff_key($routes['sources'][$route] ?? array(), $owners)
        || array_diff_key($routes['aliases'][$route] ?? array(), $owners)) { return false; }
    $admin = cms_same_site_route_key(cms_admin_url());
    if ($admin !== null && ($route === $admin || str_starts_with($route, rtrim($admin, '/') . '/'))) { return false; }
    $pattern = cms_same_site_route_key(cms_post_url('{slug}'));
    if ($pattern !== null && str_contains($pattern, '{slug}')
        && preg_match('~^' . str_replace('\{slug\}', '[a-z0-9-]+', preg_quote($pattern, '~')) . '$~D', $route)) { return false; }
    if (isset($routes['sources'][$route][$key])) { return true; }
    $base = cms_same_site_route_key(cms_site_url());
    $prefix = $base === null ? '' : rtrim($base, '/') . '/';
    if ($prefix !== '' && str_starts_with($route, $prefix)) {
        $relative = substr($route, strlen($prefix));
        $root = rtrim(cms_cfg('site_root'), '/\\') . '/';
        if ($relative !== '' && file_exists($root . $relative)) { return false; }
    }
    return true;
}

/** Build a readable, local page URL from a new page title. */
function cms_page_url_for_title($key, $title) {
    $definition = cms_page_definition($key);
    if ($definition === null) { return ''; }
    $base = cms_post_slug_base($title);
    $routes = cms_page_route_reservations();
    for ($number = 1; $number <= 1000; $number++) {
        $candidate = cms_site_url(PagecoreSlugPolicy::contentCandidate($base, $number) . '/');
        if (cms_page_route_available($key, $candidate, $routes)) { return $candidate; }
    }
    return $definition['source_url'];
}

/** Resolve a title-derived page URL back to the configured template route. */
function cms_page_source_url($url) {
    $requested = cms_same_site_route_key($url);
    if ($requested === null) { return null; }
    $routes = cms_page_route_reservations();
    foreach (cms_cfg('search_pages', array()) as $sourceUrl => $definition) {
        $key = isset($definition[2]) ? (string) $definition[2] : '';
        if ($key !== '' && cms_same_site_route_key(cms_page_url($key, (string) $sourceUrl, $routes)) === $requested) {
            return (string) $sourceUrl;
        }
    }
    return null;
}

function cms_remove_empty_dirs($dir, $stop) {
    $dir = rtrim($dir, '/\\');
    $stop = rtrim($stop, '/\\');
    while ($dir !== '' && str_replace('\\', '/', $dir) !== str_replace('\\', '/', $stop) && is_dir($dir)) {
        $inspection = PagecoreOperationalBoundary::directoryItems($dir, 'draft.directory.inspect');
        if (!$inspection->ok || count($inspection->value) > 2) { break; }
        if (!PagecoreOperationalBoundary::removeDirectory($dir, 'draft.directory.remove')->ok) { break; }
        $dir = dirname($dir);
    }
}

function cms_clear_draft($path) {
    if (!PagecoreOperationalBoundary::delete($path, 'draft.clear')->ok) { return false; }
    cms_remove_empty_dirs(dirname($path), cms_cfg('content_dir') . '/.drafts');
    return true;
}

function cms_revision_id($file) {
    return PagecorePathPolicy::relativeTo($file, cms_cfg('backup_dir'));
}

function cms_revision_path($id) {
    if (!preg_match('~^[A-Za-z0-9._/-]+\.md$~', (string) $id)) { return null; }
    if (strpos($id, '..') !== false) { return null; }
    return PagecorePathPolicy::resolveWithin(cms_cfg('backup_dir'), $id, true);
}

function cms_revision_belongs_to($id, $relKey) {
    $prefix = dirname($relKey);
    if ($prefix === '.' || $prefix === '') {
        $prefix = '';
    } else {
        $prefix .= '/';
    }
    $prefix .= basename($relKey) . '.';
    return strpos($id, $prefix) === 0 && substr($id, -3) === '.md';
}

function cms_revision_label($file, $relKey) {
    $name = basename($file);
    $pattern = '~^' . preg_quote(basename($relKey), '~') . '\.(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.[a-f0-9]+\.md$~';
    if (preg_match($pattern, $name, $m)) {
        return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':' . $m[6];
    }
    return PagecoreTimePolicy::formatEpoch(filemtime($file), 'Y-m-d H:i:s', cms_cfg('timezone', 'UTC'));
}

function cms_revisions($relKey) {
    $dir = cms_cfg('backup_dir') . '/' . dirname($relKey);
    $files = glob($dir . '/' . basename($relKey) . '.*.md');
    if (!$files) { return array(); }
    rsort($files, SORT_STRING);
    $out = array();
    foreach ($files as $file) {
        $id = cms_revision_id($file);
        if ($id === null) { continue; }
        $out[] = array(
            'id'      => $id,
            'label'   => cms_revision_label($file, $relKey),
            'size'    => filesize($file),
            'modified'=> filemtime($file),
        );
    }
    return $out;
}

/* --------------------------------------------------------------- media */
function cms_media_exts() {
    $configured = array_map('strtolower', cms_cfg('allowed_ext', array('jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf')));
    // SVG is active XML and is never accepted as an editor-managed upload.
    return array_values(array_diff($configured, array('svg')));
}

function cms_media_is_valid_rel($rel) {
    $rel = str_replace('\\', '/', (string) $rel);
    if (!preg_match('//u', $rel) || preg_match('~[\x00-\x1f\x7f<>:"|?*]~', $rel)) { return false; }
    foreach (explode('/', $rel) as $segment) {
        if ($segment === '' || rtrim($segment, ' .') !== $segment) { return false; }
    }
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    return in_array($ext, cms_media_exts(), true);
}

function cms_media_path($rel, $mustExist = true) {
    if (!cms_media_is_valid_rel($rel)) { return null; }
    $path = PagecorePathPolicy::resolveLiteralWithin(cms_cfg('uploads_dir'), str_replace('\\', '/', $rel), $mustExist);
    return $mustExist && $path !== null && !is_file($path) ? null : $path;
}

function cms_media_rel_from_path($path) {
    return PagecorePathPolicy::relativeTo($path, cms_cfg('uploads_dir'));
}

function cms_media_url($rel) {
    return cms_admin_url('media-file.php') . '?path=' . rawurlencode(str_replace('\\', '/', $rel));
}

/** Read a positive integer resource limit and fall back safely on invalid configuration. */
function cms_limit($key, $default) {
    $value = (int) cms_cfg($key, $default);
    return $value > 0 ? $value : (int) $default;
}

/** Measure a directory without following symlinks, stopping once either quota is exceeded. */
function cms_directory_usage($root, $byteLimit = PHP_INT_MAX, $fileLimit = PHP_INT_MAX) {
    $usage = array('bytes' => 0, 'files' => 0, 'exceeded' => false);
    if (!is_dir($root)) { return $usage; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $file) {
        if (!$file->isFile() || $file->isLink()) { continue; }
        $usage['files']++;
        $usage['bytes'] += max(0, (int) $file->getSize());
        if ($usage['bytes'] > $byteLimit || $usage['files'] > $fileLimit) {
            $usage['exceeded'] = true;
            break;
        }
    }
    return $usage;
}

function cms_media_kind($rel) {
    return strtolower(pathinfo($rel, PATHINFO_EXTENSION)) === 'pdf' ? 'pdf' : 'image';
}

function cms_media_meta_path($path) {
    return $path . '.meta.json';
}

function cms_media_read_meta($path) {
    $metaPath = cms_media_meta_path($path);
    if (!is_file($metaPath)) { return array('alt' => '', 'caption' => ''); }
    $decoded = PagecoreJsonPolicy::decodeObject((string) file_get_contents($metaPath));
    if (!$decoded->ok) { return array('alt' => '', 'caption' => ''); }
    $data = $decoded->value;
    return array(
        'alt' => isset($data['alt']) && is_scalar($data['alt']) ? (string) $data['alt'] : '',
        'caption' => isset($data['caption']) && is_scalar($data['caption']) ? (string) $data['caption'] : '',
    );
}

function cms_media_write_meta($path, array $meta) {
    $data = array(
        'alt' => str_replace(array("\r", "\n"), ' ', isset($meta['alt']) ? (string) $meta['alt'] : ''),
        'caption' => str_replace(array("\r", "\n"), ' ', isset($meta['caption']) ? (string) $meta['caption'] : ''),
    );
    try { $json = PagecoreJsonPolicy::encodeStrict($data, true); }
    catch (Throwable $error) { return false; }
    return cms_atomic_write(cms_media_meta_path($path), $json . "\n");
}

function cms_media_markdown(array $asset) {
    $label = $asset['meta']['caption'] !== '' ? $asset['meta']['caption'] : $asset['filename_base'];
    if ($asset['kind'] === 'pdf') {
        return PagecoreMarkdown::pdfDirective($asset['url'], $label);
    }
    $alt = $asset['meta']['alt'] !== '' ? $asset['meta']['alt'] : $asset['filename_base'];
    $caption = $asset['meta']['caption'] !== '' ? ' "' . str_replace('"', '', $asset['meta']['caption']) . '"' : '';
    return '![' . str_replace(array('[', ']'), '', $alt) . '](' . $asset['url'] . $caption . ')';
}

function cms_media_asset($rel) {
    $path = cms_media_path($rel, true);
    if (!$path) { return null; }
    $rel = str_replace('\\', '/', $rel);
    $meta = cms_media_read_meta($path);
    $asset = array(
        'rel' => $rel,
        'url' => cms_media_url($rel),
        'kind' => cms_media_kind($rel),
        'filename' => basename($rel),
        'filename_base' => pathinfo($rel, PATHINFO_FILENAME),
        'size' => filesize($path),
        'modified' => filemtime($path),
        'meta' => $meta,
        'revision' => cms_content_revision($path),
        'meta_revision' => cms_content_revision(cms_media_meta_path($path)),
    );
    if ($asset['kind'] === 'image') {
        $size = @getimagesize($path);
        if ($size) {
            $asset['width'] = $size[0];
            $asset['height'] = $size[1];
        }
    }
    $asset['markdown'] = cms_media_markdown($asset);
    return $asset;
}

function cms_media_assets_page($query = '', $page = 1, $perPage = null) {
    $base = cms_cfg('uploads_dir');
    $perPage = max(1, min(cms_limit('max_media_page_size', 50), (int) ($perPage ?: cms_limit('media_page_size', 24))));
    $page = max(1, (int) $page);
    if (!is_dir($base)) {
        return array('items' => array(), 'page' => 1, 'per_page' => $perPage, 'total' => 0, 'pages' => 1, 'truncated' => false);
    }
    $query = strtolower(trim((string) $query));
    $files = array();
    $scanLimit = cms_limit('max_inventory_items', 5000);
    $seen = 0;
    $truncated = false;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) { continue; }
        $rel = cms_media_rel_from_path($file->getPathname());
        if ($rel === null || !cms_media_is_valid_rel($rel)) { continue; }
        $seen++;
        if ($seen > $scanLimit) { $truncated = true; break; }
        $asset = cms_media_asset($rel);
        if (!$asset) { continue; }
        $haystack = strtolower($asset['rel'] . ' ' . $asset['meta']['alt'] . ' ' . $asset['meta']['caption']);
        if ($query !== '' && strpos($haystack, $query) === false) { continue; }
        $files[] = $asset;
    }
    usort($files, function ($a, $b) {
        $c = $b['modified'] - $a['modified'];
        return $c !== 0 ? $c : strcmp($a['rel'], $b['rel']);
    });
    $total = count($files);
    $pages = max(1, (int) ceil($total / $perPage));
    if ($page > $pages) { $page = $pages; }
    return array(
        'items' => array_slice($files, ($page - 1) * $perPage, $perPage),
        'page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'pages' => $pages,
        'truncated' => $truncated,
    );
}

/** Compatibility facade for callers that only need the first bounded media page. */
function cms_media_assets($query = '') {
    $result = cms_media_assets_page($query, 1);
    return $result['items'];
}

function cms_media_url_aliases(array $urls): array {
    $absolute = array_map('cms_absolute_url', $urls);
    return array_values(array_unique(array_merge($urls, $absolute,
        array_map(static fn ($value) => preg_replace('~^https?:~i', '', $value), $absolute))));
}

/** Use the public documents that render this post or region as its URL base. */
function cms_media_document_urls(?string $relativeKey, string $markdown): array {
    if ($relativeKey !== null && str_starts_with($relativeKey, 'posts/')) {
        return array(cms_absolute_url(cms_post_url(substr($relativeKey, strlen('posts/')))));
    }
    $urls = array();
    if ($relativeKey !== null && str_starts_with($relativeKey, 'pages/')) {
        $key = substr($relativeKey, strlen('pages/'));
        $page = cms_page_definition($key);
        if ($page !== null) {
            $urls[] = $page['source_url'];
            $meta = PagecoreFrontMatter::parse($markdown)['meta'];
            if (PagecoreRoutes::isLocalRoute($meta['url'] ?? null)) { $urls[] = $meta['url']; }
        } else {
            foreach (cms_cfg('search_pages', array()) as $source => $definition) {
                $owner = $definition[2] ?? '';
                if ($owner !== '' && dirname($owner) === dirname($key)) {
                    $urls[] = $source;
                    $alias = cms_page_meta($owner)['url'] ?? null;
                    if (PagecoreRoutes::isLocalRoute($alias)) { $urls[] = $alias; }
                }
            }
        }
    }
    return array_map('cms_absolute_url', array_unique($urls ?: array(cms_site_url())));
}

/** Resolve the rendered references to the upload paths they depend on. */
function cms_managed_media_paths(array $urls, array $documentUrls = array()): array {
    if (!$urls) { return array(); }
    $site = cms_absolute_url(cms_site_url());
    $identify = static fn ($url) => PagecoreMediaReferences::identity($url, $site);
    $endpoint = cms_admin_url('media-file.php') . '?path=';
    $prefixes = array_fill_keys(array_map($identify, cms_media_url_aliases(array($endpoint))), true);
    $legacy = cms_cfg('uploads_url', '');
    if ($legacy !== '' && !str_contains($legacy, '?')) {
        $aliases = cms_media_url_aliases(array(rtrim($legacy, '/') . '/'));
        $prefixes += array_fill_keys(array_map($identify, $aliases), false);
    }
    $paths = array();
    foreach ($urls as $url) {
        foreach ($documentUrls ?: array($site) as $documentUrl) {
            $identity = PagecoreMediaReferences::identity($url, $documentUrl);
            foreach ($prefixes as $prefix => $encoded) {
                if (!str_starts_with($identity, $prefix)) { continue; }
                $rel = substr($identity, strlen($prefix));
                if ($encoded) { $rel = rawurldecode($rel); }
                $rel = str_replace('\\', '/', $rel);
                if (cms_media_is_valid_rel($rel)) { $paths[cms_media_reference_key($rel)] = $rel; }
                break;
            }
        }
    }
    return $paths;
}

function cms_media_reference_key(string $rel): string {
    $rel = str_replace('\\', '/', $rel);
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($rel) : $rel;
}

function cms_media_reference_impacts($url, $rel = '') {
    $needles = array($url);
    if ($rel !== '' && cms_cfg('uploads_url', '') !== '') {
        $needles[] = rtrim(cms_cfg('uploads_url'), '/') . '/' . str_replace('%2F', '/', rawurlencode(str_replace('\\', '/', $rel)));
    }
    $needles = cms_media_url_aliases($needles);
    $identities = array_map(PagecoreMediaReferences::identity(...), $needles);
    $relKey = $rel !== '' ? cms_media_reference_key($rel) : null;
    $referencesAsset = static function (array $urls, array $documentUrls = array()) use ($identities, $relKey): bool {
        return ($relKey !== null && isset(cms_managed_media_paths($urls, $documentUrls)[$relKey]))
            || (bool) array_intersect($identities, array_map(PagecoreMediaReferences::identity(...), $urls));
    };
    $impacts = array();
    foreach (cms_cfg('static_media_references', array()) as $reference) {
        if ($referencesAsset(array($reference))) {
            $impacts[] = array('type' => 'static', 'source' => 'configuration');
        }
    }
    $content = cms_cfg('content_dir');
    $roots = array(
        array($content . '/pages', $content, 'content'),
        array($content . '/posts', $content, 'content'),
        array($content . '/.drafts', $content, 'content'),
        array(cms_cfg('backup_dir'), cms_cfg('backup_dir'), 'revision'),
    );
    foreach ($roots as [$root, $base, $type]) {
        if (!is_dir($root)) { continue; }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'md') { continue; }
            $markdown = @file_get_contents($file->getPathname());
            $urls = $markdown === false ? array() : PagecoreMediaReferences::urls($markdown);
            if ($markdown !== false && !$urls) { continue; }
            $relative = PagecorePathPolicy::relativeTo($file->getPathname(), $base);
            $key = preg_match('~(?:^|/)((?:pages|posts)/[a-z0-9/-]+)(?:\.[^/]+)?\.md$~D', $relative ?? '', $matches)
                ? $matches[1] : null;
            if ($markdown === false || $referencesAsset($urls, cms_media_document_urls($key, $markdown))) {
                $impacts[] = array('type' => $markdown === false ? 'unreadable' : $type,
                    'source' => $relative !== null ? $relative : $file->getFilename());
            }
        }
    }
    return $impacts;
}

function cms_media_is_referenced($url, $rel = '') {
    return cms_media_reference_impacts($url, $rel) !== array();
}

/* ------------------------------------------------------------ front matter */
/** Parse "---\nkey: value\n---\nbody" into array(meta, body). */
function cms_parse_front_matter_detailed($raw) {
    return PagecoreFrontMatter::parse($raw, array_keys(cms_cfg('categories', array())));
}

function cms_parse_front_matter($raw) {
    $parsed = cms_parse_front_matter_detailed($raw);
    if ($parsed['diagnostics']) {
        error_log('Pagecore front matter: ' . implode(' ', $parsed['diagnostics']));
    }
    return array($parsed['meta'], $parsed['body']);
}

function cms_build_front_matter(array $meta, $body) {
    return PagecoreFrontMatter::build($meta, $body);
}

/* -------------------------------------------------------------- rendering */
function cms_parsedown() {
    static $pd = null;
    $pd ??= new PagecoreMarkdown();
    return $pd;
}

/**
 * Markdown -> HTML: PageCore Markdown, then post-processing:
 *  - markdown-born <img> wrapped in <figure class="wp-block-image">
 *  - tables get class="cms-table"
 */
function cms_render_markdown($md) {
    $html = cms_parsedown()->text((string) $md);

    // wrap paragraph-level markdown images in a <figure>
    $html = preg_replace(
        '~<p>(<img [^>]*>)</p>~',
        '<figure class="wp-block-image">$1</figure>',
        $html
    );

    // style hook for markdown tables
    $html = str_replace('<table>', '<table class="cms-table">', $html);

    return $html;
}

/* --------------------------------------------------------------- editable */
/**
 * Render an editable region. Anonymous visitors get the bare rendered
 * markdown; a logged-in editor gets it wrapped in a targetable element.
 */
function cms_editable($key, $tag = 'div') {
    $path = cms_region_path($key);
    $md = ($path && is_file($path)) ? file_get_contents($path) : '';
    if (cms_page_definition($key) !== null) { list(, $md) = cms_parse_front_matter($md); }
    $html = $md !== '' ? cms_render_markdown($md) : '';
    if (!cms_is_logged_in()) { return $html; }
    if ($html === '') {
        $html = '<p class="cms-empty">(empty content — click to edit)</p>';
    }
    $page = cms_page_definition($key) !== null ? ' data-cms-page="1"' : '';
    return '<' . $tag . ' class="cms-editable" data-cms-key="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '"' . $page . '>'
         . $html . '</' . $tag . '>';
}

/* ------------------------------------------------------------------ posts */
/** Long-form post date; localized when the site configures `date_months`. */
function cms_date_display($iso) {
    return PagecoreTimePolicy::displayDate($iso, cms_cfg('timezone', 'UTC'), cms_cfg('date_months', null));
}

/** Estimated reading time in whole minutes (~250 words/min, min 1). */
function cms_reading_minutes($md) {
    $n = preg_match_all('~\S+~u', (string) $md, $ignore);
    return (int) max(1, (int) ceil($n / 250));
}

function cms_excerpt_from($md, $words = 28) {
    $html = preg_replace('~<[^>]+>~', ' ', cms_render_markdown($md));
    $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('~\s+~u', ' ', $html));
    $parts = preg_split('~ ~u', $text);
    if (count($parts) <= $words) { return $text; }
    return implode(' ', array_slice($parts, 0, $words)) . '…';
}

/** Absolute path of the server-side posts index cache (never HTTP-served). */
function cms_posts_index_path() {
    return cms_cfg('content_dir') . '/posts-index.json';
}

function cms_posts_manifest_path() {
    return cms_cfg('content_dir') . '/.state/posts-manifest.json';
}

/**
 * Parse a front-matter `tags` value ("A, B, C") into a de-duplicated list of
 * array('slug' => ..., 'label' => ...). Labels are kept as authored; slugs are
 * derived with the same Polish-aware transliteration used for post slugs.
 */
function cms_parse_tags($value) {
    $out = array();
    $seen = array();
    foreach (preg_split('~\s*,\s*~u', (string) $value) ?: array() as $label) {
        $label = trim($label);
        if ($label === '') { continue; }
        $slug = cms_tag_slugify($label);
        if ($slug === '' || isset($seen[$slug])) { continue; }
        $seen[$slug] = true;
        $out[] = array('slug' => $slug, 'label' => $label);
    }
    return $out;
}

/** Slugify a tag label (Polish transliteration; no uniqueness/file check). */
function cms_tag_slugify($label) {
    return PagecoreSlugPolicy::tagSlug($label);
}

/**
 * Public URL for a post slug.
 *
 * A valid post_url contains {slug}. If a migrated config accidentally loses
 * that placeholder (for example, an unquoted PowerShell argument), append it
 * defensively so every listing link remains unique and usable.
 */
function cms_post_url($slug) {
    return PagecoreRoutes::post(cms_cfg('post_url', '/post/{slug}/'), $slug);
}

/** Convert a site-relative public URL to the absolute URL social crawlers need. */
function cms_absolute_url($url) {
    $url = trim((string) $url);
    if ($url === '' || preg_match('~^https?://~i', $url)) { return $url; }

    $site = rtrim((string) cms_cfg('site_url', ''), '/');
    if ($site === '') { return $url; }

    if (strpos($url, '//') === 0) {
        $scheme = parse_url($site, PHP_URL_SCHEME);
        return ($scheme ? $scheme : 'https') . ':' . $url;
    }

    if (isset($url[0]) && $url[0] === '/') {
        $scheme = parse_url($site, PHP_URL_SCHEME);
        $host = parse_url($site, PHP_URL_HOST);
        $port = parse_url($site, PHP_URL_PORT);
        if ($scheme && $host) {
            return $scheme . '://' . $host . ($port ? ':' . $port : '') . $url;
        }
    }

    return $site . '/' . ltrim($url, '/');
}

/** Category membership affects whether front matter can be indexed. */
function cms_posts_cache_context(): string {
    $keys = array_keys(cms_cfg('categories', array()));
    sort($keys, SORT_STRING);
    return hash('sha256', PAGECORE_VERSION . "\0" . implode("\0", $keys));
}

/** Build the post list and fingerprint the same bytes used to build it. */
function cms_scan_posts() {
    $list = array();
    $files = array();
    $postsDir = cms_cfg('content_dir') . '/posts';
    $paths = is_dir($postsDir) ? glob($postsDir . '/*.md', GLOB_ERR) : array();
    $complete = $paths !== false;
    $cats = cms_cfg('categories');
    foreach ($paths ?: array() as $file) {
        if (!is_file($file)) { continue; }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            $complete = false;
            continue;
        }
        $files[basename($file)] = hash('sha256', $raw);
        $slug = basename($file, '.md');
        $parsed = cms_parse_front_matter_detailed($raw);
        if ($parsed['diagnostics']) {
            error_log('Pagecore skipped malformed post metadata for ' . basename($file));
            continue;
        }
        $meta = $parsed['meta'];
        $body = $parsed['body'];
        if (!cms_post_status_is_public(isset($meta['status']) ? $meta['status'] : 'publish')) { continue; }
        $cat = isset($meta['category']) ? $meta['category'] : '';
        $list[] = array(
            'slug'           => $slug,
            'title'          => isset($meta['title']) ? $meta['title'] : $slug,
            'date'           => isset($meta['date']) ? $meta['date'] : '1970-01-01',
            'date_display'   => cms_date_display(isset($meta['date']) ? $meta['date'] : ''),
            'category'       => $cat,
            'category_label' => isset($cats[$cat]) ? $cats[$cat][0] : $cat,
            'excerpt'        => isset($meta['excerpt']) && $meta['excerpt'] !== ''
                                ? $meta['excerpt'] : cms_excerpt_from($body),
            'image'          => isset($meta['image']) ? $meta['image'] : '',
            'mins'           => cms_reading_minutes($body),
            'tags'           => cms_parse_tags(isset($meta['tags']) ? $meta['tags'] : ''),
            'url'            => cms_post_url($slug),
            'status'         => 'publish',
        );
    }
    usort($list, function ($a, $b) {
        $c = strcmp($b['date'], $a['date']);
        return $c !== 0 ? $c : strcmp($a['slug'], $b['slug']);
    });
    ksort($files, SORT_STRING);
    return array('posts' => $list, 'files' => $complete ? $files : null, 'context' => cms_posts_cache_context());
}

/** Publish a verified scan under the generated-indexes lock. */
function cms_write_posts_snapshot_locked(array $scan) {
    if ($scan['files'] === null || $scan['context'] !== cms_posts_cache_context()
        || $scan['files'] !== PagecoreContentCache::manifest(cms_cfg('content_dir') . '/posts')) {
        $reason = 'source_changed';
    } else {
        $json = PagecoreJsonPolicy::encodeSubstituting($scan['posts']);
        $manifest = PagecoreContentCache::manifestJson($scan['files'], $json, $scan['context']);
        if ($manifest === false) {
            $reason = 'manifest_encode_failed';
        } elseif (!cms_atomic_write(cms_posts_index_path(), $json)) {
            $reason = 'write_failed';
        } elseif (!cms_atomic_write(cms_posts_manifest_path(), $manifest . "\n")) {
            $reason = 'manifest_write_failed';
        } else {
            return true;
        }
    }
    cms_audit_event('index.posts', 'failure', array('reason' => $reason));
    error_log('CMS: could not publish the posts index: ' . $reason);
    return false;
}

/** Rebuild the public posts cache with the same lock used by content writes. */
function cms_rebuild_posts_cache() {
    return cms_with_resource_lock('generated-indexes', function () {
        $cached = cms_read_posts_cache();
        if ($cached !== false) { return $cached; }
        $scan = cms_scan_posts();
        $snapshot = cms_file_snapshot(array(cms_posts_index_path(), cms_posts_manifest_path()));
        if ($snapshot === null) { return $scan['posts']; }
        try {
            if (cms_write_posts_snapshot_locked($scan)) { return $scan['posts']; }
        } catch (Throwable $error) {
            error_log('CMS: posts index rebuild failed: ' . $error->getMessage());
        }
        if (!cms_restore_file_snapshot($snapshot)) {
            cms_audit_event('index.posts', 'failure', array('reason' => 'rollback_failed'));
            error_log('CMS: could not restore the posts index after a failed rebuild.');
        }
        return $scan['posts'];
    });
}

/** Validate the same index bytes the listing will decode. */
function cms_posts_index_fresh($raw = null) {
    $index = cms_posts_index_path();
    $manifestPath = cms_posts_manifest_path();
    if (!is_file($index) || !is_file($manifestPath)) { return false; }
    $manifest = @file_get_contents($manifestPath);
    if ($raw === null) { $raw = @file_get_contents($index); }
    if ($manifest === false || $raw === false) { return false; }

    $postsDir = cms_cfg('content_dir') . '/posts';
    $checkSources = cms_cfg('external_edit_validation', true);
    if (!$checkSources && is_dir($postsDir)) {
        $postsModified = PagecoreOperationalBoundary::modified($postsDir, 'index.posts.modified');
        $indexModified = PagecoreOperationalBoundary::modified($index, 'index.cache.modified');
        if (!$postsModified->ok || !$indexModified->ok || $postsModified->value > $indexModified->value) { return false; }
    }
    return PagecoreContentCache::manifestMatches($manifest, $raw, $checkSources ? $postsDir : null, cms_posts_cache_context());
}

function cms_read_posts_cache() {
    $path = cms_posts_index_path();
    if (!is_file($path)) { return false; }
    $raw = @file_get_contents($path);
    if ($raw === false || !cms_posts_index_fresh($raw)) { return false; }
    $decoded = PagecoreJsonPolicy::decodeList($raw);
    if (!$decoded->ok) { return false; }
    $posts = $decoded->value;
    $categories = cms_cfg('categories', array());
    foreach ($posts as &$post) {
        if (!is_array($post) || ($post['status'] ?? '') !== 'publish'
            || !is_string($post['slug'] ?? null) || !is_string($post['date'] ?? null)
            || !is_string($post['category'] ?? null)) { return false; }
        $post['url'] = cms_post_url($post['slug']);
        $post['category_label'] = $categories[$post['category']][0] ?? $post['category'];
        $post['date_display'] = cms_date_display(($post['date_display'] ?? '') === '' ? '' : $post['date']);
    }
    unset($post);
    return $posts;
}

/** All posts (newest first), optionally filtered by category slug. */
function cms_posts($category = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = cms_read_posts_cache();
        if ($cache === false) {
            try { $cache = cms_rebuild_posts_cache(); }
            catch (Throwable $error) {
                error_log('CMS: could not rebuild the posts index: ' . $error->getMessage());
                $cache = cms_scan_posts()['posts'];
            }
        }
    }
    if ($category === null) { return $cache; }
    $out = array();
    foreach ($cache as $p) { if ($p['category'] === $category) { $out[] = $p; } }
    return $out;
}

/**
 * One page of posts for a listing view. Returns a slice plus paging metadata:
 *   items, total, page, per_page, pages, has_prev, has_next.
 * Page numbers are 1-based and clamped into range.
 */
function cms_paginate(array $all, $page = 1, $per_page = 10) {
    return PagecoreContentPolicy::page($all, $page, $per_page);
}

function cms_posts_page($category = null, $page = 1, $per_page = 10) {
    return cms_paginate(cms_posts($category), $page, $per_page);
}

/* -------------------------------------------------------------------- tags */
/** Posts (newest first) carrying a given tag slug. */
function cms_posts_by_tag($tagSlug) {
    $out = array();
    foreach (cms_posts() as $p) {
        if (empty($p['tags'])) { continue; }
        foreach ($p['tags'] as $t) {
            if ($t['slug'] === $tagSlug) { $out[] = $p; break; }
        }
    }
    return $out;
}

/** One page of posts for a tag listing. */
function cms_posts_page_by_tag($tagSlug, $page = 1, $per_page = 10) {
    return cms_paginate(cms_posts_by_tag($tagSlug), $page, $per_page);
}

/**
 * Tag registry derived from all posts: slug => array('label'=>, 'count'=>).
 * Labels use the most common spelling seen across posts. Cheap — built from the
 * in-memory index, cached per request.
 */
function cms_tags() {
    static $tags = null;
    if ($tags !== null) { return $tags; }
    $labels = array(); // slug => [label => hits]
    $count = array();  // slug => count
    foreach (cms_posts() as $p) {
        if (empty($p['tags'])) { continue; }
        foreach ($p['tags'] as $t) {
            $s = $t['slug'];
            $count[$s] = isset($count[$s]) ? $count[$s] + 1 : 1;
            $labels[$s][$t['label']] = isset($labels[$s][$t['label']]) ? $labels[$s][$t['label']] + 1 : 1;
        }
    }
    $tags = array();
    foreach ($count as $slug => $n) {
        arsort($labels[$slug]);
        $label = key($labels[$slug]);
        $tags[$slug] = array('label' => $label, 'count' => $n);
    }
    // stable: highest count first, then label
    uasort($tags, function ($a, $b) {
        if ($a['count'] !== $b['count']) { return $b['count'] - $a['count']; }
        return strcasecmp($a['label'], $b['label']);
    });
    return $tags;
}

/** Display label for a tag slug (falls back to the slug). */
function cms_tag_label($slug) {
    $tags = cms_tags();
    return isset($tags[$slug]) ? $tags[$slug]['label'] : $slug;
}

/** Only the canonical WordPress/Pagecore `publish` state is publicly visible. */
function cms_post_status_is_public($status) {
    return PagecoreContentPolicy::isPublicStatus($status);
}

/** One post with rendered body; null when unknown or not publicly visible. */
function cms_post($slug, $includeNonPublic = false) {
    $path = cms_post_path($slug, true);
    if (!$path) { return null; }
    $parsed = cms_parse_front_matter_detailed(file_get_contents($path));
    if ($parsed['diagnostics']) { error_log('Pagecore rejected malformed post metadata for ' . basename($path)); return null; }
    $meta = $parsed['meta'];
    $body = $parsed['body'];
    $status = isset($meta['status']) ? strtolower(trim($meta['status'])) : 'publish';
    if (!$includeNonPublic && !cms_post_status_is_public($status)) { return null; }
    $cats = cms_cfg('categories');
    $cat = isset($meta['category']) ? $meta['category'] : '';
    $excerpt = isset($meta['excerpt']) && trim($meta['excerpt']) !== ''
             ? trim($meta['excerpt']) : cms_excerpt_from($body);
    return array(
        'slug'           => $slug,
        'title'          => isset($meta['title']) ? $meta['title'] : $slug,
        'date'           => isset($meta['date']) ? $meta['date'] : '',
        'date_display'   => cms_date_display(isset($meta['date']) ? $meta['date'] : ''),
        'category'       => $cat,
        'category_label' => isset($cats[$cat]) ? $cats[$cat][0] : $cat,
        'lead'           => isset($meta['excerpt']) ? $meta['excerpt'] : '',
        'excerpt'        => $excerpt,
        'image'          => isset($meta['image']) ? $meta['image'] : '',
        'mins'           => cms_reading_minutes($body),
        'tags'           => cms_parse_tags(isset($meta['tags']) ? $meta['tags'] : ''),
        'body_md'        => $body,
        'body_html'      => cms_render_markdown_cached($body),
        'url'            => cms_post_url($slug),
        'status'         => $status,
    );
}

/** Render public post HTML through an optional versioned, sanitized cache. */
function cms_render_markdown_cached($markdown) {
    cms_parsedown();
    $rendererIdentity = PAGECORE_VERSION . ':parsedown-' . Parsedown::version;
    return PagecoreContentCache::rendered(
        $markdown,
        cms_cfg('rendered_content_cache', false),
        cms_cfg('content_dir') . '/.state/rendered',
        $rendererIdentity,
        'safe-mode:v1',
        function ($value) { return cms_render_markdown($value); },
        function ($path, $html) { return cms_atomic_write($path, $html); }
    );
}

/**
 * Metadata for rich post previews on Facebook, LinkedIn, and X.
 * Call this inside <head> after loading a post with cms_post().
 */
function cms_post_social_meta(array $post) {
    return cms_social_meta($post, 'article');
}

/**
 * Public page previews, using the configured primary region's published metadata.
 * Call inside <head>; omit the key to resolve the current configured page route.
 */
function cms_page_social_meta($key = '') {
    if ($key === '') {
        $requestPath = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);
        foreach (cms_cfg('search_pages', array()) as $sourceUrl => $definition) {
            $candidate = isset($definition[2]) ? (string) $definition[2] : '';
            if ($candidate !== '' && (rtrim((string) $requestPath, '/') === rtrim((string) $sourceUrl, '/')
                || rtrim((string) $requestPath, '/') === rtrim(cms_page_url($candidate), '/'))) {
                $key = $candidate;
                break;
            }
        }
    }
    $meta = cms_page_meta($key);
    if (!$meta) { return ''; }
    $path = cms_region_path($key, true);
    $body = '';
    if ($path) { list(, $body) = cms_parse_front_matter(file_get_contents($path)); }
    if (empty($meta['excerpt'])) { $meta['excerpt'] = cms_excerpt_from($body); }
    $meta['url'] = cms_page_url($key);
    return cms_social_meta($meta, 'website');
}

/** Shared, server-rendered Open Graph and Twitter Card tags; no crawler JavaScript required. */
function cms_social_meta(array $post, $type) {
    $escape = function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $title = isset($post['title']) ? trim($post['title']) : '';
    $description = isset($post['excerpt']) ? $post['excerpt']
                 : (isset($post['lead']) ? $post['lead'] : '');
    $description = html_entity_decode(strip_tags((string) $description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $description = trim(preg_replace('~\s+~u', ' ', $description));
    $url = cms_absolute_url(isset($post['url']) ? $post['url'] : '');
    $image = cms_absolute_url(isset($post['image']) ? $post['image'] : '');
    $siteName = trim((string) cms_cfg('site_name', ''));

    $tags = array(
        '<meta name="description" content="' . $escape($description) . '">',
        '<meta property="og:type" content="' . $escape($type) . '">',
        '<meta property="og:title" content="' . $escape($title) . '">',
        '<meta property="og:description" content="' . $escape($description) . '">',
        '<meta property="og:url" content="' . $escape($url) . '">',
        '<link rel="canonical" href="' . $escape($url) . '">',
        '<meta name="twitter:card" content="' . ($image !== '' ? 'summary_large_image' : 'summary') . '">',
        '<meta name="twitter:title" content="' . $escape($title) . '">',
        '<meta name="twitter:description" content="' . $escape($description) . '">',
    );
    if ($siteName !== '') {
        $tags[] = '<meta property="og:site_name" content="' . $escape($siteName) . '">';
    }
    if ($image !== '') {
        $tags[] = '<meta property="og:image" content="' . $escape($image) . '">';
        $tags[] = '<meta property="og:image:alt" content="' . $escape($title) . '">';
        $tags[] = '<meta name="twitter:image" content="' . $escape($image) . '">';
        $tags[] = '<meta name="twitter:image:alt" content="' . $escape($title) . '">';
        if (stripos($image, 'https://') === 0) {
            $tags[] = '<meta property="og:image:secure_url" content="' . $escape($image) . '">';
        }
    }
    if ($type === 'article' && !empty($post['date'])) {
        $tags[] = '<meta property="article:published_time" content="' . $escape($post['date']) . '">';
    }
    if ($type === 'article' && !empty($post['category_label'])) {
        $tags[] = '<meta property="article:section" content="' . $escape($post['category_label']) . '">';
    }
    if ($type === 'article' && !empty($post['tags']) && is_array($post['tags'])) {
        foreach ($post['tags'] as $tag) {
            if (!empty($tag['label'])) {
                $tags[] = '<meta property="article:tag" content="' . $escape($tag['label']) . '">';
            }
        }
    }
    return implode("\n", $tags) . "\n";
}

/* -------------------------------------------------------- content / nav */
function cms_nav_file() {
    return cms_cfg('nav_file', cms_cfg('content_dir') . '/nav.json');
}

function cms_default_nav_items() {
    $items = array();
    foreach (cms_cfg('search_pages', array()) as $url => $def) {
        $items[] = array(
            'label' => isset($def[0]) ? (string) $def[0] : $url,
            'url' => $url,
            'children' => array(),
        );
    }
    return $items;
}

function cms_normalize_nav_item($item) {
    if (!is_array($item)) { return null; }
    $label = trim(isset($item['label']) ? (string) $item['label'] : '');
    $url = trim(isset($item['url']) ? (string) $item['url'] : '');
    if ($label === '' || $url === '') { return null; }
    if (!preg_match('~^(https?://|/)~i', $url)) { return null; }
    $children = array();
    if (isset($item['children']) && is_array($item['children'])) {
        foreach ($item['children'] as $child) {
            $normalized = cms_normalize_nav_item($child);
            if ($normalized) { $children[] = $normalized; }
        }
    }
    return array('label' => $label, 'url' => $url, 'children' => $children);
}

function cms_normalize_nav_items($items) {
    if (!is_array($items)) { return null; }
    $out = array();
    foreach ($items as $item) {
        $normalized = cms_normalize_nav_item($item);
        if ($normalized) { $out[] = $normalized; }
    }
    return $out;
}

/** Switch between stable source URLs and the aliases used on rendered pages. */
function cms_apply_page_routes_to_nav(array $items, array $routes, bool $useSource = false) {
    $pages = array();
    foreach (cms_cfg('search_pages', array()) as $sourceUrl => $definition) {
        $key = isset($definition[2]) ? (string) $definition[2] : '';
        if ($key === '') { continue; }
        $url = cms_page_url($key, (string) $sourceUrl, $routes);
        if ($useSource) {
            if ($url !== $sourceUrl) { $pages[$url] = array('url' => $sourceUrl); }
            continue;
        }
        $pages[$sourceUrl] = array(
            'title' => $routes['meta'][$key]['title'],
            'url' => $url,
            'configured_title' => isset($definition[0]) ? (string) $definition[0] : (string) $sourceUrl,
        );
    }
    $rewrite = static function (array $nodes) use (&$rewrite, $pages, $useSource) {
        foreach ($nodes as &$item) {
            if (isset($pages[$item['url']])) {
                $page = $pages[$item['url']];
                if (!$useSource && $item['label'] === $page['configured_title']) { $item['label'] = $page['title']; }
                $item['url'] = $page['url'];
            }
            if ($item['children']) { $item['children'] = $rewrite($item['children']); }
        }
        unset($item);
        return $nodes;
    };
    return $rewrite($items);
}

/** Hash the same bytes presented to the editor, even if a writer replaces the file during this read. */
function cms_nav_snapshot(?array $routes = null): array {
    $file = cms_nav_file();
    $regular = is_file($file);
    $exists = $regular || file_exists($file) || is_link($file);
    $bytes = $regular ? @file_get_contents($file) : ($exists ? false : null);
    if ($bytes === false) { error_log('Pagecore could not read navigation.'); }
    $decoded = is_string($bytes) ? PagecoreJsonPolicy::decodeList($bytes) : null;
    $items = $decoded !== null && $decoded->ok ? cms_normalize_nav_items($decoded->value) : null;
    return array(
        'file' => $file,
        'exists' => $exists,
        'source_items' => $items === null ? cms_default_nav_items()
            : cms_apply_page_routes_to_nav($items, $routes ?? cms_page_route_reservations(), true),
        'revision' => $bytes === null ? 'missing' : (is_string($bytes) ? hash('sha256', $bytes) : null),
    );
}

function cms_nav_source_items(?array $routes = null) {
    return cms_nav_snapshot($routes)['source_items'];
}

function cms_nav_items() {
    $routes = cms_page_route_reservations();
    return cms_apply_page_routes_to_nav(cms_nav_source_items($routes), $routes);
}

function cms_nav_json() {
    return PagecoreJsonPolicy::encodeStrict(cms_nav_source_items(), true);
}

function cms_nav_editor_snapshot(): array {
    $routes = cms_page_route_reservations();
    $snapshot = cms_nav_snapshot($routes);
    $source = $snapshot['source_items'];
    unset($snapshot['source_items']);
    return $snapshot + array('items' => cms_apply_page_routes_to_nav($source, $routes), 'json' => PagecoreJsonPolicy::encodeStrict($source, true));
}

function cms_write_nav_json($raw, &$error = null) {
    $decoded = PagecoreJsonPolicy::decodeList((string) $raw);
    if (!$decoded->ok) {
        $error = 'Navigation must be a valid JSON array.';
        return false;
    }
    $items = cms_normalize_nav_items($decoded->value);
    if ($items === null) {
        $error = 'Navigation JSON is not valid.';
        return false;
    }
    $items = cms_apply_page_routes_to_nav($items, cms_page_route_reservations(), true);
    try { $json = PagecoreJsonPolicy::encodeStrict($items, true); }
    catch (Throwable $exception) {
        $error = 'Navigation JSON could not be encoded.';
        return false;
    }
    if (!cms_atomic_write(cms_nav_file(), $json . "\n")) {
        $error = 'Navigation file could not be written.';
        return false;
    }
    return true;
}

function cms_nav_html_items(array $items) {
    $html = '';
    foreach ($items as $item) {
        $html .= '<li><a href="' . htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
        if (!empty($item['children'])) {
            $html .= '<ul>' . cms_nav_html_items($item['children']) . '</ul>';
        }
        $html .= '</li>';
    }
    return $html;
}

function cms_nav_html() {
    return '<ul class="cms-nav-list">' . cms_nav_html_items(cms_nav_items()) . '</ul>';
}

function cms_content_rel_path($path, $base) {
    return PagecorePathPolicy::relativeTo($path, $base);
}

function cms_region_files() {
    $base = cms_cfg('content_dir') . '/pages';
    if (!is_dir($base)) { return array(); }
    $out = array();
    $limit = cms_limit('max_inventory_items', 5000);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'md') { continue; }
        $rel = cms_content_rel_path($file->getPathname(), $base);
        if ($rel === null) { continue; }
        $key = preg_replace('~\.md$~i', '', str_replace('\\', '/', $rel));
        if (cms_region_path($key, true)) {
            $out[] = $key;
            if (count($out) >= $limit) { break; }
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

function cms_template_region_keys() {
    $root = cms_cfg('site_root');
    if (!is_dir($root)) { return array(); }
    $cachePath = cms_cfg('content_dir') . '/.state/template-regions.json';
    $cacheText = is_file($cachePath) ? file_get_contents($cachePath) : false;
    $decodedCache = $cacheText !== false ? PagecoreJsonPolicy::decodeObject((string) $cacheText) : null;
    $cache = $decodedCache && $decodedCache->ok ? $decodedCache->value : array();
    $result = PagecoreTemplateDiscovery::discover($root, cms_cfg('template_roots', array('')), cms_limit('max_template_files', 1000), $cache);
    try { $encoded = PagecoreJsonPolicy::encodeStrict($result['cache']); }
    catch (Throwable $error) { $encoded = false; }
    if ($encoded !== false && trim((string) $cacheText) !== $encoded) { cms_atomic_write($cachePath, $encoded . "\n"); }
    foreach ($result['diagnostics'] as $diagnostic) { error_log('Pagecore template discovery: ' . $diagnostic); }
    return $result['keys'];
}

function cms_content_file_summary($path) {
    if (!is_file($path)) { return array('exists' => false, 'size' => 0, 'modified' => null); }
    return array('exists' => true, 'size' => filesize($path), 'modified' => filemtime($path));
}

/** Fold inventory search text without making the optional mbstring extension mandatory. */
function cms_content_search_fold($value) {
    $value = (string) $value;
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

/**
 * Build the content inventory with a small server-rendered slice of the posts index.
 * Keeping the page size capped prevents the browser from laying out every post at once.
 */
function cms_content_inventory($postQuery = '', $postCategory = '', $postPage = 1, $postsPerPage = 100) {
    $inventoryLimit = cms_limit('max_inventory_items', 5000);
    $searchPages = array_slice(cms_cfg('search_pages', array()), 0, $inventoryLimit, true);
    $pages = array();
    $regionSources = array();
    $regionUrls = array();

    foreach ($searchPages as $url => $def) {
        $region = isset($def[2]) ? (string) $def[2] : '';
        if ($region !== '') {
            if (!isset($regionSources[$region])) { $regionSources[$region] = array(); }
            $regionSources[$region]['search_pages'] = true;
            $regionUrls[$region] = $url;
        }
        $summary = $region !== '' ? cms_content_file_summary(cms_region_path($region, false)) : array('exists' => null, 'size' => 0, 'modified' => null);
        $pageMeta = $region !== '' ? cms_page_meta($region) : array();
        $pages[] = array(
            'title' => !empty($pageMeta['title']) ? $pageMeta['title'] : (isset($def[0]) ? (string) $def[0] : $url),
            'type' => isset($def[1]) ? (string) $def[1] : 'Page',
            'url' => $region !== '' ? cms_page_url($region, (string) $url) : $url,
            'region' => $region,
            'exists' => $summary['exists'],
            'revision' => $region !== '' ? cms_content_revision(cms_region_path($region, false)) : null,
            'draft_revision' => $region !== '' ? cms_content_revision(cms_draft_region_path($region)) : null,
        );
    }

    foreach (cms_region_files() as $key) {
        if (!isset($regionSources[$key])) { $regionSources[$key] = array(); }
        $regionSources[$key]['file'] = true;
    }
    foreach (cms_template_region_keys() as $key) {
        if (!isset($regionSources[$key])) { $regionSources[$key] = array(); }
        $regionSources[$key]['template'] = true;
    }

    ksort($regionSources, SORT_STRING);
    $regions = array();
    $missing = array();
    foreach ($regionSources as $key => $sources) {
        $path = cms_region_path($key, false);
        $summary = $path ? cms_content_file_summary($path) : array('exists' => false, 'size' => 0, 'modified' => null);
        $draft = cms_draft_region_path($key, true);
        $item = array(
            'key' => $key,
            'path' => $path,
            'url' => isset($regionUrls[$key]) ? $regionUrls[$key] : '',
            'sources' => array_keys($sources),
            'exists' => $summary['exists'],
            'size' => $summary['size'],
            'modified' => $summary['modified'],
            'draft' => $draft ? true : false,
            'revision' => cms_content_revision($path),
        );
        $regions[] = $item;
        if (!$item['exists']) { $missing[] = $item; }
    }

    $allPosts = array_slice(cms_posts(), 0, $inventoryLimit);
    $postQuery = trim((string) $postQuery);
    $postCategory = trim((string) $postCategory);
    $postsPerPage = max(1, min(cms_limit('max_inventory_page_size', 100), (int) $postsPerPage));
    $postPage = max(1, (int) $postPage);
    $queryNeedle = cms_content_search_fold($postQuery);
    $filteredPosts = array();
    foreach ($allPosts as $post) {
        if ($postCategory !== '' && $post['category'] !== $postCategory) { continue; }
        // Search title and slug together so editors can find either the human or file-system identifier.
        if ($queryNeedle !== '' && strpos(cms_content_search_fold($post['title'] . ' ' . $post['slug']), $queryNeedle) === false) {
            continue;
        }
        $filteredPosts[] = $post;
    }
    $filteredPostCount = count($filteredPosts);
    $postPages = max(1, (int) ceil($filteredPostCount / $postsPerPage));
    if ($postPage > $postPages) { $postPage = $postPages; }
    $postOffset = ($postPage - 1) * $postsPerPage;
    $posts = array_slice($filteredPosts, $postOffset, $postsPerPage);
    foreach ($posts as &$post) {
        $post['revision'] = cms_content_revision(cms_post_path($post['slug'], false));
        $post['draft_revision'] = cms_content_revision(cms_draft_post_path($post['slug']));
    }
    unset($post);

    $counts = array();
    foreach (cms_cfg('categories', array()) as $slug => $def) { $counts[$slug] = 0; }
    foreach ($allPosts as $post) {
        if (!isset($counts[$post['category']])) { $counts[$post['category']] = 0; }
        $counts[$post['category']]++;
    }
    $categories = array();
    foreach (cms_cfg('categories', array()) as $slug => $def) {
        $categories[] = array(
            'slug' => $slug,
            'label' => isset($def[0]) ? (string) $def[0] : $slug,
            'url' => isset($def[1]) ? (string) $def[1] : '',
            'posts' => isset($counts[$slug]) ? $counts[$slug] : 0,
        );
    }

    return array(
        'pages' => $pages,
        'regions' => $regions,
        'missing' => $missing,
        'posts' => $posts,
        'posts_total' => count($allPosts),
        'post_pagination' => array(
            'query' => $postQuery,
            'category' => $postCategory,
            'page' => $postPage,
            'per_page' => $postsPerPage,
            'total' => $filteredPostCount,
            'pages' => $postPages,
            'offset' => $postOffset,
            'has_prev' => $postPage > 1,
            'has_next' => $postPage < $postPages,
        ),
        'categories' => $categories,
        'nav' => cms_nav_editor_snapshot(),
    );
}

/** Convert a title to the stable Polish-aware base used for post slugs. */
function cms_post_slug_base($title) {
    return PagecoreSlugPolicy::contentSlug($title);
}

/** Slugify a title (Polish transliteration), ensure uniqueness. */
function cms_slugify($title) {
    $s = cms_post_slug_base($title);
    $slug = $s; $n = 2;
    while (cms_post_slug_occupied($slug)) {
        $slug = PagecoreSlugPolicy::contentCandidate($s, $n); $n++;
    }
    return $slug;
}

/** Retained material still belongs to the article that originally owned its slug. */
function cms_post_slug_occupied($slug): bool {
    $content = cms_cfg('content_dir');
    foreach (array('/posts/' . $slug . '.md', '/posts/' . $slug . '.readers.jsonl', '/.drafts/posts/' . $slug . '.md') as $relative) {
        $path = $content . $relative;
        if (file_exists($path) || is_link($path)) { return true; }
    }
    $backups = cms_cfg('backup_dir') . '/posts';
    if (!is_dir($backups)) { return false; }
    return glob($backups . '/' . $slug . '.*.md', GLOB_ERR) !== array();
}

/**
 * Reserve a free post slug with exclusive creation so concurrent requests
 * cannot select the same filename before either post is written.
 */
function cms_reserve_post_slug($title, $maxAttempts = 1000) {
    $base = cms_post_slug_base($title);
    $dir = cms_cfg('content_dir') . '/posts';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) { return null; }
    for ($n = 1; $n <= $maxAttempts; $n++) {
        $slug = PagecoreSlugPolicy::contentCandidate($base, $n);
        $path = $dir . '/' . $slug . '.md';
        if (cms_post_slug_occupied($slug)) { continue; }
        $lockPath = $path . '.create.lock';
        $reservation = PagecoreOperationalBoundary::reserve($lockPath, 'post.slug.reserve');
        if (!$reservation->ok) { continue; }
        $lock = $reservation->value;
        // Recheck after acquiring the lock to coexist safely with external writers.
        clearstatcache(true);
        if (cms_post_slug_occupied($slug)) {
            fclose($lock);
            PagecoreOperationalBoundary::delete($lockPath, 'post.slug.invalid_reservation');
            continue;
        }
        if (fwrite($lock, (string) getmypid()) === false || !fflush($lock)) {
            fclose($lock);
            PagecoreOperationalBoundary::delete($lockPath, 'post.slug.write_failure');
            return null;
        }
        return array('slug' => $slug, 'path' => $path, 'lock' => $lock, 'lock_path' => $lockPath);
    }
    return null;
}

/** Release a completed or failed slug reservation without leaving a stale lock. */
function cms_release_post_slug_reservation($reservation) {
    if (!is_array($reservation)) { return; }
    if (isset($reservation['lock']) && is_resource($reservation['lock'])) { fclose($reservation['lock']); }
    if (isset($reservation['lock_path'])) { PagecoreOperationalBoundary::delete($reservation['lock_path'], 'post.slug.release'); }
}

/* ------------------------------------------------- generated index files */
/** Paths produced from source Markdown by the index regeneration operation. */
function cms_generated_artifact_paths() {
    $generatedDir = cms_cfg('generated_dir', cms_cfg('site_root'));
    return array(
        cms_posts_index_path(),
        $generatedDir . '/search-index.json',
        $generatedDir . '/sitemap.xml',
        cms_posts_manifest_path(),
    );
}

/** Regenerate all derived indexes as one observable, rollback-capable operation. */
function cms_regenerate_indexes() {
    return cms_with_resource_lock('generated-indexes', function () {
        $snapshot = cms_file_snapshot(cms_generated_artifact_paths());
        if ($snapshot === null) { return array('ok' => false, 'error' => 'index_snapshot_failed'); }
        try {
            $result = cms_regenerate_indexes_locked();
        } catch (Throwable $error) {
            error_log('CMS: index regeneration failed: ' . $error->getMessage());
            $result = array('ok' => false, 'error' => 'index_generation_failed');
        }
        if (empty($result['ok'])) {
            $result['rollback'] = cms_restore_file_snapshot($snapshot);
            cms_audit_event('index.regenerate', 'failure', array(
                'reason' => $result['error'],
                'artifact' => $result['artifact'] ?? '',
                'rollback' => $result['rollback'] ? 'success' : 'failure',
            ));
        }
        return $result;
    });
}

/** Rebuild artifacts under the generated-indexes lock and a caller-owned snapshot. */
function cms_regenerate_indexes_locked() {
    // Scan disk once, then reuse the same list for every generated artifact.
    $scan = cms_scan_posts();
    $posts = $scan['posts'];

    $index = array();
    $pageRoutes = cms_page_route_reservations();
    foreach (cms_cfg('search_pages', array()) as $url => $def) {
        $excerpt = '';
        if (!empty($def[2])) {
            $p = cms_region_path($def[2]);
            if ($p && is_file($p)) {
                list(, $body) = cms_parse_front_matter(file_get_contents($p));
                $excerpt = cms_excerpt_from($body, 30);
            }
        }
        $pageKey = !empty($def[2]) ? (string) $def[2] : '';
        $index[] = array('t' => $pageKey !== '' ? $pageRoutes['meta'][$pageKey]['title'] : $def[0],
            'u' => $pageKey !== '' ? cms_page_url($pageKey, (string) $url, $pageRoutes) : $url, 'k' => $def[1], 'e' => $excerpt);
    }
    foreach ($posts as $p) {
        $index[] = array('t' => $p['title'], 'u' => $p['url'],
                         'k' => $p['category_label'] !== '' ? $p['category_label'] : 'Post',
                         'e' => $p['excerpt']);
    }
    try { $json = PagecoreJsonPolicy::encodeSubstituting($index); }
    catch (Throwable $error) { $json = false; }
    if ($json === false) {
        cms_audit_event('index.search', 'failure', array('reason' => 'json_encode'));
        return array('ok' => false, 'error' => 'index_generation_failed', 'artifact' => 'search-index.json');
    }

    $urls = array();
    foreach (cms_cfg('search_pages', array()) as $url => $def) {
        $urls[] = !empty($def[2]) ? cms_page_url((string) $def[2], (string) $url, $pageRoutes) : $url;
    }
    foreach ($posts as $p) { $urls[] = $p['url']; }
    foreach (cms_cfg('categories') as $def) { $urls[] = $def[1]; }
    foreach (cms_cfg('sitemap_extra_routes', array()) as $route) { $urls[] = $route; }
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
         . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    $site = PagecoreRoutes::origin(cms_cfg('site_url'));
    $locations = array();
    foreach ($urls as $route) {
        $absolute = cms_absolute_url($route);
        if ($site === null || PagecoreRoutes::origin($absolute) !== $site) { continue; }
        $parts = parse_url($absolute);
        $location = $site . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $locations[$location] = true;
    }
    foreach (array_keys($locations) as $location) {
        $xml .= '  <url><loc>' . htmlspecialchars($location, ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
    }
    $xml .= "</urlset>\n";
    if (!cms_write_posts_snapshot_locked($scan)) {
        return array('ok' => false, 'error' => 'index_write_failed', 'artifact' => 'posts-index.json');
    }
    $paths = cms_generated_artifact_paths();
    foreach (array($paths[1] => $json, $paths[2] => $xml) as $path => $data) {
        if (!cms_atomic_write($path, $data)) {
            return array('ok' => false, 'error' => 'index_write_failed', 'artifact' => basename($path));
        }
    }
    return array('ok' => true, 'artifacts' => $paths, 'posts' => count($posts));
}

/* -------------------------------------------------------------- editor UI */
/** "＋ Add post" control for a listing page (logged-in only). */
function cms_listing_controls($category) {
    if (!cms_is_logged_in()) { return ''; }
    $cats = cms_cfg('categories');
    if (!isset($cats[$category])) { return ''; }
    return '<div class="cms-listing-controls"><button type="button" class="cms-add-post" data-cms-category="'
         . htmlspecialchars($category, ENT_QUOTES, 'UTF-8') . '">＋ Add post — '
         . htmlspecialchars($cats[$category][0], ENT_QUOTES, 'UTF-8') . '</button></div>';
}

/** Editor assets — emitted only for a logged-in editor. */
function cms_assets() {
    if (!cms_is_logged_in()) { return ''; }
    $cats = array();
    foreach (cms_cfg('categories') as $slug => $def) { $cats[] = array($slug, $def[0]); }
    $cfg = PagecoreJsonPolicy::encodeStrict(array(
        'api'   => cms_admin_url('api.php'),
        'content' => cms_admin_url('content.php'),
        'media' => cms_admin_url('media.php'),
        'login' => cms_admin_url('login.php'),
        'site' => cms_site_url(),
        'token' => cms_csrf_token(),
        'maxUploadMb' => cms_cfg('max_upload_mb'),
        'categories' => $cats,
        'version' => cms_version(),
    ));
    // Load Open Sans with editor assets so in-page authenticated controls match dedicated CMS pages.
    return "\n<link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">\n"
         . "<link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\n"
         . "<link href=\"https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@20,400,1,0&display=swap\" rel=\"stylesheet\">\n"
         . '<link rel="stylesheet" href="' . htmlspecialchars(cms_asset_url('tokens.css'), ENT_QUOTES, 'UTF-8') . "\">\n"
         . '<link rel="stylesheet" href="' . htmlspecialchars(cms_asset_url('editor.css'), ENT_QUOTES, 'UTF-8') . "\">\n"
         . '<script nonce="' . htmlspecialchars(cms_csp_nonce(), ENT_QUOTES, 'UTF-8') . '">window.CMS_CONFIG = ' . $cfg . ";</script>\n"
         . '<script src="' . htmlspecialchars(cms_asset_url('dialog.js'), ENT_QUOTES, 'UTF-8') . "\" defer></script>\n"
         . '<script src="' . htmlspecialchars(cms_asset_url('admin-client.js'), ENT_QUOTES, 'UTF-8') . "\" defer></script>\n"
         . '<script src="' . htmlspecialchars(cms_asset_url('editor-state.js'), ENT_QUOTES, 'UTF-8') . "\" defer></script>\n"
         . '<script src="' . htmlspecialchars(cms_asset_url('editor-view.js'), ENT_QUOTES, 'UTF-8') . "\" defer></script>\n"
         . '<script src="' . htmlspecialchars(cms_asset_url('editor.js'), ENT_QUOTES, 'UTF-8') . "\" defer></script>\n";
}
