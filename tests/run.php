<?php
// Offline tests against a local mock server (php -S tests/mock-server.php), then — when the env keys GT_TEST_KEY,
// GT_LIVE_KEY (and GT_SEC_TEST_KEY) are set — the same checks against the live API. php tests/run.php
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool { if (!(error_reporting() & $no)) { return false; } throw new ErrorException($msg, 0, $no, $file, $line); }); // a deprecation is a failure
require __DIR__ . '/../src/GembaTicketException.php';
require __DIR__ . '/../src/Client.php';
use GembaTicket\Client; use GembaTicket\GembaTicketException;
$P = 0; $F = 0; $S = 0;
function check(string $n, bool $ok, string $x = ''): void { global $P, $F; echo ($ok ? '  OK ' : '  XX ') . $n . ($x ? " — $x" : '') . "\n"; $ok ? $P++ : $F++; }
function throws(callable $f, callable $is): bool { try { $f(); return false; } catch (Throwable $e) { return (bool) $is($e); } }
function rq(Client $c, string $path) { return (fn () => $this->request($path, [], false))->call($c); }

// ── offline: the mock server ──
$id = bin2hex(random_bytes(4)); putenv("GT_MOCK_ID=$id"); $log = sys_get_temp_dir() . "/gt-mock-$id.log";
$port = 20000 + random_int(0, 9999);
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock-server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$base = "http://127.0.0.1:$port/v1";
$K = 'gt_pub_test_' . str_repeat('a', 32); $SK = 'gt_sec_live_' . str_repeat('b', 32);
$hits = static function () use ($log): array { $r = is_file($log) ? array_map(fn ($l) => json_decode($l, true), file($log, FILE_IGNORE_NEW_LINES)) : []; @unlink($log); return $r; };
$c = new Client($K, ['baseUrl' => $base]);

check('O1 bad key refused', throws(fn () => new Client('abc'), fn ($e) => $e instanceof InvalidArgumentException));
$body = '{"event":"order.paid"}'; $t = time(); $sig = fn (string $s, int $tt, string $b) => "t=$tt,v1=" . hash_hmac('sha256', "$tt.$b", $s);
check('M1 verifyWebhook refuses an empty secret', throws(fn () => Client::verifyWebhook($body, $sig('', $t, $body), ''), fn ($e) => $e instanceof InvalidArgumentException)
    && throws(fn () => Client::verifyWebhook($body, $sig('', $t, $body), '  '), fn ($e) => $e instanceof InvalidArgumentException));
check('M1 verifyWebhook: valid passes; tampered, old, trailing newline and missing header fail',
    Client::verifyWebhook($body, $sig('whsec_x', $t, $body), 'whsec_x') && !Client::verifyWebhook($body . ' ', $sig('whsec_x', $t, $body), 'whsec_x')
    && !Client::verifyWebhook($body, $sig('whsec_x', $t - 1000, $body), 'whsec_x') && !Client::verifyWebhook($body, $sig('whsec_x', $t, $body) . "\n", 'whsec_x')
    && !Client::verifyWebhook($body, null, 'whsec_x'));
$ids = []; foreach ($c->eachEvent(['cursor' => 'C2']) as $e) { $ids[] = $e['id']; if (count($ids) > 5) { break; } }
check('M5 eachEvent with a start cursor advances and ends', $ids === ['2', '3'], implode(',', $ids));
$ids = []; foreach ($c->eachEvent() as $e) { $ids[] = $e['id']; }
check('M5 eachEvent from the start walks every page', $ids === ['1', '2', '3']);
check('M5 a repeated cursor stops with invalid_response', throws(function () use ($c) { foreach ($c->eachEvent(['loop' => 1]) as $e) { /* */ } }, fn ($e) => $e instanceof GembaTicketException && $e->errorCode === 'invalid_response'));
$hits();
$a = $c->events(); $b = $c->events(); $h = $hits();
check('ETag round-trip: the 2nd call sends If-None-Match and returns the same body', $a === $b && $h[1]['inm'] === '"e-0"');
$c->events(['cursor' => 'C2']); $c->events(['cursor' => 'C2']); $sc = new Client($SK, ['baseUrl' => $base]); $sc->statements(); $sc->statements(); $h = $hits();
check('L2 cursor pages and partner answers are not cached', array_column($h, 'inm') === [null, null, null, null]);
for ($i = 0; $i < 230; $i++) { $c->events(['q' => "x$i"]); } $hits(); $c->events(['q' => 'x0']); $c->events(['q' => 'x229']); $h = $hits();
check('L2 the cache is bounded (200 entries)', array_column($h, 'inm') === [null, '"e-0"']);
ob_start(); var_dump($sc); print_r($sc); $dump = ob_get_clean();
check('L5 var_dump/print_r do not show the key', !str_contains($dump, str_repeat('b', 32)) && str_contains($dump, 'gt_sec_live_'));
check('L5 a client cannot be serialized', throws(fn () => serialize($sc), fn ($e) => $e instanceof LogicException));
check('L7 no curl_close (deprecated in PHP 8.5)', !preg_match('/curl_close\s*\(\$/', (string) file_get_contents(__DIR__ . '/../src/Client.php')));
check('L8 invalid JSON → GembaTicketException invalid_response', throws(fn () => $c->events(['html' => 1]), fn ($e) => $e instanceof GembaTicketException && $e->errorCode === 'invalid_response' && $e->status === 200)
    && throws(fn () => $c->feed(), fn ($e) => $e instanceof GembaTicketException && $e->errorCode === 'invalid_response'));
check('L9 null only for the API not_found', $c->event('missing') === null && $sc->order('missing') === null);
check('L9 unknown endpoint and a wrong baseUrl throw', throws(fn () => (new Client($SK, ['baseUrl' => "$base/nope"]))->order('missing'), fn ($e) => $e instanceof GembaTicketException && $e->status === 404)
    && throws(fn () => (new Client($K, ['baseUrl' => substr($base, 0, -3)]))->event('missing'), fn ($e) => $e instanceof GembaTicketException && $e->errorCode === 'http_error'));
$hits(); $c->events(); $o = $sc->createOrder(['eventId' => 'test-0001', 'quantity' => 1]); $h = $hits();
check('I1 a GET has no Content-Type/body; a POST sends JSON', ($h[0]['ct'] ?? null) === null && in_array($h[0]['cl'] ?? null, [null, '0', ''], true) && $h[1]['ct'] === 'application/json' && $o['body']['quantity'] === 1);
check('I2 Retry-After as an HTTP date → seconds', throws(fn () => rq($c, '/limited'), fn ($e) => $e->errorCode === 'rate_limited' && $e->retryAfter > 100 && $e->retryAfter <= 121));
check('I4 baseUrl must be https (http only for localhost); timeout ≥ 1',
    throws(fn () => new Client($K, ['baseUrl' => 'http://api.example.com/v1']), fn ($e) => $e instanceof InvalidArgumentException)
    && throws(fn () => new Client($K, ['timeout' => 0]), fn ($e) => $e instanceof InvalidArgumentException)
    && (new Client($K, ['baseUrl' => 'http://localhost/v1'])) && (new Client($K, ['baseUrl' => 'http://[::1]:8080/v1'])) && (new Client($K, ['baseUrl' => 'https://a.example/v1'])));
$t0 = microtime(true);
check('timeout → GembaTicketException timeout', throws(fn () => rq(new Client($K, ['baseUrl' => $base, 'timeout' => 1]), '/slow'), fn ($e) => $e instanceof GembaTicketException && $e->errorCode === 'timeout') && microtime(true) - $t0 < 2.5);
check('rateLimit read', $c->rateLimit === ['limit' => 600, 'remaining' => 599, 'reset' => 1]);
$cj = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
check('VERSION ' . Client::VERSION, (bool) preg_match('/^\d+\.\d+\.\d+$/', Client::VERSION) && !isset($cj['version']));
proc_terminate($srv); @unlink($log);

// ── live (harmless GETs; keys only from the environment) ──
try { (new Client('gt_pub_live_' . str_repeat('x', 32)))->events(); check('live: invalid key -> exception', false); }
catch (GembaTicketException $e) { check('live: an unknown key → GembaTicketException invalid_key 401', $e->errorCode === 'invalid_key' && $e->status === 401); }
$T = getenv('GT_TEST_KEY'); $L = getenv('GT_LIVE_KEY');
if ($T && $L) {
    $t = new Client($T, ['lang' => 'bg']);
    $p = $t->events();
    $samples = array_values(array_filter($p['data'], fn ($e) => !empty($e['test'])));
    check('2 test key: 3 sample events in Bulgarian (+ test events, all mode=test)', count($samples) === 3 && $samples[0]['location']['city']['name'] === 'Варна'
        && !array_filter($p['data'], fn ($e) => ($e['mode'] ?? '') !== 'test'));
    check('3 filter segment=sports', count($t->events(['segment' => 'sports'])['data']) === 1);
    check('4 event() and null for unknown', $t->event('test-0002')['name'] === 'Sample: Derby Match' && $t->event('00000000-0000-0000-0000-000000000000') === null);
    $l = new Client($L, ['lang' => 'es']);
    $ids = []; foreach ($l->eachEvent(['limit' => 1]) as $e) { $ids[] = $e['id']; }
    check('5 eachEvent walks the pages (live, limit 1)', count($ids) === 2 && $ids[0] !== $ids[1]);
    $a = $l->events(['country' => 'BG']); $b = $l->events(['country' => 'BG']);
    check('6 ETag round-trip returns the same body', $a === $b);
    check('7 categories/countries/cities in Spanish', array_values(array_filter($l->categories(), fn ($c) => $c['key'] === 'music'))[0]['name'] === 'Música'
        && in_array('BG', array_column($l->countries(), 'code'), true) && count($l->cities('BG')) === 2);
    $feed = $l->feed();
    check('8 feed decoded, partner code in buyUrl', count($feed) === 2 && str_contains($feed[0]['buyUrl'], '?ref=P-'));
    check('9 feed updatedSince in the future -> none', $l->feed(new DateTimeImmutable('+1 hour')) === []);
    check('10 rate limit seen', ($l->rateLimit['limit'] ?? 0) === 600);
    try { $t->events(['status' => 'bogus']); check('12 bad parameter -> 400', false); }
    catch (GembaTicketException $e) { check('12 bad parameter -> 400 bad_request', $e->status === 400 && $e->errorCode === 'bad_request'); }
    $sec = getenv('GT_SEC_TEST_KEY');
    if ($sec) {
        $o = (new Client($sec))->createOrder(['eventId' => 'test-0001', 'ticketTypeId' => '1', 'quantity' => 2, 'buyerEmail' => 'buyer@example.com', 'returnUrl' => 'https://mojsait.bg/thanks']);
        check('13 direct checkout with a secret test key: a test order', ($o['test'] ?? false) === true && str_starts_with($o['orderId'], 'test-order-'));
        try { (new Client($T))->createOrder(['eventId' => 'test-0001', 'quantity' => 1, 'buyerEmail' => 'b@example.com', 'returnUrl' => 'https://mojsait.bg/x']); check('14 public key cannot order', false); }
        catch (GembaTicketException $e) { check('14 public key cannot order', $e->errorCode === 'secret_key_required'); }
    }
} else {
    $S++; echo "  -- live key tests skipped (GT_TEST_KEY / GT_LIVE_KEY not set)\n";
}
echo "\n######## PHP-SDK " . PHP_VERSION . ": PASS=$P FAIL=$F SKIPPED-GROUPS=$S ########\n"; exit($F ? 1 : 0);
