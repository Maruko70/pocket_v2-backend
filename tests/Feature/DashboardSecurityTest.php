<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AdminUser;
use App\Models\Doctor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DashboardSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function admin(string $phone, string $role, array $permissions = []): AdminUser
    {
        return AdminUser::create([
            'name' => 'A', 'phone' => $phone, 'password' => Hash::make('correct-password'), 'role' => $role, 'permissions' => $permissions,
        ]);
    }

    protected function as(AdminUser $admin): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$admin->createToken('t')->plainTextToken);
    }

    public function test_login_is_rate_limited(): void
    {
        $this->admin('0912345678', 'admin');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/dashboard/auth/login', ['phone' => '0912345678', 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->postJson('/api/dashboard/auth/login', ['phone' => '0912345678', 'password' => 'correct-password'])->assertStatus(429);
    }

    public function test_sessions_expire(): void
    {
        $this->admin('0912345678', 'admin');
        $token = $this->postJson('/api/dashboard/auth/login', ['phone' => '0912345678', 'password' => 'correct-password'])->assertOk()->json('token');
        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/dashboard/auth/user')->assertOk();
        $this->travel(13)->hours();
        $this->getJson('/api/dashboard/auth/user')->assertUnauthorized();
    }

    public function test_old_tokens_without_expiry_are_rejected(): void
    {
        $this->as($this->admin('0912345678', 'admin'));
        $this->travel(13)->hours();
        $this->getJson('/api/dashboard/auth/user')->assertUnauthorized();
    }

    public function test_manager_cannot_escalate(): void
    {
        $full = $this->admin('0912345678', 'admin');
        $manager = $this->admin('0912345679', 'manager', ['admins.manage']);

        $this->as($manager)->putJson("/api/dashboard/admins/{$manager->id}", ['role' => 'admin'])->assertForbidden();
        $this->as($manager)->putJson("/api/dashboard/admins/{$manager->id}", ['permissions' => ['admins.manage', 'users.view']])->assertForbidden();
        $this->as($manager)->putJson("/api/dashboard/admins/{$full->id}", ['password' => 'new-password-1'])->assertForbidden();
        $this->as($manager)->deleteJson("/api/dashboard/admins/{$full->id}")->assertForbidden();
        $this->as($manager)->putJson("/api/dashboard/admins/{$manager->id}", ['name' => 'Renamed'])->assertOk();
    }

    public function test_activity_log_has_one_entry_without_passwords(): void
    {
        $doctor = Doctor::factory()->create();
        $this->as($this->admin('0912345678', 'admin'))->postJson("/api/dashboard/doctors/{$doctor->id}/account", [
            'account_phone' => '0911111111', 'account_password' => 'plain-secret', 'phone' => '0911111111', 'password' => 'plain-secret',
        ]);
        $this->assertSame(1, ActivityLog::count());
        $this->assertStringNotContainsString('plain-secret', ActivityLog::first()->toJson());
    }

    public function test_signed_out_request_gets_json_401_without_accept_header(): void
    {
        $this->get('/api/majors')->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_page_size_is_capped(): void
    {
        $this->getJson('/api/doctors/search?per_page=100000')->assertOk()->assertJsonPath('pagination.per_page', 200)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
