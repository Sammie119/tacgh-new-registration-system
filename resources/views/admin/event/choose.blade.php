@extends('layouts.app')

@section('title', 'TAC-GH | Choose Event')

@section('content')
    <main id="main" class="main">
        <section class="section">
            <div class="row justify-content-center">
                <div class="col-lg-6">
                    <div class="card">
                        <div class="card-body pt-4">
                            <h5 class="card-title p-0 mb-1"><i class="bi bi-calendar-event"></i> Choose an event</h5>
                            <p class="text-muted small">
                                Your account isn't working on an event right now. This can happen if you signed out on
                                another device or in another tab. Pick the event you want to work on to continue.
                            </p>

                            <x-notify-error :messages="$errors->all()" />

                            @if($events->isEmpty())
                                <div class="alert alert-warning mb-0">
                                    There are no active events. Please ask a system administrator to set one up.
                                </div>
                            @else
                                <form method="POST" action="{{ route('event.choose.store') }}">
                                    @csrf
                                    <label for="chooseEvent" class="form-label">Event</label>
                                    <select name="event_id" id="chooseEvent" class="form-select form-select-lg mb-3" required>
                                        <option value="" disabled selected>Select event</option>
                                        @foreach($events as $event)
                                            <option value="{{ $event->id }}">{{ $event->name }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn btn-primary w-100">
                                        <i class="bi bi-arrow-right-circle"></i> Continue
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>
@endsection
