@extends('layouts.admin')
@section('title', $branch ? 'Edit branch' : 'Add branch')
@section('content')
<a class="back-link" href="{{ route('branches.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Branches</a>
<x-list.header icon="fa-code-branch" :title="$branch ? 'Edit branch' : 'Add branch'" eyebrow="Management" :subtitle="$branch ? $branch->name.' · '.$branch->code : 'Name, code and contact details printed on receipts'" />
<form class="panel form-panel" method="post" action="{{ $branch ? route('branches.update', $branch) : route('branches.store') }}">
    @csrf
    @if($branch) @method('PUT') @endif
    <div class="form-section">
        <h2 class="form-section-title">Branch</h2>
        <div class="row g-3">
            <div class="col-md-8">
                <label for="name" class="form-label required">Branch name</label>
                <input class="form-control @error('name') is-invalid @enderror" id="name" name="name" maxlength="120" value="{{ old('name', $branch?->name) }}" required>
                @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label for="code" class="form-label required">Code</label>
                <input class="form-control text-uppercase @error('code') is-invalid @enderror" id="code" name="code" maxlength="10" pattern="[A-Za-z0-9]{2,10}" value="{{ old('code', $branch?->code) }}" placeholder="ISB" required aria-describedby="code-help">
                @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <p class="form-text mb-0" id="code-help">2–10 letters or digits. Prefixes new receipt numbers.</p>
            </div>
            <div class="col-12">
                <label for="address" class="form-label">Address</label>
                <textarea class="form-control @error('address') is-invalid @enderror" id="address" name="address" rows="2" maxlength="500">{{ old('address', $branch?->address) }}</textarea>
                @error('address')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label for="phone" class="form-label">Phone</label>
                <input class="form-control @error('phone') is-invalid @enderror" id="phone" name="phone" maxlength="30" value="{{ old('phone', $branch?->phone) }}">
                @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label for="email" class="form-label">Email</label>
                <input class="form-control @error('email') is-invalid @enderror" id="email" name="email" type="email" maxlength="255" value="{{ old('email', $branch?->email) }}">
                @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn btn-outline-secondary" href="{{ route('branches.index') }}">Cancel</a>
        <button class="btn btn-primary" type="submit">{{ $branch ? 'Save branch' : 'Create branch' }}</button>
    </div>
</form>
@endsection
