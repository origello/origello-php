# Origello for PHP

Origello's server SDK for PHP. It sends events, links visitors to users and reports payments and subscriptions from your server, as the JavaScript server SDK does. Each call sends one request at once and returns when Origello has it.

It needs PHP 8.2 or later with the `curl` and `json` extensions, and nothing else.

This repository is a read-only copy of the SDK, made for Composer at each release.

## Install

This is an early release (alpha): names and behaviour can still change before 0.1.0.

```bash
composer require origello/origello:^0.1@alpha
```

## The client

```php
use Origello\Origello;

$origello = new Origello(
    apiKey: getenv('ORIGELLO_SERVER_KEY') ?: null,
    host: getenv('ORIGELLO_HOST') ?: null,
);

$origello->track('import_finished', ['rows' => 1200], userId: $user->id);
```

| Option | |
|---|---|
| `apiKey` | A server key (`dk_server_...`). Keep it out of browser code and git. |
| `host` | Origello's address, such as `https://origello.example.com`. If `init` wrote an `ORIGELLO_INGEST_HOST`, use that one. It may have a path, such as `https://example.com/x` for a proxy. |
| `logger` | Where refusals go: any object with `error(string $message)`, such as a PSR-3 logger. Default `error_log()`. |

Creating a client never fails and sends nothing, so your app starts without its settings. Each call checks them, and throws when the key is missing or the host doesn't start with `http://` or `https://`.

A server key can send server-only events, and Origello trusts its user IDs without a user hash. Origello adds no country, browser or device to these events, as the request comes from your server and not from the visitor.

## Calls

The examples pass optional arguments by name, as PHP 8 allows. A user ID is text or a whole number: `42` is sent as `"42"`.

### track

```php
$origello->track('signup', ['plan' => 'pro'],
    userId: $user->id,                         // the ID that the app passes to identify()
    anonymousId: $request->input('visitor'),   // from the browser SDK's getAnonymousId()
    time: new DateTimeImmutable('-5 minutes'), // default now; text is sent as given
    eventId: $uuid,                            // a UUID to keep when you send the event again
);
$origello->track(2, ['plan' => 'pro']);          // an event type by its number (evid)
```

`fields` is an array of names and values. An empty object in a value is `new stdClass()`, as `[]` is an empty list.

### batch

Sends up to 100 events in one request, for imports and busy servers: Origello takes up to 20 requests a second from one address. Each event is an array with the arguments of `track()`, by the same names: `event`, `fields`, `userId`, `anonymousId`, `time` and `eventId`. Another key throws.

```php
$result = $origello->batch([
    ['event' => 'signup', 'fields' => ['plan' => 'pro'], 'userId' => 42],
    ['event' => 'import_finished', 'fields' => ['rows' => 3], 'time' => $finishedAt],
]);
echo $result->accepted;               // how many Origello stored
foreach ($result->rejected as $event) { // the first 20 it refused
    echo "{$event->index}: {$event->error} ({$event->reason})\n";
}
```

Origello stores the valid events and refuses the others. `ok` is `false` when it refused any, with the first one's `error`. More than 100 events throw: send them 100 at a time.

### identify

Links a visitor's anonymous ID, from the browser, to a user:

```php
$origello->identify($user->id, ['plan' => 'pro'], anonymousId: $visitor);
```

Without an anonymous ID, Origello refuses it.

### purchase and refund

```php
$origello->purchase(
    transactionId: 'in_123',  // the payment's ID
    amount: 1900,             // 19.00 EUR, in the currency's smallest unit
    currency: 'EUR',
    subscriptionId: 'sub_9',  // if there is one
    product: 'Pro',           // if you like
    customerId: 'cus_7',      // the customer at the payment provider
    customerEmail: 'ana@example.com',
    anonymousId: $visitor,
);
$origello->refund(refundId: 're_456', transactionId: 'in_123', amount: 900, currency: 'EUR');
```

Both also take `customerId`, `customerEmail`, `fields`, `userId`, `anonymousId` and `time`. An amount may be text, such as Paddle sends: it is sent as given. An amount of 0, as for a free trial, sends nothing. A `transactionId` or `refundId` counts once, however often the webhook arrives. Turn on revenue for the project first.

`customerId` and `customerEmail` are the customer at the payment provider, each left out when empty. A payment without a user ID finds its person through them: through the customer's other payments, or the user whose `email` trait is the customer's email.

### subscription

For a billing system other than Stripe and Paddle, such as Lemon Squeezy, Chargebee or your own, records one state of a subscription as the event `subscription`. Call it when the subscription starts and each time it changes, with the whole subscription: the newest state wins, so one that is late or sent twice does no harm.

```php
$origello->subscription(
    subscriptionId: 'sub_9',     // the same as the subscriptionId of its purchases
    status: 'active',            // trialing, active, past_due, paused or canceled
    amount: 1900,                // one interval at list price, before tax and discounts
    currency: 'EUR',
    interval: 'month',           // day, week, month or year
    intervalCount: 1,            // every 3 months is month and 3; default 1
    periodEnd: $renewsAt,        // when the current period ends
    product: 'Pro',
    customerId: 'cus_7',
    customerEmail: 'ana@example.com',
    userId: $user->id,
    time: $changedAt,            // when it changed; default now
);
```

It also takes `quantity`, `startedAt`, `trialEnd`, `cancelAt` (a cancellation that is scheduled), `cancelReason` (`requested`, `payment_failed` or `other`), `cancelFeedback`, `cancelComment` (cut to 500 characters), `fields` and `anonymousId`. Times are `DateTimeInterface`s, or text sent as given. Empty values are left out. An amount of 0, as for a free plan, is sent. The SDK checks no value: Origello refuses an unknown status, interval or currency, and the result says why.

### stripeEvent

Records the purchase, refund or subscription state that a Stripe webhook event reports. See [Stripe](#stripe).

### paddleEvent

Records the purchase, refund or subscription state that a Paddle Billing webhook event reports. See [Paddle](#paddle).

### userHash

The user hash that proves a user ID to a project that requires verified identity. It sends nothing:

```php
$hash = Origello::userHash(getenv('ORIGELLO_IDENTITY_SECRET') ?: null, $user->id);
```

Pass it to the browser's `identify()`. Never send the secret to a browser.

## Results, refusals and errors

Every call returns an `Origello\Result`, and `batch()` an `Origello\BatchResult`:

| Property | |
|---|---|
| `ok` | `true` when Origello has it, or when nothing had to be sent |
| `error` | When `ok` is `false`: why Origello refused it |
| `accepted`, `rejected` | `batch()` only: how many events Origello stored, and the ones it refused, each an `Origello\RejectedEvent` with `index`, `event`, `error` and `reason` |

What can happen:

- **Origello has it.** The result is `ok`.
- **Origello refuses it,** for example because the event's name is unknown. Sending it again would get the same answer, so the call logs the reason and returns `ok` false:

  ```text
  [origello] track(singup) was refused: There is no event "singup" in this project.
  ```

  The log line never has the key, the fields or the traits. A `3xx` answer is a refusal too: the host is wrong.
- **Origello can't be reached,** or answers `429` or `5xx`. The call tries up to 4 times, with waits of 250 ms to 1 s. It starts no try after 6.5 seconds, and stops at a `Retry-After` over 2 seconds. A try has 3 seconds. Then it throws an `Origello\OrigelloException`:

  ```text
  track(signup) failed: https://origello.example.com/api/v1/events can't be reached: no answer within 3 seconds
  ```

`OrigelloException` is also thrown for a missing key or a wrong host, for more than 100 events in `batch()`, for values that JSON can't hold (`INF`, `NAN`), by `paddleEvent()` for a body without `event_type` or an amount that isn't a whole number, and by `userHash()` without a secret or a user ID. The message names the call and never holds the key.

In a webhook, let the exception through. The provider then sends the webhook again. Elsewhere, catch it if a lost event shouldn't fail the request:

```php
use Origello\OrigelloException;

try {
    $origello->track('report_exported', ['rows' => $rows]);
} catch (OrigelloException $e) {
    error_log($e->getMessage());
}
```

## Stripe

When you create the checkout, pass the user's ID and the visitor's on:

```php
$ids = [
    'origello_user_id' => (string) $user->id,      // the ID that the app passes to identify()
    'origello_id' => $request->input('visitor'),   // from the browser SDK's getAnonymousId()
];
$stripe->checkout->sessions->create([
    'mode' => 'subscription',
    'line_items' => [['price' => $price, 'quantity' => 1]],
    'metadata' => $ids,
    'subscription_data' => ['metadata' => $ids], // only with mode subscription
    'success_url' => $successUrl,
]);
```

In the webhook, pass every event to `stripeEvent()`, after your own work:

```php
use Origello\Origello;
use Stripe\StripeClient;
use Stripe\Webhook;

$stripe = new StripeClient(getenv('STRIPE_SECRET'));
$origello = new Origello(apiKey: getenv('ORIGELLO_SERVER_KEY') ?: null, host: getenv('ORIGELLO_HOST') ?: null);

$event = Webhook::constructEvent(
    file_get_contents('php://input'),
    $_SERVER['HTTP_STRIPE_SIGNATURE'],
    getenv('STRIPE_WEBHOOK_SECRET'),
);

// ... what your app does with the event ...

$origello->stripeEvent($event, $stripe);
http_response_code(200);
```

It finds the payments, renewals, refunds and changes of subscriptions, and skips all other events. So call it for every event, and don't call `purchase()` or `refund()` for the same payments. It takes a `\Stripe\Event` or the event's JSON as an array, and your `\Stripe\StripeClient`. Each event's user and visitor are the metadata `origello_user_id` and `origello_id`, left out when missing.

**Turn on these events** for the webhook in Stripe's dashboard:

| Event | Reports | `transactionId` |
|---|---|---|
| `invoice.paid` | A subscription's first payment and each renewal | The invoice's ID |
| `checkout.session.completed`, `checkout.session.async_payment_succeeded` | One-time payments | The payment intent's ID |
| `refund.created`, `refund.updated` | Refunds, once they have succeeded | That of the purchase |
| `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.subscription.paused`, `customer.subscription.resumed` | The subscription's state | |

**A subscription's state** is the event `subscription`: its ID, `status` (`trialing`, `active`, `past_due`, `paused` or `canceled`), `amount` (one interval at list price, before tax and discounts), `currency`, `interval` and `interval_count`, and when Stripe has them, the period's end, the plan's name, the quantity, when it started, when its trial ends, a scheduled cancellation, and why it ended (`cancel_reason`, and the customer's `cancel_feedback` and `cancel_comment`, cut to 500 characters). Each event repeats the whole subscription, so one that is late or sent twice does no harm. A subscription whose first payment hasn't succeeded (`incomplete`) sends nothing, and metered prices add nothing to the amount.

- **For a refund,** it asks Stripe which payment the refund belongs to. With a restricted key, let it read invoices and payment intents. Otherwise the refund counts for the source "Unknown", and a line is logged.
- **stripe-php 17 and later** are asked through invoice payments, in API version `2025-03-31.basil`. Earlier versions are asked through the payment intent, in `2024-06-20`. The request sets its version, whatever your client's.
- **Its time limit is your client's.** stripe-php has no timeout per request, and waits up to 80 seconds by default, while Stripe gives a webhook about 10. To shorten it for all your Stripe requests, `\Stripe\HttpClient\CurlClient::instance()->setTimeout(5);` once.
- **No retries:** from stripe-php 17, the request turns off stripe-php's own retries. Before, your `\Stripe\Stripe::setMaxNetworkRetries()` applies, 0 by default.
- **When Stripe can't be reached,** or answers `5xx`, `409` or `429`, `stripeEvent()` throws, and Stripe sends the webhook again later.
- **One-time payments without Stripe Checkout,** such as those of a Payment Element, aren't included. Report them with `purchase()`, with the payment intent's ID as `transactionId`. `stripeEvent()` then still reports their refunds.

## Paddle

`paddleEvent()` does for Paddle Billing what `stripeEvent()` does for Stripe. Pass the user's ID and the visitor's to the checkout, as `customData` in Paddle.js. Paddle copies them to the transaction, the subscription and its renewals:

```js
Paddle.Checkout.open({
  items: [{ priceId: 'pri_...', quantity: 1 }],
  customData: { origello_user_id: '42', origello_id: origello.getAnonymousId() },
});
```

In the webhook, check the `Paddle-Signature` header, then pass every event to `paddleEvent()`, after your own work. It takes the body as Paddle sent it, decoded as an array, and makes no request to Paddle. A Laravel route with Paddle's SDK (`composer require paddlehq/paddle-php-sdk`), whose `Verifier` takes a PSR-7 request (`composer require symfony/psr-http-message-bridge nyholm/psr7`), without CSRF for `paddle/webhook`:

```php
use Origello\Origello;
use Paddle\SDK\Notifications\Secret;
use Paddle\SDK\Notifications\Verifier;
use Psr\Http\Message\ServerRequestInterface;

Route::post('/paddle/webhook', function (ServerRequestInterface $request, Origello $origello) {
    $secret = new Secret(config('services.paddle.webhook_secret'));
    abort_unless((new Verifier())->verify($request, $secret), 403);
    $event = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

    // ... what your app does with the event ...

    $origello->paddleEvent($event);
    return response()->noContent();
});
```

Without Paddle's SDK, check the header by hand: it is `ts=...;h1=...`, and `h1` must be `hash_hmac('sha256', "{$ts}:{$body}", $secret)` of the raw body.

**Turn on these events** for the notification destination in Paddle:

| Event | Reports | `transactionId` |
|---|---|---|
| `transaction.completed` | A subscription's first payment, each renewal, and one-time payments: what the customer paid, tax included, after credits | The transaction's ID |
| `adjustment.created`, `adjustment.updated` | Refunds, once Paddle approved them. Credits and chargebacks send nothing. | That of the transaction |
| `subscription.created`, `subscription.updated`, `subscription.activated`, `subscription.trialing`, `subscription.past_due`, `subscription.paused`, `subscription.resumed`, `subscription.canceled`, `subscription.imported` | The subscription's [state](#stripe), as for Stripe. Paddle doesn't say why a subscription ended. | |

- **Custom data holds any JSON,** so an `origello_user_id` that is a whole number is sent as text: `42` is `"42"`.
- **A transaction of 0,** as at the start of a free trial, sends nothing.
- **Paddle sends amounts as text,** such as `"2280"`. `paddleEvent()` sends them as numbers, and throws for one that isn't a whole number.
- **It takes an array,** the body as `json_decode($body, true)` returns it, not an object of Paddle's SDK, and throws for one without `event_type`. When Origello can't be reached, it throws as `stripeEvent()` does, and Paddle sends the webhook again.

## Laravel

In `config/services.php`:

```php
'origello' => [
    'key' => env('ORIGELLO_SERVER_KEY'),
    'host' => env('ORIGELLO_INGEST_HOST', env('ORIGELLO_HOST')),
],
```

In `app/Providers/AppServiceProvider.php`, one client for the app, with Laravel's log:

```php
use Origello\Origello;
use Illuminate\Contracts\Foundation\Application;

public function register(): void
{
    $this->app->singleton(Origello::class, fn (Application $app) => new Origello(
        apiKey: config('services.origello.key'),
        host: config('services.origello.host'),
        logger: $app->make('log'),
    ));
}
```

In a controller, take it as an argument:

```php
use Origello\Origello;

public function store(Request $request, Origello $origello)
{
    $team = Team::create($request->validated());

    $origello->track('team_created', ['plan' => $team->plan], userId: $request->user()->id);

    return redirect()->route('teams.show', $team);
}
```

`track()` waits for Origello, at most about 10 seconds when it is down. To keep that out of a page's time, call it in a queued job or after the response, with `dispatch(fn () => ...)->afterResponse()`.

A Stripe webhook route in `routes/web.php`, without CSRF for that path (`$middleware->validateCsrfTokens(except: ['stripe/webhook'])` in `bootstrap/app.php`):

```php
use Origello\Origello;
use Illuminate\Http\Request;
use Stripe\StripeClient;
use Stripe\Webhook;

Route::post('/stripe/webhook', function (Request $request, Origello $origello) {
    $event = Webhook::constructEvent(
        $request->getContent(),
        $request->header('Stripe-Signature'),
        config('services.stripe.webhook_secret'),
    );

    // ... what your app does with the event ...

    $origello->stripeEvent($event, new StripeClient(config('services.stripe.secret')));
    return response()->noContent();
});
```
