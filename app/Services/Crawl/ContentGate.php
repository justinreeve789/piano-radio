<?php

namespace App\Services\Crawl;

use App\Services\Analysis\AnalysisResult;

/**
 * The rules for what the crawlers may add: piano music, no vocals.
 *
 * The analyzer scores each track; this class turns those scores into decisions about
 * tracks, albums and channels. All the numbers come from config/analyzer.php.
 */
class ContentGate
{
    /**
     * Is this video plausibly a single track? Judged from its title and length alone, so
     * lessons, compilations and live streams are dropped before anything is downloaded.
     */
    public function isTrackLike(array $video): bool
    {
        $seconds = $video['duration'] ?? null;
        if ($seconds === null
            || $seconds < config('analyzer.discovery.min_seconds')
            || $seconds > config('analyzer.discovery.max_seconds')) {
            return false;
        }

        $title = mb_strtolower($video['title'] ?? '');
        foreach (config('analyzer.discovery.title_blocklist') as $phrase) {
            if (str_contains($title, $phrase)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Pick $size items spread evenly across the list (first, last and in between), so a
     * sample of an album isn't just its opening tracks.
     */
    public function sample(array $items, ?int $size = null): array
    {
        $items = array_values($items);
        $size = $size ?? config('analyzer.gate.sample_size');
        if (count($items) <= $size) {
            return $items;
        }
        if ($size === 1) {
            return [$items[0]];
        }

        $picked = [];
        for ($i = 0; $i < $size; $i++) {
            $picked[] = $items[(int) round($i * (count($items) - 1) / ($size - 1))];
        }
        return $picked;
    }

    /**
     * Decide on an album or channel from the analyses of a sample of its tracks.
     *
     * @param  AnalysisResult[]  $results
     * @return array{verdict: string, reason: ?string, style: ?string}
     *         verdict is accept, review, reject, or error (nothing could be analysed)
     */
    public function decide(array $results, ?float $minRatio = null): array
    {
        $minRatio = $minRatio ?? config('analyzer.gate.min_accept_ratio');
        $heard = array_values(array_filter($results, fn (AnalysisResult $r) => $r->ok()));

        if (!$heard) {
            $first = reset($results);
            return ['verdict' => 'error', 'reason' => $first ? $first->error() : 'Nothing to analyse.', 'style' => null];
        }

        $accepted = array_filter($heard, fn (AnalysisResult $r) => $r->accepted());
        $notRejected = array_filter($heard, fn (AnalysisResult $r) => !$r->rejected());
        $total = count($heard);

        if (count($accepted) / $total >= $minRatio) {
            $verdict = 'accept';
        } elseif (count($notRejected) / $total >= $minRatio) {
            $verdict = 'review';
        } else {
            $verdict = 'reject';
        }

        // Explain with the most common complaint among the tracks that didn't pass.
        $reason = null;
        if ($verdict !== 'accept') {
            $complaints = [];
            foreach ($heard as $result) {
                if (!$result->accepted() && $result->reason()) {
                    // "vocals detected (0.42)" and "vocals detected (0.31)" are the same complaint.
                    $complaints[] = trim(preg_replace('/\s*\(.*$/', '', explode(';', $result->reason())[0]));
                }
            }
            if ($complaints) {
                $counts = array_count_values($complaints);
                arsort($counts);
                $reason = sprintf('%s in %d of %d sampled tracks', array_key_first($counts), reset($counts), $total);
            }
        }

        return ['verdict' => $verdict, 'reason' => $reason, 'style' => $this->majorityStyle($accepted ?: $heard)];
    }

    /**
     * Should a crawled track with this analysis be published?
     */
    public function publishes(AnalysisResult $result): bool
    {
        if (!$result->ok() || !config('analyzer.gate.auto_publish')) {
            return false;
        }
        return $result->accepted() || ($result->verdict() === 'review' && config('analyzer.gate.publish_review'));
    }

    /**
     * Tags implied by the titles: christmas, sacred, classical (see config tag_keywords).
     *
     * @return string[]
     */
    public function keywordTags(string ...$titles): array
    {
        $text = ' ' . mb_strtolower(implode(' | ', $titles)) . ' ';
        $tags = [];
        foreach (config('analyzer.tag_keywords') as $tag => $keywords) {
            foreach ($keywords as $keyword) {
                // Whole words only: "carol" shouldn't match "Caroline".
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote(trim($keyword), '/') . '(?![\p{L}\p{N}])/u', $text)) {
                    $tags[] = $tag;
                    break;
                }
            }
        }
        return $tags;
    }

    /**
     * @param  AnalysisResult[]  $results
     */
    public function majorityStyle(array $results): ?string
    {
        $styles = array_filter(array_map(fn (AnalysisResult $r) => $r->style(), $results));
        if (!$styles) {
            return null;
        }
        $counts = array_count_values($styles);
        arsort($counts);
        return array_key_first($counts);
    }
}
