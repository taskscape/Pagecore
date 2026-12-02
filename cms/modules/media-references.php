<?php
require_once __DIR__ . '/front-matter.php';
require_once __DIR__ . '/markdown.php';

final class PagecoreMediaReferences {
    public static function destinations($markdown) {
        static $parser = null;
        $parser ??= new PagecoreMarkdown();
        return $parser->mediaDestinations((string) $markdown);
    }

    public static function urls($markdown): array {
        $content = PagecoreFrontMatter::parse($markdown);
        $destinations = self::destinations($content['body']);
        if (!empty($content['meta']['image'])) { $destinations[] = $content['meta']['image']; }
        return $destinations;
    }

    public static function matches($markdown, array $urls) {
        return (bool) array_intersect(array_map(self::identity(...), self::urls($markdown)),
            array_map(self::identity(...), array_filter($urls, 'strlen')));
    }

    public static function identity(string $url): string {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['path'])) { return $url; }
        $path = rawurldecode($parts['path']);
        $query = '';
        if (str_ends_with($path, '/media-file.php')) {
            $query = $parts['query'] ?? '';
            parse_str($query, $parameters);
            if (is_string($parameters['path'] ?? null)) { $query = 'path=' . rawurlencode($parameters['path']); }
        }
        $origin = isset($parts['host']) ? (PagecoreRoutes::origin($url) ?? $url) : '';
        if (str_starts_with($url, '//') && isset($parts['host'])) {
            $origin = '//' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }
        return $origin . $path . ($query !== '' ? '?' . $query : '');
    }
}
