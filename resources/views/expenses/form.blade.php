@extends('layouts.admin')
@section('title', 'Add expense')
@section('content')
<a class="back-link" href="{{ route('expenses.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i>Back to Expenses</a>
<x-list.header icon="fa-receipt" title="Add expense" eyebrow="Finance" :subtitle="'Recorded for '.app(\App\Support\BranchContext::class)->label().'. It is final once saved.'" />
<form class="panel form-panel" method="post" action="{{ route('expenses.store') }}">
    @csrf
    <div class="form-section">
        <div class="row g-3">
            <div class="col-md-4">
                <label for="spent_on" class="form-label required">Date</label>
                <input class="form-control @error('spent_on') is-invalid @enderror" id="spent_on" name="spent_on" type="date" max="{{ today()->toDateString() }}" value="{{ old('spent_on', today()->toDateString()) }}" required>
                @error('spent_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label for="expense_category_id" class="form-label required">Category</label>
                <select class="form-select @error('expense_category_id') is-invalid @enderror" id="expense_category_id" name="expense_category_id" required>
                    <option value="">Choose…</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" @selected((string) old('expense_category_id') === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                @error('expense_category_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label for="amount" class="form-label required">Amount</label>
                <input class="form-control @error('amount') is-invalid @enderror" id="amount" name="amount" inputmode="decimal" pattern="\d{1,10}(\.\d{1,2})?" title="Up to 2 decimals" value="{{ old('amount') }}" required>
                @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label for="method" class="form-label required">Paid by</label>
                <select class="form-select @error('method') is-invalid @enderror" id="method" name="method" required>
                    @foreach($methods as $value => $label)
                        <option value="{{ $value }}" @selected(old('method', 'cash') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('method')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label for="paid_to" class="form-label">Paid to</label>
                <input class="form-control @error('paid_to') is-invalid @enderror" id="paid_to" name="paid_to" maxlength="120" value="{{ old('paid_to') }}" placeholder="e.g. landlord, K-Electric">
                @error('paid_to')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label for="reference" class="form-label">Reference</label>
                <input class="form-control @error('reference') is-invalid @enderror" id="reference" name="reference" maxlength="100" value="{{ old('reference') }}" placeholder="Bill or cheque no.">
                @error('reference')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <label for="note" class="form-label">Note</label>
                <textarea class="form-control @error('note') is-invalid @enderror" id="note" name="note" rows="2" maxlength="1000">{{ old('note') }}</textarea>
                @error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn btn-outline-secondary" href="{{ route('expenses.index') }}">Cancel</a>
        <button class="btn btn-primary" type="submit">Save expense</button>
    </div>
</form>
@endsection
