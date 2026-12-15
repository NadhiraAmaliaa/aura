<?php

namespace App\Services;

use App\Exceptions\AttendanceException;
use App\Models\Attendance;
use App\Models\LateArrivalNotice;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\LateArrivalNoticeSubmittedNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Submission rules for Izin Datang Terlambat (IDT) notices.
 *
 * A notice is a same-day, online-only notice without approval. It is
 * accepted only on a working day, before the work start time, while the
 * intern has neither checked in nor an approved / pending leave covering the
 * day. The date is always the server's today; the client never chooses it.
 * Rule violations are raised as {@see AttendanceException} (422 / 409, or 403
 * when the feature is switched off) so the API maps them like attendance.
 */
class LateArrivalNoticeService
{
    /**
     * Submit today's notice for the intern.
     *
     * The reason is expected to be validated already by the form request. An
     * attachment, when present, is stored on the private disk and removed again
     * if the notice cannot be saved.
     *
     * @throws AttendanceException
     */
    public function submit(
        User $user,
        string $reason,
        ?UploadedFile $attachment = null,
        ?Carbon $now = null,
    ): LateArrivalNotice {
        $now ??= Carbon::now();
        $today = $now->copy()->startOfDay();

        $this->assertCanSubmit($user, $now, $today);

        $path = $attachment?->store(
            LateArrivalNotice::ATTACHMENT_DIRECTORY,
            LateArrivalNotice::ATTACHMENT_DISK,
        );

        if ($attachment !== null && $path === false) {
            throw AttendanceException::unprocessable(
                'Lampiran gagal disimpan. Silakan coba lagi.'
            );
        }

        try {
            $notice = LateArrivalNotice::create([
                'user_id' => $user->id,
                'notice_date' => $today->toDateString(),
                'reason' => $reason,
                'attachment_path' => $path ?: null,
                'attachment_name' => $attachment !== null
                    ? $this->displayName($attachment)
                    : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent submission (double tap / retry / second device)
            // already created today's notice.
            $this->deleteStoredFile($path);

            throw AttendanceException::conflict(
                'Anda sudah mengajukan Izin Datang Terlambat hari ini.'
            );
        } catch (Throwable $e) {
            $this->deleteStoredFile($path);

            throw $e;
        }

        // The notice is saved; telling the Mentor is best effort only.
        $this->notifyMentor($notice, Attendance::workStartMoment($now)?->format('H:i'));

        return $notice;
    }

    /**
     * E-mail the intern's division Mentor about the notice.
     *
     * Reuses the leave request mechanism: the first active supervisor with an
     * email in the intern's division, notified on the mail channel. Any
     * failure is logged and swallowed, so the submission never fails because
     * of mail.
     */
    private function notifyMentor(LateArrivalNotice $notice, ?string $startTime): void
    {
        try {
            $notice->loadMissing('user.intern.divisionRef');

            $divisionId = $notice->user?->intern?->division_id;

            if (! $divisionId) {
                return;
            }

            $mentor = User::where('role', 'supervisor')
                ->where('division_id', $divisionId)
                ->whereNotNull('email')
                ->where('is_active', true)
                ->first();

            if (! $mentor) {
                return;
            }

            $mentor->notify(new LateArrivalNoticeSubmittedNotification($notice, $startTime));
        } catch (Throwable $e) {
            Log::error('Gagal mengirim email Izin Datang Terlambat ke Mentor.', [
                'late_arrival_notice_id' => $notice->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Enforce the submission rules, cheapest first.
     *
     * @throws AttendanceException
     */
    private function assertCanSubmit(User $user, Carbon $now, Carbon $today): void
    {
        if (! config('features.late_arrival_notice', true)) {
            throw new AttendanceException(
                'Fitur Izin Datang Terlambat sedang tidak tersedia.',
                403
            );
        }

        $intern = $user->intern;

        if ($intern === null) {
            throw AttendanceException::unprocessable(
                'Profil magang Anda belum lengkap. Silakan hubungi administrator.'
            );
        }

        if (! $intern->canRecordAttendanceOn($today)) {
            throw AttendanceException::unprocessable(
                'Masa magang Anda tidak aktif hari ini, sehingga tidak dapat mengajukan Izin Datang Terlambat.'
            );
        }

        $start = Attendance::workStartMoment($now);

        if ($start === null) {
            throw AttendanceException::unprocessable(
                'Hari ini bukan hari kerja, sehingga Izin Datang Terlambat tidak diperlukan.'
            );
        }

        // Only before the start: after it, the intern simply checks in (late).
        if ($now->greaterThan($start)) {
            throw AttendanceException::unprocessable(
                'Batas pengajuan Izin Datang Terlambat adalah pukul '.$start->format('H:i').
                '. Silakan lakukan Check In.'
            );
        }

        $hasLeave = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $today->toDateString())
            ->whereDate('end_date', '>=', $today->toDateString())
            ->exists();

        if ($hasLeave) {
            throw AttendanceException::unprocessable(
                'Anda memiliki pengajuan izin/sakit untuk hari ini, sehingga tidak dapat mengajukan Izin Datang Terlambat.'
            );
        }

        $hasAttendance = Attendance::where('user_id', $user->id)
            ->whereDate('attendance_date', $today->toDateString())
            ->exists();

        if ($hasAttendance) {
            throw AttendanceException::conflict(
                'Anda sudah melakukan Check In hari ini, sehingga tidak dapat mengajukan Izin Datang Terlambat.'
            );
        }

        if (LateArrivalNotice::forUserOn($user->id, $today)->exists()) {
            throw AttendanceException::conflict(
                'Anda sudah mengajukan Izin Datang Terlambat hari ini.'
            );
        }
    }

    /**
     * The original file name, reduced to a safe display value.
     */
    private function displayName(UploadedFile $attachment): string
    {
        $name = basename(str_replace('\\', '/', (string) $attachment->getClientOriginalName()));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));

        if ($name === '') {
            $name = 'lampiran.'.($attachment->extension() ?: 'bin');
        }

        return mb_substr($name, 0, 255);
    }

    /**
     * Remove an uploaded file that ended up without a notice.
     */
    private function deleteStoredFile(string|false|null $path): void
    {
        if (! $path) {
            return;
        }

        try {
            Storage::disk(LateArrivalNotice::ATTACHMENT_DISK)->delete($path);
        } catch (Throwable) {
            // Best effort: an orphaned private file is harmless.
        }
    }
}
