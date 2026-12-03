<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;

class ExtractVideoRequest extends FormRequest
{
    private const WRAPPER_HOSTS = [
        'fxtwitter.com',
        'www.fxtwitter.com',
        'vxtwitter.com',
        'www.vxtwitter.com',
        'fixupx.com',
        'www.fixupx.com',
    ];

    /**
     * All requests to this endpoint are allowed (no auth required).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize pasted mobile app links, extract embedded URLs from share text,
     * and resolve shortlinks / redirect paths before validation.
     */
    protected function prepareForValidation(): void
    {
        $rawUrl = $this->input('url');
        if (!is_string($rawUrl)) {
            return;
        }

        $normalized = $this->normalizeTwitterUrl($rawUrl);
        if ($normalized !== null) {
            $this->merge(['url' => $normalized]);
        }
    }

    /**
     * Validation rules for the extraction request.
     */
    public function rules(): array
    {
        return [
            'url' => [
                'required',
                'string',
                'max:2048',
                'url',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!is_string($value) || !$this->isValidTwitterPostUrl($value)) {
                        $fail('The URL must be a valid twitter.com or x.com link.');
                    }
                },
            ],
        ];
    }

    /**
     * Extract and normalize a Twitter/X URL from raw input, resolving redirects if needed.
     */
    private function normalizeTwitterUrl(string $input): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return '';
        }

        $candidate = null;
        if (preg_match('/https?:\/\/[^\s<>"\'`]+/i', $trimmed, $matches)) {
            $candidate = rtrim($matches[0], '.,;!)');
        } elseif (preg_match('/(?:^|\s)((?:[a-z0-9-]+\.)*(?:x\.com|twitter\.com|t\.co|fxtwitter\.com|vxtwitter\.com|fixupx\.com)\/[^\s<>"\'`]+)/i', $trimmed, $matches)) {
            $candidate = 'https://' . rtrim($matches[1], '.,;!)');
        }

        if ($candidate === null) {
            return $trimmed;
        }

        $candidate = $this->rewriteWrapperHost($candidate);
        $host      = $this->extractSafeHost($candidate);

        if ($host === null) {
            return $candidate;
        }

        // Resolve t.co shortlinks or any future X/Twitter URL without a numeric post ID
        $hasTweetId = (bool) preg_match('/(?:status(?:es)?|posts?)\/\d+/i', $candidate);
        if ($host === 't.co' || (!$hasTweetId && $this->isTwitterOrXHost($host))) {
            return $this->resolveRedirects($candidate) ?? $candidate;
        }

        return $candidate;
    }

    /**
     * Verify URL has http(s) scheme, no userinfo credentials, a Twitter/X host, and a non-empty path.
     */
    private function isValidTwitterPostUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        return $this->isTwitterOrXHost($host) && $path !== '' && $path !== '/';
    }

    private function extractSafeHost(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return isset($parts['host']) ? strtolower($parts['host']) : null;
    }

    private function isTwitterOrXHost(string $host): bool
    {
        return $host === 'x.com'
            || str_ends_with($host, '.x.com')
            || $host === 'twitter.com'
            || str_ends_with($host, '.twitter.com');
    }

    private function isAllowedRedirectHost(string $host): bool
    {
        return $this->isTwitterOrXHost($host)
            || $host === 't.co'
            || in_array($host, self::WRAPPER_HOSTS, true);
    }

    private function rewriteWrapperHost(string $url): string
    {
        $host = $this->extractSafeHost($url);
        if ($host !== null && in_array($host, self::WRAPPER_HOSTS, true)) {
            return preg_replace('/^(https?:\/\/)' . preg_quote($host, '/') . '/i', '$1x.com', $url, 1) ?? $url;
        }

        return $url;
    }

    /**
     * Safely follow up to 5 redirects across t.co / twitter.com / x.com domains.
     */
    private function resolveRedirects(string $url): ?string
    {
        $current = $url;

        for ($hop = 0; $hop < 5; $hop++) {
            try {
                $response = Http::withoutRedirecting()->timeout(5)->get($current);
            } catch (\Throwable) {
                return null;
            }

            $status = $response->status();
            if ($status >= 200 && $status < 300) {
                if (preg_match('/URL=([^"\'>\s]+)/i', $response->body(), $metaMatch)) {
                    $target = $this->rewriteWrapperHost($metaMatch[1]);
                    $targetHost = $this->extractSafeHost($target);
                    if ($targetHost !== null && $this->isTwitterOrXHost($targetHost)) {
                        return $target;
                    }
                }
                break;
            }

            if ($status < 300 || $status >= 400) {
                break;
            }

            $location = $response->header('Location');
            if (!$location) {
                break;
            }

            // Support relative redirect locations
            if (str_starts_with($location, '/')) {
                $baseParts = parse_url($current);
                $location  = ($baseParts['scheme'] ?? 'https') . '://' . ($baseParts['host'] ?? 'x.com') . $location;
            }

            $location     = $this->rewriteWrapperHost($location);
            $locationHost = $this->extractSafeHost($location);

            if ($locationHost === null || !$this->isAllowedRedirectHost($locationHost)) {
                return $location;
            }

            if ($this->isTwitterOrXHost($locationHost) && preg_match('/(?:status(?:es)?|posts?)\/\d+/i', $location)) {
                return $location;
            }

            $current = $location;
        }

        return $this->isValidTwitterPostUrl($current) ? $current : null;
    }

    /**
     * Human-readable error messages.
     */
    public function messages(): array
    {
        return [
            'url.required' => 'A Twitter or X video URL is required.',
            'url.regex'    => 'The URL must be a valid twitter.com or x.com link.',
            'url.max'      => 'The URL is too long.',
        ];
    }

    /**
     * Override default behavior to return a JSON response on validation failure.
     */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            response()->json([
                'error'   => 'Validation failed',
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422)
        );
    }
}
