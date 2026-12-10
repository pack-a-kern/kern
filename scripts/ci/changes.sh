#!/bin/sh
# Which of CI's checks and images a change needs (.github/workflows/ci.yml, job `changes`).
#
#   scripts/ci/changes.sh all     every check and every image
#   scripts/ci/changes.sh < list  only those the changed files (one path per line, from the repository root) touch
#
# Prints `name=value` lines for $GITHUB_OUTPUT: php, js_api, js_browser_worker, python, scripts — each true or
# false — and `images`, the JSON list of the images to build, in the form the containers job's matrix takes.
#
# Careful by construction, because a check skipped here is a check a release trusts without it having run:
#   - a path is matched to every check and image that reads it, by prefix, and the prefixes are wide (all of
#     apps/api for the PHP checks, though their tests read only some of it);
#   - a changed path no rule names — a new folder, a new file at the root — runs everything;
#   - so does a change to CI itself (.github/, scripts/ci/);
#   - only `docs/`, the root's prose (README.md, BLUEPRINT.md) and .gitignore are known to touch nothing.
# What the comparison is made against — the last commit whose whole run passed on main — is the workflow's to choose.

set -eu

# The images: name, build context, Dockerfile, target, whether it takes the frontend build, then the paths its
# build reads (its Dockerfile's COPY lines; .dockerignore shapes every root-context build).
IMAGES='app|.|docker/php/Dockerfile|runtime|true|apps/api/ packages/ docker/php/ .dockerignore
processing|.|docker/python/Dockerfile|runtime|false|apps/processing/ docker/python/ .dockerignore
edge|.|docker/caddy/Dockerfile||true|apps/api/ docker/caddy/ .dockerignore
browser-worker|.|docker/playwright/Dockerfile|runtime|false|apps/browser-worker/ docker/playwright/ .dockerignore
certs|docker/certs|docker/certs/Dockerfile||false|docker/certs/
install|.|docker/install/Dockerfile||false|docker/install/ scripts/ compose.yaml compose.logos.yaml compose.services/ docker/postgres/ docker/tls/ docker/clamav/ docker/openbao/ docker/redis/ docker/php/scheduler-healthcheck.php docker/caddy/certs/ docker/router/ apps/api/.env.example packages/ .dockerignore'

# The checks and the paths each reads.
#   php     — PHPStan, Pint, Pest and every package's suite: the application, the packages, and compose.yaml
#             (a test reads its service environments).
#   js_api  — the frontend's lint, typecheck, tests and build: apps/api.
#   scripts — the server scripts' tests: the scripts, the compose files, the Makefile, and the application's and
#             packages' settings templates and sources, which the installer's tests read.
CHECK_PHP='apps/api/ packages/ compose.yaml'
CHECK_JS_API='apps/api/'
CHECK_JS_BROWSER_WORKER='apps/browser-worker/'
CHECK_PYTHON='apps/processing/'
CHECK_SCRIPTS='scripts/ docker/ compose.yaml compose.dev.yaml compose.logos.yaml compose.services/ Makefile apps/api/ packages/'

# Touch nothing that is checked or built.
INERT='docs/ README.md BLUEPRINT.md .gitignore'
# Change how everything is checked.
EVERYTHING='.github/ scripts/ci/'

# under PATH PREFIXES — whether PATH is one of PREFIXES or inside one ending in `/`.
under() {
    for prefix in $2; do
        case "$prefix" in
            */) case "$1" in "$prefix"*) return 0 ;; esac ;;
            *) [ "$1" = "$prefix" ] && return 0 ;;
        esac
    done
    return 1
}

php=false js_api=false js_browser_worker=false python=false scripts=false
wanted=''

everything() {
    php=true js_api=true js_browser_worker=true python=true scripts=true
    wanted="$(printf '%s\n' "$IMAGES" | cut -d'|' -f1 | tr '\n' ' ')"
}

if [ "${1:-}" = all ]; then
    everything
else
    while IFS= read -r path || [ -n "$path" ]; do
        [ -n "$path" ] || continue
        if under "$path" "$EVERYTHING"; then
            everything
            break
        fi
        known=false
        under "$path" "$INERT" && known=true
        under "$path" "$CHECK_PHP" && php=true known=true
        under "$path" "$CHECK_JS_API" && js_api=true known=true
        under "$path" "$CHECK_JS_BROWSER_WORKER" && js_browser_worker=true known=true
        under "$path" "$CHECK_PYTHON" && python=true known=true
        under "$path" "$CHECK_SCRIPTS" && scripts=true known=true
        while IFS='|' read -r name _ _ _ _ reads; do
            if under "$path" "$reads"; then
                known=true
                case " $wanted " in *" $name "*) ;; *) wanted="$wanted$name " ;; esac
            fi
        done <<EOF
$IMAGES
EOF
        if [ "$known" = false ]; then
            # Nothing names it: nothing can say it is safe to skip.
            everything
            break
        fi
    done
fi

# An image that takes the frontend build needs the job that makes it.
for name in $wanted; do
    case "$name" in app | edge) js_api=true ;; esac
done

images='['
separator=''
while IFS='|' read -r name context file target frontend _; do
    case " $wanted " in *" $name "*) ;; *) continue ;; esac
    images="$images$separator{\"name\":\"$name\",\"context\":\"$context\",\"file\":\"$file\",\"target\":\"$target\",\"needs_frontend\":$frontend}"
    separator=','
done <<EOF
$IMAGES
EOF
images="$images]"

printf 'php=%s\njs_api=%s\njs_browser_worker=%s\npython=%s\nscripts=%s\nimages=%s\n' \
    "$php" "$js_api" "$js_browser_worker" "$python" "$scripts" "$images"
