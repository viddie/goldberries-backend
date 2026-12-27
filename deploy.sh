#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="$ROOT_DIR/.env"
IGNORE_FILE="$ROOT_DIR/.ignore-deploy"

usage() {
  cat <<EOF
Usage: ./deploy.sh [--commit] [--clean] [--host <host>] [--path <path>]

Compares the local files with the files on the server and lists the differences.
Nothing is changed on the server unless --commit is given.

  --commit        Upload all files that are new or changed
  --clean         With --commit: also delete backend files that only exist on the server
                  Without --commit: only preview what would be deleted
  --host <host>   SSH host, e.g. user@example.com or an alias from ~/.ssh/config
  --path <path>   Absolute path of the project on the server
  -h, --help      Show this help

Host and path can also be set as DEPLOY_HOST and DEPLOY_PATH, either in the
environment or in .env. Files listed in .ignore-deploy are never compared,
uploaded or deleted.

Only files inside of the backend's own top level folders (e.g. api, embed) can be
deleted. Everything else in the target path, like the frontend, is left alone.
EOF
}

die() {
  echo "Error: $1" >&2
  exit 1
}

read_env_value() {
  [[ -f "$ENV_FILE" ]] || return 0
  local value
  value="$(sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$ENV_FILE" | tail -n 1)"
  value="${value%$'\r'}"
  value="${value%"${value##*[![:space:]]}"}"
  if [[ "$value" =~ ^\"(.*)\"$ || "$value" =~ ^\'(.*)\'$ ]]; then
    value="${BASH_REMATCH[1]}"
  fi
  printf '%s' "$value"
}

print_files() {
  local title="$1" color="$2" marker="$3"
  shift 3
  (($# > 0)) || return 0
  printf '\n%s (%d):\n' "$title" "$#"
  printf "  ${color}${marker} %s${RESET}\n" "$@"
}

COMMIT=false
CLEAN=false
HOST="${DEPLOY_HOST:-$(read_env_value DEPLOY_HOST)}"
TARGET_PATH="${DEPLOY_PATH:-$(read_env_value DEPLOY_PATH)}"

while (($# > 0)); do
  case "$1" in
    --commit) COMMIT=true ;;
    --clean) CLEAN=true ;;
    --host)
      [[ -n "${2:-}" ]] || die "--host needs a value"
      HOST="$2"
      shift
      ;;
    --path)
      [[ -n "${2:-}" ]] || die "--path needs a value"
      TARGET_PATH="$2"
      shift
      ;;
    -h | --help)
      usage
      exit 0
      ;;
    *)
      usage >&2
      die "Unknown argument '$1'"
      ;;
  esac
  shift
done

[[ -n "$HOST" ]] || die "No host given. Use --host or set DEPLOY_HOST in .env"
[[ "$HOST" != -* ]] || die "Invalid host '$HOST'"
[[ -n "$TARGET_PATH" ]] || die "No target path given. Use --path or set DEPLOY_PATH in .env"
[[ "$TARGET_PATH" == /*[!/]* ]] || die "The target path must be absolute and can't be '/'"
[[ -f "$IGNORE_FILE" ]] || die "$IGNORE_FILE is missing"
command -v rsync >/dev/null || die "rsync is not installed locally"

TARGET_PATH="${TARGET_PATH%/}"

RED='' GREEN='' YELLOW='' RESET=''
if [[ -t 1 ]]; then
  RED=$'\e[31m' GREEN=$'\e[32m' YELLOW=$'\e[33m' RESET=$'\e[0m'
fi

SOCKET_DIR="$(mktemp -d)"
SSH_OPTIONS=(-o ControlMaster=auto -o "ControlPath=$SOCKET_DIR/ssh" -o ControlPersist=60)

close_connection() {
  ssh "${SSH_OPTIONS[@]}" -O exit "$HOST" 2>/dev/null || true
  rm -rf "$SOCKET_DIR"
}
trap close_connection EXIT

check_status=0
ssh "${SSH_OPTIONS[@]}" "$HOST" "command -v rsync >/dev/null || exit 10; test -d $(printf '%q' "$TARGET_PATH") || exit 11" || check_status=$?
case "$check_status" in
  0) ;;
  10) die "rsync is not installed on $HOST" ;;
  11) die "Directory $TARGET_PATH does not exist on $HOST" ;;
  *) die "Could not connect to $HOST" ;;
esac

RSYNC=(rsync -rlcz -e "ssh -o ControlMaster=no -o 'ControlPath=$SOCKET_DIR/ssh'" --secluded-args "--exclude-from=$IGNORE_FILE" "--filter=protect /*")
SOURCE="$ROOT_DIR/"
DESTINATION="$HOST:$TARGET_PATH/"

echo "Comparing with $HOST:$TARGET_PATH ..."
changes="$("${RSYNC[@]}" --dry-run --delete --out-format='%i %n' "$SOURCE" "$DESTINATION")" || die "Comparing the files failed"

new_files=()
changed_files=()
server_only_files=()
while IFS= read -r line; do
  [[ -n "$line" && "$line" != */ ]] || continue
  flags="${line%% *}"
  file="${line:12}"
  case "$flags" in
    \*deleting) server_only_files+=("$file") ;;
    ??+++*) new_files+=("$file") ;;
    \<* | c*) changed_files+=("$file") ;;
  esac
done <<<"$changes"

print_files "New files, not on the server yet" "$GREEN" "+" "${new_files[@]}"
print_files "Changed files" "$YELLOW" "~" "${changed_files[@]}"
print_files "Backend files that only exist on the server" "$RED" "-" "${server_only_files[@]}"

upload_count=$((${#new_files[@]} + ${#changed_files[@]}))
delete_count=${#server_only_files[@]}

echo
echo "Summary: ${#new_files[@]} new, ${#changed_files[@]} changed, $delete_count only on the server"

if ! $COMMIT; then
  if $CLEAN; then
    echo "Dry run. --commit --clean would upload $upload_count and delete $delete_count file(s)."
  elif ((upload_count > 0)); then
    echo "Dry run. Use --commit to upload $upload_count file(s)."
  fi
  exit 0
fi

if ((upload_count == 0)) && ! { $CLEAN && ((delete_count > 0)); }; then
  echo "Nothing to do."
  exit 0
fi

if $CLEAN; then
  RSYNC+=(--delete-after)
fi

echo "Deploying ..."
"${RSYNC[@]}" "$SOURCE" "$DESTINATION" || die "Deploying failed, the server may be partially updated"

echo "Uploaded $upload_count file(s)."
if $CLEAN; then
  echo "Deleted $delete_count file(s)."
fi
