<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Sgrjr\Dispatch\Contracts\LaneResolver;
use Sgrjr\Dispatch\Livewire\TaskShow;
use Sgrjr\Dispatch\Models\AgentSession;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Models\TaskComment;
use Sgrjr\Dispatch\Models\TaskLink;
use Sgrjr\Dispatch\Notifications\TaskUpdate;
use Sgrjr\Dispatch\Services\AgentSessionService;
use Sgrjr\Dispatch\Services\DispatchBatchService;
use Sgrjr\Dispatch\Services\DispatchTaskService;
use Sgrjr\Dispatch\Support\NullLaneResolver;
use Sgrjr\Dispatch\Support\TaskPresenter;
use Livewire\Livewire;

/*
 * TASK-997 part B — the ball: the hand-off (pass/ask) and real task->task
 * blocked-by links. Builds on part A (lanes — see LanesTest.php); the ball
 * contract (rulings R15/R22) is the spec this file exercises.
 */

beforeEach(fn () => dispatchFakeUsers());

/**
 * A dedicated fake LaneResolver for THIS file — deliberately NOT named
 * bindFakeLaneResolver() (LanesTest.php already defines that top-level
 * function; Pest loads every Feature file into one process, so a same-named
 * function here would fatal with "Cannot redeclare", and running this file
 * alone would leave LanesTest.php's helper undefined either way).
 *
 * Two lanes: `ops` (with a `ops:triage` sub-lane) and `support`.
 *
 * @param  array<int,array<int,string>>  $lanesByUser
 */
function bindHandoffLaneResolver(array $lanesByUser = []): void
{
    app()->singleton(LaneResolver::class, fn () => new class($lanesByUser) implements LaneResolver
    {
        private array $allLanes = ['ops', 'ops:triage', 'support'];

        public function __construct(private array $lanesByUser) {}

        public function isLane(string $lane): bool
        {
            return in_array($lane, $this->allLanes, true);
        }

        public function label(string $lane): ?string
        {
            return match ($lane) {
                'ops' => 'Ops',
                'ops:triage' => 'Ops · Triage',
                'support' => 'Support',
                default => null,
            };
        }

        public function lanes(): array
        {
            return $this->allLanes;
        }

        public function lanesFor(Authenticatable $user): array
        {
            return $this->lanesByUser[$user->getAuthIdentifier()] ?? [];
        }

        public function lanesManagedBy(Authenticatable $user): array
        {
            return [];
        }

        public function memberIds(string $lane): array
        {
            return [];
        }

        public function canRoute(Authenticatable $user): bool
        {
            return false;
        }
    });
}

/** Mint an approved agent session token scoped to $scopes (defaults to just 'handoff'). */
function handoffAgentToken(?array $scopes = ['handoff']): string
{
    static $approverId = 93000;
    $approverId++;

    $svc = app(AgentSessionService::class);
    $req = $svc->request('claude-remote', 'handoff');
    $session = AgentSession::where('public_id', $req['public_id'])->firstOrFail();
    $svc->approve($session, dispatchMakeUser($approverId)->id, null, $scopes);

    return $svc->poll($req['public_id'], $req['device_code'])['token'];
}

// --- migration / model / relations ---------------------------------------

test('the dispatch_task_links table exists, and TaskLink round-trips', function () {
    expect(\Illuminate\Support\Facades\Schema::hasTable('dispatch_task_links'))->toBeTrue();

    $a = app(DispatchTaskService::class)->create(['title' => 'a']);
    $b = app(DispatchTaskService::class)->create(['title' => 'b']);

    TaskLink::create(['task_id' => $a->id, 'blocked_by_task_id' => $b->id]);
    $link = TaskLink::firstOrFail();

    expect($link->kind)->toBe(TaskLink::KIND_BLOCKS) // the column DEFAULT, applied by the DB
        ->and($link->task_id)->toBe($a->id)
        ->and($link->blocked_by_task_id)->toBe($b->id);
});

test('Task::blockedBy()/blocks() are inverse relations', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);
    $b = $tasks->create(['title' => 'b']);

    $tasks->linkBlockedBy($a, $b);

    expect($a->blockedBy->pluck('code')->all())->toBe([$b->code])
        ->and($b->blocks->pluck('code')->all())->toBe([$a->code]);
});

test('scopeBlocked/scopeUnblocked reflect only ACTIVE (non-terminal) blockers', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a', 'status' => 'open']);
    $blocker = $tasks->create(['title' => 'blocker', 'status' => 'open']);

    $tasks->linkBlockedBy($a, $blocker);

    expect(Task::blocked()->pluck('id')->all())->toContain($a->id)
        ->and(Task::unblocked()->pluck('id')->all())->not->toContain($a->id);

    $blocker->status = 'done';
    $blocker->save();

    expect(Task::blocked()->pluck('id')->all())->not->toContain($a->id)
        ->and(Task::unblocked()->pluck('id')->all())->toContain($a->id);
});

// --- linkBlockedBy: self-link / cycle refused -----------------------------

test('linkBlockedBy refuses a self-link', function () {
    $task = app(DispatchTaskService::class)->create(['title' => 'x']);

    expect(fn () => app(DispatchTaskService::class)->linkBlockedBy($task, $task))
        ->toThrow(InvalidArgumentException::class);
});

test('linkBlockedBy refuses a transitive cycle', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);
    $b = $tasks->create(['title' => 'b']);
    $c = $tasks->create(['title' => 'c']);

    // a is blocked-by b, b is blocked-by c.
    $tasks->linkBlockedBy($a, $b);
    $tasks->linkBlockedBy($b, $c);

    // c blocked-by a would close the loop (a -> b -> c -> a).
    expect(fn () => $tasks->linkBlockedBy($c, $a))->toThrow(InvalidArgumentException::class);

    expect(TaskLink::where('task_id', $c->id)->where('blocked_by_task_id', $a->id)->exists())->toBeFalse();
});

test('linkBlockedBy is idempotent — re-linking the same pair returns the existing row', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);
    $b = $tasks->create(['title' => 'b']);

    $first = $tasks->linkBlockedBy($a, $b);
    $second = $tasks->linkBlockedBy($a, $b);

    expect($second->id)->toBe($first->id)
        ->and(TaskLink::count())->toBe(1);
});

// --- handoff(): PASS, same lane -------------------------------------------

test('handoff PASS within the same lane moves the ball on the SAME task with ONE assignee_change event', function () {
    bindHandoffLaneResolver(lanesByUser: [201 => ['ops'], 202 => ['ops']]);
    $from = dispatchMakeUser(201);
    $to = dispatchMakeUser(202);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $from->id]);
    $countBefore = Task::count();

    $result = app(DispatchTaskService::class)->handoff($task, $to, $from, ['note' => 'your turn']);

    expect($result->code)->toBe($task->code)
        ->and($result->assignee_user_id)->toBe(202)
        ->and($result->lane)->toBe('ops')
        ->and(Task::count())->toBe($countBefore);

    $event = $task->fresh()->comments()->where('event_type', TaskComment::EVENT_ASSIGNEE_CHANGE)->firstOrFail();
    expect($event->meta['note'])->toBe('your turn');
});

test('handoff still works for a plain reassignment with the INERT NullLaneResolver bound', function () {
    // No bindHandoffLaneResolver() call — exercises the real shipped default.
    expect(app(LaneResolver::class))->toBeInstanceOf(NullLaneResolver::class);

    $tasks = app(DispatchTaskService::class);
    $from = dispatchMakeUser(210);
    $to = dispatchMakeUser(211);
    $task = $tasks->create(['title' => 'x', 'assignee_user_id' => $from->id]); // unrouted — the only lane state possible under NullLaneResolver
    $countBefore = Task::count();

    $result = $tasks->handoff($task, $to, $from);

    expect($result->code)->toBe($task->code)
        ->and($result->assignee_user_id)->toBe(211)
        ->and($result->lane)->toBeNull()
        ->and(Task::count())->toBe($countBefore); // nothing was minted — "nothing can create a lane"
});

// --- handoff(): PASS, cross-lane -------------------------------------------

test('R33: handoff PASS across lanes moves the SAME task into the recipient\'s lane — nothing minted, nothing closed', function () {
    bindHandoffLaneResolver(lanesByUser: [220 => ['ops'], 221 => ['support']]);
    $from = dispatchMakeUser(220);
    $to = dispatchMakeUser(221);
    $task = app(DispatchTaskService::class)->create([
        'title' => 'cross-lane work',
        'lane' => 'ops',
        'status' => 'in_progress',
        'assignee_user_id' => $from->id,
        'conversation_id' => 555,
    ]);
    $countBefore = Task::count();

    $result = app(DispatchTaskService::class)->handoff($task, $to, $from, ['note' => 'over to you']);

    expect($result->code)->toBe($task->code)
        ->and(Task::count())->toBe($countBefore)
        ->and($result->lane)->toBe('support')
        ->and($result->assignee_user_id)->toBe(221)
        ->and($result->conversation_id)->toBe(555)
        ->and($result->title)->toBe('cross-lane work')
        ->and($result->status)->toBe('in_progress'); // the work is not done — it changed hands

    $lane = $result->comments()->where('event_type', TaskComment::EVENT_LANE_CHANGE)->firstOrFail();
    expect($lane->meta)->toBe(['from' => 'ops', 'to' => 'support']);

    $event = $result->comments()->where('event_type', TaskComment::EVENT_HANDED_OFF)->firstOrFail();
    expect($event->meta['continued_as'])->toBe($task->code) // the ball continues on THIS task
        ->and($event->meta['from'])->toBe(220)
        ->and($event->meta['to'])->toBe(221)
        ->and($event->meta['from_lane'])->toBe('ops')
        ->and($event->meta['to_lane'])->toBe('support')
        ->and($event->meta['note'])->toBe('over to you')
        ->and($event->user_id)->toBe(220);
});

test('R33: a cross-lane pass keeps everything that hangs off the task — comments, priority, topic, labels', function () {
    bindHandoffLaneResolver(lanesByUser: [222 => ['ops'], 223 => ['support']]);
    $from = dispatchMakeUser(222);
    $to = dispatchMakeUser(223);
    $svc = app(DispatchTaskService::class);
    $task = $svc->create([
        'title' => 'about an account',
        'lane' => 'ops',
        'priority' => 'high',
        'topic_type' => 'account',
        'topic_id' => 'ACCT-1',
    ], ['arc:customer-plan-requests', 'request:cancel']);
    $task->recordEvent(TaskComment::EVENT_COMMENT, $from->id, [], 'Fixed in abc1234.');

    $result = $svc->handoff($task, $to, $from);

    // The drill that prompted R33: the passer's "Fixed in …" comment stayed on
    // a closed task the new holder never opened.
    expect($result->code)->toBe($task->code)
        ->and($result->comments()->where('event_type', TaskComment::EVENT_COMMENT)->pluck('body')->all())->toContain('Fixed in abc1234.')
        ->and($result->priority)->toBe('high')
        ->and($result->topic_type)->toBe('account')
        ->and($result->topic_id)->toBe('ACCT-1')
        ->and($result->labels->pluck('name')->sort()->values()->all())
        ->toBe(['arc:customer-plan-requests', 'request:cancel']);
});

test('handoff PASS with an ambiguous recipient lane throws "pick a lane"', function () {
    bindHandoffLaneResolver(lanesByUser: [230 => ['ops'], 231 => ['ops:triage', 'support']]);
    $from = dispatchMakeUser(230);
    $to = dispatchMakeUser(231);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops']);

    expect(fn () => app(DispatchTaskService::class)->handoff($task, $to, $from))
        ->toThrow(InvalidArgumentException::class);
});

test('handoff PASS honors an explicit lane pick, and rejects one the recipient doesn\'t work', function () {
    bindHandoffLaneResolver(lanesByUser: [235 => ['ops'], 236 => ['ops:triage', 'support']]);
    $from = dispatchMakeUser(235);
    $to = dispatchMakeUser(236);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops']);

    $result = app(DispatchTaskService::class)->handoff($task, $to, $from, ['lane' => 'support']);
    expect($result->lane)->toBe('support');

    $task2 = app(DispatchTaskService::class)->create(['title' => 'y', 'lane' => 'ops']);
    expect(fn () => app(DispatchTaskService::class)->handoff($task2, $to, $from, ['lane' => 'not-a-lane']))
        ->toThrow(InvalidArgumentException::class);
});

test('handoff PASS to a recipient who works NO lane at all moves the task into the no-department lane', function () {
    bindHandoffLaneResolver(lanesByUser: [240 => ['ops']]); // 241 works nothing
    $from = dispatchMakeUser(240);
    $to = dispatchMakeUser(241);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops']);

    $result = app(DispatchTaskService::class)->handoff($task, $to, $from);

    expect($result->code)->toBe($task->code)
        ->and($result->lane)->toBeNull()
        ->and($result->assignee_user_id)->toBe(241);
});

// --- handoff(): ASK ---------------------------------------------------------

test('handoff ASK always mints a linked task, even within the SAME lane, and blocks the asker\'s task', function () {
    bindHandoffLaneResolver(lanesByUser: [250 => ['ops'], 251 => ['ops']]);
    $asker = dispatchMakeUser(250);
    $recipient = dispatchMakeUser(251);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $asker->id]);

    $result = app(DispatchTaskService::class)->handoff($task, $recipient, $asker, ['ask' => true, 'note' => 'what\'s the status?']);

    // The ball never moves for an ask.
    expect($result->code)->toBe($task->code)
        ->and($result->fresh()->assignee_user_id)->toBe(250);

    $askTask = Task::query()->where('origin_type', 'task')->where('origin_id', $task->code)->firstOrFail();
    expect($askTask->lane)->toBe('ops')
        ->and($askTask->assignee_user_id)->toBe(251)
        ->and($askTask->title)->toBe('Question: x')
        ->and($askTask->description)->toBe("Asked from {$task->code}.\n\nwhat's the status?");

    expect($task->fresh()->blockedBy->pluck('code')->all())->toBe([$askTask->code]);

    // The ask is memorialized as an INTERNAL change-history comment (so it
    // shows wherever comments do, including comment-only views), carrying the
    // blocked-by link in its meta.
    $event = $task->fresh()->comments()
        ->where('event_type', TaskComment::EVENT_COMMENT)
        ->where('is_internal', true)
        ->firstOrFail();
    expect($event->meta['blocked_by'])->toBe($askTask->code)
        ->and($event->body)->toContain('Asked');
});

test('an ASK is filed as a QUESTION (v0.12.3); a vocabulary without the type, or ask_type null, inherits the asked-about type', function () {
    bindHandoffLaneResolver(lanesByUser: [256 => ['ops'], 257 => ['ops']]);
    $asker = dispatchMakeUser(256);
    $recipient = dispatchMakeUser(257);
    $svc = app(DispatchTaskService::class);
    $ask = function (string $title) use ($svc, $asker, $recipient) {
        $task = $svc->create(['title' => $title, 'type' => 'bug', 'lane' => 'ops', 'assignee_user_id' => $asker->id]);
        $svc->handoff($task, $recipient, $asker, ['ask' => true]);

        return Task::query()->where('origin_type', 'task')->where('origin_id', $task->code)->firstOrFail()->fresh();
    };

    expect($ask('a bug to ask about')->type)->toBe('question');

    config(['dispatch.workflow.ask_type' => null]);
    expect($ask('inherits when ask_type is null')->type)->toBe('bug');

    config(['dispatch.workflow.ask_type' => 'question', 'dispatch.workflow.types' => ['bug', 'feature']]);
    expect($ask('inherits when the vocabulary has no question')->type)->toBe('bug');
});

test('handoff ASK keeps the "Asked from" back-reference in the description even with a note, and marks the title as a question (TASK-1525)', function () {
    bindHandoffLaneResolver(lanesByUser: [254 => ['ops'], 255 => ['support']]);
    $asker = dispatchMakeUser(254);
    $recipient = dispatchMakeUser(255);
    $svc = app(DispatchTaskService::class);
    $task = $svc->create(['title' => 'Reprice the spring catalog', 'lane' => 'ops', 'assignee_user_id' => $asker->id]);

    // Without a note: the origin line alone.
    $svc->handoff($task, $recipient, $asker, ['ask' => true]);
    $bare = Task::query()->where('origin_type', 'task')->where('origin_id', $task->code)->firstOrFail();
    expect($bare->title)->toBe('Question: Reprice the spring catalog')
        ->and($bare->description)->toBe("Asked from {$task->code}.");

    // With a note: the origin line still leads; the note is its own paragraph.
    // (A note used to REPLACE the line, so the web board, emails and CLI
    // showed a task that looked identical to the one it asked about.)
    $svc->handoff($task, $recipient, $asker, ['ask' => true, 'note' => '  Which discount tier applies?  ']);
    $noted = Task::query()->where('origin_type', 'task')->where('origin_id', $task->code)->orderByDesc('id')->firstOrFail();
    expect($noted->id)->not->toBe($bare->id)
        ->and($noted->title)->toBe('Question: Reprice the spring catalog')
        ->and($noted->description)->toBe("Asked from {$task->code}.\n\nWhich discount tier applies?");

    // Asking about an ask does not stack the prefix.
    $svc->handoff($bare, $asker, $recipient, ['ask' => true, 'note' => 'which catalog?']);
    $nested = Task::query()->where('origin_type', 'task')->where('origin_id', $bare->code)->firstOrFail();
    expect($nested->title)->toBe('Question: Reprice the spring catalog')
        ->and($nested->description)->toBe("Asked from {$bare->code}.\n\nwhich catalog?");
});

test('handoff ASK on a title at the 255 limit still stores a 255-character question title', function () {
    bindHandoffLaneResolver(lanesByUser: [256 => ['ops'], 257 => ['support']]);
    $asker = dispatchMakeUser(256);
    $recipient = dispatchMakeUser(257);
    $svc = app(DispatchTaskService::class);
    $task = $svc->create(['title' => str_repeat('t', 255), 'lane' => 'ops', 'assignee_user_id' => $asker->id]);

    $svc->handoff($task, $recipient, $asker, ['ask' => true]);

    $askTask = Task::query()->where('origin_type', 'task')->where('origin_id', $task->code)->firstOrFail();
    expect(mb_strlen($askTask->title))->toBe(255)
        ->and($askTask->title)->toStartWith('Question: ')
        ->and($askTask->title)->toEndWith('…');
});

test('R33: a cross-lane pass never renames or rewrites the task — no "Passed from" line, no question marker', function () {
    bindHandoffLaneResolver(lanesByUser: [258 => ['ops'], 259 => ['support']]);
    $from = dispatchMakeUser(258);
    $to = dispatchMakeUser(259);
    $svc = app(DispatchTaskService::class);
    $task = $svc->create(['title' => 'the work', 'description' => 'what to do', 'lane' => 'ops', 'assignee_user_id' => $from->id]);

    $result = $svc->handoff($task, $to, $from, ['note' => 'your turn']);

    expect($result->title)->toBe('the work')
        ->and($result->description)->toBe('what to do'); // the note lives on the timeline
});

test('handoff ASK carries the topic but not the labels — a question ABOUT the work is not the work', function () {
    bindHandoffLaneResolver(lanesByUser: [252 => ['ops'], 253 => ['support']]);
    $asker = dispatchMakeUser(252);
    $recipient = dispatchMakeUser(253);
    $task = app(DispatchTaskService::class)->create([
        'title' => 'about an account',
        'lane' => 'ops',
        'topic_type' => 'account',
        'topic_id' => 'ACCT-2',
    ], ['source:widget', 'kind:investigate']);

    app(DispatchTaskService::class)->handoff($task, $recipient, $asker, ['ask' => true]);

    $askTask = Task::query()->where('origin_type', 'task')->where('origin_id', $task->code)->firstOrFail();
    expect($askTask->topic_type)->toBe('account')
        ->and($askTask->topic_id)->toBe('ACCT-2')
        // none of the asked-about task's labels; its only label is its own type (v0.12.3: an ask is a question)
        ->and($askTask->labels->pluck('name')->all())->toBe(['kind:question']);
});

test('handoff ASK never closes the asker\'s task', function () {
    bindHandoffLaneResolver(lanesByUser: [255 => ['ops'], 256 => ['support']]);
    $asker = dispatchMakeUser(255);
    $recipient = dispatchMakeUser(256);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'status' => 'open']);

    app(DispatchTaskService::class)->handoff($task, $recipient, $asker, ['ask' => true]);

    expect($task->fresh()->status)->toBe('open');
});

// --- the return of the ball -------------------------------------------------

test('closing an ask task returns the ball to the asker with the answer, and the dependent becomes unblocked', function () {
    bindHandoffLaneResolver(lanesByUser: [260 => ['ops'], 261 => ['ops']]);
    $asker = dispatchMakeUser(260);
    $recipient = dispatchMakeUser(261);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $asker->id]);

    app(DispatchTaskService::class)->handoff($task, $recipient, $asker, ['ask' => true]);
    $askTask = $task->fresh()->blockedBy->firstOrFail();

    $askTask->recordEvent(TaskComment::EVENT_COMMENT, $recipient->id, [], 'Here is what I found.');
    $askTask->status = 'done';
    $askTask->save();

    app(DispatchTaskService::class)->notifyDependentsOfClosure($askTask, $recipient->id);

    $fresh = $task->fresh();
    expect($fresh->assignee_user_id)->toBe(260)
        ->and(Task::unblocked()->pluck('id')->all())->toContain($fresh->id);

    $answered = $fresh->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->firstOrFail();
    expect($answered->meta['answer'])->toBe('Here is what I found.')
        ->and($answered->meta['from'])->toBe($askTask->code);
});

// --- a pass moves the question with the ball (TASK-1069) --------------------
//
// A cross-lane PASS closes the passer. When the passer was an ASK, closing it
// used to silently unblock the asker with no answer, and the continuation —
// which blocks nothing — could never answer either. The dependency now
// follows the ball onto the continuation.

test('passing an ASK on moves the question task itself: the asker stays blocked, and closing it answers', function () {
    bindHandoffLaneResolver(lanesByUser: [270 => ['ops'], 271 => ['support'], 272 => ['ops:triage']]);
    $asker = dispatchMakeUser(270);
    $askee = dispatchMakeUser(271);
    $third = dispatchMakeUser(272);
    $svc = app(DispatchTaskService::class);

    $task = $svc->create(['title' => 'x', 'lane' => 'ops', 'status' => 'open', 'assignee_user_id' => $asker->id]);
    $svc->handoff($task, $askee, $asker, ['ask' => true, 'note' => 'Is it still shipping?']);
    $ask = $task->fresh()->blockedBy->firstOrFail();

    // The askee can't answer — production can. They pass the question on.
    $moved = $svc->handoff($ask, $third, $askee, ['lane' => 'ops:triage']);

    expect($moved->code)->toBe($ask->code)
        ->and($moved->status)->toBe('open')
        ->and($moved->lane)->toBe('ops:triage')
        // Still waiting: the question moved, it was not answered.
        ->and(Task::blocked()->pluck('id')->all())->toContain($task->id)
        ->and($task->fresh()->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->count())->toBe(0);

    $moved->recordEvent(TaskComment::EVENT_COMMENT, $third->id, [], 'Yes — October, as planned.');
    $moved->status = 'done';
    $moved->save();
    $svc->notifyDependentsOfClosure($moved, $third->id);

    $fresh = $task->fresh();
    $answered = $fresh->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->firstOrFail();
    expect($fresh->assignee_user_id)->toBe(270) // the asker still holds it
        ->and($answered->meta['answer'])->toBe('Yes — October, as planned.')
        ->and($answered->meta['from'])->toBe($ask->code)
        ->and(Task::unblocked()->pluck('id')->all())->toContain($fresh->id);
});

test('an answer never takes the work back from whoever holds it now — it is delivered, not returned', function () {
    bindHandoffLaneResolver(lanesByUser: [273 => ['ops'], 274 => ['support']]);
    $svc = app(DispatchTaskService::class);
    $asker = dispatchMakeUser(273);

    $task = $svc->create(['title' => 'x', 'lane' => 'ops', 'status' => 'open', 'assignee_user_id' => $asker->id]);
    $svc->handoff($task, dispatchMakeUser(274), $asker, ['ask' => true]);
    $question = $task->fresh()->blockedBy->firstOrFail();

    // Someone else holds the asker's task by the time the answer lands.
    $task->refresh();
    $task->assignee_user_id = 999;
    $task->save();

    $question->status = 'done';
    $question->save();
    $svc->notifyDependentsOfClosure($question);

    $fresh = $task->fresh();
    expect($fresh->assignee_user_id)->toBe(999)
        ->and($fresh->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->count())->toBe(1)
        ->and(Task::unblocked()->pluck('id')->all())->toContain($fresh->id);
});

test('a question passed on twice still comes back to the asker', function () {
    bindHandoffLaneResolver(lanesByUser: [275 => ['ops'], 276 => ['support'], 277 => ['ops:triage'], 278 => ['support']]);
    $svc = app(DispatchTaskService::class);
    $asker = dispatchMakeUser(275);

    $task = $svc->create(['title' => 'x', 'lane' => 'ops', 'status' => 'open', 'assignee_user_id' => $asker->id]);
    $svc->handoff($task, dispatchMakeUser(276), $asker, ['ask' => true]);
    $hop1 = $svc->handoff($task->fresh()->blockedBy->firstOrFail(), dispatchMakeUser(277), null, ['lane' => 'ops:triage']);
    $hop2 = $svc->handoff($hop1, dispatchMakeUser(278), null, ['lane' => 'support']);

    expect($hop2->code)->toBe($hop1->code)
        ->and(Task::blocked()->pluck('id')->all())->toContain($task->id);

    $hop2->status = 'done';
    $hop2->save();
    $svc->notifyDependentsOfClosure($hop2);

    expect($task->fresh()->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->count())->toBe(1)
        ->and($task->fresh()->assignee_user_id)->toBe(275);
});

test('passing a task that blocks another keeps the dependency — a PLAIN blocker stays a plain blocker', function () {
    bindHandoffLaneResolver(lanesByUser: [280 => ['ops'], 281 => ['support']]);
    $svc = app(DispatchTaskService::class);
    $dependent = $svc->create(['title' => 'waits', 'lane' => 'ops', 'status' => 'open', 'assignee_user_id' => 280]);
    $blocker = $svc->create(['title' => 'must finish first', 'lane' => 'ops', 'status' => 'open']);
    $svc->linkBlockedBy($dependent, $blocker);

    $moved = $svc->handoff($blocker, dispatchMakeUser(281), dispatchMakeUser(280));

    // The work was handed on, not finished: the dependent must still wait.
    expect($moved->code)->toBe($blocker->code)
        ->and(Task::blocked()->pluck('id')->all())->toContain($dependent->id)
        ->and($dependent->fresh()->comments()->where('event_type', TaskComment::EVENT_DEPENDENCY_RESOLVED)->count())->toBe(0);

    $moved->status = 'done';
    $moved->save();
    $svc->notifyDependentsOfClosure($moved);

    $fresh = $dependent->fresh();
    expect(Task::unblocked()->pluck('id')->all())->toContain($fresh->id)
        ->and($fresh->assignee_user_id)->toBe(280) // no reassignment: it never held the ball
        ->and($fresh->comments()->where('event_type', TaskComment::EVENT_DEPENDENCY_RESOLVED)->count())->toBe(1)
        ->and($fresh->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->count())->toBe(0);
});

// --- R28: the OTHER edge — a task passed away with its OWN question still out ---

/** Records every taskCommented() the service makes, so a test can see who was told. */
function spyOnComments(): object
{
    $spy = new class implements \Sgrjr\Dispatch\Contracts\DispatchNotifier
    {
        public array $commented = [];

        public function taskCreated(Task $task): void {}

        public function taskStatusChanged(Task $task, string $from, string $to, ?Authenticatable $actor): void {}

        public function taskCommented(Task $task, TaskComment $comment): void
        {
            $this->commented[] = [$task->code, $comment->event_type];
        }

        public function taskAssigned(Task $task, ?int $from, ?int $to, ?Authenticatable $actor): void {}
    };
    app()->instance(\Sgrjr\Dispatch\Contracts\DispatchNotifier::class, $spy);

    return $spy;
}

test('R28 + R33: passing a task away with its own question open — the new holder keeps the ball and gets the answer, the asker is told', function () {
    bindHandoffLaneResolver(lanesByUser: [300 => ['ops'], 301 => ['support'], 302 => ['ops:triage']]);
    $svc = app(DispatchTaskService::class);
    $asker = dispatchMakeUser(300);
    $askee = dispatchMakeUser(301);
    $next = dispatchMakeUser(302);

    $task = $svc->create(['title' => 'x', 'lane' => 'ops', 'status' => 'open', 'assignee_user_id' => $asker->id]);
    $svc->handoff($task, $askee, $asker, ['ask' => true]);
    $question = $task->fresh()->blockedBy->firstOrFail();

    // The asker hands the WORK on before the answer comes back.
    $moved = $svc->handoff($task, $next, $asker, ['lane' => 'ops:triage']);

    // The question is still on the work (same row): the new holder waits on it.
    expect($moved->code)->toBe($task->code)
        ->and(Task::blocked()->pluck('id')->all())->toContain($task->id)
        ->and($moved->blockedBy->pluck('code')->all())->toContain($question->code);

    $spy = spyOnComments();
    $question->recordEvent(TaskComment::EVENT_COMMENT, $askee->id, [], 'Yes — October.');
    $question->status = 'done';
    $question->save();
    $svc->notifyDependentsOfClosure($question, $askee->id);

    $fresh = $task->fresh();
    expect($fresh->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->first()?->meta['answer'])->toBe('Yes — October.')
        // The ball already moved: the new holder KEEPS it — no reassignment to the asker.
        ->and($fresh->assignee_user_id)->toBe(302)
        ->and(Task::unblocked()->pluck('id')->all())->toContain($fresh->id)
        ->and($spy->commented)->toContain([$task->code, TaskComment::EVENT_ANSWERED]);
});

test('R28: the ball is never "returned" onto a closed task', function () {
    bindHandoffLaneResolver(lanesByUser: [305 => ['ops'], 306 => ['support']]);
    $svc = app(DispatchTaskService::class);
    $asker = dispatchMakeUser(305);

    $task = $svc->create(['title' => 'x', 'lane' => 'ops', 'status' => 'open', 'assignee_user_id' => $asker->id]);
    $svc->handoff($task, dispatchMakeUser(306), $asker, ['ask' => true]);
    $question = $task->fresh()->blockedBy->firstOrFail();

    // The asker's task closed (e.g. a pre-R33 continuation closed it) and was
    // reassigned in the meantime; an answer must not touch it.
    $task->refresh();
    $task->status = 'done';
    $task->assignee_user_id = 999;
    $task->saveQuietly();

    $question->status = 'done';
    $question->save();
    $svc->notifyDependentsOfClosure($question);

    expect($task->fresh()->status)->toBe('done')
        ->and($task->fresh()->assignee_user_id)->toBe(999)
        ->and($task->fresh()->comments()->where('event_type', TaskComment::EVENT_ANSWERED)->count())->toBe(1);
});

test('closing a task with a PLAIN (non-ask) blocked_by dependent notifies + records EVENT_DEPENDENCY_RESOLVED, with NO reassignment', function () {
    $tasks = app(DispatchTaskService::class);
    $dependent = $tasks->create(['title' => 'dependent', 'assignee_user_id' => 700]);
    $blocker = $tasks->create(['title' => 'blocker', 'status' => 'open']);
    $tasks->linkBlockedBy($dependent, $blocker);

    $blocker->status = 'done';
    $blocker->save();

    $tasks->notifyDependentsOfClosure($blocker);

    $fresh = $dependent->fresh();
    expect($fresh->assignee_user_id)->toBe(700); // untouched — not an ask

    $event = $fresh->comments()->where('event_type', TaskComment::EVENT_DEPENDENCY_RESOLVED)->firstOrFail();
    expect($event->meta['blocker'])->toBe($blocker->code);
});

test('notifyDependentsOfClosure is a no-op for a task with no dependents, and for a non-terminal status', function () {
    $tasks = app(DispatchTaskService::class);
    $task = $tasks->create(['title' => 'x', 'status' => 'in_progress']);

    // Non-terminal — must not throw or do anything observable.
    $tasks->notifyDependentsOfClosure($task);

    $task->status = 'done';
    $task->save();
    // No dependents — must not throw.
    $tasks->notifyDependentsOfClosure($task);

    expect(true)->toBeTrue();
});

test('dispatch:done closing an ask task returns the ball (surface-level wiring check)', function () {
    bindHandoffLaneResolver(lanesByUser: [265 => ['ops'], 266 => ['ops']]);
    $asker = dispatchMakeUser(265);
    $recipient = dispatchMakeUser(266);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $asker->id]);

    app(DispatchTaskService::class)->handoff($task, $recipient, $asker, ['ask' => true]);
    $askTask = $task->fresh()->blockedBy->firstOrFail();

    Artisan::call('dispatch:done', ['code' => $askTask->code, '--status' => 'done']);

    expect($task->fresh()->assignee_user_id)->toBe(265);
});

// --- batch: blocked_by + in-batch @ref -------------------------------------

test('batch: an ADD can block-by an EARLIER op\'s @ref in the SAME manifest — no two-batch dance', function () {
    $out = app(DispatchBatchService::class)->apply([
        ['op' => 'add', 'ref' => 'blocker', 'title' => 'the blocker'],
        ['op' => 'add', 'ref' => 'dependent', 'title' => 'the dependent', 'blocked_by' => ['@blocker']],
    ]);

    $blockerCode = $out['results'][0]['code'];
    $dependentCode = $out['results'][1]['code'];

    $dependent = Task::where('code', $dependentCode)->firstOrFail();
    expect($dependent->blockedBy->pluck('code')->all())->toBe([$blockerCode]);
});

test('batch: blocked_by accepts a literal task CODE too, and ADDS additively on update', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);
    $b = $tasks->create(['title' => 'b']);

    app(DispatchBatchService::class)->apply([
        ['op' => 'update', 'code' => $a->code, 'blocked_by' => [$b->code]],
    ]);

    expect($a->fresh()->blockedBy->pluck('code')->all())->toBe([$b->code]);
});

test('batch: an unknown blocked_by code fails the WHOLE batch naming the operation, nothing persists', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);

    expect(fn () => app(DispatchBatchService::class)->apply([
        ['op' => 'add', 'title' => 'should not persist'],
        ['op' => 'update', 'code' => $a->code, 'blocked_by' => ['NOPE-999']],
    ]))->toThrow(InvalidArgumentException::class);

    expect(Task::where('title', 'should not persist')->exists())->toBeFalse();
});

test('batch: an unresolvable @ref fails the WHOLE batch', function () {
    expect(fn () => app(DispatchBatchService::class)->apply([
        ['op' => 'add', 'title' => 'x', 'blocked_by' => ['@nope']],
    ]))->toThrow(InvalidArgumentException::class);
});

test('batch: a self-link/cycle via blocked_by is refused and rolls back the WHOLE batch', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);

    expect(fn () => app(DispatchBatchService::class)->apply([
        ['op' => 'update', 'code' => $a->code, 'blocked_by' => [$a->code]],
    ]))->toThrow(InvalidArgumentException::class);

    expect($a->fresh()->blockedBy)->toBeEmpty();
});

// --- presenter / schema -----------------------------------------------------

test('TaskPresenter: blocked_by/blocks are FULL-shape only', function () {
    $tasks = app(DispatchTaskService::class);
    $a = $tasks->create(['title' => 'a']);
    $b = $tasks->create(['title' => 'b']);
    $tasks->linkBlockedBy($a, $b);

    $summary = TaskPresenter::toArray($a->fresh());
    expect($summary)->not->toHaveKey('blocked_by')
        ->and($summary)->not->toHaveKey('blocks');

    $full = TaskPresenter::toArray($a->fresh()->load('blockedBy', 'blocks'), true);
    expect($full['blocked_by'])->toBe([$b->code])
        ->and($full['blocks'])->toBe([]);
});

test('schema() documents blocked_by (batch op) and the four new event types', function () {
    $schema = TaskPresenter::schema();

    expect($schema['full_adds'])->toHaveKey('blocked_by')
        ->and($schema['full_adds'])->toHaveKey('blocks')
        ->and($schema['batch']['op'])->toHaveKey('blocked_by')
        ->and($schema['event_types'])->toContain(TaskComment::EVENT_HANDED_OFF)
        ->and($schema['event_types'])->toContain(TaskComment::EVENT_ASKED)
        ->and($schema['event_types'])->toContain(TaskComment::EVENT_ANSWERED)
        ->and($schema['event_types'])->toContain(TaskComment::EVENT_DEPENDENCY_RESOLVED);
});

// --- CLI ---------------------------------------------------------------

test('dispatch:handoff --to= passes locally and prints the recipient', function () {
    bindHandoffLaneResolver(lanesByUser: [270 => ['ops'], 271 => ['ops']]);
    $from = dispatchMakeUser(270);
    $to = dispatchMakeUser(271);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $from->id]);

    $this->actingAs($from);
    $exit = Artisan::call('dispatch:handoff', ['code' => $task->code, '--to' => (string) $to->id]);

    expect($exit)->toBe(0)
        ->and($task->fresh()->assignee_user_id)->toBe(271);
});

test('dispatch:handoff --ask creates the linked task locally', function () {
    bindHandoffLaneResolver(lanesByUser: [275 => ['ops'], 276 => ['ops']]);
    $from = dispatchMakeUser(275);
    $to = dispatchMakeUser(276);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $from->id]);

    $this->actingAs($from);
    $exit = Artisan::call('dispatch:handoff', ['code' => $task->code, '--to' => $to->email, '--ask' => true]);

    expect($exit)->toBe(0)
        ->and($task->fresh()->blockedBy)->toHaveCount(1)
        ->and($task->fresh()->assignee_user_id)->toBe(275);
});

test('dispatch:handoff --remote forwards the raw payload to the agent API', function () {
    config([
        'dispatch.agent.remote.url' => 'https://agent.example.test/api/dispatch/agent',
        'dispatch.agent.remote.token_path' => sys_get_temp_dir().'/dispatch-handoff-test-'.uniqid().'.json',
    ]);
    seedAgentToken();
    Http::fake([
        'agent.example.test/*' => Http::response(['task' => ['code' => 'TASK-042', 'title' => 'remote']], 200),
    ]);

    $exit = Artisan::call('dispatch:handoff', [
        'code' => 'TASK-042', '--to' => 'someone@example.test', '--ask' => true, '--remote' => true,
    ]);

    expect($exit)->toBe(0);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/dispatch/agent/handoff')
        && ($request->data()['to'] ?? null) === 'someone@example.test'
        && ($request->data()['ask'] ?? null) === true);
});

// --- agent API ---------------------------------------------------------

test('POST agent/handoff is scope-gated — 403 without the handoff scope', function () {
    bindHandoffLaneResolver(lanesByUser: [280 => ['ops'], 281 => ['ops']]);
    $from = dispatchMakeUser(280);
    $to = dispatchMakeUser(281);
    app(DispatchTaskService::class)->create(['title' => 'x', 'code' => 'TASK-900', 'lane' => 'ops', 'assignee_user_id' => $from->id]);

    $token = handoffAgentToken(scopes: ['next']); // no `handoff` scope granted

    $this->withToken($token)->postJson('api/dispatch/agent/handoff', [
        'code' => 'TASK-900', 'to' => (string) $to->id,
    ])->assertStatus(403);
});

test('POST agent/handoff passes the ball, resolving `to` by numeric id or email', function () {
    bindHandoffLaneResolver(lanesByUser: [285 => ['ops'], 286 => ['ops']]);
    $from = dispatchMakeUser(285);
    $to = dispatchMakeUser(286);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $from->id]);

    $token = handoffAgentToken();

    $this->withToken($token)->postJson('api/dispatch/agent/handoff', [
        'code' => $task->code, 'to' => $to->email,
    ])->assertOk()->assertJsonPath('task.assignee', $to->email);

    expect($task->fresh()->assignee_user_id)->toBe(286);
});

// --- notifier reuse (no new channel) ----------------------------------------

test('the ask return notifies the asker via the EXISTING taskAssigned seam — no new channel', function () {
    dispatchFakeUsers();
    bindHandoffLaneResolver(lanesByUser: [290 => ['ops'], 291 => ['ops']]);
    $asker = dispatchMakeUser(290);
    $recipient = dispatchMakeUser(291);
    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $asker->id]);

    app(DispatchTaskService::class)->handoff($task, $recipient, $asker, ['ask' => true]);
    $askTask = $task->fresh()->blockedBy->firstOrFail();

    // The asker's task gets reassigned to someone else in the meantime, so
    // the return is a REAL reassignment worth a taskAssigned notification.
    $task->assignee_user_id = 999;
    $task->save();

    Notification::fake();

    $askTask->status = 'done';
    $askTask->save();
    app(DispatchTaskService::class)->notifyDependentsOfClosure($askTask);

    Notification::assertSentTo([$asker], TaskUpdate::class);
});

// --- Livewire TaskShow ---------------------------------------------------

test('TaskShow shows the Hand off panel with the inert NullLaneResolver bound, and it works as a plain reassignment', function () {
    $staff = dispatchMakeUser(295);
    $recipient = dispatchMakeUser(296);
    $this->actingAs($staff);

    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'assignee_user_id' => $staff->id]);

    Livewire::test(TaskShow::class, ['task' => $task])
        ->set('handoffToUserId', (string) $recipient->id)
        ->call('handoffTask')
        ->assertHasNoErrors();

    expect($task->fresh()->assignee_user_id)->toBe(296);
});

test('TaskShow::handoffTask() stays on the task after a cross-lane pass — R33: the ball moved, the task did not', function () {
    bindHandoffLaneResolver(lanesByUser: [300 => ['ops'], 301 => ['support']]);
    $staff = dispatchMakeUser(300);
    $recipient = dispatchMakeUser(301);
    $this->actingAs($staff);

    $task = app(DispatchTaskService::class)->create(['title' => 'x', 'lane' => 'ops', 'assignee_user_id' => $staff->id]);

    Livewire::test(TaskShow::class, ['task' => $task])
        ->set('handoffToUserId', (string) $recipient->id)
        ->call('handoffTask')
        ->assertNoRedirect();

    expect($task->fresh()->assignee_user_id)->toBe(301)
        ->and($task->fresh()->lane)->toBe('support');
});

// --- visibility pin -------------------------------------------------------

test('a blocked_by link never widens who can see a task — VisibilityGates never references it', function () {
    $source = file_get_contents((new ReflectionClass(\Sgrjr\Dispatch\Support\VisibilityGates::class))->getFileName());

    expect($source)->not->toContain('dispatch_task_links')
        ->and($source)->not->toContain('blockedBy')
        ->and($source)->not->toContain('->blocks');
});
