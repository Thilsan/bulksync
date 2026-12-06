<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Saved photoshoot messages that open "Hello," now open "Dear {to_name},". */
return new class extends Migration
{
    private const KEY = 'pcr_photoshoot_email';

    public function up(): void
    {
        $row   = DB::table('settings')->where('key', self::KEY)->first();
        $saved = $row ? json_decode((string) $row->value, true) : null;

        if (!is_array($saved)) {
            return;
        }

        $swap = fn ($body) => is_string($body) ? preg_replace('/^Hello,/', 'Dear {to_name},', $body) : $body;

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
