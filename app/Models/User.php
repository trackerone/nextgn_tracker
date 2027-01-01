<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Tracker\PasskeyService;
use App\Services\Tracker\UserRatioBalance;
use App\Support\Roles\RoleLevel;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property string|null $role
 * @property string $email
 * @property string $name
 * @property string $public_slug
 * @property string $passkey
 * @property string|null $rss_token
 * @property bool $is_banned
 * @property bool $is_disabled
 * @property bool $announce_rate_limit_exceeded
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property \Carbon\Carbon|null $two_factor_confirmed_at
 * @property \Carbon\Carbon|null $last_announce_at
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory;
    use MustVerifyEmailTrait;
    use Notifiable;
    use TwoFactorAuthenticatable;

    public const ROLE_NEWBIE = 'newbie';

    public const ROLES = [self::ROLE_NEWBIE, self::ROLE_USER, self::ROLE_POWER_USER, self::ROLE_UPLOADER, self::ROLE_MODERATOR, self::ROLE_ADMIN, self::ROLE_SYSOP];

    public const ROLE_USER = 'user';

    public const ROLE_POWER_USER = 'power_user';

    public const ROLE_UPLOADER = 'uploader';

    public const ROLE_MODERATOR = 'moderator';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_SYSOP = 'sysop';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'invited_by_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'installation_sysop',
        'promotion_blocked',
        'session_generation',
        'passkey',
        'rss_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_banned' => 'boolean',
        'is_disabled' => 'boolean',
        'is_staff' => 'boolean',
        'last_announce_at' => 'datetime',
        'announce_rate_limit_exceeded' => 'boolean',
        'two_factor_confirmed_at' => 'datetime',
    ];

    protected $attributes = [
        'is_banned' => false,
        'is_disabled' => false,
    ];

    protected static function booted(): void
    {
        static::updating(static function (User $user): void {
            if ($user->isDirty('role') && $user->role === self::ROLE_NEWBIE) {
                $user->setAttribute('promotion_blocked', true);
            }

            if ($user->isDirty('password')) {
                $user->setAttribute('session_generation', bin2hex(random_bytes(16)));
            }
        });

        static::creating(function (User $user): void {
            $attributes = $user->getAttributes();

            // Only set a default role if role was NOT explicitly provided (tests can set role=null).
            if (! array_key_exists('role', $attributes)) {
                $user->forceFill([
                    'role' => self::ROLE_NEWBIE,
                ]);
            }

            if (
                Schema::hasColumn($user->getTable(), 'passkey')
                && (! array_key_exists('passkey', $attributes)
                    || ! is_string($user->passkey)
                    || $user->passkey === '')
            ) {
                app(PasskeyService::class)->assign($user);
            }

            if (
                Schema::hasColumn($user->getTable(), 'public_slug')
                && (! array_key_exists('public_slug', $attributes)
                    || ! is_string($user->public_slug)
                    || $user->public_slug === '')
            ) {
                $user->forceFill([
                    'public_slug' => self::makeUniquePublicSlug($user->name),
                ]);
            }
        });
    }

    public static function makePublicSlug(string $name): string
    {
        $slug = Str::slug($name);

        if ($slug === '') {
            $slug = 'user';
        }

        if (ctype_digit($slug)) {
            $slug = 'user-'.$slug;
        }

        return $slug;
    }

    public static function makeUniquePublicSlug(string $name): string
    {
        $base = self::makePublicSlug($name);
        $slug = $base;
        $counter = 2;

        while (self::query()->where('public_slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    public function publicProfileRouteKey(): string
    {
        return (string) $this->public_slug;
    }

    public function generateRssToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::query()->where('rss_token', $token)->exists());

        return $token;
    }

    public function rotateRssToken(): string
    {
        $token = $this->generateRssToken();

        $this->forceFill([
            'rss_token' => $token,
        ])->save();

        return $token;
    }

    public function sendEmailVerificationNotification(): void
    {
        if (! Route::has('verification.verify')) {
            return;
        }

        $this->notify(new VerifyEmail);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invited_by_id');
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    public function userTorrents(): HasMany
    {
        return $this->hasMany(UserTorrent::class);
    }

    public function userStat(): HasOne
    {
        return $this->hasOne(UserStat::class);
    }

    public function torrentUserStats(): HasMany
    {
        return $this->hasMany(TorrentUserStat::class);
    }

    public function sentInvites(): HasMany
    {
        return $this->hasMany(Invite::class, 'inviter_user_id');
    }

    public function snatches(): HasMany
    {
        return $this->userTorrents();
    }

    public function following(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'user_follows', 'follower_id', 'following_id')->withTimestamps();
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'user_follows', 'following_id', 'follower_id')->withTimestamps();
    }

    public function torrentFollows(): HasMany
    {
        return $this->hasMany(TorrentFollow::class);
    }

    public function rssFeedPresets(): HasMany
    {
        return $this->hasMany(RssFeedPreset::class);
    }

    public function notificationWatchPresets(): HasMany
    {
        return $this->hasMany(NotificationWatchPreset::class);
    }

    public function torrentWatchNotifications(): HasMany
    {
        return $this->hasMany(TorrentWatchNotification::class);
    }

    public function scopeStaff(Builder $query): Builder
    {
        return $query->whereIn('role', [self::ROLE_MODERATOR, self::ROLE_ADMIN, self::ROLE_SYSOP]);
    }

    public function isStaff(): bool
    {
        return $this->isModerator();
    }

    public function isModerator(): bool
    {
        return $this->role === self::ROLE_MODERATOR || $this->isAdmin();
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN || $this->isSysop();
    }

    public function enforceAdminTwoFactor(): bool
    {
        return (bool) $this->getAttribute('installation_sysop') || config('security.admin_two_factor.required', true);
    }

    public function isSysop(): bool
    {
        return $this->role === self::ROLE_SYSOP;
    }

    public function isBanned(): bool
    {
        return (bool) $this->is_banned;
    }

    public function isDisabled(): bool
    {
        return (bool) $this->is_disabled;
    }

    public function roleLevel(): int
    {
        return RoleLevel::levelForUser($this);
    }

    public function ensurePasskey(): string
    {
        if ($this->passkey) {
            return (string) $this->passkey;
        }

        return app(PasskeyService::class)->generate($this);
    }

    public function getAnnounceUrlAttribute(): string
    {
        $announceConfig = (string) config('tracker.announce_url', '/announce/%s');
        $passkey = $this->ensurePasskey();

        if (str_contains($announceConfig, '%s')) {
            return sprintf($announceConfig, $passkey);
        }

        $baseUrl = rtrim($announceConfig, '/');

        return $baseUrl.'/'.$passkey;
    }

    public function totalUploaded(): int
    {
        return app(UserRatioBalance::class)->totals($this)['uploaded'];
    }

    public function totalDownloaded(): int
    {
        return app(UserRatioBalance::class)->totals($this)['downloaded'];
    }

    public function ratio(): ?float
    {
        return app(UserRatioBalance::class)->totals($this)['ratio'];
    }

    public function userClass(): string
    {
        // A member's earned class is calculated solely from account status,
        // ratio and tenure; operational roles do not replace it.
        if ($this->isDisabled()) {
            return 'Disabled';
        }

        /** @var \App\Services\Settings\RatioSettings $ratioSettings */
        $ratioSettings = app(\App\Services\Settings\RatioSettings::class);

        $ratio = $this->ratio();
        $tenureEnabled = $ratioSettings->tenureEnabled();

        // Preserve Leech classification for accounts below the minimum ratio.
        if ($ratio !== null && $ratio < $ratioSettings->userMinRatio()) {
            return 'Leech';
        }

        // When enabled, membership age is an additional condition for promotion.
        if ($tenureEnabled && ! $this->hasMinimumMembershipMonths($ratioSettings->userMinMonths())) {
            return 'Newbie';
        }

        if ($ratio === null) {
            return 'User';
        }

        $totalDownloaded = $this->totalDownloaded();

        return match (true) {
            $ratio >= $ratioSettings->eliteMinRatio()
                && (! $tenureEnabled || $this->hasMinimumMembershipMonths($ratioSettings->eliteMinMonths())) => 'Elite',

            $ratio >= $ratioSettings->powerUserMinRatio()
                && $totalDownloaded >= $ratioSettings->powerUserMinDownloaded()
                && (! $tenureEnabled || $this->hasMinimumMembershipMonths($ratioSettings->powerUserMinMonths())) => 'Power User',

            default => 'User',
        };
    }

    private function hasMinimumMembershipMonths(int $months): bool
    {
        return $months <= 0
            || ($this->created_at !== null
                && $this->created_at->lessThanOrEqualTo(now()->subMonthsNoOverflow($months)));
    }

    /**
     * The public header badge shows the member's earned class, unless they
     * hold a named operational role. This never grants or changes permissions.
     */
    public function headerClassLabel(): string
    {
        if ($this->isSysop()) {
            return 'Sysop';
        }

        if ($this->isAdmin()) {
            return 'Admin';
        }

        if ($this->isModerator()) {
            return 'Moderator';
        }

        if ($this->role === self::ROLE_UPLOADER) {
            return 'Uploader';
        }

        return $this->userClass();
    }

    public function getRoleLabelAttribute(): string
    {
        return Str::of($this->resolveRoleIdentifier() ?? self::ROLE_USER)
            ->replace('_', ' ')
            ->title()
            ->toString();
    }

    public function resolveRoleIdentifier(): ?string
    {
        return in_array($this->role, self::ROLES, true) ? $this->role : null;
    }
}
