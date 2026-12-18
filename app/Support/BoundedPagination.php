<?php

namespace App\Support;

use Illuminate\Http\Request;

final class BoundedPagination
{
    public static function perPage(Request $request, int $default): int
    {
        $data = $request->validate([
            'per_page' => 'sometimes|required|integer|min:1|max:1000',
            'page' => 'sometimes|required|integer|min:1|max:100000',
        ]);

        return (int) ($data['per_page'] ?? $default);
    }
}
