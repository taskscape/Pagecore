<?php
require_once __DIR__ . '/json-policy.php';

final class PagecoreContentCache {
    /** Fingerprint the actual Markdown bytes, including external in-place edits. */
    public static function manifest($postsDirectory) {
        $files = array();
        if (!is_dir($postsDirectory)) { return $files; }
        $paths = glob(rtrim($postsDirectory, '/\\') . DIRECTORY_SEPARATOR . '*.md', GLOB_ERR);
        if ($paths === false) { return null; }
        foreach ($paths as $path) {
            if (!is_file($path)) { continue; }
            $hash = @hash_file('sha256', $path);
            if ($hash === false) { return null; }
            $files[basename($path)] = $hash;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    public static function manifestMatches($json, $index, $postsDirectory, string $context = '') {
        $decoded = PagecoreJsonPolicy::decodeObject((string) $json);
        $stored = $decoded->ok ? $decoded->value : null;
        if (!is_array($stored) || ($stored['version'] ?? null) !== 3 || ($stored['context'] ?? null) !== $context
            || !is_array($stored['files'] ?? null) || !is_string($stored['index_hash'] ?? null)
            || !hash_equals($stored['index_hash'], hash('sha256', $index))) { return false; }
        return $postsDirectory === null || $stored['files'] === self::manifest($postsDirectory);
    }

    public static function manifestJson(array $files, $index, string $context = '') {
        try {
            return PagecoreJsonPolicy::encodeStrict(array(
                'version' => 3, 'context' => $context, 'files' => $files, 'index_hash' => hash('sha256', $index),
            ));
        }
        catch (Throwable $error) { return false; }
    }

    public static function renderKey($markdown, $rendererIdentity, $safetyPolicy) {
        return hash('sha256', (string) $rendererIdentity . "\0" . (string) $safetyPolicy . "\0" . (string) $markdown);
    }

    /** Cache only already-sanitized renderer output; callers retain atomic-write policy. */
    public static function rendered($markdown, $enabled, $cacheDirectory, $rendererIdentity, $safetyPolicy, callable $renderer, callable $writer) {
        if (!$enabled) { return $renderer($markdown); }
        $key = self::renderKey($markdown, $rendererIdentity, $safetyPolicy);
        $path = rtrim($cacheDirectory, '/\\') . DIRECTORY_SEPARATOR . $key . '.html';
        if (is_file($path)) {
            $cached = file_get_contents($path);
            if ($cached !== false) { return $cached; }
        }
        $html = (string) $renderer($markdown);
        $writer($path, $html);
        return $html;
    }
}
