# Installing app.photos.mv on a VPS

A complete walkthrough for a fresh Ubuntu 22.04/24.04 or Debian 12/13 server.
Copy-paste as you go; every command is meant to be run in order.

**Why Docker and not a plain LAMP install:** this app needs ImageMagick **7**
for HEIC and camera RAW. Ubuntu 24.04 and Debian 12 still ship ImageMagick
6.9, which has no `magick` binary at all, so a native install means compiling
ImageMagick from source and maintaining it yourself. The container solves that
once. If you genuinely want a native install, see the last section.

---

## What you need first

| | |
|---|---|
| **VPS** | 2 vCPU / 4 GB RAM / 40 GB disk minimum. Processing is CPU-bound (ImageMagick, ffmpeg), so cores matter more than RAM |
| **Domain** | e.g. `app.photos.mv`, with DNS you can edit |
| **Object storage** | DigitalOcean Spaces, or any S3-compatible bucket |
| **SMTP** | Any sender. Without it, password reset silently does nothing |

Object storage is not optional in the way it feels optional. Containers are
replaced on every deploy, and anything written inside one goes with it.

---

## 1. Point your domain at the server

Do this **first** — Let's Encrypt validates over HTTP, and the certificate
request fails if DNS has not propagated yet.

Create an **A record**: `app` → `YOUR_SERVER_IP`

Confirm it from your own machine before continuing:

```bash
dig +short app.photos.mv     # must print your server's IP
```

---

## 2. Prepare the server

SSH in as root:

```bash
ssh root@YOUR_SERVER_IP
```

### Update and install Docker

```bash
apt-get update && apt-get upgrade -y

# Docker's official repository — the version in Ubuntu's own repo lags badly.
apt-get install -y ca-certificates curl gnupg git
install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg \
  | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
chmod a+r /etc/apt/keyrings/docker.gpg

echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] \
https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" \
  > /etc/apt/sources.list.d/docker.list

apt-get update
apt-get install -y docker-ce docker-ce-cli containerd.io \
                   docker-buildx-plugin docker-compose-plugin

docker --version && docker compose version
```

> On **Debian**, replace both `linux/ubuntu` occurrences with `linux/debian`.

### Firewall

```bash
apt-get install -y ufw
ufw allow OpenSSH
ufw allow 80
ufw allow 443
ufw --force enable
```

The database is never published to the host, so it stays unreachable from the
internet regardless of the firewall.

### A non-root user to run the app

```bash
adduser --disabled-password --gecos "" photosmv
usermod -aG docker photosmv
```

---

## 3. Create the object storage bucket

In DigitalOcean: **Spaces → Create**.

- **Region:** `sgp1` (Singapore) is closest to the Maldives
- **File listing:** *Restricted*. The app issues presigned URLs for originals; a
  listable bucket would expose every key
- **CDN:** enable it and copy the edge hostname — derivatives are immutable and
  cache indefinitely, so this is nearly free performance

Then **API → Spaces Keys → Generate New Key**. Copy both halves now; the
secret is shown once.

---

## 4. Get the code and configure it

```bash
su - photosmv
git clone https://github.com/siyamex/photoshare.git app
cd app
cp .env.docker .env
```

### Generate the secrets

Run this once — it fills in the three values you must never invent by hand:

```bash
sed -i "s|^JWT_SECRET=.*|JWT_SECRET=$(openssl rand -base64 48 | tr -d '\n')|" .env
sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -base64 24 | tr -d '\n/+=')|" .env
sed -i "s|^DB_ROOT_PASSWORD=.*|DB_ROOT_PASSWORD=$(openssl rand -base64 24 | tr -d '\n/+=')|" .env
```

### Edit the rest

```bash
nano .env
```

The values that must be right:

```ini
APP_URL=https://app.photos.mv        # exactly as browsers see it, no trailing slash
APP_DOMAIN=app.photos.mv             # what Caddy requests a certificate for
ACME_EMAIL=you@example.com           # Let's Encrypt expiry notices
APP_SECURE_COOKIES=true              # true, because we terminate TLS

STORAGE_DRIVER=spaces
DO_SPACES_KEY=DO00...
DO_SPACES_SECRET=...
DO_SPACES_BUCKET=your-bucket
DO_SPACES_REGION=sgp1
DO_SPACES_ENDPOINT=https://sgp1.digitaloceanspaces.com
DO_SPACES_CDN_URL=https://your-bucket.sgp1.cdn.digitaloceanspaces.com
```

Lock the file down — it now holds every secret you have:

```bash
chmod 600 .env
```

---

## 5. Build and start

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

The first build takes several minutes: it compiles the frontend, installs PHP
dependencies, and pulls the media stack. Watch for this line — it is the step
most likely to fail on a different base image:

```
media stack OK: Version: ImageMagick 7.x.x
```

Then follow the logs until things settle:

```bash
docker compose logs -f
```

You are looking for `[entrypoint] database is ready`, migrations running once
in the `app` container, and Caddy obtaining a certificate.

---

## 6. Create your account and check it

```bash
docker compose run --rm app console user:create you@photos.mv 'a-long-password-1' super_admin
docker compose exec app console doctor
```

`doctor` should report every check passing. Then from your own machine:

```bash
curl -fsS https://app.photos.mv/healthz    # {"status":"ok",...}
curl -fsS https://app.photos.mv/readyz     # database, migrations, storage
```

Open **https://app.photos.mv**, sign in, and upload a photo. Watch it process:

```bash
docker compose logs -f worker
```

Finally, open **Admin → Settings** and fill in SMTP (and Google sign-in if you
want it). Until SMTP is set, password reset does nothing and new signups skip
email verification.

---

## Running it day to day

```bash
cd ~/app

# Deploy a new version
git pull
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build

# More processing power, no extra servers
docker compose up -d --scale worker=3

# Logs
docker compose logs -f app worker

# Console
docker compose exec app console migrate:status
docker compose exec app console doctor
```

### Backups

The database holds everything except the image files, and it is small. Anything
you actually care about is in Spaces (turn on versioning there).

```bash
mkdir -p ~/backups
cat > ~/backup.sh <<'EOF'
#!/bin/sh
set -eu
cd "$HOME/app"
. ./.env
docker compose exec -T db mariadb-dump -u root -p"$DB_ROOT_PASSWORD" \
    --single-transaction --quick "$DB_DATABASE" \
  | gzip > "$HOME/backups/photoshare-$(date +%F).sql.gz"
find "$HOME/backups" -name 'photoshare-*.sql.gz' -mtime +14 -delete
EOF
chmod +x ~/backup.sh

# Nightly at 03:00
(crontab -l 2>/dev/null; echo "0 3 * * * $HOME/backup.sh") | crontab -
```

**Copy those off the server.** A backup that only exists on the machine you are
backing up does not survive losing that machine. And test a restore before you
need one — an untested backup is a guess.

---

## When something is wrong

| Symptom | Cause |
|---|---|
| Certificate never issues | DNS not resolving to this host yet, or 80/443 blocked. `docker compose logs caddy` says which |
| Sign in succeeds then immediately signs out | `APP_SECURE_COOKIES=true` on plain HTTP, or `APP_URL` does not match the address in the browser |
| Photos stuck at "Processing…" | The worker. `docker compose logs worker`. Restart it after any config change — it reads config once at boot |
| Uploads disappear after a deploy | `STORAGE_DRIVER=local`. Switch to `spaces` |
| Everyone rate-limited at once | `TRUSTED_PROXIES` does not cover the proxy, so every request looks like one client |
| `magick: not found` during build | The base image shipped ImageMagick 6 — see the note at the top of the Dockerfile |
| Build killed / out of memory | The frontend build needs ~1 GB. On a 1 GB VPS, add swap or build the image elsewhere and push it to a registry |

Reset everything except your data:

```bash
docker compose down          # keeps volumes
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

`docker compose down -v` also deletes the volumes, **including the database**.

---

## Without Docker

Possible, but you own the hard part. On Ubuntu 24.04 you would need:

- PHP 8.2+ with `pdo_mysql gd exif zip intl opcache`, plus Composer
- MariaDB 10.4+ (10.6+ gets the better queue-claim path)
- **ImageMagick 7 compiled from source** with `libheif`, `libraw`, `libjxl`,
  `libwebp` and `libtiff` delegates — the distribution package is version 6 and
  will not work
- ffmpeg
- Node 20+ to build the frontend once
- Apache with `mod_rewrite` (the app ships `.htaccess`), DocumentRoot at
  `public/`
- The queue worker and the daily `maintenance:run` as **systemd units**, not a
  terminal — a worker started by hand dies with your SSH session

Then follow the Quick start in [README.md](README.md), set `.env` as above, and
run `php bin/console doctor` until everything passes.

The ImageMagick requirement is the reason this guide leads with Docker. It is
not a preference — it is the difference between HEIC and RAW uploads working
and not.
