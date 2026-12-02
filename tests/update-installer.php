<?php

require dirname(__DIR__) . '/cms/modules/update-installer.php';

$failures = array();
function installer_check($condition, $message) { global $failures; if (!$condition) { $failures[] = $message; } }

final class InstallerUnreadableTree {
    public $context;
    private $entries = array();

    public function url_stat($path, $flags) { return stat(__DIR__); }

    public function dir_opendir($path, $options) {
        if ($path !== 'installerunreadable://parent') { return false; }
        $this->entries = array('.', '..', 'nested');
        return true;
    }

    public function dir_readdir() { return array_shift($this->entries) ?? false; }
    public function dir_closedir() { return true; }
}

$oldCommit = str_repeat('a', 40);
$newCommit = str_repeat('b', 40);
$hosts = array('github.com');
$archiveUrl = 'https://github.com/taskscape/Pagecore/releases/download/build-bbbbbbb/pagecore-2.50.1-bbbbbbb.zip';
$root = sys_get_temp_dir() . '/pagecore-installer-' . bin2hex(random_bytes(6));

function installer_stamp($version, $commit, $time) {
    return json_encode(array('schema' => 1, 'version' => $version, 'commit' => $commit, 'commit_time' => $time, 'channel' => 'main'));
}

/** A minimal but structurally real site: public root with cms/ inside it. */
function installer_site($root, $oldCommit) {
    $site = $root . '/site';
    mkdir($site . '/cms/modules', 0700, true);
    file_put_contents($site . '/cms/engine.php', "<?php\ndefine('PAGECORE_VERSION', '2.49.0');\n// old engine\n");
    file_put_contents($site . '/cms/modules/sample.php', "<?php\nfinal class Sample { const V = 'old'; }\n");
    file_put_contents($site . '/cms/build.json', installer_stamp('2.49.0', $oldCommit, '2026-09-04T06:22:11Z'));
    file_put_contents($site . '/cms/config.php', "<?php return array('site' => 'local');\n");
    return $site;
}

/** Build the published archive; $engineSource lets a test ship a broken engine. */
function installer_archive($root, $name, $newCommit, $engineSource, $moduleSource = "<?php\nfinal class Sample { const V = 'new'; }\n", $version = '2.50.1', $time = '2026-09-06T11:02:44Z') {
    $files = array(
        'cms/engine.php' => $engineSource,
        'cms/modules/sample.php' => $moduleSource,
        'cms/build.json' => installer_stamp($version, $newCommit, $time),
        'VERSION' => $version . "\n",
    );
    $entries = array();
    foreach ($files as $path => $contents) { $entries[] = array('path' => $path, 'sha256' => hash('sha256', $contents)); }
    $path = $root . '/' . $name;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $entry => $contents) { $zip->addFromString($entry, $contents); }
    $zip->addFromString('manifest.json', json_encode(array('schema' => 1, 'version' => $version, 'commit' => $newCommit, 'files' => $entries)));
    $zip->close();
    return $path;
}

function installer_feed($archivePath, $archiveUrl, $newCommit, $hosts, $digestOverride = null, $version = '2.50.1', $time = '2026-09-06T11:02:44Z') {
    return PagecoreUpdatePolicy::normalizeFeed(array(
        'schema' => 1,
        'channel' => 'main',
        'version' => $version,
        'commit' => $newCommit,
        'commit_time' => $time,
        'archive_url' => $archiveUrl,
        'archive_sha256' => $digestOverride === null ? hash_file('sha256', $archivePath) : $digestOverride,
        'archive_bytes' => max(10240, (int) filesize($archivePath)),
        'min_php' => '8.3.0',
    ), $hosts);
}

/** A transport that serves one local archive, so the test performs no egress. */
function installer_transport($archivePath, $hosts) {
    return new PagecoreUpdateTransport(array(
        'allowed_hosts' => $hosts,
        'max_bytes' => 26214400,
        'fetcher' => function ($url, $headers, $sink) use ($archivePath) {
            $bytes = (string) file_get_contents($archivePath);
            if ($sink) { fwrite($sink, $bytes); }
            return array('status' => 200, 'headers' => array(), 'body' => $sink ? '' : $bytes, 'bytes' => strlen($bytes));
        },
    ));
}

function installer_make($site, $root, $archivePath, $hosts, $apply = true, $options = array()) {
    return new PagecoreUpdateInstaller(array_merge(array(
        'site_root' => $site,
        'state_dir' => $root . '/private/state',
        'work_dir' => $root . '/private/updates',
        'apply' => $apply,
        'keep' => 2,
        'preserve' => array('config.php'),
        'allowed_hosts' => $hosts,
        'transport' => installer_transport($archivePath, $hosts),
    ), $options));
}

function installer_child(array $arguments, array $environmentOverrides = array()) {
    $environment = null;
    if ($environmentOverrides) {
        $environment = getenv();
        foreach ($environmentOverrides as $name => $value) {
            if ($value === null) { unset($environment[$name]); }
            else { $environment[$name] = $value; }
        }
    }
    $pipes = array();
    $process = proc_open(array_merge(array(PHP_BINARY), $arguments),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
    if (!is_resource($process)) { return array(-1, 'Could not start PHP.'); }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($process), $output);
}

if (($argv[1] ?? '') === '--interrupt-swap') {
    $root = $argv[2];
    $afterRename = (int) $argv[3];
    $site = $root . '/site';
    $archive = $root . '/release.zip';
    $renameCount = 0;
    $rename = function ($source, $destination) use (&$renameCount, $afterRename) {
        $success = rename($source, $destination);
        if ($success && ++$renameCount === $afterRename) { exit(77); }
        return $success;
    };
    $installer = installer_make($site, $root, $archive, $hosts, true, array('rename_directory' => $rename));
    $outcome = $installer->apply(installer_feed($archive, $archiveUrl, $newCommit, $hosts));
    fwrite(STDERR, 'Expected simulated interruption: ' . $outcome->message);
    exit(1);
}

if (in_array('--archive-preflight', $argv, true)) {
    $site = installer_site($root, $oldCommit);
    $attempts = 0;
    try {
        $transport = new PagecoreUpdateTransport(array('allowed_hosts' => $hosts, 'fetcher' => function () use (&$attempts) {
            $attempts++;
            throw new RuntimeException('An unavailable archive format must never be downloaded.');
        }));
        $installer = installer_make($site, $root, null, $hosts, true, array('transport' => $transport));
        $feed = array('archive_url' => $archiveUrl, 'min_php' => '8.3.0', 'archive_bytes' => 10240);
        $checks = array_column($installer->preflight($feed), null, 'id');
        installer_check($checks['archive_support']['ok'] === class_exists('ZipArchive'), 'ZIP preflight accepted a different archive extension.');
        if (!class_exists('ZipArchive')) {
            $result = $installer->apply($feed, array('version' => '2.49.0'));
            installer_check($result->status === 'blocked' && $result->stage === 'preflight' && $attempts === 0, 'ZIP preflight did not block before download.');
            installer_check(str_contains($result->message, 'ZipArchive'), 'ZIP preflight did not identify the missing extension.');
        }
        $feed['archive_url'] = 'https://github.com/taskscape/Pagecore/releases/download/build-bbbbbbb/pagecore.TAR.GZ?download=1';
        $checks = array_column($installer->preflight($feed), null, 'id');
        installer_check($checks['archive_support']['ok'] === (class_exists('PharData') && extension_loaded('zlib')), 'Tar.gz preflight checked the wrong extensions.');
    } finally {
        PagecoreUpdateFiles::removeTree($root);
    }
    if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL); exit(1); }
    exit(0);
}

$goodEngine = "<?php\nrequire_once __DIR__ . '/modules/sample.php';\ndefine('PAGECORE_VERSION', '2.50.1');\n// new engine\n";
$brokenEngine = "<?php\nfunction broken( {\n";

/* ------------------------------------------------------------- happy path */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$feed = installer_feed($archive, $archiveUrl, $newCommit, $hosts);
$installed = PagecoreUpdatePolicy::normalizeBuild(json_decode(file_get_contents($site . '/cms/build.json'), true));

installer_check($feed !== null && $installed !== null, 'The test fixtures did not normalize.');
$outcome = installer_make($site, $root, $archive, $hosts)->apply($feed);
installer_check($outcome->ok && $outcome->status === 'applied', 'A valid update did not apply: ' . $outcome->message);
installer_check(strpos((string) file_get_contents($site . '/cms/engine.php'), 'new engine') !== false, 'The engine was not replaced.');
installer_check(strpos((string) file_get_contents($site . '/cms/modules/sample.php'), "'new'") !== false, 'A nested module was not replaced.');
installer_check(file_get_contents($site . '/cms/config.php') === "<?php return array('site' => 'local');\n", 'The local configuration was not preserved.');
installer_check(is_file($site . '/cms/build.json'), 'The new build stamp is missing.');

$leftovers = array_filter((array) scandir($site), function ($entry) { return strncmp($entry, 'cms.', 4) === 0; });
installer_check($leftovers === array(), 'Staging or retired directories were left in the site root.');
installer_check(!PagecoreUpdateState::maintenanceActive($root . '/private/state'), 'The maintenance flag was not cleared.');

$snapshots = installer_make($site, $root, $archive, $hosts)->snapshots();
installer_check(count($snapshots) === 1 && $snapshots[0]['version'] === '2.49.0', 'A rollback snapshot of the previous engine was not kept.');
installer_check(strpos((string) file_get_contents($snapshots[0]['path'] . '/engine.php'), 'old engine') !== false, 'The snapshot does not hold the previous engine.');
installer_check(PagecoreUpdateFiles::listTree($snapshots[0]['path']) === array('build.json', 'config.php', 'engine.php', 'modules/sample.php'),
    'The published snapshot does not contain the complete previous tree.');
installer_check(file_get_contents($snapshots[0]['path'] . '/config.php') === "<?php return array('site' => 'local');\n"
    && str_contains(file_get_contents($snapshots[0]['path'] . '/modules/sample.php'), "'old'"),
    'The published snapshot did not preserve the previous module and configuration bytes.');
PagecoreUpdateFiles::removeTree($root);

/* ---------------------------------------------- incomplete snapshot scans */
stream_wrapper_register('installerunreadable', InstallerUnreadableTree::class);
try {
    foreach (array('unreadable-root', 'parent') as $source) {
        $source = 'installerunreadable://' . $source;
        $target = $root . '/snapshot';
        installer_check(is_dir($source) && PagecoreUpdateFiles::listTree($source) === null,
            'A failed directory scan was indistinguishable from an empty tree: ' . $source);
        installer_check(!PagecoreUpdateFiles::copyTree($source, $target) && !file_exists($target),
            'An incomplete tree was reported as copied: ' . $source);
    }
} finally {
    stream_wrapper_unregister('installerunreadable');
    PagecoreUpdateFiles::removeTree($root);
}

/* ---------------------------------------- a stale decision cannot downgrade */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'older.zip', $newCommit, $goodEngine);
$older = installer_feed($archive, $archiveUrl, $newCommit, $hosts);
$latestCommit = str_repeat('c', 40);
$latestTime = '2026-09-07T06:22:11Z';
$latestArchive = installer_archive($root, 'latest.zip', $latestCommit, str_replace('2.50.1', '2.50.2', $goodEngine),
    '<?php final class Sample { const V = "latest"; }', '2.50.2', $latestTime);
$latest = installer_feed($latestArchive, $archiveUrl, $latestCommit, $hosts, null, '2.50.2', $latestTime);
$environment = array('unattended' => true, 'allow_downgrade' => false);
installer_check(PagecoreUpdatePolicy::decide($installed, $older, $environment)['decision'] === 'available',
    'The older pending request did not start with an eligible build.');
$installer = installer_make($site, $root, $latestArchive, $hosts);
installer_check($installer->apply($latest, $environment)->ok, 'The newer request did not apply.');
$result = installer_make($site, $root, $archive, $hosts)->apply($older, $environment);
installer_check($result->status === 'blocked' && $result->stage === 'policy' && str_starts_with($result->from, '2.50.2'),
    'A delayed request did not reevaluate the installed build.');
installer_check($installer->apply($latest, $environment)->status === 'up_to_date', 'A duplicate build update did not become a no-op.');
installer_check(PagecoreUpdatePolicy::readInstalledBuild($site . '/cms')['commit'] === $latestCommit,
    'The delayed request replaced the newer engine.');
installer_check(count($installer->snapshots()) === 1 && $installer->snapshots()[0]['version'] === '2.49.0',
    'Rejected or duplicate releases created additional snapshots.');
PagecoreUpdateFiles::removeTree($root);

/* ----------------------------------------- process termination during swap */
foreach (array(array(1, false), array(2, false), array(2, true)) as list($afterRename, $recordCommitted)) {
    mkdir($root, 0700, true);
    $site = installer_site($root, $oldCommit);
    $archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
    $state = $root . '/private/state';
    $launcher = $site . PagecoreUpdateRecovery::LAUNCHER;
    list($status, $output) = installer_child(array(__FILE__, '--interrupt-swap', $root, (string) $afterRename));
    installer_check($status === 77, 'The update did not reach the simulated interruption: ' . $output);
    clearstatcache(true);
    installer_check(is_file($launcher) && is_file($site . '/cms/engine.php') === ($afterRename === 2),
        'The interrupted fixture did not leave the intended engine state.');
    installer_check(PagecoreUpdateState::maintenanceActive($state, time() + PagecoreUpdateState::MAINTENANCE_SECONDS + 1),
        'An interrupted swap stopped reporting maintenance before recovery.');

    $lock = PagecoreUpdateState::lock($state);
    list($status, $output) = installer_child(array($launcher, '--recover'));
    installer_check($status === 1 && str_contains($output, 'active update'), 'The recovery launcher ignored the live update lock.');
    if ($recordCommitted) {
        // Model termination after verification was written but before cleanup started.
        $retired = glob($site . '/cms.old-*');
        $identifier = basename($retired[0]);
        installer_check(PagecoreUpdateRecovery::writeJournal($state, substr($identifier, strlen('cms.old-')), 'committed'),
            'The test could not record the successful verification.');
        installer_check(is_file(PagecoreUpdateState::maintenancePath($state)) && !PagecoreUpdateState::maintenanceActive($state),
            'Committed cleanup kept admin writes blocked while the old marker remained.');
    }
    PagecoreUpdateState::unlock($lock);

    list($status, $output) = installer_child(array($launcher, '--recover'));
    $expectedVersion = $recordCommitted ? '2.50.1' : '2.49.0';
    installer_check($status === 0, 'Standalone recovery failed: ' . $output);
    installer_check(!PagecoreUpdateState::maintenanceActive($state) && glob($site . '/cms.*') === array(),
        'Recovery left temporary directories or a maintenance marker.');
    installer_check(PagecoreUpdatePolicy::readInstalledBuild($site . '/cms')['version'] === $expectedVersion,
        'Recovery did not leave the intended engine live.');
    $snapshots = installer_make($site, $root, $archive, $hosts)->snapshots();
    installer_check(count($snapshots) === 1 && is_file($snapshots[0]['path'] . '/engine.php'),
        'Recovery lost the pre-update snapshot.');

    file_put_contents($site . '/cms/update-cli.php', '<?php require ' . var_export(dirname(__DIR__) . '/cms/modules/update-recovery.php', true)
        . '; echo getenv("PAGECORE_DOCUMENT_ROOT");');
    list($status, $output) = installer_child(array($launcher), array('PAGECORE_DOCUMENT_ROOT' => null));
    installer_check($status === 0 && $output === realpath($site), 'The stable launcher did not default the CLI document root: ' . $output);
    list($status, $output) = installer_child(array($launcher), array('PAGECORE_DOCUMENT_ROOT' => $root));
    installer_check($status === 0 && $output === $root, 'The stable launcher changed the specified CLI document root: ' . $output);
    PagecoreUpdateFiles::removeTree($root);
}

/* --------------------------------------- deferred cleanup permits mutations */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$state = $root . '/private/state';
$marker = PagecoreUpdateState::maintenancePath($state);
$rename = function ($source, $destination) use ($site, $marker) {
    $success = rename($source, $destination);
    if ($success && $destination === $site . '/cms' && str_starts_with(basename($source), 'cms.new-')) {
        // A directory at the old marker path makes its removal fail across platforms.
        unlink($marker);
        mkdir($marker);
    }
    return $success;
};
$installer = installer_make($site, $root, $archive, $hosts, true, array('rename_directory' => $rename));
$outcome = $installer->apply(installer_feed($archive, $archiveUrl, $newCommit, $hosts));
installer_check($outcome->ok && PagecoreUpdateRecovery::pending($state) && !PagecoreUpdateState::maintenanceActive($state),
    'Failed committed cleanup should retain its journal and allow edits.');
installer_check(PagecoreUpdatePolicy::readInstalledBuild($site . '/cms')['commit'] === $newCommit,
    'Failed committed cleanup reverted the verified engine.');
rmdir($marker);
list($status, $output) = installer_child(array($site . PagecoreUpdateRecovery::LAUNCHER, '--recover'));
installer_check($status === 0 && !PagecoreUpdateRecovery::pending($state), 'The launcher failed to retry committed cleanup: ' . $output);
PagecoreUpdateFiles::removeTree($root);

/* ------------------------------------------ deployment CLI configuration */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$repo = dirname(__DIR__);
$config = $root . '/config.php';
$template = $root . '/config-template.php';
copy($repo . '/deployment/pagecore-config.php.example', $template);
$configSource = '<?php $config = require ' . var_export($template, true) . '; '
    . '$config["uploads_url"] = "/uploads"; $config["max_template_files"] = 200; '
    . '$config["password_hash"] = password_hash("test-only password", PASSWORD_BCRYPT); ';
$environment = array('PAGECORE_CONFIG' => $config, 'PAGECORE_DOCUMENT_ROOT' => $site);
$cli = array($repo . '/cms/update-cli.php', '--prepare-recovery');
file_put_contents($config, $configSource . '$config["update_channel"] = "off"; return $config;');
list($status, $output) = installer_child($cli, $environment);
installer_check($status === 2 && str_contains($output, 'enabled update channel') && !is_file($site . PagecoreUpdateRecovery::LAUNCHER),
    'Preparing recovery with updates switched off should report failure: ' . $output);
file_put_contents($config, $configSource . '$config["update_apply"] = true; return $config;');
list($status, $output) = installer_child($cli, $environment);
installer_check($status === 0 && is_file($site . PagecoreUpdateRecovery::LAUNCHER), 'The documented preparation failed: ' . $output);
PagecoreUpdateFiles::removeTree($root);

/* ------------------------------------------------ checksum mismatch aborts */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$badFeed = installer_feed($archive, $archiveUrl, $newCommit, $hosts, str_repeat('d', 64));
$outcome = installer_make($site, $root, $archive, $hosts)->apply($badFeed, $installed);
installer_check(!$outcome->ok && $outcome->stage === 'download', 'A checksum mismatch was not caught at download.');
installer_check(strpos((string) file_get_contents($site . '/cms/engine.php'), 'old engine') !== false, 'A failed download modified the live engine.');
PagecoreUpdateFiles::removeTree($root);

/* --------------------------------------- staged PHP validation before swap */
foreach (array(
    array($brokenEngine, '<?php echo "fixture";', 'engine.php did not parse'),
    array(file_get_contents(dirname(__DIR__) . '/cms/engine.php'), '<?php echo "fixture";', 'runtime.php'),
    array($goodEngine, "<?php require_once __DIR__ . '/missing.php';", 'missing.php'),
    array($goodEngine, '<?php function broken( {', 'modules/sample.php did not parse'),
    array($goodEngine, "<?php\ndefine('LINT_FIXTURE', true);\ndeclare(strict_types=1);", 'could not compile cms/modules/sample.php'),
    array($goodEngine . "throw new RuntimeException('Runtime startup failed.');\n", '<?php echo "";', 'could not start with the site configuration'),
) as $invalidRelease) {
    mkdir($root, 0700, true);
    $site = installer_site($root, $oldCommit);
    $archive = installer_archive($root, 'broken.zip', $newCommit, $invalidRelease[0], $invalidRelease[1]);
    $feed = installer_feed($archive, $archiveUrl, $newCommit, $hosts);
    $rename = function () { throw new RuntimeException('An invalid staged engine must never enter the swap.'); };
    $installer = installer_make($site, $root, $archive, $hosts, true, array('rename_directory' => $rename));
    $outcome = $installer->apply($feed, $installed);
    installer_check(!$outcome->ok && $outcome->stage === 'validate' && str_contains($outcome->message, $invalidRelease[2]), 'Bad staged PHP was not rejected before the swap: ' . $outcome->message);
    installer_check(str_contains((string) file_get_contents($site . '/cms/engine.php'), 'old engine'), 'A validation failure changed the live engine.');
    installer_check(glob($site . '/cms.*') === array(), 'A validation failure left staging or retired files.');
    installer_check($installer->snapshots() === array(), 'A validation failure created a rollback snapshot.');
    PagecoreUpdateFiles::removeTree($root);
}

/* --------------------------------------- standalone recovery checks boot */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$installer = installer_make($site, $root, $archive, $hosts);
installer_check($installer->prepareRecovery(), 'Could not prepare the launcher for the runtime regression.');
file_put_contents($site . '/cms/engine.php', "<?php\ndefine('PAGECORE_VERSION', '2.49.0');\ndeclare(strict_types=1);\n");
list($status, $output) = installer_child(array($site . PagecoreUpdateRecovery::LAUNCHER, '--recover'));
installer_check($status === 1, 'The launcher reported that a compile-broken engine was healthy: ' . $output);
PagecoreUpdateFiles::removeTree($root);

/* --------------------------------------------- postcheck triggers rollback */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$feed = installer_feed($archive, $archiveUrl, $newCommit, $hosts);
$rename = function ($source, $destination) use ($site) {
    $renamed = rename($source, $destination);
    if ($renamed && $destination === $site . '/cms' && str_starts_with(basename($source), 'cms.new-')) {
        unlink($destination . '/modules/sample.php');
    }
    return $renamed;
};
$outcome = installer_make($site, $root, $archive, $hosts, true, array('rename_directory' => $rename))->apply($feed, $installed);
installer_check(!$outcome->ok && $outcome->stage === 'postcheck', 'A file lost during the swap was not caught: ' . $outcome->stage);
installer_check(strpos((string) file_get_contents($site . '/cms/engine.php'), 'old engine') !== false, 'The previous engine was not restored.');
installer_check(file_get_contents($site . '/cms/config.php') === "<?php return array('site' => 'local');\n", 'Rollback lost the local configuration.');
$leftovers = array_filter((array) scandir($site), function ($entry) { return strncmp($entry, 'cms.', 4) === 0; });
installer_check($leftovers === array(), 'Rollback left staging directories behind.');
installer_check(!PagecoreUpdateState::maintenanceActive($root . '/private/state'), 'Rollback left the maintenance flag set.');
PagecoreUpdateFiles::removeTree($root);

/* --------------------------------------------- rollback failure is durable */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$feed = installer_feed($archive, $archiveUrl, $newCommit, $hosts);
$rename = function ($source, $destination) use ($site) {
    if ($destination === $site . '/cms') { return false; }
    return rename($source, $destination);
};
$installer = installer_make($site, $root, $archive, $hosts, true, array('rename_directory' => $rename));
$outcome = $installer->apply($feed, $installed);
$retired = glob($site . '/cms.old-*');
$staged = glob($site . '/cms.new-*');
installer_check(!$outcome->ok && $outcome->stage === 'rollback' && str_contains($outcome->message, 'Automatic rollback failed'), 'An unsuccessful restore was not reported.');
installer_check(count($retired) === 1 && count($staged) === 1 && is_file($retired[0] . '/engine.php') && is_file($staged[0] . '/engine.php'), 'Failed rollback removed a recoverable engine.');
installer_check(count($retired) === 1 && str_contains($outcome->message, basename($retired[0])), 'Failed rollback did not identify the retired engine.');
installer_check(!is_dir($site . '/cms') && PagecoreUpdateState::maintenanceActive($root . '/private/state'), 'Failed rollback cleared maintenance while the live CMS was unavailable.');
installer_check(count($installer->snapshots()) === 1, 'Failed rollback removed the rollback snapshot.');
PagecoreUpdateFiles::removeTree($root);

/* ------------------------------------------------------- disabled and busy */
mkdir($root, 0700, true);
$site = installer_site($root, $oldCommit);
$archive = installer_archive($root, 'release.zip', $newCommit, $goodEngine);
$feed = installer_feed($archive, $archiveUrl, $newCommit, $hosts);

$installer = installer_make($site, $root, $archive, $hosts);
installer_check(!$installer->isCheckout() && $installer->prepareRecovery()
    && is_file($site . PagecoreUpdateRecovery::LAUNCHER), 'The stable launcher could not be prepared before an apply.');
$outcome = installer_make($site, $root, $archive, $hosts, false)->apply($feed, $installed);
installer_check(!$outcome->ok && $outcome->status === 'blocked', 'An update ran while update_apply was disabled.');
installer_check(strpos((string) file_get_contents($site . '/cms/engine.php'), 'old engine') !== false, 'A disabled instance still modified its engine.');

$lock = PagecoreUpdateState::lock($root . '/private/state');
installer_check($lock !== null, 'The update lock could not be taken.');
installer_check(!$installer->prepareRecovery(), 'Launcher preparation ignored the apply lock.');
$outcome = installer_make($site, $root, $archive, $hosts)->apply($feed, $installed);
installer_check(!$outcome->ok && $outcome->status === 'busy', 'A second concurrent update was not refused.');
PagecoreUpdateState::unlock($lock);

$outcome = installer_make($site, $root, $archive, $hosts)->apply($feed, $installed);
installer_check($outcome->ok, 'The update did not proceed once the lock was released.');
PagecoreUpdateFiles::removeTree($root);

/* -------------------------------------------------- post-swap code loading */
// Nothing the installer needs may be loaded after the directory swap.
installer_check(PagecoreUpdateInstaller::warm(), 'Installer dependencies were not all loaded before the swap.');

$pipes = array();
$process = proc_open(array(PHP_BINARY, '-n', __FILE__, '--archive-preflight'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
if (is_resource($process)) {
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    installer_check(proc_close($process) === 0, 'Archive preflight without php.ini failed: ' . $output);
} else {
    installer_check(false, 'Could not start the archive preflight without php.ini.');
}

if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL); exit(1); }
fwrite(STDOUT, "PASS: installer verifies staged PHP and archive support, preserves configuration, and checks rollback outcomes\n");
