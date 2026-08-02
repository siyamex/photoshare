# app.photos.mv

Photo platform on plain PHP 8.2 — no framework. Chunked resumable uploads,
queued media processing via ImageMagick/ffmpeg, S3-compatible object storage,
JWT auth with Google SSO.

Phase 1 is complete and verified end-to-end: **upload → process → view**.

---

## Quick start

```bash
composer install
npm install

cp .env.example .env
php bin/console key:generate      # writes JWT_SECRET
php bin/console db:create
php bin/console migrate
php bin/console storage:link      # public/storage -> storage/public
php bin/console doctor            # verifies PHP, DB, binaries, storage

npm run build                     # builds public/assets/{css,js}

php bin/console user:create you@example.com 'a-long-password-1' photographer
php bin/console queue:work        # leave running in a second terminal
```

Then open `http://localhost/photoshare/public/login`.

**The queue worker is not optional.** Uploads land as `status=pending` and stay
that way — no thumbnails, no EXIF — until a worker processes them.

---

## Deploying with Docker

**Full walkthrough: [DEPLOY.md](DEPLOY.md)** — server, DNS, object storage,
HTTPS, backups.

Locally, without TLS:

```bash
cp .env.docker .env          # fill in every "CHANGE ME"
docker compose up -d --build
docker compose logs -f app
```

In production, add the overlay — it puts Caddy in front and gets a Let's
Encrypt certificate automatically:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

Then create the first account:

```bash
docker compose run --rm app console user:create you@example.com 'a-long-password-1' super_admin
```

**⚠️ Not yet built or run.** These files were written on a machine without
Docker. The shell and YAML are syntax-checked and the health endpoints are
tested, but the image itself has never been built — expect to fix something on
the first `docker build`. See "If the build fails" below.

### What runs

One image, three roles chosen by the command (`docker/entrypoint.sh`):

| Service | Command | Purpose |
|---|---|---|
| `app` | `web` | Apache + PHP. Owns migrations (`RUN_MIGRATIONS=true`) |
| `worker` | `worker` | `queue:work` — **not optional**; without it uploads sit at "Processing…" forever |
| `scheduler` | `scheduler` | Daily `maintenance:run`: chunk GC + 30-day trash purge |
| `db` | — | MariaDB 11 |

Scale processing with `docker compose up -d --scale worker=3` — the queue claim
is safe for several workers.

### Things that will bite you

- **Use `STORAGE_DRIVER=spaces`.** With `local`, uploads live in the container
  filesystem and vanish when it is replaced. Compose mounts a volume so it
  works on one host, but that does not survive moving hosts or scaling out.
  The entrypoint warns about this on every start.
- **`APP_URL` must match what browsers actually see.** Emailed links, the
  Google redirect URI and every share URL are built from it.
- **`APP_SECURE_COOKIES=true` behind HTTPS, `false` on plain HTTP.** Wrong
  either way and nobody can sign in.
- **`TRUSTED_PROXIES` must name your load balancer**, or the app sees the
  balancer's address as every client's and rate-limits everyone as one.
- **Exactly one container may run migrations.** `RUN_MIGRATIONS=true` is set on
  `app` only; two containers migrating at once will race.
- **`JWT_SECRET` is not just for tokens** — admin-panel secrets (Google,
  Spaces, SMTP) are encrypted with a key derived from it. Rotating it signs
  everyone out *and* requires re-entering those settings.

### Health endpoints

| Path | Meaning |
|---|---|
| `/healthz` | Liveness. Cheap, and deliberately does **not** touch the database — otherwise a brief DB blip makes the balancer kill healthy containers |
| `/readyz` | Readiness: database reachable, migrations applied, object storage writable. 503 when degraded |

Point the load balancer's health check at `/healthz` and its readiness gate at
`/readyz`.

### If the build fails

The one genuinely fragile step is ImageMagick. **Debian bookworm and Ubuntu
24.04 ship ImageMagick 6.9, which has no `magick` binary at all** — this app
requires 7 and deliberately refuses to fall back to `convert`. The runtime
stage therefore uses `php:8.3-apache-trixie`, and asserts at build time that
`magick` exists with the `heic`, `raw`, `jpeg`, `png`, `webp` and `tiff`
delegates. If that assertion fires, the base image is wrong: either move to a
distro with ImageMagick 7 or build it from source in that stage. The failure is
loud on purpose — a missing delegate would otherwise surface as broken uploads
much later.

Verify a running container:

```bash
docker compose exec app console doctor
```

## Console

| Command | Purpose |
|---|---|
| `doctor` | Verify PHP extensions, DB, `magick`/`ffmpeg`, storage writability, JWT secret |
| `migrate [--fresh]` | Run migrations; `--fresh` drops every table first |
| `migrate:rollback` / `migrate:status` | Roll back the last batch / show state |
| `key:generate` | Write `JWT_SECRET` into `.env` |
| `db:create` | Create the configured database |
| `user:create <email> <pw> [role]` | Provision an account |
| `queue:work [--queue=media] [--once]` | Process jobs |
| `queue:retry [id\|all]` | Requeue failed jobs |
| `storage:link` | Link `public/storage` → `storage/public` |
| `uploads:gc` | Expire abandoned chunked uploads (run from a scheduled task) |

---

## Architecture

```
public/index.php          front controller
  └─ App::handleHttp()    boots config, dispatches, renders errors, adds CSP

app/Core/                 Router, Request, Response, Database (PDO), Validator,
                          View, Config, Migrator, HttpException
app/Auth/                 Jwt, PasswordHasher, GoogleOAuth, AuthService, Audit
app/Http/Middleware/      Auth, OptionalAuth, Gate (RBAC), rate limiters
app/Http/Controllers/     Auth, Upload, Photo, Album, Page, Media
app/Models/               User, Photo, Album  (thin PDO repositories)
app/Services/             Storage (Local | Spaces), UploadService, MediaTypes,
                          ExifExtractor, ImageProcessor, VideoProcessor,
                          ProcessRunner
app/Queue/                Queue, Worker, Jobs/ProcessMedia
```

### Upload protocol

```
POST   /api/uploads                       -> { upload_id, chunk_size, total_chunks }
PUT    /api/uploads/{id}/chunks/{index}   -> idempotent, any order, retryable
GET    /api/uploads/{id}                  -> which chunks the server holds (resume)
POST   /api/uploads/{id}/complete         -> assemble, sniff, store, enqueue
DELETE /api/uploads/{id}                  -> abort and free chunks
```

Chunks buffer on local disk; only the assembled original goes to object
storage. Re-PUTting a chunk index is a no-op, so a dropped connection costs one
chunk rather than the whole file.

**De-duplication** is by SHA-256 per owner. Files ≤64 MB are hashed in the
browser so a re-upload is refused before any bytes move; larger files are hashed
server-side during assembly (WebCrypto has no incremental digest API, so hashing
a 2 GB file in the tab would exhaust it).

### Processing pipeline

`ProcessMedia` runs in a per-job temp directory that is always cleaned up:

1. Fetch the original from storage.
2. Reject decompression bombs (`MEDIA_MAX_MEGAPIXELS`, default 400 MP).
3. Extract EXIF — `ext-exif` for JPEG/TIFF, ImageMagick `identify` for HEIC/RAW/AVIF.
4. RAW/HEIC/JXL decode **once** into a high-quality JPEG, then build the whole
   ladder from that instead of re-running libraw per size.
5. Generate derivatives, upload each, record it.
6. Mark `ready`.

Derivative ladder (`config/media.php`):

| Name | Long edge | Formats | Notes |
|---|---|---|---|
| `thumb` | 400 | webp, jpeg | centre-cropped square, always generated |
| `small` | 800 | webp, jpeg | |
| `medium` | 1600 | webp, jpeg | |
| `large` | 2560 | avif, webp | AVIF only here — it encodes ~10× slower than WebP |

Sizes above the source resolution are skipped, so nothing is ever upscaled.
Video gets a poster frame (thumb + medium stills) plus a 720p H.264 `faststart`
preview.

---

## Security notes

These are deliberate and load-bearing — please don't "simplify" them away.

- **No shell.** `ProcessRunner` calls `proc_open()` with an **argv array**, so
  arguments never reach `cmd.exe`. A filename containing `& del /f /q C:\` is
  just a filename.
- **ImageMagick input is format-pinned** as `JPEG:file[0]`. Letting ImageMagick
  sniff the content is how most of its RCEs start (MVG/MSL/ephemeral/URL
  delegates); the `[0]` scene selector also caps a 900-page TIFF at one frame.
  Resource `-limit` flags cap memory/map/disk/threads.
- **`MAGICK_BIN` must point at `magick.exe`.** On Windows, `convert` resolves to
  `C:\Windows\system32\convert.exe` — the NTFS filesystem converter. Both
  `ProcessRunner::binary()` and `doctor` refuse that path explicitly.
- **Format decisions are server-side**, from magic bytes (`MediaTypes::sniff`).
  The client's filename and Content-Type are hints only.
- **Derivatives are `-strip`ped**, so GPS coordinates cannot leak through a
  public thumbnail. Originals keep their metadata and stay private.
- **Refresh tokens** are opaque, stored as SHA-256, and rotate on use. Reusing
  an already-rotated token revokes the whole family — that is a leak signal, not
  a retry.
- **Authorisation is re-read from the database every request**, so a suspension
  takes effect immediately rather than at token expiry.
- **Ownership violations return 404, not 403**, so a stranger cannot confirm
  that an id exists.
- **`storage/public/.htaccess`** disables PHP execution across the whole
  user-content tree.
- Every SQL statement is a prepared statement; the few identifier positions that
  cannot be parameterised go through a strict whitelist pattern.

---

## Environment notes for this box

The stack differs from the original spec in ways that shaped real decisions:

| Spec | Actual | Consequence |
|---|---|---|
| PHP 8.4+ | **8.2.12** | Code targets 8.2. No 8.3/8.4 syntax is used. |
| MySQL 8 | **MariaDB 10.4.32** | `JSON` is a `LONGTEXT` alias with no path indexing, so every filterable EXIF field is a real column. `exif_raw` keeps the full blob for display. |
| Redis | **not installed** | Queue and rate limiter use MariaDB. `config/queue.php` is the only place a Redis driver needs to be added. |
| — | MariaDB 10.4 has no `SKIP LOCKED` (10.6+) | `Worker::claim()` detects support and falls back to a compare-and-swap claim. Multiple workers are still safe. |

Binaries in use: ImageMagick 7.1.2-27 (libheif 1.23.1, libraw 0.22.1, libjxl
0.12.0) and ffmpeg 8.1. That combination covers every format in the spec —
CR2/CR3/NEF/ARW/DNG/ORF/RW2 read, HEIC read, AVIF read+write, JXL, TIFF.

### php.ini for large uploads

Chunks default to 8 MB, so PHP's own limits only need to clear one chunk:

```ini
upload_max_filesize = 16M
post_max_size = 16M
max_execution_time = 120
```

The 2 GB per-file ceiling is enforced by the app (`MAX_UPLOAD_BYTES`), not PHP.

### Switching to DigitalOcean Spaces

Set `STORAGE_DRIVER=spaces` and fill in the `DO_SPACES_*` values. Nothing else
changes — `StorageFactory` is the only thing that knows which driver is live,
and `doctor` round-trips a probe object to confirm credentials. With Spaces,
presigned URLs go straight to DigitalOcean and the `/media` route goes unused.

---

## Deliberate deviations from the spec

- **Dropzone.js was not used.** Its chunking sends its own protocol and would
  fight the resumable API above. `resources/js/uploader.js` implements
  drag-and-drop (including folders via `webkitGetAsEntry`), bounded concurrency,
  per-chunk retry with exponential backoff, resume, and cancel — against this
  API. HTMX was likewise unnecessary.
- **The grid is imperative, not Alpine-templated.** A 5,000-tile grid driven by
  Alpine's reactivity is unusably slow, so `PhotoGrid` owns the DOM and Alpine
  drives only the chrome.

## Sharing (Phase 2 — built)

Share links for albums and single photos, anonymous by design — the
unguessable token is the capability, optionally narrowed by a password and an
expiry. A share deliberately bypasses the subject's visibility: creating one is
the owner's explicit act of publishing.

```
POST   /api/shares            {type: album|photo, id, allow_download?, password?, expires_days?}
GET    /api/shares            list your links with view/download counts
DELETE /api/shares/{id}       revoke (soft — the audit trail keeps the row)

GET    /s/{token}             public gallery (grid + PhotoSwipe, no account needed)
POST   /s/{token}             password unlock → HMAC session cookie
GET    /s/{token}/dl/{photo}  original download, if the share allows it
```

Notes: the unlock cookie is bound to the password hash, so changing the
password invalidates old unlocks; a photo not covered by the share 404s even
with a valid token; expired links are 410, revoked links 404. UI: select one
photo → **Share** in the action bar; album cards each have a Share button.

## Client proofing (favourites on a share link)

Clients pick the photos they want, and the photographer sees the picks. No
account, no login — the whole point is that a client just opens a link.

```
GET  /s/{token}/favorites               this visitor's picks + everyone's tallies
POST /s/{token}/favorites/{photo}       toggle a pick
POST /s/{token}/who                     name yourself (optional)

GET  /api/shares/{id}/favorites         the owner's view: grouped by photo and by client
```

**Client side.** A heart on every tile, with a count once more than one person
has picked a photo. After the first pick the gallery asks for a name — purely
so a photographer can tell two people apart on the same link. **My picks**
filters the gallery to just their selection. Picks are optimistic: the heart
flips instantly and rolls back if the request fails.

**Photographer side.** The **Shared** tab shows a picks badge per link; opening
it lists photos **most-picked first**, who chose each one, and a per-client
breakdown. **Make an album from these** turns the whole selection into a new
album in one step.

**Identity.** Visitors get a random `shr_visitor` UUID in an httpOnly cookie.
This is *not* a security boundary — it only keeps one client's picks separate
from another's, and clearing cookies starts a fresh set. That is the honest
behaviour for something with no account behind it, and it is why the name is
self-declared and advisory.

Enforced: favourites can be turned off per share (`allow_favorites`, a checkbox
in the share modal); a photo outside the share 404s; a locked share must be
unlocked first; a revoked or expired share refuses picks; and one photographer
cannot read another's selections.

## Super admin panel (Phase 2 — built)

`/admin` — requires the `user.manage` permission (admin and super_admin roles).
Dashboard (users, storage, uploads today, media/queue health, top storage
users, recent logins), user management (create, suspend/reactivate, reset
password, role assignment, quota, deactivate), and the audit log viewer.

Authority is rank-based (`roles.level`): destructive actions never apply to
your own account and only ever downward — an admin cannot touch another admin
or a super admin. Role assignment additionally needs `role.assign`, which only
super_admin holds. Suspension and password reset revoke every live session
immediately.

```
GET    /api/admin/overview
GET    /api/admin/users?q=&role=&status=&page=
POST   /api/admin/users
PATCH  /api/admin/users/{id}            {status|role|quota_gb|name}
POST   /api/admin/users/{id}/reset-password
DELETE /api/admin/users/{id}            soft-deactivate; files kept for later purge
GET    /api/admin/audit?action=&user_id=&page=   (needs audit.view)
```

## Mobile

The library is responsive: a fixed bottom navigation bar replaces the sidebar
below `lg`, the header collapses to icons, grid rows shrink to ~3 tiles per
row on phones, and the upload panel sits above the bottom nav. The public
share page and admin panel (tables scroll horizontally) are responsive too.

## Runtime settings (Admin → Settings)

Google SSO, DigitalOcean Spaces and SMTP are configurable from the admin panel
(super admin only — `system.manage`). Values live in the `settings` table,
overlay `.env` at boot, and go live immediately — no restart. Secrets are
AES-256-GCM encrypted at rest with a key derived from `JWT_SECRET` (rotating
that secret means re-entering stored API keys) and are never returned to the
browser — only a "set / not set" flag. The Spaces card has a connection test
(writes/reads/deletes a probe object); the Mail card sends you a test email.
The Google card shows the exact redirect URI to paste into Google Console.

**Restart note:** the queue worker reads settings at boot — restart it after
changing storage settings.

## Email flows (need SMTP configured)

- **Forgot password** — link on the sign-in page; anti-enumeration (identical
  response either way); raw token only in the email, SHA-256 in the DB;
  single-use, 60-min expiry; a successful reset revokes every session.
- **Email verification** — with SMTP configured, new registrations start
  `pending` and must click the emailed link (signed action token, 24 h);
  without SMTP, accounts auto-activate so a fresh install still works.
- `POST /api/auth/forgot | reset | verify/resend`, `GET /verify-email`,
  `GET /reset-password`.

## Account settings (`/settings`)

Profile (name, bio, website), avatar upload (processed synchronously to a
256px WebP square), change password (requires current; other devices signed
out, this one re-issued), theme choice persisted server-side.

## Albums

Create from the Albums tab, or from the album picker while photos are selected.
Two ways to fill one:

- **From the library** — select photos in Photos (ctrl/⌘-click, or `X`), then
  **Add to album** in the selection bar. The picker also has *Create & add*.
- **From inside an album** — open it, then **＋ Add photos**. The picker shows
  everything not already in that album.

**⚙ Edit album** (on each card and in the album header) changes title,
description, visibility, album password, download/comment permissions, and can
delete the album — its photos always stay in the library.

- **By uploading into it** — open the album and use **↑ Upload here**, or just
  drag files onto the page while an album is open.

Note: the Albums tab deliberately hides the photo grid, so photo selection is
not possible there. Any "add photos" affordance must live in the Photos view or
inside an album, never on the Albums tab — an earlier build put it on the album
cards, where it could never be reached.

**Uploads must carry `album_id`.** `UploadQueue.add()` takes `{ albumId }`, and
`library.js` passes `this.albumFilter` so an upload started while viewing an
album joins it. The whole path exists server-side (`upload_sessions.album_id` →
an `album_photos` row on completion) — a build that omitted the frontend
argument silently dropped every upload into the library only, and the album
stayed empty.

## Selecting photos

Five ways in, so nobody has to know a modifier key:

| Method | How |
|---|---|
| **Select mode** | Press **☑ Select** (or `S`). Every plain click now selects. **Done**/`Esc` exits |
| **Drag a box** | Press and drag across the grid; dragging back off a tile de-selects it |
| **Checkbox** | Hover a tile and click the circle in its corner |
| **Long-press** | Touch and hold a photo (~450 ms) — enters select mode and grabs it, with a haptic tick |
| **Modifiers** | ctrl/⌘-click toggles, **shift-click extends a range**, ctrl/⌘-A selects all, `X` toggles the focused tile |

Once anything is selected every checkbox stays visible, so the mode is obvious.
With a selection you get **Add to album**, **Download** (ZIP), **Share** (single
photo), and **Move to recycle bin**.

Implementation notes: the grid distinguishes a drag from a click with an 8px
threshold and swallows the click that ends a drag or long-press
(`suppressClick`), otherwise finishing a drag would also open the lightbox.
Pointer listeners live on `window` so a drag that leaves the grid still
finishes cleanly, and they are removed in `destroy()`.

## View modes

The library header and every share page offer **Justified** (rows of varying
width, default), **Grid** (masonry columns), and **Large** (fewer, wider
masonry columns). The choice is remembered in `localStorage`. Share pages also
have a **Slideshow** button that advances the lightbox every 3.5 s and stops
when closed.

**Every mode preserves the photo's aspect ratio — nothing is ever cropped.**
A portrait stays portrait, a landscape stays landscape. Two rules keep it that
way, and both are easy to break by accident:

1. **Grid and Large use CSS `columns`, not a CSS grid.** Uniform square or 3:2
   tiles were tried first and rejected: they centre-crop every non-square
   photo, which reads to the eye as the image being zoomed in. Each tile gets
   `aspect-ratio` set from the photo's own dimensions, so columns don't reflow
   as images load.
2. **Never use the `thumb` rendition in an aspect-correct tile.** `thumb` is a
   400 px *centre-cropped square* (`'square' => true` in `config/media.php`) —
   the only derivative that is. Rendering it in a tile shaped to the photo's
   real aspect double-crops it. `grid.js` calls `aspectSource()`, which skips
   `thumb` entirely and only falls back to it when nothing else was generated
   (and then squares the tile so it still is not cropped).

**`small` is marked `'always' => true`.** Sizes larger than the source are
normally skipped, since the resize only ever shrinks. That left photos under
800 px with *nothing but the square crop*, so every aspect-correct tile had to
crop it again — which is exactly what "the photos look zoomed in" meant.
`small` is now generated regardless, at the source's own size when smaller.

After changing the derivative ladder, backfill existing photos:

```bash
php bin/console media:reprocess --missing-small   # only the gaps
php bin/console media:reprocess                   # everything
```

**Restart the queue worker after any config change.** It is a long-lived PHP
process that read `config/*.php` at boot; without a restart it happily
reprocesses everything using the old ladder and nothing appears to change.

## ZIP downloads

```
GET  /api/albums/{id}/download   whole album (owner)
POST /api/photos/download        an arbitrary selection (owner)
GET  /s/{token}/download-all     whole share (anonymous, honours allow_download)
```

Archives are assembled in `storage/tmp` and streamed, so memory stays flat;
the working directory is always removed, including on failure. Capped at 500
files / 8 GB per archive. Only `ready` photos are included — one still
processing has no original worth shipping. Entry names are stripped of path
separators and de-duplicated (`photo (1).jpg`), so no extractor can be tricked
into writing outside the target directory.

## Admin content moderation

**Admin → Content** has three views: **Photos** (every user's, with thumbnails,
owner, filter by filename/owner/recycle-bin state), **Albums**, and **Share
links**. Photos can be sent to the owner's recycle bin or purged permanently in
bulk; albums can be deleted (which also revokes their live share links); any
share link can be revoked.

The same rank rule as user management applies: an admin can only act on
strictly lower-ranked owners, so one admin cannot delete another admin's or a
super admin's work.

## Styling & icons

**Tailwind 4 is the only styling system** — there is no hand-written CSS left.
`resources/css/app.css` holds the theme (`@theme`), component classes
(`@layer components`) and the photo-grid classes (`@utility`). The grid classes
exist as named utilities rather than long class strings because `grid.js`
builds those tiles imperatively; a 5,000-tile grid through Alpine is unusably
slow. Only two genuinely dynamic values stay as custom properties:
`--tile-color` (each photo's dominant colour, set per tile) and `--grid-gap`.

**Icons are [Lucide](https://lucide.dev) (ISC), inlined as SVG.** No emoji —
they render differently on every platform and cannot be styled. No icon font,
no sprite sheet, no CDN (the CSP forbids one).

```bash
npm run build:icons    # regenerate after editing the ICONS list
```

`build-icons.mjs` extracts the ~65 icons the app uses from `lucide-static` into
two **committed** artifacts — `resources/icons/lucide.php` and
`resources/js/icons.js` — so `node_modules` is a build dependency only and the
running app never touches it. Add a name to `ICONS` in that script and re-run.

```php
<?= icon('camera') ?>                                  <!-- default h-4 w-4 -->
<?= icon('trash-2', 'h-5 w-5 text-red-600') ?>         <!-- Tailwind sizes/colours it -->
<?= icon('shield', 'h-4 w-4', 'Admin panel') ?>        <!-- accessible name -->
```

```js
import { icon } from './icons.js';
element.innerHTML = icon('check', 'h-3 w-3');
```

Icons inherit `currentColor`, so text utilities style them. Passing a `$label`
adds `role="img"` + `aria-label`; omitting it marks the icon `aria-hidden`,
which is what you want whenever adjacent text already names the control. An
unknown icon name renders a red `?` in debug mode and nothing in production.

**Colour.** Navigation and action icons are tinted by meaning — photos sky,
albums amber, favourites rose, videos violet, shared lagoon, places emerald,
downloads emerald, admin amber. Colour is always decoration: the active nav
item is also marked by its background and `aria-current`, so nothing depends
on colour perception alone.

**Always pass an explicit size, and stick to the standard scale.** An
arbitrary value (`h-[18px]`) silently failed to reach the compiled CSS once,
leaving every sidebar icon unsized and enormous. Two guards now exist in
`@layer base`: `svg { flex-shrink: 0 }` so icons never collapse in a flex row,
and `svg:not([class*="h-"]) { height: 1em; width: 1em }` so an unsized icon
degrades to text size instead of blowing up. Those are a safety net, not a
licence to omit sizes.

## Asset cache-busting

`asset('assets/js/app.js')` stamps the URL with the file's mtime, so a rebuild
changes the URL and the browser fetches the new bundle. `.htaccess` sends
`must-revalidate` for `.css`/`.js`. Without this, a cached bundle survives a
rebuild and fixes appear not to have landed — by far the most confusing
failure mode when iterating on the frontend. Always reference built assets
through `asset()`, never a bare path.

## Browser tests

```bash
npm run test:browser     # needs Chrome; override with CHROME_BIN
```

Drives real Chrome through puppeteer-core: signs in, clicks each view-mode
button, and **measures rendered pixels** — icon sizes, tile boxes, and the
image actually loaded into each tile. It mints its own share link, so it needs
no fixtures.

This exists because the PHP suites only prove the markup and CSS are correct.
They passed while the UI was visibly broken: icons were unsized because an
arbitrary Tailwind class never compiled, and tiles were loading the square
`thumb` crop. Only measuring the real layout caught either.

## Storage quotas

Defaults live in `config/storage.php`:

| Role | Default |
|---|---|
| photographer | 2 GB |
| customer | 2 GB |
| business | 50 GB |
| admin | 500 GB |
| super_admin | unlimited |

**These are live defaults, not snapshots.** A user row stores `storage_quota =
0` to mean "inherit this role's current default", so editing the config
changes every account that has never been given an explicit quota. Setting a
quota in Admin → Users writes a real number, which always wins; setting it back
to `0` returns the account to inheriting.

This was not always true — `User::create()` used to copy the config value into
the row at signup, so a "default" only ever applied to accounts created after
it changed. Migration `2026_08_02_000010` reset rows still holding an untouched
snapshot back to `0`, leaving customised quotas alone.

## Housekeeping & security

- `php bin/console maintenance:run` — chunk GC + 30-day trash purge; schedule
  it daily (Task Scheduler / cron). `TRASH_RETENTION_DAYS` overrides the 30.
- **CSRF**: double-submit token (`XSRF-TOKEN` cookie ↔ `X-XSRF-TOKEN` header)
  on every cookie-authed mutation; `Authorization: Bearer` requests are exempt.
  Failures are 403 (not 419 — Apache/mod_php turns unknown codes into 500).
- All DB expiry comparisons parse timestamps as UTC via `utc_time()` —
  timestamps are written with `gmdate()` and bare `strtotime()` would read
  them in local time (UTC+5 here), shifting every expiry by five hours.
- **Validator `min`/`max` follow the declared type, not the content.** A field
  declared `string` is always measured by length: `"1234"` is a four-character
  password, not the number 1234. Getting this wrong rejected every all-digit
  password with "Must not be greater than 191", and capped `id` fields by value
  so albums with an id above 64 could not be shared. Covered by regression
  tests in `tests/Unit/ValidatorTest.php`.
- **Share-link unlock has its own rate-limit bucket** (`share`, 30 per 5 min),
  separate from `auth`. Sharing the login bucket meant several guests behind
  one NAT locked each other out of a gallery *and* out of signing in.
- **`Database::run()` reconnects once on a dropped connection** (2006/2013,
  "server has gone away"). The queue worker is a long-lived process and MySQL
  closes idle links after `wait_timeout` (8 h here) — without this, the worker
  dies overnight. It never retries inside a transaction, because the server
  discards the whole transaction when the link drops and replaying one
  statement would commit a fragment of it. `Worker::run()` additionally backs
  off (5s→60s) if the database is genuinely down, instead of exiting.

## Running the worker for real

`php bin/console queue:work` in a terminal dies with the terminal — and its
connection can still be cut by a database restart. For anything beyond a demo,
register it as a service (NSSM) or a Task Scheduler job set to *restart on
failure*, alongside a daily `php bin/console maintenance:run`.

## Not built yet

comments/likes · AI tag search · map/places view · notifications UI ·
2FA/passkeys · magic links · PWA/offline · Dhivehi translation ·
bulk ZIP export · virus scanning · people/face grouping

---

## Tests

`tests/` holds PHPUnit unit tests for the pure logic (`vendor/bin/phpunit`).

The end-to-end verification was driven over real HTTP against Apache — login,
rejection of `.php` uploads, single- and multi-chunk uploads (15 chunks), resume
status, duplicate short-circuit, JPEG/PNG/TIFF/JXL/MP4 processing, EXIF+GPS
extraction, derivative generation, metadata stripping, albums with slug
collision handling, favourites, fulltext search, signed downloads with signature
tampering refused, trash/restore, RBAC, security headers, and keyset pagination.
