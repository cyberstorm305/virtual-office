<?php

namespace App\Support\Tenancy;

use RuntimeException;

/** A workspace-scoped model was queried or created with no current workspace (fail closed). */
class MissingWorkspace extends RuntimeException
{
    public static function for(string $model): self
    {
        return new self("No current workspace while using {$model}. Set one, or use CurrentWorkspace::acrossAll() on purpose.");
    }
}
