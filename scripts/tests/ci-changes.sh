#!/bin/sh
# scripts/ci/changes.sh: which checks and images a change needs. Above all, that nothing is skipped that a change
# could break: an unknown path, or a change to CI itself, runs everything. `sh scripts/tests/ci-changes.sh`.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
FAILED=0

# expect "what" "changed paths, one per line" "the lines expected, in order"
expect() {
    got="$(printf '%s' "$2" | sh "$ROOT/scripts/ci/changes.sh")"
    if [ "$got" = "$3" ]; then
        printf '  ok    %s\n' "$1"
    else
        printf '  FAIL  %s\n    expected:\n%s\n    got:\n%s\n' "$1" "$3" "$got"
        FAILED=1
    fi
}

# The image list's JSON, entry by entry, as the script writes it.
APP='{"name":"app","context":".","file":"docker/php/Dockerfile","target":"runtime","needs_frontend":true}'
PROCESSING='{"name":"processing","context":".","file":"docker/python/Dockerfile","target":"runtime","needs_frontend":false}'
EDGE='{"name":"edge","context":".","file":"docker/caddy/Dockerfile","target":"","needs_frontend":true}'
WORKER='{"name":"browser-worker","context":".","file":"docker/playwright/Dockerfile","target":"runtime","needs_frontend":false}'
CERTS='{"name":"certs","context":"docker/certs","file":"docker/certs/Dockerfile","target":"","needs_frontend":false}'
INSTALL='{"name":"install","context":".","file":"docker/install/Dockerfile","target":"","needs_frontend":false}'
ALL="php=true
js_api=true
js_browser_worker=true
python=true
scripts=true
images=[$APP,$PROCESSING,$EDGE,$WORKER,$CERTS,$INSTALL]"

echo "Everything"
got="$(sh "$ROOT/scripts/ci/changes.sh" all)"
if [ "$got" = "$ALL" ]; then printf '  ok    all\n'; else printf '  FAIL  all\n%s\n' "$got"; FAILED=1; fi
expect "a change to the workflow" ".github/workflows/ci.yml" "$ALL"
expect "a change to this classifier" "scripts/ci/changes.sh" "$ALL"
expect "a path no rule names" "tools/new-thing.sh" "$ALL"
expect "a new file at the root" "renovate.json" "$ALL"
expect "the root .env link" ".env" "$ALL"
expect "an unknown path after known ones" "docs/a.md
apps/processing/src/x.py
something-new/" "$ALL"

echo "Nothing"
expect "no change" "" "php=false
js_api=false
js_browser_worker=false
python=false
scripts=false
images=[]"
expect "prose only" "docs/adr/0001.md
README.md
BLUEPRINT.md
.gitignore" "php=false
js_api=false
js_browser_worker=false
python=false
scripts=false
images=[]"

echo "One part"
expect "the application's PHP" "apps/api/app/Models/User.php" "php=true
js_api=true
js_browser_worker=false
python=false
scripts=true
images=[$APP,$EDGE]"
expect "a package" "packages/companies/src/Queries/CompanySearch.php" "php=true
js_api=true
js_browser_worker=false
python=false
scripts=true
images=[$APP,$INSTALL]"
expect "the browser worker" "apps/browser-worker/src/server.ts" "php=false
js_api=false
js_browser_worker=true
python=false
scripts=false
images=[$WORKER]"
expect "the processing service" "apps/processing/src/main.py" "php=false
js_api=false
js_browser_worker=false
python=true
scripts=false
images=[$PROCESSING]"
expect "a server script" "scripts/update.sh" "php=false
js_api=false
js_browser_worker=false
python=false
scripts=true
images=[$INSTALL]"
expect "the server Makefile" "docker/install/Makefile" "php=false
js_api=false
js_browser_worker=false
python=false
scripts=true
images=[$INSTALL]"
expect "the PHP image's Dockerfile" "docker/php/Dockerfile" "php=false
js_api=true
js_browser_worker=false
python=false
scripts=true
images=[$APP]"
expect "a file the install image copies from the PHP image's folder" "docker/php/scheduler-healthcheck.php" "php=false
js_api=true
js_browser_worker=false
python=false
scripts=true
images=[$APP,$INSTALL]"
expect "the certs image" "docker/certs/entrypoint.sh" "php=false
js_api=false
js_browser_worker=false
python=false
scripts=true
images=[$CERTS]"
expect "compose.yaml, which a PHP test reads" "compose.yaml" "php=true
js_api=false
js_browser_worker=false
python=false
scripts=true
images=[$INSTALL]"
expect "the build context's exclusions" ".dockerignore" "php=false
js_api=true
js_browser_worker=false
python=false
scripts=false
images=[$APP,$PROCESSING,$EDGE,$WORKER,$INSTALL]"

echo "Prefixes are folders, not name starts"
expect "apps/api-like name is not apps/api" "apps/apiary/x.php" "$ALL"
expect "scriptsx/ is not scripts/" "scriptsx/run.sh" "$ALL"

[ "$FAILED" = 0 ] || { echo "Some checks failed."; exit 1; }
echo "All passed."
