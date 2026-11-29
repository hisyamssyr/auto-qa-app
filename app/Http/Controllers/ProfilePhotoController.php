<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProfilePhotoController extends Controller
{
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function show(Request $request): Response
    {
        $path = $request->user()->profile_photo_path;
        abort_unless($path !== null, 404);

        $mimeType = array_search(pathinfo($path, PATHINFO_EXTENSION), self::EXTENSIONS, true);
        abort_if($mimeType === false, 404);

        $contents = Storage::disk('local')->get($path);
        abort_if($contents === null, 404);

        return response($contents, 200, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'profile_photo' => ['bail', 'required', 'image', 'mimetypes:'.implode(',', array_keys(self::EXTENSIONS)),
                'max:1536', 'dimensions:max_width=2048,max_height=2048'],
        ], [
            'profile_photo.image' => __('profile.photo_invalid_type'),
            'profile_photo.mimetypes' => __('profile.photo_invalid_type'),
            'profile_photo.max' => __('profile.photo_too_large'),
            'profile_photo.uploaded' => __('profile.photo_too_large'),
            'profile_photo.dimensions' => __('profile.photo_invalid_dimensions'),
        ], ['profile_photo' => __('profile.photo')]);

        /** @var UploadedFile $photo */
        $photo = $request->file('profile_photo');
        $user = $request->user();
        $name = Str::uuid().'.'.self::EXTENSIONS[$photo->getMimeType()];
        $path = $photo->storeAs('profile-photos/'.$user->id, $name, ['disk' => 'local', 'visibility' => 'private']);

        if ($path === false) {
            throw ValidationException::withMessages(['profile_photo' => __('profile.photo_store_failed')]);
        }

        $this->replacePhoto($user, $path);

        return $this->settingsRedirect('profile.photo_saved');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->replacePhoto($request->user(), null);

        return $this->settingsRedirect('profile.photo_removed');
    }

    private function replacePhoto(User $user, ?string $path): void
    {
        $previousPath = $user->profile_photo_path;
        if ($previousPath === null && $path === null) {
            return;
        }

        try {
            $updated = User::query()->whereKey($user->id)->where('profile_photo_path', $previousPath)
                ->update(['profile_photo_path' => $path]);

            if ($updated === 0) {
                throw ValidationException::withMessages(['profile_photo' => __('profile.photo_changed')]);
            }
        } catch (Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }

            throw $error;
        }

        $user->profile_photo_path = $path;

        if ($previousPath !== null) {
            Storage::disk('local')->delete($previousPath);
        }
    }

    private function settingsRedirect(string $message): RedirectResponse
    {
        return redirect()->route('dashboard', ['panel' => 'settings'])
            ->withFragment('profile-photo-heading')
            ->with('profile_photo_status', $message);
    }
}
