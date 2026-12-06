<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The photoshoot email drops its "Please let me know if anything needs to change."
 * line and is signed "E-Commerce Department" rather than with the
 * name of whoever pressed send. Only affects messages already saved in Email
 * setup that still end with the {sender} token.
 */
return new class extends Migration
{
    private const KEY = 'pcr_photoshoot_email';

    public function up(): void
    {
        $row = DB::table('settings')->where('key', self::KEY)->first();

        if (!$row) {
            return;
        }

        $saved = json_decode((string) $row->value, true);

        if (!is_array($saved)) {
            return;
        }

        $swap = fn ($body) => is_string($body)
            ? preg_replace(
                '/(Regards,\s*)\{sender\}/i', '$1E-Commerce Department',
                preg_replace('/Please let me know if anything needs to change\.\s*/i', '', $body),
            )
            : $body;

        if (isset($saved['body'])) {
            $saved['body'] = $swap($saved['body']);
        }

        foreach ($saved['categories'] ?? [] as $name => $cat) {
            if (isset($cat['body'])) {
                $saved['categories'][$name]['body'] = $swap($cat['body']);
            }
        }

        DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($saved), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nothing to undo: the text may have been edited since.
    }
};
