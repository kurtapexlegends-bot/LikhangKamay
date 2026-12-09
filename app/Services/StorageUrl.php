<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class StorageUrl
{
    /**
     * Resolve a storage path into a fully qualified, browser-accessible public URL.
     *
     * @param string|null $path The relative path or URL
     * @param string|null $default Fallback URL if path is empty
     * @return string|null
     */
    public static function url(?string $path, ?string $default = null): ?string
    {
        if (empty($path)) {
            return $default;
        }

        // Return external/blob/data URLs immediately (rewriting Supabase public media through same-origin proxy when configured)
        if (filter_var($path, FILTER_VALIDATE_URL) || str_starts_with($path, 'data:') || str_starts_with($path, 'blob:')) {
            return self::rewriteSupabasePublicUrl($path);
        }

        // Static public assets (e.g., /images/placeholder.svg, /models/demo/...)
        if (str_starts_with($path, '/images/') || str_starts_with($path, 'images/')
            || str_starts_with($path, '/models/') || str_starts_with($path, 'models/')
            || str_starts_with($path, '/demo/') || str_starts_with($path, 'demo/')) {
            return str_starts_with($path, '/') ? $path : '/' . $path;
        }

        // Strip any accidental leading '/storage/' or 'storage/' prefix
        $cleanPath = preg_replace('#^/?storage/#', '', $path);
        $disk = self::disk();

        // Synthetic test fixtures & orphaned legacy demo fallback safeguard
        if (str_contains($cleanPath, 'synthetic_bamboo') || str_contains($cleanPath, 'bTidkz3NCqLS0e1m3bAP8wjljgo6RiwCOIfCU8sV')) {
            return '/images/demo/products/espresso-cup-cover.jpg';
        }

        try {
            /** @var \Illuminate\Filesystem\FilesystemAdapter $adapter */
            $adapter = Storage::disk($disk);
            return self::rewriteSupabasePublicUrl((string) $adapter->url($cleanPath));
        } catch (\Throwable $e) {
            return asset('storage/' . ltrim($cleanPath, '/'));
        }
    }

    /**
     * Rewrite direct Supabase public bucket URLs through the configured same-origin media proxy
     * (e.g. /media/* via Vercel Edge) so ISP blocks on *.supabase.co never break storefront media.
     */
    public static function rewriteSupabasePublicUrl(string $url): string
    {
        $proxyPath = trim((string) config('filesystems.media_proxy_path', ''));
        if ($proxyPath === '') {
            return $url;
        }

        if (!preg_match('#^https?://[a-z0-9-]+\.supabase\.co/storage/v1/object/public/([^/]+)/(.+)$#i', $url, $matches)) {
            return $url;
        }

        $configuredBucket = trim((string) config('filesystems.disks.s3.bucket', ''));
        if ($configuredBucket !== '' && strcasecmp($matches[1], $configuredBucket) !== 0) {
            return $url;
        }

        $appUrl = rtrim((string) config('app.url', ''), '/');
        $normalizedProxyPath = '/' . trim($proxyPath, '/');
        $proxyBase = $appUrl !== '' ? $appUrl . $normalizedProxyPath : $normalizedProxyPath;

        return $proxyBase . '/' . ltrim($matches[2], '/');
    }

    /**
     * Resolve the active storage disk (s3 in production/cloud, public locally).
     */
    public static function disk(): string
    {
        $defaultDisk = (string) config('filesystems.default', 'public');
        $publicDriver = (string) config('filesystems.disks.public.driver', 'local');

        return ($defaultDisk === 's3' || $publicDriver === 's3') ? 's3' : 'public';
    }

    /**
     * Resolve the private storage disk for sensitive KYC / HR documents.
     */
    public static function privateDisk(): string
    {
        $defaultDisk = (string) config('filesystems.default', 'local');
        $privateDriver = (string) config('filesystems.disks.private.driver', 'local');

        return ($defaultDisk === 's3' || $privateDriver === 's3') ? 's3_private' : 'private';
    }

    /**
     * Safely delete a file from the active (or specified) storage disk.
     */
    public static function delete(?string $path, ?string $disk = null): bool
    {
        if (empty($path)) {
            return false;
        }

        $cleanPath = preg_replace('#^/?storage/#', '', $path);
        $targetDisk = $disk ?: self::disk();

        try {
            return Storage::disk($targetDisk)->delete($cleanPath);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
