<?php

namespace Sgrjr\Dispatch\Console\Commands\Concerns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared `--remote` client for the agent-loop verbs (§20 Phase 2).
 *
 * Reused by every `--remote` verb (WS1) and the session commands (WS2) so the
 * transport, token handling, and error posture are defined once. The session
 * token lives in a dotfile OUTSIDE the repo, owner-only (0600), one per agent
 * session key so concurrent agents never touch each other's (agentTokenPath()),
 * and is deleted
 * the moment the server says it's dead (401) — but an INVOLUNTARY death also
 * writes a sibling drop marker (`<token_path>.dropped`), so sessions auto-expire
 * into a first-class state instead of a silent absence: sticky verbs fail loud
 * rather than masquerade local data as the remote board, and
 * `dispatch:session:refresh` renews from the marker's identity. Transport is
 * HTTPS-only outside a local environment — a bearer over plaintext would undo
 * the commissioning model.
 *
 * Mix into an Illuminate\Console\Command (uses $this->error/warn/line).
 */
trait TalksToAgentApi
{
    /**
     * Memoized target resolution, so the banner prints once per RUN even when
     * targetsRemote() is consulted more than once (e.g. done + metrics).
     *
     * Its lifetime is exactly ONE INVOCATION: initialize() below clears it at
     * the top of every run. Artisan resolves one command instance per process
     * and reuses it across in-process calls, so a memo that outlived the run
     * would answer the NEXT call with the previous call's target.
     */
    private ?bool $resolvedRemoteTarget = null;

    /**
     * Symfony's pre-execute hook, called by Command::run() on EVERY invocation
     * — including each Artisan::call() against the same reused instance.
     *
     * The memo above is a within-run device; here is where that run begins. A
     * stale answer made a second in-process call silently inherit the first
     * call's --remote/--local: `Artisan::call('dispatch:queue', ['--local'])`
     * then `['--remote']` stayed LOCAL, hitting the dev DB while the caller
     * believed it was on production. A real one-shot CLI never sees it (one
     * process, one invocation); host app code, queued jobs, and tests do.
     */
    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);

        $this->resolvedRemoteTarget = null;
    }

    /**
     * Resolve whether this invocation acts on the remote agent API.
     *
     * Explicit flags always win: --remote forces remote, --local forces local.
     * Otherwise STICKY REMOTE applies: an active agent session (token dotfile
     * present) plus a configured remote URL defaults the verb to remote. The
     * token's lifecycle IS the session — created at approval, deleted on
     * session:end/401 — so token-present means "mid-commissioned-run" and the
     * production backlog is almost certainly the intended target. A loud
     * target line names the host on every sticky call (STDERR, so a --json
     * stdout stays contract-pure); hosts opt out via
     * dispatch.agent.remote.sticky=false (DISPATCH_AGENT_STICKY).
     */
    protected function targetsRemote(): bool
    {
        if ($this->resolvedRemoteTarget !== null) {
            return $this->resolvedRemoteTarget;
        }

        if ($this->hasOption('remote') && $this->option('remote')) {
            // Token health is independent of HOW the remote was chosen. The
            // banner stays sticky-only (an explicit --remote already tells the
            // caller where they are), but skipping the expiry check here meant
            // an explicitly-remote agent got NO warning at all — not even the
            // past-expiry one — which is the loop most exposed to a mid-run
            // 401 (W9-5).
            $this->warnIfTokenPastExpiry();

            return $this->resolvedRemoteTarget = true;
        }

        if ($this->hasOption('local') && $this->option('local')) {
            return $this->resolvedRemoteTarget = false;
        }

        if (! $this->stickyRemoteEnabled()) {
            return $this->resolvedRemoteTarget = false;
        }

        $base = $this->agentBaseUrl();

        // DROPPED-SESSION GUARD: token gone but a drop marker says a session
        // WAS live (or requested) against this remote. Silently resolving to
        // local here is the data-loss masquerade the marker exists to prevent —
        // production tasks "vanish" and local throwaway tasks read as the
        // board. Fail loud and name the baked-in resolution instead.
        if ($base !== null && $this->agentToken() === null && ($drop = $this->sessionDropMarker()) !== null) {
            $reason = $drop['reason'] ?? 'dropped';
            $at = $drop['at'] ?? 'unknown time';
            $this->error("Agent session dropped mid-run — {$reason} ({$at}). Bare verbs would silently fall back to the LOCAL dev DB, where production tasks look deleted and local test tasks look like the board. Refusing.");
            $this->line('  renew (a human approves again):  php artisan dispatch:session:refresh --wait');
            $this->line('  local on purpose:                add --local per call, or clear this guard with dispatch:session:end');
            $this->fail('Refusing the silent local fallback after a dropped agent session.');
        }

        // UNEXPLAINED-LOSS GUARD (W14-1): the marker above only ever describes a
        // death the SERVER announced (a 401). A token that vanishes any other
        // way — removed out-of-band, or written corrupt and now unreadable —
        // leaves no marker, and this is precisely where the silent local
        // fallback used to resume. The breadcrumb makes the TRANSITION itself
        // the trigger: this workspace held a session, and now holds neither a
        // token nor an explanation. Fail loud, and say which of the two it is,
        // because the recovery differs (a corrupt file is not a dead session).
        if ($base !== null && $this->agentToken() === null && ($crumb = $this->sessionBreadcrumb()) !== null) {
            $at = $crumb['at'] ?? 'unknown time';
            $unreadable = $this->agentTokenState() === 'unreadable';

            $this->error($unreadable
                ? "Agent session token file is UNREADABLE — it exists at {$this->agentTokenPath()} but does not parse as a token (a truncated or half-written file reads as no session at all). A session was active against {$crumb['base']} since {$at}. Bare verbs would silently fall back to the LOCAL dev DB. Refusing."
                : "Agent session token VANISHED with no 401 and no drop marker — a session was active against {$crumb['base']} since {$at}, and no token is at {$this->agentTokenPath()} now. Bare verbs would silently fall back to the LOCAL dev DB, where production tasks look deleted and local test tasks look like the board. Refusing.");
            $this->line('  renew (a human approves again):  php artisan dispatch:session:refresh --wait');
            $this->line('  local on purpose:                add --local per call, or clear this guard with dispatch:session:end');
            $this->fail('Refusing the silent local fallback after an unexplained agent-session loss.');
        }

        if ($base === null || $this->agentToken() === null) {
            if ($base !== null) {
                $this->noteForeignBoxWideToken();
            }

            return $this->resolvedRemoteTarget = false;
        }

        $this->warnIfTokenPastExpiry();

        $this->sideNote("<comment>→ remote: {$base} (active agent session; pass --local for the local DB)</comment>");

        return $this->resolvedRemoteTarget = true;
    }

    /**
     * Pre-empt the mid-run 401: sessions auto-expire by TTL, and the stored
     * expires_at (stamped at approval) knows when. Warn-only — the server stays
     * authoritative — but the renewal opportunity is surfaced BEFORE the loop
     * gets interrupted, not after.
     *
     * Two branches, because "past expiry" alone was never enough: that notice
     * can only ever arrive on a call that is ALREADY failing. The real hazard is
     * expiry landing BETWEEN two verbs — a `note` that succeeds and a `done`
     * that 401s leaves a half-applied close, a task carrying its audit note but
     * not its status transition. So a token nearing expiry warns while there is
     * still time to refresh at a safe boundary.
     */
    protected function warnIfTokenPastExpiry(): void
    {
        $expiry = $this->tokenExpiry();
        if ($expiry === null) {
            return;
        }

        if ($expiry->isPast()) {
            $this->sideNote("<comment>⚠ session token is past its expires_at ({$expiry->toIso8601String()}) — the server will likely 401. Renew cleanly with `php artisan dispatch:session:refresh --wait` before it interrupts the loop.</comment>");

            return;
        }

        $threshold = $this->remoteIntConfig('expiry_warning_minutes', 'DISPATCH_AGENT_EXPIRY_WARNING_MINUTES', 10);
        if ($threshold <= 0) {
            return;
        }

        $secondsLeft = Carbon::now()->diffInSeconds($expiry, false);
        if ($secondsLeft > $threshold * 60) {
            return;
        }

        $this->sideNote('<comment>⚠ session token expires in '.$this->humanizeSeconds($secondsLeft)." ({$expiry->toIso8601String()}) — refresh NOW, at this boundary, rather than mid-task: an expiry landing between two verbs half-applies the close (the note lands, the status flip 401s). Renew with `php artisan dispatch:session:refresh --wait`.</comment>");
    }

    /**
     * Claim-time gate on the same data (W9-5). `claim` is the last natural
     * boundary before an agent starts work it may not be able to close, so a
     * token that cannot plausibly survive a work cycle is called out HERE —
     * where refreshing costs nothing — instead of at the `done` that fails.
     * Warn-only: the operator may well know this task is a two-minute job.
     */
    protected function warnIfTokenOutlivedByWorkCycle(): void
    {
        $expiry = $this->tokenExpiry();
        if ($expiry === null || $expiry->isPast()) {
            return;   // the past-expiry branch above already spoke
        }

        $cycle = $this->remoteIntConfig('claim_cycle_minutes', 'DISPATCH_AGENT_CLAIM_CYCLE_MINUTES', 15);
        if ($cycle <= 0) {
            return;
        }

        $secondsLeft = Carbon::now()->diffInSeconds($expiry, false);
        if ($secondsLeft > $cycle * 60) {
            return;
        }

        $this->sideNote('<comment>⚠ claiming with only '.$this->humanizeSeconds($secondsLeft)." of session left (a work cycle is ~{$cycle}m) — this token may not survive to the close, and an expiry between the note and the status flip half-applies it. Refresh before starting: `php artisan dispatch:session:refresh --wait`.</comment>");
    }

    /**
     * The token dotfile's `expires_at` as a Carbon, or null when absent or
     * unparseable (an older token file predates the field — never guess).
     */
    private function tokenExpiry(): ?Carbon
    {
        $expiresAt = $this->agentTokenFile()['expires_at'] ?? null;
        if (! is_string($expiresAt) || $expiresAt === '') {
            return null;
        }

        try {
            return Carbon::parse($expiresAt);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * An `agent.remote.*` int read honoring the never-republish doctrine: a host
     * whose published config predates the key (shallow mergeConfigFrom) falls
     * back to the env var, then to the package default.
     */
    private function remoteIntConfig(string $key, string $env, int $default): int
    {
        $raw = config("dispatch.agent.remote.{$key}");
        if ($raw === null) {
            $raw = env($env, $default);
        }

        return (int) $raw;
    }

    /** "8m 30s" / "45s" — a duration an operator can act on at a glance. */
    private function humanizeSeconds(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $minutes = intdiv($seconds, 60);
        $rest = $seconds % 60;

        return $minutes > 0 ? "{$minutes}m {$rest}s" : "{$rest}s";
    }

    /**
     * Sticky-remote config read, honoring the never-republish doctrine: a host
     * whose published config predates `agent.remote.sticky` (shallow
     * mergeConfigFrom) falls back to the env var, then to on-by-default.
     */
    protected function stickyRemoteEnabled(): bool
    {
        $raw = config('dispatch.agent.remote.sticky');
        if ($raw === null) {
            $raw = env('DISPATCH_AGENT_STICKY', true);
        }

        return filter_var($raw, FILTER_VALIDATE_BOOL);
    }

    /**
     * Informational side-channel: target banners and next-step hints go to
     * STDERR so a piped/captured stdout (--json) stays exactly the frozen
     * contract. In a terminal they still render inline with the output.
     */
    protected function sideNote(string $message): void
    {
        $this->output->getErrorStyle()->writeln($message);
    }

    /**
     * Resolve a `--wait` budget in seconds (shared by the session commands):
     *   omitted (default "0") -> 0   (single shot, backward-compatible)
     *   bare `--wait`         -> 60  (VALUE_OPTIONAL yields null with no value)
     *   `--wait=N`            -> N
     */
    /**
     * Bare `--wait` = 5 minutes: the budget is a HUMAN's time to notice the
     * approval task and click, not a network timeout. 60s expired before most
     * operators had read the code, and the re-runs it forced were what tripped
     * the session endpoint's per-IP throttle.
     */
    protected function resolveWaitBudget(): int
    {
        $opt = $this->option('wait');

        if ($opt === null) {
            return 300;
        }

        return max(0, (int) $opt);
    }

    protected function agentBaseUrl(): ?string
    {
        // Fall back to the raw env var when the merged config lacks the nested
        // `agent.remote` key. mergeConfigFrom() is a SHALLOW array_merge: a host
        // that published config/dispatch.php before `agent.remote` existed keeps
        // its own (winning) `agent` block, so the package's `agent.remote` never
        // merges in and config('dispatch.agent.remote.url') is null even with
        // DISPATCH_AGENT_REMOTE_URL set. Republishing --force fixes the config;
        // this fallback means the client works without it.
        $url = trim((string) (config('dispatch.agent.remote.url') ?: env('DISPATCH_AGENT_REMOTE_URL', '')));

        return $url !== '' ? rtrim($url, '/') : null;
    }

    /**
     * Where THIS agent's session lives: the token, the pending request
     * (public_id/device_code), the drop marker and the breadcrumb all hang off
     * this one path, so request / status / refresh / end are scoped by it.
     *
     *   1. config `agent.remote.token_path` / DISPATCH_AGENT_TOKEN_PATH — an
     *      exact path the operator chose (taken literally, never scoped).
     *   2. an AGENT SESSION KEY (see agentSessionKey()) — a per-agent file:
     *      ~/.dispatch/sessions/<key>/agent-token.json
     *   3. otherwise the box-wide ~/.dispatch/agent-token.json (a human at a
     *      terminal, or an agent harness that exposes no session id).
     *
     * Before (2) existed every agent on a box shared the box-wide file, so a
     * second agent's session:request overwrote the first agent's live token,
     * and one agent's session:end surrendered everyone's — the session
     * vanished from under the agent that was using it.
     */
    protected function agentTokenPath(): string
    {
        // Same shallow-merge fallback as agentBaseUrl() for the token path.
        $path = config('dispatch.agent.remote.token_path') ?: env('DISPATCH_AGENT_TOKEN_PATH');
        if (is_string($path) && $path !== '') {
            return $path;
        }

        $dir = $this->agentDotDir();
        $key = $this->agentSessionKey();

        return $key !== null
            ? $dir.DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.$key.DIRECTORY_SEPARATOR.'agent-token.json'
            : $dir.DIRECTORY_SEPARATOR.'agent-token.json';
    }

    /** The per-user ~/.dispatch directory. */
    protected function agentDotDir(): string
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir();

        return rtrim($home, "/\\").DIRECTORY_SEPARATOR.'.dispatch';
    }

    /**
     * The identity of the agent process making this call, so concurrent agents
     * on one box each hold their own session. Read from the first non-empty
     * env var in `agent.remote.session_key_env` (default: DISPATCH_AGENT_SESSION,
     * then Claude Code's CLAUDE_CODE_SESSION_ID, which every shell a Claude
     * Code session spawns inherits — subagents included). Null = no key, use
     * the box-wide file. Sanitized to a safe single path segment.
     */
    protected function agentSessionKey(): ?string
    {
        $names = config('dispatch.agent.remote.session_key_env');
        if (! is_array($names) || $names === []) {
            $names = ['DISPATCH_AGENT_SESSION', 'CLAUDE_CODE_SESSION_ID'];
        }

        foreach ($names as $name) {
            if (! is_string($name) || $name === '') {
                continue;
            }

            $raw = getenv($name);
            if ($raw === false || $raw === '') {
                $raw = env($name);
            }
            if (! is_string($raw)) {
                continue;
            }

            $key = substr(trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($raw)), '._'), 0, 100);
            if ($key !== '') {
                return $key;
            }
        }

        return null;
    }

    /**
     * When this agent runs under its own session key, a token in the BOX-WIDE
     * file belongs to someone else (a pre-scoping client, or a human at a
     * terminal) and is deliberately not read. Say so once, so an agent that
     * collected its token before the upgrade sees why it reads as "no session".
     */
    protected function noteForeignBoxWideToken(): void
    {
        if ($this->agentSessionKey() === null || config('dispatch.agent.remote.token_path') || env('DISPATCH_AGENT_TOKEN_PATH')) {
            return;
        }

        $legacy = $this->agentDotDir().DIRECTORY_SEPARATOR.'agent-token.json';
        if (! is_file($legacy)) {
            return;
        }

        $data = json_decode((string) @file_get_contents($legacy), true);
        if (! is_array($data) || empty($data['token'])) {
            return;
        }

        $this->sideNote("<comment>Note: a box-wide agent token exists at {$legacy}, but this agent's session is scoped to {$this->agentTokenPath()} and does not use it. If that token was yours (collected before per-agent sessions), request your own: `php artisan dispatch:session:request --wait`.</comment>");
    }

    /** Remove this agent's per-session directory once it holds nothing. */
    protected function pruneEmptySessionDir(): void
    {
        if ($this->agentSessionKey() === null) {
            return;
        }

        $dir = dirname($this->agentTokenPath());
        if (str_contains($dir, DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR) && is_dir($dir) && count((array) @scandir($dir)) <= 2) {
            @rmdir($dir);
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    protected function agentTokenFile(): ?array
    {
        $path = $this->agentTokenPath();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /**
     * The dotfile's state as a first-class value, because "no token" has three
     * causes that want three different sentences (W14-2). Every reader used to
     * collapse them: agentTokenFile() returns null both when the file is absent
     * and when its JSON won't decode, so a truncated or half-written file read
     * as "there was never a session" — permanently, and with no way for an
     * operator to see the file sitting right there. That is the shape of two
     * separate production masquerades.
     *
     * ABSENT     — no file. An ordinary local box, or a clean session:end.
     * UNREADABLE — a file exists but does not decode, or carries no token key.
     * ACTIVE     — a token is present.
     */
    protected function agentTokenState(): string
    {
        $path = $this->agentTokenPath();
        if (! is_file($path)) {
            return 'absent';
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['token']) || ! is_string($data['token']) || $data['token'] === '') {
            return 'unreadable';
        }

        return 'active';
    }

    protected function agentToken(): ?string
    {
        $data = $this->agentTokenFile();

        return is_array($data) ? ($data['token'] ?? null) : null;
    }

    /**
     * @param  array<string,mixed>  $data
     */
    protected function storeToken(array $data): void
    {
        $path = $this->agentTokenPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        // ATOMIC: write a sibling temp file, then rename over the target, so no
        // reader can ever observe a partial dotfile. A plain file_put_contents()
        // here is not safe — it truncates first and writes second, so an
        // interrupted process (or two verbs racing) leaves a corrupt file that
        // every reader treats as "no session at all", permanently and silently
        // (W14-2). rename() is atomic within a filesystem and replaces on both
        // POSIX and Windows; if it fails for any reason we still fall back to a
        // direct write rather than leaving the caller with no credential.
        $tmp = $path.'.tmp'.getmypid();
        if (@file_put_contents($tmp, $json) !== false) {
            @chmod($tmp, 0600);
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
                file_put_contents($path, $json);
            }
        } else {
            file_put_contents($path, $json);
        }
        @chmod($path, 0600);

        // A delivered credential resolves the dropped-session state — the
        // renewal (or fresh commissioning) supersedes whatever was dropped.
        if (isset($data['token'])) {
            $this->clearSessionDropMarker();
            $this->writeSessionBreadcrumb($data);
        }
    }

    protected function forgetToken(): void
    {
        $path = $this->agentTokenPath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * The drop marker lives beside the token dotfile and outlives it. It turns
     * "token gone" from an absence into a STATE: why the session died, when,
     * and the identity needed to renew it (`dispatch:session:refresh`). While
     * present (and a remote is configured), sticky resolution refuses the
     * silent local fallback. Cleared by a delivered token (storeToken) or a
     * deliberate `dispatch:session:end`.
     */
    protected function sessionDropPath(): string
    {
        return $this->agentTokenPath().'.dropped';
    }

    /**
     * The BREADCRUMB: "this workspace held a live session against <base> at
     * <time>, and here is who it was" (W14-1).
     *
     * The drop marker turns token death into a state, but it is written in
     * exactly one place — the 401 handler — so it only ever describes a death
     * the SERVER announced. Two production runs died another way: an actively
     * used session lost its dotfile mid-run with no 401 and expiry hours away,
     * which left no marker, so `session:status` reported the clean NONE
     * zero-state and bare verbs silently served the local dev DB. A batch aimed
     * at production ran against it.
     *
     * The breadcrumb closes that door by recording the TRANSITION rather than
     * the cause: it is written whenever a token is delivered and outlives the
     * token by design, so "had a session, now has neither token nor marker" is
     * detectable no matter what removed the credential. Cleared only by a
     * deliberate `dispatch:session:end` (the acknowledgment) or superseded by
     * the drop marker, which carries strictly more information.
     */
    protected function sessionBreadcrumbPath(): string
    {
        return $this->agentTokenPath().'.session';
    }

    /**
     * @param  array<string,mixed>  $data  the token dotfile contents just stored
     */
    protected function writeSessionBreadcrumb(array $data): void
    {
        $path = $this->sessionBreadcrumbPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        @file_put_contents($path, json_encode([
            'at' => now()->toIso8601String(),
            'base' => $this->agentBaseUrl(),
            // Renewal identity, mirrored out of the dotfile so session:refresh
            // can reproduce the request even when the dotfile is gone AND no
            // marker was written — the exact hole W14-1 exists to cover.
            'public_id' => $data['public_id'] ?? null,
            'agent_name' => $data['agent_name'] ?? null,
            'purpose' => $data['purpose'] ?? null,
            'scopes' => $data['scopes'] ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($path, 0600);
    }

    /**
     * @return array<string,mixed>|null
     */
    protected function sessionBreadcrumb(): ?array
    {
        $path = $this->sessionBreadcrumbPath();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    protected function clearSessionBreadcrumb(): void
    {
        $path = $this->sessionBreadcrumbPath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    protected function markSessionDropped(string $reason): void
    {
        $file = $this->agentTokenFile() ?? [];

        $path = $this->sessionDropPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        file_put_contents($path, json_encode([
            'reason' => $reason,
            'at' => now()->toIso8601String(),
            // Renewal identity, carried over from the dying dotfile so
            // session:refresh can reproduce the request.
            'public_id' => $file['public_id'] ?? null,
            'agent_name' => $file['agent_name'] ?? null,
            'purpose' => $file['purpose'] ?? null,
            'scopes' => $file['scopes'] ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($path, 0600);
    }

    /**
     * @return array<string,mixed>|null
     */
    protected function sessionDropMarker(): ?array
    {
        $path = $this->sessionDropPath();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    protected function clearSessionDropMarker(): void
    {
        $path = $this->sessionDropPath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    protected function agentClient(): PendingRequest
    {
        $client = Http::acceptJson()->timeout((int) config('dispatch.sync.timeout', 30));

        if ($token = $this->agentToken()) {
            $client = $client->withToken($token);
        }

        return $client;
    }

    /**
     * Guarded request against the agent API. Returns the decoded JSON body, or
     * null after emitting a human error (no remote / no token / plaintext /
     * revoked / HTTP error). On 401 the local token is cleared.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>|null
     */
    protected function agentRequest(string $method, string $path, array $payload = [], bool $requireToken = true): ?array
    {
        $base = $this->agentPreflight($requireToken);
        if ($base === null) {
            return null;
        }

        $url = $base.'/'.ltrim($path, '/');
        $method = strtoupper($method);

        try {
            $response = $method === 'GET'
                ? $this->agentClient()->get($url, $payload)
                : $this->agentClient()->send($method, $url, ['json' => $payload]);
        } catch (ConnectionException $e) {
            $this->reportConnectionFailure($e);

            return null;
        }

        if ($this->agentResponseFailed($response)) {
            return null;
        }

        return $response->json();
    }

    /**
     * TASK-1242 — stream a binary GET (an attachment's bytes) straight into
     * $destination instead of decoding JSON. Same guards and the same
     * 401/429/403 narration as {@see agentRequest()}; on any failure the
     * partial file is removed and false is returned.
     */
    protected function agentDownload(string $path, string $destination): bool
    {
        $base = $this->agentPreflight(true);
        if ($base === null) {
            return false;
        }

        // Our own handle, so it is closed before any unlink (Windows refuses to
        // delete a file a stream still holds open).
        $handle = @fopen($destination, 'w+b');
        if ($handle === false) {
            $this->error("Cannot write {$destination}.");

            return false;
        }

        try {
            $response = $this->agentClient()->sink($handle)->get($base.'/'.ltrim($path, '/'));
            $failed = $this->agentResponseFailed($response);
        } catch (ConnectionException $e) {
            $this->reportConnectionFailure($e);
            $failed = true;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($failed) {
            @unlink($destination);
        }

        return ! $failed;
    }

    /**
     * The checks every agent call makes before it leaves the box: a remote is
     * configured, it is HTTPS (outside local), and — when required — a token
     * is held. Returns the base URL, or null after emitting the error.
     */
    private function agentPreflight(bool $requireToken): ?string
    {
        $base = $this->agentBaseUrl();
        if ($base === null) {
            $this->error('No agent remote configured. Set dispatch.agent.remote.url (DISPATCH_AGENT_REMOTE_URL).');

            return null;
        }

        if (str_starts_with($base, 'http://') && ! app()->environment('local')) {
            $this->error('Refusing plaintext HTTP to the agent API outside a local environment — HTTPS is required.');

            return null;
        }

        if ($requireToken && $this->agentToken() === null) {
            $this->error('No agent session token. Run `dispatch:session:request`, get it approved, then `dispatch:session:status`.');
            $this->noteForeignBoxWideToken();
            if (($drop = $this->sessionDropMarker()) !== null) {
                $this->line('Context: the previous session was dropped — '.($drop['reason'] ?? 'unknown reason').' ('.($drop['at'] ?? '?').'). `dispatch:session:refresh --wait` renews it with the same identity/scopes.');
            }

            return null;
        }

        return $base;
    }

    /**
     * Narrate a failed agent response (401 drop, 429 back-off, 403 scope, any
     * other HTTP error) and report whether it failed. A 401 clears the token.
     */
    private function agentResponseFailed(Response $response): bool
    {
        if ($response->status() === 401) {
            // Mark BEFORE forgetting — the marker copies the renewal identity
            // out of the dotfile the next line deletes.
            $this->markSessionDropped('revoked or expired (agent API returned 401)');
            $this->forgetToken();
            $this->error('Agent session was revoked or expired (401). Local token cleared; bare verbs now refuse the silent local fallback. Renew with `dispatch:session:refresh --wait` (a human approves again), or report and stop — never re-request in a retry loop.');

            return true;
        }

        // 429 = rate-limited, NOT a dead session. The observed failure cascade
        // is an agent treating throttling as token trouble and re-requesting a
        // session — name the correct move instead.
        if ($response->status() === 429) {
            $retryAfter = (string) $response->header('Retry-After');
            $this->error('Agent API rate-limited this client (429'.($retryAfter !== '' ? ", Retry-After: {$retryAfter}s" : '').'). The session token is still valid — back off, then retry the SAME verb. Do NOT re-request or refresh the session over a 429.');

            return true;
        }

        // 403 = the token is fine, the VERB is outside this session's grant.
        // The server's message carries the recovery steps — surface it whole
        // instead of a truncated raw body.
        if ($response->status() === 403) {
            $msg = (string) ($response->json('message') ?: substr($response->body(), 0, 300));
            $this->error('Agent API 403: '.$msg);

            return true;
        }

        if (! $response->successful()) {
            $this->error("Agent API HTTP {$response->status()}: ".substr($response->body(), 0, 300));

            return true;
        }

        return false;
    }

    /**
     * @param  array<string,mixed>  $query
     * @return array<string,mixed>|null
     */
    protected function agentGet(string $path, array $query = []): ?array
    {
        return $this->agentRequest('GET', $path, $query);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>|null
     */
    protected function agentPost(string $path, array $data = []): ?array
    {
        return $this->agentRequest('POST', $path, $data);
    }

    /**
     * TASK-1328 — multipart POST for `dispatch:attach`: a local FILE plus
     * ordinary form fields, unlike agentPost()'s JSON body. Same guards and
     * 401/429/403 narration as agentRequest(). The file rides under its
     * DISPLAY name (not necessarily the source path's basename — `--as`
     * overrides it), so the server's stored `original_name` is exactly what
     * the caller intended, the zip-fallback rename included.
     *
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>|null
     */
    protected function agentPostFile(string $path, string $filePath, string $filename, array $fields = []): ?array
    {
        $base = $this->agentPreflight(true);
        if ($base === null) {
            return null;
        }

        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            $this->error("Cannot read {$filePath}.");

            return null;
        }

        try {
            $response = $this->agentClient()
                ->attach('file', $contents, $filename)
                ->post($base.'/'.ltrim($path, '/'), $fields);
        } catch (ConnectionException $e) {
            $this->reportConnectionFailure($e);

            return null;
        }

        if ($this->agentResponseFailed($response)) {
            return null;
        }

        return $response->json();
    }

    /**
     * Whether a transport exception looks like a missing/broken CA bundle — the
     * classic cURL error 60 on a box with no `curl.cainfo` / `openssl.cafile`.
     * First `--remote` run on a bare box hits this, so name the fix rather than
     * dumping a raw ConnectionException stack trace at the operator.
     */
    protected function looksLikeTlsError(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());

        return str_contains($m, 'curl error 60')
            || str_contains($m, 'unable to get local issuer certificate')
            || str_contains($m, 'certificate verify failed')
            || str_contains($m, 'ssl certificate problem');
    }

    protected function reportConnectionFailure(\Throwable $e): void
    {
        if ($this->looksLikeTlsError($e)) {
            $this->error('Could not reach the agent API — TLS verification failed. PHP has no CA bundle configured: download https://curl.se/ca/cacert.pem and point `curl.cainfo` (and `openssl.cafile`) at it in php.ini, then retry.');

            return;
        }

        $this->error('Could not reach the agent API: '.$e->getMessage());
    }
}
