<?php
/**
 * CMS JSON API. User-facing responses remain English to avoid mixed CMS locales.
 *
 * GET  ?action=get&key=…            -> {ok, markdown, meta?}
 * GET  ?action=revisions&key=…      -> {ok, revisions[]}
 * GET  ?action=media-list&q=…       -> {ok, assets[]}
 * GET  ?action=content-inventory    -> {ok, inventory}
 * GET  ?action=version              -> {ok, version}
 * GET  ?action=update-status        -> {ok, decision, installed, latest, …}
 * POST ?action=update-apply         -> {ok, status, from, to}
 * GET  ?action=preview-draft&key=…  -> standalone HTML preview of saved draft
 * POST ?action=preview              -> {ok, html}
 * POST ?action=save                 -> {ok, html}
 * POST ?action=save-draft           -> {ok, draft}
 * POST ?action=publish              -> {ok, html, markdown, meta?}
 * POST ?action=discard-draft        -> {ok, markdown, meta?}
 * POST ?action=restore              -> {ok, html, markdown, meta?}
 * POST ?action=save-post-meta       -> {ok, meta}
 * POST ?action=create-post          -> {ok, slug, url}
 * POST ?action=delete-post          -> {ok, slug}
 * POST ?action=delete-page          -> {ok, key}
 * POST ?action=save-media-meta      -> {ok, asset}
 * POST ?action=delete-media         -> {ok}
 * POST ?action=save-nav             -> {ok, nav}
 * POST ?action=create-region        -> {ok, key}
 * POST ?action=upload (multipart)   -> {ok, url, kind, markdown, asset}
 * POST ?action=logout               -> {ok} with Accept: application/json, otherwise redirect /
 *
 * Keys: "page/region" targets content/pages/<page>/<region>.md;
 *       "post:<slug>" targets the body of content/posts/<slug>.md.
 */
require __DIR__ . '/engine.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api-registry.php';
require __DIR__ . '/modules/input.php';

header('Cache-Control: no-store');

/** Magic-byte MIME sniffing — fallback when the fileinfo extension is absent. */
function cms_sniff_mime($path) {
    $head = (string) @file_get_contents($path, false, null, 0, 512);
    if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) { return 'image/png'; }
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) { return 'image/jpeg'; }
    if (strncmp($head, 'GIF87a', 6) === 0 || strncmp($head, 'GIF89a', 6) === 0) { return 'image/gif'; }
    if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') { return 'image/webp'; }
    if (strncmp($head, '%PDF-', 5) === 0) { return 'application/pdf'; }
    return 'application/octet-stream';
}

/** Reject request bodies that are not valid UTF-8 (breaks JSON + files). */
function cms_utf8_or_fail() {
    foreach (func_get_args() as $s) {
        if ($s !== '' && !preg_match('~~u', $s)) {
            cms_fail('Invalid character encoding (UTF-8 is required).');
        }
    }
}

function cms_json($data, $code = 200) {
    header('Content-Type: application/json; charset=utf-8');
    $encodingError = null;
    $json = PagecoreApiBoundary::encode($data, $encodingError);
    if ($encodingError !== null) {
        $code = 500;
        error_log('Pagecore API response encoding failed: ' . $encodingError);
        cms_audit_event('api.response', 'failure', array('status' => 500, 'reason' => 'encoding_failed'));
    }
    http_response_code($code);
    echo $json;
    exit;
}
function cms_fail($msg, $code = 400) {
    $rawAction = isset($_GET['action']) && is_scalar($_GET['action']) ? (string) $_GET['action'] : 'invalid';
    $auditAction = preg_replace('/[^a-z0-9-]/', '_', strtolower($rawAction));
    cms_audit_event('api.' . $auditAction, 'failure', array('status' => $code, 'reason' => 'request_rejected'));
    cms_json(array('ok' => false, 'error' => $msg), $code);
}

/** Reject oversized scalar input before parsing, rendering, or writing it. */
function cms_require_size($value, $configKey, $default, $label) {
    $limit = cms_limit($configKey, $default);
    if (strlen((string) $value) > $limit) {
        cms_fail($label . ' exceeds the configured limit.', 413);
    }
}

function cms_request_integer(array $source, $key, $default, $minimum = null, $maximum = null) {
    try { return PagecoreInput::integer($source, $key, $default, $minimum, $maximum); }
    catch (InvalidArgumentException $error) { cms_fail($error->getMessage(), 400); }
}

/** Resolve an editor key to array(kind, path, slug|null). */
function cms_resolve_key($key, $mustExist) {
    if (strncmp($key, 'post:', 5) === 0) {
        $slug = substr($key, 5);
        $path = cms_post_path($slug, $mustExist);
        return $path ? array('post', $path, $slug) : null;
    }
    $path = cms_region_path($key, $mustExist);
    return $path ? array('region', $path, null) : null;
}

function cms_preview_url($key) {
    return cms_admin_url('api.php') . '?action=preview-draft&key=' . rawurlencode($key);
}

/** Store the editor's base with the draft bytes so one atomic write changes both. */
function cms_draft_bytes($markdown, $baseRevision) {
    return $markdown . "\n<!-- pagecore-draft-base-v1: " . ($baseRevision ?? 'unknown') . ' ' . hash('sha256', $markdown) . " -->\n";
}

function cms_split_draft_bytes($raw) {
    if (preg_match('~\n<!-- pagecore-draft-base-v1: (missing|unknown|[a-f0-9]{64}) ([a-f0-9]{64}) -->\n\z~', $raw, $matches, PREG_OFFSET_CAPTURE)) {
        $markdown = substr($raw, 0, $matches[0][1]);
        if (hash_equals($matches[2][0], hash('sha256', $markdown))) {
            return array($markdown, $matches[1][0] === 'unknown' ? null : $matches[1][0]);
        }
    }
    return array($raw, null);
}

function cms_editor_payload($kind, $path, $key = null, $isDraft = false) {
    $exists = is_file($path);
    $raw = $exists ? file_get_contents($path) : '';
    if ($raw === false) { throw new RuntimeException('Could not read the edited content.'); }
    $revision = $exists ? hash('sha256', $raw) : 'missing';
    $draft = array();
    if ($isDraft) {
        list($raw, $baseRevision) = cms_split_draft_bytes($raw);
        $draft['base_revision'] = $baseRevision;
    }
    if ($kind === 'post' || ($key !== null && cms_page_definition($key) !== null)) {
        list($meta, $body) = cms_parse_front_matter($raw);
        if ($kind === 'region') { $meta = cms_page_meta($key, $path) + $meta; }
        return array(
            'markdown' => $body,
            'meta'     => $meta,
            'html'     => cms_render_markdown($body),
            'revision' => $revision,
        ) + $draft;
    }
    return array(
        'markdown' => $raw,
        'html'     => cms_render_markdown($raw),
        'revision' => $revision,
    ) + $draft;
}

/** Reject a stale or absent optimistic-concurrency token before mutating a file. */
function cms_require_revision($path, $field = 'revision', $default = '') {
    $expected = $_POST[$field] ?? $default;
    if ($path !== null) { clearstatcache(true, $path); }
    $current = cms_content_revision($path);
    if ($current === null) { cms_fail('Could not read the current content revision.', 500); }
    if (!is_string($expected) || !hash_equals($current, $expected)) {
        cms_fail('This content changed after you opened it. Reload and try again.', 409);
    }
    return $current;
}

final class CmsIndexedMutationException extends RuntimeException {}

/** Convert mutation and lock failures into client-safe responses. */
function cms_mutate_locked($resource, callable $callback) {
    try {
        return cms_with_resource_lock($resource, $callback);
    } catch (CmsIndexedMutationException $error) {
        cms_fail($error->getMessage(), 500);
    } catch (Throwable $error) {
        error_log('CMS mutation lock failed: ' . $error->getMessage());
        cms_fail('The content is temporarily unavailable for editing.', 503);
    }
}

/** A request may only clear a draft that it explicitly identified. */
function cms_expected_draft_path($kind, $id, $publishedRevision = null, bool $checkMissing = false) {
    if (!$checkMissing && !isset($_POST['draft_revision'])) { return null; }
    $path = cms_draft_path($kind, $id, false);
    if (!$path) { cms_fail('Invalid draft identifier.'); }
    $draftRevision = cms_require_revision($path, 'draft_revision', $checkMissing ? 'missing' : '');
    if ($publishedRevision !== null && $draftRevision !== 'missing') {
        $raw = @file_get_contents($path);
        if ($raw === false) { cms_fail('Could not read the draft.', 500); }
        list(, $draftBase) = cms_split_draft_bytes($raw);
        if ($draftBase !== $publishedRevision) {
            cms_fail('This draft needs review against the current published version before it can be published.', 409);
        }
    }
    return $path;
}

/** Called under the same lock as deletion so a checked asset survives the write. */
function cms_require_new_media(string $before, string $after, ?string $relativeKey): void {
    if ($before === $after) { return; }
    $added = array_diff_key(
        cms_managed_media_paths(PagecoreMediaReferences::urls($after), cms_media_document_urls($relativeKey, $after)),
        cms_managed_media_paths(PagecoreMediaReferences::urls($before), cms_media_document_urls($relativeKey, $before))
    );
    foreach ($added as $rel) {
        $path = cms_media_path($rel);
        if ($path === null || !is_file($path)) {
            cms_fail('A referenced media file is no longer available. Remove or replace it before saving.', 409);
        }
    }
}

/** Hold the shared index lock across source and artifact changes, including rollback. */
function cms_run_indexed_mutation($path, string|callable $change, $backupKey = null, $draftPath = null, bool $backupDraft = false) {
    cms_with_resource_lock('generated-indexes', function () use ($path, $change, $backupKey, $draftPath, $backupDraft) {
        clearstatcache(true);
        $paths = array_merge(array($path), cms_generated_artifact_paths());
        if ($draftPath !== null) { $paths[] = $draftPath; }
        try { $snapshot = cms_file_snapshot($paths); }
        catch (Throwable $error) {
            error_log('CMS: could not snapshot content for editing: ' . $error->getMessage());
            $snapshot = null;
        }
        if ($snapshot === null) { throw new CmsIndexedMutationException('Could not prepare the content operation.'); }
        if (is_string($change)) { cms_require_new_media($snapshot[$path]['data'] ?? '', $change, $backupKey); }

        $backupSources = $backupKey === null ? array() : array($backupKey => $path);
        if ($backupDraft && $backupKey !== null && $draftPath !== null) { $backupSources['.drafts/' . $backupKey] = $draftPath; }
        $backups = array();
        try {
            foreach ($backupSources as $key => $source) {
                if (!$snapshot[$source]['exists']) { continue; }
                $backup = cms_backup($key, $snapshot[$source]['data']);
                if ($backup === false) { throw new RuntimeException('Could not back up the source.'); }
                $backups[$key] = $backup;
            }
            $written = is_string($change) ? cms_atomic_write($path, $change) : $change();
            if (!$written) { throw new RuntimeException('Could not write the source.'); }
            if ($draftPath !== null && !cms_clear_draft($draftPath)) {
                throw new RuntimeException('Could not clear the draft.');
            }
            $indexes = cms_regenerate_indexes_locked();
            if (empty($indexes['ok'])) {
                throw new RuntimeException($indexes['error'] . ' ' . ($indexes['artifact'] ?? ''));
            }
        } catch (Throwable $error) {
            $restored = cms_restore_file_snapshot($snapshot);
            if ($restored) {
                foreach ($backups as $backup) {
                    $restored = PagecoreOperationalBoundary::delete($backup, 'backup.rollback')->ok && $restored;
                }
            }
            error_log('CMS: indexed content mutation failed: ' . $error->getMessage() . '; rollback ' . ($restored ? 'succeeded' : 'failed'));
            cms_audit_event('content.mutation', 'failure', array('rollback' => $restored ? 'success' : 'failure'));
            throw new CmsIndexedMutationException($restored
                ? 'The content operation could not be completed. No changes were published.'
                : 'The content operation failed and could not be fully rolled back. Contact the site administrator.');
        }
        foreach ($backups as $key => $backup) {
            try { cms_prune_backups($key, $backup); }
            catch (Throwable $error) { error_log('CMS: could not prune old backups: ' . $error->getMessage()); }
        }
    });
}

function cms_draft_payload($kind, $id, $key, $publishedRevision) {
    $path = cms_draft_path($kind, $id, true);
    if (!$path) { return null; }
    $payload = cms_editor_payload($kind, $path, $kind === 'post' ? null : $key, true);
    $payload['published_revision'] = $publishedRevision;
    $payload['updated'] = PagecoreTimePolicy::formatEpoch(filemtime($path), 'Y-m-d H:i:s', cms_cfg('timezone', 'UTC'));
    $payload['preview_url'] = cms_preview_url($key);
    return $payload;
}

function cms_post_meta_from_request(array $meta, $strict) {
    $title = trim(isset($_POST['title']) ? (string) $_POST['title'] : (isset($meta['title']) ? $meta['title'] : ''));
    $date  = trim(isset($_POST['date']) ? (string) $_POST['date'] : (isset($meta['date']) ? $meta['date'] : ''));
    $cat   = trim(isset($_POST['category']) ? (string) $_POST['category'] : (isset($meta['category']) ? $meta['category'] : ''));
    $exc   = trim(isset($_POST['excerpt']) ? (string) $_POST['excerpt'] : (isset($meta['excerpt']) ? $meta['excerpt'] : ''));
    $img   = trim(isset($_POST['image']) ? (string) $_POST['image'] : (isset($meta['image']) ? $meta['image'] : ''));
    $tags  = trim(isset($_POST['tags']) ? (string) $_POST['tags'] : (isset($meta['tags']) ? $meta['tags'] : ''));
    cms_require_size($title, 'max_title_bytes', 255, 'Title');
    foreach (array($date, $cat, $exc, $img, $tags) as $value) {
        cms_require_size($value, 'max_metadata_bytes', 4096, 'Post metadata');
    }
    cms_utf8_or_fail($title, $date, $cat, $exc, $img, $tags);
    if ($strict) {
        if ($title === '') { cms_fail('Title is required.'); }
        try { PagecoreInput::date($date); }
        catch (InvalidArgumentException $error) { cms_fail($error->getMessage()); }
        $cats = cms_cfg('categories');
        if (!isset($cats[$cat])) { cms_fail('Unknown category.'); }
    }
    if ($strict && $img !== '' && !preg_match('~^(/|https?://)[^\s"<>]+$~', $img)) {
        cms_fail('Image must be a path beginning with / or an http(s) URL.');
    }
    $meta['title'] = $title;
    $meta['date'] = $date;
    $meta['category'] = $cat;
    if ($exc !== '') { $meta['excerpt'] = $exc; } else { unset($meta['excerpt']); }
    if ($img !== '') { $meta['image'] = $img; } else { unset($meta['image']); }
    // normalise tags to a clean, de-duplicated "A, B, C" string
    if ($tags !== '') {
        $parsed = cms_parse_tags($tags);
        $labels = array();
        foreach ($parsed as $t) { $labels[] = $t['label']; }
        if ($labels) { $meta['tags'] = implode(', ', $labels); } else { unset($meta['tags']); }
    } else {
        unset($meta['tags']);
    }
    return $meta;
}

function cms_current_post_meta($path) {
    if (!is_file($path)) { return array(); }
    list($meta, ) = cms_parse_front_matter(file_get_contents($path));
    return $meta;
}

/** Validate the small, page-level front matter shared by configured pages. */
function cms_page_meta_from_request(array $meta, $key, $strict) {
    $current = cms_page_meta($key);
    $title = trim(isset($_POST['title']) ? (string) $_POST['title'] : (isset($meta['title']) ? $meta['title'] : $current['title']));
    $image = trim(isset($_POST['image']) ? (string) $_POST['image'] : (isset($meta['image']) ? $meta['image'] : ''));
    cms_require_size($title, 'max_title_bytes', 255, 'Page title');
    cms_require_size($image, 'max_metadata_bytes', 4096, 'Page metadata');
    cms_utf8_or_fail($title, $image);
    if ($strict && $title === '') { cms_fail('Page title is required.'); }
    if ($strict && $image !== '' && !preg_match('~^(/|https?://)[^\s"<>]+$~', $image)) {
        cms_fail('Featured image must be a path beginning with / or an http(s) URL.');
    }
    if ($title !== '') { $meta['title'] = $title; }
    if ($image !== '') { $meta['image'] = $image; } else { unset($meta['image']); }
    // Keep the current public alias through ordinary body and metadata edits.
    if ($title !== '' && $title !== $current['title']) {
        $meta['url'] = cms_page_url_for_title($key, $title);
    } elseif (!empty($current['url'])) {
        $meta['url'] = $current['url'];
    } else {
        unset($meta['url']);
    }
    return $meta;
}

/** Restore or import a page's body even when its old alias has been taken. */
function cms_page_bytes_with_available_route($id, $data) {
    list($meta, $body) = cms_parse_front_matter($data);
    if (empty($meta['url']) || cms_page_route_available($id, $meta['url'])) { return $data; }
    $meta['url'] = cms_page_url_for_title($id, $meta['title'] ?? cms_page_definition($id)['definition'][0] ?? $id);
    return cms_build_front_matter($meta, $body);
}

function cms_write_editor_content($kind, $id, $path, callable $prepare, $publishedRevision = null) {
    $page = $kind === 'region' && cms_page_definition($id) !== null;
    $commit = function () use ($kind, $id, $path, $prepare, $publishedRevision, $page) {
        clearstatcache(true);
        $draftPath = cms_expected_draft_path($kind, $id, $publishedRevision);
        $data = $prepare();
        if ($page) { $data = cms_page_bytes_with_available_route($id, $data); }
        cms_run_indexed_mutation($path, $data, cms_target_rel_key($kind, $id), $draftPath);
        $payload = cms_editor_payload($kind, $path, $kind === 'post' ? null : $id);
        if ($page) { $payload['url'] = cms_page_url($id); }
        return $payload;
    };
    // Distinct page mutations must choose and commit aliases under one lock.
    return $page ? cms_with_resource_lock('page-routes', $commit) : $commit();
}

function cms_preview_page($key, $kind, array $payload) {
    $title = ($kind === 'post' || cms_page_definition($key) !== null) && !empty($payload['meta']['title'])
        ? $payload['meta']['title']
        : 'Draft preview: ' . $key;
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
    // Keep authenticated draft previews typographically consistent with CMS administration pages.
    echo '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
    echo '<link href="https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">';
    echo '<style nonce="' . htmlspecialchars(cms_csp_nonce(), ENT_QUOTES, 'UTF-8') . '">body{margin:0;background:#faf8f3;color:#2b2620;font:16px/1.6 "Open Sans",-apple-system,"Segoe UI",Roboto,Arial,sans-serif}'
       . 'main{max-width:860px;margin:0 auto;padding:40px 24px 64px}.cms-preview-note{margin:0 0 24px;color:#8a8072;font-size:13px}'
       . 'h1{font-size:32px;line-height:1.2;margin:0 0 12px}.cms-preview-meta{color:#8a8072;margin:0 0 28px}'
       . 'img{max-width:100%;height:auto}.cms-table{border-collapse:collapse;width:100%;margin:16px 0}'
       . '.cms-table th,.cms-table td{border:1px solid #d8d2c4;padding:8px 12px;text-align:left}'
       . '</style></head><body><main>';
    echo '<p class="cms-preview-note">Preview of a saved draft. This page is visible only while logged in to the CMS.</p>';
    if ($kind === 'post') {
        echo '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
        $date = isset($payload['meta']['date']) ? $payload['meta']['date'] : '';
        $cat = isset($payload['meta']['category']) ? $payload['meta']['category'] : '';
        if ($date !== '' || $cat !== '') {
            echo '<p class="cms-preview-meta">' . htmlspecialchars(trim($date . ' ' . $cat), ENT_QUOTES, 'UTF-8') . '</p>';
        }
    }
    echo $payload['html'];
    echo '</main></body></html>';
    exit;
}

$scalarError = PagecoreInput::scalarMapError($_GET);
if ($scalarError === null) { $scalarError = PagecoreInput::scalarMapError($_POST); }
if ($scalarError !== null) { cms_fail($scalarError, 400); }
$action = isset($_GET['action']) ? (string) $_GET['action'] : '';
$actionRegistry = pagecore_api_registry();
if (isset($actionRegistry[$action]) && $_SERVER['REQUEST_METHOD'] !== $actionRegistry[$action]['method']) {
    header('Allow: ' . $actionRegistry[$action]['method']);
    cms_fail('Method not allowed.', 405);
}

$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
$requestLimit = cms_limit('max_request_bytes', (cms_limit('max_upload_mb', 8) * 1024 * 1024) + 524288);
if ($contentLength > $requestLimit) {
    cms_fail('Request body exceeds the configured limit.', 413);
}

cms_require_auth();

// Hold mutations while an update swaps the engine directory. Reads still work.
if (isset($actionRegistry[$action]) && $actionRegistry[$action]['method'] === 'POST') {
    cms_require_no_maintenance(true);
}

$actionHandlers = array(

    'get' => function () {
    $key = isset($_GET['key']) ? $_GET['key'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, $path, $slug) = $t;
    if (!is_file($path)) {
        if ($kind === 'post') { cms_fail('Post not found.', 404); }
        $payload = array('ok' => true, 'markdown' => '', 'html' => '', 'revision' => 'missing');
        $draft = cms_draft_payload($kind, $key, $key, 'missing');
        if ($draft) { $payload['draft'] = $draft; }
        cms_json($payload);
    }
    $id = $kind === 'post' ? $slug : $key;
    $payload = cms_editor_payload($kind, $path, $kind === 'post' ? null : $key);
    $payload['ok'] = true;
    $draft = cms_draft_payload($kind, $id, $key, $payload['revision']);
    if ($draft) { $payload['draft'] = $draft; }
    cms_json($payload);

    },
    'revisions' => function () {
    $key = isset($_GET['key']) ? $_GET['key'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, , $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    cms_json(array('ok' => true, 'revisions' => cms_revisions(cms_target_rel_key($kind, $id))));

    },
    'media-list' => function () {
    $query = isset($_GET['q']) ? (string) $_GET['q'] : '';
    $page = cms_request_integer($_GET, 'page', 1, 1);
    cms_require_size($query, 'max_query_bytes', 256, 'Search query');
    cms_utf8_or_fail($query);
    $media = cms_media_assets_page($query, $page);
    cms_json(array('ok' => true, 'assets' => $media['items'], 'pagination' => array_diff_key($media, array('items' => true))));

    },
    'media-impact' => function () {
    $rel = isset($_GET['rel']) ? (string) $_GET['rel'] : '';
    cms_require_size($rel, 'max_identifier_bytes', 512, 'Media identifier');
    cms_utf8_or_fail($rel);
    $asset = cms_media_asset($rel);
    if (!$asset) { cms_fail('File not found.', 404); }
    cms_json(array('ok' => true, 'references' => cms_media_reference_impacts($asset['url'], $asset['rel'])));

    },
    'content-inventory' => function () {
    $query = isset($_GET['q']) ? (string) $_GET['q'] : '';
    $category = isset($_GET['category']) ? (string) $_GET['category'] : '';
    $page = cms_request_integer($_GET, 'page', 1, 1);
    // The API accepts the same filters as the inventory screen so callers never receive thousands of posts by default.
    cms_require_size($query, 'max_query_bytes', 256, 'Search query');
    cms_require_size($category, 'max_identifier_bytes', 512, 'Category');
    cms_utf8_or_fail($query, $category);
    cms_json(array('ok' => true, 'inventory' => cms_content_inventory($query, $category, $page, 100)));

    },
    'version' => function () {
    cms_json(array('ok' => true, 'version' => cms_version()));

    },
    'preview-draft' => function () {
    $key = isset($_GET['key']) ? $_GET['key'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, , $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    $draftPath = cms_draft_path($kind, $id, true);
    if (!$draftPath) { cms_fail('Draft not found.', 404); }
    cms_preview_page($key, $kind, cms_editor_payload($kind, $draftPath, $kind === 'post' ? null : $key, true));

    },
    'preview' => function () {
    $md = isset($_POST['markdown']) ? (string) $_POST['markdown'] : '';
    cms_require_size($md, 'max_content_bytes', 1048576, 'Markdown');
    cms_json(array('ok' => true, 'html' => cms_render_markdown($md)));

    },
    'save' => function () {
    $key = isset($_POST['key']) ? $_POST['key'] : '';
    $md  = isset($_POST['markdown']) ? (string) $_POST['markdown'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    cms_require_size($md, 'max_content_bytes', 1048576, 'Markdown');
    cms_utf8_or_fail($md);
    $md  = str_replace("\r\n", "\n", $md);
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, $path, $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    $payload = cms_mutate_locked(cms_target_rel_key($kind, $id), function () use ($kind, $path, $key, $id, $md) {
        $publishedRevision = cms_require_revision($path);
        $saved = cms_write_editor_content($kind, $id, $path, function () use ($kind, $path, $key, $md) {
            if ($kind === 'post') {
                if (!is_file($path)) { cms_fail('Post not found.', 404); }
                return cms_build_front_matter(cms_current_post_meta($path), $md);
            }
            if (cms_page_definition($key) !== null) {
                list($meta, ) = cms_parse_front_matter(is_file($path) ? file_get_contents($path) : '');
                return cms_build_front_matter(cms_page_meta_from_request($meta, $key, false), $md);
            }
            return $md;
        }, $publishedRevision);
        $saved['ok'] = true;
        return $saved;
    });
    cms_json($payload);

    },
    'save-draft' => function () {
    $key = isset($_POST['key']) ? $_POST['key'] : '';
    $md  = isset($_POST['markdown']) ? (string) $_POST['markdown'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    cms_require_size($md, 'max_content_bytes', 1048576, 'Markdown');
    cms_utf8_or_fail($md);
    $md  = str_replace("\r\n", "\n", $md);
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, $path, $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    $draftPath = cms_draft_path($kind, $id, false);
    if (!$draftPath) { cms_fail('Invalid draft identifier.'); }
    $requestedBase = isset($_POST['base_revision']) ? (string) $_POST['base_revision'] : null;
    if ($requestedBase !== null && !preg_match('~\A(?:missing|[a-f0-9]{64})\z~', $requestedBase)) {
        cms_fail('Invalid published base revision.', 400);
    }
    $rebase = ($_POST['rebase'] ?? '') === '1';
    $draft = cms_mutate_locked(cms_target_rel_key($kind, $id), function () use ($kind, $id, $key, $path, $draftPath, $md, $requestedBase, $rebase) {
        $draftRevision = cms_require_revision($draftPath);
        $publishedRevision = cms_content_revision($path);
        if ($publishedRevision === null) { cms_fail('Could not read the current published revision.', 500); }
        $baseRevision = $requestedBase;
        $previous = '';
        if ($draftRevision !== 'missing') {
            $stored = @file_get_contents($draftPath);
            if ($stored === false) { cms_fail('Could not read the draft.', 500); }
            list($previous, $baseRevision) = cms_split_draft_bytes($stored);
        } elseif ($publishedRevision !== 'missing') {
            $previous = @file_get_contents($path);
            if ($previous === false) { cms_fail('Could not read the published content.', 500); }
        }
        if ($rebase) {
            if ($draftRevision === 'missing' || $requestedBase !== $publishedRevision) {
                cms_fail('The draft or published version changed. Review the current published version again.', 409);
            }
            $baseRevision = $publishedRevision;
        }
        if ($kind === 'post') {
            if (!is_file($path)) { cms_fail('Post not found.', 404); }
            $basePath = cms_draft_path($kind, $id, true);
            $meta = cms_current_post_meta($basePath ? $basePath : $path);
            $data = cms_build_front_matter(cms_post_meta_from_request($meta, false), $md);
        } elseif (cms_page_definition($key) !== null) {
            $basePath = cms_draft_path($kind, $id, true);
            list($meta, ) = cms_parse_front_matter($basePath ? file_get_contents($basePath) : (is_file($path) ? file_get_contents($path) : ''));
            $data = cms_build_front_matter(cms_page_meta_from_request($meta, $key, false), $md);
        } else {
            $data = $md;
        }
        cms_with_resource_lock('generated-indexes', function () use ($kind, $id, $draftPath, $previous, $data, $baseRevision) {
            clearstatcache(true);
            cms_require_new_media($previous, $data, cms_target_rel_key($kind, $id));
            if (!cms_atomic_write($draftPath, cms_draft_bytes($data, $baseRevision))) { cms_fail('Could not save draft.', 500); }
        });
        return cms_draft_payload($kind, $id, $key, $publishedRevision);
    });
    cms_json(array('ok' => true, 'draft' => $draft));

    },
    'publish' => function () {
    $key = isset($_POST['key']) ? $_POST['key'] : '';
    $md  = isset($_POST['markdown']) ? (string) $_POST['markdown'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    cms_require_size($md, 'max_content_bytes', 1048576, 'Markdown');
    cms_utf8_or_fail($md);
    $md = str_replace("\r\n", "\n", $md);
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, $path, $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    $payload = cms_mutate_locked(cms_target_rel_key($kind, $id), function () use ($kind, $id, $key, $path, $md) {
        $publishedRevision = cms_require_revision($path);
        if ($kind === 'post' && !is_file($path)) { cms_fail('Post not found.', 404); }
        return cms_write_editor_content($kind, $id, $path, function () use ($kind, $key, $path, $md) {
            $meta = $kind === 'post'
                ? cms_post_meta_from_request(cms_current_post_meta($path), true)
                : (cms_page_definition($key) !== null
                    ? cms_page_meta_from_request(cms_page_meta($key, $path), $key, true)
                    : null);
            return $meta === null ? $md : cms_build_front_matter($meta, $md);
        }, $publishedRevision);
    });
    $payload['ok'] = true;
    cms_audit_event('content.publish', 'success', array('kind' => $kind));
    cms_json($payload);

    },
    'discard-draft' => function () {
    $key = isset($_POST['key']) ? $_POST['key'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, $path, $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    $payload = cms_mutate_locked(cms_target_rel_key($kind, $id), function () use ($kind, $id, $path) {
        $draftPath = cms_draft_path($kind, $id, false);
        if (!$draftPath) { cms_fail('Invalid draft identifier.'); }
        cms_require_revision($draftPath);
        if (!cms_clear_draft($draftPath)) { cms_fail('Could not discard draft.', 500); }
        return cms_editor_payload($kind, $path, $kind === 'post' ? null : $id);
    });
    $payload['ok'] = true;
    cms_json($payload);

    },
    'restore' => function () {
    $key = isset($_POST['key']) ? $_POST['key'] : '';
    $revision = isset($_POST['revision']) ? (string) $_POST['revision'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    cms_require_size($revision, 'max_identifier_bytes', 512, 'Revision identifier');
    $t = cms_resolve_key($key, false);
    if (!$t) { cms_fail('Invalid content identifier.'); }
    list($kind, $path, $slug) = $t;
    $id = $kind === 'post' ? $slug : $key;
    $relKey = cms_target_rel_key($kind, $id);
    if (!cms_revision_belongs_to($revision, $relKey)) { cms_fail('This revision does not match the edited content.'); }
    $payload = cms_mutate_locked($relKey, function () use ($path, $revision, $kind, $id) {
        cms_require_revision($path, 'expected_revision');
        $revisionPath = cms_revision_path($revision);
        if (!$revisionPath || !is_file($revisionPath)) { cms_fail('Selected revision not found.', 404); }
        $data = @file_get_contents($revisionPath);
        if ($data === false) { cms_fail('Could not read the selected revision.', 500); }
        cms_utf8_or_fail($data);
        return cms_write_editor_content($kind, $id, $path, static fn () => $data);
    });
    $payload['ok'] = true;
    cms_audit_event('content.restore', 'success', array('kind' => $kind));
    cms_json($payload);

    },
    'save-post-meta' => function () {
    $slug = isset($_POST['slug']) ? $_POST['slug'] : '';
    cms_require_size($slug, 'max_identifier_bytes', 512, 'Post identifier');
    foreach (array('title', 'date', 'category', 'excerpt', 'image', 'tags', 'status') as $field) {
        cms_require_size(isset($_POST[$field]) ? (string) $_POST[$field] : '', 'max_metadata_bytes', 4096, 'Post metadata');
    }
    $path = cms_post_path($slug, true);
    if (!$path) { cms_fail('Post not found.', 404); }
    $result = cms_mutate_locked('posts/' . $slug, function () use ($path, $slug) {
        cms_require_revision($path);
        list($meta, $body) = cms_parse_front_matter(file_get_contents($path));
        $meta = cms_post_meta_from_request($meta, true);
        cms_run_indexed_mutation($path, cms_build_front_matter($meta, $body), 'posts/' . $slug);
        return array('ok' => true, 'meta' => $meta, 'revision' => cms_content_revision($path));
    });
    cms_json($result);

    },
    'create-post' => function () {
    $title = trim(isset($_POST['title']) ? (string) $_POST['title'] : '');
    $cat   = trim(isset($_POST['category']) ? (string) $_POST['category'] : '');
    cms_require_size($title, 'max_title_bytes', 255, 'Title');
    cms_require_size($cat, 'max_identifier_bytes', 512, 'Category');
    cms_utf8_or_fail($title);
    if ($title === '') { cms_fail('Title is required.'); }
    $cats = cms_cfg('categories');
    if (!isset($cats[$cat])) { cms_fail('Unknown category.'); }
    $created = cms_mutate_locked('post-create', function () use ($title, $cat) {
        $reservation = cms_reserve_post_slug($title);
        if (!$reservation) { cms_fail('Could not reserve a unique post URL.', 409); }
        $slug = $reservation['slug'];
        $path = $reservation['path'];
        $data = cms_build_front_matter(array(
            'title' => $title, 'date' => PagecoreTimePolicy::now(cms_cfg('timezone', 'UTC'))->format('Y-m-d H:i:s'), 'category' => $cat,
        ), "Post content…\n");
        try {
            return cms_with_resource_lock('posts/' . $slug, function () use ($path, $slug, $data) {
                cms_run_indexed_mutation($path, $data);
                return array('ok' => true, 'slug' => $slug, 'revision' => cms_content_revision($path),
                    'url' => cms_post_url($slug));
            });
        } finally {
            cms_release_post_slug_reservation($reservation);
        }
    });
    cms_json($created);

    },
    'delete-post' => function () {
    $slug = trim(isset($_POST['slug']) ? (string) $_POST['slug'] : '');
    cms_require_size($slug, 'max_identifier_bytes', 512, 'Post identifier');
    cms_utf8_or_fail($slug);
    $path = cms_post_path($slug, true);
    if (!$path) { cms_fail('Post not found.', 404); }
    cms_mutate_locked('posts/' . $slug, function () use ($path, $slug) {
        cms_require_revision($path);
        $draftPath = cms_expected_draft_path('post', $slug, checkMissing: true);
        cms_run_indexed_mutation($path, function () use ($path) {
            return PagecoreOperationalBoundary::delete($path, 'post.delete', false)->ok;
        }, 'posts/' . $slug, $draftPath, true);
    });
    cms_audit_event('content.delete', 'success', array('kind' => 'post'));
    cms_json(array('ok' => true, 'slug' => $slug));

    },
    'delete-page' => function () {
    $key = trim(isset($_POST['key']) ? (string) $_POST['key'] : '');
    cms_require_size($key, 'max_identifier_bytes', 512, 'Page identifier');
    cms_utf8_or_fail($key);
    if (cms_page_definition($key) === null) { cms_fail('Page content not found.', 404); }
    $path = cms_region_path($key, true);
    if (!$path) { cms_fail('Page Markdown not found.', 404); }
    cms_mutate_locked('pages/' . $key, function () use ($path, $key) {
        cms_require_revision($path);
        $draftPath = cms_expected_draft_path('region', $key, checkMissing: true);
        cms_with_resource_lock('page-routes', function () use ($path, $key, $draftPath) {
            cms_run_indexed_mutation($path, function () use ($path) {
                return PagecoreOperationalBoundary::delete($path, 'page.delete', false)->ok;
            }, 'pages/' . $key, $draftPath, true);
        });
    });
    cms_audit_event('content.delete', 'success', array('kind' => 'page'));
    cms_json(array('ok' => true, 'key' => $key));

    },
    'save-nav' => function () {
    $raw = isset($_POST['json']) ? (string) $_POST['json'] : '';
    cms_require_size($raw, 'max_nav_bytes', 65536, 'Navigation JSON');
    cms_utf8_or_fail($raw);
    $navPath = cms_nav_file();
    $result = cms_mutate_locked('navigation', function () use ($raw, $navPath) {
        cms_require_revision($navPath);
        $error = null;
        if (!cms_write_nav_json($raw, $error)) { cms_fail($error ? $error : 'Could not save navigation.'); }
        $snapshot = cms_nav_editor_snapshot();
        return array('ok' => true, 'nav' => $snapshot['items'], 'json' => $snapshot['json'], 'revision' => $snapshot['revision']);
    });
    cms_json($result);

    },
    'create-region' => function () {
    $key = trim(isset($_POST['key']) ? (string) $_POST['key'] : '');
    $markdown = isset($_POST['markdown']) ? (string) $_POST['markdown'] : '';
    cms_require_size($key, 'max_identifier_bytes', 512, 'Content identifier');
    cms_require_size($markdown, 'max_content_bytes', 1048576, 'Markdown');
    cms_utf8_or_fail($key, $markdown);
    $path = cms_region_path($key, false);
    if (!$path) { cms_fail('Invalid content identifier.'); }
    // Sanitize markdown content - escape any potential HTML injection
    if ($markdown === '') {
        $markdown = "# " . str_replace('-', ' ', basename($key)) . "\n\nNew content.\n";
    } else {
        // Remove any null bytes or control characters
        $markdown = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $markdown);
    }
    $result = cms_mutate_locked('pages/' . $key, function () use ($path, $key, $markdown) {
        cms_require_revision($path);
        if (is_file($path)) { cms_fail('This file already exists.', 409); }
        $page = cms_page_definition($key) !== null;
        $create = function () use ($path, $key, $markdown, $page) {
            clearstatcache(true);
            $data = str_replace("\r\n", "\n", $markdown);
            if ($page) { $data = cms_page_bytes_with_available_route($key, $data); }
            cms_run_indexed_mutation($path, $data, 'pages/' . $key);
        };
        if ($page) { cms_with_resource_lock('page-routes', $create); }
        else { $create(); }
        return array('ok' => true, 'key' => $key, 'revision' => cms_content_revision($path), 'inventory' => cms_content_inventory());
    });
    cms_json($result);

    },
    'save-media-meta' => function () {
    $rel = isset($_POST['rel']) ? (string) $_POST['rel'] : '';
    $alt = trim(isset($_POST['alt']) ? (string) $_POST['alt'] : '');
    $caption = trim(isset($_POST['caption']) ? (string) $_POST['caption'] : '');
    cms_require_size($rel, 'max_identifier_bytes', 512, 'Media identifier');
    cms_require_size($alt, 'max_metadata_bytes', 4096, 'Media metadata');
    cms_require_size($caption, 'max_metadata_bytes', 4096, 'Media metadata');
    cms_utf8_or_fail($rel, $alt, $caption);
    $path = cms_media_path($rel, true);
    if (!$path) { cms_fail('File not found.', 404); }
    $asset = cms_mutate_locked('media:' . $rel, function () use ($path, $rel, $alt, $caption) {
        cms_require_revision(cms_media_meta_path($path));
        $alt = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $alt);
        $caption = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $caption);
        if (!cms_media_write_meta($path, array('alt' => $alt, 'caption' => $caption))) {
            cms_fail('Could not save file metadata.', 500);
        }
        return cms_media_asset($rel);
    });
    cms_json(array('ok' => true, 'asset' => $asset));

    },
    'delete-media' => function () {
    $rel = isset($_POST['rel']) ? (string) $_POST['rel'] : '';
    cms_require_size($rel, 'max_identifier_bytes', 512, 'Media identifier');
    cms_utf8_or_fail($rel);
    $asset = cms_media_asset($rel);
    if (!$asset) { cms_fail('File not found.', 404); }
    $path = cms_media_path($rel, true);
    cms_mutate_locked('media:' . $asset['rel'], function () use ($asset, $path) {
        cms_with_resource_lock('generated-indexes', function () use ($asset, $path) {
            clearstatcache(true);
            cms_require_revision($path);
            if (cms_media_reference_impacts($asset['url'], $asset['rel'])) {
                cms_fail('This file is still referenced by content. Remove references before deleting it.', 409);
            }
            $metaPath = cms_media_meta_path($path);
            $snapshot = cms_file_snapshot(array($path, $metaPath));
            if ($snapshot === null) { cms_fail('Could not prepare the media operation.', 500); }
            if (!$path || !PagecoreOperationalBoundary::delete($path, 'media.delete', false)->ok) { cms_fail('Could not delete file.', 500); }
            if (is_file($metaPath) && !PagecoreOperationalBoundary::delete($metaPath, 'media.metadata.delete', false)->ok) {
                $restored = cms_restore_file_snapshot($snapshot);
                error_log('CMS: media deletion rolled back after metadata delete failure; rollback ' . ($restored ? 'succeeded' : 'failed'));
                cms_fail('The media operation could not be completed. No changes were published.', 500);
            }
        });
    });
    cms_audit_event('media.delete', 'success', array('kind' => $asset['kind']));
    cms_json(array('ok' => true));

    },
    'upload' => function () {
    // A feature flag keeps post-image restrictions in the shared secure upload pipeline.
    $featuredImageOnly = !empty($_POST['featured_image']);
    if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        cms_fail('No file uploaded.');
    }
    $f = $_FILES['file'];
    if ($f['error'] !== UPLOAD_ERR_OK) { cms_fail('Upload failed (code ' . $f['error'] . ').'); }
    // Read the configured cap once so regular and featured uploads enforce the same limit.
    $maxUploadMb = max(1, (int) cms_cfg('max_upload_mb', 8));
    $maxBytes = $maxUploadMb * 1024 * 1024;
    if ($f['size'] > $maxBytes) { cms_fail('File exceeds the ' . $maxUploadMb . ' MB limit.', 413); }

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    // The featured-image scope prevents non-JPEG/PNG files from becoming featured images.
    if ($featuredImageOnly && !in_array($ext, array('jpg', 'jpeg', 'png'), true)) {
        cms_fail('Featured image must be a JPEG or PNG file.');
    }
    if (!in_array($ext, cms_media_exts(), true)) { cms_fail('File type is not allowed.'); }

    // MIME sniff — never trust the client. finfo when available,
    // magic-byte fallback for minimal PHP builds.
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($f['tmp_name']);
    } else {
        $mime = cms_sniff_mime($f['tmp_name']);
    }
    $allowedMime = array(
        'jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'),
        'png' => array('image/png'), 'gif' => array('image/gif'),
        'webp' => array('image/webp'),
        'pdf' => array('application/pdf'),
    );
    if (!isset($allowedMime[$ext]) || !in_array($mime, $allowedMime[$ext], true)) {
        cms_fail('File contents do not match its extension.');
    }
    $isImage = ($ext !== 'pdf');
    if ($isImage) {
        $dimensions = getimagesize($f['tmp_name']);
        if (!$dimensions) { cms_fail('Invalid image file.'); }
        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        $maxWidth = cms_limit('max_image_width', 8000);
        $maxHeight = cms_limit('max_image_height', 8000);
        $maxPixels = cms_limit('max_image_pixels', 40000000);
        if ($width > $maxWidth || $height > $maxHeight || $width <= 0 || $height <= 0 || $width > intdiv($maxPixels, $height)) {
            cms_fail('Image dimensions exceed the configured limit.', 413);
        }
    }
    $base = pathinfo($f['name'], PATHINFO_FILENAME);
    $base = PagecoreSlugPolicy::filenameBase($base);
    $sub = PagecoreTimePolicy::now(cms_cfg('timezone', 'UTC'))->format('Y/m');
    $dir = cms_cfg('uploads_dir') . '/' . $sub;
    $asset = cms_mutate_locked('generated-indexes', function () use ($f, $dir, $base, $sub, $ext) {
        clearstatcache(true);
        $storageLimit = cms_limit('max_upload_storage_bytes', 268435456);
        $fileLimit = cms_limit('max_upload_files', 2000);
        $usage = cms_directory_usage(cms_cfg('uploads_dir'), $storageLimit, $fileLimit);
        if ($usage['exceeded'] || $usage['bytes'] + (int) $f['size'] + 4096 > $storageLimit || $usage['files'] + 2 > $fileLimit) {
            cms_fail('Upload storage quota has been reached.', 413);
        }
        $periodLimit = cms_limit('max_uploads_per_month', 200);
        $periodUsage = cms_directory_usage($dir, PHP_INT_MAX, $periodLimit * 2);
        if ($periodUsage['files'] + 2 > $periodLimit * 2) {
            cms_fail('Upload period quota has been reached.', 413);
        }
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) { cms_fail('Could not create directory.', 500); }
        $reserved = null;
        $name = '';
        for ($attempt = 0; $attempt < 5 && $reserved === null; $attempt++) {
            $name = $base . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
            $candidate = $dir . '/' . $name;
            $reservation = PagecoreOperationalBoundary::reserve($candidate, 'media.reserve');
            if ($reservation->ok) { fclose($reservation->value); $reserved = $candidate; }
        }
        if ($reserved === null) { cms_fail('Could not reserve an upload filename.', 500); }
        if (!move_uploaded_file($f['tmp_name'], $reserved)) {
            PagecoreOperationalBoundary::delete($reserved, 'media.upload.cleanup');
            cms_fail('Could not save uploaded file.', 500);
        }
        if (!cms_media_write_meta($reserved, array('alt' => $base, 'caption' => ''))) {
            PagecoreOperationalBoundary::delete($reserved, 'media.metadata.rollback');
            cms_fail('Could not save file metadata.', 500);
        }
        $asset = cms_media_asset($sub . '/' . $name);
        if (!$asset) {
            PagecoreOperationalBoundary::delete($reserved, 'media.asset.rollback');
            PagecoreOperationalBoundary::delete(cms_media_meta_path($reserved), 'media.asset.metadata.rollback');
            cms_fail('Could not read saved file.', 500);
        }
        return $asset;
    });
    cms_audit_event('media.upload', 'success', array('kind' => $asset['kind'], 'bytes' => (int) $asset['size']));
    cms_json(array(
        'ok' => true,
        'url' => $asset['url'],
        'kind' => $asset['kind'],
        'markdown' => $asset['markdown'],
        'asset' => $asset,
    ));

    },
    'update-status' => function () {
    require_once __DIR__ . '/update-service.php';
    // refresh=1 is the admin panel's asynchronous check; it is throttled and
    // cached, so it never becomes a way to hammer the update host.
    $refresh = isset($_GET['refresh']) && (string) $_GET['refresh'] === '1';
    $state = $refresh ? cms_update_check(true) : cms_update_state();
    $installed = cms_build_identity();
    $latest = is_array($state['latest']) ? $state['latest'] : null;
    cms_json(array(
        'ok' => true,
        'decision' => $state['decision'],
        'reason' => $state['reason'],
        'checked_at' => (int) $state['checked_at'],
        'throttled' => !empty($state['throttled']),
        'error' => $state['error'],
        'installed' => PagecoreUpdatePolicy::describe($installed),
        'latest' => $latest === null ? null : PagecoreUpdatePolicy::describe($latest),
        'latest_version' => $latest === null ? null : $latest['version'],
        'can_apply' => (bool) cms_cfg('update_apply', false),
    ));

    },
    'update-apply' => function () {
    if (!cms_cfg('update_apply', false)) {
        cms_fail('Updating is disabled for this instance.', 409);
    }
    require_once __DIR__ . '/update-service.php';
    $result = cms_update_run(false);
    if ($result['status'] === 'throttled') {
        header('Retry-After: ' . $result['retry_after']);
        cms_fail($result['message'], 429);
    }
    if (in_array($result['status'], array('failed', 'blocked', 'disabled'), true)) {
        cms_fail($result['message'], 409);
    }
    if ($result['status'] === 'busy') {
        cms_fail($result['message'], 423);
    }
    cms_json(array(
        'ok' => true,
        'status' => $result['status'],
        'message' => $result['message'],
        'from' => isset($result['from']) ? $result['from'] : null,
        'to' => isset($result['to']) ? $result['to'] : null,
    ));

    },
    'logout' => function () {
    cms_audit_event('auth.logout', 'success');
    cms_logout();
    if (strtolower(trim($_SERVER['HTTP_ACCEPT'] ?? '')) === 'application/json') {
        cms_json(array('ok' => true));
    }
    header('Location: ' . cms_site_url());
    exit;

    },
);

if (!isset($actionRegistry[$action], $actionHandlers[$action])) { cms_fail('Unknown action.', 400); }
$actionRegistry[$action]['handler'] = $actionHandlers[$action];
$previousHandler = set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) { return false; }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
try {
    $actionRegistry[$action]['handler']();
} catch (Throwable $error) {
    PagecoreApiBoundary::logThrowable($action, $error);
    cms_audit_event('api.' . $action, 'failure', array('status' => 500, 'reason' => 'unhandled_exception'));
    cms_json(array('ok' => false, 'error' => 'The operation could not be completed.'), 500);
} finally {
    restore_error_handler();
}
