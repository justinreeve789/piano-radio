<?php

namespace Tests\Feature\Analysis;

use App\Services\Analysis\AudioAnalyzer;
use App\Services\Crawl\YouTubeClient;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakesAnalyzer;
use Tests\TestCase;

class AudioAnalyzerTest extends TestCase
{
    use FakesAnalyzer;

    public function testResultsAreReadPerSource(): void
    {
        $this->fakeAnalyzer(['bbbbbbbbbbb' => 'vocals']);
        $a = YouTubeClient::watchUrl('aaaaaaaaaaa');
        $b = YouTubeClient::watchUrl('bbbbbbbbbbb');

        $results = (new AudioAnalyzer())->analyzeMany([$a, $b, $a]);

        $this->assertSame(['aaaaaaaaaaa', 'bbbbbbbbbbb'], $this->listenedTo); // duplicates are sent once
        $this->assertTrue($results[$a]->accepted());
        $this->assertSame('solo', $results[$a]->style());
        $this->assertSame(102.3, $results[$a]->features()['tempo']);
        $this->assertTrue($results[$b]->rejected());
        $this->assertSame('vocals detected (0.42)', $results[$b]->reason());
    }

    public function testThresholdsFromConfigArePassedToTheAnalyzer(): void
    {
        config(['analyzer.thresholds.vocals_reject' => 0.11, 'analyzer.cookies' => '/etc/cookies.txt']);
        $this->fakeAnalyzer();
        (new AudioAnalyzer())->analyze(YouTubeClient::watchUrl('aaaaaaaaaaa'));

        Process::assertRan(function (PendingProcess $process) {
            $command = $process->command;
            $thresholds = json_decode($command[array_search('--thresholds', $command) + 1], true);
            return $thresholds['vocals_reject'] === 0.11
                && $command[array_search('--cookies', $command) + 1] === '/etc/cookies.txt'
                && $command[1] === '-m' && $command[2] === 'piano_analyzer' && $command[3] === 'analyze';
        });
    }

    public function testAFailedDownloadIsAFailedResultNotAnException(): void
    {
        $this->fakeAnalyzer(['aaaaaaaaaaa' => 'broken']);
        $result = (new AudioAnalyzer())->analyze(YouTubeClient::watchUrl('aaaaaaaaaaa'));
        $this->assertFalse($result->ok());
        $this->assertSame('Download failed: video unavailable', $result->error());
        $this->assertNull($result->verdict());
    }

    public function testACrashedRunFailsEverySourceWithTheLastErrorLine(): void
    {
        Process::fake(fn () => Process::result('', "Traceback (most recent call last):\nModuleNotFoundError: No module named 'torch'", 1));
        $results = (new AudioAnalyzer())->analyzeMany(['https://www.youtube.com/watch?v=aaaaaaaaaaa', 'https://www.youtube.com/watch?v=bbbbbbbbbbb']);
        $this->assertCount(2, $results);
        foreach ($results as $result) {
            $this->assertSame("ModuleNotFoundError: No module named 'torch'", $result->error());
        }
    }

    public function testStrayOutputAroundTheResultsIsIgnored(): void
    {
        $url = YouTubeClient::watchUrl('aaaaaaaaaaa');
        Process::fake(fn () => Process::result("Loading weights...\n" . json_encode(self::analysis($url)) . "\ndone\n"));
        $this->assertTrue((new AudioAnalyzer())->analyze($url)->accepted());
    }
}
