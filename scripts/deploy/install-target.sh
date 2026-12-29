#!/usr/bin/env bash
# Install or update one hosting target. Never clones, deploys or enables polling.
set +x
set -euo pipefail
usage='Usage: install-target.sh preprod|production /home/ACCOUNT/apps/SITE /absolute/php'
target=${1:?$usage}
root=${2:?$usage}
php_bin=${3:?$usage}
if [[ "$php_bin" != /* || ! -x "$php_bin" ]]; then
  printf '%s\n' 'Supply an absolute executable PHP path.' >&2
  exit 1
fi
script_dir=$(cd "$(dirname "$0")" && pwd)
targets="$script_dir/../o2switch/target.php"
"$php_bin" "$targets" check "$target" "$root" "$php_bin"
bash "$script_dir/install.sh" "$root"
"$php_bin" "$targets" configure "$target" "$root" "$php_bin"
printf 'The %s target is installed in %s. Complete shared/.env.local and shared/github-token, then run check.\n' "$target" "$root"
