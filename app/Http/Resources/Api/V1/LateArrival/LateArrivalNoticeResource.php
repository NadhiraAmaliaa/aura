<?php

namespace App\Http\Resources\Api\V1\LateArrival;

use App\Models\LateArrivalNotice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API representation of an Izin Datang Terlambat (IDT) notice.
 *
 * `date` is the `Y-m-d` business date; `submitted_at` is the submission time
 * as ISO-8601 with the server offset, which the mobile lock compares against
 * its capture time. The attachment itself is never exposed by URL: the client
 * downloads it through the authorized attachment endpoint.
 *
 * @mixin LateArrivalNotice
 */
class LateArrivalNoticeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => LateArrivalNotice::CODE,
            'date' => $this->notice_date?->toDateString(),
            'reason' => $this->reason,
            'has_attachment' => $this->hasAttachment(),
            'attachment_name' => $this->attachment_name,
            'submitted_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
