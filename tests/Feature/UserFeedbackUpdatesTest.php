<?php

namespace Tests\Feature;

use App\Models\FuelLog;
use App\Models\Notification;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserFeedbackUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pemohon_dashboard_and_navbar_show_yellow_notification_highlight(): void
    {
        $pemohon = User::create([
            'name' => 'Kamal bin Ariffin',
            'email' => 'kamal@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        Notification::create([
            'user_id' => $pemohon->id,
            'title' => 'Permohonan Diluluskan & Pemandu Ditetapkan',
            'message' => 'Permohonan anda telah disahkan oleh UPF (Pandu Sendiri).',
            'type' => 'success',
            'link' => '/permohonan/1',
            'is_read' => false,
        ]);

        $response = $this->actingAs($pemohon)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee('Notifikasi Maklum Balas UPF (1 Baharu)');
        $response->assertSee('Permohonan Diluluskan &amp; Pemandu Ditetapkan', false);
        $response->assertSee('bg-amber-400 text-slate-950 animate-pulse');
    }

    public function test_self_drive_pemohon_can_fill_bahagian_d_directly(): void
    {
        $pemohon = User::create([
            'name' => 'Kamal bin Ariffin',
            'email' => 'kamal@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'pemohon',
            'is_active' => true,
        ]);

        $vehicle = Vehicle::create([
            'vehicle_code' => 'VEH-001',
            'plate_number' => 'VHA 4950',
            'brand' => 'Honda',
            'model' => 'Accord',
            'type' => 'Sedan',
            'year' => 2024,
            'status' => 'Assigned',
            'current_mileage' => 31275,
        ]);

        $req = VehicleRequest::create([
            'request_number' => 'UPF-2026-0101',
            'user_id' => $pemohon->id,
            'applicant_name' => $pemohon->name,
            'applicant_position' => 'Pengurus Program',
            'applicant_phone' => '017-6655441',
            'applicant_email' => $pemohon->email,
            'start_date' => now()->format('Y-m-d'),
            'start_time' => '09:00',
            'end_date' => now()->format('Y-m-d'),
            'end_time' => '17:00',
            'origin' => 'ASM',
            'destination' => 'MOSTI Putrajaya',
            'purpose' => 'Mesyuarat',
            'need_driver' => false,
            'assigned_vehicle_id' => $vehicle->id,
            'status' => 'assigned',
        ]);

        // Show page displays Bahagian D return button for self-drive applicant
        $showResponse = $this->actingAs($pemohon)->get(route('requests.show', $req->id));
        $showResponse->assertStatus(200);
        $showResponse->assertSee('Rekod Pemulangan (Bahagian D)');

        // Applicant can open Bahagian D directly without prior handover record
        $returnForm = $this->actingAs($pemohon)->get(route('handovers.return.create', $req->id));
        $returnForm->assertStatus(200);
        $returnForm->assertSee('REKOD PEMULANGAN KENDERAAN (PULANG)');

        // Applicant submits Bahagian D
        $submit = $this->actingAs($pemohon)->post(route('handovers.return.store', $req->id), [
            'returned_by_name' => $pemohon->name,
            'return_date' => now()->format('Y-m-d'),
            'return_time' => '16:30',
            'return_mileage' => 31358,
            'fuel_level' => '3/4',
            'has_damage_incident' => true,
            'incident_description' => 'Geseran kecil pada bumper hadapan',
            'condition_notes' => 'Dipulangkan di parkir ASM',
        ]);

        $submit->assertRedirect(route('incidents.create', ['request_id' => $req->id, 'vehicle_id' => $vehicle->id]));
        $this->actingAs($pemohon)->get(route('incidents.create', ['request_id' => $req->id, 'vehicle_id' => $vehicle->id]))->assertStatus(200);
        $this->assertDatabaseHas('vehicle_returns', [
            'request_id' => $req->id,
            'returned_by_name' => $pemohon->name,
            'return_mileage' => 31358,
            'has_damage_incident' => 1,
        ]);
    }

    public function test_fuel_log_form_and_store_work_without_price_per_liter(): void
    {
        $upf = User::create([
            'name' => 'Aizat bin Ahmad',
            'email' => 'upf@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'upf',
            'is_active' => true,
        ]);

        $vehicle = Vehicle::create([
            'vehicle_code' => 'VEH-002',
            'plate_number' => 'VHA 4951',
            'brand' => 'Nissan',
            'model' => 'Almera',
            'type' => 'Sedan',
            'year' => 2024,
            'status' => 'Available',
            'current_mileage' => 45000,
        ]);

        $createPage = $this->actingAs($upf)->get(route('fuel.create'));
        $createPage->assertStatus(200);
        $createPage->assertDontSee('Harga Seliter (RM)');
        $createPage->assertSee('Harga / Jumlah Pengisian (RM)');

        $store = $this->actingAs($upf)->post(route('fuel.store'), [
            'vehicle_id' => $vehicle->id,
            'log_date' => '2026-12-24',
            'log_time' => '09:11',
            'station_name' => 'Petronas Presint 9 Putrajaya',
            'fuel_type' => 'RON95',
            'liters' => 35,
            'total_amount' => 71.75,
            'payment_method' => 'Kad Inden',
        ]);

        $store->assertRedirect(route('fuel.index'));
        $this->assertDatabaseHas('fuel_logs', [
            'vehicle_id' => $vehicle->id,
            'liters' => 35,
            'total_amount' => 71.75,
        ]);
    }

    public function test_smartpay_xls_html_import_parses_and_saves_fuel_logs(): void
    {
        $upf = User::create([
            'name' => 'Aizat bin Ahmad',
            'email' => 'upf@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'upf',
            'is_active' => true,
        ]);

        $vehicle = Vehicle::create([
            'vehicle_code' => 'VEH-001',
            'plate_number' => 'VHA 4950',
            'brand' => 'Honda',
            'model' => 'Accord',
            'type' => 'Sedan',
            'year' => 2024,
            'status' => 'Available',
            'current_mileage' => 62000,
        ]);

        $xlsHtml = <<<'HTML'
<table>
    <tr><td colspan="9">Vehicle Registration No. : VHA4950</td></tr>
    <tr>
        <th>DATE</th><th>TIME</th><th>TAX INVOICE NO.</th><th>LOCATION</th>
        <th>DRIVER</th><th>ODOMETER</th><th>PRODUCT</th><th>QTY</th><th>PURCHASE AMOUNT (RM)</th>
    </tr>
    <tr>
        <td>04/11/2026</td><td>17:03:39</td><td>INV-001</td><td>PS R&amp;R SERI KEMBANGAN (U)</td>
        <td>AKADEMI SAINS MALAYSIA</td><td>0000062901</td><td>PRIMAX 95</td><td>44.150</td><td>195.14</td>
    </tr>
    <tr>
        <td>20/11/2026</td><td>17:27:44</td><td>INV-002</td><td>PSS SKVE Puchong (SKVE)</td>
        <td>AKADEMI SAINS MALAYSIA</td><td>0000063167</td><td>PRIMAX 95</td><td>42.522</td><td>158.18</td>
    </tr>
</table>
HTML;

        $file = UploadedFile::fake()->createWithContent('smartpay_nov2026.xls', $xlsHtml);

        $preview = $this->actingAs($upf)->post(route('fuel.import.preview'), [
            'smartpay_file' => $file,
        ]);

        $preview->assertStatus(200);
        $preview->assertSee('PS R&amp;R SERI KEMBANGAN (U)', false);
        $preview->assertSee('195.14');
        $preview->assertSee('Sedia Diimport');

        preg_match('/name="import_token" value="([^"]+)"/', $preview->getContent(), $m);
        $importToken = $m[1] ?? '';
        $this->assertNotEmpty($importToken);

        $process = $this->actingAs($upf)->post(route('fuel.import.process'), [
            'import_token' => $importToken,
        ]);
        $process->assertRedirect(route('fuel.index'));

        $this->assertSame(2, FuelLog::where('vehicle_id', $vehicle->id)->count());
        $this->assertDatabaseHas('fuel_logs', [
            'vehicle_id' => $vehicle->id,
            'station_name' => 'PS R&R SERI KEMBANGAN (U)',
            'liters' => 44.15,
            'total_amount' => 195.14,
            'mileage_at_fill' => 62901,
            'payment_method' => 'Kad Inden',
        ]);
    }

    public function test_smartpay_sample_xls_download_works(): void
    {
        $upf = User::create([
            'name' => 'Aizat bin Ahmad',
            'email' => 'upf@akademisains.gov.my',
            'password' => Hash::make('password123'),
            'role' => 'upf',
            'is_active' => true,
        ]);

        $response = $this->actingAs($upf)->get(route('fuel.import.sample'));

        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename="contoh-smartpay-petronas.xls"');
        $response->assertSee('VHA4950');
        $response->assertSee('PRIMAX 95');
    }
}
