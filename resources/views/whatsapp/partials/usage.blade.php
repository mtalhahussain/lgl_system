{{-- Delivery & spend panel. Expects $month, $lastMonth, $costsSyncedAt, $analyticsConfigured. --}}
@php
    $money = fn ($amount, $currency) => ($currency ? $currency.' ' : '').number_format((float) $amount, 2);
    $categoryLabel = fn ($key) => ucwords(str_replace(['_', '-'], ' ', $key));
@endphp
<section class="panel mb-4" aria-labelledby="wa-usage">
    <div class="panel-heading">
        <h2 id="wa-usage"><i class="fas fa-chart-column me-1 text-primary" aria-hidden="true"></i>Delivery &amp; spend</h2>
        <form method="post" action="{{ route('whatsapp.costs.sync') }}">@csrf<button class="btn btn-outline-primary btn-sm" @disabled(! $analyticsConfigured)><i class="fas fa-rotate me-1" aria-hidden="true"></i>Refresh spend from Meta</button></form>
    </div>
    <div class="pad-panel">
        <div class="tw:grid tw:grid-cols-1 tw:gap-4 tw:md:grid-cols-2">
            @foreach([$month, $lastMonth] as $i => $m)
                <div class="conn-card">
                    <div class="conn-step">{{ $m['heading'] ?? ($i === 0 ? 'This month' : 'Last month') }} · {{ $m['label'] }}</div>
                    <p class="conn-label mb-2">
                        @if($m['has_costs'])
                            Spend ≈ <strong>{{ $money($m['cost'], $m['currency']) }}</strong>
                        @else
                            <span class="text-muted">Spend not available{{ $analyticsConfigured ? ' yet' : '' }}</span>
                        @endif
                    </p>
                    <table class="table table-sm small mb-2">
                        <tbody>
                            <tr><th scope="row">Sent</th><td class="num">{{ $m['sent'] }}</td><th scope="row">Delivered</th><td class="num">{{ $m['delivered'] }}</td></tr>
                            <tr><th scope="row">Read</th><td class="num">{{ $m['read'] }}</td><th scope="row">Failed</th><td class="num">{{ $m['failed'] }}</td></tr>
                            <tr><th scope="row">Charged</th><td class="num">{{ $m['paid'] }}</td><th scope="row">Free</th><td class="num">{{ $m['free'] }}</td></tr>
                        </tbody>
                    </table>
                    @if($m['by_category'])
                        <p class="conn-fix mb-0">@foreach($m['by_category'] as $category => $row){{ $categoryLabel($category) }}: {{ $row['volume'] }} msg · {{ $money($row['cost'], $m['currency']) }}@if(! $loop->last) &nbsp;|&nbsp; @endif @endforeach</p>
                    @endif
                </div>
            @endforeach
        </div>
        <p class="form-text mb-0 mt-2">
            Counts are fee reminders only (tests excluded). Delivered, read and charged/free come from WhatsApp's delivery updates.
            Spend is Meta's approximate figure in your WhatsApp account currency and may differ slightly from the invoice; it refreshes daily at 06:30.
            @unless($analyticsConfigured) Spend appears once the WhatsApp Business Account ID is added to the server settings.@endunless
            @if($costsSyncedAt) Last read {{ $costsSyncedAt->diffForHumans() }}.@endif
        </p>
    </div>
</section>
