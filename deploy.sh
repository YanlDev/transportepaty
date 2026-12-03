#!/usr/bin/env bash
#
# Deploy de Transpaty en el VPS de Contabo (/var/www/transpaty).
# Se ejecuta como `deploy` (sin root).
#
# Camino normal: GitHub Actions (.github/workflows/deploy.yml) compila los
# assets en su propio runner, los sube a .deploy/build-<commit> y recién
# entonces llama a este script con ese commit. El servidor no compila nada y
# la app solo queda en mantenimiento lo que tardan las dependencias de PHP,
# las migraciones y los cachés (segundos, no minutos).
#
# A mano, si GitHub no está disponible:
#   cd /var/www/transpaty && ./deploy.sh
# Sin un build subido para ese commit compila acá, como se hacía antes: más
# lento y con la app en mantenimiento mientras tanto, pero funciona.
#
set -Eeuo pipefail

APP_DIR=${APP_DIR:-/var/www/transpaty}
ZONA_DE_SUBIDA="$APP_DIR/.deploy"

cd "$APP_DIR"

# Corre `npm ci` en la carpeta dada solo si su package-lock.json (o la versión
# de Node) cambió desde la última instalación que terminó bien. `npm ci` borra
# y reescribe todo node_modules, que en este disco es de lo más lento del
# deploy, y casi nunca hay nada nuevo que instalar.
instalar_node_si_cambio() {
    local carpeta=$1
    shift
    local marca="$carpeta/node_modules/.lock-instalado"
    local huella
    huella=$( (node --version; cat "$carpeta/package-lock.json") | sha256sum | cut -d' ' -f1)

    if [ -f "$marca" ] && [ "$(cat "$marca")" = "$huella" ]; then
        echo "  (package-lock.json sin cambios: se salta npm ci)"

        return 0
    fi

    (cd "$carpeta" && npm ci "$@")
    mkdir -p "$carpeta/node_modules"
    echo "$huella" > "$marca"
}

echo "→ Trayendo últimos cambios de origin/main"
git fetch --all --prune

COMMIT=$(git rev-parse --verify --quiet "${1:-origin/main}^{commit}") || {
    echo "✗ No existe el commit «${1:-origin/main}». No se tocó nada."
    exit 1
}

if ! git merge-base --is-ancestor "$COMMIT" origin/main; then
    echo "✗ El commit $COMMIT no está en origin/main. No se tocó nada."
    exit 1
fi

BUILD_SUBIDO="$ZONA_DE_SUBIDA/build-$COMMIT"

echo "→ Activando modo mantenimiento"
php artisan down --retry=15 --refresh=30 || true

trap 'echo "✗ Deploy FALLÓ — la app sigue en mantenimiento. Revisa el log."; exit 1' ERR

echo "→ Código en $(git rev-parse --short "$COMMIT")"
git reset --hard "$COMMIT"

# Si se compila acá (ver más abajo), el plugin de Wayfinder genera los
# actions/routes de TypeScript a partir de las rutas que Laravel tiene
# cargadas en ESE momento. Con el caché de rutas del deploy anterior
# (route:cache, al final), un commit que agregue una ruta genera un
# actions/*.ts sin ella y el build revienta. Por eso se limpia acá, antes de
# compilar, y no solo al final.
echo "→ Limpiando cachés"
php artisan optimize:clear

echo "→ Dependencias PHP (producción)"
composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev

if [ -f "$BUILD_SUBIDO/manifest.json" ]; then
    echo "→ Assets: se usa el build compilado en GitHub"
    rm -rf "$APP_DIR/public/build"
    mv "$BUILD_SUBIDO" "$APP_DIR/public/build"
else
    echo "→ Assets: no hay build subido para este commit, se compila acá (lento)"
    instalar_node_si_cambio "$APP_DIR"
    npm run build
fi

echo "→ Dependencias del servicio de WhatsApp"
instalar_node_si_cambio "$APP_DIR/whatsapp" --omit=dev

echo "→ Migraciones"
php artisan migrate --force
php artisan permisos:sincronizar

echo "→ Limpiando y regenerando cachés"
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

echo "→ Symlink de storage (idempotente)"
if [ ! -L "$APP_DIR/public/storage" ]; then
    php artisan storage:link
fi

echo "→ Permisos (storage y bootstrap/cache escribibles por el grupo www-data)"
sudo chown -R deploy:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
sudo chmod -R 775 "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"

echo "→ Recargando PHP-FPM (limpia OPcache)"
sudo systemctl reload php8.4-fpm

# El servicio de WhatsApp retoma la sesión guardada al arrancar: reiniciarlo
# solo corta la conexión unos segundos. Si todavía no está dado de alta en
# supervisor (ver whatsapp/instalar-servidor.sh), el deploy sigue igual.
# El worker de la cola (supervisor lo levanta de nuevo) tiene el código
# viejo en memoria: queue:restart le pide que termine lo que está haciendo y
# salga, y así arranca con el código recién desplegado.
echo "→ Reiniciando el worker de la cola"
php artisan queue:restart

echo "→ Reiniciando el servicio de WhatsApp"
sudo -n /usr/bin/supervisorctl restart transpaty-whatsapp \
    || echo "  (aviso: transpaty-whatsapp no está en supervisor todavía)"

php artisan up

# Builds subidos que ya no sirven (deploys cortados o commits viejos).
rm -rf "$ZONA_DE_SUBIDA"/build-* "$ZONA_DE_SUBIDA"/subiendo-*

echo "✓ Deploy completado: $(git log -1 --pretty=format:'%h - %s')"
