<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Doctor;
use App\Models\DoctorStatusHistory;
use App\Services\DoctorStatusService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DoctorStatusWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function createAdmin(): AdminUser
    {
        static $phoneSeq = 0;

        return AdminUser::create([
            'name' => 'Status Admin',
            'phone' => '0800100'.str_pad((string) (++$phoneSeq), 4, '0', STR_PAD_LEFT),
            'password' => Hash::make('password'),
            'role' => 'admin',
            'permissions' => ['doctors.manage'],
        ]);
    }

    protected function freezeAt(string $datetime): Carbon
    {
        $now = Carbon::parse($datetime, DoctorStatusService::TZ);
        Carbon::setTestNow($now);

        return $now;
    }

    public function test_same_day_unavailable_window_is_accepted_and_applied(): void
    {
        $this->freezeAt('2026-09-16 12:00:00');
        $admin = $this->createAdmin();
        $doctor = Doctor::factory()->create(['status' => 'active']);
        $token = $admin->createToken('test')->plainTextToken;

        $response = $this->postJson('/api/dashboard/doctors/'.$doctor->id.'/status', [
            'status' => 'unavailable',
            'from_date' => '2026-09-16',
            'to_date' => '2026-09-16',
            'is_auto_reactivate' => true,
        ], [
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertOk();
        $this->assertSame('unavailable', $doctor->fresh()->status);
    }

    public function test_period_includes_the_last_day_and_reactivates_the_day_after(): void
    {
        $this->freezeAt('2026-09-16 09:00:00');
        $doctor = Doctor::factory()->create(['status' => 'active']);
        $service = app(DoctorStatusService::class);

        $service->setDoctorStatus(
            $doctor,
            'unavailable',
            Carbon::parse('2026-09-16', DoctorStatusService::TZ),
            Carbon::parse('2026-09-18', DoctorStatusService::TZ),
            true
        );

        $this->assertSame('unavailable', $doctor->fresh()->status);

        $this->freezeAt('2026-09-18 18:00:00');
        $service->checkAndUpdateStatuses();
        $this->assertSame('unavailable', $doctor->fresh()->status);

        $this->freezeAt('2026-09-19 00:05:00');
        $service->checkAndUpdateStatuses();
        $this->assertSame('active', $doctor->fresh()->status);
        $this->assertNotNull(DoctorStatusHistory::first()->processed_at);
    }

    public function test_future_window_does_not_apply_until_from_date(): void
    {
        $this->freezeAt('2026-09-16 12:00:00');
        $doctor = Doctor::factory()->create(['status' => 'active']);
        $service = app(DoctorStatusService::class);

        $service->setDoctorStatus(
            $doctor,
            'suspended',
            Carbon::parse('2026-09-20', DoctorStatusService::TZ),
            Carbon::parse('2026-09-22', DoctorStatusService::TZ),
            true
        );

        $this->assertSame('active', $doctor->fresh()->status);

        $this->freezeAt('2026-09-20 00:10:00');
        $service->checkAndUpdateStatuses();
        $this->assertSame('suspended', $doctor->fresh()->status);
    }
}
