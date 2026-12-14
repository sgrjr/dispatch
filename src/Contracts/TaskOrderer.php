<?php

namespace Sgrjr\Dispatch\Contracts;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Sgrjr\Dispatch\Models\Task;

/**
 * The ordering seam: which task comes first. `next`, `claim`, `queue` and the
 * agent API all read the order from the bound orderer (through
 * {@see \Sgrjr\Dispatch\Services\DispatchTaskService}), so a host that binds
 * its own (`dispatch.contracts.orderer`) changes the order everywhere at once
 * and the CLI and the API can never disagree.
 *
 * An orderer ORDERS and PICKS. It never filters: which tasks are candidates
 * (status, lane, start date, type, label, visibility) is decided before the
 * builder reaches it, and an orderer that adds a `where` breaks the "an empty
 * `next` means nothing in your lane" promise. Two things stay outside it:
 *
 * - A task handed to the agent holder is served first on `next`/`claim`. That
 *   is a serving guarantee, so the service adds it before calling the orderer.
 * - The human list and board views sort by the column the person picked.
 *
 * The builders handed in may be row-locked (`claim`): add ORDER BY terms only,
 * with no eager loads and no joins that widen the lock.
 *
 * The default, {@see \Sgrjr\Dispatch\Support\DefaultTaskOrderer}, is the
 * package's own order: priority, position, id, with Focus steering on a pick.
 */
interface TaskOrderer
{
    /**
     * Order the candidates of a single pick (`next`, `claim`). The first row
     * of the result is the task offered.
     */
    public function forNext(Builder $query): Builder;

    /**
     * Order the full list (`queue`).
     */
    public function forQueue(Builder $query): Builder;

    /**
     * Take the one task of a pick. `$candidates` returns a FRESH, already
     * ordered (and, for `claim`, row-locked) builder on every call; a builder
     * is used up once `first()` runs. `$steer` is false when the caller asked
     * for the plain order (`--no-focus`, or a task claimed by its code).
     *
     * An orderer with no steering of its own returns `$candidates()->first()`.
     */
    public function pick(bool $steer, Closure $candidates): ?Task;
}
