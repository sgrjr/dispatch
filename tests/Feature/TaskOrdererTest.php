<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Sgrjr\Dispatch\Contracts\TaskOrderer;
use Sgrjr\Dispatch\Models\AgentSession;
use Sgrjr\Dispatch\Models\Focus;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Services\AgentSessionService;
use Sgrjr\Dispatch\Services\DispatchTaskService;
use Sgrjr\Dispatch\Support\DefaultTaskOrderer;

/*
 * The ordering seam (`dispatch.contracts.orderer`). Two promises:
 * the default is the package's own order (FocusTest pins that order in
 * detail; here only that the default IS what is bound), and a host orderer
 * replaces the order on every surface at once: the CLI verbs and the agent
 * API read the same one.
 */

beforeEach(fn () => dispatchFakeUsers());

/** Newest first, and no Focus steering: the opposite of the default on both counts. */
class NewestFirstOrderer implements TaskOrderer
{
    public function forNext(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }

    public function forQueue(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }

    public function pick(bool $steer, Closure $candidates): ?Task
    {
        return $candidates()->first();
    }
}

function ordererApiToken(): string
{
    static $approverId = 93000;
    $approverId++;

    $svc = app(AgentSessionService::class);
    $req = $svc->request('claude-orderer', 'work the backlog');
    $session = AgentSession::where('public_id', $req['public_id'])->firstOrFail();
    $svc->approve($session, dispatchMakeUser($approverId)->id, null, null);

    return $svc->poll($req['public_id'], $req['device_code'])['token'];
}

/** @return array<string,Task> blocker first by priority, low last; ids ascend in this order. */
function ordererFixture(): array
{
    $svc = app(DispatchTaskService::class);

    return [
        'blocker' => $svc->create(['title' => 'a blocker', 'status' => 'open', 'priority' => 'blocker']),
        'medium' => $svc->create(['title' => 'a medium', 'status' => 'open', 'priority' => 'medium']),
        'low' => $svc->create(['title' => 'a low', 'status' => 'open', 'priority' => 'low'], ['area:billing']),
    ];
}

test('the default orderer is bound, and a config published before the seam still gets it', function () {
    expect(app(TaskOrderer::class))->toBeInstanceOf(DefaultTaskOrderer::class);

    // A host whose published `contracts` array has no `orderer` key.
    $contracts = config('dispatch.contracts');
    unset($contracts['orderer']);
    config(['dispatch.contracts' => $contracts]);
    app()->forgetInstance(TaskOrderer::class);

    expect(app(TaskOrderer::class))->toBeInstanceOf(DefaultTaskOrderer::class);
});

test('the default order is priority, position, id on every surface', function () {
    $f = ordererFixture();
    $token = ordererApiToken();
    $expected = [$f['blocker']->code, $f['medium']->code, $f['low']->code];

    Artisan::call('dispatch:queue', ['--json' => true]);
    expect(array_column(json_decode(Artisan::output(), true), 'code'))->toBe($expected);

    Artisan::call('dispatch:next', ['--json' => true]);
    expect(json_decode(Artisan::output(), true)['code'])->toBe($f['blocker']->code);

    $api = $this->withToken($token)->getJson('api/dispatch/agent/queue')->assertOk()->json('tasks');
    expect(array_column($api, 'code'))->toBe($expected);

    $this->withToken($token)->getJson('api/dispatch/agent/next')
        ->assertOk()->assertJsonPath('task.code', $f['blocker']->code);
    $this->withToken($token)->postJson('api/dispatch/agent/claim')
        ->assertOk()->assertJsonPath('task.code', $f['blocker']->code);
});

test('a bound orderer replaces the order on the CLI verbs and the agent API alike', function () {
    config(['dispatch.contracts.orderer' => NewestFirstOrderer::class]);
    app()->forgetInstance(TaskOrderer::class);

    $f = ordererFixture();
    $token = ordererApiToken();
    $expected = [$f['low']->code, $f['medium']->code, $f['blocker']->code];

    // CLI
    Artisan::call('dispatch:queue', ['--json' => true]);
    expect(array_column(json_decode(Artisan::output(), true), 'code'))->toBe($expected);

    Artisan::call('dispatch:next', ['--json' => true]);
    expect(json_decode(Artisan::output(), true)['code'])->toBe($f['low']->code);

    // Agent API
    $api = $this->withToken($token)->getJson('api/dispatch/agent/queue')->assertOk()->json('tasks');
    expect(array_column($api, 'code'))->toBe($expected);

    $this->withToken($token)->getJson('api/dispatch/agent/next')
        ->assertOk()->assertJsonPath('task.code', $f['low']->code);

    // claim drains in the orderer's order: API first, then the CLI verb, then the service.
    $this->withToken($token)->postJson('api/dispatch/agent/claim')
        ->assertOk()->assertJsonPath('task.code', $f['low']->code);

    Artisan::call('dispatch:claim', ['--json' => true]);
    // (claim --json prints the closing command after the JSON, so match the code.)
    expect(Artisan::output())->toContain('"code": "'.$f['medium']->code.'"');

    expect(app(DispatchTaskService::class)->claim()?->code)->toBe($f['blocker']->code);
});

test('a bound orderer owns the pick: an active Focus no longer steers', function () {
    $f = ordererFixture();
    Focus::create(['name' => 'Billing', 'filters' => ['labels' => ['area:billing']], 'is_active' => true]);
    $svc = app(DispatchTaskService::class);

    // Default: the focus steers to the billing task over the blocker.
    expect($svc->nextCandidate()?->code)->toBe($f['low']->code)
        ->and($svc->nextCandidate([], null, false)?->code)->toBe($f['blocker']->code);

    // An orderer that sorts by priority but does not steer.
    app()->instance(TaskOrderer::class, new class extends DefaultTaskOrderer
    {
        public function pick(bool $steer, Closure $candidates): ?Task
        {
            return $candidates()->first();
        }
    });

    expect($svc->nextCandidate()?->code)->toBe($f['blocker']->code)
        ->and($svc->claim()?->code)->toBe($f['blocker']->code);
});

test('a task held by the agent holder is served first whatever the orderer says', function () {
    $holder = dispatchMakeUser(93900);
    config(['dispatch.agent.holder' => $holder->id]);
    app()->forgetInstance(\Sgrjr\Dispatch\Support\AgentHolder::class);

    config(['dispatch.contracts.orderer' => NewestFirstOrderer::class]);
    app()->forgetInstance(TaskOrderer::class);

    $svc = app(DispatchTaskService::class);
    $held = $svc->create(['title' => 'handed to an agent', 'status' => 'open', 'priority' => 'low']);
    $held->assignee_user_id = $holder->id;
    $held->save();
    $newer = $svc->create(['title' => 'newer', 'status' => 'open', 'priority' => 'high']);

    expect($svc->nextCandidate()?->code)->toBe($held->code)
        ->and($svc->claim()?->code)->toBe($held->code)
        ->and($svc->claim()?->code)->toBe($newer->code);
});
