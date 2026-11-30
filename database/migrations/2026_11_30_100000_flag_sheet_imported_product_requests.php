<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tracking-sheet sync is retired: requests are raised only through the New
 * Request form from here on. What the sheet created stays in the database, but
 * is flagged so the app can leave it out everywhere (ProductRequest's global
 * scope reads this flag).
 *
 * A request counts as the sheet's when any trace of the sync is on it: the
 * sheet's Request No or snapshot, a row in the sync ledger, or the activity
 * the sync logged when it created the request. The sync only ever matched its
 * own requests (by sheet date), so none of these mark a hand-raised one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_requests', function (Blueprint $table) {
            $table->boolean('from_sheet')->default(false)->after('sheet_snapshot')->index();
        });

        DB::table('product_requests')
            ->where(fn ($q) => $q
                ->whereNotNull('sheet_request_no')
                ->orWhereNotNull('sheet_snapshot')
                ->orWhereIn('id', DB::table('product_request_sheet_syncs')
                    ->whereNotNull('product_request_id')->select('product_request_id'))
                ->orWhereIn('id', DB::table('product_request_activities')
                    ->where('action', 'created')
                    ->where('description', 'like', '%tracking sheet%')
                    ->select('product_request_id')))
            ->update(['from_sheet' => true]);

        // Unread notifications about those requests would keep the bell lit
        // for something nobody can open any more. They are marked read, not
        // deleted, like everything else the sheet left behind.
        $hidden = DB::table('product_requests')->where('from_sheet', true)->pluck('id')->flip();

        if ($hidden->isEmpty()) {
            return;
        }

        DB::table('notifications')
            ->whereNull('read_at')
            ->where('type', 'like', '%ProductRequest%')
            ->select(['id', 'data'])
            // By id, not offset: marking rows read takes them out of this query.
            ->chunkById(500, function ($notes) use ($hidden) {
                $ids = $notes
                    ->filter(fn ($note) => $hidden->has((int) (json_decode($note->data, true)['request_id'] ?? 0)))
                    ->pluck('id');

                if ($ids->isNotEmpty()) {
                    DB::table('notifications')->whereIn('id', $ids)->update(['read_at' => now()]);
                }
            }, 'id');
    }

    public function down(): void
    {
        Schema::table('product_requests', function (Blueprint $table) {
            $table->dropIndex(['from_sheet']);
            $table->dropColumn('from_sheet');
        });
    }
};
