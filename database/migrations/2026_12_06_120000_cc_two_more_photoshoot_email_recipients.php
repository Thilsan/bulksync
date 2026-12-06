<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two more people are copied on every photoshoot email, whatever the category.
 *
 * Added to the "every category" CC of the photoshoot email setup, keeping
 * whatever is already saved there. Anyone can still remove them in Email setup.
 */
return new class extends Migration
{
    private const KEY = 'pcr_photoshoot_email';
    private const ADD = ['shahid.raufi@abuissa.com', 'cleford.erreneo@abuissa.com'];

    public function up(): void
    {
        $row   = DB::table('settings')->where('key', self::KEY)->first();
        $saved = $row ? (json_decode((string) $row->value, true) ?: []) : [];

        $current = preg_split('/[\s,;]+/', (string) ($saved['categories']['*']['cc'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $merged  = array_values(array_unique([...$current, ...self::ADD]));

        $saved['categories']['*']['cc'] = implode(', ', $merged);

        $value = json_encode($saved);

        $row
            ? DB::table('settings')->where('key', self::KEY)->update(['value' => $value, 'updated_at' => now()])
            : DB::table('settings')->insert(['key' => self::KEY, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nothing to undo: the addresses may have been edited since.
    }
};
