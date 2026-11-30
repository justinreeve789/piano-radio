<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables and columns for local audio analysis and the automatic crawlers.
 *
 * If you change this, update tests/Support/BuildsSchema.php to match.
 */
class AddAudioAnalysis extends Migration
{
    public function up()
    {
        // Where each row of audio features came from. Everything already in the table is Spotify's.
        Schema::table('track_data', function (Blueprint $table) {
            $table->string('source', 16)->default('spotify'); // spotify | local
            $table->string('analyzer_version', 16)->nullable();
        });

        // What the analyzer heard: the piano / vocals verdict and the measurements Spotify never had.
        Schema::create('track_analysis', function (Blueprint $table) {
            $table->unsignedBigInteger('track_id')->primary();
            $table->string('verdict', 16); // pending | accept | review | reject
            $table->string('style', 16)->nullable(); // solo | instrumental | other
            $table->string('reason')->nullable();
            $table->float('piano')->nullable();
            $table->float('vocals')->nullable();
            $table->float('speech')->nullable();
            $table->float('other_instruments')->nullable();
            $table->float('tempo_confidence')->nullable();
            $table->float('key_confidence')->nullable();
            $table->float('dynamic_range_db')->nullable();
            $table->float('note_density')->nullable();
            $table->string('features_source', 16)->nullable(); // calibrated | estimated
            $table->string('analyzer_version', 16)->nullable();
            $table->string('analyzed_source')->nullable(); // the video that was listened to
            // Set by the crawlers: the verdict decides whether the track is published.
            // False for tracks you added yourself, where the verdict is only information.
            $table->boolean('gated')->default(false);
            $table->timestamp('reviewed_at')->nullable(); // a person approved or rejected it
            $table->longText('raw')->nullable(); // the analyzer's full JSON
            $table->timestamps();

            $table->index('verdict');
            $table->foreign('track_id')->references('id')->on('tracks')->onUpdate('cascade')->onDelete('cascade');
        });

        // YouTube channels the discovery crawler has looked at, so none is analysed twice.
        Schema::create('discovery_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('youtube_channel_id');
            $table->string('name');
            $table->string('found_via')->nullable(); // the search that turned it up
            $table->string('status', 16)->default('pending'); // pending | accepted | review | rejected | error
            $table->string('reason')->nullable();
            $table->text('samples')->nullable(); // JSON: the videos listened to and their scores
            $table->unsignedBigInteger('artist_id')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->unique('youtube_channel_id');
            $table->index('status');
        });

        // The crawler's decision on an album, so a rejected one isn't re-examined every run.
        Schema::table('albums', function (Blueprint $table) {
            $table->string('gate_verdict', 16)->nullable(); // accept | review | reject
            $table->string('gate_reason')->nullable();
        });

        Schema::table('artists', function (Blueprint $table) {
            $table->timestamp('crawled_at')->nullable(); // last checked for new releases
        });
    }

    public function down()
    {
        Schema::table('artists', function (Blueprint $table) {
            $table->dropColumn('crawled_at');
        });
        Schema::table('albums', function (Blueprint $table) {
            $table->dropColumn(['gate_verdict', 'gate_reason']);
        });
        Schema::dropIfExists('discovery_candidates');
        Schema::dropIfExists('track_analysis');
        Schema::table('track_data', function (Blueprint $table) {
            $table->dropColumn(['source', 'analyzer_version']);
        });
    }
}
