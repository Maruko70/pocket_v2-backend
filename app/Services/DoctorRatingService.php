<?php

namespace App\Services;

use App\Models\Doctor;

class DoctorRatingService
{
    /** Prior rating when doctor has no or few reviews (1-5 scale). */
    protected float $priorRating = 3.5;

    /** Max number of "virtual" prior reviews from completed reservations. */
    protected int $priorWeightCap = 10;

    /** Load the totals below in the list query instead of five queries per doctor. */
    public static function withRatingTotals($query): void
    {
        $query->withSum('reviews as rating_sum', 'rating')
            ->withCount([
                'reviews as rating_count',
                'reservations as completed_count' => fn ($q) => $q->where('status', 'completed'),
            ]);
    }

    protected function total(Doctor $doctor, string $attribute, \Closure $fallback): int
    {
        return array_key_exists($attribute, $doctor->getAttributes())
            ? (int) $doctor->getAttributes()[$attribute]
            : (int) $fallback();
    }

    public function getCompositeRating(Doctor $doctor): float
    {
        $reviewSum = $this->total($doctor, 'rating_sum', fn () => $doctor->reviews()->sum('rating'));
        $reviewCount = $this->getReviewsCount($doctor);
        $completedCount = $this->getCompletedReservationsCount($doctor);
        $priorWeight = min($completedCount, $this->priorWeightCap);

        if ($reviewCount + $priorWeight <= 0) {
            return round($this->priorRating, 2);
        }

        $composite = ($reviewSum + $this->priorRating * $priorWeight) / ($reviewCount + $priorWeight);

        return round($composite, 2);
    }

    public function getReviewsCount(Doctor $doctor): int
    {
        return $this->total($doctor, 'rating_count', fn () => $doctor->reviews()->count());
    }

    public function getCompletedReservationsCount(Doctor $doctor): int
    {
        return $this->total($doctor, 'completed_count', fn () => $doctor->reservations()->where('status', 'completed')->count());
    }
}
