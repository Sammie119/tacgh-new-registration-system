<?php

namespace App\Services\Registrant;

use App\Exceptions\PaystackException;
use App\Exports\RegistrationStageExport;
use App\Exports\RowsExport;
use App\Helpers\PayStackPayment;
use App\Helpers\Utils;
use App\Http\Traits\SMSNotify;
use App\Imports\RegistrationStageImport;
use App\Jobs\SmsNotificationJob;
use App\Jobs\WhatsappNotificationJob;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Country;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\Admin\Promotion;
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Pipelines\Registration\ConfirmationPipe;
use App\Pipelines\Registration\PaymentPipe;
use App\Pipelines\Registration\RegistrantPipe;
use App\Pipelines\Registration\RoomAllocationPipe;
use App\Services\Admin\PaymentService;
use App\Services\Payments\PaymentAttemptChecker;
use App\Services\Payments\PaymentRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Pipeline;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;

class RegistrantService
{
    use SMSNotify;

    public function index($event_id, ?string $search = null)
    {
        $query = $this->registrantListQuery($event_id, $search);

        $data['registrants'] = $query->paginate(50)->withQueryString();
        $data['search'] = $search;

        $lookupIds = $data['registrants']->pluck('title')->flatMap(fn ($t) => title_ids($t))
            ->merge($data['registrants']->pluck('gender'))
            ->filter()
            ->unique();
        $data['dropdown_names'] = Dropdown::whereIn('id', $lookupIds)->pluck('full_name', 'id');

        $checkInByIds = $data['registrants']->pluck('stage.check_in_by')->filter()->unique();
        $data['check_in_by_names'] = User::whereIn('id', $checkInByIds)->pluck('name', 'id');

        $roomIds = $data['registrants']->pluck('stage.room_no')->filter()->unique();
        $data['room_names'] = AccommodationRoom::whereIn('accommodation_rooms.id', $roomIds)
            ->join('accommodations', 'accommodations.id', '=', 'accommodation_rooms.residence_id')
            ->join('accommodation_blocks', 'accommodation_blocks.id', '=', 'accommodation_rooms.block_id')
            ->selectRaw("accommodation_rooms.id, CONCAT(COALESCE(accommodation_rooms.prefix, ''), accommodation_rooms.room_no, COALESCE(accommodation_rooms.suffix, ''), ' in ', accommodations.name, ', ', accommodation_blocks.name) as room_name")
            ->pluck('room_name', 'accommodation_rooms.id');

        return view('admin.registrant.index', $data);
    }

    /** Confirmed registrants of the event, newest first, narrowed by the search. */
    private function registrantListQuery($event_id, ?string $search)
    {
        $query = RegistrantStage::with('stage')
            ->where(['event_id' => $event_id, 'confirmed' => 'Yes'])
            ->orderBy('id', 'desc');

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('surname', 'like', "%{$search}%")
                    ->orWhere('other_names', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%")
                    ->orWhereHas('stage', function ($sq) use ($search) {
                        $sq->where('registration_no', 'like', "%{$search}%");
                    });
            });
        }

        return $query;
    }

    /** "Export to Excel" on All Registrants - same rows as the page, current search included. */
    public function exportRegistrants($event_id, ?string $search = null)
    {
        $stages = $this->registrantListQuery($event_id, $search)->get();

        $lookupIds = $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))
            ->merge($stages->pluck('gender'))
            ->filter()
            ->unique();
        $names = Dropdown::whereIn('id', $lookupIds)->pluck('full_name', 'id');
        $roomIds = $stages->pluck('stage.room_no')->filter()->unique();
        $rooms = AccommodationRoom::whereIn('accommodation_rooms.id', $roomIds)
            ->join('accommodations', 'accommodations.id', '=', 'accommodation_rooms.residence_id')
            ->join('accommodation_blocks', 'accommodation_blocks.id', '=', 'accommodation_rooms.block_id')
            ->selectRaw("accommodation_rooms.id, CONCAT(COALESCE(accommodation_rooms.prefix, ''), accommodation_rooms.room_no, COALESCE(accommodation_rooms.suffix, ''), ' in ', accommodations.name, ', ', accommodation_blocks.name) as room_name")
            ->pluck('room_name', 'accommodation_rooms.id');

        $rows = $stages->map(fn ($stage) => [
            $stage->stage->registration_no ?? '',
            strtoupper(trim(title_names($stage->title, $names).' '.$stage->first_name.' '.$stage->other_names.' '.$stage->surname)),
            $names[$stage->gender] ?? '',
            $stage->date_of_birth,
            $stage->phone_number,
            $stage->email,
            $stage->token,
            (float) ($stage->stage->total_fee ?? 0),
            $rooms[$stage->stage->room_no ?? 0] ?? '',
            $stage->stage->check_in ?? '',
        ])->all();

        return Excel::download(
            new RowsExport(['Reg. No.', 'Name', 'Gender', 'Date of Birth', 'Phone', 'Email', 'Token', 'Total Fee (GHS)', 'Room', 'Check-in'], $rows),
            'registrants-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    public function register()
    {
        $data['title'] = Utils::getLookups(22);
        $data['gender'] = Utils::getLookups(2);
        $data['marital_status'] = Utils::getLookups(3);
        $data['profession'] = Utils::getLookups(10);
        $data['nations'] = Country::orderBy('name', 'asc')->get();

        return view('registrant.registration_form', $data);
    }

    /**
     * Position Held, Event Attending, Attendance Type, Other Names,
     * WhatsApp Number, and Emergency Contact Relationship are no longer
     * collected on the individual registration form - default them here
     * instead (address/position_held are NOT NULL with no DB default, so
     * they need an explicit placeholder; the rest are nullable or have
     * their own DB default and are simply omitted below).
     */
    public function registrantRegistration(array $data)
    {
        $activeEvents = Event::where('active_flag', 1)->where('status', '!=', 'Completed')->pluck('id');
        if ($activeEvents->count() !== 1) {
            return back()->with('error', 'Unable to determine which event to register you for - please contact the event office.')->withInput();
        }
        $data['event_id'] = $activeEvents->first();

        $token = Utils::generateUniqueToken(RegistrantStage::class, 6);

        $data['phone_number'] = Utils::normalizeGhanaPhone($data['phone_number']);
        $data['whatsapp_number'] = Utils::normalizeGhanaPhone($data['whatsapp_number'] ?? $data['phone_number']);
        $data['emergency_contacts_phone_number'] = Utils::normalizeGhanaPhone($data['emergency_contacts_phone_number']);

        // Same name + date of birth + phone already registered for this
        // event: don't create a second record (or overwrite theirs) - offer
        // to resend their login token instead.
        $existing = app(DuplicateRegistrantChecker::class)->findExisting(
            $data['event_id'], $data['first_name'] ?? '', $data['surname'] ?? '', $data['date_of_birth'] ?? '', $data['phone_number']
        );
        if ($existing) {
            session()->put('duplicate_stage_id', $existing->id);

            return back()->withInput()->with('duplicate_registration', true);
        }
        session()->forget('duplicate_stage_id');

        $defaultPositionHeld = Dropdown::where('lookup_code_id', 5)->where('full_name', 'Member')->value('id') ?? 0;

        // create, not updateOrCreate: a different person who shares a phone,
        // birthday and gender (e.g. twins) must get their own record.
        $results = RegistrantStage::create([
            'date_of_birth' => $data['date_of_birth'],
            'gender' => $data['gender'],
            'phone_number' => $data['phone_number'],
            'event_id' => $data['event_id'],
            'title' => implode(',', (array) $data['title']),
            'first_name' => $data['first_name'],
            'surname' => $data['surname'],
            'marital_status' => $data['marital_status'],
            'nationality_id' => $data['nationality_id'],
            'whatsapp_number' => $data['whatsapp_number'],
            'email' => $data['email'],
            'address' => 'N/A',
            'position_held' => $defaultPositionHeld,
            'profession' => $data['profession'],
            'residence_country_id' => $data['residence_country_id'],
            'languages_spoken' => $data['languages_spoken'],
            'need_accommodation' => $data['need_accommodation'],
            'emergency_contacts_name' => $data['emergency_contacts_name'],
            'emergency_contacts_phone_number' => $data['emergency_contacts_phone_number'],
            'disability' => $data['disability'],
            'special_needs' => $data['special_needs'],
            'is_student' => $data['is_student'],
            'institution_name' => $data['is_student'] ? ($data['institution_name'] ?? null) : null,
            'token' => $token,
        ]);

        if ($results) {
            $reg_name = event_registrant_name($results->id);
            $event = get_event($results->event_id);

            if (! $event) {
                return back()->with('error', 'Event was not found!!!');
            }

            $event->is_payment_required == 'Yes' ?
                $msg = 'Congrats '.$results->first_name.' for your interest in '.$event->name.'. Registration is incomplete until full payment of the Event registration fee is made.'."\n".'Login token : '.$token :
                $msg = 'Congrats '.$results->first_name.' for your interest in '.$event->name.'. Use the details below to complete your Registration process.'."\n".'Login token : '.$token;

            $delivery = $this->sendLoginToken($msg, $results->whatsapp_number, $results->phone_number, $results->residence_country_id == 64, $results->id);

            return redirect(route('registrant_login', absolute: false))
                ->with('success', 'Registration Successful!! '.self::tokenDeliveryNote($delivery))
                ->with('new_token', ['token' => $token, 'kind' => 'individual', 'login' => $results->phone_number, 'delivery' => $delivery]);
        }

        return back()->with('error', 'Role Creation Unsuccessful!!!');
    }

    /**
     * "Resend my login token" after the form found them already registered.
     * Only the person found then (kept in the session) - never an id from
     * the request - and at most once every 10 minutes. Sent to the phone on
     * their record. Batch members have no token of their own (the batch
     * token opens the whole batch), so they're pointed to their leader.
     */
    public function resendToken()
    {
        $stage = RegistrantStage::find(session('duplicate_stage_id'));
        if (! $stage) {
            return redirect(route('registrant.registration', absolute: false))->with('error', 'Please fill in the registration form again.');
        }

        if (Cache::add('resend-token:'.$stage->id, 1, now()->addMinutes(10))) {
            $event = get_event($stage->event_id);
            $msg = $stage->batch_no
                ? 'You are registered for '.($event->name ?? 'this event').' in a batch. Please ask your batch leader for the batch login token.'
                : 'You are already registered for '.($event->name ?? 'this event').'.'."\n".'Login token : '.$stage->token;

            WhatsappNotificationJob::dispatch($stage->whatsapp_number ?: $stage->phone_number, $msg, $stage->id);
            if ($stage->residence_country_id == 64) {
                SmsNotificationJob::dispatch($stage->phone_number, $msg, $stage->id);
            }
        }
        session()->forget('duplicate_stage_id');

        return redirect(route('registrant_login', absolute: false))->with('success', "We've sent your login details to the phone number you registered with.");
    }

    /**
     * Find earlier registrations (any event) for a phone number or email so
     * a returning registrant can prefill the individual form. There is no
     * verification step, so some fields are deliberately withheld and must
     * be re-entered: date of birth, marital status, emergency contact phone
     * number and disability. Tokens and record ids never leave the server.
     * Everything else returned below is visible to anyone who knows the
     * phone number or email.
     */
    public function lookupPreviousRegistrants(string $identifier): array
    {
        $identifier = trim($identifier);

        $query = RegistrantStage::query();
        if (str_contains($identifier, '@')) {
            $query->whereRaw('LOWER(email) = ?', [strtolower($identifier)]);
        } else {
            $query->where('phone_number', Utils::normalizeGhanaPhone($identifier));
        }

        return $query->orderByDesc('id')
            ->limit(50)
            ->get()
            ->unique(fn ($reg) => strtolower(trim($reg->first_name).'|'.trim($reg->surname).'|'.$reg->gender))
            ->take(10)
            ->map(function ($reg) {
                $event = get_event($reg->event_id);
                $label = collect([
                    $this->maskName($reg->first_name.' '.$reg->surname),
                    get_dropdown_name($reg->gender),
                    $event ? trim($event->name.' '.($event->start_date ? date('Y', strtotime($event->start_date)) : '')) : null,
                ])->filter()->implode(' · ');

                return [
                    'label' => $label,
                    'fields' => [
                        'title' => $reg->title,
                        'first_name' => $reg->first_name,
                        'surname' => $reg->surname,
                        'gender' => $reg->gender,
                        'nationality_id' => $reg->nationality_id,
                        'residence_country_id' => $reg->residence_country_id,
                        'profession' => $reg->profession,
                        'languages_spoken' => $reg->languages_spoken,
                        'phone_number' => $reg->phone_number,
                        'email' => $reg->email,
                        'need_accommodation' => $reg->need_accommodation,
                        'is_student' => $reg->is_student,
                        'institution_name' => $reg->institution_name,
                        'emergency_contacts_name' => $reg->emergency_contacts_name,
                        'special_needs' => $reg->special_needs,
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * "Samuel Sarpong-Duah" -> "S****l S*****g-D***h": keep the first and
     * last letter of each name part so the right person is recognisable
     * without spelling the name out.
     */
    private function maskName(string $name): string
    {
        return preg_replace_callback('/\pL+/u', function ($m) {
            $part = $m[0];
            $len = mb_strlen($part);

            return $len <= 2
                ? mb_substr($part, 0, 1).str_repeat('*', $len - 1)
                : mb_substr($part, 0, 1).str_repeat('*', $len - 2).mb_substr($part, -1);
        }, trim($name));
    }

    public function individualRegistrationConfirm(array $data)
    {
        $result = Pipeline::send($data)->through(
            [
                ConfirmationPipe::class,
                RegistrantPipe::class,
                PaymentPipe::class,
            ]
        )->thenReturn();
        if ($result['amount'] > 0) {
            try {
                $response = (new PayStackPayment)->initializeTransaction($result);
            } catch (PaystackException $e) {
                PaymentAttempt::markFailed($result['reference'] ?? null, $e->getMessage());

                return back()->with('error', PaystackException::FRIENDLY_MESSAGE);
            }

            return redirect($response['data']['authorization_url']);
        }

        $data_results['registrant'] = $data;
        $data_results['confirmed_registrant'] = Registrant::where('stage_id', $data['id'])->first();

        if ($data_results['confirmed_registrant']->total_fee == 0) {
            $paid = OnlinePayment::where('reg_id', $data['id'])->sum('amount_paid');
            $approved = OnlinePayment::where('reg_id', $data['id'])->max('approved');

            if (Utils::isEligibleForRoomAllocation(0, $paid, $approved)) {
                (new RoomAllocationPipe)->autoRoomAllocation($data_results);
            }
        }

        return back()->with('success', 'Registration Confirmation Successful!!!');

    }

    /**
     * Change a confirmed registrant's accommodation / registration fee
     * choice: recalculates the total (with any active promotion) and the
     * amounts on their payments. Shared by the registrant's own update and
     * the admin edit. Returns why it was refused, or null when saved.
     */
    public function updateFeeChoices($stageId, $accommodationFeeId, $registrationFeeId): ?string
    {
        $newTotal = Utils::eventRegistrationFee($accommodationFeeId) + Utils::eventRegistrationFee($registrationFeeId);
        $paid = OnlinePayment::where('reg_id', $stageId)->sum('amount_paid');

        if ($paid > $newTotal) {
            return 'Select Registration Fee less than or equal to paid amount.';
        }

        // Changing the fee selection can move a registrant into or out of
        // an active promotion window - re-resolve promotion_id here too,
        // same as the initial confirmation snapshot.
        $eventId = Registrant::where('stage_id', $stageId)->value('event_id');
        $promotion = Promotion::currentlyActiveFor($eventId);

        $result = Registrant::where('stage_id', $stageId)->update([
            'accommodation_type' => $accommodationFeeId,
            'accommodation_fee' => Utils::eventRegistrationFee($accommodationFeeId),
            'registration_type' => $registrationFeeId,
            'registration_fee' => Utils::eventRegistrationFee($registrationFeeId),
            'total_fee' => $newTotal,
            'promotion_id' => $promotion?->id,
        ]);

        if ($result) {
            OnlinePayment::where('reg_id', $stageId)->update([
                'amount_to_pay' => $newTotal,
                'event_total_fee' => $newTotal,
            ]);
        }

        return null;
    }

    public function individualRegistrationUpdate(array $data)
    {
        $error = $this->updateFeeChoices($data['reg_id'], $data['accommodation_fee'], $data['registration_fee']);
        if ($error) {
            return back()->with('error', $error);
        }

        return back()->with('success', 'Registration Detail Updated Successful!!!');
    }

    public function exportRegistrationStage()
    {
        return Excel::download(new RegistrationStageExport, 'registration_template.xlsx');
    }

    public function batchImportRegistration($request)
    {
        // Event Attending is no longer a form field - auto-resolve it the
        // same way registrantRegistration() does, rather than trusting a
        // submitted event_id.
        $activeEvents = Event::where('active_flag', 1)->where('status', '!=', 'Completed')->pluck('id');
        if ($activeEvents->count() !== 1) {
            return back()->with('error', 'Unable to determine which event this batch is for - please contact the event office.')->withInput();
        }
        $event_id = $activeEvents->first();

        $batch_no = date('YmdHis');
        $token = Utils::generateUniqueToken(BatchLog::class);

        try {
            $import = new RegistrationStageImport($event_id, $batch_no, $request['email'], $request['is_student'], $request['institution_name'] ?? null);
            $results = DB::transaction(function () use ($request, $event_id, $batch_no, $token, $import) {
                Excel::import($import, $request->file('file'));

                $batchLog = BatchLog::create([
                    'batch_no' => $batch_no,
                    'event_id' => $event_id,
                    'email' => $request['email'],
                    'phone_number' => Utils::normalizeGhanaPhone($request['phone_number']),
                    // WhatsApp is optional on the form: fall back to the phone number,
                    // as the individual form does (the notification needs a number).
                    'whatsapp_number' => Utils::normalizeGhanaPhone($request['whatsapp_number'] ?: $request['phone_number']),
                    'token' => $token,
                ]);

                // People already registered, or listed twice, aren't registered
                // again but stay in the batch's results.
                foreach ($import->matches() as $match) {
                    $batchLog->uploadMatches()->create($match + ['event_id' => $event_id]);
                }

                return $batchLog;
            });
        } catch (ValidationException $e) {
            $messages = collect($e->failures())->flatMap(fn ($failure) => $failure->toArray())->implode(' ');

            return back()->with('error', 'Batch upload failed - nothing was registered. '.$messages);
        }

        $event = Event::find($results->event_id);

        if (! $event) {
            return back()->with('error', 'Event was not found!!!');
        }

        $event->is_payment_required == 'Yes' ?
            $msg = 'Congrats for your interest in '.$event->name.'. Registration is incomplete until full payment of the Event registration fee is made.'."\n".'Login token : '.$token :
            $msg = 'Congrats for your interest in '.$event->name.'. Use the details below to complete your Registration process.'."\n".'Login token : '.$token;

        $delivery = $this->sendLoginToken($msg, $results->whatsapp_number, $results->phone_number, true, $results->id);

        return redirect(route('registrant_login', absolute: false))
            ->with('success', self::batchUploadSummary($import).' '.self::tokenDeliveryNote($delivery))
            ->with('new_token', ['token' => $token, 'kind' => 'batch', 'login' => $results->phone_number, 'delivery' => $delivery]);
    }

    /**
     * Send a new login token by WhatsApp (and SMS when $sms), right now, so
     * the login page can say whether each went through. The jobs aren't
     * queued: dispatchSync() returns their handle() result.
     *
     * @return array{whatsapp: string, sms: string} each 'sent', 'failed' or 'skipped'
     */
    private function sendLoginToken(string $msg, ?string $whatsapp, ?string $phone, bool $sms, int $stageId): array
    {
        $send = function (string $job, ?string $to) use ($msg, $stageId): string {
            if (! $to) {
                return 'failed';
            }
            try {
                return $job::dispatchSync($to, $msg, $stageId) === true ? 'sent' : 'failed';
            } catch (\Throwable $e) {
                Log::warning('Login token could not be sent', ['job' => $job, 'error' => $e->getMessage()]);

                return 'failed';
            }
        };

        return [
            'whatsapp' => $send(WhatsappNotificationJob::class, $whatsapp),
            'sms' => $sms ? $send(SmsNotificationJob::class, $phone) : 'skipped',
        ];
    }

    private static function tokenDeliveryNote(array $delivery): string
    {
        return in_array('sent', $delivery, true)
            ? 'Your login token is shown below and was also sent to your phone.'
            : "Your login token is shown below. We couldn't send it to your phone, so please write it down.";
    }

    /** "8 new members registered. 2 already registered and 1 listed twice were not added again..." */
    private static function batchUploadSummary(RegistrationStageImport $import): string
    {
        $matches = collect($import->matches())->countBy('kind');
        $existing = $matches[BatchUploadMatch::EXISTING] ?? 0;
        $repeats = $matches[BatchUploadMatch::REPEAT] ?? 0;
        $new = $import->newCount();

        if ($new === 0 && $existing > 0 && $repeats === 0) {
            $message = 'Everyone in your upload was already registered for this event, so nobody new was added. They\'re shown on your batch page.';
        } else {
            $message = $new.' new '.Str::plural('member', $new).' registered.';
            $notAdded = array_filter([
                $existing ? "{$existing} already registered" : null,
                $repeats ? "{$repeats} listed twice" : null,
            ]);
            if ($notAdded) {
                $message .= ' '.implode(' and ', $notAdded).' '.(($existing + $repeats) === 1 ? 'was' : 'were').' not added again - they\'re shown on your batch page.';
            }
        }

        return 'Registration Successful!! '.$message;
    }

    public function registrantLogin(array $data)
    {
        $auth_key = $data['password'];
        // The login identifier is matched with an exact-string comparison
        // (Utils::check) against the stored phone_number, which is
        // normalized to +233XXXXXXXXX at registration time - without this,
        // typing the local format (0XXXXXXXXX) at login would never match.
        // Safe to always run through here since email addresses pass
        // through unchanged.
        $data['email'] = Utils::normalizeGhanaPhone($data['email']);
        if (strlen($data['password']) <= 7) {

            $reg = RegistrantStage::where('token', $auth_key)->first();

            if ($reg) {
                if (Utils::check($reg->phone_number, $data['email']) || Utils::check($reg->email, $data['email'])) {

                    session(['registrant' => $reg]);

                    return redirect(route('registrant_page', absolute: false));
                }

                return back()->with('error', 'Login Unsuccessful!!!. Try again.');
            }
        }

        $reg = BatchLog::where('token', $auth_key)->first();

        if ($reg) {
            if (Utils::check($reg->phone_number, $data['email']) || Utils::check($reg->email, $data['email'])) {

                session(['registrant' => $reg]);

                return redirect(route('registrant_page_batch', absolute: false));

            }

            return back()->with('error', 'Login Unsuccessful!!!. Try again.');
        }

        return back()->with('error', 'Login Unsuccessful!!!. Try again.');
    }

    public function individualLogin(array $reference)
    {
        if (! empty(session('registrant'))) {
            $data['registrant'] = session('registrant');
            $this->followUpOwnCheckout(['stage_id' => $data['registrant']['id']]);
            $data['title'] = Utils::getLookups(22);
            $data['gender'] = Utils::getLookups(2);
            $data['marital_status'] = Utils::getLookups(3);
            $data['profession'] = Utils::getLookups(10);
            $data['nations'] = Country::orderBy('name', 'asc')->get();
            $data['accommodation'] = Utils::feeOptionsFor($data['registrant']->event_id, 'accommodation');
            $data['registration'] = Utils::feeOptionsFor($data['registrant']->event_id, 'registration_fee');
            $data['confirmed_registrant'] = Registrant::where('stage_id', $data['registrant']['id'])->first();

            // A promotion that discounted this registrant's fee may have
            // ended since they last checked in - revert to the original
            // price if they still haven't paid in full, before showing
            // them (or letting them act on) a stale discounted balance.
            if ($data['confirmed_registrant']) {
                Promotion::revertExpiredDiscountIfUnpaid($data['confirmed_registrant']);
                $data['confirmed_registrant']->refresh();
            }

            $data['payments'] = OnlinePayment::where('reg_id', $data['registrant']['id'])->actualPayments()->get();

            if (! empty($reference)) {

                try {
                    $response = (new PayStackPayment)->verifyTransaction($reference['reference']);
                } catch (PaystackException) {
                    $response = ['status' => false];
                    session()->now('error', "We couldn't confirm your payment with Paystack just now. If you paid, it will show here shortly - please check again later.");
                }
                if ($response['status'] && $response['data']['status'] === 'success') {
                    $paymentDetails = $response['data'];

                    // Recorded once, however the confirmation arrives (here, the
                    // webhook or the scheduled check) - see PaymentRecorder.
                    (new PaymentRecorder)->recordSuccess($paymentDetails, $data, $response);

                    $data['confirmed_registrant'] = Registrant::where('stage_id', $data['registrant']['id'])->first();
                    $data['payments'] = OnlinePayment::where('reg_id', $data['registrant']['id'])->actualPayments()->get();
                }
            }

            $data['amount_paid'] = (float) $data['payments']->sum('amount_paid');
            // A checkout they started that Paystack hasn't confirmed (never counted as paid).
            $data['pending_attempt'] = PaymentAttempt::where(['stage_id' => $data['registrant']['id'], 'status' => PaymentAttempt::PENDING])->latest('id')->first();

            return view('registrant.individual', $data);
        }

        return redirect(route('registrant_login', absolute: false))->with('error', 'Login Unsuccessful!!!. Try again.');
    }

    public function batchLogin(array $reference)
    {
        if (! empty(session('registrant'))) {
            $data['get_data'] = session('registrant');
            $this->followUpOwnCheckout(['batch_log_id' => $data['get_data']->id]);
            $batchLog = BatchLog::find($data['get_data']->id) ?? $data['get_data'];
            // Its own members plus the already-registered people it includes.
            $data['batch'] = $batchLog->memberStages();
            $data['batch_no'] = $batchLog->batch_no;
            $includedIds = $batchLog->includedStageIds();

            if (! empty($reference)) {

                try {
                    $response = (new PayStackPayment)->verifyTransaction($reference['reference']);
                } catch (PaystackException) {
                    $response = ['status' => false];
                    session()->now('error', "We couldn't confirm your payment with Paystack just now. If you paid, it will show here shortly - please check again later.");
                }
                if ($response['status'] && $response['data']['status'] === 'success') {
                    $paymentDetails = $response['data'];

                    // Recorded once, however the confirmation arrives; the batch
                    // split comes from the payment attempt (PaymentRecorder).
                    (new PaymentRecorder)->recordSuccess($paymentDetails, $data, $response);
                }
            }

            $data += $this->batchOverview($data['batch'], $includedIds);
            $data += $this->batchUploadResults($data['get_data']);
            $data['pending_attempt'] = PaymentAttempt::where(['batch_log_id' => $data['get_data']->id, 'status' => PaymentAttempt::PENDING])->latest('id')->first();

            return view('registrant.batch', $data);
        }

        return redirect(route('registrant_login', absolute: false))->with('error', 'Login Unsuccessful!!!. Try again.');
    }

    /**
     * If this registrant (or batch) has a checkout Paystack hasn't confirmed
     * yet, ask Paystack now, so a payment that went through shows as paid
     * when they look. At most once every 2 minutes per attempt.
     */
    private function followUpOwnCheckout(array $owner): void
    {
        $attempt = PaymentAttempt::where($owner)->where('status', PaymentAttempt::PENDING)
            ->where('created_at', '<=', now()->subMinutes(2))
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinutes(2)))
            ->latest('id')->first();

        if ($attempt) {
            try {
                (new PaymentAttemptChecker(15))->check($attempt);
            } catch (\Throwable $e) {
                Log::warning('Checking a registrant\'s pending payment failed', ['reference' => $attempt->reference, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Printable registration slip for a confirmed individual registrant. */
    public function registrationSlip($stageId)
    {
        $stage = RegistrantStage::find($stageId);
        $registrant = Registrant::where('stage_id', $stageId)->first();

        if (! $stage || ! $registrant) {
            return redirect(route('registrant_page', absolute: false))->with('error', 'Your slip is available once your registration is confirmed.');
        }

        $event = get_event($registrant->event_id);
        $paid = (float) OnlinePayment::where('reg_id', $stageId)->actualPayments()->sum('amount_paid');

        return view('registrant.slip', [
            'stage' => $stage,
            'registrant' => $registrant,
            'event' => $event,
            'venue' => $event?->venue_id ? EventVenue::find($event->venue_id) : null,
            'name' => event_registrant_name($stageId),
            'room' => $registrant->room_no ? get_room_number($registrant->room_no) : null,
            'paid' => $paid,
            'balance' => max((float) $registrant->total_fee - $paid, 0),
        ]);
    }

    /**
     * Everything the batch page shows per member, loaded with a fixed
     * number of queries however large the batch is (the view used to run
     * several queries per row), plus the totals for the summary cards.
     */
    private function batchOverview($batch, $includedIds = null): array
    {
        $includedIds = collect($includedIds)->map(fn ($id) => (int) $id);
        $ids = $batch->pluck('id');

        $confirmed = Registrant::whereIn('stage_id', $ids)->orderByDesc('id')->get()->keyBy('stage_id');
        $paid = OnlinePayment::whereIn('reg_id', $ids)->actualPayments()
            ->selectRaw('reg_id, SUM(amount_paid) as paid')
            ->groupBy('reg_id')
            ->pluck('paid', 'reg_id');

        $lookupIds = $batch->pluck('title')->flatMap(fn ($t) => title_ids($t))
            ->merge($batch->pluck('gender'))
            ->filter()
            ->unique();
        $lookupNames = Dropdown::whereIn('id', $lookupIds)->pluck('full_name', 'id');

        $roomIds = $this->activeRoomIds($ids, $confirmed);
        $roomNames = $this->roomNames($roomIds);

        $members = $batch->map(function ($stage) use ($confirmed, $paid, $lookupNames, $roomNames, $roomIds, $includedIds) {
            $registrant = $confirmed[$stage->id] ?? null;
            $fee = (float) ($registrant->total_fee ?? 0);
            $amountPaid = (float) ($paid[$stage->id] ?? 0);

            return (object) [
                'stage' => $stage,
                'registrant' => $registrant,
                // Registered here (new) or an already-registered person the batch includes.
                'included' => $includedIds->contains((int) $stage->id),
                'payment_status' => ! $registrant ? 'Awaiting confirmation'
                    : ($amountPaid >= $fee ? 'Paid in full' : ($amountPaid > 0 ? 'Part-paid' : 'Not paid')),
                'name' => strtoupper(trim(title_names($stage->title, $lookupNames).' '.$stage->first_name.' '.$stage->other_names.' '.$stage->surname)),
                'gender' => $lookupNames[$stage->gender] ?? null,
                'room' => $registrant && isset($roomIds[$stage->id]) ? ($roomNames[$roomIds[$stage->id]] ?? null) : null,
                'fee' => $fee,
                'paid' => $amountPaid,
                'balance' => max($fee - $amountPaid, 0),
                'fully_paid' => $registrant && $amountPaid >= $fee,
            ];
        });

        return [
            'members' => $members,
            'summary' => (object) [
                'members' => $members->count(),
                'new_members' => $members->reject(fn ($m) => $m->included)->count(),
                'included' => $members->filter(fn ($m) => $m->included)->count(),
                'confirmed' => $members->filter(fn ($m) => $m->registrant)->count(),
                'total_fee' => $members->sum('fee'),
                'paid' => $members->sum('paid'),
                'balance' => max($members->sum('fee') - $members->sum('paid'), 0),
            ],
        ];
    }

    /** Dropdowns and fee options the batch member form needs. */
    public function batchMemberFormData($eventId): array
    {
        return [
            'title' => Utils::getLookups(22),
            'gender' => Utils::getLookups(2),
            'marital_status' => Utils::getLookups(3),
            'profession' => Utils::getLookups(10),
            'position_held' => Utils::getLookups(5),
            'nations' => Country::orderBy('name', 'asc')->get(),
            'events' => Event::where('active_flag', 1)->orderBy('name', 'asc')->get(),
            'accommodation' => Utils::feeOptionsFor($eventId, 'accommodation'),
            'registration' => Utils::feeOptionsFor($eventId, 'registration_fee'),
        ];
    }

    /**
     * stage id => room id: the active room assignment on any of the person's
     * records for their event (as Batch Room Allocation counts it), else the
     * room_no on their record. One query.
     */
    private function activeRoomIds($stageIds, $records)
    {
        $assigned = AssignedRoomEpisode::where('assigned_room_episodes.active_flag', 1)
            ->join('registrants', function ($join) {
                $join->on('registrants.id', '=', 'assigned_room_episodes.registrant_id')
                    ->on('registrants.event_id', '=', 'assigned_room_episodes.event_id');
            })
            ->whereIn('registrants.stage_id', collect($stageIds)->filter())
            ->pluck('assigned_room_episodes.room_id', 'registrants.stage_id');

        return collect($records)->filter(fn ($r) => $r->room_no)->mapWithKeys(fn ($r) => [$r->stage_id => $r->room_no])
            ->replace($assigned);
    }

    /** Room id => "101 in Hall 1, Block A", in one query. */
    private function roomNames($roomIds)
    {
        return AccommodationRoom::whereIn('accommodation_rooms.id', collect($roomIds)->filter()->unique())
            ->join('accommodations', 'accommodations.id', '=', 'accommodation_rooms.residence_id')
            ->join('accommodation_blocks', 'accommodation_blocks.id', '=', 'accommodation_rooms.block_id')
            ->selectRaw("accommodation_rooms.id, CONCAT(COALESCE(accommodation_rooms.prefix, ''), accommodation_rooms.room_no, COALESCE(accommodation_rooms.suffix, ''), ' in ', accommodations.name, ', ', accommodation_blocks.name) as room_name")
            ->pluck('room_name', 'accommodation_rooms.id');
    }

    /**
     * The people in this batch's upload who weren't registered again, with
     * the status of the registration they already have - in a fixed number
     * of queries. No contact details or amounts: the coordinator only needs
     * to see that they're covered.
     */
    private function batchUploadResults(BatchLog $batch): array
    {
        $matches = $batch->uploadMatches()->with('stage')->get();
        $stageIds = $matches->pluck('stage_id')->filter();

        $records = Registrant::whereIn('stage_id', $stageIds)->orderByDesc('id')->get()->keyBy('stage_id');
        $paid = OnlinePayment::whereIn('reg_id', $stageIds)->actualPayments()
            ->selectRaw('reg_id, SUM(amount_paid) as paid')->groupBy('reg_id')->pluck('paid', 'reg_id');
        $roomIds = $this->activeRoomIds($stageIds, $records);
        $rooms = $this->roomNames($roomIds);

        $existing = $matches->where('kind', BatchUploadMatch::EXISTING)->map(function ($match) use ($records, $paid, $rooms, $roomIds) {
            $stage = $match->stage;
            $record = $stage ? ($records[$stage->id] ?? null) : null;
            $fee = (float) ($record->total_fee ?? 0);

            return (object) [
                'id' => $match->id,
                'stage_id' => $match->stage_id ? (int) $match->stage_id : null,
                'included' => $match->included_at !== null,
                'row_no' => $match->row_no,
                'name' => strtoupper(trim($match->first_name.' '.$match->surname)),
                'registration_no' => $record->registration_no ?? null,
                'registered_as' => $stage && (int) $stage->batch_no !== 0 ? 'In another batch' : 'Individually',
                'confirmed' => (bool) $record,
                'payment' => ! $record ? 'Awaiting confirmation' : ((float) ($paid[$stage->id] ?? 0) >= $fee ? 'Paid in full' : 'Balance due'),
                // Gone, or registered for another event: can't be included.
                'includable' => $stage && (string) $stage->event_id === (string) $match->event_id,
                'room' => $record && isset($roomIds[$stage->id]) ? ($rooms[$roomIds[$stage->id]] ?? null) : null,
            ];
        })->values();

        $existingRows = $existing->pluck('row_no')->filter()->map(fn ($row) => (int) $row)->all();
        $repeats = $matches->where('kind', BatchUploadMatch::REPEAT)->map(fn ($match) => (object) [
            'row_no' => $match->row_no,
            'first_row' => $match->first_row,
            'name' => strtoupper(trim($match->first_name.' '.$match->surname)),
            // The first row was either registered here or was someone already registered.
            'first_was_existing' => in_array((int) $match->first_row, $existingRows, true),
        ])->values();

        return ['existing_people' => $existing, 'repeated_rows' => $repeats];
    }

    public function batchRegistrationConfirm($id)
    {
        $data['registrant'] = RegistrantStage::find($id);
        $data += $this->batchMemberFormData($data['registrant']->event_id);
        $data['confirmed_registrant'] = Registrant::where('stage_id', $id)->first();

        if ($data['confirmed_registrant']) {
            Promotion::revertExpiredDiscountIfUnpaid($data['confirmed_registrant']);
            $data['confirmed_registrant']->refresh();
        }

        return view('registrant.batch_confirmation', $data);
    }

    /** The member form, empty, for the batch page's "Add new member" button. */
    public function batchNewMember(BatchLog $batch)
    {
        $data = $this->batchMemberFormData($batch->event_id);
        $data['registrant'] = new RegistrantStage(['email' => $batch->email, 'event_id' => $batch->event_id, 'need_accommodation' => 1]);
        $data['confirmed_registrant'] = null;
        $data['form_action'] = route('batch.add_member');

        return view('registrant.batch_confirmation', $data);
    }

    /**
     * Adds someone left out of the upload to this batch and confirms them
     * in one step, through the same pipes as the Confirm button.
     */
    public function batchAddMember(array $data, BatchLog $batch)
    {
        $data['phone_number'] = Utils::normalizeGhanaPhone($data['phone_number']);
        $name = strtoupper(trim(preg_replace('/\s+/', ' ', $data['first_name'].' '.$data['surname'])));

        $existing = app(DuplicateRegistrantChecker::class)->findExisting($batch->event_id, $data['first_name'], $data['surname'], $data['date_of_birth'], $data['phone_number']);
        if ($existing) {
            if ((int) $existing->batch_no === (int) $batch->batch_no || $batch->includedStageIds()->contains((int) $existing->id)) {
                return back()->with('info', "{$name} is already a member of this batch.");
            }

            // Not registered again, but listed with the batch's other already-registered people.
            BatchUploadMatch::firstOrCreate(
                ['batch_log_id' => $batch->id, 'kind' => BatchUploadMatch::EXISTING, 'stage_id' => $existing->id],
                ['event_id' => $batch->event_id, 'first_name' => trim($data['first_name']), 'surname' => trim($data['surname'])]
            );

            return back()->with('info', "{$name} is already registered for this event, so they weren't added again. They're listed under Already registered, where you can include them in this batch.");
        }

        // Is Student / Institution Name were given once for the whole batch at upload.
        $sibling = RegistrantStage::where(['batch_no' => $batch->batch_no, 'event_id' => $batch->event_id])->first();

        DB::transaction(function () use (&$data, $batch, $sibling) {
            $stage = RegistrantStage::create([
                'title' => implode(',', (array) $data['title']),
                'first_name' => $data['first_name'],
                'surname' => $data['surname'],
                'gender' => $data['gender'],
                'date_of_birth' => $data['date_of_birth'],
                'marital_status' => $data['marital_status'],
                'nationality_id' => $data['nationality_id'],
                'phone_number' => $data['phone_number'],
                'whatsapp_number' => $data['phone_number'],
                'email' => $data['email'],
                'address' => 'N/A',
                'position_held' => Dropdown::where('lookup_code_id', 5)->where('full_name', 'Member')->value('id') ?? 0,
                'profession' => $data['profession'],
                'residence_country_id' => $data['residence_country_id'],
                'languages_spoken' => $data['languages_spoken'],
                'need_accommodation' => $data['need_accommodation'],
                'emergency_contacts_name' => $data['emergency_contacts_name'],
                'emergency_contacts_phone_number' => Utils::normalizeGhanaPhone($data['emergency_contacts_phone_number']),
                'disability' => $data['disability'],
                'special_needs' => $data['special_needs'],
                'is_student' => $sibling->is_student ?? 0,
                'institution_name' => $sibling->institution_name ?? null,
                'event_id' => $batch->event_id,
                'batch_no' => $batch->batch_no,
                'token' => Utils::generateUniqueToken(RegistrantStage::class, 6),
            ]);

            $data['id'] = $stage->id;
            Pipeline::send($data)->through([ConfirmationPipe::class, RegistrantPipe::class])->thenReturn();
        });

        return back()->with('success', "{$name} was added to your batch and confirmed.");
    }

    /**
     * Include an already-registered person from the upload in this batch:
     * they keep their own registration (number, login, payments) and are
     * confirmed and paid for with the batch from now on. Never registers
     * them again.
     */
    public function batchIncludeMember(BatchLog $batch, BatchUploadMatch $match)
    {
        $name = strtoupper(trim($match->first_name.' '.$match->surname));

        if (! $match->included_at) {
            $match->update(['included_at' => now()]);
        }

        return back()->with('success', "{$name} is now included in your batch. Their registration and anything already paid stay as they are; you can confirm and pay for them with the batch.");
    }

    public function batchIncludeAll(BatchLog $batch)
    {
        $count = BatchUploadMatch::where(['batch_log_id' => $batch->id, 'kind' => BatchUploadMatch::EXISTING])
            ->whereNull('included_at')
            ->whereHas('stage', fn ($q) => $q->where('event_id', $batch->event_id))
            ->update(['included_at' => now()]);

        return $count > 0
            ? back()->with('success', $count.' already-registered '.Str::plural('person', $count).' '.($count === 1 ? 'is' : 'are').' now included in your batch.')
            : back()->with('info', 'Everyone already registered is already included in your batch.');
    }

    /**
     * Take an included person back out of the batch. Their own registration
     * is untouched. Refused once the batch has paid, or is paying, for them,
     * so a batch payment always stays with its batch.
     */
    public function batchExcludeMember(BatchLog $batch, BatchUploadMatch $match)
    {
        $name = strtoupper(trim($match->first_name.' '.$match->surname));

        if (! $match->included_at) {
            return back()->with('info', "{$name} is not included in your batch.");
        }

        $paidByBatch = OnlinePayment::where(['reg_id' => $match->stage_id, 'batch_no' => $batch->batch_no])->exists();
        $beingPaid = PaymentAttempt::where(['batch_log_id' => $batch->id, 'status' => PaymentAttempt::PENDING])->get()
            ->contains(fn ($attempt) => collect($attempt->allocation)->contains(fn ($line) => (int) ($line['registrant_id'] ?? 0) === (int) $match->stage_id && (float) ($line['amount_paid'] ?? 0) > 0));

        if ($paidByBatch || $beingPaid) {
            return back()->with('error', "{$name} can't be removed from your batch: ".($paidByBatch ? 'the batch has already paid for them.' : 'a batch payment for them is still being processed.'));
        }

        $match->update(['included_at' => null]);

        return back()->with('success', "{$name} was removed from your batch. Their own registration is unchanged.");
    }

    public function batchRegistrationConfirmation(array $data)
    {
        $result = Pipeline::send($data)->through(
            [
                ConfirmationPipe::class,
                RegistrantPipe::class,
            ]
        )->thenReturn();

        if ($result) {
            return back()->with('success', 'Registration Confirmation Successful!!!');
        }

        return back()->with('error', 'Registration Confirmation Unsuccessful!!!');
    }

    public function batchPayment(array $data)
    {
        session(['batch_payment' => $data]);
        $data['total_fee'] = $data['total_amount_paid'];

        $batchLog = BatchLog::find($data['batch_id']);
        if (! $batchLog) {
            return back()->with('error', 'Batch was not found!!!');
        }

        // The real amount owed must be computed server-side across every
        // registrant actually in this batch, not trusted from the
        // client-submitted total_fee_to_pay hidden field or the submitted
        // reg[] list - either could be tampered or made incomplete (e.g.
        // omitting registrants with a real fee) to make the batch look
        // fully paid and reach the free room-allocation branch below
        // without any payment ever happening.
        $realTotalOwed = (new PaymentService)->batchOutstandingBalance($batchLog->id);

        $batchLog->update(['total_registration_fees' => $realTotalOwed]);

        if ($data['total_amount_paid'] > 0) {
            $result = (new PaymentService)->makePayment($data);

            try {
                $response = (new PayStackPayment)->initializeTransaction($result);
            } catch (PaystackException $e) {
                PaymentAttempt::markFailed($result['reference'] ?? null, $e->getMessage());

                return back()->with('error', PaystackException::FRIENDLY_MESSAGE);
            }

            return redirect($response['data']['authorization_url']);
        }

        if ($realTotalOwed == 0) {
            $batchLog->update(['confirmed' => 'Yes']);

            // No automatic room allocation for batches: an admin places the
            // whole batch from Batch Room Allocation.

            return back()->with('success', 'Registration Confirmation Successful!!!');
        }

        return back()->with('error', 'A payment is required to confirm this batch.');
    }

    public static function destroy($id)
    {
        $record = RegistrantStage::find($id);
        if ($record) {
            Registrant::where('stage_id', $id)->delete();
            $record->delete();

            return 1;
        }

        return 0;
    }
}
