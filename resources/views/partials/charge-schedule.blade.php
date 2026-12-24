{{-- Agreed due dates of a package charge; payments settle the earliest installment first. --}}
@if($charge->installments->isNotEmpty())
    <table class="table table-sm mb-0">
        <caption class="caption-top">{{ $charge->label }} installments</caption>
        <thead><tr><th scope="col">Due date</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Outstanding</th><th scope="col">Status</th></tr></thead>
        <tbody>
        @foreach($charge->scheduleRows()->where('payable', '>', 0) as $row)
            <tr>
                <td>{{ $row->due_date->format('d M Y') }}</td>
                <td class="num">{{ currency_format(\App\Support\Money::decimal($row->payable)) }}</td>
                <td class="num">{{ currency_format(\App\Support\Money::decimal($row->outstanding)) }}</td>
                <td><x-list.status :value="$row->outstanding === 0 ? 'paid' : ($row->due_date->lt(today()) ? 'overdue' : 'pending')" /></td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
