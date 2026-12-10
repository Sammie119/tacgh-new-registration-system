<?php

namespace App\Services;

use App\Enums\RolesEnum;
use App\Helpers\Utils;
use App\Models\Admin\EventVenue;
use Illuminate\Support\Facades\DB;

class FormCreateService
{
    /**
     * Roles allowed to create each resource type, mirroring the role
     * middleware already applied to that resource's create/update routes.
     */
    private const ROLES_ALLOWED_TO_CREATE = [
        'user' => [RolesEnum::SYSTEMADMIN, RolesEnum::SUPERADMIN],
        'permission' => [RolesEnum::SYSTEMDEVELOPER],
        'role' => [RolesEnum::SYSTEMDEVELOPER],
        'dropdown_category' => [RolesEnum::SYSTEMADMIN, RolesEnum::SUPERADMIN],
        'venue' => [RolesEnum::SYSTEMADMIN, RolesEnum::SUPERADMIN],
        'event' => [RolesEnum::SYSTEMADMIN, RolesEnum::SUPERADMIN],
        'forms' => [RolesEnum::SYSTEMADMIN, RolesEnum::SUPERADMIN],
        'financial_entry' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'downloads' => [RolesEnum::SYSTEMADMIN, RolesEnum::SUPERADMIN],
        'online_payment_correction' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'batch_cash_payment' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
    ];

    public static function create($type)
    {
        FormAuthorization::guard($type, self::ROLES_ALLOWED_TO_CREATE, requireWrite: true);

        switch ($type) {
            case 'user':
                $data['person_type'] = [];

                return view('auth.create', $data);

            case 'permission':
                return view('admin.permission.create');

            case 'role':
                return view('admin.role.create');

            case 'dropdown_category':
                return view('admin.dropdown.create');

            case 'venue':
                $data['regions'] = Utils::getLookups(4);

                return view('admin.accommodation.create', $data);

            case 'event':
                $data['venues'] = EventVenue::orderBy('name')->get();

                return view('admin.event.create', $data);

            case 'forms':
                return view('admin.forms.create');

            case 'financial_entry':
                $data['transaction_types'] = Utils::getLookups(23);

                return view('admin.finance.create', $data);

            case 'downloads':
                return view('admin.downloads.create');

            case 'online_payment_correction':
                $data['registrants'] = DB::table('vw_registration')->where('event_id', get_logged_in_user_event_id())->get();

                return view('admin.finance.online.online_create', $data);

            case 'batch_cash_payment':
                $data['batches'] = \App\Models\BatchLog::where('event_id', get_logged_in_user_event_id())->orderByDesc('id')->get(['batch_no', 'email', 'phone_number']);

                return view('admin.finance.cash.batch_pick', $data);

            default:
                return 'No Form Selected';
        }
    }
}
