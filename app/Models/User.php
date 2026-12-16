<?php

namespace App\Models;

use App\Models\Concerns\HasPrefixedId;
use App\Notifications\ResetPassword;
use App\Pipstream\Accounts;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasPrefixedId, Notifiable;

    public const ID_PREFIX = 'usr';

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed', 'kill_switch' => 'boolean', 'founding_number' => 'integer', 'last_seen_at' => 'datetime', 'terms_accepted_at' => 'datetime', 'sessions_revoked_at' => 'datetime', 'has_password' => 'boolean', 'hide_noise' => 'boolean'];
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['admin', 'superadmin'], true);
    }

    /** Platform settings (email keys) and other admins' roles. */
    public function isSuperadmin(): bool
    {
        return $this->role === 'superadmin';
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        Accounts::mailNow($this, new ResetPassword($token));
    }

    /** RESEND_TEST_TO / Admin → Email "send all mail to": testing before the domain is verified (as in NanoDeploi). */
    public function routeNotificationForMail(): string
    {
        return config('mail.resend_test_to') ?: $this->email;
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function telegramAccounts(): HasMany
    {
        return $this->hasMany(TelegramAccount::class);
    }

    public function brokerAccounts(): HasMany
    {
        return $this->hasMany(BrokerAccount::class);
    }

    public function copyRules(): HasMany
    {
        return $this->hasMany(CopyRule::class);
    }

    public function billing(): HasOne
    {
        return $this->hasOne(BillingSubscription::class);
    }

    public function notificationPrefs(): HasMany
    {
        return $this->hasMany(NotificationPref::class);
    }
}
