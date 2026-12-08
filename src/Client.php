<?php
declare(strict_types=1);

namespace GembaTicket;

/**
 * GembaTicket Catalog API client (PHP ≥ 8.1, ext-curl, ext-json; no other dependencies).
 * Docs: https://docs.gembaticket.com/catalog-api · OpenAPI: https://api.gembaticket.com/v1/openapi.json
 *
 *   $gt = new \GembaTicket\Client('gt_pub_live_…', ['lang' => 'bg']);
 *   $page = $gt->events(['country' => 'BG', 'city' => 'varna', 'limit' => 12]);   // ['data' => [...], 'nextCursor' => …, 'total' => …]
 *   foreach ($gt->eachEvent(['segment' => 'music']) as $event) { … }               // every page
 */
final class Client
{
    public const VERSION = '1.2.0';
    private const KEY_RE = '/^gt_(pub|sec)_(live|test)_[0-9A-Za-z]{32,40}$/D';
    private const CACHE_MAX_ENTRIES = 200;
    private const CACHE_MAX_BYTES = 4_000_000;

    private string $key;
    private string $baseUrl;
    private ?string $lang;
    private int $timeout;
    /** @var array<string, array{etag: string, body: array, bytes: int}> */
    private array $etags = [];
    private int $cacheBytes = 0;
    private bool $cache;
    private bool $localHttp;
    /** @var array{limit:int,remaining:int,reset:int}|null */
    public ?array $rateLimit = null;

    /** @param array{lang?: string, baseUrl?: string, timeout?: int, cache?: bool} $options */
    public function __construct(#[\SensitiveParameter] string $key, array $options = [])
    {
        if (!preg_match(self::KEY_RE, $key)) {
            throw new \InvalidArgumentException('GembaTicket: a key like gt_pub_live_… is required');
        }
        $this->key = $key;
        $base = rtrim((string) ($options['baseUrl'] ?? 'https://api.gembaticket.com/v1'), '/');
        $scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));
        $host = strtolower(trim((string) parse_url($base, PHP_URL_HOST), '[]'));
        // the key travels in a header: never in clear text, except to your own machine while developing
        $this->localHttp = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !$this->localHttp) {
            throw new \InvalidArgumentException('GembaTicket: baseUrl must be https:// (http:// only for localhost)');
        }
        $this->baseUrl = $base;
        $this->lang = $options['lang'] ?? null;
        $this->timeout = (int) ($options['timeout'] ?? 15);
        if ($this->timeout < 1) {
            throw new \InvalidArgumentException('GembaTicket: timeout must be at least 1 second');
        }
        $this->cache = $options['cache'] ?? true;
    }

    /** var_dump / print_r / dd() show the key's kind only, never the key. */
    public function __debugInfo(): array
    {
        return ['key' => substr($this->key, 0, 12) . '…', 'baseUrl' => $this->baseUrl, 'lang' => $this->lang, 'timeout' => $this->timeout, 'cache' => $this->cache, 'rateLimit' => $this->rateLimit];
    }

    /** A client holds a key: it is not meant to be serialized (into a cache, a session, a queue…). */
    public function __serialize(): array
    {
        throw new \LogicException('GembaTicket\Client holds an API key and cannot be serialized — create a new one where you need it');
    }

    /** One page of events. */
    public function events(array $filters = []): array
    {
        return $this->get('/events', $filters);
    }

    /** One event, or null when it is not in the catalog. */
    public function event(string $id, array $params = []): ?array
    {
        try {
            return $this->get('/events/' . rawurlencode($id), $params)['data'];
        } catch (GembaTicketException $e) {
            if (self::isNotFound($e)) {
                return null;
            }
            throw $e;
        }
    }

    /** Every matching event, page after page (a generator). A 'cursor' in $filters is where the walk starts. */
    public function eachEvent(array $filters = []): \Generator
    {
        $cursor = isset($filters['cursor']) && $filters['cursor'] !== '' ? (string) $filters['cursor'] : null;
        unset($filters['cursor']);
        do {
            $page = $this->get('/events', ($cursor !== null ? ['cursor' => $cursor] : []) + $filters);
            foreach ($page['data'] as $event) {
                yield $event;
            }
            $next = isset($page['nextCursor']) && $page['nextCursor'] !== '' ? (string) $page['nextCursor'] : null;
            if ($next !== null && $next === $cursor) {
                throw new GembaTicketException(0, 'invalid_response', 'The API returned the same cursor twice');
            }
            $cursor = $next;
        } while ($cursor !== null);
    }

    /** Direct checkout (SECRET key, from your server only): returns the order with its paymentUrl. */
    public function createOrder(array $order): array
    {
        return $this->request('/partner/orders', [], false, 'POST', $order)['data'];
    }

    /** An order of yours, or null. (SECRET key) */
    public function order(string $orderId): ?array
    {
        try {
            return $this->get('/partner/orders/' . rawurlencode($orderId), [])['data'];
        } catch (GembaTicketException $e) {
            if (self::isNotFound($e)) {
                return null;
            }
            throw $e;
        }
    }

    /** Your partner statements. (SECRET key) */
    public function statements(): array
    {
        return $this->get('/partner/statements', [])['data'];
    }

    /**
     * Verify a GembaTicket webhook: the raw body, the X-GembaTicket-Signature header (null when missing) and your
     * whsec_… secret. An empty secret is a configuration error and throws (it would let anyone sign).
     * Deliveries may repeat: keep the X-GembaTicket-Delivery id (the body's "id") and skip one you have handled.
     */
    public static function verifyWebhook(string $rawBody, ?string $signatureHeader, #[\SensitiveParameter] string $secret, int $toleranceSeconds = 300): bool
    {
        if (trim($secret) === '') {
            throw new \InvalidArgumentException('verifyWebhook: the webhook signing secret is empty — set it (whsec_…)');
        }
        if ($signatureHeader === null || !preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/D', $signatureHeader, $m) || abs(time() - (int) $m[1]) > $toleranceSeconds) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $m[1] . '.' . $rawBody, $secret), $m[2]);
    }

    public function categories(array $params = []): array { return $this->get('/categories', $params)['data']; }
    public function countries(array $params = []): array { return $this->get('/countries', $params)['data']; }
    public function cities(string $country, array $params = []): array { return $this->get('/cities', ['country' => $country] + $params)['data']; }

    /** All active events at once (the NDJSON feed), decoded. $updatedSince: \DateTimeInterface|string|null. */
    public function feed(\DateTimeInterface|string|null $updatedSince = null, array $params = []): array
    {
        if ($updatedSince instanceof \DateTimeInterface) {
            $updatedSince = $updatedSince->format(\DateTimeInterface::ATOM);
        }
        $text = $this->request('/feed', ($updatedSince ? ['updatedSince' => $updatedSince] : []) + $params, true);
        $out = [];
        foreach (preg_split('/\R/', trim($text)) as $line) {
            if ($line !== '') {
                $out[] = self::decode($line, 200, 64);
            }
        }
        return $out;
    }

    /** null only for the API's own "no such event/order"; a 404 from a wrong baseUrl or an unknown path is an error. */
    private static function isNotFound(GembaTicketException $e): bool
    {
        return $e->status === 404 && $e->errorCode === 'not_found' && !str_starts_with($e->getMessage(), 'Unknown endpoint');
    }

    private static function decode(string $json, int $status, int $depth = 512): array
    {
        try {
            $v = json_decode($json, true, $depth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new GembaTicketException($status, 'invalid_response', 'The API answer is not valid JSON (a proxy page or a cut-off answer?)');
        }
        if (!is_array($v)) {
            throw new GembaTicketException($status, 'invalid_response', 'The API answer is not a JSON object');
        }
        return $v;
    }

    /** Retry-After: seconds, or an HTTP date → seconds from now; null when absent or unreadable. */
    private static function retryAfter(?string $h): ?int
    {
        if ($h === null || trim($h) === '') {
            return null;
        }
        if (ctype_digit(trim($h))) {
            return (int) trim($h);
        }
        $t = strtotime($h);
        return $t === false ? null : max(0, $t - time());
    }

    private function get(string $path, array $params): array
    {
        return $this->request($path, $params, false);
    }

    private function request(string $path, array $params, bool $raw, string $method = 'GET', ?array $body = null): array|string
    {
        if ($this->lang !== null && !isset($params['lang'])) {
            $params['lang'] = $this->lang;
        }
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        $url = $this->baseUrl . $path . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
        $headers = ['Authorization: Bearer ' . $this->key, 'Accept: ' . ($raw ? 'application/x-ndjson' : 'application/json'), 'User-Agent: gembaticket-sdk-php/' . self::VERSION];
        // Only answers that are asked for again are kept: not cursor pages (each is asked once) and not partner data.
        $cacheable = !$raw && $this->cache && $method === 'GET' && !isset($params['cursor']) && !str_starts_with($path, '/partner/');
        $cached = $cacheable ? ($this->etags[$url] ?? null) : null;
        if ($cached) {
            $headers[] = 'If-None-Match: ' . $cached['etag'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout), CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS => $this->localHttp ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($body !== null) { // a GET carries no body and no Content-Type
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $respHeaders = [];
        $opts[CURLOPT_HEADERFUNCTION] = static function ($c, string $h) use (&$respHeaders): int {
            $p = strpos($h, ':');
            if ($p !== false) { $respHeaders[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); }
            return strlen($h);
        };
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $text = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        unset($ch); // since PHP 8.0 the handle is freed with the object; curl_close() is deprecated in 8.5
        if ($text === false) {
            throw new GembaTicketException(0, $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network_error', $error);
        }
        if (isset($respHeaders['x-ratelimit-limit'])) {
            $this->rateLimit = ['limit' => (int) $respHeaders['x-ratelimit-limit'], 'remaining' => (int) ($respHeaders['x-ratelimit-remaining'] ?? 0), 'reset' => (int) ($respHeaders['x-ratelimit-reset'] ?? 0)];
        }
        if ($status === 304 && $cached) {
            unset($this->etags[$url]);
            $this->etags[$url] = $cached; // most recently used last
            return $cached['body'];
        }
        if ($status < 200 || $status >= 300) {
            $decoded = json_decode((string) $text, true);
            $e = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            throw new GembaTicketException($status, is_string($e['code'] ?? null) ? $e['code'] : 'http_error', is_string($e['message'] ?? null) ? $e['message'] : "HTTP $status", self::retryAfter($respHeaders['retry-after'] ?? null));
        }
        if ($raw) {
            return (string) $text;
        }
        $data = self::decode((string) $text, $status);
        if ($cacheable && isset($respHeaders['etag'])) {
            $this->remember($url, $respHeaders['etag'], $data, strlen((string) $text));
        }
        return $data;
    }

    private function remember(string $url, string $etag, array $data, int $bytes): void
    {
        if ($bytes > self::CACHE_MAX_BYTES / 4) {
            return; // one huge answer would push out everything else
        }
        if (isset($this->etags[$url])) {
            $this->cacheBytes -= $this->etags[$url]['bytes'];
            unset($this->etags[$url]);
        }
        $this->etags[$url] = ['etag' => $etag, 'body' => $data, 'bytes' => $bytes];
        $this->cacheBytes += $bytes;
        while (count($this->etags) > self::CACHE_MAX_ENTRIES || $this->cacheBytes > self::CACHE_MAX_BYTES) {
            $first = array_key_first($this->etags);
            $this->cacheBytes -= $this->etags[$first]['bytes'];
            unset($this->etags[$first]);
        }
    }
}
