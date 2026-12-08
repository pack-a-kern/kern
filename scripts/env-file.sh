# shellcheck shell=sh
# Shared by the server scripts that read and write apps/api/.env (install.sh, update.sh, workspace.sh, router.sh)
# and by the Makefile. Sourced, not run: the caller sets ENV_FILE first.

# The value of KEY in FILE (default ENV_FILE), or nothing: the first line that sets it, as compose and Laravel
# read it, with one pair of surrounding quotes taken off. The key is matched as text, never as a pattern.
env_value() {
    [ -f "${2:-$ENV_FILE}" ] || return 0
    awk -v key="$1" '
        index($0, key "=") == 1 {
            value = substr($0, length(key) + 2)
            if (length(value) >= 2 && (value ~ /^".*"$/ || value ~ /^\047.*\047$/)) value = substr(value, 2, length(value) - 2)
            print value
            exit
        }
    ' "${2:-$ENV_FILE}"
}

# Remove every line that sets KEY, the same way set_env writes: copied into the file, so it keeps its inode,
# owner and mode, and a container that has it mounted sees the change.
unset_env() {
    _kern_env_tmp="$(umask 077 && mktemp "$ENV_FILE.XXXXXX")" || return 1
    if ! (umask 077 && awk -v key="$1" 'index($0, key "=") != 1' "$ENV_FILE" > "$_kern_env_tmp"); then
        rm -f "$_kern_env_tmp"
        return 1
    fi

    cat "$_kern_env_tmp" > "$ENV_FILE"
    rm -f "$_kern_env_tmp"
}

# Set one variable in the environment file, keeping the sentence above it that explains what it is.
#
# In place where the key is already there. A commented line with exactly one space (`# KEY=`) is a placeholder
# `.env.example` ships for a value whose working default is unset, and is replaced; the indented examples in the
# prose above it are not, so the documentation survives. Otherwise the line is added at the end.
#
# The value arrives through the environment rather than as an awk `-v`, which would read a backslash in a
# password as an escape, and is never interpolated into a pattern.
#
# The new text is written to a private temporary copy (a umask of its own, scoped to the subshell because a
# umask is inherited) and then copied *into* the file, not moved over it: the file keeps its inode, owner and
# mode — whatever the installation chose — and a container that has it mounted sees the change.
set_env() {
    # A name of its own beside the file (so on the same filesystem), so two runs never share one; removed when
    # the rewrite fails too. No trap: the scripts that source this set their own, which one here would replace.
    _kern_env_tmp="$(umask 077 && mktemp "$ENV_FILE.XXXXXX")" || return 1
    if ! (umask 077 && KERN_ENV_VALUE="$2" awk -v key="$1" '
        BEGIN { written = 0 }
        !written && (index($0, key "=") == 1 || index($0, "# " key "=") == 1) {
            print key "=" ENVIRON["KERN_ENV_VALUE"]
            written = 1
            next
        }
        { print }
        END { if (!written) print key "=" ENVIRON["KERN_ENV_VALUE"] }
    ' "$ENV_FILE" > "$_kern_env_tmp"); then
        rm -f "$_kern_env_tmp"
        return 1
    fi

    cat "$_kern_env_tmp" > "$ENV_FILE"
    rm -f "$_kern_env_tmp"
}
