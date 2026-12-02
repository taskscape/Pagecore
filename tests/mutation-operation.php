<?php
if (($argv[1] ?? '') === 'fixture-request') {
    putenv('PAGECORE_CONFIG=' . $argv[2]);
    $request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $_GET = array('action' => $request['action']) + $request['query'];
    $_POST = $request['body'];
    $_SERVER['REQUEST_METHOD'] = $request['method'];
    $_SERVER['HTTP_X_CMS_TOKEN'] = 'fixture-token';
    $_SESSION = array('cms_auth' => true, 'cms_csrf' => 'fixture-token');
    $GLOBALS['PAGECORE_WRITE_FAILURES'] = $request['write_failures'];
    register_shutdown_function(function () { fwrite(STDOUT, "\n" . http_response_code()); });
    require dirname(__DIR__) . '/cms/api.php';
    exit;
}

if (($argv[1] ?? '') === 'fixture-rebuild') {
    putenv('PAGECORE_CONFIG=' . $argv[2]);
    require dirname(__DIR__) . '/cms/engine.php';
    file_put_contents($argv[3], 'ready');
    echo json_encode(cms_rebuild_posts_cache(), JSON_THROW_ON_ERROR);
    exit;
}

require dirname(__DIR__) . '/cms/engine.php';

$failures = array();
function check_operation($condition, $message) {
    global $failures;
    if (!$condition) { $failures[] = $message; }
}

function start_operation_child($mode, array $arguments, $input = '') {
    $command = array_merge(array(PHP_BINARY, __FILE__, $mode), $arguments);
    $child = proc_open($command, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes);
    if (!is_resource($child)) { throw new RuntimeException('Could not launch the isolated fixture.'); }
    if ($input !== '') { fwrite($pipes[0], $input); }
    fclose($pipes[0]);
    return array($child, $pipes);
}

function finish_operation_child(array $worker) {
    list($child, $pipes) = $worker;
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($child) !== 0) { throw new RuntimeException('Fixture process failed: ' . $errors); }
    return array($output, $errors);
}

function request_operation($configFile, $action, array $parameters, $method = 'POST', array $writeFailures = array()) {
    $input = json_encode(array(
        'action' => $action, 'method' => $method, 'write_failures' => $writeFailures,
        'query' => $method === 'GET' ? $parameters : array(),
        'body' => $method === 'POST' ? $parameters : array(),
    ), JSON_THROW_ON_ERROR);
    list($output, $errors) = finish_operation_child(start_operation_child('fixture-request', array($configFile), $input));
    $statusOffset = strrpos($output, "\n");
    $response = json_decode(substr($output, 0, $statusOffset), true);
    if (!is_array($response)) { throw new RuntimeException("Invalid fixture response for $action: " . $output . $errors); }
    clearstatcache(true);
    return array((int) substr($output, $statusOffset + 1), $response, $errors);
}

$root = sys_get_temp_dir() . '/pagecore-operation-' . bin2hex(random_bytes(5));
$content = $root . '/content';
mkdir($content . '/posts', 0700, true);
mkdir($content . '/pages', 0700, true);
$GLOBALS['CMS_CONFIG'] = array_replace($GLOBALS['CMS_CONFIG'], array(
    'content_dir' => $content, 'backup_dir' => $content . '/.backups', 'site_root' => $root,
    'site_url' => 'https://example.test', 'generated_dir' => $root . '/generated',
    'audit_enabled' => false, 'login_rate_limit_dir' => $content . '/.state', 'update_state_dir' => $content . '/.state',
    'update_work_dir' => $content . '/.updates', 'uploads_dir' => $root . '/uploads', 'backup_keep' => 3,
    'search_pages' => array('/' => array('Home', 'Page', 'home/hero')),
    'categories' => array('news' => array('News', '/news/')),
));
$configFile = $root . '/config.php';
file_put_contents($configFile, '<?php return ' . var_export($GLOBALS['CMS_CONFIG'], true) . ';');
$postPath = $content . '/posts/example.md';
$postData = "---\ntitle: Example\ndate: 2026-08-01\ncategory: news\n---\nBody\n";
file_put_contents($postPath, $postData);

$baseline = cms_regenerate_indexes();
check_operation(!empty($baseline['ok']), 'Baseline artifact generation must succeed.');
$paths = cms_generated_artifact_paths();
$expected = cms_file_snapshot($paths);

foreach (array_map('basename', $paths) as $artifact) {
    $GLOBALS['PAGECORE_WRITE_FAILURES'] = array($artifact);
    $result = cms_regenerate_indexes();
    check_operation(empty($result['ok']), $artifact . ' failure must be reported.');
    check_operation(cms_file_snapshot($paths) === $expected, $artifact . ' failure must restore every generated artifact.');
}
unset($GLOBALS['PAGECORE_WRITE_FAILURES']);
$repair = cms_regenerate_indexes();
check_operation(!empty($repair['ok']), 'The idempotent repair pass must succeed.');

$scan = cms_scan_posts();
$editedPost = str_replace('Example', 'Updated', $postData);
$mtime = filemtime($postPath);
file_put_contents($postPath, $editedPost);
touch($postPath, $mtime);
check_operation(!cms_posts_index_fresh(), 'An equal-length edit with the same timestamp must make the real index stale.');
$installedStale = cms_with_resource_lock('generated-indexes', function () use ($scan) {
    return cms_write_posts_snapshot_locked($scan);
});
check_operation(!$installedStale && cms_file_snapshot($paths) === $expected, 'A stale scan must not replace the cached listing.');

$workers = cms_with_resource_lock('generated-indexes', function () use ($root, $configFile, $postPath, $postData) {
    $workers = array();
    $markers = array($root . '/worker-a', $root . '/worker-b');
    foreach ($markers as $marker) {
        $workers[] = start_operation_child('fixture-rebuild', array($configFile, $marker));
    }
    $deadline = microtime(true) + 10;
    while ((!is_file($markers[0]) || !is_file($markers[1])) && microtime(true) < $deadline) {
        usleep(10000);
        clearstatcache();
    }
    check_operation(is_file($markers[0]) && is_file($markers[1]), 'Both rebuild workers must reach the shared lock.');
    check_operation(!cms_posts_index_fresh(), 'A competing rebuild wrote before the shared lock was released.');
    file_put_contents($postPath, str_replace('Example', 'After lock', $postData));
    return $workers;
});
foreach ($workers as $worker) {
    list($output, ) = finish_operation_child($worker);
    $posts = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    check_operation(($posts[0]['title'] ?? null) === 'After lock', 'Parallel rebuilds must return the listing after lock acquisition.');
}
check_operation(cms_posts_index_fresh() && (cms_read_posts_cache()[0]['title'] ?? '') === 'After lock',
    'Parallel rebuilds must replace the stale index with a matched index and manifest.');
file_put_contents($postPath, $postData);
cms_regenerate_indexes();

$key = 'post:example';
$publishedRevision = hash('sha256', $postData);
list($status, $draftResponse) = request_operation($configFile, 'save-draft', array(
    'key' => $key, 'revision' => 'missing', 'markdown' => 'A newer draft',
));
$draftPath = cms_draft_path('post', 'example', true);
$draftData = $draftPath ? file_get_contents($draftPath) : null;
$draftRevision = $draftResponse['draft']['revision'] ?? '';
check_operation($status === 200 && $draftData !== null && $draftRevision !== '', 'Saving a draft must return its revision.');
$publish = array('key' => $key, 'revision' => $publishedRevision, 'markdown' => 'Published changes', 'title' => 'This changes the posts index');
list($status, ) = request_operation($configFile, 'publish', $publish + array('draft_revision' => 'missing'));
check_operation($status === 409 && file_get_contents($postPath) === $postData && file_get_contents($draftPath) === $draftData,
    'Publishing with a stale missing-draft token must preserve both files.');
list($status, ) = request_operation($configFile, 'publish', array('key' => $key, 'revision' => $publishedRevision, 'markdown' => "Body\n"));
check_operation($status === 200 && file_get_contents($postPath) === $postData && file_get_contents($draftPath) === $draftData,
    'Publishing the existing body without a draft token must preserve the separate draft.');

$searchPath = $root . '/generated/search-index.json';
unlink($searchPath);
mkdir($searchPath);
$transactionPaths = array_merge($paths, array($postPath, $draftPath));
$before = cms_file_snapshot($transactionPaths);
$history = cms_revisions('posts/example');
list($status, $failure, $logs) = request_operation($configFile, 'publish', $publish + array('draft_revision' => $draftRevision));
check_operation($status === 500 && str_contains($failure['error'], 'No changes were published') && str_contains($logs, 'rollback succeeded'),
    'The API must report a rolled-back publish when a filesystem warning throws.');
check_operation(cms_file_snapshot($transactionPaths) === $before && is_dir($searchPath) && cms_revisions('posts/example') === $history,
    'The failed publish must preserve the published body, draft, index, manifest, sitemap, and revision history.');
rmdir($searchPath);
cms_regenerate_indexes();

$backupDir = $content . '/.backups/posts';
foreach (glob($backupDir . '/example.*.md') as $backup) { unlink($backup); }
for ($day = 1; $day <= 3; $day++) {
    $backup = $backupDir . '/example.2026010' . $day . '-000000.0000.md';
    file_put_contents($backup, str_replace('Body', 'Revision ' . $day, $postData));
}
$history = cms_revisions('posts/example');
$oldest = end($history)['id'];
$restore = array('key' => $key, 'expected_revision' => $publishedRevision, 'revision' => $oldest, 'draft_revision' => $draftRevision);
$before = cms_file_snapshot($transactionPaths);
list($status, ) = request_operation($configFile, 'restore', $restore, 'POST', array('sitemap.xml'));
check_operation($status === 500 && cms_revisions('posts/example') === $history && cms_file_snapshot($transactionPaths) === $before,
    'An artifact write failure during restore must preserve every revision as well as source and generated files.');
list($status, $restored) = request_operation($configFile, 'restore', $restore);
check_operation($status === 200 && ($restored['markdown'] ?? '') === "Revision 1\n" && !is_file($draftPath),
    'Restoring the oldest retained revision must publish its captured bytes and clear the matched draft.');
$retained = cms_revisions('posts/example');
check_operation(count($retained) === 3 && file_get_contents(cms_revision_path($retained[0]['id'])) === $postData,
    'Successful restore must prune after commit while retaining the former published body.');

$rel = 'featured.png';
mkdir($root . '/uploads');
$image = $root . '/uploads/' . $rel;
file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/PSsAAAAASUVORK5CYII='));
$url = cms_media_url($rel);
$pagePath = $content . '/pages/home/hero.md';
mkdir(dirname($pagePath), 0700, true);
mkdir(dirname($draftPath), 0700, true);
file_put_contents($postPath, str_replace("---\nBody", "image: $url\n---\nBody", $postData));
file_put_contents($pagePath, "---\nimage: " . cms_absolute_url($url) . "\n---\nPage body");
file_put_contents($draftPath, "---\nimage: \"$url\"\n---\nSaved draft");
list($status, $impact) = request_operation($configFile, 'media-impact', array('rel' => $rel), 'GET');
$sources = array_column($impact['references'] ?? array(), 'source');
sort($sources);
check_operation($status === 200 && $sources === array('.drafts/posts/example.md', 'pages/home/hero.md', 'posts/example.md'),
    'The media impact endpoint must list featured images referenced by posts, pages and drafts.');
list($status, ) = request_operation($configFile, 'delete-media', array('rel' => $rel, 'revision' => hash_file('sha256', $image)));
check_operation($status === 409 && is_file($image), 'Ordinary deletion must preserve the featured image while content references it.');

$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $entry) { $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()); }
@rmdir($root);

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "Observable mutation checks passed.\n";
