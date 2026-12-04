<?php

namespace App\Http\Controllers;

use App\Services\UpdateService;
use Illuminate\Http\StreamedResponse;
use Throwable;

class SystemUpdateController extends Controller
{
    public function index(UpdateService $updateService)
    {
        $status = $updateService->status();

        return view('admin.update', [
            'hasUpdate' => $status['has_update'],
            'local' => $status['local'],
            'remote' => $status['remote'],
            'updateReason' => $status['reason'],
            'guide' => $status['guide'],
            'manifest' => $status['manifest'],
        ]);
    }

    public function update(UpdateService $updateService): StreamedResponse
    {
        return response()->stream(function () use ($updateService): void {
            ignore_user_abort(true);
            set_time_limit(0);

            $emit = static function (array $event): void {
                echo 'data: '.json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            try {
                $updateService->update($emit);
            } catch (Throwable $exception) {
                $emit(['type' => 'run_failed', 'message' => $exception->getMessage()]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
