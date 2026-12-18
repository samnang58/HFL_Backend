<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class CustomerExcelExportController extends ApiController
{
    // Fail explicitly rather than returning a partial spreadsheet or exhausting memory.
    private const MAX_ROWS = 5000;

    public function __invoke(Request $request)
    {
        // Staff authorization middleware runs before this endpoint-local limiter.
        // Customer models do not implement Laravel's Authenticatable contract.
        $staff = $request->user();
        abort_unless($staff instanceof User && $staff->is_active, 403);

        $key = 'hfl:customer-excel-export:staff:'.$staff->getKey();
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::hit($key, 60) > 5) {
            return response()->json([
                'success' => false,
                'message' => 'Too many customer exports. Please try again shortly.',
            ], 429, [
                'Retry-After' => (string) max(1, RateLimiter::availableIn($key)),
                'Cache-Control' => 'private, no-store',
            ]);
        }

        // Same visibility as CustomerController::index; no UI filters or pagination.
        // Select only approved business fields, never password or token columns.
        $customers = Customer::query()
            ->where(function ($q) {
                $q->whereNull('customer_id')
                    ->orWhere('customer_id', 'not like', 'HFLTEST%');
            })
            ->select([
                'id', 'customer_id', 'customer_code', 'username', 'full_name',
                'company_name', 'phone', 'telegram', 'email', 'address', 'province',
                'customer_group', 'sales_owner', 'sales_owner_id', 'status',
                'registration_date', 'notes', 'created_by', 'created_at', 'updated_at',
            ])
            ->with(['salesOwner:id,name', 'createdBy:id,name'])
            ->orderByDesc('id')->limit(self::MAX_ROWS + 1)->get();

        if ($customers->count() > self::MAX_ROWS) {
            return response()->json([
                'success' => false,
                'message' => 'Customer export exceeds 5000 records. No partial file was generated.',
            ], 422, ['Cache-Control' => 'private, no-store']);
        }

        $headers = [
            'No.', 'Customer ID', 'Customer Code', 'Username', 'Full Name',
            'Company Name', 'Phone', 'Telegram', 'Email', 'Address', 'Province',
            'Group', 'Sales Owner', 'Status', 'Registration Date', 'Notes',
            'Created By', 'Created At', 'Updated At',
        ];
        $book = new Spreadsheet();
        $temp = null;
        try {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Customers');
            $sheet->fromArray($headers, null, 'A1');
            foreach ($customers as $index => $customer) {
                $values = [
                    $index + 1, $customer->customer_id, $customer->customer_code,
                    $customer->username, $customer->full_name, $customer->company_name,
                    $customer->phone, $customer->telegram, $customer->email,
                    $customer->address, $customer->province,
                    $customer->customer_group ?? 'General',
                    $customer->salesOwner?->name ?? $customer->sales_owner,
                    $customer->status ?? 'Active', $customer->registration_date,
                    $customer->notes, $customer->createdBy?->name,
                    $customer->created_at, $customer->updated_at,
                ];
                foreach ($values as $column => $value) {
                    $cell = Coordinate::stringFromColumnIndex($column + 1).($index + 2);
                    // Explicit text prevents formula execution and preserves leading zeroes.
                    $sheet->setCellValueExplicit($cell, (string) ($value ?? ''), DataType::TYPE_STRING);
                }
            }
            $last = Coordinate::stringFromColumnIndex(count($headers));
            $sheet->getStyle('A1:'.$last.'1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '166534']],
            ]);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter('A1:'.$last.($customers->count() + 1));
            foreach ($headers as $column => $header) {
                $width = in_array($header, ['Address', 'Notes'], true) ? 42 : 22;
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column + 1))->setWidth($width);
            }
            $temp = tempnam(sys_get_temp_dir(), 'hfl-customers-');
            if ($temp === false) {
                throw new \RuntimeException('Customer workbook could not be created.');
            }
            if (!chmod($temp, 0600)) {
                throw new \RuntimeException('Customer workbook could not be secured.');
            }
            (new Xlsx($book))->save($temp);
            $bytes = file_get_contents($temp);
            if ($bytes === false || $bytes === '') {
                throw new \RuntimeException('Customer workbook could not be read.');
            }
            // Existing authenticated API client reads JSON. Carry the XLSX bytes
            // without a new fetch/authentication path or a public download URL.
            return response()->json([
                'success' => true,
                'data' => [
                    'filename' => 'HFL_Customers_'.now()->format('Y-m-d').'.xlsx',
                    'count' => $customers->count(),
                    'base64' => base64_encode($bytes),
                ],
            ], 200, ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']);
        } finally {
            $book->disconnectWorksheets();
            if (is_string($temp) && is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
