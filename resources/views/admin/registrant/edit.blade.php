{{-- Admin edit of a registrant's details (All Registrants → Edit). --}}
<form method="POST" action="{{ route('registrants.update', $registrant->id) }}">
    @csrf
    @method('put')

    <h6 class="text-muted">Personal Information</h6>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <x-input-checkbox-group :options="$title" :selected="title_ids($registrant->title)" name="title" required="true" label="Title" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="first_name" required="true" label="First Name" value="{{ $registrant->first_name }}" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="surname" required="true" label="Surname" value="{{ $registrant->surname }}" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="other_names" label="Other Names" value="{{ $registrant->other_names }}" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="$gender" :selected="$registrant->gender" name="gender" :type="0" required="true" label="Gender" />
        </div>
        <div class="col-md-4">
            <x-input-text type="date" name="date_of_birth" required="true" label="Date of Birth" value="{{ $registrant->date_of_birth }}" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="$marital_status" :selected="$registrant->marital_status" name="marital_status" :type="0" required="true" label="Marital Status" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="$nations" :selected="$registrant->nationality_id" name="nationality_id" :type="0" required="true" label="Nationality" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="$nations" :selected="$registrant->residence_country_id" name="residence_country_id" :type="0" required="true" label="Country of Residence" />
        </div>
    </div>

    <h6 class="text-muted">Contacts</h6>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <x-input-text type="tel" name="phone_number" required="true" label="Phone Number" value="{{ $registrant->phone_number }}" placeholder="0248000000" />
        </div>
        <div class="col-md-4">
            <x-input-text type="tel" name="whatsapp_number" label="WhatsApp Number" value="{{ $registrant->whatsapp_number }}" placeholder="0248000000" />
        </div>
        <div class="col-md-4">
            <x-input-text type="email" name="email" required="true" label="Email" value="{{ $registrant->email }}" />
        </div>
        <div class="col-md-12">
            <x-input-text type="text" name="address" label="Address" value="{{ $registrant->address }}" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="emergency_contacts_name" required="true" label="Emergency Contact Name" value="{{ $registrant->emergency_contacts_name }}" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="emergency_contacts_relationship" label="Emergency Contact Relationship" value="{{ $registrant->emergency_contacts_relationship }}" />
        </div>
        <div class="col-md-4">
            <x-input-text type="tel" name="emergency_contacts_phone_number" required="true" label="Emergency Contact Phone" value="{{ $registrant->emergency_contacts_phone_number }}" placeholder="0248000000" />
        </div>
    </div>

    <h6 class="text-muted">Other Information</h6>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <x-input-select :options="$position_held" :selected="$registrant->position_held" name="position_held" :type="0" label="Position Held" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="$profession" :selected="$registrant->profession" name="profession" :type="0" required="true" label="Profession" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="languages_spoken" required="true" label="Languages Spoken" value="{{ $registrant->languages_spoken }}" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="['Yes', 'No']" :selected="$registrant->need_accommodation" name="need_accommodation" :type="1" :values="[1, 0]" required="true" label="Need Accommodation" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="['Yes', 'No']" :selected="$registrant->disability" name="disability" :type="1" :values="[1, 0]" required="true" label="Disabled?" />
        </div>
        <div class="col-md-4">
            <x-input-text type="text" name="special_needs" required="true" label="Special Needs" value="{{ $registrant->special_needs }}" />
        </div>
        <div class="col-md-4">
            <x-input-select :options="['Yes', 'No']" :selected="(int) $registrant->is_student" name="is_student" :type="1" :values="[1, 0]" required="true" label="Student?" />
        </div>
        <div class="col-md-8">
            <x-input-text type="text" name="institution_name" label="Institution Name (students)" value="{{ $registrant->institution_name }}" />
        </div>
    </div>

    @if($confirmed_registrant)
        <h6 class="text-muted">Fees</h6>
        <p class="small text-muted mb-2">
            Current total <strong>GHS {{ number_format($confirmed_registrant->total_fee, 2) }}</strong>,
            paid <strong>GHS {{ number_format($amount_paid, 2) }}</strong>.
            Changing a fee recalculates the total; it can't go below what is already paid.
        </p>
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <x-input-select :options="$accommodation" :selected="$confirmed_registrant->accommodation_type" name="accommodation_fee" :type="0" required="true" label="Accommodation Fee" />
            </div>
            <div class="col-md-6">
                <x-input-select :options="$registration" :selected="$confirmed_registrant->registration_type" name="registration_fee" :type="0" required="true" label="Registration Fee" />
            </div>
        </div>
    @else
        <p class="small text-muted">Not confirmed yet: fees are chosen when the registrant confirms.</p>
    @endif

    <div class="modal-footer">
        <x-button type="button" class="btn-secondary btn-round" icon="bi bi-x-lg" name="Cancel" data-bs-dismiss="modal" />
        <x-button type="submit" class="btn-primary btn-round" icon="bi bi-check2" name="Save changes" />
    </div>
</form>
