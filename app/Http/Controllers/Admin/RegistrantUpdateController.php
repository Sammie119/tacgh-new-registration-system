<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\Utils;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Services\Registrant\RegistrantAdminService;
use Illuminate\Http\Request;

/** An admin correcting a registrant's details after registration. */
class RegistrantUpdateController extends Controller
{
    public function update(Request $request, RegistrantStage $stage, RegistrantAdminService $service)
    {
        abort_unless((string) $stage->event_id === (string) get_logged_in_user_event_id(), 404, 'Registrant not found in this event.');

        $confirmed = Registrant::where('stage_id', $stage->id)->exists();

        $data = $request->validate([
            'title' => 'required|array|min:1',
            'title.*' => 'integer|exists:lookups,id',
            'first_name' => 'required|string|max:100',
            'surname' => 'required|string|max:100',
            'other_names' => 'nullable|string|max:100',
            'gender' => 'required',
            'date_of_birth' => 'required|date',
            'marital_status' => 'required',
            'nationality_id' => 'required',
            'phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'whatsapp_number' => ['nullable', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'email' => 'required|email',
            'address' => 'nullable|string|max:255',
            'position_held' => 'nullable',
            'profession' => 'required',
            'residence_country_id' => 'required',
            'languages_spoken' => 'required',
            'need_accommodation' => 'required|boolean',
            'emergency_contacts_name' => 'required',
            'emergency_contacts_relationship' => 'nullable|string|max:100',
            'emergency_contacts_phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'disability' => 'required|boolean',
            'special_needs' => 'required',
            'is_student' => 'required|boolean',
            'institution_name' => 'required_if:is_student,1|nullable|string|max:255',
            // Fee choices only exist once confirmed, and must be this event's fees.
            'accommodation_fee' => $confirmed ? ['required', 'exists:event_fees,id,event_id,'.$stage->event_id.',fee_type,accommodation'] : 'prohibited',
            'registration_fee' => $confirmed ? ['required', 'exists:event_fees,id,event_id,'.$stage->event_id.',fee_type,registration_fee'] : 'prohibited',
        ], [
            'title.required' => 'Please select at least one title.',
            'phone_number.regex' => 'Phone number must be a valid Ghanaian number (e.g., 0248000000).',
            'whatsapp_number.regex' => 'WhatsApp number must be a valid Ghanaian number (e.g., 0248000000).',
            'emergency_contacts_phone_number.regex' => 'Emergency Contact number must be a valid Ghanaian number (e.g., 0248000000).',
            'institution_name.required_if' => 'Please enter the institution name.',
        ]);

        $changes = $service->update($stage, $data);

        return back()->with('success', $changes
            ? 'Registrant details updated successfully.'
            : 'Nothing changed: the details were already up to date.');
    }
}
