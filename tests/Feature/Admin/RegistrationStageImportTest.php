<?php

namespace Tests\Feature\Admin;

use App\Imports\RegistrationStageImport;
use App\Models\Admin\Country;
use App\Models\Admin\Dropdown;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class RegistrationStageImportTest extends TestCase
{
    use RefreshDatabase;

    private function baseRow(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Mr',
            'first_name' => 'Ama',
            'surname' => 'Mensah',
            'other_names' => null,
            'marital_status' => 'Single',
            'nationality' => 'Ghana',
            'whatsapp_number' => '+233541234567',
            'date_of_birth' => '1990-01-01',
            'gender' => 'Male',
            'phone_number' => '+233541234567',
            'email' => 'ama@example.com',
            'address' => 'Address',
            'position_held' => 'Member',
            'profession' => 'Engineer',
            'residence_country' => 'Ghana',
            'languages_spoken' => 'English',
            'need_accommodation' => 1,
            'emergency_contacts_name' => 'Kofi',
            'emergency_contacts_relationship' => 'Sibling',
            'emergency_contacts_phone_number' => '+233541234568',
            'attendance_type' => 'In-Person',
            'disability' => 0,
            'special_needs' => 'None',
        ], $overrides);
    }

    public function test_lookup_values_containing_sql_syntax_do_not_break_the_query(): void
    {
        Dropdown::create(['lookup_code_id' => 22, 'full_name' => 'Mr.', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);

        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com');

        $model = $import->model($this->baseRow([
            'title' => "Mr' OR '1'='1",
        ]));

        // No match for the injected value: falls back to 0 rather than throwing
        // a SQL error or matching every row via the injected condition.
        $this->assertSame(0, $model->title);
    }

    public function test_lookup_still_partially_matches_legitimate_values(): void
    {
        $dropdown = Dropdown::create(['lookup_code_id' => 22, 'full_name' => 'Mr.', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);

        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com');

        $model = $import->model($this->baseRow(['title' => 'Mr']));

        $this->assertSame($dropdown->id, $model->title);
    }

    public function test_profession_lookup_does_not_match_a_same_named_row_from_a_different_category(): void
    {
        // Real bug: an imported "Student" profession cell used to match
        // "Regular Student" (Registration Type, lookup_code_id=8) instead of
        // "Student" (Profession, lookup_code_id=10), because getLookup() had
        // no lookup_code_id filter - whichever row happened to LIKE-match
        // first won, regardless of category.
        $registrationType = Dropdown::create(['lookup_code_id' => 8, 'full_name' => 'Regular Student', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $profession = Dropdown::create(['lookup_code_id' => 10, 'full_name' => 'Student', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);

        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com');

        $model = $import->model($this->baseRow(['profession' => 'Student']));

        $this->assertSame($profession->id, $model->profession);
        $this->assertNotSame($registrationType->id, $model->profession);
    }

    public function test_lookup_fields_are_each_scoped_to_their_own_category(): void
    {
        // One Dropdown row per field below, all sharing a name that could
        // plausibly collide across categories if unscoped.
        $title = Dropdown::create(['lookup_code_id' => 22, 'full_name' => 'Member', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $gender = Dropdown::create(['lookup_code_id' => 2, 'full_name' => 'Male', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $maritalStatus = Dropdown::create(['lookup_code_id' => 3, 'full_name' => 'Single', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $positionHeld = Dropdown::create(['lookup_code_id' => 5, 'full_name' => 'Elder', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);

        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com');

        $model = $import->model($this->baseRow([
            'title' => 'Member', 'gender' => 'Male', 'marital_status' => 'Single', 'position_held' => 'Elder',
        ]));

        $this->assertSame($title->id, $model->title);
        $this->assertSame($gender->id, $model->gender);
        $this->assertSame($maritalStatus->id, $model->marital_status);
        $this->assertSame($positionHeld->id, $model->position_held);
    }

    public function test_country_lookup_values_containing_sql_syntax_do_not_break_the_query(): void
    {
        $country = new Country;
        $country->name = 'Ghana';
        $country->code = 'GH';
        $country->save();

        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com');

        $model = $import->model($this->baseRow([
            'nationality' => "Ghana'; DROP TABLE countries; --",
        ]));

        $this->assertSame(0, $model->nationality_id);
    }

    public function test_is_student_and_institution_name_are_stamped_from_the_coordinators_batch_level_values(): void
    {
        // Is Student/Institution Name are collected once on the Batch
        // Information card, not per row - every imported registrant should
        // get the same values, same as email.
        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com', true, 'University of Ghana');

        $model = $import->model($this->baseRow());

        $this->assertSame('coordinator@example.com', $model->email);
        $this->assertSame(1, $model->is_student);
        $this->assertSame('University of Ghana', $model->institution_name);
    }

    public function test_institution_name_is_not_stamped_when_is_student_is_false(): void
    {
        // Defense in depth: even if an institution name were somehow
        // passed alongside is_student=false, it must not be saved.
        $import = new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com', false, 'Should Not Be Saved');

        $model = $import->model($this->baseRow());

        $this->assertSame(0, $model->is_student);
        $this->assertNull($model->institution_name);
    }

    /** Writes a batch file whose rows differ only in name and Date of Birth. */
    private function batchFile(array $dates, array $phones = []): string
    {
        $headings = ['Title', 'First Name', 'Surname', 'Date of Birth', 'Gender', 'Phone Number', 'Marital Status', 'Nationality', 'Position Held', 'Profession', 'Residence Country', 'Languages Spoken', 'Need Accommodation', 'Disability', 'Special Needs'];
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($headings, null, 'A1');
        foreach (array_values($dates) as $i => $dob) {
            $row = $i + 2;
            $sheet->fromArray(['Mr.', 'Person'.$row, 'Mensah', null, 'Male', '0541234567', 'Single', 'Ghana', 'Member', 'Engineer', 'Ghana', 'English', 'Yes', 'No', 'None'], null, "A{$row}");
            $sheet->setCellValue("D{$row}", $dob);
            if (isset($phones[$i])) {
                $sheet->setCellValueExplicit("F{$row}", $phones[$i], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'batch').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    public function test_date_of_birth_is_accepted_in_the_forms_people_actually_type(): void
    {
        $path = $this->batchFile([
            ExcelDate::PHPToExcel(new \DateTime('1990-03-05')), // a real Excel date cell
            '5/3/1991',
            '05-03-1992',
            '1993-03-05',
            '05/03/1994',
        ]);

        Excel::import(new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com'), $path);
        unlink($path);

        $this->assertSame(
            ['1990-03-05', '1991-03-05', '1992-03-05', '1993-03-05', '1994-03-05'],
            RegistrantStage::orderBy('date_of_birth')->pluck('date_of_birth')->all()
        );
    }

    public function test_an_unreadable_date_of_birth_names_the_row_and_the_value(): void
    {
        $path = $this->batchFile(['30/01/1990', '31/02/1990']);

        try {
            Excel::import(new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com'), $path);
            $this->fail('Expected a validation failure.');
        } catch (ValidationException $e) {
            $failure = $e->failures()[0];
            $this->assertSame(3, $failure->row());
            $this->assertStringContainsString('"31/02/1990"', $failure->errors()[0]);
            $this->assertStringContainsString('dd/mm/yyyy', $failure->errors()[0]);
        } finally {
            unlink($path);
        }
    }

    public function test_phone_numbers_are_accepted_with_or_without_the_plus_and_with_spaces(): void
    {
        $path = $this->batchFile(
            ['01/01/1990', '01/01/1991', '01/01/1992', '01/01/1993'],
            ['233541234567', '+233 54 123 4568', '054-123-4569', '+233541234570'],
        );

        Excel::import(new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com'), $path);
        unlink($path);

        $this->assertSame(
            ['+233541234567', '+233541234568', '+233541234569', '+233541234570'],
            RegistrantStage::orderBy('date_of_birth')->pluck('phone_number')->all()
        );
    }

    public function test_a_phone_number_that_is_not_a_ghana_number_names_the_value(): void
    {
        $path = $this->batchFile(['01/01/1990'], ['23354123']);

        try {
            Excel::import(new RegistrationStageImport(1, '20260101000000', 'coordinator@example.com'), $path);
            $this->fail('Expected a validation failure.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('"23354123"', $e->failures()[0]->errors()[0]);
            $this->assertStringContainsString('233244123456', $e->failures()[0]->errors()[0]);
        } finally {
            unlink($path);
        }
    }

    public function test_normalize_ghana_phone_handles_each_format(): void
    {
        $this->assertSame('+233244123456', \App\Helpers\Utils::normalizeGhanaPhone('0244123456'));
        $this->assertSame('+233244123456', \App\Helpers\Utils::normalizeGhanaPhone('233244123456'));
        $this->assertSame('+233244123456', \App\Helpers\Utils::normalizeGhanaPhone('+233244123456'));
        $this->assertSame('+233244123456', \App\Helpers\Utils::normalizeGhanaPhone(' +233 (24) 412-3456 '));
        $this->assertSame('12345', \App\Helpers\Utils::normalizeGhanaPhone('12345'));
        $this->assertSame('+44 20 7946 0958', \App\Helpers\Utils::normalizeGhanaPhone('+44 20 7946 0958'));
        $this->assertSame('', \App\Helpers\Utils::normalizeGhanaPhone(''));
        $this->assertNull(\App\Helpers\Utils::normalizeGhanaPhone(null));
    }
}
