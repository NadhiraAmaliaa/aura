# Deployment security: keeping the project root off the web

AURA must be served from its `public/` folder only. Everything else in the
project (`.env`, `storage/`, `vendor/`, source code, `composer.*`, ...) must
never be reachable over HTTP.

The dummy server (Windows, XAMPP Apache) serves the app from a sub-folder of
Apache's document root, `C:\xampp\htdocs\aura`, under
`http://<host>:8080/aura/public/`. Because the **project root itself is inside
the document root**, Apache will happily serve any file in it unless told
otherwise. With the stock XAMPP settings (`AllowOverride All`,
`Require all granted`, `Options Indexes`) a request such as
`/aura/.env`, `/aura/storage/logs/laravel.log` or
`/aura/storage/app/firebase/<key>.json` is answered with the file, and
`/aura/`, `/aura/storage/` and the upload folders are browsable.

## What protects the deployment

Two `.htaccess` files, both tracked in this repository:

| File                | Effect                                                                                                                                             |
| ------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `.htaccess` (root)  | `Require all denied` and `Options -Indexes`: nothing under the project root is served.                                                              |
| `public/.htaccess`  | `Require all granted` re-opens `public/` only, keeps directory listings off, denies dot-files (e.g. `.env.bak`), then the usual Laravel rewrites. |

The deployment URL does not change (`/aura/public/` keeps working), and no
application code, route, UI or API contract is involved.

Both files are deliberately **not** wrapped in `<IfModule>`: if the directives
cannot be applied, Apache answers `500` instead of silently serving the files,
so a broken protection is noticed immediately (see "Requirements").

### Requirements

- Apache 2.4 with `AllowOverride` allowing at least `AuthConfig`, `Options` and
  `FileInfo` for the folder (stock XAMPP: `AllowOverride All`). With a stricter
  setting every request under `/aura/` fails with `500` and the error log says
  `Require not allowed here`. Roll back (below) and ask IT to adjust
  `httpd.conf`.
- These files only work with Apache. IIS and nginx ignore `.htaccess`; there the
  site's document root must point at `public/` (see "Long-term setup").

## Applying and checking it

Operator steps (Indonesian, copy-paste commands) are in
`PANDUAN-PROTEKSI-HTACCESS-aura.txt` next to the deployment packages. In short:

1. Copy the two files to `aura\.htaccess` and `aura\public\.htaccess`. Apache
   reads `.htaccess` on every request; no restart is needed.
2. **Move backup copies out of `htdocs`.** `aura_old_*`, `aura_failed_*` and any
   ZIP/backup inside `C:\xampp\htdocs` keep their own `.env`, uploads and
   Firebase key, and the old copies do not have these files. If a copy has to
   stay, put the root `.htaccess` into it as well (it then answers `403` for
   everything, which is what a backup should do).
3. Check, with status codes only (never open or save the response of a secret):

   | Request                                   | Expected |
   | ----------------------------------------- | -------- |
   | `/aura/public/`, `/aura/public/login`     | 200      |
   | `/aura/public/api/v1/universities`        | 200      |
   | `/aura/.env`                              | 403      |
   | `/aura/storage/logs/laravel.log`          | 403      |
   | `/aura/storage/app/firebase/` (any file)  | 403      |
   | `/aura/`, `/aura/storage/`, `/aura/vendor/` | 403    |
   | `/aura/public/storage/` (listing)         | 403      |
   | `/aura_old_*/.env`                        | 403 or 404 |

   Then log in on the web, log in from AURA Mobile, and open an avatar and a
   leave attachment.

### Rolling back

Restore the previous `public\.htaccess` and delete the root `.htaccess`. Note
that this re-exposes the project root.

## How it was verified

Against an isolated Apache 2.4 (the local XAMPP binary, loopback port, stock
XAMPP directory settings, dummy data only), comparing the previous and the new
files on identical trees:

- Before: every sensitive path returned `200` (`.env`, logs, Firebase key file,
  `composer.lock`, source, SQLite file, uploads) and `/aura/`, `/aura/storage/`
  and the upload folders were browsable.
- After: all of them return `403`, including case variants (`/AURA/.ENV`),
  trailing dot/space, `..` and encoded traversal, a traversal through the
  `public/storage` junction, other HTTP methods and the 8.3 short name of
  `storage`. Dot-files such as `public/.env.bak` also return `403`.
- Unchanged and working: pages, pretty URLs, trailing-slash redirects, `POST`
  forms, the API with a `Bearer` header (`Authorization` is forwarded), the
  `X-XSRF-TOKEN` header, built assets, images, `robots.txt`,
  `/.well-known/acme-challenge/*` (for a future certificate), and uploaded files
  through the `public/storage` junction.
- The real application (copied to a scratch folder with a throwaway `.env` and
  SQLite database) passed 42 end-to-end checks through that Apache: web login
  with CSRF and session, dashboard and list pages, Excel export, API login and
  Sanctum token, avatar and leave-evidence upload and download, approved leave
  PDF (web and API), early-leave letter PDF, logout, and every built asset the
  pages reference.
- Windows line endings (CRLF) in either file behave identically.

## Limitations

- The dot-file rule matches **file names**; a file inside a dot-*folder* under
  `public/` (for example `public/.git/config`) is not covered. No such folder
  exists in a deployment package, and a real `.git` at the project root is
  covered by the root rule.
- Uploaded files are still public by design: `public/storage/avatars/...` and
  `public/storage/leave-evidence/...` are reachable by anyone who has the
  (random, 40-character) file name. The protection above removes the ability to
  *list* them, not the public URL itself. Serving the leave evidence through an
  authorised route is a separate, deferred item.
- The `Require all granted` in `public/.htaccess` replaces any access
  restriction that someone configured on the same directory in `httpd.conf`
  (for example an IP allow-list on `htdocs`) because `AuthMerging` is off by
  default. Restrictions written as `<Location>` blocks are not affected.
- Nothing here hardens the rest of the Windows/XAMPP host (version banners,
  `phpinfo.php` and other demo pages in `htdocs`, open ports, HTTPS, database
  exposure). Those are server and network matters.

## Long-term setup (recommended to IT)

Point Apache (or the production web server) at `public/` only and keep the
project outside any served directory, for example:

```apache
Alias /aura/public "C:/apps/aura/public"
<Directory "C:/apps/aura/public">
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
```

(`RewriteBase /aura/public` may be needed in `public/.htaccess` for this form.)
The URL stays the same and the root `.htaccess` becomes a second line of
defence rather than the only one. On the production server (IIS, nginx or
Apache) the document root must be `public/`; this file does not apply to IIS and
nginx.

## If the files may already have been downloaded

The exposure existed on the dummy server before this change. If the access log
shows requests for `.env`, `laravel.log`, `firebase` or `aura_old` from outside
the team, treat the corresponding secrets as exposed: database login, SMTP
password, Firebase service-account key (create a new key and delete the old
one), and `APP_KEY` (rotating it only signs everyone out; nothing in AURA uses
encrypted values). Rotation and log review are for the company's IT team.
