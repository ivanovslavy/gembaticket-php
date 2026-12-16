<?php
declare(strict_types=1);

namespace GembaTicket;

/**
 * The GembaTicket Organizer API (since 1.5.0): your own events from your own SERVER.
 *
 *   $org = new \GembaTicket\OrganizerClient('gt_org_test_…', ['confirmKey' => file_get_contents('gembaticket-confirmation-key.pem')]);
 *   $ev  = $org->createEvent([...]);  $org->deployEvent($ev['id']);  $org->cancelEvent($ev['id'], ['refundMode' => 'auto']);
 *
 * A test key works only with test events, a live key only with live ones. Dangerous actions (cancel, refunds, date / venue,
 * sale and entry windows) are signed with the Ed25519 confirmation key (PKCS#8 PEM from dashboard → Settings → API; needs
 * ext-sodium) — it never leaves your server. Responses are the dashboard's objects. Guide: https://docs.gembaticket.com/organizer-api
 */
final class OrganizerClient
{
    private const KEY_RE = '/^gt_org_(live|test)_[0-9A-Za-z]{40}$/D';
    private const WINDOWS = ['saleStartsAt', 'saleEndsAt', 'validFrom', 'validUntil'];
    private string $key;
    private ?string $seed = null;
    private string $baseUrl;
    private int $timeout;
    private bool $localHttp;
    public readonly string $mode;
    /** @var array{limit:int,remaining:int}|null */
    public ?array $rateLimit = null;

    /** @param array{confirmKey?: string, baseUrl?: string, timeout?: int} $options */
    public function __construct(#[\SensitiveParameter] string $key, #[\SensitiveParameter] array $options = [])
    {
        if (!preg_match(self::KEY_RE, $key)) {
            throw new \InvalidArgumentException('GembaTicket: an organizer key like gt_org_test_… is required');
        }
        $this->key = $key;
        $this->mode = str_starts_with($key, 'gt_org_live_') ? 'live' : 'test';
        if (isset($options['confirmKey'])) {
            $this->seed = self::seedFromPem((string) $options['confirmKey']);
        }
        $base = rtrim((string) ($options['baseUrl'] ?? 'https://api.gembaticket.com/v1/organizer'), '/');
        $scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));
        $host = strtolower(trim((string) parse_url($base, PHP_URL_HOST), '[]'));
        $this->localHttp = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !$this->localHttp) {
            throw new \InvalidArgumentException('GembaTicket: baseUrl must be https:// (http:// only for localhost)');
        }
        $this->baseUrl = $base;
        $this->timeout = (int) ($options['timeout'] ?? 30);
        if ($this->timeout < 1) {
            throw new \InvalidArgumentException('GembaTicket: timeout must be at least 1 second');
        }
    }

    /** The 32-byte Ed25519 seed inside the PKCS#8 PEM the dashboard gives. */
    private static function seedFromPem(#[\SensitiveParameter] string $pem): string
    {
        if (!preg_match('/-----BEGIN PRIVATE KEY-----(.+?)-----END PRIVATE KEY-----/s', $pem, $m)) {
            throw new \InvalidArgumentException('GembaTicket: confirmKey must be the PKCS#8 PEM from the dashboard (-----BEGIN PRIVATE KEY-----)');
        }
        $der = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
        if ($der === false || strlen($der) !== 48 || bin2hex(substr($der, 0, 16)) !== '302e020100300506032b657004220420') {
            throw new \InvalidArgumentException('GembaTicket: confirmKey is not an Ed25519 private key');
        }
        return substr($der, 16);
    }

    /** 1.5.1 (audit 5): the seed is wiped from memory when the client goes away. */
    public function __destruct() { if ($this->seed !== null && function_exists('sodium_memzero')) { sodium_memzero($this->seed); } }

    public function __debugInfo(): array { return ['key' => substr($this->key, 0, 12) . '…', 'mode' => $this->mode, 'baseUrl' => $this->baseUrl, 'confirmKey' => $this->seed !== null ? 'set' : null]; }
    public function __serialize(): array { throw new \LogicException('GembaTicket\OrganizerClient cannot be serialized (it holds secret keys)'); }

    // ── reading ──
    public function stats(): array { return $this->call('GET', '/stats'); }
    public function events(array $params = []): array { return $this->call('GET', '/events', null, $params); }
    public function event(string $id): array { return $this->call('GET', '/events/' . rawurlencode($id)); }
    public function tickets(string $eventId, array $params = []): array { return $this->call('GET', '/events/' . rawurlencode($eventId) . '/tickets', null, $params); }
    public function partnerTerms(string $eventId): array { return $this->call('GET', '/events/' . rawurlencode($eventId) . '/partner-terms'); }
    public function partnerSales(string $eventId): array { return $this->call('GET', '/events/' . rawurlencode($eventId) . '/partner-sales'); }
    public function discountCodes(string $eventId): array { return $this->call('GET', '/events/' . rawurlencode($eventId) . '/discount-codes'); }
    public function refundInfo(string $ticketId): array { return $this->call('GET', '/tickets/' . rawurlencode($ticketId) . '/refund-info'); }

    // ── creating and changing ──
    /** A draft in the key's mode; $posterPath = an image file to upload (optional). deployEvent() puts it on the chain. */
    public function createEvent(array $fields, ?string $posterPath = null): array { return $this->call('POST', '/events', $fields, [], false, $posterPath); }
    public function updateEvent(string $eventId, array $fields): array { return $this->call('PATCH', '/events/' . rawurlencode($eventId), $fields); }
    public function updatePeople(string $eventId, array $fields): array { return $this->call('PATCH', '/events/' . rawurlencode($eventId) . '/people', $fields); }
    public function deployEvent(string $eventId): array { return $this->call('POST', '/events/' . rawurlencode($eventId) . '/deploy', []); }
    public function toggleSales(string $eventId, array $fields = []): array { return $this->call('PATCH', '/events/' . rawurlencode($eventId) . '/toggle-sales', $fields); }
    public function setPartnerTerms(string $eventId, array $fields): array { return $this->call('PUT', '/events/' . rawurlencode($eventId) . '/partner-terms', $fields); }
    public function createDiscountCode(string $eventId, array $fields): array { return $this->call('POST', '/events/' . rawurlencode($eventId) . '/discount-codes', $fields); }
    public function updateDiscountCode(string $codeId, array $fields): array { return $this->call('PATCH', '/discount-codes/' . rawurlencode($codeId), $fields); }
    public function deleteDiscountCode(string $codeId): array { return $this->call('DELETE', '/discount-codes/' . rawurlencode($codeId)); }
    public function retryRefunds(string $eventId): array { return $this->call('POST', '/events/' . rawurlencode($eventId) . '/refunds/retry', []); }

    // ── dangerous: signed with the confirmation key ──
    public function changeEventDetails(string $eventId, array $fields): array { return $this->call('PATCH', '/events/' . rawurlencode($eventId) . '/details', $fields, [], true); }
    /** @param array{refundMode: 'auto'|'manual', reason?: string} $fields */
    public function cancelEvent(string $eventId, array $fields): array { return $this->call('POST', '/events/' . rawurlencode($eventId) . '/cancel', $fields, [], true); }
    public function refundAll(string $eventId): array { return $this->call('POST', '/events/' . rawurlencode($eventId) . '/refunds/refund-all', [], [], true); }
    public function refundTicket(string $ticketId): array { return $this->call('POST', '/tickets/' . rawurlencode($ticketId) . '/refund', [], [], true); }
    /** Sale / entry windows are signed automatically; other fields (order, unlock rules) are not. */
    public function scheduleTicketType(string $ticketTypeId, array $fields): array
    {
        $signed = (bool) array_intersect(self::WINDOWS, array_keys($fields));
        return $this->call('PATCH', '/ticket-types/' . rawurlencode($ticketTypeId) . '/schedule', $fields, [], $signed);
    }

    /** The headers of a confirmation signature for one request (public for testing and custom calls). */
    public function signatureHeaders(string $method, string $url, string $body): array
    {
        if ($this->seed === null) {
            throw new GembaTicketException(0, 'confirmation_key_missing', 'This action needs the confirmKey option (the PEM from dashboard → Settings → API)');
        }
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new GembaTicketException(0, 'unsupported', 'Signing needs the PHP sodium extension (ext-sodium)');
        }
        $u = parse_url($url);
        $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $msg = implode("\n", ['GT-CONFIRM-1', strtoupper($method), $path, hash('sha256', $body), $ts, $nonce]);
        $kp = sodium_crypto_sign_seed_keypair($this->seed);
        $sk = sodium_crypto_sign_secretkey($kp);
        $sig = base64_encode(sodium_crypto_sign_detached($msg, $sk));
        sodium_memzero($sk);
        sodium_memzero($kp); // 1.5.1: the keypair holds the secret key too
        return ['X-GT-Timestamp: ' . $ts, 'X-GT-Nonce: ' . $nonce, 'X-GT-Signature: ' . $sig];
    }

    private function call(string $method, string $path, ?array $body = null, array $params = [], bool $signed = false, ?string $posterPath = null): array
    {
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        $url = $this->baseUrl . $path . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
        $headers = ['Authorization: Bearer ' . $this->key, 'Accept: application/json', 'User-Agent: gembaticket-sdk-php/' . Client::VERSION];
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout), CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS => $this->localHttp ? CURLPROTO_HTTP : CURLPROTO_HTTPS, CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($posterPath !== null) { // the path of YOUR poster file — never pass user input here
            if (!is_readable($posterPath)) {
                throw new \InvalidArgumentException('GembaTicket: the poster file cannot be read');
            }
            $fields = [];
            foreach ($body ?? [] as $k => $v) {
                if ($v !== null) { $fields[$k] = is_array($v) ? json_encode($v, JSON_THROW_ON_ERROR) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v); }
            }
            $fields['poster'] = new \CURLFile($posterPath);
            $opts[CURLOPT_POSTFIELDS] = $fields;
        } elseif ($body !== null) {
            $json = json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = $json;
            if ($signed) { $headers = array_merge($headers, $this->signatureHeaders($method, $url, $json)); }
        } elseif ($signed) {
            $headers = array_merge($headers, $this->signatureHeaders($method, $url, ''));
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
        unset($ch);
        if ($text === false) {
            throw new GembaTicketException(0, $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network_error', $error);
        }
        if (isset($respHeaders['x-ratelimit-limit'])) {
            $this->rateLimit = ['limit' => (int) $respHeaders['x-ratelimit-limit'], 'remaining' => (int) ($respHeaders['x-ratelimit-remaining'] ?? 0)];
        }
        $decoded = json_decode((string) $text, true);
        if ($status < 200 || $status >= 300) {
            $e = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $ra = $respHeaders['retry-after'] ?? null;
            throw new GembaTicketException($status, is_string($e['code'] ?? null) ? $e['code'] : 'http_error', is_string($e['message'] ?? null) ? $e['message'] : "HTTP $status", $ra !== null && ctype_digit($ra) ? (int) $ra : null);
        }
        if (!is_array($decoded)) {
            throw new GembaTicketException($status, 'invalid_response', 'The API answer is not valid JSON');
        }
        return $decoded;
    }
}
