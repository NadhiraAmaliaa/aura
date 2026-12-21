<?php

namespace App\Http\Requests;

use App\Models\InstitutionType;
use App\Models\University;
use App\Rules\InstitutionTypeChoice;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUniversityRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * The institution type can't change once any intern uses the institution,
     * archived interns included: their identifier depends on it. It can't
     * change to a type without study programs while the institution has study
     * programs either. The current type may be kept even when it has been
     * deactivated; a new one must be active.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var University $university */
        $university = $this->route('university');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('universities', 'name')->ignore($university->id)],
            'institution_type' => [
                'bail',
                'required',
                'string',
                new InstitutionTypeChoice($university->institution_type),
                function (string $attribute, mixed $value, Closure $fail) use ($university): void {
                    if ($value !== $university->institution_type && $university->isUsedByInterns()) {
                        $fail('Jenis institusi tidak dapat diubah karena institusi pendidikan ini sudah digunakan oleh peserta, termasuk peserta yang diarsipkan.');
                    }
                },
                function (string $attribute, mixed $value, Closure $fail) use ($university): void {
                    if ($value === $university->institution_type || ! $university->studyPrograms()->exists()) {
                        return;
                    }

                    $type = InstitutionType::query()->where('code', $value)->first();

                    if ($type !== null && ! $type->uses_study_program) {
                        $fail('Jenis institusi ini tidak menggunakan Program Studi/Jurusan, sedangkan institusi pendidikan ini masih memiliki Program Studi/Jurusan.');
                    }
                },
            ],
            'lldikti' => ['nullable', 'string', 'max:20'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * Prepare the data for validation.
     *
     * LLDikti only applies to higher education (Perguruan Tinggi), so any
     * other type stores none.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->boolean('is_active'),
            ...($this->input('institution_type') !== University::TYPE_PERGURUAN_TINGGI ? ['lldikti' => null] : []),
        ]);
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama institusi pendidikan wajib diisi.',
            'name.unique' => 'Nama institusi pendidikan tersebut sudah terdaftar.',
            'institution_type.required' => 'Jenis institusi wajib dipilih.',
            'institution_type.string' => 'Jenis institusi tidak valid.',
        ];
    }
}
