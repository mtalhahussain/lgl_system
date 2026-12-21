@extends('layouts.admin')
@section('title', 'Expense categories')
@section('content')
<a class="back-link" href="{{ route('expenses.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Expenses</a>
<x-list.header icon="fa-tags" title="Expense categories" eyebrow="Finance" subtitle="Shared by all branches. A category in use can be deactivated but not deleted." />
<form class="panel pad-panel mb-4 row g-2 align-items-end" method="post" action="{{ route('expenses.categories.store') }}">
    @csrf
    <div class="col-sm-8">
        <label class="form-label" for="new_category">New category</label>
        <input class="form-control @error('name') is-invalid @enderror" id="new_category" name="name" maxlength="80" value="{{ old('name') }}" required>
        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-sm-4"><button class="btn btn-primary w-100" type="submit"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add category</button></div>
</form>
<div class="panel list-panel">
    <div class="table-responsive">
        <table class="table list-table align-middle">
            <thead><tr><th scope="col">Category</th><th scope="col" class="num">Expenses</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            @foreach($categories as $category)
                <tr>
                    <td>
                        <form id="category_{{ $category->id }}" method="post" action="{{ route('expenses.categories.update', $category) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="is_active" value="{{ $category->is_active ? 1 : 0 }}">
                            <label class="visually-hidden" for="category_name_{{ $category->id }}">Name of {{ $category->name }}</label>
                            <input class="form-control form-control-sm" id="category_name_{{ $category->id }}" name="name" maxlength="80" value="{{ $category->name }}" required>
                        </form>
                    </td>
                    <td class="num">{{ $category->expenses_count }}</td>
                    <td><x-list.status :value="$category->is_active ? 'active' : 'inactive'" /></td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-outline-secondary btn-sm" type="submit" form="category_{{ $category->id }}">Rename</button>
                        <form class="d-inline" method="post" action="{{ route('expenses.categories.update', $category) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="name" value="{{ $category->name }}">
                            <input type="hidden" name="is_active" value="{{ $category->is_active ? 0 : 1 }}">
                            <button class="btn btn-outline-{{ $category->is_active ? 'warning' : 'success' }} btn-sm" type="submit">{{ $category->is_active ? 'Deactivate' : 'Activate' }}</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
