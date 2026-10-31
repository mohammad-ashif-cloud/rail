<?php

namespace Tests\Unit;

use App\Domain\Railway\Enums\RunningStatus;
use App\Domain\Railway\Support\RailwayClock;
use App\Domain\Routes\Models\TrainRoute;
use App\Domain\Stations\Models\Station;
use App\Domain\Tracking\Services\TimetableProjector;
use App\Domain\Trains\Models\Train;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class TimetableProjectorTest extends TestCase
{
    private function train(array $stops): Train
    {
        $train = new Train(['train_number' => '90001']);
        $models = collect($stops)->values()->map(function ($s, $i) {
            [$code, $lat, $lng, $arr, $dep, $day] = $s + [5 => 1];
            $stop = new TrainRoute(['sequence' => $i + 1, 'day_offset' => $day, 'arrival_time' => $arr, 'departure_time' => $dep]);
            $stop->setRelation('station', new Station(['code' => $code, 'latitude' => $lat, 'longitude' => $lng]));

            return $stop;
        });
        $train->setRelation('stops', $models);

        return $train;
    }

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Asia/Kolkata')->utc();
    }

    public function test_states_across_the_journey(): void
    {
        $train = $this->train([
            ['TA', 20.0, 75.0, null, '10:00:00'],
            ['TB', 22.0, 77.0, '11:00:00', '11:10:00'],
            ['TC', 24.0, 79.0, '12:10:00', null],
        ]);
        $p = new TimetableProjector;
        $date = RailwayClock::journeyDate('2026-10-31');

        $this->assertSame(RunningStatus::NotStarted, $p->project($train, $date, $this->at('2026-10-31 09:00'))->status);

        $mid = $p->project($train, $date, $this->at('2026-10-31 10:30'));
        $this->assertSame(RunningStatus::Running, $mid->status);
        $this->assertEqualsWithDelta(21.0, $mid->latitude, 1e-6);
        $this->assertEqualsWithDelta(76.0, $mid->longitude, 1e-6);
        $this->assertSame('TB', $mid->nextStop->station->code);

        $halt = $p->project($train, $date, $this->at('2026-10-31 11:05'));
        $this->assertSame(RunningStatus::AtStation, $halt->status);
        $this->assertSame(22.0, $halt->latitude);

        $done = $p->project($train, $date, $this->at('2026-10-31 13:00'));
        $this->assertSame(RunningStatus::Completed, $done->status);
        $this->assertNull($done->latitude);
        $this->assertSame(100.0, $done->progressPercent);
    }

    public function test_handles_midnight_crossing_even_when_day_offset_lags(): void
    {
        $train = $this->train([
            ['TA', 20.0, 75.0, null, '23:00:00', 1],
            // Dataset says day 1 although 00:30 is the next day.
            ['TB', 21.0, 76.0, '00:30:00', null, 1],
        ]);
        $p = new TimetableProjector;
        $date = RailwayClock::journeyDate('2026-10-31');

        $timeline = $p->timeline($train->stops, $date);
        $this->assertSame('2026-11-01T00:30:00+05:30', RailwayClock::local($timeline[1]['arrival']));

        $mid = $p->project($train, $date, $this->at('2026-10-31 23:45'));
        $this->assertSame(RunningStatus::Running, $mid->status);
        $this->assertEqualsWithDelta(20.5, $mid->latitude, 1e-6);
    }

    public function test_no_position_between_stations_without_coordinates(): void
    {
        $train = $this->train([
            ['TA', null, null, null, '10:00:00'],
            ['TB', 22.0, 77.0, '11:00:00', null],
        ]);

        $mid = (new TimetableProjector)->project($train, RailwayClock::journeyDate('2026-10-31'), $this->at('2026-10-31 10:30'));
        $this->assertSame(RunningStatus::Running, $mid->status);
        $this->assertFalse($mid->hasPosition());
    }

    public function test_single_stop_is_unknown(): void
    {
        $train = $this->train([['TA', 20.0, 75.0, null, '10:00:00']]);
        $this->assertSame(RunningStatus::Unknown, (new TimetableProjector)->project($train, RailwayClock::journeyDate('2026-10-31'), $this->at('2026-10-31 10:30'))->status);
    }
}
