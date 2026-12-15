<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\DoctorStatusHistory;
use Carbon\Carbon;

class DoctorStatusService
{
    public const TZ = 'Africa/Khartoum';

    public function checkAndUpdateStatuses()
    {
        $now = Carbon::now(self::TZ);
        $today = $now->toDateString();

        // Inclusive last day: reactivate only after that calendar date has passed.
        $expired = DoctorStatusHistory::where('is_auto_reactivate', true)
            ->whereNotNull('to_date')
            ->whereDate('to_date', '<', $today)
            ->whereNull('processed_at')
            ->get();

        foreach ($expired as $history) {
            $doctor = Doctor::find($history->doctor_id);
            if ($doctor) {
                $doctor->update(['status' => 'active']);
            }
            $history->update(['processed_at' => $now]);
        }

        // Only the latest unprocessed window per doctor is applied so an older
        // record can never override a newer admin decision.
        $current = DoctorStatusHistory::whereNull('processed_at')
            ->whereDate('from_date', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('to_date')
                    ->orWhereDate('to_date', '>=', $today);
            })
            ->orderBy('id')
            ->get()
            ->groupBy('doctor_id')
            ->map(fn ($records) => $records->last());

        foreach ($current as $history) {
            $doctor = Doctor::find($history->doctor_id);
            if ($doctor && $doctor->status !== $history->status) {
                $doctor->update(['status' => $history->status]);
            }
        }
    }

    public function setDoctorStatus(Doctor $doctor, string $status, ?Carbon $fromDate = null, ?Carbon $toDate = null, bool $autoReactivate = false)
    {
        $now = Carbon::now(self::TZ);
        $fromDate = ($fromDate ?? $now)->copy()->timezone(self::TZ)->startOfDay();
        $toDate = $toDate?->copy()->timezone(self::TZ)->endOfDay();

        $today = $now->toDateString();
        $fromDay = $fromDate->toDateString();
        $toDay = $toDate?->toDateString();
        $windowEnded = $toDay !== null && $toDay < $today;
        $windowStarted = $fromDay <= $today;

        // Latest admin decision wins; never let a stale window re-apply. A window
        // that ends before a future one starts still has to reopen the doctor.
        DoctorStatusHistory::where('doctor_id', $doctor->id)
            ->whereNull('processed_at')
            ->when(! $windowStarted, fn ($query) => $query->where(
                fn ($q) => $q->whereNull('to_date')->orWhereDate('to_date', '>=', $fromDay)
            ))
            ->update(['processed_at' => $now]);

        DoctorStatusHistory::create([
            'doctor_id' => $doctor->id,
            'status' => $status,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'is_auto_reactivate' => $autoReactivate,
            'processed_at' => $windowEnded ? $now : null,
        ]);

        if ($windowStarted && ! $windowEnded) {
            $doctor->update(['status' => $status]);
        }
    }

    public function effectiveStatusOn(Doctor $doctor, Carbon|string $date): string
    {
        $window = $this->coveringWindow($doctor, Carbon::parse($date, self::TZ)->toDateString());

        return $window?->status ?? $doctor->status;
    }

    public function isBookableOn(Doctor $doctor, Carbon|string $date): bool
    {
        return $this->effectiveStatusOn($doctor, $date) === 'active';
    }

    public function bookingDeniedMessage(Doctor $doctor, Carbon|string $date): ?string
    {
        return match ($this->effectiveStatusOn($doctor, $date)) {
            'active' => null,
            'suspended' => 'This doctor is suspended and cannot take reservations.',
            'disabled' => 'This doctor is disabled and cannot take reservations.',
            'unavailable' => 'Doctor is temporarily unavailable for reservations',
            default => 'Doctor is not available for reservations',
        };
    }

    public function isIndefinitelyUnbookable(Doctor $doctor): bool
    {
        $today = Carbon::now(self::TZ)->toDateString();
        if ($this->effectiveStatusOn($doctor, $today) === 'active') {
            return false;
        }

        $window = $this->coveringWindow($doctor, $today);

        return $window === null || $window->to_date === null;
    }

    /**
     * Calendar dates in [$fromDate, $fromDate + $horizonDays] that must not be booked.
     *
     * @return list<string>
     */
    public function unbookableDateStrings(Doctor $doctor, string $fromDate, int $horizonDays = 180): array
    {
        $from = Carbon::parse($fromDate, self::TZ)->startOfDay();
        $to = $from->copy()->addDays($horizonDays);
        $windows = DoctorStatusHistory::where('doctor_id', $doctor->id)
            ->whereNull('processed_at')
            ->orderByDesc('id')
            ->get();

        $dates = [];
        for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addDay()) {
            $day = $cursor->toDateString();
            if ($this->statusFromWindows($doctor, $day, $windows) !== 'active') {
                $dates[] = $day;
            }
        }

        return $dates;
    }

    protected function coveringWindow(Doctor $doctor, string $day): ?DoctorStatusHistory
    {
        return DoctorStatusHistory::where('doctor_id', $doctor->id)
            ->whereNull('processed_at')
            ->whereDate('from_date', '<=', $day)
            ->where(function ($query) use ($day) {
                $query->whereNull('to_date')
                    ->orWhereDate('to_date', '>=', $day);
            })
            ->orderByDesc('id')
            ->first();
    }

    protected function statusFromWindows(Doctor $doctor, string $day, $windows): string
    {
        foreach ($windows as $window) {
            $from = Carbon::parse($window->from_date, self::TZ)->toDateString();
            $to = $window->to_date ? Carbon::parse($window->to_date, self::TZ)->toDateString() : null;
            if ($from <= $day && ($to === null || $to >= $day)) {
                return $window->status;
            }
        }

        return $doctor->status;
    }
}
