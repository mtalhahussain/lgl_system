@extends('layouts.admin')
@section('title', 'Student Dashboard')
@section('content')
<div class="page-heading"><div><div class="eyebrow">YOUR WORKSPACE</div><h1><i class="fas fa-tachometer-alt me-2 text-primary" aria-hidden="true"></i>Student Dashboard</h1><p class="page-subtitle">Stay connected with your classes and learning progress.</p></div><span class="status-pill">{{ now()->format('d M Y') }}</span></div>
<p class="panel panel-note">Attendance: {{ $attendance['attendance_rate'] === null ? 'No marked classes' : $attendance['attendance_rate'].'%' }}. Unmarked sessions through today: {{ $unmarked }}.</p>
<section class="panel tw:mb-6"><div class="panel-heading"><h2>My Levels</h2></div>
<div class="table-responsive"><table class="table list-table">
    <thead><tr><th scope="col">Level</th><th scope="col">Batch</th><th scope="col">Status</th><th scope="col">Outstanding</th><th scope="col">Attachments</th></tr></thead>
    <tbody>
    @forelse($enrollments as $enrollment)
        <tr>
            <td>{{ $enrollment->batch->course->name }} ({{ $enrollment->batch->course->level }})</td>
            <td>{{ $enrollment->batch->name }}
            </td>
            <td>{{ ucfirst($enrollment->status) }}</td>
            <td>{{ currency_format($enrollment->remaining_fee) }}</td>
            <td>@if(in_array($enrollment->status, ['active', 'completed']))@include('materials.level-attachments', ['course' => $enrollment->batch->course])@else<span class="text-muted">—</span>@endif</td>
        </tr>
    @empty<tr><td colspan="5">No enrollments.</td></tr>@endforelse
    </tbody>
</table></div></section>
@include('dashboards.student-session-list')
@endsection
