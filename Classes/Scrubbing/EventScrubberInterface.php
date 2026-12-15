<?php
declare(strict_types=1);

namespace Flownative\Sentry\Scrubbing;

/*
 * This file is part of the Flownative.Sentry package.
 *
 * (c) Robert Lemke, Flownative GmbH - www.flownative.com
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Sentry\Event;
use Sentry\EventHint;

/**
 * Removes or redacts data from an event before it is sent to Sentry.
 *
 * Scrubbers are registered under Flownative.Sentry.scrubbers. They run in
 * their configured order for error events, transactions and check-ins,
 * after the capture excludes and after redaction.types.
 *
 * An implementation
 *
 * - is created once per client as `new $className($options)`, with the
 *   "options" array of its registration, or an empty array;
 * - may change the given event and return it, return another event, or
 *   return null to discard the event, which ends the chain;
 * - may throw: the event is then discarded, and an event built from scratch
 *   reports which scrubber failed;
 * - keeps no state between events, as one instance scrubs every event of
 *   the process;
 * - copies nothing from the hint into the event: the hint can hold the
 *   original throwable with all its data.
 *
 * @api
 */
interface EventScrubberInterface
{
    public function scrub(Event $event, ?EventHint $hint): ?Event;
}
