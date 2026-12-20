@extends('layouts.admin')
@section('title', 'Enrollment #'.$enrollment->id)
@section('content')
@php $statusLabel = $enrollment->status === 'dropped' ? 'withdrawn' : null; @endphp
<x-show.hero icon="fa-file-signature" :eyebrow="$enrollment->student->student_id.' · Enrollment #'.$enrollment->id" :title="$enrollment->student->name" :status="$enrollment->status" :status-label="$statusLabel">
    <x-slot:meta>
        <span><i class="fas fa-layer-group" aria-hidden="true"></i>@if($enrollment->batch_id)<a href="{{ route('batches.show', $enrollment->batch) }}">{{ $enrollment->batch->name }}</a>@else Awaiting batch @endif · {{ $enrollment->batch->course->name }}</span>
        <span><i class="fas fa-calendar" aria-hidden="true"></i>Enrolled {{ $enrollment->enrollment_date?->format('d M Y') }}</span>
    </x-slot:meta>
    <a class="btn btn-primary" href="{{ route('fees.student', $enrollment->student) }}"><i class="fas fa-receipt me-1" aria-hidden="true"></i>Fees and payments</a>
    <a class="btn btn-outline-primary" href="{{ route('students.show', $enrollment->student) }}"><i class="fas fa-user me-1" aria-hidden="true"></i>Student</a>
</x-show.hero>

@include('admin.people.admission')
@endsection
