<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Complex;
use App\Models\Doctor;
use App\Models\Major;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_compares_with_the_period_before(): void
    {
        $admin = AdminUser::create(['name' => 'A', 'phone' => '0912345678', 'password' => Hash::make('correct-password'), 'role' => 'admin', 'permissions' => []]);
        $user = User::create(['name' => 'P', 'phone' => '0912000000', 'password' => Hash::make('correct-password')]);
        $complex = Complex::create(['name' => 'C']);
        $doctor = Doctor::create(['name' => 'D', 'status' => 'active']);
        $doctor->majors()->attach(Major::create(['name' => 'M']));

        $book = fn (string $date, ?string $time, string $phone, string $status, ?string $source = null) => Reservation::create([
            'user_id' => $user->id, 'doctor_id' => $doctor->id, 'complex_id' => $complex->id, 'date' => $date, 'time' => $time,
            'ticket_number' => $time ? null : 5, 'patient_name' => 'P', 'patient_phone' => $phone, 'status' => $status, 'created_source' => $source,
        ]);

        // Before the period of 7 days, then the period itself.
        $book('2026-06-01', '09:00', '0911111111', 'completed');
        $book('2026-06-07', '09:15', '0911111111', 'completed');
        $book('2026-06-08', '09:00', '0911111111', 'completed');
        $book('2026-06-09', '09:30', '0922222222', 'cancelled', 'dashboard');
        $book('2026-06-14', null, '0922222222', 'no_show');

        $data = $this->withHeader('Authorization', 'Bearer '.$admin->createToken('t')->plainTextToken)
            ->getJson('/api/dashboard/analytics?start_date=2026-06-08&end_date=2026-06-14')
            ->assertOk()->json();

        $this->assertSame(3, $data['overview']['total_reservations']);
        $this->assertSame(['2026-06-01', '2026-06-07'], [$data['previous']['start_date'], $data['previous']['end_date']]);
        $this->assertSame(2, array_sum(array_column($data['previous']['daily'], 'count')));
        $this->assertSame(['new' => 1, 'returning' => 1], $data['patients']);
        $this->assertSame(['new' => 1, 'returning' => 0], $data['previous']['patients']);
        $this->assertSame([['weekday' => 0, 'hour' => 9, 'count' => 1], ['weekday' => 1, 'hour' => 9, 'count' => 1]], $data['reservations']['by_hour']);
        $this->assertEqualsCanonicalizing([['source' => 'app', 'count' => 2], ['source' => 'dashboard', 'count' => 1]], $data['reservations']['by_source']);
        $this->assertCount(3, $data['reservations']['daily_by_status']);
        $this->assertSame([3, 2, 1, 1], array_map(fn ($key) => $data['doctors']['top_doctors'][0][$key], ['reservations_count', 'previous_count', 'cancelled_count', 'no_show_count']));
        $this->assertSame(2, $data['complexes']['top_complexes'][0]['previous_count']);
        $this->assertSame(['M', 3], [$data['majors'][0]['name'], $data['majors'][0]['count']]);
    }
}
