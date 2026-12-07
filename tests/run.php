<?php
// Runs against the live API with the temporary TEST and LIVE keys (env GT_TEST_KEY, GT_LIVE_KEY).
declare(strict_types=1);
require __DIR__ . '/../src/GembaTicketException.php';
require __DIR__ . '/../src/Client.php';
use GembaTicket\Client; use GembaTicket\GembaTicketException;
$P = 0; $F = 0;
function check(string $n, bool $ok, string $x = ''): void { global $P, $F; echo ($ok ? '  OK ' : '  XX ') . $n . ($x ? " — $x" : '') . "\n"; $ok ? $P++ : $F++; }
$T = getenv('GT_TEST_KEY'); $L = getenv('GT_LIVE_KEY');
try { new Client('abc'); check('1 bad key refused', false); } catch (InvalidArgumentException) { check('1 bad key refused', true); }
$t = new Client($T, ['lang' => 'bg']);
$p = $t->events();
check('2 test key: 3 sample events in Bulgarian', $p['total'] === 3 && $p['data'][0]['location']['city']['name'] === 'Варна' && $p['data'][0]['test'] === true);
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
try { (new Client('gt_pub_live_' . str_repeat('x', 32)))->events(); check('11 invalid key -> exception', false); }
catch (GembaTicketException $e) { check('11 invalid key -> GembaTicketException invalid_key 401', $e->errorCode === 'invalid_key' && $e->status === 401); }
try { $t->events(['status' => 'bogus']); check('12 bad parameter -> 400', false); }
catch (GembaTicketException $e) { check('12 bad parameter -> 400 bad_request', $e->status === 400 && $e->errorCode === 'bad_request'); }
$sec = getenv('GT_SEC_TEST_KEY');
if ($sec) {
    $o = (new Client($sec))->createOrder(['eventId' => 'test-0001', 'ticketTypeId' => '1', 'quantity' => 2, 'buyerEmail' => 'buyer@example.com', 'returnUrl' => 'https://mojsait.bg/thanks']);
    check('13 direct checkout with a secret test key: a test order', ($o['test'] ?? false) === true && str_starts_with($o['orderId'], 'test-order-'));
    try { (new Client($T))->createOrder(['eventId' => 'test-0001', 'quantity' => 1, 'buyerEmail' => 'b@example.com', 'returnUrl' => 'https://mojsait.bg/x']); check('14 public key cannot order', false); }
    catch (GembaTicketException $e) { check('14 public key cannot order', $e->errorCode === 'secret_key_required'); }
}
$secret = 'whsec_test'; $body = '{"event":"order.paid"}'; $t = time();
$h = 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $secret);
check('15 verifyWebhook: valid passes, tampered fails', Client::verifyWebhook($body, $h, $secret) && !Client::verifyWebhook($body . ' ', $h, $secret));
echo "\n######## PHP-SDK: PASS=$P FAIL=$F ########\n"; exit($F ? 1 : 0);
