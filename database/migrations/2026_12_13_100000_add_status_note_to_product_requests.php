<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_requests', function (Blueprint $table) {
            // The note typed with the last status change, shown under the
            // status in the list. Cleared whenever the status changes again.
            $table->string('status_note', 500)->nullable()->after('status');
        });

        // Carry over notes already typed with a manual change, where the
        // request is still on the status the note was written for.
        $prefix = 'Status set manually.';

        $rows = DB::table('product_request_activities as a')
            ->join('product_requests as r', 'r.id', '=', 'a.product_request_id')
            ->where('a.action', 'status_changed')
            ->whereColumn('a.to_status', 'r.status')
            ->where('a.remarks', 'like', $prefix . '%')
            ->whereRaw('a.id = (select max(b.id) from product_request_activities b where b.product_request_id = a.product_request_id and b.action = ?)', ['status_changed'])
            ->get(['r.id', 'a.remarks']);

        foreach ($rows as $row) {
            $note = trim(substr($row->remarks, strlen($prefix)));

            if ($note !== '') {
                DB::table('product_requests')->where('id', $row->id)->update(['status_note' => mb_substr($note, 0, 500)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('product_requests', fn (Blueprint $t) => $t->dropColumn('status_note'));
    }
};
