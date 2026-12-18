<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanySettingsController extends Controller
{
    private const FIELDS = ['company_name', 'phone', 'email', 'website', 'address', 'tax_id'];

    private function profile(): array
    {
        $row = DB::table('hfl_company_settings')->where('id', 1)->first();
        abort_if($row === null, 503, 'Company settings are not initialized.');
        $profile = array_intersect_key((array) $row, array_flip(self::FIELDS));
        return $profile + ['company_code' => 'HFL', 'revision' => (int) $row->revision,
            'updated_at' => $row->updated_at];
    }

    private function result(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->profile()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(): JsonResponse
    {
        return $this->result();
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'revision' => 'required|integer|min:1|max:2147483646',
            'profile' => 'required|array:company_name,phone,email,website,address,tax_id',
            'profile.company_name' => 'required|string|max:255',
            'profile.phone' => 'present|nullable|string|max:50',
            'profile.email' => 'present|nullable|email|max:255',
            'profile.website' => 'present|nullable|url:http,https|max:255',
            'profile.address' => 'present|nullable|string|max:2000',
            'profile.tax_id' => 'present|nullable|string|max:100',
        ]);
        return DB::transaction(function () use ($request, $data) {
            $row = DB::table('hfl_company_settings')->where('id', 1)->lockForUpdate()->first();
            abort_if($row === null, 503, 'Company settings are not initialized.');
            if ((int) $row->revision !== (int) $data['revision']) {
                return response()->json(['message' => 'Company settings changed. Reload before saving.'], 409)
                    ->header('Cache-Control', 'private, no-store');
            }
            $values = array_intersect_key($data['profile'], array_flip(self::FIELDS));
            $changed = array_keys(array_filter($values, fn ($value, $key) => $value !== $row->{$key}, ARRAY_FILTER_USE_BOTH));
            if ($changed !== []) {
                $updated = DB::table('hfl_company_settings')->where('id', 1)
                    ->where('revision', $row->revision)->update($values + [
                        'revision' => (int) $row->revision + 1,
                        'updated_by' => $request->user()->id,
                        'updated_at' => now(),
                    ]);
                abort_unless($updated === 1, 409, 'Company settings changed. Reload before saving.');
            }
            // Existing AuditMutations middleware records the PUT outcome without profile values.
            return $this->result();
        });
    }
}
