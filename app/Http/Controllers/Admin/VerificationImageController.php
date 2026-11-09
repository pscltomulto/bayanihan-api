<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\User;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams an ID image from the private disk to staff, never cached and never
 * through a signed URL. Each image fetched is a sensitive view of its own,
 * besides the review page's, so a scripted bulk download leaves a trail.
 */
class VerificationImageController extends Controller
{
    public function __invoke(Request $request, User $user, string $kind, AdminGate $gate, AdminLogger $logger): StreamedResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $verification = $user->verifications()->orderByDesc('id')->firstOrFail();
        $gate->assertNotSelf($staff, $verification);

        $path = $kind === 'id' ? $verification->id_image_path : $verification->selfie_path;

        if ($verification->images_purged_at !== null || $path === null) {
            abort(410, 'Image deleted after 90 days.');
        }

        $logger->view($staff, $verification, "Opened an ID image ({$kind})");

        return Storage::disk(VerificationService::DISK)->response($path, "{$kind}.jpg", [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
