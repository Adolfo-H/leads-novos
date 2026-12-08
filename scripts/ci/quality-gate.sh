#!/usr/bin/env bash
# Homologacao em copia descartavel. Nenhum comando Laravel usa o container operacional.
set -euo pipefail
umask 077
HERE="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
ROOT="$(cd "$HERE/../.." && pwd -P)"
MODE=index
INCLUDE=""
OVERLAY=""
RESULT=""
while (( $# )); do
    case "$1" in
        --project) ROOT="$(realpath "$2")"; shift 2 ;;
        --worktree) MODE=worktree; shift ;;
        --index) MODE=index; shift ;;
        --include) INCLUDE="$(realpath "$2")"; shift 2 ;;
        --overlay) OVERLAY="$(realpath "$2")"; shift 2 ;;
        --result) RESULT="$(realpath -m "$2")"; shift 2 ;;
        *) echo "Opcao desconhecida: $1" >&2; exit 2 ;;
    esac
done
if [[ "$MODE" != worktree && ( -n "$OVERLAY" || -n "$INCLUDE" || -n "$RESULT" ) ]]; then
    echo 'Use --worktree para homologar um overlay com inclusoes explicitas.' >&2; exit 2
fi
if [[ -n "$RESULT" && ( -z "$OVERLAY" || -e "$RESULT" || "$RESULT" == "$ROOT" || "$RESULT" == "$ROOT/"* ) ]]; then
    echo 'O resultado deve ser novo, externo ao projeto e associado ao overlay.' >&2; exit 2
fi
cd "$ROOT"
command -v docker >/dev/null
command -v python3 >/dev/null
# Somente identifica a imagem local; nao usa compose exec, up, down ou restart.
CID=$(docker compose ps -q laravel.test)
[[ -n "$CID" && "$CID" != *$'\n'* ]] || { echo 'Container laravel.test nao identificado.' >&2; exit 1; }
IMAGE=$(docker inspect --format '{{.Image}}' "$CID")
[[ "$IMAGE" == sha256:* ]] || exit 1
TMP=$(mktemp -d "$HOME/.prospector-ci.XXXXXXXX")
CANDIDATE="$TMP/source"
RECEITA_IMAGE="prospector-receita-ci-$(basename "$TMP" | tr -cd '[:alnum:]' | tr '[:upper:]' '[:lower:]')"
BUILT=0
cleanup() {
    if [[ "$BUILT" == 1 ]]; then docker image rm "$RECEITA_IMAGE" >/dev/null 2>&1 || true; fi
    if [[ "$TMP" == "$HOME/.prospector-ci."* && -d "$TMP" ]]; then rm -rf -- "$TMP"; fi
}
trap cleanup EXIT
ARGS=(--project "$ROOT" --dest "$CANDIDATE" --mode "$MODE")
[[ -z "$INCLUDE" ]] || ARGS+=(--include "$INCLUDE")
[[ -z "$OVERLAY" ]] || ARGS+=(--overlay "$OVERLAY")
echo "===== SNAPSHOT ISOLADO ($MODE) ====="
FINGERPRINT=$(python3 "$ROOT/scripts/ci/candidate_snapshot.py" "${ARGS[@]}")
[[ "$FINGERPRINT" =~ ^[a-f0-9]{64}$ ]] || exit 1
# Valores sinteticos; nao copiar o .env real nem variaveis do container operacional.
python3 - "$CANDIDATE" <<'PY'
from pathlib import Path
import base64, os, re, sys
p = Path(sys.argv[1])
settings = {
    'APP_ENV': 'testing', 'APP_DEBUG': 'false',
    'APP_KEY': 'base64:'+base64.b64encode(os.urandom(32)).decode(),
    'APP_URL': 'http://localhost', 'DB_CONNECTION': 'sqlite', 'DB_DATABASE': ':memory:', 'DB_URL': '',
    'DB_HOST': '127.0.0.1', 'DB_USERNAME': '', 'DB_PASSWORD': '',
    'MAIL_MAILER': 'array', 'MAIL_HOST': '127.0.0.1', 'MAIL_USERNAME': '', 'MAIL_PASSWORD': '',
    'QUEUE_CONNECTION': 'sync', 'CACHE_STORE': 'array', 'SESSION_DRIVER': 'array', 'BROADCAST_CONNECTION': 'null',
    'REDIS_HOST': '127.0.0.1', 'REDIS_PASSWORD': '', 'LOG_CHANNEL': 'single',
    'CAMPAIGN_MAIL_ENABLED': 'false', 'CAMPAIGN_MAIL_LIVE_ENABLED': 'false', 'CAMPAIGN_MAIL_MAILER': 'array',
    'CAMPAIGN_IMAP_ENABLED': 'false', 'CAMPAIGN_REPLY_SEND_ENABLED': 'false',
    'CAMPAIGN_AUTO_FOLLOWUPS_ENABLED': 'false', 'CAMPAIGN_SEQUENCE_DRAFTS_ENABLED': 'false',
    'CAMPAIGN_PILOT_ENABLED': 'false', 'HUBSPOT_ACCESS_TOKEN': '', 'HUBSPOT_LEAD_SYNC_ENABLED': 'false',
    'HUBSPOT_STARTUP_SYNC_ENABLED': 'false', 'HUBSPOT_MANUAL_OPPORTUNITY_ENABLED': 'false',
    'HUBSPOT_PROPOSAL_PUBLISH_ENABLED': 'false', 'HUBSPOT_PROPOSAL_ATTACH_PDF': 'false',
    'PROPOSAL_ONEDRIVE_ENABLED': 'false', 'AGENDA_AUTO_SYNC': 'false', 'EXPORT_RESEARCH_ENABLED': 'false',
}
# Keep non-sensitive defaults from the example, never values of token/secret fields.
lines=[]
for line in (p/'.env.example').read_text().splitlines():
    match=re.match(r'^([A-Z][A-Z0-9_]*)=', line)
    if not match: continue
    key=match.group(1)
    if key in settings: continue
    if re.search(r'(TOKEN|PASSWORD|SECRET|API_KEY|ACCESS_KEY|CLIENT_ID|USERNAME|CREDENTIAL)', key):
        lines.append(key+'=')
    else: lines.append(line)
lines.extend(k+'='+v for k,v in settings.items())
(p/'.env').write_text('\n'.join(lines)+'\n')
for directory in ['bootstrap/cache','storage/app/private','storage/app/public','storage/framework/cache/data','storage/framework/sessions','storage/framework/testing','storage/framework/views','storage/logs','database']:
    (p/directory).mkdir(parents=True,exist_ok=True)
PY
# metadata temporaria exigida pelos testes do script operacional; sem historico real.
git -C "$CANDIDATE" init -q
run() {
    local network="$1"; shift
    docker run --rm --network "$network" --user "$(id -u):$(id -g)" \
        --mount "type=bind,source=$CANDIDATE,target=/var/www/html" \
        --workdir /var/www/html --env HOME=/tmp/ec-ci-home \
        --env COMPOSER_HOME=/tmp/ec-ci-home/composer --env npm_config_cache=/tmp/ec-ci-home/npm \
        --env APP_ENV=testing --env PYTHONDONTWRITEBYTECODE=1 \
        --entrypoint /bin/bash "$IMAGE" -c 'set -euo pipefail; mkdir -p "$HOME"; "$@"' bash "$@"
}
echo '===== INSTALACAO LIMPA: LOCKFILES E BUILD (rede para registries/fontes) ====='
run bridge bash -c 'set -e; php -v; node -v; composer install --prefer-dist --no-interaction --no-progress --no-scripts; npm ci --no-audit --no-fund; npm run build'
# Verificacoes Laravel, Python e Node sem rede; a unica arvore montada e o candidato.
echo '===== VALIDANDO ISOLAMENTO LARAVEL ====='
run none php artisan package:discover --ansi
run none php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap(); if (!app()->environment("testing") || config("database.default")!=="sqlite" || config("database.connections.sqlite.database")!==":memory:" || config("database.connections.sqlite.url") || config("mail.default")!=="array" || config("campaign_mail.enabled") || config("campaign_mail.live_enabled") || config("campaign_mail.mailer")!=="array" || config("campaign_mail.imap_enabled") || config("queue.default")!=="sync" || config("cache.default")!=="array" || config("session.driver")!=="array" || config("services.hubspot.access_token")) { fwrite(STDERR,"Ambiente nao isolado.\n"); exit(1); } echo "OK: ambiente isolado.\n";'
if [[ -n "$OVERLAY" ]]; then
    # Formata apenas os PHP novos/alterados na copia, sem mudar o projeto.
    mapfile -d '' -t PHPFILES < <(cd "$OVERLAY" && find . -type f -name '*.php' -print0)
    if (( ${#PHPFILES[@]} )); then
        run none php vendor/bin/pint "${PHPFILES[@]}"
    fi
fi
echo '===== CI LARAVEL: Pint, PHPStan, testes ====='
run none composer ci:check
run none php artisan route:list --json >/dev/null
echo '===== TESTES PYTHON E NODE OFFLINE ====='
run none python3 -B -m unittest discover -s tools/email -p 'test_*.py' -v
run none python3 -B -m unittest discover -s tests/python -p 'test_*.py' -v
run none node --test integrations/whatsapp-web/tests/presence-classifier.test.mjs
echo '===== FRONTEND: REGRESSOES DOM SIMULADAS ====='
run none node --test tests/frontend/*.test.mjs
echo '===== RECEITA: IMAGEM DESCARTAVEL ====='
docker build -t "$RECEITA_IMAGE" "$CANDIDATE/tools/receita"
BUILT=1
docker run --rm --network none "$RECEITA_IMAGE" python -m unittest discover -s /app -p 'test_*.py'
echo '===== PROPOSTAS PYTHON: DEPENDENCIAS E TESTES ISOLADOS ====='
# A mesma base Python do Dockerfile da Receita; instala somente na copia.
docker run --rm --network bridge --user "$(id -u):$(id -g)" \
    --mount "type=bind,source=$CANDIDATE,target=/qa" --workdir /qa \
    --env HOME=/tmp --env PYTHONDONTWRITEBYTECODE=1 \
    python:3.12-slim python -m pip install --no-cache-dir --target /qa/.qa-proposals-deps -r tools/proposals/requirements.txt
docker run --rm --network none --user "$(id -u):$(id -g)" \
    --mount "type=bind,source=$CANDIDATE,target=/qa" --workdir /qa \
    --env HOME=/tmp --env PYTHONDONTWRITEBYTECODE=1 --env PYTHONPATH=/qa/.qa-proposals-deps \
    python:3.12-slim python -B -m unittest discover -s tools/proposals -p 'test_*.py'
# Preserve o payload exatamente como foi validado, inclusive formatacao do Pint.
if [[ -n "$RESULT" ]]; then
    python3 - "$CANDIDATE" "$OVERLAY" "$RESULT" "$FINGERPRINT" <<'PY'
from pathlib import Path
import hashlib, json, shutil, sys
source, overlay, result = map(Path, sys.argv[1:4])
result.mkdir(mode=0o700)
files={}
for p in sorted(overlay.rglob('*')):
    if not p.is_file(): continue
    rel=p.relative_to(overlay)
    src=source/rel
    target=result/'payload'/rel
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(src,target)
    files[rel.as_posix()]=hashlib.sha256(target.read_bytes()).hexdigest()
(result/'validado.json').write_text(json.dumps({'source_fingerprint':sys.argv[4], 'files':files}, indent=2)+'\n')
PY
fi
echo 'QUALITY GATE APROVADO — copia isolada; nenhum deploy ou commit efetuado.'
