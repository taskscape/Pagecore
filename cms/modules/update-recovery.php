<?php

// PageCore also copies this self-contained recovery code outside the engine.
final class PagecoreUpdateRecovery {
    const LAUNCHER = '/.pagecore-update.php';

    public static function lock($stateDirectory) {
        $handle = @fopen($stateDirectory . '/update.lock', 'c+b');
        if (!$handle) { return null; }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    public static function unlock($handle) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    private static function journalPath($stateDirectory) {
        return $stateDirectory . '/update-swap.json';
    }

    public static function pending($stateDirectory) {
        $journal = self::journalPath($stateDirectory);
        clearstatcache(true, $journal);
        return file_exists($journal) || is_link($journal);
    }

    private static function readJournal($stateDirectory) {
        $path = self::journalPath($stateDirectory);
        $raw = is_file($path) && !is_link($path) ? @file_get_contents($path, false, null, 0, 512) : false;
        $journal = is_string($raw) ? json_decode($raw, true) : null;
        $id = is_array($journal) ? ($journal['id'] ?? null) : null;
        $phase = is_array($journal) ? ($journal['phase'] ?? null) : null;
        if (!is_string($id) || preg_match('~^[0-9a-f]{16}$~D', $id) !== 1
            || !in_array($phase, array('prepared', 'committed'), true)) { return null; }
        return array('id' => $id, 'phase' => $phase);
    }

    /** While a journal exists, only a durably verified swap can serve mutations. */
    public static function maintenanceState($stateDirectory) {
        if (!self::pending($stateDirectory)) { return null; }
        return (self::readJournal($stateDirectory)['phase'] ?? null) !== 'committed';
    }

    public static function writeJournal($stateDirectory, $identifier, $phase) {
        $json = json_encode(array('id' => $identifier, 'phase' => $phase), JSON_THROW_ON_ERROR);
        return self::writeAtomically(self::journalPath($stateDirectory), $json . "\n");
    }

    public static function clear($stateDirectory) {
        return self::removeFile($stateDirectory . '/maintenance.json')
            && self::removeFile(self::journalPath($stateDirectory));
    }

    /** Install a CLI entry that has no dependencies in the tree being swapped. */
    public static function installLauncher($siteRoot, $stateDirectory, $workDirectory, $phpCli = '', $configFile = '') {
        $path = $siteRoot . self::LAUNCHER;
        $marker = '/* PageCore stable update launcher */';
        $source = @file_get_contents(__FILE__);
        if (!is_string($source) || is_link($path)) { return false; }
        $exists = is_file($path);
        $current = $exists ? @file_get_contents($path) : '';
        if (!is_string($current) || ($exists && !str_ends_with(trim($current), $marker))) { return false; }
        // The launcher subsequently loads the new engine, which has its own recovery class.
        $source = str_replace('final class PagecoreUpdateRecovery {', 'final class PagecoreStableUpdateRecovery {', $source);
        $arguments = array_map(static fn ($value) => var_export($value, true), array($stateDirectory, $workDirectory, $phpCli, $configFile));
        $script = $source . "\nPagecoreStableUpdateRecovery::launch(__DIR__, " . implode(', ', $arguments) . ");\n" . $marker . "\n";
        return $script === $current || self::writeAtomically($path, $script);
    }

    /** Reconcile an interrupted swap while holding the same lock as apply. */
    public static function recover($siteRoot, $stateDirectory, $workDirectory, $phpCli = '', $configFile = '') {
        if (!self::pending($stateDirectory)) { return true; }
        $journal = self::readJournal($stateDirectory);
        if ($journal === null) { return false; }
        $id = $journal['id'];
        $phase = $journal['phase'];
        $live = $siteRoot . '/cms';
        $staged = $siteRoot . '/cms.new-' . $id;
        $retired = $siteRoot . '/cms.old-' . $id;
        clearstatcache(true);
        if ($phase === 'prepared' && is_dir($retired)) {
            if (!self::engineHealthy($retired, $siteRoot, $phpCli, $configFile)) { return false; }
            if (is_dir($live) && (file_exists($staged) || !@rename($live, $staged))) { return false; }
            if (!@rename($retired, $live)) { return false; }
        }
        if (!self::engineHealthy($live, $siteRoot, $phpCli, $configFile)) { return false; }
        if (function_exists('opcache_reset')) { @opcache_reset(); }

        if ($phase === 'committed') { self::removeFile($stateDirectory . '/maintenance.json'); }
        $clean = self::removeTree($staged) && self::removeTree($retired)
            && self::removeTree($workDirectory . '/work-' . $id);
        return $clean && self::clear($stateDirectory);
    }

    public static function launch($siteRoot, $stateDirectory, $workDirectory, $phpCli = '', $configFile = '') {
        if (PHP_SAPI !== 'cli') {
            http_response_code(404);
            exit;
        }
        if (self::pending($stateDirectory)) {
            $lock = self::lock($stateDirectory);
            if ($lock === null) {
                fwrite(STDERR, "PageCore update recovery is waiting for the active update.\n");
                exit(1);
            }
            try { $recovered = self::recover($siteRoot, $stateDirectory, $workDirectory, $phpCli, $configFile); }
            finally { self::unlock($lock); }
            if (!$recovered) {
                fwrite(STDERR, "PageCore could not recover the interrupted update. The swap journal and backup remain available.\n");
                exit(1);
            }
        }
        if (in_array('--recover', $_SERVER['argv'], true)) {
            exit(self::engineHealthy($siteRoot . '/cms', $siteRoot, $phpCli, $configFile) ? 0 : 1);
        }
        $documentRoot = getenv('PAGECORE_DOCUMENT_ROOT');
        if ($documentRoot === false || $documentRoot === '') { putenv('PAGECORE_DOCUMENT_ROOT=' . $siteRoot); }
        if ($configFile !== '' && getenv('PAGECORE_CONFIG') === false) { putenv('PAGECORE_CONFIG=' . $configFile); }
        try { require $siteRoot . '/cms/update-cli.php'; }
        catch (Throwable $error) {
            fwrite(STDERR, 'PageCore could not start the updater: ' . $error->getMessage() . PHP_EOL);
            exit(2);
        }
    }

    public static function sameRuntimeAvailable($phpCli) {
        return self::runPhp($phpCli, array(
            '-r', 'exit(PHP_SAPI === "cli" && PHP_MAJOR_VERSION === (int)$argv[1] && PHP_MINOR_VERSION === (int)$argv[2] ? 0 : 1);',
            '--', (string) PHP_MAJOR_VERSION, (string) PHP_MINOR_VERSION,
        )) === 0;
    }

    public static function lint($phpCli, array $files) {
        // Keep each command below the Windows command-line limit for long paths.
        foreach (array_chunk($files, 12) as $batch) {
            if (self::runPhp($phpCli, array_merge(array('-l'), $batch)) !== 0) { return false; }
        }
        return true;
    }

    public static function engineHealthy($directory, $siteRoot, $phpCli = '', $configFile = '') {
        $path = $directory . '/engine.php';
        clearstatcache(true, $path);
        if (!is_file($path)) { return false; }
        $configFile = str_replace('\\', '/', $configFile);
        $livePrefix = rtrim(str_replace('\\', '/', realpath($siteRoot) ?: $siteRoot), '/') . '/cms/';
        $prefixMatches = PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($configFile, $livePrefix, strlen($livePrefix)) === 0
            : str_starts_with($configFile, $livePrefix);
        if ($prefixMatches) {
            $configFile = $directory . '/' . substr($configFile, strlen($livePrefix));
        }
        // An early exit(0) in an include must not look like a completed bootstrap.
        $probe = <<<'PHP'
putenv('PAGECORE_DOCUMENT_ROOT=' . $argv[2]);
$_SERVER['DOCUMENT_ROOT'] = $argv[2];
if ($argv[3] !== '') { define('CMS_CONFIG_FILE', $argv[3]); }
require $argv[1];
exit(defined('PAGECORE_VERSION') ? 77 : 1);
PHP;
        return self::runPhp($phpCli, array('-r', $probe, '--', $path, $siteRoot, $configFile)) === 77;
    }

    private static function runPhp($phpCli, array $arguments) {
        foreach (array('proc_open', 'proc_get_status', 'proc_terminate', 'proc_close') as $function) {
            if (!function_exists($function)) { return null; }
        }
        if ($phpCli === '') {
            $phpCli = in_array(PHP_SAPI, array('cli', 'cli-server'), true) ? PHP_BINARY
                : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = array(0 => array('file', $null, 'r'), 1 => array('file', $null, 'a'), 2 => array('file', $null, 'a'));
        try {
            $process = @proc_open(array_merge(array($phpCli, '-d', 'opcache.enable_cli=0'), $arguments), $descriptors, $pipes);
        } catch (Throwable $error) { return null; }
        if (!is_resource($process)) { return null; }
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                proc_close($process);
                return $exit;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);
        proc_terminate($process, 9);
        proc_close($process);
        return null;
    }

    private static function writeAtomically($path, $contents) {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . (str_ends_with($path, '.php') ? '.php' : '.tmp');
        $handle = @fopen($temporary, 'xb');
        if (!$handle) { return false; }
        @chmod($temporary, 0600);
        $written = @fwrite($handle, $contents);
        $complete = $written === strlen($contents) && @fflush($handle) && @fsync($handle);
        fclose($handle);
        if ($complete && @rename($temporary, $path)) { return true; }
        @unlink($temporary);
        return false;
    }

    private static function removeFile($path) {
        return @unlink($path) || (!file_exists($path) && !is_link($path));
    }

    private static function removeTree($directory) {
        if (is_link($directory) || !is_dir($directory)) { return self::removeFile($directory); }
        $entries = @scandir($directory);
        if ($entries === false) { return false; }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..' && !self::removeTree($directory . '/' . $entry)) { return false; }
        }
        return @rmdir($directory);
    }
}
