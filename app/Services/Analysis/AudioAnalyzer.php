<?php

namespace App\Services\Analysis;

use Illuminate\Support\Facades\Process;

/**
 * Runs the Python analyzer (the piano_analyzer package in /analyzer) and reads its results.
 */
class AudioAnalyzer
{
    /**
     * Analyse one file or URL.
     */
    public function analyze(string $source): AnalysisResult
    {
        return $this->analyzeMany([$source])[$source];
    }

    /**
     * Analyse several sources in one run, so the model is loaded once.
     *
     * @param  string[]  $sources  file paths or URLs
     * @return array<string, AnalysisResult>  keyed by source; a failed source has ok() === false
     */
    public function analyzeMany(array $sources): array
    {
        $sources = array_values(array_unique($sources));
        if (!$sources) {
            return [];
        }

        $process = Process::path(config('analyzer.path'))
            ->timeout(60 + config('analyzer.timeout_per_track') * count($sources))
            ->run($this->command('analyze', $sources));

        // One JSON object per line, one line per source. Anything else on stdout is ignored.
        $results = [];
        foreach (preg_split('/\R/', trim($process->output())) as $line) {
            $data = json_decode($line, true);
            if (is_array($data) && isset($data['source'])) {
                $results[$data['source']] = new AnalysisResult($data['source'], $data);
            }
        }

        // The run died before reaching these (crash, timeout, analyzer not installed).
        foreach ($sources as $source) {
            if (!isset($results[$source])) {
                $error = trim($process->errorOutput());
                $lines = preg_split('/\R/', $error);
                $results[$source] = AnalysisResult::failed(
                    $source,
                    $error !== '' ? end($lines) : 'The analyzer produced no result.'
                );
            }
        }

        return $results;
    }

    /**
     * Fit the perceptual features to Spotify's scale. $inputPath is a JSON-lines file of
     * {"source": ..., "targets": {...}} rows. Returns the analyzer's accuracy report.
     */
    public function calibrate(string $inputPath, int $rows): array
    {
        $process = Process::path(config('analyzer.path'))
            ->timeout(600 + config('analyzer.timeout_per_track') * $rows)
            ->run($this->command('calibrate', [], ['--input', $inputPath]));

        $report = json_decode($process->output(), true);
        if (!$process->successful() || !is_array($report)) {
            throw new \RuntimeException(trim($process->errorOutput() . "\n" . $process->output()) ?: 'Calibration failed.');
        }
        return $report;
    }

    /**
     * Check the installation. Returns [ok, report].
     */
    public function doctor(): array
    {
        $process = Process::path(config('analyzer.path'))->timeout(300)->run([
            config('analyzer.python'), '-m', 'piano_analyzer', 'doctor', '--ytdlp', config('analyzer.ytdlp'),
        ]);
        $report = json_decode($process->output(), true);
        return [$process->successful(), is_array($report) ? $report : ['error' => trim($process->errorOutput())]];
    }

    private function command(string $action, array $sources, array $extra = []): array
    {
        $command = [config('analyzer.python'), '-m', 'piano_analyzer', $action];

        $command[] = '--cache-dir';
        $command[] = config('analyzer.cache_dir');
        $command[] = '--ytdlp';
        $command[] = config('analyzer.ytdlp');
        if (config('analyzer.cookies')) {
            $command[] = '--cookies';
            $command[] = config('analyzer.cookies');
        }
        if (config('analyzer.max_windows')) {
            $command[] = '--max-windows';
            $command[] = (string) config('analyzer.max_windows');
        }
        if ($action === 'analyze') {
            $command[] = '--thresholds';
            $command[] = json_encode(config('analyzer.thresholds'));
        }

        return array_merge($command, $extra, $sources);
    }
}
