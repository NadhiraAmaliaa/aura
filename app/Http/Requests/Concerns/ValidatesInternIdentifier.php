<?php

namespace App\Http\Requests\Concerns;

use App\Models\University;
use Illuminate\Validation\Rule;

/**
 * The intern's identifier (the `nim` field) follows the selected education
 * institution: a Perguruan Tinggi uses a NIM (any characters, at most 50) and
 * a Sekolah uses a NISN (exactly 10 digits, kept as text so leading zeros
 * stay). Either way it is unique within the institution, archived interns
 * included, and it is also the intern's username.
 *
 * Without a valid institution the NIM rules apply; the institution itself is
 * validated separately.
 */
trait ValidatesInternIdentifier
{
    private ?University $selectedInstitution = null;

    private bool $selectedInstitutionResolved = false;

    /**
     * The institution chosen in the request, or null when there is none.
     */
    protected function selectedInstitution(): ?University
    {
        if (! $this->selectedInstitutionResolved) {
            $this->selectedInstitutionResolved = true;
            $id = $this->integer('university_id');
            $this->selectedInstitution = $id > 0 ? University::query()->find($id) : null;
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
     * NIM or NISN for the chosen institution, "NIM/NISN" without one.
     */
    protected function identifierLabel(): string
    {
        return $this->selectedInstitution()?->identifierLabel() ?? 'NIM/NISN';
    }

    /**
     * Program Studi or Jurusan for the chosen institution, both without one.
     */
    protected function studyProgramLabel(): string
    {
        return $this->selectedInstitution()?->studyProgramLabel() ?? 'Program Studi/Jurusan';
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
            'nim.digits' => 'NISN harus terdiri dari tepat 10 digit angka.',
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
