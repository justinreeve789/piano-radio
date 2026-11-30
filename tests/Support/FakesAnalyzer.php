<?php

namespace Tests\Support;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/**
 * Stands in for the Python analyzer. Each video (or SoundCloud track, as "sc:<id>") "sounds
 * like" whatever the test says:
 * 'piano' (accepted, solo), 'ensemble' (accepted, piano with instruments), 'unsure' (held
 * for review), 'vocals' (rejected), 'broken' (the download fails) or 'preview' (only 30
 * seconds of audio).
 */
trait FakesAnalyzer
{
    /** Video ids the analyzer was asked to listen to, in order. */
    protected array $listenedTo = [];

    /**
     * @param  array<string, string>  $sounds  video id => what it sounds like
     */
    protected function fakeAnalyzer(array $sounds = [], string $default = 'piano'): void
    {
        $this->listenedTo = [];

        Process::fake(function (PendingProcess $process) use ($sounds, $default) {
            $lines = [];
            foreach ((array) $process->command as $argument) {
                if (!str_starts_with($argument, 'https://')) {
                    continue;
                }
                // YouTube: the video id. SoundCloud (api.soundcloud.com/tracks/<id>): "sc:<id>".
                $videoId = str_contains($argument, 'v=')
                    ? substr($argument, strpos($argument, 'v=') + 2)
                    : 'sc:' . basename($argument);
                $this->listenedTo[] = $videoId;
                $lines[] = json_encode(self::analysis($argument, $sounds[$videoId] ?? $default));
            }
            return Process::result(implode("\n", $lines));
        });
    }

    public static function analysis(string $source, string $sound = 'piano'): array
    {
        if ($sound === 'preview') {
            // A download that got SoundCloud's 30-second preview instead of the track.
            $result = self::analysis($source, 'piano');
            $result['duration_ms'] = 30000;
            return $result;
        }
        if ($sound === 'broken') {
            return ['source' => $source, 'error' => 'Download failed: video unavailable', 'analyzer_version' => '1.0.0'];
        }

        $classification = [
            'piano' => ['verdict' => 'accept', 'reasons' => [], 'style' => 'solo', 'piano' => 0.52, 'vocals' => 0.01, 'other_instruments' => 0.0],
            'ensemble' => ['verdict' => 'accept', 'reasons' => [], 'style' => 'instrumental', 'piano' => 0.31, 'vocals' => 0.01, 'other_instruments' => 0.8],
            'unsure' => ['verdict' => 'review', 'reasons' => ['possible vocals (0.10)'], 'style' => 'solo', 'piano' => 0.40, 'vocals' => 0.10, 'other_instruments' => 0.0],
            'vocals' => ['verdict' => 'reject', 'reasons' => ['vocals detected (0.42)'], 'style' => 'solo', 'piano' => 0.30, 'vocals' => 0.42, 'other_instruments' => 0.0],
        ][$sound];

        return [
            'source' => $source,
            'analyzer_version' => '1.0.0',
            'duration_ms' => 200000,
            'features' => [
                'danceability' => 0.31, 'energy' => 0.12, 'key' => 3, 'loudness' => -21.4, 'mode' => 1,
                'speechiness' => 0.04, 'acousticness' => 0.99, 'instrumentalness' => 0.93, 'liveness' => 0.09,
                'valence' => 0.18, 'tempo' => 102.3, 'time_signature' => 3,
            ],
            'features_source' => 'estimated',
            'extended' => ['tempo_confidence' => 0.14, 'key_confidence' => 0.9, 'dynamic_range_db' => 14.4, 'note_density' => 1.98],
            'classification' => $classification + ['speech' => 0.0, 'hints' => ['christmas' => 0.0]],
        ];
    }
}
