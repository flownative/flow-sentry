<?php
declare(strict_types=1);

namespace Flownative\Sentry;

/*
 * This file is part of the Flownative.Sentry package.
 *
 * (c) Robert Lemke, Flownative GmbH - www.flownative.com
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Throwable;
use WeakMap;

/**
 * Remembers the throwables whose events passed before_send in this process,
 * each with its whole getPrevious() chain, as an event carries that chain.
 *
 * Backed by a WeakMap, so an entry goes with its throwable; a retried job
 * throws new throwables, which are captured again.
 */
final class CaptureLedger
{
    private WeakMap $capturedThrowables;

    /**
     * @param bool $matchWrappers whether a throwable also counts as captured if a captured one is in its getPrevious() chain
     */
    public function __construct(
        private readonly bool $matchWrappers
    ) {
        $this->capturedThrowables = new WeakMap();
    }

    public function hasBeenCaptured(Throwable $throwable): bool
    {
        if (!$this->matchWrappers) {
            return isset($this->capturedThrowables[$throwable]);
        }
        foreach (self::chainOf($throwable) as $current) {
            if (isset($this->capturedThrowables[$current])) {
                return true;
            }
        }
        return false;
    }

    public function remember(Throwable $throwable): void
    {
        foreach (self::chainOf($throwable) as $current) {
            $this->capturedThrowables[$current] = true;
        }
    }

    /**
     * @return iterable<Throwable>
     */
    private static function chainOf(Throwable $throwable): iterable
    {
        $seenObjectIds = [];
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            $objectId = spl_object_id($current);
            if (isset($seenObjectIds[$objectId])) {
                return;
            }
            $seenObjectIds[$objectId] = true;
            yield $current;
        }
    }
}
