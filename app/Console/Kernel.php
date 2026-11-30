<?php

namespace App\Console;

use App\Models\Artist;
use App\Models\TrackSeed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        if (in_array(\Config::get('APP_ENV'), ['local', 'development'])) {
            $schedule->command('track:clean')->daily();
        }
        // Crawling and analysis, staggered through the night. Each run is capped (see
        // config/analyzer.php) and none starts while the previous one is still going.
        // What they add reaches the playlists at the next midnight rebuild below.
        $schedule->command('music:updateartists')->dailyAt('01:10')->withoutOverlapping(360);
        $schedule->command('music:discover')->dailyAt('02:40')->withoutOverlapping(360);
        $schedule->command('music:analyze --limit=200')->dailyAt('04:10')->withoutOverlapping(360);

        $schedule->command('track:generated')->daily();
        $schedule->command('track:bitmasks')->daily();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
