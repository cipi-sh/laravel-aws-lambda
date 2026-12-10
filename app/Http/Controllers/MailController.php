<?php

namespace App\Http\Controllers;

use App\Jobs\SendRuntimeReport;
use App\Models\JobRun;
use App\Support\Runtime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MailController extends Controller
{
    /**
     * The request only queues the job (on Valkey, on the server). The
     * server's queue worker runs it and sends the mail through SES with
     * the app's own identity. On Lambda nothing waits for SES.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
        ]);

        $run = JobRun::create([
            'kind' => 'mail',
            'recipient_hint' => JobRun::mask($data['email']),
            'dispatched_on' => Runtime::where().':'.Runtime::instance()['id'],
            'status' => 'queued',
        ]);

        SendRuntimeReport::dispatch($run->id, $data['email']);

        return redirect()->route('dashboard')
            ->with('status', "Job #{$run->id} queued by the ".Runtime::where().'. The server\'s worker will send the mail through SES.');
    }
}
