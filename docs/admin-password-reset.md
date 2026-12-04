# Lupa password (administrators)

Active administrators can reset a forgotten web password by email. Mentors and
interns do not use this flow: they ask an administrator, who resets the password
in User Management (Mentors) or in the intern form (interns).

## Flow

1. On the login page, **Lupa password?** opens `/forgot-password`.
2. The administrator enters their registered email. The page always answers
   "Silakan periksa email Anda untuk tautan reset password. Tautan berlaku
   selama 60 menit.", whether or not anything was sent, so it never reveals
   which emails exist.
3. An email ("Atur Ulang Password AURA") is sent only when the email belongs to
   exactly **one account across all roles and statuses, and that account is an
   active administrator**, so the recovery mailbox is the administrator's alone.
   Nothing is sent for Mentors, interns, inactive administrators, unknown
   emails, or an email that any other account also uses.
4. The link (`/reset-password/{token}?email=...`) is valid for 60 minutes and
   can be used once. The new password follows the staff password policy
   (minimum 3 characters) and must be confirmed. The same rule is checked
   again when the link is used: the account must still be an active
   administrator and the email must still belong to no other account.
5. After the reset the administrator is signed out everywhere: "Ingat saya" no
   longer works and, with the database session driver, every open web session
   ends, and any login lockout of the NIK is lifted (see
   [login-lockout.md](login-lockout.md)). They then sign in with their NIK and
   the new password.

Requests are limited per visitor (6 per minute for each of the two forms) and to
one email per account per minute. If sending fails (for example SMTP is
unreachable) the error is logged and the page gives the usual answer.

## Email uniqueness

An email can belong to only one AURA account, whatever the role:

- **Administrators and Mentors:** the email is required in User Management
  (creating and editing), must be a valid address, and cannot be used by any
  other account, staff or intern.
- **Interns:** the email stays optional. In AURA Mobile (Informasi Kontak) it
  cannot be one that another account uses; the app shows "Email tersebut sudah
  digunakan oleh akun lain." under the field (same response format as before).
- The web profile page does not show the email and keeps the stored value.

Uniqueness is checked when an account is saved; existing records are not
changed and there is no database constraint. An existing duplicate stays until
one of the accounts is saved, which then asks for a different email.

Existing administrators without an email
still sign in normally with their NIK; they cannot use Lupa password until an
email is set, and User Management asks for it the next time the account is
saved. Existing records are not changed.

Before deploying, check (read-only):

```sql
-- Active staff without an email (cannot use Lupa password yet)
SELECT id, nik, name, role FROM users
WHERE role IN ('admin', 'supervisor') AND is_active = 1 AND (email IS NULL OR email = '');

-- Emails shared by more than one account (any role); each must get its own
-- email the next time the account is saved
SELECT u.id, u.nik, u.name, u.role, u.email FROM users u
WHERE u.email IN (SELECT email FROM users WHERE email IS NOT NULL AND email <> ''
                  GROUP BY email HAVING COUNT(*) > 1)
ORDER BY u.email, u.role;
```

## Deployment requirements

- **Mail:** working SMTP settings in the server's `.env` (`MAIL_MAILER=smtp`,
  `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`,
  `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`). A Gmail sender
  needs an app password. The server must be allowed to connect out to the SMTP
  port (company IT). The same settings already deliver the leave request emails
  to Mentors.
- **Cache:** reset tokens are kept in the default cache store, so no table or
  migration is needed. `CACHE_STORE` must persist across requests (`database`
  or `file`, never `array`). Clearing the cache only invalidates links that are
  still pending.
- **Sessions:** `SESSION_DRIVER=database` is needed for a reset to end open
  web sessions. With another driver the rotated remember token still stops
  "Ingat saya", but open sessions stay until they expire.
- Run `php artisan config:cache` again after changing `.env`. The email is sent
  during the request, so the link keeps the app's subfolder (for example
  `/aura/public`).

## Limitations

- The feature depends on the server's SMTP; without it no email arrives (the
  page still gives the usual answer and the failure is logged).
- Sending an email takes longer than not sending one, so response time can hint
  that an account exists. Queuing the email would hide this but needs a queue
  worker on the server.
- The per-visitor limit is per IP address, so staff behind one office IP share
  it (6 requests per minute per form).
- An email shared by several accounts (possible only for records created
  outside the validated forms) cannot be used for Lupa password at all; those
  accounts still sign in normally. Saving one of them asks for a different
  email.
- On short desktop screens (under about 760 px high) the reset page can lose
  its bottom link when several errors are shown at once, as the login page can.
