<?php

/*
 * When a slide is worth showing. Below a threshold the slide is left out,
 * so a quiet year gets a short story instead of a list of zeros.
 */

return [

    'verified_at' => '2026-12-15',

    'thresholds' => [
        // Commits before the weekly rhythm means anything.
        'rhythm_commits' => 10,
        'streak_days' => 3,
        'lines' => 100,
        // Commits to the most changed file.
        'hotspot_commits' => 3,
        'ai_commits' => 1,
        'bot_commits' => 3,
        'people_list' => 5,
    ],

];
