<?php

namespace App\Console\Commands;

use App\Models\Artist;
use App\Services\Crawl\ArtistUpdater;
use Illuminate\Console\Command;

class UpdateArtists extends Command
{
    protected $signature = 'music:updateartists
        {--artist=* : Only these artist ids}
        {--limit= : Artists to check this run (default: analyzer.update.artists_per_run)}
        {--dry-run : Report what would be added, but add nothing}';

    protected $description = 'Check artists for new albums and uploads, and add the ones that are piano music without vocals.';

    /**
     * This used to be limited to artists tagged "solo" with nothing ever rejected, because
     * there was no way to tell whether a new album had vocals. Every new album is now
     * listened to before it's added, so all usable artists are checked, least recently
     * checked first.
     */
    public function handle(ArtistUpdater $updater)
    {
        $updater->logTo(fn (string $line) => $this->line($line));

        $query = Artist::where('is_usable', 1)
            ->where(fn ($q) => $q->whereNotNull('spotify_id')->orWhereNotNull('youtube_id')->orWhereNotNull('soundcloud_id'));

        if ($this->option('artist')) {
            $query->whereIn('id', $this->option('artist'));
        } else {
            $query->orderByRaw('crawled_at IS NOT NULL')->orderBy('crawled_at')->orderBy('id')
                ->limit((int) ($this->option('limit') ?: config('analyzer.update.artists_per_run')));
        }

        $totals = ['albums' => 0, 'rejected' => 0, 'tracks' => 0, 'published' => 0];
        $artists = $query->get();
        foreach ($artists as $artist) {
            $this->line($artist->name);
            try {
                foreach ($updater->update($artist, (bool) $this->option('dry-run')) as $key => $value) {
                    $totals[$key] += $value;
                }
            } catch (\Throwable $e) {
                // One artist failing (a network error, an odd channel) shouldn't stop the run.
                $this->error("  {$artist->name}: {$e->getMessage()}");
            }
        }

        $this->info(sprintf(
            'Checked %d artist(s): %d album(s) added, %d rejected, %d track(s) imported, %d published.',
            count($artists), $totals['albums'], $totals['rejected'], $totals['tracks'], $totals['published']
        ));
        return 0;
    }
}
