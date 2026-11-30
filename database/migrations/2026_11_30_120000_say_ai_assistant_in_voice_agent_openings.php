<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Every call now says it is an AI assistant, so saved openings say so too. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('voice_agents')
            ->where('opening_line', 'like', '%, an assistant %')
            ->orderBy('id')
            ->chunkById(200, function ($agents) {
                foreach ($agents as $agent) {
                    DB::table('voice_agents')->where('id', $agent->id)->update([
                        'opening_line' => str_replace(', an assistant ', ', an AI assistant ', (string) $agent->opening_line),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Not reversed: the AI disclosure is required.
    }
};
