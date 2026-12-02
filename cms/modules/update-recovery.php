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
    public static function installLauncher($siteRoot, $stateDirectory, $workDirectory) {
        $path = $siteRoot . self::LAUNCHER;
        $marker = '/* PageCore stable update launcher */';
        $source = @file_get_contents(__FILE__);
        if (!is_string($source) || is_link($path)) { return false; }
        $exists = is_file($path);
        $current = $exists ? @file_get_contents($path) : '';
        if (!is_string($current) || ($exists && !str_ends_with(trim($current), $marker))) { return false; }
        // The launcher subsequently loads the new engine, which has its own recovery class.
        $source = str_replace('final class PagecoreUpdateRecovery {', 'final class PagecoreStableUpdateRecovery {', $source);
        $script = $source . "\nPagecoreStableUpdateRecovery::launch(__DIR__, " . var_export($stateDirectory, true)
            . ', ' . var_export($workDirectory, true) . ");\n" . $marker . "\n";
        return $script === $current || self::writeAtomically($path, $script);
    }

    /** Reconcile an interrupted swap while holding the same lock as apply. */
    public static function recover($siteRoot, $stateDirectory, $workDirectory) {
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
            if (!self::engineParses($retired)) { return false; }
            if (is_dir($live) && (file_exists($staged) || !@rename($live, $staged))) { return false; }
            if (!@rename($retired, $live)) { return false; }
        }
        if (!self::engineParses($live)) { return false; }
        if (function_exists('opcache_reset')) { @opcache_reset(); }

        if ($phase === 'committed') { self::removeFile($stateDirectory . '/maintenance.json'); }
        $clean = self::removeTree($staged) && self::removeTree($retired)
            && self::removeTree($workDirectory . '/work-' . $id);
        return $clean && self::clear($stateDirectory);
    }

    public static function launch($siteRoot, $stateDirectory, $workDirectory) {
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
            try { $recovered = self::recover($siteRoot, $stateDirectory, $workDirectory); }
            finally { self::unlock($lock); }
            if (!$recovered) {
                fwrite(STDERR, "PageCore could not recover the interrupted update. The swap journal and backup remain available.\n");
                exit(1);
            }
        }
        if (in_array('--recover', $_SERVER['argv'], true)) {
            exit(self::engineParses($siteRoot . '/cms') ? 0 : 1);
        }
        $documentRoot = getenv('PAGECORE_DOCUMENT_ROOT');
        if ($documentRoot === false || $documentRoot === '') { putenv('PAGECORE_DOCUMENT_ROOT=' . $siteRoot); }
        try { require $siteRoot . '/cms/update-cli.php'; }
        catch (Throwable $error) {
            fwrite(STDERR, 'PageCore could not start the updater: ' . $error->getMessage() . PHP_EOL);
            exit(2);
        }
    }

    private static function engineParses($directory) {
        $path = $directory . '/engine.php';
        clearstatcache(true, $path);
        $source = @file_get_contents($path);
        if (!is_string($source) || !str_starts_with($source, '<?php')) { return false; }
        try { token_get_all($source, TOKEN_PARSE); }
        catch (ParseError $error) { return false; }
        return true;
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
