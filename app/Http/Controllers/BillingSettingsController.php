<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class BillingSettingsController extends ApiController
{
    private array $allowedExtensions = ['png', 'jpg', 'jpeg', 'webp'];

    public function show(Request $request)
    {
        return $this->ok([
            'aba_khqr_url' => $this->assetUrl($request),
            'account_name' => 'HFL Logistics by G.HOUT',
            'khr_account' => '800 700 888',
            'usd_account' => '800 700 888',
        ], 'Billing settings retrieved');
    }

    public function uploadKhqr(Request $request)
    {
        $request->validate([
            'qr' => 'required|file|mimes:png,jpg,jpeg,webp|max:5120',
        ]);

        $file = $request->file('qr');
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, $this->allowedExtensions, true)) {
            return $this->fail('Unsupported QR image format.', [], 422);
        }

        $dir = public_path('assets');
        File::ensureDirectoryExists($dir);

        // Preserve the original uploaded image bytes.
        // Stage the replacement before touching existing payment images.
        $filename = 'aba-khqr.' . $extension;
        $destination = $dir . '/' . $filename;

        $stagedName = '.aba-khqr-'
            . bin2hex(random_bytes(16))
            . '.tmp';

        $stagedPath = $dir . '/' . $stagedName;

        try {
            $file->move($dir, $stagedName);

            if (
                !File::isFile($stagedPath)
                || !chmod($stagedPath, 0644)
                || File::isDirectory($destination)
                || !File::move($stagedPath, $destination)
            ) {
                throw new \RuntimeException(
                    'Unable to publish replacement QR image.'
                );
            }
        } catch (\Throwable $e) {
            return $this->fail(
                'Unable to save the replacement QR image.',
                [],
                500
            );
        } finally {
            if (File::isFile($stagedPath)) {
                File::delete($stagedPath);
            }
        }

        // The new image is now published.
        // Remove obsolete formats, never the replacement itself.
        foreach ($this->allowedExtensions as $ext) {
            if ($ext === $extension) {
                continue;
            }

            $old = $dir . '/aba-khqr.' . $ext;

            if (File::exists($old) && !File::delete($old)) {
                return $this->fail(
                    'Replacement QR saved, but old image cleanup failed.',
                    [],
                    500
                );
            }
        }

        return $this->ok([
            'aba_khqr_url' => $this->assetUrl($request, true),
        ], 'Original ABA KHQR asset updated');
    }

    private function assetUrl(Request $request, bool $fresh = false): ?string
    {
        $dir = public_path('assets');
        foreach ($this->allowedExtensions as $extension) {
            $path = $dir . '/aba-khqr.' . $extension;
            if (File::exists($path)) {
                $suffix = $fresh ? ('?v=' . filemtime($path)) : '';
                return rtrim($request->getSchemeAndHttpHost(), '/') . '/assets/aba-khqr.' . $extension . $suffix;
            }
        }

        return null;
    }
}
