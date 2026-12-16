<?php

declare(strict_types=1);

namespace Origello\Internal;

use Origello\OrigelloException;

/**
 * Finds the purchase, refund or subscription state in a Stripe webhook
 * event. It reads Stripe's objects through ArrayAccess, as
 * \Stripe\StripeObject has it, or as arrays, so that the package doesn't
 * depend on stripe/stripe-php.
 *
 * @internal
 */
final class Stripe
{
    // From version 2025-03-31.basil of Stripe's API an invoice names its
    // subscription elsewhere, and a payment no longer names its invoice.
    // Events come in the version of the webhook, so both kinds of invoices
    // are read. The requests ask for a version, whatever the app uses.
    private const BASIL = '2025-03-31.basil';
    private const BEFORE_BASIL = '2024-06-20';

    // The currencies whose smallest unit in Stripe isn't that of ISO 4217:
    // Stripe counts ISK and UGX in hundredths, and MGA in whole units.
    private const HUNDREDTHS = ['isk', 'ugx'];
    private const WHOLE = ['mga'];

    /** Stripe's statuses that are states. incomplete and incomplete_expired await a first payment, and send nothing. */
    private const STATUSES = [
        'trialing' => 'trialing',
        'active' => 'active',
        'past_due' => 'past_due',
        'unpaid' => 'past_due',
        'paused' => 'paused',
        'canceled' => 'canceled',
    ];

    /** Stripe's events that carry a subscription that changed */
    private const SUBSCRIPTION_EVENTS = [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'customer.subscription.paused',
        'customer.subscription.resumed',
    ];

    /**
     * The purchase, refund or subscription state that an event reports, or
     * null for any other event. Every payment has one event that reports it,
     * whatever else Stripe sends: a subscription's are its paid invoices,
     * also the first, and a one-time payment's is its checkout. Every change
     * of a subscription has one too.
     *
     * @param callable(string): void $log
     * @return array<string, mixed>|Subscription|null the arguments of purchase() or refund(), with 'refundId' for a refund, or a state
     *
     * @throws OrigelloException when Stripe can't say which payment a refund is for, and would answer later
     */
    public static function report(mixed $event, object $stripe, string $call, callable $log): array|Subscription|null
    {
        $object = self::get(self::get($event, 'data'), 'object');
        $time = self::timeOf(self::get($event, 'created'));
        $type = self::get($event, 'type');

        if (in_array($type, self::SUBSCRIPTION_EVENTS, true)) {
            return self::state($object, $time);
        }
        switch ($type) {
            // Stripe sends both for most invoices. They have the same ID, so it counts once.
            case 'invoice.paid':
            case 'invoice.payment_succeeded':
                $subscription = self::subscriptionOf($object);
                if ($subscription === null) {
                    return null;
                }
                return [
                    'transactionId' => self::get($object, 'id'),
                    'subscriptionId' => $subscription['id'],
                    ...self::money(self::get($object, 'amount_paid'), self::get($object, 'currency')),
                    ...self::who($subscription['metadata']),
                    'time' => $time,
                ];

            // The second is for payments that take days, whose checkout completes unpaid.
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                $payment = self::idOf(self::get($object, 'payment_intent'));
                if (self::get($object, 'mode') !== 'payment' || self::get($object, 'payment_status') !== 'paid' || $payment === null) {
                    return null;
                }
                return [
                    'transactionId' => $payment,
                    ...self::money(self::get($object, 'amount_total'), self::get($object, 'currency')),
                    ...self::who(self::get($object, 'metadata')),
                    'time' => $time,
                ];

            // A refund succeeds when it is created, or with a later update.
            case 'refund.created':
            case 'refund.updated':
            case 'charge.refund.updated':
                $payment = self::idOf(self::get($object, 'payment_intent'));
                if (self::get($object, 'status') !== 'succeeded' || $payment === null) {
                    return null;
                }
                $refund = self::text(self::get($object, 'id'));
                return [
                    'refundId' => $refund,
                    'transactionId' => self::transactionOf($payment, $refund, $stripe, $call, $log),
                    ...self::money(self::get($object, 'amount'), self::get($object, 'currency')),
                    'time' => $time,
                ];
        }
        return null;
    }

    /**
     * The state of a subscription, or null for one that no payment started
     * yet. Its amount is the list price of its plan: the licensed items with
     * the interval of the first, each price times its quantity. Usage is
     * billed afterwards, so metered items add nothing, as in Stripe's own MRR.
     */
    private static function state(mixed $subscription, ?\DateTimeImmutable $time): ?Subscription
    {
        $status = self::get($subscription, 'status');
        $status = is_string($status) ? (self::STATUSES[$status] ?? null) : null;
        $data = self::get(self::get($subscription, 'items'), 'data');
        $items = array_values(array_filter(
            is_array($data) ? $data : [],
            static fn (mixed $item): bool => self::recurring($item) !== null,
        ));
        $licensed = array_values(array_filter(
            $items,
            static fn (mixed $item): bool => self::get(self::recurring($item), 'usage_type') !== 'metered',
        ));
        $base = $licensed[0] ?? $items[0] ?? null;
        if ($status === null || $base === null) {
            return null;
        }

        $interval = self::get(self::recurring($base), 'interval');
        $intervalCount = self::intervalCount($base);
        $plan = array_filter(
            $licensed,
            static fn (mixed $item): bool => self::get(self::recurring($item), 'interval') === $interval
                && self::intervalCount($item) === $intervalCount,
        );
        $listPrice = 0;
        $quantity = 0;
        foreach ($plan as $item) {
            $unit = self::get(self::get($item, 'price'), 'unit_amount');
            $listPrice += (is_int($unit) ? $unit : 0) * self::quantity($item);
            $quantity += self::quantity($item);
        }
        $periodEnd = self::timeOf(self::get($base, 'current_period_end') ?? self::get($subscription, 'current_period_end'));
        $cancelAt = self::timeOf(self::get($subscription, 'cancel_at'))
            ?? (self::get($subscription, 'cancel_at_period_end') === true ? $periodEnd : null);
        $details = self::get($subscription, 'cancellation_details');
        $money = self::money($listPrice, self::get($subscription, 'currency'));
        $who = self::who(self::get($subscription, 'metadata'));

        return new Subscription(
            subscriptionId: self::get($subscription, 'id'),
            status: $status,
            amount: $money['amount'],
            currency: $money['currency'],
            interval: $interval,
            intervalCount: $intervalCount,
            periodEnd: $periodEnd,
            product: self::productOf($base),
            quantity: $plan === [] ? null : $quantity,
            startedAt: self::timeOf(self::get($subscription, 'start_date')),
            trialEnd: self::timeOf(self::get($subscription, 'trial_end')),
            cancelAt: $status === 'canceled' ? null : $cancelAt,
            cancelReason: self::reasonOf(self::get($details, 'reason')),
            cancelFeedback: Subscription::text(self::get($details, 'feedback')),
            cancelComment: Subscription::text(self::get($details, 'comment')),
            userId: $who['userId'],
            anonymousId: $who['anonymousId'],
            time: $time,
        );
    }

    /** The recurring of an item's price, or null for an item that isn't */
    private static function recurring(mixed $item): mixed
    {
        $recurring = self::get(self::get($item, 'price'), 'recurring');
        return is_array($recurring) || is_object($recurring) ? $recurring : null;
    }

    /** How many intervals one period of an item has, 1 when missing */
    private static function intervalCount(mixed $item): int
    {
        $count = self::get(self::recurring($item), 'interval_count');
        return is_int($count) ? $count : 1;
    }

    /** An item's quantity, 1 when missing */
    private static function quantity(mixed $item): int
    {
        $quantity = self::get($item, 'quantity');
        return is_int($quantity) ? $quantity : 1;
    }

    /** The plan's name: the product's when the app expanded it, else the price's nickname, else the product's ID */
    private static function productOf(mixed $item): ?string
    {
        $price = self::get($item, 'price');
        $product = self::get($price, 'product');
        return (is_string($product) ? null : Subscription::text(self::get($product, 'name')))
            ?? Subscription::text(self::get($price, 'nickname'))
            ?? self::idOf($product);
    }

    private static function reasonOf(mixed $reason): ?string
    {
        if (!is_string($reason) || $reason === '') {
            return null;
        }
        if ($reason === 'cancellation_requested') {
            return 'requested';
        }
        return $reason === 'payment_failed' ? 'payment_failed' : 'other';
    }

    /** A time in seconds since the epoch, or null */
    private static function timeOf(mixed $seconds): ?\DateTimeImmutable
    {
        return is_int($seconds) || is_float($seconds) ? new \DateTimeImmutable('@' . (int) $seconds) : null;
    }

    /**
     * The app's user and the visitor, from the metadata of a checkout or a
     * subscription
     *
     * @return array{userId: ?string, anonymousId: ?string}
     */
    private static function who(mixed $metadata): array
    {
        return [
            'userId' => Subscription::text(self::get($metadata, Subscription::USER_KEY)),
            'anonymousId' => Subscription::text(self::get($metadata, Subscription::VISITOR_KEY)),
        ];
    }

    /**
     * The transactionId of a payment's purchase: its invoice if that is a
     * subscription's, else the payment itself.
     *
     * @param callable(string): void $log
     */
    private static function transactionOf(string $payment, string $refund, object $stripe, string $call, callable $log): string
    {
        $invoice = null;
        try {
            // stripe-php has invoice payments from version 17. Before, asking
            // the client for them triggers a notice.
            if (class_exists('Stripe\Service\InvoicePaymentService')) {
                $payments = $stripe->invoicePayments->all(
                    ['payment' => ['type' => 'payment_intent', 'payment_intent' => $payment], 'expand' => ['data.invoice']],
                    self::options(self::BASIL),
                );
                $first = self::get($payments, 'data')[0] ?? null;
                $invoice = self::get($first, 'invoice');
            } else {
                $found = $stripe->paymentIntents->retrieve($payment, ['expand' => ['invoice']], self::options(self::BEFORE_BASIL));
                $invoice = self::get($found, 'invoice');
            }
        } catch (\Exception $e) {
            $status = method_exists($e, 'getHttpStatus') ? (int) $e->getHttpStatus() : 0;
            if ($status < 400 || $status >= 500 || $status === 409 || $status === 429) {
                // Stripe sends the webhook again later.
                throw new OrigelloException("{$call} failed: Stripe didn't say which payment {$refund} is for: {$e->getMessage()}", 0, $e);
            }
            // Stripe would refuse it again, for example because the app's key
            // may not read invoices. The refund still counts, but for no source.
            $log("[origello] {$refund} counts for an unknown source, as Stripe refused to say which payment it is for: {$e->getMessage()}");
        }
        if ((is_array($invoice) || is_object($invoice)) && self::subscriptionOf($invoice) !== null) {
            return self::text(self::get($invoice, 'id'));
        }
        return $payment;
    }

    /**
     * The options of the request to Stripe: the API version it is read in,
     * and no retries of stripe-php's own, from version 17, which takes them
     * per request. stripe-php has no timeout per request.
     *
     * @return array<string, mixed>
     */
    private static function options(string $version): array
    {
        $options = ['stripe_version' => $version];
        if (property_exists('Stripe\Util\RequestOptions', 'maxNetworkRetries')) {
            $options['max_network_retries'] = 0;
        }
        return $options;
    }

    /**
     * The subscription that an invoice is for, or null for any other invoice
     *
     * @return array{id: string, metadata: mixed}|null
     */
    private static function subscriptionOf(mixed $invoice): ?array
    {
        $details = self::get(self::get($invoice, 'parent'), 'subscription_details');
        $id = self::idOf(self::get($details, 'subscription') ?? self::get($invoice, 'subscription'));
        if ($id === null) {
            return null;
        }
        return ['id' => $id, 'metadata' => self::get($details ?? self::get($invoice, 'subscription_details'), 'metadata')];
    }

    /**
     * An amount in the ISO 4217 unit of its currency, with halves rounded up
     *
     * @return array{amount: mixed, currency: mixed}
     */
    private static function money(mixed $amount, mixed $currency): array
    {
        $code = is_string($currency) ? strtolower($currency) : '';
        if (in_array($code, self::HUNDREDTHS, true)) {
            if (is_int($amount)) {
                $amount = intdiv($amount + 50, 100);
            } elseif (is_float($amount)) {
                $amount = (int) floor($amount / 100 + 0.5);
            }
        } elseif (in_array($code, self::WHOLE, true) && (is_int($amount) || is_float($amount))) {
            $amount *= 100;
        }
        return ['amount' => $amount, 'currency' => $currency];
    }

    /** The ID of an object, which Stripe sends whole if the app asked for that */
    private static function idOf(mixed $reference): ?string
    {
        $id = is_string($reference) ? $reference : self::get($reference, 'id');
        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** The value of a key of a Stripe object, an array or another object, or null */
    private static function get(mixed $value, string $key): mixed
    {
        if (is_array($value)) {
            return $value[$key] ?? null;
        }
        if ($value instanceof \ArrayAccess) {
            return $value->offsetExists($key) ? $value[$key] : null;
        }
        if (is_object($value)) {
            return $value->{$key} ?? null;
        }
        return null;
    }
}
