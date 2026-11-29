<section class="card preferences-card" aria-labelledby="profile-photo-heading">
    <div class="section-heading">
        <div>
            <h2 id="profile-photo-heading">{{ __('profile.photo') }}</h2>
            <p>{{ __('profile.photo_description') }}</p>
        </div>
    </div>

    @if (session('profile_photo_status'))
        <div class="notice notice-success" role="status">{{ __(session('profile_photo_status')) }}</div>
    @endif

    <div class="form-stack">
        <form method="POST" action="{{ route('settings.profile-photo.update') }}" enctype="multipart/form-data" class="form-stack">
            @csrf
            <div class="field">
                <label for="profile-photo">{{ __('profile.photo_choose') }}</label>
                <input id="profile-photo" name="profile_photo" type="file" accept="image/jpeg,image/png,image/webp" required
                    aria-describedby="profile-photo-requirements @error('profile_photo') profile-photo-error @enderror"
                    @error('profile_photo') aria-invalid="true" @enderror>
                <span class="field-hint" id="profile-photo-requirements">{{ __('profile.photo_requirements') }}</span>
                @error('profile_photo')<span class="field-error" id="profile-photo-error">{{ $message }}</span>@enderror
            </div>
            <div class="action-row">
                <button class="button button-primary" type="submit">{{ __('profile.photo_save') }}</button>
                @if (filled(auth()->user()->profile_photo_path))
                    <button class="button button-secondary" type="submit" form="remove-profile-photo">{{ __('profile.photo_remove') }}</button>
                @endif
            </div>
        </form>

        @if (filled(auth()->user()->profile_photo_path))
            <form id="remove-profile-photo" method="POST" action="{{ route('settings.profile-photo.destroy') }}">
                @csrf
                @method('DELETE')
            </form>
        @endif
    </div>
</section>
