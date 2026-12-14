<?php

namespace Sgrjr\Dispatch\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Sgrjr\Dispatch\Contracts\DispatchNotifier;
use Sgrjr\Dispatch\Contracts\LaneResolver;
use Sgrjr\Dispatch\Http\Middleware\AuthenticateAgentSession;
use Sgrjr\Dispatch\Models\AgentSession;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Models\TaskAttachment;
use Sgrjr\Dispatch\Models\TaskComment;
use Sgrjr\Dispatch\Services\AgentSessionService;
use Sgrjr\Dispatch\Services\AttachmentService;
use Sgrjr\Dispatch\Services\DispatchBatchService;
use Sgrjr\Dispatch\Services\DispatchTaskService;
use Sgrjr\Dispatch\Services\Runbooks;
use Sgrjr\Dispatch\Support\Anchor;
use Sgrjr\Dispatch\Support\DueDate;
use Sgrjr\Dispatch\Support\TaskPresenter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The remote agent verb loop (§19/§20 Phase 2). Every action here runs behind
 * `dispatch.agent` (binds + authenticates the session) and
 * `dispatch.agent.scope:<verb>` (enforces the session's per-verb allowlist) —
 * both declared in routes/agent.php, not rechecked here beyond the
 * belt-and-suspenders null check in {@see session()}.
 *
 * SCOPE BYPASS RULE: an approved AgentSession is staff-equivalent — a human
 * explicitly approved it. This controller queries the configured Task model
 * DIRECTLY (mirroring the trusted CLI commands, e.g. DispatchNext), and never
 * routes through DispatchGate::scopeVisible(), which exists for user-facing
 * web surfaces only.
 */
class AgentController extends Controller
{
    public function next(Request $request): JsonResponse
    {
        $s = $this->session($request);

        // Query construction, eager-loading, ordering and focus-steering all
        // live in the service (mirrors the CLI). ?no_focus=1 bypasses steering.
        //
        // TASK-999 (R24): `served_lanes` comes from the APPROVED SESSION, never
        // the query string — an agent can't widen its own reach. It is merged
        // after the wire filters for the same reason. (claim() derives the same
        // set from the session it is already handed.)
        try {
            $task = app(DispatchTaskService::class)->nextCandidate(
                array_filter([
                    'served_lanes' => $s->servedLanes(),
                ]) + $this->anchorQueryFilters($request, [
                    'type' => $request->query('type'),
                    'label' => $request->query('label'),
                ]),
                $request->query('status'),
                ! $request->boolean('no_focus'),
            );
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'task' => $task ? TaskPresenter::toArray($task) : null,
        ]);
    }

    public function queue(Request $request): JsonResponse
    {
        $filters = $this->anchorQueryFilters($request, [
            'type' => $request->query('type'),
            'label' => $request->query('label'),
            // TASK-1059 — the agent holder's inbox (refused when no holder is configured).
            'held_by_agent' => $request->boolean('held_by_agent'),
            // PU-2.12 (TASK-1060) — `only` | `include`; absent = started work only.
            'scheduled' => in_array($request->query('scheduled'), ['only', 'include'], true) ? $request->query('scheduled') : null,
        ]);

        // ?count — return {total, by_status} instead of the task list, so an
        // agent learns the true backlog size without probing --limit (W4-4).
        //
        // 🚨 It answers for the SAME board the list would return, under the
        // SAME filters: this branch used to narrow by type/label only, so an
        // agent checking whether its lane was empty got the whole board's
        // number (TASK-1068). The census's own status default lives in the
        // service with it.
        if ($request->boolean('count')) {
            try {
                $census = app(DispatchTaskService::class)->queueCensus($filters, $request->query('status'));
            } catch (\InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }

            return response()->json($census);
        }

        // ?q= — text search (W9-7). Rides the EXISTING queue scope rather than a
        // new verb, so no session needs re-commissioning to gain it. Note the
        // status default inverts: search spans the whole board (including
        // done/declined/backburner) because "was this already built?" is the
        // question it exists to answer.
        $q = trim((string) $request->query('q', ''));

        // The list path's filter + eager-load + priority ordering lives in the
        // service (the count census above keeps its own bespoke aggregate). Not
        // focus-steered — the queue is a full list, not a single pick.
        try {
            $query = $q !== ''
                ? app(DispatchTaskService::class)->searchQuery($q, $filters, $request->query('status'))
                : app(DispatchTaskService::class)->queueQuery($filters, $request->query('status'));
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $limit = (int) $request->query('limit', 0);
        if ($limit > 0) {
            $query->limit($limit);
        }

        return response()->json([
            'tasks' => TaskPresenter::collection($query->get()),
        ]);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');

        // Resolve by code, then fall back to the idempotency key (W9-4). An agent
        // that minted a task with `add --key=` gets `dedupe_key` back in the very
        // shape it reads (TaskPresenter summary), so the key it holds must be a
        // usable handle — otherwise losing the code leaves it with an identifier
        // that only the write paths (batch/import) can resolve.
        $task = $taskModel::query()
            ->with(['labels', 'submitter', 'assignee', 'comments.user', 'attachments', 'comments.attachments', 'blockedBy', 'blocks'])
            ->where('code', $code)
            ->first()
            ?? $taskModel::query()
                ->with(['labels', 'submitter', 'assignee', 'comments.user', 'attachments', 'comments.attachments', 'blockedBy', 'blocks'])
                ->where('dedupe_key', $code)
                ->first();

        abort_if($task === null, 404);

        return response()->json([
            // TASK-1188 — a task KIND's controls, as an agent sees them: the
            // actions it may `perform` (agentAllowed only), the defaults the kind
            // hides, whether its status is locked, and its panel. Null = a plain
            // task with the default controls.
            'task' => TaskPresenter::toArray($task, true) + [
                'kind' => app(\Sgrjr\Dispatch\Services\TaskActions::class)->describe($task, null, true),
            ],
        ]);
    }

    /**
     * TASK-1188 — run a task kind's action, through the ONE action path
     * (TaskActions). An agent runs only an `agentAllowed` action: a person's
     * action (an approval's Approve / Deny) is a 403, whoever's task it is.
     */
    public function perform(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'code' => ['required', 'string'],
            'action' => ['required', 'string'],
            'input' => ['nullable', 'array'],
        ]);

        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');
        $task = $taskModel::query()->where('code', $v['code'])->first();
        abort_if($task === null, 404);

        try {
            $message = app(\Sgrjr\Dispatch\Services\TaskActions::class)->perform(
                $task,
                $v['action'],
                null,
                $v['input'] ?? [],
                true,
                $this->agentMeta($s),
            );
        } catch (\Sgrjr\Dispatch\Exceptions\TaskActionRefused $e) {
            abort($e->httpStatus, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $task = $task->fresh()->load('labels', 'submitter', 'assignee', 'comments.user', 'attachments', 'comments.attachments', 'blockedBy', 'blocks');

        return response()->json([
            'message' => $message,
            'task' => TaskPresenter::toArray($task, true) + [
                'kind' => app(\Sgrjr\Dispatch\Services\TaskActions::class)->describe($task, null, true),
            ],
        ]);
    }

    /**
     * TASK-1242 — stream one attachment's bytes, task- or comment-level (the
     * ids ride `show`'s full shape). Gated by the `attachment` scope alone:
     * `show` already hands an approved session every task by code, internal
     * notes included, so an attachment is reachable exactly when its owning
     * task is — no narrower rule that `show` doesn't also keep.
     *
     * Always a download (Content-Disposition: attachment, nosniff), never the
     * inline view, and never a URL: the bytes come through this authorized
     * route or not at all. Each first fetch per session is recorded on the
     * owning task's timeline as an internal, silent event — who read what.
     */
    public function attachment(Request $request, int $id): Response
    {
        $s = $this->session($request);

        /** @var class-string<TaskAttachment> $model */
        $model = config('dispatch.models.task_attachment');
        $attachment = $model::query()->find($id);

        // One 404 for "no such record" and "its task is gone" — no oracle.
        $task = $attachment?->ownerTask();
        abort_if($attachment === null || $task === null, 404);

        $this->recordAttachmentFetch($task, $attachment, $s);

        $response = app(AttachmentService::class)->download($attachment);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * TASK-1328 — the upload counterpart to {@see attachment()}. Closes the
     * gap that left an agent-generated artifact (e.g. a report written
     * straight to disk) reachable only with shell access to the box: this
     * makes it a real TaskAttachment, gated by the same task-visibility rule
     * as everything else on the board.
     *
     * `comment_id` attaches to an EXISTING comment (so several files can
     * share one note — post it first with `note`, or reuse a prior attach's
     * returned `comment_id`); `body` instead mints a NEW comment and attaches
     * to that; neither given attaches directly to the task. A mime the board
     * doesn't accept inline (HTML/SVG — deliberately excluded, both can
     * carry script) is zipped rather than refused — {@see
     * AttachmentService::storeForAgent()} — so the artifact is never
     * silently dropped just because of its format.
     */
    public function attach(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'code' => ['required', 'string'],
            'file' => ['required', 'file'],
            'comment_id' => ['nullable', 'integer'],
            'body' => ['nullable', 'string'],
            'internal' => ['nullable', 'boolean'],
            'public' => ['nullable', 'boolean'],
        ]);

        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');
        $task = $taskModel::query()->where('code', $v['code'])->first();
        abort_if($task === null, 404);

        $attachable = $task;
        $commentId = null;

        if (! empty($v['comment_id'])) {
            $comment = $task->comments()->whereKey($v['comment_id'])->first();
            abort_if($comment === null, 422, "{$task->code} has no comment #{$v['comment_id']}.");
            $attachable = $comment;
            $commentId = $comment->id;
        } elseif (! empty($v['body'])) {
            $comment = $task->recordEvent(
                TaskComment::EVENT_COMMENT,
                null,
                $this->agentMeta($s),
                $v['body'],
                self::noteIsInternal($v),
            );
            $attachable = $comment;
            $commentId = $comment->id;
        }

        try {
            $result = app(AttachmentService::class)->storeForAgent($request->file('file'), $attachable, null);
        } catch (ValidationException $e) {
            abort(422, (string) collect($e->errors())->flatten()->first());
        }

        return response()->json([
            'attachment' => [
                'id' => $result['attachment']->id,
                'original_name' => $result['attachment']->original_name,
                'mime_type' => $result['attachment']->mime_type,
                'size_bytes' => $result['attachment']->size_bytes,
            ],
            'zipped_from' => $result['zipped_from'],
            'comment_id' => $commentId,
            'task' => TaskPresenter::toArray($task->fresh()->load('labels', 'submitter', 'assignee'), true),
        ], 201);
    }

    public function claim(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'type' => ['nullable', 'string'],
            'label' => ['nullable'],
            'code' => ['nullable', 'string'],
            'topic' => ['nullable', 'string'],
            'origin' => ['nullable', 'string'],
            'conversation' => ['nullable'],
            'topic_account' => ['nullable', 'string'],
            // TASK-997 part A — a FILTER only (narrows candidates); the agent
            // claim path never SETS a lane (see DispatchTaskService::claim()'s
            // doc comment) — that's claimForUser(), used by the UI instead.
            'lane' => ['nullable', 'string'],
        ]);

        try {
            $task = app(DispatchTaskService::class)->claim($s, array_filter([
                'type' => $v['type'] ?? null,
                'label' => $v['label'] ?? null,
                'topic' => $v['topic'] ?? null,
                'origin' => $v['origin'] ?? null,
                'conversation' => $v['conversation'] ?? null,
                'topic_account' => $v['topic_account'] ?? null,
                'lane' => $v['lane'] ?? null,
            ]), null, $v['code'] ?? null, ! $request->boolean('no_focus'));
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        // Deliver the FULL shape on claim — description + context + the comments
        // thread — because claim is exactly when the agent commits to a task and
        // needs the human's direction (which lives in the description/comments,
        // invisible in the summary shape that next/queue return). Load the
        // relations the full presenter reads so it doesn't lazy-load per row.
        $task?->load('labels', 'submitter', 'assignee', 'comments.user', 'attachments', 'comments.attachments', 'blockedBy', 'blocks');

        // The claim timestamp rides top-level (beside `task`) for zero-parse
        // reuse as `--since` on the closing `done --with-metrics`. It also
        // exists inside comments[] as the event_type=claimed entry — this is
        // the ergonomic copy, so a client needs no timeline dig.
        $claimedAt = $task
            ? optional(
                $task->comments->where('event_type', TaskComment::EVENT_CLAIMED)->max('created_at')
            )->toIso8601String()
            : null;

        return response()->json([
            'task' => $task ? TaskPresenter::toArray($task, true) : null,
            'claimed_at' => $claimedAt,
        ]);
    }

    /**
     * TASK-997 part B — the hand-off (pass/ask) verb. `to` is a user
     * reference: a numeric id, or an email (matched the same way
     * DispatchImport/SyncController resolve `submitter`/`assignee`). $actor
     * is null — an AgentSession is not an Authenticatable, matching every
     * other agent-driven mutation in this controller (identity lives in
     * meta, not a fake actor); {@see DispatchTaskService::handoff()}'s
     * $actor parameter is nullable for exactly this reason.
     *
     * ⚠️ A host must add `handoff` to its published `agent.verbs` (or
     * re-publish the config) before any session can be GRANTED the scope —
     * same trap as `batch` (see UPGRADING.md). Without it, this route 403s
     * "not scoped" regardless of what a session requests.
     */
    public function handoff(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'code' => ['required', 'string'],
            'to' => ['required', 'string'],
            'ask' => ['nullable', 'boolean'],
            'lane' => ['nullable', 'string'],
            'note' => ['nullable', 'string'],
            'due_at' => ['nullable', 'string'],
        ]);

        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');
        $task = $taskModel::query()->where('code', $v['code'])->first();
        abort_if($task === null, 404);

        $to = $this->resolveUserRef($v['to']);
        abort_if($to === null, 422, "No user found for `to`: {$v['to']}");

        try {
            $result = app(DispatchTaskService::class)->handoff($task, $to, null, [
                'ask' => (bool) ($v['ask'] ?? false),
                'lane' => $v['lane'] ?? null,
                'note' => $v['note'] ?? null,
                'due' => $v['due_at'] ?? null,
            ]);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $result->load('labels', 'submitter', 'assignee', 'comments.user', 'attachments', 'comments.attachments', 'blockedBy', 'blocks');

        return response()->json([
            'task' => TaskPresenter::toArray($result, true),
        ]);
    }

    /**
     * A user reference off the wire (`to`, `submitter`/`assignee` elsewhere):
     * an email (contains `@`) or a numeric id. Mirrors
     * DispatchImport::resolveUserId()/SyncController's convention exactly, so
     * a host never has to guess which format an endpoint wants.
     */
    private function resolveUserRef(string $ref): mixed
    {
        /** @var class-string $userModel */
        $userModel = config('dispatch.models.user');

        return str_contains($ref, '@')
            ? $userModel::query()->where('email', $ref)->first()
            : $userModel::query()->find((int) $ref);
    }

    /**
     * Where an agent's lane-less `add` lands (TASK-1237): `agent.add_lane` —
     * null (no department, the old behavior), 'session' (the lane this
     * session was granted), or a lane key. Anything that is not a real lane
     * reads as null, never a 422 on a task the agent did not route.
     */
    private function defaultAddLane($session): ?string
    {
        $setting = config('dispatch.agent.add_lane');
        if (! is_string($setting) || trim($setting) === '') {
            return null;
        }

        $lane = trim($setting) === 'session'
            ? (is_string($session->lane ?? null) ? trim($session->lane) : '')
            : trim($setting);

        return $lane !== '' && app(LaneResolver::class)->isLane($lane) ? $lane : null;
    }

    public function add(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'title' => ['required', 'string'],
            'type' => ['nullable', 'string'],
            'priority' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'labels' => ['nullable', 'array'],
            'labels.*' => ['string'],
            'public' => ['nullable', 'boolean'],
            'key' => ['nullable', 'string'],
            'due_at' => ['nullable', 'string'],
            'starts_at' => ['nullable', 'string'],
            // TASK-995 — agent verbs can set topic/origin/conversation but
            // NEVER topic_account_key directly (it's stamped server-side by
            // the TopicResolver — there is deliberately no validation rule
            // for it here, on any verb).
            'topic' => ['nullable', 'string'],
            'origin' => ['nullable', 'string'],
            'conversation' => ['nullable'],
            // TASK-997 part A.
            'lane' => ['nullable', 'string'],
        ]);

        $attributes = array_filter([
            'title' => $v['title'] ?? null,
            'type' => $v['type'] ?? null,
            'priority' => $v['priority'] ?? null,
            'description' => $v['description'] ?? null,
        ], fn ($value) => $value !== null) + [
            'submitter_user_id' => null,
            'is_public' => (bool) ($v['public'] ?? false),
        ];

        // The due date is part of creation — set silently, no timeline event
        // (only a CHANGE is memorialized, and a task being minted has no prior
        // date to change). A clear sentinel is nothing to carry. Parse before
        // the task is minted so a bad date costs 422, not an orphan task.
        if (array_key_exists('due_at', $v) && ! DueDate::isClear($v['due_at'])) {
            try {
                $attributes['due_at'] = DueDate::parseOrFail($v['due_at']);
            } catch (\InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }
        }
        // PU-2.12 (TASK-1060) — the start date, same posture as the due date.
        if (array_key_exists('starts_at', $v) && ! DueDate::isClear($v['starts_at'])) {
            try {
                $attributes['starts_at'] = DueDate::parseOrFail($v['starts_at']);
            } catch (\InvalidArgumentException $e) {
                abort(422, str_replace('due_at', 'starts_at', $e->getMessage()));
            }
        }

        // Anchors are likewise part of creation — parsed up front (Anchor's ONE
        // parser) so a malformed one costs a 422, not an orphan task.
        try {
            if (! empty($v['topic'])) {
                [$attributes['topic_type'], $attributes['topic_id']] = Anchor::parse($v['topic']);
            }
            if (! empty($v['origin'])) {
                [$attributes['origin_type'], $attributes['origin_id']] = Anchor::parse($v['origin']);
            }
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        if (array_key_exists('conversation', $v) && $v['conversation'] !== null && $v['conversation'] !== '') {
            $attributes['conversation_id'] = (int) $v['conversation'];
        }

        // TASK-997 part A — validated against the bound LaneResolver before
        // the task is minted, same posture as topic/origin/due_at: a bad
        // value costs a 422, not an orphan task.
        if (! empty($v['lane'])) {
            if (! app(LaneResolver::class)->isLane($v['lane'])) {
                abort(422, "`{$v['lane']}` is not a valid lane.");
            }
            $attributes['lane'] = $v['lane'];
        } elseif (($default = $this->defaultAddLane($s)) !== null) {
            $attributes['lane'] = $default;
        }

        $labels = $v['labels'] ?? [];

        $task = ! empty($v['key'])
            ? app(DispatchTaskService::class)->firstOrCreateByKey($v['key'], $attributes, $labels)
            : app(DispatchTaskService::class)->create($attributes, $labels);

        // Stamp attribution in context (no timeline noise for a plain create).
        $task->context = array_merge($task->context ?? [], ['agent' => $this->agentMeta($s)]);
        $task->save();

        return response()->json([
            'task' => TaskPresenter::toArray($task),
        ], 201);
    }

    /**
     * v0.13.0 — file a RUNBOOK (a task kind): ordered steps a person checks
     * instead of a prose "owner check" on a `verifying` task. Everything is
     * validated by Runbooks (a refusal names the step and field: 422), so
     * nothing is half-filed. `dry_run` validates and returns the plan (steps per
     * host, the tasks checked and which would close) without writing. Recording
     * an outcome is no verb of its own: `perform` (pass | fail | skip).
     */
    public function runbook(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'title' => ['nullable', 'string'],
            'steps' => ['nullable', 'array'],
            'lane' => ['nullable', 'string'],
            'assignee' => ['nullable', 'string'],
            'priority' => ['nullable', 'string'],
            'labels' => ['nullable', 'array'],
            'labels.*' => ['string'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $runbooks = app(Runbooks::class);
        $payload = array_filter($v, fn ($value) => $value !== null);
        unset($payload['dry_run']);
        if (empty($payload['lane']) && ($default = $this->defaultAddLane($s)) !== null) {
            $payload['lane'] = $default;
        }

        try {
            if ($request->boolean('dry_run')) {
                return response()->json(['dry_run' => true, 'plan' => $runbooks->plan($payload)]);
            }

            $plan = $runbooks->plan($payload);
            $task = $runbooks->file($payload, null, $this->agentMeta($s));
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'task' => TaskPresenter::toArray($task->fresh()->load('labels')),
            'plan' => $plan,
        ], 201);
    }

    public function note(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'code' => ['required', 'string'],
            'body' => ['required', 'string'],
            // Internal by default; `public: true` (or an explicit
            // `internal: false`) opts into a note the submitter sees.
            'internal' => ['nullable', 'boolean'],
            'public' => ['nullable', 'boolean'],
        ]);

        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');

        $task = $taskModel::query()->where('code', $v['code'])->first();

        abort_if($task === null, 404);

        $comment = $task->recordEvent(
            TaskComment::EVENT_COMMENT,
            null,
            $this->agentMeta($s),
            $v['body'],
            self::noteIsInternal($v),
        );

        return response()->json([
            'task' => TaskPresenter::toArray($task->fresh()->load('labels', 'submitter', 'assignee')),
            'comment_id' => $comment->id,
        ]);
    }

    /** A note is internal unless it opts into public (`public: true` or `internal: false`). */
    public static function noteIsInternal(array $v): bool
    {
        if (array_key_exists('public', $v) && $v['public'] !== null) {
            return ! filter_var($v['public'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('internal', $v) && $v['internal'] !== null) {
            return filter_var($v['internal'], FILTER_VALIDATE_BOOLEAN);
        }

        return true;
    }

    public function done(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'code' => ['required', 'string'],
            'status' => ['nullable', 'string'],
            'note' => ['nullable', 'string'],
            'commit' => ['nullable', 'string'],
            'result' => ['nullable', 'array'],
            'labels' => ['nullable', 'array'],
            'labels.*' => ['string'],
            'due_at' => ['nullable', 'string'],
            'starts_at' => ['nullable', 'string'],
        ]);

        /** @var class-string<Task> $taskModel */
        $taskModel = config('dispatch.models.task');

        $task = $taskModel::query()->where('code', $v['code'])->first();

        abort_if($task === null, 404);

        $to = $v['status'] ?? 'done';

        abort_unless(in_array($to, $taskModel::statuses(), true), 422);

        // TASK-1193 — `resolved` (dealt with, not as written) needs a note
        // saying what happened. Refused before any write; the saving hook
        // below enforces it again for every other path.
        $note = isset($v['note']) && trim($v['note']) !== '' ? trim($v['note']) : null;
        if ($note === null && $taskModel::requiresStatusNote($to)) {
            abort(422, \Sgrjr\Dispatch\Exceptions\StatusNoteRequired::forStatus($to, $task->code)->getMessage());
        }

        // Tri-state due date at close — the review-by an agent sets when handing
        // work back (verifying/in_review). Key ABSENT leaves it untouched; a
        // present null clears it. Note a sent `""` never survives the host's
        // ConvertEmptyStringsToNull middleware — it arrives as null with the KEY
        // intact (thanks to `nullable`), which is exactly the clear case, so the
        // wire contract holds either way. Resolved before any write: a bad date
        // must cost a 422, not a half-closed task.
        $dueProvided = array_key_exists('due_at', $v);
        $dueFrom = $task->due_at?->toDateString();
        $dueTo = $dueFrom;
        if ($dueProvided) {
            $due = null;
            try {
                $due = DueDate::resolve($v['due_at']);
            } catch (\InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }

            $task->due_at = $due;
            $dueTo = $due?->toDateString();
        }
        // Date-grained, matching the Livewire editor: re-closing with the same
        // due date mints no event.
        $dueChanged = $dueProvided && $dueFrom !== $dueTo;

        // PU-2.12 (TASK-1060) — tri-state start date, same as the due date.
        $startProvided = array_key_exists('starts_at', $v);
        $startFrom = $task->starts_at?->toDateString();
        $startTo = $startFrom;
        if ($startProvided) {
            try {
                $task->starts_at = DueDate::resolve($v['starts_at']);
            } catch (\InvalidArgumentException $e) {
                abort(422, str_replace('due_at', 'starts_at', $e->getMessage()));
            }
            $startTo = $task->starts_at?->toDateString();
        }
        $startChanged = $startProvided && $startFrom !== $startTo;

        $from = $task->status;
        $task->status = $to;
        $task->withStatusNote($note);
        try {
            $task->save();
        } catch (\Sgrjr\Dispatch\Exceptions\TaskKindLocked|\Sgrjr\Dispatch\Exceptions\StatusNoteRequired $e) {
            // TASK-1021: an agent can never close an approval task, its own
            // included. Only a staff human's Approve/Deny can.
            abort(422, $e->getMessage());
        }

        $task->recordEvent(
            TaskComment::EVENT_STATUS_CHANGE,
            null,
            $task->statusChangeMeta($this->agentMeta($s, ['from' => $from, 'to' => $to])),
            $task->statusChangeBody("Status changed from {$from} to {$to}."),
        );

        // TASK-997 part B — "closing a blocker notifies the next holder."
        // A no-op unless $task just went terminal AND has dependents.
        if ($from !== $to) {
            app(DispatchTaskService::class)->notifyDependentsOfClosure($task);
            // TASK-1748 — the same hook every human status change calls, so the
            // host hears an agent's move too (rings, release protocols). The
            // actor is null: an AgentSession is not an Authenticatable, and
            // its identity is on the event's meta. A host that needs the
            // session reads it off the request (AuthenticateAgentSession::ATTRIBUTE).
            $this->notifyStatusChanged($task, $from, $to);
        }

        // Memorialized in the SAME words the Livewire editor uses, so the
        // timeline reads identically whether the board or an agent moved it.
        if ($dueChanged) {
            $task->recordEvent(
                TaskComment::EVENT_COMMENT,
                null,
                $this->agentMeta($s, ['due_at' => ['from' => $dueFrom, 'to' => $dueTo]]),
                $dueTo ? "Due date set to {$dueTo}." : 'Due date cleared.',
            );
        }
        if ($startChanged) {
            $task->recordEvent(
                TaskComment::EVENT_COMMENT,
                null,
                $this->agentMeta($s, ['starts_at' => ['from' => $startFrom, 'to' => $startTo]]),
                $startTo ? "Start date set to {$startTo}." : 'Start date cleared.',
            );
        }

        if (array_key_exists('commit', $v) || array_key_exists('result', $v)) {
            app(DispatchTaskService::class)->recordResult($task, $v['result'] ?? [], $v['commit'] ?? null);
        }

        // Labels ATTACH on close — never replace (W9-2), matching `add` and the
        // batch op shape. Closing a task can only ever widen its labels, so the
        // additive, server-bounded posture of the curated verbs is preserved.
        if (! empty($v['labels'])) {
            app(DispatchTaskService::class)->attachLabels($task, $v['labels']);
        }

        return response()->json([
            'task' => TaskPresenter::toArray($task->fresh()->load('labels', 'submitter', 'assignee')),
        ]);
    }

    /**
     * Batch memorialize (§20). Apply a whole manifest of `add`/`update` ops in a
     * single transaction — the "work offline, commit the run in one hit" path.
     * The manifest carries the SAME vocabulary as the single verbs; see
     * {@see DispatchBatchService} for the additive, server-bounded semantics.
     *
     * The op count is capped so a single request can't be turned into an
     * unbounded bulk-write; a malformed manifest yields a 422 that names the
     * offending op index and rolls back cleanly (nothing persists).
     */
    public function batch(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'operations' => ['required', 'array'],
            'operations.*' => ['array'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        // env-aware default so a host that set DISPATCH_AGENT_BATCH_MAX keeps it
        // even under a stale published config missing the key (GAP-3).
        $max = (int) config('dispatch.agent.batch.max_operations', (int) env('DISPATCH_AGENT_BATCH_MAX', 200));
        abort_if($max > 0 && count($v['operations']) > $max, 422, "Batch too large: {$max} operations max.");

        $dryRun = (bool) ($v['dry_run'] ?? false);

        // An `add` that names no lane lands in agent.add_lane (TASK-1237).
        if (($default = $this->defaultAddLane($s)) !== null) {
            $v['operations'] = array_map(
                fn (array $op) => ($op['op'] ?? null) === 'add' && ! array_key_exists('lane', $op) ? $op + ['lane' => $default] : $op,
                $v['operations'],
            );
        }

        try {
            $outcome = app(DispatchBatchService::class)->apply(
                $v['operations'],
                $this->agentMeta($s),
                null,
                $dryRun,
            );
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'applied' => ! $dryRun,
            'dry_run' => $dryRun,
            'summary' => $outcome['summary'],
            'results' => $outcome['results'],
        ]);
    }

    /**
     * Self-revoke (§20 — GAP 5). End the CALLER'S OWN session — identified
     * solely by the bearer token, no id parameter — so a well-behaved agent can
     * surrender its credential the moment its work is done instead of leaving a
     * usable token alive until TTL. An agent can only ever end itself. The route
     * is bearer-authed but not scope-gated, so this works regardless of which
     * verbs the session was granted.
     *
     * Session-anchored metrics: the request may carry a `metrics` object — the
     * whole-session run summary the CLIENT computed from its local transcript
     * (the server can never count tokens; the transcript lives on the agent's
     * box). It is stored on the session row, so the run's cost survives the
     * token: this is the metrics path with a forcing function, unlike the
     * per-task `done --with-metrics` which is easy to drop mid-run.
     */
    public function end(Request $request): JsonResponse
    {
        $s = $this->session($request);

        $v = $request->validate([
            'metrics' => ['nullable', 'array'],
        ]);

        $metrics = $v['metrics'] ?? null;
        if ($metrics !== null) {
            // Size guard: the real object is ~1-2 KB; anything huge is abuse of
            // a free-form json column, not a metrics summary.
            abort_if(strlen((string) json_encode($metrics)) > 16384, 422, 'Metrics blob too large (16 KB max).');

            $s->metrics = $metrics;   // persisted by revoke()'s save below
        }

        app(AgentSessionService::class)->revoke($s, \Sgrjr\Dispatch\Events\AgentSessionEnded::BY_AGENT);

        return response()->json([
            'ended' => true,
            'status' => AgentSession::STATUS_REVOKED,
            'public_id' => $s->public_id,
            'metrics_recorded' => $metrics !== null,
        ]);
    }

    /**
     * TASK-995 (+ TASK-997 part A) — merge the anchor + lane query params
     * (`topic`, `origin`, `conversation`, `topic_account`, `lane`) onto a base
     * filters array shared by next/queue. The values travel RAW (a
     * `"<type>[:<id>]"` wire string for topic/origin, a lane key or `none`
     * for `lane`) — DispatchTaskService re-parses/applies them, so there's
     * one interpreter either side of the wire.
     *
     * @param  array<string,mixed>  $base
     * @return array<string,mixed>
     */
    private function anchorQueryFilters(Request $request, array $base): array
    {
        return array_filter($base + [
            'topic' => $request->query('topic'),
            'origin' => $request->query('origin'),
            'conversation' => $request->query('conversation'),
            'topic_account' => $request->query('topic_account'),
            'lane' => $request->query('lane'),
        ]);
    }

    /**
     * The bound AgentSession for this request. Belt-and-suspenders: the
     * `dispatch.agent` middleware already guarantees a session is bound, but
     * a null check here means a mis-ordered middleware stack self-denies
     * rather than running as an un-scoped principal.
     */
    private function session(Request $request): AgentSession
    {
        $session = $request->attributes->get(AuthenticateAgentSession::ATTRIBUTE);

        abort_if($session === null, 401);

        return $session;
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    /**
     * The TASK-1242 access audit: one internal timeline event per (session,
     * attachment). Silent by construction — recordEvent() only writes the
     * row; nothing here reaches a notifier — and deduped so a re-download
     * inside the same session adds nothing.
     */
    private function recordAttachmentFetch(Task $task, TaskAttachment $attachment, AgentSession $s): void
    {
        $already = $task->comments()
            ->where('event_type', TaskComment::EVENT_ATTACHMENT_FETCHED)
            ->get(['meta'])
            ->contains(fn (TaskComment $c) => ($c->meta['agent_session_id'] ?? null) === $s->public_id
                && (int) ($c->meta['attachment_id'] ?? 0) === (int) $attachment->getKey());

        if ($already) {
            return;
        }

        $task->recordEvent(
            TaskComment::EVENT_ATTACHMENT_FETCHED,
            null,
            $this->agentMeta($s, [
                'attachment_id' => (int) $attachment->getKey(),
                'filename' => $attachment->original_name,
            ]),
            ($s->agent_name ?: 'An agent').' downloaded '.$attachment->original_name.'.',
            true,
        );
    }

    /**
     * The status change is already saved and on the timeline; a host notifier
     * that throws must not turn that into a failed response the agent would
     * read as "not done".
     */
    private function notifyStatusChanged(Task $task, string $from, string $to): void
    {
        try {
            app(DispatchNotifier::class)->taskStatusChanged($task, $from, $to, null);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function agentMeta(AgentSession $s, array $extra = []): array
    {
        return $extra + [
            'agent_session_id' => $s->public_id,
            'agent_name' => $s->agent_name,
        ];
    }
}
