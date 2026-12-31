<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TorrentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $type
 * @property int|float|string $size
 * @property int|null $seeders
 * @property int|null $leechers
 * @property int|null $times_completed
 * @property bool $is_freeleech
 * @property \App\Enums\TorrentStatus $status
 * @property bool $is_approved
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \App\Models\User|null $uploader
 * @property \App\Models\Category|null $category
 */
class Torrent extends Model
{
    use HasFactory;

    public const STATUS_PENDING = TorrentStatus::Pending->value;

    public const STATUS_PUBLISHED = TorrentStatus::Published->value;

    public const STATUS_APPROVED = self::STATUS_PUBLISHED;

    public const STATUS_REJECTED = TorrentStatus::Rejected->value;

    public const STATUS_SOFT_DELETED = TorrentStatus::SoftDeleted->value;

    protected $fillable = [
        'user_id',
        'category_id',
        'name',
        'slug',
        'info_hash',
        'storage_path',
        'size_bytes',
        'file_count',
        'files_count',
        'type',
        'source',
        'resolution',
        'codecs',
        'tags',
        'description',
        'nfo_text',
        'nfo_storage_path',
        'imdb_id',
        'tmdb_id',
        'seeders',
        'leechers',
        'completed',
        'is_visible',
        'is_approved',
        'is_banned',
        'ban_reason',
        'is_freeleech',
        'status',
        'published_at',
        'moderated_by',
        'moderated_at',
        'moderated_reason',
        'original_filename',
        'uploaded_at',
    ];

    protected $attributes = [
        'status' => TorrentStatus::Pending->value,
    ];

    protected $hidden = ['swarm_cutoff', 'swarm_recounted_at', 'swarm_timeout'];

    protected $casts = [
        'size_bytes' => 'integer',
        'file_count' => 'integer',
        'files_count' => 'integer',
        'seeders' => 'integer',
        'leechers' => 'integer',
        'completed' => 'integer',
        'is_visible' => 'boolean',
        'is_approved' => 'boolean',
        'is_banned' => 'boolean',
        'is_freeleech' => 'boolean',
        'category_id' => 'integer',
        'codecs' => 'array',
        'tags' => 'array',
        'uploaded_at' => 'datetime',
        'status' => TorrentStatus::class,
        'published_at' => 'datetime',
        'moderated_at' => 'datetime',
    ];

    public function setInfoHashAttribute(string $value): void
    {
        $this->attributes['info_hash'] = strtoupper($value);
    }

    /**
     * Use slug for implicit route model binding (/torrents/{torrent}).
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }

    public function isDisplayable(): bool
    {
        return $this->isVisible();
    }

    public function isVisible(): bool
    {
        return (bool) $this->is_visible && $this->isApproved() && ! $this->isBanned();
    }

    public function isPending(): bool
    {
        return $this->status === TorrentStatus::Pending;
    }

    public function isApproved(): bool
    {
        // Support both legacy "status" and boolean "is_approved".
        // If the schema has is_approved, it must be true and status must be approved.
        $hasIsApprovedColumn = Schema::hasColumn($this->getTable(), 'is_approved');

        if ($hasIsApprovedColumn) {
            return (bool) $this->is_approved && $this->status === TorrentStatus::Published;
        }

        // Fallback if the column does not exist (for example older schema/test setup)
        return $this->status === TorrentStatus::Published;
    }

    public function isRejected(): bool
    {
        return $this->status === TorrentStatus::Rejected;
    }

    public function isSoftDeleted(): bool
    {
        return $this->status === TorrentStatus::SoftDeleted;
    }

    public function isBanned(): bool
    {
        return (bool) $this->is_banned || $this->isSoftDeleted();
    }

    /**
     * Scope for torrents that may be shown publicly (front page/index).
     */
    public function scopeDisplayable(Builder $query): Builder
    {
        return $this->scopeVisible($query);
    }

    /**
     * Base scope for "visible" torrents.
     *
     * Only published, approved, explicitly visible, non-banned torrents.
     * This is the shared public listing scope for Home, Browse, API and RSS.
     */
    public function scopeVisible(Builder $query): Builder
    {
        $query = $query
            ->where('status', TorrentStatus::Published->value)
            ->where('is_banned', false)
            ->where('is_visible', true);

        if (Schema::hasColumn($this->getTable(), 'is_approved')) {
            $query->where('is_approved', true);
        }

        return $query;
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', TorrentStatus::Pending->value);
    }

    public function scopeModerated(Builder $query): Builder
    {
        return $query->where('status', '!=', TorrentStatus::Pending->value);
    }

    public function canBeModerated(): bool
    {
        return $this->status->isModeratable();
    }

    public function metadata(): HasOne
    {
        return $this->hasOne(TorrentMetadata::class);
    }

    public function externalMetadata(): HasOne
    {
        return $this->hasOne(TorrentExternalMetadata::class);
    }

    public function peers(): HasMany
    {
        return $this->hasMany(Peer::class);
    }

    public function userTorrents(): HasMany
    {
        return $this->hasMany(UserTorrent::class);
    }

    public function torrentUserStats(): HasMany
    {
        return $this->hasMany(TorrentUserStat::class);
    }

    public static function storagePathForHash(string $infoHash): string
    {
        return 'torrents/'.strtoupper($infoHash).'.torrent';
    }

    public function torrentStoragePath(): string
    {
        return $this->storage_path ?? self::storagePathForHash($this->info_hash);
    }

    public function torrentFilePath(): string
    {
        $disk = (string) config('upload.torrents.disk', 'torrents');

        return Storage::disk($disk)->path($this->torrentStoragePath());
    }

    public function hasTorrentFile(): bool
    {
        $disk = (string) config('upload.torrents.disk', 'torrents');

        return Storage::disk($disk)->exists($this->torrentStoragePath());
    }

    public function nfoStoragePath(): ?string
    {
        return $this->nfo_storage_path;
    }

    public function hasStoredNfo(): bool
    {
        if ($this->nfo_storage_path === null) {
            return false;
        }

        $disk = (string) config('upload.nfo.disk', 'nfo');

        return Storage::disk($disk)->exists($this->nfo_storage_path);
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = max(0, (int) ($this->size_bytes ?? 0));
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        $unitIndex = 0;

        while ($bytes >= 1024 && $unitIndex < count($units) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        $precision = $unitIndex === 0 ? 0 : 2;

        return number_format($bytes, $precision).' '.$units[$unitIndex];
    }

    public function uploadedAtForDisplay(): ?Carbon
    {
        $timestamp = $this->uploaded_at ?? $this->created_at;

        if ($timestamp === null) {
            return null;
        }

        return Carbon::instance($timestamp);
    }
}
