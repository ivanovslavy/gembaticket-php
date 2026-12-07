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
    public const VERSION = '1.1.0';
    private const KEY_RE = '/^gt_(pub|sec)_(live|test)_[0-9A-Za-z]{32,40}$/';

    private string $baseUrl;
    private ?string $lang;
    private int $timeout;
    /** @var array<string, array{etag: string, body: array}> */
    private array $etags = [];
    private bool $cache;
    /** @var array{limit:int,remaining:int,reset:int}|null */
    public ?array $rateLimit = null;

    /** @param array{lang?: string, baseUrl?: string, timeout?: int, cache?: bool} $options */
    public function __construct(private string $key, array $options = [])
    {
        if (!preg_match(self::KEY_RE, $key)) {
            throw new \InvalidArgumentException('GembaTicket: a key like gt_pub_live_… is required');
        }
        $this->baseUrl = rtrim($options['baseUrl'] ?? 'https://api.gembaticket.com/v1', '/');
        $this->lang = $options['lang'] ?? null;
        $this->timeout = (int) ($options['timeout'] ?? 15);
        $this->cache = $options['cache'] ?? true;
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
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
    }

    /** Every matching event, page after page (a generator). */
    public function eachEvent(array $filters = []): \Generator
    {
        $cursor = null;
        do {
            $page = $this->get('/events', $filters + ($cursor ? ['cursor' => $cursor] : []));
            foreach ($page['data'] as $event) {
                yield $event;
            }
            $cursor = $page['nextCursor'] ?? null;
        } while ($cursor);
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
            if ($e->status === 404) {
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

    /** Verify a GembaTicket webhook: the raw body, the X-GembaTicket-Signature header and your whsec_… secret. */
    public static function verifyWebhook(string $rawBody, string $signatureHeader, string $secret, int $toleranceSeconds = 300): bool
    {
        if (!preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $signatureHeader, $m) || abs(time() - (int) $m[1]) > $toleranceSeconds) {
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
                $out[] = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            }
        }
        return $out;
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
        $cached = (!$raw && $this->cache && $method === 'GET') ? ($this->etags[$url] ?? null) : null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($cached) {
            $headers[] = 'If-None-Match: ' . $cached['etag'];
        }
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout), CURLOPT_ENCODING => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : null,
            CURLOPT_HEADERFUNCTION => static function ($c, string $h) use (&$respHeaders): int {
                $p = strpos($h, ':');
                if ($p !== false) { $respHeaders[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); }
                return strlen($h);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new GembaTicketException(0, 'network_error', $error);
        }
        if (isset($respHeaders['x-ratelimit-limit'])) {
            $this->rateLimit = ['limit' => (int) $respHeaders['x-ratelimit-limit'], 'remaining' => (int) ($respHeaders['x-ratelimit-remaining'] ?? 0), 'reset' => (int) ($respHeaders['x-ratelimit-reset'] ?? 0)];
        }
        if ($status === 304 && $cached) {
            return $cached['body'];
        }
        if ($status < 200 || $status >= 300) {
            $e = json_decode((string) $body, true)['error'] ?? [];
            throw new GembaTicketException($status, (string) ($e['code'] ?? 'http_error'), (string) ($e['message'] ?? "HTTP $status"), isset($respHeaders['retry-after']) ? (int) $respHeaders['retry-after'] : null);
        }
        if ($raw) {
            return (string) $body;
        }
        $data = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
        if ($this->cache && $method === 'GET' && isset($respHeaders['etag'])) {
            $this->etags[$url] = ['etag' => $respHeaders['etag'], 'body' => $data];
            if (count($this->etags) > 500) { array_shift($this->etags); }
        }
        return $data;
    }
}
