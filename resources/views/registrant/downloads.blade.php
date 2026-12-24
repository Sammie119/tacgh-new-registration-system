<table class="table">
    <thead>
        <tr>
            <th scope="col">#</th>
            <th scope="col">File Name</th>
            <th scope="col">Downloads</th>
            <th scope="col">Action</th>
        </tr>
    </thead>
    <tbody>
        {{-- The signed-in registrant's or batch's event. Never clears the
             session: the batch page has no $registrant, and forgetting it
             here signed the batch out after every page load. --}}
        @php
            $downloadsOwner = is_object($registrant ?? null) ? $registrant : session('registrant');
            $downloadsEventId = is_object($downloadsOwner) ? $downloadsOwner->event_id : null;
        @endphp
        @if($downloadsEventId)
            @forelse(\App\Models\Admin\Download::where('event_id', $downloadsEventId)->get() as $key => $download)
                <tr>
                    <td style="width: 50px">{{ ++$key }}</td>
                    <td>{{ $download->file_name }}</td>
                    <td style="width: 100px">{{ $download->download_count }}</td>
                    <td style="width: 150px">
                        <a href="{{ route('registrant.download.file', $download->id) }}" class="btn btn-sm btn-primary"><i class="bi bi-download"></i> Download</a>
                    </td>
                </tr>
            @empty
                <tr>
                    <th colspan="5">No Data Found</th>
                </tr>
            @endforelse
        @endif
    </tbody>
</table>
