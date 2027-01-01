> **English summary**
>
> Flowstack is a self-hosted, single-tenant business platform for small and medium-sized businesses: contacts, calendar and bookings, inbox, tasks and reminders, quotes, e-signing and cases in one place.
> It is a plain PHP application with no build step, runs on ordinary web hosting with Apache or Nginx, and uses SQLite or MySQL/MariaDB. Installation is done through a browser-based setup guide (`install.php`).
> The code is licensed under AGPL-3.0-or-later. The name *Flowstack*, the logo and the design are protected by the trademark policy (`TRADEMARK.md`), and contributions require the CLA (`CLA.md`).
> This open version is meant for one standalone installation per organisation; it does not include the multi-tenant hosting or the Super Flow Admin used in the Flowstack cloud service.
> Overview and requirements: https://flowstack.se/oppen-kallkod · Live demo: https://demo.flowstack.se/?demo=1
>
> *The documentation below is in Swedish. English version: [README.en.md](README.en.md)*

# Flowstack (Open Source / Single-Tenant)

Flowstack är ett webbaserat verksamhetssystem för små och medelstora företag: kontakter, kalender och bokningar, inkorg, att göra/påminnelser, offerter, e-signering, ärenden och integrationer (bl.a. Microsoft 365 / Entra ID och SMS) på ett ställe.

Detta är den **öppna singel-tenant-versionen** av Flowstack. Den körs som en vanlig PHP-applikation utan byggsteg och är avsedd för en egen, fristående installation per organisation.

> **Obs om varumärke:** Källkoden är öppen under AGPL-3.0-or-later, men namnet *Flowstack*, logotypen och designen skyddas av vår varumärkespolicy. Se `TRADEMARK.md`.

## Krav

- **PHP 8.0 eller senare** (8.2+ rekommenderas).
- **Obligatoriska PHP-tillägg:** `mbstring`, `pdo`, `json`, samt minst en av `pdo_sqlite` (SQLite) eller `pdo_mysql` (MySQL/MariaDB).
- **Rekommenderade tillägg:** `curl`, `intl`, `gd`, `zip`, `openssl`.
- **Databas:**
  - **SQLite** (`pdo_sqlite`) — enklast att komma igång; lagras lokalt i `data/.private/flowstack.sqlite` utan separat databasserver.
  - **MySQL eller MariaDB** (`pdo_mysql`) — rekommenderas för produktion, större team och hög belastning.
- **HTTPS** och egen domän eller underdomän, t.ex. `app.example.com`.
- **Webbserver:** Apache med `.htaccess` eller Nginx med reglerna i `nginx.example.conf` som blockerar publik webbåtkomst till `data/`, `private/`, `src/` och `config/`.

> **Varning om `php -S`:** PHP:s inbyggda utvecklingsserver (`php -S`) läser **inte** `.htaccess`, vilket gör att känsliga filer i `data/.private/` (t.ex. `config.php`, `passwords.json` och `flowstack.sqlite`) blir publika. Använd aldrig `php -S` i produktion eller på en exponerad värd — använd Apache med `.htaccess` eller Nginx med `nginx.example.conf`.

## Installation steg för steg

1. Ladda upp filerna till din webbserver (t.ex. via SFTP eller Git).
2. Kontrollera att webbservern har skrivrättigheter till mappen `data/`.
3. Öppna `https://din-doman/install.php` i webbläsaren och följ stegen:
   - Kontrollera PHP-version och tillägg.
   - Välj **SQLite** (ingen databasserver behövs) eller **MySQL / MariaDB** (ange värd, databasnamn, användare och lösenord; använder du en annan port än standard anger du `värd:port` i värdfältet).
   - Skapa `data/.private/config.php` och databasens tabeller automatiskt.
   - Skapa ditt första administratörskonto (e-postadress + lösenord, minst 12 tecken).
   - Verifiera att `data/.htaccess` ger HTTP 403/404 utifrån och lås guiden (`data/.installed`).
4. Ta bort `install.php` när installationen är klar (guiden låser sig även automatiskt med `data/.installed`).

## Konfiguration (Entra ID, SMS, lagring m.m.)

Alla känsliga uppgifter (databasuppgifter, API-nycklar, OAuth-hemligheter) lagras utanför källkoden i `data/.private/config.php` (som `install.php` skapar med rättigheter `0600`) och andra filer under `data/.private/` (ignoreras av `.gitignore`). Se `config.example.php` för tillgängliga nycklar.

### Microsoft 365 / Entra ID

Lägg din egen Entra ID-applikations uppgifter i `data/.private/secrets/m365-app.json` (rättigheter `0600`):

```json
{
  "client_id": "00000000-0000-0000-0000-000000000000",
  "client_secret": "DIN_KLIENTHEMLIGHET",
  "home_tenant_id": "00000000-0000-0000-0000-000000000000"
}
```

### SMS

SMS-transporten konfigureras via `data/.private/suresms/suresms.json` (eller via miljövariabeln `FLOW_SMS_CARRIER`). Inga SMS-nycklar ingår i källkoden.

### Bakgrundsjobb (cron)

Schemalägg `tick.php` (och `sms-cron.php` om SMS används) via serverns eller webbhotellets cron, t.ex. var 5:e minut:

```bash
*/5 * * * * /usr/bin/php /sokvag/till/flowstack/tick.php >/dev/null 2>&1
*/5 * * * * /usr/bin/php /sokvag/till/flowstack/sms-cron.php >/dev/null 2>&1
```

## Köra tester

Projektet innehåller en syntetisk singel-tenant-testsvit (utan beroende till externa tjänster eller riktig data):

```bash
php tests/run_oss_tests.php
```

## Licens, varumärke, CLA och säkerhet

- **Licens:** GNU Affero General Public License v3.0 eller senare (`AGPL-3.0-or-later`). Se `LICENSE`.
  - Om du kör en modifierad version som andra använder över ett nätverk måste du göra källkoden till din modifierade version tillgänglig enligt AGPL-3.0.
  - Kommersiella licenser kan tecknas via **Flowstack AB**.
- **Tredjepartsbibliotek:** Se `docs/bibliotek-licenser.md`.
- **Varumärkespolicy:** Se `TRADEMARK.md`.
- **Bidrag & CLA:** Se `CONTRIBUTING.md` och `CLA.md`.
- **Säkerhetsrapportering:** Se `SECURITY.md`.
