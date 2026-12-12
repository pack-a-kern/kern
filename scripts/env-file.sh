# shellcheck shell=sh
# Shared by the server scripts that read and write apps/api/.env (install.sh, update.sh, workspace.sh, router.sh)
# and by the Makefile. Sourced, not run: the caller sets ENV_FILE first.

# The value of KEY in FILE (default ENV_FILE), or nothing, read as Docker Compose reads it — these scripts decide
# what Compose will run: the last line that sets it; a value in double or single quotes is what is between them;
# an unquoted one ends before ` #`, and its spaces either side are not part of it. The key is matched as text,
# never as a pattern. (Laravel takes the first of two lines that set a key, Compose the last: set_env leaves one.)
env_value() {
    [ -f "${2:-$ENV_FILE}" ] || return 0
    awk -v key="$1" '
        index($0, key "=") == 1 { found = 1; value = substr($0, length(key) + 2) }
        END {
            if (!found) exit
            quote = substr(value, 1, 1)
            if ((quote == "\"" || quote == "\047") && (end = index(substr(value, 2), quote)) > 0) {
                value = substr(value, 2, end - 1)
            } else {
                if ((comment = index(value, " #")) > 0) value = substr(value, 1, comment - 1)
                sub(/^[ \t]+/, "", value)
                sub(/[ \t]+$/, "", value)
            }
            print value
        }
    ' "${2:-$ENV_FILE}"
}

# Set KEY to VALUE: in place where the key is already there, and every later line that sets it removed, so the
# file says one thing to Compose and Laravel alike. A commented line with exactly one space (`# KEY=`) is a
# placeholder `.env.example` ships for a value whose working default is unset, and is replaced; the indented
# examples in the prose above it are not, so the documentation survives. Otherwise the line is added at the end.
# A value with a line break in it is refused: it would be a second line, setting whatever it says.
set_env() {
    case "$2" in *'
'*)
        printf 'The value for %s has a line break in it; %s was not changed.\n' "$1" "$ENV_FILE" >&2
        return 1
        ;;
    esac
    kern_env_rewrite set "$1" "$2"
}

# Remove every line that sets KEY.
unset_env() {
    kern_env_rewrite unset "$1" ''
}

# add_missing_env RELEASE EXCEPT TEMPLATE... — add every variable a template sets that the file does not mention,
# with the comment above it, at the end, under one line naming RELEASE. What an update needs: a release reads its
# settings with no defaults in code, and the file was written from the templates of the release it was installed
# with. EXCEPT is a space-separated list of names never added (the installation's own, which a template's default
# would get wrong). A template that is not a file is passed over.
#
# Nothing already in the file changes, and "mentions" is wide on purpose, so a setting someone removed by turning
# it into a comment stays removed: `KEY=`, `export KEY=`, ` KEY =`, and any of those behind `#`, `##` or `# `. A
# setting deleted outright is not mentioned, and comes back. The names added are listed on standard output,
# never the values.
add_missing_env() {
    release="$1"
    except="$2"
    shift 2
    # Keep the templates that are files: each argument is looked at once, the ones kept go back on the end.
    given=$#
    while [ "$given" -gt 0 ]; do
        [ ! -f "$1" ] || set -- "$@" "$1"
        shift
        given=$((given - 1))
    done
    kern_env_rewrite add "$except" "$release" "$@"
}

# The database's memory for the workspaces switched on. The companies register is about 3 GB of table and index;
# at the 1 GB a fresh installation gives Postgres, every pass over it reads from disk, and the nightly ONRC import
# outran its time limit. With Companies on and the database run here, the default — or no value, which compose reads as the default — becomes
# KERN_POSTGRES_COMPANIES_MEMORY. A value anyone chose is left alone, and nothing is lowered when Companies goes off.
# Prints what it changed, if anything.
KERN_POSTGRES_DEFAULT_MEMORY=1024M
KERN_POSTGRES_COMPANIES_MEMORY=3072M
size_postgres_for_workspaces() {
    # Only for a database this installation runs (its compose file listed); none at all is one being installed.
    case ":$(env_value COMPOSE_FILE):" in
        :: | *:compose.services/postgres.yaml:*) ;;
        *) return 0 ;;
    esac
    case ",$(env_value KERN_WORKSPACES)," in
        *,companies,*) ;;
        *) return 0 ;;
    esac
    case "$(env_value POSTGRES_MEMORY_LIMIT)" in
        '' | "$KERN_POSTGRES_DEFAULT_MEMORY") ;;
        *) return 0 ;;
    esac
    # `|| return`: called as `x="$(…)" || die`, a shell like bash runs this without errexit.
    set_env POSTGRES_MEMORY_LIMIT "$KERN_POSTGRES_COMPANIES_MEMORY" || return 1
    printf 'POSTGRES_MEMORY_LIMIT=%s (Companies needs its register in memory)\n' "$KERN_POSTGRES_COMPANIES_MEMORY"
}

# The one writer of the environment file, which holds every credential the installation has.
#
# - One at a time: a lock beside the file (KERN_ENV_LOCK_WAIT seconds to get it), so update.sh, workspace.sh and
#   router.sh never write over each other's change.
# - The value arrives through the environment rather than as an awk `-v`, which would read a backslash in a
#   password as an escape, and is never interpolated into a pattern.
# - The new text is written to a private copy beside the file (umask 077, the same filesystem) and then copied
#   *into* the file, not moved over it: the file keeps its inode, owner and mode, and a container that has it
#   mounted sees the change. A second private copy holds the old text until that has worked, and is put back if
#   it did not (a full disk); a signal waits until the copy is done.
# - In a subshell, with traps of its own: the caller's are untouched, and whatever ends it, the copies and the
#   lock go with it. Kept only if putting the old text back failed, and then said where it is.
kern_env_rewrite() (
    lock="$ENV_FILE.lock"
    tries=0
    until mkdir "$lock" 2>/dev/null; do
        tries=$((tries + 1))
        if [ "$tries" -ge "${KERN_ENV_LOCK_WAIT:-30}" ]; then
            printf '%s is being changed by another run (or one stopped half-way: remove %s once nothing is running).\n' "$ENV_FILE" "$lock" >&2
            exit 1
        fi
        sleep 1
    done
    new=''
    old=''
    names=''
    trap 'rm -f "$new" "$old" "$names"; rmdir "$lock" 2>/dev/null || true' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    umask 077

    new="$(mktemp "$ENV_FILE.XXXXXX")" && old="$(mktemp "$ENV_FILE.XXXXXX")" || exit 1
    if [ "$1" = add ]; then
        names="$(mktemp "$ENV_FILE.XXXXXX")" || exit 1
        release="$3"
        except="$2"
        shift 3
        # The file first: every name it sets, or holds a `# KEY=` placeholder for. Then each template: a comment
        # block is kept until the lines it explains, and printed once, before the first of them that is added.
        KERN_ENV_VALUE="$release" KERN_ENV_NAMES="$names" KERN_ENV_EXCEPT="$except" awk '
            BEGIN { n = split(ENVIRON["KERN_ENV_EXCEPT"], except, " "); for (i = 1; i <= n; i++) known[except[i]] = 1 }
            FILENAME == ARGV[1] {
                print
                # Whatever form the line takes, and commented out: see add_missing_env.
                line = $0
                # Behind `#`, `##` or `# `; not the indented examples in the prose of a comment (`#   KEY=`).
                sub(/^[ \t]*(#+ ?)*/, "", line)
                sub(/^export[ \t]+/, "", line)
                if (match(line, /^[A-Za-z_][A-Za-z0-9_]*[ \t]*=/)) {
                    name = substr(line, 1, RLENGTH - 1)
                    sub(/[ \t]+$/, "", name)
                    known[name] = 1
                }
                next
            }
            FNR == 1 { block = "" }
            /^#/ { if (!incomment) block = ""; block = block $0 "\n"; incomment = 1; next }
            { incomment = 0 }
            !/^[A-Za-z_][A-Za-z0-9_]*=/ { block = ""; next }
            {
                name = substr($0, 1, index($0, "=") - 1)
                # A comment explains the lines right below it: shown with the first of them that is added, and
                # never with a later one when the line it was written for was not added.
                if (name in known) { block = ""; next }
                known[name] = 1
                if (!added++) printf "\n# Added by the update to %s: new in that release, at its defaults.\n", ENVIRON["KERN_ENV_VALUE"]
                printf "%s", block
                block = ""
                print
                print name > ENVIRON["KERN_ENV_NAMES"]
            }
        ' "$ENV_FILE" "$@" > "$new" || exit 1
    else
        KERN_ENV_VALUE="$3" awk -v mode="$1" -v key="$2" '
            index($0, key "=") == 1 {
                if (mode == "set" && !written) { print key "=" ENVIRON["KERN_ENV_VALUE"]; written = 1 }
                next
            }
            mode == "set" && !written && index($0, "# " key "=") == 1 {
                print key "=" ENVIRON["KERN_ENV_VALUE"]
                written = 1
                next
            }
            { print }
            END { if (mode == "set" && !written) print key "=" ENVIRON["KERN_ENV_VALUE"] }
        ' "$ENV_FILE" > "$new" || exit 1
    fi
    cat "$ENV_FILE" > "$old" || exit 1

    trap '' INT TERM
    if ! cat "$new" > "$ENV_FILE"; then
        if cat "$old" > "$ENV_FILE"; then
            printf '%s could not be written; it is as it was.\n' "$ENV_FILE" >&2
        else
            printf '%s could not be written, nor put back. Its previous contents are in %s.\n' "$ENV_FILE" "$old" >&2
            old=''
        fi
        exit 1
    fi
    # Only once the file says so.
    [ -z "$names" ] || cat "$names"
)
