**Project Overview**

- **Name**: PTPN Intern Attendance
- **Purpose**: Manage intern attendance, leave requests, non-working days, and attendance recap exports for reporting.
- **Stack**: Laravel (PHP) backend, JavaScript frontend, uses database migrations, factories, and exports.
- **Assumptions**: The repo contains models `Attendance`, `Intern`, `InternProgram`, `LeaveRequest`, `NonWorkingDay`, and `User`. Field names are inferred from typical attendance systems and migration filenames.

**Insight / High-level behavior**

- Interns belong to an `InternProgram` (cohort or batch).
- `Attendance` records daily presence/absence per intern, with timestamps and status. Recorded attendance cannot be modified manually through the admin or supervisor interface: the status comes from check-in (`present` / `late`) or, for dates without a record, from an approved leave (`sick` / `permission`).
- Reporting Absensi shows 17 columns on the web; the Excel export has 23 columns (A–W), adding No, Jam Bekerja, Jarak, Status Kedatangan, Status Kepulangan and Keterlambatan. On both, Keterangan follows Jenis Absen (Excel column J) and holds codes such as IDT (Izin Datang Terlambat); on the web the code opens a detail dialog, the Excel holds the code only. Dinas check-ins are never counted as late. Mood check-in/out is deferred and is not part of the report. Summary cards count only working days (attendance on holidays, collective leave days and weekends is listed but never late and never in a card); the chart's Izin and Tidak Hadir also count only working days, while its WFO, WFH and Dinas include actual attendance on non-working days (a period of only non-working days without attendance shows "Tidak ada aktivitas kehadiran" instead of an empty chart); card percentages are shares of the eligible working days (intern x day within the period and the internship), and the export keeps the participant's identifier as text (column B, headed "Nomor Identitas"). Reporting follows each intern's registered internship period regardless of archiving: every working day in the period follows the normal rules (Tidak Absen when there is no attendance or approved leave).
- Platform separation: the web application is for administrators and supervisors only (NIK login); interns use AURA Mobile through the API. Any non-staff web session, and the session of a deactivated staff account, is signed out by `EnsureStaffWebAccess`.
- Intern statuses (Akan Datang / Aktif / Selesai) come exclusively from the registered internship dates; there is no manual deactivation. See [intern-status-lifecycle.md](intern-status-lifecycle.md), including the pre-deployment check for legacy `inactive` values.
- Deployment security: the project root is never served over HTTP; only `public/` is (root `.htaccess` denies everything, `public/.htaccess` re-opens `public/`), and backup copies must not live inside Apache's document root. See [deployment-security.md](deployment-security.md).
- Lupa password: only active administrators can reset their web password by email (Mentors and interns ask an administrator), every staff account needs an email in User Management, and an email can belong to only one AURA account (optional for interns). See [admin-password-reset.md](admin-password-reset.md) for the flow and the SMTP, cache and session requirements.
- Login lockout: failed logins are counted per login identity (NIK on the web, institution + identifier in AURA Mobile) with cooldowns after every third failure and no permanent lockout. See [login-lockout.md](login-lockout.md).
- Master data in use: a Program Magang, Divisi, Institusi Pendidikan or Program Studi/Jurusan cannot be deleted while any intern uses it, archived interns included (deleting a program would delete their intern rows through the cascade; the others would clear the reference). The Peserta column still counts non-archived interns only; when archived interns also use the record, their number is shown under it (for example "0" with "5 diarsipkan"), which explains a disabled delete button. Divisi, Institusi Pendidikan and Program Studi/Jurusan can be deactivated instead.
- Education institutions: every participant has an institution, and every institution a type (Jenis Institusi). Besides the built-in Perguruan Tinggi (NIM, Program Studi) and Sekolah (10-digit NISN, Jurusan), administrators add their own types under Institusi Pendidikan → Kelola Jenis Institusi, each naming its identifier and either using study programs ("Prodi/Jurusan") or not. One participant form follows the selected institution's type; lists, Reporting and the Excel export say "Nomor Identitas". See [education-institutions.md](education-institutions.md) for the rules, the import behaviour and the deployment steps.
- `LeaveRequest` represents internship leave applications tied to interns and approved/handled by users.
- `NonWorkingDay` stores registered holidays affecting attendance calculations. Two types are supported: Hari Libur Nasional (`national_holiday`) and Cuti Bersama (`collective_leave`).
- `User` represents system users (admins, approvers) and may also represent interns if implemented that way.

**Inferred Tables & Key Fields**

- `intern_programs`
    - `id` (PK)
    - `name`
    - `start_date` / `end_date` (optional)
    - `created_at`, `updated_at`

- `interns`
    - `id` (PK)
    - `intern_program_id` (FK -> `intern_programs.id`)
    - `name`
    - `email`
    - `phone` (optional)
    - `started_at` (optional)
    - `status` (snapshot only; see [intern-status-lifecycle.md](intern-status-lifecycle.md))
    - `created_at`, `updated_at`

- `attendances`
    - `id` (PK)
    - `intern_id` (FK -> `interns.id`)
    - `date` (date of record)
      **Project Overview (scanned from repository)**

    - **Name**: PTPN Intern Attendance
    - **Purpose**: Manage intern attendance, leave requests, non-working days, and attendance recap exports for reporting.
    - **Stack**: Laravel (PHP) backend, JavaScript frontend.

    This document was updated by scanning the repository's models and migrations to reflect the exact table columns, enums, and relationships implemented in code.

    **Models & Tables (exact from code/migrations)**
    - `users`
        - `id` (PK)
        - `name` (string)
        - `email` (string, unique)
        - `email_verified_at` (timestamp, nullable)
        - `password` (string, hashed)
        - `remember_token` (string)
        - `role` (enum: `admin`, `intern`) — added by migration
        - `created_at`, `updated_at`

    - `intern_programs`
        - `id` (PK)
        - `name` (string)
        - `description` (text, nullable)
        - `created_at`, `updated_at`

    - `interns`
        - `id` (PK)
        - `intern_program_id` (FK -> `intern_programs.id`, cascade on delete)
        - `user_id` (FK -> `users.id`, cascade on delete)
        - `nim` (string)
        - `phone` (string)
        - `university` (string)
        - `major` (string)
        - `division` (string)
        - `start_date` (date)
        - `end_date` (date)
        - `status` (string, default `active`): a snapshot written on save; the effective status (`upcoming` / `active` / `completed`) is always derived from `start_date` / `end_date`, and a legacy `inactive` is ignored (see [intern-status-lifecycle.md](intern-status-lifecycle.md))
        - `created_at`, `updated_at`

    - `attendances`
        - `id` (PK)
        - `user_id` (FK -> `users.id`, cascade on delete)
        - `attendance_date` (date, indexed)
        - `check_in_time` (time, nullable)
        - `check_out_time` (time, nullable)
        - `check_in_latitude` (decimal 10,7, nullable)
        - `check_in_longitude` (decimal 10,7, nullable)
        - `check_out_latitude` (decimal 10,7, nullable)
        - `check_out_longitude` (decimal 10,7, nullable)
        - `status` (enum: `present`, `late`, `sick`, `permission`, `absent`) default `present`
        - `work_mode` (string(20), nullable) — added by later migration; allowed values enforced in model constants (`wfo`, `wfh`, `dinas`)
        - `notes` (text, nullable)
        - `created_at`, `updated_at`
        - Unique index: (`user_id`, `attendance_date`)

    - `leave_requests`
        - `id` (PK)
        - `user_id` (FK -> `users.id`, cascade on delete)
        - `request_number` (string, unique)
        - `type` (enum: `izin`, `sakit`)
        - `reason` (text)
        - `start_date` (date)
        - `end_date` (date)
        - `total_days` (unsigned integer)
        - `contact_phone` (string, nullable)
        - `address` (text, nullable)
        - `status` (enum: `pending`, `approved`, `rejected`) default `pending`
        - `admin_note` (text, nullable)
        - `approved_by` (FK -> `users.id`, nullable)
        - `approved_at` (timestamp, nullable)
        - `created_at`, `updated_at`

    - `non_working_days`
        - `id` (PK)
        - `date` (date, unique)
        - `name` (string)
        - `type` (supported: `national_holiday` = Hari Libur Nasional, `collective_leave` = Cuti Bersama; the column's enum constraint still permits the retired `company_holiday`, which the application no longer accepts)
        - `created_at`, `updated_at`

    **Relationships (from models & migrations)**
    - `users` 1---\* `attendances` (User hasMany Attendance via `user_id`)
    - `users` 1---\* `leave_requests` (User hasMany LeaveRequest via `user_id`)
    - `users` 1---1 `intern` (User hasOne Intern)
    - `intern_programs` 1---\* `interns` (InternProgram hasMany Intern)
    - `interns` \*---1 `users` (Intern belongsTo User via `user_id`)
    - `interns` \*---1 `intern_programs` (Intern belongsTo InternProgram via `intern_program_id`)
    - `leave_requests.approved_by` -> `users.id` (nullable FK to approver)

    Notes on constraints and behavior:
    - `attendances.user_id` uses `cascadeOnDelete()` in migration — deleting a user will delete attendances.
    - `interns` link both to `users` and `intern_programs` with cascade delete.
    - `leave_requests.approved_by` does not cascade (nullable) to avoid multiple cascade paths.

    **Mermaid ERD (exact schema)**

    ```mermaid
    erDiagram
        USERS ||--o{ ATTENDANCES : "has"
        USERS ||--o{ LEAVE_REQUESTS : "submits"
        USERS ||--o{ INTERNS : "owns"
        INTERNS }o--|| INTERN_PROGRAMS : "belongs_to"
        INTERNS ||--o{ ATTENDANCES : "(via user_id)"
        LEAVE_REQUESTS }o--|| USERS : "approved_by (nullable)"

        USERS : id PK
        USERS : name
        USERS : email UNIQUE
        USERS : role

        INTERN_PROGRAMS : id PK
        INTERN_PROGRAMS : name

        INTERNS : id PK
        INTERNS : intern_program_id FK
        INTERNS : user_id FK
        INTERNS : nim
        INTERNS : phone

        ATTENDANCES : id PK
        ATTENDANCES : user_id FK
        ATTENDANCES : attendance_date
        ATTENDANCES : check_in_time
        ATTENDANCES : check_out_time
        ATTENDANCES : status
        ATTENDANCES : work_mode
        ATTENDANCES : unique(user_id, attendance_date)

        LEAVE_REQUESTS : id PK
        LEAVE_REQUESTS : user_id FK
        LEAVE_REQUESTS : request_number UNIQUE
        LEAVE_REQUESTS : type
        LEAVE_REQUESTS : start_date
        LEAVE_REQUESTS : end_date
        LEAVE_REQUESTS : approved_by FK

        NON_WORKING_DAYS : id PK
        NON_WORKING_DAYS : date UNIQUE
        NON_WORKING_DAYS : type
    ```

    **Next steps**
    - I scanned models and migrations and updated this doc to match the code.
    - I can now regenerate the ERD as an image, add SQL create statements, or open a PR with this doc. Which would you like next?
