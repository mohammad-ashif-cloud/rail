<?php

namespace Tests\Unit;

use App\Domain\Railway\Enums\TrainCategory;
use App\Domain\Trains\Support\TrainClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrainClassifierTest extends TestCase
{
    /** @return array<string, array{?string, ?string, TrainCategory, string}> */
    public static function cases(): array
    {
        $type = TrainClassifier::BASIS_TYPE;
        $name = TrainClassifier::BASIS_NAME;
        $none = TrainClassifier::BASIS_NONE;

        return [
            'rajdhani code' => ['Raj', 'Test Rajdhani Express', TrainCategory::Rajdhani, $type],
            'shatabdi code' => ['Shtb', 'Test Shatabdi', TrainCategory::Shatabdi, $type],
            'duronto code' => ['Drnt', 'Test AC Duronto Express', TrainCategory::Duronto, $type],
            'garib rath code' => ['GR', 'Test Garib Rath', TrainCategory::GaribRath, $type],
            'sampark kranti code' => ['SKr', 'Test S Kranti Exp', TrainCategory::SamparkKranti, $type],
            'superfast code' => ['SF', 'Test SF Express', TrainCategory::Superfast, $type],
            'express code' => ['Exp', 'Test Express', TrainCategory::Express, $type],
            'mail is express' => ['Mail', 'Test Mail', TrainCategory::Express, $type],
            'passenger code' => ['Pass', 'Test Passenger', TrainCategory::Passenger, $type],
            'memu is passenger' => ['MEMU', 'Test MEMU', TrainCategory::Passenger, $type],
            'demu is passenger' => ['DEMU', 'Test DEMU', TrainCategory::Passenger, $type],
            'jan shatabdi is not shatabdi' => ['JShtb', 'Test Jan Shatabdi', TrainCategory::Other, $type],
            'suburban is other' => ['Hyd', 'Test MMTS', TrainCategory::Other, $type],
            'mountain railway is other' => ['Toy', 'Test Hill Passenger', TrainCategory::Other, $type],
            // The structured code wins over a misleading name.
            'code beats name' => ['Exp', 'Test Rajdhani Link Express', TrainCategory::Express, $type],
            'vande bharat refines superfast' => ['SF', 'Test Vande Bharat Express', TrainCategory::VandeBharat, $name],
            'vande bharat never overrides a premium code' => ['Shtb', 'Test Vande Bharat Shatabdi', TrainCategory::Shatabdi, $type],
            'vande bharat without code' => [null, 'Test Vande Bharat Express', TrainCategory::VandeBharat, $name],
            'brand name without code' => ['', 'Test Rajdhani Express', TrainCategory::Rajdhani, $name],
            'jan shatabdi name without code' => [null, 'Test Janshatabdi', TrainCategory::Other, $name],
            'unrecognised code falls back to name' => ['Xyz', 'Test Duronto', TrainCategory::Duronto, $name],
            'generic name without code is unknown' => [null, 'Test Intercity SF Exp', TrainCategory::Unknown, $none],
            'missing metadata is unknown' => [null, null, TrainCategory::Unknown, $none],
        ];
    }

    #[DataProvider('cases')]
    public function test_classifies_train_metadata(?string $type, ?string $name, TrainCategory $category, string $basis): void
    {
        $this->assertSame(['category' => $category, 'basis' => $basis], TrainClassifier::classify($type, $name));
    }
}
