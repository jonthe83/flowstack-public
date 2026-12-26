# Flowstack med Docker

> **English quick start**
>
> ```bash
> cp .env.example .env          # then change FLOWSTACK_DB_PASSWORD
> docker compose up -d --build
> ```
>
> Open <http://localhost:8080/install.php>, choose MySQL / MariaDB and paste the password from `.env`; host, database and user are prefilled.
> The app listens on `127.0.0.1` only. For production, put a TLS reverse proxy in front and set `public_base` (see *Produktion*).
> Back up the database **and** both app volumes. `docker compose down -v` deletes everything.
>
> *The rest of this document is in Swedish.*

## Kom igång

Kräver Docker med Compose v2.

1. `cp .env.example .env`
2. Byt `FLOWSTACK_DB_PASSWORD` i `.env`. Använd bara bokstäver och siffror. Exempelvärdet är bara för lokala tester.
3. `docker compose up -d --build`
4. Öppna <http://localhost:8080/install.php> och välj **MySQL / MariaDB**. Värd, databas och användare är förifyllda. Klistra in lösenordet från `.env`.

Slutför guiden direkt. Tills den är klar kan vem som helst som når `install.php` ta över installationen.

Efter installationen gäller `data/.private/config.php`. Ändrar du `.env` byts inte lösenordet i en databas som redan finns.

**SQLite utan MariaDB:** starta med `docker compose up -d --build --no-deps app` och välj SQLite i guiden. `.env` behövs ändå.

## Inställningar i `.env`

| Variabel | Standard | Betydelse |
|---|---|---|
| `FLOWSTACK_DB_PASSWORD` | måste anges | Databasens lösenord, sätts när databasen skapas |
| `FLOWSTACK_DB_NAME`, `FLOWSTACK_DB_USER` | `flowstack` | Databas och användare, sätts när databasen skapas |
| `FLOWSTACK_BIND` | `127.0.0.1` | Adress på värddatorn som appen lyssnar på |
| `FLOWSTACK_PORT` | `8080` | Port på värddatorn |
| `FLOWSTACK_HIDE_POWERED_BY` | `0` | `1` döljer länken «Drivs av Flowstack» |

Kör `docker compose up -d` efter en ändring.

**`FLOWSTACK_BIND`:** med `127.0.0.1` nås appen bara från samma dator. `0.0.0.0` öppnar den för hela nätverket utan TLS, och besökare kan då förfalska sin IP-adress. Behåll `127.0.0.1` och använd en TLS-proxy.
Vanlig HTTP fungerar bara via `localhost` och `127.0.0.1`. Andra värdnamn skickas vidare till HTTPS.

Står servern någon annanstans når du guiden genom en SSH-tunnel: `ssh -L 8080:127.0.0.1:8080 anvandare@server.example.com`

**`FLOWSTACK_PORT`:** med en annan port än 8080 kan guiden inte själv testa att `data/` är spärrad. Öppna då `/data/.htaccess` i webbläsaren. Du ska få 403.

## Data

| Volym | Innehåll |
|---|---|
| `app_data` | `data/`: config, loggar och eventuell SQLite-databas |
| `app_privat` | `/var/www/privat`: **huvudnyckeln `secrets-master.key`**, signerade dokument och filer |
| `db_data` | MariaDB |

`docker compose down` behåller volymerna. **`docker compose down -v` raderar allt.**

Utan `app_privat` går krypterade hemligheter i databasen inte att läsa.

Monterar du egna mappar i stället för volymerna måste de ägas av containerns användare: `chown -R 33:33 <mapp>`. En egen mapp för `data/` ska också innehålla `data/.htaccess` från förrådet.

## Säkerhetskopia

Kopiera databasen **och** båda appvolymerna. Appen stoppas så att kopiorna hör ihop. Filerna innehåller hemligheter: spara dem utanför förrådet.

```bash
umask 077
mkdir -p ../flowstack-backup
docker compose stop app
docker compose exec -T db sh -c 'exec mariadb-dump --single-transaction -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > ../flowstack-backup/db.sql
docker compose run --rm --no-deps -T app tar -C /var/www -czf - html/data privat > ../flowstack-backup/filer.tar.gz
docker compose start app
```

Med SQLite hoppar du över raden med `mariadb-dump`. Databasen ligger i `app_data`.

Återställ till en ny, tom installation med samma `.env`:

```bash
docker compose up -d --build --wait db
docker compose exec -T db sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' < ../flowstack-backup/db.sql
docker compose run --rm --no-deps -T app tar -C /var/www -xzf - < ../flowstack-backup/filer.tar.gz
docker compose up -d --build
```

## Uppgradera

Ta en säkerhetskopia först.

```bash
git pull
docker compose up -d --build
```

## Produktion

1. Byt lösenordet i `.env` före första starten.
2. Låt `FLOWSTACK_BIND` vara `127.0.0.1` och sätt en TLS-proxy på samma dator framför. Proxyn ska skicka vidare `Host` och **skriva över** `X-Forwarded-Proto` och `X-Forwarded-For`. Exempel för Nginx:

   ```nginx
   location / {
       proxy_pass http://127.0.0.1:8080;
       proxy_set_header Host $host;
       proxy_set_header X-Forwarded-Proto $scheme;
       proxy_set_header X-Forwarded-For $remote_addr;
       client_max_body_size 30m;
   }
   ```

3. Sätt `public_base` i configen innan du skickar signeringslänkar eller utskick. Annars pekar länkarna på en exempeladress:

   ```php
   'public_base' => 'https://app.example.com',
   ```

### Ändra configen

Så här behåller filen ägare och rättigheter. `docker compose cp` kan göra den oläsbar för appen.

```bash
umask 077
docker compose exec -T app cat data/.private/config.php > config.php
# redigera config.php
docker compose exec -T app php -l < config.php
docker compose exec -T app sh -c 'cat > data/.private/config.php' < config.php
rm config.php
```

Filen innehåller databaslösenordet. Ta bort den lokala kopian efteråt. Se `config.example.php` för alla nycklar.

## Bakgrundsjobb

Lägg i värddatorns cron:

```cron
*/5 * * * * cd /sokvag/till/flowstack && docker compose exec -T -e FLOW_ALLOW_LIVE_MAIL=1 app php tick.php >/dev/null 2>&1
```

Utan `FLOW_ALLOW_LIVE_MAIL=1` skickar kommandoraden inga utskick. Använder du SMS lägger du till samma rad med `sms-cron.php`.

## Länken «Drivs av Flowstack»

Publika kundsidor (e-signering, avregistrering och mejlval) visar en liten länk till flowstack.se. Dölj den med **ett** av dessa:

- `FLOWSTACK_HIDE_POWERED_BY=1` i `.env`, sedan `docker compose up -d`
- `'powered_by' => false,` i configen

Driver du en egen tjänst eller fork ska du dölja länken, se `TRADEMARK.md`.

## Felsökning

**`install.php` svarar 403 efter en avbruten installation:** ta bort de halvfärdiga filerna och börja om. Gör det **bara** om installationen aldrig blev klar.

```bash
docker compose exec app rm -f data/.private/config.php data/.private/.installing
```

**Loggar:** `docker compose logs -f app`
