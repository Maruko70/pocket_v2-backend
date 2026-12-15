<?php

namespace Tests\Feature;

use App\Jobs\MarkNoShowReservationsJob;
use App\Jobs\SendReservationRemindersJob;
use App\Models\Complex;
use App\Models\Doctor;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ScheduledReservationJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Africa/Khartoum'));
    }

    protected function reservation(string $date, ?string $time, array $extra = []): Reservation
    {
        return Reservation::create($extra + [
            'user_id' => User::firstOrCreate(['phone' => '0911111111'], ['name' => 'Patient', 'password' => Hash::make('password')])->id,
            'doctor_id' => Doctor::factory()->create()->id,
            'complex_id' => Complex::factory()->create()->id,
            'date' => $date,
            'time' => $time,
            'patient_name' => 'Patient',
            'patient_phone' => '0911111111',
            'status' => 'confirmed',
        ]);
    }

    public function test_each_reminder_is_sent_once_also_across_midnight(): void
    {
        $this->reservation('2026-12-21', '00:20');
        $this->reservation('2026-12-21', '00:20', ['status' => 'cancelled']);
        $this->reservation('2026-12-21', null, ['ticket_number' => 4]);

        foreach (['2026-12-20 00:20:03' => 1, '2026-12-20 00:25:03' => 1, '2026-12-20 12:00:00' => 1, '2026-12-20 21:25:03' => 2, '2026-12-20 23:20:03' => 3, '2026-12-20 23:25:03' => 3] as $now => $sent) {
            $this->at($now);
            SendReservationRemindersJob::dispatchSync();
            $this->assertSame($sent, Notification::where('type', 'reservation_reminder')->count(), $now);
        }
    }

    public function test_missed_reservations_are_closed_without_a_message(): void
    {
        $missed = $this->reservation('2026-12-18', '10:00');
        $recent = $this->reservation('2026-12-19', '10:00');
        $ticket = $this->reservation('2026-12-10', null, ['ticket_number' => 4]);
        $completed = $this->reservation('2026-12-10', '10:00', ['status' => 'completed']);

        $this->at('2026-12-20 01:00:00');
        MarkNoShowReservationsJob::dispatchSync();

        $this->assertSame('no_show', $missed->fresh()->status);
        $this->assertSame('confirmed', $recent->fresh()->status);
        $this->assertSame('confirmed', $ticket->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame(0, Notification::count());
    }
}
