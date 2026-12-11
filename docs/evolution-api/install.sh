#!/usr/bin/env bash
# Instala Evolution API v2.3.8 (avisos de citas de las barberías de Tribio) en un VPS Ubuntu/Debian,
# con HTTPS automático (Caddy + Let's Encrypt) y la privacidad ya configurada.
#
# Antes: crea un registro DNS tipo A de tu subdominio (ej. wa.tudominio.com) apuntando a la IP de este VPS.
# Uso (como root):
#   DOMAIN=wa.tudominio.com TRIBIO_IP=IP.DEL.SERVIDOR.TRIBIO bash install.sh
# TRIBIO_IP es opcional: si la pones, solo el servidor de Tribio puede llegar a la API.
# Se puede volver a ejecutar: conserva las claves ya generadas.
set -euo pipefail

DOMAIN="${DOMAIN:-}"
TRIBIO_IP="${TRIBIO_IP:-}"
DIR=/opt/evolution
VERSION=v2.3.8

[ "$(id -u)" -eq 0 ] || { echo "Ejecuta este script como root (sudo -i)."; exit 1; }
[ -n "$DOMAIN" ] || { echo "Falta DOMAIN. Ejemplo: DOMAIN=wa.tudominio.com TRIBIO_IP=1.2.3.4 bash install.sh"; exit 1; }

echo "==> Docker"
if ! command -v docker >/dev/null 2>&1; then
    curl -fsSL https://get.docker.com | sh
fi
systemctl enable --now docker >/dev/null 2>&1 || true

mkdir -p "$DIR"
cd "$DIR"

echo "==> Configuración"
if [ ! -f .env ]; then
    API_KEY="$(openssl rand -hex 32)"
    PG_PASS="$(openssl rand -hex 24)"
    cat > .env <<ENV
POSTGRES_PASSWORD=$PG_PASS

SERVER_TYPE=http
SERVER_PORT=8080
SERVER_URL=https://$DOMAIN

AUTHENTICATION_API_KEY=$API_KEY
AUTHENTICATION_EXPOSE_IN_FETCH_INSTANCES=false

DATABASE_PROVIDER=postgresql
DATABASE_CONNECTION_URI=postgresql://evolution:$PG_PASS@postgres:5432/evolution?schema=evolution_api
DATABASE_CONNECTION_CLIENT_NAME=tribio

# Privacidad (Ley 29733): solo la sesión del dispositivo; ningún chat, mensaje ni contacto del barbero.
DATABASE_SAVE_DATA_INSTANCE=true
DATABASE_SAVE_DATA_NEW_MESSAGE=false
DATABASE_SAVE_MESSAGE_UPDATE=false
DATABASE_SAVE_DATA_CONTACTS=false
DATABASE_SAVE_DATA_CHATS=false
DATABASE_SAVE_DATA_LABELS=false
DATABASE_SAVE_DATA_HISTORIC=false
DATABASE_SAVE_IS_ON_WHATSAPP=false

CACHE_REDIS_ENABLED=true
CACHE_REDIS_URI=redis://redis:6379/6
CACHE_REDIS_PREFIX_KEY=evolution
CACHE_REDIS_SAVE_INSTANCES=false
CACHE_LOCAL_ENABLED=false

TELEMETRY_ENABLED=false
WEBHOOK_GLOBAL_ENABLED=false
WEBSOCKET_ENABLED=false
RABBITMQ_ENABLED=false
SQS_ENABLED=false
PUSHER_ENABLED=false
KAFKA_ENABLED=false
S3_ENABLED=false
CHATWOOT_ENABLED=false
TYPEBOT_ENABLED=false
OPENAI_ENABLED=false
DIFY_ENABLED=false
N8N_ENABLED=false
EVOAI_ENABLED=false

CONFIG_SESSION_PHONE_CLIENT=Tribio
CONFIG_SESSION_PHONE_NAME=Chrome
QRCODE_LIMIT=30
DEL_INSTANCE=false

LOG_LEVEL=ERROR,WARN
LOG_BAILEYS=error
LANGUAGE=es
ENV
    chmod 600 .env
else
    echo "    .env ya existe: se conservan las claves."
fi

if [ -n "$TRIBIO_IP" ]; then
    SITE="$DOMAIN {
	@tribio remote_ip $TRIBIO_IP
	handle @tribio {
		reverse_proxy api:8080
	}
	respond \"Forbidden\" 403
}"
else
    echo "    Aviso: sin TRIBIO_IP la API queda abierta a internet (protegida solo por la clave)."
    SITE="$DOMAIN {
	reverse_proxy api:8080
}"
fi
printf '%s\n' "$SITE" > Caddyfile

cat > docker-compose.yml <<YML
# Generado por install.sh. Versión FIJA: no usar "latest" (desde la 2.4 exige activar una licencia externa).
services:
  api:
    image: evoapicloud/evolution-api:$VERSION
    restart: always
    depends_on: [redis, postgres]
    env_file: .env
    volumes:
      - evolution_instances:/evolution/instances

  redis:
    image: redis:7-alpine
    restart: always
    command: redis-server --appendonly yes
    volumes:
      - evolution_redis:/data

  postgres:
    image: postgres:15-alpine
    restart: always
    environment:
      POSTGRES_DB: evolution
      POSTGRES_USER: evolution
      POSTGRES_PASSWORD: \${POSTGRES_PASSWORD}
    volumes:
      - evolution_postgres:/var/lib/postgresql/data

  caddy:
    image: caddy:2-alpine
    restart: always
    depends_on: [api]
    ports:
      - "80:80"
      - "443:443"
    volumes:
      - ./Caddyfile:/etc/caddy/Caddyfile:ro
      - caddy_data:/data
      - caddy_config:/config

volumes:
  evolution_instances:
  evolution_redis:
  evolution_postgres:
  caddy_data:
  caddy_config:
YML

echo "==> Firewall"
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    ufw allow OpenSSH >/dev/null; ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
    echo "    ufw: abiertos 22, 80 y 443."
else
    echo "    ufw no está activo. Si tu proveedor tiene firewall en su panel, abre los puertos 80 y 443."
fi

echo "==> Iniciando (la primera vez descarga las imágenes: 1-3 minutos)"
docker compose pull -q
docker compose up -d

ok=""
for _ in $(seq 1 60); do
    if docker compose exec -T api sh -c 'wget -qO- http://127.0.0.1:8080/ >/dev/null 2>&1' 2>/dev/null; then ok=1; break; fi
    sleep 3
done

KEY="$(grep '^AUTHENTICATION_API_KEY=' .env | cut -d= -f2-)"
echo
if [ -n "$ok" ]; then
    echo "✅ Evolution API $VERSION funcionando."
else
    echo "⚠️  La API aún no responde. Revisa:  cd $DIR && docker compose logs --tail=50 api"
fi
cat <<MSG

Copia estas dos líneas en el .env del servidor de Tribio (no las pegues en ningún chat):

EVOLUTION_URL=https://$DOMAIN
EVOLUTION_API_KEY=$KEY

Luego, en el servidor de Tribio:  php artisan config:clear && php artisan migrate
Prueba desde el servidor de Tribio:  curl -s -H "apikey: \$EVOLUTION_API_KEY" https://$DOMAIN/instance/fetchInstances   (debe responder [])
MSG
