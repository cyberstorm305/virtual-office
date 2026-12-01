<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class WorkspaceScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $current = app(CurrentWorkspace::class);
        if ($current->bypassed()) {
            return;
        }

        $id = $current->id(useFallback: $model::workspaceScopeIsStrict());
        if ($id === null) {
            // Identity models (User, Device) must stay findable before anyone is signed in: login,
            // account recovery and Sanctum's token lookup. Everything else fails closed.
            if ($model::workspaceScopeIsStrict()) {
                throw MissingWorkspace::for($model::class);
            }

            return;
        }

        $builder->where($model->qualifyColumn('workspace_id'), $id);
    }
}
