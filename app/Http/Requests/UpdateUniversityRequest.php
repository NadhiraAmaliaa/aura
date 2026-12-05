<?php

namespace App\Http\Requests;

use App\Models\University;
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
     * archived interns included: their identifier (NIM or NISN) depends on it.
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
                Rule::in(University::TYPES),
                function (string $attribute, mixed $value, Closure $fail) use ($university): void {
                    if ($value !== $university->institution_type && $university->isUsedByInterns()) {
                        $fail('Jenis institusi tidak dapat diubah karena institusi pendidikan ini sudah digunakan oleh peserta, termasuk peserta yang diarsipkan.');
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
     * LLDikti only applies to higher education, so a school stores none.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->boolean('is_active'),
            ...($this->input('institution_type') === University::TYPE_SEKOLAH ? ['lldikti' => null] : []),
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
            'institution_type.in' => 'Jenis institusi tidak valid.',
        ];
    }
}
