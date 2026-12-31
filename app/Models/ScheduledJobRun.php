<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Last run of one scheduled job (see App\Support\ScheduleHealth). Platform-wide, not tenant data.
 *
 * @property string $name
 * @property Carbon|null $ran_at
 * @property bool $ok
 * @property Carbon $created_at
 */
class ScheduledJobRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['ran_at' => 'datetime', 'ok' => 'boolean'];
    }
}
