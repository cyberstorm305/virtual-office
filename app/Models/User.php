<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'email', 'password', 'company_id'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    use BelongsToWorkspace;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /** Identity lookups (login, account recovery, Sanctum tokens) happen before a workspace is known. */
    public static function workspaceScopeIsStrict(): bool
    {
        return false;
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
            'is_admin' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'office_look_at' => 'datetime',
            'avatar' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** Whether the office opens straight away: they have a Mac, or chose "Just look around for now" once. */
    public function skipsConnect(): bool
    {
        return $this->office_look_at !== null || $this->devices()->exists();
    }

    /** Drop every browser session of this person (2FA or password reset, removal), remember-me logins included. */
    public function signOutEverywhere(): void
    {
        DB::table('sessions')->where('user_id', $this->id)->delete();
        $this->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    /** After a password change: drop every other browser session and remember-me login, keep this one. */
    public function signOutOtherSessions(?string $currentSessionId): void
    {
        DB::table('sessions')->where('user_id', $this->id)
            ->when($currentSessionId !== null, fn ($q) => $q->where('id', '!=', $currentSessionId))
            ->delete();
        $this->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }

    /**
     * Whether $actor may take this person's admin rights away (demote or remove them). Only the owner may
     * do that to another admin: a demoted admin can be given a reset link, so letting any admin demote
     * would get around canBeResetBy. Members are unaffected.
     */
    public function adminRightsRemovableBy(User $actor): bool
    {
        return ! $this->is_admin || $actor->id === $actor->workspace?->owner_id;
    }

    /**
     * Whether $actor may hand out a reset link for, or reset the two-factor of, this person. Either lets the
     * actor sign in as them, so it only goes down the ladder: any admin may reset a member, only the owner
     * may reset another admin, and nobody may reset the owner (or themselves) from the people page.
     * Otherwise a second admin could take the office over from its owner.
     */
    public function canBeResetBy(User $actor): bool
    {
        $ownerId = $actor->workspace?->owner_id;

        return $actor->is_admin
            && ! $this->is($actor)
            && $this->workspace_id === $actor->workspace_id
            && $this->id !== $ownerId
            && (! $this->is_admin || $actor->id === $ownerId);
    }
}
