<?php
/**
 * Create animated waveforms with http://www.schillmania.com/projects/soundmanager2/doc/#soundmanager-html5only
 */
namespace App\Console\Commands;

use Illuminate\Console\Command;

class GetTrackData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'music:trackdata';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update tracks with audio feature data. (Now the same as music:analyze.)';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        // Spotify closed its audio-features endpoint to most apps in November 2024.
        // music:analyze still asks Spotify first, and analyses the audio itself otherwise.
        return $this->call('music:analyze');
    }
}
