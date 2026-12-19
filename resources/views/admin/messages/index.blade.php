@extends('layouts.app')

@section('title', 'TAC-GH | Messages')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Messages" />

        <section class="section">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <h5 class="card-title mb-0">Messages</h5>
                            <p class="small text-muted mb-0">Your own SMS and WhatsApp messages to registrants and batch leaders of this event.</p>
                        </div>
                        <a href="{{ route('messages.create') }}" class="btn btn-primary mt-3"><i class="bi bi-send"></i> New message</a>
                    </div>

                    <div class="table-responsive mt-3">
                        <table class="table align-middle">
                            <thead>
                                <tr>
                                    <th>Sent</th>
                                    <th>Message</th>
                                    <th>Channel</th>
                                    <th class="text-end">Sent</th>
                                    <th class="text-end">Failed</th>
                                    <th class="text-end">Skipped</th>
                                    <th class="text-end">Waiting</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($campaigns as $campaign)
                                    @php $c = $campaign->counts; @endphp
                                    <tr>
                                        <td class="small text-nowrap">{{ $campaign->created_at->format('d M Y, H:i') }}<div class="text-muted">{{ $campaign->sender->name ?? '—' }}</div></td>
                                        <td class="small" style="max-width: 420px">{{ \Illuminate\Support\Str::limit($campaign->body, 120) }}</td>
                                        <td class="small text-nowrap">{{ $campaign->channelLabel() }}</td>
                                        <td class="text-end text-success">{{ $c['sent'] }}</td>
                                        <td class="text-end {{ $c['failed'] ? 'text-danger fw-semibold' : '' }}">{{ $c['failed'] }}</td>
                                        <td class="text-end text-muted">{{ $c['skipped'] }}</td>
                                        <td class="text-end">{{ $c['pending'] + $c['sending'] }}</td>
                                        <td>
                                            <span class="badge {{ match ($campaign->status) { 'done' => 'bg-success', 'cancelled' => 'bg-secondary', default => 'bg-warning text-dark' } }}">
                                                {{ match ($campaign->status) { 'done' => 'Finished', 'cancelled' => 'Cancelled', default => 'Sending' } }}
                                            </span>
                                        </td>
                                        <td><a href="{{ route('messages.show', $campaign->id) }}" class="btn btn-sm btn-outline-primary">Open</a></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="9" class="text-muted">No messages sent for this event yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    {{ $campaigns->links() }}
                </div>
            </div>
        </section>
    </main>
@endsection
