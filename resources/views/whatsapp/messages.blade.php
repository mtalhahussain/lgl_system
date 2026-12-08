@extends('layouts.admin')
@section('title', 'WhatsApp Reminders')
@section('content')
<x-list.header icon="fab fa-whatsapp" title="WhatsApp Reminders" eyebrow="Finance" subtitle="Fee reminder history and delivery attempts" />
<x-list.kpis :items="$kpis" />
<div class="panel list-panel">
    <x-list.toolbar :filters="$filters" search="Search student or phone…" :csv="true" />
    <div class="table-responsive">
        <table class="table list-table">
            <thead><tr>
                <x-list.th sort="time" default="-time">Time</x-list.th>
                <th scope="col">Student</th>
                <th scope="col">Phone</th>
                <th scope="col">Type</th>
                <th scope="col" class="num">Amount</th>
                <th scope="col">Due date</th>
                <th scope="col">Status</th>
            </tr></thead>
            <tbody>
            @forelse($messages as $message)
                <tr>
                    <td>{{ $message->created_at->format('d M Y h:i A') }}</td>
                    <td>@if($message->student)<a href="{{ route('students.show', $message->student) }}">{{ $message->student->name }}</a><span class="cell-sub">{{ $message->enrollment?->batch?->name }}</span>@else — @endif</td>
                    <td>{{ $message->phone ?: '—' }}</td>
                    <td>{{ $message->kindLabel() }}@if($message->sender)<span class="cell-sub">by {{ $message->sender->name }}</span>@endif</td>
                    <td class="num">{{ $message->params[1] ?? '—' }}</td>
                    <td>{{ $message->params[2] ?? '—' }}</td>
                    <td><x-list.status :value="$message->status" />@if($message->error)<span class="cell-sub text-danger">{{ \Illuminate\Support\Str::limit($message->error, 140) }}</span>@endif</td>
                </tr>
            @empty
                <x-list.empty :colspan="7" message="No WhatsApp messages yet." />
            @endforelse
            </tbody>
        </table>
    </div>
    <x-list.footer :paginator="$messages" label="messages" />
</div>
@endsection
