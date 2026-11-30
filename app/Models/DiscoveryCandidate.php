<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A YouTube channel the discovery crawler has found, and what it decided about it.
 */
class DiscoveryCandidate extends Model
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const REVIEW = 'review';
    public const REJECTED = 'rejected';
    public const ERROR = 'error';

    protected $guarded = [];
    protected $casts = ['samples' => 'array', 'checked_at' => 'datetime'];

    public function artist()
    {
        return $this->belongsTo(Artist::class);
    }
}
