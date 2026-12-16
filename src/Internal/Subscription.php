<?php

declare(strict_types=1);

namespace Origello\Internal;

/**
 * A subscription's state, which subscription(), stripeEvent() and
 * paddleEvent() send as the built-in event subscription (sdks/SPEC.md
 * "Subscription states"): what the subscription is from now on.
 *
 * @internal
 */
final readonly class Subscription
{
    /** The keys of the app's user and of the visitor, in Stripe's metadata and Paddle's custom data */
    public const USER_KEY = 'origello_user_id';
    public const VISITOR_KEY = 'origello_id';

    /** The most characters of a cancel_comment */
    private const COMMENT_LENGTH = 500;

    public function __construct(
        /** The provider's ID, the same as the subscriptionId of its purchases */
        public mixed $subscriptionId,
        /** trialing, active, past_due, paused or canceled */
        public string $status,
        /** What one interval costs at list price, before tax, in the currency's smallest unit; text as the app gave it */
        public int|float|string $amount,
        public mixed $currency,
        /** day, week, month or year */
        public mixed $interval,
        public int $intervalCount,
        /** Times are sent in UTC with milliseconds, and text as the app gave it to subscription() */
        public \DateTimeInterface|string|null $periodEnd = null,
        /** The plan's name */
        public ?string $product = null,
        /** Seats or units */
        public ?int $quantity = null,
        public \DateTimeInterface|string|null $startedAt = null,
        public \DateTimeInterface|string|null $trialEnd = null,
        /** When a cancellation that is scheduled takes effect */
        public \DateTimeInterface|string|null $cancelAt = null,
        /** requested, payment_failed or other */
        public ?string $cancelReason = null,
        /** The customer's answer in the provider's cancel form, such as too_expensive */
        public ?string $cancelFeedback = null,
        /** The customer's own words */
        public ?string $cancelComment = null,
        /** The customer at the billing system, which only subscription() sends */
        public ?string $customerId = null,
        public ?string $customerEmail = null,
        public ?string $userId = null,
        public ?string $anonymousId = null,
        /** When the provider made the change; null is the time of the call */
        public \DateTimeInterface|string|null $time = null,
    ) {
    }

    /**
     * The fields of the event subscription, without the empty ones
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        $fields = [
            'subscription_id' => $this->subscriptionId,
            'status' => $this->status,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'interval' => $this->interval,
            'interval_count' => $this->intervalCount,
            'period_end' => self::timeText($this->periodEnd),
            'product' => $this->product,
            'quantity' => $this->quantity,
            'started_at' => self::timeText($this->startedAt),
            'trial_end' => self::timeText($this->trialEnd),
            'cancel_at' => self::timeText($this->cancelAt),
            'cancel_reason' => $this->cancelReason,
            'cancel_feedback' => $this->cancelFeedback,
            'cancel_comment' => $this->cancelComment === null ? null : self::firstCharacters($this->cancelComment, self::COMMENT_LENGTH),
            'customer_id' => $this->customerId,
            'customer_email' => $this->customerEmail,
        ];
        return array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /** Text that isn't empty, else null */
    public static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** A time in UTC, with milliseconds: 2026-12-09T08:00:00.123Z. Text is sent as given. */
    private static function timeText(\DateTimeInterface|string|null $time): ?string
    {
        if (!$time instanceof \DateTimeInterface) {
            return $time;
        }
        return \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * The first n Unicode code points of text, so that a character is never
     * cut in two. Text that isn't UTF-8, which JSON can't hold, is cut by
     * bytes.
     */
    private static function firstCharacters(string $text, int $n): string
    {
        return preg_match('/\A.{0,' . $n . '}/su', $text, $match) === 1 ? $match[0] : substr($text, 0, $n);
    }
}
