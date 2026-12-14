<?php

use Sgrjr\Dispatch\Exceptions\TaskActionRefused;
use Sgrjr\Dispatch\Exceptions\TaskKindLocked;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Models\TaskComment;
use Sgrjr\Dispatch\Services\DispatchTaskService;
use Sgrjr\Dispatch\Services\Runbooks;
use Sgrjr\Dispatch\Services\TaskActions;
use Sgrjr\Dispatch\Services\TaskKinds;
use Sgrjr\Dispatch\Support\TaskPresenter;
use Sgrjr\Dispatch\Tests\Fixtures\ChecklistKind;

/*
 * v0.13.0 — runbooks: a task kind an agent files so a human checks its work step
 * by step. The service (Runbooks) validates and files, derives the state from the
 * timeline, records outcomes, comments on the checked tasks, and closes what is
 * finished: a checked task whose steps all passed (from `verifying` only), and the
 * runbook itself once every step has an outcome.
 */

beforeEach(function () {
    dispatchFakeUsers();
});

/** A step, with overrides. */
function rbStep(string $id, array $about = [], array $over = []): array
{
    return $over + [
        'id' => $id,
        'about' => $about,
        'host' => 'dev',
        'kind' => 'page',
        'actor' => 'person',
        'path' => '/orders/9',
        'do' => "Open the order {$id}.",
        'expect' => 'The total reads 12.00.',
    ];
}

/** A task an agent handed back (status verifying by default). */
function rbTask(string $title = 'Fix the total', string $status = 'verifying'): Task
{
    return app(DispatchTaskService::class)->create(['title' => $title, 'status' => $status]);
}

/** File a runbook of $steps (as a staff user). */
function rbFile(array $steps, array $over = []): Task
{
    return app(Runbooks::class)->file($over + ['title' => 'Check the totals', 'steps' => $steps], dispatchMakeUser(9100));
}

function rbOutcome(Task $runbook, string $id): ?string
{
    return collect(app(Runbooks::class)->state($runbook)['steps'])->firstWhere('id', $id)['outcome'];
}

// --- filing: validation ---------------------------------------------------------

test('filing refuses each bad payload with a message naming the step and the field', function (array $payload, string $message) {
    $about = rbTask();
    $payload = json_decode(str_replace('TASK-A', $about->code, json_encode($payload)), true);

    expect(fn () => app(Runbooks::class)->file($payload))->toThrow(InvalidArgumentException::class, $message);
    expect(Task::query()->count())->toBe(1); // only the checked task: nothing half-filed
})->with([
    'short title' => [['title' => 'ab', 'steps' => [rbStep('a')]], 'title must be 3 to 255'],
    'no title' => [['steps' => [rbStep('a')]], 'title must be 3 to 255'],
    'no steps' => [['title' => 'Check', 'steps' => []], 'steps must be a list of 1 to 200'],
    'too many steps' => [['title' => 'Check', 'steps' => array_map(fn ($i) => rbStep("s{$i}"), range(1, 201))], 'steps must be a list of 1 to 200'],
    'bad id' => [['title' => 'Check', 'steps' => [rbStep('Bad_Id')]], 'step #1: id must be'],
    'duplicate id' => [['title' => 'Check', 'steps' => [rbStep('a'), rbStep('a')]], 'step `a`: the id is used twice'],
    'bad kind' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['kind' => 'click'])]], 'step `a`: kind must be one of: page, command, decision'],
    'bad actor' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['actor' => 'robot'])]], 'step `a`: actor must be one of: person, agent'],
    'no host' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['host' => ''])]], 'step `a`: host is required'],
    'long host' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['host' => str_repeat('h', 41)])]], 'step `a`: host is required'],
    'no do' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['do' => ' '])]], 'step `a`: do is required'],
    'no expect' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['expect' => null])]], 'step `a`: expect is required'],
    'long do' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['do' => str_repeat('x', 2001)])]], 'step `a`: do is required and at most 2000'],
    'long note' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['note' => str_repeat('x', 2001)])]], 'step `a`: note must be a string of at most 2000'],
    'absolute page path' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['path' => 'https://x.test/a'])]], 'relative and begins with a single `/`'],
    'protocol-relative page path' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['path' => '//x.test/a'])]], 'relative and begins with a single `/`'],
    'about not a list' => [['title' => 'Check', 'steps' => [rbStep('a', [], ['about' => 'TASK-1'])]], 'step `a`: about must be a list'],
    'unknown about' => [['title' => 'Check', 'steps' => [rbStep('a', ['TASK-A', 'TASK-998', 'TASK-999'])]], 'step `a`: about names no such task: TASK-998, TASK-999'],
    'bad priority' => [['title' => 'Check', 'steps' => [rbStep('a')], 'priority' => 'asap'], 'priority must be one of'],
    'unknown assignee' => [['title' => 'Check', 'steps' => [rbStep('a')], 'assignee' => 'nobody@example.test'], 'assignee `nobody@example.test` is not a known user'],
]);

test('every problem is listed in one refusal', function () {
    expect(fn () => app(Runbooks::class)->file(['title' => 'x', 'steps' => [rbStep('a', [], ['do' => '']), rbStep('a', [], ['kind' => 'nope'])]]))
        ->toThrow(InvalidArgumentException::class, 'title must be 3 to 255');

    try {
        app(Runbooks::class)->file(['title' => 'x', 'steps' => [rbStep('a', [], ['do' => '']), rbStep('a', [], ['kind' => 'nope'])]]);
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('step `a`: do is required')
            ->toContain('step `a`: the id is used twice')
            ->toContain('step `a`: kind must be one of');
    }
});

// --- filing: what lands ---------------------------------------------------------

test('a runbook is ONE open task of the kind, with its marker, label, type and a readable description', function () {
    $checked = rbTask();
    $runbook = app(Runbooks::class)->file([
        'title' => '  Check the totals  ',
        'priority' => 'high',
        'labels' => ['area:orders'],
        'steps' => [
            rbStep('753-1', [strtolower($checked->code)], ['note' => 'Use a fresh order.']),
            rbStep('753-2', [], ['host' => 'production', 'kind' => 'command', 'actor' => 'agent', 'path' => null, 'do' => 'Run the reprint.']),
        ],
    ], dispatchMakeUser(9101), ['agent_name' => 'claude']);

    $fresh = $runbook->fresh();
    expect($fresh->title)->toBe('Check the totals')
        ->and($fresh->status)->toBe('open')
        ->and($fresh->priority)->toBe('high')
        ->and($fresh->type)->toBe('verify')
        ->and($fresh->labels->pluck('name')->all())->toContain('kind:runbook', 'area:orders')
        ->and(TaskKinds::keyFor($fresh))->toBe('runbook')
        ->and($fresh->context['runbook']['version'])->toBe(1)
        ->and($fresh->context['runbook']['steps'])->toHaveCount(2)
        ->and($fresh->context['runbook']['steps'][0]['about'])->toBe([$checked->code]) // normalized to the real code
        ->and($fresh->context['agent'])->toBe(['agent_name' => 'claude'])
        ->and(Task::query()->count())->toBe(2);

    expect($fresh->description)->toContain('## dev')->toContain('## production')
        ->toContain("1. **753-1** (page, person) checks {$checked->code}")
        ->toContain('2. **753-2** (command, agent)')
        ->toContain('Path: `/orders/9`')
        ->toContain('Do: Open the order 753-1.')
        ->toContain('Expect: The total reads 12.00.')
        ->toContain('Note: Use a fresh order.');
});

test('the type falls back to the first workflow type when dispatch.runbook.type is not in the vocabulary', function () {
    config(['dispatch.runbook.type' => 'nonsense']);

    expect(rbFile([rbStep('a')])->type)->toBe(Task::types()[0]);
});

test('⛔ the marker cannot be filed or edited outside the service', function () {
    $marker = ['runbook' => ['version' => 1, 'steps' => [rbStep('a')]]];

    expect(fn () => app(DispatchTaskService::class)->create(['title' => 'Forged', 'context' => $marker]))
        ->toThrow(TaskKindLocked::class);

    $runbook = rbFile([rbStep('a')]);
    $edited = $runbook->fresh();
    $edited->context = ['runbook' => ['version' => 1, 'steps' => [rbStep('b')]]];
    expect(fn () => $edited->save())->toThrow(TaskKindLocked::class);

    $edited = $runbook->fresh();
    $edited->context = [];
    expect(fn () => $edited->save())->toThrow(TaskKindLocked::class);

    $plain = rbTask();
    $plain->context = $marker;
    expect(fn () => $plain->save())->toThrow(TaskKindLocked::class);
});

test('the dry-run plan counts steps per host and says which checked tasks would close', function () {
    $verifying = rbTask('Verifying one');
    $open = rbTask('Open one', 'open');
    $locked = TaskKinds::asKind(fn () => app(DispatchTaskService::class)->create([
        'title' => 'Locked', 'status' => 'verifying', 'context' => ['checklist' => ['ticks' => 0]],
    ]));
    config(['dispatch.task_kinds.checklist' => ChecklistKind::class]);

    $plan = app(Runbooks::class)->plan(['title' => 'Check', 'steps' => [
        rbStep('a', [$verifying->code]),
        rbStep('b', [$verifying->code, $open->code], ['host' => 'production']),
        rbStep('c', [$locked->code], ['host' => 'production']),
    ]]);

    expect($plan['steps'])->toBe(3)
        ->and($plan['hosts'])->toBe(['dev' => 1, 'production' => 2])
        ->and(collect($plan['about'])->keyBy('code')->map->would_close->all())->toBe([
            $verifying->code => true, $open->code => false, $locked->code => false,
        ])
        ->and(collect($plan['about'])->firstWhere('code', $verifying->code)['steps'])->toBe(['a', 'b'])
        ->and(Task::query()->count())->toBe(3); // nothing written
});

// --- state ---------------------------------------------------------------------

test('state is derived from the latest outcome event per step, totals and next included', function () {
    $runbook = rbFile([rbStep('a'), rbStep('b'), rbStep('c')]);
    $user = dispatchMakeUser(9102, ['name' => 'Tammy']);
    $runbooks = app(Runbooks::class);

    $state = $runbooks->state($runbook);
    expect($state['next'])->toBe('a')
        ->and($state['totals'])->toBe(['steps' => 3, 'settled' => 0, 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'open' => 3])
        ->and($state['steps'][0])->toBe(['id' => 'a', 'outcome' => null, 'by' => null, 'at' => null, 'note' => null]);

    $runbooks->record($runbook, 'a', 'fail', 'Total reads 11.00.', $user);
    $runbooks->record($runbook, 'b', 'skip', null, $user);
    $state = $runbooks->state($runbook);
    expect($state['next'])->toBe('c')
        ->and($state['steps'][0])->toMatchArray(['id' => 'a', 'outcome' => 'fail', 'by' => 'Tammy', 'note' => 'Total reads 11.00.'])
        ->and($state['steps'][0]['at'])->toBeString()
        ->and($state['totals'])->toBe(['steps' => 3, 'settled' => 2, 'passed' => 0, 'failed' => 1, 'skipped' => 1, 'open' => 1]);

    // Recording again: the latest wins, and every outcome stays on the timeline.
    $runbooks->record($runbook, 'a', 'pass', null, $user);
    expect(rbOutcome($runbook, 'a'))->toBe('pass')
        ->and($runbooks->state($runbook)['totals']['failed'])->toBe(0)
        ->and($runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->count())->toBe(3);
});

test('an outcome is a system event: its body reads plainly and comment_count does not count it', function () {
    $runbook = rbFile([rbStep('753-1'), rbStep('753-2')]);
    app(Runbooks::class)->record($runbook, '753-1', 'fail', 'Nothing happened.', dispatchMakeUser(9103));

    $event = $runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->firstOrFail();
    expect($event->body)->toBe("Step 753-1: failed.\n\nNothing happened.")
        ->and($event->isSystem())->toBeTrue()
        ->and($event->meta)->toMatchArray(['runbook_step' => '753-1', 'outcome' => 'fail', 'note' => 'Nothing happened.'])
        ->and(TaskPresenter::toArray($runbook->fresh(), false)['comment_count'])->toBe(0);
});

// --- record: refusals -----------------------------------------------------------

test('record refuses a closed runbook, an unknown step, a bad outcome and a fail without a note', function () {
    $runbook = rbFile([rbStep('a')]);
    $user = dispatchMakeUser(9104);
    $runbooks = app(Runbooks::class);

    expect(fn () => $runbooks->record($runbook, 'zz', 'pass', null, $user))->toThrow(InvalidArgumentException::class, 'has no step `zz`')
        ->and(fn () => $runbooks->record($runbook, 'a', 'maybe', null, $user))->toThrow(InvalidArgumentException::class, 'pass, fail, skip')
        ->and(fn () => $runbooks->record($runbook, 'a', 'fail', '  ', $user))->toThrow(InvalidArgumentException::class, 'say what was seen')
        ->and(fn () => $runbooks->record(rbTask(), 'a', 'pass', null, $user))->toThrow(InvalidArgumentException::class, 'is not a runbook');

    $runbook->status = 'declined';
    $runbook->save();
    expect(fn () => $runbooks->record($runbook->fresh(), 'a', 'pass', null, $user))->toThrow(InvalidArgumentException::class, 'is closed');
});

test('an agent (no user) may record an `agent` step and is refused a `person` step', function () {
    $runbook = rbFile([rbStep('p', [], ['actor' => 'person']), rbStep('g', [], ['actor' => 'agent'])]);
    $runbooks = app(Runbooks::class);

    try {
        $runbooks->record($runbook, 'p', 'pass', null, null, ['agent_name' => 'claude']);
        $this->fail('an agent recorded a person step');
    } catch (TaskActionRefused $e) {
        expect($e->httpStatus)->toBe(403)->and($e->getMessage())->toContain('only a person may record this step');
    }
    expect(rbOutcome($runbook, 'p'))->toBeNull();

    $runbooks->record($runbook, 'g', 'pass', 'ran it', null, ['agent_name' => 'claude', 'agent_session_id' => 'abc']);
    $event = $runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->firstOrFail();
    expect($event->meta)->toMatchArray(['agent_name' => 'claude', 'agent_session_id' => 'abc', 'runbook_step' => 'g', 'outcome' => 'pass'])
        ->and(collect($runbooks->state($runbook)['steps'])->firstWhere('id', 'g')['by'])->toBe('claude');

    // A person may record an agent step too.
    $runbooks->record($runbook, 'p', 'pass', null, dispatchMakeUser(9105));
    expect(rbOutcome($runbook, 'p'))->toBe('pass');
});

// --- record: the checked tasks ---------------------------------------------------

test('a step comments on the task it checks, with the verdict, the do, the expect and the note', function () {
    $checked = rbTask();
    $runbook = rbFile([rbStep('753-1', [$checked->code]), rbStep('753-2', [$checked->code])]);
    $runbooks = app(Runbooks::class);

    $runbooks->record($runbook, '753-1', 'fail', 'Total reads 11.00.', dispatchMakeUser(9106));

    $comment = $checked->comments()->where('event_type', TaskComment::EVENT_COMMENT)->firstOrFail();
    expect($comment->body)->toBe("Runbook {$runbook->code}, step 753-1 (dev): FAILED.\n\nDo: Open the order 753-1.\nExpect: The total reads 12.00.\nNote: Total reads 11.00.")
        ->and($comment->is_internal)->toBeTrue()
        ->and($comment->meta)->toMatchArray(['runbook' => $runbook->code, 'runbook_step' => '753-1', 'outcome' => 'fail']);

    $runbooks->record($runbook, '753-2', 'skip', null, \Sgrjr\Dispatch\Tests\Fixtures\User::find(9106));
    expect($checked->comments()->where('event_type', TaskComment::EVENT_COMMENT)->orderByDesc('id')->first()->body)
        ->toStartWith("Runbook {$runbook->code}, step 753-2 (dev): skipped.");
});

test('a checked task in verifying closes done only when EVERY step that names it has passed', function () {
    $checked = rbTask();
    $other = rbTask('Another');
    $runbook = rbFile([rbStep('a', [$checked->code]), rbStep('b', [$checked->code, $other->code]), rbStep('c', [$other->code])]);
    $runbooks = app(Runbooks::class);
    $user = dispatchMakeUser(9107);

    $runbooks->record($runbook, 'a', 'pass', null, $user);
    expect($checked->fresh()->status)->toBe('verifying'); // b still open

    $runbooks->record($runbook, 'b', 'pass', null, $user);
    $closed = $checked->fresh();
    expect($closed->status)->toBe('done')
        ->and($other->fresh()->status)->toBe('verifying'); // c still open

    $event = $closed->comments()->where('event_type', TaskComment::EVENT_STATUS_CHANGE)->latest('id')->firstOrFail();
    expect($event->body)->toContain('Status changed from `verifying` to `done`.')
        ->toContain("Every step of runbook {$runbook->code} that checks this task passed: a, b.")
        ->and($event->meta)->toMatchArray(['from' => 'verifying', 'to' => 'done', 'runbook' => $runbook->code]);

    $runbooks->record($runbook, 'c', 'pass', null, $user);
    expect($other->fresh()->status)->toBe('done');
});

test('a checked task that is not in the hand-off status is never closed', function (string $status) {
    $checked = rbTask('Not handed back', $status);
    $runbook = rbFile([rbStep('a', [$checked->code])]);

    app(Runbooks::class)->record($runbook, 'a', 'pass', null, dispatchMakeUser(9108));

    expect($checked->fresh()->status)->toBe($status);
})->with(['open', 'in_progress', 'backburner', 'declined']);

test('the hand-off status is configurable', function () {
    config(['dispatch.runbook.handoff_status' => 'triage']);
    $verifying = rbTask('Verifying');
    $triage = rbTask('Triage', 'triage');
    $runbook = rbFile([rbStep('a', [$verifying->code, $triage->code])]);

    app(Runbooks::class)->record($runbook, 'a', 'pass', null, dispatchMakeUser(9109));

    expect($verifying->fresh()->status)->toBe('verifying')->and($triage->fresh()->status)->toBe('done');
});

test('fail and skip never close a checked task', function (string $outcome) {
    $checked = rbTask();
    $runbook = rbFile([rbStep('a', [$checked->code]), rbStep('b', [])]);

    app(Runbooks::class)->record($runbook, 'a', $outcome, 'seen', dispatchMakeUser(9110));

    expect($checked->fresh()->status)->toBe('verifying');
})->with(['fail', 'skip']);

test('a failure after a pass reopens nothing, and a passed-then-failed step keeps the task from closing', function () {
    $checked = rbTask();
    $runbook = rbFile([rbStep('a', [$checked->code]), rbStep('b', [$checked->code])]);
    $runbooks = app(Runbooks::class);
    $user = dispatchMakeUser(9111);

    $runbooks->record($runbook, 'a', 'pass', null, $user);
    $runbooks->record($runbook, 'a', 'fail', 'It broke after all.', $user);
    $runbooks->record($runbook, 'b', 'pass', null, $user);

    expect($checked->fresh()->status)->toBe('verifying');
});

test('⛔ a checked task whose own kind locks its status is skipped, and the comment says so', function () {
    config(['dispatch.task_kinds.checklist' => ChecklistKind::class]);
    $locked = TaskKinds::asKind(fn () => app(DispatchTaskService::class)->create([
        'title' => 'Locked', 'status' => 'verifying', 'context' => ['checklist' => ['ticks' => 0]],
    ]));
    $runbook = rbFile([rbStep('a', [$locked->code])]);

    // Through the action path, which runs inside TaskKinds::asKind(): the lock must still hold.
    app(TaskActions::class)->perform($runbook, 'pass', dispatchMakeUser(9112), ['step' => 'a']);

    expect($locked->fresh()->status)->toBe('verifying')
        ->and($locked->comments()->where('event_type', TaskComment::EVENT_COMMENT)->firstOrFail()->body)
        ->toContain('passed.')->toContain('whose status only its own actions move, so the runbook did not close it');
});

// --- record: the runbook closes itself ---------------------------------------------

test('when every step passes the runbook closes done', function () {
    $runbook = rbFile([rbStep('a'), rbStep('b')]);
    $runbooks = app(Runbooks::class);
    $user = dispatchMakeUser(9113);

    $runbooks->record($runbook, 'a', 'pass', null, $user);
    expect($runbook->fresh()->status)->toBe('open');

    $runbooks->record($runbook, 'b', 'skip', null, $user);
    $fresh = $runbook->fresh();
    expect($fresh->status)->toBe('done')
        ->and($fresh->comments()->where('event_type', TaskComment::EVENT_STATUS_CHANGE)->latest('id')->first()->body)
        ->toContain('All 2 steps settled: 1 passed, 1 skipped.');
});

test('when every step has an outcome and one failed the runbook is resolved, naming the failed steps', function () {
    $runbook = rbFile([rbStep('a'), rbStep('b'), rbStep('c')]);
    $runbooks = app(Runbooks::class);
    $user = dispatchMakeUser(9114);

    $runbooks->record($runbook, 'a', 'fail', 'No.', $user);
    $runbooks->record($runbook, 'b', 'pass', null, $user);
    $runbooks->record($runbook, 'c', 'fail', 'Also no.', $user);

    $fresh = $runbook->fresh();
    $event = $fresh->comments()->where('event_type', TaskComment::EVENT_STATUS_CHANGE)->latest('id')->firstOrFail();
    expect($fresh->status)->toBe('resolved')
        ->and($event->body)->toContain('Steps failed: a, c')
        ->and($event->meta['note'])->toContain('a, c');

    expect(fn () => $runbooks->record($fresh, 'b', 'pass', null, $user))->toThrow(InvalidArgumentException::class, 'is closed');
});

test('a vocabulary with no `resolved` status leaves a failed runbook open and says so', function () {
    config(['dispatch.workflow.statuses' => ['triage', 'open', 'in_progress', 'verifying', 'backburner', 'done', 'declined']]);
    $runbook = rbFile([rbStep('a')]);

    app(Runbooks::class)->record($runbook, 'a', 'fail', 'No.', dispatchMakeUser(9115));

    expect($runbook->fresh()->status)->toBe('open')
        ->and($runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->firstOrFail()->body)
        ->toContain('no `resolved` status, so the runbook stays open');
});

test('a person may decline a stale runbook: its status is not locked, only Claim is hidden', function () {
    $runbook = rbFile([rbStep('a')]);
    $view = app(TaskActions::class)->describe($runbook, dispatchMakeUser(9116));

    expect($view['hides'])->toBe(['claim'])->and($view['locks_status'])->toBeFalse();

    $fresh = $runbook->fresh();
    $fresh->status = 'declined';
    $fresh->save();
    expect($fresh->fresh()->status)->toBe('declined');
});

// --- actions + panel -----------------------------------------------------------------

test('the actions: staff see pass / fail / skip over the open steps, an agent only the agent steps, nobody once closed', function () {
    $runbook = rbFile([rbStep('p'), rbStep('g', [], ['actor' => 'agent'])]);
    $actions = app(TaskActions::class);

    $person = dispatchMakeUser(9117);
    $staff = $actions->describe($runbook, $person)['actions'];
    expect(array_column($staff, 'key'))->toBe(['pass', 'fail', 'skip'])
        ->and(array_column($staff, 'style'))->toBe(['primary', 'danger', 'secondary'])
        ->and(array_column($staff, 'agent_allowed'))->toBe([true, true, true])
        ->and(array_column($staff[0]['inputs'][0]['options'], 'value'))->toBe(['p', 'g'])
        ->and($staff[0]['inputs'][0]['options'][0]['label'])->toBe('p: Open the order p.')
        ->and($staff[0]['inputs'][0]['required'])->toBeTrue()
        ->and($staff[0]['inputs'][1]['required'])->toBeFalse()
        ->and($staff[1]['inputs'][1]['required'])->toBeTrue();

    $agent = $actions->describe($runbook, null, true)['actions'];
    expect(array_column($agent[0]['inputs'][0]['options'], 'value'))->toBe(['g']);

    app(Runbooks::class)->record($runbook, 'g', 'pass', null, null);
    expect($actions->describe($runbook->fresh(), null, true)['actions'])->toBe([])
        ->and(array_column($actions->describe($runbook->fresh(), $person)['actions'][0]['inputs'][0]['options'], 'value'))->toBe(['p']);

    app(Runbooks::class)->record($runbook, 'p', 'pass', null, $person);
    expect($actions->describe($runbook->fresh(), $person)['actions'])->toBe([]);
});

test('perform runs through the action path, answers with the count, and a fail needs its note', function () {
    $runbook = rbFile([rbStep('a'), rbStep('b'), rbStep('c')]);
    $staff = dispatchMakeUser(9118);
    $actions = app(TaskActions::class);

    expect($actions->perform($runbook, 'pass', $staff, ['step' => 'a']))->toBe('Step a passed. 1 of 3 settled.');
    expect(fn () => $actions->perform($runbook->fresh(), 'fail', $staff, ['step' => 'b']))->toThrow(TaskActionRefused::class, 'needs `note`');
    expect($actions->perform($runbook->fresh(), 'fail', $staff, ['step' => 'b', 'note' => 'No.']))->toBe('Step b failed. 2 of 3 settled.')
        ->and($actions->perform($runbook->fresh(), 'skip', $staff, ['step' => 'c']))->toBe('Step c skipped. 3 of 3 settled.')
        ->and($runbook->fresh()->status)->toBe('resolved');

    expect(fn () => $actions->perform($runbook->fresh(), 'pass', $staff, ['step' => 'a']))->toThrow(TaskActionRefused::class); // closed: nothing offered
});

test('the panel carries the documented shape, a row per step, and the rich steps with their urls', function () {
    config(['dispatch.runbook.hosts' => ['dev' => 'https://dev.example.test/', 'production' => null]]);
    $runbook = rbFile([
        rbStep('a', [], ['note' => 'Fresh order.']),
        rbStep('b', [], ['host' => 'production', 'path' => '/orders/9']),
        rbStep('c', [], ['kind' => 'command', 'path' => null, 'do' => 'Run it.']),
    ]);
    app(Runbooks::class)->record($runbook, 'a', 'pass', 'Looked right.', $tammy = dispatchMakeUser(9119, ['name' => 'Tammy']));

    $panel = app(TaskActions::class)->describe($runbook->fresh(), $tammy)['panel'];

    expect($panel['title'])->toBe('Runbook')
        ->and($panel['state'])->toBe('1 of 3 settled')
        ->and($panel['next'])->toBe('b')
        ->and($panel['totals'])->toBe(['steps' => 3, 'settled' => 1, 'passed' => 1, 'failed' => 0, 'skipped' => 0, 'open' => 2])
        ->and($panel['rows'])->toHaveCount(3)
        ->and($panel['rows'][0])->toBe(['label' => 'pass · dev', 'value' => 'Open the order a.', 'url' => 'https://dev.example.test/orders/9'])
        ->and($panel['rows'][1])->toBe(['label' => 'open · production', 'value' => 'Open the order b.', 'emphasis' => true, 'url' => '/orders/9'])
        ->and($panel['rows'][2])->toBe(['label' => 'open · dev', 'value' => 'Run it.']);

    expect($panel['steps'])->toHaveCount(3)
        ->and($panel['steps'][0])->toMatchArray([
            'id' => 'a', 'about' => [], 'host' => 'dev', 'kind' => 'page', 'actor' => 'person', 'path' => '/orders/9',
            'do' => 'Open the order a.', 'expect' => 'The total reads 12.00.', 'step_note' => 'Fresh order.',
            'outcome' => 'pass', 'by' => 'Tammy', 'note' => 'Looked right.', 'url' => 'https://dev.example.test/orders/9',
        ])
        ->and($panel['steps'][0]['at'])->toBeString()
        ->and($panel['steps'][1])->toMatchArray(['outcome' => null, 'by' => null, 'at' => null, 'note' => null, 'url' => '/orders/9'])
        ->and($panel['steps'][2]['url'])->toBeNull();
});

test('the full task shape of a runbook carries the kind block with its panel steps', function () {
    $runbook = rbFile([rbStep('a')]);

    $shape = TaskPresenter::toArray($runbook->fresh()->load('labels'), true) + [
        'kind' => app(TaskActions::class)->describe($runbook->fresh(), null, true),
    ];

    expect($shape['context']['runbook']['version'])->toBe(1)
        ->and($shape['labels'])->toContain('kind:runbook')
        ->and($shape['kind']['key'])->toBe('runbook')
        ->and($shape['kind']['locks_status'])->toBeFalse()
        ->and($shape['kind']['panel']['steps'][0]['id'])->toBe('a')
        ->and(TaskPresenter::schema())->toHaveKey('runbook')
        ->and(TaskPresenter::schema()['runbook']['step'])->toHaveKeys(['id', 'about', 'host', 'kind', 'actor', 'path', 'do', 'expect', 'note'])
        ->and(TaskPresenter::schema()['event_types'])->toContain('runbook_step');
});
