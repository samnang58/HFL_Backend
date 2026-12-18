<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\Request;

class NotificationController extends ApiController
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'customer_id' => ['nullable', 'string', 'max:255'],
        ]);

        $q = Notification::with('package:id,tracking_number,customer_id')
            ->where('user_id', $request->user()->id)
            ->latest();

        if ($request->filled('customer_id')) {
            $q->where('customer_id', $request->input('customer_id'));
        }

        if ($request->boolean('unread_only')) {
            $q->whereNull('read_at');
        }

        return $this->ok(
            $q->paginate(
                (int) ($validated['per_page'] ?? 25),
                ['*'],
                'page',
                (int) ($validated['page'] ?? 1)
            )
        );
    }

    public function unreadCount(Request $request)
    {
        $count = Notification::where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->count();

        return $this->ok(['count' => $count]);
    }

    public function markRead(Request $request, $id)
    {
        $n = Notification::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $n->update(['read_at' => now()]);

        return $this->ok(
            $n->fresh(),
            'Notification marked as read'
        );
    }
}