<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Google identity (its "sub") that opens one PipStream account. */
class SocialAccount extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'provider', 'provider_id', 'email', 'last_used_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
