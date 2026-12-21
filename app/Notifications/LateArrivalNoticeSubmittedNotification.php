<?php

namespace App\Notifications;

use App\Models\LateArrivalNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the intern's division Mentor right after an Izin Datang Terlambat
 * (IDT) notice is submitted.
 *
 * Informational only: an IDT needs no approval. Uses the same mail channel
 * and HTML layout as {@see LeaveRequestSubmittedNotification}.
 */
class LateArrivalNoticeSubmittedNotification extends Notification
{
    use Queueable;

    /**
     * @param  string|null  $startTime  Today's Master Absensi start time (H:i)
     *                                  until which check-in stays locked.
     */
    public function __construct(
        public readonly LateArrivalNotice $notice,
        public readonly ?string $startTime = null,
    ) {}

    /**
     * Channels this notification is delivered through.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Build the mail representation.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $name = $this->notice->user?->name ?? 'Peserta Magang';

        return (new MailMessage)
            ->subject("[Izin Datang Terlambat] {$name} – {$this->notice->notice_date->format('d-m-Y')}")
            ->view('mail.late-arrival-notice-submitted', [
                'notice' => $this->notice,
                'intern' => $this->notice->user?->intern,
                'startTime' => $this->startTime,
            ]);
    }

    /**
     * Array representation, for a database channel added later.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'late_arrival_notice_id' => $this->notice->id,
            'intern_name' => $this->notice->user?->name,
            'date' => $this->notice->notice_date->toDateString(),
        ];
    }
}
