<?php

namespace App\Services;

use App\Enums\RolesEnum;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignPermissionToRole;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\Admin\Promotion;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Services\Admin\AccommodationService;
use App\Services\Admin\AuthService;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class FormViewService
{
    /**
     * Roles allowed to view each resource type, mirroring the role
     * middleware already applied to that resource's admin pages/routes.
     */
    private const ROLES_ALLOWED_TO_VIEW = [
        'user_roles' => [RolesEnum::SYSTEMADMIN],
        'assign_permissions' => [RolesEnum::SYSTEMDEVELOPER],
        'dropdown' => [RolesEnum::SYSTEMADMIN],
        'accommodations' => [RolesEnum::SYSTEMADMIN, RolesEnum::ROOMALLOCATOR, RolesEnum::SUPERADMIN],
        'blocks_setup' => [RolesEnum::SYSTEMADMIN, RolesEnum::ROOMALLOCATOR, RolesEnum::SUPERADMIN],
        'generate_rooms' => [RolesEnum::SYSTEMADMIN, RolesEnum::ROOMALLOCATOR, RolesEnum::SUPERADMIN],
        'fees' => [RolesEnum::SYSTEMADMIN],
        'promotions' => [RolesEnum::SYSTEMADMIN],
        'financial_clearance' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'registrant_clearance' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'payment_history' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'cash_payment' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'batch_cash_members' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'cash_receipt' => [RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN],
        'registrant_details' => [RolesEnum::SYSTEMADMIN, RolesEnum::ROOMALLOCATOR, RolesEnum::SUPERADMIN, RolesEnum::REGISTRAR],
        'event_details' => [RolesEnum::SYSTEMADMIN],
        'batch_registrants' => [RolesEnum::SYSTEMADMIN, RolesEnum::ROOMALLOCATOR, RolesEnum::SUPERADMIN, RolesEnum::REGISTRAR],
    ];

    /** Which value the Approved select was changed to - only 1 (Disapproved) or 2 (Approved). */
    private static function requestedApprovedValue(): int
    {
        $value = (int) request()->query('approved');

        return in_array($value, [1, 2], true) ? $value : 2;
    }

    public static function view($type, $id)
    {
        FormAuthorization::guard($type, self::ROLES_ALLOWED_TO_VIEW);

        switch ($type) {
            case 'user_roles':
                $user = User::find($id);
                abort_if(! $user, 404, 'User not found.');
                abort_unless(AuthService::canManage($user), 403, AuthService::DEVELOPER_ONLY_MESSAGE);

                $data['user'] = $user->id;
                // Only a System Developer can give the System Developer role.
                $data['roles'] = Role::select('id', 'name')
                    ->when(! auth()->user()->hasRole(RolesEnum::SYSTEMDEVELOPER->value), fn ($q) => $q->where('name', '!=', RolesEnum::SYSTEMDEVELOPER->value))
                    ->get();
                $data['assigned_roles'] = $user->getRoleNames()->toArray();
                $data['permissions'] = Permission::select('id', 'name')->get();
                //                $data['assigned_permissions'] = $user->getPermissionNames()->toArray();
                $data['role_to_permissions'] = AssignPermissionToRole::where('user_id', $id)->get();

                return view('auth.create_user_role', $data);

            case 'assign_permissions':
                $data['role'] = $id;
                $data['permissions'] = Permission::get();
                $data['get_permissions'] = DB::table('role_has_permissions')->where('role_id', $id)->pluck('permission_id')->toArray();

                return view('admin.role.assign_permissions', $data);

            case 'dropdown':
                $data['category_id'] = $id;
                $data['dropdowns'] = Dropdown::where('lookup_code_id', $id)->get();

                return view('admin.dropdown.dropdowns', $data);

            case 'accommodations':
                $data['accommodation_id'] = $id;
                $data['accommodations'] = Accommodation::where('venue_id', $id)->get();

                return view('admin.accommodation.accommodation', $data);

            case 'blocks_setup':
                $data['resident'] = Accommodation::find($id);
                abort_if(! $data['resident'], 404, 'Accommodation not found.');

                $data['blocks'] = AccommodationBlock::where('residence_id', $id)->get();

                return view('admin.accommodation.resident.setup_block', $data);

            case 'generate_rooms':
                $data['block'] = AccommodationBlock::find($id);
                abort_if(! $data['block'], 404, 'Accommodation block not found.');

                $data['rooms'] = AccommodationRoom::where('block_id', $id)->get();

                return view('admin.accommodation.room.create', $data);

            case 'fees':
                $data['event_id'] = $id;
                $data['accommodation'] = EventFees::where([
                    'fee_type' => 'accommodation',
                    'event_id' => $id,
                ])->get();
                $data['registration'] = EventFees::where([
                    'fee_type' => 'registration_fee',
                    'event_id' => $id,
                ])->get();

                return view('admin.event.fees', $data);

            case 'promotions':
                $data['event_id'] = $id;
                $data['promotions'] = Promotion::where('event_id', $id)->orderByDesc('starts_at')->get();

                return view('admin.event.promotions', $data);

            case 'financial_clearance':
                $payment = OnlinePayment::find($id);
                abort_if(! $payment, 404, 'Payment not found.');

                $data['payment_id'] = $payment->id;
                $data['reg_id'] = $payment->reg_id;
                $data['amount_to_pay'] = $payment->amount_to_pay;
                $data['payment_made'] = OnlinePayment::where([
                    'reg_id' => $payment->reg_id,
                    'event_id' => $payment->event_id,
                ])->sum('amount_paid');
                $data['approved_value'] = self::requestedApprovedValue();

                return view('admin.finance.financial_clearance', $data);

            case 'registrant_clearance':
                // Same form, keyed by registrant ($id = registrants_stage id)
                // so finance can clear someone who hasn't paid anything yet.
                $registrant = Registrant::where('stage_id', $id)
                    ->where('event_id', get_logged_in_user_event_id())
                    ->first();
                abort_if(! $registrant, 404, 'Registrant not found.');

                $data['payment_id'] = null;
                $data['reg_id'] = $registrant->stage_id;
                $data['amount_to_pay'] = $registrant->total_fee;
                $data['payment_made'] = OnlinePayment::where([
                    'reg_id' => $registrant->stage_id,
                    'event_id' => $registrant->event_id,
                ])->sum('amount_paid');
                $data['approved_value'] = self::requestedApprovedValue();

                return view('admin.finance.financial_clearance', $data);

            case 'cash_payment':
                $eventId = get_logged_in_user_event_id();
                $stage = RegistrantStage::where(['id' => $id, 'event_id' => $eventId])->first();
                abort_if(! $stage, 404, 'Registrant not found.');
                $owed = app(\App\Services\Payments\CashPaymentService::class)->balanceFor($stage, $eventId);
                abort_if(! $owed['record'], 404, 'Registrant has not confirmed yet.');

                return view('admin.finance.cash.individual', $owed + [
                    'stage' => $stage,
                    'name' => trim(preg_replace('/\s+/', ' ', (string) event_registrant_name($stage->id))),
                ]);

            case 'cash_receipt':
                return app(\App\Services\Payments\CashPaymentListService::class)->show(get_logged_in_user_event_id(), (string) $id);

            case 'batch_cash_members':
                $eventId = get_logged_in_user_event_id();
                $cash = app(\App\Services\Payments\CashPaymentService::class);
                $batchLog = \App\Models\BatchLog::where(['batch_no' => $id, 'event_id' => $eventId])->first();
                // Its own members and the already-registered people it includes.
                $stages = $batchLog ? $batchLog->memberStages() : RegistrantStage::where(['batch_no' => $id, 'event_id' => $eventId])->orderBy('id')->get();
                $includedIds = $batchLog ? $batchLog->includedStageIds() : collect();
                $members = $stages->where('event_id', $eventId)
                    ->map(function ($stage) use ($cash, $eventId, $includedIds) {
                        $owed = $cash->balanceFor($stage, $eventId);

                        return $owed['record'] ? [
                            'stage_id' => $stage->id,
                            'included' => $includedIds->contains((int) $stage->id),
                            'name' => trim(preg_replace('/\s+/', ' ', (string) event_registrant_name($stage->id))),
                            'reg_no' => $owed['record']->registration_no,
                        ] + $owed : null;
                    })->filter()->values();

                return view('admin.finance.cash.batch_members', ['members' => $members]);

            case 'payment_history':
                $eventId = get_logged_in_user_event_id();
                $data['registrant_name'] = event_registrant_name($id);
                $data['payments'] = OnlinePayment::where(['reg_id' => $id, 'event_id' => $eventId])
                    ->orderByDesc('id')
                    ->get();

                // One status for the member, from their record: paid in
                // full needs no approval, otherwise finance's decision.
                $totalFee = (float) (Registrant::where(['stage_id' => $id, 'event_id' => $eventId])->value('total_fee') ?? 0);
                $paid = (float) $data['payments']->sum('amount_paid');
                $data['member_status'] = $totalFee > 0 && $paid >= $totalFee
                    ? 'Fully Paid'
                    : ((int) $data['payments']->max('approved') === 2 ? 'Approved' : 'Disapproved');

                // Payments moved to or from this person, newest first.
                $data['transfers'] = \App\Models\PaymentTransfer::where('event_id', $eventId)
                    ->where(fn ($q) => $q->where('from_stage_id', $id)->orWhere('to_stage_id', $id))
                    ->with('transferredBy:id,name')->latest('id')->get();
                $data['stage_id'] = (int) $id;
                $data['can_transfer'] = can_write([RolesEnum::SYSTEMADMIN, RolesEnum::FINANCE, RolesEnum::SUPERADMIN]);

                return view('admin.finance.payment_history', $data);

            case 'registrant_details':
                $data['registrant'] = RegistrantStage::find($id);
                abort_if(! $data['registrant'], 404, 'Registrant not found.');

                $data['confirmed_registrant'] = Registrant::where('stage_id', $id)->first();
                $data['payments'] = OnlinePayment::where(['reg_id' => $id, 'event_id' => $data['registrant']->event_id])
                    ->orderByDesc('id')
                    ->get();

                $feeTypeIds = collect([$data['confirmed_registrant']?->accommodation_type, $data['confirmed_registrant']?->registration_type])
                    ->filter()
                    ->unique();
                $data['fee_type_names'] = EventFees::whereIn('id', $feeTypeIds)->pluck('description', 'id');

                return view('admin.registrant.details', $data);

            case 'event_details':
                $data['event'] = Event::find($id);
                abort_if(! $data['event'], 404, 'Event not found.');

                $data['venue'] = EventVenue::find($data['event']->venue_id);

                return view('admin.event.details', $data);

            case 'batch_registrants':
                $eventId = get_logged_in_user_event_id();
                $data['batch_no'] = $id;
                // Its own members plus the already-registered people it includes.
                $batchLog = BatchLog::where(['batch_no' => $id, 'event_id' => $eventId])->first();
                $stages = $batchLog ? $batchLog->memberStages() : RegistrantStage::where(['batch_no' => $id, 'event_id' => $eventId])->orderBy('id')->get();
                $data['included_ids'] = $batchLog ? $batchLog->includedStageIds()->all() : [];

                // Same statuses as the Batch Room Allocation table, loaded in
                // a fixed number of queries.
                $data['members'] = app(AccommodationService::class)->batchMembers($stages, $eventId);
                $data['room_names'] = room_names($data['members']->pluck('room_id'));
                $data['title_names'] = Dropdown::whereIn('id', $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');

                return view('admin.accommodation.batch_registrants', $data);

            default:
                return 'No Form Selected';
        }
    }
}
