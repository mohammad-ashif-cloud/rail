<?php

namespace App\Domain\Passengers\Services;

use App\Domain\Providers\RailRadar\ProviderPayload;
use App\Domain\Providers\RailRadar\RailRadarClient;
use App\Domain\Providers\RailRadar\Read;

/**
 * PNR status and confirmation prediction. Passenger booking data: never stored, cached or logged
 * (RailRadarClient logs the endpoint name only, and our API takes the PNR in a POST body so it stays
 * out of access logs). Field mapping is from the RailRadar docs only: no real PNR was used to verify it.
 */
class PnrService
{
    private const NOTICE = 'PNR status from Indian Railways via RailRadar. RailVerse does not store your PNR or booking details.';

    public function __construct(private readonly RailRadarClient $client) {}

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function status(string $pnr): array
    {
        return ProviderPayload::wrap($this->client->pnrStatus($pnr), fn ($d) => $this->mapStatus($d), self::NOTICE, verified: false);
    }

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function prediction(string $pnr): array
    {
        return ProviderPayload::wrap(
            $this->client->pnrPrediction($pnr),
            fn ($d) => is_array($d) && Read::float($d['probability'] ?? null, 0, 1) !== null ? [
                'probability' => Read::float($d['probability'], 0, 1),
                'summary' => Read::str($d['header'] ?? null, 200),
                'trends' => array_map(fn ($t) => [
                    'journey_date' => Read::date($t['jdate'] ?? null),
                    'final_status' => Read::str($t['lastYearRunningStatus'] ?? null, 20),
                    'train_number' => Read::train($t['lastYearRunningNumber'] ?? null),
                ], Read::list($d['trends'] ?? null)),
            ] : null,
            'A statistical estimate by RailRadar from past bookings. It is not a guarantee of confirmation.',
            verified: false,
        );
    }

    /** @return array<string, mixed>|null */
    private function mapStatus(mixed $d): ?array
    {
        if (! is_array($d) || ! is_array($d['train'] ?? null)) {
            return null;
        }
        $t = $d['train'];
        $j = is_array($d['journey'] ?? null) ? $d['journey'] : [];
        $c = is_array($d['charting'] ?? null) ? $d['charting'] : [];

        return [
            'train' => [
                'number' => Read::train($t['number'] ?? null),
                'name' => Read::str($t['name'] ?? null),
                'source' => Read::station($t['source'] ?? null),
                'destination' => Read::station($t['destination'] ?? null),
                'boarding' => Read::station($t['boardingPoint'] ?? null),
                'reserved_to' => Read::station($t['reservationUpto'] ?? null),
            ],
            'journey' => [
                'date' => Read::date($j['date'] ?? null),
                'class' => Read::str($j['class'] ?? null, 4),
                'quota' => Read::str($j['quota'] ?? null, 4),
                'fare' => Read::str($j['bookingFare'] ?? null, 20),
            ],
            'chart' => [
                'prepared' => Read::bool($c['isPrepared'] ?? null),
                'status' => Read::str($c['status'] ?? null, 60),
            ],
            'passengers' => array_map(fn ($p) => [
                'number' => Read::int($p['passengerNumber'] ?? null, 1, 12),
                'booking_status' => Read::str($p['bookingStatus'] ?? null, 30),
                'current_status' => Read::str($p['currentStatus'] ?? null, 30),
                'coach' => Read::str($p['coach'] ?? null, 8),
                'berth' => Read::int($p['berthNumber'] ?? null, 0, 200),
                'berth_type' => Read::str($p['berthCode'] ?? null, 8),
                'confirmed' => Read::bool($p['isConfirmed'] ?? null),
                'rac' => Read::bool($p['isRAC'] ?? null),
                'waitlisted' => Read::bool($p['isWaitlisted'] ?? null),
                'cancelled' => Read::bool($p['isCancelled'] ?? null),
            ], Read::list($d['passengers'] ?? null)),
        ];
    }
}
