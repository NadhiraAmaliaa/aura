# Login lockout

Failed logins are counted per login identity, on the web (administrators and
Mentors, by NIK) and in AURA Mobile (interns, by institution + identifier: the
NIM, NISN or other Nomor Identitas their institution type uses), whatever
network or device is used (`App\Support\LoginLockout`).

| Failed attempts | Web cooldown | AURA Mobile cooldown |
| --------------- | ------------ | -------------------- |
| 3               | 1 minute     | 30 seconds           |
| 6               | 5 minutes    | 5 minutes            |
| 9, 12, 15, ...  | 15 minutes   | 15 minutes           |

- After each cooldown three more attempts are allowed and the count carries
  on. There is no permanent lockout.
- During a cooldown every attempt is refused, even with the right password,
  without being counted; it never restarts or extends the cooldown.
- The count is forgotten 24 hours after the last failed attempt, and cleared
  by a successful login, by an administrator setting a new password (User
  Management for staff, the intern form for interns) and by a successful
  "Lupa password?" reset. Editing an account without a new password does not
  clear it.
- Only wrong credentials count. An unknown or ineligible identity (unknown
  NIK, inactive or non-staff account on the web; unknown institution + identifier
  in AURA Mobile) is refused and counted exactly like a wrong password, so the
  answers never reveal which accounts exist. Invalid input is not counted.
- In AURA Mobile, the right password of a completed or archived intern gets
  "Masa magang Anda telah berakhir." (`403`, no token) without being counted;
  a wrong password is counted like any other. A running cooldown is still
  enforced before the password is checked.

## Messages

- Wrong credentials: "NIK atau password yang Anda masukkan salah." (web) and
  "Informasi login yang Anda masukkan tidak sesuai. Silakan periksa kembali."
  (AURA Mobile).
- Cooldown: "Terlalu banyak percobaan login yang gagal. Silakan coba lagi dalam
  2 menit." with the actual time left (seconds under a minute, otherwise whole
  minutes rounded up).
- From the sixth failed attempt on, every message adds how to recover a
  password: "Jika lupa password, Admin dapat menggunakan fitur Lupa password,
  sedangkan Mentor dapat menghubungi Admin." (web, the same for every user) and
  "Jika lupa password, silakan hubungi Admin." (AURA Mobile).

The login pages and the app are unchanged: the button stays usable and the
message appears where login errors already appear. The API keeps its format
(`422` with `message` and `errors.nim`). The existing per-IP limit on the
mobile login route (10 requests per minute) is unchanged.

## Requirements and limitations

- The state lives in the default cache store, which must persist across
  requests (`CACHE_STORE=database` or `file`); clearing the cache lifts all
  lockouts.
- Because the count follows the identity, someone who knows a NIK or an
  institution + identifier can keep that login in cooldown (at most 15 minutes at a
  time). An administrator can lift it by setting a new password; an
  administrator can also use "Lupa password?".
- The web login has no per-IP limit; the per-identity count is the protection
  against password guessing (at most three attempts per 15 minutes once the
  cooldowns reach 15 minutes).
