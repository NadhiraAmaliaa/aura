<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesInternIdentifier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreInternRequest extends FormRequest
{
    use ValidatesInternIdentifier;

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
     * The intern login identity is the (institution, NIM/NISN) pair, so the
     * identifier is validated for uniqueness within the selected institution
     * only, with the rules of its type (see ValidatesInternIdentifier).
     * Interns do not use an email address.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(3)],
            'intern_program_id' => ['required', 'exists:intern_programs,id'],
            'university_id' => ['required', 'integer', 'exists:universities,id'],
            'study_program_id' => [
                'required',
                'integer',
                Rule::exists('study_programs', 'id')->where(function ($query) {
                    // The study program must belong to the chosen institution.
                    $query->where('university_id', $this->integer('university_id'));
                }),
            ],
            'division_id' => ['required', 'integer', 'exists:divisions,id'],
            'nim' => $this->identifierRules(),
            // Calendar dates exactly as picked in <input type="date">; anything
            // timezone-qualified would be stored as a different day.
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->identifierMessages(),
            'start_date.date_format' => 'Format tanggal mulai tidak valid.',
            'end_date.date_format' => 'Format tanggal selesai tidak valid.',
        ];
    }

    /**
     * Custom attribute names for clearer validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'intern_program_id' => 'program magang',
            ...$this->identifierAttributes(),
            'division_id' => 'divisi',
            'phone' => 'nomor telepon',
            'start_date' => 'tanggal mulai',
            'end_date' => 'tanggal selesai',
        ];
    }
}
