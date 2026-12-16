<?php

declare(strict_types=1);

namespace Origello\Internal;

use Origello\OrigelloException;

/**
 * Finds the purchase, refund or subscription state in a Paddle Billing
 * webhook event, as API version 1 sends it (sdks/SPEC.md "paddle_event").
 * It reads the body as json_decode($body, true) has it, so that the package
 * doesn't depend on Paddle's SDK, and makes no request to Paddle.
 *
 * @internal
 */
final class Paddle
{
    private const STATUSES = ['trialing', 'active', 'past_due', 'paused', 'canceled'];

    /** Paddle's events that carry a subscription that changed */
    private const SUBSCRIPTION_EVENTS = [
        'subscription.created',
        'subscription.updated',
        'subscription.activated',
        'subscription.trialing',
        'subscription.past_due',
        'subscription.paused',
        'subscription.resumed',
        'subscription.canceled',
        'subscription.imported',
    ];

    // RFC 3339, as Paddle writes its times: 2026-12-10T08:59:58.123456Z
    private const RFC3339 = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d+))?(Z|[+-](\d{2}):(\d{2}))\z/';

    // Whole numbers that a float holds exactly, as a user ID in custom data
    private const EXACT = 2 ** 53 - 1;

    /**
     * The purchase, refund or subscription state that an event reports, or
     * null for any other event
     *
     * @param array<string, mixed> $event
     * @return array<string, mixed>|Subscription|null the arguments of purchase() or refund(), with 'refundId' for a refund, or a state
     *
     * @throws OrigelloException for an event without event_type, and an amount that isn't a whole number
     */
    public static function report(array $event, string $call): array|Subscription|null
    {
        $type = $event['event_type'] ?? null;
        if (!is_string($type)) {
            throw new OrigelloException(
                "{$call} failed: it takes the webhook's body as Paddle sent it, json_decode(\$body, true), after the signature check. "
                . 'This one has no event_type.',
            );
        }
        $data = $event['data'] ?? null;
        $time = self::timeOf($event['occurred_at'] ?? null);

        if (in_array($type, self::SUBSCRIPTION_EVENTS, true)) {
            return self::state($data, $time, $call);
        }
        switch ($type) {
            // A subscription's first payment, each renewal, and one-time payments
            case 'transaction.completed':
                return [
                    'transactionId' => self::get($data, 'id'),
                    'subscriptionId' => Subscription::text(self::get($data, 'subscription_id')),
                    'amount' => self::amountOf(self::get(self::get(self::get($data, 'details'), 'totals'), 'grand_total'), $call),
                    'currency' => self::get($data, 'currency_code'),
                    ...self::who(self::get($data, 'custom_data')),
                    'time' => $time,
                ];

            // Most refunds wait for Paddle's approval, and some are approved at once.
            case 'adjustment.created':
            case 'adjustment.updated':
                $transaction = Subscription::text(self::get($data, 'transaction_id'));
                if (self::get($data, 'action') !== 'refund' || self::get($data, 'status') !== 'approved' || $transaction === null) {
                    return null;
                }
                return [
                    'refundId' => self::get($data, 'id'),
                    'transactionId' => $transaction,
                    'amount' => self::amountOf(self::get(self::get($data, 'totals'), 'total'), $call),
                    'currency' => self::get($data, 'currency_code'),
                    'time' => $time,
                ];
        }
        return null;
    }

    /**
     * The state of a subscription, or null for a status that isn't Origello's.
     * Its amount is the list price of its recurring items, in the
     * subscription's currency, each times its quantity.
     */
    private static function state(mixed $subscription, ?\DateTimeImmutable $time, string $call): ?Subscription
    {
        $status = self::get($subscription, 'status');
        $cycle = self::get($subscription, 'billing_cycle');
        $interval = Subscription::text(self::get($cycle, 'interval'));
        if (!in_array($status, self::STATUSES, true) || $interval === null) {
            return null;
        }
        $currency = self::get($subscription, 'currency_code');
        $items = self::get($subscription, 'items');
        $all = is_array($items) ? array_values($items) : [];
        // A one-time charge on a subscription isn't part of its price.
        $plan = array_values(array_filter($all, static fn (mixed $item): bool => self::get($item, 'recurring') !== false));

        $amount = 0;
        $quantity = 0;
        foreach ($plan as $item) {
            $amount += self::unitPrice(self::get($item, 'price'), $currency, $call) * self::quantity($item);
            $quantity += self::quantity($item);
        }
        $first = $plan[0] ?? null;
        $product = $first === null ? null : (
            Subscription::text(self::get(self::get($first, 'product'), 'name'))
            ?? Subscription::text(self::get(self::get($first, 'price'), 'name'))
            ?? Subscription::text(self::get(self::get($first, 'price'), 'product_id'))
        );
        $trialing = array_values(array_filter($all, static fn (mixed $item): bool => self::get($item, 'status') === 'trialing'));
        $scheduled = self::get($subscription, 'scheduled_change');
        $frequency = self::get($cycle, 'frequency');
        $who = self::who(self::get($subscription, 'custom_data'));

        return new Subscription(
            subscriptionId: self::get($subscription, 'id'),
            status: $status,
            amount: $amount,
            currency: $currency,
            interval: $interval,
            intervalCount: is_int($frequency) ? $frequency : 1,
            periodEnd: self::timeOf(self::get(self::get($subscription, 'current_billing_period'), 'ends_at')),
            product: $product,
            quantity: $plan === [] ? null : $quantity,
            startedAt: self::timeOf(self::get($subscription, 'started_at')),
            trialEnd: self::timeOf(self::get(self::get($trialing[0] ?? null, 'trial_dates'), 'ends_at')),
            cancelAt: $status !== 'canceled' && self::get($scheduled, 'action') === 'cancel'
                ? self::timeOf(self::get($scheduled, 'effective_at'))
                : null,
            userId: $who['userId'],
            anonymousId: $who['anonymousId'],
            time: $time,
        );
    }

    /**
     * The price of one unit in currency: the price's own, or else its
     * override in that currency. Without either, 0: Paddle converted the
     * price at checkout, and the subscription doesn't say to what.
     */
    private static function unitPrice(mixed $price, mixed $currency, string $call): int
    {
        $unit = self::get($price, 'unit_price');
        if (self::get($unit, 'currency_code') === $currency) {
            return self::amountOf(self::get($unit, 'amount'), $call);
        }
        $overrides = self::get($price, 'unit_price_overrides');
        foreach (is_array($overrides) ? $overrides : [] as $override) {
            $unit = self::get($override, 'unit_price');
            if (self::get($unit, 'currency_code') === $currency) {
                return self::amountOf(self::get($unit, 'amount'), $call);
            }
        }
        return 0;
    }

    /** An item's quantity, 1 when missing */
    private static function quantity(mixed $item): int
    {
        $quantity = self::get($item, 'quantity');
        return is_int($quantity) ? $quantity : 1;
    }

    /**
     * An amount, which Paddle sends as text, as a number. Missing is 0.
     *
     * @throws OrigelloException for one that isn't a whole number
     */
    private static function amountOf(mixed $amount, string $call): int
    {
        if ($amount === null || is_int($amount)) {
            return $amount ?? 0;
        }
        if (is_string($amount) && preg_match('/^-?\d+\z/', $amount) === 1) {
            // Digits too many for an int would make a float.
            $number = $amount + 0;
            if (is_int($number)) {
                return $number;
            }
        }
        $shown = json_encode($amount, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        throw new OrigelloException("{$call} failed: Paddle's amount {$shown} isn't a whole number");
    }

    /**
     * The app's user and the visitor, from custom data, which can hold any
     * JSON: a user ID that is a whole number is sent as its digits.
     *
     * @return array{userId: ?string, anonymousId: ?string}
     */
    private static function who(mixed $custom): array
    {
        $user = self::get($custom, Subscription::USER_KEY);
        if (is_int($user) || (is_float($user) && floor($user) === $user && abs($user) <= self::EXACT)) {
            $user = sprintf('%d', $user);
        }
        return [
            'userId' => Subscription::text($user),
            'anonymousId' => Subscription::text(self::get($custom, Subscription::VISITOR_KEY)),
        ];
    }

    /**
     * One of Paddle's times, such as 2026-12-10T08:59:58.123456Z, with its
     * milliseconds cut, or null if it isn't RFC 3339. PHP's own parsing
     * would take more than RFC 3339 does, and move on from a 31 June.
     */
    private static function timeOf(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match(self::RFC3339, $value, $m) !== 1) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute, $second] = $m;
        $fraction = $m[7] ?? '';
        $zone = $m[8];
        $valid = checkdate((int) $month, (int) $day, (int) $year)
            && (int) $hour <= 23 && (int) $minute <= 59 && (int) $second <= 59
            && (int) ($m[9] ?? 0) <= 23 && (int) ($m[10] ?? 0) <= 59;
        if (!$valid) {
            return null;
        }
        $milliseconds = substr(str_pad($fraction, 3, '0'), 0, 3);
        $time = \DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.vP',
            "{$year}-{$month}-{$day}T{$hour}:{$minute}:{$second}.{$milliseconds}" . ($zone === 'Z' ? '+00:00' : $zone),
        );
        return $time === false ? null : $time;
    }

    /** The value of a key of an array, or null */
    private static function get(mixed $value, string $key): mixed
    {
        return is_array($value) ? $value[$key] ?? null : null;
    }
}
