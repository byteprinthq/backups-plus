#!/usr/bin/env bash
# zrzur_real.sh <panel container>: needs Zrzur Bot and Backups there. Never point it at a panel people use.
cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1; box=${1:?which container}; at=/tmp/backups-plus-zrzur
docker exec "$box" sh -c "rm -rf $at && mkdir -p $at/api"
tar -cf - zrzur_real.php | docker exec -i "$box" tar -C $at -xf -
tar -C ../../zrzurbot/tests -cf - zrzur.php check.php | docker exec -i "$box" tar -C $at/api -xf -
docker exec -d "$box" sh -c "echo \$\$ > $at/pid; exec timeout 300 php -S 127.0.0.1:9177 $at/api/zrzur.php >$at/api.log 2>&1"; sleep 1
docker exec "$box" timeout 240 php $at/zrzur_real.php; code=$?
docker exec "$box" sh -c "kill \$(cat $at/pid); rm -rf $at"
exit $code
