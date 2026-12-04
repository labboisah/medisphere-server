@extends('layouts.modern')

@section('title', 'System Update')
@section('page-title', 'System Update')
@section('page-subtitle', 'Compare origin/main with this installation and apply the release update.')

@section('content')
    <x-ui.page title="System Update" subtitle="Compare origin/main with this installation and apply the release update.">
        <div class="grid gap-6 xl:grid-cols-12">
            @if($updateReason)
                <div class="xl:col-span-12 rounded-md border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-800">
                    <i class="bi bi-exclamation-triangle"></i>
                    {{ $updateReason }}
                </div>
            @endif

            <x-ui.card class="xl:col-span-6" title="Local main">
                <code class="block break-all rounded-md bg-slate-950 p-4 text-sm text-sky-300">{{ $local ?? 'Unavailable' }}</code>
            </x-ui.card>

            <x-ui.card class="xl:col-span-6" title="origin/main">
                <code class="block break-all rounded-md bg-slate-950 p-4 text-sm text-green-300">{{ $remote ?? 'Unavailable' }}</code>
            </x-ui.card>

            <x-ui.card class="xl:col-span-12" title="Update status">
                @if($hasUpdate)
                    <div class="space-y-5">
                        <div class="rounded-md border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-800">
                            A fast-forward update is available. The application will enter maintenance mode while it runs.
                        </div>

                        <div class="space-y-2">
                            <h3 class="font-semibold">Release guide</h3>
                            <pre class="max-h-72 overflow-auto whitespace-pre-wrap rounded-md bg-slate-950 p-4 text-sm text-slate-100">{{ $guide }}</pre>
                        </div>

                        <div class="space-y-2">
                            <h3 class="font-semibold">Release actions</h3>
                            @if($manifest['artisan_commands'] === [] && $manifest['seeders'] === [])
                                <p class="text-sm text-med-muted">This release has no additional Artisan commands or seeders.</p>
                            @else
                                <ul class="list-inside list-disc space-y-1 text-sm">
                                    @foreach($manifest['artisan_commands'] as $entry)
                                        <li>Artisan: <code>{{ $entry['command'] }} {{ implode(' ', $entry['arguments']) }}</code></li>
                                    @endforeach
                                    @foreach($manifest['seeders'] as $seeder)
                                        <li>Seeder: <code>{{ $seeder }}</code></li>
                                    @endforeach
                                </ul>
                                <p class="text-sm text-med-muted">The listed actions run automatically after migrations, in the order shown.</p>
                            @endif
                        </div>

                        <div>
                            <div class="mb-2 flex items-center justify-between text-sm font-semibold text-med-ink">
                                <span id="overallProgressLabel">Update progress</span>
                                <span id="progressText">0%</span>
                            </div>
                            <div class="h-3 overflow-hidden rounded-full bg-med-canvas">
                                <div id="updateProgressBar" class="h-full rounded-full bg-med-primary transition-all" style="width: 0%"></div>
                            </div>
                        </div>

                        <div id="updateSteps" class="space-y-4" aria-live="polite"></div>

                        <div id="updateLogs" class="hidden h-72 overflow-auto rounded-md bg-slate-950 p-4 font-mono text-sm text-slate-100"></div>

                        <x-ui.button type="button" id="startUpdateBtn">
                            <i class="bi bi-download"></i>
                            Install Update
                        </x-ui.button>
                    </div>
                @elseif(! $updateReason)
                    <div class="rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                        <i class="bi bi-check-circle"></i>
                        This installation is up to date with origin/main.
                    </div>
                @endif
            </x-ui.card>
        </div>
    </x-ui.page>

    @if($hasUpdate)
        <script>
            document.getElementById('startUpdateBtn').addEventListener('click', async function () {
                const button = this;
                const progressBar = document.getElementById('updateProgressBar');
                const progressText = document.getElementById('progressText');
                const progressLabel = document.getElementById('overallProgressLabel');
                const steps = document.getElementById('updateSteps');
                const logs = document.getElementById('updateLogs');
                const stepElements = new Map();
                let buffer = '';

                const appendOutput = (step, text) => {
                    logs.classList.remove('hidden');
                    let output = logs.querySelector(`[data-output-for="${step}"]`);
                    if (!output) {
                        output = document.createElement('pre');
                        output.dataset.outputFor = step;
                        output.className = 'mb-4 whitespace-pre-wrap';
                        logs.appendChild(output);
                    }
                    output.textContent += text;
                    logs.scrollTop = logs.scrollHeight;
                };

                const handleEvent = (event) => {
                    if (event.type === 'step_started') {
                        const row = document.createElement('section');
                        row.className = 'rounded-md border border-med-line p-4';
                        row.innerHTML = '<div class="mb-2 flex items-center justify-between gap-3"><strong class="step-title"></strong><span class="step-status text-sm">Running</span></div><div class="h-2 overflow-hidden rounded-full bg-med-canvas"><div class="step-progress h-full w-1/3 animate-pulse rounded-full bg-med-primary"></div></div>';
                        row.querySelector('.step-title').textContent = event.title;
                        steps.appendChild(row);
                        stepElements.set(event.step, row);
                        progressLabel.textContent = `Step ${event.step} of ${event.total}`;
                        return;
                    }

                    if (event.type === 'output') {
                        appendOutput(event.step, event.text);
                        return;
                    }

                    if (event.type === 'step_completed' || event.type === 'step_failed') {
                        const row = stepElements.get(event.step);
                        if (row) {
                            const fill = row.querySelector('.step-progress');
                            fill.classList.remove('w-1/3', 'animate-pulse');
                            fill.classList.add(event.type === 'step_completed' ? 'w-full' : 'w-full', event.type === 'step_completed' ? 'bg-green-600' : 'bg-red-600');
                            row.querySelector('.step-status').textContent = event.type === 'step_completed' ? 'Complete' : 'Failed';
                        }
                        progressBar.style.width = `${event.progress}%`;
                        progressText.textContent = `${event.progress}%`;
                        return;
                    }

                    if (event.type === 'run_completed') {
                        progressBar.style.width = '100%';
                        progressText.textContent = '100%';
                        progressLabel.textContent = event.message;
                        button.disabled = true;
                        button.textContent = 'Update completed';
                        setTimeout(() => window.location.reload(), 1500);
                        return;
                    }

                    if (event.type === 'run_failed') {
                        const failure = document.createElement('p');
                        failure.className = 'rounded-md bg-red-50 p-3 text-sm text-red-800';
                        failure.textContent = event.message;
                        steps.appendChild(failure);
                        progressLabel.textContent = 'Update stopped. Review the output and resolve the issue before retrying.';
                        button.disabled = true;
                        button.textContent = 'Update incomplete';
                    }
                };

                const consume = (chunk) => {
                    buffer += chunk;
                    let boundary;
                    while ((boundary = buffer.search(/\r?\n\r?\n/)) !== -1) {
                        const message = buffer.slice(0, boundary);
                        const separator = buffer.slice(boundary).match(/^\r?\n\r?\n/)[0];
                        buffer = buffer.slice(boundary + separator.length);
                        const line = message.split(/\r?\n/).find((part) => part.startsWith('data: '));
                        if (line) {
                            handleEvent(JSON.parse(line.slice(6)));
                        }
                    }
                };

                button.disabled = true;
                button.textContent = 'Updating...';
                logs.textContent = '';
                logs.classList.add('hidden');
                steps.textContent = '';

                try {
                    const response = await fetch("{{ route('admin.system.update.run') }}", {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'Accept': 'text/event-stream',
                        },
                    });
                    if (!response.ok || !response.body) {
                        throw new Error(`Update request failed (${response.status}).`);
                    }

                    const reader = response.body.getReader();
                    const decoder = new TextDecoder();
                    while (true) {
                        const { value, done } = await reader.read();
                        if (done) break;
                        consume(decoder.decode(value, { stream: true }));
                    }
                    consume(decoder.decode());
                } catch (error) {
                    const failure = document.createElement('p');
                    failure.className = 'rounded-md bg-red-50 p-3 text-sm text-red-800';
                    failure.textContent = error instanceof Error ? error.message : 'The update stream was interrupted.';
                    steps.appendChild(failure);
                    progressLabel.textContent = 'Update status is unknown. Check the Server before retrying.';
                    button.disabled = true;
                    button.textContent = 'Update status unknown';
                }
            });
        </script>
    @endif
@endsection
