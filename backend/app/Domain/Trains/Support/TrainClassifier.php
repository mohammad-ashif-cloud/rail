<?php

namespace App\Domain\Trains\Support;

use App\Domain\Railway\Enums\TrainCategory;

/**
 * Classifies a train from its metadata. The dataset's structured `type` code decides; the train
 * name is only consulted for the service brands that code cannot express (Vande Bharat post-dates
 * the 2016 dataset) or when the code is missing. Anything uncertain is Unknown.
 */
final class TrainClassifier
{
    /** The structured type code decided. */
    public const BASIS_TYPE = 'dataset_type';

    /** An official service brand in the train name decided (no usable type code). */
    public const BASIS_NAME = 'train_name';

    /** Nothing reliable: the category is Unknown. */
    public const BASIS_NONE = 'none';

    /** datameet `type` codes. */
    private const TYPE_CODES = [
        'Raj' => TrainCategory::Rajdhani,
        'Shtb' => TrainCategory::Shatabdi,
        'Drnt' => TrainCategory::Duronto,
        'GR' => TrainCategory::GaribRath,
        'SKr' => TrainCategory::SamparkKranti,
        'SF' => TrainCategory::Superfast,
        'Exp' => TrainCategory::Express,
        'Mail' => TrainCategory::Express,
        'Pass' => TrainCategory::Passenger,
        'MEMU' => TrainCategory::Passenger,
        'DEMU' => TrainCategory::Passenger,
        // Jan Shatabdi is a separate (non-AC, cheaper) service, not a Shatabdi.
        'JShtb' => TrainCategory::Other,
        // Suburban networks (Hyderabad MMTS, Delhi, Kolkata) and mountain railways.
        'Hyd' => TrainCategory::Other,
        'Del' => TrainCategory::Other,
        'Klkt' => TrainCategory::Other,
        'Toy' => TrainCategory::Other,
    ];

    /** Codes a Vande Bharat name may refine: it is a superfast express service. */
    private const VANDE_BHARAT_REFINES = ['SF', 'Exp', 'Mail'];

    /** Official brand names, checked in order (Jan Shatabdi before Shatabdi). */
    private const BRANDS = [
        '/\bvande\s*bharat\b/i' => TrainCategory::VandeBharat,
        '/\brajdhani\b/i' => TrainCategory::Rajdhani,
        '/\bjan\s*-?\s*shatabdi\b/i' => TrainCategory::Other,
        '/\bshatabdi\b/i' => TrainCategory::Shatabdi,
        '/\bduronto\b/i' => TrainCategory::Duronto,
        '/\bgarib\s*rath\b/i' => TrainCategory::GaribRath,
        '/\bsampark\s*kranti\b/i' => TrainCategory::SamparkKranti,
    ];

    /**
     * @return array{category: TrainCategory, basis: string}
     */
    public static function classify(?string $type, ?string $name): array
    {
        $type = $type !== null ? trim($type) : '';
        $name ??= '';
        $known = self::TYPE_CODES[$type] ?? null;

        if (($known === null || in_array($type, self::VANDE_BHARAT_REFINES, true))
            && preg_match('/\bvande\s*bharat\b/i', $name)) {
            return ['category' => TrainCategory::VandeBharat, 'basis' => self::BASIS_NAME];
        }
        if ($known !== null) {
            return ['category' => $known, 'basis' => self::BASIS_TYPE];
        }
        foreach (self::BRANDS as $pattern => $category) {
            if (preg_match($pattern, $name)) {
                return ['category' => $category, 'basis' => self::BASIS_NAME];
            }
        }

        return ['category' => TrainCategory::Unknown, 'basis' => self::BASIS_NONE];
    }
}
