<?php

return [
    // A keyed pseudonym lets aggregate queries count distinct consenting accounts
    // without storing user IDs in diagnostic event rows.
    'hash_key' => env('PLAYBACK_DIAGNOSTICS_HASH_KEY') ?: env('APP_KEY'),
    'retention_days' => 30,
    'minimum_cohort' => 10,
    'max_batch_size' => 10,
    'max_records_per_hour' => 20,
    'requests_per_hour' => 12,
];
