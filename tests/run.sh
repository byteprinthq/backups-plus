#!/usr/bin/env bash
# run.sh <panel> [part ...]: every test of this extension on a test panel, for example run.sh byteprint-live1. It makes servers, storages and far
# machines of its own and takes them away again. NODE_PROGRAM: the container of the program on the node (byteprint-node-<rest of the panel's name>).
# Ends with 1 if anything was wrong, did not run, or was written down by the panel as a failure of the extension.
# In braces, so that all of it is read before it begins: a change to this file does no harm to a run that is going on.
{
cd "$(dirname "$0")/.." || exit 1
export BENCH=${1:?which panel} MSYS_NO_PATHCONV=1 PYTHONDONTWRITEBYTECODE=1; shift
export NODE_PROGRAM=${NODE_PROGRAM:-byteprint-node-${BENCH#byteprint-}}
box=$BENCH-panel-1; bad=0; at=/tmp/backups-plus-tests; since=$(docker exec -u nginx -w /app "$box" php artisan tinker --execute "echo 'now=', now()->format('Y-m-d H:i:s');" | grep -oE '[0-9]{4}-[0-9: -]{14}$') || exit 1  # the panel's own clock, its log is written by it
# Two runs on one panel take each other's servers and storages away.
lock=/tmp/backups-plus-run
docker exec "$box" sh -c "[ -z \"\$(find $lock -maxdepth 0 -mmin +180 2>/dev/null)\" ] || rm -rf $lock; mkdir $lock" 2>/dev/null || { echo "another run of these tests is going on at $BENCH"; exit 1; }
trap 'docker exec "$box" rm -rf $lock' EXIT; trap 'exit 143' INT TERM HUP
has() { docker exec "$box" test -d "/app/extensions/$1"; }
tell() { local out=$1 code=$2 name=$3 last; last=$(grep -E '^([0-9]+ right|[0-9]+ of [0-9]+ wrong|All [0-9]+ fine\.)$' <<< "$out" | tail -1)
    grep -E '^ *(WRONG|Traceback|[A-Za-z]*Error)' <<< "$out" | cut -c1-400
    echo "$name: ${last:-did not come to its end}"; [ "$code" = 0 ] && [ -n "$last" ] || bad=1; }
for part in ${*:-rules zones idle zrzur zrzur_real slow second confirm places circle honest losses crowd top days later leaves closed rights breaks plans lack}; do
    # breaks and lack break something on purpose, so what the panel writes down then is right.
    case $part in breaks|lack) [ "$part$ALONE" = breaks ] || [ -n "$until" ] || until=$(docker exec "$box" date '+%F %T');; esac
    case $part in
        rules|zones) docker exec "$box" sh -c "rm -rf $at; mkdir $at"; docker cp "tests/$part.php" "$box:$at/" >/dev/null; out=$(docker exec "$box" timeout 300 php "$at/$part.php" 2>&1); code=$?; docker exec "$box" rm -rf $at;;
        zrzur_real) has zrzurbot || { echo "$part: skipped, Zrzur Bot is not installed"; continue; }
            out=$(bash tests/zrzur_real.sh "$box" 2>&1); code=$?; [ $code = 2 ] && { echo "$part: skipped, $out"; continue; };;
        plans) has plans || { echo "$part: skipped, Plans is not installed"; continue; }; out=$(python tests/plans.py 2>&1); code=$?;;
        breaks) [ -n "$ALONE" ] || { echo "$part: skipped, it kills the queue and the program on the node for everybody; ALONE=yes on a panel of your own"; continue; }; out=$(python tests/breaks.py 2>&1); code=$?;;
        leaves) [ -n "$BYP" ] || { echo "$part: skipped, it switches the extension off and needs BYP=<path of byp>"; continue; }; out=$(python tests/leaves.py 2>&1); code=$?;;
        *) out=$(python "tests/$part.py" 2>&1); code=$?;;
    esac
    [ -n "$LOGS" ] && echo "$out" > "$LOGS/$part.log"
    tell "$out" "$code" "$part"
done
[ -n "$*" ] || echo "update: not part of this, it needs an older build: update.py before, the new build, update.py after"
said=$(docker exec "$box" sh -c 'for day in $(printf "%s\n" "$0" "$(date +%F)" | sort -u); do cat "storage/logs/laravel-$day.log"; done 2>/dev/null' "${since% *}" | grep -a 'Failed to load "backups-plus"' | awk -v a="[$since" -v b="[${until:-9999}" 'substr($0, 1, 20) >= a && substr($0, 1, 20) < b' | cut -c1-300)
[ -z "$said" ] && echo "log: the panel wrote down no failure" || { echo "$said" | sort -k5 -u | head; echo "log: $(wc -l <<< "$said") failures"; bad=1; }
exit $bad
}
