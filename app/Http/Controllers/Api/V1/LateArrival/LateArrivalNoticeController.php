<?php

namespace App\Http\Controllers\Api\V1\LateArrival;

use App\Exceptions\AttendanceException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LateArrival\StoreLateArrivalNoticeRequest;
use App\Http\Resources\Api\V1\LateArrival\LateArrivalNoticeResource;
use App\Models\LateArrivalNotice;
use App\Services\LateArrivalNoticeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Izin Datang Terlambat (IDT) endpoints for the AURA mobile app (interns).
 *
 * The intern's own history, a same-day submission and the attachment
 * download. There is no edit, cancel or approval endpoint by design.
 */
class LateArrivalNoticeController extends Controller
{
    /**
     * List the authenticated intern's own notices, newest first.
     */
    public function index(Request $request): JsonResponse
    {
        $records = LateArrivalNotice::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('notice_date')
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request->query('per_page')));

        return response()->json([
            'data' => [
                'items' => LateArrivalNoticeResource::collection($records->items()),
                'pagination' => [
                    'current_page' => $records->currentPage(),
                    'per_page' => $records->perPage(),
                    'total' => $records->total(),
                    'last_page' => $records->lastPage(),
                    'has_more' => $records->hasMorePages(),
                ],
            ],
        ]);
    }

    /**
     * Submit today's notice. Rule violations map to the same JSON error shape
     * as attendance (422 / 409, or 403 when the feature is switched off).
     */
    public function store(
        StoreLateArrivalNoticeRequest $request,
        LateArrivalNoticeService $service,
    ): JsonResponse {
        try {
            $notice = $service->submit(
                $request->user(),
                $request->validated('reason'),
                $request->file('attachment'),
            );
        } catch (AttendanceException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json([
            'message' => 'Izin Datang Terlambat berhasil dikirim.',
            'data' => new LateArrivalNoticeResource($notice),
        ], Response::HTTP_CREATED);
    }

    /**
     * Stream the attachment of one of the intern's own notices from the
     * private disk.
     */
    public function attachment(Request $request, LateArrivalNotice $lateArrivalNotice): StreamedResponse
    {
        abort_if(
            (int) $lateArrivalNotice->user_id !== (int) $request->user()->id,
            Response::HTTP_FORBIDDEN
        );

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

    /**
     * Clamp the requested page size to a sane range (default 15, max 50).
     */
    private function resolvePerPage(mixed $value): int
    {
        $perPage = (int) $value;

        if ($perPage < 1) {
            return 15;
        }

        return min($perPage, 50);
    }
}
