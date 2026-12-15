<?php

namespace App\Support;

class PublicStorageUrl
{
    /**
     * Build a public URL for a storage path.
     *
     * Uses /api/media/{path} so files are streamed by Laravel. This avoids
     * Apache 403s on public/storage symlinks (common on shared hosting when
     * new folders like storage/app/public/doctors are created by PHP-FPM).
     */
    public static function resolve(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $path = trim($path);

        if (preg_match('#/storage/(https?://.+)$#i', $path, $matches)) {
            return self::resolve($matches[1]);
        }

        if (preg_match('#/api/media/(https?://.+)$#i', $path, $matches)) {
            return self::resolve($matches[1]);
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return self::encodeUrl(self::normalizeFullUrl($path));
        }

        // Relative disk path, e.g. "doctors/foo.jpg" or "/storage/doctors/foo.jpg"
        $relative = self::toRelativePath($path);
        if ($relative === null || $relative === '') {
            return null;
        }

        return self::encodeUrl(self::mediaUrl($relative));
    }

    private static function normalizeFullUrl(string $url): string
    {
        if (preg_match('#/storage/(https?://.+)$#i', $url, $matches)) {
            return self::resolve($matches[1]) ?? $url;
        }

        $parsed = parse_url($url);
        if ($parsed === false || empty($parsed['path'])) {
            return $url;
        }

        $path = $parsed['path'];

        // Rewrite legacy /storage/* links to the media route
        if (str_starts_with($path, '/storage/')) {
            $relative = ltrim(substr($path, strlen('/storage/')), '/');

            return self::mediaUrl($relative);
        }

        // Already a media URL — keep host/scheme, normalize path encoding later
        if (preg_match('#^/api/media/(.+)$#', $path, $matches) || preg_match('#^/media/(.+)$#', $path, $matches)) {
            return self::mediaUrl($matches[1]);
        }

        return $url;
    }

    private static function toRelativePath(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);

        if (str_starts_with($path, '/storage/')) {
            return ltrim(substr($path, strlen('/storage/')), '/');
        }

        if (str_starts_with($path, 'storage/')) {
            return ltrim(substr($path, strlen('storage/')), '/');
        }

        if (str_starts_with($path, '/api/media/')) {
            return ltrim(substr($path, strlen('/api/media/')), '/');
        }

        if (str_starts_with($path, 'api/media/')) {
            return ltrim(substr($path, strlen('api/media/')), '/');
        }

        return ltrim($path, '/');
    }

    private static function mediaUrl(string $relative): string
    {
        $relative = ltrim(str_replace(['..', '\\'], '', $relative), '/');
        $base = rtrim((string) config('app.url'), '/');

        // APP_URL may be https://pocket.sd or https://pocket.sd/api
        if (str_ends_with($base, '/api')) {
            return $base.'/media/'.$relative;
        }

        return $base.'/api/media/'.$relative;
    }

    private static function encodeUrl(string $url): string
    {
        $parsed = parse_url($url);
        if ($parsed === false || empty($parsed['path'])) {
            return $url;
        }

        $segments = array_values(array_filter(
            explode('/', $parsed['path']),
            static fn (string $segment): bool => $segment !== ''
        ));

        if ($segments === []) {
            return $url;
        }

        $encodedPath = implode('/', array_map(static function (string $segment): string {
            return rawurlencode(rawurldecode($segment));
        }, $segments));

        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':'.$parsed['port'] : '';

        return $scheme.'://'.$host.$port.'/'.$encodedPath;
    }
}
