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
    if (isset($argv[3])) { file_put_contents($argv[3], 'ready'); }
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

function start_operation_request($configFile, $action, array $parameters, $method = 'POST', array $writeFailures = array(), $marker = null) {
    $input = json_encode(array(
        'action' => $action, 'method' => $method, 'write_failures' => $writeFailures,
        'query' => $method === 'GET' ? $parameters : array(),
        'body' => $method === 'POST' ? $parameters : array(),
    ), JSON_THROW_ON_ERROR);
    $args = $marker === null ? array($configFile) : array($configFile, $marker);
    return start_operation_child('fixture-request', $args, $input);
}

function finish_operation_request(array $worker) {
    list($output, $errors) = finish_operation_child($worker);
    $statusOffset = strrpos($output, "\n");
    $response = json_decode(substr($output, 0, $statusOffset), true);
    if (!is_array($response)) { throw new RuntimeException('Invalid fixture response: ' . $output . $errors); }
    clearstatcache(true);
    return array((int) substr($output, $statusOffset + 1), $response, $errors);
}

function request_operation($configFile, $action, array $parameters, $method = 'POST', array $writeFailures = array()) {
    return finish_operation_request(start_operation_request($configFile, $action, $parameters, $method, $writeFailures));
}

/** Simulate a rename after the first open by serving the replacement to every later reader. */
final class OperationNavRaceStream {
    public $context;
    public static array $versions = array();
    public static int $opens = 0;
    private string $bytes = '';
    private int $offset = 0;

    public function url_stat($path, $flags) { return array('mode' => 0100644); }
    public function stream_open($path, $mode, $options, &$openedPath) {
        $this->bytes = self::$versions[min(self::$opens++, 1)];
        return true;
    }
    public function stream_stat() { return array('size' => strlen($this->bytes)); }
    public function stream_read($count) {
        $bytes = substr($this->bytes, $this->offset, $count);
        $this->offset += strlen($bytes);
        return $bytes;
    }
    public function stream_eof() { return $this->offset >= strlen($this->bytes); }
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
$legacyPost = $content . '/posts/legacy-tags.md';
file_put_contents($legacyPost, str_replace("---\nBody", "tags: \xa3\xf3\x64\x9f\n---\nBody", $postData));
list($status, $legacyPublish, $legacyLogs) = request_operation($configFile, 'publish', array(
    'key' => $key, 'revision' => $publishedRevision, 'markdown' => 'Unrelated post updated',
));
check_operation($status === 200 && ($legacyPublish['markdown'] ?? '') === 'Unrelated post updated'
    && str_contains($legacyLogs, 'legacy-tags.md') && cms_post('legacy-tags') === null
    && !in_array('legacy-tags', array_column(cms_posts(), 'slug'), true),
    'An invalid UTF-8 post must be diagnosed and quarantined without preventing another post from publishing.');
unlink($legacyPost);
file_put_contents($postPath, $postData);
cms_regenerate_indexes();
$stalePost = cms_content_inventory()['posts'][0];
list($status, $draftResponse) = request_operation($configFile, 'save-draft', array(
    'key' => $key, 'revision' => 'missing', 'base_revision' => $publishedRevision, 'markdown' => 'A newer draft',
));
$draftPath = cms_draft_path('post', 'example', true);
$draftData = $draftPath ? file_get_contents($draftPath) : null;
$draftRevision = $draftResponse['draft']['revision'] ?? '';
check_operation($status === 200 && $draftData !== null && $draftRevision !== ''
    && $draftResponse['draft']['base_revision'] === $publishedRevision && $draftResponse['draft']['markdown'] === 'A newer draft',
    'Saving a draft must return its revision and captured published base without exposing the storage footer.');
list($status, ) = request_operation($configFile, 'delete-post', array(
    'slug' => 'example', 'revision' => $stalePost['revision'], 'draft_revision' => $stalePost['draft_revision'],
));
check_operation($status === 409 && file_get_contents($postPath) === $postData && file_get_contents($draftPath) === $draftData,
    'A post delete from an inventory that predates the draft must preserve published and draft bytes.');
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

file_put_contents($postPath, $postData);
unlink($draftPath);
$reference = "![Cover][hero]\n\n[hero]: https://EXAMPLE.test:443/cms/media-file.php?view=1&path=$rel\n";
file_put_contents($pagePath, $reference);
list($status, $impact) = request_operation($configFile, 'media-impact', array('rel' => $rel), 'GET');
check_operation($status === 200 && array_column($impact['references'], 'source') === array('pages/home/hero.md')
    && str_contains(cms_render_markdown($reference), '<img src='), 'The endpoint must find the same reference-style image as the renderer.');
list($status, ) = request_operation($configFile, 'delete-media', array('rel' => $rel, 'revision' => hash_file('sha256', $image)));
check_operation($status === 409 && is_file($image), 'A reference-style image must prevent file deletion.');
$backup = cms_backup('pages/home/hero', $reference);
file_put_contents($pagePath, 'No image remains in the current page.');
list($status, $impact) = request_operation($configFile, 'media-impact', array('rel' => $rel), 'GET');
check_operation($status === 200 && array_column($impact['references'], 'type') === array('revision'),
    'A reference in a restorable revision must still block deletion.');
if ($backup !== false) { unlink($backup); }

foreach (array('/cms/./media-file.php?path=' . $rel, '../../../cms/media-file.php?path=' . $rel,
    '../../../sample-site/working-uploads/' . $rel) as $relativeMedia) {
    file_put_contents($postPath, $postData . "\n![Cover]($relativeMedia)\n");
    [$status, $impact] = request_operation($configFile, 'media-impact', array('rel' => $rel), 'GET');
    check_operation($status === 200 && array_column($impact['references'], 'source') === array('posts/example.md'),
        'A managed asset must be found through the post URL and equivalent path ' . $relativeMedia);
    [$status] = request_operation($configFile, 'delete-media', array('rel' => $rel, 'revision' => hash_file('sha256', $image)));
    check_operation($status === 409 && is_file($image), 'The equivalent post reference must prevent file deletion.');
}
file_put_contents($postPath, $postData);
$relativeBackup = cms_backup('posts/example', $postData . "\n![Cover](../../../cms/media-file.php?path=$rel)\n");
[$status, $impact] = request_operation($configFile, 'media-impact', array('rel' => $rel), 'GET');
check_operation($status === 200 && array_column($impact['references'], 'type') === array('revision'),
    'A restorable post revision must resolve references against the public post URL.');
if ($relativeBackup !== false) { unlink($relativeBackup); }

// Independent requests must serialize the reference scan, save and asset deletion.
foreach (array('publish', 'save-draft') as $action) {
    $raceRel = 'race-' . $action . '.png';
    $raceFile = $root . '/uploads/' . $raceRel;
    copy($image, $raceFile);
    $body = '![Race](' . cms_media_url($raceRel) . ')';
    $region = 'home/race-' . $action;
    $saveRequest = array('key' => $region, 'revision' => 'missing', 'markdown' => $body);
    $deleteRequest = array('rel' => $raceRel, 'revision' => hash_file('sha256', $raceFile));
    [$saveWorker, $deleteWorker] = cms_with_resource_lock('generated-indexes', function () use (
        $root, $configFile, $action, $saveRequest, $deleteRequest
    ) {
        $saveReady = $root . '/save-' . $action;
        $deleteReady = $root . '/delete-' . $action;
        $save = start_operation_request($configFile, $action, $saveRequest, 'POST', array(), $saveReady);
        $delete = start_operation_request($configFile, 'delete-media', $deleteRequest, 'POST', array(), $deleteReady);
        $deadline = microtime(true) + 10;
        while ((!is_file($saveReady) || !is_file($deleteReady)) && microtime(true) < $deadline) {
            usleep(10000);
            clearstatcache();
        }
        check_operation(is_file($saveReady) && is_file($deleteReady), 'Both requests must reach the media transaction.');
        return array($save, $delete);
    });
    [$saveStatus] = finish_operation_request($saveWorker);
    [$deleteStatus] = finish_operation_request($deleteWorker);
    $savedPath = $action === 'publish' ? cms_region_path($region, true) : cms_draft_path('region', $region, true);
    check_operation(($saveStatus === 200 && $deleteStatus === 409 && is_file($raceFile) && is_file($savedPath))
        || ($saveStatus === 409 && $deleteStatus === 200 && !is_file($raceFile) && !$savedPath),
        $action . ' racing a media delete must either preserve the asset or leave the requested Markdown unsaved.');
}

$removed = 'removed.png';
copy($image, $root . '/uploads/' . $removed);
[$status] = request_operation($configFile, 'delete-media', array(
    'rel' => $removed, 'revision' => hash_file('sha256', $root . '/uploads/' . $removed),
));
check_operation($status === 200, 'The fixture must delete the selected media before saving.');
$missingRelative = '![Removed](../../../cms/./media-file.php?path=' . $removed . ')';
foreach (array('save', 'save-draft') as $action) {
    [$status] = request_operation($configFile, $action, array('key' => 'post:example', 'markdown' => $missingRelative,
        'revision' => $action === 'save' ? hash_file('sha256', $postPath) : 'missing'));
    check_operation($status === 409 && file_get_contents($postPath) === $postData && !is_file($draftPath),
        $action . ' must reject a new missing reference resolved relative to the post.');
}
[$status] = request_operation($configFile, 'save-post-meta', array(
    'slug' => 'example', 'revision' => hash_file('sha256', $postPath),
    'image' => cms_absolute_url(cms_media_url($removed)),
));
check_operation($status === 409 && file_get_contents($postPath) === $postData,
    'A post metadata edit must reject the absolute URL of a removed managed image without changing the post.');
[$status] = request_operation($configFile, 'create-region', array(
    'key' => 'home/removed-media', 'revision' => 'missing', 'markdown' => '![Removed](/sample-site/working-uploads/removed.png)',
));
check_operation($status === 409 && cms_region_path('home/removed-media', true) === null,
    'Region creation must reject a new missing reference using the configured legacy uploads URL.');
if (DIRECTORY_SEPARATOR === '\\') {
    $alias = '![Cover](' . cms_media_url(strtoupper($rel)) . ')';
    [$status] = request_operation($configFile, 'publish', array(
        'key' => 'home/hero', 'revision' => hash_file('sha256', $pagePath), 'markdown' => $alias,
    ));
    check_operation($status === 200, 'A managed asset must be usable by its alternate casing on Windows.');
    [$status] = request_operation($configFile, 'delete-media', array('rel' => $rel, 'revision' => hash_file('sha256', $image)));
    check_operation($status === 409 && is_file($image), 'An alternate-case content reference must protect its asset from deletion.');
}
$broken = '![Existing missing asset](' . cms_media_url($removed) . ')';
file_put_contents($pagePath, $broken);
[$status] = request_operation($configFile, 'publish', array(
    'key' => 'home/hero', 'revision' => hash('sha256', $broken), 'markdown' => $broken . "\n\nUnrelated edit",
));
check_operation($status === 200, 'A pre-existing broken reference must not prevent unrelated content edits.');

$rootTemplate = $root . '/template.php';
file_put_contents($rootTemplate, '<div data-cms-key="discovery/template-only"></div>');
$defaultConfig = $GLOBALS['CMS_CONFIG'];
unset($defaultConfig['template_roots']);
$defaultConfigFile = $root . '/configuration-defaults.php';
file_put_contents($defaultConfigFile, '<?php return ' . var_export($defaultConfig, true) . ';');
[$status, $inventory] = request_operation($defaultConfigFile, 'content-inventory', array(), 'GET');
check_operation($status === 200 && in_array('discovery/template-only', array_column($inventory['inventory']['missing'] ?? array(), 'key'), true),
    'With template_roots omitted the content inventory must report template-only regions.');

$healthyConfig = $GLOBALS['CMS_CONFIG'];
$damagedPost = $content . '/posts/damaged.md';
file_put_contents($damagedPost, str_replace('2026-08-01', "2026-08-\x0001", $postData));
check_operation(cms_regenerate_indexes()['ok'] && array_column(cms_read_posts_cache(), 'slug') === array('example'),
    'A damaged post date must leave the healthy record in the index.');
check_operation(array_column(cms_scan_posts()['posts'], 'slug') === array('example'),
    'A damaged post date must also leave the healthy record in the fallback scan.');
unlink($damagedPost);
cms_regenerate_indexes();

$GLOBALS['CMS_CONFIG']['categories']['news'][0] = 'Renamed news';
$GLOBALS['CMS_CONFIG']['date_months'] = array_fill(0, 12, 'localized');
$cachedPost = cms_read_posts_cache()[0];
$detailPost = cms_post('example');
check_operation($cachedPost['category_label'] === $detailPost['category_label'] && $cachedPost['category_label'] === 'Renamed news'
    && $cachedPost['date_display'] === $detailPost['date_display'] && $cachedPost['date_display'] === '1 localized 2026',
    'A warm list and the detail must use the current category label and date format.');
$GLOBALS['CMS_CONFIG']['categories'] = array('other' => array('Other', '/other/'));
check_operation(cms_read_posts_cache() === false && cms_scan_posts()['posts'] === array(),
    'Changing category membership must invalidate an old index and recheck post eligibility.');
$GLOBALS['CMS_CONFIG'] = $healthyConfig;

$GLOBALS['CMS_CONFIG']['site_url'] = 'https://example.test/installation';
$GLOBALS['CMS_CONFIG']['post_url'] = 'https://EXAMPLE.test:443/post/{slug}/';
$GLOBALS['CMS_CONFIG']['categories']['news'][1] = 'https://example.test/news/';
$GLOBALS['CMS_CONFIG']['categories']['external'] = array('External', 'https://external.test/news/');
$GLOBALS['CMS_CONFIG']['sitemap_extra_routes'] = array('/news/');
$sitemapResult = cms_regenerate_indexes();
$sitemap = (string) file_get_contents($root . '/generated/sitemap.xml');
check_operation($sitemapResult['ok'] && str_contains($sitemap, '<loc>https://example.test/post/example/</loc>')
    && substr_count($sitemap, '<loc>https://example.test/news/</loc>') === 1
    && !str_contains($sitemap, 'external.test') && !str_contains($sitemap, '/installation/'),
    'The sitemap must normalize same-site absolute and root-relative routes, deduplicate them, and skip external URLs.');
$GLOBALS['CMS_CONFIG'] = $healthyConfig;

$GLOBALS['CMS_CONFIG']['base_url'] = '/';
$GLOBALS['CMS_CONFIG']['sitemap_extra_routes'] = array('/search/');
$GLOBALS['CMS_CONFIG']['search_pages'] = array(
    '/first/' => array('First', 'Page', 'home/first'), '/second/' => array('Second', 'Page', 'home/second'),
    '/third/' => array('Third', 'Page', 'home/third'), '/fourth/' => array('Fourth', 'Page', 'home/fourth'),
    '/fifth/' => array('Fifth', 'Page', 'home/fifth'),
);
file_put_contents($configFile, '<?php return ' . var_export($GLOBALS['CMS_CONFIG'], true) . ';');
$pagePublish = static function ($key, $title, $revision) use ($configFile) {
    return request_operation($configFile, 'publish', array('key' => $key, 'title' => $title, 'markdown' => "Page body\n", 'revision' => $revision));
};
$authoredNav = array(array('label' => 'Custom first page', 'url' => '/first/', 'children' => array()));
check_operation(cms_write_nav_json(json_encode($authoredNav)), 'Could not initialize the authored navigation.');
$navFile = cms_nav_file();
$newNav = array(array('label' => 'New menu', 'url' => '/second/', 'children' => array()));
OperationNavRaceStream::$versions = array(file_get_contents($navFile), json_encode($newNav));
stream_wrapper_register('pagecorenav', OperationNavRaceStream::class);
$GLOBALS['CMS_CONFIG']['nav_file'] = 'pagecorenav://inventory';
try {
    $staleNav = cms_content_inventory()['nav'];
    check_operation(OperationNavRaceStream::$opens === 1 && json_decode($staleNav['json'], true) === $authoredNav
        && $staleNav['revision'] === hash('sha256', OperationNavRaceStream::$versions[0]),
        'The inventory must pair displayed menu data with the revision of the same single read.');
} finally {
    unset($GLOBALS['CMS_CONFIG']['nav_file']);
    stream_wrapper_unregister('pagecorenav');
}
$invalidMenuPath = $root . '/not-a-menu';
check_operation(mkdir($invalidMenuPath), 'Could not create unreadable-navigation fixture.');
$GLOBALS['CMS_CONFIG']['nav_file'] = $invalidMenuPath;
check_operation(cms_nav_editor_snapshot()['revision'] === null, 'An unreadable navigation source must have no writable revision.');
$GLOBALS['CMS_CONFIG']['nav_file'] = $invalidMenuPath . '/missing.json';
check_operation(cms_nav_editor_snapshot()['revision'] === 'missing', 'A missing navigation file must retain its creation revision.');
unset($GLOBALS['CMS_CONFIG']['nav_file']);
file_put_contents($navFile, OperationNavRaceStream::$versions[1]);
list($status, ) = request_operation($configFile, 'save-nav', array('revision' => $staleNav['revision'], 'json' => $staleNav['json']));
check_operation($status === 409 && file_get_contents($navFile) === OperationNavRaceStream::$versions[1],
    'A concurrent navigation write must survive a save from a stale inventory snapshot.');
cms_write_nav_json(json_encode($authoredNav));
list($status, $firstPage) = $pagePublish('home/first', 'Search', 'missing');
check_operation($status === 200 && ($firstPage['url'] ?? null) === '/search-2/' && cms_page_source_url('/search/') === null,
    'A root-based page alias must use URL separators and leave a configured search route available.');
$legacyNav = $authoredNav;
$legacyNav[0]['url'] = '/search-2/';
file_put_contents(cms_nav_file(), json_encode($legacyNav));
list($status, ) = request_operation($configFile, 'save-nav', array(
    'revision' => cms_content_revision(cms_nav_file()), 'json' => cms_nav_json(),
));
check_operation($status === 200 && json_decode(file_get_contents(cms_nav_file()), true) === $authoredNav,
    'Saving navigation after a rename must keep its authored source URL and custom label.');

list($status, $firstPage) = $pagePublish('home/first', 'Alpha', $firstPage['revision']);
check_operation($status === 200 && ($firstPage['url'] ?? null) === '/alpha/' && (cms_nav_items()[0] ?? null)
    === array('label' => 'Custom first page', 'url' => '/alpha/', 'children' => array()),
    'Navigation must resolve the latest page alias without changing its custom label.');
list($status, $firstPage) = $pagePublish('home/first', 'Beta', $firstPage['revision']);
check_operation($status === 200 && ($firstPage['url'] ?? null) === '/beta/', 'Changing the first alias must preserve its source route.');
list($status, $secondPage) = $pagePublish('home/second', 'Alpha', 'missing');
check_operation($status === 200 && ($secondPage['url'] ?? null) === '/alpha/', 'The second page did not take the available former alias.');
$alphaRevision = null;
foreach (cms_revisions('pages/home/first') as $revision) {
    $previous = cms_parse_front_matter_detailed(file_get_contents(cms_revision_path($revision['id'])));
    if (($previous['meta']['title'] ?? null) === 'Alpha') { $alphaRevision = $revision['id']; break; }
}
list($status, $restoredPage) = request_operation($configFile, 'restore', array(
    'key' => 'home/first', 'expected_revision' => $firstPage['revision'], 'revision' => $alphaRevision ?? '',
));
check_operation($status === 200 && ($restoredPage['url'] ?? null) === '/alpha-2/'
    && cms_page_source_url('/alpha') === '/second/' && cms_page_source_url('/alpha-2/') === '/first/',
    'Restoring a conflicting alias must allocate a valid distinct URL and keep both pages reachable.');
list($status, $secondPage) = $pagePublish('home/second', 'First', $secondPage['revision']);
check_operation($status === 200 && ($secondPage['url'] ?? null) === '/first-2/',
    'Renaming a page must reserve the source routes of previously renamed pages.');
list($status, $restoredPage) = request_operation($configFile, 'save', array(
    'key' => 'home/first', 'revision' => $restoredPage['revision'], 'markdown' => "Edited body\n",
));
check_operation($status === 200 && cms_page_source_url('/alpha-2/') === '/first/' && cms_page_source_url('/alpha/') === null
    && str_contains(file_get_contents($root . '/generated/sitemap.xml'), '<loc>https://example.test/alpha-2/</loc>'),
    'A body-only edit must retain a previously suffixed alias after the shorter alias is freed.');
list($status, ) = request_operation($configFile, 'create-region', array(
    'key' => 'home/fifth', 'revision' => 'missing',
    'markdown' => "---\ntitle: Fifth article\nurl: /alpha-2/\n---\nBody\n",
));
check_operation($status === 200 && cms_page_meta('home/fifth')['url'] === '/fifth-article/'
    && cms_page_source_url('/alpha-2/') === '/first/', 'Creating a configured region must also validate the supplied alias.');
list($status, ) = request_operation($configFile, 'delete-page', array(
    'key' => 'home/first', 'revision' => $restoredPage['revision'],
), 'POST', array('sitemap.xml'));
check_operation($status === 500 && cms_page_source_url('/alpha-2/') === '/first/',
    'A failed page deletion must roll back without releasing the original alias.');
$pageDraft = array('key' => 'home/first', 'base_revision' => $restoredPage['revision'], 'markdown' => 'First draft');
list($status, $initialDraft) = request_operation($configFile, 'save-draft', $pageDraft + array('revision' => 'missing'));
check_operation($status === 200, 'Could not initialize the page draft.');
$stalePage = cms_content_inventory()['pages'][0];
$pageDraft['markdown'] = 'Newer page draft';
list($status, $newDraft) = request_operation($configFile, 'save-draft', $pageDraft + array('revision' => $initialDraft['draft']['revision']));
check_operation($status === 200, 'Could not update the page draft.');
$pageDraftPath = cms_draft_region_path('home/first');
$pageDraftBytes = file_get_contents($pageDraftPath);
$deletePage = array('key' => 'home/first', 'revision' => $stalePage['revision']);
list($status, ) = request_operation($configFile, 'delete-page', $deletePage + array('draft_revision' => $stalePage['draft_revision']));
check_operation($status === 409 && cms_page_source_url('/alpha-2/') === '/first/' && file_get_contents($pageDraftPath) === $pageDraftBytes,
    'A stale page delete must preserve the newer draft and the published route.');
list($status, ) = request_operation($configFile, 'delete-page', $deletePage + array('draft_revision' => $newDraft['draft']['revision']));
$deletedDraftBackups = glob(cms_cfg('backup_dir') . '/.drafts/pages/home/first.*.md');
check_operation($status === 200 && !is_file($pageDraftPath) && count($deletedDraftBackups) === 1
    && file_get_contents($deletedDraftBackups[0]) === $pageDraftBytes, 'Deleting a reviewed page draft must keep a byte-exact private backup.');

$pageWorkers = cms_with_resource_lock('generated-indexes', function () use ($configFile, $content) {
    $workers = array();
    $keys = array('home/third', 'home/fourth');
    foreach ($keys as $pageKey) {
        $workers[] = start_operation_request($configFile, 'publish', array(
            'key' => $pageKey, 'title' => 'Concurrent alias', 'markdown' => 'Body', 'revision' => 'missing',
        ));
    }
    // Both workers hold their page lock, one waiting on the index lock and the other on route allocation.
    $deadline = microtime(true) + 10;
    do {
        $waiting = 0;
        foreach ($keys as $pageKey) {
            $lock = $content . '/.locks/' . hash('sha256', 'pages/' . $pageKey) . '.lock';
            $handle = @fopen($lock, 'r+');
            if ($handle === false) { continue; }
            if (!flock($handle, LOCK_EX | LOCK_NB)) { $waiting++; }
            fclose($handle);
        }
        if ($waiting === count($keys)) { break; }
        usleep(10000);
        clearstatcache();
    } while (microtime(true) < $deadline);
    check_operation($waiting === count($keys), 'Both publishes must hold their individual page locks before the barrier releases.');
    return $workers;
});
$aliases = array();
foreach ($pageWorkers as $worker) {
    list($status, $payload) = finish_operation_request($worker);
    check_operation($status === 200, 'A parallel page publish failed.');
    $aliases[] = $payload['url'] ?? '';
}
sort($aliases);
check_operation($aliases === array('/concurrent-alias-2/', '/concurrent-alias/'), 'Parallel publishes must allocate distinct aliases.');

$GLOBALS['CMS_CONFIG'] = $healthyConfig;
file_put_contents($configFile, '<?php return ' . var_export($GLOBALS['CMS_CONFIG'], true) . ';');
$statisticsFile = $content . '/posts/example.readers.jsonl';
file_put_contents($statisticsFile, "{}\n");
list($status, ) = request_operation($configFile, 'delete-post', array('slug' => 'example', 'revision' => cms_content_revision($postPath)));
check_operation($status === 200 && !is_file($postPath) && is_file($statisticsFile), 'Deleting the fixture post must preserve reader history.');
list($status, $recreated) = request_operation($configFile, 'create-post', array('title' => 'Example', 'category' => 'news'));
check_operation($status === 200 && ($recreated['slug'] ?? null) === 'example-2'
    && !is_file($content . '/posts/example-2.readers.jsonl') && cms_revisions('posts/example-2') === array()
    && cms_revisions('posts/example') !== array(), 'A new post must own a new slug while the deleted article retains its history.');
file_put_contents($content . '/posts/statistics-only.readers.jsonl', "{}\n");
check_operation(cms_slugify('Statistics only') === 'statistics-only-2', 'A retained reader sidecar alone must reserve its prior slug.');
$retained = cms_backup('posts/backup-only', $postData);
check_operation($retained !== false && cms_slugify('Backup only') === 'backup-only-2', 'A retained revision alone must reserve its prior slug.');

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
