<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CustomerAuthController extends ApiController
{
    /**
     * Expose only approved customer-facing profile fields.
     * Internal staff and integration fields remain private.
     */
    private function customerProfile(Customer $customer): array
    {
        return $customer->only([
            'id',
            'customer_id',
            'customer_code',
            'username',
            'full_name',
            'company_name',
            'phone',
            'telegram',
            'email',
            'address',
            'province',
            'status',
            'registration_date',
            'avatar_url',
        ]);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'username' => 'required|string|max:50',
            'password' => 'required|string|max:100',
        ]);

        // Never select an arbitrary account when a login
        // identifier matches more than one customer.
        $matches = Customer::where('username', $data['username'])
            ->orWhere('customer_id', $data['username'])
            ->limit(2)
            ->get();

        if ($matches->count() !== 1) {
            return $this->fail('Invalid credentials', [], 401);
        }

        $customer = $matches->first();

        if (
            !$customer ||
            !$customer->hasUsableCustomerId() ||
            empty($customer->password)
        ) {
            return $this->fail('Invalid credentials', [], 401);
        }

        try {
            $passwordMatches = Hash::check(
                $data['password'],
                $customer->password
            );
        } catch (\RuntimeException $exception) {
            // Reject unsupported or malformed stored password hashes.
            // Never fall back to plaintext or weaker hash verification.
            return $this->fail('Invalid credentials', [], 401);
        }

        if (!$passwordMatches) {
            return $this->fail('Invalid credentials', [], 401);
        }

        if (strcasecmp(trim((string) $customer->status), 'Active') !== 0) {
            return $this->fail('Invalid credentials', [], 401);
        }

        $token = $customer->createToken(
            'hfl-customer',
            ['*'],
            now()->addDays(7)
        )->plainTextToken;

        return $this->ok([
            'token' => $token,
            'customer' => $this->customerProfile($customer),
        ], 'Customer login successful');
    }

    public function me(Request $request)
    {
        return $this->ok($this->customerProfile($request->user()));
    }

    public function uploadAvatar(Request $request)
    {
        $data = $request->validate([
            'avatar' => 'required|image|mimes:jpeg,jpg,png,webp|max:5120',
        ]);

        $customer = $request->user();
        $path = $request->file('avatar')->store('customer-avatars', 'public');

        $customer->avatar_url = \Illuminate\Support\Facades\Storage::disk('public')->url($path);
        $customer->save();

        return $this->ok([
            'avatar_url' => $customer->avatar_url,
            'customer' => $this->customerProfile($customer->fresh()),
        ], 'Profile photo updated successfully');
    }

    public function telegramLinkCode(Request $request, \App\Services\Telegram\TelegramAccountLinkService $links)
    {
        abort_unless($request->user() instanceof Customer, 403);
        return $this->ok($links->issueCustomerCode($request->user()))->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();

        return $this->ok(null, 'Logged out');
    }
}
