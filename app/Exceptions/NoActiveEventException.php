<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown by get_logged_in_user_event_id() when the signed-in user has no
 * active event. Pages are redirected to the "Choose an event" screen (and
 * come back afterwards); AJAX popups get a 409 their loader explains.
 */
class NoActiveEventException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Please choose an event first.');
    }

    public function render(Request $request): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $this->getMessage()], 409);
        }

        return redirect()->guest(route('event.choose'));
    }

    /** Expected situation, not an error worth logging. */
    public function report(): bool
    {
        return true;
    }
}
