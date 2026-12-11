# Evolution API para los avisos de citas (barberías)

Las barberías pueden enviar dos avisos desde **su propio WhatsApp** (vinculado como dispositivo, como WhatsApp Web):

- la **confirmación** de la cita, apenas queda confirmada;
- un **recordatorio 30 minutos antes**.

Solo a clientes que aceptaron recibirlos. Nunca promociones ni "te toca volver": eso va solo por la API oficial de Meta, si la barbería la conecta.

Tribio usa **Evolution API v2.3.8** (autoalojada, código abierto). Es la última versión estable que no exige activar una licencia externa. No uses `latest`: desde la 2.4, el servidor deja de enviar si no está activado en los servidores de Evolution Foundation.

## Instalación rápida (un solo comando)

1. En tu proveedor de dominio, crea un registro **A** para un subdominio (por ejemplo `wa.tudominio.com`) que apunte a la IP del VPS. Espera unos minutos.
2. Entra al VPS como root (por SSH o por la consola web de tu proveedor) y ejecuta:

```bash
curl -fsSL https://raw.githubusercontent.com/TonyUA2023/tribio_ecomerce/claude/loving-hawking-9nf59s/docs/evolution-api/install.sh -o install.sh
DOMAIN=wa.tudominio.com TRIBIO_IP=IP_DEL_SERVIDOR_DE_TRIBIO bash install.sh
```

Si el repositorio es privado, ese enlace no funciona: copia el contenido de `install.sh` en el VPS (con `nano install.sh`) y ejecuta la segunda línea.

El script instala Docker y levanta Evolution API v2.3.8 con PostgreSQL, Redis y HTTPS automático (Caddy). Deja la privacidad configurada y genera las claves. Al final muestra las dos líneas que van en el `.env` de Tribio (paso 3). Si lo vuelves a ejecutar, conserva las claves.

Los pasos 1 y 2 de abajo explican lo mismo a mano.

## Opción A: Coolify (recomendada)

1. En Coolify: **Projects → + Add** y crea el proyecto `tribio-whatsapp`. Dentro, **+ New Resource → Docker Compose Empty** (elige tu servidor).
2. Pega el contenido de [`coolify.yml`](coolify.yml) y guarda. **No uses la plantilla "Evolution API" que trae Coolify**: usa otra versión, guarda los chats y activa integraciones externas.
3. En el servicio **api**, pon el dominio (por ejemplo `https://wa.tudominio.com`). Antes, crea en tu DNS un registro **A** de `wa` apuntando a la IP del VPS. Coolify saca el certificado HTTPS solo.
4. **Deploy**. Cuando el servicio `api` esté en verde ("healthy"), abre `https://wa.tudominio.com`: debe responder un JSON con `"version": "2.3.8"`.
5. En **Environment Variables**, copia el valor de `SERVICE_PASSWORD_64_EVOAPIKEY`. Esa es la clave que va en Tribio.

Sigue en el paso 3 ("Tribio").

## Opción B: Docker Compose a mano

## 1. Servidor

Un VPS pequeño basta para decenas de barberías (1 vCPU, 1–2 GB de RAM, Ubuntu 22.04 o 24.04, Docker y Docker Compose). Se recomienda un servidor propio de Tribio, separado del de la web.

```bash
mkdir -p /opt/evolution && cd /opt/evolution
# copiar aquí docker-compose.yml y env.example de esta carpeta
cp env.example .env
openssl rand -hex 32   # una para AUTHENTICATION_API_KEY
openssl rand -hex 24   # otra para POSTGRES_PASSWORD (y en DATABASE_CONNECTION_URI)
nano .env
docker compose up -d
docker compose logs -f api   # esperar "HTTP - ON: 8080"
```

## 2. HTTPS y acceso

La API queda escuchando solo en `127.0.0.1:8080`. Publícala con HTTPS en un subdominio (por ejemplo `wa.tudominio.com`) con Caddy o Nginx y Let's Encrypt.

- Con firewall, permite el puerto 443 **solo desde la IP del servidor de Tribio**. Así nadie más puede llegar a la API, aunque tenga la clave.
- No publiques el panel "manager" de Evolution. Tribio no lo usa.

Ejemplo con Caddy (`/etc/caddy/Caddyfile`):

```
wa.tudominio.com {
    @tribio remote_ip IP_DEL_SERVIDOR_DE_TRIBIO
    handle @tribio {
        reverse_proxy 127.0.0.1:8080
    }
    respond 403
}
```

## 3. Tribio

En el `.env` del servidor de Tribio:

```
EVOLUTION_URL=https://wa.tudominio.com
EVOLUTION_API_KEY=la-misma-AUTHENTICATION_API_KEY
EVOLUTION_MAX_PER_HOUR=20
```

Luego, en Tribio:

```bash
php artisan config:clear
php artisan migrate
php artisan evolution:check
```

`evolution:check` debe terminar en "Conexión correcta". Si dice que la clave no es válida, revisa que sea la misma en los dos lados.

Comprueba que corran:

- el **cron**, con `php artisan schedule:run` cada minuto. Revisa las citas cada 5 minutos y el estado de cada conexión.
- el **worker de colas**, con `php artisan queue:work`. Envía los mensajes con una pausa aleatoria.

## 4. La barbería se conecta

En el panel: **Barbería → Horario**, tarjeta **"Avisos desde tu propio WhatsApp"**.

1. El dueño del negocio lee las condiciones y las acepta.
2. Toca "Conectar mi WhatsApp" y escanea el código QR desde su celular: **Dispositivos vinculados → Vincular un dispositivo**.
3. Queda "Conectado". Desde ese momento, la confirmación y el recordatorio salen desde su número. Los clientes le responden en su chat de siempre.

Si el celular cierra la sesión o pasa más de 14 días apagado, la tarjeta lo muestra como "Desconectado". Mientras tanto, los avisos salen por la API de Meta, si la barbería la tiene conectada. Si no la tiene, no salen.

## Cuidados del número

- Pide al barbero que active la **copia de seguridad** de sus chats.
- Cada mensaje varía un poco, muestra "escribiendo…" antes de salir y sale tras una pausa aleatoria. Además hay un tope por hora (`EVOLUTION_MAX_PER_HOUR`).
- Para el uso esperado (10–12 avisos al día por barbería) no hace falta tocar nada más.

## Actualizar

Cambia la versión fija en `docker-compose.yml` solo después de leer el CHANGELOG y probar en un servidor aparte. Antes de pasar a la 2.4, revisa su requisito de licencia.

```bash
docker compose pull && docker compose up -d
```

## Licencia

Evolution API se publica bajo Apache 2.0, con la condición de avisar que el sistema la usa. Tribio lo indica en la tarjeta de conexión del panel.
