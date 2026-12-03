<?php

namespace App\Exceptions;

use RuntimeException;

/** Paystack refused a request or couldn't be reached. The full reply is logged where it's thrown. */
class PaystackException extends RuntimeException
{
    /** Shown to registrants instead of Paystack's own wording. */
    public const FRIENDLY_MESSAGE = "We couldn't start the payment right now. Please try again shortly or contact the organisers.";
}
