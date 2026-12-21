<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LateArrivalNotice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams an Izin Datang Terlambat (IDT) attachment to staff from the private
 * disk, opened from the report's detail dialog.
 *
 * Administrators may open any attachment; a Mentor (supervisor) only those of
 * interns in their own division, like the leave request detail page. The file
 * is never reachable by a public URL.
 */
class LateArrivalNoticeAttachmentController extends Controller
{
    public function __invoke(Request $request, LateArrivalNotice $lateArrivalNotice): StreamedResponse
    {
        $user = $request->user();

        if ($user->isSupervisor()) {
            $divisionId = $lateArrivalNotice->user?->intern?->division_id;

            abort_if(
                $divisionId === null || (int) $divisionId !== (int) $user->division_id,
                Response::HTTP_FORBIDDEN,
                'Unauthorized.'
            );
        }

        $disk = Storage::disk(LateArrivalNotice::ATTACHMENT_DISK);

        abort_if(
            ! $lateArrivalNotice->hasAttachment() || ! $disk->exists($lateArrivalNotice->attachment_path),
            Response::HTTP_NOT_FOUND
        );

        return $disk->response(
            $lateArrivalNotice->attachment_path,
            $lateArrivalNotice->attachment_name ?: basename($lateArrivalNotice->attachment_path),
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }
}
