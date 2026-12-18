<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;

class WarehouseController extends CrudController
{
    protected string $model = Warehouse::class;

    protected array $rules = [
        'code' => 'required|string|max:100|unique:warehouses,code',
        'name' => 'required|string|max:255',
        'country' => 'required|string|max:100',
        'shipping_mode' => 'required|string|in:LAND,SEA,AIR',
        'address' => 'nullable|string',
        'contact_name' => 'nullable|string|max:255',
        'phone' => 'nullable|string|max:100',
        'receiving_requirement' => 'nullable|string',
        'status' => 'nullable|string|in:active,inactive',
    ];

    protected function searchColumns(): array
    {
        return [
            'code',
            'name',
            'country',
            'address',
            'contact_name',
            'phone',
        ];
    }

    public function update(\Illuminate\Http\Request $request, $id)
    {
        $warehouse = $this->model::findOrFail($id);

        $data = $request->validate([
            // Preserve the existing code; older phone/address-only clients still work.
            'name' => 'sometimes|required|string|max:255',
            'country' => 'sometimes|required|string|max:100',
            'shipping_mode' => 'sometimes|required|string|in:LAND,SEA,AIR',
            'address' => 'sometimes|nullable|string',
            'contact_name' => 'sometimes|nullable|string|max:255',
            'phone' => 'sometimes|nullable|string|max:100',
            'receiving_requirement' => 'sometimes|nullable|string',
            'status' => 'sometimes|required|string|in:active,inactive',
        ]);

        $warehouse->update($data);

        return $this->ok($warehouse, 'Warehouse updated successfully.');
    }
}
