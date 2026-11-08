<?php

namespace App\Console\Commands;

use App\Domain\CellNetwork\Api\CreditReconciler;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('railverse:opencellid:reconcile
    {date? : Dashboard day YYYY-MM-DD (UTC); omit with --list}
    {--endpoint=* : Dashboard totals per endpoint as name=requests:credits, e.g. getInArea=12:288}
    {--daily-limit= : Daily credit limit shown on the dashboard}
    {--note= : Free text (where the figures came from)}
    {--corrects= : Id of an earlier entry for the same day that this one replaces (it stays, marked superseded)}
    {--reason= : Why the earlier entry is replaced (required with --corrects)}
    {--list : Show recorded reconciliations instead}')]
#[Description('Record OpenCelliD dashboard usage for a day and compare it with the local request log (no API request)')]
class OpenCellIdReconcile extends Command
{
    public function handle(CreditReconciler $reconciler): int
    {
        if ($this->option('list')) {
            $this->table(['id', 'date', 'recorded', 'dashboard req / credits', 'local req / est. credits', 'excess', 'limit', 'state', 'note'],
                CellApiUsageReconciliation::query()->latest('recorded_at')->latest('id')->limit(30)->get()->map(fn ($r) => [
                    $r->id, $r->usage_date->toDateString(), $r->recorded_at->toDateTimeString(), "{$r->dashboard_requests} / {$r->dashboard_credits}",
                    "{$r->local_requests} / ~{$r->local_estimated_credits}", $r->excessCredits(), $r->dashboard_daily_limit ?? '—',
                    $r->superseded_by ? "superseded by #{$r->superseded_by}" : ($r->corrects_id ? "corrects #{$r->corrects_id}: {$r->correction_reason}" : 'active'),
                    $r->note,
                ])->all());

            return self::SUCCESS;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->argument('date'), 'UTC')
                ?: throw new InvalidArgumentException('Give the dashboard date as YYYY-MM-DD.');
            $endpoints = [];
            foreach ((array) $this->option('endpoint') as $entry) {
                if (! preg_match('/^\s*([A-Za-z\/]+)\s*=\s*(\d+)\s*:\s*(\d+)\s*$/', (string) $entry, $m)) {
                    throw new InvalidArgumentException("Cannot read --endpoint=\"{$entry}\"; use name=requests:credits, e.g. getInArea=12:288.");
                }
                $endpoints[CreditReconciler::endpoint($m[1])] = ['requests' => (int) $m[2], 'credits' => (int) $m[3]];
            }
            $limit = $this->option('daily-limit');
            if ($limit !== null && ! ctype_digit((string) $limit)) {
                throw new InvalidArgumentException('--daily-limit must be a whole number.');
            }
            $corrects = $this->option('corrects');
            if ($corrects !== null && ! ctype_digit((string) $corrects)) {
                throw new InvalidArgumentException('--corrects must be an entry id (see --list).');
            }
            $entry = $reconciler->record($date, $endpoints, $limit !== null ? (int) $limit : null, $this->option('note'), null,
                $corrects !== null ? (int) $corrects : null, $this->option('reason'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $this->info("Recorded dashboard usage for {$entry->usage_date->toDateString()}: {$entry->dashboard_requests} requests, {$entry->dashboard_credits} credits.");
        $this->table(['endpoint', 'dashboard req', 'dashboard credits', 'local req (with results)', 'local results', 'local est. credits', 'difference', 'credits/request', 'credits/result'],
            collect($reconciler->compare($entry))->map(fn ($c, $endpoint) => [
                $endpoint, $c['dashboard_requests'], $c['dashboard_credits'], "{$c['local_requests']} ({$c['local_non_empty_requests']})", $c['local_results'],
                $c['local_estimated_credits'], $c['credit_difference'], $c['observed_credits_per_request'] ?? '—', $c['observed_credits_per_result'] ?? '—',
            ])->values()->all());
        if ($entry->corrects_id) {
            $this->warn("Entry #{$entry->corrects_id} is superseded by #{$entry->id}: {$entry->correction_reason}");
        }
        $extra = $entry->excessCredits();
        $counted = CellApiUsageReconciliation::excessPerDate($entry->usage_date)[$entry->usage_date->toDateString()] ?? 0;
        $this->line($extra > 0
            ? "This entry shows {$extra} credits more than the local estimate for that day."
            : 'This entry is not above the local estimate (e.g. a snapshot taken before the dashboard caught up).');
        $this->line("Counted against the budget for {$entry->usage_date->toDateString()}: {$counted} credits (the largest excess of the day's active entries; a later, lower snapshot never reduces it).");
        $this->line('The ratios are evidence for config opencellid.api.credit_estimates; nothing was changed automatically.');

        return self::SUCCESS;
    }
}
