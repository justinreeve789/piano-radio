<?php

namespace App\Services\Analysis;

/**
 * One track's result from the audio analyzer.
 */
class AnalysisResult
{
    public function __construct(public readonly string $source, public readonly array $data)
    {
    }

    public static function failed(string $source, string $error): self
    {
        return new self($source, ['source' => $source, 'error' => $error]);
    }

    public function ok(): bool
    {
        return !isset($this->data['error']) && isset($this->data['classification'], $this->data['features']);
    }

    public function error(): ?string
    {
        return $this->ok() ? null : ($this->data['error'] ?? 'The analyzer returned an incomplete result.');
    }

    /** accept | review | reject */
    public function verdict(): ?string
    {
        return $this->data['classification']['verdict'] ?? null;
    }

    public function accepted(): bool
    {
        return $this->verdict() === 'accept';
    }

    public function rejected(): bool
    {
        return $this->verdict() === 'reject';
    }

    /** solo | instrumental | other */
    public function style(): ?string
    {
        return $this->data['classification']['style'] ?? null;
    }

    public function reason(): ?string
    {
        $reasons = $this->data['classification']['reasons'] ?? [];
        return $reasons ? implode('; ', $reasons) : null;
    }

    public function score(string $name): ?float
    {
        $value = $this->data['classification'][$name] ?? null;
        return is_numeric($value) ? (float) $value : null;
    }

    /** The twelve Spotify-compatible values, keyed like the track_data columns. */
    public function features(): array
    {
        return $this->data['features'] ?? [];
    }

    /** calibrated | estimated */
    public function featuresSource(): ?string
    {
        return $this->data['features_source'] ?? null;
    }

    public function extended(string $name): mixed
    {
        return $this->data['extended'][$name] ?? null;
    }

    public function hint(string $name): float
    {
        return (float) ($this->data['classification']['hints'][$name] ?? 0);
    }

    public function durationMs(): ?int
    {
        return isset($this->data['duration_ms']) ? (int) $this->data['duration_ms'] : null;
    }

    public function analyzerVersion(): ?string
    {
        return $this->data['analyzer_version'] ?? null;
    }

    /** A one-line summary for command output and stored sample lists. */
    public function summary(): array
    {
        return $this->ok()
            ? ['verdict' => $this->verdict(), 'style' => $this->style(), 'piano' => $this->score('piano'),
               'vocals' => $this->score('vocals'), 'reason' => $this->reason()]
            : ['error' => $this->error()];
    }
}
