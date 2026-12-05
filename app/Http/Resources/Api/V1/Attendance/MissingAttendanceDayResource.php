<?php

namespace App\Http\Resources\Api\V1\Attendance;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API representation of an elapsed working day without an attendance record.
 *
 * Wraps a plain date, never a model: the item exists only in the history
 * response (opt-in `include_missing=1`) and is never stored. It has the same
 * keys as {@see AttendanceResource} so the client can parse both with one
 * model; `id` is null and the record-only fields are null.
 *
 * @property CarbonInterface $resource
 */
class MissingAttendanceDayResource extends JsonResource
{
    /**
     * Response-only status for a working day without a record.
     */
    public const STATUS = 'not_recorded';

    /**
     * Label for [STATUS], matching the monthly recap's "Tidak Absen".
     */
    public const STATUS_LABEL = 'Tidak Absen';

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => null,
            'attendance_date' => $this->resource->toDateString(),
            'check_in_time' => null,
            'check_out_time' => null,
            'check_in_latitude' => null,
            'check_in_longitude' => null,
            'check_out_latitude' => null,
            'check_out_longitude' => null,
            'status' => self::STATUS,
            'status_label' => self::STATUS_LABEL,
            'work_mode' => null,
            'work_mode_label' => null,
        ];
    }
}
