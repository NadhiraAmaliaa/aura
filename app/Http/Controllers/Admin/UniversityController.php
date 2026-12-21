<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUniversityRequest;
use App\Http\Requests\UpdateUniversityRequest;
use App\Models\InstitutionType;
use App\Models\University;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UniversityController extends Controller
{
    /**
     * Display a search-based listing of universities.
     *
     * The dataset contains thousands of records, so the list is never loaded
     * in full: results are filtered by a search term and paginated. An empty
     * search still paginates (ordered by name) but the UI is search-first.
     *
     * interns_count (shown) leaves archived interns out; all_interns_count
     * includes them and decides whether the university can be deleted or its
     * institution type changed.
     */
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $type = (string) $request->query('type', '');

        // An unknown type is ignored rather than hiding everything.
        if ($type !== '' && InstitutionType::query()->where('code', $type)->value('code') !== $type) {
            $type = '';
        }

        $universities = University::query()
            ->withCount(['interns', 'studyPrograms'])
            ->withCount(['interns as all_interns_count' => fn ($query) => $query->withTrashed()])
            ->when($search !== '', fn ($query) => $query->search($search))
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($type !== '', fn ($query) => $query->where('institution_type', $type))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('admin/Universities/Index', [
            'universities' => $universities,
            'institutionTypes' => InstitutionType::formOptions(),
            'filters' => [
                'search' => $search,
                'status' => $status,
                'type' => $type,
            ],
        ]);
    }

    /**
     * Show the form for creating a new university.
     */
    public function create(): Response
    {
        return Inertia::render('admin/Universities/Create', [
            'institutionTypes' => InstitutionType::formOptions(),
        ]);
    }

    /**
     * Store a newly created university in storage.
     */
    public function store(StoreUniversityRequest $request): RedirectResponse
    {
        University::create($request->validated());

        return redirect()
            ->route('admin.universities.index')
            ->with('status', 'Institusi pendidikan berhasil ditambahkan.');
    }

    /**
     * Show the form for editing the specified university.
     *
     * all_interns_count (archived interns included) tells the form whether
     * the institution type is locked.
     */
    public function edit(University $university): Response
    {
        $university->loadCount(['interns as all_interns_count' => fn ($query) => $query->withTrashed()]);

        return Inertia::render('admin/Universities/Edit', [
            'university' => $university,
            'institutionTypes' => InstitutionType::formOptions(),
        ]);
    }

    /**
     * Update the specified university in storage.
     */
    public function update(UpdateUniversityRequest $request, University $university): RedirectResponse
    {
        $university->update($request->validated());

        return redirect()
            ->route('admin.universities.index')
            ->with('status', 'Institusi pendidikan berhasil diperbarui.');
    }

    /**
     * Remove the specified university from storage.
     *
     * A university that is still referenced by interns or study programs is
     * never hard-deleted so historical data stays intact; it should be
     * deactivated instead. Archived interns count too: deleting would clear
     * their university (nullOnDelete).
     */
    public function destroy(University $university): RedirectResponse
    {
        if ($university->interns()->withTrashed()->exists() || $university->studyPrograms()->exists()) {
            return redirect()
                ->route('admin.universities.index')
                ->with('error', 'Institusi pendidikan tidak dapat dihapus karena masih digunakan. Nonaktifkan saja agar data lama tetap aman.');
        }

        $university->delete();

        return redirect()
            ->route('admin.universities.index')
            ->with('status', 'Institusi pendidikan berhasil dihapus.');
    }
}
