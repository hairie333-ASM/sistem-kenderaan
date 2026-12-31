<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\FuelLog;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;

class SmartPayImportService
{
    /**
     * Parse an uploaded PETRONAS SmartPay (.xls, .xlsx, .csv) file into normalized fuel log rows.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseFile(UploadedFile $file): array
    {
        $rawRows = $this->extractRawRows($file);

        return $this->normalizeSmartPayRows($rawRows);
    }

    /**
     * Extract 2D array of string cells from .csv, .xls (HTML/XML/TSV), or .xlsx.
     *
     * @return array<int, array<int, string>>
     */
    protected function extractRawRows(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $ext = strtolower($file->getClientOriginalExtension());
        $content = (string) file_get_contents($path);

        if ($ext === 'xlsx') {
            $rows = $this->parseXlsx($path);
            if (! empty($rows)) {
                return $rows;
            }
        }

        // HTML-table .xls (common in Malaysian enterprise portals including SmartPay)
        if (stripos($content, '<table') !== false || stripos($content, '<tr') !== false) {
            $rows = $this->parseHtmlTable($content);
            if (! empty($rows)) {
                return $rows;
            }
        }

        // XML SpreadsheetML 2003 (.xls)
        if (stripos($content, '<Workbook') !== false || stripos($content, '<Row') !== false) {
            $rows = $this->parseSpreadsheetMl($content);
            if (! empty($rows)) {
                return $rows;
            }
        }

        // Fallback: CSV / TSV text
        return $this->parseDelimitedText($path);
    }

    /**
     * Parse .xlsx using native PHP ZipArchive + SimpleXML.
     *
     * @return array<int, array<int, string>>
     */
    protected function parseXlsx(string $path): array
    {
        if (! class_exists(\ZipArchive::class)) {
            return [];
        }

        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        $sharedStrings = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $xml = @simplexml_load_string($ssXml);
            if ($xml !== false) {
                foreach ($xml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $text = '';
                        foreach ($si->r as $r) {
                            $text .= (string) $r->t;
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        if ($sheetXml === false) {
            return [];
        }

        $xml = @simplexml_load_string($sheetXml);
        if ($xml === false || ! isset($xml->sheetData->row)) {
            return [];
        }

        $rows = [];
        foreach ($xml->sheetData->row as $row) {
            $rowCells = [];
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                $colIndex = $this->columnRefToIndex($ref);
                $type = (string) $cell['t'];
                $val = (string) $cell->v;

                if ($type === 's' && isset($sharedStrings[(int) $val])) {
                    $val = $sharedStrings[(int) $val];
                } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                    $val = (string) $cell->is->t;
                }

                while (count($rowCells) < $colIndex) {
                    $rowCells[] = '';
                }
                $rowCells[$colIndex] = trim($val);
            }
            if (array_filter($rowCells, fn ($v) => $v !== '')) {
                $rows[] = $rowCells;
            }
        }

        return $rows;
    }

    /**
     * Parse HTML-based .xls export.
     *
     * @return array<int, array<int, string>>
     */
    protected function parseHtmlTable(string $html): array
    {
        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $rows = [];

        foreach ($xpath->query('//tr') as $tr) {
            $cells = [];
            foreach ($xpath->query('./th|./td', $tr) as $td) {
                $cells[] = trim(preg_replace('/\s+/', ' ', $td->textContent));
            }
            if (array_filter($cells, fn ($v) => $v !== '')) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    /**
     * Parse XML SpreadsheetML (.xls) export.
     *
     * @return array<int, array<int, string>>
     */
    protected function parseSpreadsheetMl(string $xmlContent): array
    {
        libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($xmlContent);
        libxml_clear_errors();

        if ($xml === false) {
            return [];
        }

        $xml->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
        $rowNodes = $xml->xpath('//ss:Row') ?: $xml->xpath('//Row');

        $rows = [];
        foreach ($rowNodes ?: [] as $rowNode) {
            $cells = [];
            $cellNodes = $rowNode->xpath('./ss:Cell') ?: $rowNode->xpath('./Cell');
            foreach ($cellNodes ?: [] as $cell) {
                $cells[] = trim((string) $cell->Data ?: trim((string) $cell));
            }
            if (array_filter($cells, fn ($v) => $v !== '')) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    /**
     * Parse CSV or TSV text file.
     *
     * @return array<int, array<int, string>>
     */
    protected function parseDelimitedText(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return [];
        }

        $firstLine = fgets($handle) ?: '';
        rewind($handle);

        $delimiter = ',';
        if (substr_count($firstLine, "\t") > substr_count($firstLine, ',')) {
            $delimiter = "\t";
        } elseif (substr_count($firstLine, ';') > substr_count($firstLine, ',')) {
            $delimiter = ';';
        }

        $rows = [];
        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            $cleaned = array_map(fn ($v) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $v)), $data);
            if (array_filter($cleaned, fn ($v) => $v !== '')) {
                $rows[] = $cleaned;
            }
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Normalize raw extracted rows into structured fuel log preview items.
     *
     * @param  array<int, array<int, string>>  $rawRows
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeSmartPayRows(array $rawRows): array
    {
        $vehiclesByPlate = Vehicle::all()->keyBy(fn (Vehicle $v) => $this->normalizePlate($v->plate_number));
        $drivers = Driver::all();

        $colMap = null;
        $currentVehiclePlate = null;
        $parsed = [];

        foreach ($rawRows as $row) {
            $rowText = implode(' ', $row);

            // Detect grouped SmartPay section header: "Vehicle Registration No. : VHA4950"
            if (preg_match('/Vehicle\s*(?:Registration\s*)?No\.?\s*[:\-]?\s*([A-Z0-9\s]{3,12})/i', $rowText, $m)) {
                $candidate = $this->normalizePlate($m[1]);
                if ($candidate !== '' && strlen($candidate) >= 4) {
                    $currentVehiclePlate = $candidate;
                }
            }

            // Detect header row to build dynamic column index map
            $detectedMap = $this->detectHeaderColumns($row);
            if ($detectedMap !== null) {
                $colMap = $detectedMap;

                continue;
            }

            // Skip summary/total rows
            if (preg_match('/^\s*(Total|Year-To-Date|Current|Grand Total|Sub\s*Total)/i', $rowText)) {
                continue;
            }

            $item = $this->extractTransactionFromRow($row, $colMap, $currentVehiclePlate);
            if ($item === null) {
                continue;
            }

            $normalizedPlate = $this->normalizePlate($item['plate_number']);
            /** @var Vehicle|null $vehicle */
            $vehicle = $vehiclesByPlate->get($normalizedPlate);

            $driverId = null;
            if (! empty($item['driver_name'])) {
                $driverLower = strtolower($item['driver_name']);
                $matchedDriver = $drivers->first(function (Driver $d) use ($driverLower) {
                    $dLower = strtolower($d->name);

                    return str_contains($driverLower, $dLower) || str_contains($dLower, $driverLower);
                });
                $driverId = $matchedDriver?->id;
            }

            $isDuplicate = false;
            if ($vehicle) {
                $isDuplicate = FuelLog::where('vehicle_id', $vehicle->id)
                    ->whereDate('log_date', $item['log_date'])
                    ->where('total_amount', $item['total_amount'])
                    ->where('liters', $item['liters'])
                    ->exists();
            }

            $parsed[] = [
                'plate_number' => $item['plate_number'],
                'vehicle_id' => $vehicle?->id,
                'vehicle_label' => $vehicle ? "{$vehicle->plate_number} ({$vehicle->brand} {$vehicle->model})" : null,
                'driver_id' => $driverId,
                'driver_name' => $item['driver_name'],
                'log_date' => $item['log_date'],
                'log_time' => $item['log_time'],
                'station_name' => $item['station_name'],
                'fuel_type' => $item['fuel_type'],
                'liters' => $item['liters'],
                'total_amount' => $item['total_amount'],
                'mileage_at_fill' => $item['mileage_at_fill'],
                'receipt_number' => $item['receipt_number'],
                'is_duplicate' => $isDuplicate,
                'can_import' => $vehicle !== null && ! $isDuplicate,
                'status_label' => $vehicle === null
                    ? 'Kenderaan Tidak Ditemui'
                    : ($isDuplicate ? 'Pendua (Sudah Direkod)' : 'Sedia Diimport'),
            ];
        }

        return $parsed;
    }

    /**
     * Detect SmartPay / Excel column headers.
     *
     * @param  array<int, string>  $row
     * @return array<string, int>|null
     */
    protected function detectHeaderColumns(array $row): ?array
    {
        $map = [];
        foreach ($row as $idx => $cell) {
            $h = strtolower(trim($cell));
            if ($h === '') {
                continue;
            }
            if (str_contains($h, 'vehicle') || str_contains($h, 'reg') || str_contains($h, 'no. kenderaan') || str_contains($h, 'plat')) {
                $map['plate'] = $idx;
            } elseif ($h === 'date' || str_contains($h, 'tarikh')) {
                $map['date'] = $idx;
            } elseif ($h === 'time' || str_contains($h, 'masa') || str_contains($h, 'waktu')) {
                $map['time'] = $idx;
            } elseif (str_contains($h, 'invoice') || str_contains($h, 'resit') || str_contains($h, 'receipt')) {
                $map['receipt'] = $idx;
            } elseif (str_contains($h, 'location') || str_contains($h, 'station') || str_contains($h, 'stesen') || str_contains($h, 'lokasi')) {
                $map['location'] = $idx;
            } elseif (str_contains($h, 'driver') || str_contains($h, 'pemandu')) {
                $map['driver'] = $idx;
            } elseif (str_contains($h, 'odometer') || str_contains($h, 'mileage')) {
                $map['odometer'] = $idx;
            } elseif (str_contains($h, 'product') || str_contains($h, 'fuel') || str_contains($h, 'produk') || str_contains($h, 'jenis')) {
                $map['product'] = $idx;
            } elseif (str_contains($h, 'qty') || str_contains($h, 'liter') || str_contains($h, 'volume')) {
                $map['qty'] = $idx;
            } elseif (str_contains($h, 'total payable') || str_contains($h, 'purchase amount') || str_contains($h, 'amount') || str_contains($h, 'jumlah')) {
                $map['amount'] = $idx;
            }
        }

        if (isset($map['date']) && (isset($map['qty']) || isset($map['amount']))) {
            return $map;
        }

        return null;
    }

    /**
     * Extract a single transaction row using header map or positional SmartPay detection.
     *
     * @param  array<int, string>  $row
     * @param  array<string, int>|null  $colMap
     * @return array<string, mixed>|null
     */
    protected function extractTransactionFromRow(array $row, ?array $colMap, ?string $currentVehiclePlate): ?array
    {
        $dateRaw = $colMap !== null && isset($colMap['date']) ? ($row[$colMap['date']] ?? '') : ($row[0] ?? '');
        $parsedDate = $this->parseDate($dateRaw);
        if ($parsedDate === null) {
            return null;
        }

        $plate = ($colMap !== null && isset($colMap['plate']))
            ? trim((string) ($row[$colMap['plate']] ?? ''))
            : ($currentVehiclePlate ?? '');

        if ($plate === '') {
            return null;
        }

        $timeRaw = ($colMap !== null && isset($colMap['time'])) ? ($row[$colMap['time']] ?? '00:00') : ($row[1] ?? '00:00');
        $logTime = $this->parseTime($timeRaw);

        $receipt = ($colMap !== null && isset($colMap['receipt'])) ? trim((string) ($row[$colMap['receipt']] ?? '')) : '';
        $location = ($colMap !== null && isset($colMap['location'])) ? trim((string) ($row[$colMap['location']] ?? '')) : 'Stesen PETRONAS SmartPay';
        $driverName = ($colMap !== null && isset($colMap['driver'])) ? trim((string) ($row[$colMap['driver']] ?? '')) : '';
        $odometerRaw = ($colMap !== null && isset($colMap['odometer'])) ? ($row[$colMap['odometer']] ?? '') : '';
        $productRaw = ($colMap !== null && isset($colMap['product'])) ? ($row[$colMap['product']] ?? '') : 'PRIMAX 95';
        $qtyRaw = ($colMap !== null && isset($colMap['qty'])) ? ($row[$colMap['qty']] ?? '0') : '0';
        $amountRaw = ($colMap !== null && isset($colMap['amount'])) ? ($row[$colMap['amount']] ?? '0') : '0';

        $liters = $this->parseDecimal($qtyRaw);
        $amount = $this->parseDecimal($amountRaw);

        if ($liters <= 0 || $amount <= 0) {
            return null;
        }

        $odometer = (int) preg_replace('/\D/', '', (string) $odometerRaw);

        return [
            'plate_number' => strtoupper(trim($plate)),
            'log_date' => $parsedDate,
            'log_time' => $logTime,
            'receipt_number' => ($receipt !== '' && ! preg_match('/^0+$/', $receipt)) ? $receipt : null,
            'station_name' => $location !== '' ? $location : 'Stesen PETRONAS SmartPay',
            'driver_name' => $driverName !== '' ? $driverName : null,
            'mileage_at_fill' => $odometer > 0 ? $odometer : null,
            'fuel_type' => $this->mapProductToFuelType($productRaw),
            'liters' => round($liters, 2),
            'total_amount' => round($amount, 2),
        ];
    }

    protected function normalizePlate(string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $plate));
    }

    protected function mapProductToFuelType(string $product): string
    {
        $upper = strtoupper($product);
        if (str_contains($upper, '97')) {
            return 'RON97';
        }
        if (str_contains($upper, 'DIESEL') || str_contains($upper, 'EURO')) {
            return 'Diesel';
        }

        return 'RON95';
    }

    protected function parseDate(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // Excel serial date (e.g., 46330)
        if (is_numeric($raw) && (float) $raw > 30000 && (float) $raw < 70000) {
            return Carbon::createFromTimestamp(((int) $raw - 25569) * 86400)->format('Y-m-d');
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'Y/m/d'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $raw);
                if ($dt !== false) {
                    return $dt->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Continue trying next format
            }
        }

        return null;
    }

    protected function parseTime(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '00:00';
        }

        if (preg_match('/(\d{1,2}):(\d{2})/', $raw, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return '00:00';
    }

    protected function parseDecimal(string $raw): float
    {
        $cleaned = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $raw));

        return (float) ($cleaned ?: 0);
    }

    protected function columnRefToIndex(string $ref): int
    {
        $letters = preg_replace('/[^A-Z]/i', '', strtoupper($ref));
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }
}
