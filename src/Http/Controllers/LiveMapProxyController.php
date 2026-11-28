<?php

namespace ZomboidConfigManager\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class LiveMapProxyController extends Controller
{
    private const BUILTIN_PROVIDERS = [
        'projectzomboidmap' => 'https://projectzomboidmap.com',
        'pzmap' => 'https://pzmap.org',
        'b42map' => 'https://b42map.com',
    ];

    public function show(Request $request): Response
    {
        $provider = (string) $request->query('provider', 'projectzomboidmap');
        return $this->showProvider($request, $provider);
    }

    public function showProvider(Request $request, string $provider = 'projectzomboidmap'): Response
    {
        $customBase = trim((string) $request->query('base', ''));
        $targetBase = $this->resolveProviderBase($provider, $customBase);
        return $this->serveMapHtml($request, $provider, $targetBase, $customBase);
    }

    public function pickerScript(): Response
    {
        $path = dirname(__DIR__, 3) . '/resources/js/pz-map-picker.js';
        if (!is_file($path)) {
            $path = dirname(__DIR__, 2) . '/resources/js/pz-map-picker.js';
        }

        $content = is_file($path) ? ((string) file_get_contents($path)) : '';

        return response($content, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=86400',
            'ETag' => '"' . md5($content) . '"',
        ]);
    }

    /**
     * Stateless HMAC-verified proxy for map metadata (map_info.json, .dzi, POIs) and rare image fallbacks.
     * Uses IPv4-only fast curl timeouts and caches JSON/DZI metadata so PHP-FPM never queues or times out.
     */
    public function tileProxy(Request $request): Response
    {
        $url = trim((string) $request->query('u', ''));
        $refererOrigin = trim((string) $request->query('r', 'https://projectzomboidmap.com'));
        $exp = (int) $request->query('e', 0);
        $sig = (string) $request->query('s', '');

        if ($url === '' || $exp < time()) {
            return response('Expired or invalid tile request', 403);
        }

        if (!$this->verifySessionSignature($refererOrigin, $exp, $sig)) {
            return response('Invalid tile signature', 403);
        }

        if (!$this->isSafePublicUrl($url)) {
            return response('Blocked URL', 400);
        }

        $pathForMime = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        $cacheableMeta = !$request->isMethod('head')
            && (bool) preg_match('/\.(?:json|dzi|xml|js|mjs|css)$/i', $pathForMime);

        return $this->fetchAndRelay($request, $url, $refererOrigin, $pathForMime, $cacheableMeta);
    }

    /**
     * Stateless asset proxy for JS/CSS/font bundles referenced by the upstream map page.
     */
    public function assetProxy(Request $request, string $provider, string $path): Response
    {
        $cleanPath = ltrim($path, '/');
        if ($cleanPath === '' || str_contains($cleanPath, '..')) {
            return response('Invalid asset path', 400);
        }

        $customBase = trim((string) $request->query('base', ''));
        if ($provider === 'custom') {
            $refererOrigin = trim((string) $request->query('r', ''));
            $exp = (int) $request->query('e', 0);
            $sig = (string) $request->query('s', '');
            if ($exp < time() || !$this->verifySessionSignature($refererOrigin, $exp, $sig)) {
                return response('Invalid custom asset signature', 403);
            }
            $targetBase = $this->resolveProviderBase('custom', $customBase);
        } else {
            if (!isset(self::BUILTIN_PROVIDERS[$provider])) {
                return response('Unknown map provider', 404);
            }
            $targetBase = self::BUILTIN_PROVIDERS[$provider];
        }

        $upstreamUrl = rtrim($targetBase, '/') . '/' . $cleanPath;
        $forwardParams = $request->except(['base', 'provider', 'r', 'e', 's']);
        if (!empty($forwardParams)) {
            $upstreamUrl .= '?' . http_build_query($forwardParams);
        }

        if (!$this->isSafePublicUrl($upstreamUrl)) {
            return response('Invalid upstream asset URL', 400);
        }

        $cacheable = !$request->isMethod('head')
            && (bool) preg_match('/\.(?:js|mjs|css|json|svg|woff2?)$/i', $cleanPath);

        return $this->fetchAndRelay($request, $upstreamUrl, rtrim($targetBase, '/'), $cleanPath, $cacheable);
    }

    private function fetchAndRelay(
        Request $request,
        string $upstreamUrl,
        string $refererOrigin,
        string $pathForMime,
        bool $cacheResponse = false
    ): Response {
        $cacheKey = 'pz_map_asset_' . md5($upstreamUrl);

        if ($cacheResponse) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['body'], $cached['status'], $cached['type'])) {
                return response($cached['body'], (int) $cached['status'], [
                    'Content-Type' => $cached['type'],
                    'Cache-Control' => 'public, max-age=86400',
                    'Access-Control-Allow-Origin' => '*',
                ]);
            }
        }

        try {
            $cleanRef = rtrim($refererOrigin, '/');
            $curlOptions = [];
            if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
                $curlOptions[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
            if (defined('CURLOPT_SSL_VERIFYPEER')) {
                $curlOptions[CURLOPT_SSL_VERIFYPEER] = false;
            }
            if (defined('CURLOPT_SSL_VERIFYHOST')) {
                $curlOptions[CURLOPT_SSL_VERIFYHOST] = false;
            }

            $client = Http::connectTimeout(4)
                ->timeout(8)
                ->withOptions([
                    'http_errors' => false,
                    'allow_redirects' => true,
                    'verify' => false,
                    'curl' => $curlOptions,
                ])
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                    'Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
                    'Referer' => $cleanRef . '/',
                    'Origin' => $cleanRef,
                ]);

            $res = $request->isMethod('head')
                ? $client->head($upstreamUrl)
                : $client->get($upstreamUrl);

            $status = $res->status();
            $contentType = $res->header('Content-Type') ?: $this->guessContentType($pathForMime);
            $body = $request->isMethod('head') ? '' : $res->body();

            if ($cacheResponse && $status === 200 && strlen($body) <= 2_500_000) {
                Cache::put($cacheKey, [
                    'status' => $status,
                    'type' => $contentType,
                    'body' => $body,
                ], now()->addHours(12));
            }

            return response($body, $status, [
                'Content-Type' => $contentType,
                'Cache-Control' => $status === 200 ? 'public, max-age=86400' : 'no-store',
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
            ]);
        } catch (Throwable) {
            return response('Upstream map resource unavailable', 502);
        }
    }

    private function serveMapHtml(Request $request, string $provider, string $targetBase, string $customBase): Response
    {
        $cacheKey = 'pz_live_map_html_v17_' . md5($targetBase);

        $cached = Cache::remember($cacheKey, now()->addHours(2), function () use ($targetBase): array {
            try {
                $curlOptions = [];
                if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
                    $curlOptions[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                }
                if (defined('CURLOPT_SSL_VERIFYPEER')) {
                    $curlOptions[CURLOPT_SSL_VERIFYPEER] = false;
                }
                if (defined('CURLOPT_SSL_VERIFYHOST')) {
                    $curlOptions[CURLOPT_SSL_VERIFYHOST] = false;
                }

                $res = Http::connectTimeout(5)
                    ->timeout(10)
                    ->withOptions([
                        'verify' => false,
                        'allow_redirects' => true,
                        'curl' => $curlOptions,
                    ])
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                        'Accept' => 'text/html,application/xhtml+xml',
                    ])
                    ->get(rtrim($targetBase, '/') . '/');

                if ($res->successful()) {
                    $body = $res->body();
                    if (!str_contains($body, 'cf-browser-verification') && !str_contains($body, '_cf_chl_opt')) {
                        $effectiveUri = (string) $res->effectiveUri();
                        $effectiveOrigin = $this->extractOrigin($effectiveUri) ?: $targetBase;
                        return [
                            'html' => $body,
                            'origin' => $effectiveOrigin,
                        ];
                    }
                }
            } catch (Throwable) {
                // Handled below
            }

            return ['html' => '', 'origin' => $targetBase];
        });

        $rawHtml = (string) ($cached['html'] ?? '');
        $effectiveOrigin = rtrim((string) ($cached['origin'] ?? $targetBase), '/');

        if ($rawHtml === '') {
            Cache::forget($cacheKey);
            $escapedBase = htmlspecialchars($effectiveOrigin . '/', ENT_QUOTES, 'UTF-8');
            $fallbackTemplate = <<<'HTML'
<!doctype html>
<html>
<head><meta charset="utf-8"><title>Loading Map...</title></head>
<body style="background:#050911;color:#cbd5e1;font-family:sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;">
<script>window.location.replace("__PZ_ESCAPED_BASE__" + window.location.search + window.location.hash);</script>
Loading map...
</body>
</html>
HTML;
            $fallback = strtr($fallbackTemplate, [
                '__PZ_ESCAPED_BASE__' => $escapedBase,
            ]);
            return response($fallback, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'X-Frame-Options' => 'SAMEORIGIN',
            ]);
        }

        // Remove restrictive meta CSP headers and crossorigin attributes so scripts/styles load same-origin cleanly
        $html = preg_replace('/<meta[^>]+http-equiv=["\']Content-Security-Policy["\'][^>]*>/i', '', $rawHtml) ?? $rawHtml;
        $html = preg_replace('/\scrossorigin(?:=["\'][^"\']*["\'])?/i', '', $html) ?? $html;

        $safeProvider = preg_replace('/[^A-Za-z0-9_-]/', '', $provider) ?: 'projectzomboidmap';
        $assetPrefix = '/zomboid-config/live-map-asset/' . $safeProvider;

        $sigExp = time() + 21600; // 6 hours
        $sigToken = $this->signSession($effectiveOrigin, $sigExp);

        $customAssetQuery = ($safeProvider === 'custom' && $customBase !== '')
            ? 'base=' . rawurlencode($customBase) . '&r=' . rawurlencode($effectiveOrigin) . '&e=' . $sigExp . '&s=' . $sigToken
            : '';

        // Rewrite root-relative src="/..." and href="/..."
        $html = preg_replace_callback(
            '/(<(?:script|link|img|source)\b[^>]*?\b(?:src|href)=["\'])\/(?!\/)([^"\']+)(["\'])/i',
            function (array $m) use ($assetPrefix, $customAssetQuery, $effectiveOrigin): string {
                $pathPart = $m[2];
                if (str_starts_with($pathPart, 'zomboid-config/')) {
                    return $m[0];
                }
                if (preg_match('/\.(?:png|jpe?g|webp|avif|gif|ico|svg)(?:\?|$)/i', $pathPart)) {
                    return $m[1] . $effectiveOrigin . '/' . $pathPart . $m[3];
                }
                $suffix = '';
                if ($customAssetQuery !== '') {
                    $suffix = (str_contains($pathPart, '?') ? '&' : '?') . $customAssetQuery;
                }
                return $m[1] . $assetPrefix . '/' . $pathPart . $suffix . $m[3];
            },
            $html
        ) ?? $html;

        // Rewrite relative src/href (e.g. "assets/app.js", "./style.css") to stateless assetPrefix
        $html = preg_replace_callback(
            '/(<(?:script|link)\b[^>]*?\b(?:src|href)=["\'])(?!https?:|\/\/|\/|#|data:|javascript:)([^"\']+)(["\'])/i',
            function (array $m) use ($assetPrefix, $customAssetQuery): string {
                $cleanRel = ltrim($m[2], './');
                $suffix = '';
                if ($customAssetQuery !== '') {
                    $suffix = (str_contains($cleanRel, '?') ? '&' : '?') . $customAssetQuery;
                }
                return $m[1] . $assetPrefix . '/' . $cleanRel . $suffix . $m[3];
            },
            $html
        ) ?? $html;

        $jsAssetPrefix = json_encode($assetPrefix, JSON_UNESCAPED_SLASHES);
        $jsUpstreamOrigin = json_encode($effectiveOrigin, JSON_UNESCAPED_SLASHES);
        $jsSigExp = (int) $sigExp;
        $jsSigToken = json_encode($sigToken, JSON_UNESCAPED_SLASHES);
        $jsCustomAssetQuery = json_encode($customAssetQuery, JSON_UNESCAPED_SLASHES);

        // Classic proven <head> injection (v1.9.5 - v2.1.1):
        // - Forces OpenSeadragon onto 2D Canvas drawer (so direct cross-origin <img> tiles draw cleanly without WebGL CORS errors)
        // - Loads .jpg/.png/.webp tiles DIRECTLY from the CDN (zero PHP-FPM queueing, zero 30s timeouts)
        // - Proxies JSON/DZI metadata via fast cached /zomboid-config/tile
        $headTemplate = <<<'HTML'
<style>
html, body { width: 100% !important; height: 100% !important; margin: 0 !important; padding: 0 !important; overflow: hidden !important; background: #050911; }
</style>
<script>
(function() {
    const ASSET_PREFIX = __PZ_ASSET_PREFIX__;
    const UPSTREAM_ORIGIN = __PZ_UPSTREAM_ORIGIN__;
    const SIG_EXP = __PZ_SIG_EXP__;
    const SIG_TOKEN = __PZ_SIG_TOKEN__;
    const CUSTOM_ASSET_Q = __PZ_CUSTOM_ASSET_Q__;
    const PANEL_ORIGIN = window.location.origin;

    // 1. Force OpenSeadragon to use 2D Canvas drawer instead of WebGL.
    //    2D Canvas ctx.drawImage(img) works natively with direct CDN <img> tiles without requiring CORS headers.
    const origGetContext = HTMLCanvasElement.prototype.getContext;
    HTMLCanvasElement.prototype.getContext = function(type) {
        if (typeof type === 'string' && type.toLowerCase().indexOf('webgl') !== -1) {
            return null;
        }
        return origGetContext.apply(this, arguments);
    };

    // 2. Strip crossOrigin on <img> elements so browser fetches tiles directly from tiles.projectzomboidmap.com
    const imgCrossOriginDesc = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'crossOrigin');
    if (imgCrossOriginDesc && imgCrossOriginDesc.set) {
        Object.defineProperty(HTMLImageElement.prototype, 'crossOrigin', {
            configurable: true,
            enumerable: true,
            get: function() { return null; },
            set: function() {}
        });
    }

    function resolveUpstreamAbsolute(input) {
        if (input instanceof URL) {
            input = input.href;
        }
        if (typeof input !== 'string') return null;
        const trimmed = input.trim();
        if (!trimmed) return null;
        if (trimmed.startsWith('data:') || trimmed.startsWith('blob:') || trimmed.startsWith('#') || trimmed.startsWith('javascript:')) {
            return null;
        }
        if (trimmed.startsWith('/zomboid-config/') || trimmed.startsWith(PANEL_ORIGIN + '/zomboid-config/')) {
            return null;
        }

        let candidate = trimmed.startsWith('//') ? ('https:' + trimmed) : trimmed;

        if (candidate.startsWith('/')) {
            return UPSTREAM_ORIGIN + candidate;
        }
        if (!/^https?:\/\//i.test(candidate)) {
            return UPSTREAM_ORIGIN + '/' + candidate.replace(/^\.\/+/, '');
        }
        if (candidate.startsWith(PANEL_ORIGIN + '/')) {
            return UPSTREAM_ORIGIN + candidate.slice(PANEL_ORIGIN.length);
        }
        return candidate;
    }

    function toTileProxyUrl(input) {
        const abs = resolveUpstreamAbsolute(input);
        if (!abs) return input;
        try {
            const parsed = new URL(abs);
            if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
                return PANEL_ORIGIN + '/zomboid-config/tile?u=' + encodeURIComponent(abs)
                    + '&r=' + encodeURIComponent(UPSTREAM_ORIGIN)
                    + '&e=' + SIG_EXP
                    + '&s=' + encodeURIComponent(SIG_TOKEN);
            }
        } catch (e) {}
        return input;
    }

    function toAssetProxyUrl(input) {
        const abs = resolveUpstreamAbsolute(input);
        if (!abs) return input;
        if (abs.startsWith(UPSTREAM_ORIGIN + '/')) {
            const rel = abs.slice(UPSTREAM_ORIGIN.length + 1);
            if (!CUSTOM_ASSET_Q) {
                return ASSET_PREFIX + '/' + rel;
            }
            return ASSET_PREFIX + '/' + rel + (rel.includes('?') ? '&' : '?') + CUSTOM_ASSET_Q;
        }
        return toTileProxyUrl(input);
    }

    // 3. Load <img> tiles DIRECTLY from upstream CDN (with no-referrer) — zero PHP-FPM bottleneck
    const imgSrcDesc = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'src');
    if (imgSrcDesc && imgSrcDesc.set) {
        Object.defineProperty(HTMLImageElement.prototype, 'src', {
            configurable: true,
            enumerable: true,
            get: function() { return imgSrcDesc.get.call(this); },
            set: function(val) {
                if (typeof val === 'string' && val.trim() !== '') {
                    const abs = resolveUpstreamAbsolute(val);
                    if (abs) {
                        try {
                            this.referrerPolicy = 'no-referrer';
                        } catch (e) {}
                        imgSrcDesc.set.call(this, abs);
                        return;
                    }
                }
                imgSrcDesc.set.call(this, val);
            }
        });
    }

    // 4. Intercept fetch() for JSON/DZI metadata (map_info.json, POIs, etc.)
    const origFetch = window.fetch.bind(window);
    window.fetch = function(resource, init) {
        try {
            let rawUrl = null;
            let proxiedUrl = null;

            if (typeof resource === 'string' || resource instanceof URL) {
                rawUrl = resolveUpstreamAbsolute(resource);
                proxiedUrl = toTileProxyUrl(resource);
            } else if (resource instanceof Request) {
                rawUrl = resolveUpstreamAbsolute(resource.url);
                proxiedUrl = toTileProxyUrl(resource.url);
            }

            if (proxiedUrl && proxiedUrl !== resource && (!(resource instanceof Request) || proxiedUrl !== resource.url)) {
                const nextInit = init ? Object.assign({}, init) : {};
                nextInit.mode = 'same-origin';
                nextInit.credentials = 'omit';

                const reqTarget = (resource instanceof Request)
                    ? new Request(proxiedUrl, {
                        method: resource.method,
                        headers: resource.headers,
                        mode: 'same-origin',
                        credentials: 'omit',
                        cache: resource.cache,
                        redirect: resource.redirect,
                    })
                    : proxiedUrl;

                return origFetch(reqTarget, nextInit).then(function(res) {
                    if (rawUrl) {
                        try {
                            Object.defineProperty(res, 'url', { value: rawUrl, configurable: true });
                        } catch (e) {}
                    }
                    return res;
                });
            }
        } catch (e) {}
        return origFetch(resource, init);
    };

    // 5. Intercept XMLHttpRequest.open() for OpenSeadragon DZI / JSON metadata
    const origOpen = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function(method, url) {
        const args = Array.prototype.slice.call(arguments);
        if (typeof url === 'string' || url instanceof URL) {
            args[1] = toTileProxyUrl(url);
        }
        return origOpen.apply(this, args);
    };

    // 6. Intercept dynamic Script.src, Link.href & setAttribute (strip crossorigin on IMG)
    const scriptSrcDesc = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'src');
    if (scriptSrcDesc && scriptSrcDesc.set) {
        Object.defineProperty(HTMLScriptElement.prototype, 'src', {
            configurable: true,
            enumerable: true,
            get: function() { return scriptSrcDesc.get.call(this); },
            set: function(val) {
                scriptSrcDesc.set.call(this, toAssetProxyUrl(val));
            }
        });
    }

    const linkHrefDesc = Object.getOwnPropertyDescriptor(HTMLLinkElement.prototype, 'href');
    if (linkHrefDesc && linkHrefDesc.set) {
        Object.defineProperty(HTMLLinkElement.prototype, 'href', {
            configurable: true,
            enumerable: true,
            get: function() { return linkHrefDesc.get.call(this); },
            set: function(val) {
                linkHrefDesc.set.call(this, toAssetProxyUrl(val));
            }
        });
    }

    const origSetAttr = Element.prototype.setAttribute;
    Element.prototype.setAttribute = function(name, value) {
        if (typeof name === 'string') {
            const lower = name.toLowerCase();
            if (this.tagName === 'IMG') {
                if (lower === 'crossorigin') {
                    return;
                }
                if (lower === 'src' && typeof value === 'string') {
                    const abs = resolveUpstreamAbsolute(value);
                    if (abs) {
                        origSetAttr.call(this, 'referrerpolicy', 'no-referrer');
                        return origSetAttr.call(this, name, abs);
                    }
                }
            }
            if (this.tagName === 'SCRIPT' && lower === 'src') {
                return origSetAttr.call(this, name, toAssetProxyUrl(value));
            }
            if (this.tagName === 'LINK' && lower === 'href') {
                return origSetAttr.call(this, name, toAssetProxyUrl(value));
            }
        }
        return origSetAttr.call(this, name, value);
    };

    // 7. Keep history.replaceState / pushState cleanly on current pathname
    const origReplace = history.replaceState.bind(history);
    const origPush = history.pushState.bind(history);
    function normalizeHash(url) {
        if (typeof url === 'string' && url.startsWith('#')) {
            return window.location.pathname + window.location.search + url;
        }
        if (typeof url === 'string' && url.startsWith('?')) {
            return window.location.pathname + url;
        }
        return url;
    }
    history.replaceState = function(state, title, url) {
        try { return origReplace(state, title, normalizeHash(url)); } catch (e) {}
    };
    history.pushState = function(state, title, url) {
        try { return origPush(state, title, normalizeHash(url)); } catch (e) {}
    };

    // 8. Install clipboard copy interceptor early in <head> before bundled map scripts capture navigator.clipboard
    function parseMapLinkEarly(text) {
        if (typeof text !== 'string') return null;
        const str = text.trim();
        if (!str) return null;
        let m = str.match(/#\/?(\d{1,5})x(\d{1,5})(?:x[\d.]+(?:x(-?\d{1,2}))?)?/i)
            || str.match(/[?&](\d{1,5})x(\d{1,5})(?:x[\d.]+(?:x(-?\d{1,2}))?)?/i);
        if (!m) {
            const xm = str.match(/[?&]x=(\d{1,5})(?:&|$)/i);
            const ym = str.match(/[?&]y=(\d{1,5})(?:&|$)/i);
            if (xm && ym) {
                const zm = str.match(/[?&]z=(-?\d{1,2})(?:&|$)/i);
                m = [str, xm[1], ym[1], zm ? zm[1] : undefined];
            }
        }
        if (!m && /^\d{1,5}\s*[xX,;\s]\s*\d{1,5}(?:\s*[xX,;\s]\s*-?\d{1,2})?$/.test(str)) {
            m = str.match(/^(\d{1,5})\s*[xX,;\s]\s*(\d{1,5})(?:\s*[xX,;\s]\s*(-?\d{1,2}))?$/);
        }
        if (!m) return null;
        const rx = parseInt(m[1], 10);
        const ry = parseInt(m[2], 10);
        if (!Number.isFinite(rx) || !Number.isFinite(ry)) return null;
        const x = Math.max(0, Math.min(24000, rx));
        const y = Math.max(0, Math.min(24000, ry));
        let z = 0;
        if (m[3] !== undefined) {
            const pz = parseInt(m[3], 10);
            if (Number.isFinite(pz)) z = Math.max(0, Math.min(15, pz));
        }
        return { x: x, y: y, z: z, raw: x + 'x' + y };
    }
    window.__pzParseMapLink = parseMapLinkEarly;
    window.__pzPendingCopiedCoords = null;

    function dispatchCopiedCoords(coords) {
        window.__pzLastCopyTs = Date.now();
        if (typeof window.__pzHandleInterceptedCopy === 'function') {
            window.__pzHandleInterceptedCopy(coords);
        } else {
            window.__pzPendingCopiedCoords = coords;
            try {
                if (window.parent && window.parent !== window) {
                    if (window.parent.PZMapPicker && typeof window.parent.PZMapPicker.lock === 'function') {
                        window.parent.PZMapPicker.lock(coords.x, coords.y, coords.z, coords.raw, 'clipboard');
                    } else if (typeof window.parent.__pzApplyPopupCoords === 'function') {
                        window.parent.__pzApplyPopupCoords(coords.x, coords.y, coords.z, coords.raw, 'clipboard');
                    } else {
                        window.parent.postMessage({ type: 'pz-main-middle-pick', source: 'clipboard', x: coords.x, y: coords.y, z: coords.z, raw: coords.raw }, '*');
                    }
                }
            } catch (e) {}
        }
    }

    function writeTextWithParentFallback(origFn, ctx, outText, parsed) {
        if (parsed) {
            dispatchCopiedCoords(parsed);
        }
        try {
            const res = origFn.call(ctx, outText);
            if (res && typeof res.catch === 'function') {
                return res.catch(function() {
                    try {
                        if (window.parent && window.parent !== window && window.parent.navigator && window.parent.navigator.clipboard && typeof window.parent.navigator.clipboard.writeText === 'function') {
                            return window.parent.navigator.clipboard.writeText(outText).catch(function() {});
                        }
                    } catch (e) {}
                });
            }
            return res;
        } catch (err) {
            try {
                if (window.parent && window.parent !== window && window.parent.navigator && window.parent.navigator.clipboard && typeof window.parent.navigator.clipboard.writeText === 'function') {
                    return window.parent.navigator.clipboard.writeText(outText).catch(function() {});
                }
            } catch (e) {}
            return Promise.resolve();
        }
    }

    if (!window.__pzCopyInterceptorInstalled) {
        window.__pzCopyInterceptorInstalled = true;
        const clip = window.navigator && window.navigator.clipboard;
        let wrappedClipboard = false;
        if (clip && typeof clip.writeText === 'function') {
            const origWriteText = clip.writeText;
            const wrapped = function(text) {
                const parsed = parseMapLinkEarly(text);
                const outText = parsed ? (parsed.x + ', ' + parsed.y) : text;
                return writeTextWithParentFallback(origWriteText, this || clip, outText, parsed);
            };
            try {
                Object.defineProperty(clip, 'writeText', {
                    configurable: true,
                    writable: true,
                    enumerable: true,
                    value: wrapped
                });
                wrappedClipboard = (clip.writeText === wrapped);
            } catch (e) {}
        }
        if (!wrappedClipboard && typeof window.Clipboard === 'function' && window.Clipboard.prototype && typeof window.Clipboard.prototype.writeText === 'function') {
            const origProtoWriteText = window.Clipboard.prototype.writeText;
            try {
                Object.defineProperty(window.Clipboard.prototype, 'writeText', {
                    configurable: true,
                    writable: true,
                    enumerable: true,
                    value: function(text) {
                        const parsed = parseMapLinkEarly(text);
                        const outText = parsed ? (parsed.x + ', ' + parsed.y) : text;
                        return writeTextWithParentFallback(origProtoWriteText, this, outText, parsed);
                    }
                });
            } catch (e) {}
        }
        if (typeof document.execCommand === 'function') {
            const origExecCommand = document.execCommand;
            window.__pzOrigExecCommand = origExecCommand.bind(document);
            document.execCommand = function(cmd) {
                if (typeof cmd === 'string' && cmd.toLowerCase() === 'copy') {
                    const active = document.activeElement;
                    if (active && (active.tagName === 'TEXTAREA' || active.tagName === 'INPUT')) {
                        const parsed = parseMapLinkEarly(active.value);
                        if (parsed) {
                            const coordStr = parsed.x + ', ' + parsed.y;
                            active.value = coordStr;
                            if (typeof active.select === 'function') active.select();
                            if (typeof active.setSelectionRange === 'function') {
                                try { active.setSelectionRange(0, coordStr.length); } catch (e) {}
                            }
                            dispatchCopiedCoords(parsed);
                            return origExecCommand.apply(this, arguments);
                        }
                    } else {
                        const sel = window.getSelection ? window.getSelection() : null;
                        const parsed = parseMapLinkEarly(sel ? sel.toString() : '');
                        if (parsed) {
                            const coordStr = parsed.x + ', ' + parsed.y;
                            const ta = document.createElement('textarea');
                            ta.value = coordStr;
                            ta.setAttribute('readonly', '');
                            ta.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;';
                            const host = document.body || document.documentElement;
                            const ranges = [];
                            if (sel) {
                                for (let i = 0; i < sel.rangeCount; i++) ranges.push(sel.getRangeAt(i));
                            }
                            host.appendChild(ta);
                            try {
                                ta.select();
                                if (typeof ta.setSelectionRange === 'function') ta.setSelectionRange(0, coordStr.length);
                                const ok = origExecCommand.apply(this, arguments);
                                dispatchCopiedCoords(parsed);
                                return ok;
                            } finally {
                                if (ta.parentNode) ta.parentNode.removeChild(ta);
                                if (sel && ranges.length) {
                                    try {
                                        sel.removeAllRanges();
                                        ranges.forEach(function(r) { sel.addRange(r); });
                                    } catch (e) {}
                                }
                            }
                        }
                    }
                }
                return origExecCommand.apply(this, arguments);
            };
        }
    }
})();
</script>
HTML;
        $headInjection = strtr($headTemplate, [
            '__PZ_ASSET_PREFIX__' => $jsAssetPrefix,
            '__PZ_UPSTREAM_ORIGIN__' => $jsUpstreamOrigin,
            '__PZ_SIG_EXP__' => (string) $jsSigExp,
            '__PZ_SIG_TOKEN__' => $jsSigToken,
            '__PZ_CUSTOM_ASSET_Q__' => $jsCustomAssetQuery,
        ]);

        if (preg_match('/<head[^>]*>/i', $html, $hm, PREG_OFFSET_CAPTURE)) {
            $insertPos = $hm[0][1] + strlen($hm[0][0]);
            $html = substr_replace($html, "\n" . $headInjection, $insertPos, 0);
        } else {
            $html = $headInjection . "\n" . $html;
        }

        // Non-invasive </body> coord reader + C-key & middle-click capture (no EventTarget prototype patching)
        $bridgeTemplate = <<<'HTML'
<script>
(function() {
    if (window.__pzIframeCoordReaderV229) return;
    window.__pzIframeCoordReaderV229 = true;

    let latestCoords = null;
    let livePendingCoords = null;
    let coordDomLocked = false;
    let lockedCoordData = null;
    let bypassLock = false;
    let lockedEl = null;
    let lockedPrevStyle = null;
    let lastPickTs = 0;
    let lastHoverTs = 0;

    function parseXY(text) {
        if (!text) return null;
        const clean = String(text)
            .replace(/\u00A0/g, ' ')
            .replace(/[\u00D7\u2715\u2716]/g, 'x')
            .replace(/\s+/g, ' ')
            .trim();
        if (!clean) return null;

        // Exact match for "8224x11670" or "8224, 11670" (any valid map tile integer pair)
        const m = clean.match(/(\d{1,5})\s*[xX,;\s]\s*(\d{1,5})/);
        if (!m) return null;

        const x = parseInt(m[1], 10);
        const y = parseInt(m[2], 10);
        if (!Number.isFinite(x) || !Number.isFinite(y)) return null;
        if (x < 0 || x > 24000 || y < 0 || y > 24000) return null;

        let z = 0;
        const hm = String(window.location.hash || '').match(/#\d+x\d+x[\d.]+x(-?\d{1,2})/i);
        if (hm) {
            const parsedZ = parseInt(hm[1], 10);
            if (Number.isFinite(parsedZ) && parsedZ >= 0 && parsedZ <= 15) {
                z = parsedZ;
            }
        }

        return { x: x, y: y, z: z, raw: x + 'x' + y };
    }

    function parseMapLink(text) {
        if (typeof window.__pzParseMapLink === 'function') {
            return window.__pzParseMapLink(text);
        }
        return parseXY(text);
    }

    function getCoordRoot(node) {
        if (!node) return null;
        const el = node.nodeType === 1 ? node : node.parentElement;
        if (!el || typeof el.closest !== 'function') return null;
        const exact = el.closest('.coord-text, #coordinates, .coordinates');
        if (exact) return exact;
        const panel = el.closest('.coord-panel');
        if (panel && !panel.querySelector('.coord-text') && (!el.closest('button') || el.closest('button') === panel)) {
            return panel;
        }
        return null;
    }

    function isCoordProtected(node) {
        return coordDomLocked && !bypassLock && Boolean(getCoordRoot(node));
    }

    function captureIncomingCoord(val) {
        if (val == null) return;
        let raw = '';
        if (typeof val === 'string') {
            raw = val.replace(/<[^>]+>/g, ' ');
        } else if (val && typeof val.textContent === 'string') {
            raw = val.textContent;
        }
        const parsed = parseXY(raw);
        if (parsed) {
            livePendingCoords = parsed;
            latestCoords = parsed;
            notifyParentHover(parsed);
        }
    }

    // Intercept DOM/JS text & HTML updates on the coordinate element so page JS cannot overwrite locked coords
    (function installCoordDomLockGuards() {
        function wrapAccessor(proto, prop, isHtml) {
            const desc = Object.getOwnPropertyDescriptor(proto, prop);
            if (!desc || !desc.set || !desc.get || !desc.configurable) return;
            Object.defineProperty(proto, prop, {
                configurable: true,
                enumerable: desc.enumerable,
                get: function() {
                    return desc.get.call(this);
                },
                set: function(val) {
                    if (isCoordProtected(this)) {
                        captureIncomingCoord(val);
                        return;
                    }
                    // Also prevent wiping a parent container that holds .coord-text while locked
                    if (coordDomLocked && !bypassLock && this && this.nodeType === 1 && this !== document.body && this !== document.documentElement && typeof this.querySelector === 'function' && this.querySelector('.coord-text, #coordinates, .coordinates')) {
                        captureIncomingCoord(val);
                        return;
                    }
                    return desc.set.call(this, val);
                }
            });
        }

        wrapAccessor(Node.prototype, 'textContent', false);
        wrapAccessor(Node.prototype, 'nodeValue', false);
        wrapAccessor(CharacterData.prototype, 'data', false);
        wrapAccessor(Element.prototype, 'innerHTML', true);
        wrapAccessor(HTMLElement.prototype, 'innerText', false);

        const origAppend = Node.prototype.appendChild;
        Node.prototype.appendChild = function(child) {
            if (isCoordProtected(this)) {
                captureIncomingCoord(child);
                return child;
            }
            return origAppend.call(this, child);
        };

        const origInsertBefore = Node.prototype.insertBefore;
        Node.prototype.insertBefore = function(newNode, refNode) {
            if (isCoordProtected(this)) {
                captureIncomingCoord(newNode);
                return newNode;
            }
            return origInsertBefore.call(this, newNode, refNode);
        };

        const origRemoveChild = Node.prototype.removeChild;
        Node.prototype.removeChild = function(child) {
            if (isCoordProtected(this)) {
                return child;
            }
            return origRemoveChild.call(this, child);
        };

        const origReplaceChild = Node.prototype.replaceChild;
        Node.prototype.replaceChild = function(newChild, oldChild) {
            if (isCoordProtected(this)) {
                captureIncomingCoord(newChild);
                return oldChild;
            }
            return origReplaceChild.call(this, newChild, oldChild);
        };

        if (typeof Element.prototype.replaceChildren === 'function') {
            const origReplaceChildren = Element.prototype.replaceChildren;
            Element.prototype.replaceChildren = function() {
                if (isCoordProtected(this)) {
                    for (let i = 0; i < arguments.length; i++) {
                        captureIncomingCoord(arguments[i]);
                    }
                    return;
                }
                return origReplaceChildren.apply(this, arguments);
            };
        }
    })();

    function findPrimaryCoordElement() {
        return document.querySelector('.coord-text, #coordinates, .coordinates, .coord-panel');
    }

    function lockCoordElement(coords) {
        if (!coords || !Number.isFinite(coords.x) || !Number.isFinite(coords.y)) return;
        const targetText = coords.x + 'x' + coords.y;

        if (lockedEl && lockedEl !== findPrimaryCoordElement() && lockedPrevStyle) {
            lockedEl.style.outline = lockedPrevStyle.outline;
            lockedEl.style.outlineOffset = lockedPrevStyle.outlineOffset;
            lockedEl.style.boxShadow = lockedPrevStyle.boxShadow;
            delete lockedEl.dataset.pzLocked;
            lockedEl = null;
            lockedPrevStyle = null;
        }

        const root = findPrimaryCoordElement();
        bypassLock = true;
        try {
            if (root) {
                const bold = root.querySelector('b, strong') || (root.matches('.coord-text') ? null : document.querySelector('.coord-text b, .coord-text strong'));
                if (bold) {
                    bold.textContent = targetText;
                } else if (root.matches('.coord-text') && root.querySelector('.coord-dim')) {
                    const dim = root.querySelector('.coord-dim');
                    root.textContent = targetText;
                    root.appendChild(dim);
                } else {
                    root.textContent = targetText;
                }

                if (!lockedPrevStyle) {
                    lockedPrevStyle = {
                        outline: root.style.outline || '',
                        outlineOffset: root.style.outlineOffset || '',
                        boxShadow: root.style.boxShadow || '',
                    };
                }
                lockedEl = root;
                root.dataset.pzLocked = '1';
                root.style.outline = '2px solid #10b981';
                root.style.outlineOffset = '2px';
                root.style.boxShadow = '0 0 12px rgba(16, 185, 129, 0.45)';
            }
        } finally {
            bypassLock = false;
        }

        coordDomLocked = true;
        lockedCoordData = { x: coords.x, y: coords.y, z: coords.z || 0, raw: targetText };
    }

    function unlockCoordElement() {
        coordDomLocked = false;
        lockedCoordData = null;
        bypassLock = true;
        try {
            if (lockedEl && lockedPrevStyle) {
                lockedEl.style.outline = lockedPrevStyle.outline;
                lockedEl.style.outlineOffset = lockedPrevStyle.outlineOffset;
                lockedEl.style.boxShadow = lockedPrevStyle.boxShadow;
                delete lockedEl.dataset.pzLocked;
            }
            lockedEl = null;
            lockedPrevStyle = null;

            if (livePendingCoords) {
                const root = findPrimaryCoordElement();
                const bold = root ? root.querySelector('b, strong') : null;
                if (bold) {
                    bold.textContent = livePendingCoords.x + 'x' + livePendingCoords.y;
                } else if (root && !root.querySelector('button')) {
                    root.textContent = livePendingCoords.x + 'x' + livePendingCoords.y;
                }
            }
        } finally {
            bypassLock = false;
        }
    }

    function readCoordEl(el) {
        if (!el) return null;
        const clone = el.cloneNode(true);
        clone.querySelectorAll('.coord-dim').forEach(function(dim) { dim.remove(); });
        return parseXY(clone.textContent || clone.innerText || '');
    }

    function readLiveDomCoords() {
        // 1. Primary exact selector: <span class="coord-text"><b>8224x11670</b><span class="coord-dim">...</span></span>
        const bold = document.querySelector('.coord-text b, .coord-text strong');
        if (bold) {
            const txt = (bold.textContent || bold.innerText || '').trim();
            const parsed = parseXY(txt);
            if (parsed) {
                latestCoords = parsed;
                return parsed;
            }
        }

        // 2. Fallback: .coord-text with .coord-dim removed
        const span = document.querySelector('.coord-text');
        if (span) {
            const parsed = readCoordEl(span);
            if (parsed) {
                latestCoords = parsed;
                return parsed;
            }
        }

        // 3. Fallback for pzmap.org / b42map.com / custom providers
        const fallbackEls = document.querySelectorAll('.coord-panel, #coordinates, .coordinates, [class*="coord" i]');
        for (let i = 0; i < fallbackEls.length; i++) {
            const parsed = readCoordEl(fallbackEls[i]);
            if (parsed) {
                latestCoords = parsed;
                return parsed;
            }
        }

        // 4. URL hash/query fallback (?XxY or #XxYxZ) ONLY if DOM selectors didn't match
        const locStr = String(window.location.hash || '') + ' ' + String(window.location.search || '');
        const um = locStr.match(/[?#&](\d{1,5})x(\d{1,5})(?:x[\d.]+(?:x(-?\d{1,2}))?)?/i);
        if (um) {
            const x = parseInt(um[1], 10);
            const y = parseInt(um[2], 10);
            if (Number.isFinite(x) && Number.isFinite(y) && x >= 0 && x <= 24000 && y >= 0 && y <= 24000) {
                let z = 0;
                if (um[3] !== undefined) {
                    const pz = parseInt(um[3], 10);
                    if (Number.isFinite(pz) && pz >= 0 && pz <= 15) z = pz;
                }
                const urlCoords = { x: x, y: y, z: z, raw: x + 'x' + y };
                latestCoords = urlCoords;
                return urlCoords;
            }
        }

        return latestCoords;
    }

    function readExactCoordTextB() {
        // When DOM is locked, return the latest real cursor coords intercepted from page JS so re-picking still sees the current mouse position
        if (coordDomLocked && livePendingCoords) {
            return livePendingCoords;
        }
        return readLiveDomCoords();
    }

    function showToast(msg, isError) {
        const root = document.body || document.documentElement;
        if (!root) return;
        let toast = document.getElementById('pz-picker-toast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'pz-picker-toast';
            toast.style.cssText = 'position:fixed;left:14px;bottom:14px;z-index:2147483647;padding:8px 12px;border-radius:8px;font:600 12px ui-monospace,SFMono-Regular,monospace;color:#f8fafc;pointer-events:none;box-shadow:0 8px 24px rgba(0,0,0,0.65);transition:opacity 180ms ease;';
            root.appendChild(toast);
        }
        toast.style.background = isError ? 'rgba(185,28,28,0.95)' : 'rgba(8,145,178,0.95)';
        toast.textContent = msg;
        toast.style.opacity = '1';
        clearTimeout(toast.__timer);
        toast.__timer = setTimeout(function() {
            toast.style.opacity = '0';
        }, 2000);
    }

    function notifyParentHover(coords) {
        if (!coords) return;
        const now = Date.now();
        if (now - lastHoverTs < 60) return;
        lastHoverTs = now;

        try {
            if (window.parent && window.parent !== window) {
                if (typeof window.parent.__pzUpdateLiveCursor === 'function') {
                    window.parent.__pzUpdateLiveCursor(coords.x, coords.y, coords.raw);
                    return;
                }
                window.parent.postMessage({
                    type: 'pz-main-hover',
                    x: coords.x,
                    y: coords.y,
                    z: coords.z,
                    raw: coords.raw
                }, '*');
            }
        } catch (e) {}
    }

    function notifyParentLock(coords, source) {
        try {
            if (window.parent && window.parent !== window) {
                if (window.parent.PZMapPicker && typeof window.parent.PZMapPicker.lock === 'function') {
                    window.parent.PZMapPicker.lock(coords.x, coords.y, coords.z, coords.raw, source);
                    return;
                }
                if (window.parent.PZMapPicker && typeof window.parent.PZMapPicker.apply === 'function') {
                    window.parent.PZMapPicker.apply(coords.x, coords.y, coords.z, coords.raw, source);
                    return;
                }
                if (typeof window.parent.__pzApplyPopupCoords === 'function') {
                    window.parent.__pzApplyPopupCoords(coords.x, coords.y, coords.z, coords.raw, source);
                    return;
                }
                window.parent.postMessage({
                    type: 'pz-main-middle-pick',
                    source: source || 'iframe',
                    x: coords.x,
                    y: coords.y,
                    z: coords.z,
                    raw: coords.raw
                }, '*');
            }
        } catch (e) {}
    }

    function handleInterceptedCopy(coords) {
        const normalized = { x: coords.x, y: coords.y, z: coords.z, raw: coords.x + 'x' + coords.y };
        lockCoordElement(normalized);
        lastPickTs = Date.now();
        showToast('Copied & Locked: ' + normalized.x + ', ' + normalized.y, false);
        notifyParentLock(normalized, 'clipboard');
    }

    window.__pzHandleInterceptedCopy = handleInterceptedCopy;
    if (window.__pzPendingCopiedCoords) {
        const pending = window.__pzPendingCopiedCoords;
        window.__pzPendingCopiedCoords = null;
        handleInterceptedCopy(pending);
    }

    function triggerPick(source) {
        const now = Date.now();
        if (now - lastPickTs < 180) return;
        lastPickTs = now;

        const coords = readExactCoordTextB();
        if (!coords) {
            showToast('Move mouse over map first (no coordinates detected)', true);
            return;
        }

        lockCoordElement(coords);

        const coordLabel = coords.x + ', ' + coords.y;
        showToast('Locked HUD & Coords: ' + coordLabel, false);
        notifyParentLock(coords, source);
    }

    window.__pzGetMapCoords = readExactCoordTextB;
    window.__pzTriggerMapPick = triggerPick;
    window.__pzLockCoordElement = lockCoordElement;
    window.__pzUnlockCoordElement = unlockCoordElement;
    window.__pzIsCoordLocked = function() { return coordDomLocked; };

    // 1. Pressing 'C' inside the map iframe locks the coordinate HTML element & fills popup coords
    window.addEventListener('keydown', function(e) {
        if ((e.key === 'c' || e.key === 'C') && !e.ctrlKey && !e.metaKey && !e.altKey) {
            const tag = (e.target && e.target.tagName ? e.target.tagName : '').toUpperCase();
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (e.target && e.target.isContentEditable)) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            triggerPick('iframe-key-c');
        }
    }, true);

    // 2. Middle mouse button inside the map iframe cancels autoscroll and locks coordinates
    window.addEventListener('mousedown', function(e) {
        if (e.button === 1) {
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            triggerPick('iframe-middle');
        }
    }, { capture: true, passive: false });

    window.addEventListener('mouseup', function(e) {
        if (e.button === 1) {
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
        }
    }, { capture: true, passive: false });

    window.addEventListener('auxclick', function(e) {
        if (e.button === 1) {
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            triggerPick('iframe-auxclick');
        }
    }, { capture: true, passive: false });

    // 3. Clicking the map's coordinate HUD always runs the copy command to grab & lock the location
    function copyCoordsUsingCommand(coords) {
        const coordText = coords.x + ', ' + coords.y;
        const origExec = window.__pzOrigExecCommand || (typeof document.execCommand === 'function' ? document.execCommand.bind(document) : null);
        if (origExec) {
            const ta = document.createElement('textarea');
            ta.value = coordText;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;';
            const host = document.body || document.documentElement;
            if (host) {
                host.appendChild(ta);
                try {
                    if (typeof ta.focus === 'function') ta.focus({ preventScroll: true });
                    if (typeof ta.select === 'function') ta.select();
                    if (typeof ta.setSelectionRange === 'function') ta.setSelectionRange(0, coordText.length);
                    origExec('copy');
                } catch (e) {}
                if (ta.parentNode) ta.parentNode.removeChild(ta);
            }
        }
        try {
            if (window.navigator && window.navigator.clipboard && typeof window.navigator.clipboard.writeText === 'function') {
                window.navigator.clipboard.writeText(coordText).catch(function() {});
                return;
            }
        } catch (e) {}
        handleInterceptedCopy(coords);
    }

    window.addEventListener('click', function(e) {
        if (e.button === 0 && e.target && e.target.closest && e.target.closest('.coord-panel, .coord-text, #coordinates, .coordinates')) {
            const snapped = readExactCoordTextB();
            setTimeout(function() {
                if (Date.now() - (window.__pzLastCopyTs || 0) < 120) return;
                const coords = snapped || readExactCoordTextB();
                if (coords) {
                    copyCoordsUsingCommand(coords);
                }
            }, 40);
        }
    }, true);

    // 4. Lightweight mousemove & load resize dispatches
    let moveRaf = false;
    window.addEventListener('mousemove', function() {
        if (moveRaf) return;
        moveRaf = true;
        requestAnimationFrame(function() {
            moveRaf = false;
            const c = readExactCoordTextB();
            if (c) notifyParentHover(c);
        });
    }, { passive: true });

    window.addEventListener('load', function() {
        setTimeout(function() { window.dispatchEvent(new Event('resize')); }, 120);
        setTimeout(function() { window.dispatchEvent(new Event('resize')); }, 500);
    });
})();
</script>
HTML;

        $bodyClosePos = strripos($html, '</body>');
        if ($bodyClosePos !== false) {
            $html = substr_replace($html, $bridgeTemplate . "\n", $bodyClosePos, 0);
        } else {
            $html .= "\n" . $bridgeTemplate;
        }

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);
    }

    private function signSession(string $refererOrigin, int $exp): string
    {
        $key = (string) config('app.key', 'pelican-pz-map-bridge');
        return hash_hmac('sha256', rtrim(strtolower($refererOrigin), '/') . '|' . $exp, $key);
    }

    private function verifySessionSignature(string $refererOrigin, int $exp, string $sig): bool
    {
        if ($refererOrigin === '' || $sig === '') {
            return false;
        }
        $expected = $this->signSession($refererOrigin, $exp);
        return hash_equals($expected, $sig);
    }

    private function resolveProviderBase(string $provider, string $customBase): string
    {
        if ($provider === 'custom') {
            return $this->isSafePublicUrl($customBase) ? rtrim($customBase, '/') : self::BUILTIN_PROVIDERS['projectzomboidmap'];
        }
        return self::BUILTIN_PROVIDERS[$provider] ?? self::BUILTIN_PROVIDERS['projectzomboidmap'];
    }

    private function extractOrigin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return "{$parts['scheme']}://{$parts['host']}{$port}";
    }

    private function isSafePublicUrl(string $url): bool
    {
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }

    private function guessContentType(string $path): string
    {
        $ext = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));
        return match ($ext) {
            'js', 'mjs' => 'application/javascript; charset=UTF-8',
            'css' => 'text/css; charset=UTF-8',
            'json' => 'application/json; charset=UTF-8',
            'xml', 'dzi' => 'application/xml; charset=UTF-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'woff2' => 'font/woff2',
            'woff' => 'font/woff',
            'ico' => 'image/x-icon',
            default => 'application/octet-stream',
        };
    }
}
