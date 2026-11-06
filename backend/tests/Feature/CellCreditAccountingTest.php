<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Api\ApiCallResult;
use App\Domain\CellNetwork\Api\CreditLedger;
use App\Domain\CellNetwork\Api\CreditReconciler;
use App\Domain\CellNetwork\Api\InsufficientCredits;
use App\Domain\CellNetwork\Api\OpenCellIdClient;
use App\Domain\CellNetwork\Models\CellApiRequest;
use App\Domain\CellNetwork\Models\CellApiUsageReconciliation;
use App\Domain\CellNetwork\Models\CellDatasetImport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Credit accounting: requests known, credits estimated per endpoint, dashboard figures confirmed. No real API calls. */
class CellCreditAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sleep::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 18:00:00', 'UTC'));
        config([
            'opencellid.enabled' => true,
            'opencellid.api.key' => 'test-key-not-real-0003',
            'opencellid.api.daily_credit_limit' => 5000,
            'opencellid.api.credit_reserve' => 500,
            'opencellid.regions.test-one' => ['name' => 'Test One', 'bbox' => ['min_lat' => 28.60, 'max_lat' => 28.61, 'min_lng' => 77.20, 'max_lng' => 77.21]],
        ]);
    }

    private function ledger(): CreditLedger
    {
        return app(CreditLedger::class);
    }

    private function ok(array $body): ApiCallResult
    {
        return new ApiCallResult('ok', 200, null, $body, 5);
    }

    private function cells(int $n): array
    {
        return array_map(fn ($i) => ['lat' => 28.60, 'lon' => 77.20, 'mcc' => 404, 'mnc' => 99, 'lac' => 9001, 'cellid' => 900000 + $i,
            'averageSignalStrength' => 0, 'range' => 1000, 'samples' => 1, 'changeable' => 1, 'radio' => 'LTE'], range(1, $n));
    }

    /** A settled request in the log, as if sent at $at. */
    private function logged(string $endpoint, int $estimated, CarbonImmutable $at, string $outcome = 'ok', ?int $results = null): CellApiRequest
    {
        return CellApiRequest::query()->create([
            'endpoint' => $endpoint, 'params' => [], 'outcome' => $outcome, 'status' => CellApiRequest::SETTLED,
            'result_count' => $results, 'estimated_credits' => $estimated, 'requested_at' => $at,
        ]);
    }

    public function test_estimates_are_per_endpoint_and_follow_config_not_a_fixed_tariff(): void
    {
        $l = $this->ledger();

        $this->assertSame(37, $l->estimate(OpenCellIdClient::AREA, $this->ok(['count' => 37, 'cells' => $this->cells(37)]))['credits']);
        $this->assertSame(0, $l->estimate(OpenCellIdClient::AREA, $this->ok(['count' => 0, 'cells' => []]))['credits']);
        $this->assertSame(2, $l->estimate(OpenCellIdClient::AREA_SIZE, $this->ok(['count' => 1888]))['credits']);
        $this->assertSame(1, $l->estimate(OpenCellIdClient::GET, $this->ok(['lat' => 28.6]))['credits']);
        // Failures: unknown cost, so at least failed_request_credits or the endpoint's per-request estimate.
        $this->assertSame(1, $l->estimate(OpenCellIdClient::AREA, new ApiCallResult('server_error', 500, null, null, 5))['credits']);
        $this->assertSame(2, $l->estimate(OpenCellIdClient::AREA_SIZE, new ApiCallResult('server_error', 500, null, null, 5))['credits']);
        $this->assertSame(50, $l->estimate('/cell/unknown', $this->ok([]))['credits']);
        // Worst cases held before sending.
        $this->assertSame(50, $l->worstCase(OpenCellIdClient::AREA, ['limit' => 50]));
        $this->assertSame(20, $l->worstCase(OpenCellIdClient::AREA, ['limit' => 20]));
        $this->assertSame(2, $l->worstCase(OpenCellIdClient::AREA_SIZE, []));

        // The 24-per-request average seen on the dashboard is not built in: the rule is configuration.
        config(['opencellid.api.credit_estimates./cell/getInArea' => ['per_request' => 3, 'per_result' => 2, 'basis' => 'test']]);
        $this->assertSame(3 + 2 * 37, $l->estimate(OpenCellIdClient::AREA, $this->ok(['cells' => $this->cells(37)]))['credits']);
        $this->assertSame(103, $l->worstCase(OpenCellIdClient::AREA, ['limit' => 50]));
    }

    public function test_requests_are_reserved_at_worst_case_then_settled_with_the_estimate(): void
    {
        $l = $this->ledger();
        $held = $l->reserve(OpenCellIdClient::AREA, ['BBOX' => ['min_lat' => 28.6, 'min_lng' => 77.2, 'max_lat' => 28.61, 'max_lng' => 77.21], 'limit' => 50, 'offset' => 0, 'key' => 'must-not-be-stored'], null, null);

        $this->assertSame([CellApiRequest::RESERVED, 50, 0], [$held->status, $held->reserved_credits, $held->estimated_credits]);
        $this->assertArrayNotHasKey('key', $held->params);
        $this->assertSame('28.6,77.2,28.61,77.21', $held->params['BBOX']);
        $this->assertSame(50, $l->usedEstimate());

        $l->settle($held, $this->ok(['count' => 12, 'cells' => $this->cells(12)]));

        $held->refresh();
        $this->assertSame([CellApiRequest::SETTLED, 12, 12, 'estimate:per_result', null], [$held->status, $held->estimated_credits, $held->result_count, $held->credit_basis, $held->provider_credits]);
        $this->assertSame(12, $l->usedEstimate());
        $this->assertSame(4488, $l->remainingEstimate());
    }

    public function test_a_provider_reported_cost_is_stored_next_to_the_estimate(): void
    {
        $held = $this->ledger()->reserve(OpenCellIdClient::AREA_SIZE, [], null, null);
        $this->ledger()->settle($held, new ApiCallResult('ok', 200, null, ['count' => 5], 5, null, 3));

        $this->assertSame([2, 3], [$held->refresh()->estimated_credits, $held->provider_credits]);
    }

    public function test_concurrent_reservations_cannot_together_exceed_the_budget(): void
    {
        config(['opencellid.api.daily_credit_limit' => 100, 'opencellid.api.credit_reserve' => 0]);
        $l = $this->ledger();

        // Two in-flight requests (e.g. from two commands) hold 100 between them; a third cannot start.
        $l->reserve(OpenCellIdClient::AREA, ['limit' => 50], null, null);
        $l->reserve(OpenCellIdClient::AREA, ['limit' => 50], null, null);
        try {
            $l->reserve(OpenCellIdClient::AREA_SIZE, [], null, null);
            $this->fail('A reservation beyond the budget must be refused.');
        } catch (InsufficientCredits $e) {
            $this->assertSame([2, 0], [$e->needed, $e->remaining]);
        }
        $this->assertSame(2, CellApiRequest::query()->count());

        // A collection run started meanwhile sends nothing.
        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2])->expectsOutputToContain('estimated to remain')->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_a_hold_left_by_a_crashed_process_still_counts_until_it_leaves_the_window(): void
    {
        $held = $this->ledger()->reserve(OpenCellIdClient::AREA, ['limit' => 50], null, null);
        $this->travel(2)->hours();
        $this->assertSame(50, $this->ledger()->usedEstimate());

        $this->travel(23)->hours();
        $this->assertSame(0, $this->ledger()->usedEstimate());
        $this->assertSame(CellApiRequest::RESERVED, $held->refresh()->status);
    }

    public function test_the_budget_is_a_rolling_24_hour_window(): void
    {
        $now = CarbonImmutable::now();
        $this->logged(OpenCellIdClient::AREA, 300, $now->subHours(25), results: 300);
        $this->logged(OpenCellIdClient::AREA, 200, $now->subHours(23), results: 200);
        $this->logged(OpenCellIdClient::AREA_SIZE, 2, $now->subMinutes(5));

        $this->assertSame(202, $this->ledger()->usedEstimate());
        $this->assertSame(4298, $this->ledger()->remainingEstimate());
        $this->assertSame($now->subHours(23)->addHours(24)->toIso8601String(), $this->ledger()->nextCreditAt()->toIso8601String());
    }

    public function test_every_retry_and_failure_is_logged_with_its_estimate(): void
    {
        Http::fakeSequence('opencellid.org/*')
            ->push('oops', 500)
            ->push(['error' => 'Cell not found', 'code' => 1], 200)
            ->push(['count' => 7, 'cells' => $this->cells(7)]);

        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2])->assertExitCode(0);

        $rows = CellApiRequest::query()->orderBy('id')->get();
        $this->assertSame(['server_error', 'not_found', 'ok'], $rows->pluck('outcome')->all());
        $this->assertSame([500, 200, 200], $rows->pluck('http_status')->all());
        $this->assertSame([null, 1, null], $rows->pluck('app_error_code')->all());
        $this->assertSame([1, 1, 7], $rows->pluck('estimated_credits')->all());
        $this->assertSame([50, 50, 50], $rows->pluck('reserved_credits')->all());
        $this->assertSame(0, CellApiRequest::query()->where('status', CellApiRequest::RESERVED)->count());
        $this->assertSame([3, 9, 2], [($run = CellDatasetImport::query()->sole())->api_requests, $run->api_credits, $run->api_failed_requests]);
    }

    public function test_the_provider_limit_response_is_logged_and_stops_further_requests(): void
    {
        Http::fakeSequence('opencellid.org/*')->push(['error' => 'Daily limit exceeded for your API key', 'code' => 7], 429);

        $this->artisan('railverse:opencellid:fetch-area', ['--region' => 'test-one', '--tile-size' => 2])->assertExitCode(0);

        $row = CellApiRequest::query()->sole();
        $this->assertSame(['daily_limit', 429, 7, 1, 'estimate:failed_request'], [$row->outcome, $row->http_status, $row->app_error_code, $row->estimated_credits, $row->credit_basis]);
        $this->assertNotNull($this->ledger()->blockedUntil());
    }

    public function test_a_dashboard_reconciliation_compares_with_local_logs_and_counts_unlogged_usage(): void
    {
        // The real 2026-11-06 pattern: local log of the run (the dashboard also saw 3 probe calls made outside RailVerse).
        $at = CarbonImmutable::parse('2026-11-06 12:50:35', 'UTC');
        foreach ([50, 10, 50, 18, 9, 0, 1, 9, 0, 21, 50, 6] as $cells) {
            $this->logged(OpenCellIdClient::AREA, $cells, $at, results: $cells);
        }
        foreach ([60, 68, 56] as $count) {
            $this->logged(OpenCellIdClient::AREA_SIZE, 2, $at, results: $count);
        }
        $this->assertSame(230, $this->ledger()->usedEstimate());

        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288', 'getInAreaSize=4:8'],
            '--daily-limit' => 5000, '--note' => 'Test entry from dashboard'])
            ->expectsOutputToContain('Recorded dashboard usage for 2026-11-06: 16 requests, 296 credits.')
            ->expectsOutputToContain('66 credits more than the local estimate')
            ->assertExitCode(0);

        $entry = CellApiUsageReconciliation::query()->sole();
        $this->assertSame([16, 296, 15, 230, 5000], [$entry->dashboard_requests, $entry->dashboard_credits, $entry->local_requests, $entry->local_estimated_credits, $entry->dashboard_daily_limit]);
        $compare = app(CreditReconciler::class)->compare($entry);
        $this->assertSame([12, 10, 224, 224, 64, 24.0, 1.286], [$compare['/cell/getInArea']['dashboard_requests'], $compare['/cell/getInArea']['local_non_empty_requests'],
            $compare['/cell/getInArea']['local_results'], $compare['/cell/getInArea']['local_estimated_credits'], $compare['/cell/getInArea']['credit_difference'],
            $compare['/cell/getInArea']['observed_credits_per_request'], $compare['/cell/getInArea']['observed_credits_per_result']]);
        $this->assertSame(2.0, $compare['/cell/getInAreaSize']['observed_credits_per_request']);
        // The 66 credits the local log does not explain now count against the budget.
        $this->assertSame(296, $this->ledger()->usedEstimate());
        $this->assertSame(4204, $this->ledger()->remainingEstimate());

        // A later entry for the same day supersedes the earlier one.
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12:288', 'getInAreaSize=4:8', 'get=1:5']])->assertExitCode(0);
        $this->assertSame(301, $this->ledger()->usedEstimate());
        // Config is never changed by a reconciliation.
        $this->assertSame(1, config('opencellid.api.credit_estimates./cell/getInArea.per_result'));
    }

    public function test_reconciliation_input_is_validated(): void
    {
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-07', '--endpoint' => ['getInArea=1:1']])->expectsOutputToContain('future')->assertExitCode(2);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '06-11-2026', '--endpoint' => ['getInArea=1:1']])->assertExitCode(2);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['getInArea=12']])->expectsOutputToContain('name=requests:credits')->assertExitCode(2);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06', '--endpoint' => ['measure=1:1']])->expectsOutputToContain('Unknown endpoint')->assertExitCode(2);
        $this->artisan('railverse:opencellid:reconcile', ['date' => '2026-11-06'])->expectsOutputToContain('at least one endpoint')->assertExitCode(2);
        $this->assertSame(0, CellApiUsageReconciliation::query()->count());
        $this->expectException(InvalidArgumentException::class);
        app(CreditReconciler::class)->record(CarbonImmutable::parse('2026-11-06'), ['getInArea' => ['requests' => -1, 'credits' => 1]], null, null, null);
    }

    public function test_only_admins_can_record_dashboard_usage(): void
    {
        $body = ['usage_date' => '2026-11-06', 'endpoints' => [['endpoint' => 'getInArea', 'requests' => 12, 'credits' => 288]], 'daily_limit' => 5000];

        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', $body)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', $body)->assertForbidden();
        $this->getJson('/api/v1/admin/cell-imports/api-usage/reconciliations')->assertForbidden();

        $admin = User::factory()->create()->forceFill(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', [...$body, 'usage_date' => '2026-11-07'])->assertStatus(422);
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', [...$body, 'endpoints' => [['endpoint' => 'measure', 'requests' => 1, 'credits' => 1]]])->assertStatus(422);
        $this->postJson('/api/v1/admin/cell-imports/api-usage/reconciliations', $body)->assertCreated()
            ->assertJsonPath('data.dashboard_credits', 288)
            ->assertJsonPath('data.endpoints./cell/getInArea.dashboard_requests', 12);
        $this->assertSame($admin->id, CellApiUsageReconciliation::query()->sole()->recorded_by);
        $this->getJson('/api/v1/admin/cell-imports/api-usage/reconciliations')->assertOk()->assertJsonPath('data.0.dashboard_daily_limit', 5000);
    }

    public function test_the_report_marks_estimates_and_the_limit_confirmation(): void
    {
        $this->logged(OpenCellIdClient::AREA, 40, CarbonImmutable::now()->subHour(), results: 40);
        Sanctum::actingAs(User::factory()->create()->forceFill(['is_admin' => true]));

        $data = $this->getJson('/api/v1/admin/cell-imports/api-usage')->json('data');
        $this->assertFalse($data['limit']['limit_confirmed']);
        $this->assertNull($data['last_reconciliation_at']);
        $this->assertSame(4460, $data['estimated_remaining_budget']);
        $this->assertStringContainsString('never an exact balance', $data['accounting_note']);

        app(CreditReconciler::class)->record(CarbonImmutable::parse('2026-11-06'), ['getInArea' => ['requests' => 1, 'credits' => 40]], 5000, null, null);
        $data = $this->getJson('/api/v1/admin/cell-imports/api-usage')->json('data');
        $this->assertTrue($data['limit']['limit_confirmed']);
        $this->assertSame('2026-11-06T18:00:00Z', $data['last_reconciliation_at']);
        $this->assertSame(40, $data['dashboard_today']['credits']);

        $this->artisan('railverse:opencellid:status')
            ->expectsOutputToContain('estimated remaining budget')
            ->expectsOutputToContain('last dashboard reconciliation')
            ->expectsOutputToContain('dashboard today (req / credits)')
            ->assertExitCode(0);

        // A limit confirmation older than a week no longer counts as confirmed.
        $this->travel(8)->days();
        $this->assertFalse($this->getJson('/api/v1/admin/cell-imports/api-usage')->json('data.limit.limit_confirmed'));
    }
}
