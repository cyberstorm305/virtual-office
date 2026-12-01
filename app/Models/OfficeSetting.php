<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Small office-wide settings (key -> json). Key `music` holds the Spotify Jam link: {url, label}. */
#[Fillable(['key', 'value', 'updated_by'])]
class OfficeSetting extends Model
{
    use BelongsToWorkspace;

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function row(string $key): ?self
    {
        return static::where('key', $key)->first();
    }

    public static function get(string $key): mixed
    {
        return static::row($key)?->value;
    }

    public static function put(string $key, mixed $value, ?User $by = null): self
    {
        return static::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by?->id]);
    }
}
