<?php

namespace Sgrjr\Dispatch\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Sgrjr\Dispatch\Contracts\DispatchNotifier;
use Sgrjr\Dispatch\Contracts\LaneResolver;
use Sgrjr\Dispatch\Exceptions\StatusNoteRequired;
use Sgrjr\Dispatch\Exceptions\TaskActionRefused;
use Sgrjr\Dispatch\Exceptions\TaskKindLocked;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Models\TaskComment;

/**
 * Runbooks (v0.13.0): the service behind the task kind
 * {@see \Sgrjr\Dispatch\Kinds\RunbookKind}.
 *
 * An agent that hands work back as `verifying` used to leave the human a prose
 * "owner check" buried in each task. A RUNBOOK is ONE task the agent files
 * instead: ordered, structured steps, each naming the task(s) it checks, where
 * it happens, what to do and what should be seen. A person (or, for a step that
 * allows it, an agent) records Pass / Fail / Skip per step.
 *
 *   - It is marked by `context.runbook = {version: 1, steps: [...]}`. That marker
 *     is SYSTEM set (file() writes it inside TaskKinds::asKind()) and the steps
 *     never change after filing.
 *   - The progress is NEVER stored: state() reads the LATEST outcome event per
 *     step off the runbook's timeline (event type `runbook_step`, a system event,
 *     so it is not a human comment and `comment_count` does not count it).
 *   - Recording an outcome (record(), the ONE writer) comments on every task the
 *     step checks, closes a checked task `done` once EVERY step that names it has
 *     passed (only from the hand-off status, never one whose own kind locks its
 *     status), and closes the runbook itself when every step is settled.
 */
final class Runbooks
{
    public const MARKER = 'runbook';

    public const VERSION = 1;

    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const SKIP = 'skip';

    public const OUTCOMES = [self::PASS, self::FAIL, self::SKIP];

    public const STEP_KINDS = ['page', 'command', 'decision'];

    public const ACTORS = ['person', 'agent'];

    public const MAX_STEPS = 200;

    public const TEXT_MAX = 2000;

    public const HOST_MAX = 40;

    public const PATH_MAX = 500;

    /** The label every runbook carries, so a board can lane by it. */
    public const LABEL = 'kind:runbook';

    /** The past-tense word for each outcome, as the timeline reads it. */
    private const WORDS = [self::PASS => 'passed', self::FAIL => 'failed', self::SKIP => 'skipped'];

    // --- filing ------------------------------------------------------------------

    /**
     * File ONE runbook task. $payload = {title, steps[], lane?, assignee?,
     * priority?, labels?}. Validates everything first and refuses (nothing is
     * written) with a message naming the offending step id / field.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $agentMeta  who the agent was; rides the task's context
     *
     * @throws \InvalidArgumentException a refusal the filer should read
     */
    public function file(array $payload, ?Authenticatable $actor = null, array $agentMeta = []): Task
    {
        $plan = $this->prepare($payload);

        $context = [self::MARKER => ['version' => self::VERSION, 'steps' => $plan['steps']]];
        if ($agentMeta !== []) {
            $context['agent'] = $agentMeta;
        }

        $attributes = [
            'title' => $plan['title'],
            'description' => $this->describe($plan['title'], $plan['steps']),
            'type' => $this->type(),
            'priority' => $plan['priority'] ?? 'medium',
            'status' => 'open',
            'visibility' => Task::VISIBILITY_STAFF,
            'submitter_user_id' => $actor !== null ? (int) $actor->getAuthIdentifier() : null,
            'context' => $context,
        ];
        if ($plan['lane'] !== null) {
            $attributes['lane'] = $plan['lane'];
        }
        if ($plan['assignee_user_id'] !== null) {
            $attributes['assignee_user_id'] = $plan['assignee_user_id'];
        }

        return TaskKinds::asKind(fn () => app(DispatchTaskService::class)->create(
            $attributes,
            array_values(array_unique(array_merge([self::LABEL], $plan['labels']))),
            $actor,
        ));
    }

    /**
     * What filing WOULD do, without writing: the same validation as file(), then
     * the step count per host and, per checked task, which steps check it and
     * whether it would close once they all pass (it is in the hand-off status and
     * its own kind does not lock it).
     *
     * @param  array<string, mixed>  $payload
     * @return array{title: string, steps: int, hosts: array<string, int>, about: array<int, array<string, mixed>>}
     *
     * @throws \InvalidArgumentException
     */
    public function plan(array $payload): array
    {
        $plan = $this->prepare($payload);

        $hosts = [];
        $byTask = [];
        foreach ($plan['steps'] as $step) {
            $hosts[$step['host']] = ($hosts[$step['host']] ?? 0) + 1;
            foreach ($step['about'] as $code) {
                $byTask[$code][] = $step['id'];
            }
        }

        $about = [];
        foreach ($byTask as $code => $stepIds) {
            $task = $plan['tasks'][$code];
            $about[] = [
                'code' => $code,
                'title' => $task->title,
                'status' => $task->status,
                'steps' => $stepIds,
                'would_close' => $this->closableFrom($task),
            ];
        }

        return ['title' => $plan['title'], 'steps' => count($plan['steps']), 'hosts' => $hosts, 'about' => $about];
    }

    /**
     * Validate and normalize a payload. Every problem is collected, so one
     * refusal lists them all.
     *
     * @param  array<string, mixed>  $payload
     * @return array{title: string, steps: array<int, array<string, mixed>>, lane: ?string, assignee_user_id: ?int, priority: ?string, labels: array<int, string>, tasks: array<string, Task>}
     */
    private function prepare(array $payload): array
    {
        $errors = [];

        $title = is_string($payload['title'] ?? null) ? trim($payload['title']) : '';
        $length = mb_strlen($title);
        if ($length < 3 || $length > 255) {
            $errors[] = 'title must be 3 to 255 characters.';
        }

        $steps = [];
        $raw = $payload['steps'] ?? null;
        if (! is_array($raw) || $raw === [] || count($raw) > self::MAX_STEPS) {
            $errors[] = 'steps must be a list of 1 to '.self::MAX_STEPS.' steps.';
        } else {
            $seen = [];
            foreach (array_values($raw) as $i => $rawStep) {
                [$step, $stepErrors] = $this->normalizeStep($rawStep, $i, $seen);
                array_push($errors, ...$stepErrors);
                if ($step !== null) {
                    $steps[] = $step;
                }
            }
        }

        // Every `about` code must be a real task: resolved in ONE query, then
        // replaced by the code the task actually carries.
        $tasks = [];
        $wanted = [];
        foreach ($steps as $step) {
            foreach ($step['about'] as $code) {
                $wanted[$code] = true;
            }
        }
        if ($wanted !== []) {
            $candidates = array_values(array_unique(array_merge(array_keys($wanted), array_map('strtoupper', array_keys($wanted)))));
            /** @var class-string<Task> $taskModel */
            $taskModel = config('dispatch.models.task');
            $found = $taskModel::query()->whereIn('code', $candidates)->get()->keyBy('code');

            $resolve = fn (string $code) => $found->get($code) ?? $found->get(strtoupper($code));
            foreach ($steps as $s => $step) {
                $codes = [];
                $missing = [];
                foreach ($step['about'] as $code) {
                    $task = $resolve($code);
                    if ($task === null) {
                        $missing[] = $code;

                        continue;
                    }
                    $codes[] = $task->code;
                    $tasks[$task->code] = $task;
                }
                if ($missing !== []) {
                    $errors[] = "step `{$step['id']}`: about names no such task: ".implode(', ', $missing).'.';
                }
                $steps[$s]['about'] = array_values(array_unique($codes));
            }
        }

        $priority = $this->optionalString($payload, 'priority', $errors);
        if ($priority !== null && ! in_array($priority, Task::priorities(), true)) {
            $errors[] = 'priority must be one of: '.implode(', ', Task::priorities()).'.';
        }

        $lane = $this->optionalString($payload, 'lane', $errors);
        if ($lane !== null && ! app(LaneResolver::class)->isLane($lane)) {
            $errors[] = "lane `{$lane}` is not a valid lane.";
        }

        $assigneeId = null;
        $assignee = $payload['assignee'] ?? null;
        if ($assignee instanceof Authenticatable) {
            $assigneeId = (int) $assignee->getAuthIdentifier();
        } elseif ($assignee !== null && $assignee !== '') {
            $ref = trim((string) $assignee);
            /** @var class-string $userModel */
            $userModel = config('dispatch.models.user');
            $user = str_contains($ref, '@')
                ? $userModel::query()->where('email', $ref)->first()
                : $userModel::query()->find((int) $ref);
            if ($user === null) {
                $errors[] = "assignee `{$ref}` is not a known user.";
            } else {
                $assigneeId = (int) $user->getAuthIdentifier();
            }
        }

        $labels = [];
        if (isset($payload['labels'])) {
            if (! is_array($payload['labels'])) {
                $errors[] = 'labels must be a list of names.';
            } else {
                $labels = array_values(array_filter(array_map(fn ($l) => is_string($l) ? trim($l) : '', $payload['labels']), fn ($l) => $l !== ''));
            }
        }

        if ($errors !== []) {
            throw new \InvalidArgumentException('The runbook was not filed: '.implode(' ', $errors));
        }

        return [
            'title' => $title,
            'steps' => $steps,
            'lane' => $lane,
            'assignee_user_id' => $assigneeId,
            'priority' => $priority,
            'labels' => $labels,
            'tasks' => $tasks,
        ];
    }

    /**
     * One step, validated: [the normalized step or null, the errors].
     *
     * @param  array<string, true>  $seen  the ids so far (by reference: ids are unique)
     * @return array{0: ?array<string, mixed>, 1: array<int, string>}
     */
    private function normalizeStep(mixed $raw, int $index, array &$seen): array
    {
        $errors = [];
        $number = $index + 1;

        if (! is_array($raw)) {
            return [null, ["step #{$number} must be an object."]];
        }

        $id = is_string($raw['id'] ?? null) ? trim($raw['id']) : '';
        if (preg_match('/^[a-z0-9-]{1,40}$/', $id) !== 1) {
            $errors[] = "step #{$number}: id must be 1 to 40 characters of a-z, 0-9 and `-`.";
            $label = "step #{$number}";
        } elseif (isset($seen[$id])) {
            $errors[] = "step `{$id}`: the id is used twice (step ids are unique within a runbook).";
            $label = "step `{$id}`";
        } else {
            $seen[$id] = true;
            $label = "step `{$id}`";
        }

        $about = [];
        $rawAbout = $raw['about'] ?? [];
        if (! is_array($rawAbout)) {
            $errors[] = "{$label}: about must be a list of task codes.";
        } else {
            foreach ($rawAbout as $code) {
                if (! is_string($code) || trim($code) === '') {
                    $errors[] = "{$label}: about holds a value that is not a task code.";

                    continue;
                }
                $about[] = trim($code);
            }
            $about = array_values(array_unique($about));
        }

        $host = is_string($raw['host'] ?? null) ? trim($raw['host']) : '';
        if ($host === '' || mb_strlen($host) > self::HOST_MAX) {
            $errors[] = "{$label}: host is required and at most ".self::HOST_MAX.' characters.';
        }

        $kind = $raw['kind'] ?? null;
        if (! in_array($kind, self::STEP_KINDS, true)) {
            $errors[] = "{$label}: kind must be one of: ".implode(', ', self::STEP_KINDS).'.';
        }

        $actor = $raw['actor'] ?? null;
        if (! in_array($actor, self::ACTORS, true)) {
            $errors[] = "{$label}: actor must be one of: ".implode(', ', self::ACTORS).'.';
        }

        $path = null;
        if (isset($raw['path'])) {
            if (! is_string($raw['path']) || trim($raw['path']) === '' || mb_strlen($raw['path']) > self::PATH_MAX) {
                $errors[] = "{$label}: path must be a string of at most ".self::PATH_MAX.' characters.';
            } else {
                $path = trim($raw['path']);
                if ($kind === 'page' && (! str_starts_with($path, '/') || str_starts_with($path, '//'))) {
                    $errors[] = "{$label}: the path of a page step is relative and begins with a single `/`.";
                }
            }
        }

        $texts = [];
        foreach (['do', 'expect'] as $field) {
            $value = is_string($raw[$field] ?? null) ? trim($raw[$field]) : '';
            if ($value === '' || mb_strlen($value) > self::TEXT_MAX) {
                $errors[] = "{$label}: {$field} is required and at most ".self::TEXT_MAX.' characters.';
            }
            $texts[$field] = $value;
        }
        $note = null;
        if (isset($raw['note'])) {
            if (! is_string($raw['note']) || mb_strlen($raw['note']) > self::TEXT_MAX) {
                $errors[] = "{$label}: note must be a string of at most ".self::TEXT_MAX.' characters.';
            } elseif (trim($raw['note']) !== '') {
                $note = trim($raw['note']);
            }
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        return [[
            'id' => $id,
            'about' => $about,
            'host' => $host,
            'kind' => $kind,
            'actor' => $actor,
            'path' => $path,
            'do' => $texts['do'],
            'expect' => $texts['expect'],
            'note' => $note,
        ], []];
    }

    /** An optional string field: trimmed, or null when absent or blank; a non-string is an error. */
    private function optionalString(array $payload, string $field, array &$errors): ?string
    {
        $value = $payload[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value)) {
            $errors[] = "{$field} must be a string.";

            return null;
        }

        return trim($value) === '' ? null : trim($value);
    }

    /** The type a runbook is filed as: `dispatch.runbook.type`, else the first type the workflow has. */
    private function type(): ?string
    {
        $type = config('dispatch.runbook.type');

        return is_string($type) && in_array($type, Task::types(), true) ? $type : (Task::types()[0] ?? null);
    }

    /**
     * The readable markdown a surface that does not know the kind still shows:
     * grouped by host, each step numbered by its place in the whole runbook.
     *
     * @param  array<int, array<string, mixed>>  $steps
     */
    private function describe(string $title, array $steps): string
    {
        $byHost = [];
        foreach ($steps as $i => $step) {
            $byHost[$step['host']][$i + 1] = $step;
        }

        $out = ['Runbook: '.count($steps).' '.(count($steps) === 1 ? 'step' : 'steps').'. Record each as Pass, Fail or Skip on this task.'];
        foreach ($byHost as $host => $group) {
            $out[] = '';
            $out[] = "## {$host}";
            foreach ($group as $number => $step) {
                $head = "{$number}. **{$step['id']}** ({$step['kind']}, {$step['actor']})";
                if ($step['about'] !== []) {
                    $head .= ' checks '.implode(', ', $step['about']);
                }
                $out[] = $head;
                if ($step['path'] !== null) {
                    $out[] = '   - Path: `'.$step['path'].'`';
                }
                $out[] = '   - Do: '.$this->oneLine($step['do']);
                $out[] = '   - Expect: '.$this->oneLine($step['expect']);
                if ($step['note'] !== null) {
                    $out[] = '   - Note: '.$this->oneLine($step['note']);
                }
            }
        }

        return implode("\n", $out);
    }

    /** A multi-line value on one markdown list line. */
    private function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s*\R\s*/', ' ', $text));
    }

    // --- reading -------------------------------------------------------------------

    /**
     * The runbook's steps, as filed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function stepsOf(Task $runbook): array
    {
        $steps = $runbook->context[self::MARKER]['steps'] ?? [];

        return is_array($steps) ? array_values($steps) : [];
    }

    /**
     * DERIVED, never stored: each step's outcome from the LATEST `runbook_step`
     * event for it on the timeline.
     *
     * @return array{steps: array<int, array<string, mixed>>, totals: array<string, int>, next: ?string}
     */
    public function state(Task $runbook): array
    {
        $latest = [];
        foreach ($runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->orderBy('id')->get() as $event) {
            $id = $event->meta['runbook_step'] ?? null;
            if (is_string($id)) {
                $latest[$id] = $event;
            }
        }

        $steps = [];
        $totals = ['steps' => 0, 'settled' => 0, 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'open' => 0];
        $next = null;
        foreach ($this->stepsOf($runbook) as $step) {
            $event = $latest[$step['id']] ?? null;
            $outcome = $event?->meta['outcome'] ?? null;
            $outcome = in_array($outcome, self::OUTCOMES, true) ? $outcome : null;

            $steps[] = [
                'id' => $step['id'],
                'outcome' => $outcome,
                'by' => $outcome === null ? null : $this->byName($event),
                'at' => $outcome === null ? null : $event->created_at?->toIso8601String(),
                'note' => $outcome === null ? null : ($event->meta['note'] ?? null),
            ];

            $totals['steps']++;
            if ($outcome === null) {
                $totals['open']++;
                $next ??= $step['id'];
            } else {
                $totals['settled']++;
                $totals[['pass' => 'passed', 'fail' => 'failed', 'skip' => 'skipped'][$outcome]]++;
            }
        }

        return ['steps' => $steps, 'totals' => $totals, 'next' => $next];
    }

    /** Who recorded the event: the person's name, or the agent's. */
    private function byName(TaskComment $event): ?string
    {
        if ($event->user_id) {
            $name = $event->user?->name;
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        $agent = $event->meta['agent_name'] ?? null;

        return is_string($agent) && $agent !== '' ? $agent : ($event->user_id ? 'user '.$event->user_id : null);
    }

    /**
     * Where a step's page lives: the base configured for its host
     * (`dispatch.runbook.hosts`) joined with its path. With no base, just the
     * path; with no path, null.
     *
     * @param  array<string, mixed>  $step
     */
    public function stepUrl(array $step): ?string
    {
        $path = $step['path'] ?? null;
        if (! is_string($path) || $path === '') {
            return null;
        }

        $base = ((array) config('dispatch.runbook.hosts', []))[$step['host'] ?? ''] ?? null;

        return is_string($base) && trim($base) !== '' ? rtrim(trim($base), '/').$path : $path;
    }

    /**
     * The `step` select a viewer is offered: the steps still without an outcome
     * that this caller may record (an agent: only the steps that allow one).
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function openStepOptions(Task $runbook, bool $asAgent): array
    {
        $state = collect($this->state($runbook)['steps'])->keyBy('id');
        $options = [];
        foreach ($this->stepsOf($runbook) as $step) {
            if ($state[$step['id']]['outcome'] !== null || ($asAgent && $step['actor'] !== 'agent')) {
                continue;
            }
            $do = mb_strlen($step['do']) > 60 ? mb_substr($step['do'], 0, 59).'…' : $step['do'];
            $options[] = ['value' => $step['id'], 'label' => $step['id'].': '.$do];
        }

        return $options;
    }

    // --- recording -----------------------------------------------------------------

    /**
     * Record one step's outcome: the ONE writer. $user null = an agent (or the
     * trusted CLI), which may record only a step whose actor is `agent`.
     *
     * A step may be recorded again while the runbook is open: the latest event
     * wins. Writes ONE `runbook_step` event on the runbook, comments on every
     * task the step checks (closing one `done` when all the steps that name it
     * have passed), and closes the runbook itself once every step has an outcome.
     *
     * @param  array<string, mixed>  $agentMeta
     * @return array{steps: array<int, array<string, mixed>>, totals: array<string, int>, next: ?string} the state after
     *
     * @throws TaskActionRefused  (403) an agent on a person's step
     * @throws \InvalidArgumentException any other refusal
     */
    public function record(Task $runbook, string $stepId, string $outcome, ?string $note, ?Authenticatable $user, array $agentMeta = []): array
    {
        $code = $runbook->code ?: 'This task';
        if (TaskKinds::keyFor($runbook) !== self::MARKER) {
            throw new \InvalidArgumentException("{$code} is not a runbook.");
        }
        if ($runbook->isClosed()) {
            throw new \InvalidArgumentException("{$code} is closed: its steps can no longer be recorded.");
        }

        $step = collect($this->stepsOf($runbook))->firstWhere('id', trim($stepId));
        if ($step === null) {
            throw new \InvalidArgumentException("{$code} has no step `".trim($stepId).'`.');
        }

        $outcome = strtolower(trim($outcome));
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new \InvalidArgumentException('An outcome is one of: '.implode(', ', self::OUTCOMES).'.');
        }

        $note = $note === null ? null : trim($note);
        $note = $note === '' ? null : $note;
        if ($outcome === self::FAIL && $note === null) {
            throw new \InvalidArgumentException("Step `{$step['id']}` failed: say what was seen in a note.");
        }
        if ($note !== null && mb_strlen($note) > self::TEXT_MAX) {
            throw new \InvalidArgumentException('A note is at most '.self::TEXT_MAX.' characters.');
        }

        if ($user === null && $step['actor'] === 'person') {
            throw new TaskActionRefused("Step `{$step['id']}` is for a person: only a person may record this step.", 403);
        }

        $userId = $user !== null ? (int) $user->getAuthIdentifier() : null;

        DB::transaction(function () use ($runbook, $step, $outcome, $note, $userId, $agentMeta) {
            // What the whole runbook will look like once this lands, so the event
            // can say if the runbook cannot close itself.
            $after = collect($this->state($runbook)['steps'])->pluck('outcome', 'id')->all();
            $after[$step['id']] = $outcome;
            $settles = ! in_array(null, $after, true);
            $failed = array_keys(array_filter($after, fn ($o) => $o === self::FAIL));
            $closeTo = $settles ? ($failed === [] ? 'done' : (in_array('resolved', Task::statuses(), true) ? 'resolved' : null)) : null;

            $body = "Step {$step['id']}: ".self::WORDS[$outcome].'.'.($note !== null ? "\n\n".$note : '');
            if ($settles && $closeTo === null) {
                $body .= "\n\nEvery step is settled, but this workflow has no `resolved` status, so the runbook stays open.";
            }
            $runbook->recordEvent(
                TaskComment::EVENT_RUNBOOK_STEP,
                $userId,
                $agentMeta + array_filter(['runbook_step' => $step['id'], 'outcome' => $outcome, 'note' => $note], fn ($v) => $v !== null),
                $body,
            );

            $state = $this->state($runbook);
            foreach ($step['about'] as $aboutCode) {
                $this->commentOnChecked($runbook, $step, $outcome, $note, $aboutCode, $state, $userId, $agentMeta);
            }

            if ($closeTo !== null) {
                $totals = $state['totals'];
                $this->closeTask($runbook, $closeTo, $closeTo === 'done'
                    ? "All {$totals['steps']} steps settled: {$totals['passed']} passed".($totals['skipped'] > 0 ? ", {$totals['skipped']} skipped" : '').'.'
                    : 'Steps failed: '.implode(', ', $failed)."; {$totals['passed']} passed, {$totals['skipped']} skipped.",
                    $userId, $agentMeta + ['runbook' => $runbook->code]);
            }
        });

        return $this->state($runbook->refresh());
    }

    /**
     * Tell a checked task what its step found, and close it `done` when every
     * step that names it has passed. Only a task in the hand-off status closes,
     * and never one whose own kind locks its status (the comment says so).
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $agentMeta
     */
    private function commentOnChecked(Task $runbook, array $step, string $outcome, ?string $note, string $aboutCode, array $state, ?int $userId, array $agentMeta): void
    {
        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');
        $checked = $taskModel::query()->where('code', $aboutCode)->first();
        if ($checked === null || $checked->is($runbook)) {
            return;
        }

        $outcomes = collect($state['steps'])->pluck('outcome', 'id');
        $naming = collect($this->stepsOf($runbook))->filter(fn ($s) => in_array($aboutCode, $s['about'], true))->pluck('id');
        $allPassed = $outcome === self::PASS && $naming->every(fn ($id) => $outcomes[$id] === self::PASS);

        $close = false;
        $locked = false;
        if ($allPassed && $checked->status === $this->handoffStatus() && ! $checked->isClosed()) {
            $kind = TaskKinds::for($checked);
            $locked = $kind !== null && $kind->locksStatus($checked);
            $close = ! $locked;
        }

        $verdict = ['pass' => 'passed', 'fail' => 'FAILED', 'skip' => 'skipped'][$outcome];
        $body = "Runbook {$runbook->code}, step {$step['id']} ({$step['host']}): {$verdict}.\n\nDo: {$step['do']}\nExpect: {$step['expect']}";
        if ($note !== null) {
            $body .= "\nNote: {$note}";
        }
        if ($locked) {
            $body .= "\n\n{$aboutCode} is a `".TaskKinds::keyFor($checked)."` task whose status only its own actions move, so the runbook did not close it.";
        }

        $checked->recordEvent(
            TaskComment::EVENT_COMMENT,
            $userId,
            $agentMeta + ['runbook' => $runbook->code, 'runbook_step' => $step['id'], 'outcome' => $outcome],
            $body,
            true,
        );

        if ($close) {
            $this->closeTask($checked, 'done', "Every step of runbook {$runbook->code} that checks this task passed: ".$naming->implode(', ').'.', $userId, $agentMeta + ['runbook' => $runbook->code]);
        }
    }

    /** The status an agent hands work back in: only a task in it closes when its steps pass. */
    private function handoffStatus(): string
    {
        return (string) config('dispatch.runbook.handoff_status', 'verifying');
    }

    /** Would this task close when its steps pass? In the hand-off status, open, and not locked by its kind. */
    private function closableFrom(Task $task): bool
    {
        if ($task->status !== $this->handoffStatus() || $task->isClosed()) {
            return false;
        }
        $kind = TaskKinds::for($task);

        return $kind === null || ! $kind->locksStatus($task);
    }

    /**
     * Move a task to a closed status with its note, the way every status
     * surface does: save (the note guard and kind lock still run), the status
     * event on the timeline, then the notifier and the dependents.
     *
     * @param  array<string, mixed>  $meta
     */
    private function closeTask(Task $task, string $to, string $note, ?int $userId, array $meta): void
    {
        if ($task->isClosed() || ! in_array($to, Task::statuses(), true)) {
            return;
        }

        $from = $task->status;
        $task->status = $to;
        $task->withStatusNote($note);
        try {
            $task->save();
        } catch (TaskKindLocked|StatusNoteRequired $e) {
            $task->status = $from;
            Log::info('A runbook could not close '.$task->code.': '.$e->getMessage());

            return;
        }

        $task->recordEvent(
            TaskComment::EVENT_STATUS_CHANGE,
            $userId,
            $task->statusChangeMeta($meta + ['from' => $from, 'to' => $to]),
            $task->statusChangeBody("Status changed from `{$from}` to `{$to}`."),
        );

        try {
            app(DispatchNotifier::class)->taskStatusChanged($task, $from, $to, null);
        } catch (\Throwable) {
            // the notifier contract never throws; never let it undo a close
        }
        app(DispatchTaskService::class)->notifyDependentsOfClosure($task, $userId);
    }
}
