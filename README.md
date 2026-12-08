# Stackwart

**Updates für Windows-Nutzer mit Docker Desktop und lokaler KI, ohne Linux-Kenntnisse.**

A self-hosted dashboard that tells you which of your Docker containers (and Ollama AI models,
and Docker Desktop itself) have updates - and applies them safely: backup first, automatic
rollback if something goes wrong. Made for small servers and workstations running a stack
such as n8n and Ollama in Docker.

The dashboard is in **German**; this README is in English. A short German summary:

> **Kurzfassung (Deutsch):** Voraussetzung ist Docker (Docker Desktop oder Docker Engine mit
> Compose v2). Git brauchst du nicht. Unter Windows: 1. auf GitHub „Code" -> „Download ZIP",
> 2. die ZIP entpacken, 3. `start-windows.bat` doppelklicken (baut und startet das Tool, öffnet
> danach den Browser), 4. ein Passwort festlegen (mindestens 10 Zeichen), 5. dem
> Einrichtungs-Assistenten folgen (jeder Schritt außer dem ersten darf übersprungen
> werden). Auf Linux/macOS statt Schritt 3: `docker compose -f docker-compose.example.yml up -d --build`. Das Tool ändert ohne dein Zutun nichts: Standard ist "nur beobachten".
> Gibt es eine neue Version von Stackwart, erscheint ein Hinweis mit dem Knopf „Stackwart aktualisieren".
> Wichtig: Das Tool braucht den Docker-Socket und sieht damit **alle** Container des Rechners
> (siehe [Security](#security-please-read)). Hilfe: [Troubleshooting](#troubleshooting),
> Kontakt: kontakt@tmh-media.info.

## Contents

- [What it does - and what it does not](#what-it-does---and-what-it-does-not)
- [Requirements](#requirements)
- [Quick start](#quick-start-5-steps)
- [Updating Stackwart](#updating-stackwart)
- [Security - please read](#security-please-read)
- [Where are my settings and data?](#where-are-my-settings-and-data)
- [A second instance / another port](#a-second-instance--another-port)
- [Using the dashboard](#using-the-dashboard)
- [Things worth knowing](#things-worth-knowing-before-pointing-it-at-a-real-stack)
- [Notifications to your phone (optional)](#notifications-to-your-phone-optional)
- [Diagnostic report](#diagnostic-report-sending-it-is-optional)
- [Troubleshooting: System check and logs](#troubleshooting-system-check-and-logs)
- [Troubleshooting](#troubleshooting)
- [Docker Desktop updates](#docker-desktop-updates)
- [Development](#development)
- [License and contact](#license-and-contact)

## What it does - and what it does not

| Area | What |
|---|---|
| Update check | Asks the **registry** (a HEAD request, nothing is downloaded) whether the tag a container runs has moved or a newer version exists. Per-container policy: `monitor` (report only - the default), `pull-only` (download the new image, leave the container alone), `restart` (replace the container). |
| Apply an update | A click on "Updates durchführen" (or a planned time): backup, download the new image *before* touching the container, swap it, wait until it is healthy and stable, **automatic rollback** (including volume data) if anything goes wrong. |
| Backup / restore | `docker inspect` JSON plus a tar of every volume/bind-mount directory, kept in a named volume with a retention period. A restore recreates a container from a backup, even after the container *and* its volume are gone. |
| Image download fallback | If `docker pull` fails while updating a container (for example Docker Desktop's `tls: bad record MAC` on large images), the image is downloaded blob by blob straight from the registry (resumable, every blob sha256-verified) and imported with `docker load`. Works for Docker Hub, ghcr.io and MCR. |
| Ollama models ("KI-Modelle") | Shows the installed models, whether each is current (a quick registry comparison - nothing is downloaded) and downloads new versions **on a click**. Ollama's own server update never touches models that are already pulled. |
| Compose-managed services | For services started with Docker Compose the tool can write the new version into your compose / `.env` file and recreate the service - if you mount that folder into the tool (see [below](#compose-managed-services)). |
| Scheduler + notifications | A second container checks on a schedule and can send phone notifications through ntfy (optional). |
| Docker Desktop | Reports when a newer Docker Desktop exists, with the download link and a before/during/after checklist. It does not install it (see [Docker Desktop updates](#docker-desktop-updates)). |

**What it does not do:** it does not change anything on its own by default (the first-start policy is
`monitor`); it never updates itself without your click (see [Updating Stackwart](#updating-stackwart)); it does not
upgrade databases for you (backups of database containers are raw volume tars, see
[Things worth knowing](#things-worth-knowing-before-pointing-it-at-a-real-stack)); and it does not
make major version jumps without you - those are only reported.

## Requirements

- **Docker** with the **Compose v2 plugin** (`docker compose version` works): Docker Desktop
  (Windows with WSL 2, macOS) or Docker Engine 20.10+ (Linux). Linux containers only.
- Nothing else: **git is not needed** - download the source as a ZIP (GitHub: "Code" -> "Download ZIP").
- A modern browser on the same computer (or reach it remotely, see [Security](#security-please-read)).
- Internet access for the first build (two base images from Docker Hub, packages from packagist.org and
  Alpine) and for the registry checks.

Optional: Ollama (on the host or in a container) for the model features, n8n for the "what is running
right now" view, an ntfy server for phone notifications.

## Quick start (5 steps)

**Windows (Docker Desktop must be running):** download the ZIP from GitHub ("Code" -> "Download
ZIP"), unpack it, and double-click **`start-windows.bat`**. It builds and starts the tool (a minute
or two the first time) and opens the browser for you. Run it again any time - it is safe to repeat.

**Linux / macOS (or if you prefer the command line):**

```bash
git clone https://github.com/TMH-MEDIA/stackwart.git     # 1. get the code (or unpack the ZIP)
cd stackwart                                             # 2. go into the folder
docker compose -f docker-compose.example.yml up -d --build # 3. build and start (a minute or two the first time)
```

4. Open <http://localhost:8099>. On the first visit the dashboard asks you to set a **password (at
   least 10 characters)**; nothing can be done before that.
5. The **setup assistant** starts by itself: a few short pages (what should happen with updates -
   default "nur beobachten", Ollama models, n8n, optional phone notifications, Docker Desktop, summary).
   Every page except the first can be skipped, and you can run it again any time with the link
   "Einrichtung" at the top of the start page. Finally press "Jetzt zum ersten Mal prüfen".

The first start also creates the folder `config/` next to the compose file with a cautious default
`config.yaml` (policy `monitor`) and an empty `secrets.env` - see
[Where are my settings and data?](#where-are-my-settings-and-data). You never *have* to edit a file:
almost everything can be changed in the dashboard ("Expertenansicht" -> "Einstellungen").

To stop it: `docker compose -f docker-compose.example.yml down` (your data stays).

## Updating Stackwart

When a newer release exists, the start page says so and offers the button **"Stackwart aktualisieren"**.
Nothing happens without that click. A short-lived helper container then downloads the release from GitHub,
builds it and, only if the build succeeds, replaces the program files and restarts. If the new version does
not start, the previous one is put back. Settings, backups, `.env` and `config/` stay. The page is
unreachable for a moment and asks you to log in again afterwards.

Good to know:

- Only tagged releases (`vX.Y.Z`) of this repository are offered. The check asks `api.github.com`, the
  download comes from `codeload.github.com`, and the first update also fetches the `docker:29-cli` image.
- The update runs code from this repository with access to the Docker socket. Click only if you trust it.
- Files that belong to the program are overwritten - keep your own changes in `config/`, `.env` or a
  compose file of your own.
- It needs a Docker Compose installation built from a local folder. A Git working copy is left alone: use
  `git pull` and run `start-windows.bat` (or the `up -d --build` command) again.
- By hand it always works: unpack the newer ZIP over the old folder, then run `start-windows.bat`. The log of
  the last self-update is `self-update/update.log` in the data volume.

## Security - please read

The tool needs the **Docker socket** (`/var/run/docker.sock`). Whoever controls that socket controls the
whole machine, and the tool **sees ALL containers of that Docker host** - also those of other projects -
because that is how it finds out what can be updated. Treat the dashboard like an administration
console:

- The compose file publishes the port on `127.0.0.1` only, i.e. **this computer only**. Do not expose it
  to the internet. For remote access use a VPN or an authenticating HTTPS reverse proxy.
- The dashboard has a password login (stored hashed; 5 wrong attempts block it for 5 minutes) and every
  form carries an anti-forgery token. There is a single user, no roles.
- **Letting other computers in the LAN reach it:** copy `docker-compose.example.yml` to
  `docker-compose.yml`, change `"127.0.0.1:${UT_PORT:-8099}:8080"` to `"${UT_PORT:-8099}:8080"` and restart.
  The connection is plain HTTP then - passwords travel in the clear on your network. Only do this on a
  network you trust, or put an HTTPS reverse proxy in front.
- API keys (for example `N8N_API_KEY`) live in `config/secrets.env` (`/config/secrets.env` in the
  container) or in the container's environment - never in `config.yaml` or in the dashboard's database.
  The dashboard can write the n8n key into that file for you; it is never displayed again, only
  "set / not set". A password hash can also be supplied as `DASHBOARD_PASSWORD_HASH` (create one with
  `php -r 'echo password_hash("your password", PASSWORD_DEFAULT);'`).
- The diagnostic report ("Diagnosebericht") shows what the tool sees of your setup without credentials,
  addresses or (by default) container names. Nothing is ever sent without your click - see
  [Diagnostic report](#diagnostic-report-sending-it-is-optional).

Security issues: see [SECURITY.md](SECURITY.md).

## Where are my settings and data?

Three places, all with fixed names - none of them lives inside the image, so a restart, rebuild or update
does not lose anything:

| What | Where | Contents |
|---|---|---|
| **Your config folder** | `./config` next to the compose file (`/config` in the container) | `config.yaml` (starting values) and `secrets.env` (API keys). Created on the first start, then yours - never overwritten. See [`config/README.md`](config/README.md). |
| Volume `stackwart-data` | named Docker volume (`/data`) | the database with everything saved in the dashboard (password hash, policies, Ollama models, ...), check results, update-run state |
| Volume `stackwart-backups` | named Docker volume (`/backups`) | the container backups |

**Precedence:** what you save in the dashboard wins over `config.yaml`; the file is just the starting
value for everything you have not changed there ("Auf config.yaml zurücksetzen" makes the file count
again, per section). Secrets: an environment variable of the container beats `config/secrets.env`. The
dashboard (Expertenansicht -> Einstellungen) shows where both files are and which source applies.

**Backing up the tool's own data:** copy the `config/` folder (two files), and the two volumes if you want the
dashboard settings and the backups too, for example:
`docker run --rm -v stackwart-data:/v -v "$(pwd)":/b alpine tar czf /b/stackwart-data.tgz -C /v .`

**Installed a pre-release under the name `update-tool`?** Copy the new files over the old folder and run
`start-windows.bat`: it writes `UT_NAME=update-tool` into `.env`, so the containers and volumes keep their
names and your settings and backups stay. Without the script, add that line yourself and remove the two old
containers (`docker rm -f update-tool-dashboard update-tool-scheduler` - the volumes stay) before `up`.

## A second instance / another port

Port 8099 is taken, or you want to try the tool next to an existing installation? Three variables
change every name - containers, image, volumes, port and config folder - so nothing is shared with
(or overwritten in) the first installation:

```bash
UT_NAME=stackwart-test UT_PORT=8100 UT_CONFIG=./config-test \
  docker compose -f docker-compose.example.yml up -d --build
```

| Variable | Default | Meaning |
|---|---|---|
| `UT_NAME` | `stackwart` | prefix of the container (`-dashboard`, `-scheduler`), image and volume (`-data`, `-backups`) names |
| `UT_PORT` | `8099` | port on this computer (always bound to `127.0.0.1`) |
| `UT_CONFIG` | `./config` | folder for `config.yaml` and `secrets.env` |

Put them in a file called `.env` next to the compose file if you want them to stick. The Compose project
is named after `UT_NAME` (not after the folder), so two instances never replace each other. The backup helpers
always mount the backup volume of *their own* instance (the compose file passes its name as
`UT_BACKUP_VOLUME`), whatever an old `config.yaml` says. `docker compose down -v` deletes the volumes of
that instance only.

## Using the dashboard

The start page has a status bar (Dienste, KI-Modelle, Docker Desktop), the table "Deine Dienste", the
"Update-Plan" and the "KI-Modelle" card. Everything technical is in the folded "Expertenansicht".

### Checking and applying updates

The page shows the **last** check and says when it was made - it does not query the registries on every
load. "Jetzt auf Updates prüfen" runs the full check now (all containers plus Docker Desktop) in a
background task; the scheduler stores the same result on its own schedule. Each container with an update
appears in the update plan with a checkbox; "Updates durchführen" applies the ticked ones - now, when
nothing is running, in two hours or at a time you choose - one after the other, each with a backup and
automatic rollback.

- A manual update is your consent, so it works regardless of the container's policy (the policy only
  governs what happens *automatically*). It is refused for the container the tool itself runs in, and
  for compose-managed containers unless the compose folder is mounted (see below) - the plan says why.
- Updates run in a **background process**, not inside the web request, so the page stays usable and shows
  live progress. Each container is checked again right before it is touched, since the list may be hours
  old. Only one run at a time; a run whose process died shows up as "unterbrochen" instead of blocking
  forever.
- New **major versions** are never applied automatically: they are reported, wait for a configurable
  period (default 28 days) and need your own decision.

### Ollama ("KI-Modelle")

Seeing is free, loading is a click. The "KI-Modelle" card lists every installed model with size, date, a
short digest and a status (Aktuell / Neuer Stand verfügbar / Nicht prüfbar / Nicht installiert).
"Jetzt auf neue Stände prüfen" compares the digest Ollama shows for each model with the SHA-256 of the
same name:tag's manifest in Ollama's registry (`registry.ollama.ai`; override with the environment variable
`OLLAMA_REGISTRY_URL`) - **nothing is downloaded**, it takes seconds. Models are downloaded only when you
click "Aktualisieren", "Erneut laden", "Herunterladen", "Alle aktualisieren" or "Modell herunterladen" -
always as a background task, one at a time, with progress; the page stays usable. The scheduler only checks
and sends a notification once per new finding; it downloads by itself only if you switch on "Neue Stände
automatisch laden" (Einstellungen -> Ollama-Modelle, `ollama_models.auto_pull`, off by default).

Ollama on the same computer is reached as `http://host.docker.internal:11434` (the default) - `localhost`
would be the tool's own container. Models that are not on the instance are skipped, not downloaded, unless
`ollama_models.pull_missing: true` (a typo in a model name would otherwise start a multi-GB download).

### Compose-managed services

Services started by Docker Compose keep their version in the setup's files (a variable in an `.env` file, a
digest, or the `image:` line). Replacing only the container would be undone by the next `compose up`, so for
these services the tool changes the file itself:

1. it checks everything first - the files are writable and still say what the preview showed, the new image
   can be downloaded. A problem here changes nothing;
2. it keeps a copy of every file it is about to edit;
3. it writes the new version into the file, then recreates the service(s) with the new image (backup of their
   data, health check, stability window);
4. if anything fails, the files are put back and every service already moved goes back to its backup from
   before the update (data written in between is lost).

Services that read the **same variable** (for example n8n and bridges that use the same image) are one group:
all of them move or none. The preview (linked from the update plan) shows the exact file, line and old -> new
value before anything happens.

**No setup needed - one click.** The dashboard shows a button **"Zugriff erlauben"** in the update plan (and
under Expertenansicht -> "Zugriff auf Compose-Dateien"). After that the tool reaches the setup's folder - the one
Docker reports for the service - through a short-lived **helper container** (like the one it uses for backups):
a read-only helper copies the compose and env files into a private working folder inside the tool, the
preview and the edit of the version line happen on that copy, and a second helper writes only the changed file
back to your folder (permissions and owner are kept). The copy is deleted when the check or update run ends.
Nothing is read or written before you click, and you can switch it off again at any time.

Alternatively - or if the helper cannot reach the folder - you can still **mount the folder permanently**:
on Windows double-click **`stack-einbinden.bat`** and paste the folder; on Linux/macOS put
`UT_STACK=/path/to/your/stack` into a file `.env` and start with
`docker compose -f docker-compose.example.yml -f docker-compose.stack.yml up -d --build` (or uncomment the
example line `- /path/to/your/stack:/stack` in `docker-compose.example.yml`). Read-only is enough for the
preview; applying updates needs it **writable**. One thing to know: the services are recreated by the tool, not by
`compose up`, so Compose recreates them once more the next time someone runs `compose up` for that service -
same image, one extra restart.

## Things worth knowing before pointing it at a real stack

- **Digest-pinned images never show a "moved tag".** An image referenced as `repo@sha256:...` cannot move by
  definition; the dashboard shows "Feste Version". An update there means changing the pin (the tool offers
  newer versions where it can tell them from the tag). The tool finds updates for tags that move
  (`latest`, `main`, `2025-latest`, ...) and for version tags (`2.37.11` -> `2.46.0`).
- **Compose-managed containers are not recreated outside Compose** unless the compose folder is mounted
  (see above). `bin/apply-update.php` refuses them unless you pass `--allow-compose-managed`.
- **A rollback goes back to the exact old image**, not to "whatever the tag is now". If the old image is still
  on the host and the tag no longer points at it, the container is recreated from the image ID (the original
  reference is kept in the label `stackwart.original-image` so update checks keep working).
- **Images the registry doesn't know** (locally built, private) are shown as "Nicht prüfbar", not as an error.
- **The container the tool itself runs in can't replace itself** - the button is replaced by a hint.
- **`restart` policy does not mean "automatic"**: whether a `restart` update applies itself or only notifies is a
  dashboard setting and defaults to *notify only*; compose-managed containers are never restarted
  automatically.
- **Helper containers are not services.** The short-lived containers the tool starts for backups and restores
  carry the label `stackwart.helper=1` and are skipped by the checks and the container list, as are
  `docker compose run` one-offs.
- **Named volumes are wiped before a restore/rollback unpacks the backup** (a newer version may already have
  migrated the data). Bind mounts are unpacked over what is there instead. Only directory mounts are backed
  up; sockets and single-file binds are skipped and recorded.
- **Database containers** get a raw volume tar, which can be crash- rather than transaction-consistent
  (`pg_dump`/`mysqldump` hooks are not implemented).
- **The example ntfy topic is refused.** ntfy topics are world-readable; a channel whose URL still contains
  `DEINE-TOPIC-HIER` is never sent to.

## Notifications to your phone (optional)

An optional extra. It needs an **ntfy server** that your phone can reach, plus the ntfy app on the phone
with a subscription - a few minutes of work. Without it the dashboard shows everything anyway. Topics on the
public `ntfy.sh` are readable by anyone who knows or guesses the name and the messages contain container and
image names, so point the channel at a server of your own that refuses everything without a login:

```bash
docker run -d --name ntfy --restart unless-stopped \
  -e NTFY_BASE_URL=http://<address-of-this-computer>:2586 -e NTFY_LISTEN_HTTP=:80 \
  -e NTFY_AUTH_FILE=/var/lib/ntfy/user.db -e NTFY_AUTH_DEFAULT_ACCESS=deny-all \
  -e NTFY_ENABLE_LOGIN=true -e NTFY_REQUIRE_LOGIN=true \
  -e NTFY_CACHE_FILE=/var/cache/ntfy/cache.db \
  -v ntfy-data:/var/lib/ntfy -v ntfy-cache:/var/cache/ntfy \
  -p 2586:80 binwiederhier/ntfy:v2 serve

# a read-only login for the phone app, and a write-only token for Stackwart
docker exec -e NTFY_PASSWORD=<phone-password> ntfy ntfy user add phone
docker exec ntfy ntfy access phone stackwart read-only
docker exec -e NTFY_PASSWORD=<any> ntfy ntfy user add stackwart
docker exec ntfy ntfy access stackwart stackwart write-only
docker exec ntfy ntfy token add --label=stackwart stackwart   # -> tk_...
```

In the setup assistant (or Einstellungen -> Handy-Nachrichten) enter
`http://host.docker.internal:2586/stackwart` and the token; use "Testmeldung senden" to check the whole path.
In the phone app add your server with the `phone` login and subscribe to the topic `stackwart`. The server
speaks plain HTTP: keep it on your own network and use a VPN rather than exposing the port if you want alerts
while away.

## Diagnostic report (sending it is optional)

"Diagnosebericht" (Expertenansicht -> Einstellungen) collects what is needed to find out why the tool behaves
differently in a setup: versions (tool, Docker, Docker Desktop), per container the image, how it is managed, its
restart policy, the check result and error messages, the last update run, the backup status and the non-secret
settings. **Never included:** environment variables, credentials and keys, logs, file paths, volume contents,
notification addresses, the password. Addresses, e-mail addresses, tokens and user names are removed from error
messages, private registries are hidden, and container names are replaced by `container-1, container-2, ...`
unless you tick "Echte Containernamen mitsenden". The page shows the complete report - read it before you pass it on.

**Nothing is sent automatically.** There are two ways to hand the report over, both only on a click:

1. **Bericht per E-Mail senden** (always available): one click (a) downloads the report as a file named like
   `stackwart-diagnose-2026-10-29.json`, (b) puts the same JSON on the clipboard and (c) opens a prepared e-mail
   to `kontakt@tmh-media.info`. The mail body asks to attach the downloaded file and holds a compact text version
   (versions, services with state and errors, last run). A web page cannot attach a file to a mail (there is no
   standard for it), so you drag the file from your download folder into the mail yourself and press send. The text
   in the mail is shortened to about 1800 characters if necessary (mail programs cut longer links) and says so
   when it is; the file always holds the complete report. No mail program? Write to the address and attach the
   file ("Nur als Datei speichern").
2. **Direkt senden** (only if you set it up): the page has this button only when an upload address is configured.
   It shows the host the report goes to, asks you to tick that you have read the report and agree, and only then
   POSTs exactly that text.

"Direkt senden" sends exactly the same text as the file.

### Format of the report (`stackwart-diagnostics/2`)

The report is meant to be evaluated by programs as well. It is one JSON object with fixed top-level keys; sections
are always present (`null` or `[]` when empty), every free text has been cleaned. The number in `schema` is raised
when a change could break a reader.

| Key | Contents |
|---|---|
| `schema` | `"stackwart-diagnostics/2"` (version 2 added `system_check`; everything else is unchanged) |
| `created_at` | when the report was made, UTC, ISO 8601 (`2026-10-29T10:00:00Z`) |
| `tool` | `version`, `commit` (only filled when the image was built with `--build-arg STACKWART_COMMIT=<commit>`, else `null`) |
| `privacy` | `container_names`: `"replaced"` (`container-1`, ...) or `"included"`; `removed`: what was cut out |
| `system` | `php_version` |
| `docker` | `engine_version`, `api_version`, `platform`, `os`, `arch`, `kernel` |
| `docker_desktop` | `is_docker_desktop`, `installed`, `latest`, `update_available`, `note` - or `null` if never checked |
| `last_check` | time of the last full check (UTC) or `null` |
| `services[]` | per container: `name`, `state`, `image`, `managed_by_compose`, `restart_policy`, `update_policy`, `check_result`, `update_available`, `version_in_use`, `newer_version`, `newer_major`, `waiting_version`, `cannot_apply_because`, `detail`, `error` (missing values are `null`) |
| `plan` | `updates_available` (number) and the lists `can_apply`, `cannot_apply`, `waiting`, `newer_major` (service names) |
| `last_run` | the last update run: `status`, `started`, `finished`, `items[]` (`name`, `state`, `message`) - or `null` |
| `backups[]` | the latest backups: `container`, `status`, `error` |
| `settings` | non-secret settings (intervals, default policy, whether n8n / notifications / Ollama are set up) |
| `system_check` | the last [system check](#troubleshooting-system-check-and-logs): `finished` (UTC), `verdict`, `errors`, `warnings`, `items[]` (`id`, `title`, `status` = `ok`/`warn`/`error`/`skipped`, `summary`, cleaned) - or `null` if it never ran |
| `errors[]` | every error message in one list: `source` (`service`, `update_run`, `backup`, `docker_desktop`, `system_check`), `name`, `message` |

To set up "Direkt senden", put an address into `config/config.yaml` (a value saved by the dashboard's settings
store, `diagnostics_upload_url`, wins over the file; empty = off, which is the default):

```yaml
diagnostics:
  upload_url: "https://hooks.example.org/webhook/stackwart-diagnostics"
```

The address must be `https://` (`http://` only for `localhost`), without a user name or password inside; redirects
are not followed; the report is limited to 256 KB. An optional access token goes into `config/secrets.env` as
`DIAGNOSTICS_UPLOAD_TOKEN=...` and is sent as `Authorization: Bearer <token>` - it is never shown on a page.

**You have to provide the receiving end yourself** - this tool only sends. The request is `POST` with
`Content-Type: application/json` and the report as the body; the receiver answers with any `2xx` status. A
simple option is a webhook of a workflow tool such as n8n (a Webhook node, method POST, "Respond immediately"),
which can store the JSON or mail it to you.

## Troubleshooting: System check and logs

Two pages help when something does not work on a new computer. Both are linked in the dashboard header
("Systemprüfung", "Protokolle"), in the first step of the setup assistant and in the expert view.

**System check (`?check=1`).** One click on "Prüfung starten" runs it in the background (up to a minute, the page
shows the progress). Every point is reported as OK, Warnung or Fehler with a plain explanation and a remedy;
at the top stands "Alles in Ordnung" or the number of findings. It changes nothing (the write tests create a
temporary file and delete it again). It checks:

| Point | What is tested | Warning / error when |
|---|---|---|
| Docker | socket reachable, Docker and API version, number of containers, Docker Desktop yes/no | socket missing or not readable |
| Folders | data folder, backup folder, config folder: can be written (config files: readable / writable) | not writable or missing |
| Free space | data and backup volume | below 5 GB (warning), below 1 GB (error) |
| Network | DNS and a HEAD request (response time) to Docker Hub, ghcr.io, mcr.microsoft.com, registry.ollama.ai; hint if a proxy is set | one unreachable (warning), none reachable (error), slow answers |
| Download test | downloads one 5-20 MB layer of a small public image straight from the registry (same code as the image fallback), checks its SHA-256, reports the speed; nothing is stored in Docker | download fails (the known `tls: bad record MAC` problem points to the Troubleshooting entry below) or is very slow |
| Services | `host.docker.internal` resolves; Ollama (`/api/version`), n8n (address and API key), ntfy channels (reachable; **nothing is sent**) - only what you set up | not reachable |
| Clock | difference to the registries' `Date` header | 2 minutes (warning), 10 minutes (error) |
| The tool | version / commit, PHP version and extensions, database schema and integrity, last sign of life of the scheduler | extension or table missing, scheduler silent for more than 5 minutes |

The last result is kept and also goes into the [diagnostic report](#diagnostic-report-sending-it-is-optional)
(section `system_check`: one short line per point, no addresses or paths).

**Logs (`?logs=1`).** Shows the last 100 / 300 / 1000 lines of the dashboard and the scheduler container, read
from Docker's API. The two containers are recognised by their image and the shared `/data` volume, not by their
names, so renamed instances work too. "Nur Fehler und Warnungen" filters the lines that were read. The time in
the first column is Berlin time (Docker's receive time); times inside a line come from the program and are
usually UTC. **Credentials, tokens, e-mail and IP addresses and file paths of the host are removed before
anything is shown**; "Als Datei speichern" and "In Zwischenablage" use exactly the displayed text. Nothing is
written anywhere, and the page sends nothing.

## Troubleshooting

**The build fails with `tls: bad record MAC` (or `unexpected EOF`, `connection reset`) while pulling an
image.** This is a known problem of some Docker Desktop versions with larger downloads, and it hits the
*first build* (the tool's own image fallback only helps when it updates *other* containers). Try, in this
order: run the command again (layers already downloaded are kept); pull the two base images one at a time -
`docker pull composer:2`, then `docker pull php:8.3-fpm-alpine` - repeating each until it succeeds, then run
the build again; update Docker Desktop; restart Docker Desktop, or pause a VPN / web filter. Once the tool
runs, its [system check](#troubleshooting-system-check-and-logs) tests exactly this kind of download and shows
whether it works on your machine.

**`port is already allocated` / the page does not open.** Something else uses port 8099 - choose another one:
see [A second instance / another port](#a-second-instance--another-port) (`UT_PORT=8100 docker compose ...`).

**`container name "/stackwart-dashboard" is already in use`.** An older container (for example from an
earlier `docker run` setup) still exists. Remove it - `docker rm -f stackwart-dashboard stackwart-scheduler`
- or run the new one under another name (`UT_NAME`). Volumes are not deleted by this.

**Warning `volume ... already exists but was not created by Docker Compose`.** Harmless: the volumes come
from an earlier setup and are used as they are.

**"All my settings are gone" after switching setups.** A different volume or `./config` folder was used.
`docker volume ls` shows `stackwart-data` / `stackwart-backups` (and perhaps `<folder>_...` volumes of
an earlier Compose run); the config is in the `config/` folder of the directory you started Compose in.
`docker compose down -v` deletes the volumes along with the containers - leave out `-v` to keep your data.

**Ollama: "nicht erreichbar".** `localhost` is the tool's own container - use `http://host.docker.internal:11434`
if Ollama runs on the host. On Linux a host Ollama that only listens on `127.0.0.1` cannot be reached from a
container; start it with `OLLAMA_HOST=0.0.0.0` (and keep the port closed to the outside).

**Forgot the password.** Delete the saved hash and set a new one on the next visit:

```bash
docker compose -f docker-compose.example.yml exec dashboard php -r 'require "/var/www/html/vendor/autoload.php"; $db = new App\Storage\Database("/data/updates.db"); $db->pdo->exec("DELETE FROM settings WHERE key IN (\"dashboard_password_hash\",\"login_failures\",\"login_locked_until\")");'
```

**Looking at the logs.** The dashboard's "Protokolle" page (see above), or `docker compose -f docker-compose.example.yml logs -f`. The dashboard's access log
lines show the client address (behind Docker's port forwarding that is the gateway address of Docker, not the
real client).

**Reporting a problem.** Open the "Diagnosebericht" (Expertenansicht -> Einstellungen) and send it (see
[Diagnostic report](#diagnostic-report-sending-it-is-optional)): it shows what the tool sees of your setup
without credentials, addresses or container names.

## Docker Desktop updates

The tool reports a new Docker Desktop version (installed version read from the engine vs. the newest one in
Docker's own update feed) but **does not install it**: the update restarts Docker and every container, which
cannot - and should not - be done from inside a container. The start page links the installer and lists a
checklist: pick a quiet moment, take a backup, read the release notes, check which running containers have no
restart policy and would stay down, install, and afterwards press "Jetzt auf Updates prüfen" to see that
everything is back. (`winget upgrade Docker.DockerDesktop` on Windows does the same as the installer.)

## Development

PHP 8.3 and Composer are enough for most of the work (`composer install`, then `php vendor/bin/phpunit tests`).
Natively, tests that need the Docker socket or the public registries skip themselves. To run the full suite for
real, run it inside a container with the Docker socket and a backup volume mounted - exactly like the deployed
tool runs:

```bash
docker run --rm \
  -v /var/run/docker.sock:/var/run/docker.sock \
  -v "$(pwd):/app" \
  -v stackwart-backups-test:/backups \
  -w /app php:8.3-cli-alpine php vendor/bin/phpunit tests
```

The tests create their own disposable containers and never touch your real stack. Ollama is only ever
contacted through a fake server; tests against a real Ollama need `OLLAMA_TEST_HOST` and, for anything that
downloads, `OLLAMA_TEST_ALLOW_PULL=1`. On Windows Git Bash prefix `docker run` with `MSYS_NO_PATHCONV=1`.

Without a container the code reads `config/config.yaml` and `config/secrets.env` from the project folder
(`CONFIG_PATH` and `SECRETS_FILE` override that). Command-line tools: `bin/check-updates.php`,
`bin/backup.php`, `bin/restore.php`, `bin/apply-update.php`, `bin/check-ollama-models.php`,
`bin/validate-config.php` (validate a config file: `php bin/validate-config.php config/config.yaml`), and
`bin/scheduler.php`; `bin/run-update-job.php` and `bin/run-task.php` are started by the dashboard itself.
`config.example.yaml` documents every option. For the built-in PHP server (`php -S`) note that it handles one
request at a time - the container image (nginx + php-fpm) is what to use for anything permanent.

## License and contact

Licensed under the [Apache License 2.0](LICENSE). The name "TMH Media" and its logo are not part of that
license. Questions, feedback or commercial support: **kontakt@tmh-media.info**. For security issues please use
the private reporting described in [SECURITY.md](SECURITY.md).
