<?php

namespace App\Jobs;

use App\Models\Reservation;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class SendReservationRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(NotificationService $notifications): void
    {
        $now = Carbon::now('Africa/Khartoum');
        $hoursList = config('notifications.reservation_reminder_hours', [24, 2]);

        foreach ($hoursList as $hours) {
            $targetTime = $now->copy()->addHours((int) $hours);
            $this->sendReminders($notifications, $targetTime, (int) $hours);
        }
    }

    /**
     * Runs every 5 minutes; the 10 minute window lets one run be missed.
     */
    protected function sendReminders(NotificationService $notifications, Carbon $targetTime, int $hoursBefore): void
    {
        $from = $targetTime->copy()->subMinutes(10);

        $reservations = Reservation::with(['user', 'doctor', 'complex'])
            ->where('status', 'confirmed')
            ->whereNotNull('time')
            ->whereBetween('date', [$from->toDateString(), $targetTime->toDateString()])
            ->whereRaw('TIMESTAMP(date, time) > ? AND TIMESTAMP(date, time) <= ?', [
                $from->toDateTimeString(),
                $targetTime->toDateTimeString(),
            ])
            ->get();

        foreach ($reservations as $reservation) {
            // add() is false when this reminder was already sent
            if (Cache::add("reminder_{$hoursBefore}h_{$reservation->id}", true, now()->addDay())) {
                rescue(fn () => $notifications->sendReservationReminder($reservation, $hoursBefore));
            }
        }
    }
}

