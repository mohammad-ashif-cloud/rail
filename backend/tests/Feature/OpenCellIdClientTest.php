<?php

namespace Tests\Feature;

use App\Domain\CellNetwork\Api\OpenCellIdClient;
use App\Domain\CellNetwork\Api\OpenCellIdException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The optional API client, against faked responses shaped like the documented ones. No real calls. */
class OpenCellIdClientTest extends TestCase
{
    private const KEY = 'test-key-not-real-0001';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['opencellid.enabled' => true, 'opencellid.api.key' => self::KEY]);
    }

    private function client(): OpenCellIdClient
    {
        return app(OpenCellIdClient::class);
    }

    private function expectReason(string $reason, callable $call): OpenCellIdException
    {
        try {
            $call();
        } catch (OpenCellIdException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());

            return $e;
        }
        $this->fail("Expected OpenCellIdException [{$reason}].");
    }

    public function test_no_request_is_made_when_disabled_or_without_a_key(): void
    {
        Http::fake();

        config(['opencellid.enabled' => false]);
        $this->expectReason('disabled', fn () => $this->client()->cell(404, 99, 9001, 900001));
        config(['opencellid.enabled' => true, 'opencellid.api.key' => '']);
        $this->expectReason('not_configured', fn () => $this->client()->cell(404, 99, 9001, 900001));
        $this->assertFalse($this->client()->configured());

        Http::assertNothingSent();
    }

    public function test_cell_lookup_sends_the_documented_parameters(): void
    {
        Http::fake(['opencellid.org/cell/get*' => Http::response(['lat' => 28.61, 'lon' => 77.21, 'mcc' => 404, 'mnc' => 99, 'lac' => 9001,
            'cellid' => 900001, 'range' => 1000, 'samples' => 12, 'radio' => 'LTE'])]);

        $cell = $this->client()->cell(404, 99, 9001, 900001, 'LTE');

        $this->assertSame(28.61, $cell['lat']);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://opencellid.org/cell/get?')
            && $r['mcc'] == 404 && $r['mnc'] == 99 && $r['lac'] == 9001 && $r['cellid'] == 900001
            && $r['radio'] === 'LTE' && $r['format'] === 'json' && $r['key'] === self::KEY);
    }

    public function test_documented_error_codes_are_mapped_even_with_http_200(): void
    {
        Http::fakeSequence('opencellid.org/*')
            ->push(['error' => 'Cell not found', 'code' => 1], 200)
            ->push(['error' => 'API Key not known', 'code' => 2], 401)
            ->push(['error' => 'Daily limit exceeded for your API key', 'code' => 7], 429)
            ->push(['error' => 'Invalid input data', 'code' => 3], 200)
            ->push('oops', 500);

        $this->assertNull($this->client()->cell(404, 99, 9001, 900001));
        $this->expectReason('invalid_key', fn () => $this->client()->cell(404, 99, 9001, 900001));
        $this->expectReason('daily_limit', fn () => $this->client()->cell(404, 99, 9001, 900001));
        $this->expectReason('invalid_input', fn () => $this->client()->cell(404, 99, 9001, 900001));
        $this->expectReason('server_error', fn () => $this->client()->cell(404, 99, 9001, 900001));
    }

    public function test_area_search_uses_latitude_first_bbox_and_caps_the_limit(): void
    {
        Http::fake(['opencellid.org/cell/getInArea*' => Http::response(['count' => 1, 'cells' => [['lat' => 28.61, 'lon' => 77.21]]])]);
        $box = ['min_lat' => 28.610, 'min_lng' => 77.200, 'max_lat' => 28.615, 'max_lng' => 77.205];

        $result = $this->client()->cellsInArea($box, ['radio' => 'LTE', 'ignored' => 'x'], limit: 500);

        $this->assertSame(1, $result['count']);
        Http::assertSent(fn (Request $r) => $r['BBOX'] === '28.61,77.2,28.615,77.205' && $r['limit'] == 50 && $r['radio'] === 'LTE' && ! isset($r['ignored']));
    }

    public function test_boxes_over_the_documented_area_limit_are_refused_before_calling(): void
    {
        Http::fake();

        $this->expectReason('invalid_input', fn () => $this->client()->countInArea(['min_lat' => 28.0, 'min_lng' => 77.0, 'max_lat' => 28.1, 'max_lng' => 77.1]));

        Http::assertNothingSent();
    }

    public function test_lookup_command_never_runs_without_configuration(): void
    {
        Http::fake();
        config(['opencellid.api.key' => '']);

        $this->artisan('railverse:opencellid:lookup', ['--mcc' => 404, '--mnc' => 99, '--area' => 9001, '--cell' => 900001])
            ->expectsOutputToContain('No request was made')
            ->assertExitCode(1);
        Http::assertNothingSent();
    }
}
