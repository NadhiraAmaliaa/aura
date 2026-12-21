<?php

namespace App\Http\Controllers;

use App\Http\Requests\InstitutionTypeRules;
use App\Models\Division;
use App\Models\InstitutionType;
use App\Models\StudyProgram;
use App\Models\University;
use App\Rules\InstitutionTypeChoice;
use App\Rules\InstitutionUsesStudyPrograms;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LookupController extends Controller
{
    /**
     * Maximum number of suggestions returned per lookup request.
     */
    private const LIMIT = 20;

    /**
     * Search universities (education institutions) for the autocomplete
     * field. Each suggestion carries its institution type so the forms can
     * label the identifier and the study program for it.
     *
     * Only active universities are suggested; inactive ones stay available
     * for existing intern records but cannot be picked for new entries. With
     * uses_study_program=1 only institutions whose type uses study programs
     * are suggested (the Program Studi/Jurusan form).
     */
    public function universities(Request $request): JsonResponse
    {
        $term = (string) $request->query('q', '');

        $universities = University::query()
            ->active()
            ->when($request->boolean('uses_study_program'), fn ($query) => $query->whereIn(
                'institution_type',
                InstitutionType::query()->select('code')->where('uses_study_program', true)
            ))
            ->search($term)
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'institution_type']);

        return response()->json(
            $universities->map(fn (University $university): array => [
                'id' => $university->id,
                'name' => $university->name,
                'institution_type' => $university->institution_type,
            ])
        );
    }

    /**
     * Search study programs for the autocomplete field, optionally filtered by
     * the selected university. Only active study programs are suggested.
     */
    public function studyPrograms(Request $request): JsonResponse
    {
        $term = (string) $request->query('q', '');
        $universityId = $request->filled('university_id')
            ? (int) $request->query('university_id')
            : null;

        $programs = StudyProgram::query()
            ->active()
            ->forUniversity($universityId)
            ->search($term)
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'level']);

        return response()->json(
            $programs->map(fn (StudyProgram $program): array => [
                'id' => $program->id,
                'name' => $program->name,
                'level' => $program->level,
            ])
        );
    }

    /**
     * Search active divisions for the autocomplete field.
     */
    public function divisions(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $divisions = Division::query()
            ->active()
            ->when($term !== '', fn ($query) => $query->where('name', 'like', '%'.$term.'%'))
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get(['id', 'name']);

        return response()->json(
            $divisions->map(fn (Division $division): array => [
                'id' => $division->id,
                'name' => $division->name,
            ])
        );
    }

    /**
     * Quick-create a university (education institution) directly from the
     * autocomplete flow.
     *
     * Used by the intern form so an administrator can add a missing
     * institution, of any active type (Jenis Institusi), without leaving the
     * page. Returns the created record, with its type, so the frontend can
     * select it immediately.
     */
    public function storeUniversity(Request $request): JsonResponse
    {
        $validated = $this->validateQuickCreate($request, [
            'name' => ['required', 'string', 'max:255', Rule::unique('universities', 'name')],
            'institution_type' => ['bail', 'required', 'string', new InstitutionTypeChoice],
        ], [
            'name.required' => 'Nama institusi pendidikan wajib diisi.',
            'name.unique' => 'Institusi pendidikan tersebut sudah terdaftar.',
            'institution_type.required' => 'Jenis institusi wajib dipilih.',
            'institution_type.string' => 'Jenis institusi tidak valid.',
        ]);

        $university = University::create([
            'name' => trim($validated['name']),
            'institution_type' => $validated['institution_type'],
            'is_active' => true,
        ]);

        return response()->json([
            'id' => $university->id,
            'name' => $university->name,
            'institution_type' => $university->institution_type,
        ], 201);
    }

    /**
     * Quick-create an institution type (Jenis Institusi) from the "+" in the
     * Institusi Pendidikan dialog. It is created active, with a code made
     * from its name, and returned so the dialog can select it at once.
     */
    public function storeInstitutionType(Request $request): JsonResponse
    {
        $request->merge(InstitutionTypeRules::normalise($request->all(), creating: true));

        $validated = $this->validateQuickCreate(
            $request,
            InstitutionTypeRules::rules(),
            InstitutionTypeRules::messages(),
        );

        $type = InstitutionType::query()->create([...$validated, 'is_active' => true]);

        return response()->json($type->only([
            'id', 'code', 'name', 'identifier_label', 'uses_study_program', 'study_program_label', 'is_active', 'is_system',
        ]), 201);
    }

    /**
     * Quick-create a study program (Program Studi, or Jurusan at a school)
     * under an institution from the autocomplete flow. It must always belong
     * to an institution whose type uses study programs, and its name is
     * unique within that institution, as on the master data page.
     */
    public function storeStudyProgram(Request $request): JsonResponse
    {
        $validated = $this->validateQuickCreate($request, [
            'university_id' => ['bail', 'required', 'integer', 'exists:universities,id', new InstitutionUsesStudyPrograms],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('study_programs', 'name')->where(
                    fn ($query) => $query->where('university_id', $request->integer('university_id'))
                ),
            ],
            'level' => ['nullable', 'string', 'max:20'],
        ], [
            'university_id.required' => 'Institusi pendidikan wajib dipilih terlebih dahulu.',
            'university_id.exists' => 'Institusi pendidikan tidak valid.',
            'name.required' => 'Nama program studi/jurusan wajib diisi.',
            'name.unique' => 'Program studi/jurusan tersebut sudah terdaftar pada institusi pendidikan ini.',
        ]);

        $program = StudyProgram::create([
            'university_id' => (int) $validated['university_id'],
            'name' => trim($validated['name']),
            'level' => isset($validated['level']) && $validated['level'] !== ''
                ? trim($validated['level'])
                : null,
            'is_active' => true,
        ]);

        return response()->json([
            'id' => $program->id,
            'name' => $program->name,
            'level' => $program->level,
        ], 201);
    }

    /**
     * Quick-create a division directly from the autocomplete flow.
     *
     * Used by the intern form so an administrator can add a missing division
     * without leaving the page. Returns the created record so the frontend can
     * select it immediately.
     */
    public function storeDivision(Request $request): JsonResponse
    {
        $validated = $this->validateQuickCreate($request, [
            'name' => ['required', 'string', 'max:255', Rule::unique('divisions', 'name')],
        ], [
            'name.required' => 'Nama divisi wajib diisi.',
            'name.unique' => 'Divisi tersebut sudah terdaftar.',
        ]);

        $division = Division::create([
            'name' => trim($validated['name']),
            'is_active' => true,
        ]);

        return response()->json([
            'id' => $division->id,
            'name' => $division->name,
        ], 201);
    }

    /**
     * Validate a quick-create request from an autocomplete.
     *
     * The autocomplete posts JSON and shows the first error it gets back, but
     * a failed validation on a web route normally answers with a redirect
     * (bootstrap/app.php renders JSON errors for api/* only), which it cannot
     * read: the record was refused without any message. These endpoints
     * therefore answer their own validation errors with the usual JSON 422
     * body; nothing else about their handling changes.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    private function validateQuickCreate(Request $request, array $rules, array $messages): array
    {
        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            throw new HttpResponseException(response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $validator->validated();
    }
}
