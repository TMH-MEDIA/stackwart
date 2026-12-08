#!/bin/sh
# Runs in a short-lived helper container next to Stackwart (started by SelfUpdater). It builds the new
# version from the downloaded package and only then replaces files, image and containers. Settings,
# data and backups live in volumes and in files the package does not contain, so they stay.
#
# Environment: VERSION, DIR (program folder), FILES (compose files, separated by "|"), PROJECT, IMAGE,
# DASHBOARD, SCHEDULER (may be empty), WORK (folder with source.tar.gz; status and log go there too).
set -u
WORK="${WORK:-/data/self-update}"
NEW=/tmp/new
REPO="${IMAGE%:*}"
exec >"$WORK/update.log" 2>&1

# state (running|ok|failed), message - plain text without double quotes or backslashes
report() {
    printf '{"state":"%s","version":"%s","message":"%s","at":%s}\n' "$1" "$VERSION" "$2" "$(date +%s)" >"$WORK/status.tmp"
    mv "$WORK/status.tmp" "$WORK/status.json"
    echo "== $1: $2"
}

giveup() {
    report failed "$1"
    exit 1
}

compose_up() {
    set --
    old_ifs="$IFS"
    IFS='|'
    for file in $FILES; do set -- "$@" -f "$file"; done
    IFS="$old_ifs"
    docker compose -p "$PROJECT" --project-directory "$DIR" "$@" up -d --no-build
}

steady() {
    [ "$(docker inspect -f '{{.State.Running}} {{.State.Restarting}} {{.RestartCount}}' "$1")" = "true false 0" ]
}

# the dashboard answers, and a moment later both containers are still running without a restart
wait_ready() {
    tries=0
    while [ "$tries" -lt 60 ]; do
        if docker exec "$DASHBOARD" wget -q -O /dev/null http://127.0.0.1:8080/; then
            sleep 10
            steady "$DASHBOARD" || return 1
            if [ -n "$SCHEDULER" ]; then steady "$SCHEDULER" || return 1; fi
            return 0
        fi
        tries=$((tries + 1))
        sleep 2
    done
    return 1
}

put_back() {
    report running "Die neue Version startet nicht - die bisherige wird wiederhergestellt."
    docker logs --tail 40 "$DASHBOARD"
    while IFS= read -r file; do rm -f "$DIR/$file"; done <"$WORK/added.list"
    (cd "$DIR" && tar -xf "$WORK/previous-files.tar")
    docker tag "$REPO:previous" "$IMAGE"
    if compose_up && wait_ready; then
        giveup "Die neue Version startete nicht. Die bisherige Version läuft wieder."
    fi
    giveup "Die neue Version startete nicht, und die bisherige ließ sich nicht wiederherstellen. Bitte start-windows.bat ausführen."
}

report running "Das Paket wird geprüft."
rm -rf "$NEW"
mkdir -p "$NEW"
tar -xzf "$WORK/source.tar.gz" -C "$NEW" --strip-components=1 || giveup "Das heruntergeladene Paket ist beschädigt. Nichts wurde geändert."
[ -f "$NEW/Dockerfile" ] && [ -f "$NEW/docker-compose.example.yml" ] \
    && grep -q "CURRENT = '$VERSION'" "$NEW/src/SelfUpdate/ToolVersion.php" \
    || giveup "Das Paket passt nicht zur Version $VERSION. Nichts wurde geändert."

report running "Die neue Version wird gebaut (das dauert ein paar Minuten)."
docker build -t "$REPO:next" "$NEW" || giveup "Der Bau der neuen Version ist fehlgeschlagen. Es läuft weiter die bisherige - bitte später noch einmal versuchen."

report running "Die bisherige Version wird gesichert."
cp /data/updates.db "$WORK/database-before.db" 2>/dev/null || true
(cd "$NEW" && find . -type f | sed 's|^\./||') >"$WORK/package.list"
: >"$WORK/added.list"
: >"$WORK/replaced.list"
while IFS= read -r file; do
    if [ -f "$DIR/$file" ]; then
        printf '%s\n' "$file" >>"$WORK/replaced.list"
    else
        printf '%s\n' "$file" >>"$WORK/added.list"
    fi
done <"$WORK/package.list"
(cd "$DIR" && tar -cf "$WORK/previous-files.tar" -T "$WORK/replaced.list") || giveup "Die Sicherung der Programmdateien ist fehlgeschlagen. Nichts wurde geändert."
docker tag "$IMAGE" "$REPO:previous" || giveup "Das bisherige Image konnte nicht gesichert werden. Nichts wurde geändert."

report running "Stackwart wird ersetzt und neu gestartet."
cp -R "$NEW/." "$DIR/" || put_back
docker tag "$REPO:next" "$IMAGE" || put_back
compose_up || put_back
wait_ready || put_back

docker image rm "$REPO:next" >/dev/null 2>&1 || true
report ok "Stackwart ist jetzt auf Version $VERSION. Einstellungen und Backups sind erhalten."
