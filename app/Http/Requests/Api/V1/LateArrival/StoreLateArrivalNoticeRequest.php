<?php

namespace App\Http\Requests\Api\V1\LateArrival;

use App\Services\LateArrivalNoticeService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates an Izin Datang Terlambat (IDT) submission from the mobile app.
 *
 * Only the input shape is checked here. Rules that depend on the clock or on
 * stored data (working day, before the start time, existing attendance /
 * leave / notice, the kill switch) live in
 * {@see LateArrivalNoticeService}. The date is never taken from
 * the client.
 */
class StoreLateArrivalNoticeRequest extends FormRequest
{
    /**
     * Only interns submit notices.
     */
    public function authorize(): bool
    {
        return $this->user()?->isIntern() ?? false;
    }

    /**
     * Reason: required, 5–500 characters after trimming (TrimStrings turns a
     * blank value into null). Attachment: optional, same formats and size as
     * leave evidence.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan keterlambatan wajib diisi.',
            'reason.string' => 'Alasan keterlambatan tidak valid.',
            'reason.min' => 'Alasan keterlambatan minimal 5 karakter.',
            'reason.max' => 'Alasan keterlambatan maksimal 500 karakter.',
            'attachment.file' => 'Lampiran harus berupa berkas.',
            'attachment.mimes' => 'Lampiran harus berupa PDF atau gambar (jpg, jpeg, png, webp).',
            'attachment.max' => 'Ukuran lampiran maksimal 5 MB.',
        ];
    }
}
