<?php

namespace App\Imports;

use App\Helpers\Utils;
use App\Models\Admin\Country;
use App\Models\Admin\Dropdown;
use App\Models\BatchUploadMatch;
use App\Models\RegistrantStage;
use App\Services\Registrant\DuplicateRegistrantChecker;
use DateTime;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\RemembersRowNumber;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * SkipsEmptyRows: the template pre-formats rows 2-201 (Text Date of Birth,
 * dropdowns), so Excel saves those rows even when left blank - without it
 * every unused row fails "required" and the whole batch is rejected.
 */
class RegistrationStageImport extends DefaultValueBinder implements SkipsEmptyRows, ToModel, WithCustomValueBinder, WithHeadingRow, WithValidation
{
    use RemembersRowNumber;

    /** Person key => first row it appeared on, to catch the same person twice in one file. */
    private array $seen = [];

    /**
     * Rows not registered again: someone already registered for the event
     * (existing), or a person listed earlier in this file (repeat). Saved
     * against the batch and shown on its page (BatchUploadMatch).
     *
     * @var array<int, array<string, mixed>>
     */
    private array $matches = [];

    /** Rows that became new registrations. */
    private int $newCount = 0;

    /**
     * Columns that must always be read as text. CSV has no cell-type
     * information, so PhpSpreadsheet's default numeric auto-detection
     * treats a leading "+" as a numeric sign and strips it (e.g.
     * "+233500000001" becomes "233500000001"), silently breaking the
     * phone_number regex validation below. XLSX preserves the "+" only if
     * the column happens to be formatted as text in the source file, so
     * this is enforced here instead of relying on that.
     */
    private const TEXT_COLUMNS = ['phone_number'];

    /**
     * lookup_code_id values for each dropdown-backed field, matching the
     * Utils::getLookups() calls used to populate the registration form
     * (see RegistrantService). Without this, getLookup()'s fuzzy full_name
     * match can silently grab a row from an unrelated category (e.g. an
     * imported "Student" profession matching "Regular Student", a
     * Registration Type value, instead of the real Profession row).
     */
    private const LOOKUP_CODE_TITLE = 22;

    private const LOOKUP_CODE_GENDER = 2;

    private const LOOKUP_CODE_MARITAL_STATUS = 3;

    private const LOOKUP_CODE_POSITION_HELD = 5;

    private const LOOKUP_CODE_PROFESSION = 10;

    private $event_id;

    private $batch_no;

    private $email;

    private $is_student;

    private $institution_name;

    /**
     * Column letter => slugified heading name, captured from row 1 as it's
     * read, so bindValue() can tell which column it's currently binding.
     */
    private array $headingColumns = [];

    /**
     * Is Student/Institution Name are collected once from the batch
     * coordinator (Batch Information card) rather than per registrant -
     * every row imported from this file gets the same values, same as
     * $email above.
     */
    public function __construct($event_id, $batch_no, $email, $is_student = false, $institution_name = null)
    {
        $this->event_id = $event_id;
        $this->batch_no = $batch_no;
        $this->email = $email;
        $this->is_student = $is_student;
        $this->institution_name = $institution_name;
    }

    public function bindValue(Cell $cell, $value)
    {
        if ($cell->getRow() === 1) {
            $this->headingColumns[$cell->getColumn()] = Str::slug((string) $value, '_');

            return parent::bindValue($cell, $value);
        }

        $heading = $this->headingColumns[$cell->getColumn()] ?? null;

        if (in_array($heading, self::TEXT_COLUMNS, true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * Runs before validation, and its result is also what model() gets.
     * Tidies Date of Birth into dd/mm/yyyy so the forms people actually
     * type don't reject the whole batch:
     *  - a cell Excel stored as a real date arrives as its serial number
     *    (e.g. 32903), from an old template or dates pasted in;
     *  - a day/month without a leading zero, or written with - or .
     *    (5/3/1990, 05-03-1990), read day first as the template instructs;
     *  - yyyy-mm-dd, with or without a time.
     * Anything else is left as typed, for the validation message to show.
     */
    public function prepareForValidation(array $row, int $index): array
    {
        if (array_key_exists('date_of_birth', $row)) {
            $row['date_of_birth'] = $this->normalizeDateOfBirth($row['date_of_birth']);
        }

        // 0244123456, 233244123456, +233 24 412 3456 ... all become +233244123456.
        if (isset($row['phone_number']) && $row['phone_number'] !== '') {
            $row['phone_number'] = Utils::normalizeGhanaPhone((string) $row['phone_number']);
        }

        return $row;
    }

    private function normalizeDateOfBirth($value)
    {
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? ExcelDate::excelToDateTimeObject($value)->format('d/m/Y') : $value;
        }

        $text = trim((string) $value);

        if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$#', $text, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%02d/%02d/%04d', $m[1], $m[2], $m[3]);
        }

        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$#', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%02d/%02d/%04d', $m[3], $m[2], $m[1]);
        }

        return $value;
    }

    public function customValidationMessages(): array
    {
        return [
            'date_of_birth.date_format' => 'Date of Birth ":input" is not a date we can read - enter it as dd/mm/yyyy, e.g. 30/01/1990.',
            'phone_number.regex' => 'Phone Number ":input" is not a Ghana number - use 0244123456, 233244123456 or +233244123456.',
        ];
    }

    /**
     * Converts the template's Date of Birth entry to Y-m-d for storage.
     * Explicitly parses d/m/Y (the format the template now instructs) and
     * the old Y-m-d, rather than relying on strtotime(), which reads a
     * slash-separated date the "American" way (m/d/Y) and would silently
     * swap day and month for a value like 03/04/1990.
     */
    private function dateConvertor($date): string
    {
        if (is_int($date)) {
            return date('Y-m-d', $date);
        }

        $date = trim((string) $date);

        foreach (['d/m/Y', 'Y-m-d'] as $format) {
            $parsed = DateTime::createFromFormat($format, $date);
            if ($parsed !== false && $parsed->format($format) === $date) {
                return $parsed->format('Y-m-d');
            }
        }

        return date('Y-m-d', strtotime($date));
    }

    private function getLookup($name, int $lookupCodeId): int
    {
        $id = Dropdown::where('lookup_code_id', $lookupCodeId)->where('full_name', 'LIKE', '%'.$name.'%')->first();
        if ($id != null) {
            return $id->id;
        }

        return 0;
    }

    private function getCountry($name): int
    {
        $id = Country::where('name', 'LIKE', '%'.$name.'%')->first();
        if ($id != null) {
            return $id->id;
        }

        return 0;
    }

    /**
     * Casts the template's Yes/No picker (case-insensitive) back to the
     * 1/0 stored on need_accommodation/disability. Also accepts the old
     * 1/0 values so a batch started on a previously-downloaded template
     * still imports correctly.
     */
    private function toBoolean($value): int
    {
        return in_array(strtolower(trim((string) $value)), ['yes', '1'], true) ? 1 : 0;
    }

    /**
     * WhatsApp Number, Email, Address, Other Names, and the Emergency
     * Contact/Attendance Type columns are no longer collected on the
     * batch template - they're re-collected (and overwrite these) on the
     * batch confirmation screen. email/address/emergency_contacts_name
     * are NOT NULL with no DB default, so they need an explicit
     * placeholder; the rest are nullable or have their own DB default
     * and are simply omitted here. Email, Is Student and Institution Name
     * are collected once from the batch coordinator and stamped onto
     * every row (see the constructor).
     */
    public function model(array $row)
    {
        if (! $this->isNewPerson($row)) {
            return null;
        }
        $this->newCount++;

        $token = Utils::generateUniqueToken(RegistrantStage::class, 6);

        return new RegistrantStage([
            'title' => $this->getLookup($row['title'], self::LOOKUP_CODE_TITLE),
            'first_name' => $row['first_name'],
            'surname' => $row['surname'],
            'marital_status' => $this->getLookup($row['marital_status'], self::LOOKUP_CODE_MARITAL_STATUS),
            'nationality_id' => $this->getCountry($row['nationality']),
            'whatsapp_number' => Utils::normalizeGhanaPhone($row['phone_number']),
            'date_of_birth' => $this->dateConvertor($row['date_of_birth']),
            'gender' => $this->getLookup($row['gender'], self::LOOKUP_CODE_GENDER),
            'phone_number' => Utils::normalizeGhanaPhone($row['phone_number']),
            'event_id' => $this->event_id,
            'email' => $this->email,
            'address' => 'N/A',
            'position_held' => $this->getLookup($row['position_held'], self::LOOKUP_CODE_POSITION_HELD),
            'profession' => $this->getLookup($row['profession'], self::LOOKUP_CODE_PROFESSION),
            'residence_country_id' => $this->getCountry($row['residence_country']),
            'languages_spoken' => $row['languages_spoken'],
            'need_accommodation' => $this->toBoolean($row['need_accommodation']),
            'emergency_contacts_name' => 'N/A',
            'disability' => $this->toBoolean($row['disability']),
            'special_needs' => $row['special_needs'],
            'is_student' => $this->is_student ? 1 : 0,
            'institution_name' => $this->is_student ? $this->institution_name : null,
            'token' => $token,
            'batch_no' => $this->batch_no,
        ]);
    }

    /**
     * Same first name + surname + date of birth + phone as an earlier row of
     * this file, or as someone already registered for this event
     * (DuplicateRegistrantChecker)? Then the row isn't registered again, but
     * is kept in matches() so the batch page can still show them.
     */
    private function isNewPerson(array $row): bool
    {
        $dob = $this->dateConvertor($row['date_of_birth']);
        $phone = Utils::normalizeGhanaPhone((string) $row['phone_number']);
        $key = DuplicateRegistrantChecker::key($row['first_name'], $row['surname'], $dob, $phone);
        $rowNo = (int) $this->getRowNumber();
        $person = [
            'row_no' => $rowNo,
            'first_name' => trim(preg_replace('/\s+/', ' ', (string) $row['first_name'])),
            'surname' => trim(preg_replace('/\s+/', ' ', (string) $row['surname'])),
        ];

        if (isset($this->seen[$key])) {
            $this->matches[] = $person + ['kind' => BatchUploadMatch::REPEAT, 'first_row' => $this->seen[$key]];

            return false;
        }
        $this->seen[$key] = $rowNo;

        $existing = app(DuplicateRegistrantChecker::class)->findExisting($this->event_id, $row['first_name'], $row['surname'], $dob, $phone);
        if ($existing) {
            $this->matches[] = $person + ['kind' => BatchUploadMatch::EXISTING, 'stage_id' => $existing->id];

            return false;
        }

        return true;
    }

    /** @return array<int, array<string, mixed>> */
    public function matches(): array
    {
        return $this->matches;
    }

    public function newCount(): int
    {
        return $this->newCount;
    }

    /**
     * Write code on Method
     *
     * @return response()
     */
    public function rules(): array
    {
        return [
            'title' => 'required',
            'first_name' => 'required',
            'surname' => 'required',
            'gender' => 'required',
            'date_of_birth' => 'required|date_format:d/m/Y,Y-m-d',
            'marital_status' => 'required',
            'nationality' => 'required',
            'phone_number' => ['required', 'regex:'.Utils::GHANA_PHONE_REGEX],
            'position_held' => 'required',
            'profession' => 'required',
            'residence_country' => 'required',
            'languages_spoken' => 'required',
            'need_accommodation' => ['required', 'regex:/^(yes|no|1|0)$/i'],
            'disability' => ['required', 'regex:/^(yes|no|1|0)$/i'],
            'special_needs' => 'required',
        ];
    }
}
