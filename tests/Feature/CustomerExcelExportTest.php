<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Tests\TestCase;

final class CustomerExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/customers/export.xlsx';

    private function staff(string $role = 'Super Admin'): User
    {
        $user = User::create([
            'name' => 'Synthetic Staff', 'email' => 'export-probe@example.invalid',
            'password' => Hash::make('synthetic-only'), 'role' => $role,
            'permissions' => ['customers.view'], 'is_active' => true,
        ]);
        Sanctum::actingAs($user);
        return $user;
    }

    public function test_export_contains_all_visible_rows_and_safe_text_cells(): void
    {
        $staff = $this->staff();
        for ($i = 1; $i <= 55; $i++) {
            DB::table('customers')->insert([
                'customer_id' => 'EX'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'full_name' => 'Synthetic Customer '.$i,
                'phone' => '012345678', 'status' => $i === 55 ? 'Inactive' : 'Active',
                'sales_owner_id' => $staff->id,
                'notes' => '=1+1', 'password' => 'synthetic-password-marker',
            ]);
        }
        DB::table('customers')->insert(['customer_id' => 'HFLTESTEXPORT', 'full_name' => 'Excluded fixture']);
        $response = $this->getJson(self::URL.'?page=2&per_page=1&search=nonexistent&status=Active')
            ->assertOk()->assertJsonPath('data.count', 55);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('/^HFL_Customers_\d{4}-\d{2}-\d{2}\.xlsx$/', $response->json('data.filename'));
        $file = tempnam(sys_get_temp_dir(), 'hfl-export-test-');
        $book = null;
        try {
            file_put_contents($file, base64_decode($response->json('data.base64'), true));
            $book = (new Xlsx())->load($file);
            $sheet = $book->getActiveSheet();
            $this->assertSame(56, $sheet->getHighestRow());
            $this->assertSame('EX0055', $sheet->getCell('B2')->getValue());
            $this->assertSame('EX0001', $sheet->getCell('B56')->getValue());
            $this->assertSame('012345678', $sheet->getCell('G2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('G2')->getDataType());
            $this->assertSame('Synthetic Staff', $sheet->getCell('M2')->getValue());
            $this->assertSame('Inactive', $sheet->getCell('N2')->getValue());
            $this->assertSame('=1+1', $sheet->getCell('P2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('P2')->getDataType());
            $all = json_encode($sheet->toArray(null, false));
            $this->assertStringNotContainsString('synthetic-password-marker', $all);
            $this->assertStringNotContainsString('HFLTESTEXPORT', $all);
            $this->assertStringNotContainsString('Password', $all);
        } finally {
            $book?->disconnectWorksheets();
            unlink($file);
        }
    }

    public function test_empty_export_is_a_valid_workbook_response(): void
    {
        $this->staff();
        $response = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.count', 0);
        $this->assertStringStartsWith("PK\x03\x04", base64_decode($response->json('data.base64'), true));
    }

    public function test_unauthenticated_request_is_denied(): void
    {
        $this->getJson(self::URL)->assertUnauthorized()->assertJsonMissingPath('data.base64');
    }

    public function test_view_only_staff_cannot_export(): void
    {
        $this->staff('Sales');
        $this->getJson(self::URL)->assertForbidden()->assertJsonMissingPath('data.base64');
    }

    public function test_authorized_export_is_rate_limited(): void
    {
        $this->staff();
        for ($i = 0; $i < 5; $i++) {
            $this->getJson(self::URL)->assertOk()->assertJsonPath('data.count', 0);
        }
        $this->getJson(self::URL)->assertStatus(429)
            ->assertHeader('Retry-After')->assertJsonMissingPath('data.base64');
    }

    public function test_customer_account_cannot_export_staff_records(): void
    {
        $customer = Customer::create(['customer_id' => 'EXPORTCUSTOMER', 'full_name' => 'Synthetic Customer', 'status' => 'Active']);
        $token = $customer->createToken('export-security-test')->plainTextToken;
        $response = $this->withToken($token)->getJson(self::URL);
        $this->assertContains($response->status(), [401, 403]);
        $response->assertJsonMissingPath('data.base64');
    }
}
