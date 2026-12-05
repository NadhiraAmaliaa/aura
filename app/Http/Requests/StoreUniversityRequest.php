<?php

namespace App\Http\Requests;

use App\Models\University;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUniversityRequest extends FormRequest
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
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('universities', 'name')],
            'institution_type' => ['required', 'string', Rule::in(University::TYPES)],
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
            'is_active' => $this->has('is_active') ? $this->boolean('is_active') : true,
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
