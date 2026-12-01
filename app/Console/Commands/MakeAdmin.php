<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MakeAdmin extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'office:make-admin';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create an admin account for the office from interactive prompts';

    /**
     * Execute the console command.
     */
    public function handle(CurrentWorkspace $current): int
    {
        // One office (the usual self-hosted install): use it without asking.
        $workspace = Workspace::count() === 1 ? Workspace::first() : null;
        $workspaceSlug = $workspace?->slug ?? Str::lower(trim((string) $this->ask('Office (workspace slug)', Workspace::orderBy('id')->value('slug'))));
        $workspace ??= Workspace::where('slug', $workspaceSlug)->first();

        if (! $workspace) {
            $this->error("Unknown office \"{$workspaceSlug}\". No user was created.");

            return self::FAILURE;
        }

        $current->set($workspace);

        $email = Str::lower(trim((string) $this->ask('Email')));
        $name = $this->ask('Name');
        // One team: use it. Several: ask which (by slug), offering the first.
        $teams = Company::orderBy('id')->pluck('slug');
        $slug = $teams->count() === 1 ? $teams->first() : Str::lower(trim((string) $this->ask('Team', $teams->first())));
        $password = $this->secret('Password');
        $confirmation = $this->secret('Confirm password');

        if ($password !== $confirmation) {
            $this->error('The passwords do not match. No user was created.');

            return self::FAILURE;
        }

        $company = Company::where('slug', $slug)->first();

        if (! $company) {
            $this->error("Unknown team \"{$slug}\". No user was created.");

            return self::FAILURE;
        }

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password],
            [
                'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
                'name' => ['required', 'string', 'max:60'],
                'password' => ['required', 'string', 'min:12'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'company_id' => $company->id,
        ]);
        $user->is_admin = true;
        $user->email_verified_at = now(); // created by someone with server access
        $user->save();

        // The first admin of a new office owns it (owners can't be removed and can hand the office over).
        if ($workspace->owner_id === null) {
            $workspace->forceFill(['owner_id' => $user->id])->save();
        }

        $this->info("Admin user created: {$user->email}");

        return self::SUCCESS;
    }
}
