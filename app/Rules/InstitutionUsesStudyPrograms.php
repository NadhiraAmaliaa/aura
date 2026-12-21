<?php

namespace App\Rules;

use App\Models\University;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A study program (Program Studi/Jurusan) may only belong to an institution
 * whose type uses study programs. The value is the institution's id; an
 * unknown id is left to the `exists` rule.
 */
final class InstitutionUsesStudyPrograms implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $institution = is_numeric($value)
            ? University::query()->with('type')->find((int) $value)
            : null;

        if ($institution !== null && ! $institution->usesStudyProgram()) {
            $fail('Institusi pendidikan ini tidak menggunakan Program Studi/Jurusan.');
        }
    }
}
