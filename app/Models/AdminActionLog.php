<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminActionLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
    ];

    /**
     * Record an admin action against a user.
     *
     * A null admin means the action was taken by the console operator.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function record(string $action, ?int $targetUserId = null, array $meta = [], ?int $adminId = null): self
    {
        return self::create([
            'admin_id' => $adminId,
            'action' => $action,
            'target_user_id' => $targetUserId,
            'meta' => $meta ?: null,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }
}
