<?php

namespace App\Services\Registrant;

use App\Helpers\Utils;
use App\Models\RegistrantStage;

/**
 * The same person = same first name + surname + date of birth + phone
 * number in the same event. Names compare ignoring case and extra spaces,
 * phones after normalising to +233... Used by the individual form, the
 * batch upload and the registrants:duplicates report.
 */
class DuplicateRegistrantChecker
{
    public static function normalizeName(?string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $name)));
    }

    /** One comparable key for a person. */
    public static function key(?string $firstName, ?string $surname, ?string $dob, ?string $phone): string
    {
        return implode('|', [
            self::normalizeName($firstName),
            self::normalizeName($surname),
            (string) $dob,
            (string) Utils::normalizeGhanaPhone((string) $phone),
        ]);
    }

    /** The live registration this person already has for the event, if any. */
    public function findExisting(int $eventId, ?string $firstName, ?string $surname, ?string $dob, ?string $phone): ?RegistrantStage
    {
        $phone = Utils::normalizeGhanaPhone((string) $phone);
        $key = self::key($firstName, $surname, $dob, $phone);

        return RegistrantStage::where(['event_id' => $eventId, 'phone_number' => $phone, 'date_of_birth' => $dob])
            ->orderBy('id')
            ->get()
            ->first(fn ($stage) => self::key($stage->first_name, $stage->surname, $stage->date_of_birth, $stage->phone_number) === $key);
    }
}
