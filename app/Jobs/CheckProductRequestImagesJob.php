<?php

namespace App\Jobs;

use App\Models\ProductRequest;
use App\Services\ProductRequestImageCheck;
use App\Services\ProductRequestWorkflow;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** The Check images button: which of this request's products have no picture. */
class CheckProductRequestImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;
    public int $tries   = 1;

    public function __construct(
        public readonly int  $requestId,
        public readonly ?int $actorId = null,
    ) {}

    public function handle(ProductRequestImageCheck $check, ProductRequestWorkflow $workflow): void
    {
        $request = ProductRequest::find($this->requestId);

        if (!$request) {
            return;
        }

        try {
            $result = $check->run($request);

            $request->update([
                'images_check_status' => 'done',
                'images_checked_at'   => now(),
                'images_check_error'  => null,
            ]);

            $workflow->log(
                request:     $request,
                action:      'images_checked',
                description: $result['without'] === 0
                    ? 'Images checked — every product has a picture'
                    : "Images checked — {$result['without']} of {$result['checked']} product(s) have no picture",
                actor:       $this->actorId ? User::find($this->actorId) : null,
            );

            // Sent back for wrong supplier images: SKUs that now have a picture
            // are cleared, and once none are left the request carries on by itself.
            if ($request->refresh()->awaitingRightImages()) {
                $actor = $this->actorId ? User::find($this->actorId) : null;

                $request->skusWithImageProblem()->where('has_images', true)->update(['images_problem_at' => null]);

                if (!$request->skusWithImageProblem()->exists()) {
                    $workflow->log(request: $request, action: 'images_received', description: 'The check found the right images on every flagged product', actor: $actor);
                    $workflow->rightImagesArrived($request, $actor, 'The check found the images');
                }
            }
        } catch (\Throwable $e) {
            Log::error("CheckProductRequestImagesJob: request {$this->requestId} failed: " . $e->getMessage());

            $request->update([
                'images_check_status' => 'failed',
                'images_check_error'  => mb_substr($e->getMessage(), 0, 250),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        ProductRequest::whereKey($this->requestId)->update([
            'images_check_status' => 'failed',
            'images_check_error'  => mb_substr($e->getMessage(), 0, 250),
        ]);
    }
}
