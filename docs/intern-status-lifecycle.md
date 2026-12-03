# Intern status lifecycle

Intern statuses are determined **exclusively by the registered internship
dates** (`interns.start_date` / `interns.end_date`), evaluated against the
server clock every time they are read (`Intern::effectiveStatus()`):

| Status        | Value       | When                                   |
| ------------- | ----------- | -------------------------------------- |
| Akan Datang   | `upcoming`  | today is before the start date         |
| Aktif         | `active`    | today is within the period (inclusive) |
| Selesai       | `completed` | today is after the end date            |

Transitions are automatic; nothing has to run on a schedule. Official
internship extensions and early terminations are made by updating the
registered end date (or start date) in the intern form.

There is **no manual deactivation** for interns. The former "Akun aktif"
checkbox and the `Nonaktif` status were removed. Staff accounts (admin and
supervisor) keep their own activation control (`users.is_active`), which is
unrelated to the intern lifecycle. Deactivating a staff account blocks new
logins and signs out its open web sessions (including "remember me") on their
next request.

Interns use **AURA Mobile only**. The web application is restricted to
administrators and supervisors: there is no intern web login, and any other
signed-in web session (for example one left over from the removed intern web
portal, including a "remember me" session) is signed out and redirected to the
login page with the message "Akun peserta magang hanya dapat digunakan melalui
aplikasi AURA Mobile." (`EnsureStaffWebAccess`, web routes only; mobile API
tokens are not affected).

## What each status allows

| | Akan Datang | Aktif | Selesai |
|---|---|---|---|
| AURA Mobile login | yes (view only) | yes | no |
| Check-in / check-out | no | yes | no |
| Leave requests, early departure letter | yes | yes | no |
| Archive (soft delete) | no | no | yes |

Archived interns can be restored unchanged. Reporting and the Excel export
always show each intern for their registered internship period, whether or not
they are archived; absences follow the normal attendance rules.

## AURA Mobile sessions

AURA Mobile signs in with a separate access token per device. Apart from
signing out in the app, a session ends when:

- **the intern changes their own password in the app:** every other device is
  signed out; the phone used for the change stays signed in;
- **an administrator sets a new password in the intern form:** the intern is
  signed out on every device (for example a lost phone) and their push
  notification registrations are removed. The app registers for push again
  after the next sign-in. Saving the form without a new password changes
  nothing;
- **the intern is archived:** the intern is signed out on every device.
  Restoring the intern does not bring those sessions back.

A signed-out phone keeps its unsent offline attendance and sends it after the
intern signs in again, as long as the server still accepts it (captured within
the last five days).

**Limitation:** a completed intern cannot sign in again, so resetting the
password of a completed intern whose phone still holds unsent attendance means
that attendance can never be sent. Avoid resetting a completed intern's
password until five days after their end date. The same applies to archiving:
archive a completed intern only from five days after their end date. (This was
already true before sessions were ended on archiving: the server never accepts
attendance for an archived intern.)

## The stored `status` column

`interns.status` is a plain string column (no database constraint). The admin
intern form writes the date-derived status into it when an intern is created or
saved, so it is only a snapshot and goes stale as dates pass. **No decision
reads it**: access, attendance, leave, archiving, filters, dashboards and
Reporting all use the dates.

Rows created before the removal may still contain `inactive` (the old manual
deactivation). That value is ignored and is replaced by the date-derived status
the next time an administrator saves the intern. No migration or bulk update is
needed.

## Pre-deployment check (legacy `inactive` values)

Because `inactive` is now ignored, an intern who was previously deactivated
**regains access** (AURA Mobile login, check-in/out, leave and the early
departure letter) if today falls within their registered internship period.
Before deploying this change to an environment, review every affected intern
manually:

```sql
SELECT id, user_id, nim, start_date, end_date, deleted_at
FROM interns
WHERE status = 'inactive';
```

For each row, decide before the deployment:

- the internship really ended early: set the end date to the last day of the
  internship (the intern becomes Selesai and can then be archived);
- the deactivation was temporary and the intern should continue: no action;
- the intern is already archived (`deleted_at` set): no access is restored
  while archived; check the end date before any restore.

Do not run bulk updates; each record must be reviewed individually. Existing
mobile tokens are not revoked by this change (tracked separately).
