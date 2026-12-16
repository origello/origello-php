<?php

declare(strict_types=1);

namespace Origello;

/**
 * Thrown when a call can't do its work: a missing key or a wrong host, a
 * batch of more than 100 events, Origello or Stripe out of reach after every
 * try, a Paddle event without event_type or with an amount that isn't a
 * whole number, or userHash() without a secret or a user ID. The message
 * names the call and never holds the API key. In a webhook, let it through,
 * so that the provider sends the webhook again.
 */
class OrigelloException extends \RuntimeException
{
}
