<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name'])]
class Device extends Model
{
    use BelongsToWorkspace;
    use HasApiTokens;

    /** Identity lookups (login, account recovery, Sanctum tokens) happen before a workspace is known. */
    public static function workspaceScopeIsStrict(): bool
    {
        return false;
    }

    protected static function booted(): void
    {
        // Sanctum tokens are polymorphic (no FK), so they must be removed explicitly.
        static::deleting(fn (Device $device) => $device->tokens()->delete());
    }

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'usage' => 'array', 'usage_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
