<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class StaffAvatarController extends ApiController
{
    /**
     * Read and delete only files in the flat staff avatar namespace.
     */
    private function isAvatarPath(string $path): bool
    {
        return preg_match(
            '/\Astaff-avatars\/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)\z/i',
            $path
        ) === 1;
    }

    private function activeStaff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active, 403);
        return $user;
    }

    public function show(Request $request, $id)
    {
        $this->activeStaff($request);
        $staff = User::findOrFail($id);
        $path = (string) ($staff->avatar_path ?? '');

        if (!$this->isAvatarPath($path) || !Storage::disk('local')->exists($path)) {
            abort(404);
        }

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function upload(Request $request, $id)
    {
        $admin = $this->activeStaff($request);
        abort_unless(strtolower(trim((string) $admin->role)) === 'super admin', 403);
        $staff = User::findOrFail($id);
        abort_if(strtolower(trim((string) $staff->role)) === 'super admin', 403);
        return $this->saveAvatar($request, $staff);
    }

    public function uploadMine(Request $request)
    {
        $admin = $this->activeStaff($request);
        abort_unless(strtolower(trim((string) $admin->role)) === 'super admin', 403);
        return $this->saveAvatar($request, $admin);
    }

    private function saveAvatar(Request $request, User $staff)
    {
        $data = $request->validate([
            'avatar' => ['required', 'file', 'image', 'mimes:jpeg,png,webp', 'max:2048', 'dimensions:max_width=3000,max_height=3000'],
        ]);

        $file = $data['avatar'];
        $newPath = $file->store('staff-avatars', 'local');
        if (!$newPath) {
            return $this->fail('Unable to store staff photo.', [], 500);
        }

        $oldPath = (string) ($staff->avatar_path ?? '');
        try {
            $staff->avatar_path = $newPath;
            $staff->save();
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($newPath);
            throw $e;
        }

        if ($oldPath && $oldPath !== $newPath && $this->isAvatarPath($oldPath)) {
            Storage::disk('local')->delete($oldPath);
        }

        return $this->ok([
            'id' => $staff->id,
            'has_avatar' => true,
            'updated_at' => $staff->updated_at,
        ], 'Staff photo updated successfully');
    }
}
