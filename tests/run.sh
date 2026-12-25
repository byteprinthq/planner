#!/usr/bin/env bash
# run.sh <panel container> [server of the panel that may be stopped] [a second one]: all tests, one line for each part.
# With the names of two servers also the ones on a real Wings; the first needs room for four backups. Takes away only what it made.
cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1; panel=${1:?the panel, by its name}; bad=0
docker exec "$panel" sh -c 'rm -rf /tmp/plnr; mkdir -p /tmp/plnr' && tar --exclude=./node_modules --exclude=./.git --exclude=./art --exclude=./dist --exclude=./.dev -cf - . | docker exec -i "$panel" tar -C /tmp/plnr -xf - || exit 2
part() { # name, arguments
    out=$(docker exec -u nginx -w /tmp/plnr "$panel" timeout 900 php "tests/$1.php" "${@:2}" 2>&1); code=$?
    # A script that breaks off can still end with 0: only its own last count says that it got to the end.
    [ $code = 0 ] && echo "$out" | grep -q ' asked, 0 wrong$' || { bad=1; echo "$out" | grep -v '^ *$' | tail -15; }
    echo "$1: $(echo "$out" | grep ' asked, ' | tail -1 | grep . || echo 'did not get to the end')"
}
for one in units schedules gaps rights limits later entries neighbours many faults; do part $one; done
[ -z "$3" ] || part live "$2" "$3"
docker exec "$panel" sh -c 'rm -rf /tmp/plnr; grep -l "Failed to load \"planner\"" /app/storage/logs/laravel-*.log' && { echo "the panel could not load Planner"; bad=1; }
exit $bad
