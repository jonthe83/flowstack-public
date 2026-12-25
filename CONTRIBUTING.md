# Bidra till Flowstack

Välkommen att bidra till Flowstack!

## Licens och CLA

- All kod i detta förråd distribueras under **GNU AGPL v3.0 eller senare (`AGPL-3.0-or-later`)**. Se `LICENSE`.
- Namnet Flowstack, logotypen och designen omfattas av vår varumärkespolicy. Se `TRADEMARK.md`.
- Alla externa bidragsgivare måste godkänna vår **Contributor License Agreement** (`CLA.md`) innan en Pull Request kan slås in.

## Komma igång lokalt

Krav: PHP 8.0+ (8.2+ rekommenderas) med `pdo_sqlite` (för tester), `mbstring` och `json`.

Kör den syntetiska testsviten lokalt innan du öppnar en PR:

```bash
php tests/run_oss_tests.php
```

Kontrollera också PHP-syntax i ändrade filer:

```bash
php -l sökväg/till/fil.php
```

## Riktlinjer för Pull Requests

1. Håll ändringar fokuserade och små.
2. Använd enbart **100 % syntetisk testdata** (`@example.com`, fiktiva namn och ogiltiga/reserverade telefonnummer) — aldrig riktiga e-postadresser, personnummer eller hemligheter.
3. Lägg till eller uppdatera tester för ny funktionalitet och buggfixar.
4. Kontrollera att alla filer har rätt licensrubrik (`AGPL-3.0-or-later`) och att inga nya tredjepartsberoenden med oförenlig licens läggs till.

## Säkerhetsbrister

Rapportera aldrig säkerhetsbrister i publika issues eller PR:er. Se `SECURITY.md`.
