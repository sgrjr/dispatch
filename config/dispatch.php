<?php

use Sgrjr\Dispatch\Models\Label;
use Sgrjr\Dispatch\Models\Task;
use Sgrjr\Dispatch\Models\TaskAttachment;
use Sgrjr\Dispatch\Models\TaskComment;
use Sgrjr\Dispatch\Support\AuthSubmitterResolver;
use Sgrjr\Dispatch\Support\DefaultGate;
use Sgrjr\Dispatch\Support\MailNotifier;
use Sgrjr\Dispatch\Support\NullTenantResolver;

return [

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | Every model the package uses is resolved through this map, so a consuming
    | app can subclass one to add its own columns/relations (e.g. a tenant key)
    | without the package knowing about them. Point `user` at your app's User.
    */
    'models' => [
        'user' => env('DISPATCH_USER_MODEL', 'App\\Models\\User'),
        'task' => Task::class,
        'task_comment' => TaskComment::class,
        'label' => Label::class,
        'task_attachment' => TaskAttachment::class,
        'focus' => \Sgrjr\Dispatch\Models\Focus::class,

        // TASK-995 — the home conversation/arc a task's `conversation_id`
        // belongsTo. Package default null: Task::conversation() throws a
        // clear LogicException until a host points this at its own model, and
        // nothing in the package calls the relation unconfigured. No FK is
        // added in the package migration either way — the host owns it.
        'conversation' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Contract bindings
    |--------------------------------------------------------------------------
    |
    | The four seams that make the package portable. Bind your own classes to
    | teach Dispatch about your app's authorization, tenancy, and notification
    | delivery. The shipped defaults treat any authenticated user as staff
    | (fine for a single team), apply no tenant scoping, and mail updates.
    */
    // TASK-1001 — the arc block on a task's FULL shape (dispatch:show, claim,
    // the agent JSON): how many transcript messages the bound
    // ConversationResolver is asked for. Sibling tasks are never capped — an
    // arc's task list is the arc.
    'arc' => [
        'transcript_limit' => (int) env('DISPATCH_ARC_TRANSCRIPT_LIMIT', 20),
    ],

    'contracts' => [
        'gate' => DefaultGate::class,
        'tenant' => NullTenantResolver::class,
        'submitter' => AuthSubmitterResolver::class,
        'notifier' => MailNotifier::class,

        // TASK-995 — the anchor seams. `topic` resolves `topic_type`/
        // `topic_id` into a model/label/URL/account-key; `origin` resolves
        // `origin_type`/`origin_id` into a model/label/URL. Neither ever
        // filters a query or widens visibility — see DispatchGate for that.
        'topic' => \Sgrjr\Dispatch\Support\NullTopicResolver::class,
        'origin' => \Sgrjr\Dispatch\Support\NullOriginResolver::class,

        // TASK-997 part A — the lane seam. Resolves/validates the `lane`
        // column (the department or role sub-lane that WORKS a task — routing,
        // never visibility). The Null default makes the whole feature inert:
        // isLane() always false, so no non-null lane can be written until a
        // host binds a real resolver.
        'lanes' => \Sgrjr\Dispatch\Support\NullLaneResolver::class,

        // TASK-1001 — the conversation (envelope) seam. A conversation is an
        // arc of undefined size (R8); the package owns `conversation_id` and
        // the arc's shape, the host owns what a conversation IS. The Null
        // default still yields sibling tasks (the package computes those) —
        // it just has no label, URL or transcript to offer.
        'conversation' => \Sgrjr\Dispatch\Support\NullConversationResolver::class,

        // Where attachment BYTES live (the records and every rule stay in the
        // package). The default keeps them on `attachments.disk`; a host binds
        // its own AttachmentStore to keep them in its own file system.
        'attachment_store' => \Sgrjr\Dispatch\Services\DiskAttachmentStore::class,

        // The ordering seam: which task comes first on `next`, `claim`,
        // `queue` and the agent API. The default is priority, position, id,
        // with Focus steering on a pick. A host binds its own TaskOrderer to
        // own the order (and may then stop steering by Focus).
        'orderer' => \Sgrjr\Dispatch\Support\DefaultTaskOrderer::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Task codes
    |--------------------------------------------------------------------------
    |
    | Human-facing task identifier prefix. Codes look like `TASK-001`. Minting
    | is race-safe (unique index + retry-on-collision), so the prefix is purely
    | cosmetic — set it per project (e.g. `CP`, `RUK`).
    */
    'code_prefix' => env('DISPATCH_CODE_PREFIX', 'TASK'),

    /*
    |--------------------------------------------------------------------------
    | Workflow vocabulary
    |--------------------------------------------------------------------------
    |
    | The type/priority/status vocab a task can take, seeded here with the
    | package's built-in defaults (Task::TYPES/PRIORITIES/STATUSES) so the
    | published config documents them and can be edited to add/rename/reorder
    | values (priority/status rank — used by Task::prioritySql()/statusSql()
    | for board/list ordering — follows list order). `*_labels` optionally
    | maps a raw value to its display label; leave a map empty ([]) to
    | auto-humanize instead (`in_progress` -> `In Progress`).
    |
    | `backburner` is the parked status: consciously judged not actionable now
    | or anytime soon, OR actionable-but-blocked on an external event (a
    | scheduled cutover, an ops window). Non-terminal — distinct from `triage`
    | (unprocessed inbox) and `declined` (rejected) — and enterable from any
    | status: triage -> backburner parks a someday item, verifying -> backburner
    | parks code-done work awaiting its launch date.
    |
    | The three CLOSED statuses (TASK-1193, Task::closedStatuses()) each mean
    | exactly one thing: `done` = the prescribed work was completed; `resolved`
    | = dealt with, but not as written (a note saying what happened is
    | REQUIRED, enforced on every write path); `declined` = not done, by
    | decision. A custom vocab that drops `resolved` simply never offers it.
    */
    'workflow' => [
        // `question` (v0.12.3): an ASK is filed as this type (see `ask_type`).
        'types' => ['bug', 'feature', 'chore', 'debt', 'verify', 'question'],
        // The type an ASK's question task is filed as; null = inherit the asked-about task's type.
        'ask_type' => 'question',
        'priorities' => ['blocker', 'high', 'medium', 'low'],
        'statuses' => ['triage', 'open', 'in_progress', 'verifying', 'backburner', 'done', 'resolved', 'declined'],

        'type_labels' => [],
        'priority_labels' => [],
        'status_labels' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Label facets
    |--------------------------------------------------------------------------
    |
    | Labels carry a "kind" that decides how they render and which axis a board
    | can group by. `namespace_kinds` maps a label's NAME PREFIX (the part before
    | the first ':') to a kind:
    |   - `elevated` — the load-bearing axis (area:*, epic:*): elevated chips
    |     lead the card, and a board can swim-lane / group by them.
    |   - `meta` — provenance/plumbing (source:*, kind:*): surfaced only in the
    |     detail view, kept off cards and rows so they don't crowd the signal.
    | Any prefix not listed here (and any prefixless label) is a plain label.
    |
    | A per-label override lives in the `dispatch_labels.kind` COLUMN: set it and
    | that one label's kind wins over the namespace default (Label::effectiveKind).
    |
    | NOTE the intentional overlap: the `kind` entry in this map is the LABEL
    | NAMESPACE `kind:*` (e.g. `kind:regression`), which is unrelated to the
    | `kind` COLUMN just mentioned — different scopes that happen to share a
    | word. Don't "fix" it by renaming either.
    */
    'labels' => [
        'namespace_kinds' => [
            'area' => 'elevated',
            'epic' => 'elevated',
            'source' => 'meta',
            'kind' => 'meta',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Set `enabled` to false to register no routes and wire your own. `middleware`
    | guards the staff board/list/CLI-sync surfaces; `portal_middleware` guards
    | the submitter "my submissions" surface.
    */
    'routes' => [
        'enabled' => env('DISPATCH_ROUTES', true),
        'prefix' => env('DISPATCH_ROUTE_PREFIX', 'dispatch'),
        'name_prefix' => 'dispatch.',
        'middleware' => ['web', 'auth'],
        'portal_middleware' => ['web', 'auth'],
        'api_middleware' => ['api', 'auth'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Branding
    |--------------------------------------------------------------------------
    |
    | `name` appears in notifications. `task_url` is a callable/route-name used
    | to build the link back to a task in outbound notifications. If a route
    | name, it is called as route($name, $task).
    */
    'brand' => [
        'name' => env('DISPATCH_BRAND', config('app.name', 'Dispatch')),
        'task_url' => 'dispatch.show',
    ],

    /*
    |--------------------------------------------------------------------------
    | Main navigation — host links
    |--------------------------------------------------------------------------
    |
    | Extra links appended to the Dispatch layout's top navigation, after the
    | built-in Board / List / New / … links and before the search box — so a
    | host can tie Dispatch back into the rest of its app without publishing
    | the layout. Each entry: `label` plus either a literal `url` or a
    | `route` name (+ optional `params`; skipped when not registered).
    | Optional: `staff_only` (DispatchGate::isStaff()), `new_tab`, `title`.
    |
    |   'links' => [
    |       ['label' => 'Chat', 'url' => '/chat', 'staff_only' => true],
    |       ['label' => 'Dashboard', 'route' => 'dashboard'],
    |   ],
    */
    'nav' => [
        'links' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Capture widget
    |--------------------------------------------------------------------------
    |
    | The from-any-page floating "report a bug / suggest a feature" widget.
    | Drop <livewire:dispatch-widget /> into your layout; this master switch
    | lets an app disable it globally without touching the layout.
    */
    'widget' => [
        'enabled' => env('DISPATCH_WIDGET', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Attachments
    |--------------------------------------------------------------------------
    |
    | Images/files on tasks and comments. Files live on a PRIVATE disk under a
    | hashed path and are streamed through an authorized controller — never a
    | public URL. Keep `disk` off the `public` disk. (`disk` is read by the
    | default store; a host-bound `contracts.attachment_store` decides its own.)
    |
    | `allowed_mimes` is checked against the SERVER-sniffed type. What a
    | browser can show opens inline through the `view` route — raster images
    | and PDFs as themselves, CSV / text as plain text — and everything else
    | downloads (TaskAttachment::viewerKind()). SVG and HTML are deliberately
    | absent: both can carry script.
    */
    /*
    |--------------------------------------------------------------------------
    | Shipped Claude Code skills (TASK-1237)
    |--------------------------------------------------------------------------
    |
    | The package ships its skills as TEMPLATES; `php artisan
    | dispatch:skills:publish` renders them into `target` with these `vars`
    | and the host's overlay files (`overlays/<skill>/<slot>.md`). Edit the
    | vars or an overlay, re-publish, done — never hand-edit the rendered
    | copy (the publisher refuses to overwrite one without --force).
    | `dispatch:doctor` reports a stale copy. Unset vars take the package
    | defaults (SkillPublisher::vars()); `code_lane` defaults to agent.lane.
    */
    'skills' => [
        'publish' => ['dispatch-track', 'dispatch-agent-session', 'dispatch-batch-migrate'],
        'target' => base_path('.claude/skills'),
        'overlays' => base_path('.claude/dispatch-skills'),
        'vars' => [
            // 'app_name' => 'Acme',
            // 'remote_host' => 'www.example.com',          // the production instance
            // 'agent_sessions_path' => '/dispatch/agent-sessions',
            // 'focuses_path' => '/dispatch/focuses',
            // 'labels_path' => '/dispatch/labels',
            // 'code_lane' => 'engineering:developer',      // where code work is filed
            // 'host_order' => 'The board ranks every task itself.', // only with your own contracts.orderer
            // 'focuses_path' => '',                        // '' when Focus steering is not used
        ],
    ],

    'attachments' => [
        'enabled' => true,
        'disk' => env('DISPATCH_ATTACHMENT_DISK', 'local'),
        'path_prefix' => 'dispatch/attachments',
        'max_size_kb' => env('DISPATCH_ATTACHMENT_MAX_KB', 10240),
        'max_per_batch' => 10,
        'allowed_mimes' => [
            // shown inline
            'image/png', 'image/jpeg', 'image/gif', 'image/webp',
            'application/pdf',
            'text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'text/tab-separated-values',
            'application/json', 'text/xml', 'application/xml', 'text/markdown',
            // download only
            'application/zip',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Auto-capture uncaught exceptions
    |--------------------------------------------------------------------------
    |
    | When enabled, an uncaught 500-level exception opens a deduped `bug` task
    | in triage labeled `source:exception`. OFF by default — enable deliberately
    | and mind overlap with an existing error tracker (e.g. Sentry).
    */
    'capture' => [
        'exceptions' => env('DISPATCH_CAPTURE_EXCEPTIONS', false),
        'environments' => ['production'],
        'label' => 'source:exception',

        // Rate limiter applied to POST /capture + the attachment upload route
        // by the routes file (a later wave). null/false = no throttle; a
        // limiter string like '30,1' (30/min), or ['max' => 30, 'per' => 1].
        'throttle' => '60,1',

        // TASK-997 part A — the lane the footer "Report a Bug / Feedback"
        // widget stamps on every NEW capture, e.g. 'marketing:developer' for a
        // dev-lane-only support form. null (default) stamps no lane. A value
        // that fails LaneResolver::isLane() is ignored (logged), never a
        // failed capture — the same graceful-degradation posture as every
        // other lane write path's invalid input.
        'lane' => env('DISPATCH_CAPTURE_LANE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Programmatic reporter (the DispatchTask facade)
    |--------------------------------------------------------------------------
    |
    | Powers DispatchTask::report()/bug()/feature()/fromException(). The create
    | runs through a queueable job: sync by default (returns the Task), or set
    | `queue` to a queue name to offload it (returns null). Env gating, throttle,
    | and context capture happen before dispatch; dedupe happens in the job.
    */
    'reporter' => [
        'enabled' => env('DISPATCH_REPORTER', true),

        // null / [] = all environments; e.g. ['production'] to gate out dev noise.
        'environments' => null,

        // false = run synchronously (dispatchSync). A queue name string (or true)
        // offloads to the queue (dispatch). `connection` optionally overrides it.
        'queue' => env('DISPATCH_REPORTER_QUEUE', false),
        'connection' => env('DISPATCH_REPORTER_CONNECTION'),

        // Minimum seconds between writes for the same dedupe signature (0 = off).
        // Protects the DB/board from an error storm.
        'throttle_seconds' => 60,

        // The priority an exception files at (DispatchManager::fromException).
        // null = the ordinary default. Set it to a priority in
        // `notifications.email_priorities` to make a live break announce
        // itself instead of waiting to be noticed on the board.
        'exception_priority' => null,

        // Attach request context (url/method/route/user/input) to the task.
        'capture_request' => true,

        // Keys whose values are scrubbed from captured input/context.
        'redact' => [
            'password', 'password_confirmation', 'current_password',
            'token', '_token', 'secret', 'api_key', 'authorization', 'cookie',
        ],

        'exception_label' => 'source:exception',
        'trace_frames' => 20,

        // fromException() writes a task BODY as well as a title, because the
        // title is truncated at 120 chars and everything else would otherwise
        // be buried in the raw context JSON. The body carries the full message
        // plus the first N stack frames (application frames marked `»`).
        // Deliberately not the whole trace — the meat is near the top, but
        // rarely in the first frame or two. 0 frames = message only.
        'description_frames' => 30,
        'description_message_chars' => 4000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */
    'notifications' => [
        'enabled' => env('DISPATCH_NOTIFICATIONS', true),
        'channels' => ['mail'],

        // PRIORITY IS THE VOLUME KNOB. A task at one of these priorities is
        // loud enough to email STAFF about (and its subject carries an alarm);
        // anything quieter is left to whatever in-app indicator the host has,
        // so an inbox stays worth reading.
        //
        // ⛔ This never silences a SUBMITTER's receipt — "your request was
        // received", and what happened to it since, sends unless the task is
        // SILENT (below). See MailNotifier::send().
        'email_priorities' => ['blocker', 'high'],

        // A task at one of these priorities sends NO email at all, the
        // submitter's receipt included: low work is mostly agent- or
        // system-filed, and its submitter already knows (owner, 2026-09-23).
        'silent_priorities' => ['low'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Assignable users
    |--------------------------------------------------------------------------
    |
    | Who the assignee dropdowns (task detail, list bulk-assign) and the
    | CC/watcher picker offer. By default: the whole user table — fine for a
    | single-team app, noise for a host whose user table also holds imported
    | customer accounts. `email_domains` filters to staff domains (e.g.
    | ['centerpointlargeprint.com']); `resolver` is the full override — an
    | invokable class returning the base Eloquent Builder — for hosts whose
    | staff criterion isn't a domain. `limit` caps the option list (0 = off).
    */
    'assignees' => [
        'email_domains' => array_filter(explode(',', (string) env('DISPATCH_ASSIGNEE_DOMAINS', ''))),
        'resolver' => null,
        'limit' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Groups (teams)
    |--------------------------------------------------------------------------
    |
    | Named teams a task can be assigned to while "assignee" stays a singular
    | value (`assignee_group`). Members are user ids (int) or emails (string,
    | case-insensitive). A group assignment notifies every member and counts
    | each of them as a GATE A participant for visibility. Config-defined, not
    | a table: groups change rarely and hosts already maintain the published
    | config.
    |
    |     'groups' => [
    |         'it'       => ['alice@example.com', 'bob@example.com'],
    |         'accounts' => [12, 15],
    |     ],
    */
    'groups' => [],

    /*
    |--------------------------------------------------------------------------
    | Board
    |--------------------------------------------------------------------------
    |
    | Kanban board tuning. `done_limit` caps how many cards load into the Done
    | column so a long-lived board doesn't drag in years of history (0/null =
    | unbounded). `manual_order` false keeps today's priority-primary sort;
    | true lets a manual drag position stick instead of being resorted by
    | priority on every render.
    */
    'board' => [
        'done_limit' => 50,
        'manual_order' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Staleness
    |--------------------------------------------------------------------------
    |
    | Flags a task as stale once it hasn't moved in `threshold_days` (~6 weeks
    | by default). Purely a display/reporting signal — set `enabled` false to
    | turn it off entirely.
    */
    'staleness' => [
        'enabled' => true,
        'threshold_days' => 42,
    ],

    /*
    |--------------------------------------------------------------------------
    | Markdown
    |--------------------------------------------------------------------------
    |
    | Renders task/comment bodies with league/commonmark when enabled (HTML
    | input escaped, unsafe links disallowed — see Support\Markdown). false
    | falls back to a plain nl2br(e($text)) render with no markdown parsing.
    */
    'markdown' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cross-instance sync (optional, package<->package only)
    |--------------------------------------------------------------------------
    |
    | `dispatch:pull` / `dispatch:push` move task state between two installs of
    | THIS package on the same schema (e.g. local dev <-> production). Leave the
    | URL unset and the verbs no-op gracefully; the local agent loop still works.
    */
    'sync' => [
        'remote_url' => env('DISPATCH_REMOTE_URL'),
        'token' => env('DISPATCH_REMOTE_TOKEN'),
        'timeout' => env('DISPATCH_REMOTE_TIMEOUT', 30),
        'verify_ssl' => env('DISPATCH_REMOTE_VERIFY_SSL', true),
    ],

    'jsonld' => [
        'vocab' => env('DISPATCH_JSONLD_VOCAB', 'https://sgrjr.dev/schema/dispatch/v1#'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Remote agent seam (§19/§20)
    |--------------------------------------------------------------------------
    |
    | A dedicated, human-commissioned agent API so a remote Claude agent can work
    | the PRODUCTION backlog without a standing credential. OFF by default —
    | enable deliberately on the authoritative (production) instance. An agent
    | REQUESTS a session, a human approves it in the "Agent Sessions" UI, and a
    | short-TTL bearer token is issued for the verb loop.
    |
    | `bootstrap_secret` gates the unauthenticated request endpoint (send it as
    | the X-Dispatch-Bootstrap header). Required in production; leave unset only
    | on a trusted/local network (see VerifyBootstrapSecret). `verbs` is the
    | global allowlist a session's scopes are bounded by — no delete, and the
    | one many-task verb (`batch`) is additive-only (upsert, never replace/delete).
    | `remote.*` is the CLIENT side (a dev box driving `dispatch:* --remote`).
    */
    'agent' => [
        'enabled' => env('DISPATCH_AGENT', false),
        'middleware' => ['api'],
        'bootstrap_secret' => env('DISPATCH_AGENT_BOOTSTRAP_SECRET'),
        // Approved token TTL (s). A backstop, not the lifecycle — sessions end
        // via dispatch:session:end; expiry mid-run 401s that closing call and
        // loses the session's stamped metrics, so keep this generous.
        'session_ttl' => (int) env('DISPATCH_AGENT_SESSION_TTL', 10800),
        'request_ttl' => (int) env('DISPATCH_AGENT_REQUEST_TTL', 900),   // pending-approval window (s)
        // How often an agent's `session:status --wait` re-asks whether a human
        // has approved (s). The SERVER hands this down in every poll body, so
        // this value — on the authoritative instance — is the cadence. Keep it
        // under `request_throttle` with room to spare: at 5s a 60s wait made 12
        // calls against a 10/min limit and tripped a 429 on every long wait.
        'poll_interval' => (int) env('DISPATCH_AGENT_POLL_INTERVAL', 15),
        // Per-IP limit on the un-authed session endpoints (request + poll).
        'request_throttle' => env('DISPATCH_AGENT_REQUEST_THROTTLE', '10,1'),
        'verb_throttle' => env('DISPATCH_AGENT_VERB_THROTTLE', '120,1'),
        // TASK-1328 — 'attach' uploads a local file onto a task (or one of its
        // comments): the write counterpart to 'attachment' (the download).
        'verbs' => ['next', 'queue', 'show', 'add', 'note', 'done', 'claim', 'batch', 'handoff', 'perform', 'attachment', 'attach', 'runbook'],

        // TASK-999 (R24) — the lane an agent session SERVES by default: which
        // work `next`/`claim` will offer it. Null (the default) = unrestricted,
        // the whole open board, so a host that hasn't adopted lanes sees no
        // change. A session can request a different lane (`--lane=`), and the
        // approver sees and can change it at /it/agent-sessions before granting
        // — this is only what an unspecified request falls back to.
        //
        // A session granted `marketing:developer` is served that lane plus the
        // departments above it (bare `marketing`), never a sibling sub-lane
        // (`marketing:sales`) and never another department. Claim-by-code is
        // always exempt, so a human can still hand an agent any task.
        'lane' => env('DISPATCH_AGENT_LANE'),

        // TASK-1237 — the lane a task an AGENT files lands in when the add
        // names none (`dispatch:add` / a batch `add` over the agent API).
        // null (default) = no department, as before; 'session' = the lane
        // the filing session was granted (normally the developer lane — an
        // agent's filings are overwhelmingly code work); or a lane key. An
        // explicit --lane always wins.
        'add_lane' => env('DISPATCH_AGENT_ADD_LANE'),

        // TASK-1021 (approval lane): a session request files an "Approval requested" task in
        // THIS lane: the people who decide agent access. Null = the
        // no-department lane (every staff user sees it).
        'approval_lane' => env('DISPATCH_AGENT_APPROVAL_LANE'),

        // Does a laned agent also get the NO-DEPARTMENT lane (R15: that lane is
        // open to any user or department)? True keeps unrouted work reachable —
        // the sane default while a backlog is still mostly unlaned. Set false to
        // require a human to route work into a lane before any agent claims it.
        'lane_includes_unrouted' => (bool) env('DISPATCH_AGENT_LANE_INCLUDES_UNROUTED', true),

        // TASK-1059 — the AGENT HOLDER: one user (an id or an email) whose name
        // on a task means "waiting for an agent". Null (the default) = off.
        // When set:
        //   - `handoff --to=<holder>` moves the ball on the SAME task and never
        //     re-lanes it (a CS reply drafted by an agent is still CS's work);
        //     an ASK to the holder is refused.
        //   - `next`/`claim` serve holder-held tasks to EVERY session, whatever
        //     its lane, and offer them before the general backlog.
        //   - an agent claim keeps the holder as assignee (attribution rides
        //     the claimed event's agent_name / agent_session_id).
        //   - `queue --held-by-agent` lists the holder's inbox.
        // ⛔ Routing only: the holder is never a login and never an authority.
        'holder' => env('DISPATCH_AGENT_HOLDER'),

        // Explicit denylist — the supported way to WITHHOLD a shipped verb. The
        // grant ceiling for an explicitly-requested scope is the UNION of `verbs`
        // and the package's known verbs (AgentSessionService::KNOWN_VERBS), so a
        // stale *published* config can't silently drop a verb the package ships
        // (GAP-3). To withhold one (e.g. `batch` on a public instance), list it
        // here rather than removing it from `verbs`.
        'disabled_verbs' => [],

        // Batch "memorialize" endpoint (POST agent/batch). Additive + server-
        // bounded (no delete, labels attach not replace, status never assumed
        // done) so it stays inside the curated-verb posture. `max_operations`
        // caps a single request so it can't become an unbounded bulk write
        // (0 = uncapped — not recommended on a public instance).
        'batch' => [
            'max_operations' => (int) env('DISPATCH_AGENT_BATCH_MAX', 200),

            // Whole-manifest byte cap. Op-count alone never bounded SIZE, and a
            // payload that dies at the web server's body limit does so BELOW the
            // app, where no dispatch error can reach the caller — an opaque 500
            // with no cause. Set under a typical 8M post_max_size so the legible
            // 422 wins the race; raise it only alongside the server limit.
            // 0 = uncapped (not recommended). See DispatchBatchService.
            'max_payload_bytes' => (int) env('DISPATCH_AGENT_BATCH_MAX_BYTES', 4194304),
        ],

        'remote' => [
            'url' => env('DISPATCH_AGENT_REMOTE_URL'),
            'token_path' => env('DISPATCH_AGENT_TOKEN_PATH'),
            // Per-agent sessions: with no explicit token_path, the first
            // non-empty env var named here keys the session file
            // (~/.dispatch/sessions/<key>/agent-token.json), so concurrent
            // agents on one box each request, refresh and end their OWN
            // session. CLAUDE_CODE_SESSION_ID is set by Claude Code in every
            // shell it spawns. No value found = the box-wide file.
            'session_key_env' => ['DISPATCH_AGENT_SESSION', 'CLAUDE_CODE_SESSION_ID'],
            // Sticky remote: while an approved session token exists (the dotfile
            // is created at approval and deleted on session:end/401), the verbs
            // default to the remote — a loud target line names the host on every
            // call, and --local overrides per call. Set false to require the
            // explicit --remote flag on every call instead.
            'sticky' => env('DISPATCH_AGENT_STICKY', true),

            // Pre-expiry warning threshold, in MINUTES. A session dies by TTL
            // mid-loop, and the failure mode is not a clean stop: a `note` that
            // succeeds followed by a `done` that 401s leaves a HALF-APPLIED
            // close — the task carries its full audit note but not its status
            // transition, reading as in-flight with no agent on it. Warning only
            // once the token is already past expiry arrives on the call that is
            // already failing, so the remaining TTL is surfaced while there is
            // still time to `session:refresh` at a safe boundary. 0 disables.
            'expiry_warning_minutes' => (int) env('DISPATCH_AGENT_EXPIRY_WARNING_MINUTES', 10),

            // Whether a work cycle plausibly fits before expiry, in MINUTES —
            // checked at CLAIM time, the last natural boundary before an agent
            // starts work it may not be able to close.
            'claim_cycle_minutes' => (int) env('DISPATCH_AGENT_CLAIM_CYCLE_MINUTES', 15),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent run metrics
    |--------------------------------------------------------------------------
    |
    | Powers `dispatch:metrics`, which reads the local Claude Code transcript and
    | stamps per-task token/cost/tool/duration figures under context.result.metrics.
    | A model can't read its own usage mid-run, so the numbers come from the
    | transcript JSONL — never from the agent's say-so.
    |
    | `session_file` is where the SessionStart hook (`dispatch:metrics:capture`)
    | writes the current transcript path; discovery falls back to the newest
    | transcript for this project if it's absent. `transcript_root` overrides the
    | default `~/.claude/projects` location.
    |
    | `pricing` is $ / 1M tokens per model, prefix-matched against the transcript's
    | model id (so `claude-opus-4-8` matches `claude-opus-4-8[1m]`). Raw tokens are
    | stored durably; cost is derived here, so edit these rates rather than trusting
    | a baked-in dollar figure. `cache_write` defaults to the 5-minute-TTL rate
    | (1.25x input); Claude Code may use the 1-hour TTL (2x) — adjust if that
    | matters for your accounting.
    |
    | `touch_time` powers a derived "estimated human touch-time" figure — a
    | deterministic, versioned estimate of the focused human minutes the same
    | workflow would have taken. Like cost, it is computed at READ time from the
    | stamped signals (never stored), so historical tasks re-derive whenever you
    | tune these coefficients — edit them rather than trusting the baked-in
    | numbers, and bump `version` when you retune (it renders in the label).
    | Delete or null the block to hide the figure everywhere.
    */
    'metrics' => [
        'session_file' => storage_path('app/dispatch/agent-session.json'),
        'transcript_root' => env('DISPATCH_METRICS_TRANSCRIPT_ROOT'),

        'pricing' => [
            'claude-opus-4-8' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
            'claude-sonnet-5' => ['input' => 3.00, 'output' => 15.00, 'cache_write' => 3.75, 'cache_read' => 0.30],
            'claude-haiku-4-5' => ['input' => 1.00, 'output' => 5.00, 'cache_write' => 1.25, 'cache_read' => 0.10],
            'claude-fable-5' => ['input' => 10.00, 'output' => 50.00, 'cache_write' => 12.50, 'cache_read' => 1.00],
        ],

        // Estimated human touch-time — modeled focused touch-time for the same
        // workflow (no queue latency), NOT a measurement. See the banner above.
        'touch_time' => [
            'version' => 'v1',

            // Orientation + reading the task + commit/PR overhead a human pays
            // once per task, by task type; 'default' covers unknown/null types.
            'base_minutes' => [
                'default' => 10,
                'bug' => 15,
                'feature' => 20,
                'chore' => 5,
                'debt' => 15,
                'verify' => 10,
            ],

            // Minutes per tool call by category. The lists map raw stamped tool
            // names (PascalCase, as they appear in the tools histogram) into
            // categories; any unlisted name counts as 'other'.
            'per_tool_minutes' => ['mutate' => 4.0, 'bash' => 1.5, 'other' => 0.5],
            'mutate_tools' => ['Edit', 'Write', 'MultiEdit', 'NotebookEdit'],
            'bash_tools' => ['Bash', 'PowerShell'],

            // Per-category ceilings so huge sweeps (500 Edits) don't produce
            // absurd totals: each category contributes min(count × rate, cap).
            'category_cap_minutes' => ['mutate' => 240, 'bash' => 90, 'other' => 60],

            // Parallel subagent work a human would have done serially.
            'per_subagent_minutes' => 5,
            'subagent_cap_minutes' => 60,

            // Wall-clock enters only as + min(duration_minutes × weight, cap) —
            // a capped, low-weight term, never a multiplier on the whole run.
            'duration_weight' => 0.15,
            'duration_cap_minutes' => 20,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Approvals (TASK-1021, PU-2.10)
    |--------------------------------------------------------------------------
    |
    | Things that are BLOCKED until a person says yes or no file an "Approval
    | requested" task (Sgrjr\Dispatch\Services\ApprovalTasks). Each kind maps
    | to its Approvable class, so a task can find its approvable again. Only
    | Approve / Deny / expiry closes such a task: done, batch, board and agent
    | verbs are refused.
    |
    | `channel` (TASK-1950) picks how a new request reaches its approvers:
    |   'task'  — the "Approval requested" task above (the default);
    |   'event' — NO task. The host delivers it from Events\ApprovalRequested
    |             (e.g. a chat message with Approve / Deny buttons) and decides
    |             it with ApprovalTasks::approveItem() / denyItem().
    | Either way Events\ApprovalRequested and Events\ApprovalDecided fire, and
    | the kind's own screen (agent sessions) keeps working.
    |
    */
    'approvals' => [
        'channel' => env('DISPATCH_APPROVAL_CHANNEL', 'task'),
        'kinds' => [
            'agent_session' => \Sgrjr\Dispatch\Models\AgentSession::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Task kinds (TASK-1188)
    |--------------------------------------------------------------------------
    |
    | A task KIND defines its own controls: actions (Approve / Deny…), which
    | default controls it hides, whether its status is LOCKED to its own
    | actions, a panel, and which actions an agent may run. Each entry maps a
    | key to a class implementing Sgrjr\Dispatch\Contracts\TaskKind (extend
    | Sgrjr\Dispatch\Kinds\BaseTaskKind). A task is of kind <key> when its
    | `context.<key>` is an array: a SYSTEM-set marker only the kind's own
    | service may write. ONE action path (Sgrjr\Dispatch\Services\TaskActions)
    | serves TaskShow, the agent API (`show` lists them, `perform` runs them)
    | and a host's own screens. Removing an entry degrades its tasks to the
    | default controls.
    |
    */
    'task_kinds' => [
        'approval' => \Sgrjr\Dispatch\Kinds\ApprovalKind::class,
        'runbook' => \Sgrjr\Dispatch\Kinds\RunbookKind::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Runbooks (v0.13.0)
    |--------------------------------------------------------------------------
    |
    | A RUNBOOK is a task kind (Sgrjr\Dispatch\Kinds\RunbookKind) an agent files
    | with `dispatch:runbook`: ordered steps, each naming the task it checks, where
    | it happens, what to do and what should be seen. A person (or, for a step
    | marked `actor: agent`, an agent) records Pass / Fail / Skip per step; a
    | checked task whose steps all passed closes itself.
    |
    | `type`            the task type a runbook is filed as (falls back to the first
    |                   type in `workflow.types` when this one is not in the vocabulary).
    | `handoff_status`  the status an agent hands work back in. ONLY a task in it is
    |                   closed when its runbook steps all pass.
    | `hosts`           host label => base URL, so a step's `path` becomes a link
    |                   (`url` in the panel). Null = no base: the url is the bare path.
    |
    */
    'runbook' => [
        'type' => 'verify',
        'handoff_status' => 'verifying',
        'hosts' => [
            'production' => env('DISPATCH_RUNBOOK_HOST_PRODUCTION'),
            'dev' => env('DISPATCH_RUNBOOK_HOST_DEV'),
        ],
    ],
];
