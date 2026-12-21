@extends('layouts.admin')
@section('title', 'Contacts')
@section('content')
<x-list.header icon="fa-address-book" title="Contacts" eyebrow="Tools" subtitle="Phone book for anyone: relatives, AC repair, vendors, helpers. Contacts marked Only me are visible to you alone.">
    @if(can_route('contacts.create'))<a class="btn btn-primary" href="{{ route('contacts.create') }}"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add contact</a>@endif
</x-list.header>
<x-list.kpis :items="$kpis" />
<div class="panel list-panel">
    <x-list.toolbar :filters="$filters" search="Search name, number, company or notes…" :csv="true" />
    <div class="table-responsive">
        <table class="table list-table align-middle">
            <thead><tr>
                <x-list.th sort="name" default="name">Name</x-list.th>
                <th scope="col">Phone</th>
                <th scope="col">Group</th>
                <th scope="col">Notes</th>
                <th scope="col"><span class="visually-hidden">Actions</span></th>
            </tr></thead>
            <tbody>
            @forelse($contacts as $contact)
                <tr>
                    <td><span class="cell-main">{{ $contact->name }}@if($contact->is_private) <i class="fas fa-lock text-muted small" title="Only me" aria-label="Only me"></i>@endif</span>@if($contact->company)<span class="cell-sub">{{ $contact->company }}</span>@endif</td>
                    <td class="text-nowrap">
                        <a href="tel:{{ $contact->phone }}">{{ $contact->phone }}</a>
                        @if($url = $contact->whatsappUrl())<a class="ms-2 text-success" href="{{ $url }}" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp {{ $contact->name }}"><i class="fab fa-whatsapp" aria-hidden="true"></i></a>@endif
                        @if($contact->alt_phone)<span class="cell-sub"><a href="tel:{{ $contact->alt_phone }}">{{ $contact->alt_phone }}</a></span>@endif
                    </td>
                    <td>{{ $contact->group ?: '—' }}</td>
                    <td>{{ \Illuminate\Support\Str::limit($contact->notes, 80) ?: '—' }}<span class="cell-sub">Added by {{ $contact->creator?->name }}</span></td>
                    <td class="text-end text-nowrap">
                        @if(can_route('contacts.edit'))<a class="btn btn-outline-secondary btn-sm" href="{{ route('contacts.edit', $contact) }}">Edit</a>@endif
                        @if(can_route('contacts.destroy'))
                            <form class="d-inline" method="post" action="{{ route('contacts.destroy', $contact) }}" data-confirm="Remove {{ $contact->name }} from contacts?">
                                @csrf @method('DELETE')
                                <button class="btn btn-outline-danger btn-sm" type="submit">Delete</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <x-list.empty :colspan="5" message="No contacts yet." />
            @endforelse
            </tbody>
        </table>
    </div>
    <x-list.footer :paginator="$contacts" label="contacts" />
</div>
@endsection
