{{-- Compact WhatsApp reminder history. Expects $messages (newest first); optional $showBatch. --}}
@if($messages->isEmpty())
    <p class="text-muted small mb-0">No WhatsApp reminders sent yet.</p>
@else
    <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr>
            <th scope="col">Sent</th>
            @if($showBatch ?? false)<th scope="col">Batch</th>@endif
            <th scope="col">Type</th>
            <th scope="col">Status</th>
            <th scope="col">Cost</th>
            <th scope="col">By</th>
        </tr></thead>
        <tbody>
        @foreach($messages as $message)
            <tr>
                <td class="text-nowrap">{{ $message->created_at->format('d M Y, h:i A') }}@if(! empty($message->params[2]))<span class="cell-sub">Due {{ $message->params[2] }}</span>@endif</td>
                @if($showBatch ?? false)<td>{{ $message->enrollment?->batch?->name ?? '—' }}</td>@endif
                <td>{{ $message->kindLabel() }}</td>
                <td><x-list.status :value="$message->status" />
                    @if($message->read_at)<span class="cell-sub">Read {{ $message->read_at->format('d M, h:i A') }}</span>
                    @elseif($message->delivered_at)<span class="cell-sub">Delivered {{ $message->delivered_at->format('d M, h:i A') }}</span>@endif
                    @if($message->error)<span class="cell-sub text-danger">{{ \Illuminate\Support\Str::limit($message->error, 140) }}</span>@endif</td>
                <td>@if($message->isPaid() === true)<span class="status-pill tone-warn pill-plain">Charged</span>@elseif($message->isPaid() === false)<span class="status-pill tone-ok pill-plain">Free</span>@else<span class="text-muted">—</span>@endif</td>
                <td>{{ $message->sender?->name ?? 'Automatic' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif
