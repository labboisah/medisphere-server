@extends('layouts.modern')

@section('title', 'Plan Usage')
@section('page-title', 'Plan Usage')
@section('page-subtitle', 'Monitor this plan’s monthly record usage against its published limits.')

@section('content')
    @php
        $chartData = [
            'labels' => collect($usage['items'])->pluck('label')->all(),
            'used' => collect($usage['items'])->pluck('used')->all(),
            'limits' => collect($usage['items'])->map(fn ($item) => in_array($item['status'], ['finite', 'disabled'], true) ? $item['limit'] : null)->all(),
        ];
    @endphp

    <x-ui.page title="Plan Usage" subtitle="Monthly usage is counted across the organization using the plan’s calendar-month time zone.">
        <div class="space-y-6">
            <section class="rounded-md border border-med-line bg-white p-5 shadow-panel">
                <h2 class="text-lg font-semibold">Current monthly period</h2>
                <p class="mt-1 text-sm text-med-muted">
                    {{ $usage['period']['start'] }} – {{ $usage['period']['end'] }}
                    ({{ $usage['period']['timezone'] }})
                </p>
            </section>

            <section class="rounded-md border border-med-line bg-white p-5 shadow-panel">
                <h2 class="mb-4 text-lg font-semibold">Usage compared with plan limits</h2>
                <p class="mb-4 text-sm text-med-muted">The chart compares records counted this month with each published quota. Categories without a finite limit are shown in the table below.</p>
                <div class="relative h-[32rem]">
                    <canvas id="plan-usage-chart" role="img" aria-label="Monthly plan usage compared with plan limits"></canvas>
                </div>
                <script type="application/json" id="plan-usage-chart-data">@json($chartData)</script>
            </section>

            <section class="rounded-md border border-med-line bg-white p-5 shadow-panel">
                <h2 class="mb-4 text-lg font-semibold">Monthly usage details</h2>
                <div class="report-table-container">
                    <table class="report-table">
                        <caption>Organization-wide monthly plan usage</caption>
                        <thead>
                            <tr>
                                <th scope="col">Usage category</th>
                                <th scope="col">Used</th>
                                <th scope="col">Plan limit</th>
                                <th scope="col">Remaining</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($usage['items'] as $item)
                                <tr>
                                    <th scope="row">{{ $item['label'] }}</th>
                                    <td>{{ number_format($item['used']) }} {{ $item['unit'] }}</td>
                                    <td>
                                        @if($item['status'] === 'finite')
                                            {{ number_format($item['limit']) }}
                                        @elseif($item['status'] === 'disabled')
                                            0 (not included)
                                        @elseif(in_array($item['status'], ['absent', 'unlimited'], true))
                                            No finite limit
                                        @elseif($item['status'] === 'license_unavailable')
                                            Unavailable
                                        @else
                                            Could not verify
                                        @endif
                                    </td>
                                    <td>{{ $item['remaining'] === null ? '—' : number_format($item['remaining']) }}</td>
                                    <td>
                                        @if($item['message'])
                                            <span class="text-med-danger">{{ $item['message'] }}</span>
                                        @elseif($item['percentage'] !== null)
                                            {{ number_format($item['percentage'], 1) }}% used
                                        @elseif($item['status'] === 'disabled')
                                            Not included in plan
                                        @elseif($item['status'] === 'license_unavailable')
                                            License unavailable
                                        @else
                                            Unmetered
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </x-ui.page>
@endsection

@push('vite')
    @vite('resources/js/plan-usage.js')
@endpush
