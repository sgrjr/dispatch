<?php

use Illuminate\Support\Facades\Route;
use Sgrjr\Dispatch\Http\Controllers\AgentController;
use Sgrjr\Dispatch\Http\Controllers\AgentSessionController;

/*
 * Dedicated agent API (§19/§20) — a SEPARATE surface from the human/sync routes,
 * with its own security posture. The group prefix (api/dispatch/agent), name
 * (dispatch.api.agent.), and base middleware are applied by
 * DispatchServiceProvider::registerRoutes(); the per-route security middleware
 * is declared here. This file is only loaded once the AgentController classes
 * exist (class_exists guard in the provider), so the `use` refs above are safe
 * before Wave 1 lands.
 *
 * Session commissioning (RFC 8628) — two DIFFERENT credentials, so two groups:
 *
 *   POST session            -> REQUEST a session (returns public_id + device_code +
 *                              user_code). UNAUTHENTICATED and a spam/social-
 *                              engineering vector — it creates a row in the human
 *                              approval queue — so it is bootstrap-secret gated
 *                              (X-Dispatch-Bootstrap) AND throttled.
 *   GET  session/{publicId}  -> POLL for approval; token delivered once on approval.
 *                              Authenticated by the per-session device_code issued
 *                              at request time (RFC 8628), NOT the shared bootstrap
 *                              secret: polling creates no queue state, and the
 *                              device_code is the credential that gates token
 *                              delivery. Throttled, but deliberately not bootstrap-
 *                              gated (the bootstrap secret guards only the request).
 */
Route::middleware(['dispatch.agent.bootstrap', 'throttle:dispatch-agent-request'])->group(function () {
    Route::post('session', [AgentSessionController::class, 'request'])->name('session.request');
});

Route::middleware(['throttle:dispatch-agent-request'])->group(function () {
    Route::get('session/{publicId}', [AgentSessionController::class, 'poll'])->name('session.poll');
});

/*
 * Verb endpoints — bearer session token, per-verb scope-gated, per-agent throttle.
 * `dispatch.agent` binds + authenticates the session; `dispatch.agent.scope:<verb>`
 * enforces the per-session allowlist.
 */
Route::middleware(['dispatch.agent', 'throttle:dispatch-agent-verb'])->group(function () {
    Route::get('next', [AgentController::class, 'next'])->middleware('dispatch.agent.scope:next')->name('next');
    Route::get('queue', [AgentController::class, 'queue'])->middleware('dispatch.agent.scope:queue')->name('queue');
    Route::get('show/{code}', [AgentController::class, 'show'])->middleware('dispatch.agent.scope:show')->name('show');
    Route::post('claim', [AgentController::class, 'claim'])->middleware('dispatch.agent.scope:claim')->name('claim');
    // TASK-997 part B — the hand-off (pass/ask). A host must add `handoff` to
    // its published `agent.verbs` (or re-publish config/dispatch.php) before
    // any session can be granted the scope — see UPGRADING.md.
    Route::post('handoff', [AgentController::class, 'handoff'])->middleware('dispatch.agent.scope:handoff')->name('handoff');
    Route::post('add', [AgentController::class, 'add'])->middleware('dispatch.agent.scope:add')->name('add');
    // v0.13.0 — file a runbook (a task kind). A host that pins `agent.verbs`
    // must add `runbook` before any session can be granted the scope — see
    // UPGRADING.md. Recording a step's outcome is `perform`, not a verb.
    Route::post('runbook', [AgentController::class, 'runbook'])->middleware('dispatch.agent.scope:runbook')->name('runbook');
    Route::post('note', [AgentController::class, 'note'])->middleware('dispatch.agent.scope:note')->name('note');
    Route::post('done', [AgentController::class, 'done'])->middleware('dispatch.agent.scope:done')->name('done');
    // TASK-1188 — run a task kind's action (agentAllowed ones only). A host
    // must add `perform` to its published `agent.verbs` (see UPGRADING.md).
    Route::post('perform', [AgentController::class, 'perform'])->middleware('dispatch.agent.scope:perform')->name('perform');
    // TASK-1242 — stream one attachment's bytes (task- or comment-level; the
    // ids ride `show`). A host that published config/dispatch.php before this
    // verb must add `attachment` to its `agent.verbs` (see UPGRADING.md).
    Route::get('attachments/{id}', [AgentController::class, 'attachment'])
        ->whereNumber('id')
        ->middleware('dispatch.agent.scope:attachment')
        ->name('attachment');

    // TASK-1328 — the upload counterpart: attach a local file (multipart) to
    // a task or one of its comments. A host that published config/dispatch.php
    // before this verb must add `attach` to its `agent.verbs` (see UPGRADING.md).
    Route::post('attach', [AgentController::class, 'attach'])->middleware('dispatch.agent.scope:attach')->name('attach');

    // Batch memorialize (§20) — apply a whole manifest of add/update ops in ONE
    // transactional hit instead of a verb call per task. Additive + server-bounded
    // (no delete, labels attach not replace, status never assumed done), so it
    // stays inside the curated-verb posture despite acting on many tasks at once.
    Route::post('batch', [AgentController::class, 'batch'])->middleware('dispatch.agent.scope:batch')->name('batch');

    // Self-revoke (§20). Bearer-authed like the verbs, but deliberately NOT
    // scope-gated — ending your own session is a hygiene action every agent may
    // take, not a backlog verb. Identified purely by the bearer token (no id
    // param), so an agent can only ever end ITSELF, never another session.
    Route::post('session/end', [AgentController::class, 'end'])->name('session.end');
});
