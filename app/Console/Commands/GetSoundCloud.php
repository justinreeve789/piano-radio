<?php

namespace App\Console\Commands;

use App\Models\Artist;
use App\Models\Track;
use App\Models\TrackSource;
use App\Models\TrackSourcesRetrievalAttempt;
use App\Services\Crawl\CatalogImporter;
use App\Services\Crawl\SoundCloudClient;
use Illuminate\Console\Command;

class GetSoundCloud extends Command
{
    protected $signature = 'music:getsoundcloud
        {--artistid= : Only tracks by this artist id}
        {--trackid= : Only this track id}
        {--random : In random order}
        {--newest : Newest tracks first}
        {--missing : Only tracks with no YouTube video either (nothing to play them from yet)}
        {--limit=500 : Most tracks to search for in one run}';

    protected $description = 'Find tracks\' SoundCloud uploads: the same artist and title, a length within a few seconds, and playable in full.';

    public function handle(SoundCloudClient $soundcloud, CatalogImporter $importer)
    {
        $query = Track::whereDoesntHave('trackSources', fn ($q) => $q->where('type', 'soundcloud'))
            ->whereNotIn('id', TrackSourcesRetrievalAttempt::where('type', 'soundcloud')->select('track_id'))
            ->whereNotNull('artist_id');

        if ($this->option('artistid')) {
            $query->where('artist_id', $this->option('artistid'));
        }
        if ($this->option('trackid')) {
            $query->where('id', $this->option('trackid'));
        }
        if ($this->option('missing')) {
            $query->whereDoesntHave('trackSources', fn ($q) => $q->where('type', 'youtube'));
        }
        if ($this->option('random')) {
            $query->inRandomOrder();
        } elseif ($this->option('newest')) {
            $query->orderBy('created_at', 'desc');
        } else {
            $query->orderBy('id');
        }

        $found = 0;
        $searched = 0;
        foreach ($query->limit((int) $this->option('limit'))->cursor() as $track) {
            $artist = Artist::find($track->artist_id);
            if (!$artist) {
                continue;
            }

            try {
                $upload = $soundcloud->findTrack($artist->name, $track->name, (int) $track->duration_ms);
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());
                return 1; // SoundCloud is unreachable; try again on the next run
            }
            $searched++;

            if ($upload && !TrackSource::where('type', 'soundcloud')->where('external_id', $upload['id'])->exists()) {
                $importer->soundcloudSource($track, $artist, $upload);
                $found++;
                $this->line(sprintf('%s - %s: %s', $artist->name, $track->name, $upload['url']));
            }

            // Searched once; a track isn't looked for again.
            $attempt = new TrackSourcesRetrievalAttempt();
            $attempt->track_id = $track->id;
            $attempt->type = 'soundcloud';
            $attempt->save();
        }

        $this->info(sprintf('Searched for %d track(s); found %d on SoundCloud.', $searched, $found));
        return 0;
    }
}
