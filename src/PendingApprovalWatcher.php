<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Reports each treasury proposal waiting on this identity once, as it appears.
 * Returned by Client::watchPendingApprovals.
 *
 * PHP has no event loop, so where the reference schedules its polls with a
 * timer, this watcher is DRIVEN: `run()` is the blocking loop (use it in a
 * worker or a CLI process), `poll()` is one pass for a caller that owns its
 * own scheduler (a cron job, a framework's scheduled task - keep the watcher
 * between calls and it still reports each id once), and `stop()` ends `run()`
 * (from a callback, or a signal handler).
 *
 * The algorithm is the reference's (the TypeScript SDK's watchPendingApprovals):
 *
 *  1. `intervalMs` defaults to 15000. The set of seen proposal ids starts empty.
 *  2. The first poll runs IMMEDIATELY when `run()` starts, not after one interval.
 *  3. A poll lists the pending approvals and, for each in the order returned:
 *     stop if stopped; skip if its `id` was seen; else remember it and call
 *     `onPending`. An id is reported at most once per watcher, even if it
 *     disappears and comes back.
 *  4. Any error from the poll (or thrown by `onPending`) goes to `onError`
 *     if given, else is swallowed. It never ends the watcher.
 *  5. The next poll is scheduled only after this one finishes, so a slow
 *     read never stacks polls.
 *  6. `stop()` ends the loop and cancels the wait. A poll already in flight
 *     finishes but reports nothing further.
 */
final class PendingApprovalWatcher
{
    /** @var array<string, true> */
    private array $seen = [];

    private bool $stopped = false;

    /** @var callable(int): void */
    private $sleep;

    /**
     * @param callable(): list<PendingApproval> $list
     * @param callable(PendingApproval): void $onPending
     * @param callable(\Throwable): void|null $onError
     * @param callable(int): void|null $sleep replaces the wait between polls (tests); it is called with the milliseconds to wait
     */
    public function __construct(
        private $list,
        private $onPending,
        private readonly int $intervalMs = 15000,
        private $onError = null,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $ms): void {
            // In short slices, so stop() (from a signal handler, say) takes
            // effect inside the wait rather than after it.
            $until = microtime(true) + $ms / 1000;
            while (microtime(true) < $until) {
                usleep((int) min(50_000, max(0, ($until - microtime(true)) * 1_000_000)));
            }
        };
    }

    /** One pass: list the pending approvals and report the ones not yet seen. Errors go to `onError`. */
    public function poll(): void
    {
        try {
            foreach (($this->list)() as $approval) {
                if ($this->stopped) {
                    return;
                }
                if (isset($this->seen[$approval->id])) {
                    continue;
                }
                $this->seen[$approval->id] = true;
                ($this->onPending)($approval);
            }
        } catch (\Throwable $error) {
            if ($this->onError !== null && !$this->stopped) {
                try {
                    ($this->onError)($error);
                } catch (\Throwable) {
                    // An error handler that throws must not end the watcher either.
                }
            }
        }
    }

    /** Polls now, then after every interval, until stop(). Blocks. */
    public function run(): void
    {
        while (!$this->stopped) {
            $this->poll();
            if ($this->stopped) {
                return;
            }
            ($this->sleep)(max(0, $this->intervalMs));
        }
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    public function isStopped(): bool
    {
        return $this->stopped;
    }
}
