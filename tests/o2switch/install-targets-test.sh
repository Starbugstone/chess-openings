#!/usr/bin/env bash
# Both targets side by side in one disposable hosting account.
set -euo pipefail
cd "$(dirname "$0")/../.."
account=$(mktemp -d /home/chess-targets-test-XXXXXX)
trap 'rm -rf "$account"' EXIT
php_bin=$(command -v php)
preprod="$account/apps/chess-openings-preprod"
production="$account/apps/chess-openings"
install_target() { bash scripts/deploy/install-target.sh "$1" "$2" "$php_bin"; }
snapshot() { (cd "$1" && find . -type f -exec sha256sum {} + | sort && find . -printf '%p %m %l\n' | sort); }
refuse() {
  local expected=$1 before
  shift
  before=$(snapshot "$account")
  if "$@" > /tmp/chess-target-refusal 2>&1; then printf 'Expected a refusal: %s\n' "$*" >&2; exit 1; fi
  grep -Fq "$expected" /tmp/chess-target-refusal
  [[ "$(snapshot "$account")" == "$before" ]] || { printf 'A refused installation changed files: %s\n' "$*" >&2; exit 1; }
}

# An installation made with the original command, configured by its operator.
bash scripts/deploy/install.sh "$production" > /dev/null
python3 - "$production" "$php_bin" <<'PY'
import json, pathlib, sys
root, php = sys.argv[1:]
p = pathlib.Path(root) / 'control/config.json'
v = json.loads(p.read_text())
v.update(root=root, repository_path=root + '-operator-checkout', url='https://chessopening.starbugstone.com', php_bin=php, token_file=root + '/shared/github-token')
v.update(custom_build_script=root + '/control/build.sh', custom_prepare_script=root + '/control/prepare.sh')
p.write_text(json.dumps(v))
PY
printf 'APP_SECRET=operator-owned\n' > "$production/shared/.env.local"
printf 'operator_token\n' > "$production/shared/github-token"
chmod 600 "$production/shared/github-token"
touch "$production/state/enabled"
before=$(snapshot "$production")
bash scripts/deploy/install.sh "$production" > /dev/null
[[ "$(snapshot "$production")" == "$before" ]]
install_target production "$production" > /dev/null
[[ "$(snapshot "$production")" == "$before" ]]

install_target preprod "$preprod" > /dev/null
[[ "$(snapshot "$production")" == "$before" ]]
[[ ! -e "$preprod/state/enabled" && ! -e "$preprod/shared/github-token" ]]
python3 - "$account" <<'PY'
import json, pathlib, re, sys
account = pathlib.Path(sys.argv[1])
root = account / 'apps/chess-openings-preprod'
config = json.loads((root / 'control/config.json').read_text())
production = json.loads((account / 'apps/chess-openings/control/config.json').read_text())
assert config['branch'] == 'develop' and config['url'] == 'https://preprod.chessopening.starbugstone.com'
assert config['repository_path'] == f'{account}/repositories/chess-openings-preprod'
for key in ['root', 'repository_path', 'branch', 'url', 'token_file', 'custom_build_script', 'custom_prepare_script']:
    assert config[key] != production[key], f'{key} must not be shared'
for key in ['root', 'token_file', 'custom_build_script', 'custom_prepare_script']:
    assert (config[key] + '/').startswith(f'{root}/'), f'{key} must stay inside the preprod root'
env = (root / 'shared/.env.local').read_text()
assert 'SITE_STAGE=preprod\n' in env and 'MAILER_DSN="null://null"\n' in env and f"DEFAULT_URI={config['url']}\n" in env
assert re.search(r'^APP_SECRET=[a-f0-9]{64}$', env, re.M), 'Each target gets its own secret'
for private in ['control/config.json', 'shared/.env.local']:
    assert (root / private).stat().st_mode & 0o777 == 0o600
PY
# Updating preprod keeps its configuration, secrets and polling state too.
touch "$preprod/state/enabled"
preprod_before=$(snapshot "$preprod")
install_target preprod "$preprod" > /dev/null
[[ "$(snapshot "$preprod")" == "$preprod_before" ]]

refuse 'must end in -preprod' install_target preprod "$production"
refuse 'must end in -preprod' install_target production "$preprod"
refuse 'Choose preprod or production' install_target staging "$preprod"
sed -i 's/"branch": "develop"/"branch": "main"/' "$preprod/control/config.json"
refuse 'Existing branch does not match' install_target preprod "$preprod"
sed -i 's/"branch": "main"/"branch": "develop"/; s#repositories/chess-openings-preprod#repositories/chess-openings#' "$preprod/control/config.json"
refuse 'Existing repository_path does not match' install_target preprod "$preprod"
rm -f /tmp/chess-target-refusal
echo 'Target installer passed: existing production untouched, isolated preprod, preserved updates and refused mix-ups.'
