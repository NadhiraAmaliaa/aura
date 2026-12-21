# Education institutions (Institusi Pendidikan)

AURA registers every participant the same way: one master data page for
institutions, one for their study programs, and one participant form. Each
institution has a type (Jenis Institusi). Besides the built-in Perguruan
Tinggi and Sekolah, administrators can add their own types for other
participant categories (for example casual workers or a training body)
without code changes.

Internal names are unchanged: the `universities` and `study_programs` tables,
the `university_id` and `nim` columns, and the API keys (`university`,
`major`, `nim`, `institution_type`, ...). They hold every kind of institution.

## Institution types (Jenis Institusi)

| Jenis Institusi | Stored code | Identifier | Identifier rule | Study program |
| --- | --- | --- | --- | --- |
| Perguruan Tinggi (built in) | `perguruan_tinggi` | NIM | text, at most 50 characters | Program Studi, required |
| Sekolah (built in) | `sekolah` | NISN | exactly 10 digits, leading zeros kept | Jurusan, required |
| Made by an administrator | generated from the name | set by the administrator | text, at most 50 characters, leading zeros kept | "Prodi/Jurusan", required, or not used |

Only the identifier's name is set per type. A type either uses study programs
or not; the study program is then called Program Studi (Perguruan Tinggi),
Jurusan (Sekolah) or "Prodi/Jurusan" (any other type). There is no
administrator-set study program name.

Types live in the `institution_types` table; an institution keeps its type's
code in `universities.institution_type`. The `study_program_label` column only
holds the built-in names; for every other type it is empty, and a value found
there is ignored.

### Managing types

Institusi Pendidikan → **Kelola Jenis Institusi** opens the Jenis Institusi
page (no menu entry of its own; Institusi Pendidikan stays highlighted). A
type has a name (at most 100 characters, unique whatever its letter case), an
identifier name (at most 30 characters), "Menggunakan Program Studi/Jurusan"
and Aktif. The **+** next to Jenis Institusi in the Institusi Pendidikan dialog
adds a type inline and selects it.

- The code is generated from the name (at most 20 characters) and never
  changes, even when the type is renamed.
- Perguruan Tinggi and Sekolah are built in (badge Sistem): they can't be
  changed, deactivated or deleted. Their edit and delete buttons are disabled,
  with the reason as a tooltip and accessible label.
- "Menggunakan Program Studi/Jurusan" can't change once the type has
  participants (archived included) or study programs. The name and the
  identifier's name can still change.
- Deactivating a type only removes it from the choices for new institutions
  and the participant form's quick-create. Existing institutions, their
  participants, sign-in, attendance and reports keep working.
- A type can be deleted only while no institution uses it (participants and
  study programs always belong to an institution). The deletion locks the type
  and checks its use again in one transaction, and the model refuses it in any
  case, so no institution is ever left with a missing type.

## Wording

- **Several participants at once** say "Nomor Identitas": the Peserta Magang
  list (Data and Arsip), the Pengajuan Izin list, Reporting Absensi and the
  Excel export (header of column B), and their search fields. The participant
  list keeps its "Program Studi/Jurusan" column ("-" when the type has none).
- **One participant** is named by their institution's type: the participant
  form (once an institution is chosen) and details, the leave request details
  and letter, Surat Pulang Cepat, the Izin Datang Terlambat email to the Mentor
  and its dialog in Reporting. The study program row is Program Studi, Jurusan
  or "Prodi/Jurusan", and is left out for a type without study programs.
- Without a known institution (a legacy record, or an archived intern on the
  leave pages, see [intern-status-lifecycle.md](intern-status-lifecycle.md))
  the generic names are used: "Nomor Identitas" and "Program Studi/Jurusan".

## Master data

**Institusi Pendidikan** (menu "Institusi Pendidikan"):

- The type is required and chosen from the active types; a new institution
  starts without one. An institution keeps its type after the type is
  deactivated.
- The type can't change once any participant uses the institution, archived
  participants included, because their identifier depends on it. An
  institution with study programs can't move to a type without them.
- LLDikti is offered for Perguruan Tinggi only and stored empty otherwise.
- The listing has a Jenis Institusi column and filter. Names are unique across
  all types. Deleting is refused while the institution is used.

**Program Studi/Jurusan** (menu "Prodi/Jurusan"): each one belongs to an
institution whose type uses study programs, and its name is unique within that
institution. Jenjang stays free text; the hint suggests D-III or S1 for a
Perguruan Tinggi, SMK or MAK for a Sekolah, and no example for other types.

## Participants

There is one participant form, without a participant-type selector.
Institusi Pendidikan comes before the identifier, and the form follows the
selected institution's type:

- The identifier is called "Nomor Identitas" until an institution is chosen,
  then by its type.
- NISN at a Sekolah: exactly 10 digits. Every other identifier, NIM included:
  any text of at most 50 characters. Identifiers are stored as text, so
  leading zeros stay.
- The identifier is unique within the institution, archived participants
  included; the same identifier at another institution is another person. It
  is also the username.
- With study programs the study program is required and must belong to the
  institution. Without them the field is hidden and nothing is stored, even if
  a value is sent. Choosing another institution clears the study program;
  going back to the registered institution restores the registered one.
- The institution quick-create offers one row per active type. A refused
  quick-create shows its message.

## Outputs

- Reporting Absensi and the Excel export: only the header of column B changed,
  from "NIM/NISN" to "Nomor Identitas". Its position, its text format (leading
  zeros kept), the data and the other 22 columns are unchanged. Anything
  outside AURA that finds that column by its header text must be updated.
- Surat Pulang Cepat and the leave request letter name the identifier by the
  participant's type; Surat Pulang Cepat leaves out the study program row for
  a type without study programs. Layouts and file names are unchanged.

## AURA Mobile and the API

- Signing in is unchanged: institution + identifier (the `nim` field) +
  password, with the same answers and the same lockout, counted per
  institution + identifier ([login-lockout.md](login-lockout.md)). Only the
  field's name in the login validation messages is "Nomor Identitas".
- `user.intern` in the login and profile responses gains, after every earlier
  field, `identifier_label` (for example "NIM", "NISN" or "Nomor Pekerja"),
  `uses_study_program` and `study_program_label` (Program Studi, Jurusan,
  Prodi/Jurusan, or `null` when not used). `institution_type` stays the code;
  `major` is `null` for a type without study programs.
- The institution picker (`/api/v1/universities`) adds `identifier_label` to
  each institution; it still lists institutions with participants who may sign
  in, of every type.
- Older app versions ignore the new fields and keep working (sign-in,
  attendance, offline sync); they name the identifier "NIM/NISN" until the
  updated app is installed.

## Education data import

`php artisan data:import-education` imports the Perguruan Tinggi dataset
(`database/data/*.csv`); it has no schools or other types.

- Without `--fresh` it only adds missing institutions and study programs.
- `--fresh` is still refused while any intern exists, archived interns
  included. Otherwise it removes the Perguruan Tinggi institutions, their study
  programs and study programs without an institution, then imports. Every
  other type's institutions and study programs are kept.
- Dataset study programs are linked to Perguruan Tinggi institutions only.
- Names are unique across all types, so a dataset university with the same
  name as an existing institution of another type is not imported, and its
  study programs are kept without an institution.
- `EducationDataSeeder` (fresh installs) skips the import when any institution
  already exists; run the command without `--fresh` instead.

## Deployment

1. Before migrating, check the server's data (read only): every
   `universities.institution_type` is `perguruan_tinggi` or `sekolah`. Back up
   the database first.
2. Deploy the code with the newly built frontend assets.
3. Run the migrations (on the server: `php artisan migrate --force`).
   `2026_12_21_000001_create_institution_types_table` creates the
   `institution_types` table and inserts the two built-in types; it does not
   alter `universities`. (`2026_12_05_000001_add_institution_type_to_universities_table`
   comes first if the server does not have it yet.) The previous code ignores
   the new table.
4. Check Institusi Pendidikan → Kelola Jenis Institusi: the two built-in types
   are listed and existing institutions are unchanged.
5. Release the updated AURA Mobile app, then add the other types and their
   institutions.

Rolling back (`php artisan migrate:rollback --step=1`) drops only the
`institution_types` table, which is safe until administrators have made their
own types. Once institutions use such a type, fix forward instead: the
previous code does not know those types.
