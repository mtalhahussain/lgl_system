@extends('layouts.admin')
@section('title', 'WhatsApp Delivery & Spend')
@section('content')
<x-list.header icon="fab fa-whatsapp" title="WhatsApp Delivery & Spend" eyebrow="Settings" subtitle="How many fee reminders reached students and what WhatsApp charged">
    <a class="btn btn-outline-secondary" href="{{ route('settings.index') }}#whatsapp-settings-heading"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>Back to Settings</a>
</x-list.header>
<form method="get" action="{{ route('whatsapp.usage') }}" class="d-flex flex-wrap align-items-end gap-2 mb-3" aria-label="Choose month">
    <a class="btn btn-outline-secondary" href="{{ route('whatsapp.usage', ['month' => $selected->copy()->subMonthNoOverflow()->format('Y-m')]) }}" aria-label="Previous month"><i class="fas fa-chevron-left" aria-hidden="true"></i></a>
    <div>
        <label class="form-label small mb-1" for="usage_month">Month</label>
        <input class="form-control" type="month" id="usage_month" name="month" max="{{ now()->format('Y-m') }}" value="{{ $selected->format('Y-m') }}">
    </div>
    <button class="btn btn-primary">Show</button>
    @unless($isCurrent)
        <a class="btn btn-outline-secondary" href="{{ route('whatsapp.usage', ['month' => $selected->copy()->addMonthNoOverflow()->format('Y-m')]) }}" aria-label="Next month"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
        <a class="btn btn-link" href="{{ route('whatsapp.usage') }}">This month</a>
    @endunless
</form>
@if($accountNote)<p class="alert alert-info small">{{ $accountNote }}</p>@endif
@include('whatsapp.partials.usage')
<p class="form-text">Each student's reminders, with delivery and charge, are on their profile and in Fee Management.</p>
@endsection
