<?php

namespace Tests\Feature;

use App\Models\Complex;
use App\Models\Doctor;
use App\Models\DoctorWeeklySchedule;
use App\Models\User;
use App\Services\ReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DoctorVisibilityAndBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function createUser(): User
    {
        static $phoneSeq = 0;

        return User::create([
            'name' => 'Test User',
            'phone' => '0911000'.str_pad((string) (++$phoneSeq), 4, '0', STR_PAD_LEFT),
            'password' => Hash::make('password'),
        ]);
    }

    public function test_search_includes_active_and_unavailable_but_not_suspended(): void
    {
        $active = Doctor::factory()->create(['status' => 'active', 'name' => 'Active Doc']);
        $unavailable = Doctor::factory()->create(['status' => 'unavailable', 'name' => 'Unavailable Doc']);
        $suspended = Doctor::factory()->create(['status' => 'suspended', 'name' => 'Suspended Doc']);

        $response = $this->getJson('/api/doctors/search?per_page=50');

        $response->assertOk();
        $ids = collect($response->json('doctors'))->pluck('id')->all();

        $this->assertContains($active->id, $ids);
        $this->assertContains($unavailable->id, $ids);
        $this->assertNotContains($suspended->id, $ids);
    }

    public function test_show_returns_can_book_false_for_unavailable_doctor(): void
    {
        $doctor = Doctor::factory()->create(['status' => 'unavailable']);
        $user = $this->createUser();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/doctors/'.$doctor->id);

        $response->assertOk()
            ->assertJsonPath('can_book', false)
            ->assertJsonPath('doctor.status', 'unavailable');
    }

    public function test_unavailable_doctor_cannot_be_booked(): void
    {
        $doctor = Doctor::factory()->create(['status' => 'unavailable']);
        $complex = Complex::factory()->create(['booking_method' => 'slots']);
        $doctor->complexes()->attach($complex->id);

        DoctorWeeklySchedule::create([
            'doctor_id' => $doctor->id,
            'complex_id' => $complex->id,
            'day_of_week' => now()->dayOfWeek,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'is_active' => true,
        ]);

        $user = $this->createUser();
        $service = app(ReservationService::class);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('temporarily unavailable');

        $service->createReservation($user, [
            'doctor_id' => $doctor->id,
            'complex_id' => $complex->id,
            'date' => now()->addDay()->format('Y-m-d'),
            'time' => '10:00',
            'patient_name' => $user->name,
            'patient_phone' => $user->phone,
            'is_for_self' => true,
        ]);
    }

    public function test_suspended_doctor_cannot_be_booked(): void
    {
        $doctor = Doctor::factory()->create(['status' => 'suspended']);
        $complex = Complex::factory()->create(['booking_method' => 'slots']);
        $doctor->complexes()->attach($complex->id);
        $date = now('Africa/Khartoum')->addDay();

        DoctorWeeklySchedule::create([
            'doctor_id' => $doctor->id,
            'complex_id' => $complex->id,
            'day_of_week' => $date->dayOfWeek,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'is_active' => true,
        ]);

        $user = $this->createUser();
        $service = app(ReservationService::class);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('suspended and cannot take reservations');

        $service->createReservation($user, [
            'doctor_id' => $doctor->id,
            'complex_id' => $complex->id,
            'date' => $date->toDateString(),
            'time' => '10:00',
            'patient_name' => $user->name,
            'patient_phone' => $user->phone,
            'is_for_self' => true,
        ]);
    }

    public function test_cannot_book_on_a_scheduled_suspension_date(): void
    {
        $doctor = Doctor::factory()->create(['status' => 'active']);
        $complex = Complex::factory()->create(['booking_method' => 'slots']);
        $doctor->complexes()->attach($complex->id);

        $suspendDay = now('Africa/Khartoum')->addDays(4);
        DoctorWeeklySchedule::create([
            'doctor_id' => $doctor->id,
            'complex_id' => $complex->id,
            'day_of_week' => $suspendDay->dayOfWeek,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'is_active' => true,
        ]);

        app(\App\Services\DoctorStatusService::class)->setDoctorStatus(
            $doctor,
            'suspended',
            $suspendDay->copy()->startOfDay(),
            $suspendDay->copy()->endOfDay(),
            true
        );

        $this->assertSame('active', $doctor->fresh()->status);

        $user = $this->createUser();
        $service = app(ReservationService::class);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('suspended and cannot take reservations');

        $service->createReservation($user, [
            'doctor_id' => $doctor->id,
            'complex_id' => $complex->id,
            'date' => $suspendDay->toDateString(),
            'time' => '10:00',
            'patient_name' => $user->name,
            'patient_phone' => $user->phone,
            'is_for_self' => true,
        ]);
    }
}
