<?php
require_once __DIR__ . '/front-matter.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/routes.php';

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

    public static function identity(string $url, string $base = ''): string {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) { return $url; }
        if ($base === '' && !isset($parts['path'])) { return $url; }
        $path = $parts['path'] ?? '';
        $origin = '';
        if (str_starts_with($url, '//') && isset($parts['host'])) {
            $scheme = parse_url($base, PHP_URL_SCHEME);
            $origin = is_string($scheme) ? (PagecoreRoutes::origin($scheme . ':' . $url) ?? $url)
                : '//' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        } elseif (isset($parts['scheme'])) {
            $origin = PagecoreRoutes::origin($url);
            if ($origin === null) { return $url; }
        } elseif ($base !== '') {
            $origin = PagecoreRoutes::origin($base) ?? '';
            $basePath = parse_url($base, PHP_URL_PATH) ?: '/';
            if ($path === '') { $path = $basePath; }
            elseif ($path[0] !== '/') { $path = substr($basePath, 0, strrpos($basePath, '/') + 1) . $path; }
        }
        $path = rawurldecode(self::removeDotSegments($path));
        $query = '';
        if (str_ends_with($path, '/media-file.php')) {
            $query = $parts['query'] ?? '';
            parse_str($query, $parameters);
            if (is_string($parameters['path'] ?? null)) { $query = 'path=' . rawurlencode($parameters['path']); }
        }
        return $origin . $path . ($query !== '' ? '?' . $query : '');
    }

    private static function removeDotSegments(string $path): string {
        if (!str_starts_with($path, '/')) { return $path; }
        $segments = explode('/', substr($path, 1));
        $resolved = array();
        foreach ($segments as $index => $segment) {
            $dot = rawurldecode($segment);
            if ($dot === '.' || $dot === '..') {
                if ($dot === '..') { array_pop($resolved); }
                if ($index === count($segments) - 1) { $resolved[] = ''; }
            } else {
                $resolved[] = $segment;
            }
        }
        return '/' . implode('/', $resolved);
    }
}
