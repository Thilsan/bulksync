<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Retired with the tracking-sheet sync. It is no longer scheduled; the class
 * stays only so a copy already sitting on the queue finishes quietly instead
 * of failing to unserialize.
 */
class SyncProductRequestsFromSheetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function handle(): void
    {
        Log::info('SyncProductRequestsFromSheetJob: the sheet sync is retired, nothing to do.');
    }
}
