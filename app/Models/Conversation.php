<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\PermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use InvalidArgumentException;

class Conversation extends Model
{
    use HasFactory;

    protected $hidden = ['staff_contact_id'];

    protected $fillable = [
        'user_a_id',
        'user_b_id',
        'last_message_at',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(static function (Conversation $conversation): void {
            $a = (int) $conversation->user_a_id;
            $b = (int) $conversation->user_b_id;

            if ($a === $b) {
                throw new InvalidArgumentException('Conversation participants must differ.');
            }

            if ($a > $b) {
                $conversation->user_a_id = $b;
                $conversation->user_b_id = $a;
            }
        });
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where(static function (Builder $inner) use ($userId): void {
            $inner->where('user_a_id', $userId)->orWhere('user_b_id', $userId);
        });
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $this->scopeForUser($query, (int) $user->id);
        if ($user->role !== User::ROLE_NEWBIE) {
            return PermissionService::allow($user, 'messages.access') ? $query : $query->whereRaw('1 = 0');
        }
        if (! self::acceptsStaffContact($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('staff_contact_id', '!=', $user->id)
            ->whereIn('staff_contact_id', User::query()->staff()->where('is_banned', false)
                ->where('is_disabled', false)->select('id'))
            ->where(static fn ($q) => $q->whereColumn('staff_contact_id', 'user_a_id')
                ->orWhereColumn('staff_contact_id', 'user_b_id'));
    }

    private static function acceptsStaffContact(User $user): bool
    {
        return $user->role === User::ROLE_NEWBIE && ! $user->isBanned() && ! $user->isDisabled()
            && ! UserPermissionOverride::query()->where('user_id', $user->id)
                ->where('permission', 'messages.access')->where('allowed', false)->exists();
    }

    public static function canOpenInbox(?User $user): bool
    {
        return $user !== null && ($user->role === User::ROLE_NEWBIE
            ? self::query()->visibleTo($user)->exists()
            : PermissionService::allow($user, 'messages.access'));
    }

    public static function canDeliver(User $sender, User $recipient, ?self $conversation = null): bool
    {
        if ($sender->is($recipient) || ($conversation !== null
            && (! $conversation->isParticipant($sender) || ! $conversation->isParticipant($recipient)))) {
            return false;
        }
        if ($sender->role === User::ROLE_NEWBIE) {
            return $conversation !== null && self::acceptsStaffContact($sender)
                && $recipient->isStaff() && PermissionService::allow($recipient, 'messages.access')
                && (int) $conversation->getAttribute('staff_contact_id') === (int) $recipient->id;
        }

        return PermissionService::allow($sender, 'messages.access')
            && ($recipient->role === User::ROLE_NEWBIE
                ? $sender->isStaff() && self::acceptsStaffContact($recipient)
                : PermissionService::allow($recipient, 'messages.access'));
    }

    public function userA(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_a_id');
    }

    public function userB(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_b_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function lastMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    public function isParticipant(User $user): bool
    {
        $userId = $user->getKey();

        return $userId === (int) $this->user_a_id || $userId === (int) $this->user_b_id;
    }

    public function otherParticipantId(int $userId): int
    {
        if ((int) $this->user_a_id === $userId) {
            return (int) $this->user_b_id;
        }

        if ((int) $this->user_b_id === $userId) {
            return (int) $this->user_a_id;
        }

        throw new InvalidArgumentException('User is not part of this conversation.');
    }
}
