<?php

declare(strict_types=1);

namespace Origello\Internal;

/**
 * Origello's answer to one try, or that it gave none.
 *
 * @internal
 */
final readonly class Answer
{
    public function __construct(
        /** The HTTP status, or 0 for no answer */
        public int $status,
        /** The body as JSON, with objects as \stdClass, or null */
        public mixed $body,
        /** The Retry-After header, if any */
        public ?string $retryAfter,
        /** Why it failed: Origello's error, or what went wrong on the way there. '' for a 2xx. */
        public string $error,
    ) {
    }

    /** Origello has it */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** No answer, 429 or 5xx: another try may succeed */
    public function retryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
