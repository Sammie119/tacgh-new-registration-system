<?php

namespace App\Services\Registrant;

use App\Helpers\Utils;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Services\Payments\PaymentRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin correcting a registrant's details after registration: profile,
 * contacts and, once confirmed, their fee choices. The event, login token,
 * batch and confirmation stay as they are.
 */
class RegistrantAdminService
{
    /** Profile fields an admin may change, as stored on registrant_stages. */
    public const PROFILE_FIELDS = [
        'title', 'first_name', 'surname', 'other_names', 'gender', 'date_of_birth', 'marital_status',
        'nationality_id', 'phone_number', 'whatsapp_number', 'email', 'address', 'position_held',
        'profession', 'residence_country_id', 'languages_spoken', 'need_accommodation',
        'emergency_contacts_name', 'emergency_contacts_relationship', 'emergency_contacts_phone_number',
        'disability', 'special_needs', 'is_student', 'institution_name',
    ];

    public function __construct(private RegistrantService $registrants) {}

    /** @return array<string, array{0: mixed, 1: mixed}> changed field => [old, new] */
    public function update(RegistrantStage $stage, array $data): array
    {
        $updates = [
            'title' => implode(',', (array) $data['title']),
            'first_name' => $data['first_name'],
            'surname' => $data['surname'],
            'other_names' => $data['other_names'] ?? null,
            'gender' => $data['gender'],
            'date_of_birth' => $data['date_of_birth'],
            'marital_status' => $data['marital_status'],
            'nationality_id' => $data['nationality_id'],
            'phone_number' => Utils::normalizeGhanaPhone($data['phone_number']),
            'whatsapp_number' => Utils::normalizeGhanaPhone(($data['whatsapp_number'] ?? null) ?: $data['phone_number']),
            'email' => $data['email'],
            // Required in the table: left blank keeps what is stored.
            'address' => ($data['address'] ?? null) ?: $stage->address,
            'position_held' => ($data['position_held'] ?? null) ?: $stage->position_held,
            'profession' => $data['profession'],
            'residence_country_id' => $data['residence_country_id'],
            'languages_spoken' => $data['languages_spoken'],
            'need_accommodation' => $data['need_accommodation'],
            'emergency_contacts_name' => $data['emergency_contacts_name'],
            'emergency_contacts_relationship' => $data['emergency_contacts_relationship'] ?? null,
            'emergency_contacts_phone_number' => Utils::normalizeGhanaPhone($data['emergency_contacts_phone_number']),
            'disability' => $data['disability'],
            'special_needs' => $data['special_needs'],
            'is_student' => $data['is_student'],
            'institution_name' => $data['is_student'] ? ($data['institution_name'] ?? null) : null,
        ];

        $record = Registrant::primaryFor($stage->id, $stage->event_id);
        $feesChanged = $record && isset($data['accommodation_fee'], $data['registration_fee'])
            && ((string) $record->accommodation_type !== (string) $data['accommodation_fee']
                || (string) $record->registration_type !== (string) $data['registration_fee']);

        $changes = collect($updates)
            ->filter(fn ($value, $field) => (string) $stage->getOriginal($field) !== (string) $value)
            ->map(fn ($value, $field) => [$stage->getOriginal($field), $value])
            ->all();

        DB::transaction(function () use ($stage, $updates, $record, $feesChanged, $data, &$changes) {
            $stage->update($updates);

            if ($feesChanged) {
                $oldTotal = (float) $record->total_fee;
                $error = $this->registrants->updateFeeChoices($stage->id, $data['accommodation_fee'], $data['registration_fee']);
                if ($error) {
                    // Rolls the profile changes back too: nothing is half-saved.
                    throw ValidationException::withMessages(['accommodation_fee' => "The new fees total less than {$this->paidLabel($stage->id)} already paid. Choose fees of at least that amount."]);
                }
                $changes['total_fee'] = [$oldTotal, (float) Registrant::primaryFor($stage->id, $stage->event_id)->total_fee];
            }
        });

        if ($feesChanged) {
            $this->allocateRoomIfNowEligible($stage);
        }

        if ($changes) {
            activity('registrant')
                ->causedBy(auth()->user())
                ->performedOn($stage)
                ->withProperties(['changes' => $changes])
                ->log('Registrant details updated by admin');
        }

        return $changes;
    }

    private function paidLabel(int $stageId): string
    {
        return 'GHS '.number_format((float) OnlinePayment::where('reg_id', $stageId)->sum('amount_paid'), 2);
    }

    /** A lower fee can leave them fully paid: place them as a payment would (allocateRoomsFor checks eligibility). */
    private function allocateRoomIfNowEligible(RegistrantStage $stage): void
    {
        if (! Registrant::primaryFor($stage->id, $stage->event_id)?->room_no) {
            (new PaymentRecorder)->allocateRoomsFor([$stage->fresh()]);
        }
    }
}
