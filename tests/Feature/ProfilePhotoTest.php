<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j4WQAAAAASUVORK5CYII=';

    public function test_name_initials_support_multiple_words_and_non_ascii_letters(): void
    {
        $this->assertSame('IS', User::factory()->make(['name' => 'irfan sandy'])->initials());
        $this->assertSame('ÉÇ', User::factory()->make(['name' => '   école   ça va  '])->initials());
        $this->assertSame('王', User::factory()->make(['name' => '王'])->initials());
    }

    public function test_profile_photo_routes_require_authentication(): void
    {
        $this->get(route('settings.profile-photo.show'))->assertRedirect(route('login'));
        $this->post(route('settings.profile-photo.update'))->assertRedirect(route('login'));
        $this->delete(route('settings.profile-photo.destroy'))->assertRedirect(route('login'));
    }

    public function test_an_uploaded_photo_is_available_only_to_its_owner(): void
    {
        $storage = Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $picture = $this->picture();

        $this->actingAs($owner)->post(route('settings.profile-photo.update'), [
            'profile_photo' => $picture,
            'user_id' => $other->id,
            'profile_photo_path' => 'unexpected.png',
        ])->assertRedirect($this->settingsUrl());

        $path = $owner->fresh()->profile_photo_path;
        $this->assertStringStartsWith('profile-photos/'.$owner->id.'/', $path);
        $storage->assertExists($path);
        $this->assertNull($other->fresh()->profile_photo_path);

        $this->get(route('settings.profile-photo.show'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertContent($picture->get());

        $this->actingAs($other)->get(route('settings.profile-photo.show', ['user_id' => $owner->id, 'path' => $path]))
            ->assertNotFound();
    }

    public function test_replacing_and_removing_a_photo_cleans_up_previous_files(): void
    {
        $storage = Storage::fake('local');
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post(route('settings.profile-photo.update'), ['profile_photo' => $this->picture()])
            ->assertRedirect($this->settingsUrl());
        $oldPath = $user->fresh()->profile_photo_path;

        $this->post(route('settings.profile-photo.update'), ['profile_photo' => $this->picture()])
            ->assertRedirect($this->settingsUrl());
        $currentPath = $user->fresh()->profile_photo_path;
        $this->assertNotSame($oldPath, $currentPath);
        $storage->assertExists($currentPath)->assertMissing($oldPath);

        $this->delete(route('settings.profile-photo.destroy'))->assertRedirect($this->settingsUrl());

        $this->assertNull($user->fresh()->profile_photo_path);
        $storage->assertMissing($currentPath);
        $this->get(route('settings.profile-photo.show'))->assertNotFound();
    }

    public function test_settings_offer_photo_management_and_the_sidebar_uses_the_uploaded_photo(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'irfan sandy', 'locale' => 'id']);
        $this->actingAs($user);

        $this->get($this->settingsUrl())->assertOk()
            ->assertSee('Foto profil')
            ->assertSee('name="profile_photo"', false)
            ->assertDontSee('id="remove-profile-photo"', false);

        $this->post(route('settings.profile-photo.update'), ['profile_photo' => $this->picture()])
            ->assertRedirect($this->settingsUrl());

        $this->get($this->settingsUrl())->assertOk()
            ->assertSee('Foto profil Anda telah disimpan.')
            ->assertSee('src="'.route('settings.profile-photo.show').'"', false)
            ->assertSee('id="remove-profile-photo"', false);
    }

    public function test_a_stale_update_keeps_the_current_photo_and_discards_its_unused_upload(): void
    {
        $storage = Storage::fake('local');
        $user = User::factory()->create();
        $path = 'profile-photos/'.$user->id.'/existing.png';
        $storage->put($path, $this->picture()->get());
        User::query()->whereKey($user->id)->update(['profile_photo_path' => $path]);

        $this->actingAs($user)->from($this->settingsUrl())->post(route('settings.profile-photo.update'), [
            'profile_photo' => $this->picture(),
        ])->assertSessionHasErrors(['profile_photo' => __('profile.photo_changed')]);

        $this->assertSame($path, $user->fresh()->profile_photo_path);
        $this->assertSame([$path], $storage->allFiles());
    }

    #[DataProvider('disallowedPictures')]
    public function test_invalid_uploads_do_not_save_a_photo(string $name, string $content, ?int $size): void
    {
        $storage = Storage::fake('local');
        $user = User::factory()->create();
        $picture = UploadedFile::fake()->createWithContent($name, $content);
        if ($size !== null) {
            $picture->size($size);
        }

        $this->actingAs($user)->from($this->settingsUrl())->post(route('settings.profile-photo.update'), [
            'profile_photo' => $picture,
        ])->assertSessionHasErrors('profile_photo');

        $this->assertNull($user->fresh()->profile_photo_path);
        $this->assertSame([], $storage->allFiles());
    }

    public static function disallowedPictures(): array
    {
        return [
            'vector image' => ['image.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>', null],
            'broken image' => ['image.png', 'not an image', null],
            'oversized image' => ['image.png', base64_decode(self::PNG, true), 1537],
        ];
    }

    private function picture(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('image.png', base64_decode(self::PNG, true));
    }

    private function settingsUrl(): string
    {
        return route('dashboard', ['panel' => 'settings']).'#profile-photo-heading';
    }
}
