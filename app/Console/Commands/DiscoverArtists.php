<?php

namespace App\Console\Commands;

use App\Models\DiscoveryCandidate;
use App\Services\Crawl\ArtistDiscovery;
use Illuminate\Console\Command;

class DiscoverArtists extends Command
{
    protected $signature = 'music:discover
        {--query=* : Search for this instead of the configured queries}
        {--limit= : Channels to listen to this run (default: analyzer.discovery.candidates_per_run)}
        {--search-only : Queue new channels without listening to any}
        {--dry-run : Listen and report, but add nothing}
        {--approve=* : Add these held or rejected candidates (ids) after listening yourself}
        {--status : List candidates waiting for review and stop}';

    protected $description = 'Find new piano artists on YouTube and add the ones whose music is piano without vocals.';

    public function handle(ArtistDiscovery $discovery)
    {
        $discovery->logTo(fn (string $line) => $this->line($line));

        if ($this->option('status')) {
            $this->table(
                ['id', 'channel', 'status', 'reason', 'url'],
                DiscoveryCandidate::whereIn('status', [DiscoveryCandidate::REVIEW, DiscoveryCandidate::PENDING])
                    ->orderBy('status')->orderBy('id')->get()
                    ->map(fn ($c) => [$c->id, $c->name, $c->status, $c->reason,
                        'https://www.youtube.com/channel/' . $c->youtube_channel_id])
            );
            return 0;
        }

        if ($this->option('approve')) {
            foreach (DiscoveryCandidate::whereIn('id', $this->option('approve'))->get() as $candidate) {
                $artist = $discovery->approve($candidate);
                $artist ? $this->info("Added {$artist->name}.") : $this->error("Could not read the channel for {$candidate->name}.");
            }
            return 0;
        }

        $found = $discovery->search($this->option('query') ?: null);
        $this->info("{$found} new channel(s) queued.");
        if ($this->option('search-only')) {
            return 0;
        }

        $limit = (int) ($this->option('limit') ?: config('analyzer.discovery.candidates_per_run'));
        $counts = [];
        foreach (DiscoveryCandidate::where('status', DiscoveryCandidate::PENDING)->orderBy('id')->limit($limit)->get() as $candidate) {
            $status = $discovery->evaluate($candidate, (bool) $this->option('dry-run'))->status;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        $this->info($counts
            ? 'Listened to ' . array_sum($counts) . ': ' . implode(', ', array_map(fn ($k, $v) => "$v $k", array_keys($counts), $counts)) . '.'
            : 'No channels waiting.');
        return 0;
    }
}
