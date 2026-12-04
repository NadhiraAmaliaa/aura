<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Progressive lockout after failed logins, counted per login identity (the
 * NIK on the web, the institution + NIM in AURA Mobile), whatever the network.
 *
 * Every third failure starts a cooldown (web: 1, 5, then 15 minutes; mobile:
 * 30 seconds, 5, then 15 minutes). After a cooldown three more attempts are
 * allowed and the count carries on; there is no permanent lockout. Attempts
 * during a cooldown are refused without being counted, so they never restart
 * or extend it. The count is forgotten 24 hours after the last failure, and
 * cleared by a successful login or a password reset.
 *
 * The identity typed is counted whether or not an account exists, so the
 * answers never reveal which accounts exist. State lives in the default cache
 * store, which must persist across requests (database or file).
 */
final class LoginLockout
{
    private const WEB = 'web';

    private const MOBILE = 'mobile';

    private const FAILURES_PER_COOLDOWN = 3;

    /** Cooldown seconds after the 3rd, the 6th, and the 9th and later failures. */
    private const COOLDOWNS = [
        self::WEB => [60, 300, 900],
        self::MOBILE => [30, 300, 900],
    ];

    /** From this failure on, messages explain how to recover a password. */
    private const GUIDANCE_FROM = 6;

    private const FORGET_AFTER_SECONDS = 86400;

    private function __construct(
        private readonly string $channel,
        private readonly string $identity,
    ) {}

    /**
     * The web login of an administrator or Mentor.
     */
    public static function forStaff(string $nik): self
    {
        return new self(self::WEB, Str::lower($nik));
    }

    /**
     * The AURA Mobile login of an intern.
     */
    public static function forIntern(int $institutionId, string $nim): self
    {
        return new self(self::MOBILE, $institutionId.':'.Str::lower($nim));
    }

    /**
     * The message to refuse an attempt with while a cooldown runs, or null.
     */
    public function lockedMessage(): ?string
    {
        $state = $this->state();
        $remaining = $state['locked_until'] - now()->getTimestamp();

        return $remaining > 0 ? $this->cooldownMessage($remaining, $state['failures']) : null;
    }

    /**
     * Count a failed attempt and return the message to show for it.
     */
    public function recordFailure(): string
    {
        return Cache::lock($this->key().':lock', 10)->block(5, function (): string {
            $state = $this->state();
            $failures = $state['failures'] + 1;
            $lockedUntil = $state['locked_until'];
            $cooldown = 0;

            if ($failures % self::FAILURES_PER_COOLDOWN === 0) {
                $steps = self::COOLDOWNS[$this->channel];
                $cooldown = $steps[min(intdiv($failures, self::FAILURES_PER_COOLDOWN), count($steps)) - 1];
                $lockedUntil = now()->getTimestamp() + $cooldown;
            }

            Cache::put($this->key(), ['failures' => $failures, 'locked_until' => $lockedUntil], self::FORGET_AFTER_SECONDS);

            return $cooldown > 0
                ? $this->cooldownMessage($cooldown, $failures)
                : $this->withGuidance($this->wrongCredentialsMessage(), $failures);
        });
    }

    /**
     * Forget the failures and any cooldown (successful login, password reset).
     */
    public function clear(): void
    {
        Cache::forget($this->key());
    }

    /**
     * @return array{failures: int, locked_until: int}
     */
    private function state(): array
    {
        $state = Cache::get($this->key());

        return is_array($state) ? $state : ['failures' => 0, 'locked_until' => 0];
    }

    private function key(): string
    {
        return 'login-lockout:'.$this->channel.':'.sha1($this->identity);
    }

    private function wrongCredentialsMessage(): string
    {
        return $this->channel === self::WEB
            ? 'NIK atau password yang Anda masukkan salah.'
            : 'Informasi login yang Anda masukkan tidak sesuai. Silakan periksa kembali.';
    }

    private function cooldownMessage(int $seconds, int $failures): string
    {
        $wait = $seconds < 60 ? $seconds.' detik' : ((int) ceil($seconds / 60)).' menit';

        return $this->withGuidance(
            "Terlalu banyak percobaan login yang gagal. Silakan coba lagi dalam {$wait}.",
            $failures,
        );
    }

    private function withGuidance(string $message, int $failures): string
    {
        if ($failures < self::GUIDANCE_FROM) {
            return $message;
        }

        return $message.' '.($this->channel === self::WEB
            ? 'Jika lupa password, Admin dapat menggunakan fitur Lupa password, sedangkan Mentor dapat menghubungi Admin.'
            : 'Jika lupa password, silakan hubungi Admin.');
    }
}
