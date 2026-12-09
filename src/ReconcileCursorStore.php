<?php
namespace RecordToko;

/**
 * Where a daily reconciliation keeps its place between portions (0.7.6).
 *
 * A big shop's run does not fit in one background job, so it is done in
 * portions of bounded time and memory (see ReconcileRunner::carryOn()):
 *
 *   - the cursor: the run's place, small (the page to read next, the running
 *     totals, the listing ids the inventory returned so far). Plain data
 *     only. Keys other code may read: 'user' (the Discogs account it reads),
 *     'started' (Unix time the run began), 'phase', 'page' and 'pages'.
 *   - parts: what a page leaves for the end of the run (the follow-up and
 *     the new listings), one part per page, so no portion ever holds the
 *     whole inventory.
 *
 * storeCursor( null ) ends the run and forgets its parts too.
 */
interface ReconcileCursorStore {
    /** The run in progress, or null when there is none. */
    public function cursor(): ?array;

    /** Keeps the run's place; null ends the run and drops its parts. */
    public function storeCursor( ?array $cursor ): void;

    /** One part of the run in progress; an empty array when there is none. */
    public function part( int $n ): array;

    public function storePart( int $n, array $part ): void;
}
