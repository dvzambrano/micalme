#!/usr/bin/env bash
# Despliegue desde esta máquina, sin el Git deploy de hPanel:
#
#   deploy/release.sh staging|production [--target hostinger|vps]
#                    [--skip-tests] [--yes] [--build-only]
#
# Destino (no aplica a --build-only): --target, o la variable DEPLOY_TARGET
# (deploy-assistant.sh la exporta), o una pregunta si hay terminal. Sin nada
# de eso falla: no hay destino por defecto.
#   hostinger  hosting compartido: ~/domains/micalme.com/public_html
#   vps        VPS (usuario deploy): /var/www/micalme.com/public_html
#
# Opciones: --skip-tests (el commit ya pasó la suite en otra corrida que
# no quedó registrada), --yes (no pide confirmación en producción),
# --build-only (verifica, corre los tests y arma el release, sin tocar el
# servidor).
#
# Pasos: 1) exige main limpio y pusheado; 2) suite completa (una vez por
# commit: queda marcado en .git/ y el deploy a producción del mismo commit
# no la repite); 3) build del release con `git archive` +
# `composer install --no-dev` + `npm ci && npm run build` (Vite compila aquí:
# el servidor no tiene npm y public/build no está en git); 4) sube el release
# a ~/tmp/ del usuario del destino; 5) allá: backup del .env y mysqldump de la
# base central, reemplazo de los directorios de código con `rsync --delete`
# (conserva los datos de ejecución) y deploy/deploy.sh. En el VPS, producción
# reutiliza el artefacto que staging validó.
#
# Se comprueban las migraciones de GutoTradeBot antes de reemplazar el código.
# Las migraciones se aplican por separado (ver deploy/deploy.sh).
set -euo pipefail

APP_SLUG=micalme
env_name=''
skip_tests=0
assume_yes=0
build_only=0
target="${DEPLOY_TARGET:-}"

while [ $# -gt 0 ]; do
    case "$1" in
        staging | production) env_name="$1" ;;
        --skip-tests) skip_tests=1 ;;
        --yes) assume_yes=1 ;;
        --build-only) build_only=1 ;;
        --target)
            [ $# -ge 2 ] || { echo "--target requiere un valor (hostinger|vps)" >&2; exit 2; }
            target="$2"; shift ;;
        --target=*) target="${1#--target=}" ;;
        *) echo "Argumento desconocido: $1" >&2; exit 2 ;;
    esac
    shift
done
[ -n "$env_name" ] || { echo "Uso: deploy/release.sh staging|production [--target hostinger|vps] [--skip-tests] [--yes] [--build-only]" >&2; exit 2; }

# Elige el destino: --target / DEPLOY_TARGET, o pregunta si hay terminal.
pick_target() {
    local answer=""
    if [ -z "$target" ]; then
        if [ -t 0 ] && [ -t 1 ]; then
            echo "Destino del despliegue:"
            echo "  1) hostinger  (hosting compartido)"
            echo "  2) vps        (VPS, usuario deploy)"
            read -r -p "Selecciona una opción [1-2]: " answer || true
            case "$answer" in
                1) target=hostinger ;;
                2) target=vps ;;
                *) echo "Opción no válida." >&2; exit 2 ;;
            esac
        else
            echo "Falta el destino: usa --target hostinger|vps o DEPLOY_TARGET." >&2
            exit 2
        fi
    fi
    case "$target" in
        hostinger)
            SSH_HOST=hostinger
            REMOTE_ROOT_REL="domains/micalme.com/public_html"
            REMOTE_IS_HOME=1 ;;
        vps)
            SSH_HOST=vps-deploy
            REMOTE_ROOT_ABS="/var/www/micalme.com/public_html"
            REMOTE_IS_HOME=0 ;;
        *) echo "Destino desconocido: '$target' (usa hostinger o vps)." >&2; exit 2 ;;
    esac
}

cd "$(git rev-parse --show-toplevel)"
step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

step "Verificando el repositorio"
[ "$(git rev-parse --abbrev-ref HEAD)" = main ] || { echo "Solo se despliega desde main." >&2; exit 1; }
[ -z "$(git status --porcelain)" ] || { echo "Hay cambios sin commitear." >&2; exit 1; }
git fetch --quiet origin main
sha=$(git rev-parse HEAD)
[ "$sha" = "$(git rev-parse origin/main)" ] || { echo "HEAD no coincide con origin/main: haz push (o pull) primero." >&2; exit 1; }
short=${sha:0:7}
echo "Commit $short → $env_name"

if [ "$build_only" -eq 0 ]; then
    pick_target
    echo "Destino: $target (alias SSH: $SSH_HOST)"
    # Rutas absolutas en el servidor: el hosting usa su home; el VPS, /var/www.
    REMOTE_HOME=$(ssh "$SSH_HOST" 'echo $HOME')
    if [ "$REMOTE_IS_HOME" -eq 1 ]; then
        REMOTE_ROOT_ABS="$REMOTE_HOME/$REMOTE_ROOT_REL"
    fi
    case "$env_name" in
        staging) remote_dir="$REMOTE_ROOT_ABS/subdomain_devtest" ;;
        production) remote_dir="$REMOTE_ROOT_ABS/domain" ;;
    esac
fi

if [ "$env_name" = production ] && [ "$build_only" -eq 0 ]; then
    staging_rev=$(ssh "$SSH_HOST" "cat '$REMOTE_ROOT_ABS/subdomain_devtest/REVISION' 2>/dev/null || true")
    [ "$staging_rev" = "$sha" ] || { echo "Staging corre '${staging_rev:0:7}', no $short: despliega primero a staging." >&2; exit 1; }
    if [ "$assume_yes" -eq 0 ]; then
        read -r -p "Desplegar $short a PRODUCCIÓN en $target (bots con dinero real). Escribe 'production' para confirmar: " answer
        [ "$answer" = production ] || { echo "Cancelado."; exit 1; }
    fi
fi

tested_marker="$(git rev-parse --git-dir)/$APP_SLUG-tested-$sha"
if [ "$skip_tests" -eq 1 ]; then
    step "Tests omitidos (--skip-tests)"
elif [ -f "$tested_marker" ]; then
    step "Tests: $short ya pasó la suite completa ($(cat "$tested_marker"))"
else
    step "Suite de tests"
    php artisan config:clear --quiet
    php artisan test
    date -u +'%Y-%m-%d %H:%M UTC' > "$tested_marker"
fi

promote_vps=0
if [ "$build_only" -eq 0 ] && [ "$target" = vps ] && [ "$env_name" = production ]; then
    promote_vps=1
fi

build_dir="${TMPDIR:-/tmp}/$APP_SLUG-release-$sha"
if [ "$promote_vps" -eq 1 ]; then
    step "Producción usará el artefacto validado en staging"
elif [ -f "$build_dir/REVISION" ]; then
    step "Build: reutilizando $build_dir"
else
    step "Build del release en $build_dir"
    rm -rf "$build_dir"
    mkdir -p "$build_dir"
    git archive HEAD | tar -x -C "$build_dir"
    composer install --working-dir="$build_dir" --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress
    # dvzambrano/* se instalan por git clone: su .git/ no sirve en runtime y
    # sus pack files 0444 no se pueden pisar en el deploy siguiente.
    find "$build_dir/vendor" -type d -name .git -prune -exec rm -rf {} +
    # public/build no está en git y el servidor no tiene npm: Vite compila aquí,
    # desde el mismo commit, y los assets viajan con el release.
    (cd "$build_dir" && npm ci --no-audit --no-fund && npm run build)
    rm -rf "$build_dir/node_modules"
    echo "$sha" > "$build_dir/REVISION"
fi

if [ "$build_only" -eq 1 ]; then
    step "Release listo en $build_dir (--build-only: el servidor no se tocó)"
    exit 0
fi

remote_release='-'
if [ "$promote_vps" -eq 0 ]; then
    remote_release=$(ssh "$SSH_HOST" "umask 077; mkdir -p '$REMOTE_HOME/tmp'; mktemp -d '$REMOTE_HOME/tmp/$APP_SLUG-release-$short.XXXXXXXX'")
    step "Subiendo el release a $remote_release ($target)"
    rsync -az --omit-dir-times "$build_dir/" "$SSH_HOST:$remote_release/"
fi

step "Backup, reemplazo y deploy/deploy.sh en $env_name ($target)"
stamp=$(date -u +%Y%m%d-%H%M%S)
ssh "$SSH_HOST" bash -s -- "$remote_dir" "$env_name" "$stamp" "$remote_release" "$REMOTE_HOME" "$REMOTE_IS_HOME" "$APP_SLUG" "$sha" <<'REMOTE'
set -euo pipefail
app_dir=$1; env_name=$2; stamp=$3; release=$4; home=$5; is_home=$6; slug=$7; sha=$8
# Ni .env ni storage/.
code_dirs='app bootstrap config database deploy public resources routes vendor'
code_files='.htaccess artisan composer.json composer.lock'
cd "$app_dir"
# Un .env hecho a mano marca un destino real de deploy: sin él, no se toca nada.
test -r .env || { echo "No se puede leer .env en $app_dir: no es un destino de deploy" >&2; exit 1; }

umask 077
if [ "$is_home" -eq 0 ]; then
    exec 9>"$home/.$slug-deploy.lock"
    flock -n 9 || { echo "Ya hay un despliegue de $slug en el VPS" >&2; exit 1; }
    if [ "$env_name" = production ]; then
        staging="$(dirname "$app_dir")/subdomain_devtest"
        [ -r "$staging/REVISION" ] && [ "$(cat "$staging/REVISION")" = "$sha" ] || {
            echo "La revisión de staging cambió antes de la promoción" >&2
            exit 1
        }
        if ! release=$(cat "$staging/.deploy-artifact" 2>/dev/null); then
            echo "Vuelve a desplegar staging con este script para registrar su artefacto" >&2
            exit 1
        fi
        case "$release" in
            "$home/tmp/$slug-release-${sha:0:7}."????????) ;;
            *) echo "Ruta de artefacto de staging inválida" >&2; exit 1 ;;
        esac
    fi
    for path in . $code_dirs storage bootstrap/cache public/autodestroy; do
        if [ ! -d "$path" ] || [ ! -w "$path" ] || [ ! -x "$path" ]; then
            echo "deploy necesita acceso de escritura en $app_dir/$path" >&2
            exit 1
        fi
    done
    blocked=$(find $code_dirs \
        \( -path bootstrap/cache -o -path public/autodestroy -o -path public/import.xls \) -prune -o \
        \( -type d -o -type f \) ! -writable -print -quit)
    if [ -n "$blocked" ]; then
        echo "deploy no puede actualizar $app_dir/$blocked" >&2
        exit 1
    fi
fi

[ "$(cat "$release/REVISION")" = "$sha" ] || {
    echo "El artefacto no coincide con el commit esperado" >&2
    exit 1
}
php "$release/deploy/check-bot-migrations.php" "$app_dir" "$env_name"

if [ "$is_home" -eq 0 ]; then
    host=micalme.com
    if [ "$env_name" = staging ]; then
        host=dev.micalme.com
    fi
    runtime_dirs=(storage/app storage/logs bootstrap/cache storage/app/gutotradebot-exports)
    for path in "${runtime_dirs[@]}"; do
        if [ -L "$path" ]; then
            echo "No se ajustan permisos en un directorio enlazado: $app_dir/$path" >&2
            exit 1
        fi
        mkdir -p -- "$path"
        if [ "$(stat -c %G -- "$path")" != www-data ]; then
            chgrp www-data -- "$path"
        fi
        mode=$(stat -c %a -- "$path")
        if [ "$path" = storage/app/gutotradebot-exports ]; then
            [ "$mode" = 2770 ] || chmod 2770 -- "$path"
        elif (( (8#$mode & 02070) != 02070 )); then
            chmod g+rwx,g+s -- "$path"
        fi
    done

    # Apache ejecuta la prueba como www-data y la petición se queda en el VPS.
    (
        probe=$(mktemp public/deploy-write-check-XXXXXXXX.php)
        trap 'rm -f -- "$probe"' EXIT
        cat > "$probe" <<'PHP'
<?php
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

foreach (['storage/app', 'storage/logs', 'bootstrap/cache', 'storage/app/gutotradebot-exports'] as $directory) {
    $file = dirname(__DIR__).'/'.$directory.'/.'.basename(__FILE__, '.php');
    $handle = @fopen($file, 'xb');
    if ($handle === false) {
        http_response_code(500);
        error_log("Deploy: error al crear un archivo en $directory");
        exit;
    }
    $written = fwrite($handle, 'ok') === 2;
    $closed = fclose($handle);
    $removed = @unlink($file);
    if (!$written || !$closed || !$removed) {
        http_response_code(500);
        error_log("Deploy: error al escribir o borrar un archivo en $directory");
        exit;
    }
}
http_response_code(204);
PHP
        chgrp www-data -- "$probe"
        chmod 0640 -- "$probe"
        status=$(curl --noproxy '*' --silent --show-error --max-time 20 --output /dev/null \
            --write-out '%{http_code}' --resolve "$host:443:127.0.0.1" "https://$host/${probe##*/}")
        [ "$status" = 204 ] || { echo "$host: falló la prueba de escritura de PHP (HTTP $status)" >&2; exit 1; }
    )
fi

backups="$home/backups/$slug-deploy"
mkdir -p "$backups"
chmod 700 "$backups"
cp .env "$backups/$env_name.env.bak-$stamp"
env_value() { grep -E "^$1=" .env | tail -n1 | cut -d= -f2- | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"; }
# Solo la base central (usuarios, bots, cache, jobs): las bases de los
# tenants tienen sus propias credenciales y el deploy no las toca.
db=$(env_value DB_DATABASE)
queue_table=$(env_value DB_QUEUE_TABLE || true)
MYSQL_PWD=$(env_value DB_PASSWORD) mysqldump --single-transaction --no-tablespaces \
    --ignore-table-data="$db.${queue_table:-jobs}" --ignore-table-data="$db.failed_jobs" \
    --ignore-table-data="$db.job_batches" \
    -h "$(env_value DB_HOST)" -u "$(env_value DB_USERNAME)" "$db" \
    | gzip > "$backups/$env_name-$db-before-deploy-$stamp.sql.gz"
chmod 600 "$backups/$env_name".env.bak-"$stamp" "$backups/$env_name-$db-before-deploy-$stamp.sql.gz"
echo "Backups: $backups/*$stamp*"

echo "Antes: $(cat REVISION 2>/dev/null || echo '(sin REVISION)')"
if [ "$is_home" -eq 0 ]; then
    # Copia el código activo para poder restaurar incluso el primer deploy
    # con el flujo nuevo. Conserva .env y datos de ejecución por separado.
    if [ -f REVISION ]; then
        snapshot=$(mktemp "$backups/$env_name-code-$stamp.XXXXXXXX")
        tar --exclude=bootstrap/cache --exclude=public/autodestroy \
            --exclude=public/import.xls --exclude=public/storage \
            -czf "$snapshot" $code_dirs $code_files REVISION
        mv "$snapshot" "$backups/$env_name-code-previous.tar.gz"
    fi
    umask 027
fi

# Invalida la revisión activa antes de cambiar archivos. Se publica otra vez
# solo después de completar Artisan y la comprobación HTTP.
rm -f REVISION
for dir in $code_dirs; do
    mkdir -p "$app_dir/$dir"
    excludes=()
    case "$dir" in
        bootstrap) excludes=(--exclude=/cache/) ;;
        public) excludes=(--exclude=/autodestroy/ --exclude=/import.xls --exclude=/storage) ;;
    esac
    rsync -a --no-group --no-times --no-perms --delete "${excludes[@]}" "$release/$dir/" "$app_dir/$dir/"
done
for file in $code_files; do
    cp "$release/$file" "$app_dir/$file"
done
# Conserva logs, sesiones y archivos privados.
rsync -a --no-group --no-times --no-perms --ignore-existing "$release/storage/" "$app_dir/storage/"

bash deploy/deploy.sh
if [ "$is_home" -eq 0 ]; then
    status=$(curl --silent --show-error --max-time 20 --output /dev/null \
        --write-out '%{http_code}' --resolve "$host:443:127.0.0.1" "https://$host/up")
    [ "$status" = 200 ] || { echo "$host/up devolvió HTTP $status" >&2; exit 1; }
fi
if [ "$is_home" -eq 0 ]; then
    printf '%s\n' "$release" > .deploy-artifact.tmp
    mv -f .deploy-artifact.tmp .deploy-artifact
fi
cp "$release/REVISION" REVISION.tmp
mv -f REVISION.tmp REVISION
echo "Ahora: $(cat REVISION)"

# Conserva los artefactos activos y los tres más recientes del VPS.
if [ "$is_home" -eq 0 ]; then
    production_artifact=$(cat "$(dirname "$app_dir")/domain/.deploy-artifact" 2>/dev/null || true)
    staging_artifact=$(cat "$(dirname "$app_dir")/subdomain_devtest/.deploy-artifact" 2>/dev/null || true)
    find "$home/tmp" -mindepth 1 -maxdepth 1 -type d -name "$slug-release-*" -mtime +1 \
        -printf '%T@ %p\n' | sort -nr | tail -n +4 | cut -d' ' -f2- |
        while IFS= read -r artifact; do
            if [ "$artifact" != "$production_artifact" ] && [ "$artifact" != "$staging_artifact" ]; then
                rm -rf -- "$artifact"
            fi
        done
else
    ls -dt "$home"/tmp/$slug-release-* 2>/dev/null | tail -n +4 | xargs -r rm -rf
fi
REMOTE

step "Listo: $short en $env_name ($target)"
