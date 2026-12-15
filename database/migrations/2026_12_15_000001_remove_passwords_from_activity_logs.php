<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Doctor portal passwords were written to the activity log in plain text. */
    public function up(): void
    {
        DB::table('activity_logs')
            ->where('new_values', 'like', '%password%')
            ->orderBy('id')
            ->chunkById(200, function ($logs) {
                foreach ($logs as $log) {
                    $values = json_decode($log->new_values, true);
                    if (! is_array($values)) {
                        continue;
                    }

                    $clean = array_filter(
                        $values,
                        fn ($key) => ! str_contains(strtolower((string) $key), 'password'),
                        ARRAY_FILTER_USE_KEY
                    );
                    DB::table('activity_logs')->where('id', $log->id)->update(['new_values' => json_encode($clean)]);
                }
            });
    }

    public function down(): void
    {
        // Removed passwords are not recoverable, by design.
    }
};
