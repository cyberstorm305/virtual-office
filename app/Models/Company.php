<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'slug', 'accent'])]
class Company extends Model
{
    use BelongsToWorkspace;

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
