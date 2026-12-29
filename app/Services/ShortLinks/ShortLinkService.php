<?php

namespace App\Services\ShortLinks;

use App\Models\ShortLink;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class ShortLinkService
{
    public const RADIUMBOX_APEX_HOST = 'radiumbox.com';

    public const SLUG_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';

    public const SLUG_LENGTH = 4;

    public const SLUG_FALLBACK_LENGTH = 5;

    public function shorten(
        string $targetUrl,
        ?string $customSlug = null,
        ?string $source = null,
        ?CarbonInterface $expiresAt = null,
        ?string $title = null,
        bool $isStatic = false,
    ): string {
        try {
            $normalized = $this->assertSafeHttpUrl($targetUrl);
        } catch (InvalidArgumentException) {
            return $targetUrl;
        }

        $parts = parse_url($normalized);
        $host = strtolower((string) (is_array($parts) ? ($parts['host'] ?? '') : ''));
        if ($host !== '' && $this->hostIsShortDomain($host)) {
            return $normalized;
        }

        if (! $this->enabled() && ! $isStatic && $customSlug === null) {
            return $targetUrl;
        }

        try {
            $link = $this->findOrCreate(
                targetUrl: $normalized,
                customSlug: $customSlug,
                source: $source,
                expiresAt: $expiresAt,
                title: $title,
                isStatic: $isStatic,
                createdBy: auth()->id(),
            );

            return $link->publicUrl();
        } catch (Throwable $exception) {
            Log::warning('short_links.shorten_failed', [
                'message' => $exception->getMessage(),
                'source' => $source,
            ]);

            return $targetUrl;
        }
    }

    /**
     * Admin / import path: always persist, even when SHORT_LINK_ENABLED is false.
     *
     * @param  array{slug?: ?string, target_url: string, title?: ?string, source?: ?string, is_static?: bool, is_active?: bool, expires_at?: ?CarbonInterface, created_by?: ?int, click_count?: int}  $attributes
     */
    public function upsert(array $attributes): ShortLink
    {
        $targetUrl = $this->assertSafeHttpUrl((string) $attributes['target_url']);
        $customSlug = isset($attributes['slug']) ? $this->normalizeSlug((string) $attributes['slug']) : null;

        if ($customSlug === '') {
            $customSlug = null;
        }

        if ($customSlug !== null) {
            $this->assertValidSlug($customSlug);
        }

        $existing = null;
        if ($customSlug !== null) {
            $existing = ShortLink::query()->where('slug', $customSlug)->first();
        }

        if ($existing === null && $customSlug === null && empty($attributes['is_static'])) {
            $existing = $this->findReusable($this->hashTargetUrl($targetUrl));
        }

        $slug = $customSlug ?? $existing?->slug ?? $this->generateUniqueSlug();

        $payload = [
            'slug' => $slug,
            'target_url' => $targetUrl,
            'target_url_hash' => $this->hashTargetUrl($targetUrl),
            'title' => $attributes['title'] ?? $existing?->title,
            'source' => $attributes['source'] ?? $existing?->source ?? 'manual',
            'is_static' => (bool) ($attributes['is_static'] ?? $existing?->is_static ?? false),
            'is_active' => (bool) ($attributes['is_active'] ?? $existing?->is_active ?? true),
            'expires_at' => $attributes['expires_at'] ?? $existing?->expires_at,
            'created_by' => $attributes['created_by'] ?? $existing?->created_by ?? auth()->id(),
        ];

        if (array_key_exists('click_count', $attributes)) {
            $payload['click_count'] = max((int) ($existing?->click_count ?? 0), (int) $attributes['click_count']);
        }

        if ($existing !== null) {
            $existing->fill($payload)->save();

            return $existing->refresh();
        }

        return ShortLink::query()->create($payload);
    }

    public function resolvePublicUrl(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ! $this->hostIsShortDomain($host)) {
            return null;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');
        if ($path === '' || str_contains($path, '/')) {
            return null;
        }

        $link = $this->findBySlug($path);
        if ($link === null || ! $link->isResolvable()) {
            return null;
        }

        return $link->target_url;
    }

    public function findBySlug(string $slug): ?ShortLink
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }

        $exact = ShortLink::query()->where('slug', $slug)->first();
        if ($exact !== null) {
            return $exact;
        }

        return ShortLink::query()
            ->whereRaw('lower(slug) = ?', [strtolower($slug)])
            ->first();
    }

    public function shortenUrlsInText(
        string $text,
        string $source = 'whatsapp_auto_reply',
        ?callable $shouldShortenUrl = null,
    ): string {
        if (! $this->enabled()) {
            return $text;
        }

        $pattern = '/https?:\/\/[^\s<>"\']+/i';

        return (string) preg_replace_callback(
            $pattern,
            function (array $matches) use ($source, $shouldShortenUrl): string {
                $raw = $matches[0];
                $url = $raw;
                $trailing = '';
                while ($url !== '' && preg_match('/[.,;!?)]$/', $url) === 1) {
                    $trailing = substr($url, -1).$trailing;
                    $url = substr($url, 0, -1);
                }

                if ($url === '') {
                    return $raw;
                }

                if ($shouldShortenUrl !== null && ! $shouldShortenUrl($url)) {
                    return $raw;
                }

                try {
                    $short = $this->shortenUrlPreferringStatic($url, $source);
                } catch (Throwable) {
                    $short = $url;
                }

                return $short.$trailing;
            },
            $text,
        );
    }

    public function enabled(): bool
    {
        return (bool) config('short_links.enabled', false);
    }

    public function publicUrlForSlug(string $slug): string
    {
        $scheme = (string) config('short_links.scheme', 'https');
        $domain = (string) config('short_links.domain', 'ra8.in');

        return $scheme.'://'.$domain.'/'.$slug;
    }

    public function hostIsShortDomain(string $host): bool
    {
        $domain = strtolower((string) config('short_links.domain', 'ra8.in'));
        $host = strtolower($host);

        return $host === $domain || $host === 'www.'.$domain;
    }

    public function hashTargetUrl(string $targetUrl): string
    {
        return hash('sha256', $this->normalizeTargetUrl($targetUrl));
    }

    public function assertSafeHttpUrl(string $targetUrl): string
    {
        $targetUrl = trim($targetUrl);
        if ($targetUrl === '' || preg_match('/[\s\\\\]/', $targetUrl) === 1) {
            throw new InvalidArgumentException('The target URL is invalid.');
        }

        $parts = parse_url($targetUrl);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('The target URL is invalid.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('The target URL must use http or https.');
        }

        if (! filled($parts['host'] ?? null) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('The target URL is invalid.');
        }

        return $this->normalizeRadiumBoxWwwToApex($targetUrl);
    }

    public function targetUrlUsesWwwRadiumBoxHost(string $targetUrl): bool
    {
        $parts = parse_url(trim($targetUrl));

        if (! is_array($parts)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host === 'www.'.self::RADIUMBOX_APEX_HOST;
    }

    public function normalizeRadiumBoxWwwToApex(string $targetUrl): string
    {
        $targetUrl = trim($targetUrl);
        $parts = parse_url($targetUrl);

        if (! is_array($parts)) {
            return $targetUrl;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'www.'.self::RADIUMBOX_APEX_HOST) {
            return $targetUrl;
        }

        $parts['host'] = self::RADIUMBOX_APEX_HOST;

        return $this->composeUrl($parts);
    }

    public function normalizeSlug(string $slug): string
    {
        return trim($slug, "/ \t\n\r\0\x0B");
    }

    public function assertValidSlug(string $slug): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,120}\z/', $slug) !== 1) {
            throw ValidationException::withMessages([
                'slug' => 'The slug may contain only letters, numbers, hyphens, and underscores.',
            ]);
        }
    }

    private function findOrCreate(
        string $targetUrl,
        ?string $customSlug,
        ?string $source,
        ?CarbonInterface $expiresAt,
        ?string $title,
        bool $isStatic,
        ?int $createdBy,
    ): ShortLink {
        $customSlug = $customSlug !== null ? $this->normalizeSlug($customSlug) : null;
        if ($customSlug === '') {
            $customSlug = null;
        }

        if ($customSlug === null && ! $isStatic) {
            $existing = $this->findReusable($this->hashTargetUrl($targetUrl));
            if ($existing !== null) {
                return $existing;
            }
        }

        if ($customSlug !== null) {
            $this->assertValidSlug($customSlug);
            $taken = ShortLink::query()->where('slug', $customSlug)->first();
            if ($taken !== null) {
                if ($taken->target_url_hash === $this->hashTargetUrl($targetUrl) && $taken->isResolvable()) {
                    return $taken;
                }

                throw ValidationException::withMessages([
                    'slug' => 'That short slug is already in use.',
                ]);
            }
        }

        return ShortLink::query()->create([
            'slug' => $customSlug ?? $this->generateUniqueSlug(),
            'target_url' => $targetUrl,
            'target_url_hash' => $this->hashTargetUrl($targetUrl),
            'title' => $title,
            'source' => $source,
            'is_static' => $isStatic,
            'is_active' => true,
            'click_count' => 0,
            'expires_at' => $expiresAt,
            'created_by' => $createdBy,
        ]);
    }

    private function shortenUrlPreferringStatic(string $url, string $source): string
    {
        try {
            $normalized = $this->assertSafeHttpUrl($url);
        } catch (InvalidArgumentException) {
            return $url;
        }

        $parts = parse_url($normalized);
        $host = strtolower((string) (is_array($parts) ? ($parts['host'] ?? '') : ''));
        if ($host !== '' && $this->hostIsShortDomain($host)) {
            return $normalized;
        }

        $hash = $this->hashTargetUrl($normalized);
        $static = ShortLink::query()
            ->where('target_url_hash', $hash)
            ->where('is_static', true)
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('id')
            ->first();

        if ($static !== null) {
            return $static->publicUrl();
        }

        return $this->shorten($url, source: $source);
    }

    private function findReusable(string $hash): ?ShortLink
    {
        return ShortLink::query()
            ->where('target_url_hash', $hash)
            ->where('is_static', false)
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('id')
            ->first();
    }

    protected function generateUniqueSlug(): string
    {
        $slug = $this->generateUniqueSlugOfLength(self::SLUG_LENGTH);

        if ($slug !== null) {
            return $slug;
        }

        $slug = $this->generateUniqueSlugOfLength(self::SLUG_FALLBACK_LENGTH);

        if ($slug !== null) {
            return $slug;
        }

        throw new InvalidArgumentException('Unable to allocate a unique short slug.');
    }

    protected function generateUniqueSlugOfLength(int $length): ?string
    {
        $alphabet = self::SLUG_ALPHABET;
        $max = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 12; $attempt++) {
            $slug = '';
            for ($i = 0; $i < $length; $i++) {
                $slug .= $alphabet[random_int(0, $max)];
            }

            if (! ShortLink::query()->where('slug', $slug)->exists()) {
                return $slug;
            }
        }

        return null;
    }

    private function normalizeTargetUrl(string $targetUrl): string
    {
        $targetUrl = $this->normalizeRadiumBoxWwwToApex($targetUrl);
        $parts = parse_url(trim($targetUrl));
        if (! is_array($parts)) {
            return trim($targetUrl);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $scheme.'://'.$host.$path.$query.$fragment;
    }

    /**
     * @param  array{scheme?: string, host?: string, port?: int, path?: string, query?: string, fragment?: string}  $parts
     */
    private function composeUrl(array $parts): string
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $scheme.'://'.$host.$port.$path.$query.$fragment;
    }
}
