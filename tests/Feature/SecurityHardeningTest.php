<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Notification;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_are_present_on_responses(): void
    {
        $response = $this->get(route('login'));

        $response->assertStatus(200);
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
    }

    public function test_inactive_user_cannot_login_with_password(): void
    {
        User::create([
            'name' => 'Inactive Staff',
            'email' => 'inactive@akademisains.gov.my',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'pemohon',
            'is_active' => false,
        ]);

        $response = $this->post(route('login.post'), [
            'email' => 'inactive@akademisains.gov.my',
            'password' => 'SecretPass123!',
        ]);

        $response->assertSessionHasErrors(['email']);
        $this->assertFalse(Auth::check());
    }

    public function test_login_rate_limiting_blocks_after_five_failed_attempts(): void
    {
        User::create([
            'name' => 'Valid Staff',
            'email' => 'staff@akademisains.gov.my',
            'password' => Hash::make('CorrectPass123!'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.post'), [
                'email' => 'staff@akademisains.gov.my',
                'password' => 'WrongPassword',
            ]);
        }

        $response = $this->post(route('login.post'), [
            'email' => 'staff@akademisains.gov.my',
            'password' => 'CorrectPass123!',
        ]);

        $response->assertSessionHasErrors(['email']);
        $this->assertFalse(Auth::check());
    }

    public function test_applicant_cannot_view_or_print_another_applicants_request(): void
    {
        $applicantA = User::create([
            'name' => 'Pemohon A',
            'email' => 'pemohon.a@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        $applicantB = User::create([
            'name' => 'Pemohon B',
            'email' => 'pemohon.b@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        $requestB = VehicleRequest::create([
            'request_number' => 'UPF-2026-9999',
            'user_id' => $applicantB->id,
            'applicant_name' => $applicantB->name,
            'applicant_position' => 'Pegawai',
            'applicant_phone' => '012-0000000',
            'applicant_email' => $applicantB->email,
            'start_date' => now()->addDays(2)->format('Y-m-d'),
            'start_time' => '09:00',
            'end_date' => now()->addDays(2)->format('Y-m-d'),
            'end_time' => '17:00',
            'origin' => 'ASM',
            'destination' => 'Putrajaya',
            'purpose' => 'Mesyuarat Sulit',
            'status' => 'submitted',
        ]);

        $this->actingAs($applicantA)
            ->get(route('requests.show', $requestB->id))
            ->assertStatus(403);

        $this->actingAs($applicantA)
            ->get(route('requests.print', $requestB->id))
            ->assertStatus(403);

        $this->actingAs($applicantB)
            ->get(route('requests.show', $requestB->id))
            ->assertStatus(200);
    }

    public function test_applicant_cannot_access_driver_or_handover_operations(): void
    {
        $applicant = User::create([
            'name' => 'Pemohon Biasa',
            'email' => 'pemohon.biasa@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        $driver = Driver::create([
            'driver_code' => 'DRV-99',
            'name' => 'Pemandu Ujian',
            'phone' => '012-9999999',
            'status' => 'Available',
        ]);

        $vehicleRequest = VehicleRequest::create([
            'request_number' => 'UPF-2026-9998',
            'user_id' => $applicant->id,
            'applicant_name' => $applicant->name,
            'applicant_position' => 'Pegawai',
            'applicant_phone' => '012-0000001',
            'applicant_email' => $applicant->email,
            'start_date' => now()->addDays(2)->format('Y-m-d'),
            'start_time' => '09:00',
            'end_date' => now()->addDays(2)->format('Y-m-d'),
            'end_time' => '17:00',
            'origin' => 'ASM',
            'destination' => 'KL',
            'purpose' => 'Urusan Rasmi',
            'assigned_driver_id' => $driver->id,
            'status' => 'assigned',
        ]);

        $this->actingAs($applicant)
            ->post(route('driver.tasks.accept', $vehicleRequest->id))
            ->assertStatus(403);

        $this->actingAs($applicant)
            ->get(route('handovers.create', $vehicleRequest->id))
            ->assertStatus(403);
    }

    public function test_notification_redirect_blocks_external_open_redirect(): void
    {
        $user = User::create([
            'name' => 'User Notif',
            'email' => 'notif@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        $notification = Notification::create([
            'user_id' => $user->id,
            'title' => 'Ujian Keselamatan',
            'message' => 'Pautan luar tidak sah',
            'type' => 'info',
            'link' => 'https://evil.example.com/phishing',
        ]);

        $response = $this->actingAs($user)
            ->get(route('notifications.read', $notification->id));

        $response->assertRedirect();
        $this->assertStringNotContainsString('evil.example.com', (string) $response->headers->get('Location'));
    }
}
