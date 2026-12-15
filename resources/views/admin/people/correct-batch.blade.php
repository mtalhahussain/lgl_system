@if(! ($rejoining ?? false) && $transferBatches->isNotEmpty() && $enrollment->payments->isEmpty() && $enrollment->paid_amount == 0 && !$enrollment->enrollment_package_id)
    @if(can_route('enrollments.correct-batch'))<form method="post" action="{{ route('enrollments.correct-batch', $enrollment) }}" data-confirm="Correct this mistaken batch? The original enrollment will remain linked in history.">
        @csrf @method('PATCH')
        <label class="form-label" for="correction_batch_id">Correct batch</label>
        <select id="correction_batch_id" name="new_batch_id" class="form-select mb-2" required>
            @foreach($transferBatches as $batch)<option value="{{ $batch->id }}">{{ $batch->name }}</option>@endforeach
        </select>
        <label class="form-label" for="correction_reason">Correction reason</label>
        <input id="correction_reason" name="reason" class="form-control mb-2" minlength="5" maxlength="500" value="{{ old('reason') }}" required>
        <button class="btn btn-primary w-100">Correct batch</button>
        <p class="form-text">Same level only, before payments or academic records. Fee agreement and admission date stay unchanged; original enrollment stays in history.</p>
    </form>@endif
    <hr>
@endif
