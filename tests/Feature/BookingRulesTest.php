<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Complex;
use App\Models\Doctor;
use App\Models\DoctorStatusHistory;
use App\Models\DoctorTicketConfig;
use App\Models\DoctorWeeklySchedule;
use App\Models\Reservation;
use App\Models\User;
use App\Services\DoctorStatusService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BookingRulesTest extends TestCase
{
    use RefreshDatabase;

    protected Doctor $doctor;
    protected Complex $slots;
    protected Complex $tickets;
    protected AdminUser $admin;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze('2026-12-10 09:00:00');

        $this->doctor = Doctor::factory()->create(['status' => 'active']);
        $this->slots = Complex::factory()->create(['booking_method' => 'slots']);
        $this->tickets = Complex::factory()->create(['booking_method' => 'tickets']);
        $this->doctor->complexes()->attach([$this->slots->id, $this->tickets->id]);
        foreach (range(0, 6) as $day) {
            DoctorWeeklySchedule::create([
                'doctor_id' => $this->doctor->id, 'complex_id' => $this->slots->id, 'day_of_week' => $day,
                'start_time' => '09:00', 'end_time' => '10:00', 'is_active' => true,
            ]);
        }
        DoctorTicketConfig::create([
            'doctor_id' => $this->doctor->id, 'complex_id' => $this->tickets->id,
            'from_ticket' => 1, 'to_ticket' => 5, 'is_active' => true,
        ]);
        $this->admin = AdminUser::create([
            'name' => 'Admin', 'phone' => '0912345678', 'password' => Hash::make('password-123'), 'role' => 'admin', 'permissions' => [],
        ]);
        $this->user = User::create(['name' => 'Patient', 'phone' => '0911111111', 'password' => Hash::make('password')]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function freeze(string $at): void
    {
        Carbon::setTestNow(Carbon::parse($at, DoctorStatusService::TZ));
    }

    protected function as($model): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$model->createToken('t')->plainTextToken);
    }

    protected function booking(Complex $complex, string $date): array
    {
        return [
            'doctor_id' => $this->doctor->id, 'complex_id' => $complex->id, 'date' => $date, 'time' => '09:15',
            'patient_name' => 'Patient', 'patient_phone' => '0911111111', 'is_for_self' => false,
        ];
    }

    protected function suspend(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->admin)->postJson("/api/dashboard/doctors/{$this->doctor->id}/status", $extra + ['status' => 'suspended']);
    }

    public function test_nobody_can_book_today_or_the_past(): void
    {
        foreach ([$this->slots, $this->tickets] as $complex) {
            foreach (['2026-12-10', '2026-12-09'] as $date) {
                $this->as($this->user)->postJson('/api/reservations', $this->booking($complex, $date))
                    ->assertStatus(400)->assertJsonFragment(['message' => 'Same-day reservations are not available. Please choose a date from tomorrow onwards.']);
                $this->as($this->admin)->postJson('/api/dashboard/reservations', $this->booking($complex, $date))->assertStatus(400);
            }
        }
        $this->assertSame(0, Reservation::count());

        $this->as($this->user)->postJson('/api/reservations', $this->booking($this->slots, '2026-12-11'))->assertCreated();
        $this->as($this->admin)->postJson('/api/dashboard/reservations', $this->booking($this->tickets, '2026-12-11'))->assertCreated();
    }

    public function test_today_is_decided_by_khartoum_time(): void
    {
        // 22:30 UTC on the 10th is already 00:30 on the 11th in Khartoum.
        Carbon::setTestNow(Carbon::parse('2026-12-10 22:30:00', 'UTC'));
        $this->as($this->user)->postJson('/api/reservations', $this->booking($this->slots, '2026-12-11'))->assertStatus(400);
        $this->as($this->user)->postJson('/api/reservations', $this->booking($this->slots, '2026-12-12'))->assertCreated();
    }

    public function test_availability_offers_nothing_for_today(): void
    {
        $query = "complex_id={$this->slots->id}&date=2026-12-10";
        $this->as($this->user)->getJson("/api/doctors/{$this->doctor->id}/availability?$query")
            ->assertOk()->assertJson(['availabilities' => [], 'can_book' => false]);
        $this->as($this->admin)->getJson("/api/dashboard/reservations/paused-dates?doctor_id={$this->doctor->id}")
            ->assertOk()->assertJsonPath('dates.0', '2026-12-10');
    }

    public function test_available_dates_matches_the_per_day_endpoint(): void
    {
        foreach (['09:00', '09:15', '09:30', '09:45'] as $time) {
            $this->as($this->user)->postJson('/api/reservations', ['time' => $time] + $this->booking($this->slots, '2026-12-11'))->assertCreated();
        }
        $this->suspend(['from_date' => '2026-12-13', 'to_date' => '2026-12-14'])->assertOk();

        $dates = $this->as($this->user)->getJson("/api/doctors/{$this->doctor->id}/available-dates?complex_id={$this->slots->id}&days=6")
            ->assertOk()->json('dates');
        $this->assertSame(['2026-12-12', '2026-12-15', '2026-12-16'], $dates);

        for ($i = 0; $i < 7; $i++) {
            $day = Carbon::parse('2026-12-10')->addDays($i)->toDateString();
            $free = collect($this->getJson("/api/doctors/{$this->doctor->id}/availability?complex_id={$this->slots->id}&date=$day")->json('availabilities'))
                ->contains('is_booked', false);
            $this->assertSame($free, in_array($day, $dates, true), $day);
        }
    }

    public function test_range_suspends_at_midnight_and_reopens_the_day_after(): void
    {
        $this->suspend(['from_date' => '2026-12-12', 'to_date' => '2026-12-29', 'start_mode' => 'start_of_day'])->assertOk();

        foreach ([
            '2026-12-11 23:59:00' => 'active', '2026-12-12 00:00:00' => 'suspended',
            '2026-12-29 23:59:00' => 'suspended', '2026-12-30 00:00:00' => 'active',
        ] as $at => $expected) {
            $this->freeze($at);
            app(DoctorStatusService::class)->checkAndUpdateStatuses();
            $this->assertSame($expected, $this->doctor->fresh()->status, $at);
        }
    }

    public function test_immediate_start_suspends_now_even_for_a_later_range(): void
    {
        $this->suspend(['from_date' => '2026-12-12', 'to_date' => '2026-12-29', 'start_mode' => 'immediate'])->assertOk();
        $this->assertSame('suspended', $this->doctor->fresh()->status);
        $this->assertSame('2026-12-10', DoctorStatusHistory::first()->from_date->toDateString());
    }

    public function test_range_starting_today_can_start_now_or_at_midnight(): void
    {
        $range = ['from_date' => '2026-12-10', 'to_date' => '2026-12-12'];

        $this->suspend($range + ['start_mode' => 'start_of_day'])->assertOk();
        $this->assertSame('active', $this->doctor->fresh()->status);
        $this->freeze('2026-12-11 00:00:00');
        app(DoctorStatusService::class)->checkAndUpdateStatuses();
        $this->assertSame('suspended', $this->doctor->fresh()->status);

        $this->freeze('2026-12-10 09:00:00');
        $this->doctor->update(['status' => 'active']);
        $this->suspend($range + ['start_mode' => 'immediate'])->assertOk();
        $this->assertSame('suspended', $this->doctor->fresh()->status);

        $this->suspend(['from_date' => '2026-12-10', 'to_date' => '2026-12-10', 'start_mode' => 'start_of_day'])->assertStatus(422);
    }

    public function test_scheduling_a_later_window_keeps_the_current_reopening(): void
    {
        $this->suspend(['from_date' => '2026-12-10', 'to_date' => '2026-12-12'])->assertOk();
        $this->suspend(['from_date' => '2026-12-20', 'to_date' => '2026-12-22'])->assertOk();

        foreach (['2026-12-13' => 'active', '2026-12-20' => 'suspended', '2026-12-23' => 'active'] as $day => $expected) {
            $this->freeze("$day 00:00:00");
            app(DoctorStatusService::class)->checkAndUpdateStatuses();
            $this->assertSame($expected, $this->doctor->fresh()->status, $day);
        }
    }

    public function test_suspension_clears_cached_search_results(): void
    {
        $this->getJson('/api/doctors/search')->assertJsonCount(1, 'doctors');
        $this->suspend(['from_date' => '2026-12-10', 'to_date' => '2026-12-12'])->assertOk();
        $this->getJson('/api/doctors/search')->assertJsonCount(0, 'doctors');
    }
}
