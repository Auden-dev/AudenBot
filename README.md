# NexoBot — Plataforma de Asistentes Virtuales (Producción)

Plataforma modular multi-proyecto desarrollada en **PHP 8.3+ nativo** con **HTML5, CSS3 y JavaScript Vanilla**, lista para importar y desplegar en **Vercel** con **PostgreSQL + pgvector**.

## Estructura lista para Vercel

- `api/index.php` — Punto de entrada serverless para funciones PHP en Vercel.
- `vercel.json` — Runtime `vercel-php@0.7.4` (PHP 8.3) y enrutamiento de `/widget.js`, `/assets/*` y `/api/*`.
- `.vercelignore` — Excluye pruebas, archivos locales y almacenamiento temporal del bundle de producción.
- `database/migrations/001_initial_schema.sql` — Esquema PostgreSQL + `pgvector` + `pgcrypto`.
- `database/sql/create_admin_user.sql` — Sentencia SQL para crear administradores directamente en PostgreSQL (sin registro desde el frontend).

## Despliegue en Vercel

1. Importa este repositorio en Vercel (`Framework Preset: Other`).
2. Configura las variables de entorno en **Project Settings → Environment Variables** usando `.env.example` como guía:
   - `APP_ENV=production`
   - `APP_URL=https://tu-proyecto.vercel.app`
   - `APP_ENCRYPTION_KEY=<clave aleatoria de 64 caracteres hexadecimales>`
   - `DB_CONNECTION=pgsql`
   - `DATABASE_URL=<URL de conexión PostgreSQL con ?sslmode=require>`
   - `DB_SSLMODE=require`
3. Ejecuta `database/migrations/001_initial_schema.sql` en tu base de datos PostgreSQL.
4. Crea tu primer usuario propietario ejecutando `database/sql/create_admin_user.sql` con tu nombre, correo y contraseña segura.
5. Inicia sesión en `https://tu-proyecto.vercel.app` con el correo y contraseña creados por SQL.

## Integración del chatbox en sitios externos

Desde la pestaña **Integraciones** obtendrás la etiqueta `<script>` personalizada para cada proyecto/asistente:

```html
<script
  src="https://tu-proyecto.vercel.app/widget.js"
  data-chatbot-id="tu-asistente"
  defer
></script>
```

## Pruebas unitarias (entorno local)

```bash
php tests/run.php
```
