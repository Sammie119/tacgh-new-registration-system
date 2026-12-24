<?php

namespace App\Http\Controllers;

use App\Exceptions\PaystackException;
use App\Helpers\PayStackPayment;
use App\Helpers\Utils;
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Services\Admin\PaymentService;
use App\Services\Registrant\RegistrantService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RegistrantController extends Controller
{
    private RegistrantService $registrant;

    private PaymentService $paymentService;

    public function __construct(RegistrantService $registrant, PaymentService $paymentService)
    {
        $this->registrant = $registrant;
        $this->paymentService = $paymentService;
    }

    public function index(Request $request)
    {
        return $this->registrant->index(get_logged_in_user_event_id(), $request->get('search'));
    }

    public function export(Request $request)
    {
        return $this->registrant->exportRegistrants(get_logged_in_user_event_id(), $request->get('search'));
    }

    /**
     * Display a listing of the resource.
     */
    public function register()
    {
        return $this->registrant->register();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->individualFormValidation($request, 'create');

        return $this->registrant->registrantRegistration($request->all());
    }

    /** "Resend my login token" after the form found them already registered. */
    public function resendToken()
    {
        return $this->registrant->resendToken();
    }

    public function lookupPreviousRegistrant(Request $request)
    {
        $request->validate([
            'identifier' => 'required|string|max:255',
        ]);

        return response()->json($this->registrant->lookupPreviousRegistrants($request->identifier));
    }

    public function exportRegistrationStage()
    {
        return $this->registrant->exportRegistrationStage();
    }

    public function individualRegistrationConfirm(Request $request)
    {
        $this->individualFormValidation($request, 'confirm');
        $this->authorizeIndividualRegistrant($request->id);

        return $this->registrant->individualRegistrationConfirm($request->all());
    }

    public function individualRegistrationUpdate(Request $request)
    {
        $this->authorizeIndividualRegistrant($request->reg_id);

        return $this->registrant->individualRegistrationUpdate($request->all());
    }

    public function batchRegistrationStage(Request $request)
    {
        // Accept 233XXXXXXXXX and spaced numbers too; stored as +233XXXXXXXXX.
        foreach (['phone_number', 'whatsapp_number'] as $field) {
            if ($request->filled($field)) {
                $request->merge([$field => Utils::normalizeGhanaPhone((string) $request->input($field))]);
            }
        }

        $request->validate([
            'email' => 'required|email',
            'phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'whatsapp_number' => ['nullable', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'is_student' => 'required|boolean',
            'institution_name' => 'required_if:is_student,1',
            'file' => 'required|mimes:csv,xlx,xls,xlsx|max:1048',
        ],
            [
                'phone_number.regex' => 'Phone number must be a valid Ghanaian number (e.g., 0248000000 or 233248000000).',
                'whatsapp_number.regex' => 'WhatsApp number must be a valid Ghanaian number (e.g., 0248000000 or 233248000000).',
                'institution_name.required_if' => 'Please enter the institution name.',
            ]);

        return $this->registrant->batchImportRegistration($request);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function registrationLogin(Request $request)
    {
        $request->validate([
            'email' => ['required'],
            'password' => ['required', 'string', 'min:6'],
        ]);

        return $this->registrant->registrantLogin($request->all());
    }

    public function individualLogin(Request $request)
    {
        return $this->registrant->individualLogin($request->all());
    }

    public function slip()
    {
        $session = session('registrant');

        if (! $session instanceof RegistrantStage) {
            return redirect(route('registrant_login', absolute: false))->with('error', 'Please log in to view your registration slip.');
        }

        return $this->registrant->registrationSlip($session->id);
    }

    public function registrantMakePayment(Request $request)
    {
        $request->validate([
            'stage_id' => 'required|exists:registrants,stage_id',
            'total_fee' => 'required|numeric|min:0.01',
        ]);
        $this->authorizeIndividualRegistrant($request->stage_id);

        $result = $this->paymentService->makePayment($request->all());

        try {
            $response = (new PayStackPayment)->initializeTransaction($result);
        } catch (PaystackException $e) {
            PaymentAttempt::markFailed($result['reference'] ?? null, $e->getMessage());

            return back()->with('error', PaystackException::FRIENDLY_MESSAGE);
        }

        return redirect($response['data']['authorization_url']);
    }

    public function batchLogin(Request $request)
    {
        return $this->registrant->batchLogin($request->all());
    }

    public function batchRegistrationConfirm($id)
    {
        $this->authorizeBatchRegistrant($id, true);

        return $this->registrant->batchRegistrationConfirm($id);
    }

    public function batchRegistrationConfirmation(Request $request)
    {
        $this->formValidation($request);
        $this->authorizeBatchRegistrant($request->id, true);

        return $this->registrant->batchRegistrationConfirmation($request->all());
    }

    public function batchNewMember()
    {
        return $this->registrant->batchNewMember($this->authorizeBatchSession());
    }

    public function batchAddMember(Request $request)
    {
        $batch = $this->authorizeBatchSession();

        // A new member has no stored values for the form's hidden emergency
        // contact fields, so they default to the member's own details.
        $request->merge([
            'emergency_contacts_name' => $request->input('emergency_contacts_name') ?: $request->input('first_name'),
            'emergency_contacts_phone_number' => $request->input('emergency_contacts_phone_number') ?: $request->input('phone_number'),
        ]);
        $this->formValidation($request, 'confirm');

        return $this->registrant->batchAddMember($request->all(), $batch);
    }

    public function batchPayment(Request $request)
    {
        $request->validate([
            'total_amount_paid' => 'required|numeric',
            'reg.*' => 'required',
        ]);

        $session = session('registrant');
        if (! $session instanceof BatchLog || (string) $session->id !== (string) $request->batch_id) {
            abort(403, 'You are not authorized to perform this action.');
        }

        $memberIds = (BatchLog::find($session->id) ?? $session)->memberStageIds();

        foreach ((array) $request->reg as $kay => $value) {
            // Members of the batch, or already-registered people it includes.
            if (! $memberIds->contains((int) ($value['registrant_id'] ?? 0))) {
                abort(403, 'You are not authorized to perform this action.');
            }

            $confirm = Registrant::where('stage_id', $value['registrant_id'])->first();
            if (! $confirm) {
                return back()->with('error', 'Line No. '.$kay.' has not been confirmed yet!!!');
            }
        }

        return $this->registrant->batchPayment($request->all());
    }

    /** Batch leader includes an already-registered person from their upload in the batch. */
    public function batchIncludeMember($match)
    {
        $batch = $this->authorizeBatchSession();

        return $this->registrant->batchIncludeMember($batch, $this->batchMatch($batch, $match));
    }

    public function batchIncludeAll()
    {
        return $this->registrant->batchIncludeAll($this->authorizeBatchSession());
    }

    public function batchExcludeMember($match)
    {
        $batch = $this->authorizeBatchSession();

        return $this->registrant->batchExcludeMember($batch, $this->batchMatch($batch, $match));
    }

    /**
     * An already-registered person listed on the session's own batch, for its
     * event. Anything else goes back to the batch page with the reason.
     */
    protected function batchMatch(BatchLog $batch, $matchId): BatchUploadMatch
    {
        $match = BatchUploadMatch::with('stage')->where(['id' => $matchId, 'batch_log_id' => $batch->id])->first();

        $reason = match (true) {
            ! $match => 'they are not on your batch upload',
            $match->kind !== BatchUploadMatch::EXISTING => 'they are not an already-registered person',
            ! $match->stage => 'their registration was removed',
            (string) $match->stage->event_id !== (string) $batch->event_id => 'they are registered for another event',
            default => null,
        };

        if ($reason) {
            Log::warning('Batch action refused', ['route' => request()->route()?->getName(), 'batch_log_id' => $batch->id, 'match_id' => $matchId, 'reason' => $reason]);
            $name = $match ? strtoupper(trim($match->first_name.' '.$match->surname)) : 'This person';

            throw new HttpResponseException(redirect(route('registrant_page_batch', absolute: false))
                ->with('error', "{$name} can't be changed in this batch: {$reason}."));
        }

        return $match;
    }

    public function registrantLogout()
    {
        session()->forget('registrant');

        return redirect(route('registrant_login', absolute: false))->with('success', 'Logout Successful!!!.');
    }

    public function removeFromBatch($id)
    {
        $this->authorizeBatchRegistrant($id);

        return RegistrantService::destroy($id);
    }

    /**
     * Require the logged-in session to be an individual registrant acting
     * on their own stage record — not a batch coordinator, and not someone
     * else's registration.
     */
    protected function authorizeIndividualRegistrant($id): void
    {
        $session = session('registrant');

        if (! $session instanceof RegistrantStage || (string) $session->id !== (string) $id) {
            abort(403, 'You are not authorized to perform this action.');
        }
    }

    /** Require the logged-in session to be a batch coordinator. */
    /**
     * The batch this browser is signed in to. Anyone else (signed out, or
     * signed in to an individual registration) is sent to the login page.
     */
    protected function authorizeBatchSession(): BatchLog
    {
        $session = session('registrant');

        if (! $session instanceof BatchLog) {
            Log::warning('Batch action refused', ['route' => request()->route()?->getName(), 'session' => get_debug_type($session), 'session_id' => is_object($session) ? ($session->id ?? null) : null, 'reason' => 'not signed in as a batch']);

            throw new HttpResponseException(redirect(route('registrant_login', absolute: false))
                ->with('error', "You're no longer signed in to your batch. Log in with your batch token and try again."));
        }

        return $session;
    }

    /**
     * Require the logged-in session to be a batch coordinator acting on a
     * registrant that belongs to their own batch. With $includedToConfirm, an
     * already-registered person included in the batch is also allowed - but
     * only to confirm them once: their confirmed registration stays theirs.
     */
    protected function authorizeBatchRegistrant($id, bool $includedToConfirm = false): void
    {
        $session = session('registrant');

        if (! $session instanceof BatchLog) {
            abort(403, 'You are not authorized to perform this action.');
        }

        $registrant = RegistrantStage::find($id);

        if ($registrant && $registrant->batch_no == $session->batch_no) {
            return;
        }

        $batch = BatchLog::find($session->id);
        if ($includedToConfirm && $registrant && $batch
            && $batch->includedStageIds()->contains((int) $registrant->id)
            && ! Registrant::where('stage_id', $registrant->id)->exists()) {
            return;
        }

        abort(403, 'You are not authorized to perform this action.');
    }

    /**
     * Position Held, Event Attending, Attendance Type, Other Names,
     * WhatsApp Number, Emergency Contact Relationship, and Address were
     * dropped from the individual registration/confirmation forms (they
     * either default automatically or are set once at initial sign-up -
     * see RegistrantService::registrantRegistration()/ConfirmationPipe).
     * This is deliberately separate from formValidation() below, which
     * stays as the batch confirmation form's validator - that form still
     * collects all of these fields.
     */
    protected function individualFormValidation(Request $request, string $type): void
    {
        $request->validate([
            'title' => 'required|array|min:1',
            'title.*' => 'integer|exists:lookups,id',
            'first_name' => 'required',
            'surname' => 'required',
            'gender' => 'required',
            'date_of_birth' => 'required|date',
            'marital_status' => 'required',
            'nationality_id' => 'required',
            'phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'email' => 'required|email',
            'profession' => 'required',
            'residence_country_id' => 'required',
            'languages_spoken' => 'required',
            'need_accommodation' => 'required|boolean',
            'emergency_contacts_name' => 'required',
            'emergency_contacts_phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'disability' => 'required|boolean',
            'special_needs' => 'required',
            'is_student' => 'required|boolean',
            'institution_name' => 'required_if:is_student,1',
            'accommodation_fee' => ($type === 'confirm') ? 'required|exists:event_fees,id' : 'nullable',
            'registration_fee' => ($type === 'confirm') ? 'required|exists:event_fees,id' : 'nullable',
            'amount_to_pay' => ($type === 'confirm') ? 'required|numeric' : 'nullable',
        ], [
            'title.required' => 'Please select at least one title.',
            'phone_number.regex' => 'Phone number must be a valid Ghanaian number (e.g., 0248000000).',
            'emergency_contacts_phone_number.regex' => 'Emergency Contact number must be a valid Ghanaian number (e.g., 0248000000).',
            'institution_name.required_if' => 'Please enter your institution name.',
        ]);
    }

    protected function formValidation(Request $request, $type = 'update'): void
    {
        $request->validate([
            'title' => 'required|array|min:1',
            'title.*' => 'integer|exists:lookups,id',
            'first_name' => 'required',
            'surname' => 'required',
            'gender' => 'required',
            'date_of_birth' => 'required|date',
            'marital_status' => 'required',
            'nationality_id' => 'required',
            'phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'email' => 'required|email',
            'profession' => 'required',
            'residence_country_id' => 'required',
            'languages_spoken' => 'required',
            'need_accommodation' => 'required|boolean',
            'emergency_contacts_name' => 'required',
            'emergency_contacts_phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'disability' => 'required|boolean',
            'special_needs' => 'required',
            'institution_name' => 'required_if:is_student,1',
            'accommodation_fee' => ($type === 'confirm') ? 'required|exists:event_fees,id' : 'nullable',
            'registration_fee' => ($type === 'confirm') ? 'required|exists:event_fees,id' : 'nullable',
            'amount_to_pay' => ($type === 'confirm') ? 'required|numeric' : 'nullable',
        ],
            [
                'title.required' => 'Please select at least one title.',
                'phone_number.regex' => 'Phone number must be a valid Ghanaian number (e.g., 0248000000).',
                'whatsapp_number.regex' => 'WhatsApp number must be a valid Ghanaian number (e.g., 0248000000).',
                'emergency_contacts_phone_number.regex' => 'Emergency Contact number must be a valid Ghanaian number (e.g., 0248000000).',
            ]);
    }
}
