<?php

declare(strict_types=1);

namespace Origello;

use Origello\Internal\Answer;
use Origello\Internal\Http;
use Origello\Internal\Paddle;
use Origello\Internal\Stripe;
use Origello\Internal\Subscription;

// What every server SDK does is in sdks/SPEC.md, and the cases in sdks/spec
// test it. Change them together.

/**
 * Origello's server SDK: sends events, identifies people and reports payments.
 *
 * Each call sends one request at once, and returns when Origello has it. When
 * Origello refuses it, the call logs why and returns a Result with ok false.
 * It throws an OrigelloException when Origello can't be reached after a few tries.
 */
class Origello
{
    public const VERSION = '0.1.0-alpha.1';

    /** The most events that one batch() sends: ingest refuses more */
    public const MAX_BATCH_EVENTS = 100;

    // A webhook has about 10 seconds to answer, so a call gives up by then:
    // no try starts later than WINDOW_MS after the call began, or takes
    // longer than TRY_TIMEOUT_MS.
    private const TRIES = 4;
    private const TRY_TIMEOUT_MS = 3000;
    private const WINDOW_MS = 6500;
    private const FIRST_WAIT_MS = 250;
    private const LONGEST_WAIT_MS = 2000;

    /** The keys of an event of batch() */
    private const BATCH_KEYS = ['event', 'fields', 'userId', 'anonymousId', 'time', 'eventId'];

    // An amount of zero: digits that are all 0, with a sign and a point if
    // any, and white space around them.
    private const ZERO = '/^[ \t\n\r]*[+-]?(0+(\.0*)?|\.0+)[ \t\n\r]*\z/';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * Creating a client never fails and sends nothing, so that an app starts
     * without its settings: each call checks them.
     *
     * @param string|null $apiKey a server key (dk_server_...). Keep it out of browser code and git.
     * @param string|null $host Origello's address for events, such as https://origello.example.com
     * @param object|null $logger where refusals go: any object with error(string $message),
     *                            such as a PSR-3 logger. Default error_log().
     */
    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $host = null,
        private readonly ?object $logger = null,
    ) {
    }

    /**
     * Sends an event, by the name of its event type or by its number (evid).
     *
     * @param array<string, mixed>|null $fields
     * @param string|int|null $userId the ID that the app passes to identify()
     * @param string|null $anonymousId the visitor's ID, from the browser SDK's getAnonymousId()
     * @param \DateTimeInterface|string|null $time when it happened; default now
     * @param string|null $eventId a UUID that stays the same when the app sends the event again
     *
     * @throws OrigelloException
     */
    public function track(
        string|int $event,
        ?array $fields = null,
        string|int|null $userId = null,
        ?string $anonymousId = null,
        \DateTimeInterface|string|null $time = null,
        ?string $eventId = null,
    ): Result {
        return $this->sendEvent("track({$event})", $event, $fields, $userId, $anonymousId, $time, $eventId);
    }

    /**
     * Links a visitor's anonymous ID, from the browser SDK's
     * getAnonymousId(), to a user, with traits.
     *
     * @param array<string, mixed>|null $traits
     *
     * @throws OrigelloException
     */
    public function identify(string|int|null $userId, ?array $traits = null, ?string $anonymousId = null): Result
    {
        $answer = $this->deliver('identify', 'identify()', function () use ($userId, $traits, $anonymousId): array {
            $body = [];
            if ($anonymousId !== null && $anonymousId !== '') {
                $body['anonymous_id'] = $anonymousId;
            }
            $body['user_id'] = self::idText($userId);
            $body['traits'] = (object) ($traits ?? []);
            return $body;
        });
        return self::result($answer);
    }

    /**
     * Records a payment. An amount of 0, as for a free trial, sends nothing.
     *
     * @param int|float|string $amount in the currency's smallest unit: 1900 for 19.00 EUR
     * @param string $currency an ISO 4217 code, such as EUR
     * @param string|null $customerId the customer's ID at the payment provider, such as cus_123
     * @param string|null $customerEmail the customer's email at the payment provider. A payment
     *                                   without a user ID finds its person through the customer.
     * @param array<string, mixed>|null $fields values for the fields that the app's config adds to purchase
     *
     * @throws OrigelloException
     */
    public function purchase(
        string $transactionId,
        int|float|string $amount,
        string $currency,
        ?string $subscriptionId = null,
        ?string $product = null,
        ?string $customerId = null,
        ?string $customerEmail = null,
        ?array $fields = null,
        string|int|null $userId = null,
        ?string $anonymousId = null,
        \DateTimeInterface|string|null $time = null,
    ): Result {
        return $this->sendPurchase(
            "purchase({$transactionId})",
            $transactionId,
            $amount,
            $currency,
            $subscriptionId,
            $product,
            $fields,
            $userId,
            $anonymousId,
            $time,
            $customerId,
            $customerEmail,
        );
    }

    /**
     * Records money that a customer got back, all or part of a purchase. An
     * amount of 0 sends nothing.
     *
     * @param string $transactionId the transactionId of the purchase
     * @param int|float|string $amount positive, in the currency's smallest unit
     * @param string|null $customerId as in purchase()
     * @param string|null $customerEmail as in purchase()
     * @param array<string, mixed>|null $fields
     *
     * @throws OrigelloException
     */
    public function refund(
        string $refundId,
        string $transactionId,
        int|float|string $amount,
        string $currency,
        ?string $customerId = null,
        ?string $customerEmail = null,
        ?array $fields = null,
        string|int|null $userId = null,
        ?string $anonymousId = null,
        \DateTimeInterface|string|null $time = null,
    ): Result {
        return $this->sendRefund(
            "refund({$refundId})",
            $refundId,
            $transactionId,
            $amount,
            $currency,
            $fields,
            $userId,
            $anonymousId,
            $time,
            $customerId,
            $customerEmail,
        );
    }

    /**
     * Records one state of a subscription, for a billing system other than
     * Stripe and Paddle, such as Lemon Squeezy, Chargebee or your own. Call it
     * when the subscription starts and each time it changes, with the whole
     * subscription: the newest state wins, so one sent twice or late does no
     * harm. An amount of 0, as for a free plan, is sent.
     *
     * @param string $subscriptionId the subscription's ID, the same as the subscriptionId of its purchases
     * @param string $status trialing, active, past_due, paused or canceled
     * @param int|float|string $amount what one interval costs at list price, before tax and discounts,
     *                                 in the currency's smallest unit: 1900 for 19.00 EUR
     * @param string $currency an ISO 4217 code, such as EUR
     * @param string $interval day, week, month or year
     * @param int|null $intervalCount how many intervals one period has: every 3 months is month and 3. Null is 1.
     * @param \DateTimeInterface|string|null $periodEnd when the current period ends; text is sent as given
     * @param string|null $product the plan's name
     * @param int|null $quantity seats or units
     * @param \DateTimeInterface|string|null $startedAt when the subscription began
     * @param \DateTimeInterface|string|null $trialEnd when its trial ends or ended
     * @param \DateTimeInterface|string|null $cancelAt when a cancellation that is scheduled, but hasn't happened, takes effect
     * @param string|null $cancelReason why it ended or will end: requested, payment_failed or other
     * @param string|null $cancelFeedback the customer's answer in the cancel form, such as too_expensive
     * @param string|null $cancelComment the customer's own words; the first 500 characters are sent
     * @param string|null $customerId as in purchase()
     * @param string|null $customerEmail as in purchase()
     * @param array<string, mixed>|null $fields values for the fields that the app's config adds to subscription
     * @param \DateTimeInterface|string|null $time when the subscription changed; default now
     *
     * @throws OrigelloException
     */
    public function subscription(
        string $subscriptionId,
        string $status,
        int|float|string $amount,
        string $currency,
        string $interval,
        ?int $intervalCount = null,
        \DateTimeInterface|string|null $periodEnd = null,
        ?string $product = null,
        ?int $quantity = null,
        \DateTimeInterface|string|null $startedAt = null,
        \DateTimeInterface|string|null $trialEnd = null,
        \DateTimeInterface|string|null $cancelAt = null,
        ?string $cancelReason = null,
        ?string $cancelFeedback = null,
        ?string $cancelComment = null,
        ?string $customerId = null,
        ?string $customerEmail = null,
        ?array $fields = null,
        string|int|null $userId = null,
        ?string $anonymousId = null,
        \DateTimeInterface|string|null $time = null,
    ): Result {
        $state = new Subscription(
            subscriptionId: $subscriptionId,
            status: $status,
            amount: $amount,
            currency: $currency,
            interval: $interval,
            intervalCount: $intervalCount ?? 1,
            periodEnd: $periodEnd,
            product: $product,
            quantity: $quantity,
            startedAt: $startedAt,
            trialEnd: $trialEnd,
            cancelAt: $cancelAt,
            cancelReason: $cancelReason,
            cancelFeedback: $cancelFeedback,
            cancelComment: $cancelComment,
            customerId: $customerId,
            customerEmail: $customerEmail,
        );
        // The state's own values win over fields of the same name. Unlike a
        // purchase, a state of 0 is sent: a free plan is still a plan.
        $fields ??= [];
        foreach ($state->fields() as $name => $value) {
            $fields[$name] = $value;
        }
        return $this->sendEvent("subscription({$subscriptionId})", 'subscription', $fields, $userId, $anonymousId, $time, null);
    }

    /**
     * Sends up to 100 events in one request. Each event is an array with the
     * arguments of track(): 'event', and optionally 'fields', 'userId',
     * 'anonymousId', 'time' and 'eventId'. Origello stores the valid events and
     * refuses the others: the result counts the first and lists the second.
     *
     * @param array<array<string, mixed>> $events
     *
     * @throws OrigelloException for more than 100 events, and as track() does
     */
    public function batch(array $events): BatchResult
    {
        $events = array_values($events);
        $count = count($events);
        // One call is one request, so its result and its time limit are those
        // of one request. An app with more events calls it again.
        if ($count > self::MAX_BATCH_EVENTS) {
            throw new OrigelloException(
                'batch() takes up to ' . self::MAX_BATCH_EVENTS . " events, not {$count}: send them in several calls",
            );
        }
        if ($count === 0) {
            return new BatchResult(true, null, 0, []);
        }
        $call = $count === 1 ? 'batch(1 event)' : "batch({$count} events)";
        foreach ($events as $index => $event) {
            self::checkBatchEvent($call, $index, $event);
        }

        $answer = $this->deliver('events/batch', $call, fn (): array => [
            'events' => array_map(
                fn (array $e): array => $this->eventBody(
                    $e['event'],
                    $e['fields'] ?? null,
                    $e['userId'] ?? null,
                    $e['anonymousId'] ?? null,
                    $e['time'] ?? null,
                    $e['eventId'] ?? null,
                ),
                $events,
            ),
        ]);
        if (!$answer->ok()) {
            return new BatchResult(false, $answer->error, 0, []);
        }
        return $this->batchResult($call, $count, $answer->body);
    }

    /**
     * Records the purchase, refund or subscription state in a Stripe webhook
     * event, with the user's ID from the metadata origello_user_id and the
     * visitor's from origello_id. Call it for every event that
     * \Stripe\Webhook::constructEvent() returned, after the app's own work:
     * it knows which events report a payment or a change of a subscription,
     * and skips the rest.
     *
     * @param object|array<string, mixed> $event a \Stripe\Event, or the event's JSON as an array
     * @param object $stripe the app's \Stripe\StripeClient, which it asks which payment a refund is for
     *
     * @throws OrigelloException as purchase() does, and when Stripe can't be reached
     */
    public function stripeEvent(object|array $event, object $stripe): Result
    {
        $type = $event instanceof \ArrayAccess || is_array($event) ? ($event['type'] ?? null) : ($event->type ?? null);
        $call = 'stripeEvent(' . (is_string($type) ? $type : '') . ')';
        return $this->sendReported($call, Stripe::report($event, $stripe, $call, fn (string $message) => $this->logError($message)));
    }

    /**
     * Records the purchase, refund or subscription state in a Paddle Billing
     * webhook event, with the user's ID from the custom data origello_user_id
     * and the visitor's from origello_id. Call it for every event, after the
     * app's own work: it knows which events report a payment, a refund or a
     * change of a subscription, and skips the rest. It makes no request to
     * Paddle.
     *
     * @param array<string, mixed> $event the webhook's body as Paddle sent it, json_decode($body, true),
     *                                    after the app checked its Paddle-Signature header
     *
     * @throws OrigelloException as purchase() does, for an event without event_type, and for an
     *                         amount that isn't a whole number
     */
    public function paddleEvent(array $event): Result
    {
        $type = $event['event_type'] ?? null;
        $call = 'paddleEvent(' . (is_string($type) ? $type : '') . ')';
        return $this->sendReported($call, Paddle::report($event, $call));
    }

    /**
     * The user hash that proves a user ID to a project that requires verified
     * identity: hex(HMAC-SHA256(secret, userId)). The secret is the project's
     * identity secret, as its page in Origello shows it. Never send it to a
     * browser: with it, anyone can speak for any user.
     *
     * @throws OrigelloException for a missing or empty secret or user ID
     */
    public static function userHash(?string $secret, string|int|null $userId): string
    {
        // An empty secret would make hashes that never match.
        if ($secret === null || $secret === '') {
            throw new OrigelloException('userHash() needs the identity secret of the project');
        }
        $id = self::idText($userId);
        if ($id === '') {
            throw new OrigelloException('userHash() needs a user ID');
        }
        return hash_hmac('sha256', $id, $secret);
    }

    // --- Test hooks (sdks/SPEC.md, "Test hooks") --------------------------------

    /**
     * Milliseconds since the epoch: the time of an event sent without one,
     * the wait that a Retry-After date asks for, and how long a call has been
     * trying.
     *
     * @internal tests replace it
     */
    protected function now(): float
    {
        return microtime(true) * 1000;
    }

    /**
     * Waits between two tries.
     *
     * @internal tests replace it
     */
    protected function sleep(float $ms): void
    {
        usleep((int) round($ms * 1000));
    }

    /**
     * The time limit of a try, in milliseconds.
     *
     * @internal tests replace it
     */
    protected function tryTimeoutMs(): int
    {
        return self::TRY_TIMEOUT_MS;
    }

    // --- Calls ------------------------------------------------------------------

    /** @param array<string, mixed>|null $fields */
    private function sendEvent(
        string $call,
        string|int $event,
        ?array $fields,
        string|int|null $userId,
        ?string $anonymousId,
        \DateTimeInterface|string|null $time,
        ?string $eventId,
    ): Result {
        $answer = $this->deliver(
            'events',
            $call,
            fn (): array => $this->eventBody($event, $fields, $userId, $anonymousId, $time, $eventId),
        );
        return self::result($answer);
    }

    /** @param array<string, mixed>|null $fields */
    private function sendPurchase(
        string $call,
        mixed $transactionId,
        mixed $amount,
        mixed $currency,
        ?string $subscriptionId = null,
        ?string $product = null,
        ?array $fields = null,
        string|int|null $userId = null,
        ?string $anonymousId = null,
        \DateTimeInterface|string|null $time = null,
        ?string $customerId = null,
        ?string $customerEmail = null,
    ): Result {
        // A free trial is no payment.
        if (self::isZero($amount)) {
            return new Result(true);
        }
        $fields ??= [];
        $fields['transaction_id'] = $transactionId;
        if ($subscriptionId !== null && $subscriptionId !== '') {
            $fields['subscription_id'] = $subscriptionId;
        }
        $fields['amount'] = $amount;
        $fields['currency'] = $currency;
        if ($product !== null && $product !== '') {
            $fields['product'] = $product;
        }
        $fields = self::withCustomer($fields, $customerId, $customerEmail);
        return $this->sendEvent($call, 'purchase', $fields, $userId, $anonymousId, $time, null);
    }

    /** @param array<string, mixed>|null $fields */
    private function sendRefund(
        string $call,
        mixed $refundId,
        mixed $transactionId,
        mixed $amount,
        mixed $currency,
        ?array $fields = null,
        string|int|null $userId = null,
        ?string $anonymousId = null,
        \DateTimeInterface|string|null $time = null,
        ?string $customerId = null,
        ?string $customerEmail = null,
    ): Result {
        if (self::isZero($amount)) {
            return new Result(true);
        }
        $fields ??= [];
        $fields['refund_id'] = $refundId;
        $fields['transaction_id'] = $transactionId;
        $fields['amount'] = $amount;
        $fields['currency'] = $currency;
        $fields = self::withCustomer($fields, $customerId, $customerEmail);
        return $this->sendEvent($call, 'refund', $fields, $userId, $anonymousId, $time, null);
    }

    /**
     * fields with customer_id and customer_email, each unless empty
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function withCustomer(array $fields, ?string $customerId, ?string $customerEmail): array
    {
        if ($customerId !== null && $customerId !== '') {
            $fields['customer_id'] = $customerId;
        }
        if ($customerEmail !== null && $customerEmail !== '') {
            $fields['customer_email'] = $customerEmail;
        }
        return $fields;
    }

    /**
     * Sends what a provider's event reports: the arguments of purchase() or
     * refund(), by their names, or a subscription's state. Null sends nothing.
     *
     * @param array<string, mixed>|Subscription|null $found
     */
    private function sendReported(string $call, array|Subscription|null $found): Result
    {
        if ($found === null) {
            return new Result(true);
        }
        if ($found instanceof Subscription) {
            // A state repeats the whole subscription, so a copy changes nothing.
            return $this->sendEvent($call, 'subscription', $found->fields(), $found->userId, $found->anonymousId, $found->time, null);
        }
        return array_key_exists('refundId', $found) ? $this->sendRefund($call, ...$found) : $this->sendPurchase($call, ...$found);
    }

    /**
     * The body of an event, alone or in a batch
     *
     * @param array<string, mixed>|null $fields
     * @return array<string, mixed>
     */
    private function eventBody(
        string|int $event,
        ?array $fields,
        string|int|null $userId,
        ?string $anonymousId,
        \DateTimeInterface|string|null $time,
        ?string $eventId,
    ): array {
        $body = ['event_id' => $eventId ?? self::uuid()];
        if (is_int($event)) {
            $body['evid'] = $event;
        } else {
            $body['event'] = $event;
        }
        $body['timestamp'] = match (true) {
            $time instanceof \DateTimeInterface => self::timeText($time),
            is_string($time) => $time,
            default => self::nowText($this->now()),
        };
        $fields ??= [];
        $user = self::idText($userId);
        if ($user !== '') {
            $fields['_user_id'] = $user;
        }
        if ($anonymousId !== null && $anonymousId !== '') {
            $fields['_anonymous_id'] = $anonymousId;
        }
        // An object, also when empty or when its keys are digits.
        $body['fields'] = (object) $fields;
        return $body;
    }

    /** What a batch's answer says, which lists the first 20 events that Origello refused */
    private function batchResult(string $call, int $sent, mixed $body): BatchResult
    {
        $count = $body instanceof \stdClass ? ($body->count ?? null) : null;
        $accepted = is_int($count) || is_float($count) ? (int) $count : $sent;
        $rejected = $body instanceof \stdClass && isset($body->rejected) && is_array($body->rejected)
            ? array_values(array_map(self::rejectedEvent(...), $body->rejected))
            : [];
        if ($rejected === []) {
            return new BatchResult(true, null, $accepted, []);
        }
        $first = $rejected[0];
        $refused = max($sent - $accepted, count($rejected));
        $this->logError("[origello] {$call}: Origello refused {$refused}, the first being events[{$first->index}]: {$first->error}");
        return new BatchResult(false, $first->error, $accepted, $rejected);
    }

    private static function rejectedEvent(mixed $item): RejectedEvent
    {
        $value = static fn (string $key): mixed => $item instanceof \stdClass ? ($item->{$key} ?? null) : null;
        $text = static fn (mixed $v): string => is_string($v) ? $v : '';
        $index = $value('index');
        return new RejectedEvent(
            is_int($index) || is_float($index) ? (int) $index : -1,
            $text($value('event')),
            $text($value('error')),
            $text($value('reason')),
        );
    }

    /** Throws for an event of a batch that isn't an array with an event and known keys */
    private static function checkBatchEvent(string $call, int $index, mixed $event): void
    {
        if (!is_array($event)) {
            throw new OrigelloException("{$call} failed: events[{$index}] is " . get_debug_type($event) . ', not an array');
        }
        foreach (array_keys($event) as $key) {
            if (!in_array($key, self::BATCH_KEYS, true)) {
                throw new OrigelloException(
                    "{$call} failed: events[{$index}] has the key \"{$key}\". An event's keys are " . implode(', ', self::BATCH_KEYS),
                );
            }
        }
        if (!isset($event['event']) || !(is_string($event['event']) || is_int($event['event']))) {
            throw new OrigelloException("{$call} failed: events[{$index}] has no event: its event type's name, or its number");
        }
    }

    // --- Requests ---------------------------------------------------------------

    /**
     * Sends a request to Origello, trying again after 429, 5xx or no answer,
     * and returns the answer that Origello took or refused it with.
     *
     * @param callable(): array<string, mixed> $payload builds the body, once
     *
     * @throws OrigelloException for missing options, and when every try failed
     */
    private function deliver(string $route, string $call, callable $payload): Answer
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw new OrigelloException("{$call} failed: the API key is missing. Pass a server key (dk_server_...) as apiKey.");
        }
        $host = $this->host ?? '';
        if (!str_starts_with($host, 'http://') && !str_starts_with($host, 'https://')) {
            throw new OrigelloException(
                $host === ''
                    ? "{$call} failed: the host is missing. Pass Origello's address, such as https://origello.example.com, as host."
                    : "{$call} failed: the host \"{$host}\" doesn't start with http:// or https://",
            );
        }
        $url = rtrim($host, '/') . '/api/v1/' . $route;

        try {
            $body = json_encode($payload(), self::JSON);
        } catch (\JsonException $e) {
            throw new OrigelloException("{$call} failed: its values can't be sent as JSON: {$e->getMessage()}", 0, $e);
        }

        $started = $this->now();
        for ($try = 1; ; $try++) {
            $answer = Http::post($url, $body, $this->apiKey, $this->tryTimeoutMs());
            if (!$answer->retryable() || $try >= self::TRIES || $this->now() - $started > self::WINDOW_MS) {
                break;
            }
            $wait = self::retryAfter($answer->retryAfter, $this->now());
            // Ingest's full write-ahead log asks for 30 s, and a webhook can't
            // wait that long: the provider sends it again later.
            if ($wait !== null && $wait > self::LONGEST_WAIT_MS) {
                break;
            }
            $this->sleep($wait ?? self::FIRST_WAIT_MS * 2 ** ($try - 1) * (0.75 + 0.5 * mt_rand() / mt_getrandmax()));
            if ($this->now() - $started > self::WINDOW_MS) {
                break;
            }
        }

        if ($answer->ok()) {
            return $answer;
        }
        if (!$answer->retryable()) {
            $this->logError("[origello] {$call} was refused: {$answer->error}");
            return $answer;
        }
        throw new OrigelloException("{$call} failed: {$answer->error}");
    }

    /**
     * Milliseconds to wait for a Retry-After value: seconds in digits, or an
     * HTTP date. Null when it is missing or unreadable.
     */
    private static function retryAfter(?string $value, float $now): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^\d+\z/', $value) === 1) {
            // A float, as digits too many for an int are a wait too long anyway.
            return (float) $value * 1000;
        }
        // RFC 9110's three forms of an HTTP date, the first of them preferred.
        // The day's name is skipped: PHP would move the date to match it.
        foreach (['???, d M Y H:i:s \G\M\T', '*, d-M-y H:i:s \G\M\T', '??? M j H:i:s Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
            if ($date === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }
            $ms = (float) $date->format('U') * 1000;
            return max(0.0, $ms - $now);
        }
        return null;
    }

    private static function result(Answer $answer): Result
    {
        return $answer->ok() ? new Result(true) : new Result(false, $answer->error);
    }

    private function logError(string $message): void
    {
        if ($this->logger !== null && is_callable([$this->logger, 'error'])) {
            $this->logger->error($message);
            return;
        }
        error_log($message);
    }

    // --- Values -----------------------------------------------------------------

    /** Whether an amount is zero, such as 0, 0.0, '0' or '0.00' */
    private static function isZero(mixed $amount): bool
    {
        if (is_int($amount) || is_float($amount)) {
            return $amount == 0;
        }
        return is_string($amount) && preg_match(self::ZERO, $amount) === 1;
    }

    /** A user ID as text: '' for none, and a number's digits */
    private static function idText(string|int|null $id): string
    {
        return $id === null ? '' : (string) $id;
    }

    /** A time in UTC, with milliseconds, cut: 2026-12-09T08:00:00.123Z */
    private static function timeText(\DateTimeInterface $time): string
    {
        return \DateTimeImmutable::createFromInterface($time)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /** The clock's time, in milliseconds since the epoch, as timeText() writes it */
    private static function nowText(float $ms): string
    {
        $whole = (int) floor($ms);
        $seconds = intdiv($whole - (($whole % 1000) + 1000) % 1000, 1000);
        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $whole - $seconds * 1000);
    }

    /** A random UUID version 4, in lower case */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
