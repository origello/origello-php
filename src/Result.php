<?php

declare(strict_types=1);

namespace Origello;

/**
 * Whether Origello has what a call sent. When ok is false, error says why
 * Origello refused it: sending it again would get the same answer.
 */
readonly class Result
{
    public function __construct(
        /** True when Origello has it, or when nothing had to be sent */
        public bool $ok,
        /** Why Origello refused it, when ok is false */
        public ?string $error = null,
    ) {
    }
}
