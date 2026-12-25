#!/usr/bin/env bash
# real.sh <panel container> [server] [container of Wings, when it shares the network of the panel]: planned work and a schedule with the panel's own scheduler and queue, and the panel is restarted in the middle.
# Only for a panel made for tests: it stops and starts that server and restarts the panel. Needs the files of this folder in /tmp/plnr of the panel.
panel=${1:?the panel, by its name}; server=${2:-Survival}; wings=${3:-}
run() { docker exec -u nginx -w /tmp/plnr "$panel" php tests/real.php "$@"; }
run away "$server" >/dev/null; run make "$server" || exit 1
restarted=
for i in $(seq 60); do
    sleep 8; now=$(run look "$server" 2>/dev/null | tail -1); echo "$(date +%T) $now"
    case $now in
        "running step 1 "*|"running step 2 "*) [ -n "$restarted" ] || { echo "the panel is restarted"; docker restart -t 5 "$panel" >/dev/null; restarted=1; [ -z "$wings" ] || { sleep 20; docker restart -t 5 "$wings" >/dev/null; }; } ;;
        done*|held*|failed*|off*) break ;;
    esac
done
run judge "$server"; good=$?; run away "$server" >/dev/null; [ -n "$restarted" ] && exit $good; echo "the panel was not restarted"; exit 1
