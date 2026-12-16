# gembaticket/sdk

The GembaTicket Catalog API for PHP 8.1 – 8.5 (ext-curl, ext-json; no other dependencies).

```php
$gt = new \GembaTicket\Client('gt_pub_live_…', ['lang' => 'bg']);

$page = $gt->events(['country' => 'BG', 'city' => 'varna', 'segment' => 'music', 'limit' => 12]);
foreach ($page['data'] as $e) { echo $e['name'], ' ', $e['buyUrl'], "\n"; }

foreach ($gt->eachEvent(['from' => '2027-03-01', 'to' => '2027-03-31']) as $e) { /* every page */ }

$one    = $gt->event('6f1c…');                 // null when it is not in the catalog
$tree   = $gt->categories();
$cities = $gt->cities('BG');
$all    = $gt->feed();                         // every active event; $gt->feed(new DateTimeImmutable('-1 hour'))
```

- **Organizer API (1.5.0):** your own events from your server, with an organizer key (dashboard → Settings → API):

  ```php
  $org = new \GembaTicket\OrganizerClient(getenv('GT_ORG_KEY'), ['confirmKey' => file_get_contents('gembaticket-confirmation-key.pem')]);
  $ev = $org->createEvent(['name' => 'Jazz Night', 'eventType' => 1, 'maxSupply' => 300, /* … */]);
  $org->deployEvent($ev['id']);
  $org->cancelEvent($ev['id'], ['refundMode' => 'auto']); // signed with the confirmation key
  ```
  A test key works only with test events, a live key only with live ones. Guide: https://docs.gembaticket.com/organizer-api
- **Keys:** create a free public key in the dashboard (*Partner & API keys*). The key's domain list applies to
  browsers; calls from your server carry no Origin, so the key works there too — limited per key and IP (10 000 a day
  per public key from one IP). Test keys return the organizers' **test events** (bought with test payments, never
  listed nor indexed) and three sample events; live keys return only live events. Every event carries `mode`
  (`'test'` | `'live'`).
- **Caching:** unchanged answers are served from memory by `ETag` (a `304`), per client instance; at most 200 answers
  / ~4 MB, cursor pages and partner data are never kept. `'cache' => false` turns it off.
- **Errors:** always `\GembaTicket\GembaTicketException` with `$status`, `$errorCode` (the API's code, or
  `network_error`, `timeout`, `invalid_response`, `http_error`) and `$retryAfter` (seconds); `$gt->rateLimit` holds
  the last limit headers. `event()` / `order()` return `null` only for the API's own `not_found`; a wrong `baseUrl` or
  path throws.
- **Safety:** `baseUrl` must be `https://` (`http://` only for localhost); `timeout` (seconds, default 15) must be ≥ 1;
  `var_dump($gt)` / `print_r($gt)` show only the key's kind, and the client cannot be serialized.
- **Paging:** `eachEvent(['cursor' => $saved])` continues from a saved cursor.
- **Who:** every event has `organizer` = `['id', 'name', 'url']` (the public organizer name and website set for the event, otherwise the company; `url` may be `null`) and `performers` = `[['name' => …, 'type' => 'person' | 'group'], …]` in the organizer's order (empty when not set).
- **Partners:** for partners whose sales are approved, events where the organizer allows partner sales carry `partnerFeePercent` (the commission in %).
- **Partners (secret key, server only):** `$gt->createOrder(['eventId' => …, 'ticketTypeId' => …, 'quantity' => 2, 'buyerEmail' => …, 'returnUrl' => 'https://your-site/thanks'])` → `['orderId', 'paymentUrl', …]`; `$gt->order($id)`; `$gt->statements()`.
- **WordPress:** use the *GembaTicket Events* plugin (shortcode and block) instead.

### Webhooks

```php
$secret = getenv('GT_WEBHOOK_SECRET');            // whsec_… — an empty secret throws, it never "verifies"
$raw = file_get_contents('php://input');
if (!\GembaTicket\Client::verifyWebhook($raw, $_SERVER['HTTP_X_GEMBATICKET_SIGNATURE'] ?? null, (string) $secret)) {
    http_response_code(400); exit;
}
$delivery = json_decode($raw, true);
// Deliveries are retried until you answer 2xx, so one may arrive twice: skip an id you have already handled.
if (already_handled($delivery['id'])) { http_response_code(200); exit; }
```

Docs: https://docs.gembaticket.com/catalog-api · OpenAPI: https://api.gembaticket.com/v1/openapi.json ·
Terms: https://gembaticket.com/api-terms · License: MIT

## Changelog

- **1.5.1** — security audit 5: the confirmation key seed and keypair are wiped from memory; the Organizer API's confirmation
  key is now one per mode (test / live).
- **1.5.0** — the **Organizer API**: `GembaTicket\OrganizerClient` manages your own events from your server (create, edit,
  deploy, tickets, discount codes, partner terms, statistics); dangerous actions (cancel, refunds, date / venue, sale and entry
  windows) are signed with your Ed25519 confirmation key (`confirmKey`, the PEM from the dashboard; ext-sodium).
- **1.4.0** — test / live mode (Catalog API 1.4.0, 16.12.2026): every event carries `mode` (`'test'` | `'live'`); a test
  key also returns the organizers' test events, and orders from them are paid with GembaPay test payments (never
  commission). `VERSION` 1.4.0. No behaviour change in the client.
- **1.3.0** — documents the event fields `performers` and `organizer.url` (Catalog API, 15.12.2026); `VERSION` 1.3.0. No behaviour change.
- **1.2.0** — audit fixes: `verifyWebhook()` throws on an empty secret and accepts a missing header (`null` → `false`);
  `eachEvent(['cursor' => …])` starts from that cursor instead of repeating the same page; the ETag cache is bounded and
  skips cursor pages and partner data; invalid JSON is a `GembaTicketException` (`invalid_response`); `event()` /
  `order()` return `null` only for the API's `not_found`; `https` `baseUrl` required (http only for localhost),
  `timeout` ≥ 1; no `curl_close()` (deprecated in PHP 8.5); a GET sends no body; `Retry-After` as a date; the key is
  hidden from `var_dump`/`print_r`; `tests/` left out of the Composer package.
- **1.1.0** — direct checkout (`createOrder`, `order`), `statements()`, `verifyWebhook()`.
- **1.0.1** — documents `partnerFeePercent` in event data (approved partners only).
- **1.0.0** — first release.
