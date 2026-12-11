<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

/**
 * Signals a listener failure that should be recorded without automatic retries.
 */
final class PermanentFailure extends \RuntimeException
{
}
