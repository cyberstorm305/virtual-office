<?php

namespace App\Support\Tenancy;

use App\Models\Workspace;
use Illuminate\Support\Facades\Auth;

/**
 * Which workspace this request (or command) is working in.
 *
 * Resolution order: an explicit set() (pairing, console, tests) wins; otherwise the signed-in identity on
 * the default guard (a User for web, a Device for the helper API), read with hasUser() so resolving it
 * never triggers a user lookup (which would recurse through the scope).
 *
 * acrossAll() is the only way to read tenant data with no workspace: prune jobs, the invite and pairing
 * lookups, and later the platform admin. Bound as a scoped singleton (one per request / per test).
 */
class CurrentWorkspace
{
    private ?int $explicit = null;

    private int $bypass = 0;

    /** @var (\Closure(): ?int)|null */
    private ?\Closure $fallback = null;

    /** @param  bool  $useFallback  false for identity lookups, which must never be narrowed by the test fallback */
    public function id(bool $useFallback = true): ?int
    {
        if ($this->explicit !== null) {
            return $this->explicit;
        }

        if (Auth::hasUser()) {
            $id = Auth::user()->workspace_id ?? null;

            return $id === null ? null : (int) $id;
        }

        return $useFallback && $this->fallback !== null ? ($this->fallback)() : null;
    }

    /**
     * Tests only: the workspace used when nothing else applies (no explicit set, nobody signed in), so
     * single-office tests can create rows without ceremony. Isolation tests switch it off.
     *
     * @param  (\Closure(): ?int)|null  $fallback
     */
    public function setFallback(?\Closure $fallback): void
    {
        $this->fallback = $fallback;
    }

    public function get(): ?Workspace
    {
        $id = $this->id();

        return $id === null ? null : Workspace::find($id);
    }

    public function set(Workspace|int|null $workspace): void
    {
        $this->explicit = $workspace instanceof Workspace ? $workspace->getKey() : $workspace;
    }

    public function bypassed(): bool
    {
        return $this->bypass > 0;
    }

    /**
     * Run $callback with workspace scoping switched off (nestable).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function acrossAll(callable $callback): mixed
    {
        $this->bypass++;
        try {
            return $callback();
        } finally {
            $this->bypass--;
        }
    }
}
