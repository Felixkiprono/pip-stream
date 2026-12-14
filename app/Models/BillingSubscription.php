<?php

namespace App\Models;

use App\Models\Concerns\HasPrefixedId;
use App\Pipstream\Billing\Entitlements;
use Illuminate\Database\Eloquent\Model;

class BillingSubscription extends Model
{
    use HasPrefixedId;

    public const ID_PREFIX = 'bsub';

    protected $table = 'billing_subscriptions';

    protected $guarded = [];

    public const CREATED_AT = null;

    protected $casts = ['current_period_end' => 'datetime', 'grace_until' => 'datetime', 'canceled_at' => 'datetime',
        'last_event_at' => 'datetime', 'cancel_at_period_end' => 'boolean'];

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    /** Rules in App\Pipstream\Billing\Entitlements. */
    public function isEntitled(): bool
    {
        return in_array(Entitlements::state($this), ['lifetime', 'trial', 'active', 'canceling', 'grace'], true);
    }
}
