const SUPABASE_PUBLIC_MEDIA_RE = /^https?:\/\/[a-z0-9-]+\.supabase\.co\/storage\/v1\/object\/public\/likhangkamay-media\/(.+)$/i;

function shouldUseSameOriginMediaProxy() {
    if (typeof window === 'undefined' || !window.location?.hostname) {
        return false;
    }

    const host = window.location.hostname.toLowerCase();
    return host !== 'localhost'
        && host !== '127.0.0.1'
        && host !== '[::1]'
        && !host.endsWith('.test')
        && !host.endsWith('.local');
}

/**
 * Rewrite direct Supabase public bucket URLs to the same-origin Vercel edge proxy (/media/*)
 * on deployed environments so ISP blocks against *.supabase.co never break images or 3D models.
 *
 * @param {string} url
 * @param {boolean} [forceProxy]
 * @returns {string}
 */
export function rewriteProxiedStorageUrl(url, forceProxy = shouldUseSameOriginMediaProxy()) {
    if (!url || typeof url !== 'string' || !forceProxy) {
        return url;
    }

    const match = url.match(SUPABASE_PUBLIC_MEDIA_RE);
    if (!match || !match[1]) {
        return url;
    }

    return `/media/${match[1].replace(/^\/+/, '')}`;
}

/**
 * Resolve any media asset path (image, 3D GLB/GLTF, document) into a browser-accessible URL.
 *
 * @param {string|null|undefined} path
 * @param {string|null} fallback
 * @returns {string|null}
 */
export function resolveMediaUrl(path, fallback = null) {
    if (!path || typeof path !== 'string' || path.trim() === '') {
        return fallback;
    }

    const trimmed = path.trim();

    // Already a complete external URL or browser memory blob/data URL
    if (
        trimmed.startsWith('http://') ||
        trimmed.startsWith('https://') ||
        trimmed.startsWith('data:') ||
        trimmed.startsWith('blob:')
    ) {
        return rewriteProxiedStorageUrl(trimmed);
    }

    // Already an absolute path on web root (/images/..., /storage/..., /media/..., etc.)
    if (trimmed.startsWith('/')) {
        return trimmed;
    }

    // Static public directory paths without leading slash
    if (
        trimmed.startsWith('images/') ||
        trimmed.startsWith('models/') ||
        trimmed.startsWith('build/') ||
        trimmed.startsWith('demo/') ||
        trimmed.startsWith('media/')
    ) {
        return `/${trimmed}`;
    }

    // Storage path missing leading slash
    if (trimmed.startsWith('storage/')) {
        return `/${trimmed}`;
    }

    // Relative storage file upload (e.g. 'products/abc.jpg' -> '/storage/products/abc.jpg')
    return `/storage/${trimmed}`;
}

/**
 * Resolve any image path into a fully qualified, browser-accessible URL.
 * Safely handles:
 * - Full URLs ('http://', 'https://') with automatic same-origin proxy rewriting for Supabase media
 * - Inline data URLs ('data:') and local blob URLs ('blob:')
 * - Root-relative web paths ('/images/...', '/storage/...', '/media/...', '/models/...')
 * - Relative public asset paths ('images/...', 'models/...')
 * - Relative storage upload paths ('products/...', 'avatars/...')
 * - Missing, null, or empty string values with a reliable fallback
 *
 * @param {string|null|undefined} path
 * @param {string} fallback
 * @returns {string}
 */
export function resolveImageUrl(path, fallback = '/images/placeholder.svg') {
    return resolveMediaUrl(path, fallback);
}
