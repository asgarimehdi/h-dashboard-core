<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One `backup:create` attempt (issue #2056).
 *
 * The newest row is what the backup page shows.
 *
 * @property int $id
 * @property string $status
 * @property string|null $message
 * @property string|null $archive
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BackupRun extends Model
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILURE = 'failure';

    /**
     * The archive was written but reported incomplete (issue #2332). No
     * current export path produces this status; the constant stays so
     * historical rows keep their meaning.
     */
    public const STATUS_WARNING = 'warning';

    protected $fillable = [
        'status',
        'message',
        'archive',
    ];

    /**
     * The newest attempt, or null before the first scheduled run.
     */
    public static function latestRun(): ?self
    {
        $run = static::query()->latest('id')->first();

        return $run instanceof self ? $run : null;
    }
}
