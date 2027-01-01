# Flowstack (Open Source / Single-Tenant)

*Svenska: [README.md](README.md) · Docker: [DOCKER.md](DOCKER.md)*

Flowstack is a web-based business platform for small and medium-sized businesses. It brings contacts, calendar and bookings, an inbox, tasks and reminders, quotes, e-signing, cases and integrations (including Microsoft 365 / Entra ID and SMS) together in one place.

This is the **open single-tenant edition** of Flowstack. It is a plain PHP application with no build step and is meant for one standalone installation per organisation.

> **Trademark notice:** The source code is open under AGPL-3.0-or-later, but the name *Flowstack*, the logo and the design are protected by our trademark policy. See [`TRADEMARK.md`](TRADEMARK.md).

This open version does not include the multi-tenant hosting or the Super Flow Admin used in the Flowstack cloud service.

Overview and requirements: https://flowstack.se/oppen-kallkod · Live demo: https://demo.flowstack.se/?demo=1

## Requirements

- **PHP 8.0 or later** (8.2+ recommended).
- **Required PHP extensions:** `mbstring`, `pdo`, `json`, and at least one of `pdo_sqlite` (SQLite) or `pdo_mysql` (MySQL/MariaDB).
- **Recommended extensions:** `curl`, `intl`, `gd`, `zip`, `openssl`.
- **Database:**
  - **SQLite** (`pdo_sqlite`): the easiest way to get started. Stored locally in `data/.private/flowstack.sqlite`, with no separate database server.
  - **MySQL or MariaDB** (`pdo_mysql`): recommended for production, larger teams and higher load.
- **HTTPS** and your own domain or subdomain, for example `app.example.com`.
- **Web server:** Apache with `.htaccess`, or Nginx with the rules in `nginx.example.conf`, which block public web access to `data/`, `private/`, `src/` and `config/`.

> **Warning about `php -S`:** PHP's built-in development server (`php -S`) does **not** read `.htaccess`, so sensitive files in `data/.private/` (such as `config.php`, `passwords.json` and `flowstack.sqlite`) become public. Never use `php -S` in production or on an exposed host. Use Apache with `.htaccess` or Nginx with `nginx.example.conf`.

## Installation step by step

1. Upload the files to your web server (for example over SFTP or with Git).
2. Make sure the web server has write permission on the `data/` directory.
3. Open `https://your-domain/install.php` in a browser and follow the steps:
   - Check the PHP version and extensions.
   - Choose **SQLite** (no database server needed) or **MySQL / MariaDB** (enter host, database name, user and password; if you use a port other than the default, enter `host:port` in the host field).
   - `data/.private/config.php` and the database tables are created automatically.
   - Create your first administrator account (email address and password, at least 12 characters).
   - Verify that `data/.htaccess` returns HTTP 403/404 from outside, and lock the setup guide (`data/.installed`).
4. Delete `install.php` when the installation is complete. The guide also locks itself automatically with `data/.installed`.

Finish the setup guide right away. Until it is finished, anyone who can reach `install.php` can take over the installation.

## Docker

Docker with Compose v2 is supported. See [`DOCKER.md`](DOCKER.md) for details.

```bash
cp .env.example .env          # then change FLOWSTACK_DB_PASSWORD
docker compose up -d --build
```

Then open <http://localhost:8080/install.php>, choose MySQL / MariaDB and paste the password from `.env`. Host, database and user are prefilled. A prebuilt image is published at `ghcr.io/jonthe83/flowstack-public`.

## Configuration (Entra ID, SMS, storage and more)

All sensitive data (database credentials, API keys, OAuth secrets) is stored outside the source code in `data/.private/config.php`, which `install.php` creates with permissions `0600`, and in other files under `data/.private/` (ignored by `.gitignore`). See `config.example.php` for the available keys.

### Microsoft 365 / Entra ID

Put the credentials of your own Entra ID application in `data/.private/secrets/m365-app.json` (permissions `0600`):

```json
{
  "client_id": "00000000-0000-0000-0000-000000000000",
  "client_secret": "YOUR_CLIENT_SECRET",
  "home_tenant_id": "00000000-0000-0000-0000-000000000000"
}
```

### SMS

The SMS transport is configured in `data/.private/suresms/suresms.json` (or through the environment variable `FLOW_SMS_CARRIER`). No SMS keys are included in the source code.

### Background jobs (cron)

Schedule `tick.php` (and `sms-cron.php` if SMS is used) through the server's or web host's cron, for example every 5 minutes:

```bash
*/5 * * * * /usr/bin/php /path/to/flowstack/tick.php >/dev/null 2>&1
*/5 * * * * /usr/bin/php /path/to/flowstack/sms-cron.php >/dev/null 2>&1
```

## Running tests

The project includes a synthetic single-tenant test suite that needs no external services or real data:

```bash
php tests/run_oss_tests.php
```

## License, trademark, CLA and security

- **License:** GNU Affero General Public License v3.0 or later (`AGPL-3.0-or-later`). See [`LICENSE`](LICENSE).
  - If you run a modified version that others use over a network, you must make the source code of your modified version available under AGPL-3.0.
  - Commercial licenses are available through **Flowstack AB**.
- **Third-party libraries:** see [`docs/bibliotek-licenser.md`](docs/bibliotek-licenser.md).
- **Trademark policy:** see [`TRADEMARK.md`](TRADEMARK.md).
- **Contributions and CLA:** see [`CONTRIBUTING.md`](CONTRIBUTING.md) and [`CLA.md`](CLA.md).
- **Security reports:** see [`SECURITY.md`](SECURITY.md).
