<?php

namespace App\Rules;

use App\Models\InstitutionType;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An institution's type (Jenis Institusi), given by its code.
 *
 * The code must name an existing type exactly. SQL Server compares strings
 * case-insensitively, but the stored code decides rules such as the NISN's,
 * so "Sekolah" is refused rather than stored for "sekolah". The type must be
 * active, except that an institution may keep the (now inactive) type it
 * already has.
 */
final class InstitutionTypeChoice implements ValidationRule
{
    /**
     * @param  string|null  $current  The institution's current type code, which it may keep while inactive.
     */
    public function __construct(private readonly ?string $current = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $type = is_string($value)
            ? InstitutionType::query()->where('code', $value)->first()
            : null;

        if ($type === null || $type->code !== $value) {
            $fail('Jenis institusi tidak valid.');

            return;
        }

        if (! $type->is_active && $value !== $this->current) {
            $fail('Jenis institusi yang dipilih sudah nonaktif.');
        }
    }
}
