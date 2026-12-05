<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'timezone'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuidPrimaryKey, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_system_owner' => 'boolean',
            'can_create_events' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function hostedEvents(): BelongsToMany
    {
        return $this->belongsToMany(TriviaEvent::class, 'event_hosts')->withTimestamps();
    }

    public function mayCreateEvents(): bool
    {
        return $this->hasVerifiedEmail() && ($this->is_system_owner || $this->can_create_events);
    }
}
