<?php

namespace App\Jobs;

use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MarkNoShowReservationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $hours = config('reservations.auto_no_show_hours');

        if ($hours === null || $hours <= 0) {
            return;
        }

        $cutoff = Carbon::now('Africa/Khartoum')->subHours($hours);

        // No message to the patient: the clinic may simply have forgotten to mark the visit as completed.
        Reservation::query()
            ->where('status', 'confirmed')
            ->whereNull('ticket_number')
            ->where(function ($query) use ($cutoff) {
                $query->whereDate('date', '<', $cutoff->toDateString())
                    ->orWhere(function ($q) use ($cutoff) {
                        $q->whereDate('date', '=', $cutoff->toDateString())
                            ->whereTime('time', '<=', $cutoff->toTimeString());
                    });
            })
            ->update(['status' => 'no_show']);
    }
}
