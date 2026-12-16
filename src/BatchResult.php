<?php

declare(strict_types=1);

namespace Origello;

/**
 * What Origello did with a batch: it stores the valid events and refuses the
 * others. ok is true when it refused none. error is then the first refused
 * event's error, or Origello's error when it refused the whole request.
 */
readonly class BatchResult extends Result
{
    /**
     * @param list<RejectedEvent> $rejected
     */
    public function __construct(
        bool $ok,
        ?string $error,
        /** How many events Origello stored */
        public int $accepted,
        /** The events Origello refused, up to the first 20 */
        public array $rejected,
    ) {
        parent::__construct($ok, $error);
    }
}
