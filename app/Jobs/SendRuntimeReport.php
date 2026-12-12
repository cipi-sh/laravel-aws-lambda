<?php

namespace App\Jobs;

use App\Mail\RuntimeReport;
use App\Models\JobRun;
use App\Support\Runtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dispatched by a request (on Lambda after the cutover), run by the queue
 * worker Cipi keeps on the server (workers.queues in cipi.yml). Queues and
 * the scheduler never move to Lambda in this setup.
 */
class SendRuntimeReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public int $jobRunId,
        public string $email,
    ) {}

    public function handle(): void
    {
        $run = JobRun::query()->findOrFail($this->jobRunId);

        $run->update([
            'processed_on' => Runtime::where().':'.(gethostname() ?: '?'),
            'status' => 'sending',
        ]);

        Mail::to($this->email)->send(new RuntimeReport($run->fresh()));

        $run->update([
            'status' => 'sent',
            'processed_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        JobRun::query()->whereKey($this->jobRunId)->update([
            'status' => 'failed',
            'error' => Str::limit((string) $exception?->getMessage(), 500),
        ]);
    }
}
