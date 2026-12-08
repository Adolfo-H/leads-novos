<?php

namespace App\Models;

use App\Notifications\ExportControlResetPassword;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $commercial_role
 * @property string|null $hubspot_owner_id
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'email',
    'password',
    'hubspot_owner_id',
])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    public const ROLE_MANAGER = 'manager';

    public const ROLE_SELLER = 'seller';

    // Non-operational state; removed identities remain for historical relations.
    public const ROLE_REMOVED = 'removed';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Notificação de recuperação personalizada, mantendo o token do Fortify.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(
            new ExportControlResetPassword((string) $token)
        );
    }

    public function isCommercialManager(): bool
    {
        return $this->commercial_role
            === self::ROLE_MANAGER;
    }

    public function isCommercialSeller(): bool
    {
        return $this->commercial_role
            === self::ROLE_SELLER;
    }

    public function isAccessRemoved(): bool
    {
        return $this->commercial_role === self::ROLE_REMOVED;
    }

    public function commercialRoleLabel(): string
    {
        if ($this->isAccessRemoved()) {
            return 'Acesso removido';
        }

        return $this->isCommercialManager()
            ? 'Gestor'
            : 'Vendedor';
    }

    /**
     * @return HasMany<CompanyLeadWorkState, $this>
     */
    public function leadWorkStates(): HasMany
    {
        return $this->hasMany(
            CompanyLeadWorkState::class,
            'assigned_user_id'
        );
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
