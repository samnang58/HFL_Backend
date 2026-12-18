<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;

class Customer extends BaseModel
{
    use HasApiTokens;

    protected $hidden = ['password'];

    /**
     * A customer must have a usable identifier before accessing
     * records scoped by customer_id.
     */
    public function hasUsableCustomerId(): bool
    {
        $customerId = $this->customer_id;

        return is_string($customerId)
            && trim($customerId) !== ''
            && trim($customerId) === $customerId;
    }

    public function salesOwner()
    {
        return $this->belongsTo(User::class, 'sales_owner_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
