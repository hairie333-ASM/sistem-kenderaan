<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use App\Services\SmartPayImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

class FuelLogController extends Controller
{
    public function index(Request $request): View
    {
        $query = FuelLog::with(['vehicle', 'driver', 'request']);

        if ($request->filled('vehicle_id')) {
            $query->where('vehicle_id', $request->vehicle_id);
        }

        if ($request->filled('driver_id')) {
            $query->where('driver_id', $request->driver_id);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('log_date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('log_date', '<=', $request->end_date);
        }

        $logs = $query->orderBy('log_date', 'desc')->paginate(15)->withQueryString();

        $vehicles = Vehicle::orderBy('brand')->get();
        $drivers = Driver::orderBy('name')->get();

        $stats = [
            'total_liters' => FuelLog::sum('liters'),
            'total_cost' => FuelLog::sum('total_amount'),
            'total_transactions' => FuelLog::count(),
        ];

        return view('fuel.index', compact('logs', 'vehicles', 'drivers', 'stats'));
    }

    public function create(Request $request): View
    {
        $vehicles = Vehicle::orderBy('brand')->get();
        $drivers = Driver::orderBy('name')->get();

        $selectedRequest = null;
        if ($request->filled('request_id')) {
            $selectedRequest = VehicleRequest::find($request->request_id);
        }

        return view('fuel.create', compact('vehicles', 'drivers', 'selectedRequest'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'vehicle_id' => 'required|exists:vehicles,id',
            'driver_id' => 'nullable|exists:drivers,id',
            'request_id' => 'nullable|exists:vehicle_requests,id',
            'log_date' => 'required|date',
            'log_time' => 'required',
            'station_name' => 'required|string|max:100',
            'fuel_type' => 'required|string|max:50',
            'liters' => 'required|numeric|min:0.1',
            'price_per_liter' => 'nullable|numeric|min:0',
            'total_amount' => 'required|numeric|min:0.01',
            'mileage_at_fill' => 'nullable|integer|min:0',
            'payment_method' => 'required|string|max:50',
            'receipt_number' => 'nullable|string|max:100',
            'receipt_photo' => 'nullable|image|max:5120', // 5MB max
            'remarks' => 'nullable|string',
        ]);

        $receiptPath = null;
        if ($request->hasFile('receipt_photo')) {
            $receiptPath = $request->file('receipt_photo')->store('receipts', 'public');
        }

        $pricePerLiter = $validated['price_per_liter']
            ?? ($validated['liters'] > 0 ? round($validated['total_amount'] / $validated['liters'], 2) : 0);

        $fuelLog = FuelLog::create([
            'vehicle_id' => $validated['vehicle_id'],
            'driver_id' => $validated['driver_id'] ?? null,
            'request_id' => $validated['request_id'] ?? null,
            'log_date' => $validated['log_date'],
            'log_time' => $validated['log_time'],
            'station_name' => $validated['station_name'],
            'fuel_type' => $validated['fuel_type'],
            'liters' => $validated['liters'],
            'price_per_liter' => $pricePerLiter,
            'total_amount' => $validated['total_amount'],
            'mileage_at_fill' => $validated['mileage_at_fill'] ?? null,
            'payment_method' => $validated['payment_method'],
            'receipt_number' => $validated['receipt_number'] ?? null,
            'receipt_photo_path' => $receiptPath,
            'remarks' => $validated['remarks'] ?? null,
        ]);

        $vehicle = Vehicle::find($validated['vehicle_id']);

        AuditLog::record(
            'Rekod Minyak',
            'Bahan Api',
            "Merekod pembelian bahan api {$validated['liters']} L (RM {$validated['total_amount']}) bagi {$vehicle?->plate_number} di {$validated['station_name']} ({$validated['payment_method']})."
        );

        return redirect()->route('fuel.index')->with('success', 'Rekod pembelian minyak dan resit berjaya disimpan.');
    }

    /**
     * Show SmartPay Excel (.xls/.xlsx/.csv) import page.
     */
    public function importSmartPayView(): View
    {
        return view('fuel.import', ['previewRows' => null]);
    }

    /**
     * Download sample PETRONAS SmartPay .xls template matching real SmartPay format.
     */
    public function downloadSmartPaySample(): Response
    {
        $html = <<<'HTML'
<html xmlns:x="urn:schemas-microsoft-com:office:excel">
<head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head>
<body>
<table border="1">
    <tr><th colspan="10">PETRONAS SMARTPAY - VEHICLE ANALYSIS / INVOICE REPORT (CONTOH)</th></tr>
    <tr>
        <th>VEHICLE REGISTRATION NO.</th>
        <th>DATE</th>
        <th>TIME</th>
        <th>TAX INVOICE NO.</th>
        <th>LOCATION</th>
        <th>DRIVER</th>
        <th>ODOMETER</th>
        <th>PRODUCT</th>
        <th>QTY</th>
        <th>PURCHASE AMOUNT (RM)</th>
    </tr>
    <tr>
        <td>VHA4950</td><td>04/11/2026</td><td>17:03:39</td><td>000000000000</td>
        <td>PS R&amp;R SERI KEMBANGAN (U)</td><td>AKADEMI SAINS MALAYSIA</td>
        <td>0000062901</td><td>PRIMAX 95</td><td>44.150</td><td>195.14</td>
    </tr>
    <tr>
        <td>VHA4951</td><td>03/11/2026</td><td>12:37:01</td><td>000000000000</td>
        <td>PSS KL-KARAK Setapak Gombak</td><td>AKADEMI SAINS MALAYSIA</td>
        <td>0000063251</td><td>PRIMAX 95</td><td>28.215</td><td>124.71</td>
    </tr>
    <tr>
        <td>VKX4949</td><td>04/11/2026</td><td>07:26:01</td><td>000000000000</td>
        <td>PSS JLN KUCHING Mukim Batu Kuala Lumpur</td><td>MOHD ZUHAIRI ZAKBAR</td>
        <td>0000068786</td><td>PRIMAX 95</td><td>20.721</td><td>91.59</td>
    </tr>
    <tr>
        <td>VKX9595</td><td>04/11/2026</td><td>07:11:47</td><td>000000000000</td>
        <td>PSS KM2.95 PENCHALA LINK ARAH DAMAN</td><td>MOHD AZMY ABDUL RAHMAN</td>
        <td>0000038571</td><td>PRIMAX 95</td><td>38.370</td><td>169.60</td>
    </tr>
    <tr>
        <td>W4949M</td><td>23/11/2026</td><td>08:21:54</td><td>000000000000</td>
        <td>PSS KM2.95 PENCHALA LINK ARAH DAMAN</td><td>AKADEMI SAINS MALAYSIA</td>
        <td>0000298754</td><td>PRIMAX 95</td><td>46.885</td><td>174.41</td>
    </tr>
    <tr>
        <td>WNV2434</td><td>04/11/2026</td><td>15:37:42</td><td>000000000000</td>
        <td>PS R&amp;R SERI KEMBANGAN (S)</td><td>ASM - WNV2434</td>
        <td>0000011331</td><td>PRIMAX 95</td><td>39.904</td><td>176.38</td>
    </tr>
</table>
</body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="contoh-smartpay-petronas.xls"',
        ]);
    }

    /**
     * Parse and preview SmartPay Excel/CSV transactions before importing.
     */
    public function importSmartPayPreview(Request $request, SmartPayImportService $importer): View|RedirectResponse
    {
        $request->validate([
            'smartpay_file' => 'required|file|max:5120',
        ]);

        $file = $request->file('smartpay_file');
        $ext = strtolower($file->getClientOriginalExtension());

        if (! in_array($ext, ['xls', 'xlsx', 'csv', 'txt'], true)) {
            return redirect()->route('fuel.import')->withErrors([
                'smartpay_file' => 'Format fail tidak disokong. Sila muat naik fail berformat .xls, .xlsx, .csv, atau .txt.',
            ]);
        }

        $previewRows = $importer->parseFile($file);

        if (empty($previewRows)) {
            return redirect()->route('fuel.import')->withErrors([
                'smartpay_file' => 'Tiada transaksi SmartPay yang sah ditemui dalam fail yang dimuat naik. Sila pastikan format fail daripada portal SmartPay Petronas mengandungi lajur Tarikh, No. Kenderaan, Liter (Qty) dan Jumlah (RM).',
            ]);
        }

        $importableRows = array_values(array_filter($previewRows, fn ($r) => $r['can_import']));
        $importToken = Str::random(32);
        Cache::put("smartpay_import_{$importToken}", $importableRows, now()->addMinutes(30));

        return view('fuel.import', compact('previewRows', 'importToken'));
    }

    /**
     * Persist confirmed SmartPay fuel log rows to the database.
     */
    public function importSmartPayProcess(Request $request): RedirectResponse
    {
        $importToken = (string) $request->input('import_token', '');
        $rows = $importToken !== '' ? Cache::pull("smartpay_import_{$importToken}", []) : [];

        if (empty($rows)) {
            return redirect()->route('fuel.import')->with('error', 'Tiada rekod SmartPay untuk diimport atau sesi pratonton telah tamat.');
        }

        $imported = 0;
        foreach ($rows as $row) {
            $liters = (float) ($row['liters'] ?? 0);
            $amount = (float) ($row['total_amount'] ?? 0);
            if (empty($row['vehicle_id']) || $liters <= 0 || $amount <= 0) {
                continue;
            }

            // Guard against race-condition duplicates
            $exists = FuelLog::where('vehicle_id', $row['vehicle_id'])
                ->whereDate('log_date', $row['log_date'])
                ->where('total_amount', $amount)
                ->where('liters', $liters)
                ->exists();

            if ($exists) {
                continue;
            }

            FuelLog::create([
                'vehicle_id' => $row['vehicle_id'],
                'driver_id' => $row['driver_id'] ?? null,
                'log_date' => $row['log_date'],
                'log_time' => $row['log_time'] ?? '00:00',
                'station_name' => $row['station_name'] ?? 'Stesen PETRONAS SmartPay',
                'fuel_type' => $row['fuel_type'] ?? 'RON95',
                'liters' => $liters,
                'price_per_liter' => round($amount / $liters, 2),
                'total_amount' => $amount,
                'mileage_at_fill' => $row['mileage_at_fill'] ?? null,
                'payment_method' => 'Kad Inden',
                'receipt_number' => $row['receipt_number'] ?? null,
                'remarks' => 'Diimport daripada penyata PETRONAS SmartPay',
            ]);
            $imported++;
        }

        AuditLog::record(
            'Import SmartPay',
            'Bahan Api',
            "Mengimport {$imported} rekod pengisian minyak daripada dokumen PETRONAS SmartPay."
        );

        return redirect()->route('fuel.index')->with('success', "Berjaya mengimport {$imported} rekod pengisian minyak daripada SmartPay Petronas.");
    }
}
