<?php

namespace App\Http\Requests\Concerns;

use App\Models\InstitutionType;
use App\Models\University;
use Illuminate\Validation\Rule;

/**
 * The intern's identifier (the `nim` field) and study program follow the
 * selected education institution's type (Jenis Institusi):
 *
 * - The identifier is named by the type (NIM, NISN, Nomor Pekerja, ...). At a
 *   Sekolah it is a NISN of exactly 10 digits; at every other type, Perguruan
 *   Tinggi included, it is any text of at most 50 characters. It is kept as
 *   text, so leading zeros stay. Either way it is unique within the
 *   institution, archived interns included, and it is also the intern's
 *   username.
 * - When the type uses study programs, the study program is required and must
 *   belong to the institution. When it doesn't, the field is left out and the
 *   intern stores none.
 *
 * Without a valid institution the identifier is called "Nomor Identitas" and
 * the earlier rules apply; the institution itself is validated separately.
 */
trait ValidatesInternIdentifier
{
    private ?University $selectedInstitution = null;

    private bool $selectedInstitutionResolved = false;

    /**
     * The institution chosen in the request, with its type, or null when
     * there is none.
     */
    protected function selectedInstitution(): ?University
    {
        if (! $this->selectedInstitutionResolved) {
            $this->selectedInstitutionResolved = true;
            $id = $this->integer('university_id');
            $this->selectedInstitution = $id > 0 ? University::query()->with('type')->find($id) : null;
        }

        return $this->selectedInstitution;
    }

    /**
     * Rules for the identifier, ignoring the given intern on update.
     *
     * @return array<int, mixed>
     */
    protected function identifierRules(?int $ignoreInternId = null): array
    {
        $unique = Rule::unique('interns', 'nim')->where(
            fn ($query) => $query->where('university_id', $this->integer('university_id'))
        );

        if ($ignoreInternId !== null) {
            $unique->ignore($ignoreInternId);
        }

        return $this->selectedInstitution()?->isSchool()
            ? ['required', 'string', 'digits:10', $unique]
            : ['required', 'string', 'max:50', $unique];
    }

    /**
     * Rules for the study program: required and belonging to the chosen
     * institution, or left out when the institution's type doesn't use study
     * programs.
     *
     * @return array<int, mixed>
     */
    protected function studyProgramRules(): array
    {
        if (! ($this->selectedInstitution()?->usesStudyProgram() ?? true)) {
            return ['exclude'];
        }

        return [
            'required',
            'integer',
            Rule::exists('study_programs', 'id')->where(function ($query) {
                // The study program must belong to the chosen institution.
                $query->where('university_id', $this->integer('university_id'));
            }),
        ];
    }

    /**
     * The identifier's name at the chosen institution, "Nomor Identitas"
     * without one.
     */
    protected function identifierLabel(): string
    {
        return $this->selectedInstitution()?->identifierLabel() ?? InstitutionType::GENERIC_IDENTIFIER_LABEL;
    }

    /**
     * The study program's name at the chosen institution, both names without
     * one.
     */
    protected function studyProgramLabel(): string
    {
        return $this->selectedInstitution()?->studyProgramLabel() ?? InstitutionType::GENERIC_STUDY_PROGRAM_LABEL;
    }

    /**
     * Messages for the identifier and the institution's study program.
     *
     * @return array<string, string>
     */
    protected function identifierMessages(): array
    {
        return [
            'nim.unique' => $this->identifierLabel().' tersebut sudah terdaftar pada institusi pendidikan yang dipilih.',
            'nim.digits' => $this->identifierLabel().' harus terdiri dari tepat 10 digit angka.',
            'study_program_id.exists' => ucfirst(mb_strtolower($this->studyProgramLabel())).' tidak valid untuk institusi pendidikan yang dipilih.',
        ];
    }

    /**
     * Attribute names for the institution, study program and identifier.
     *
     * @return array<string, string>
     */
    protected function identifierAttributes(): array
    {
        return [
            'university_id' => 'institusi pendidikan',
            'study_program_id' => mb_strtolower($this->studyProgramLabel()),
            'nim' => $this->identifierLabel(),
        ];
    }
}
