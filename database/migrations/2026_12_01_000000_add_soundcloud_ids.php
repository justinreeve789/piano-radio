<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SoundCloud as a source of artists, albums and tracks.
 *
 * Tracks need nothing new: a SoundCloud track is a track_sources row of type "soundcloud"
 * (external_id = the SoundCloud track id, external_id2 = the uploader's user id).
 *
 * If you change this, update tests/Support/BuildsSchema.php to match.
 */
class AddSoundcloudIds extends Migration
{
    public function up()
    {
        Schema::table('artists', function (Blueprint $table) {
            // The SoundCloud user id. An artist can have this alongside spotify_id / youtube_id.
            $table->string('soundcloud_id')->nullable()->after('youtube_id');
            $table->unique('soundcloud_id');
        });

        Schema::table('albums', function (Blueprint $table) {
            // "playlist:<id>" for a SoundCloud album or set, "user:<id>" for the album that
            // holds an artist's loose uploads (like youtube_id holding a channel id).
            $table->string('soundcloud_id')->nullable()->after('youtube_id');
            $table->unique('soundcloud_id');
        });
    }

    public function down()
    {
        Schema::table('albums', function (Blueprint $table) {
            $table->dropUnique(['soundcloud_id']);
            $table->dropColumn('soundcloud_id');
        });
        Schema::table('artists', function (Blueprint $table) {
            $table->dropUnique(['soundcloud_id']);
            $table->dropColumn('soundcloud_id');
        });
    }
}
