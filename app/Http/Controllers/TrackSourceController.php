<?php

namespace App\Http\Controllers;

use App\Models\TrackSource;
use App\Models\TrackSourcesFailedAttempt;
use Illuminate\Http\Request;

class TrackSourceController extends Controller
{
    /**
     * The player reports a source it couldn't play: ?source_type=soundcloud&source_id=123,
     * or ?youtube_id=abc (what older players send). The failure is recorded; track:clean
     * decides what to do about it.
     */
    public function delete(Request $request) {
        $type = $request->get('source_type');
        $id = $request->get('source_id');
        if (!$type && $request->get('youtube_id')) {
            $type = 'youtube';
            $id = $request->get('youtube_id');
        }
        if (!in_array($type, ['youtube', 'soundcloud'], true) || !$id) {
            return;
        }

        $ts = TrackSource::where('type', $type)->where('external_id', $id)->first();
        if ($ts) {
            $tsfa = new TrackSourcesFailedAttempt();
            $tsfa->track_source_id = $ts->id;
            $tsfa->ip = $request->ip();
            $tsfa->save();
        }
    }
}
