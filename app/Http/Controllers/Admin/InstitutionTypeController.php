<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\InstitutionTypeLockedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreInstitutionTypeRequest;
use App\Http\Requests\UpdateInstitutionTypeRequest;
use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\StudyProgram;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Jenis Institusi, a sub-page of Institusi Pendidikan (no menu entry of its
 * own). Administrators add, change, deactivate and delete their own types;
 * the built-in Perguruan Tinggi and Sekolah are shown read-only. The model
 * enforces the rules (see InstitutionType); the requests give the messages.
 */
class InstitutionTypeController extends Controller
{
    /**
     * List every type with its usage. interns_count leaves archived
     * participants out; all_interns_count includes them and, with the study
     * programs, decides whether the study program setting is locked.
     */
    public function index(): Response
    {
        $participants = Intern::withTrashed()
            ->join('universities', 'universities.id', '=', 'interns.university_id')
            ->selectRaw('universities.institution_type as code, count(*) as all_count, sum(case when interns.deleted_at is null then 1 else 0 end) as current_count')
            ->groupBy('universities.institution_type')
            ->get()
            ->keyBy('code');

        $studyPrograms = StudyProgram::query()
            ->join('universities', 'universities.id', '=', 'study_programs.university_id')
            ->selectRaw('universities.institution_type as code, count(*) as total')
            ->groupBy('universities.institution_type')
            ->get()
            ->keyBy('code');

        $types = InstitutionType::query()
            ->ordered()
            ->withCount('universities')
            ->get()
            ->map(function (InstitutionType $type) use ($participants, $studyPrograms): array {
                $allInterns = (int) ($participants->get($type->code)?->all_count ?? 0);
                $studyProgramCount = (int) ($studyPrograms->get($type->code)?->total ?? 0);

                return [
                    'id' => $type->id,
                    'code' => $type->code,
                    'name' => $type->name,
                    'identifier_label' => $type->identifier_label,
                    'uses_study_program' => $type->uses_study_program,
                    'study_program_label' => $type->study_program_label,
                    'is_active' => $type->is_active,
                    'is_system' => $type->is_system,
                    'universities_count' => (int) $type->universities_count,
                    'interns_count' => (int) ($participants->get($type->code)?->current_count ?? 0),
                    'all_interns_count' => $allInterns,
                    'study_programs_count' => $studyProgramCount,
                    'study_program_locked' => $type->is_system || $allInterns > 0 || $studyProgramCount > 0,
                    'deletable' => ! $type->is_system && (int) $type->universities_count === 0,
                ];
            });

        return Inertia::render('admin/InstitutionTypes/Index', [
            'institutionTypes' => $types,
        ]);
    }

    /**
     * Store a new type. Its code is generated from the name.
     */
    public function store(StoreInstitutionTypeRequest $request): RedirectResponse
    {
        InstitutionType::query()->create($request->validated());

        return redirect()
            ->route('admin.universities.types.index')
            ->with('status', 'Jenis institusi berhasil ditambahkan.');
    }

    /**
     * Update a type. The model refuses a change that the request missed (a
     * participant added meanwhile, for example); its message is shown then.
     */
    public function update(UpdateInstitutionTypeRequest $request, InstitutionType $institutionType): RedirectResponse
    {
        try {
            $institutionType->update($request->validated());
        } catch (InstitutionTypeLockedException $exception) {
            return redirect()
                ->route('admin.universities.types.index')
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.universities.types.index')
            ->with('status', 'Jenis institusi berhasil diperbarui.');
    }

    /**
     * Delete a type that no institution uses. Built-in types and types in
     * use are refused; deactivating is the safe way to retire those.
     *
     * The row is locked and the usage checked again inside the transaction,
     * so an institution saved meanwhile can't be left with a deleted type.
     */
    public function destroy(InstitutionType $institutionType): RedirectResponse
    {
        try {
            DB::transaction(function () use ($institutionType): void {
                InstitutionType::query()->lockForUpdate()->findOrFail($institutionType->id)->delete();
            });
        } catch (InstitutionTypeLockedException $exception) {
            return redirect()
                ->route('admin.universities.types.index')
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.universities.types.index')
            ->with('status', 'Jenis institusi berhasil dihapus.');
    }
}
