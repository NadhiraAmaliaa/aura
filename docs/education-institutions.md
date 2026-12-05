# Education institutions (Institusi Pendidikan)

AURA registers university interns (Perguruan Tinggi) and school students, for
example SMK and MAK students on PKL (Sekolah), in the same way: one master data
page for institutions, one for their study programs or majors, and one
participant form. Only the institution type tells them apart.

Internal names are unchanged: the `universities` and `study_programs` tables,
the `university_id` and `nim` columns, and the API keys (`university`,
`major`, `nim`, ...). They hold both kinds of institution.

## Institution types and wording

| Jenis Institusi | Stored value       | Identifier | Study program | LLDikti  |
| --------------- | ------------------ | ---------- | ------------- | -------- |
| Perguruan Tinggi | `perguruan_tinggi` | NIM        | Program Studi | optional |
| Sekolah          | `sekolah`          | NISN       | Jurusan       | none     |

- Pages and outputs that mix both kinds say "Institusi Pendidikan",
  "NIM/NISN" and "Program Studi/Jurusan" (menus, listings, archive, Reporting,
  the Excel export, search labels).
- Pages about one participant use that participant's words: NIM and Program
  Studi, or NISN and Jurusan (participant and leave request details, the
  participant form once an institution is chosen, the letters). Where the type
  is unknown (a legacy record without an institution, or an archived intern on
  the leave pages, see [intern-status-lifecycle.md](intern-status-lifecycle.md))
  both names are shown.

## Master data

**Institusi Pendidikan** (`universities.institution_type`, menu "Institusi
Pendidikan"):

- The type is required. A new institution starts without one, so the
  administrator always chooses. Institutions that existed before this change
  are Perguruan Tinggi.
- LLDikti is offered for Perguruan Tinggi only and is stored empty for a
  Sekolah.
- The type can't change once any intern uses the institution, archived interns
  included, because their identifier depends on it. The field is shown
  disabled; the name, LLDikti and Aktif can still be edited. Study programs
  alone do not lock it.
- The listing has a Jenis Institusi column and filter. Names are unique across
  both types. Deleting is refused while the institution is used, as before.

**Program Studi/Jurusan** (menu "Prodi/Jurusan"): each one belongs to an
institution and its name is unique within that institution. Jenjang stays free
text; the hint suggests D-III or S1 for a Perguruan Tinggi and SMK or MAK for a
Sekolah.

For the initial rollout and UAT, administrators manage institutions and study
programs on these pages.

## Participants

There is one participant form, without a participant-type selector.
Institusi Pendidikan comes before the identifier, and the form follows the
selected institution:

- **NIM** (Perguruan Tinggi): required, at most 50 characters, any characters
  (for example `21/473857/PA/20504`), as before.
- **NISN** (Sekolah): required, exactly 10 digits, stored as text so leading
  zeros stay (`0012345678`).
- The identifier is unique within the institution, archived interns included;
  the same identifier at another institution is another person.
- The username is the identifier (NIM or NISN).
- The study program must belong to the selected institution. Choosing another
  institution clears the study program; going back to the participant's
  registered institution restores the registered one.

Quick-create from the form:

- A missing institution is added with one of two rows, `Tambah "X" sebagai
  Perguruan Tinggi` or `Tambah "X" sebagai Sekolah`; the type is required.
- A missing study program or major is added under the selected institution and
  must be unique there (an inactive duplicate, which is not suggested, is
  refused too).
- A refused quick-create (institution, study program or Divisi) shows its
  message in the browser's alert. These three endpoints answer validation
  errors with JSON `422`; every other web response, and the API, keep their
  error handling.

## Outputs

- Reporting Absensi and the Excel export follow each participant's identifier
  as registered. In the export only the header of column B changes, from
  "NIM" to "NIM/NISN": the position, the text format (leading zeros kept), the
  data and the other 21 columns are unchanged. Anything outside AURA that finds
  that column by its header text "NIM" must be updated.
- Surat Pulang Cepat: "NIM"/"NISN", "Institusi Pendidikan" (was
  "Universitas") and "Program Studi"/"Jurusan" for the participant. The leave
  request letter labels the identifier the same way. Layouts and file names are
  unchanged.

## AURA Mobile

- Signing in is unchanged: institution + identifier (the `nim` field) +
  password, with the same answers and the same lockout, counted per
  institution + NIM/NISN ([login-lockout.md](login-lockout.md)). A NISN must be
  typed with its leading zeros.
- `user.intern.institution_type` (`perguruan_tinggi`, `sekolah` or `null`) is
  added to the login and profile responses. All other fields are unchanged.
- The field names in the login validation messages read "institusi pendidikan"
  and "NIM/NISN". The institution picker (`/api/v1/universities`) is unchanged
  and lists schools with eligible participants as well.
- The app's own texts (for example the "NIM" login placeholder) are updated in
  a separate app release.

## Education data import

`php artisan data:import-education` imports the Perguruan Tinggi dataset
(`database/data/*.csv`); it has no schools.

- Without `--fresh` it only adds missing institutions and study programs.
- `--fresh` is still refused while any intern exists, archived interns
  included. Otherwise it removes the Perguruan Tinggi institutions, their study
  programs and study programs without an institution (as before), then imports.
  Schools and their majors are kept.
- Dataset study programs are linked to Perguruan Tinggi institutions only.
- Names are unique across both types, so a dataset university with the same
  name as an existing school is not imported, and its study programs are kept
  without an institution. The school is never changed.
- `EducationDataSeeder` (fresh installs) skips the import when any institution
  already exists, schools included; run the command without `--fresh` instead.

## Deployment

1. Deploy the code with the newly built frontend assets.
2. Run the one new migration on the application's database (on the server:
   `php artisan migrate --force`). It adds a column only:

   ```sql
   alter table "universities" add "institution_type" nvarchar(20) not null default 'perguruan_tinggi';
   ```

   SQL Server fills the existing rows with `perguruan_tinggi`. The previous
   code ignores the column, so the migration can run before or together with
   the code. Until it has run, the new code fails wherever it reads or writes
   the type, for example saving an institution, the Program Studi/Jurusan
   pages and the institution search in the participant form.
3. Before UAT, check that every institution that is a school has the type
   Sekolah (all existing institutions start as Perguruan Tinggi), and set it
   before registering its students.

Rolling back (`php artisan migrate:rollback --step=1`) drops the column and with
it every institution's type.
