@extends('layouts.admin')
@section('title', 'Branches')
@section('content')
<x-list.header icon="fa-code-branch" title="Branches" eyebrow="Management" subtitle="Each branch runs its own students, teachers, staff, batches and fees. Admin manages all branches.">
    <a class="btn btn-primary" href="{{ route('branches.create') }}"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add branch</a>
</x-list.header>
@error('branch')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
<div class="panel list-panel">
    <div class="table-responsive">
        <table class="table list-table align-middle">
            <thead><tr>
                <th scope="col">Branch</th>
                <th scope="col">Code</th>
                <th scope="col">Contact</th>
                <th scope="col" class="num">Students</th>
                <th scope="col" class="num">Teachers</th>
                <th scope="col" class="num">Staff</th>
                <th scope="col" class="num">Batches</th>
                <th scope="col">Status</th>
                <th scope="col"><span class="visually-hidden">Actions</span></th>
            </tr></thead>
            <tbody>
            @forelse($branches as $branch)
                <tr>
                    <td class="cell-main">{{ $branch->name }}<span class="cell-sub">{{ \Illuminate\Support\Str::limit($branch->address, 70) }}</span></td>
                    <td><span class="status-pill">{{ $branch->code }}</span></td>
                    <td>{{ $branch->phone ?: '—' }}<span class="cell-sub">{{ $branch->email }}</span></td>
                    <td class="num">{{ $counts['students'][$branch->id] ?? 0 }}</td>
                    <td class="num">{{ $branch->teachers_count }}</td>
                    <td class="num">{{ $counts['staff'][$branch->id] ?? 0 }}</td>
                    <td class="num">{{ $counts['batches'][$branch->id] ?? 0 }}</td>
                    <td><x-list.status :value="$branch->is_active ? 'active' : 'inactive'" /></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-outline-secondary btn-sm" href="{{ route('branches.edit', $branch) }}">Edit</a>
                        <form class="d-inline" method="post" action="{{ route('branches.toggle', $branch) }}">
                            @csrf @method('PATCH')
                            <button class="btn btn-outline-{{ $branch->is_active ? 'warning' : 'success' }} btn-sm" type="submit" @if($branch->is_active) data-confirm-click="Deactivate {{ $branch->name }}? Its records are kept." @endif>{{ $branch->is_active ? 'Deactivate' : 'Activate' }}</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty-state">No branches yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="form-text px-3 pb-3 mb-0">A branch with records cannot be deleted; deactivate it instead. Branch selection and per-branch data separation arrive in the next phases.</p>
</div>
@endsection
