<?php
require_once __DIR__ . '/update-archive.php';
require_once __DIR__ . '/update-files.php';
require_once __DIR__ . '/update-policy.php';
require_once __DIR__ . '/update-state.php';
require_once __DIR__ . '/update-transport.php';

final class PagecoreUpdateOutcome {
    public $ok;
    public $status;
    public $message;
    public $stage;
    public $from;
    public $to;
    public function __construct($ok, $status, $message, $stage = '', $from = null, $to = null) {
        $this->ok = (bool) $ok;
        $this->status = (string) $status;
        $this->message = (string) $message;
        $this->stage = (string) $stage;
        $this->from = $from;
        $this->to = $to;
    }
}

/**
 * Applies a published build over the installed `cms/` directory.
 *
 * Every stage before `commit` is reversible and leaves the live tree alone.
 * `commit` is two renames inside the site root, which is the only moment the
 * running installation changes. See docs/auto-update.md for the full contract.
 */
final class PagecoreUpdateInstaller {
    private $siteRoot;
    private $stateDirectory;
    private $workDirectory;
    private $options;
    private $transport;

    public function __construct(array $options) {
        $this->siteRoot = rtrim((string) $options['site_root'], '/\\');
        $this->stateDirectory = rtrim((string) $options['state_dir'], '/\\');
        $this->workDirectory = rtrim((string) $options['work_dir'], '/\\');
        $this->options = $options;
        $this->transport = isset($options['transport']) && $options['transport'] instanceof PagecoreUpdateTransport
            ? $options['transport']
            : null;
    }

    private function option($key, $default = null) {
        return array_key_exists($key, $this->options) ? $this->options[$key] : $default;
    }

    public function cmsDirectory() {
        return $this->siteRoot . '/cms';
    }

    /**
     * Load every dependency used after the directory swap.
     *
     * The running script lives inside `cms/`, so once `commit` renames that
     * directory any further `require` would read the incoming tree — possibly
     * mid-swap. Nothing below `commit` may load new code.
     */
    public static function warm() {
        return class_exists('PagecoreUpdateArchive')
            && class_exists('PagecoreUpdateFiles')
            && class_exists('PagecoreUpdatePolicy')
            && class_exists('PagecoreUpdateRecovery')
            && class_exists('PagecoreUpdateState')
            && class_exists('PagecoreOperationalBoundary')
            && class_exists('PagecoreJsonPolicy')
            && class_exists('PagecoreUpdateOutcome');
    }

    /** Environment readiness, reported as rows the update page renders verbatim. */
    public function preflight($feed = null) {
        $checks = array();
        $checks[] = $this->check('apply_enabled', 'Updates may be applied', (bool) $this->option('apply', false),
            $this->option('apply', false) ? 'update_apply is enabled.' : 'Set update_apply to true to allow this instance to replace its own code.');
        $checks[] = $this->check('not_checkout', 'Not a source checkout', !$this->isCheckout(),
            $this->isCheckout() ? 'A .git directory is present; a working checkout never self-updates.' : 'No working checkout detected.');
        $writableRoot = PagecoreUpdateFiles::isWritableDirectory($this->siteRoot);
        $checks[] = $this->check('site_root_writable', 'Site root is writable', $writableRoot,
            $writableRoot ? $this->siteRoot : 'The PHP worker cannot create entries in the site root.');
        $writableCms = is_dir($this->cmsDirectory()) && is_writable($this->cmsDirectory());
        $checks[] = $this->check('cms_writable', 'Engine directory is writable', $writableCms,
            $writableCms ? $this->cmsDirectory() : 'The PHP worker cannot replace the cms directory.');
        $checks[] = $this->check('private_state', 'Private state directory is usable', PagecoreUpdateState::ensureDirectory($this->stateDirectory),
            $this->stateDirectory);
        $extension = is_array($feed) ? $this->archiveExtension($feed['archive_url']) : null;
        $archiveSupport = PagecoreUpdateArchive::available($extension);
        $archiveRequirement = $extension === '.zip' ? 'ZIP updates require ZipArchive.'
            : ($extension === '.tar.gz' ? 'Tar.gz updates require PharData and zlib.' : 'Updates require ZipArchive, or PharData and zlib.');
        $checks[] = $this->check('archive_support', 'Archive support present', $archiveSupport,
            $archiveSupport ? 'Archive support is available.' : $archiveRequirement);
        $transportSupport = PagecoreUpdateTransport::available();
        $checks[] = $this->check('transport', 'HTTPS client available', $transportSupport,
            $transportSupport ? 'curl or allow_url_fopen is available.' : 'Install curl or enable allow_url_fopen.');
        if ($this->option('apply', false)) {
            $validationRuntime = PagecoreUpdateRecovery::sameRuntimeAvailable($this->option('php_cli', ''));
            $checks[] = $this->check('php_validation', 'PHP CLI for update validation', $validationRuntime,
                $validationRuntime ? 'A matching PHP CLI can compile and start the staged engine.'
                : 'Allow PHP child processes and make the matching PHP CLI available, or set update_php_cli.');
        }

        if (is_array($feed)) {
            $required = ((int) $feed['archive_bytes']) * 3;
            $free = @disk_free_space($this->siteRoot);
            $enough = $free === false || $free >= $required;
            $checks[] = $this->check('disk', 'Free disk space', $enough,
                $free === false ? 'Not reported by this host.' : self::bytes((int) $free) . ' free, ' . self::bytes($required) . ' required.');
            $phpOk = version_compare(PHP_VERSION, $feed['min_php'], '>=');
            $checks[] = $this->check('php', 'PHP version', $phpOk, PHP_VERSION . ' (requires ' . $feed['min_php'] . ')');
        }
        return $checks;
    }

    public function preflightPassed(array $checks) {
        foreach ($checks as $check) {
            if (!$check['ok']) { return false; }
        }
        return true;
    }

    private function check($id, $label, $ok, $detail) {
        return array('id' => $id, 'label' => $label, 'ok' => (bool) $ok, 'detail' => (string) $detail);
    }

    public function isCheckout() {
        $directory = $this->siteRoot;
        for ($depth = 0; $depth < 4; $depth++) {
            if (is_dir($directory . '/.git')) { return true; }
            $parent = dirname($directory);
            if ($parent === $directory) { break; }
            $directory = $parent;
        }
        return false;
    }

    /** Retained pre-update snapshots, newest first. */
    public function snapshots() {
        $items = PagecoreOperationalBoundary::directoryItems($this->workDirectory, 'update.snapshots');
        if (!$items->ok) { return array(); }
        $found = array();
        foreach ((array) $items->value as $item) {
            if (strncmp($item, 'rollback-', 9) !== 0 || !is_dir($this->workDirectory . '/' . $item)) { continue; }
            $parts = explode('-', $item);
            $found[] = array(
                'name' => $item,
                'path' => $this->workDirectory . '/' . $item,
                'version' => isset($parts[1]) ? $parts[1] : '',
                'created' => (int) @filemtime($this->workDirectory . '/' . $item),
            );
        }
        usort($found, function ($left, $right) {
            $byTime = $right['created'] <=> $left['created'];
            if ($byTime !== 0) { return $byTime; }
            return strcmp(substr(strrchr($right['name'], '-'), 1), substr(strrchr($left['name'], '-'), 1));
        });
        return $found;
    }

    /** Prepare the stable launcher without fetching or applying a release. */
    public function prepareRecovery() {
        if (!$this->option('apply', false) || $this->isCheckout()) { return false; }
        $lock = PagecoreUpdateState::lock($this->stateDirectory);
        if ($lock === null) { return false; }
        try {
            return $this->installLauncher();
        } finally {
            PagecoreUpdateState::unlock($lock);
        }
    }

    /** Serialize every apply behind one non-blocking lock. */
    public function apply(array $feed, array $environment = array()) {
        $lock = PagecoreUpdateState::lock($this->stateDirectory);
        if ($lock === null) {
            return new PagecoreUpdateOutcome(false, 'busy', 'Another update is already running.', 'lock');
        }
        try {
            if (!$this->recover()) {
                return new PagecoreUpdateOutcome(false, 'failed', 'Resolve the interrupted engine update before applying a new release.', 'recovery');
            }
            return $this->run($feed, $environment);
        } catch (Throwable $error) {
            return new PagecoreUpdateOutcome(false, 'failed', 'The update stopped unexpectedly.', 'unhandled');
        } finally {
            PagecoreUpdateState::unlock($lock);
        }
    }

    private function run(array $feed, array $environment) {
        $to = PagecoreUpdatePolicy::describe($feed);
        $installed = PagecoreUpdatePolicy::readInstalledBuild($this->cmsDirectory());
        $from = $installed === null ? null : PagecoreUpdatePolicy::describe($installed);
        $decision = $installed === null ? null : PagecoreUpdatePolicy::decide($installed, $feed, $environment);
        if ($decision !== null && $decision['decision'] === 'up_to_date') {
            return new PagecoreUpdateOutcome(false, 'up_to_date', $decision['reason'], 'policy', $from, $to);
        }

        $checks = $this->preflight($feed);
        if (!$this->preflightPassed($checks)) {
            foreach ($checks as $check) {
                if (!$check['ok']) { return new PagecoreUpdateOutcome(false, 'blocked', $check['label'] . ': ' . $check['detail'], 'preflight', $from, $to); }
            }
        }
        if ($installed === null || $decision === null) {
            return new PagecoreUpdateOutcome(false, 'blocked', 'Could not verify the installed engine version.', 'identity', null, $to);
        }
        if ($decision['decision'] !== 'available') {
            return new PagecoreUpdateOutcome(false, 'blocked', $decision['reason'], 'policy', $from, $to);
        }
        if (!self::warm()) {
            return new PagecoreUpdateOutcome(false, 'failed', 'Update components could not be prepared.', 'preflight', $from, $to);
        }

        $identifier = bin2hex(random_bytes(8));
        $work = $this->workDirectory . '/work-' . $identifier;
        $staged = $this->siteRoot . '/cms.new-' . $identifier;
        $retired = $this->siteRoot . '/cms.old-' . $identifier;

        if (!is_dir($work) && !@mkdir($work, 0700, true) && !is_dir($work)) {
            return new PagecoreUpdateOutcome(false, 'failed', 'Could not create the update work directory.', 'preflight', $from, $to);
        }

        try {
            $archivePath = $work . '/archive' . $this->archiveExtension($feed['archive_url']);
            $download = $this->transport()->download($feed['archive_url'], $archivePath);
            if (!$download->ok) {
                return $this->abort($work, 'download', $download->error ? $download->error : 'The archive could not be downloaded.', $from, $to);
            }
            $digest = @hash_file('sha256', $archivePath);
            if (!is_string($digest) || !hash_equals($feed['archive_sha256'], $digest)) {
                return $this->abort($work, 'download', 'The downloaded archive failed its checksum.', $from, $to);
            }

            $tree = $work . '/tree';
            $extraction = PagecoreUpdateArchive::extract($archivePath, $tree);
            if (!$extraction->ok) { return $this->abort($work, 'extract', $extraction->error, $from, $to); }

            $manifest = PagecoreUpdateArchive::readManifest($tree);
            if ($manifest === null) { return $this->abort($work, 'verify', 'The archive manifest is missing or malformed.', $from, $to); }
            $verification = PagecoreUpdateArchive::verify($tree, $manifest, $feed);
            if (!$verification->ok) { return $this->abort($work, 'verify', $verification->error, $from, $to); }

            if (!$this->moveTree($tree . '/cms', $staged)) {
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'stage', 'Could not stage the new engine beside the current one.', $from, $to);
            }
            if (!$this->preserve($staged)) {
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'preserve', 'Could not carry the existing configuration into the new engine.', $from, $to);
            }
            $phpFiles = array();
            foreach (array_keys($manifest['files']) as $relative) {
                if (!str_starts_with($relative, 'cms/') || !str_ends_with(strtolower($relative), '.php')) { continue; }
                $validationError = PagecoreUpdateArchive::phpValidationError($staged, substr($relative, 4));
                if ($validationError !== null) {
                    PagecoreUpdateFiles::removeTree($staged);
                    return $this->abort($work, 'validate', $validationError, $from, $to);
                }
                $phpFiles[$relative] = $staged . '/' . substr($relative, 4);
            }
            $phpCli = $this->option('php_cli', '');
            if (!PagecoreUpdateRecovery::lint($phpCli, array_values($phpFiles))) {
                $diagnostic = 'PHP could not compile the staged release.';
                foreach ($phpFiles as $relative => $path) {
                    if (!PagecoreUpdateRecovery::lint($phpCli, array($path))) {
                        $diagnostic = 'PHP could not compile ' . $relative . '.';
                        break;
                    }
                }
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'validate', $diagnostic, $from, $to);
            }
            if (!$this->engineHealthy($staged)) {
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'validate', 'The staged engine could not start with the site configuration.', $from, $to);
            }
            if (!$this->installLauncher()) {
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'stage', 'Could not install the recovery launcher beside the engine.', $from, $to);
            }
            if (!$this->snapshot($installed, $work)) {
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'snapshot', 'Could not store a rollback snapshot of the current engine.', $from, $to);
            }

            // ---- Nothing below this line may require() a path inside cms/. ----
            if (!PagecoreUpdateState::setMaintenance($this->stateDirectory, $identifier)
                || !PagecoreUpdateRecovery::writeJournal($this->stateDirectory, $identifier, 'prepared')) {
                PagecoreUpdateState::clearMaintenance($this->stateDirectory);
                PagecoreUpdateFiles::removeTree($staged);
                return $this->abort($work, 'commit', 'Could not start the maintenance window.', $from, $to);
            }
            $live = $this->cmsDirectory();
            if (!$this->renameDirectory($live, $retired)) {
                $this->recover();
                return $this->abort($work, 'commit', 'Could not retire the current engine directory.', $from, $to);
            }
            if (!$this->renameDirectory($staged, $live)) {
                return $this->rollback($work, $staged, $retired, false, 'commit', 'Could not install the new engine directory.', $from, $to);
            }

            clearstatcache(true);
            try { $failure = $this->postcheck($live, $manifest); }
            catch (Throwable $error) { $failure = 'Could not verify the installed engine.'; }
            if ($failure !== null) {
                return $this->rollback($work, $staged, $retired, true, 'postcheck', $failure, $from, $to);
            }

            if (!PagecoreUpdateRecovery::writeJournal($this->stateDirectory, $identifier, 'committed')) {
                return $this->rollback($work, $staged, $retired, true, 'commit', 'Could not persist the verified update.', $from, $to);
            }
            if (!$this->recover()) {
                return new PagecoreUpdateOutcome(true, 'applied', 'Updated to ' . $to . '. The recovery launcher can finish cleanup.', 'finalize', $from, $to);
            }
            $this->pruneSnapshots();
            return new PagecoreUpdateOutcome(true, 'applied', 'Updated to ' . $to . '.', 'finalize', $from, $to);
        } catch (Throwable $error) {
            if (PagecoreUpdateRecovery::pending($this->stateDirectory)) {
                $this->recover();
            } else {
                PagecoreUpdateFiles::removeTree($staged);
                PagecoreUpdateFiles::removeTree($work);
                PagecoreUpdateState::clearMaintenance($this->stateDirectory);
            }
            return new PagecoreUpdateOutcome(false, 'failed', 'The update stopped unexpectedly.', 'unhandled', $from, $to);
        }
    }

    private function abort($work, $stage, $message, $from, $to) {
        PagecoreUpdateFiles::removeTree($work);
        return new PagecoreUpdateOutcome(false, 'failed', $message, $stage, $from, $to);
    }

    private function renameDirectory($source, $destination) {
        $rename = $this->option('rename_directory', 'rename');
        try { return (bool) @$rename($source, $destination); }
        catch (Throwable $error) { return false; }
    }

    private function rollback($work, $staged, $retired, $installedReplacement, $stage, $failure, $from, $to) {
        $live = $this->cmsDirectory();
        $replacementMoved = !$installedReplacement || $this->renameDirectory($live, $staged);
        $restored = $replacementMoved && $this->renameDirectory($retired, $live);
        clearstatcache(true);
        if (!$restored || !$this->engineHealthy($live)) {
            $location = is_dir($retired) ? ' The previous engine is in ' . basename($retired) . '.' : '';
            return $this->abort($work, 'rollback', $failure . ' Automatic rollback failed.' . $location . ' Restore a working CMS before resuming updates.', $from, $to);
        }

        PagecoreUpdateFiles::removeTree($staged);
        PagecoreUpdateRecovery::clear($this->stateDirectory);
        return $this->abort($work, $stage, $failure . ' The previous version was restored.', $from, $to);
    }

    private function transport() {
        if ($this->transport === null) {
            $this->transport = new PagecoreUpdateTransport(array(
                'allowed_hosts' => (array) $this->option('allowed_hosts', array()),
                'timeout' => (int) $this->option('download_timeout', 120),
                'max_bytes' => (int) $this->option('max_archive_bytes', PagecoreUpdatePolicy::DEFAULT_MAX_ARCHIVE_BYTES),
                'user_agent' => (string) $this->option('user_agent', 'Pagecore'),
                'proxy' => (string) $this->option('proxy', ''),
                'ca_bundle' => (string) $this->option('ca_bundle', ''),
            ));
        }
        return $this->transport;
    }

    private function archiveExtension($url) {
        $path = (string) parse_url($url, PHP_URL_PATH);
        return str_ends_with(strtolower($path), '.tar.gz') ? '.tar.gz' : '.zip';
    }

    private function snapshot(array $installed, string $work) {
        if (!PagecoreUpdateState::ensureDirectory($this->workDirectory)) { return false; }
        $version = isset($installed['version']) ? $installed['version'] : '0.0.0';
        $stamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Ymd\THis.u') . bin2hex(random_bytes(4));
        $target = $this->workDirectory . '/rollback-' . preg_replace('~[^0-9A-Za-z._-]~', '', $version) . '-' . $stamp;
        $staged = $work . '/snapshot';
        return PagecoreUpdateFiles::copyTree($this->cmsDirectory(), $staged) && @rename($staged, $target);
    }

    private function pruneSnapshots() {
        $keep = max(0, (int) $this->option('keep', 3));
        $snapshots = $this->snapshots();
        for ($index = $keep; $index < count($snapshots); $index++) {
            PagecoreUpdateFiles::removeTree($snapshots[$index]['path']);
        }
    }

    /** Rename where possible; copy across a filesystem boundary. */
    private function moveTree($source, $target) {
        if (@rename($source, $target)) { return true; }
        if (!PagecoreUpdateFiles::copyTree($source, $target)) { return false; }
        PagecoreUpdateFiles::removeTree($source);
        return is_dir($target);
    }

    /** Carry forward files the release must never overwrite, such as a flat-layout config. */
    private function preserve($staged) {
        foreach ((array) $this->option('preserve', array('config.php')) as $name) {
            $relative = PagecoreUpdateFiles::safeRelativePath($name);
            if ($relative === null) { return false; }
            $source = $this->cmsDirectory() . '/' . $relative;
            if (!is_file($source)) { continue; }
            $destination = $staged . '/' . $relative;
            $directory = dirname($destination);
            if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) { return false; }
            if (!@copy($source, $destination)) { return false; }
        }
        return true;
    }

    private function installLauncher() {
        return PagecoreUpdateRecovery::installLauncher($this->siteRoot, $this->stateDirectory, $this->workDirectory,
            $this->option('php_cli', ''), $this->option('config_file', ''));
    }

    private function recover() {
        return PagecoreUpdateRecovery::recover($this->siteRoot, $this->stateDirectory, $this->workDirectory,
            $this->option('php_cli', ''), $this->option('config_file', ''));
    }

    private function engineHealthy($directory) {
        return PagecoreUpdateRecovery::engineHealthy($directory, $this->siteRoot,
            $this->option('php_cli', ''), $this->option('config_file', ''));
    }

    /** Confirm that the promoted files match the verified build and boot there. */
    private function postcheck($live, array $manifest) {
        $preserved = (array) $this->option('preserve', array('config.php'));
        foreach ($manifest['files'] as $relative => $expected) {
            if (strncmp($relative, 'cms/', 4) !== 0) { continue; }
            $name = substr($relative, 4);
            $path = $live . '/' . $name;
            if (!is_file($path)) { return 'The installed engine is missing ' . $relative . '.'; }
            if (!in_array($name, $preserved, true) && hash_file('sha256', $path) !== $expected) {
                return 'The installed engine differs from the verified release: ' . $relative . '.';
            }
        }
        if (!$this->engineHealthy($live)) {
            return 'The installed engine could not start with the site configuration.';
        }
        return null;
    }

    private static function bytes($value) {
        $value = (int) $value;
        if ($value >= 1048576) { return round($value / 1048576, 1) . ' MB'; }
        if ($value >= 1024) { return round($value / 1024, 1) . ' KB'; }
        return $value . ' B';
    }
}
