<?php

namespace App\Console\Commands;

use App\Domain\CellNetwork\Api\ApiCellWriter;
use App\Domain\CellNetwork\Api\ApiRecordMapper;
use App\Domain\CellNetwork\Api\CreditLedger;
use App\Domain\CellNetwork\Api\InsufficientCredits;
use App\Domain\CellNetwork\Api\OpenCellIdClient;
use App\Domain\CellNetwork\Api\OpenCellIdException;
use App\Domain\CellNetwork\Enums\AcquisitionMethod;
use App\Domain\CellNetwork\Import\RowValidator;
use App\Domain\CellNetwork\Regions\RegionRegistry;
use App\Domain\CellNetwork\Services\CellCache;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('railverse:opencellid:lookup
    {--mcc= : Mobile country code} {--mnc= : Mobile network code} {--area= : LAC/TAC} {--cell= : Cell ID}
    {--radio= : GSM, UMTS, LTE, NR, NBIOT or CDMA (optional)}
    {--store : Save the answer as a cell_api record if it lies in a configured region (never over an export record)}')]
#[Description('Look up one cell with the OpenCelliD API (estimated cost recorded in the request ledger)')]
class OpenCellIdLookup extends Command
{
    public function handle(OpenCellIdClient $client, CreditLedger $ledger, ApiRecordMapper $mapper, ApiCellWriter $writer, RegionRegistry $regions, CellCache $cache): int
    {
        $query = [];
        foreach (['mcc' => 'mcc', 'mnc' => 'mnc', 'area' => 'lac', 'cell' => 'cellid'] as $option => $param) {
            if (! ctype_digit((string) $this->option($option))) {
                $this->error("--{$option} must be a non-negative integer.");

                return self::INVALID;
            }
            $query[$param] = (int) $this->option($option);
        }
        $query['radio'] = $this->option('radio') ? strtoupper((string) $this->option('radio')) : null;
        if (! $client->configured()) {
            $this->warn('The OpenCelliD API is not configured (OPENCELLID_ENABLED and OPENCELLID_API_KEY). No request was made.');

            return self::FAILURE;
        }
        if ($ledger->blockedUntil()) {
            $this->warn('The provider reported its daily limit recently. No request was made.');

            return self::FAILURE;
        }
        try {
            $held = $ledger->reserve(OpenCellIdClient::GET, $query, null, null);
        } catch (InsufficientCredits $e) {
            $this->warn($e->getMessage().' No request was made.');

            return self::FAILURE;
        }

        try {
            $result = $client->call(OpenCellIdClient::GET, $query);
        } catch (OpenCellIdException $e) {
            $ledger->cancel($held);
            $this->error("[{$e->reason}] {$e->getMessage()}");

            return self::FAILURE;
        }
        $ledger->settle($held, $result);
        if ($result->outcome === 'not_found') {
            $this->warn('Cell not found in OpenCelliD. A missing record does not mean the cell does not exist.');

            return self::SUCCESS;
        }
        if (! $result->ok()) {
            $this->error("[{$result->outcome}] {$result->message}");

            return self::FAILURE;
        }
        $cell = $result->body;
        $this->table(['field', 'value'], collect($cell)->map(fn ($v, $k) => [$k, is_scalar($v) || $v === null ? var_export($v, true) : json_encode($v)])->values()->all());
        $this->line('Note: for MCC 404-406 the API rounds coordinates to 2 decimals (about 1 km). '.config('opencellid.attribution.text'));

        if ($this->option('store')) {
            $mapped = $mapper->map($cell);
            if (isset($mapped['error'])) {
                $this->warn("Not stored: {$mapped['message']}");

                return self::SUCCESS;
            }
            $record = $mapped['record'];
            $region = collect($regions->codes())->map(fn ($c) => $regions->get($c))->first(fn ($r) => $r->contains($record['latitude'], $record['longitude']));
            if ($region === null) {
                $this->warn('Not stored: the cell lies outside every configured region.');

                return self::SUCCESS;
            }
            $counts = $writer->writeApi([RowValidator::identity($record) => $record], AcquisitionMethod::CellApi, $region->code, null, CarbonImmutable::now());
            if ($counts['inserted'] + $counts['updated'] > 0) {
                $cache->invalidate();
            }
            $this->info($counts['kept_export'] ? 'Not stored: an export record for this cell takes precedence.' : "Stored in {$region->code}.");
        }

        return self::SUCCESS;
    }
}
