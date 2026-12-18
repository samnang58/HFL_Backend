<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompanySettingsTest extends TestCase
{
    use RefreshDatabase;
    private const URL = '/api/v1/settings/company-profile';

    private function staff(string $role = 'Super Admin', bool $active = true): User
    {
        $user = User::create(['name'=>'Synthetic Settings Staff', 'email'=>'settings@example.invalid',
            'password'=>Hash::make('synthetic-only'), 'role'=>$role, 'is_active'=>$active]);
        Sanctum::actingAs($user);
        return $user;
    }

    private function payload(): array
    {
        return ['revision'=>1, 'profile'=>['company_name'=>'Synthetic Logistics', 'phone'=>'012000000',
            'email'=>'company@example.invalid', 'website'=>'https://example.invalid', 'address'=>'Synthetic address', 'tax_id'=>'00123']];
    }

    public function test_seeded_profile_and_persistence(): void
    {
        $user = $this->staff();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.company_code','HFL')
            ->assertJsonPath('data.revision',1)->assertJsonPath('data.phone',null);
        $this->putJson(self::URL,$this->payload())->assertOk()->assertJsonPath('data.revision',2)
            ->assertJsonPath('data.phone','012000000')->assertJsonPath('data.tax_id','00123');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.company_name','Synthetic Logistics');
        $this->assertDatabaseHas('hfl_company_settings',['id'=>1,'revision'=>2,'updated_by'=>$user->id]);
        $this->assertDatabaseHas('audit_logs',['user_id'=>$user->id,'method'=>'PUT','route'=>'api/v1/settings/company-profile','status'=>'success']);
    }

    public function test_stale_revision_does_not_overwrite(): void
    {
        $this->staff();
        $this->putJson(self::URL,$this->payload())->assertOk();
        $data=$this->payload(); $data['profile']['company_name']='Stale edit';
        $this->putJson(self::URL,$data)->assertConflict();
        $this->assertDatabaseHas('hfl_company_settings',['id'=>1,'revision'=>2,'company_name'=>'Synthetic Logistics']);
    }

    public function test_no_op_preserves_revision(): void
    {
        $this->staff();
        $this->putJson(self::URL,$this->payload())->assertOk();
        $data=$this->payload(); $data['revision']=2;
        $this->putJson(self::URL,$data)->assertOk()->assertJsonPath('data.revision',2);
    }

    public function test_invalid_fields_and_unapproved_settings_are_rejected(): void
    {
        $this->staff();
        foreach (['company_name'=>'','website'=>'javascript:alert(1)','email'=>'invalid','company_code'=>'OTHER','currency'=>'KHR'] as $key=>$value) {
            $data=$this->payload(); $data['profile'][$key]=$value;
            $this->putJson(self::URL,$data)->assertUnprocessable();
        }
        $this->assertDatabaseHas('hfl_company_settings',['id'=>1,'revision'=>1]);
    }

    public function test_guest_is_denied(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->putJson(self::URL,$this->payload())->assertUnauthorized();
    }

    public function test_regular_staff_is_denied(): void
    {
        $this->staff('Sales');
        $this->getJson(self::URL)->assertForbidden();
        $this->putJson(self::URL,$this->payload())->assertForbidden();
    }

    public function test_inactive_admin_is_denied(): void
    {
        $this->staff('Super Admin',false);
        $this->getJson(self::URL)->assertForbidden();
        $this->putJson(self::URL,$this->payload())->assertForbidden();
    }

    public function test_customer_token_is_denied(): void
    {
        $customer=Customer::create(['customer_id'=>'SETTINGSPROBE','full_name'=>'Synthetic','status'=>'Active']);
        $this->withToken($customer->createToken('settings-probe')->plainTextToken);
        $this->assertContains($this->getJson(self::URL)->status(),[401,403]);
        $this->assertContains($this->putJson(self::URL,$this->payload())->status(),[401,403]);
        $this->assertDatabaseHas('hfl_company_settings',['id'=>1,'revision'=>1]);
    }

    public function test_missing_singleton_fails_closed(): void
    {
        $this->staff(); DB::table('hfl_company_settings')->delete();
        $this->getJson(self::URL)->assertStatus(503);
        $this->putJson(self::URL,$this->payload())->assertStatus(503);
    }
}
