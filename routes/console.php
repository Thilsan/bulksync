<?php

use App\Jobs\MeasureSeoImpactJob;
use App\Jobs\RecheckProductRequestMappingsJob;
use App\Models\BarcodeImageSession;
use App\Models\PhotoEditItem;
use App\Models\PhotoEditSession;
use App\Models\ProductRequest;
use App\Models\ProductRequestAttachment;
use App\Models\SeoAuditSession;
use App\Models\SkuCheckSession;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// CSV exports (store-sync, sku-checks) are never deleted otherwise — prune anything older than 30 days.
// A SKU check's own results (182.csv, 182-variants.csv) are kept longer: they are the
// check's only copy, and its page links to them. Everything else — including a Shopify
// upload of up to 100 MB that a failed comparison leaves behind — still goes at 30.
$pruneOldExports = function () {
    $cutoff       = now()->subDays(30)->timestamp;
    $resultCutoff = now()->subDays(SkuCheckSession::RESULT_RETENTION_DAYS)->timestamp;
    foreach (['store-sync', 'sku-checks'] as $dir) {
        $path = storage_path("app/{$dir}");
        if (!is_dir($path)) continue;
        foreach (glob("{$path}/*") as $file) {
            $isResult = $dir === 'sku-checks' && preg_match('/^\d+(-variants)?\.csv$/', basename($file));
            if (is_file($file) && filemtime($file) < ($isResult ? $resultCutoff : $cutoff)) {
                @unlink($file);
            }
        }
    }
};

Schedule::call($pruneOldExports)->daily()->name('prune-old-csv-exports')->withoutOverlapping();

// The database cache driver only deletes an expired row when that exact key is
// read again. Rows nothing ever reads again are therefore never reclaimed, and
// grow until the disk fills. Sweep expired rows explicitly, in chunks.
$pruneExpiredCache = function () {
    if (config('cache.default') !== 'database') {
        return; // Redis and friends expire keys on their own
    }

    $connection = config('cache.stores.database.connection') ?: config('database.default');
    $table      = config('cache.stores.database.table', 'cache');

    do {
        $deleted = DB::connection($connection)->table($table)
            ->where('expiration', '<', now()->timestamp)
            ->limit(10000)
            ->delete();
    } while ($deleted > 0);
};

Schedule::call($pruneExpiredCache)->hourly()->name('prune-expired-cache')->withoutOverlapping();

// The chat delivery buffer lives in the file-backed 'chat' cache store and
// expires on its own — but the file driver, like the database one above, only
// reclaims an entry when that exact key is read again. A conversation nobody
// reopens leaves its file behind for good, so sweep the directory by mtime
// instead of waiting for a read that may never come.
//
// Anything untouched for twice the delivery window is finished by definition:
// the entry inside it has already expired, and no client is still polling it.
// The people talking keep their own copies in their browsers, so nothing of
// value is lost here.
$pruneStaleChat = function () {
    $root = config('cache.stores.chat.path');

    if (!$root || !is_dir($root)) {
        return;
    }

    $cutoff = now()->timestamp - (\App\Support\EphemeralChat::BUFFER_TTL * 2);

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($entries as $entry) {
        if ($entry->isFile() && $entry->getMTime() < $cutoff) {
            @unlink($entry->getPathname());
        } elseif ($entry->isDir()) {
            // The file driver nests keys two levels deep; drop the hash
            // directories once their contents are gone.
            @rmdir($entry->getPathname());
        }
    }
};

Schedule::call($pruneStaleChat)->hourly()->name('prune-stale-chat')->withoutOverlapping();

// Chat attachments. A file is deleted as soon as the message naming it goes —
// when a conversation is cleared, or when it falls off the end of the buffer —
// but not every path gets that chance: the buffer entry can simply expire, and
// then nothing is left that knows the file existed.
//
// So the directory is also swept by mtime, on the same reasoning as the cache
// above. Anything older than the delivery window cannot still be referenced by a
// live message, because the buffer entry naming it has certainly expired.
$pruneChatFiles = function () {
    $root = \App\Support\EphemeralChat::filesPath();

    if (!is_dir($root)) {
        return;
    }

    $cutoff = now()->timestamp - (\App\Support\EphemeralChat::BUFFER_TTL * 2);
    $freed  = 0;

    foreach (glob("{$root}/*") ?: [] as $file) {
        if (is_file($file) && filemtime($file) < $cutoff) {
            $freed += (int) filesize($file);
            @unlink($file);
        }
    }

    // Worth a line in the log: this directory is the one part of chat that can
    // grow without a person deleting anything, and the disk has filled twice.
    if ($freed > 0) {
        \Illuminate\Support\Facades\Log::info('Pruned chat attachments', [
            'freed_mb'    => round($freed / 1048576, 2),
            'remaining_mb' => round(\App\Support\EphemeralChat::totalFileBytes() / 1048576, 2),
        ]);
    }
};

Schedule::call($pruneChatFiles)->hourly()->name('prune-chat-files')->withoutOverlapping();

// Photoroom edits are the heaviest thing this app writes and keeps: a full-size
// edit per image, plus two thumbnails, for every image in a run.
//
// A pushed image drops its full-size copy immediately — Shopify has those bytes
// permanently by then — but that only covers the images somebody actually
// approved. A session reviewed and abandoned, or never opened again, keeps
// everything it produced, and nothing else would ever remove it.
//
// So whole sessions are swept once they are past the retention window. The rows
// stay, with their file paths cleared, so the history still records what was run
// against which folder; only the images go.
$prunePhotoEditorFiles = function () {
    $days   = max(1, (int) config('services.photoroom.retention_days', 7));
    $cutoff = now()->subDays($days);
    $freed  = 0;
    $live   = [];

    PhotoEditSession::select('id')->chunkById(500, function ($sessions) use (&$live) {
        foreach ($sessions as $session) {
            $live[$session->id] = true;
        }
    });

    PhotoEditSession::where('created_at', '<', $cutoff)
        ->whereHas('items', fn ($q) => $q->whereNotNull('edited_path')
            ->orWhereNotNull('edited_thumb_path')
            ->orWhereNotNull('original_thumb_path'))
        ->chunkById(50, function ($sessions) use (&$freed) {
            foreach ($sessions as $session) {
                $freed += $session->deleteFiles();

                PhotoEditItem::where('photo_edit_session_id', $session->id)->update([
                    'edited_path'         => null,
                    'edited_thumb_path'   => null,
                    'original_thumb_path' => null,
                ]);
            }
        });

    /*
     * Full-size files of images already on Shopify, once the push is old enough
     * to be settled. Kept until now so the image can be sent again; after this
     * the bytes are a duplicate of something permanent, and they are the
     * largest thing this feature writes.
     *
     * Thumbnails stay, so the session still shows what was done — only the
     * ability to re-push goes, which is what the window was for.
     */
    $repushDays = max(1, (int) config('services.photoroom.repush_days', 2));

    PhotoEditItem::where('status', 'pushed')
        ->whereNotNull('edited_path')
        ->where('updated_at', '<', now()->subDays($repushDays))
        ->chunkById(200, function ($items) use (&$freed) {
            foreach ($items as $item) {
                $path = storage_path('app/' . $item->edited_path);

                if (is_file($path)) {
                    $freed += (int) filesize($path);
                }

                $item->discardFullSize();
            }
        });

    // Directories whose session row is already gone — a delete that half
    // finished, or a database restored from behind the filesystem. Nothing
    // references these, so nothing else would ever find them again.
    foreach (glob(storage_path('app/' . PhotoEditSession::STORAGE_ROOT . '/*'), GLOB_ONLYDIR) ?: [] as $dir) {
        if (!isset($live[(int) basename($dir)])) {
            $freed += PhotoEditSession::deleteDirectory($dir);
        }
    }

    if ($freed > 0) {
        \Illuminate\Support\Facades\Log::info('Pruned photo editor files', [
            'freed_mb'     => round($freed / 1048576, 2),
            'remaining_mb' => round(PhotoEditSession::totalBytes() / 1048576, 2),
        ]);
    }
};

Schedule::call($prunePhotoEditorFiles)->daily()->name('prune-photo-editor-files')->withoutOverlapping();

/*
 * Photographs left mid-edit by a worker that died under them.
 *
 * A job that throws marks its own item failed. A worker killed outright — a
 * supervisor restart landing mid-batch, the box reclaiming memory — does not,
 * because failed() never runs. The job then sits reserved in Redis for
 * retry_after, which is three hours here, and the item reads "editing" on the
 * screen the whole time with nothing coming to collect it. Four photographs
 * sat like that for a quarter of an hour before anybody thought to ask, and
 * the honest answer was that nothing in the system was ever going to notice.
 *
 * Fifteen minutes is past any real edit: the job's own timeout is five, and a
 * redraw that has not finished in three times that is not going to.
 *
 * Marked failed rather than re-queued, deliberately. A re-queue spends a
 * credit on a photograph that may well have been edited already — the worker
 * could have died after the API call and before the save — and spending money
 * is not a thing to do quietly on somebody's behalf. Failed items are
 * selectable and retryable on the review screen, so this puts the decision in
 * front of whoever is watching.
 */
$failStalledEdits = function (): void {
    $stalled = PhotoEditItem::where('status', 'editing')
        ->where('updated_at', '<', now()->subMinutes(15))
        ->get();

    if ($stalled->isEmpty()) {
        return;
    }

    foreach ($stalled as $item) {
        $item->update([
            'status'        => 'failed',
            'error_message' => 'The worker editing this photo stopped before it finished — '
                . 'usually a restart landing mid-batch. Nothing was lost; select it and run it again.',
        ]);
    }

    foreach ($stalled->pluck('photo_edit_session_id')->unique() as $sessionId) {
        if ($session = PhotoEditSession::find($sessionId)) {
            $session->update([
                'edited_files' => PhotoEditItem::where('photo_edit_session_id', $sessionId)
                    ->whereIn('status', ['edited', 'pushed'])->count(),
                'failed_files' => PhotoEditItem::where('photo_edit_session_id', $sessionId)
                    ->where('status', 'failed')->count(),
            ]);
        }
    }

    \Illuminate\Support\Facades\Log::warning('Photo edits abandoned by a stopped worker', [
        'items'    => $stalled->count(),
        'sessions' => $stalled->pluck('photo_edit_session_id')->unique()->values()->all(),
    ]);
};

Schedule::call($failStalledEdits)->everyFiveMinutes()->name('fail-stalled-photo-edits')->withoutOverlapping();

// Downloaded product images. This module writes somebody else's whole product
// gallery per barcode and nothing in the app ever deletes it — a run of two
// thousand barcodes is several gigabytes, and the disk has filled twice before.
//
// The ZIP is built on demand from these files, so keeping them past the point
// where anyone would re-download buys nothing. The session rows stay, so the
// history still records what was run against which site; only the images go.
$pruneBarcodeImages = function () {
    $days   = max(1, (int) config('services.barcode_images.retention_days', 14));
    $cutoff = now()->subDays($days);
    $freed  = 0;
    $live   = [];

    BarcodeImageSession::select('id')->chunkById(500, function ($sessions) use (&$live) {
        foreach ($sessions as $session) {
            $live[$session->id] = true;
        }
    });

    BarcodeImageSession::where('created_at', '<', $cutoff)
        ->chunkById(50, function ($sessions) use (&$freed) {
            foreach ($sessions as $session) {
                $freed += $session->deleteFiles();
            }
        });

    // Directories whose session row is already gone — a delete that half
    // finished, or a database restored from behind the filesystem.
    foreach (glob(storage_path('app/' . BarcodeImageSession::STORAGE_ROOT . '/*'), GLOB_ONLYDIR) ?: [] as $dir) {
        if (!isset($live[(int) basename($dir)])) {
            $freed += BarcodeImageSession::deleteDirectory($dir);
        }
    }

    if ($freed > 0) {
        \Illuminate\Support\Facades\Log::info('Pruned barcode image downloads', [
            'freed_mb' => round($freed / 1048576, 2),
        ]);
    }
};

Schedule::call($pruneBarcodeImages)->daily()->name('prune-barcode-images')->withoutOverlapping();

// Product Creation Requests parked in "Waiting for Mapping" are released as soon
// as their SKUs resolve — this is what removes the re-submission step the old
// email process needed. Runs on 'maintenance' so a long read-only Shopify check
// can't sit in front of a user's upload.
Schedule::job(new RecheckProductRequestMappingsJob, 'maintenance')
    ->hourly()
    ->name('recheck-product-request-mappings')
    ->withoutOverlapping();

// Shoots whose edit is done turn Partially live / Live by themselves: the
// SKUs their photos were edited for are looked up on Shopify. Every six
// hours is soon enough for a status; half past, so it does not queue behind
// the hourly mapping re-check on the single maintenance worker.
Schedule::job(new \App\Jobs\RefreshShootLiveStatusJob, 'maintenance')
    ->cron('30 */6 * * *')
    ->name('refresh-shoot-live-status')
    ->withoutOverlapping();

// The tracking-sheet sync is retired: product requests are raised only through
// the New Request form now. Requests the sheet created earlier stay in the
// database (flagged from_sheet) but are hidden from the app.

// Reference images and read notifications are never deleted otherwise. Attachments
// for requests closed over 90 days ago, and read notifications older than 60 days,
// are both safe to drop — the activity log keeps the audit trail either way.
$pruneProductRequestData = function () {
    $cutoff = now()->subDays(90);

    // Hidden sheet-era requests too — their files take disk space all the same.
    ProductRequestAttachment::whereHas('productRequest', fn ($q) => $q
        ->withoutGlobalScope(ProductRequest::SCOPE_HIDE_SHEET)
        ->whereIn('status', ProductRequest::CLOSED_STATUSES)
        ->where('updated_at', '<', $cutoff))
        ->chunkById(200, function ($attachments) {
            foreach ($attachments as $attachment) {
                $path = storage_path("app/{$attachment->path}");
                if (is_file($path)) {
                    @unlink($path);
                }
                $attachment->delete();
            }
        });

    // Sweep now-empty per-request directories.
    foreach (glob(storage_path('app/product-requests/*'), GLOB_ONLYDIR) as $dir) {
        if (!glob("{$dir}/*")) {
            @rmdir($dir);
        }
    }

};

Schedule::call($pruneProductRequestData)->daily()->name('prune-product-request-data')->withoutOverlapping();

// The bell is a "what happened lately" list, not an archive: one sync creates
// hundreds of requests and a notification apiece. Hourly rather than daily, so
// the window really is about 48 hours rather than anything up to 72.
Schedule::command('notifications:prune --commit')
    ->hourly()
    ->name('prune-notifications')
    ->withoutOverlapping();

// Chase requests that have gone quiet. Disabled: the reminder digest was
// firing emails at people with no stake in the request, so it's off until
// that's sorted rather than kept running with a known bad recipient list.
// Schedule::command('product-requests:remind')
//     ->weekdays()
//     ->at('08:30')
//     ->name('product-request-reminders')
//     ->withoutOverlapping();

/*
 * Queue history is written by every worker for every job, and a single bulk
 * upload dispatches one job per image — twenty thousand rows from one action.
 * Two ceilings rather than one: an age cap so the table reflects recent
 * operations, and a row cap so a burst cannot outrun the daily sweep in between
 * runs. Hourly, because the disk has filled twice before.
 */
$pruneJobRuns = function () {
    $keepDays = 7;
    $keepRows = 50000;

    DB::table('job_runs')->where('started_at', '<', now()->subDays($keepDays))->delete();

    // Anything still "running" long after a worker could plausibly hold it was
    // killed outright — a timeout, an OOM, a restarted container. Left alone it
    // is counted as live work for ever and the dashboard reads as busy.
    DB::table('job_runs')
        ->where('status', 'running')
        ->where('started_at', '<', now()->subHours(\App\Models\JobRun::LOST_AFTER_HOURS))
        ->update(['status' => 'lost', 'updated_at' => now()]);

    // Trim to the newest $keepRows by finding the id at that depth and deleting
    // below it — one indexed comparison rather than counting the whole table.
    $cutoffId = DB::table('job_runs')->orderByDesc('id')->offset($keepRows)->limit(1)->value('id');

    if ($cutoffId) {
        DB::table('job_runs')->where('id', '<=', $cutoffId)->delete();
    }
};

Schedule::call($pruneJobRuns)->hourly()->name('prune-job-runs')->withoutOverlapping();

// The email log keeps bodies a fortnight and rows three months; see EmailLog::prune().
Schedule::call(fn () => \App\Models\EmailLog::prune())->hourly()->name('prune-email-logs')->withoutOverlapping();


// A rewritten meta description cannot be graded on the day it ships — Google has
// to recrawl the page first — so the reading is taken weeks later, once. Daily
// rather than hourly because nothing here changes faster than that, and every
// run that finds nothing due costs a database query and no more.
Schedule::job(new MeasureSeoImpactJob, 'maintenance')
    ->dailyAt('04:30')
    ->name('measure-seo-impact')
    ->withoutOverlapping();

// An SEO audit writes one row per product, so a weekly habit on a 40,000-product
// catalogue is two million rows a year that nothing else ever removes. The newest
// few per person are what anyone actually opens; the rest are history nobody
// reads, and this server has run out of disk before.
$pruneSeoAudits = function () {
    $keepPerUser = 10;
    $cutoff      = now()->subDays(90);

    SeoAuditSession::select('id', 'user_id', 'created_at')
        ->orderByDesc('id')
        ->get()
        ->groupBy('user_id')
        ->each(function ($sessions) use ($keepPerUser, $cutoff) {
            // Cascade deletes the items with the session, so nothing is
            // orphaned behind the row that explains it.
            $sessions->slice($keepPerUser)
                ->filter(fn ($session) => $session->created_at->lt($cutoff))
                ->each(fn ($session) => SeoAuditSession::where('id', $session->id)->delete());
        });
};

Schedule::call($pruneSeoAudits)->daily()->name('prune-seo-audits')->withoutOverlapping();

// Every page view writes an activity_logs row and nothing else ever removes
// them. The live ticker reads half an hour back and the admin log is browsed by date;
// six months covers both with room to spare. Chunked so one run never holds a
// long lock on a table every request writes to.
$pruneActivityLogs = function () {
    $cutoff = now()->subDays(180);

    do {
        $deleted = DB::table('activity_logs')
            ->where('created_at', '<', $cutoff)
            ->limit(5000)
            ->delete();
    } while ($deleted > 0);
};

Schedule::call($pruneActivityLogs)->daily()->name('prune-activity-logs')->withoutOverlapping();

// Product Performance reads each website's catalogue and the last two weeks of
// orders overnight, so the page answers instantly in the day. One job per store
// on 'maintenance': a year's backfill on a busy store takes minutes and must not
// sit in front of a user's upload.
Schedule::job(new \App\Jobs\SyncProductSalesJob, 'maintenance')
    ->dailyAt('03:00')
    ->name('sync-product-sales')
    ->withoutOverlapping();

// The daily sales table is the one part of Product Performance that grows every
// day, and the export files it is built from are a whole year of orders each.
// Rows go after a little over a year; files are deleted by the run that wrote
// them, and swept here in case that run was killed before it could.
$pruneProductSales = function () {
    $rows  = \App\Models\ProductSalesDaily::prune();
    $files = \App\Services\ProductSalesSyncService::sweepWorkFiles();

    if ($rows > 0 || $files > 0) {
        \Illuminate\Support\Facades\Log::info('Pruned product sales data', ['rows' => $rows, 'files' => $files]);
    }
};

Schedule::call($pruneProductSales)->daily()->name('prune-product-sales')->withoutOverlapping();

// Horizon's wait-time and throughput graphs are built from these snapshots.
// Bounded: config('horizon.metrics.trim_snapshots') keeps only the last 24.
Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Photo lanes normally refill themselves as each photo finishes (PhotoLane).
// This catches a job that ended without calling back — a worker killed
// mid-photo — so that person's run never sits half-sent. Reads only; it sends
// nothing that is already in the queue.
Schedule::call(fn () => \App\Support\PhotoLane::feedAll())
    ->everyMinute()->name('photo-lane-feed')->withoutOverlapping();

// Photoshoot uploads write one row per image. A folder that was picked and then
// abandoned before a single file reached the bucket leaves rows with nothing
// behind them; those go after a week. Completed uploads are kept — they are the
// index of what is in the bucket. The images themselves are never on this server.
Schedule::call(function () {
    $deleted = \App\Models\PhotoUpload::pruneAbandoned();

    if ($deleted > 0) {
        \Illuminate\Support\Facades\Log::info('Pruned abandoned photoshoot uploads', ['uploads' => $deleted]);
    }
})->daily()->name('prune-abandoned-photo-uploads')->withoutOverlapping();

// Google Ads figures posted by the sync script: one row per account, campaign
// and day. Bounded by that already, but kept to three years so a long-lived
// account cannot grow the table without end. Chunked like activity_logs.
$pruneGoogleAdsDaily = function () {
    $cutoff = now()->subYears(3)->toDateString();

    do {
        $deleted = DB::table('google_ads_daily')
            ->where('date', '<', $cutoff)
            ->limit(5000)
            ->delete();
    } while ($deleted > 0);
};

Schedule::call($pruneGoogleAdsDaily)->daily()->name('prune-google-ads-daily')->withoutOverlapping();
