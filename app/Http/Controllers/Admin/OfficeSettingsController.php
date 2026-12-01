<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\OfficeSetting;
use App\Models\User;
use App\Support\TokenHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Office settings for its admins: name, timezone, shared plan, teams, admins, ownership. */
class OfficeSettingsController extends Controller
{
    /** Team colours: value => name shown in the picker. */
    public const ACCENT_NAMES = ['#75e6e2' => 'Teal', '#6590a3' => 'Steel', '#f0b35a' => 'Amber', '#e57a9a' => 'Rose', '#8fd17a' => 'Green', '#b39cf0' => 'Lilac', '#f08a62' => 'Orange', '#5fb0f0' => 'Sky'];

    public const ACCENTS = ['#75e6e2', '#6590a3', '#f0b35a', '#e57a9a', '#8fd17a', '#b39cf0', '#f08a62', '#5fb0f0'];

    public function show(Request $request): View
    {
        $workspace = $request->user()->workspace;

        return view('admin.office', [
            'workspace' => $workspace,
            'teams' => Company::withCount('users')->orderBy('id')->get(),
            'admins' => User::where('is_admin', true)->orderBy('name')->get(),
            'people' => User::orderBy('name')->get(),
            'isOwner' => $workspace->owner_id === $request->user()->id,
            'accents' => self::ACCENT_NAMES,
            'leaderboard' => TokenHistory::leaderboardEnabled(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'timezone' => ['required', 'timezone:all'],
            'shared_plan' => ['nullable', 'boolean'],
            'leaderboard' => ['nullable', 'boolean'],
        ]);

        $request->user()->workspace->forceFill([
            'name' => trim($data['name']),
            'timezone' => $data['timezone'],
            'shared_plan' => (bool) ($data['shared_plan'] ?? false),
        ])->save();
        OfficeSetting::put('leaderboard', ['enabled' => (bool) ($data['leaderboard'] ?? false)], $request->user());

        return back()->with('status', 'Office settings saved.');
    }

    public function storeTeam(Request $request): RedirectResponse
    {
        $data = $this->validateTeam($request);
        $slug = $this->uniqueTeamSlug($data['name']);
        Company::create(['name' => $data['name'], 'slug' => $slug, 'accent' => $data['accent']]);

        return back()->with('status', "Added the {$data['name']} team.");
    }

    public function updateTeam(Request $request, Company $team): RedirectResponse
    {
        $data = $this->validateTeam($request);
        $team->forceFill(['name' => $data['name'], 'accent' => $data['accent']])->save();

        return back()->with('status', "Saved the {$team->name} team.");
    }

    public function destroyTeam(Company $team): RedirectResponse
    {
        abort_if($team->users()->exists(), 422, 'Move everyone out of this team before removing it.');
        abort_if(Company::count() <= 1, 422, 'An office needs at least one team.');
        $team->delete();

        return back()->with('status', "Removed the {$team->name} team.");
    }

    public function setAdmin(Request $request, User $user): RedirectResponse
    {
        $make = $request->boolean('admin');
        abort_if(! $make && $user->id === $request->user()->workspace->owner_id, 422, 'The office owner is always an admin.');
        abort_if(! $make && $user->is($request->user()), 422, 'You cannot remove your own admin rights.');
        abort_if(! $make && ! $user->adminRightsRemovableBy($request->user()), 403, 'Only the office owner can take admin rights away from an admin.');
        $user->forceFill(['is_admin' => $make])->save();

        return back()->with('status', $make ? "{$user->name} is now an admin." : "{$user->name} is no longer an admin.");
    }

    public function moveTeam(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['company_id' => ['required', Rule::exists(Company::class, 'id')->where('workspace_id', $request->user()->workspace_id)]]);
        $user->forceFill(['company_id' => $data['company_id']])->save();

        return back()->with('status', "Moved {$user->name}.");
    }

    public function transfer(Request $request): RedirectResponse
    {
        $workspace = $request->user()->workspace;
        abort_unless($workspace->owner_id === $request->user()->id, 403, 'Only the office owner can hand over ownership.');
        $data = $request->validate(['user_id' => ['required', Rule::exists(User::class, 'id')->where('workspace_id', $workspace->id)]]);
        $to = User::findOrFail($data['user_id']);

        DB::transaction(function () use ($workspace, $to) {
            $to->forceFill(['is_admin' => true])->save();
            $workspace->forceFill(['owner_id' => $to->id])->save();
        });

        return back()->with('status', "{$to->name} now owns this office.");
    }

    /** @return array{name: string, accent: string} */
    private function validateTeam(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'not_regex:/[\p{Cc}\p{Cf}]/u'],
            'accent' => ['required', Rule::in(self::ACCENTS)],
        ]);

        return ['name' => trim($data['name']), 'accent' => $data['accent']];
    }

    private function uniqueTeamSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'team', 70, '');
        $slug = $base;
        for ($n = 2; Company::where('slug', $slug)->exists(); $n++) {
            $slug = "$base-$n";
        }

        return $slug;
    }
}
