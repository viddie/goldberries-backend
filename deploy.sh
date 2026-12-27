#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="$ROOT_DIR/.env"
FRONTEND_DIR="$ROOT_DIR/../frontend"
FRONTEND_KEEP_DAYS=30
READ_APP_VERSION="$(
  cat <<'EOF'
export LC_ALL=C
bundle="$(grep -oE 'static/js/main\.[^"]+\.js' index.html 2>/dev/null | head -n 1)"
if [ -f "$bundle" ]; then
  variable="$(grep -oE 'ns\}\}\.json\?v=(\$\{|"\.concat\()[A-Za-z0-9_$]+' "$bundle" | head -n 1 | grep -oE '[A-Za-z0-9_$]+$')"
  grep -oE '[ ,;][A-Za-z0-9_$]+="[0-9]+\.[0-9]+\.[0-9]+[^"]*"' "$bundle" | cut -c 2- | tr -d '"' |
    awk -F = -v name="$variable" '$1 == name { print $2; exit }'
fi
true
EOF
)"

usage() {
  cat <<EOF
Usage: ./deploy.sh [--frontend] [--commit] [--clean] [--host <host>] [--path <path>]

Compares the local files with the files on the server and lists the differences.
Nothing is changed on the server unless --commit is given.

  --frontend      Deploy the frontend instead of the backend. Uses the existing build in
                  ../frontend/build, so run "npm run build" there first
  --commit        Upload all files that are new or changed
  --clean         With --commit: also delete files that only exist on the server
                  Without --commit: only preview what would be deleted
                  With --frontend: only files that have been unused for $FRONTEND_KEEP_DAYS days
  --host <host>   SSH host, e.g. user@example.com or an alias from ~/.ssh/config
  --path <path>   Absolute path of the project on the server
  -h, --help      Show this help

Host and path can also be set as DEPLOY_HOST and DEPLOY_PATH, either in the
environment or in .env. Files listed in .ignore-deploy (backend) or
.ignore-deploy-frontend (frontend) are never compared, uploaded or deleted.

Only files inside of the deployed project's own top level folders can be deleted,
e.g. api and embed for the backend, or static and locales for the frontend.
Everything else in the target path is left alone.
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

run_remote() {
  ssh "${SSH_OPTIONS[@]}" "$HOST" "cd $(printf '%q' "$TARGET_PATH") && $1"
}

print_warning() {
  echo "${YELLOW}Warning: $1${RESET}"
}

print_version_info() {
  local package_version file translation_count=0
  package_version="$(sed -nE 's/^  "version": "([^"]+)".*/\1/p' "$FRONTEND_DIR/package.json")"
  for file in "${new_files[@]}" "${changed_files[@]}"; do
    if [[ "$file" == locales/*.json ]]; then
      translation_count=$((translation_count + 1))
    fi
  done

  if [[ -n "$build_version" && "$package_version" != "$build_version" ]]; then
    print_warning "package.json has version $package_version, but the build still has $build_version. Run 'npm run build' to update it."
  fi

  if [[ -z "$build_version" || -z "$live_version" ]]; then
    print_warning "Could not compare the app versions (server: ${live_version:-unknown}, build: ${build_version:-unknown})."
  elif [[ "$build_version" != "$live_version" ]]; then
    echo "${CYAN}App version: $live_version on the server, $build_version in the build${RESET}"
  elif ((upload_count == 0)); then
    echo "${CYAN}App version: $live_version on the server and in the build${RESET}"
  else
    print_warning "This update does not change the app version ($live_version)."
    if ((translation_count > 0)); then
      print_warning "$translation_count translation file(s) differ, but browsers may keep using their cached ones. Increase the version in package.json and rebuild to avoid that."
    fi
  fi
}

FRONTEND=false
COMMIT=false
CLEAN=false
HOST="${DEPLOY_HOST:-$(read_env_value DEPLOY_HOST)}"
TARGET_PATH="${DEPLOY_PATH:-$(read_env_value DEPLOY_PATH)}"

while (($# > 0)); do
  case "$1" in
    --frontend) FRONTEND=true ;;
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

if $FRONTEND; then
  LABEL="Frontend"
  SOURCE="$FRONTEND_DIR/build/"
  IGNORE_FILE="$ROOT_DIR/.ignore-deploy-frontend"
  [[ -f "$SOURCE/index.html" ]] || die "No frontend build found in $SOURCE. Run 'npm run build' in the frontend first"
else
  LABEL="Backend"
  SOURCE="$ROOT_DIR/"
  IGNORE_FILE="$ROOT_DIR/.ignore-deploy"
fi

[[ -n "$HOST" ]] || die "No host given. Use --host or set DEPLOY_HOST in .env"
[[ "$HOST" != -* ]] || die "Invalid host '$HOST'"
[[ -n "$TARGET_PATH" ]] || die "No target path given. Use --path or set DEPLOY_PATH in .env"
[[ "$TARGET_PATH" == /*[!/]* ]] || die "The target path must be absolute and can't be '/'"
[[ -f "$IGNORE_FILE" ]] || die "$IGNORE_FILE is missing"
command -v rsync >/dev/null || die "rsync is not installed locally"

TARGET_PATH="${TARGET_PATH%/}"

RED='' GREEN='' YELLOW='' CYAN='' RESET=''
if [[ -t 1 ]]; then
  RED=$'\e[31m' GREEN=$'\e[32m' YELLOW=$'\e[33m' CYAN=$'\e[36m' RESET=$'\e[0m'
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
DESTINATION="$HOST:$TARGET_PATH/"

echo "Comparing the ${LABEL,,} with $HOST:$TARGET_PATH ..."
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

files_to_delete=("${server_only_files[@]}")
superseded_files=()
kept_files=()
if $FRONTEND && ((${#server_only_files[@]} > 0)); then
  live_manifest="$(run_remote "cat asset-manifest.json 2>/dev/null || true" </dev/null)" || die "Reading the live asset-manifest.json failed"
  old_files="$(printf './%s\0' "${server_only_files[@]}" |
    run_remote "xargs -0 -r sh -c 'find \"\$@\" -maxdepth 0 -mtime +$((FRONTEND_KEEP_DAYS - 1)) 2>/dev/null || true' sh")" || die "Reading the file ages failed"

  files_to_delete=()
  for file in "${server_only_files[@]}"; do
    if [[ "$live_manifest" == *"\"/$file\""* ]]; then
      superseded_files+=("$file")
      kept_files+=("$file")
    elif [[ $'\n'"$old_files"$'\n' == *$'\n'"./$file"$'\n'* ]]; then
      files_to_delete+=("$file")
    else
      kept_files+=("$file")
    fi
  done
fi

print_files "New files, not on the server yet" "$GREEN" "+" "${new_files[@]}"
print_files "Changed files" "$YELLOW" "~" "${changed_files[@]}"
if $FRONTEND; then
  print_files "Unused files, kept until they have been unused for $FRONTEND_KEEP_DAYS days" "" "=" "${kept_files[@]}"
  print_files "Unused files, older than $FRONTEND_KEEP_DAYS days" "$RED" "-" "${files_to_delete[@]}"
else
  print_files "Backend files that only exist on the server" "$RED" "-" "${files_to_delete[@]}"
fi

upload_count=$((${#new_files[@]} + ${#changed_files[@]}))
delete_count=${#files_to_delete[@]}

echo
echo "Summary: ${#new_files[@]} new, ${#changed_files[@]} changed, ${#server_only_files[@]} only on the server"

if $FRONTEND; then
  newer_files="$(find "$FRONTEND_DIR"/{src,public,package.json,.env.production} -type f -newer "$SOURCE/index.html" 2>/dev/null | wc -l)" || true
  if ((newer_files > 0)); then
    print_warning "$newer_files frontend source file(s) are newer than the build. Run 'npm run build' to include them."
  fi

  build_version="$(cd "$SOURCE" && sh -c "$READ_APP_VERSION")" || die "Reading the app version of the build failed"
  live_version="$(run_remote "$READ_APP_VERSION" </dev/null)" || die "Reading the app version on the server failed"
  print_version_info
fi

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

echo "Deploying ..."
if $FRONTEND; then
  if ((${#superseded_files[@]} > 0)); then
    printf './%s\0' "${superseded_files[@]}" | run_remote "xargs -0 -r touch -c" || die "Marking the replaced files as unused failed, nothing was uploaded"
  fi
  "${RSYNC[@]}" --exclude=/index.html "$SOURCE" "$DESTINATION" || die "Deploying failed, index.html was not updated and still points to the previous build"
elif $CLEAN; then
  RSYNC+=(--delete-after)
fi
"${RSYNC[@]}" "$SOURCE" "$DESTINATION" || die "Deploying failed, the server may be partially updated"

if $FRONTEND && $CLEAN && ((delete_count > 0)); then
  printf './%s\0' "${files_to_delete[@]}" | run_remote "xargs -0 -r rm -f" || die "The new files were uploaded, but deleting the unused files failed"
fi

echo "Uploaded $upload_count file(s)."
if $CLEAN; then
  echo "Deleted $delete_count file(s)."
fi

if $FRONTEND; then
  deployed_version="$(run_remote "$READ_APP_VERSION" </dev/null)" || die "The deploy finished, but reading the app version on the server failed"
  if [[ "$deployed_version" != "$live_version" ]]; then
    echo "${GREEN}App version changed from ${live_version:-unknown} to ${deployed_version:-unknown}.${RESET}"
  else
    echo "App version is still ${deployed_version:-unknown}."
  fi
fi
