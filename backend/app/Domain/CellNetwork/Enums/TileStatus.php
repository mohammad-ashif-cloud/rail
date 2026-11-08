<?php

namespace App\Domain\CellNetwork\Enums;

/**
 * States of a cell/getInArea tile (docs/opencellid-api-acquisition.md "Tile states"). Only COMPLETED_VERIFIED means an
 * independent count (getInAreaSize) matched the stored unique records exactly; no other state may be reported as verified.
 */
enum TileStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';

    /** Counted, and the unique records received equal the count. */
    case CompletedVerified = 'completed_verified';

    /** The first page came back short (fewer than the page size), so no count was requested: complete as answered, not independently checked. */
    case CompletedUnverified = 'completed_unverified';

    /** Counted; fewer unique records than counted, but within the tolerance (gap recorded). */
    case CompletedWithToleranceGap = 'completed_with_tolerance_gap';

    /** Counted; more unique records than counted (excess recorded, all records kept). */
    case CompletedWithCountExcess = 'completed_with_count_excess';

    /** Counted; a shortfall beyond the tolerance but below the split threshold (gap recorded, not complete). */
    case PartialWithKnownGap = 'partial_with_known_gap';

    /** A large shortfall at the smallest tile size. */
    case Partial = 'partial';

    case Split = 'split';
    case Failed = 'failed';

    /** Before 2026-11-08 every finished tile was `completed`; the migration reclassified all of them. Never written now. */
    case LegacyCompleted = 'completed';

    /** Finished: collection of this tile ended normally (verified or not). */
    public function isComplete(): bool
    {
        return in_array($this, [self::CompletedVerified, self::CompletedUnverified, self::CompletedWithToleranceGap, self::CompletedWithCountExcess, self::LegacyCompleted], true);
    }

    /** Not fetched again by a normal run (only --force, or --refresh-gaps for known gaps). */
    public function isTerminal(): bool
    {
        return $this->isComplete() || in_array($this, [self::PartialWithKnownGap, self::Partial, self::Split], true);
    }

    public function isIndependentlyVerified(): bool
    {
        return $this === self::CompletedVerified;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'pending',
            self::InProgress => 'in progress',
            self::CompletedVerified => 'completed, count verified',
            self::CompletedUnverified => 'completed, no count (short first page)',
            self::CompletedWithToleranceGap => 'completed, small shortfall within tolerance',
            self::CompletedWithCountExcess => 'completed, more records than counted',
            self::PartialWithKnownGap => 'partial, known gap',
            self::Partial => 'partial at smallest size',
            self::Split => 'split into quadrants',
            self::Failed => 'failed',
            self::LegacyCompleted => 'completed (legacy, unclassified)',
        };
    }

    /** @return list<string> */
    public static function completeValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isComplete())));
    }

    /** @return list<string> */
    public static function terminalValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isTerminal())));
    }
}
