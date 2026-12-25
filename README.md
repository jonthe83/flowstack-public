# Flowstack (Open Source / Single-Tenant)

Flowstack är ett webbaserat verksamhetssystem för små och medelstora företag: kontakter, kalender och bokningar, inkorg, att göra/påminnelser, offerter, e-signering, ärenden och integrationer (bl.a. Microsoft 365 / Entra ID och SMS) på ett ställe.

Detta är den **öppna singel-tenant-versionen** av Flowstack. Den körs som en vanlig PHP-applikation utan byggsteg och är avsedd för en egen, fristående installation per organisation.

> **Obs om varumärke:** Källkoden är öppen under AGPL-3.0-or-later, men namnet *Flowstack*, logotypen och designen skyddas av vår varumärkespolicy. Se `TRADEMARK.md`.

## Krav

- **PHP 8.0 eller senare** (8.2+ rekommenderas).
- **Obligatoriska PHP-tillägg:** `mbstring`, `pdo`, `json`.
- **Rekommenderade tillägg:** `pdo_mysql` (för produktion), `pdo_sqlite` (för lokal testning), `curl`, `intl`, `gd`, `zip`, `openssl`.
- **Databas:** MySQL eller MariaDB (`pdo_mysql`) för produktion. SQLite (`pdo_sqlite`) stöds för lokal testning.
- **HTTPS** och egen domän eller underdomän, t.ex. `app.example.com`.
- Apache med `.htaccess` eller motsvarande nginx-regler som blockerar publik webbåtkomst till `data/`, `private/`, `src/` och `config/`.

## Installation steg för steg

1. Ladda upp filerna till din webbserver (t.ex. via SFTP eller Git).
2. Kontrollera att webbservern har skrivrättigheter till mappen `data/`.
3. Öppna `https://din-doman/install.php` i webbläsaren och följ stegen:
   - Kontrollera PHP-version och tillägg.
   - Ange databasuppgifter (MySQL/MariaDB).
   - Skapa ditt första administratörskonto (e-postadress + lösenord).
   - Verifiera att `data/.htaccess` ger HTTP 403/404 utifrån.
4. Ta bort `install.php` när installationen är klar (guiden låser sig även automatiskt med `data/.installed`).

## Konfiguration (Entra ID, SMS, lagring m.m.)

Alla känsliga uppgifter (databaslösenord, API-nycklar, OAuth-hemligheter) lagras utanför källkoden i `data/.private/` eller `config.php` (som ignoreras av `.gitignore`). Se `config.example.php` för tillgängliga nycklar.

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

Schemalägg `tick.php` (och `sms-cron.php` om SMS används) via webbhotellets cron, t.ex. var 5:e minut.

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
