<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Sgrjr\Dispatch\Models\AgentSession;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Models\TaskComment;
use Sgrjr\Dispatch\Services\AgentSessionService;
use Sgrjr\Dispatch\Services\DispatchTaskService;
use Sgrjr\Dispatch\Services\Runbooks;

/*
 * v0.13.0 — the runbook on the agent surfaces: `dispatch:runbook` (local, --dry-run,
 * --remote), POST agent/runbook behind the `runbook` scope, and recording an outcome
 * through the existing `perform` verb (locally and over the API).
 */

beforeEach(function () {
    dispatchFakeUsers();
    config([
        'dispatch.agent.remote.url' => 'https://agent.example.test/api/dispatch/agent',
        'dispatch.agent.remote.token_path' => sys_get_temp_dir().'/dispatch-runbook-test-'.uniqid().'.json',
    ]);
});

afterEach(function () {
    @unlink(config('dispatch.agent.remote.token_path'));
});

function rbaToken(array $scopes = ['runbook', 'perform', 'show']): string
{
    static $approver = 9300;
    $approver++;
    $svc = app(AgentSessionService::class);
    $req = $svc->request('claude-runbook', 'work the backlog');
    $svc->approve(AgentSession::where('public_id', $req['public_id'])->firstOrFail(), dispatchMakeUser($approver)->id, null, $scopes);

    return $svc->poll($req['public_id'], $req['device_code'])['token'];
}

function rbaSteps(array $about = []): array
{
    return [
        ['id' => 'p1', 'about' => $about, 'host' => 'dev', 'kind' => 'page', 'actor' => 'person', 'path' => '/orders/9', 'do' => 'Open it.', 'expect' => 'It opens.'],
        ['id' => 'g1', 'about' => $about, 'host' => 'dev', 'kind' => 'command', 'actor' => 'agent', 'do' => 'Run it.', 'expect' => 'It runs.'],
    ];
}

/** Write a steps file in the temp dir and return its path. */
function rbaFile(array $doc): string
{
    $path = sys_get_temp_dir().'/dispatch-runbook-steps-'.uniqid().'.json';
    file_put_contents($path, json_encode($doc));

    return $path;
}

// --- the CLI, local ---------------------------------------------------------------

test('dispatch:runbook files a runbook locally from a JSON file, --title overriding the file', function () {
    $checked = app(DispatchTaskService::class)->create(['title' => 'Checked', 'status' => 'verifying']);
    $path = rbaFile(['title' => 'From the file', 'steps' => rbaSteps([$checked->code])]);

    expect(Artisan::call('dispatch:runbook', ['file' => $path, '--title' => 'From the flag', '--priority' => 'high', '--label' => ['area:orders'], '--json' => true]))->toBe(0);

    $out = dispatchJson(Artisan::output());
    $runbook = Task::query()->where('code', $out['code'])->firstOrFail();
    expect($out['title'])->toBe('From the flag')
        ->and($out['priority'])->toBe('high')
        ->and($out['labels'])->toContain('kind:runbook', 'area:orders')
        ->and($runbook->context['runbook']['steps'])->toHaveCount(2)
        ->and(Task::query()->count())->toBe(2);
});

test('dispatch:runbook accepts a bare list of steps and refuses a bad file with the message', function () {
    expect(Artisan::call('dispatch:runbook', ['file' => rbaFile(rbaSteps()), '--title' => 'Bare list']))->toBe(0);

    expect(Artisan::call('dispatch:runbook', ['file' => rbaFile(['title' => 'Bad', 'steps' => [['id' => 'x']]])]))->toBe(1);
    expect(Artisan::output())->toContain('step `x`: host is required');

    expect(Artisan::call('dispatch:runbook', ['file' => '/no/such/file.json']))->toBe(1);
    expect(Task::query()->count())->toBe(1);
});

test('dispatch:runbook --dry-run validates and prints the plan without writing', function () {
    $verifying = app(DispatchTaskService::class)->create(['title' => 'Checked', 'status' => 'verifying']);
    $open = app(DispatchTaskService::class)->create(['title' => 'Open', 'status' => 'open']);
    $path = rbaFile(['title' => 'Plan', 'steps' => rbaSteps([$verifying->code, $open->code])]);

    expect(Artisan::call('dispatch:runbook', ['file' => $path, '--dry-run' => true]))->toBe(0);
    $text = Artisan::output();
    expect($text)->toContain('Dry run')->toContain('2 steps (dev 2)')
        ->toContain("{$verifying->code}: steps p1, g1 (verifying) — closes done when every one passes")
        ->toContain("{$open->code}: steps p1, g1 (open) — stays as it is");

    expect(Artisan::call('dispatch:runbook', ['file' => $path, '--dry-run' => true, '--json' => true]))->toBe(0);
    $plan = dispatchJson(Artisan::output());
    expect($plan['dry_run'])->toBeTrue()
        ->and($plan['plan']['steps'])->toBe(2)
        ->and(collect($plan['plan']['about'])->firstWhere('code', $verifying->code)['would_close'])->toBeTrue()
        ->and(Task::query()->count())->toBe(2);

    // A dry run refuses what a real one would.
    expect(Artisan::call('dispatch:runbook', ['file' => rbaFile(['title' => 'x', 'steps' => rbaSteps()]), '--dry-run' => true]))->toBe(1);
});

test('dispatch:perform records an outcome on a runbook locally: an agent step yes, a person step refused', function () {
    $checked = app(DispatchTaskService::class)->create(['title' => 'Checked', 'status' => 'verifying']);
    $runbook = app(Runbooks::class)->file(['title' => 'Check', 'steps' => rbaSteps([$checked->code])]);

    expect(Artisan::call('dispatch:perform', ['code' => $runbook->code, 'action' => 'pass', '--input' => ['step=p1'], '--local' => true]))->toBe(1);
    expect(Artisan::output())->toContain('only a person may record this step');

    expect(Artisan::call('dispatch:perform', ['code' => $runbook->code, 'action' => 'pass', '--input' => ['step=g1', 'note=Ran fine'], '--local' => true]))->toBe(0);
    expect(Artisan::output())->toContain('Step g1 passed. 1 of 2 settled.');

    $state = app(Runbooks::class)->state($runbook);
    expect(collect($state['steps'])->pluck('outcome', 'id')->all())->toBe(['p1' => null, 'g1' => 'pass'])
        ->and($checked->fresh()->status)->toBe('verifying')
        ->and($runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->count())->toBe(1);
});

// --- the CLI, remote ----------------------------------------------------------------

test('dispatch:runbook --remote posts the payload to agent/runbook and prints the task', function () {
    seedAgentToken();
    Http::fake(['agent.example.test/*' => Http::response(['task' => ['code' => 'TASK-950', 'title' => 'Remote'], 'plan' => ['title' => 'Remote', 'steps' => 2, 'hosts' => ['dev' => 2], 'about' => []]], 201)]);

    expect(Artisan::call('dispatch:runbook', [
        'file' => rbaFile(['title' => 'Remote', 'steps' => rbaSteps()]), '--lane' => 'ops', '--assign' => 'a@example.test', '--label' => ['x'], '--remote' => true, '--json' => true,
    ]))->toBe(0);

    expect(dispatchJson(Artisan::output())['code'])->toBe('TASK-950')
        ->and(Task::query()->count())->toBe(0);
    Http::assertSent(fn ($r) => $r->method() === 'POST'
        && str_contains($r->url(), '/api/dispatch/agent/runbook')
        && $r->data()['title'] === 'Remote'
        && count($r->data()['steps']) === 2
        && $r->data()['lane'] === 'ops'
        && $r->data()['assignee'] === 'a@example.test'
        && $r->data()['labels'] === ['x']
        && ! array_key_exists('dry_run', $r->data()));
});

test('dispatch:runbook --remote --dry-run sends dry_run, and sticky remote applies with --local overriding', function () {
    seedAgentToken();
    Http::fake(['agent.example.test/*' => Http::response(['dry_run' => true, 'plan' => ['title' => 'P', 'steps' => 2, 'hosts' => ['dev' => 2], 'about' => []]], 200)]);
    $path = rbaFile(['title' => 'Plan', 'steps' => rbaSteps()]);

    // No --remote: the active session token makes it sticky-remote.
    expect(Artisan::call('dispatch:runbook', ['file' => $path, '--dry-run' => true, '--json' => true]))->toBe(0);
    expect(dispatchJson(Artisan::output())['dry_run'])->toBeTrue();
    Http::assertSent(fn ($r) => $r->data()['dry_run'] === true);

    // --local forces the local DB, and writes there.
    Http::fake();
    expect(Artisan::call('dispatch:runbook', ['file' => $path, '--local' => true, '--json' => true]))->toBe(0);
    expect(Task::query()->count())->toBe(1);
    Http::assertNothingSent();
});

// --- the agent API ------------------------------------------------------------------

test('POST agent/runbook files a runbook with the session scope and attributes it to the agent', function () {
    $checked = app(DispatchTaskService::class)->create(['title' => 'Checked', 'status' => 'verifying']);

    $res = $this->withToken(rbaToken())->postJson('api/dispatch/agent/runbook', [
        'title' => 'Check the totals', 'steps' => rbaSteps([$checked->code]), 'labels' => ['area:orders'],
    ])->assertCreated();

    $runbook = Task::query()->where('code', $res->json('task.code'))->firstOrFail();
    expect($res->json('plan.steps'))->toBe(2)
        ->and($res->json('plan.about.0.would_close'))->toBeTrue()
        ->and($runbook->context['runbook']['steps'][1]['id'])->toBe('g1')
        ->and($runbook->context['agent']['agent_name'])->toBe('claude-runbook')
        ->and($runbook->labels->pluck('name')->all())->toContain('kind:runbook', 'area:orders');
});

test('POST agent/runbook needs the runbook scope', function () {
    $this->withToken(rbaToken(['show', 'perform']))->postJson('api/dispatch/agent/runbook', ['title' => 'Nope', 'steps' => rbaSteps()])->assertStatus(403);

    expect(workTaskCount())->toBe(0);
});

test('POST agent/runbook refuses a bad runbook with the readable message, and dry_run writes nothing', function () {
    $token = rbaToken();

    $this->withToken($token)->postJson('api/dispatch/agent/runbook', ['title' => 'Bad', 'steps' => [['id' => 'a', 'host' => 'dev']]])
        ->assertStatus(422)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'step `a`: kind must be one of'));

    $this->withToken($token)->postJson('api/dispatch/agent/runbook', ['title' => 'Plan', 'steps' => rbaSteps(), 'dry_run' => true])
        ->assertOk()->assertJsonPath('dry_run', true)->assertJsonPath('plan.steps', 2);

    expect(workTaskCount())->toBe(0);
});

test('the runbook scope is in the default verbs and the shipped list', function () {
    expect(config('dispatch.agent.verbs'))->toContain('runbook')
        ->and(AgentSessionService::KNOWN_VERBS)->toContain('runbook')
        ->and(config('dispatch.task_kinds.runbook'))->toBe(\Sgrjr\Dispatch\Kinds\RunbookKind::class);
});

test('an agent records an outcome through perform: an agent step is recorded, a person step is a 403', function () {
    $checked = app(DispatchTaskService::class)->create(['title' => 'Checked', 'status' => 'verifying']);
    $runbook = app(Runbooks::class)->file(['title' => 'Check', 'steps' => rbaSteps([$checked->code])]);
    $token = rbaToken();

    $refused = $this->withToken($token)->postJson('api/dispatch/agent/perform', ['code' => $runbook->code, 'action' => 'pass', 'input' => ['step' => 'p1']])
        ->assertStatus(403);
    expect($refused->json('message'))->toContain('only a person may record this step');

    // `fail` without its note is a 422.
    $this->withToken($token)->postJson('api/dispatch/agent/perform', ['code' => $runbook->code, 'action' => 'fail', 'input' => ['step' => 'g1']])->assertStatus(422);

    $this->withToken($token)->postJson('api/dispatch/agent/perform', ['code' => $runbook->code, 'action' => 'pass', 'input' => ['step' => 'g1', 'note' => 'Ran fine']])
        ->assertOk()->assertJsonPath('message', 'Step g1 passed. 1 of 2 settled.')
        ->assertJsonPath('task.kind.panel.state', '1 of 2 settled');

    $event = $runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->firstOrFail();
    expect($runbook->comments()->where('event_type', TaskComment::EVENT_RUNBOOK_STEP)->count())->toBe(1)
        ->and($event->meta)->toMatchArray(['runbook_step' => 'g1', 'outcome' => 'pass', 'note' => 'Ran fine', 'agent_name' => 'claude-runbook'])
        ->and($event->meta['agent_session_id'])->toBeString()
        ->and($checked->comments()->where('event_type', TaskComment::EVENT_COMMENT)->count())->toBe(1);

    // The agent's `show` carries the kind block with the open step.
    $kind = $this->withToken($token)->getJson('api/dispatch/agent/show/'.$runbook->code)->assertOk()->json('task.kind');
    expect($kind['key'])->toBe('runbook')
        ->and($kind['actions'])->toBe([]) // the only agent step is recorded
        ->and($kind['panel']['next'])->toBe('p1')
        ->and($kind['panel']['steps'][0]['actor'])->toBe('person')
        ->and($kind['panel']['steps'][1]['outcome'])->toBe('pass');
});
