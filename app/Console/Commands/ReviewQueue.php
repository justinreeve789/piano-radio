<?php

namespace App\Console\Commands;

use App\Models\Track;
use App\Models\TrackAnalysis;
use Illuminate\Console\Command;

class ReviewQueue extends Command
{
    protected $signature = 'music:review
        {--approve=* : Publish these track ids}
        {--reject=* : Keep these track ids unpublished}
        {--rejected : List rejected tracks instead of the ones held for review}
        {--limit=50}';

    protected $description = 'List crawled tracks the analyzer was unsure about, and approve or reject them.';

    public function handle()
    {
        foreach (['approve' => true, 'reject' => false] as $option => $usable) {
            foreach ($this->option($option) as $id) {
                $track = Track::find($id);
                $analysis = TrackAnalysis::find($id);
                if (!$track || !$analysis) {
                    $this->error("Track {$id} has no analysis.");
                    continue;
                }
                $track->is_usable = $usable;
                $track->save();
                // A person's decision outranks the analyzer's from here on.
                $analysis->verdict = $usable ? TrackAnalysis::ACCEPT : TrackAnalysis::REJECT;
                $analysis->reviewed_at = now();
                $analysis->save();
                $this->info(($usable ? 'Published' : 'Rejected') . ": {$track->name}");
            }
        }
        if ($this->option('approve') || $this->option('reject')) {
            return 0;
        }

        $verdict = $this->option('rejected') ? TrackAnalysis::REJECT : TrackAnalysis::REVIEW;
        $rows = TrackAnalysis::with('track')
            ->where('verdict', $verdict)->where('gated', true)->whereNull('reviewed_at')
            ->orderBy('track_id')->limit((int) $this->option('limit'))->get();

        $this->table(['track', 'name', 'piano', 'vocals', 'why', 'listen'], $rows->map(fn ($a) => [
            $a->track_id,
            mb_strimwidth($a->track->name ?? '?', 0, 40, '…'),
            $a->piano,
            $a->vocals,
            $a->reason,
            $a->analyzed_source ? 'https://youtu.be/' . $a->analyzed_source : '',
        ]));
        $this->line('Approve with: php artisan music:review --approve=ID   Reject with: --reject=ID');
        return 0;
    }
}
