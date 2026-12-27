<?php

namespace App\Services\Admin;

use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Country;
use App\Models\Admin\Dropdown;
use App\Models\Admin\EventFees;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Carbon\Carbon;

class ReportService
{
    /** Category key => [title, the view's counts variable, the view's names variable (null: the value is its own label)]. */
    public const DEMOGRAPHIC_CATEGORIES = [
        'status' => ['Registrants', null, null],
        'gender' => ['Gender', 'gender_counts', 'dropdown_names'],
        'age' => ['Age', 'age_brackets', null],
        'nationality' => ['Nationality', 'nationality_counts', 'country_names'],
        'residence' => ['Country of Residence', 'residence_counts', 'country_names'],
        'profession' => ['Profession', 'profession_counts', 'dropdown_names'],
        'accommodation_type' => ['Accommodation Type', 'accommodation_type_counts', 'fee_type_names'],
        'registration_fee_type' => ['Registration Fee Type', 'registration_fee_type_counts', 'fee_type_names'],
        'position' => ['Position Held', 'position_counts', 'dropdown_names'],
        'marital_status' => ['Marital Status', 'marital_status_counts', 'dropdown_names'],
        'attendance_type' => ['Attendance Type', 'attendance_counts', null],
    ];

    /** In a URL, a missing value ("Unknown"). */
    public const NO_VALUE = 'none';

    public function demographics($eventId)
    {
        $built = $this->buildDemographics($eventId);

        return view('admin.reports.demographics', $built['data']);
    }

    /**
     * The registrants behind one count on the Demographics report: built
     * from the same groups as the count, so the two always agree.
     */
    public function demographicRegistrants($eventId, string $category, string $value): array
    {
        $built = $this->buildDemographics($eventId);
        $key = $value === self::NO_VALUE ? '' : $value;
        abort_unless(isset(self::DEMOGRAPHIC_CATEGORIES[$category]), 404, 'Unknown category.');
        $group = $built['groups'][$category] ?? collect();
        abort_unless($group->has($key), 404, 'Unknown value.');
        $stageIds = $group->get($key);

        [$title, , $namesVar] = self::DEMOGRAPHIC_CATEGORIES[$category];
        $label = match (true) {
            $category === 'status' => ['all' => 'All registrants', 'confirmed' => 'Confirmed registrants', 'pending' => 'Pending registrants'][$key],
            $key === '' => $title.': Unknown',
            $namesVar === null => $title.': '.$key,
            default => $title.': '.($built['data'][$namesVar][$key] ?? 'Unknown'),
        };

        $stages = RegistrantStage::whereIn('id', $stageIds)->get(['id', 'title', 'first_name', 'other_names', 'surname', 'phone_number']);
        $titleNames = Dropdown::whereIn('id', $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');

        // A room = an active assignment on any of the person's records for
        // the event (as Batch Room Allocation counts it).
        $roomByStage = AssignedRoomEpisode::where(['assigned_room_episodes.event_id' => $eventId, 'assigned_room_episodes.active_flag' => 1])
            ->join('registrants', 'registrants.id', '=', 'assigned_room_episodes.registrant_id')
            ->whereIn('registrants.stage_id', $stageIds)
            ->pluck('assigned_room_episodes.room_id', 'registrants.stage_id');
        $roomNames = room_names($roomByStage->values());

        $rows = $stages->map(fn ($stage) => (object) [
            'name' => strtoupper(trim(preg_replace('/\s+/', ' ', title_names($stage->title, $titleNames).' '.$stage->first_name.' '.$stage->other_names.' '.$stage->surname))),
            'phone' => $stage->phone_number,
            'room' => isset($roomByStage[$stage->id]) ? ($roomNames[$roomByStage[$stage->id]] ?? 'Room '.$roomByStage[$stage->id]) : null,
        ])->sortBy('name')->values();

        return [
            'category' => $category,
            'value' => $value,
            'label' => $label,
            'event' => $built['data']['event'],
            'rows' => $rows,
        ];
    }

    /**
     * Every count on the Demographics report, and for each category
     * value => the stage ids it counts ('' = no value on record).
     *
     * @return array{data: array, groups: array<string, \Illuminate\Support\Collection>}
     */
    private function buildDemographics($eventId): array
    {
        $stages = RegistrantStage::where('event_id', $eventId)
            ->get(['id', 'gender', 'date_of_birth', 'nationality_id', 'residence_country_id', 'attendance_type', 'confirmed', 'profession', 'position_held', 'marital_status']);
        $groupBy = fn ($items, $field, $id = 'id') => $items->groupBy(fn ($item) => (string) ($item->{$field} ?? ''))->map(fn ($g) => $g->pluck($id)->values());

        $data['event'] = get_event($eventId);

        // The top cards count every sign-up; every chart and table below
        // them counts confirmed registrants only.
        $groups['status'] = collect([
            'all' => $stages->pluck('id'),
            'confirmed' => $stages->where('confirmed', 'Yes')->pluck('id')->values(),
            'pending' => $stages->where('confirmed', '!=', 'Yes')->pluck('id')->values(),
        ]);
        $data['total'] = $stages->count();
        $data['confirmed_counts'] = $stages->countBy('confirmed');
        $stages = $stages->where('confirmed', 'Yes')->values();
        $data['counted'] = $stages->count();

        $groups['gender'] = $groupBy($stages, 'gender');
        $groups['nationality'] = $groupBy($stages, 'nationality_id');
        $groups['residence'] = $groupBy($stages, 'residence_country_id');
        $groups['position'] = $groupBy($stages, 'position_held');
        $groups['marital_status'] = $groupBy($stages, 'marital_status');
        $groups['attendance_type'] = $groupBy($stages, 'attendance_type');

        // The registration form only ever writes lookup_code_id=10 (Profession)
        // rows into `profession`, but the batch-import path used to resolve
        // this field by a fuzzy full_name LIKE match with no lookup_code_id
        // filter (RegistrationStageImport::getLookup(), fixed going forward
        // but not backfilled), so real data also contains stray rows from
        // other dropdown categories. Only count a row under Profession if it
        // actually belongs to that category.
        $professionIds = $stages->pluck('profession')->filter()->unique();
        $professionDropdowns = Dropdown::whereIn('id', $professionIds)->get(['id', 'lookup_code_id', 'full_name'])->keyBy('id');
        $groups['profession'] = $groupBy($stages->filter(
            fn ($stage) => (int) ($professionDropdowns->get($stage->profession)?->lookup_code_id) === 10
        ), 'profession');

        // Accommodation Type and Registration Fee Type both come from which
        // EventFees package each Registrant actually selected, on the record
        // that counts for each person. Scoped to this event's stage ids, so
        // a Registrant row orphaned by a hard-deleted stage isn't counted.
        $registrants = Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))
            ->whereIn('stage_id', $stages->pluck('id'))
            ->get(['stage_id', 'registration_type', 'accommodation_type']);
        $groups['registration_fee_type'] = $groupBy($registrants, 'registration_type', 'stage_id');
        $groups['accommodation_type'] = $groupBy($registrants, 'accommodation_type', 'stage_id');

        $brackets = collect(['Under 18' => [], '18-30' => [], '31-50' => [], '51+' => [], 'Unknown' => []]);
        $byBracket = $stages->groupBy(function ($stage) {
            if (empty($stage->date_of_birth)) {
                return 'Unknown';
            }
            $age = Carbon::parse($stage->date_of_birth)->age;

            return match (true) {
                $age < 18 => 'Under 18',
                $age <= 30 => '18-30',
                $age <= 50 => '31-50',
                default => '51+',
            };
        });
        $groups['age'] = $brackets->map(fn ($none, $label) => ($byBracket[$label] ?? collect())->pluck('id')->values());

        foreach (self::DEMOGRAPHIC_CATEGORIES as $category => [, $countsVar]) {
            if ($countsVar) {
                $data[$countsVar] = $groups[$category]->map->count();
            }
        }
        $data['age_brackets'] = $data['age_brackets']->all();
        $data['status_counts'] = $groups['status']->map->count();

        // gender, position_held, marital_status (and profession) are
        // dropdowns/lookups rows. union(), not merge(): merge() renumbers
        // integer keys (dropdown IDs) instead of preserving them.
        $dropdownIds = $groups['gender']->keys()->merge($groups['position']->keys())->merge($groups['marital_status']->keys())->filter()->unique();
        $data['dropdown_names'] = Dropdown::whereIn('id', $dropdownIds)->pluck('full_name', 'id')
            ->union($professionDropdowns->pluck('full_name', 'id'));
        $feeTypeIds = $groups['registration_fee_type']->keys()->merge($groups['accommodation_type']->keys())->filter()->unique();
        $data['fee_type_names'] = EventFees::whereIn('id', $feeTypeIds)->pluck('description', 'id');
        // nationality_id / residence_country_id reference the countries table.
        $countryIds = $groups['nationality']->keys()->merge($groups['residence']->keys())->filter()->unique();
        $data['country_names'] = Country::whereIn('id', $countryIds)->pluck('name', 'id');

        return ['data' => $data, 'groups' => $groups];
    }

    public function tokens($eventId, ?string $individualSearch = null, ?string $batchSearch = null, ?string $memberSearch = null)
    {
        $individualQuery = RegistrantStage::where('event_id', $eventId)->where('batch_no', 0)->orderByDesc('id');
        if (! empty($individualSearch)) {
            $individualQuery->where(function ($q) use ($individualSearch) {
                $q->where('first_name', 'like', "%{$individualSearch}%")
                    ->orWhere('surname', 'like', "%{$individualSearch}%")
                    ->orWhere('other_names', 'like', "%{$individualSearch}%")
                    ->orWhere('phone_number', 'like', "%{$individualSearch}%")
                    ->orWhere('email', 'like', "%{$individualSearch}%")
                    ->orWhere('token', 'like', "%{$individualSearch}%");
            });
        }
        $data['individuals'] = $individualQuery->paginate(50, ['*'], 'individual_page')->withQueryString();

        $batchQuery = BatchLog::where('event_id', $eventId)->orderByDesc('id');
        if (! empty($batchSearch)) {
            $batchQuery->where(function ($q) use ($batchSearch) {
                $q->where('email', 'like', "%{$batchSearch}%")
                    ->orWhere('phone_number', 'like', "%{$batchSearch}%")
                    ->orWhere('whatsapp_number', 'like', "%{$batchSearch}%")
                    ->orWhere('token', 'like', "%{$batchSearch}%")
                    ->orWhere('batch_no', 'like', "%{$batchSearch}%");
            });
        }
        $data['batches'] = $batchQuery->paginate(50, ['*'], 'batch_page')->withQueryString();

        $memberQuery = RegistrantStage::where('event_id', $eventId)->where('batch_no', '!=', 0)->orderByDesc('id');
        if (! empty($memberSearch)) {
            $memberQuery->where(function ($q) use ($memberSearch) {
                $q->where('first_name', 'like', "%{$memberSearch}%")
                    ->orWhere('surname', 'like', "%{$memberSearch}%")
                    ->orWhere('other_names', 'like', "%{$memberSearch}%")
                    ->orWhere('phone_number', 'like', "%{$memberSearch}%")
                    ->orWhere('email', 'like', "%{$memberSearch}%")
                    ->orWhere('token', 'like', "%{$memberSearch}%")
                    ->orWhere('batch_no', 'like', "%{$memberSearch}%");
            });
        }
        $data['members'] = $memberQuery->paginate(50, ['*'], 'member_page')->withQueryString();

        $data['individual_search'] = $individualSearch;
        $data['batch_search'] = $batchSearch;
        $data['member_search'] = $memberSearch;

        $titleIds = $data['individuals']->pluck('title')->merge($data['members']->pluck('title'))->flatMap(fn ($t) => title_ids($t))->unique();
        $data['dropdown_names'] = Dropdown::whereIn('id', $titleIds)->pluck('full_name', 'id');

        $batchNos = $data['batches']->pluck('batch_no');
        $data['member_counts'] = RegistrantStage::whereIn('batch_no', $batchNos)
            ->where('batch_no', '!=', 0)
            ->selectRaw('batch_no, COUNT(*) as cnt')
            ->groupBy('batch_no')
            ->get()
            ->pluck('cnt', 'batch_no');

        return view('admin.reports.tokens', $data);
    }
}
