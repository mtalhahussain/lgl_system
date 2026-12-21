@extends('layouts.admin')
@section('title', $contact ? 'Edit contact' : 'Add contact')
@section('content')
<a class="back-link" href="{{ route('contacts.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Contacts</a>
<x-list.header icon="fa-address-book" :title="$contact ? 'Edit contact' : 'Add contact'" eyebrow="Tools" :subtitle="$contact ? $contact->name : 'Save anyone\'s number: a relative, the AC repair person, a vendor…'" />
<form class="panel form-panel" method="post" action="{{ $contact ? route('contacts.update', $contact) : route('contacts.store') }}">
    @csrf
    @if($contact) @method('PUT') @endif
    <div class="form-section">
        <div class="row g-3">
            <div class="col-md-6">
                <label for="name" class="form-label required">Name</label>
                <input class="form-control @error('name') is-invalid @enderror" id="name" name="name" maxlength="120" value="{{ old('name', $contact?->name) }}" required>
                @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label for="group" class="form-label">Group</label>
                <input class="form-control @error('group') is-invalid @enderror" id="group" name="group" maxlength="60" list="contact-groups" value="{{ old('group', $contact?->group) }}" placeholder="e.g. Repair & maintenance">
                <datalist id="contact-groups">@foreach($groups as $group)<option value="{{ $group }}"></option>@endforeach</datalist>
                @error('group')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label for="phone" class="form-label required">Mobile number</label>
                <input class="form-control @error('phone') is-invalid @enderror" id="phone" name="phone" type="tel" inputmode="tel" maxlength="20" value="{{ old('phone', $contact?->phone) }}" placeholder="03001234567" required>
                @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label for="alt_phone" class="form-label">Other number</label>
                <input class="form-control @error('alt_phone') is-invalid @enderror" id="alt_phone" name="alt_phone" type="tel" inputmode="tel" maxlength="20" value="{{ old('alt_phone', $contact?->alt_phone) }}">
                @error('alt_phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label for="company" class="form-label">Company / role</label>
                <input class="form-control @error('company') is-invalid @enderror" id="company" name="company" maxlength="120" value="{{ old('company', $contact?->company) }}" placeholder="e.g. Cousin, AC technician">
                @error('company')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <label for="notes" class="form-label">Notes</label>
                <textarea class="form-control @error('notes') is-invalid @enderror" id="notes" name="notes" rows="2" maxlength="1000">{{ old('notes', $contact?->notes) }}</textarea>
                @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            @if(! $contact || (int) $contact->created_by === (int) auth()->id())
                <div class="col-12">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="is_private" name="is_private" value="1" @checked(old('is_private', $contact?->is_private))>
                        <label class="form-check-label" for="is_private">Only me (private: other Admins and Staff cannot see it)</label>
                    </div>
                </div>
            @endif
        </div>
    </div>
    <div class="form-actions">
        <a class="btn btn-outline-secondary" href="{{ route('contacts.index') }}">Cancel</a>
        <button class="btn btn-primary" type="submit">{{ $contact ? 'Save contact' : 'Add contact' }}</button>
    </div>
</form>
@endsection
