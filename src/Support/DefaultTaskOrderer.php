<?php

namespace Sgrjr\Dispatch\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Sgrjr\Dispatch\Contracts\TaskOrderer;
use Sgrjr\Dispatch\Models\Task;

/**
 * The package's own order, unchanged from before the seam existed.
 *
 * - `next`/`claim`: actionable first, then the configured priority rank, then
 *   the hand-set position, then id. Task::prioritySql() reads the configured
 *   vocabulary, so a custom priority list is honored.
 * - `queue`: priority rank, position, id. No status term: a flat list.
 * - A pick is steered through the active Focuses, highest rank first. A focus
 *   whose matches are all absent (or, under FOR UPDATE SKIP LOCKED, all
 *   locked) yields nothing and the pick falls through to the next focus, then
 *   to the plain order. Steering never blocks and never starves.
 */
class DefaultTaskOrderer implements TaskOrderer
{
    public function forNext(Builder $query): Builder
    {
        return $query
            ->orderByRaw(Task::actionableFirstSql())
            ->orderByRaw(Task::prioritySql())
            ->orderBy('position')
            ->orderBy('id');
    }

    public function forQueue(Builder $query): Builder
    {
        return $query
            ->orderByRaw(Task::prioritySql())
            ->orderBy('position')
            ->orderBy('id');
    }

    public function pick(bool $steer, Closure $candidates): ?Task
    {
        if ($steer) {
            /** @var class-string $focusModel */
            $focusModel = config('dispatch.models.focus', \Sgrjr\Dispatch\Models\Focus::class);

            foreach ($focusModel::query()->active()->ranked()->get() as $focus) {
                $task = $focus->applyTo($candidates())->first();
                if ($task !== null) {
                    return $task;
                }
            }
        }

        return $candidates()->first();
    }
}
