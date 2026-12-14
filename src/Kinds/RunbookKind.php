<?php

namespace Sgrjr\Dispatch\Kinds;

use Illuminate\Contracts\Auth\Authenticatable;
use Sgrjr\Dispatch\Contracts\DispatchGate;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Services\Runbooks;
use Sgrjr\Dispatch\Services\TaskActions;
use Sgrjr\Dispatch\Support\TaskAction;

/**
 * "Runbook" (v0.13.0): a task an agent files so a human can check its work
 * step by step instead of reading a prose "owner check" on a `verifying` task.
 *
 * - Actions: Pass, Fail and Skip, each asking WHICH step (the ones still open
 *   that this viewer may record) and a note (required for Fail). Offered to
 *   STAFF, and to an agent (a null viewer) for the steps that allow one, only
 *   while the runbook is open and has open steps. All three are `agentAllowed`;
 *   the per-step `actor` rule is enforced by Runbooks::record(), the ONE writer.
 * - The status is NOT locked (a person may decline a stale runbook); the only
 *   default control hidden is Claim (nothing to claim).
 * - The panel is the documented shape plus `steps`, `next` and `totals` for a
 *   rich surface; `rows` (one per step) keep the plain board useful.
 *
 * The marker is `context.runbook` = {version: 1, steps: [...]}; its service is
 * {@see Runbooks}.
 */
class RunbookKind extends BaseTaskKind
{
    public static function key(): string
    {
        return Runbooks::MARKER;
    }

    public function actions(Task $task, ?Authenticatable $viewer): array
    {
        if ($viewer !== null && ! app(DispatchGate::class)->isStaff($viewer)) {
            return [];
        }
        if ($task->isClosed()) {
            return [];
        }

        $options = app(Runbooks::class)->openStepOptions($task, $viewer === null);
        if ($options === []) {
            return [];
        }

        $step = ['key' => 'step', 'label' => 'Step', 'type' => 'select', 'required' => true, 'options' => $options];
        $note = fn (bool $required) => ['key' => 'note', 'label' => $required ? 'What was seen' : 'Note', 'type' => 'textarea', 'required' => $required];

        return [
            new TaskAction(Runbooks::PASS, 'Pass', TaskAction::STYLE_PRIMARY, [$step, $note(false)], agentAllowed: true),
            new TaskAction(Runbooks::FAIL, 'Fail', TaskAction::STYLE_DANGER, [$step, $note(true)], agentAllowed: true),
            new TaskAction(Runbooks::SKIP, 'Skip', TaskAction::STYLE_SECONDARY, [$step, $note(false)], agentAllowed: true),
        ];
    }

    public function hides(Task $task): array
    {
        return ['claim'];
    }

    public function panel(Task $task, ?Authenticatable $viewer): ?array
    {
        $runbooks = app(Runbooks::class);
        $state = $runbooks->state($task);
        $derived = collect($state['steps'])->keyBy('id');

        $steps = [];
        $rows = [];
        foreach ($runbooks->stepsOf($task) as $step) {
            $d = $derived[$step['id']];
            $url = $runbooks->stepUrl($step);

            // `note` is the DERIVED one (what the person wrote when recording); the
            // note the step was filed with rides as `step_note`.
            $steps[] = ['step_note' => $step['note'] ?? null] + [
                'outcome' => $d['outcome'],
                'by' => $d['by'],
                'at' => $d['at'],
                'note' => $d['note'],
                'url' => $url,
            ] + $step;

            $row = ['label' => ($d['outcome'] ?? 'open').' · '.$step['host'], 'value' => $step['do']];
            if ($step['id'] === $state['next']) {
                $row['emphasis'] = true;
            }
            if ($url !== null) {
                $row['url'] = $url;
            }
            $rows[] = $row;
        }

        $totals = $state['totals'];

        return [
            'title' => 'Runbook',
            'state' => "{$totals['settled']} of {$totals['steps']} settled",
            'rows' => $rows,
            'steps' => $steps,
            'next' => $state['next'],
            'totals' => $totals,
        ];
    }

    public function perform(Task $task, string $key, ?Authenticatable $user, array $input): ?string
    {
        if (! in_array($key, Runbooks::OUTCOMES, true)) {
            return parent::perform($task, $key, $user, $input);
        }

        $stepId = trim((string) ($input['step'] ?? ''));
        $state = app(Runbooks::class)->record($task, $stepId, $key, $input['note'] ?? null, $user, TaskActions::currentAgentMeta());
        $word = ['pass' => 'passed', 'fail' => 'failed', 'skip' => 'skipped'][$key];

        return "Step {$stepId} {$word}. {$state['totals']['settled']} of {$state['totals']['steps']} settled.";
    }
}
