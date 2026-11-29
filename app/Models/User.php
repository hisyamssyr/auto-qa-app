<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password', 'locale', 'theme', 'model_provider', 'model_name', 'model_base_url', 'model_api_key'])]
#[Hidden(['password', 'remember_token', 'model_api_key', 'github_credentials', 'profile_photo_path'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function initials(): string
    {
        return Str::take(Str::initials($this->name, capitalize: true), 2) ?: Str::upper(Str::take($this->email, 1));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'model_api_key' => 'encrypted',
            'github_credentials' => 'encrypted:array',
        ];
    }
}
