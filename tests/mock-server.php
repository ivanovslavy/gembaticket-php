<?php
// Router for `php -S` — a local stand-in for the Catalog API used by tests/run.php (no key, no network).
declare(strict_types=1);
$u = parse_url($_SERVER['REQUEST_URI']);
$path = $u['path'];
parse_str($u['query'] ?? '', $q);
$log = sys_get_temp_dir() . '/gt-mock-' . getenv('GT_MOCK_ID') . '.log';
file_put_contents($log, json_encode(['path' => $path, 'q' => $q, 'inm' => $_SERVER['HTTP_IF_NONE_MATCH'] ?? null, 'ct' => $_SERVER['CONTENT_TYPE'] ?? null, 'cl' => $_SERVER['CONTENT_LENGTH'] ?? null, 'm' => $_SERVER['REQUEST_METHOD']]) . "\n", FILE_APPEND);
$json = static function (int $status, $body, array $h = []): void {
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($h as $k => $v) { header("$k: $v"); }
    echo json_encode($body);
};
$ev = static fn (string $id): array => ['id' => $id, 'name' => "Event $id"];
if ($path === '/v1/events' && isset($q['html'])) { header('Content-Type: text/html'); echo '<html>proxy</html>'; return; }
if ($path === '/v1/events' && isset($q['loop'])) { $json(200, ['data' => [$ev('L')], 'nextCursor' => 'SAME', 'total' => 1]); return; }
if ($path === '/v1/events') {
    $c = (string) ($q['cursor'] ?? '');
    $pages = ['' => [[$ev('1')], 'C2'], 'C2' => [[$ev('2')], 'C3'], 'C3' => [[$ev('3')], null]];
    $etag = '"e-' . ($c ?: '0') . '"';
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); header("ETag: $etag"); return; }
    $json(200, ['data' => $pages[$c][0], 'nextCursor' => $pages[$c][1], 'total' => 3], ['ETag' => $etag, 'X-RateLimit-Limit' => '600', 'X-RateLimit-Remaining' => '599', 'X-RateLimit-Reset' => '1']);
    return;
}
if ($path === '/v1/feed') { header('Content-Type: application/x-ndjson'); echo "{\"id\":\"1\"}\n{\"id\":\"2\"\n"; return; }
if ($path === '/v1/events/missing') { $json(404, ['error' => ['code' => 'not_found', 'message' => 'No such event in the catalog']]); return; }
if ($path === '/v1/partner/orders/missing') { $json(404, ['error' => ['code' => 'not_found', 'message' => 'No such order of yours']]); return; }
if ($path === '/v1/partner/statements') { $json(200, ['data' => [['id' => 's1']]], ['ETag' => '"st"']); return; }
if ($path === '/v1/partner/orders') { $json(201, ['data' => ['orderId' => 'test-order-1', 'body' => json_decode((string) file_get_contents('php://input'), true)]]); return; }
if ($path === '/v1/limited') { $json(429, ['error' => ['code' => 'rate_limited', 'message' => 'x']], ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 120) . ' GMT']); return; }
if ($path === '/v1/slow') { sleep(3); $json(200, ['data' => []]); return; }
if (str_starts_with($path, '/v1/')) { $json(404, ['error' => ['code' => 'not_found', 'message' => 'Unknown endpoint — see /v1/openapi.json']]); return; }
$json(404, ['error' => 'Not found']);
