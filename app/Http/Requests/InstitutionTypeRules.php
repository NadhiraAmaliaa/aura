<?php

namespace App\Http\Requests;

use App\Models\InstitutionType;
use Closure;

/**
 * Validation for an administrator-made institution type (Jenis Institusi),
 * shared by its form requests and the quick-create from the Institusi
 * Pendidikan dialog.
 *
 * The name is unique whatever its letter case (SQL Server compares
 * case-insensitively, so the database would refuse such a twin anyway).
 * Administrators name the identifier only: the study program is just used or
 * not, and called "Prodi/Jurusan" (see InstitutionType).
 */
final class InstitutionTypeRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?InstitutionType $ignore = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100', self::uniqueName($ignore)],
            'identifier_label' => ['required', 'string', 'max:30'],
            'uses_study_program' => ['required', 'boolean'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'name.required' => 'Nama jenis institusi wajib diisi.',
            'name.max' => 'Nama jenis institusi maksimal 100 karakter.',
            'identifier_label.required' => 'Label nomor identitas wajib diisi.',
            'identifier_label.max' => 'Label nomor identitas maksimal 30 karakter.',
        ];
    }

    /**
     * The submitted values, normalised: booleans as booleans, and a new type
     * active unless said otherwise.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalise(array $input, bool $creating): array
    {
        return [
            'uses_study_program' => filter_var($input['uses_study_program'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'is_active' => array_key_exists('is_active', $input)
                ? filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN)
                : $creating,
        ];
    }

    /**
     * The type's name may not repeat another's, whatever its letter case.
     * The table is small, so the names are compared in PHP.
     */
    private static function uniqueName(?InstitutionType $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            $name = mb_strtolower(trim((string) $value));

            $taken = InstitutionType::query()
                ->when($ignore !== null, fn ($query) => $query->whereKeyNot($ignore->getKey()))
                ->pluck('name')
                ->contains(fn (string $existing): bool => mb_strtolower($existing) === $name);

            if ($taken) {
                $fail('Nama jenis institusi tersebut sudah terdaftar.');
            }
        };
    }
}
