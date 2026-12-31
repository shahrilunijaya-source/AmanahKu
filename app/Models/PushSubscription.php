<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A browser or Home Screen app that agreed to Web Push for one user. Not tenant-scoped:
 * the device belongs to the person, whichever workspace they are in.
 */
class PushSubscription extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['reminded_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The unique key for an endpoint, which is too long to index as it is. */
    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }
}
