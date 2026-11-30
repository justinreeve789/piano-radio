<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What the audio analyzer heard in a track: is it piano, does it have vocals, and the
 * measurements that go beyond Spotify's twelve features.
 */
class TrackAnalysis extends Model
{
    public const ACCEPT = 'accept';
    public const REVIEW = 'review';
    public const REJECT = 'reject';
    public const PENDING = 'pending'; // imported by a crawler, not listened to yet

    protected $table = 'track_analysis';
    protected $primaryKey = 'track_id';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = ['gated' => 'boolean', 'reviewed_at' => 'datetime'];

    public function track()
    {
        return $this->belongsTo(Track::class);
    }
}
