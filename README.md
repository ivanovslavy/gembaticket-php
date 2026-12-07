# gembaticket/sdk

The GembaTicket Catalog API for PHP ≥ 8.1 (ext-curl, ext-json; no other dependencies).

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

- **Keys:** create a free public key in the dashboard (*Partner & API keys*). Server calls carry no Origin, so a key
  bound to your domains works from your server too. Test keys return three sample events.
- **Caching:** answers are cached per client instance by `ETag` (`'cache' => false` turns it off).
- **Errors:** `\GembaTicket\GembaTicketException` with `$status`, `$errorCode` and `$retryAfter`;
  `$gt->rateLimit` holds the last limit headers.
- **Partners:** for partners whose sales are approved, events where the organizer allows partner sales carry `partnerFeePercent` (the commission in %).
- **Partners (secret key, server only):** `$gt->createOrder(['eventId' => …, 'ticketTypeId' => …, 'quantity' => 2, 'buyerEmail' => …, 'returnUrl' => 'https://your-site/thanks'])` → `['orderId', 'paymentUrl', …]`; `$gt->order($id)`; `$gt->statements()`; `Client::verifyWebhook($rawBody, $_SERVER['HTTP_X_GEMBATICKET_SIGNATURE'], 'whsec_…')`.
- **WordPress:** use the *GembaTicket Events* plugin (shortcode and block) instead.

Docs: https://docs.gembaticket.com/catalog-api · OpenAPI: https://api.gembaticket.com/v1/openapi.json ·
Terms: https://gembaticket.com/api-terms · License: MIT

## Changelog

- **1.1.0** — direct checkout (`createOrder`, `order`), `statements()`, `verifyWebhook()`.
- **1.0.1** — documents `partnerFeePercent` in event data (approved partners only).
- **1.0.0** — first release.
