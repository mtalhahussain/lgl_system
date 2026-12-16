<div>
    <label class="form-label" for="effective_date">Teacher change effective date (optional)</label>
    <input class="form-control" type="date" name="effective_date" id="effective_date"
           min="{{ $earliest }}" max="{{ today()->toDateString() }}" value="{{ old('effective_date') }}"
           aria-describedby="handover-help">
    @error('effective_date')<div class="text-danger small">{{ $message }}</div>@enderror
    <div class="form-text" id="handover-help">
        Leave blank to switch now. Choosing a date credits the new teacher for all classes from that day, including classes already recorded.
        @if($bulk) This applies to all running batches from the later of that date or each batch’s start. Upcoming batches move immediately. @endif
        Per-student earnings are split automatically at batch completion.
    </div>
</div>
