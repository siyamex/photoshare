# Deploying app.photos.mv

A single Docker host running the compose stack. That is the right shape for
this app: the queue is database-backed, sessions are stateless JWTs, and
uploads go to object storage — so there is nothing to gain from Kubernetes
until you are running several machines.

**Recommended:** DigitalOcean, because Spaces (object storage) is already
integrated and the Droplet, database and bucket sit in one region with no
egress charges between them. Everything below works on any provider; only the
console steps differ.

---

## Before you start

| What | Why |
|---|---|
| A domain pointing at the server | Let's Encrypt validates over HTTP; DNS must resolve **before** the first start |
| Object storage bucket + keys | Container filesystems are ephemeral. `STORAGE_DRIVER=local` loses every upload on redeploy |
| An SMTP sender | Without it, password reset silently does nothing and signups skip verification |

Sizing: media processing is CPU-bound (ImageMagick and ffmpeg), so cores matter
more than RAM. **2 vCPU / 4 GB** is a sensible start and handles a single
photographer comfortably. Add `--scale worker=N` before adding servers.

---

## 1. Object storage

DigitalOcean → **Spaces** → Create a bucket.

- Region: `sgp1` (Singapore) is the closest to the Maldives.
- File listing: **Restricted**. The app hands out presigned URLs for originals
  and marks only derivatives public-read; a listable bucket would expose keys.
- Enable the **CDN** and note the edge hostname — derivatives are immutable and
  cache indefinitely, so this is close to free performance.

Then **API → Spaces Keys → Generate**. Copy both halves; the secret is shown
once.

## 2. The server

DigitalOcean → **Droplets** → Create, choosing the **Docker** marketplace
image (Docker and compose preinstalled).

Point DNS at it and wait for it to resolve — `dig +short app.photos.mv` should
return the droplet's address before you continue.

```bash
ssh root@YOUR_SERVER_IP

# A firewall that allows only SSH and HTTP(S). The database is never published
# to the host, so it is unreachable from outside regardless.
ufw allow OpenSSH && ufw allow 80 && ufw allow 443 && ufw --force enable

# Do not run the app as root.
adduser --disabled-password --gecos "" photosmv
usermod -aG docker photosmv
```

## 3. The application

```bash
su - photosmv
git clone <your-repo> app && cd app     # or scp the directory up

cp .env.docker .env
```

Edit `.env`. The values that must be right:

```ini
APP_URL=https://app.photos.mv      # exactly as browsers see it, no trailing slash
APP_DOMAIN=app.photos.mv           # what Caddy requests a certificate for
ACME_EMAIL=you@example.com
APP_SECURE_COOKIES=true            # true because we terminate TLS

JWT_SECRET=                        # openssl rand -base64 48
DB_PASSWORD=                       # openssl rand -base64 24
DB_ROOT_PASSWORD=                  # openssl rand -base64 24

STORAGE_DRIVER=spaces
DO_SPACES_KEY=...
DO_SPACES_SECRET=...
DO_SPACES_BUCKET=...
DO_SPACES_REGION=sgp1
DO_SPACES_ENDPOINT=https://sgp1.digitaloceanspaces.com
DO_SPACES_CDN_URL=https://your-bucket.sgp1.cdn.digitaloceanspaces.com
```

```bash
chmod 600 .env      # it holds every secret you have
```

## 4. Start it

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
docker compose logs -f
```

The first build takes a few minutes. Watch for `media stack OK: ImageMagick
7.x` — that assertion is the one most likely to fail on a different base image.

Then create your account:

```bash
docker compose run --rm app console user:create you@photos.mv 'a-long-password-1' super_admin
docker compose exec app console doctor
```

Open `https://app.photos.mv` and sign in. Finish the setup in **Admin →
Settings**: SMTP, and Google sign-in if you want it.

---

## Verifying it actually works

```bash
curl -fsS https://app.photos.mv/healthz     # {"status":"ok",...}
curl -fsS https://app.photos.mv/readyz      # database, migrations, storage
```

Then upload a photo through the UI and watch it process:

```bash
docker compose logs -f worker
```

If a photo stays at "Processing…", **the worker is the first thing to check** —
that is what generates every thumbnail.

---

## Operating it

```bash
# Deploy a new version
git pull && docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build

# More processing power (no extra servers needed)
docker compose up -d --scale worker=3

# Logs
docker compose logs -f app worker

# Anything from the console
docker compose exec app console migrate:status
docker compose exec app console media:reprocess --missing-small
```

### Backups

The database holds everything except the image files, and it is small. Back it
up nightly:

```bash
docker compose exec -T db mariadb-dump -u root -p"$DB_ROOT_PASSWORD" \
    --single-transaction --quick photoshare | gzip > backup-$(date +%F).sql.gz
```

Put that in the host's crontab and copy the result off the machine — a backup
on the same droplet does not survive losing the droplet. The photos themselves
live in Spaces; enable versioning there.

**Test a restore before you need one.** An untested backup is a guess.

---

## Choices worth understanding

**Managed database instead of the bundled one.** The compose file runs MariaDB
as a container, which is fine to start. A managed database gets you automated
backups, point-in-time restore and upgrades. To switch: point `DB_HOST` at it,
drop the `db` service, and remove `depends_on`.

**Where the load falls.** Uploads are chunked, so PHP only ever holds 8 MB at a
time and web memory stays flat. Everything expensive — decoding RAW, resizing,
transcoding video — happens in the worker. If the site feels slow while photos
import, add workers, not web capacity.

**HTTPS is not optional here.** `APP_SECURE_COOKIES=true` marks auth cookies
`Secure`, so browsers refuse to send them over HTTP and nobody can sign in.
That is the intended behaviour, not a bug to work around.

---

## If something goes wrong

| Symptom | Cause |
|---|---|
| Certificate never issues | DNS not resolving to this host yet, or 80/443 blocked. Caddy's log says which |
| Signed in, immediately signed out | `APP_SECURE_COOKIES=true` on plain HTTP, or `APP_URL` does not match the address in the browser |
| Photos stuck "Processing…" | Worker down — `docker compose logs worker`. Also restart it after any config change; it reads config once at boot |
| Uploads vanish after redeploy | `STORAGE_DRIVER=local`. Switch to `spaces` |
| Everyone rate-limited at once | `TRUSTED_PROXIES` does not include the proxy, so every request looks like it comes from one address |
| `magick: not found` during build | The base image shipped ImageMagick 6. See the Dockerfile note |

---

## Other platforms

**DigitalOcean App Platform / Render / Fly.io** — managed, git-push deploys, no
server to patch. They do not run compose, so you define the web service and the
worker as separate components sharing the image and environment. `STORAGE_DRIVER=spaces`
is mandatory there: the filesystem is always ephemeral. Costs more than a
droplet and gives you less control over the build.

**AWS / GCP** — the same container on ECS Fargate or Cloud Run, with RDS/Cloud
SQL and S3/GCS. The app speaks the S3 API already, so `SpacesStorage` works
against S3 by changing the endpoint. Worth it if you are already on that cloud;
otherwise it is a lot of moving parts for one photo site.

**Kubernetes** — not until one machine genuinely is not enough. The app is
ready for it (stateless web, shared queue, external storage), but the operational
cost is real and buys nothing at this size.
