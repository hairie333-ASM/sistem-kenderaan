@extends('layouts.app')

@section('title', 'Import Rekod SmartPay Petronas')

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    <div>
        <a href="{{ route('fuel.index') }}" class="text-xs font-bold text-asm-600 hover:text-asm-800 flex items-center mb-1">
            <i class="fa-solid fa-arrow-left mr-1"></i> Kembali ke Log Minyak
        </a>
        <h1 class="text-2xl font-black tracking-tight text-slate-900">
            IMPORT REKOD PETRONAS SMARTPAY (EXCEL)
        </h1>
        <p class="text-xs text-slate-500">
            Muat naik dokumen rekod pengisian minyak yang dimuat turun daripada portal SmartPay Petronas (.xls, .xlsx, atau .csv) untuk bacaan automatik ke dalam sistem.
        </p>
    </div>

    @if($errors->any())
        <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-start gap-2">
            <i class="fa-solid fa-circle-exclamation text-rose-600 mt-0.5"></i>
            <div>{{ $errors->first() }}</div>
        </div>
    @endif

    <!-- Upload Form -->
    <form method="POST" action="{{ route('fuel.import.preview') }}" enctype="multipart/form-data" class="bg-white rounded-3xl border border-slate-200 shadow-sm p-6 space-y-4 text-xs">
        @csrf
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-center">
            <div class="md:col-span-2 space-y-2">
                <label class="block font-bold text-slate-700 uppercase">Pilih Fail Excel / CSV SmartPay <span class="text-rose-500">*</span></label>
                <input type="file" name="smartpay_file" accept=".xls,.xlsx,.csv,.txt" required
                    class="block w-full text-xs text-slate-600 file:mr-4 file:py-2.5 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-emerald-600 file:text-white hover:file:bg-emerald-700 border border-slate-300 rounded-xl p-1.5">
                <div class="text-[11px] text-slate-500">
                    Menyokong format <strong>.xls</strong>, <strong>.xlsx</strong>, dan <strong>.csv</strong> (Maksimum 5MB). Sistem memadankan no. pendaftaran kenderaan secara automatik dan mengelakkan rekod pendua.
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2 md:justify-end">
                <a href="{{ route('fuel.import.sample') }}" class="w-full md:w-auto px-4 py-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold shadow-sm transition flex items-center justify-center gap-2">
                    <i class="fa-solid fa-download text-emerald-600"></i> Muat Turun Contoh (.xls)
                </a>
                <button type="submit" class="w-full md:w-auto px-5 py-3 rounded-xl bg-asm-950 hover:bg-asm-900 text-white font-black shadow transition flex items-center justify-center gap-2">
                    <i class="fa-solid fa-magnifying-glass"></i> Semak & Pratonton Data
                </button>
            </div>
        </div>
    </form>

    @if(isset($previewRows) && is_array($previewRows))
        @php
            $readyCount = collect($previewRows)->where('can_import', true)->count();
            $duplicateCount = collect($previewRows)->where('is_duplicate', true)->count();
            $unmatchedCount = collect($previewRows)->whereNull('vehicle_id')->count();
        @endphp

        <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden space-y-4">
            <div class="p-5 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
                <div class="space-y-1">
                    <h2 class="text-sm font-black uppercase text-slate-900">Pratonton Transaksi SmartPay ({{ count($previewRows) }} Baris Dikesan)</h2>
                    <div class="flex flex-wrap gap-2 text-[11px] font-bold">
                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800">{{ $readyCount }} Sedia Diimport</span>
                        <span class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800">{{ $duplicateCount }} Pendua (Dilangkau)</span>
                        <span class="px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-800">{{ $unmatchedCount }} Kenderaan Tiada Dalam Sistem</span>
                    </div>
                </div>

                @if($readyCount > 0)
                    <form method="POST" action="{{ route('fuel.import.process') }}">
                        @csrf
                        <input type="hidden" name="import_token" value="{{ $importToken ?? '' }}">
                        <button type="submit" class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs shadow-md transition flex items-center gap-2">
                            <i class="fa-solid fa-cloud-arrow-up"></i> Sahkan & Import {{ $readyCount }} Rekod
                        </button>
                    </form>
                @endif
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs divide-y divide-slate-200">
                    <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px]">
                        <tr>
                            <th class="p-3">Tarikh & Masa</th>
                            <th class="p-3">No. Kenderaan</th>
                            <th class="p-3">Lokasi Stesen</th>
                            <th class="p-3">Jenis & Liter</th>
                            <th class="p-3">Jumlah (RM)</th>
                            <th class="p-3">Odometer</th>
                            <th class="p-3">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($previewRows as $row)
                            <tr class="{{ $row['can_import'] ? 'bg-white' : 'bg-slate-50 opacity-75' }}">
                                <td class="p-3 whitespace-nowrap">
                                    <div class="font-bold text-slate-900">{{ \Carbon\Carbon::parse($row['log_date'])->format('d/m/Y') }}</div>
                                    <div class="text-[10px] text-slate-400">{{ $row['log_time'] }}</div>
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    <div class="font-mono font-bold text-slate-900">{{ $row['plate_number'] }}</div>
                                    @if($row['vehicle_label'])
                                        <div class="text-[10px] text-emerald-700">{{ $row['vehicle_label'] }}</div>
                                    @endif
                                </td>
                                <td class="p-3">
                                    <div class="font-semibold text-slate-800">{{ $row['station_name'] }}</div>
                                    @if($row['driver_name'])
                                        <div class="text-[10px] text-slate-400">{{ $row['driver_name'] }}</div>
                                    @endif
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    <span class="font-bold">{{ $row['liters'] }} L</span>
                                    <span class="text-slate-500 text-[10px]">({{ $row['fuel_type'] }})</span>
                                </td>
                                <td class="p-3 whitespace-nowrap font-mono font-black text-slate-900">
                                    RM {{ number_format($row['total_amount'], 2) }}
                                </td>
                                <td class="p-3 whitespace-nowrap font-mono text-slate-600">
                                    {{ $row['mileage_at_fill'] ? number_format($row['mileage_at_fill']) . ' KM' : '-' }}
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    @if($row['can_import'])
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">Sedia Diimport</span>
                                    @elseif($row['is_duplicate'])
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800">Pendua</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800">Kenderaan Tiada</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection
