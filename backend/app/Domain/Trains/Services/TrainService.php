<?php

namespace App\Domain\Trains\Services;

use App\Domain\Trains\Models\Train;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class TrainService
{
    public function __construct(private readonly CurrentTimetableService $timetables) {}

    /**
     * Number matches rank first, then name prefix, then name contains.
     *
     * @param  array{q: string, type?: ?string, per_page?: int}  $filters
     */
    public function search(array $filters): LengthAwarePaginator
    {
        $q = trim($filters['q']);
        $like = '%'.addcslashes($q, '%_\\').'%';
        $prefix = addcslashes($q, '%_\\').'%';

        return Train::query()
            ->with(['sourceStation:id,code,name', 'destinationStation:id,code,name'])
            ->where('is_active', true)
            ->where(fn ($w) => $w->where('train_number', 'like', $prefix)->orWhere('name', 'like', $like))
            ->when($filters['type'] ?? null, fn ($w, $t) => $w->where('train_type', $t))
            ->orderByRaw('case when train_number = ? then 0 when train_number like ? then 1 when name like ? then 2 else 3 end', [$q, $prefix, $prefix])
            ->orderBy('train_number')
            ->paginate($filters['per_page'] ?? 20);
    }

    public function findByNumber(string $number): ?Train
    {
        return Train::query()
            ->where('train_number', $number)
            ->with(['sourceStation', 'destinationStation'])
            ->first();
    }

    public function withRoute(Train $train): Train
    {
        return $train->load(['stops.station', 'sourceStation', 'destinationStation']);
    }

    /**
     * The route of the effective timetable: RailRadar's current timetable when available, else the open dataset.
     * See CurrentTimetableService; the result says which via `timetable_source`.
     */
    public function withCurrentRoute(Train $train): Train
    {
        return $this->timetables->apply($this->withRoute($train));
    }

    /** @return list<string> */
    public function types(): array
    {
        return Train::query()
            ->whereNotNull('train_type')
            ->select('train_type', DB::raw('count(*) as total'))
            ->groupBy('train_type')
            ->orderByDesc('total')
            ->pluck('train_type')
            ->all();
    }
}
