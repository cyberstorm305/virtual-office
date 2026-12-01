<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Notifications\InvitationNotification;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

#[Fillable(['email', 'token_hash', 'invited_by', 'expires_at', 'company_id'])]
class Invitation extends Model
{
    use BelongsToWorkspace;

    public const VALID_DAYS = 7;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * Create an invitation. Only the token hash is stored; the plain token
     * exists only inside the returned URL.
     *
     * @return array{invitation: Invitation, url: string}
     */
    public static function issue(string $email, User $by, Company $company): array
    {
        $email = Str::lower(trim($email));
        $token = Str::random(48);

        $invitation = static::create([
            'email' => $email,
            'token_hash' => static::hashToken($token),
            'invited_by' => $by->id,
            'company_id' => $company->id,
            'expires_at' => now()->addDays(self::VALID_DAYS),
        ]);

        $url = route('invite.show', $token);

        if (config('office.mail_enabled')) {
            try {
                Notification::route('mail', $email)->notify(new InvitationNotification($url));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['invitation' => $invitation, 'url' => $url];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isUsable(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }
}
