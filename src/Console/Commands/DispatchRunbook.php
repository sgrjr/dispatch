<?php

namespace Sgrjr\Dispatch\Console\Commands;

use Illuminate\Console\Command;
use Sgrjr\Dispatch\Console\Commands\Concerns\ResolvesTextInput;
use Sgrjr\Dispatch\Console\Commands\Concerns\TalksToAgentApi;
use Sgrjr\Dispatch\Console\Commands\Concerns\WritesRawLines;
use Sgrjr\Dispatch\Services\Runbooks;
use Sgrjr\Dispatch\Support\TaskPresenter;

/**
 * File a RUNBOOK (v0.13.0): when a close needs a human check, post the checks
 * as ONE task of ordered steps instead of a prose "owner check" on a
 * `verifying` task. Point it at a JSON file (or `-` for stdin):
 *
 *   {
 *     "title": "Check the invoice reprint",
 *     "steps": [
 *       {"id": "753-1", "about": ["TASK-753"], "host": "dev", "kind": "page",
 *        "actor": "person", "path": "/orders/9", "do": "Open the order and press Reprint.",
 *        "expect": "The invoice shows the new total."}
 *     ]
 *   }
 *
 * Local by default; `--remote` (or a sticky agent session) posts to the agent
 * API's `runbook` verb. `--dry-run` validates and prints the plan (steps per
 * host, the tasks checked and which would close when passed) without writing.
 * Outcomes are recorded with `dispatch:perform <CODE> pass|fail|skip --input=step=<id>`.
 */
class DispatchRunbook extends Command
{
    use ResolvesTextInput;
    use TalksToAgentApi;
    use WritesRawLines;

    protected $signature = 'dispatch:runbook
        {file : JSON file {title?, steps: [...]} (or a bare list of steps), or - for stdin}
        {--title= : The runbook\'s title (overrides the file\'s)}
        {--lane= : Route to this lane, as "<department>" or "<department>:<role>"}
        {--assign= : Assign to a user (email or id)}
        {--priority= : blocker | high | medium | low (default: medium)}
        {--label=* : Label name(s) to attach, besides kind:runbook. Repeatable.}
        {--dry-run : Validate and print the plan without writing}
        {--remote : Act on the configured remote agent API (the default while an agent session token is active)}
        {--local : Act on the local DB even while an agent session token is active (overrides sticky-remote)}
        {--json : Emit machine-readable JSON instead of human text}';

    protected $description = 'File a runbook: ordered steps a person checks, instead of a prose "owner check".';

    public function handle(Runbooks $runbooks): int
    {
        [$contents, $err] = $this->resolveInlineOrFile(null, (string) $this->argument('file'), 'the steps', 'the steps file');
        if ($err !== null) {
            $this->error($err);

            return self::FAILURE;
        }

        $doc = json_decode((string) $contents, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($doc)) {
            $this->error('Invalid JSON: '.(json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'expected an object or a list of steps.'));

            return self::FAILURE;
        }

        // {title?, steps: [...]} or a bare list of steps.
        $payload = array_key_exists('steps', $doc) ? $doc : ['steps' => $doc];
        foreach (['title' => 'title', 'lane' => 'lane', 'assignee' => 'assign', 'priority' => 'priority'] as $field => $option) {
            if (($value = $this->option($option)) !== null && $value !== '') {
                $payload[$field] = $value;
            }
        }
        $labels = array_values(array_filter(array_map('trim', (array) $this->option('label')), fn ($n) => $n !== ''));
        if ($labels !== []) {
            $payload['labels'] = array_values(array_unique(array_merge((array) ($payload['labels'] ?? []), $labels)));
        }
        $dryRun = (bool) $this->option('dry-run');

        if ($this->targetsRemote()) {
            $r = $this->agentPost('runbook', array_filter($payload + ['dry_run' => $dryRun ?: null], fn ($v) => $v !== null));
            if ($r === null) {
                return self::FAILURE;
            }

            return $dryRun
                ? $this->reportPlan($r['plan'] ?? [])
                : $this->reportFiled($r['task'] ?? [], $r['plan'] ?? []);
        }

        try {
            if ($dryRun) {
                return $this->reportPlan($runbooks->plan($payload));
            }

            $plan = $runbooks->plan($payload);
            $task = $runbooks->file($payload);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->reportFiled(TaskPresenter::toArray($task->fresh()->load('labels'), false), $plan);
    }

    /** @param  array<string, mixed>  $plan */
    private function reportPlan(array $plan): int
    {
        if ($this->option('json')) {
            $this->rawLine(json_encode(['dry_run' => true, 'plan' => $plan], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Dry run: nothing written.');
        $this->planLines($plan);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $plan
     */
    private function reportFiled(array $task, array $plan): int
    {
        if ($this->option('json')) {
            $this->rawLine(json_encode($task, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Filed runbook '.($task['code'] ?? '').'.');
        $this->planLines($plan);

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $plan */
    private function planLines(array $plan): void
    {
        $hosts = [];
        foreach ((array) ($plan['hosts'] ?? []) as $host => $count) {
            $hosts[] = "{$host} {$count}";
        }
        $this->line('  '.($plan['title'] ?? '').': '.($plan['steps'] ?? 0).' steps'.($hosts !== [] ? ' ('.implode(', ', $hosts).')' : ''));

        foreach ((array) ($plan['about'] ?? []) as $about) {
            $this->line('  '.$about['code'].': steps '.implode(', ', $about['steps']).' ('.$about['status'].') — '
                .($about['would_close'] ? 'closes done when every one passes' : 'stays as it is when they pass'));
        }
    }
}
