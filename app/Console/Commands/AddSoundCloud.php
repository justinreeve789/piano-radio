<?php

namespace App\Console\Commands;

use App\Models\Artist;
use App\Models\ArtistSite;
use App\Services\Crawl\ArtistUpdater;
use App\Services\Crawl\CatalogImporter;
use App\Services\Crawl\SoundCloudClient;
use Illuminate\Console\Command;

class AddSoundCloud extends Command
{
    protected $signature = 'music:addsoundcloud
        {url* : soundcloud.com links to an artist, an album or playlist, or a track}
        {--artist= : Add to this artist id instead of finding or creating one}
        {--tag=* : Tag the artist (solo, instrumental, christmas, ...)}
        {--limit= : Most recent uploads to import for an artist (default analyzer.soundcloud.import_limit)}
        {--trust : Publish every playable track straight away; the analysis is only information}
        {--later : Import now, and leave listening to the nightly music:analyze run}
        {--dry-run : Report what would be imported, but import nothing}';

    protected $description = 'Import a SoundCloud artist, album or track. Tracks are listened to and published if they are piano music without vocals.';

    public function handle(SoundCloudClient $soundcloud, CatalogImporter $importer, ArtistUpdater $updater)
    {
        $updater->logTo(fn (string $line) => $this->line($line));

        $attachTo = null;
        if ($this->option('artist')) {
            $attachTo = Artist::find($this->option('artist'));
            if (!$attachTo) {
                $this->error('No artist with id ' . $this->option('artist') . '.');
                return 1;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $trusted = (bool) $this->option('trust');
        $listen = !$this->option('later');
        $failed = 0;

        foreach ($this->argument('url') as $url) {
            if (!SoundCloudClient::isSoundCloudUrl($url)) {
                $this->error("Not a soundcloud.com link: $url");
                $failed++;
                continue;
            }

            try {
                $found = $soundcloud->resolve($url);
                if (!$found) {
                    $this->error("SoundCloud doesn't know $url (private, deleted, or mistyped?)");
                    $failed++;
                    continue;
                }

                $totals = match ($found['kind']) {
                    'user' => $this->importUser($found['user'], $attachTo, $importer, $updater, $dryRun, $trusted, $listen),
                    'playlist' => $this->importPlaylist($found['playlist'], $attachTo, $soundcloud, $importer, $updater, $dryRun, $trusted, $listen),
                    'track' => $this->importTrack($found['track'], $attachTo, $soundcloud, $importer, $updater, $dryRun, $trusted, $listen),
                };
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());
                $failed++;
                continue;
            }

            if ($totals === null) {
                $failed++;
                continue;
            }
            $this->info(sprintf(
                '%s: %d album(s) added%s, %d track(s) imported, %d published%s.',
                $url,
                $totals['albums'] ?? 0,
                isset($totals['rejected']) ? ', ' . $totals['rejected'] . ' rejected' : '',
                $totals['tracks'] ?? 0,
                $totals['published'] ?? 0,
                $listen || $trusted ? '' : ' (the rest wait for music:analyze)'
            ));
        }

        if (!$dryRun && $failed < count($this->argument('url'))) {
            $this->line('Published tracks join the playlists at the nightly rebuild (or run track:generated and track:bitmasks now).');
        }
        return $failed ? 1 : 0;
    }

    /**
     * A whole artist: their albums and playlists, then their loose uploads. The artist is
     * followed, so music:updateartists picks up what they upload later.
     */
    private function importUser(array $user, ?Artist $attachTo, CatalogImporter $importer, ArtistUpdater $updater,
                                bool $dryRun, bool $trusted, bool $listen): ?array
    {
        $artist = $this->artistFor($user, $attachTo, $importer, true, $dryRun);
        if (!$artist) {
            return null;
        }
        if ($dryRun) {
            if (!$artist->exists) {
                $this->line(sprintf('Would add the artist "%s".', $user['name']));
            }
            $artist->soundcloud_id = $artist->soundcloud_id ?: $user['id']; // not saved
        }
        if ((string) $artist->soundcloud_id !== $user['id']) {
            $this->error(sprintf('Artist #%d already follows another SoundCloud profile (user %s).', $artist->id, $artist->soundcloud_id));
            return null;
        }

        $limit = (int) ($this->option('limit') ?: config('analyzer.soundcloud.import_limit'));
        $totals = $updater->soundcloudReleases($artist, $dryRun, $limit, $trusted, $listen);
        $this->tagArtist($artist, $importer, $dryRun);
        return $totals;
    }

    private function importPlaylist(array $playlist, ?Artist $attachTo, SoundCloudClient $soundcloud,
                                    CatalogImporter $importer, ArtistUpdater $updater,
                                    bool $dryRun, bool $trusted, bool $listen): ?array
    {
        $owner = $soundcloud->user($playlist['user_id']);
        if (!$owner) {
            $this->error('Could not read the owner of "' . $playlist['title'] . '".');
            return null;
        }
        $artist = $this->artistFor($owner, $attachTo, $importer, false, $dryRun);
        if (!$artist) {
            return null;
        }
        $others = count(array_filter($playlist['tracks'], fn ($t) => (string) $t['channel_id'] !== $owner['id']));
        if ($others) {
            $this->warn(sprintf('%d track(s) on "%s" were uploaded by someone else and are left out. Import their uploaders separately.',
                $others, $playlist['title']));
        }

        $totals = $updater->soundcloudPlaylist($artist, $playlist, $dryRun, $trusted, $listen);
        $this->tagArtist($artist, $importer, $dryRun);
        return $totals;
    }

    private function importTrack(array $track, ?Artist $attachTo, SoundCloudClient $soundcloud,
                                 CatalogImporter $importer, ArtistUpdater $updater,
                                 bool $dryRun, bool $trusted, bool $listen): ?array
    {
        if (!$track['playable']) {
            $this->error(sprintf('"%s" can\'t be played on the radio: %s.', $track['title'], $track['unplayable_reason']));
            return null;
        }
        $owner = $soundcloud->user((string) $track['channel_id']);
        if (!$owner) {
            $this->error('Could not read the uploader of "' . $track['title'] . '".');
            return null;
        }
        $artist = $this->artistFor($owner, $attachTo, $importer, false, $dryRun);
        if (!$artist) {
            return null;
        }

        $totals = $updater->soundcloudUploads($artist, $owner, [$track], $dryRun, $trusted, $listen);
        if (($totals['tracks'] ?? 0) === 0 && !$dryRun) {
            $this->line(sprintf('"%s" is already in the catalogue, or isn\'t a single track (see analyzer.discovery limits).', $track['title']));
        }
        $this->tagArtist($artist, $importer, $dryRun);
        return $totals;
    }

    /**
     * The artist to import into. When the catalogue already has an artist of the same name
     * that isn't linked to this SoundCloud profile, ask before adding to it.
     */
    private function artistFor(array $user, ?Artist $attachTo, CatalogImporter $importer, bool $follow, bool $dryRun): ?Artist
    {
        // Already linked to this profile: followed, or imported from it before.
        $linked = Artist::where('soundcloud_id', $user['id'])->first()
            ?? Artist::whereIn('id', ArtistSite::where('type', 'soundcloud')->where('external_id', $user['id'])->select('artist_id'))->first();
        if (!$attachTo && !$linked) {
            $sameName = Artist::where('name', $user['name'])->first();
            if ($sameName && $this->confirm(sprintf(
                'The catalogue already has an artist named "%s" (#%d). Add this SoundCloud profile to that artist?',
                $sameName->name, $sameName->id), true)) {
                $attachTo = $sameName;
            }
        }

        if ($dryRun) {
            return $linked ?? $attachTo ?? (new Artist())->forceFill(['name' => $user['name']]);
        }
        $artist = $importer->soundcloudArtist($user, $attachTo, $follow);
        $this->line(sprintf('Artist: %s (#%d)', $artist->name, $artist->id));
        return $artist;
    }

    private function tagArtist(Artist $artist, CatalogImporter $importer, bool $dryRun): void
    {
        if ($dryRun || !$artist->exists) {
            return;
        }
        foreach ($this->option('tag') as $tag) {
            $importer->tagArtist($artist, $tag);
        }
    }
}
