@php
    $chartLabels = collect($chartPayload['labels'])->take(10)->values();
    $chartValues = collect($chartPayload['values'])->take(10)->map(fn ($value) => (int) $value)->values();
    $maxChartValue = max($chartValues->max() ?: 1, 1);
    $chartColors = ['#198754', '#0d6efd', '#ffc107', '#dc3545', '#6f42c1', '#20c997', '#fd7e14', '#6c757d', '#0dcaf0', '#6610f2'];
    $chartTotal = max($chartValues->sum(), 1);
    $currentOffset = 0;
    $linePoints = $chartValues->map(function ($value, $index) use ($chartValues, $maxChartValue) {
        $count = max($chartValues->count() - 1, 1);
        $x = 10 + (($index / $count) * 280);
        $y = 110 - (($value / $maxChartValue) * 90);

        return round($x, 2) . ',' . round($y, 2);
    })->implode(' ');
@endphp

<x-ui.page title="My Activities" subtitle="Review activities recorded under your user account.">
    <x-slot:actions>
        <x-ui.button type="button" variant="secondary" onclick="window.print()">
            <i class="bi bi-printer" aria-hidden="true"></i>
            Print
        </x-ui.button>
        <a href="{{ $pdfUrl }}" class="inline-flex items-center justify-center gap-2 rounded-md border border-med-danger bg-med-danger px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-red-700">
            <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
            PDF
        </a>
    </x-slot:actions>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <article class="rounded-md border border-med-line bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-med-muted">User</p>
            <p class="mt-2 text-lg font-semibold text-med-ink">{{ $user->name }}</p>
        </article>
        <article class="rounded-md border border-med-line bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-med-muted">Total Activities</p>
            <p class="mt-2 text-2xl font-bold text-med-primary">{{ number_format($summary['total']) }}</p>
        </article>
        <article class="rounded-md border border-med-line bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-med-muted">Activity Types</p>
            <p class="mt-2 text-2xl font-bold text-med-info">{{ number_format($summary['activity_types']) }}</p>
        </article>
    </div>

    <x-ui.card title="Filters" subtitle="Narrow the report by activity, date, or today’s work.">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5 xl:items-end">
            <label class="block">
                <span class="mb-1 block text-sm font-medium text-med-ink">Activity Type</span>
                <select class="mf-focus block w-full rounded-md border border-med-line bg-white px-3 py-2.5 text-sm text-med-ink shadow-sm" wire:model.live="activityType">
                    <option value="">All Activities</option>
                    @foreach($activityTypes as $activityTypeOption)
                        <option value="{{ $activityTypeOption['key'] }}">{{ $activityTypeOption['label'] }}</option>
                    @endforeach
                </select>
            </label>

            <label class="flex items-center gap-2 pb-2 text-sm font-medium text-med-ink">
                <input class="mf-focus h-4 w-4 rounded border-med-line text-med-primary" type="checkbox" wire:model.live="todayOnly">
                Today
            </label>

            <label class="block">
                <span class="mb-1 block text-sm font-medium text-med-ink">From</span>
                <input type="date" class="mf-focus block w-full rounded-md border border-med-line bg-white px-3 py-2.5 text-sm text-med-ink shadow-sm disabled:bg-med-canvas" wire:model.live="dateFrom" @disabled($todayOnly)>
            </label>

            <label class="block">
                <span class="mb-1 block text-sm font-medium text-med-ink">To</span>
                <input type="date" class="mf-focus block w-full rounded-md border border-med-line bg-white px-3 py-2.5 text-sm text-med-ink shadow-sm disabled:bg-med-canvas" wire:model.live="dateTo" @disabled($todayOnly)>
            </label>

            <x-ui.button type="button" variant="secondary" class="w-full" wire:click="resetFilters">
                <i class="bi bi-x-circle" aria-hidden="true"></i>
                Clear filters
            </x-ui.button>
        </div>
    </x-ui.card>

    <div class="grid gap-5 xl:grid-cols-2">
        <x-ui.card title="{{ $chartPayload['title'] }}" subtitle="Distribution across the selected period.">
            <label class="mb-5 flex items-center justify-end gap-2 text-sm font-medium text-med-muted">
                <span>Chart style</span>
                <select class="mf-focus rounded-md border border-med-line bg-white px-3 py-2 text-sm text-med-ink" wire:model.live="chartType">
                    <option value="bar">Bar</option>
                    <option value="doughnut">Doughnut</option>
                    <option value="line">Line</option>
                </select>
            </label>

            @if($chartValues->isEmpty())
                <div class="rounded-md border border-dashed border-med-line bg-med-canvas px-4 py-12 text-center text-sm text-med-muted">No chart data for the selected filters.</div>
            @elseif($chartType === 'doughnut')
                @php
                    $segments = [];
                    foreach ($chartValues as $index => $value) {
                        $start = $currentOffset;
                        $size = ($value / $chartTotal) * 100;
                        $currentOffset += $size;
                        $segments[] = $chartColors[$index % count($chartColors)] . ' ' . $start . '% ' . $currentOffset . '%';
                    }
                @endphp

                <div class="flex flex-col items-center gap-5">
                    <div class="h-48 w-48 rounded-full" role="img" aria-label="{{ $chartPayload['title'] }}" style="background: conic-gradient({{ implode(', ', $segments) }});"></div>
                    <div class="w-full space-y-2">
                        @foreach($chartLabels as $index => $label)
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="flex items-center gap-2 text-med-ink">
                                    <span class="h-3 w-3 shrink-0 rounded-sm" style="background: {{ $chartColors[$index % count($chartColors)] }}"></span>
                                    {{ $label }}
                                </span>
                                <strong class="text-med-ink">{{ number_format($chartValues[$index]) }}</strong>
                            </div>
                        @endforeach
                    </div>
                </div>
            @elseif($chartType === 'line')
                <svg viewBox="0 0 300 130" class="w-full" role="img" aria-label="{{ $chartPayload['title'] }}">
                    <line x1="10" y1="110" x2="290" y2="110" stroke="#d1d5db" />
                    <line x1="10" y1="20" x2="10" y2="110" stroke="#d1d5db" />
                    <polyline points="{{ $linePoints }}" fill="none" stroke="#198754" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
                    @foreach($chartValues as $index => $value)
                        @php
                            $count = max($chartValues->count() - 1, 1);
                            $x = 10 + (($index / $count) * 280);
                            $y = 110 - (($value / $maxChartValue) * 90);
                        @endphp
                        <circle cx="{{ $x }}" cy="{{ $y }}" r="4" fill="#0d6efd" />
                    @endforeach
                </svg>
                <div class="mt-4 space-y-2">
                    @foreach($chartLabels as $index => $label)
                        <div class="flex justify-between gap-3 text-sm text-med-muted">
                            <span>{{ $label }}</span>
                            <strong class="text-med-ink">{{ number_format($chartValues[$index]) }}</strong>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="space-y-5">
                    @foreach($chartLabels as $index => $label)
                        @php $width = max(4, ($chartValues[$index] / $maxChartValue) * 100); @endphp
                        <div>
                            <div class="mb-2 flex justify-between gap-3 text-sm">
                                <span class="text-med-ink">{{ $label }}</span>
                                <strong class="text-med-ink">{{ number_format($chartValues[$index]) }}</strong>
                            </div>
                            <div class="h-3 overflow-hidden rounded-full bg-med-canvas">
                                <div class="h-full rounded-full" style="width: {{ $width }}%; background: {{ $chartColors[$index % count($chartColors)] }}"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Activity Breakdown" subtitle="Recorded activity totals by type.">
            <x-ui.table>
                <thead class="bg-med-canvas text-left text-xs font-semibold uppercase tracking-wide text-med-muted">
                    <tr>
                        <th class="px-4 py-3">Activity</th>
                        <th class="px-4 py-3 text-right">Count</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-med-line bg-white">
                    @forelse($typeBreakdown as $row)
                        <tr>
                            <td class="px-4 py-3 font-medium text-med-ink">{{ $row->label }}</td>
                            <td class="px-4 py-3 text-right font-semibold text-med-ink">{{ number_format($row->count) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="2" class="px-4 py-8 text-center text-sm text-med-muted">No activity found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.table>
        </x-ui.card>
    </div>

    <x-ui.card title="Activity Details" subtitle="The latest 15 matching activities on this page.">
        <x-ui.table>
            <thead class="bg-med-canvas text-left text-xs font-semibold uppercase tracking-wide text-med-muted">
                <tr>
                    <th class="px-4 py-3">Activity</th>
                    <th class="px-4 py-3">Details</th>
                    <th class="px-4 py-3">Date</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-med-line bg-white">
                @forelse($activities as $activity)
                    <tr>
                        <td class="px-4 py-3 font-medium text-med-ink">{{ $activity->activity_label }}</td>
                        <td class="px-4 py-3 text-med-muted">{{ $activity->subject ?? 'Record #' . $activity->id }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-med-muted">{{ \Carbon\Carbon::parse($activity->occurred_at)->format('M d, Y H:i') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-10 text-center text-sm text-med-muted">No activities found for the selected period.</td>
                    </tr>
                @endforelse
            </tbody>
        </x-ui.table>

        @if($activities->hasPages())
            <div class="mt-5 border-t border-med-line pt-4">
                {{ $activities->links() }}
            </div>
        @endif
    </x-ui.card>
</x-ui.page>
