@extends('layouts.app', ['title' => 'Laravel on AWS Lambda — Cipi Serverless demo'])

@php
    $onLambda = $runtime['where'] === 'lambda';
    $ready = [
        'Sessions' => in_array($stores['Sessions'], ['database', 'redis', 'cookie'], true),
        'Cache' => in_array($stores['Cache'], ['database', 'redis'], true),
        'Queue' => in_array($stores['Queue'], ['database', 'redis', 'sqs'], true),
        'Files' => $stores['Files'] === 's3',
        'Database' => $stores['Database'] !== 'sqlite',
        'Maintenance' => str_starts_with((string) $stores['Maintenance'], 'cache'),
    ];
    $fmt = fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : ($v === null || $v === '' ? '—' : $v);
@endphp

@section('content')
    <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <p class="text-sm font-medium uppercase tracking-wide text-stone-500">Cipi Serverless · primary mode</p>
            <h1 class="mt-1 text-3xl font-semibold">Laravel on AWS Lambda, behind CloudFront</h1>
            <p class="mt-2 max-w-2xl text-stone-600">
                One release, deployed by Cipi on an EC2 server and on Lambda. CloudFront sends the pages to Lambda,
                <code class="rounded bg-stone-100 px-1">/exports/</code> to the server, static files to S3.
                The database, the cache and the jobs move to RDS, ElastiCache and SQS; the server keeps the queue worker and the scheduler.
            </p>
        </div>
        <div @class([
            'shrink-0 rounded-xl px-5 py-4 text-center ring-1',
            'bg-amber-50 text-amber-900 ring-amber-200' => $onLambda,
            'bg-sky-50 text-sky-900 ring-sky-200' => ! $onLambda,
        ])>
            <div class="text-xs uppercase tracking-wide">This page was served by</div>
            <div class="mt-1 text-xl font-semibold">{{ $onLambda ? 'AWS Lambda' : 'the Cipi server' }}</div>
            @if ($onLambda)
                <div class="mt-1 text-sm">{{ $runtime['function'] }} · version {{ $runtime['version'] }}{{ $runtime['cold_start'] ? ' · cold start' : '' }}</div>
            @else
                <div class="mt-1 text-sm">{{ $runtime['host'] }} · release {{ $runtime['release'] }}</div>
            @endif
        </div>
    </header>

    @if (session('status'))
        <div class="mt-6 rounded-lg bg-emerald-50 px-4 py-3 text-emerald-900 ring-1 ring-emerald-200">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="mt-6 rounded-lg bg-rose-50 px-4 py-3 text-rose-900 ring-1 ring-rose-200">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <section class="mt-8 grid gap-6 lg:grid-cols-3">
        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">This request</h2>
            <p class="mt-1 text-sm text-stone-500">Also as JSON: <a class="underline" href="{{ route('runtime') }}">/runtime</a>, and in the <code>X-Cipi-Runtime</code> header.</p>
            <dl class="mt-4 space-y-1 text-sm">
                @foreach ($runtime as $key => $value)
                    <div class="flex justify-between gap-4">
                        <dt class="text-stone-500">{{ str_replace('_', ' ', $key) }}</dt>
                        <dd class="truncate font-mono">{{ $fmt($value) }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">State both sides share</h2>
            <p class="mt-1 text-sm text-stone-500">Unchanged by the cutover, or by moving it to AWS: none of it lives on the function.</p>
            <dl class="mt-4 space-y-3 text-sm">
                <div>
                    <dt class="text-stone-500">Your visits (session in {{ $stores['Sessions'] }})</dt>
                    <dd class="text-2xl font-semibold">{{ $sessionVisits }}</dd>
                </div>
                <div>
                    <dt class="text-stone-500">All visits (cache counter in {{ $stores['Cache'] }})</dt>
                    <dd class="text-2xl font-semibold">{{ is_numeric($hits) ? $hits : '—' }}</dd>
                </div>
                <div>
                    <dt class="text-stone-500">Rows in the database ({{ $backends['database']['service'] }}), by who wrote them</dt>
                    <dd class="font-mono">
                        server {{ $byRuntime['server'] ?? 0 }} · lambda {{ $byRuntime['lambda'] ?? 0 }}
                    </dd>
                </div>
                <div>
                    <dt class="text-stone-500">Scheduler heartbeat (the server's cron)</dt>
                    <dd class="font-mono">
                        @if ($scheduler)
                            {{ $scheduler['where'] }} · {{ $scheduler['host'] }} · {{ \Illuminate\Support\Carbon::parse($scheduler['at'])->diffForHumans() }}
                        @else
                            not yet — <code>schedule: true</code> in cipi.yml
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Where the state lives</h2>
            <p class="mt-1 text-sm text-stone-500">
                <code>aws.database</code>, <code>aws.cache</code> and <code>aws.queues</code> in cipi.yml move it to RDS, ElastiCache and SQS.
                Lambda reaches either side.
            </p>
            <ul class="mt-4 space-y-2 text-sm">
                @foreach ($backends as $name => $backend)
                    <li class="flex items-start justify-between gap-3">
                        <span class="text-stone-500">{{ ucfirst($name) }}</span>
                        <span class="text-right">
                            <span @class([
                                'rounded px-1.5 py-0.5 text-xs font-medium',
                                'bg-amber-100 text-amber-900' => $backend['on_aws'],
                                'bg-sky-100 text-sky-900' => ! $backend['on_aws'],
                            ])>{{ $backend['on_aws'] ? 'AWS' : 'server' }}</span>
                            {{ $backend['service'] }}
                            @if ($backend['detail'] && $name === 'queue' && $backend['on_aws'])
                                <span class="block font-mono text-xs text-stone-500">{{ $backend['detail'] }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
                <li class="flex items-start justify-between gap-3">
                    <span class="text-stone-500">Maintenance flag</span>
                    <span @class(['font-mono', 'text-emerald-700' => $ready['Maintenance'], 'text-rose-700' => ! $ready['Maintenance']])>{{ $stores['Maintenance'] }}</span>
                </li>
            </ul>
            @php($notReady = collect($ready)->reject()->keys())
            @if ($notReady->isNotEmpty())
                <p class="mt-3 text-xs text-rose-700">Not ready for Lambda yet: {{ $notReady->implode(', ') }}. <code>sudo cipi serverless doctor shop --mode=primary</code></p>
            @endif
        </div>
    </section>

    <section class="mt-6 grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Files on the app's S3 bucket</h2>
            <p class="mt-1 text-sm text-stone-500">
                <code>avatars/</code> is public (<code>aws.storage.public</code>), <code>documents/</code> gets signed URLs.
                Up to 3 MB: through API Gateway and Lambda a request carries about 4 MB at most.
            </p>
            <form class="mt-4 flex flex-col gap-3" method="post" action="{{ route('uploads.store') }}" enctype="multipart/form-data">
                @csrf
                <input class="text-sm" type="file" name="file" required>
                <div class="flex gap-4 text-sm">
                    <label><input type="radio" name="visibility" value="public" checked> public (avatars/)</label>
                    <label><input type="radio" name="visibility" value="private"> private (documents/)</label>
                </div>
                <button class="self-start rounded-lg bg-stone-900 px-4 py-2 text-sm font-medium text-white">Upload</button>
            </form>
            <ul class="mt-4 divide-y divide-stone-100 text-sm">
                @forelse ($uploads as $upload)
                    <li class="flex justify-between gap-4 py-2">
                        <span class="truncate">
                            @if ($url = $upload->url())
                                <a class="underline" href="{{ $url }}">{{ $upload->original_name }}</a>
                            @else
                                {{ $upload->original_name }}
                            @endif
                        </span>
                        <span class="shrink-0 text-stone-500">{{ $upload->visibility }} · {{ $upload->disk }} · by the {{ $upload->uploaded_on }}</span>
                    </li>
                @empty
                    <li class="py-2 text-stone-500">No files yet.</li>
                @endforelse
            </ul>
        </div>

        <div class="rounded-xl bg-white p-5 ring-1 ring-stone-200">
            <h2 class="font-semibold">Mail through SES, from the server's queue</h2>
            <p class="mt-1 text-sm text-stone-500">
                The request queues a job (on {{ $backends['queue']['service'] }}); the server's worker sends it with the app's SES identity.
                While the AWS account is in the SES sandbox, only verified addresses receive mail.
            </p>
            <form class="mt-4 flex gap-3" method="post" action="{{ route('mail.store') }}">
                @csrf
                <input class="min-w-0 flex-1 rounded-lg border border-stone-300 px-3 py-2 text-sm" type="email" name="email" placeholder="you@example.com" required>
                <button class="rounded-lg bg-stone-900 px-4 py-2 text-sm font-medium text-white">Send</button>
            </form>
            <ul class="mt-4 divide-y divide-stone-100 text-sm">
                @forelse ($jobRuns as $run)
                    <li class="py-2">
                        <div class="flex justify-between gap-4">
                            <span>#{{ $run->id }} to {{ $run->recipient_hint }}</span>
                            <span @class([
                                'font-medium',
                                'text-emerald-700' => $run->status === 'sent',
                                'text-rose-700' => $run->status === 'failed',
                                'text-stone-500' => ! in_array($run->status, ['sent', 'failed'], true),
                            ])>{{ $run->status }}</span>
                        </div>
                        <div class="font-mono text-xs text-stone-500">
                            queued by {{ $run->dispatched_on }} → run by {{ $run->processed_on ?? '…' }}
                        </div>
                        @if ($run->error)
                            <div class="text-xs text-rose-700">{{ $run->error }}</div>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-stone-500">No jobs yet.</li>
                @endforelse
            </ul>
        </div>
    </section>

    <section class="mt-6 rounded-xl bg-white p-5 ring-1 ring-stone-200">
        <h2 class="font-semibold">Last requests</h2>
        <p class="mt-1 text-sm text-stone-500">Written to the server's MariaDB by whoever served them. After the cutover, watch them turn to <em>lambda</em>, and the instances change as Lambda scales.</p>
        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-stone-500">
                    <tr>
                        <th class="py-1 pr-4 font-normal">#</th>
                        <th class="py-1 pr-4 font-normal">served by</th>
                        <th class="py-1 pr-4 font-normal">instance</th>
                        <th class="py-1 pr-4 font-normal">cold start</th>
                        <th class="py-1 pr-4 font-normal">version</th>
                        <th class="py-1 pr-4 font-normal">host</th>
                        <th class="py-1 font-normal">when</th>
                    </tr>
                </thead>
                <tbody class="font-mono">
                    @foreach ($visits as $visit)
                        <tr class="border-t border-stone-100">
                            <td class="py-1 pr-4">{{ $visit->id }}</td>
                            <td class="py-1 pr-4">{{ $visit->runtime }}</td>
                            <td class="py-1 pr-4">{{ $visit->instance }}</td>
                            <td class="py-1 pr-4">{{ $visit->cold_start ? 'yes' : '' }}</td>
                            <td class="py-1 pr-4">{{ $visit->function_version ?? '—' }}</td>
                            <td class="py-1 pr-4">{{ $visit->host }}</td>
                            <td class="py-1">{{ $visit->created_at?->diffForHumans() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="mt-6 rounded-xl bg-white p-5 ring-1 ring-stone-200">
        <h2 class="font-semibold">See the limits</h2>
        <ul class="mt-3 space-y-2 text-sm">
            <li><a class="underline" href="{{ route('lab.timeout', ['seconds' => 10]) }}">/lab/timeout?seconds=10</a> — answers on both sides.</li>
            <li><a class="underline" href="{{ route('lab.timeout', ['seconds' => 30]) }}">/lab/timeout?seconds=30</a> — on Lambda in primary mode, API Gateway gives up first (28-second limit); on the server it answers.</li>
            <li><a class="underline" href="{{ route('exports.slow') }}">/exports/slow</a> — a 35-second streamed answer. Kept on the server by <code>routes_vps</code>, so it works after the cutover too.</li>
            <li><a class="underline" href="{{ route('exports.visits') }}">/exports/visits.csv</a> — a streamed CSV download, from the server.</li>
            <li><a class="underline" href="{{ url('/up') }}">/up</a> — the health URL Cipi checks after each deploy, and <code>cutover</code> through CloudFront.</li>
        </ul>
    </section>
@endsection
