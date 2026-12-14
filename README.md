# Dispatch

Drop-in task / bug / feature dispatch pipeline for Laravel: capture from any
page (with screenshots), a Kanban board + list for staff, a submitter portal,
and a CLI verb-loop that AI agents drive.

Dispatch is a standalone package (`sgrjr/dispatch`) designed to be installed
into any Laravel 11, 12 or 13 app with Livewire 3 or 4 (PHP 8.2+; Laravel
13 itself needs PHP 8.3+), not just one project. Everything app-specific
(who's staff, what "tenant" means, who submitted a task) is a config-bound
seam — the package ships sane single-team defaults and lets you override
exactly the three points where your app's rules matter.

This guide walks through installing Dispatch into a **brand-new third app**,
so it doubles as the "multi-project ready" proof: nothing below assumes any
prior Dispatch install.

---

## 1. Install

Dispatch isn't (yet) on Packagist, so pull it straight from GitHub via a VCS
repository entry.

```jsonc
// composer.json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/sgrjr/dispatch"
        }
    ]
}
```

```bash
# Recommended: a tagged release (stable; picks up 0.10.x patches)
composer require sgrjr/dispatch:^0.10

# Or track the latest unreleased tip of the master branch (bleeding edge).
# NOTE: "dev-master" is Composer's alias for the `master` branch — not a branch
# literally named dev-master — and pulls unreleased code.
# composer require sgrjr/dispatch:dev-master
```

@dev is the latest-and-greatest lane. It stays unpinned, so every composer update floats to the newest available release, and it picks up each new tag automatically — no version bump in composer.json required.

The one nuance: if prefer-stable is on in host application, @dev grabs the newest tagged release. If by "latest and greatest" you want the bleeding edge of untagged master commits, that'd be dev-master instead. But for tracking newest releases as they ship, @dev is correct.

Publish the config and migrations, then migrate:

```bash
php artisan vendor:publish --tag=dispatch-config
php artisan vendor:publish --tag=dispatch-migrations
php artisan migrate
```

This creates `config/dispatch.php`. The package's migrations are namespaced
(`dispatch_tasks`, `dispatch_labels`, `dispatch_task_label`,
`dispatch_task_comments`, `dispatch_task_attachments`) so they never collide with
a table your app already owns, and they load automatically — `php artisan migrate`
runs them without publishing. (Publish them with `--tag=dispatch-migrations` only
if you want to edit them in your own `database/migrations/`.)

Optional publish tags:

```bash
# Blade views, if you want to override the shipped dispatch:: views
php artisan vendor:publish --tag=dispatch-views

# Compiled front-end assets used by the Livewire components
php artisan vendor:publish --tag=dispatch-assets

# Claude Code skills (dispatch-track + dispatch-agent-session) into .claude/skills/.
# Required for the skills to work at all — Claude Code discovers skills only from
# your project's .claude/skills, never from vendor/. Re-run with --force to re-sync
# after upgrading; without --force it skips files you've already customized (e.g. an
# agent-session skill you've pointed at your own production host).
php artisan vendor:publish --tag=dispatch-skills
```

---

## 2. Point Dispatch at your User model

`config/dispatch.php` resolves every model through a map so the package never
hard-references a concrete class. Set the one that matters for a fresh
install — your app's User:

```php
// config/dispatch.php
'models' => [
    'user' => env('DISPATCH_USER_MODEL', App\Models\User::class),
    // task / task_comment / label / task_attachment default to the
    // package's own models — leave these unless you're subclassing one
    // (e.g. to add a tenant column) to teach Dispatch about it.
],
```

or in `.env`:

```
DISPATCH_USER_MODEL=App\Models\User
```

---

## 3. The contract bindings

Dispatch's portability seams are bound in `config/dispatch.php` under
`contracts`:

```php
'contracts' => [
    'gate' => Sgrjr\Dispatch\Support\DefaultGate::class,
    'tenant' => Sgrjr\Dispatch\Support\NullTenantResolver::class,
    'submitter' => Sgrjr\Dispatch\Support\AuthSubmitterResolver::class,
    'topic' => Sgrjr\Dispatch\Support\NullTopicResolver::class,
    'origin' => Sgrjr\Dispatch\Support\NullOriginResolver::class,
    'lanes' => Sgrjr\Dispatch\Support\NullLaneResolver::class,
],
```

| Contract | Interface | Shipped default | What it decides |
|---|---|---|---|
| **DispatchGate** | `Sgrjr\Dispatch\Contracts\DispatchGate` | `DefaultGate` — any authenticated user is staff and sees everything; guests see only `is_public` tasks | Who may use the staff board/list/CLI (`isStaff`), who's a superuser (`canSeeAll`), and — critically — the **one** query scope (`scopeVisible`) every task query in the package is passed through |
| **TenantResolver** | `Sgrjr\Dispatch\Contracts\TenantResolver` | `NullTenantResolver` — no-op | Stamps your app's tenant column(s) onto a task at creation time (it never filters queries — your `DispatchGate` does that, using this resolver internally if it needs to) |
| **SubmitterResolver** | `Sgrjr\Dispatch\Contracts\SubmitterResolver` | `AuthSubmitterResolver` — current auth id, or the lowest-id user for system/CLI captures | Who a task is attributed to when there's no clear actor |
| **TopicResolver** | `Sgrjr\Dispatch\Contracts\TopicResolver` | `NullTopicResolver` — no-op | Resolves a task's `topic_type`/`topic_id` anchor (what it's ABOUT) into a model/label/URL, and stamps the `topic_account_key` rollup. See "Anchor fields" below |
| **OriginResolver** | `Sgrjr\Dispatch\Contracts\OriginResolver` | `NullOriginResolver` — no-op | Resolves a task's `origin_type`/`origin_id` anchor (where it came FROM) into a model/label/URL. See "Anchor fields" below |
| **LaneResolver** | `Sgrjr\Dispatch\Contracts\LaneResolver` | `NullLaneResolver` — no-op (inert) | Validates/labels/lists lanes (the department, or role sub-lane, that WORKS a task) and decides who may route/claim into one. See "Lanes" below |
| **TaskOrderer** | `Sgrjr\Dispatch\Contracts\TaskOrderer` | `DefaultTaskOrderer` — priority, position, id; a pick is steered by the active Focuses | Which task comes first on `next`, `claim`, `queue` and the agent API (`contracts.orderer`). It orders and picks; it never filters. A host that binds its own owns the order everywhere at once, and Focus steering applies only if its `pick()` keeps it. A task handed to the agent holder is still served first |

Neither TopicResolver, OriginResolver, nor LaneResolver ever filters a query
or widens visibility — that stays exclusively `DispatchGate::scopeVisible()`'s
job.

The shipped `DefaultGate` is fine for a small single-team app where "logged
in" == "staff". Most real installs split staff from submitters — bind your
own.

### Example: a custom DispatchGate

```php
// app/Support/Dispatch/AppDispatchGate.php
namespace App\Support\Dispatch;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Sgrjr\Dispatch\Contracts\DispatchGate;

class AppDispatchGate implements DispatchGate
{
    public function isStaff(?Authenticatable $user): bool
    {
        return $user !== null && $user->hasRole('staff');
    }

    public function canSeeAll(?Authenticatable $user): bool
    {
        return $user !== null && $user->hasRole('admin');
    }

    public function scopeVisible(Builder $query, ?Authenticatable $user): Builder
    {
        if ($this->canSeeAll($user)) {
            return $query; // superuser: unconstrained
        }

        if ($this->isStaff($user)) {
            return $query; // staff: sees every task (add tenant limits here if needed)
        }

        if ($user === null) {
            return $query->where('is_public', true); // guest
        }

        // Ordinary submitter: their own tasks, plus anything public.
        return $query->where(function (Builder $q) use ($user) {
            $q->where('is_public', true)
                ->orWhere('submitter_user_id', $user->getAuthIdentifier());
        });
    }
}
```

```php
// config/dispatch.php
'contracts' => [
    'gate' => App\Support\Dispatch\AppDispatchGate::class,
    // ...
],
```

Never write a second, ad-hoc `where()` for visibility anywhere in your app —
route every task query through `scopeVisible()` (or `Gate::authorize(...,
$task)`, which delegates to it via `TaskPolicy`).

---

## 4. From-any-page capture widget

Dispatch ships two interchangeable widgets — pick the one that matches your host's
front end. Both open the same modal (title / type / description, **paste a
screenshot**, and built-in links to the board / your submissions) and POST to the
headless `POST /dispatch/capture` endpoint. Every submission auto-captures the
current page URL plus structured diagnostics (recent console errors, user agent,
viewport).

**Blade / Livewire hosts** — drop the Livewire component into your layout:

```blade
{{-- resources/views/layouts/app.blade.php --}}
<body>
    @yield('content')
    <livewire:dispatch-widget />
</body>
```

**Inertia / Vue (or any JS) hosts** — publish the Vue component and place it
yourself (e.g. inline in a footer):

```bash
php artisan vendor:publish --tag=dispatch-vue
```
```vue
<script setup>
import DispatchWidget from '@/vendor/dispatch/DispatchWidget.vue';
</script>
<template>
  <footer>
    <!-- variant="float" (default floating button) or "inline" for a footer trigger -->
    <DispatchWidget variant="inline" label="Send Feedback" />
  </footer>
</template>
```

The Vue widget is dependency-free and talks to `/dispatch/capture` directly (CSRF
via the `<meta name="csrf-token">` tag). Disable the shipped widgets globally
without touching your layout:

> **Keeping the Vue widget up to date.** `vendor:publish` **copies** the file —
> it does not symlink it. Editing `resources/js/DispatchWidget.vue` in this
> package has **no effect** on an app that already published it; the app's copy
> is now stale and `vendor:publish` silently skips files that already exist.
> Every time the widget changes, refresh it with `--force`:
>
> ```bash
> php artisan vendor:publish --tag=dispatch-vue --force
> ```
>
> Only pass `--force` for `dispatch-vue`. Never re-run
> `vendor:publish --tag=dispatch-config --force` on an app that has already
> hand-edited `config/dispatch.php` (e.g. custom contract bindings, §3) —
> `--force` overwrites the whole file and would clobber those edits.

```php
// config/dispatch.php
'widget' => ['enabled' => env('DISPATCH_WIDGET', true)],
```

---

## 5. Staff board / list / portal routes

The service provider registers these routes automatically once the Livewire
UI classes exist in the package (`dispatch.routes.enabled`, default `true`):

| Route name | Path (default prefix `dispatch`) | Component | Middleware |
|---|---|---|---|
| `dispatch.index` | `/dispatch` | `TaskList` | `dispatch.routes.middleware` (`web`, `auth`) |
| `dispatch.board` | `/dispatch/board` | `TaskBoard` (kanban) | same |
| `dispatch.create` | `/dispatch/new` | `TaskCreate` | same |
| `dispatch.show` | `/dispatch/{task:code}` | `TaskShow` | same |
| `dispatch.focuses` | `/dispatch/focuses` | `FocusPanel` (staff focus mgmt) | same |
| `dispatch.portal` | `/dispatch/mine` | `MySubmissions` | `dispatch.routes.portal_middleware` |
| `dispatch.attachments.store` | `POST /dispatch/attachments` | `AttachmentController@store` | same |
| `dispatch.attachments.download` | `GET /dispatch/attachments/{attachment}/download` | `AttachmentController@download` | same |
| `dispatch.attachments.destroy` | `DELETE /dispatch/attachments/{attachment}` | `AttachmentController@destroy` | same |
| `dispatch.api.sync.snapshot` | `GET /api/dispatch/snapshot` | `SyncController@snapshot` | `dispatch.routes.api_middleware` |
| `dispatch.api.sync.apply` | `POST /api/dispatch/apply` | `SyncController@apply` | same |

Change the URL prefix, name prefix, or middleware stacks entirely in
`config/dispatch.php` under `routes`. Set `routes.enabled` to `false` and
wire your own routes to the same Livewire component classes if you need a
non-default mount point.

### Linking back into your app — `nav.links`

The layout's top navigation takes host-configured links, appended after the
built-in ones (before the search box), so Dispatch reads as part of your app
without publishing the layout view:

```php
// config/dispatch.php
'nav' => [
    'links' => [
        ['label' => 'Chat', 'url' => '/chat', 'staff_only' => true],
        ['label' => 'Dashboard', 'route' => 'dashboard'],
        ['label' => 'Docs', 'url' => 'https://docs.example.test', 'new_tab' => true],
    ],
],
```

Each entry needs a `label` and either a literal `url` or a `route` name (plus
optional `params`). A route that is not registered is skipped, not rendered
dead. Optional keys: `staff_only` (shown only when `DispatchGate::isStaff()`),
`new_tab`, `title` (tooltip). Resolution lives in `Support\NavLinks`.

---

## 6. The CLI verb loop

Dispatch ships a small set of `dispatch:*` Artisan commands designed for both
a human and an AI agent to drive the same task lifecycle from the terminal.
Every command that emits data supports `--json` for machine consumption.

```
dispatch:add    <title> [--type=] [--priority=] [--status=] [--description=]
                [--public] [--label=]*  [--submitter=] [--due=]
                → create a task (goes through DispatchTaskService — never a bare Task::create)

dispatch:next   [--type=] [--label=] [--no-focus] [--json]
                → the single highest-priority open task, ordered
                  in_progress > open > triage, then blocker > high > medium > low
                  (focus-steered by default — see "Labels & focus"; --no-focus
                  bypasses)

dispatch:queue  [--n=10] [--type=] [--priority=] [--label=] [--status=]*
                → the next N tasks in the same priority order, as a table

dispatch:show   <code> [--no-internal] [--json]
                → full detail for one task: fields, labels, submitter/assignee, full thread

dispatch:note   <code> <body> [--public] [--author=]
                → append a comment; internal by default, --public makes it customer-visible

dispatch:done   <code> [--status=done|resolved|declined|verifying|backburner] [--note=|--note-file=] [--due=]
                → close out a task with an optional commit/PR ref and closing note.
                  done = the prescribed work was completed; resolved = dealt with,
                  but not as written (--note REQUIRED: what actually happened);
                  declined = not done, by decision. All three are closed;
                  --status=backburner parks it (triaged, consciously not actionable
                  now — or code-done but blocked on an external date) without
                  declining; unpark later with --status=open (or triage/verifying)

dispatch:edit   <code> [--title=] [--description=] [--description-file=] [--due=] [--assignee=] [--local] [--json]
                → edit a task's title / description / due date / assignee.
                  --assignee=<id|email|none> reassigns the SAME task in any status:
                  no lane move, no new task (handoff mints one across lanes; claim
                  refuses past open/triage); records an assignee_change event and
                  calls the notifier's taskAssigned. The OLD description is
                  memorialized as an internal timeline comment before the new one is
                  applied, so an edit never loses history. --description-file=PATH
                  (or `-` for stdin) reads a long body from a file instead of inline —
                  a description is the longest text this package writes, and inline
                  markdown on one command line is a quoting hazard

dispatch:merge  <loser> <winner> [--local] [--json]
                → fold a duplicate into its canonical task: comments reparent, labels
                  union, both sides get a memorial, and the loser is soft-deleted
                  with duplicate_of / status stamped

dispatch:labels [--unused] [--max-uses=N] [--json]
                → the label vocabulary with how many tasks carry each, fewest
                  first — --unused / --max-uses=1 narrow it to the noise

dispatch:labels:replace <label>... --with=<canonical> [--dry-run] [--local] [--json]
dispatch:labels:retire  <label>... [--dry-run] [--local] [--json]
                → label cleanup across EVERY task (see "Cleaning up labels");
                  local-only like merge — against production, use /labels

dispatch:pull   [--path=] [--dry-run]
                → fetch canonical task state from a remote Dispatch install
                  (dispatch.sync.remote_url / dispatch.sync.token) and import it locally

dispatch:push   [--path=] [--skip-export]
                → export local task state and push it to the remote install
```

**`dispatch:edit` and `dispatch:merge` are LOCAL-ONLY.** They have no `--remote`
path and are not agent verbs (promoting `edit` is an open decision — see §13 of
`ROADMAP.md`). While an agent session is active they now **refuse** rather than
write to the local dev DB behind a caller who reasonably believes they are on the
board, because every neighbouring verb has just retargeted itself there. This is a
data guard, not a courtesy: task codes are minted **per-database**, so `TASK-042`
exists on both sides and names two *different* tasks — a silent local `edit` could
rewrite an unrelated task's body (and memorialize the wrong prior version) while
reporting success, and a silent local `merge` could soft-delete one. Pass `--local`
to confirm the dev DB is the intended target. The remote equivalents:

| Want to change | On the remote |
|---|---|
| title / description | a batch manifest `update` op → `dispatch:batch manifest.json` |
| due date | `dispatch:done <code> --due=…` (or `dispatch:add --due=…` at creation) |
| labels | `dispatch:done <code> --label=…` (attaches, never replaces) |
| merge duplicates | no remote verb — merge on the board (task detail → "merge into") |

Repeatable `--label` is a **union** (any-of); an all-of filter isn't available.
`--due=` takes anything Carbon parses — an absolute `2026-08-15` or a relative
`+3 days`, resolved on the caller's clock; an unparseable value fails the
command before anything is written. Omit it and the due date is untouched; on
`done`, `--due=""` **clears** it.

A typical agent session:

```bash
php artisan dispatch:pull                     # sync canonical state down first
php artisan dispatch:next --json              # pick up the next task
# ... do the work described in the task ...
php artisan dispatch:note TASK-042 "Root cause: X. Fix: Y." 
php artisan dispatch:done TASK-042 --ref=abc1234
php artisan dispatch:push                     # sync local state back up
```

`dispatch:add`/`dispatch:next`/`dispatch:show` are the ones most worth
scripting against — their `--json` output is stable, pretty-printed JSON
(`code`, `title`, `type`, `priority`, `status`, `is_public`, `labels`,
`description`, and — for `show` — the full comment thread).

`dispatch:pull` / `dispatch:push` are for syncing two installs of *this
package* (e.g. local dev ↔ production) over `dispatch.sync.remote_url` +
`dispatch.sync.token`. Leave those unset and the two commands no-op with an
instructive error instead of failing silently — the rest of the verb loop
works fine without them.

---

## Labels & focus

Labels do double duty: some are a **navigational axis** you steer the board by,
others are **bookkeeping** you only want on a task's detail page. Dispatch sorts
them with a per-label **kind** so the signal labels lead and the plumbing stays
out of the way.

**Label kinds.** A label's kind comes from its name's namespace (the part before
the first `:`), mapped in `config('dispatch.labels.namespace_kinds')`:

```php
// config/dispatch.php
'labels' => [
    'namespace_kinds' => [
        'area'   => 'elevated',   // area:*  — the load-bearing axis
        'epic'   => 'elevated',   // epic:*  — swim-lane / group by these
        'source' => 'meta',       // source:* — provenance
        'kind'   => 'meta',       // kind:*   — bookkeeping
    ],
],
```

- **`elevated`** — the load-bearing axis (`area:*`, `epic:*`). Elevated chips
  **lead** a card / row, and a board can swim-lane or group by them.
- **`meta`** — provenance/plumbing (`source:*`, `kind:*`). Rendered **only in the
  detail view** — kept off cards and list rows so they don't crowd the signal.
- Any namespace not listed (and any prefixless label) is a **plain** label.

A per-label override lives in the `dispatch_labels.kind` **column**: set it and
that one label's kind wins over its namespace default (`Label::effectiveKind()`).
Both the map and the column are in-code-defaulted, so an unpublished or older
`config/dispatch.php` still gets the shipped `area/epic → elevated`,
`source/kind → meta` map. Filter popovers on the board and list are grouped into
the same sections — each elevated namespace, then a plain **Labels** section,
then **Meta**.

**Swimlanes & group-by.** The board can lane every column a second time by each
task's first elevated label — toggle it with `?lanes=1` (tasks with no elevated
label collect in a `—` lane; the done-column cap stays **global**, lanes just
split what the cap already kept). The list has a lighter, **page-scoped**
group-by: `?group=<namespace>` (an elevated namespace, e.g. `area`) lanes only
the rows on the *current page* — pure presentation that never touches the query
or pagination, so it groups what you can see, not the whole backlog.

**Focus — a saved steering lens.** A **Focus** (`dispatch_focuses`;
`config('dispatch.models.focus')`) is a named, ranked filter over three axes
only — labels (any-of), types, priorities. Its job is to **steer** the agent
verbs toward matching work, not to window the board away:

- `dispatch:next` and `dispatch:claim` (CLI **and** the agent API) surface the
  top-ranked **active** focus's matches first. It **steers, never starves**: a
  focus whose matches are all absent — or, when claiming, all locked — falls
  through to the next active focus, then to the unsteered base, so the loop
  never blocks on a busy or empty focus.
- `--no-focus` (`?no_focus=1` on the API) bypasses steering for one call.
- **Claim-by-code ignores steering** — naming a task claims exactly that task.
- `dispatch:queue` is **not** steered — it's a full list, not a single pick.

Steer the UI too: the board and list carry a focus switcher (`?focus=<id>`), a
"save current filters as focus" action (it stores only the axes you actually
constrained), and a staff-only `/focuses` page to rank, activate, rename, and
delete them.

**Cleaning up labels.** Every `--label`, batch op and create form mints a label
on first use, so a long-lived backlog collects near-duplicates (`area:acct`,
`accounts`, `area:accounts`) and one-off labels nobody will use again. The
staff-only **`/labels`** page lists every label with how many tasks carry it
(sortable fewest-first, filterable to *unused* / *used once* / *used ≤ N*, with a
link to those tasks). Select any number of them, then:

- **Replace** them with one canonical label — an existing label, or a new name.
  Every task carrying any selected label carries the canonical one instead (a
  task that already had it just loses the duplicate). A new name is created by
  **renaming the most-used selection in place**, so it keeps that label's
  color, description and kind. Each replaced name becomes an **alias** of the
  canonical label (`dispatch_label_aliases`): the next `--label=area:acct`, batch
  op or create form **attaches `area:accounts` instead of re-minting the old
  label**, and `--label` filters on `next`/`queue`/`claim`/`find` resolve it the
  same way. The page lists each label's aliases; drop one to free that name.
- **Retire** them — detached from every task and deleted, no alias left behind
  (a retired name that comes back later is simply a new label).

Both work across **all** tasks, closed and soft-deleted included (so a restore
can't bring a folded label back), rewrite any **focus** that names the label, and
leave one **internal** timeline event on each live task whose chips changed —
without touching its `updated_at`. A focus whose only labels are retired is
**deactivated** rather than left with an empty label axis, which would mean
"all labels" and silently widen it to the whole backlog. The same operations
run from the CLI as `dispatch:labels:replace` / `dispatch:labels:retire` (with
`--dry-run`); `dispatch:labels` is the read-only usage report. There is
deliberately no agent verb — vocabulary cleanup is a staff decision.

> **An epic is just a single-label focus now.** `Label::isEpic()` is gone — there
> is no special epic type. Model an epic as an `epic:<slug>` elevated label plus a
> Focus that constrains to it; the board's swimlanes / group-by then give you the
> epic view for free.

---

## 7. Attachments

Screenshots and files on tasks/comments always go through
`Sgrjr\Dispatch\Services\AttachmentService` — never write to a disk directly.

- **Private disk only.** `config('dispatch.attachments.disk')` defaults to
  `local`, an app-private disk. Files are stored under a hashed filename, so
  the *only* way to read one back is the authorized
  `dispatch.attachments.download` route — never construct a public URL for
  an attachment, even if you point the disk at S3 or similar.
- Validation (size via `attachments.max_size_kb`, mime via
  `attachments.allowed_mimes`, and a content-sniff for anything claiming to
  be an image) happens in `AttachmentService::validate()`, called
  automatically by `store()`. A disallowed upload throws
  `Illuminate\Validation\ValidationException` — it is never silently stored.
- `AttachmentService::canAccess()` gates a download by the *same*
  `DispatchGate::scopeVisible()` scope as every other task query — an
  attachment is only as visible as the task (or comment) that owns it.

If you swap `attachments.disk` to a cloud disk, keep it off any disk
configured with a public URL — Dispatch never generates one, but a
misconfigured disk driver could still make files guessable.

---

## 8. AI / remote agent

Beyond the human-oriented verb loop in §6, Dispatch ships a set of
**agent-CLI verbs** purpose-built for an AI agent driving the backlog — plus
a way for that agent to safely work the **production** backlog from outside
the deploy entirely, via a human-commissioned session. Every verb below
supports `--json`, a stable, documented machine contract (not a
best-effort dump).

**Target resolution (sticky remote).** While an approved agent-session token
exists (see "The remote agent seam"), every verb below targets the **remote by
default** — each call announces `→ remote: <host>` (on stderr, so `--json`
stdout stays pure) and `--local` overrides per call. No token → verbs act on
the local DB, exactly as before — **unless the token was lost involuntarily**
(mid-run `401`, denied/revoked/expired): then a drop marker makes bare verbs
**fail loud** instead of silently serving local data as if it were the remote
board, until `dispatch:session:refresh --wait` renews the session (same
identity/scopes, human approves again) or `dispatch:session:end` acknowledges
the drop. Hosts opt out of sticky remote with
`dispatch.agent.remote.sticky=false` (`DISPATCH_AGENT_STICKY`).

### Agent-CLI verbs

```
dispatch:claim  {code?} {--type=} {--label=*} {--topic=} {--origin=} {--conversation=}
                {--topic-account=} {--assignee=} {--no-focus} {--json} {--remote} {--local}
                → atomically claim an actionable task: marks it in_progress +
                  assigns it in one transaction, so two agents (or an agent and
                  a human) never grab the same task. With no argument it claims
                  the next candidate (dispatch:next order); pass a code to claim
                  ONE specific task (e.g. dispatch:claim TASK-042) — honored only
                  while that task is still unclaimed (open/triage), so naming a
                  task still never steals in-flight work. A named-but-unclaimable
                  code exits non-zero.

dispatch:add    {title} ... {--description=} {--description-file=} {--key=} {--due=}
                {--topic=} {--origin=} {--conversation=} {--remote} {--local}
                → idempotent create: pass --key=<dedupe key> and a re-run
                  with the same key returns the existing task instead of
                  creating a duplicate. --description-file=PATH (or `-` for
                  stdin) reads a long body from a file instead of inline.
                  --due=<date> files the task with a due date already on it —
                  parseable date/time, e.g. 2026-08-15 or "+3 days", resolved
                  on the agent's clock and sent as ISO 8601.
                  --topic/--origin/--conversation set the ANCHOR fields at
                  creation — see "Anchor fields" below

dispatch:next   {--status=} {--type=} {--label=*} {--topic=} {--origin=}
                {--conversation=} {--topic-account=} {--no-focus} {--json} {--remote} {--local}
dispatch:queue  {--status=} {--type=} {--label=*} {--topic=} {--origin=}
                {--conversation=} {--topic-account=} {--limit=} {--count} {--json} {--remote} {--local}
                → filter to only agent-appropriate work, e.g. --label agent:ok
                  or --topic=account:0402100000001; --limit=N caps the rows to
                  the top N of the priority order so a triage preview needn't
                  pull the whole backlog; --count returns {total, by_status}
                  instead of the list — with no --status it censuses the
                  actionable board (open/in_progress/triage/verifying,
                  zero-filled, so an empty verifying bucket still prints;
                  parked backburner and terminal done/declined excluded) —
                  the true backlog size without probing --limit

dispatch:done   {code} {--status=} {--commit=} {--result=} {--result-file=}
                {--label=*} {--due=} {--with-metrics} {--since=} {--json}
                {--remote} {--local}
                → record a structured completion: --commit=<sha> plus
                  --result='{...}' land under context.result, tying the task
                  to the exact code change and verification that closed it.
                  For a large result blob, --result-file=PATH (or `-` for stdin)
                  reads the JSON from a file instead of inline — no multi-line
                  quoting on one command line. --with-metrics folds agent-run
                  metrics under context.result.metrics (any --status; --since=<claim
                  time> windows a remote task) — see "Agent run metrics".
                  --label=<name> (repeatable, auto-created) ATTACHES labels on
                  close — never replaces — so "park these and tag them" is one
                  verb instead of a batch manifest. Works remotely; note that
                  dispatch:edit is local-only, so this is the only labelling
                  path for a --remote agent.
                  --due=<date> sets the review-by at close — the natural pairing
                  with --status=verifying ("handing this back; look at it by
                  Friday"). Parseable date/time (2026-08-15, "+3 days"),
                  resolved locally and sent as ISO 8601; --due="" clears an
                  existing date, and omitting the flag leaves it untouched.
                  Either way the change lands on the task's timeline

dispatch:find   {term} {--status=} {--type=} {--label=*} {--topic=} {--origin=}
                {--conversation=} {--topic-account=} {--limit=}
                {--json} {--remote} {--local}
                → word-by-word search across title, code, description and
                  label names — the "does this already exist?" verb. Every
                  word must match somewhere on the task, in any field and in
                  any order ("orders printing bug" finds a "Printing breaks"
                  task labelled area:orders + kind:bug); a label also matches
                  by an alias name; a "double-quoted phrase" matches as
                  written; filler words (the, of, for, …) are ignored. Spans
                  ALL statuses by default, the INVERSE of queue: the answers
                  to "was this already built?" live in done/declined/
                  backburner, exactly what the actionable queue hides. A
                  title holding the whole term ranks first, then newest-first
                  (for a duplicate check recency beats priority); --limit
                  defaults to 50. Remotely it
                  rides the existing `queue` scope via ?q=, so a session
                  commissioned before this verb shipped can still use it

dispatch:show   {code} {--json} {--remote} {--local}
                → <code> also resolves a task's idempotency key (dedupe_key),
                  so a task minted with `add --key=` is fetchable by that key
dispatch:note   {code} {body?} {--body-file=} {--internal} {--json} {--remote} {--local}
                → --body-file=PATH (or `-` for stdin) supplies a long/multi-line
                  comment body instead of the inline argument; --json emits the
                  {task, comment_id} shape (identical local and remote)

dispatch:batch  {path} {--remote} {--local} {--dry-run} {--json}
                → apply a whole manifest of add/update ops in ONE transaction:
                  work the backlog offline, then memorialize the run in a single
                  hit instead of a verb call per task (see "Batch memorialize")

dispatch:schema → dumps the documented --json shape (the frozen
                  TaskPresenter contract) — parse against this, not a guess

dispatch:session:refresh {--wait=} {--secret=}
                → renew a dropped or expiring session: re-requests with the
                  SAME identity/scopes, flags itself as a renewal in the
                  purpose the approver sees, and waits for the human decision
                  (the resolution the dropped-session guard points at)

dispatch:doctor {--strict} {--json}
                → diagnose agent config drift: compares the live/published
                  dispatch.agent.* against the package defaults and flags a
                  missing verb, an absent bootstrap_secret / remote target, or a
                  stale config cache — the stale-published-config trap, surfaced
                  before it 403s/401s a real call (see UPGRADING.md)
```

Repeatable `--label` is a **union** (any-of); an all-of filter isn't available.
`next`/`claim` are **focus-steered** by default (see "Labels & focus"); pass
`--no-focus` to ignore active focuses for one call.

**The list above is exhaustive: a verb not on it cannot reach the remote.** In
particular `dispatch:edit` and `dispatch:merge` are local-only and will refuse
mid-session rather than write to the dev DB — see "The CLI verb loop" for the
guard and the table of remote equivalents (title/description ride a batch
`update` op; `--due` and `--label` ride `done`).

A compact verb loop, claiming a task labeled for agent work and closing it
out with a structured result:

```bash
php artisan dispatch:claim --label=agent:ok --json
```

```json
{
    "code": "TASK-042",
    "title": "Fix checkout total with coupon applied",
    "type": "bug",
    "priority": "high",
    "status": "in_progress",
    "is_public": false,
    "labels": ["agent:ok", "area:checkout"],
    "due_at": null,
    "dedupe_key": null,
    "submitter": "jane@example.com",
    "assignee": "agent@example.com",
    "created_at": "2026-07-10T14:02:00+00:00",
    "updated_at": "2026-07-16T09:15:00+00:00",
    "description": "Totals are wrong when a coupon is applied after tax. Repro on the linked order.",
    "context": null,
    "comments": [
        {
            "id": 51,
            "event_type": "comment",
            "is_internal": false,
            "author": "jane@example.com",
            "body": "Focus on the after-tax path first — that's the reported one.",
            "meta": null,
            "created_at": "2026-07-16T09:10:00+00:00"
        }
    ]
}
```

```bash
php artisan dispatch:note TASK-042 "Root cause: coupon discount applied after tax."
php artisan dispatch:done TASK-042 --commit=abc1234 --result='{"tests":"passing"}'
```

`add`/`next`/`queue` return the **summary** shape (through `updated_at`).
`claim` and `dispatch:show` return the **full** shape shown above — the summary
fields plus `description`, `context`, and the full `comments[]` thread — because
a claiming agent needs the human's direction, which lives there. Run
`php artisan dispatch:schema` to get both shapes as data instead of relying on
this example.

**Attachments.** The summary shape carries an `attachment_count`; the full
shape adds an `attachments[]` array (`id`, `filename`, `mime`, `size_bytes`,
`is_image`) and, on every comment, an `attachment_count` plus the same
`attachments[]`. There is never a URL: the bytes stream through
`GET agent/attachments/{id}` behind the `attachment` scope (in the default
grant). `php artisan dispatch:attachment <CODE> [--id=…]` saves them under
`storage/app/dispatch/attachments/<CODE>/` as `<id>-<cleaned name>` — the
uploader's filename can never leave that directory — and, when
`phpoffice/phpspreadsheet` is installed, writes each sheet of a workbook as a
CSV beside it (formula cells take their saved values; nothing recalculates).
Each session's first download of a file records an internal
`attachment_fetched` event on the owning task — attributed to the session,
never notifying anyone. An attachment is reachable exactly when its task is:
the agent API has no narrower visibility rule than `show`'s.

### Batch memorialize — one hit instead of forty

The single verbs above each cost a round trip. An agent working a long run —
especially against **production** over `--remote` — would otherwise fire a
`claim`/`note`/`done`/`add` per task, dozens of progressive HTTPS hits. Instead
it can work the whole run **offline**, tracking its own changes, and commit the
result as one JSON manifest with `dispatch:batch`.

```
dispatch:batch  {path} {--remote} {--dry-run} {--json}
```

The manifest is a list of two op kinds, in the **same vocabulary** as the single
verbs:

```json
{
  "operations": [
    { "op": "add", "ref": "a1", "title": "Null-coupon crash", "type": "bug",
      "priority": "high", "labels": ["area:checkout"],
      "comments": [{ "body": "spotted while working TASK-042" }] },

    { "op": "update", "code": "TASK-042", "status": "in_progress",
      "commit": "abc1234", "labels": ["needs-review"], "due_at": "2026-08-15",
      "comments": [{ "body": "partial: after-tax path fixed, pre-tax remains",
                     "internal": true }] }
  ]
}
```

```bash
php artisan dispatch:batch run.json --dry-run   # validate + preview, writes nothing
php artisan dispatch:batch run.json             # apply to the local DB
php artisan dispatch:batch run.json --remote    # memorialize on production in one hit
```

The semantics are deliberately **additive and safe**, so it stays inside the
same posture as the curated single verbs (it is *not* the destructive
package↔package snapshot `apply`):

- **`add`** mints a new task — server-minted code, defaults to **triage** (batch
  never assumes `done`). An idempotency `key` makes a re-add return the existing
  task instead of duplicating.
- **`update`** upserts the *work* on an existing task by `code` — it never
  creates, and only touches the fields you send. `status` is whatever the run
  actually reached; leave it out and the status doesn't move. This is how
  **partially-completed** work is memorialized honestly.
- **Labels attach additively** (never replace-all), so a batch can't strip a
  task's existing labels. To take labels **off**, an `update` names them in
  `remove_labels` (`"remove_labels": ["area:timeclock"]`). Each name is
  explicit, an old alias name removes the label it now points to, a label the
  task doesn't carry is skipped, and every removal is an internal
  `label_removed` event on the task's timeline. A name in both `labels` and
  `remove_labels` is refused. Hosts use the same path through
  `DispatchTaskService::relabel($task, $add, $remove, $actorId)`.
- **`due_at` is tri-state** on both op kinds: **omit** the key and the due date
  is untouched; send **`null` or `""`** to clear it (on an `add`, nothing to
  clear — a no-op); send any parseable date (`"2026-08-15"`) to set it — so a
  partial-progress `update` can attach a review-by without disturbing anything
  else. An unparseable value fails validation by op index *before* the
  transaction opens, and on `update` a real change is memorialized on the
  timeline in the same words the human editor uses.
- **Comments dedupe** on content and **the whole manifest is one transaction** —
  a bad op rolls it all back, and a re-submit is safe (keyed adds dedupe,
  duplicate comments are skipped, an unchanged status records no event).

`op` is optional — an object with a `code` is inferred as `update`, otherwise
`add`. The response echoes each op's `ref` → minted `code` so you can map your
local handles back to production task codes. `php artisan dispatch:schema` dumps
the full manifest contract (the `batch` key) as data.

To turn a plain `todo.md`-style checklist into a manifest, see the
`dispatch-batch-migrate` skill. For a **full-history backfill** — a large
`todo.archive.md` whose done items must keep their original dates, authors, and
commit SHAs — use `dispatch:import` (backdated timestamps, codeless keyed upsert,
`--no-notify`); **`MIGRATING.md`** is the end-to-end guide and covers picking
between the two paths plus the flatten / vocab-map / provenance conventions.

### Inbox → batch — an editable `todo.md` that stays in sync with the board

The batch verb makes one workflow worth standardizing: **keep editing a plain
markdown inbox by hand, and re-run it into Dispatch whenever you like.** You
never leave your editor to file a task, and re-running is safe because the batch
is idempotent. The moving parts are a **recommended md-entry grammar**, the
**`batch` manifest** those entries translate to, and one **idempotency
convention** that makes re-runs harmless.

**1. The md-entry grammar.** One task per top-level bullet; anything you want
kept out of the backlog stays out. A workable convention:

```markdown
## area:checkout            <!-- headings ride along as labels/context, not tasks -->

- [ ] Null-coupon crash on the cart page  {type:bug, priority:high}
      Repro: apply a coupon after tax, refresh. Stack trace in the linked order.
- [ ] Add a "remember me" checkbox to login  {type:feature}

<!-- Anything fenced or in an HTML comment is invisible to the processor: -->
<!-- - [ ] this line is a note, not a task -->
```

- Only **task bullets** (`- [ ]` / `- [x]`) become operations; headings, prose,
  fenced code blocks, and `<!-- … -->` comments are ignored (headings can be
  carried along as labels or `context`). Check the `tasks_skipped` count on a
  `--dry-run` to confirm nothing you meant as a task was silently dropped.
- A checked box (`- [x]`) memorializes work already done — it maps to an
  `update` with a real status (`done`, `verifying`), never a fake `done` just to
  close it out.

**2. It translates to a `batch` manifest.** Each bullet becomes one `add`/`update`
op in the same `{"operations":[…]}` document shown above — `dispatch:schema`
(the `batch` key) is the authoritative shape. Producing the manifest from the md
is a mechanical, deterministic transform: the package ships the applier
(`dispatch:batch`) and the contract (`dispatch:schema`), and the
`dispatch-batch-migrate` skill drives the md→manifest translation (a host may
also automate it with its own parser). Apply it the usual three ways:

```bash
php artisan dispatch:batch inbox.json --dry-run   # validate + preview, writes nothing
php artisan dispatch:batch inbox.json             # apply to the local DB
php artisan dispatch:batch inbox.json --remote    # memorialize on production in one hit
```

**3. Keyed ⇒ re-runnable; stamp, don't delete.** The one rule that makes an
inbox you re-run repeatedly behave: give every `add` a stable idempotency
**`key`** (e.g. `sha1(file|first-line)`), so re-applying the same file returns
the existing task instead of minting a duplicate, `update`s upsert by `code`,
labels attach (never replace), and duplicate comments are skipped. Because
re-running is safe, you **never delete a line to mark it handled** — instead
**stamp it in place** (e.g. append the returned code, `<!-- CP-123 -->`, or move
it under a `## Filed` heading). The file stays a complete, greppable history; the
board stays the source of truth for status. Deleting a line just means the next
run can't reconcile it — stamping keeps the md and the backlog convergent.

This is the *ongoing* sibling of the one-time `MIGRATING.md` backfill: same
`batch` primitive, but you live in the md file and re-sync on demand.

### Agent run metrics

`dispatch:metrics` memorializes what an agent run cost — tokens, dollar cost,
tool usage, duration, subagents — by reading the **local Claude Code
transcript** (a model can't read its own token usage mid-run, so these come
from the transcript, never the agent's estimate). It windows to the task's
claim→now span, so one Claude Code session working many tasks in the verb loop
attributes each task correctly.

```
dispatch:metrics {code} {--since=} {--until=} {--transcript=} {--session=}
                 {--stamp} {--note} {--json}
                 → tokens (input/output/cache split + cache-hit ratio), cost_usd,
                   turns, tool_calls, per-tool histogram, subagents, errors,
                   models — for the claim→now window
```

The intended use is to fold the numbers into the same `dispatch:done` call with
**`--with-metrics`**, so they land under `context.result.metrics` alongside the
commit — the exact key-path the staff "Agent run" panel reads:

```bash
php artisan dispatch:done TASK-042 --commit=abc1234 --with-metrics
```

`--with-metrics` is **status-agnostic** (pair it with `--status=done` OR
`verifying`) and merges the metrics under the result's `metrics` key, so any
`--result` / `--result-file` summary you pass in the same call is preserved.
Standalone, `dispatch:metrics --stamp` deep-merges the metrics into
`context.result.metrics` directly, and `--note` posts a one-line internal summary
on the timeline. Raw token counts are stored durably; **cost is derived** from the
per-model rate table in
`config/dispatch.php` (`metrics.pricing`), so edit those rates rather than
trusting a baked-in dollar figure — cache writes default to the 5-minute-TTL
rate (1.25× input).

On success, `done --with-metrics` prints a `task metrics attached → 📊 … ·
window basis: <basis>` receipt on the **stderr side channel** (so a piped
`--json` stdout stays contract-pure) — its presence confirms the numbers were
computed from a located transcript. A run with **no transcript** attaches nothing
and prints no receipt (it warns instead).

**Recording how a task resolved.** On close, the recommended convention is a
`result.resolution` key — `built`, `already-implemented`, or `obsolete`
(free-form allowed) — so the board can distinguish a task you *implemented* from
one that was *already in the tree* or *obsolete*. `php artisan dispatch:schema`
documents it under the `done` key.

**Locating the transcript.** By default the command derives the transcript
directory from the project path and picks the active session's file, so it
works with **no setup**. To pin the exact session when several run against one
project, add a `SessionStart` hook to the **host app's** `.claude/settings.json`
that records the transcript path (`dispatch:metrics:capture` reads the hook JSON
on stdin and writes a sidecar the command prefers):

```json
{
  "hooks": {
    "SessionStart": [
      { "hooks": [ { "type": "command", "command": "php artisan dispatch:metrics:capture" } ] }
    ]
  }
}
```

The hook is optional — discovery falls back to the newest transcript for the
project without it. Metrics against a **remote** (production) task work too:
`dispatch:done --remote --with-metrics --since=<claim time>` computes them from
the local transcript and folds them under `context.result.metrics` on the
production task in one call (the task lives on production, so `--stamp`/`--note`,
which write the local DB, don't apply — `--with-metrics` is the remote path).

**Where stamped metrics show up.** Once a run is stamped under
`context.result.metrics`, two staff-facing surfaces render it — so the panel's
mere presence is your confirmation the run was captured and stored, and its
absence means nothing has been stamped for that task yet:

- **Task detail page** — an "Agent run" card (staff only) with stat tiles for
  tokens (+cache-hit %), cost, duration, tool calls, turns, subagents and
  errors, a token split, a per-tool histogram, and the models / commit / window
  / transcript source.
- **`dispatch:show TASK-042`** — the same figures as a `# Agent run` block in
  the CLI, for parity with the web view.

**Estimated human touch-time (derived, v1).** Both surfaces also show an
estimate of the focused human minutes the same workflow would have taken —
a modeled index rendered in hours, **not a measurement**: it assumes the same
workflow, counts no queue latency, and carries its formula version in the
label ("est. human time (v1)"). Unlike the raw figures it is **never stamped**:
it's derived at read time from the stored signals (task type, tool mix,
subagents, and a capped low-weight wall-clock term), so historical tasks
re-derive whenever you tune the coefficients in `config/dispatch.php`
(`metrics.touch_time`) — edit those coefficients rather than trusting the
baked-in numbers, and bump `version` when you retune so readers can see the
formula changed. Hosts with a previously published config must add the block
(or re-publish) to see the figure; when it's absent the tile simply hides.

**Session-anchored metrics (the load-bearing default).** Per-task
`--with-metrics` is voluntary — an agent deep in a run can forget it — so the
**whole-session** totals are recorded structurally instead: `dispatch:session:end`
computes run metrics from the local transcript by default (window: token
stored → now, no bookkeeping to capture mid-run) and folds them into the end
call, where the server stores them on the **session row**. The Agent Sessions
page shows the verdict in a "Recently ended" section — the run's cost survives
the token. `--no-metrics` opts out; if no transcript can be located the session
still ends (metrics are never allowed to block surrendering the credential).
Per-task stamping remains the fine-grained per-task view on top.

### The remote agent seam — working the production backlog from elsewhere

An agent normally only ever sees the database of the app it's running
inside. The remote agent seam (§19/§20) is a dedicated, human-commissioned
API so an agent can work the **authoritative production backlog** from
somewhere else — a laptop, a different CI job, another project entirely —
**without a standing credential**. It's an RFC-8628 device-flow shape:

1. **The agent recipe is two-step.** The agent requests a session with **no
   `--wait`** — the `user_code` prints and the command **exits** at once, so a
   buffered agent harness can actually surface it:
   `dispatch:session:request --name=... --purpose=...`. With no `--scope` it
   requests the **full grantable verb set** (the approver sees and controls the
   actual grant); pass `--scope=...` only to deliberately narrow a session. A
   blocked/buffered harness that can't read stdout mid-command can have the code
   written out-of-band with `--code-file=<path>` — a `{user_code, public_id,
   expires_at}` JSON written the moment the code exists. (`--wait` folds request
   → show → poll → collect into one blocking command; it's the shortcut for a
   **human at a terminal**, not a buffered agent.)
2. A human approves or denies it in production's "Agent Sessions" UI — a
   staff-gated Livewire page at `/dispatch/agent-sessions` — confirming the
   `user_code` matches what the agent displayed. The approve row carries a
   **session-length** select (Default = the configured `session_ttl`, or presets
   1h / 3h / 8h / 24h).
3. The agent collects the token with `dispatch:session:status --wait` (async +
   human-gated — back off, don't spin). `session:status` is a **three-state
   local probe**: a stored token reports the session **ACTIVE** from the dotfile
   (no HTTP, exit 0; past its `expires_at` it warns and names `session:refresh`);
   a drop marker reports **DROPPED** (names `session:refresh` / `session:end`);
   nothing reports **NONE** (names `session:request`) — all exit 0. Only a
   genuinely **pending** request polls the remote (still exiting non-zero on
   denied/revoked/expired). On approval, a short-TTL bearer token is stored in a
   dotfile outside the repo, owner-only (`0600`).
4. The agent then drives the same verb loop — while the token is active the
   verbs target production **by default** (sticky remote: each call announces
   `→ remote: <host>`, and `--local` overrides). A `401` mid-session means the
   session was revoked or expired: the local token is cleared automatically —
   and a **drop marker** is written beside it, so the lost session is a
   first-class state, not a silent absence. While it stands, bare verbs
   **fail loud instead of quietly falling back to the local DB** (where
   production tasks would look deleted and local test tasks would read as the
   board). The baked-in resolution is `dispatch:session:refresh --wait`: it
   re-requests a session with the **same identity and scopes**, flags itself as
   a renewal of the dropped session in the purpose the approver sees, and
   blocks for the human decision — approval stays the control point. The
   escape hatches: `--local` per call, or `dispatch:session:end` to
   acknowledge the drop and restore local-by-default. (A token past its
   stored `expires_at` also warns and names `session:refresh` *before* the
   401 interrupts the loop; a `429` is called out as rate-limiting — the
   token is still valid, back off, never re-request over a throttle. Inside
   `session:status --wait` a 429 is only a pause: the loop honors Retry-After
   and resumes. Bare `--wait` is 5 minutes, and the server's `poll_interval`
   sets the cadence under its own `request_throttle`.)
5. When the work is done, the agent ends its session with
   `dispatch:session:end` — a bearer-authed call that revokes its **own**
   session server-side (no id param, so it can only ever end itself) and
   deletes the local token. Least-privilege: surrender the credential instead
   of letting it idle to TTL. The route is not scope-gated, so an agent can
   always end itself regardless of which verbs it was granted. By default the
   end call also records the **whole session's run metrics** on the session row
   (see "Session-anchored metrics" above).

Enable it on the **production** (authoritative) instance via the `agent`
block in `config/dispatch.php`:

```php
'agent' => [
    'enabled' => env('DISPATCH_AGENT', false),
    'bootstrap_secret' => env('DISPATCH_AGENT_BOOTSTRAP_SECRET'),
    'session_ttl' => (int) env('DISPATCH_AGENT_SESSION_TTL', 10800),
    'verbs' => ['next', 'queue', 'show', 'add', 'note', 'done', 'claim'],
    'remote' => [
        'url' => env('DISPATCH_AGENT_REMOTE_URL'),
        'token_path' => env('DISPATCH_AGENT_TOKEN_PATH'),
        'sticky' => env('DISPATCH_AGENT_STICKY', true), // active token ⇒ verbs default --remote
    ],
    // ...
],
```

`bootstrap_secret` gates the unauthenticated session-request endpoint (sent
as the `X-Dispatch-Bootstrap` header) — required in production. `verbs` is
the global allowlist every session's scopes are bounded by. `enabled` is
`false` by default: turn it on deliberately on the instance whose backlog an
agent should be able to work remotely.

**Generating `bootstrap_secret`.** It's compared with `hash_equals`, so any
high-entropy opaque string works — generate one with a CSPRNG (the same
primitive the package mints its own tokens with):

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # 64 hex chars / 256 bits
# Laravel-native alternative:
php artisan tinker --execute="echo Illuminate\Support\Str::random(48);"
```

Generate it in a terminal (don't let it get logged), put it in the **production**
instance's `.env` (never commit it), and clear the config cache:

```
DISPATCH_AGENT=true
DISPATCH_AGENT_BOOTSTRAP_SECRET=<the value>
```

```bash
php artisan config:clear   # or config:cache if you cache config in prod
```

It's a *coarse* anti-spam / anti-social-engineering gate on the unauthenticated
request endpoint — **not** the primary credential (that's the human approval plus
the per-session token) — so 32 bytes is ample, and rotating it later just means
updating both ends. If it's unset in production the request endpoint fail-closes
with a 503. The **client** sends the same value: pass `--secret=<value>` to
`dispatch:session:request`, or set `DISPATCH_AGENT_BOOTSTRAP_SECRET` in the client
env (the flag falls back to `config('dispatch.agent.bootstrap_secret')`).

On the **client** side (wherever the agent runs), point it at that instance:

```
DISPATCH_AGENT_REMOTE_URL=https://<production-host>/api/dispatch/agent
```

See `.claude/skills/dispatch-agent-session/SKILL.md` for the full
commissioning-and-poll protocol an agent should follow, including how to
handle a pending/denied/revoked session gracefully.

### Reactive orchestration — the `EventNotifier` binding

Dispatch's notifier seam (§3-adjacent — the fourth contract binding, under
`contracts.notifier`) fires at every mutation point regardless of which
implementation is bound. Bind
`Sgrjr\Dispatch\Support\EventNotifier` to additionally fire Laravel events —
`Sgrjr\Dispatch\Events\TaskCreated`, `TaskStatusChanged`, `TaskCommented`,
`TaskAssigned` — so a host-side listener can react automatically:

```php
// config/dispatch.php
'contracts' => [
    // ...
    'notifier' => Sgrjr\Dispatch\Support\EventNotifier::class,
],
```

```php
// app/Providers/EventServiceProvider.php (or a dedicated listener)
use Sgrjr\Dispatch\Events\TaskCreated;

Event::listen(function (TaskCreated $event) {
    if ($event->task->labels->contains('name', 'agent:ok')) {
        // e.g. queue a job that runs `dispatch:claim` and starts an agent run
    }
});
```

This is what turns "a bug got filed" into "an agent picked it up
automatically" — no polling loop required on the listening side.

---

## 9. Anchor fields (topic / origin / conversation)

Three optional, all-nullable columns beyond the workflow fields — what a task
is **ABOUT**, where it came **FROM**, and its home **conversation/arc**:

| Column | Meaning | Editable? |
|---|---|---|
| `topic_type` / `topic_id` | What the task is ABOUT — an account, a plan, a title, an order, … | Yes, any time |
| `topic_account_key` | A STORED rollup of the topic's account, stamped by your `TopicResolver` whenever the topic changes | **Never set directly** — read-only |
| `origin_type` / `origin_id` | Where the task came FROM — a chat message, a customer note, an exception, a contact-form submission, or an out-of-band channel (`email`, `phone`, `in_person`) | **Write-once** — settable only while `origin_type` is null |
| `conversation_id` | The home conversation/arc (a plain int; no FK — you own that table) | Yes, any time |

**Wire syntax.** Every CLI flag, agent API param, and batch shorthand string
uses the same `"<type>:<id>"` format, parsed by the one parser in the package
(`Sgrjr\Dispatch\Support\Anchor::parse()`): split on the **first** colon only
(an id may itself contain colons), and `"<type>"` alone (no colon) is that
type with a null id — for out-of-band channels like `phone` or `in_person`.
The type must match `^[a-z][a-z0-9_]{0,31}$`.

**Reading an anchor** — never parse the columns yourself:

```php
$task->topic;    // ?Anchor — type, id, label(), url(), model() — or null
$task->origin;   // same shape, through your OriginResolver
$task->topic?->label();  // resolver calls are LAZY — nothing runs until you ask
```

**Writing an anchor:**

```php
$task->setTopic('account', '0402100000001');  // stamps topic_account_key immediately
$task->setTopic(null, null);                  // clears the topic (and the account key)

$task->setOrigin('phone', null);              // fine — origin_type was null
$task->setOrigin('email', 'msg-42');          // throws LogicException — origin already set
```

A `saving` hook on `Task` restamps `topic_account_key` and re-checks origin's
write-once invariant on **every** write path (batch, agent API, CLI,
Livewire, a raw attribute assignment) — `setTopic()`/`setOrigin()` are a
convenience, not the only place these rules are enforced. If you subclass
`Task` and override `booted()`, call `parent::booted()` or you'll lose both.

**Query scopes:**

```php
Task::aboutTopic('account', '0402100000001');  // id omitted matches ANY id of that type
Task::fromOrigin('phone');
Task::inConversation(42);
Task::aboutAccount('0402100000001');           // by the topic_account_key rollup
```

**CLI + agent API.** `dispatch:add` takes `--topic=`, `--origin=`,
`--conversation=` at creation; `dispatch:next`/`queue`/`find`/`claim` take the
same three plus `--topic-account=` as filters (agent API query params:
`topic`, `origin`, `conversation`, `topic_account` — identical syntax). The
agent JSON shape carries all six columns flat on both the summary and full
views; the full view additionally resolves `topic_label`/`topic_url`/
`origin_label`/`origin_url` (resolver calls happen only there, never per-row
in a list).

**Batch ops** (`dispatch:batch` / `POST agent/batch`) accept the shorthand
`topic`/`origin` strings, or the explicit `topic_type`+`topic_id` /
`origin_type`+`origin_id` pair, plus `conversation_id` — all tri-state like
`due_at` (key absent = untouched, `null` = clear). An `update` op that tries
to change an already-set `origin` fails the WHOLE batch with a clear
validation error naming the operation, exactly like any other bad op.

**Binding your own resolvers:**

```php
// config/dispatch.php
'contracts' => [
    'topic' => App\Support\Dispatch\AccountTopicResolver::class,
    'origin' => App\Support\Dispatch\AppOriginResolver::class,
],
```

```php
class AccountTopicResolver implements \Sgrjr\Dispatch\Contracts\TopicResolver
{
    public function resolve(string $type, string $id): mixed
    {
        return $type === 'account' ? Account::find($id) : null;
    }

    public function label(string $type, string $id): string
    {
        return $this->resolve($type, $id)?->name ?? "{$type} {$id}";
    }

    public function url(string $type, string $id): ?string
    {
        return $type === 'account' ? route('accounts.show', $id) : null;
    }

    public function accountKey(string $type, string $id): ?string
    {
        return $type === 'account' ? $id : null;
    }
}
```

**Visibility.** Neither anchor ever widens who can see a task — a task whose
`topic_account_key` happens to equal a customer's own account is **not**
thereby visible to that customer. `DispatchGate::scopeVisible()` remains the
one and only visibility scope in the system, and it never consults
`topic_account_key`.

**Migration.** One new package migration
(`2026_01_01_000020_add_anchor_fields_to_dispatch_tasks_table.php`) adds all
six columns (all nullable — nothing changes until you start writing them) and
backfills `origin_type` from a few pre-existing `source:*` labels
(`source:exception` → `exception`, `source:contact-form` → `contact_form`,
`source:email` → `email`), only where `origin_type` is still null.

---

## Lanes (routing, TASK-997 part A)

A task's **lane** names the department (or a role-named sub-lane of a
department) that WORKS it — routing, exactly like the anchor fields' topic
account key, **never** visibility. It's ONE string:
`"<department>"` or `"<department>:<role>"` (e.g. `marketing`,
`marketing:developer`, `marketing:sales`, `customer_service`). The package
treats a lane key as opaque and host-validated — the only structure it knows
is "the part before the first `:` is the department"
(`Sgrjr\Dispatch\Support\Lane::department()`).

`null` is the **no-department lane** (R15) — open, every staff user sees it,
any user or department can claim from it, an admin can route it anywhere.
It is represented by `null` at the column/model layer and by the reserved
filter token `Sgrjr\Dispatch\Support\Lane::NONE` (`'none'`) on the wire —
never a real lane key a resolver returns.

**Query scopes:**

```php
Task::inLane('marketing');            // 'marketing' OR any 'marketing:*' sub-lane
Task::inLane('marketing:developer');  // exact match (carries a ':')
Task::inLane(Lane::NONE);             // the no-department lane — whereNull('lane')
Task::inLanes(['marketing:developer', 'customer_service']); // exact set membership
Task::unrouted();                     // same as inLane(Lane::NONE)
```

**Claiming and routing** (`Sgrjr\Dispatch\Services\DispatchTaskService`):

```php
// A human claims a task for themselves. If it's currently unrouted, this
// also joins one of the claimer's lanes: the $lane given (must be one of
// theirs), else their single most-specific lane, else a "pick a lane" error.
// An already-routed task's lane is left untouched either way.
$tasks->claimForUser($task, $user, $lane = null);

// Put a task in a lane, UNCLAIMED (assignee cleared; assignee_group is left
// alone — see "Groups" above, a separate config-only concept). Allowed for an
// admin (LaneResolver::canRoute()) on ANY task/lane, or for a lane member
// pulling an UNROUTED task into one of THEIR OWN lanes.
$tasks->routeToLane($task, 'marketing:developer', $actor);
```

The pre-existing `DispatchTaskService::claim()` — the AGENT verb loop's
claim (CLI `dispatch:claim`, `POST agent/claim`) — is unchanged and **never**
sets a lane; it only accepts `lane` as a candidate FILTER, same as
`topic`/`origin`.

**CLI + agent API.** `dispatch:add --lane=` at creation;
`dispatch:next`/`queue`/`find`/`claim` take `--lane=<key|none>` as a filter
(agent API query param: `lane`, identical syntax). The JSON shape carries
`lane` flat on both the summary and full views; the full view additionally
resolves `lane_label` (resolver call happens only there, never per-row in a
list).

**Batch ops** (`dispatch:batch` / `POST agent/batch`) accept `lane`,
tri-state like `due_at`: absent on `update` leaves it untouched, `null`/`""`
clears it to the no-department lane; on `add` it's set silently at creation.
A non-null value that fails `LaneResolver::isLane()` fails the WHOLE batch,
naming the operation. A real change on `update` records a `lane_change`
timeline event (`TaskComment::EVENT_LANE_CHANGE`).

**The capture widget.** `dispatch.capture.lane` (env `DISPATCH_CAPTURE_LANE`)
stamps a lane on every NEW footer-widget capture — e.g. route bug reports
from a specific page to `marketing:developer`. An invalid/unrecognized value
is ignored and logged, never a failed capture.

**Binding your own resolver:**

```php
// config/dispatch.php
'contracts' => [
    'lanes' => App\Support\Dispatch\AppLaneResolver::class,
],
```

```php
class AppLaneResolver implements \Sgrjr\Dispatch\Contracts\LaneResolver
{
    public function isLane(string $lane): bool
    {
        return in_array($lane, $this->lanes(), true);
    }

    public function label(string $lane): ?string
    {
        return match ($lane) {
            'marketing' => 'Marketing',
            'marketing:developer' => 'Marketing · Developer',
            'marketing:sales' => 'Marketing · Sales',
            default => null,
        };
    }

    public function lanes(): array
    {
        return ['marketing', 'marketing:developer', 'marketing:sales'];
    }

    public function lanesFor(\Illuminate\Contracts\Auth\Authenticatable $user): array
    {
        return $user->department_lanes ?? []; // however your app tracks this
    }

    public function lanesManagedBy(\Illuminate\Contracts\Auth\Authenticatable $user): array
    {
        return $user->manages_lanes ?? [];
    }

    public function memberIds(string $lane): array
    {
        return \App\Models\User::query()->whereJsonContains('department_lanes', $lane)->pluck('id')->all();
    }

    public function canRoute(\Illuminate\Contracts\Auth\Authenticatable $user): bool
    {
        return (bool) ($user->is_admin ?? false);
    }
}
```

**Visibility.** A task's lane never widens or narrows who can see it —
`DispatchGate::scopeVisible()` remains the one and only visibility scope in
the system, and it never consults `lane`, pinned by a test.

**Board UI.** `TaskShow` shows the lane badge and — for staff, only once a
real `LaneResolver` is bound — a "Claim for me" / "Route to…" panel.
`TaskBoard`'s swimlane mode (`?lanes=1`) groups by `lane` ("No department"
first) once a real resolver is bound; otherwise it keeps its pre-existing
elevated-label grouping (`LabelFacets::laneKey`) unchanged — a genuinely
different, config-only axis (see "Groups" above) left alone by this feature.

**Migration.** One new package migration
(`2026_01_01_000021_add_lane_to_dispatch_tasks_table.php`) adds the single
nullable `lane` column (indexed with `status`) — nothing changes until you
bind a real `LaneResolver` and start writing it.

**Out of scope for this release** — a later wave: hand-off (pass/ask),
blocked-by links, push notifications, personal lane-scoped views, agents
serving a lane.

---

## The ball (hand-off + task links, TASK-997 part B)

**The ball** is the current holder of an open task: a person
(`assignee_user_id`) or the lane itself (unassigned = unclaimed). Exactly
one holder, always inside the task's lane. This section is part B of the
lane work above — read "Lanes" first.

**Pass vs. Ask.** A **pass** ("your turn") moves the ball; an **ask** ("I
need this from you, then it's back to me") never moves it — it mints a
linked task that BLOCKS the asker's task, and closing that linked task
returns the ball with the answer. This is the legacy request -> respond ->
dismiss loop, rebuilt on real data instead of an inbox thread.

```php
// Pass: ALWAYS moves THIS task. Same lane -> the assignee changes. A
// different lane (or no lane at all) -> the LANE moves with the ball: the
// task goes into the recipient's lane, assigned to them, recorded as a
// `lane_change` + a `handed_off` event (its comments, priority, topic,
// labels, dependents and open questions all stay put). $actor is nullable —
// an AgentSession isn't an Authenticatable, and the CLI is often
// unauthenticated. A kind that hides the Pass control (an approval) refuses.
$tasks->handoff($task, $recipient, $actor, ['note' => 'over to you']);

// Ask: ALWAYS mints a linked task, even within the same lane, and blocks
// $task with it. $task keeps its holder untouched until the ask closes.
// The minted task is titled "Question: <the asker's title>" and its
// description opens with "Asked from TASK-042." — the note, if any,
// follows as its own paragraph. When the ask closes, the answer lands on
// $task; the ball goes back to the asker only if nobody else holds $task
// by then (an answer never takes work back from whoever it was passed to).
$tasks->handoff($task, $recipient, $actor, ['ask' => true, 'note' => 'what\'s the status on this?']);

// Disambiguate which of the recipient's lanes the task moves to (or the
// question lands in), when they work more than one (mirrors
// claimForUser()'s "pick a lane").
$tasks->handoff($task, $recipient, $actor, ['lane' => 'marketing:developer']);
```

A cross-lane (or no-lane) pass never simply reassigns — moving the ball
there would make it invisible to the recipient's own manager (R21/R22), so
it mints a NEW task instead: same `conversation_id`, `origin` =
`task:<passing code>`, assigned to the recipient. With the shipped
`NullLaneResolver` bound, every task and every user reads as "the same
(no) lane," so a pass always degrades to a plain reassignment — nothing is
ever minted, and hand-off keeps working exactly as before the lane feature
existed.

**Real blocked-by links.** A new `dispatch_task_links` table backs actual
task->task dependencies — not a label, not a comment:

```php
Task::inLane('ops'); // (lane scopes, from part A, for context)

$task->blockedBy;               // tasks that BLOCK this one
$task->blocks;                  // tasks THIS one blocks
Task::blocked();                // tasks with at least one ACTIVE blocker
Task::unblocked();              // the inverse — no active blocker, or none at all

// The primitive behind Ask and the batch `blocked_by` field. Refuses a
// self-link or a cycle (A blocked-by B when B is already, transitively,
// blocked by A); idempotent on a re-link.
$tasks->linkBlockedBy($task, $blocker);
```

`scopeBlocked()`/`scopeUnblocked()` are DYNAMIC — computed off the
blocker's current status, not a stored boolean — so a blocker reaching a
terminal status (`done`/`declined`/`backburner`) immediately unblocks its
dependents with no separate "unblock" write.

**Closing a blocker notifies the next holder.**
`DispatchTaskService::notifyDependentsOfClosure(Task $task, ?int
$actorUserId = null)` is a no-op unless `$task` just reached a terminal
status, so every status-writing surface calls it unconditionally
(`dispatch:done`, `POST agent/done`, `dispatch:batch`'s `update` op,
`TaskShow`/`TaskList`/`TaskBoard`). For each dependent: if the closer's
`origin` points back at it — the signature every Ask task carries — **the
ball returns**: the dependent is re-assigned to whoever asked and gains an
`answered` event carrying the closer's last comment (or its recorded
result). A plain (non-ask) `blocked_by` link just gets a
`dependency_resolved` event. **Both reuse the existing `DispatchNotifier`
seam** (`taskAssigned` / `taskCommented`) — no new notification channel.

**CLI + agent API.**

```bash
php artisan dispatch:handoff TASK-042 --to=jane@example.test --note="your turn"
php artisan dispatch:handoff TASK-042 --to=42 --ask --note="what's the ETA?"
php artisan dispatch:handoff TASK-042 --to=jane@example.test --lane=marketing:sales --remote
```

`--to` accepts a numeric user id or an email. `--remote` posts to `POST
agent/handoff`, gated by the `handoff` scope.

> ⚠️ **A host must add `handoff` to its published `agent.verbs`** (or
> re-publish `config/dispatch.php`) before any session can be granted the
> scope, or the verb 403s "not scoped" — the identical trap `batch` hit;
> see UPGRADING.md and "Enabling the batch verb" below.

**Handing the ball to an agent (TASK-1059).** Set `dispatch.agent.holder`
(`DISPATCH_AGENT_HOLDER`) to one user (an id or an email) that means "waiting
for an agent". Off by default (null).

- `handoff` to the holder always moves the ball on the SAME task and keeps
  its lane. An `in_progress` task goes back to `open` so an agent can claim
  it. An `--ask` to the holder, or a `--lane` other than the task's own, is
  refused.
- `next`/`claim` serve holder-held tasks to every session, whatever its
  granted lane, and offer unstarted ones before the rest of the backlog.
- An agent claim keeps the holder as assignee. The claimed event records
  which session took it.
- `dispatch:queue --held-by-agent` (`?held_by_agent=1`) lists the holder's
  inbox, and the census honors it too.

```bash
php artisan dispatch:handoff TASK-042 --to=agent@example.test --note="draft the reply"
php artisan dispatch:queue --held-by-agent
```

⛔ The holder is for routing only. It is not a login and it never grants
authority: a session still acts as the human who approved it.

**Batch.** `dispatch:batch` / `POST agent/batch` accept `blocked_by` on
both `add` and `update` — an array of task codes and/or `@ref` entries (an
in-batch reference to an EARLIER op's `ref` in the same manifest). This is
what ends the two-batch dance: file the blocker and the blocked task's
link in ONE manifest.

```json
{"operations": [
  {"op": "add", "ref": "blocker", "title": "Confirm the vendor SKU"},
  {"op": "add", "title": "Ship the reprint", "blocked_by": ["@blocker"]}
]}
```

Additive, like `labels` — never a replace-all. An unresolvable `@ref`, an
unknown code, a self-link, or a would-be cycle fails the WHOLE batch,
naming the operation index.

**JSON shape.** `blocked_by` / `blocks` — arrays of task **codes** — are on
the FULL shape only (never the summary/list shape), matching `lane_label`'s
posture. `dispatch:show` prints them as plain lines.

**Board UI.** `TaskShow` has ONE "Assign to" panel (staff only; R33 — there
is no separate Assignee select): a person picker (a person is a pass, so the
lane rules hold), plus "Unassigned" and any configured teams (plain writes),
an Ask checkbox (people only), a note, a lane disambiguator (shown only when a
real `LaneResolver` is bound and the pick is genuinely ambiguous), and the
blocked-by/blocks lists as plain links. It is **not** gated on a real
`LaneResolver` being bound — a pass degrades to a plain reassignment under
the inert default, so the panel stays useful on a host that hasn't adopted
lanes at all. Every hand-off refreshes the page in place — the task it
shows is still the task that carries the ball.

**Visibility unchanged.** Neither `dispatch_task_links` nor `lane` widens
who can see a task — `DispatchGate::scopeVisible()` remains the one gate,
pinned by a test.

**Migration.** One new package migration
(`2026_01_01_000022_create_dispatch_task_links_table.php`) creates
`dispatch_task_links` — nothing changes until a caller starts writing to
it (via `handoff()`/`linkBlockedBy()`/the batch `blocked_by` field).

---

## Runbooks (v0.13.0)

Agents close work as `verifying` and leave the human a prose "owner check" buried in each task. A **runbook**
is one task (a task kind, `Sgrjr\Dispatch\Kinds\RunbookKind`) that the agent files instead: ordered steps, each
naming the task it checks, where it happens, what to do and what should be seen. A person records Pass, Fail
or Skip per step; the outcome lands on the runbook's timeline and on the checked task, and a checked task whose
steps have all passed closes itself.

```bash
php artisan dispatch:runbook steps.json [--title=] [--lane=] [--assign=] [--priority=] [--label=x] [--dry-run] [--json]
php artisan dispatch:perform RUNBOOK-CODE pass --input=step=753-1 --input="note=Looked right"
```

```json
{"title": "Check the invoice reprint", "steps": [
  {"id": "753-1", "about": ["TASK-753"], "host": "dev", "kind": "page", "actor": "person",
   "path": "/orders/9", "do": "Open the order and press Reprint.", "expect": "The invoice shows the new total."}
]}
```

- A step: `id` (`[a-z0-9-]`, unique), `about` (task codes it checks, may be empty), `host` (a label, e.g. `dev`),
  `kind` (`page` | `command` | `decision`), `actor` (`person` | `agent`), optional `path` (a page step's relative
  path, beginning with `/`), `do`, `expect`, optional `note`. Everything is validated before anything is written;
  a refusal names the step and the field. The steps never change after filing.
- `--dry-run` prints the plan (steps per host, the checked tasks and which would close when passed) without writing.
- **Who may record.** A person may record any step. An agent (`dispatch:perform`, the agent API) may record only a
  step whose `actor` is `agent`; the other is a 403. `fail` needs a note. A step may be recorded again while the
  runbook is open: the latest wins.
- **What recording does.** One `runbook_step` event on the runbook (a system event: `comment_count` does not count
  it); a comment on every task the step checks; a checked task closes `done` once EVERY step naming it has passed,
  but only from the hand-off status (`dispatch.runbook.handoff_status`, default `verifying`) and never a task whose
  own kind locks its status; when every step has an outcome the runbook closes itself: `done`, or `resolved` (with
  the failed step ids) if one failed. The state is derived from the timeline, never stored.
- **Surfaces.** The task's `kind` block (agent `show`, TaskShow, a host's chat canvas) carries the panel: the
  documented `title` / `state` / `rows` plus `steps` (each step with its `outcome`, `by`, `at`, `note` and a `url`:
  `dispatch.runbook.hosts[<host>]` joined with `path`), `next` and `totals`. `dispatch:schema` documents it under
  `runbook`.
- **Agent API.** `POST agent/runbook` behind the session scope `runbook`; `dispatch:runbook` is local by default,
  remote (sticky) while a session token is active, `--local` to force the local DB.

---

## Next steps

- Read `config/dispatch.php` top to bottom — every option has a comment
  explaining what it's for and what the default means.
- If you have more than one class of user (staff vs. customers/submitters),
  bind a real `DispatchGate` on day one (see §3) — the shipped `DefaultGate`
  is a single-team convenience, not a security model for a multi-role app.
- See `.claude/skills/dispatch-track/SKILL.md` for wiring an AI coding agent
  to capture and drive tasks automatically via the CLI verb loop, and
  `.claude/skills/dispatch-agent-session/SKILL.md` for driving the remote
  agent protocol against a production backlog (§8).

## Programmatic reporting — the `DispatchTask` facade

Create tasks from code. The facade is a thin proxy; all logic lives in the package.

```php
use Sgrjr\Dispatch\Facades\DispatchTask;

DispatchTask::report('CSV import produced 3 malformed rows', [
    'type' => 'bug', 'priority' => 'high', 'labels' => ['import'],
]);

DispatchTask::bug('Checkout total is wrong when a coupon is applied');
DispatchTask::feature('Add a dark mode toggle');
```

Returns the created `Task` (sync mode) or `null` (queued / gated / throttled).

### Auto-file bug reports from your exception handler

```php
// bootstrap/app.php
use Sgrjr\Dispatch\Facades\DispatchTask;

->withExceptions(function (Illuminate\Foundation\Configuration\Exceptions $exceptions) {
    $exceptions->report(fn (\Throwable $e) => DispatchTask::fromException($e));
})
```

`fromException()` derives a title, a stable signature (recurring errors dedupe onto
one task and bump `times_seen` / `last_seen`), captures request/console context, and
labels it `source:exception`. Each recurrence appends an `exception_occurrence`
timeline event that says which error it was: the exception class, its message
(clipped to 300 chars) and the first application frame (`context.exception.app_frame`:
the throw site, or for a throw inside `vendor/` the first frame outside it). It **never throws** and returns `null` when gated,
throttled, or on failure — safe to call inside an exception handler.

### Config (`config/dispatch.php` → `reporter`)

- `queue` — `false` = synchronous (default, returns the Task); a queue name string
  offloads to the queue (canonical `dispatch()` / `dispatchSync()`; returns null).
- `throttle_seconds` — minimum seconds between writes per signature (error-storm guard).
- `environments` — `null` for all, or e.g. `['production']` to gate out dev noise.
- `redact` — keys whose values are scrubbed from captured request input.

## Upgrading: Runtime Activation on Production

- composer update sgrjr/dispatch
- php artisan migrate
- set DISPATCH_AGENT=true + DISPATCH_AGENT_BOOTSTRAP_SECRET
- a running queue worker
- and npm run build.
