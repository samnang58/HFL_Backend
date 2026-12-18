<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CustomerIdPrefixController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => DB::table('customer_id_prefixes')
                ->orderBy('prefix')
                ->pluck('prefix')
                ->all(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        // Only authenticated staff passing the existing super-admin middleware.
        $data = $request->validate([
            'prefix' => [
                'required', 'string', 'regex:/^[A-Z0-9]{2,8}$/D',
                Rule::unique('customer_id_prefixes', 'prefix'),
            ],
        ]);

        // Prevent ambiguous Customer IDs: e.g. HFL + 123 vs HFL1 + 23.
        DB::transaction(function () use ($data, $request) {
            $existingPrefixes = DB::table('customer_id_prefixes')
                ->lockForUpdate()->pluck('prefix');

            foreach ($existingPrefixes as $registered) {
                if (str_starts_with($data['prefix'], $registered)
                    || str_starts_with($registered, $data['prefix'])) {
                    throw ValidationException::withMessages([
                        'prefix' => 'Prefix overlaps an existing prefix. Choose a distinct prefix.',
                    ]);
                }
            }

            DB::table('customer_id_prefixes')->insert([
                'prefix' => $data['prefix'],
                'created_by' => $request->user()?->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'data' => ['prefix' => $data['prefix']],
            'message' => 'Prefix registered',
        ], 201)->header('Cache-Control', 'private, no-store');
    }
}
