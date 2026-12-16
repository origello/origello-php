<?php

declare(strict_types=1);

namespace Origello;

/** An event of a batch that Origello refused */
readonly class RejectedEvent
{
    public function __construct(
        /** Its place in the list passed to batch(), from 0 */
        public int $index,
        /** Its event type's name, or '' when Origello named none */
        public string $event,
        /** Why Origello refused it */
        public string $error,
        /** Origello's code for the error, such as unknown_event_type, or '' */
        public string $reason,
    ) {
    }
}
