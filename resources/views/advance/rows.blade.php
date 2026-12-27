<div class="table-responsive">
<table class="table table-sm align-middle bg-white">
    <thead><tr><th>Advance invoice</th><th>Date</th><th>Total</th><th>Created by</th><th>Actions</th></tr></thead>
    <tbody>
    @forelse($rows as $entry)
        @php($link = [...$params, $entry->id])
        <tr>
            <td>{{ $entry->invoice_no }}</td><td>{{ $entry->invoice_date->format('d M Y') }}</td>
            <td>₹{{ inr((float)$entry->grand_total) }}</td><td>{{ $entry->creator?->name ?: '#'.$entry->created_by }}</td>
            <td>
                <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="{{ route('advance.print',$link) }}">View / Print / PDF</a>
                @if($canWrite)
                    @if($entry->created_by == auth()->id() || auth()->user()->can('temp_bill.edit'))
                    <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="{{ route('advance.edit',$link) }}">Edit</a>
                    @endif
                    @if(($manage ?? false) && ($entry->created_by == auth()->id() || auth()->user()->can('temp_bill.delete')))
                        <form method="POST" class="d-inline" action="{{ route('advance.delete',$link) }}" onsubmit="return confirm('Delete this advance invoice?')">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                    @endif
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="5" class="text-muted">No advance invoices yet.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
