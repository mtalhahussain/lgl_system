<fieldset>
    <legend class="h6 mb-1">Exam materials <span class="text-muted fw-normal">(optional)</span></legend>
    <p class="form-text mt-0">Files start private. Release individual files to this batch from the exam page. Up to 10 files, 20 MB each and 35 MB total per upload.</p>
    <div class="row g-3">
        @foreach(\App\Models\ExamMaterial::CATEGORIES as $key => [$label, $extensions])
            <div class="col-md-6">
                <label class="form-label" for="upload-{{ $key }}">{{ $label }} <small class="text-muted">{{ strtoupper(str_replace(',', ', ', $extensions)) }}</small></label>
                <input class="form-control" type="file" id="upload-{{ $key }}" name="materials[{{ $key }}][]" multiple accept=".{{ str_replace(',', ',.', $extensions) }}">
            </div>
        @endforeach
    </div>
    @foreach($errors->get('materials*') as $messages)
        @foreach($messages as $message)<p class="text-danger small mt-2">{{ $message }}</p>@endforeach
    @endforeach
</fieldset>
