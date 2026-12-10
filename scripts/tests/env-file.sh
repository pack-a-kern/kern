#!/bin/sh
# scripts/env-file.sh: how it reads the environment file (as Docker Compose does) and how it writes it (one line
# per key, the file's inode kept, nothing left beside it, one writer at a time), and what an update adds to it.
# No Docker. `make test-env-file`.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT INT TERM
ENV_FILE="$WORK/.env"
# shellcheck source=scripts/env-file.sh
. "$ROOT/scripts/env-file.sh"

FAILED=0
check() {
    if [ "$2" = "$3" ]; then
        printf '  ok    %s\n' "$1"
    else
        printf '  FAIL  %s: expected [%s], got [%s]\n' "$1" "$3" "$2"
        FAILED=1
    fi
}

# Every awk this may meet: the one on PATH, and mawk (Debian's and Ubuntu's default) when it is installed.
AWKS='awk'
! command -v mawk >/dev/null 2>&1 || AWKS="awk mawk"

for which in $AWKS; do
    mkdir -p "$WORK/bin-$which"
    ln -sf "$(command -v "$which")" "$WORK/bin-$which/awk"
    read_with() { PATH="$WORK/bin-$which:$PATH" env_value "$@"; }
    printf '\nReading, with %s\n' "$which"

    cat > "$ENV_FILE" <<'ENV'
PLAIN=value
DOUBLE="two words"
SINGLE='it is # not a comment'
COMMENTED=20000 # the default
SPACED=  padded  
QUOTED_THEN_COMMENT="a" # c
UNCLOSED="a.example
REPEATED=first
REPEATED=last
EMPTY=
A.C=dot
ABC=letters
WITH_EQUALS=a=b
ENV
    check 'a plain value' "$(read_with PLAIN)" value
    check 'double quotes come off' "$(read_with DOUBLE)" 'two words'
    check 'inside single quotes, # is text' "$(read_with SINGLE)" 'it is # not a comment'
    check 'an unquoted value ends before #' "$(read_with COMMENTED)" 20000
    check '… and its spaces either side are not part of it' "$(read_with SPACED)" padded
    check 'a quoted value is what is between the quotes' "$(read_with QUOTED_THEN_COMMENT)" a
    check 'an unclosed quote is kept, as Compose keeps it' "$(read_with UNCLOSED)" '"a.example'
    check 'the last line wins, as in Compose' "$(read_with REPEATED)" last
    check 'an empty value is empty' "$(read_with EMPTY)" ''
    check 'the key is text, not a pattern' "$(read_with A.C)" dot
    check '… so A.C does not find ABC' "$(read_with A.B)" ''
    check 'an = in the value stays' "$(read_with WITH_EQUALS)" a=b
    check 'a key that is not there is nothing' "$(read_with MISSING)" ''
    check 'another file can be read' "$(printf 'X=1\n' > "$WORK/other"; read_with X "$WORK/other")" 1
    check 'a file that is not there is nothing' "$(read_with X "$WORK/nowhere")" ''
done

printf '\nWriting\n'

cat > "$ENV_FILE" <<'ENV'
# The address.
APP_URL=https://old.example
# A placeholder:
# MAIL_HOST=
APP_URL=https://duplicate.example
KEEP=me
ENV
chmod 640 "$ENV_FILE"
inode_before="$(stat -c %i "$ENV_FILE")"

set_env APP_URL 'https://new.example'
check 'set_env writes the value' "$(env_value APP_URL)" https://new.example
check '… in one line, the repeat gone' "$(grep -c '^APP_URL=' "$ENV_FILE")" 1
check '… where the first one was, under its sentence' "$(sed -n 2p "$ENV_FILE")" APP_URL=https://new.example
set_env MAIL_HOST mail.example
check 'a placeholder is replaced' "$(grep -c 'MAIL_HOST' "$ENV_FILE")" 1
# A backslash, a dollar and a quote, written as they are (not expanded: these are the characters that matter).
# shellcheck disable=SC2016
set_env PASSWORD 'a\b$c"d'
# shellcheck disable=SC2016
check 'a value is written as given, backslash and all' "$(sed -n 's/^PASSWORD=//p' "$ENV_FILE")" 'a\b$c"d'
# shellcheck disable=SC2016
check 'a new key is added at the end' "$(tail -n 1 "$ENV_FILE")" 'PASSWORD=a\b$c"d'
check 'a value with a line break is refused' "$(set_env INJECTED "$(printf 'x\nAPP_KEY=stolen')" 2>/dev/null && echo written || echo refused)" refused
check '… and nothing of it is written' "$(grep -c 'stolen\|INJECTED' "$ENV_FILE" || true)" 0
unset_env KEEP
check 'unset_env removes the key' "$(grep -c '^KEEP=' "$ENV_FILE" || true)" 0
check 'the file keeps its inode' "$(stat -c %i "$ENV_FILE")" "$inode_before"
check '… and its mode' "$(stat -c %a "$ENV_FILE")" 640
check 'no copy or lock is left beside it' "$(find "$WORK" -maxdepth 1 -name '.env.*' | wc -l | tr -d ' ')" 0

mkdir "$ENV_FILE.lock"
check 'another writer holding the lock: refused, not written over' \
    "$(KERN_ENV_LOCK_WAIT=1 set_env APP_URL https://racing.example 2>/dev/null && echo written || echo refused)" refused
check '… and the file is as it was' "$(env_value APP_URL)" https://new.example
check '… and the lock is still that writer'"'"'s' "$([ -d "$ENV_FILE.lock" ] && echo held)" held
rmdir "$ENV_FILE.lock"

# A writer stopped by a signal leaves neither the lock nor a copy of the credentials.
sh -c '
    ENV_FILE="$1"; . "$2"
    mkdir -p "$3"; printf "#!/bin/sh\nsleep 2\nexec %s \"\$@\"\n" "$(command -v awk)" > "$3/awk"; chmod +x "$3/awk"
    PATH="$3:$PATH" set_env APP_URL https://stopped.example
' sh "$ENV_FILE" "$ROOT/scripts/env-file.sh" "$WORK/slow" &
writer=$!
sleep 1
# The writer's own subshell, which is what a signal to the run reaches: it is mid-rewrite, under the lock.
pkill -TERM -P "$writer" 2>/dev/null || true
wait "$writer" 2>/dev/null || true
sleep 3
check 'a writer stopped half-way leaves no lock' "$([ -d "$ENV_FILE.lock" ] && echo held || echo free)" free
check '… no copy of the file' "$(find "$WORK" -maxdepth 1 -name '.env.*' | wc -l | tr -d ' ')" 0
check '… and the file as it was' "$(env_value APP_URL)" https://new.example

# An update adds what a newer release's templates set and the file does not mention — and nothing else.
for which in $AWKS; do
    printf '\nAdding what a release added, with %s\n' "$which"
    add_with() { PATH="$WORK/bin-$which:$PATH" add_missing_env "$@"; }
    cat > "$ENV_FILE" <<'ENV'
APP_KEY=base64:kept$as\it=is
# A placeholder: unset is this one's value.
# KERN_EDGE_TLS=
KERN_WORKSPACES=taxos,companies
ENV
    cat > "$WORK/app.env.example" <<'ENV'
# --- the application
# Its key.
APP_KEY=

KERN_WORKSPACES=taxos
# KERN_EDGE_TLS=

# How long a page may take.
#   PAGE_SECONDS=30 is an example in the prose, not a line.
PAGE_SECONDS=30
PAGE_RETRIES=2
ENV
    cat > "$WORK/package.env.example" <<'ENV'
# Each search's limit.
SEARCH_LIMIT=25
# Set twice across the templates: added once, the first.
PAGE_SECONDS=99
ENV
    inode_before="$(stat -c %i "$ENV_FILE")"
    mode_before="$(stat -c %a "$ENV_FILE")"
    added="$(add_with 2.9.1 "$WORK/app.env.example" "$WORK/package.env.example")"
    check 'the names added are listed, nothing else' "$added" 'PAGE_SECONDS
PAGE_RETRIES
SEARCH_LIMIT'
    # shellcheck disable=SC2016 # the $ is the point: a value that must come through as text.
    check 'a value already set is untouched, backslash and all' "$(env_value APP_KEY)" 'base64:kept$as\it=is'
    check 'a setting already chosen is not reset to the default' "$(env_value KERN_WORKSPACES)" taxos,companies
    check 'a placeholder counts as mentioned' "$(grep -c '^KERN_EDGE_TLS=' "$ENV_FILE")" 0
    check 'a new setting comes at its default' "$(env_value PAGE_SECONDS)" 30
    check '… once, though two templates set it' "$(grep -c '^PAGE_SECONDS=' "$ENV_FILE")" 1
    check '… with the comment that explains it, once for the two it explains' "$(sed -n '/^# Added by/,$p' "$ENV_FILE")" '# Added by the update to 2.9.1: new in that release, at its defaults.
# How long a page may take.
#   PAGE_SECONDS=30 is an example in the prose, not a line.
PAGE_SECONDS=30
PAGE_RETRIES=2
# Each search'"'"'s limit.
SEARCH_LIMIT=25'
    check 'the file keeps its inode' "$(stat -c %i "$ENV_FILE")" "$inode_before"
    check '… and its mode' "$(stat -c %a "$ENV_FILE")" "$mode_before"
    before="$(cat "$ENV_FILE")"
    check 'a second update adds nothing' "$(add_with 2.9.2 "$WORK/app.env.example" "$WORK/package.env.example")" ''
    check '… and leaves the file as it was' "$(cat "$ENV_FILE")" "$before"
    check 'no lock and no copy is left beside it' "$(find "$WORK" -maxdepth 1 -name '.env.*' | wc -l | tr -d ' ')" 0
done

if [ "$FAILED" -ne 0 ]; then
    printf '\nThe environment file helpers are wrong.\n' >&2
    exit 1
fi
printf '\nAll good.\n'
