<?php

namespace App\Models\Concerns;

use App\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\MissingWorkspace;
use App\Support\Tenancy\WorkspaceScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row that belongs to one workspace: every query is limited to the current workspace and new rows
 * are stamped with it. Raw upserts/inserts bypass Eloquent events, so they must set workspace_id
 * themselves. Models override workspaceScopeIsStrict() only for identity lookups (User, Device).
 */
trait BelongsToWorkspace
{
    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope(new WorkspaceScope);

        static::creating(function ($model) {
            if ($model->workspace_id !== null) {
                return;
            }
            $id = app(CurrentWorkspace::class)->id();
            if ($id === null) {
                throw MissingWorkspace::for($model::class);
            }
            $model->workspace_id = $id;
        });
    }

    public static function workspaceScopeIsStrict(): bool
    {
        return true;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
