<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agents now introduce themselves as "an assistant". Saved opening lines are updated to match;
 * a published agent then shows unpublished changes until it is published again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('voice_agents')->whereNotNull('opening_line')->orderBy('id')->each(function (object $agent) {
            $line = preg_replace(
                ['/\ban AI (?:voice )?assistant\b/i', '/\bAI (?:voice )?assistant\b/i'],
                ['an assistant', 'assistant'],
                $agent->opening_line,
            );

            if ($line !== $agent->opening_line) {
                DB::table('voice_agents')->where('id', $agent->id)->update(['opening_line' => $line]);
            }
        });
    }

    public function down(): void
    {
        // The earlier wording is not worth restoring.
    }
};
