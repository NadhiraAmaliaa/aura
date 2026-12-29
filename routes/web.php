<?php

use App\Http\Controllers\Admin\AttendanceController as AdminAttendanceController;
use App\Http\Controllers\Admin\AttendanceLocationController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DivisionController;
use App\Http\Controllers\Admin\InstitutionTypeController;
use App\Http\Controllers\Admin\InternController;
use App\Http\Controllers\Admin\InternProgramController;
use App\Http\Controllers\Admin\LateArrivalNoticeAttachmentController;
use App\Http\Controllers\Admin\LeaveRequestController as AdminLeaveRequestController;
use App\Http\Controllers\Admin\NonWorkingDayController;
use App\Http\Controllers\Admin\StudyProgramController;
use App\Http\Controllers\Admin\UniversityController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WorkingHourController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LeaveRequestPdfController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'welcome']);

// University autocomplete for the staff intern and study program forms.
Route::get('/lookup/universities', [LookupController::class, 'universities'])
    ->middleware(['auth', 'role:admin,supervisor'])
    ->name('lookup.universities');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth'])
    ->name('dashboard');

Route::middleware(['auth', 'role:admin,supervisor'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

        // Read-only operational views. Supervisors share the administrator
        // pages but are scoped to their division inside the controllers.
        Route::get('/interns', [InternController::class, 'index'])->name('interns.index');
        Route::get('/interns/{intern}', [InternController::class, 'show'])->whereNumber('intern')->name('interns.show');
        Route::get('/leave-requests', [AdminLeaveRequestController::class, 'index'])->name('leave-requests.index');
        Route::get('/leave-requests/{leaveRequest}', [AdminLeaveRequestController::class, 'show'])->name('leave-requests.show');
        Route::get('/attendances', [AdminAttendanceController::class, 'index'])->name('attendances.index');
        Route::get('/attendances/export', [AdminAttendanceController::class, 'export'])->name('attendances.export');
        // Izin Datang Terlambat attachment, opened from the report's detail
        // dialog (Mentors: own division only, checked in the controller).
        Route::get('/late-arrival-notices/{lateArrivalNotice}/attachment', LateArrivalNoticeAttachmentController::class)
            ->name('late-arrival-notices.attachment');
    });

Route::middleware(['auth', 'role:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        // Internal staff (admin & supervisor) account management.
        Route::resource('users', UserController::class)
            ->only(['index', 'create', 'store', 'edit', 'update']);

        Route::resource('interns', InternController::class)->except(['show', 'index']);
        Route::patch('interns/{intern}/restore', [InternController::class, 'restore'])
            ->withTrashed()
            ->name('interns.restore');

        // Master data managed by administrators.
        Route::resource('intern-programs', InternProgramController::class)
            ->except(['show'])
            ->parameters(['intern-programs' => 'internProgram']);
        Route::resource('divisions', DivisionController::class)->except(['show']);
        // Jenis Institusi: a sub-page of Institusi Pendidikan, named under
        // universities.* so its menu entry stays active there.
        Route::get('universities/types', [InstitutionTypeController::class, 'index'])->name('universities.types.index');
        Route::post('universities/types', [InstitutionTypeController::class, 'store'])->name('universities.types.store');
        Route::put('universities/types/{institutionType}', [InstitutionTypeController::class, 'update'])->name('universities.types.update');
        Route::delete('universities/types/{institutionType}', [InstitutionTypeController::class, 'destroy'])->name('universities.types.destroy');
        Route::resource('universities', UniversityController::class)->except(['show']);
        Route::resource('study-programs', StudyProgramController::class)
            ->except(['show'])
            ->parameters(['study-programs' => 'study_program']);

        // Autocomplete lookups for the intern form (admin only).
        Route::get('/lookup/study-programs', [LookupController::class, 'studyPrograms'])->name('lookup.study-programs');
        Route::get('/lookup/divisions', [LookupController::class, 'divisions'])->name('lookup.divisions');

        // Quick-create endpoints used by the autocomplete on the intern form.
        Route::post('/lookup/universities', [LookupController::class, 'storeUniversity'])->name('lookup.universities.store');
        Route::post('/lookup/institution-types', [LookupController::class, 'storeInstitutionType'])->name('lookup.institution-types.store');
        Route::post('/lookup/study-programs', [LookupController::class, 'storeStudyProgram'])->name('lookup.study-programs.store');
        Route::post('/lookup/divisions', [LookupController::class, 'storeDivision'])->name('lookup.divisions.store');

        Route::resource('non-working-days', NonWorkingDayController::class)
            ->except(['show'])
            ->parameters(['non-working-days' => 'nonWorkingDay']);

        // Attendance settings (Master Absensi).
        Route::resource('working-hours', WorkingHourController::class)
            ->only(['index', 'edit', 'update'])
            ->parameters(['working-hours' => 'workingHour']);
        Route::resource('attendance-locations', AttendanceLocationController::class)
            ->except(['show'])
            ->parameters(['attendance-locations' => 'attendanceLocation']);
    });

// Leave request decisions are owned by the division supervisor/mentor only.
// Administrators keep read-only access (index/show) for monitoring above.
Route::middleware(['auth', 'role:supervisor'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::patch('/leave-requests/{leaveRequest}/approve', [AdminLeaveRequestController::class, 'approve'])->name('leave-requests.approve');
        Route::patch('/leave-requests/{leaveRequest}/reject', [AdminLeaveRequestController::class, 'reject'])->name('leave-requests.reject');
    });

// Interns use AURA Mobile; the web app is staff-only (EnsureStaffWebAccess).
Route::middleware('auth')->group(function () {
    Route::get('/leave-requests/{leaveRequest}/pdf', LeaveRequestPdfController::class)->name('leave-requests.pdf');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
