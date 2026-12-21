<?php

namespace App\Http\Requests;

use App\Models\InstitutionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateInstitutionTypeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * Prepare the data for validation (see InstitutionTypeRules::normalise).
     */
    protected function prepareForValidation(): void
    {
        $this->merge(InstitutionTypeRules::normalise($this->all(), creating: false));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return InstitutionTypeRules::rules($this->institutionType());
    }

    /**
     * The built-in types never change, and whether a type uses study programs
     * can't change once it has participants (archived included) or study
     * programs. The model refuses the same; these give the form a message.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $type = $this->institutionType();

                if ($type->is_system) {
                    $validator->errors()->add('name', 'Jenis institusi bawaan (Perguruan Tinggi dan Sekolah) tidak dapat diubah.');

                    return;
                }

                if ($this->boolean('uses_study_program') !== $type->uses_study_program
                    && ($type->hasParticipants() || $type->hasStudyPrograms())) {
                    $validator->errors()->add('uses_study_program', 'Pengaturan Program Studi/Jurusan tidak dapat diubah karena jenis institusi ini sudah digunakan oleh peserta (termasuk yang diarsipkan) atau memiliki Program Studi/Jurusan.');
                }
            },
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return InstitutionTypeRules::messages();
    }

    private function institutionType(): InstitutionType
    {
        return $this->route('institutionType');
    }
}
