#!/bin/sh
# Arranque del contenedor: comprueba variables, prepara la base e inicia Apache.
set -e

cd /var/www/html

# Solo se nombran las variables que faltan; nunca se imprimen sus valores.
faltan=""
for variable in APP_KEY DB_URL ADMIN_CORREO ADMIN_CLAVE; do
    eval "valor=\${$variable:-}"
    if [ -z "$valor" ]; then
        faltan="$faltan $variable"
    fi
done
unset valor
if [ -n "$faltan" ]; then
    echo "Faltan variables de entorno obligatorias:$faltan" >&2
    exit 1
fi

php artisan config:cache
php artisan route:cache
# Migraciones y sembrado son idempotentes: repetir el arranque no cambia datos existentes.
php artisan migrate --force
php artisan db:seed --force

# Vencimiento periódico. Si el proceso termina, se reinicia; la API no depende de él
# porque las reservas también se vencen al consultarlas.
(
    while true; do
        php artisan schedule:work || true
        echo "schedule:work terminó; se reinicia en 30 segundos." >&2
        sleep 30
    done
) &

# Apache reemplaza a este proceso (PID 1) y recibe SIGTERM directamente.
exec apache2-foreground
