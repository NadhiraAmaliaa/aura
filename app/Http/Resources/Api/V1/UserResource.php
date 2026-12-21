<?php

namespace App\Http\Resources\Api\V1;

use App\Models\InstitutionType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API representation of an authenticated user.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'avatar_url' => $this->avatarUrl(),
            'role' => $this->role,
            'is_active' => (bool) $this->is_active,
            'intern' => $this->whenLoaded('intern', fn (): ?array => $this->intern === null ? null : [
                'id' => $this->intern->id,
                'nim' => $this->intern->nim,
                'phone' => $this->intern->phone,
                'status' => $this->intern->effectiveStatus(),
                // Prefer the master-data relations; fall back to the legacy
                // free-text columns retained on the intern record.
                'university' => $this->intern->universityRef?->name ?? $this->intern->university,
                // Additive: perguruan_tinggi (NIM, Program Studi) or sekolah
                // (NISN, Jurusan); null without an institution record.
                'institution_type' => $this->intern->universityRef?->institution_type,
                'major' => $this->intern->studyProgram?->name ?? $this->intern->major,
                'program' => $this->intern->internProgram?->name,
                'division' => $this->intern->divisionRef?->name ?? $this->intern->division,
                'start_date' => $this->intern->start_date?->toDateString(),
                'end_date' => $this->intern->end_date?->toDateString(),
                'division_id' => $this->intern->division_id,
                ...$this->institutionLabels(),
            ]),
        ];
    }

    /**
     * Additive, after every earlier field: what the institution's type calls
     * the identifier (NIM, NISN, or the name an administrator set) and
     * whether the participant has a study program, called Program Studi,
     * Jurusan or Prodi/Jurusan (null when not used). Without an institution
     * record the generic names apply and study programs are used, as before.
     *
     * @return array{identifier_label: string, uses_study_program: bool, study_program_label: string|null}
     */
    private function institutionLabels(): array
    {
        $institution = $this->intern->universityRef;
        $usesStudyProgram = $institution?->usesStudyProgram() ?? true;

        return [
            'identifier_label' => $institution?->identifierLabel() ?? InstitutionType::GENERIC_IDENTIFIER_LABEL,
            'uses_study_program' => $usesStudyProgram,
            'study_program_label' => $usesStudyProgram
                ? ($institution?->studyProgramLabel() ?? InstitutionType::GENERIC_STUDY_PROGRAM_LABEL)
                : null,
        ];
    }
}
