@foreach($files as $file)
    <div class="d-flex flex-wrap align-items-center gap-3 py-2 border-top">
        <div class="flex-grow-1 text-break">
            <strong>{{ \App\Models\ExamMaterial::CATEGORIES[$file->category][0] }}</strong>
            <a class="d-block" href="{{ route('exams.materials.file', ['material' => $file, 'download' => 1]) }}"><i class="fas fa-download me-1" aria-hidden="true"></i>{{ $file->original_name }}</a>
            @if($manage)
                <span class="cell-sub">Uploaded by {{ $file->uploader->name }} &middot; {{ $file->created_at->format('d M Y') }}</span>
            @endif
        </div>
        @if($file->category === 'audio')
            <audio class="mw-100" controls preload="none" aria-label="{{ $file->original_name }}" src="{{ route('exams.materials.file', $file) }}"></audio>
        @endif
        @if($manage)
            <span class="badge {{ $file->released_at ? 'bg-success' : 'bg-secondary' }}">{{ $file->released_at ? 'Released to batch' : 'Private' }}</span>
            <form method="post" action="{{ route('exams.materials.visibility', $file) }}" data-confirm="{{ $file->released_at ? 'Hide this file from students?' : 'Release '.$file->original_name.' to students in '.$exam->batch->name.'?' }}">
                @csrf @method('PATCH')
                <input type="hidden" name="release" value="{{ $file->released_at ? 0 : 1 }}">
                <button class="btn btn-sm btn-outline-primary">{{ $file->released_at ? 'Make private' : 'Release to students' }}</button>
            </form>
        @endif
    </div>
@endforeach
