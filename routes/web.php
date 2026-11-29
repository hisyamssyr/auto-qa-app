<?php

use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\GitHubConnectionController;
use App\Http\Controllers\ModelSettingsController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\ProfilePhotoController;
use App\Livewire\Dashboard;
use App\Services\GitHub\GitHubAccount;
use App\Services\GitHub\GitHubAppClient;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'));
Route::get('/docs/github-app', fn (): View => view('docs.github-app', [
    'installationUrl' => GitHubAppClient::installationUrl(),
    'githubCallbackUrl' => GitHubAccount::callbackUrl(),
]))->name('docs.github-app');

Route::middleware('auth')->group(function () {
    Route::post('/settings/model', [ModelSettingsController::class, 'update'])->name('settings.model');
    Route::post('/settings/preferences', PreferencesController::class)->name('settings.preferences');
    Route::get('/settings/profile-photo', [ProfilePhotoController::class, 'show'])->name('settings.profile-photo.show');
    Route::post('/settings/profile-photo', [ProfilePhotoController::class, 'update'])->name('settings.profile-photo.update');
    Route::delete('/settings/profile-photo', [ProfilePhotoController::class, 'destroy'])->name('settings.profile-photo.destroy');
    Route::post('/settings/github/connect', [GitHubConnectionController::class, 'connect'])->name('settings.github.connect');
    Route::get('/settings/github/callback', [GitHubConnectionController::class, 'callback'])->name('settings.github.callback');
    Route::delete('/settings/github', [GitHubConnectionController::class, 'disconnect'])->name('settings.github.disconnect');
    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/runs/{run}/evidence/{filename}', EvidenceController::class)
        ->where('filename', 'browser-[a-zA-Z0-9-]+\.(png|zip)')
        ->name('runs.evidence');
});

require __DIR__.'/auth.php';
