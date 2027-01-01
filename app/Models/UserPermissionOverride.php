<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserPermissionOverride extends Model
{
    protected $fillable = ['user_id', 'permission', 'allowed', 'set_by_user_id', 'sysop_protected'];

    protected $casts = ['allowed' => 'boolean', 'set_by_user_id' => 'integer', 'sysop_protected' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
