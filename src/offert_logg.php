<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Offertloggen: kö och logg i en tabell (docs/offertflode-analys.md, avsnitt 4).
 * En rad per offert. Lägen: koad, skickar, skickad, stoppad, manuell.
 * Raden blir skickar FÖRE utskicket, och en rad som är skickar räknas i produktspärren (flow_offert_logg_spar).
 * Därför skickas inget om efter timeout eller krasch: raden blir manuell och en människa tar den.
 * Läget skickad (med tid och ämne) sätts först när utskicket är bekräftat. Bara det räknas i dubblettspärren
 * för automatiska offerter (flow_quote_duplicate_subject_block, Jonathan 7/12 2026).
 */

const FLOW_OFFERT_LOGG_MAX_FORSOK = 5;
/** Tidsgräns mot xAI och utkaststeg räknas inte mot MAX_FORSOK. De har ett eget totalt tak per rad, räknat i orsak («tid:N», «utkast:N»). Andra utfall behåller räknaren som «…|tN», så den nollas aldrig. */
const FLOW_OFFERT_LOGG_MAX_TID = 6;
const FLOW_OFFERT_LOGG_KOLUMNER = 'id, skapad, andrad, skickad, arende, adress, produkt, lage, orsak, forsok, vag, vem';
/** Ett utskick är ett kort anrop under Loopias 25 s. En rad som stått i skickar längre än så här har ingen körning kvar. */
const FLOW_OFFERT_LOGG_DOD_SEK = 120;
/** Samma adress får inte samma ämne igen inom så här många dagar (automatisk offert). */
const FLOW_OFFERT_DUBBLETT_DAGAR = 30;
/** Dubblettspärren kunde inte läsas: offerten hålls, skickas aldrig tyst. */
const FLOW_OFFERT_DUBBLETT_OLAST = 'dubblettspärren kunde inte läsas';

function flow_offert_logg_pdo(): ?PDO
{
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    flow_ensure_offert_logg($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');

    return $pdo;
}

function flow_offert_logg_now(): int
{
    return (int) ($GLOBALS['_FLOW_OFFERT_LOGG_NOW'] ?? time()); // testklocka
}

/** Dagar då samma adress inte får samma offert igen. Ett tal på ett ställe (docs/domanregler.md: 7). */
function flow_offert_logg_fonster_dagar(): int
{
    return function_exists('flow_auto_offer_window_days') ? flow_auto_offer_window_days() : 7;
}

/** Samma offert: sol och sol+batteri är sol, elbilsladdare och laddbox är laddbox. Tom sträng för okänd produkt. */
function flow_offert_logg_familj(string $produkt): string
{
    return match (str_replace([' ', '_', '-'], '', mb_strtolower(trim($produkt)))) {
        'sol', 'solceller', 'sol+batteri' => 'sol',
        'elbilsladdare', 'laddbox', 'laddare' => 'laddbox',
        'batteri' => 'batteri',
        default => '',
    };
}

function flow_offert_logg_adress(string $email): string
{
    return mb_strtolower(trim($email));
}

/** @return array<string, mixed>|null */
function flow_offert_logg_rad(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare('SELECT ' . FLOW_OFFERT_LOGG_KOLUMNER . ' FROM offert_logg WHERE tenant_id = ? AND id = ?');
    $q->execute([flow_tenant_param(), $id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/** $amne skrivs bara när läget blir skickad, i samma UPDATE som skickad-tiden (och bara när kolumnen finns). */
function flow_offert_logg_satt(PDO $pdo, int $id, string $fran, string $till, string $orsak, bool|int $forsok = false, string $amne = ''): bool
{
    $steg = is_int($forsok) ? $forsok : ($forsok ? 1 : 0); // -1 ger tillbaka ett försök (tidsgräns, utkaststeg)
    $now = flow_offert_logg_now();
    $medAmne = $till === 'skickad' && flow_offert_logg_amne_klar($pdo);
    if ($medAmne) {
        $q = $pdo->prepare('UPDATE offert_logg SET lage = ?, orsak = ?, forsok = forsok + ?, andrad = ?, skickad = ?, amne = ? WHERE tenant_id = ? AND id = ? AND lage = ?');
    } else {
        $q = $pdo->prepare('UPDATE offert_logg SET lage = ?, orsak = ?, forsok = forsok + ?, andrad = ?, skickad = ? WHERE tenant_id = ? AND id = ? AND lage = ?');
    }
    $par = [$till, $orsak, $steg, $now, $till === 'skickad' ? $now : 0];
    if ($medAmne) {
        $par[] = flow_offert_logg_amne_norm($amne);
    }
    $q->execute([...$par, flow_tenant_param(), $id, $fran]);

    return $q->rowCount() > 0;
}

/** Sant när kolumnen amne finns (migreringen flow_ensure_offert_logg_amne har körts). Cachad per anslutning. */
function flow_offert_logg_amne_klar(PDO $pdo): bool
{
    $bag = flow_pdo_cache('offert_logg_amne');
    if (!isset($bag[$pdo])) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $bag[$pdo] = flow_inkorg_table_cols_existing($pdo, $driver, 'offert_logg', ['amne']) !== [];
    }

    return (bool) $bag[$pdo];
}

/** Ämnet som det jämförs: gemener, ett blanksteg, inledande Re:/Sv:/Fw:/Fwd:/VB: (även upprepade) bort. Högst 191 tecken. */
function flow_offert_logg_amne_norm(string $amne): string
{
    $amne = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $amne)));
    $amne = (string) preg_replace('/^(?:(?:re|sv|fwd?|vb)\s*:\s*)+/u', '', $amne);

    return mb_substr(trim($amne), 0, 191);
}

/**
 * Dubblettspärren för automatisk offert (Jonathan 7/12 2026): samma adress har fått en offert med samma ämne inom 30 dagar
 * i samma tenant. Bara rader i läge skickad räknas (bekräftat utskick); köade, pågående, stoppade och osäkra räknas aldrig.
 * Rader utan ämne (skickade före kolumnen, eller bekräftade i efterhand utan ämne) spärrar på samma produktfamilj.
 * Returnerar '' (skicka), en spärrtext, eller FLOW_OFFERT_DUBBLETT_OLAST (håll) när något inte går att läsa.
 */
function flow_quote_duplicate_subject_block(string $rcpt, string $subject, string $produkt = '', ?PDO $pdo = null): string
{
    $adress = flow_offert_logg_adress($rcpt);
    $amne = flow_offert_logg_amne_norm($subject);
    $familj = flow_offert_logg_familj($produkt);
    try {
        $pdo ??= flow_offert_logg_pdo();
        if (!$pdo instanceof PDO || !filter_var($adress, FILTER_VALIDATE_EMAIL) || $amne === '' || !flow_offert_logg_amne_klar($pdo)) {
            return FLOW_OFFERT_DUBBLETT_OLAST;
        }
        $q = $pdo->prepare(
            "SELECT skickad, amne, produkt FROM offert_logg WHERE tenant_id = ? AND adress = ? AND lage = 'skickad' AND skickad >= ? AND (amne = ? OR amne = '') ORDER BY skickad DESC LIMIT 20"
        );
        $q->execute([flow_tenant_param(), $adress, flow_offert_logg_now() - FLOW_OFFERT_DUBBLETT_DAGAR * 86400, $amne]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $rad) {
            $dag = date('j/n', (int) $rad['skickad']);
            if ((string) $rad['amne'] === $amne) {
                return 'kunden fick en offert med samma ämne ' . $dag;
            }
            if ($familj !== '' && (string) $rad['produkt'] === $familj) {
                return 'kunden fick samma offert ' . $dag . ' (före ämnesloggen)';
            }
        }
    } catch (Throwable) {
        return FLOW_OFFERT_DUBBLETT_OLAST;
    }

    return '';
}

/**
 * Köar en automatisk offert. Finns redan en öppen rad (koad eller skickar) för ärendet och produkten returneras den.
 * Returnerar radens id, eller 0 när adress, produkt eller databas saknas.
 */
function flow_offert_logg_koa(string $arende, string $email, string $produkt, string $vag = 'auto', string $vem = ''): int
{
    $email = flow_offert_logg_adress($email);
    $produkt = flow_offert_logg_familj($produkt);
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO || $arende === '' || $email === '' || $produkt === '') {
        return 0;
    }
    $q = $pdo->prepare("SELECT id FROM offert_logg WHERE tenant_id = ? AND arende = ? AND produkt = ? AND lage IN ('koad', 'skickar') ORDER BY id LIMIT 1");
    $q->execute([flow_tenant_param(), $arende, $produkt]);
    $id = (int) $q->fetchColumn();
    if ($id > 0) {
        return $id;
    }
    // Automatiken köar aldrig om ett avgjort ärende (slingan 8/12 2026). Knappen (vag manuell) får alltid köa.
    if ($vag !== 'manuell' && flow_offert_logg_avgjord($arende, $produkt, $pdo)) {
        return 0;
    }
    $now = flow_offert_logg_now();

    return flow_sql_insert_id(
        $pdo,
        'offert_logg',
        ['skapad', 'andrad', 'arende', 'adress', 'produkt', 'lage', 'vag', 'vem'],
        [$now, $now, $arende, $email, $produkt, 'koad', $vag === 'manuell' ? 'manuell' : 'auto', mb_substr($vem, 0, 64)]
    );
}

/**
 * Ärendet har redan en avgjord rad (stoppad, manuell eller skickad) för produktfamiljen inom FLOW_OFFERT_DUBBLETT_DAGAR.
 * Då köar automatiken inget nytt: en stoppad rad köad om var femte minut gav en ny anteckning per varv.
 */
function flow_offert_logg_avgjord(string $arende, string $produkt, ?PDO $pdo = null): bool
{
    $pdo ??= flow_offert_logg_pdo();
    $produkt = flow_offert_logg_familj($produkt);
    if (!$pdo instanceof PDO || $arende === '' || $produkt === '') {
        return false;
    }
    // Tillfälliga stopp (omslagspaus, Skickat gick inte att läsa) spärrar bara 30 minuter, sedan får automatiken försöka igen.
    $q = $pdo->prepare("SELECT 1 FROM offert_logg WHERE tenant_id = ? AND arende = ? AND produkt = ? AND lage IN ('stoppad', 'manuell', 'skickad') AND andrad >= ?"
        . " AND (lage <> 'stoppad' OR (orsak NOT LIKE 'regel:omslag%' AND orsak NOT LIKE 'regel:kunde inte läsa%') OR andrad >= ?) LIMIT 1");
    $now = flow_offert_logg_now();
    $q->execute([flow_tenant_param(), $arende, $produkt, $now - FLOW_OFFERT_DUBBLETT_DAGAR * 86400, $now - 1800]);

    return $q->fetchColumn() !== false;
}

/** Knappens rader: «manuell» (en människa tryckte) och «tvang» (tryckte och gick förbi spärren med skäl). */
function flow_offert_logg_knapp_rad(array $rad): bool
{
    return in_array((string) ($rad['vag'] ?? ''), ['manuell', 'tvang'], true);
}

/**
 * Knappen Skicka offert köar offerten i loggen (vag manuell, vem = den som tryckte). Jobbet skickar den, en rad per körning.
 * Dubbeltryck ger samma rad (flow_offert_logg_koa: ärende och produkt i koad/skickar). En köad automatisk rad görs manuell,
 * så att automatikens spärrar inte stoppar det någon uttryckligen bett om. Har den som tryckte gått förbi dubblettspärren med skäl
 * ($tvang) blir vag «tvang», och först då hoppar jobbet över dubblettkollen. Returnerar radens id, 0 när adress eller produkt saknas.
 */
function flow_offert_logg_koa_knapp(string $arende, string $produkt, string $vem, bool $tvang = false): int
{
    $email = flow_offert_logg_arende_adress($arende);
    $id = flow_offert_logg_koa($arende, $email, $produkt, 'manuell', $vem);
    $pdo = $id > 0 ? flow_offert_logg_pdo() : null;
    if ($pdo instanceof PDO) {
        // Bara uppåt: auto blir manuell eller tvang, manuell blir tvang. Aldrig tvärtom.
        $q = $pdo->prepare("UPDATE offert_logg SET vag = ?, vem = ? WHERE tenant_id = ? AND id = ? AND lage = 'koad' AND vag " . ($tvang ? "<> 'tvang'" : "= 'auto'"));
        $q->execute([$tvang ? 'tvang' : 'manuell', mb_substr($vem, 0, 64), flow_tenant_param(), $id]);
    }

    return $id;
}

/** Knappen Skicka offert har skickat direkt. Raden loggas som skickad så att automatiken ser den. */
function flow_offert_logg_manuellt_skickad(string $arende, string $email, string $produkt, string $vem, string $amne = ''): int
{
    $email = flow_offert_logg_adress($email);
    $produkt = flow_offert_logg_familj($produkt);
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO || $email === '' || $produkt === '') {
        return 0;
    }
    $now = flow_offert_logg_now();

    $kol = ['skapad', 'andrad', 'skickad', 'arende', 'adress', 'produkt', 'lage', 'vag', 'vem'];
    $val = [$now, $now, $now, $arende, $email, $produkt, 'skickad', 'manuell', $vem];
    if (flow_offert_logg_amne_klar($pdo)) {
        $kol[] = 'amne';
        $val[] = flow_offert_logg_amne_norm($amne);
    }
    $id = flow_sql_insert_id($pdo, 'offert_logg', $kol, $val);
    flow_offert_logg_pa_paminnelse($arende, 'skickad ' . date('j/n H:i') . ($vem !== '' ? ' av ' . $vem : '') . '.', $produkt);

    return $id;
}

/**
 * Texten när en annan rad med samma adress och produkt spärrar, annars tom sträng. Hård spärr (standard): bara det som verkligen
 * skickats, inom fönstret: lage skickad, och en skickar-rad som körningen fortfarande äger (en gammal skickar-rad har ingen körning kvar
 * och räknas inte). Stoppade rader och manuell (osaker, sparr, gammal_ko, försök, tidtak) är inget verifierat utskick och spärrar inte hårt.
 * Undantag: manuell/osaker och manuell/sparr med ett skickat offertjobb i utskickspärrens kö inom radens fönster är verifierat och spärrar hårt.
 * $mjuk lägger till det som bara kan ha gått: gamla skickar-rader, manuell/osaker och manuell/sparr, och släpper dem när utskickspärrens egen kö tydligt
 * visar att mejlet inte gick (flow_offert_logg_guard_slapt). Mjuk används av automatiska rader (aldrig dubbelmejl) och som varning
 * på knappen, som låter användaren bekräfta.
 */
function flow_offert_logg_spar(PDO $pdo, string $email, string $produkt, int $utomId, bool $mjuk = false): string
{
    $since = flow_offert_logg_now() - flow_offert_logg_fonster_dagar() * 86400;
    $q = $pdo->prepare(
        "SELECT id, skapad, andrad, skickad, lage, orsak FROM offert_logg WHERE tenant_id = ? AND adress = ? AND produkt = ? AND id <> ? AND andrad >= ? AND lage IN ('skickad', 'skickar', 'manuell') ORDER BY id DESC LIMIT 50"
    );
    $q->execute([flow_tenant_param(), flow_offert_logg_adress($email), $produkt, $utomId, $since]);
    $dod = flow_offert_logg_now() - FLOW_OFFERT_LOGG_DOD_SEK;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $rad) {
        $lage = (string) $rad['lage'];
        $dag = date('j/n', (int) ($lage === 'skickad' && (int) $rad['skickad'] > 0 ? $rad['skickad'] : $rad['andrad']));
        if ($lage === 'skickad') {
            return 'offerten skickades redan ' . $dag;
        }
        if ($lage === 'skickar') {
            if ((int) $rad['andrad'] >= $dod) {
                return 'offerten skickas just nu (' . $dag . ')';
            }
            // Gammal skickar-rad: ingen körning kvar, men processen kan ha dött efter utskicket. Bara varning (städningen avgör raden).
            if ($mjuk) {
                return 'ett tidigare utskick ' . $dag . ' kan ha gått – kontrollera Skickat';
            }
            continue;
        }
        // manuell: bara osäker och spärr kan ha gått.
        if (preg_match('/^(?:osaker|sparr)(?:\||$)/', (string) $rad['orsak']) !== 1) {
            continue;
        }
        // Utskickspärren har bevisligen skickat ett offertjobb i radens fönster: verifierat utskick, hård spärr.
        if (flow_offert_logg_sent_jobb($pdo, $email, max(0, (int) $rad['skapad'] - 60), max((int) $rad['skapad'], (int) $rad['andrad']) + 600)) {
            return 'offerten skickades redan ' . $dag . ' (utskickspärren)';
        }
        if (!$mjuk || flow_offert_logg_guard_slapt($pdo, $email, (int) $rad['skapad'], (int) $rad['andrad'])) {
            continue;
        }

        return 'ett tidigare utskick ' . $dag . ' kan ha gått – kontrollera Skickat';
    }

    return '';
}

/** Sant när en annan rad med samma adress och produkt är skickad (eller skickas just nu) inom fönstret. Hård spärr, inte osäkert. */
function flow_offert_logg_dubblett(PDO $pdo, string $email, string $produkt, int $utomId): bool
{
    return flow_offert_logg_spar($pdo, $email, $produkt, $utomId) !== '';
}

/**
 * Sant när utskickspärrens egen kö visar att mejlet till adressen släpptes eller avbröts utan att skickas. Bara läsning, spärren rörs inte.

 * Bara tydligt spår släpper: kön har minst ett misslyckat offertjobb (mall «offert…») till adressen, skapat nära raden (från strax före
 * den skapades till tio minuter efter att den senast ändrades), och inget som väntar, pågår eller är skickat. Finns ingen rad (ett borttaget jobb går inte att skilja från att kön inte alls rörts), eller går kön inte att läsa,
 * gäller spärren. Försiktighet går före dubbelmejl; den som kontrollerat Skickat går förbi spärren med skäl.
 */
function flow_offert_logg_guard_slapt(PDO $pdo, string $email, int $fran, int $till): bool
{
    if (!function_exists('flow_send_guard_rcpt_hash') || !function_exists('flow_send_guard_sql_stamp')) {
        return false;
    }
    try {
        $q = $pdo->prepare("SELECT status FROM send_queue WHERE tenant_id = ? AND rcpt_hash = ? AND template LIKE 'offert%' AND created_at >= ? AND created_at <= ?");
        $q->execute([flow_tenant_param(), flow_send_guard_rcpt_hash('email', $email), flow_send_guard_sql_stamp(max(0, $fran - 60)), flow_send_guard_sql_stamp(max($fran, $till) + 600)]);
        $status = array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable) {
        return false;
    }
    if (array_intersect($status, ['waiting', 'planned', 'sending', 'sent']) !== []) {
        return false;
    }

    return $status !== [];
}

/** Sant när utskickspärrens kö har ett skickat offertjobb till adressen, skapat från $fran (och till $till när den anges). Bara läsning. */
function flow_offert_logg_sent_jobb(PDO $pdo, string $email, int $fran, ?int $till = null): bool
{
    if (!function_exists('flow_send_guard_rcpt_hash') || !function_exists('flow_send_guard_sql_stamp')) {
        return false;
    }
    try {
        $sql = "SELECT 1 FROM send_queue WHERE tenant_id = ? AND rcpt_hash = ? AND template LIKE 'offert%' AND status = 'sent' AND created_at >= ?";
        $par = [flow_tenant_param(), flow_send_guard_rcpt_hash('email', $email), flow_send_guard_sql_stamp(max(0, $fran))];
        if ($till !== null) {
            $sql .= ' AND created_at <= ?';
            $par[] = flow_send_guard_sql_stamp($till);
        }
        $q = $pdo->prepare($sql . ' LIMIT 1');
        $q->execute($par);

        return $q->fetchColumn() !== false;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Vad som hände med ett utskick som avbröts (tidsgräns, död körning): 'skickad' när utskickspärrens kö har ett skickat offertjobb
 * till adressen, skapat efter att raden markerades som skickar ($markerad = radens andrad då), annars 'osaker'. Bara läsning.
 * Aldrig «ej»: ett direktutskick lämnar inget spår i kön, så ett misslyckat spärrjobb bevisar ingenting. Osäkert skickas aldrig om.
 */
function flow_offert_logg_utskick_utfall(PDO $pdo, string $email, int $markerad): string
{
    return flow_offert_logg_sent_jobb($pdo, $email, $markerad) ? 'skickad' : 'osaker';
}

/**
 * En körning som slog i Loopias tak (tidsgräns, processen dog) medan raden var köad eller skickar. Raden ligger kvar i kön för ett nytt
 * försök, utom när ett mejl verifierats (skickad) eller utskicket kan ha börjat utan spår (manuell/osaker, en människa kontrollerar Skickat).
 * Tidsgränsen räknas mot FLOW_OFFERT_LOGG_MAX_TID och är sista utvägen: då står det att en människa måste skicka.
 *
 * @param array<string, mixed> $rad raden före körningen
 * @return string radens nya läge
 */
function flow_offert_logg_avbrutet(PDO $pdo, array $rad, int $tidBakom, bool $markerad): string
{
    $id = (int) $rad['id'];
    $nu = flow_offert_logg_rad($pdo, $id) ?? [];
    $lage = (string) ($nu['lage'] ?? '');
    if ($lage === 'koad' && !$markerad) {
        $n = $tidBakom + 1; // inget har lämnat oss: försöket ges tillbaka och räknas som tidsgräns
        $till = $n >= FLOW_OFFERT_LOGG_MAX_TID ? 'manuell' : 'koad';
        $orsak = $till === 'manuell' ? 'tidtak|t' . $n : 'tid:' . $n;
        if (!flow_offert_logg_satt($pdo, $id, 'koad', $till, $orsak, -1)) {
            return $lage;
        }
    } elseif ($lage === 'skickar' && $markerad) {
        $utfall = flow_offert_logg_utskick_utfall($pdo, (string) $rad['adress'], (int) ($nu['andrad'] ?? 0));
        [$till, $orsak] = match ($utfall) {
            'skickad' => ['skickad', ''],
            default => ['manuell', 'osaker'],
        };
        if (!flow_offert_logg_satt($pdo, $id, 'skickar', $till, $orsak)) {
            return $lage;
        }
    } else {
        return $lage;
    }
    try {
        $senast = flow_offert_logg_rad($pdo, $id) ?? [];
        flow_offert_logg_pa_paminnelse((string) $rad['arende'], flow_offert_logg_lagestext($till, $orsak, (int) ($senast['forsok'] ?? 0), (string) ($rad['vag'] ?? 'auto')), (string) $rad['produkt']);
    } catch (Throwable) {
    }

    return $till;
}

/**
 * En körning av kön: högst en offert skickas.
 *
 * $bygg(array $rad): array  bygger mejlet. Kastar eller returnerar [] när det inte går (försöks igen nästa körning).
 * $skicka(array $rad, array $mejl): string  'skickad' när mottagandet är bekräftat, 'nej' när inget säkert har lämnat oss.
 *     Allt annat (timeout, spärren tog mejlet, undantag) är osäkert: raden blir manuell och skickas aldrig om.
 *     'sparr' när utskickspärren tog mejlet till sin kö. 'stopp:<text>' när offerten inte ska skickas (regel).
 * $notera(array $rad, string $text): void  skriver i ärendet. Anropas för stoppad och manuell.
 * $status(array $rad, string $lage, string $orsak, int $forsok): void  anropas vid varje ändring av raden (också nytt försök och skickad).
 * $senMarkering: bygge och utskick är ett anrop. $skicka får då en tredje parameter $markera(): bool som den anropar
 *     precis före utskicket. Före det anropet har inget lämnat oss, så allt utom ett svar är ett vanligt nytt försök.
 *
 * @return array{rad:int, lage:string, orsak:string}
 */
function flow_offert_logg_kor(callable $bygg, callable $skicka, ?callable $notera = null, bool $senMarkering = false, ?callable $status = null): array
{
    // Statusraderna skrivs efter körningen, när låset är släppt: de uppdaterar påminnelsen, och det kan anropa webhookar.
    $ko = [];
    $samla = $status === null ? null : static function (array $rad, string $lage, string $orsak, int $forsok) use (&$ko): void {
        $ko[] = [$rad, $lage, $orsak, $forsok];
    };
    try {
        return flow_offert_logg_kor_inre($bygg, $skicka, $notera, $senMarkering, $samla);
    } finally {
        foreach ($ko as $a) {
            try {
                $status(...$a);
            } catch (Throwable) {
                // Loggen är sanningen. En missad rad på påminnelsen får inte välta kön.
            }
        }
    }
}

/** @return array{rad:int, lage:string, orsak:string} */
function flow_offert_logg_kor_inre(callable $bygg, callable $skicka, ?callable $notera, bool $senMarkering, ?callable $status): array
{
    $ingen = ['rad' => 0, 'lage' => '', 'orsak' => ''];
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO) {
        return $ingen;
    }
    $slut = static function (array $rad, string $fran, string $lage, string $orsak, string $text, bool|int $forsok = false, string $amne = '') use ($pdo, $notera, $status): array {
        // koad till koad i samma sekund ändrar inget i MySQL (0 rader), men försöket ska ändå synas på påminnelsen.
        // Tidräknaren följer med raden bara när den går tillbaka till kön (taket är totalt, inte i följd). Slutlägen får ren orsak.
        $orsak = $lage === 'koad'
            ? flow_offert_logg_med_tid($orsak, flow_offert_logg_tid_antal($orsak) ?: flow_offert_logg_tid_antal((string) $rad['orsak']))
            : flow_offert_logg_utan_tid($orsak);
        if (flow_offert_logg_satt($pdo, (int) $rad['id'], $fran, $lage, $orsak, $forsok, $amne) || $fran === $lage) {
            try {
                if ($text !== '' && $notera !== null) {
                    $notera($rad, $text);
                }
                if ($status !== null) {
                    $status($rad, $lage, $orsak, (int) (flow_offert_logg_rad($pdo, (int) $rad['id'])['forsok'] ?? 0));
                }
            } catch (Throwable) {
                // Raden är redan rätt i loggen. En missad anteckning får inte välta kön.
            }
        }

        // Träffade uppdateringen inte (en annan körning hann före) gäller det som står i loggen, inte det vi ville skriva.
        $nu = flow_offert_logg_rad($pdo, (int) $rad['id']) ?? [];

        return ['rad' => (int) $rad['id'], 'lage' => (string) ($nu['lage'] ?? $lage), 'orsak' => (string) ($nu['orsak'] ?? $orsak)];
    };
    $osaker = 'Osäkert om offerten gick. Titta i Skickat och skicka den manuellt om den saknas.';

    // Läs och märk under lås, så att bara en körning tar raden. Låset släpps före utskicket (docs/sql-regler.md avsnitt 3).
    if (!flow_db_get_lock($pdo, 'offert_logg')) {
        return $ingen;
    }
    try {
        // Rader som en död körning lämnade mitt i utskicket. Vi vet inte om mejlet gick: en människa tar dem.
        $gamla = $pdo->prepare('SELECT ' . FLOW_OFFERT_LOGG_KOLUMNER . " FROM offert_logg WHERE tenant_id = ? AND lage = 'skickar' AND andrad < ? ORDER BY id LIMIT 20");
        $gamla->execute([flow_tenant_param(), flow_offert_logg_now() - FLOW_OFFERT_LOGG_DOD_SEK]);
        foreach ($gamla->fetchAll(PDO::FETCH_ASSOC) as $kvar) {
            // Mejlet kontrolleras mot utskickspärrens kö: skickat → skickad, annars en människa (aldrig tillbaka i kön).
            $utfall = flow_offert_logg_utskick_utfall($pdo, (string) $kvar['adress'], (int) $kvar['andrad']);
            if ($utfall === 'skickad') {
                $slut($kvar, 'skickar', 'skickad', '', '');
            } else {
                $slut($kvar, 'skickar', 'manuell', 'osaker', $osaker);
            }
        }
        $rad = flow_tenant_query($pdo, 'SELECT ' . FLOW_OFFERT_LOGG_KOLUMNER . " FROM offert_logg WHERE tenant_id = ? AND lage = 'koad' ORDER BY forsok, andrad, id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($rad)) {
            return $ingen;
        }
        $id = (int) $rad['id'];
        // Bara en knapprad där människan gått förbi spärren med skäl (vag tvang) hoppar över dubblettkollen; övriga prövas som vanligt.
        $spar = (string) $rad['vag'] === 'tvang' ? '' : flow_offert_logg_spar($pdo, (string) $rad['adress'], (string) $rad['produkt'], $id, (string) $rad['vag'] === 'auto');
        if ($spar !== '') {
            return $slut($rad, 'koad', 'stoppad', 'dubblett', 'Ingen offert skickad: ' . $spar . ' (de senaste '
                . flow_offert_logg_fonster_dagar() . ' dagarna).');
        }
        $manuellt = 'Offerten kunde inte skickas efter ' . FLOW_OFFERT_LOGG_MAX_FORSOK . ' försök. Skicka den manuellt.';
        $tidBakom = flow_offert_logg_tid_antal((string) $rad['orsak']);
        if ($tidBakom >= FLOW_OFFERT_LOGG_MAX_TID) {
            return $slut($rad, 'koad', 'manuell', 'tidtak', 'Offerten hann inte skickas: tidsgräns mot xAI ' . $tidBakom . ' gånger. Skicka den manuellt.');
        }
        if ((int) $rad['forsok'] >= FLOW_OFFERT_LOGG_MAX_FORSOK) {
            return $slut($rad, 'koad', 'manuell', 'forsok', $manuellt);
        }
        // Försöket räknas FÖRE bygget. Dör processen i bygget (tidsgräns, minne) är det ändå räknat, och raden kan inte ta kön för alltid.
        flow_offert_logg_satt($pdo, $id, 'koad', 'koad', (string) $rad['orsak'], true);
        $sista = (int) $rad['forsok'] + 1 >= FLOW_OFFERT_LOGG_MAX_FORSOK;
        try {
            $mejl = $bygg($rad);
        } catch (Throwable) {
            $mejl = [];
        }
        if (!is_array($mejl) || $mejl === []) {
            return $sista
                ? $slut($rad, 'koad', 'manuell', 'bygge', 'Offerten kunde inte byggas. Skicka den manuellt.')
                : $slut($rad, 'koad', 'koad', 'bygge', '');
        }
        // Från och med nu räknas raden som skickad i dubblettkollen.
        if (!$senMarkering && !flow_offert_logg_satt($pdo, $id, 'koad', 'skickar', '')) {
            return $ingen;
        }
    } finally {
        flow_db_release_lock($pdo, 'offert_logg');
    }
    $markerad = !$senMarkering;
    $amne = '';
    $olast = false;
    // $markera($amne): precis före transporten. Automatiska rader prövas här mot dubblettspärren (samma adress och ämne, 30 dagar).
    $markera = static function (string $nyttAmne = '') use ($pdo, $rad, $id, $slut, &$markerad, &$amne, &$olast): bool {
        if (!flow_db_get_lock($pdo, 'offert_logg')) {
            return false;
        }
        try {
            $olast = false;
            $amne = $nyttAmne;
            if ((string) $rad['vag'] === 'auto') {
                $dubblett = flow_quote_duplicate_subject_block((string) $rad['adress'], $amne, (string) $rad['produkt'], $pdo);
                if ($dubblett === FLOW_OFFERT_DUBBLETT_OLAST) {
                    $olast = true; // inget utskick; raden går tillbaka till kön som ett misslyckat försök

                    return false;
                }
                if ($dubblett !== '') {
                    $slut($rad, 'koad', 'stoppad', 'dubblett', 'Ingen offert skickad: ' . $dubblett . ' (de senaste ' . FLOW_OFFERT_DUBBLETT_DAGAR . ' dagarna).');

                    return false;
                }
            }
            if (!flow_offert_logg_satt($pdo, $id, 'koad', 'skickar', '')) {
                return false;
            }
            $markerad = true;
            // Ett annat ärende för samma kund kan ha hunnit före medan mejlet byggdes.
            $spar = (string) $rad['vag'] === 'tvang' ? '' : flow_offert_logg_spar($pdo, (string) $rad['adress'], (string) $rad['produkt'], $id, (string) $rad['vag'] === 'auto');
            if ($spar !== '') {
                $slut($rad, 'skickar', 'stoppad', 'dubblett', 'Ingen offert skickad: ' . $spar . ' (de senaste '
                    . flow_offert_logg_fonster_dagar() . ' dagarna).');

                return false;
            }

            return true;
        } finally {
            flow_db_release_lock($pdo, 'offert_logg');
        }
    };
    // Slår körningen i Loopias tak (fatal tidsgräns) kör PHP detta. En död process utan det fångas av flow_offert_logg_kor_inre nästa gång (rader i skickar).
    $pagar = true;
    register_shutdown_function(static function () use (&$pagar, $pdo, $rad, $tidBakom, &$markerad): void {
        if (!$pagar) {
            return;
        }
        $pagar = false;
        try {
            flow_offert_logg_avbrutet($pdo, $rad, $tidBakom, $markerad);
        } catch (Throwable) {
        }
    });
    try {
        $svar = (string) $skicka($rad, $mejl, $markera);
    } catch (Throwable) {
        $svar = '';
    } finally {
        $pagar = false;
    }
    if ($olast) {
        $svar = 'nej:' . FLOW_OFFERT_DUBBLETT_OLAST;
    }
    $nu = flow_offert_logg_rad($pdo, $id) ?? [];
    $lage = (string) ($nu['lage'] ?? '');
    if ($lage !== 'koad' && $lage !== 'skickar') {
        return ['rad' => $id, 'lage' => $lage, 'orsak' => (string) ($nu['orsak'] ?? '')]; // redan avgjord (dubblett i markeringen, eller en annan körning)
    }
    if ($lage === 'skickar' && !$markerad) {
        return ['rad' => $id, 'lage' => $lage, 'orsak' => '']; // en annan körning tog raden och skickar den; rör den inte
    }
    if (str_starts_with($svar, 'stopp:')) {
        // Regelns skäl syns i orsak (maskad, VARCHAR 32), inte bara i ärendets anteckning.
        $regel = trim(substr($svar, 6));
        $kort = function_exists('flow_log_mask_text') ? flow_log_mask_text($regel) : '';

        return $slut($rad, $lage, 'stoppad', $kort === '' ? 'regel' : mb_substr('regel:' . $kort, 0, 32), 'Ingen offert skickad: ' . $regel);
    }
    if (str_starts_with($svar, 'perm:')) {
        // Felet kan aldrig rätta sig självt (ärendet finns inte, indata saknas): stoppa direkt med orsaken.
        $fel = trim(substr($svar, 5));

        return $slut($rad, $lage, 'stoppad', mb_substr('perm:' . $fel, 0, 32), 'Ingen offert skickad: ' . $fel . '. Felet rättar sig inte själv. Skicka den manuellt om den ska gå.');
    }
    if ($svar === 'tid' || $svar === 'utkast') {
        // Tidsgräns mot xAI och utkaststeget ger tillbaka försöket och räknas i stället mot MAX_TID.
        $n = $tidBakom + 1;
        if ($n >= FLOW_OFFERT_LOGG_MAX_TID) {
            return $slut($rad, $lage, 'manuell', 'tidtak|t' . $n, 'Offerten hann inte skickas: tidsgräns mot xAI ' . $n . ' gånger. Skicka den manuellt.', -1);
        }

        return $slut($rad, $lage, 'koad', ($svar === 'tid' ? 'tid:' : 'utkast:') . $n, '', -1);
    }
    if ($svar === 'nej' || str_starts_with($svar, 'nej:') || $lage === 'koad') {
        $detalj = str_starts_with($svar, 'nej:') ? trim(substr($svar, 4)) : '';
        $orsakUt = $detalj === '' ? 'utskick' : mb_substr('utskick:' . $detalj, 0, 32);

        return $sista
            ? $slut($rad, $lage, 'manuell', $orsakUt, 'Offerten kunde inte skickas efter ' . FLOW_OFFERT_LOGG_MAX_FORSOK . ' försök' . ($detalj === '' ? '' : ' (' . $detalj . ')') . '. Skicka den manuellt.')
            : $slut($rad, $lage, 'koad', $orsakUt, '');
    }
    if ($svar === 'skickad') {
        return $slut($rad, 'skickar', 'skickad', '', '', false, $amne);
    }
    if ($svar === 'sparr') {
        return $slut($rad, 'skickar', 'manuell', 'sparr', 'Utskickspärren har tagit offerten och skickar den inom några minuter. Titta i Skickat innan du skickar manuellt.');
    }

    // Utskicket började men svaret uteblev: bara tydligt spår i utskickspärrens kö avgör, annars tar en människa raden.
    $utfall = flow_offert_logg_utskick_utfall($pdo, (string) $rad['adress'], (int) ($nu['andrad'] ?? 0));
    if ($utfall === 'skickad') {
        return $slut($rad, 'skickar', 'skickad', '', '', false, $amne);
    }

    return $slut($rad, 'skickar', 'manuell', 'osaker', $osaker);
}

/**
 * Allt som hänt för en adress, nyast först. Det är här man söker.
 *
 * @return list<array<string, mixed>>
 */
function flow_offert_logg_for_adress(string $email): array
{
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $q = $pdo->prepare('SELECT ' . FLOW_OFFERT_LOGG_KOLUMNER . ' FROM offert_logg WHERE tenant_id = ? AND adress = ? ORDER BY id DESC LIMIT 200');
    $q->execute([flow_tenant_param(), flow_offert_logg_adress($email)]);

    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Sant när offerterna går genom offertloggen. Av med config-nyckeln offert_logg_av.
 * shortcut: testskript kör gamla kön tills de gamla testerna tas bort (sista PR:en); ett test slår på med $GLOBALS['_FLOW_OFFERT_LOGG'].
 */
function flow_offert_logg_pa(): bool
{
    if (array_key_exists('_FLOW_OFFERT_LOGG', $GLOBALS)) {
        return !empty($GLOBALS['_FLOW_OFFERT_LOGG']);
    }
    if (function_exists('flow_quote_transport_script_is_test') && flow_quote_transport_script_is_test()) {
        return false;
    }

    return !function_exists('flow_config') || empty(flow_config()['offert_logg_av']);
}

/** Kundens adress i ärendet, samma uppslag som offertbygget gör. Tom sträng när den saknas. */
function flow_offert_logg_arende_adress(string $arende): string
{
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($arende) : null;
    if (!is_array($thread)) {
        return '';
    }
    $msg = function_exists('flow_auto_quote_lead_message') ? (array) flow_auto_quote_lead_message($thread) : [];
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = trim((string) (is_array($cust) ? ($cust['email'] ?? '') : ''));
    if ($email === '') {
        $email = trim((string) ($msg['from'] ?? ''));
    }

    return filter_var($email, FILTER_VALIDATE_EMAIL) ? flow_offert_logg_adress($email) : '';
}

/**
 * Skriver inte offert- eller köstatus i påminnelsen. Läge syns i inkorgen.
 * En anteckning som en människa skrivit lämnas orörd.
 */
function flow_offert_logg_pa_paminnelse(string $arende, string $text, string $produkt = ''): void
{
    unset($arende, $text, $produkt);
}

/** Antal tidsgräns- och utkaststeg som står i orsak («tid:3», «utkast:2»), annars 0. */
function flow_offert_logg_tid_antal(string $orsak): int
{
    return preg_match('/(?:^(?:tid|utkast):|\|t)(\d+)$/', $orsak, $m) === 1 ? (int) $m[1] : 0;
}

/** Orsaken utan tidräknaren («utskick:sending|t3» blir «utskick:sending»). */
function flow_offert_logg_utan_tid(string $orsak): string
{
    return (string) preg_replace('/\|t\d+$/', '', $orsak);
}

/** Lägger tidräknaren sist i orsaken (VARCHAR 32). «tid:N» och «utkast:N» bär den redan. */
function flow_offert_logg_med_tid(string $orsak, int $n): string
{
    $orsak = flow_offert_logg_utan_tid($orsak);
    if ($n < 1 || preg_match('/^(?:tid|utkast):\d+$/', $orsak) === 1) {
        return $orsak;
    }
    $svans = '|t' . $n;

    return mb_substr($orsak, 0, 32 - strlen($svans)) . $svans;
}

/**
 * Fel från flow_auto_send_quote (ok=false, ingen action) som aldrig rättar sig själva: samma ärende ger samma fel varje gång.
 * Allt annat (tidsgräns, transport, sending, tomt svar) försöks om.
 */
function flow_offert_logg_permanent_fel(string $fel): bool
{
    if (in_array($fel, ['not_found', 'thread_id saknas', 'answer saknas', 'answer ska vara text', 'answer är längre än 500 tecken'], true)) {
        return true;
    }

    return str_starts_with($fel, 'offer ska vara') || str_starts_with($fel, 'product ska vara') || str_starts_with($fel, 'dry=0 kräver');
}

/** Texten på påminnelsen för ett läge i loggen. */
function flow_offert_logg_lagestext(string $lage, string $orsak, int $forsok, string $vag = 'auto'): string
{
    $orsak = flow_offert_logg_utan_tid($orsak);
    $nu = date('j/n H:i');
    if ($lage === 'koad') {
        if (str_starts_with($orsak, 'tid:')) {
            return 'tidsgräns mot xAI ' . $nu . ' (' . flow_offert_logg_tid_antal($orsak) . ' av ' . FLOW_OFFERT_LOGG_MAX_TID . '). Nytt försök inom några minuter.';
        }
        if (str_starts_with($orsak, 'utkast:')) {
            return 'svaret på kundens fråga är hämtat ' . $nu . ', offerten skickas vid nästa körning.';
        }
        $detalj = str_contains($orsak, ':') ? ' (' . substr($orsak, (int) strpos($orsak, ':') + 1) . ')' : '';

        if ($forsok < 1 && in_array($vag, ['manuell', 'tvang'], true)) {
            return 'köad av Skicka offert ' . $nu . ', skickas inom 5–10 minuter.';
        }

        return $forsok < 1
            ? 'köad ' . $nu . ', skickas automatiskt.'
            : 'försök ' . $forsok . ' av ' . FLOW_OFFERT_LOGG_MAX_FORSOK . ' misslyckades' . $detalj . ' ' . $nu . '. Nytt försök inom några minuter.';
    }
    if ($lage === 'skickad') {
        return 'skickad ' . $nu . '.';
    }
    if ($lage === 'stoppad') {
        if (str_starts_with($orsak, 'perm:')) {
            return 'inte skickad ' . $nu . ': ' . substr($orsak, 5) . ' (felet rättar sig inte själv).';
        }

        return 'inte skickad ' . $nu . ($orsak === 'dubblett' ? ': kunden har redan fått samma offert.' : ': stoppad av en regel, se ärendet.');
    }
    if ($lage === 'manuell') {
        return match ($orsak) {
            'osaker' => 'OSÄKERT om den gick ' . $nu . '. Titta i Skickat och skicka manuellt om den saknas.',
            'sparr' => 'ligger hos utskickspärren ' . $nu . ' och skickas inom några minuter. Titta i Skickat innan du skickar manuellt.',
            'gammal_ko' => 'låg kvar i gamla offertkön och skickades inte ' . $nu . '. Skicka igen med Skicka offert.',
            'tidtak' => 'MISSLYCKADES ' . $nu . ' (tidsgräns mot xAI ' . FLOW_OFFERT_LOGG_MAX_TID . ' gånger). Skicka den manuellt.',
            default => 'MISSLYCKADES' . (str_starts_with($orsak, 'utskick:') ? ' (' . substr($orsak, 8) . ')' : '') . ' ' . $nu . '. Skicka den manuellt.',
        };
    }

    return $lage . ' ' . $nu . '.';
}

/**
 * Tom sträng när ärendets påminnelse saknar produkt eller har samma produktfamilj som köraden.
 * Annars orsaken: påminnelsen och offerten skulle säga olika saker, så kön skickar inte.
 */
function flow_offert_logg_paminnelse_annan_produkt(string $arende, string $produkt): string
{
    if ($arende === '' || !function_exists('flow_quote_deliver_reminder_id') || !function_exists('flow_inkorg_reminder_offer') || !function_exists('flow_store')) {
        return '';
    }
    $id = flow_quote_deliver_reminder_id($arende);
    $rem = $id > 0 ? flow_store()->getReminder($id) : null;
    $pa = is_array($rem) ? flow_offert_logg_familj(flow_inkorg_reminder_offer($rem)) : '';
    $ko = flow_offert_logg_familj($produkt);
    if ($pa === '' || $ko === '' || $pa === $ko) {
        return '';
    }

    return 'köad produkt ' . $ko . ' men påminnelsen gäller ' . $pa . ', skicka manuellt';
}

/** Offertloggens läge i klartext, för panelen. Tom sträng för okänt läge. */
function flow_offert_logg_klartext(string $lage, string $orsak): string
{
    $orsak = flow_offert_logg_utan_tid($orsak);
    if ($lage === 'koad') {
        return 'köad, skickas inom några minuter';
    }
    if ($lage === 'skickar') {
        return 'utskicket pågår';
    }
    if ($lage === 'skickad') {
        return 'skickad';
    }
    if ($lage === 'stoppad') {
        return match (true) {
            $orsak === 'dubblett' => 'stoppad: kunden hade redan fått samma offert',
            str_starts_with($orsak, 'regel') => 'stoppad av en regel' . (str_starts_with($orsak, 'regel:') ? ' (' . substr($orsak, 6) . ')' : '') . ', se ärendet',
            str_starts_with($orsak, 'perm:') => 'stoppad: ' . substr($orsak, 5),
            default => 'stoppad',
        };
    }
    if ($lage === 'manuell') {
        return match (true) {
            $orsak === 'osaker' => 'osäkert om offerten gick, kontrollera Skickat',
            $orsak === 'sparr' => 'ligger hos utskickspärren, kontrollera Skickat',
            $orsak === 'gammal_ko' => 'låg kvar i gamla offertkön och skickades inte',
            $orsak === 'tidtak' => 'hann inte skickas (tidsgräns), en människa måste skicka den med Skicka offert',
            default => 'kunde inte skickas efter ' . FLOW_OFFERT_LOGG_MAX_FORSOK . ' försök, en människa tar den',
        };
    }

    return '';
}

/** Senaste raden i loggen för ärendet (alla produkter) som array med lage och orsak, annars null. Bara läsning. */
function flow_offert_logg_senaste_for_arende(string $arende): ?array
{
    $pdo = $arende !== '' ? flow_offert_logg_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    $q = $pdo->prepare('SELECT ' . FLOW_OFFERT_LOGG_KOLUMNER . ' FROM offert_logg WHERE tenant_id = ? AND arende = ? ORDER BY id DESC LIMIT 1');
    $q->execute([flow_tenant_param(), $arende]);
    $row = $q->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/** Spärrtexten för ärendets kund och produkt (tom när inget spärrar). $mjuk tar med det som bara kan ha gått (varning). Bara läsning. */
function flow_offert_logg_spar_arende(string $arende, string $produkt, bool $mjuk = false): string
{
    $pdo = flow_offert_logg_pdo();
    $familj = flow_offert_logg_familj($produkt);
    $email = flow_offert_logg_arende_adress($arende);
    if (!$pdo instanceof PDO || $familj === '' || $email === '') {
        return '';
    }

    return flow_offert_logg_spar($pdo, $email, $familj, 0, $mjuk);
}

/** Köar en automatisk offert för ärendet. Saknas kundens adress skrivs det i ärendet. */
function flow_offert_logg_koa_arende(string $arende, string $produkt): int
{
    $email = flow_offert_logg_arende_adress($arende);
    if ($email === '') {
        if (function_exists('flow_auto_note')) {
            flow_auto_note($arende, 'Ingen offert skickad: kundens e-postadress saknas. Skicka manuellt.');
        }

        return 0;
    }

    $id = flow_offert_logg_koa($arende, $email, $produkt);
    if ($id > 0) {
        $rad = flow_offert_logg_rad(flow_offert_logg_pdo(), $id) ?? [];
        if ((string) ($rad['lage'] ?? '') === 'koad' && (int) ($rad['forsok'] ?? 0) === 0) {
            flow_offert_logg_pa_paminnelse($arende, flow_offert_logg_lagestext('koad', '', 0), $produkt);
        }
    }

    return $id;
}

/** Rader som låg öppna i gamla offertkön när den stängdes av: en människa tar dem. Inget skickas om automatiskt. */
function flow_offert_logg_flytta_gamla(PDO $pdo): int
{
    $n = 0;
    try {
        $repo = flow_quote_repo($pdo);
        // Bara rader som legat minst tio minuter: ett knapputskick som pågår just nu rörs inte.
        foreach ($repo->selectOpenForOffertLogg(5, time() - 600) as $gammal) {
            $arende = (string) $gammal['thread_id'];
            $produkt = flow_offert_logg_familj((string) $gammal['product']);
            $email = flow_offert_logg_arende_adress($arende);
            $now = flow_offert_logg_now();
            flow_sql_insert_id(
                $pdo,
                'offert_logg',
                ['skapad', 'andrad', 'arende', 'adress', 'produkt', 'lage', 'orsak', 'vag'],
                [$now, $now, $arende, $email, $produkt !== '' ? $produkt : (string) $gammal['product'], 'manuell', 'gammal_ko', 'auto']
            );
            $repo->finalize((string) $gammal['idem_key'], 'skipped', 'offert_logg', flow_quote_outbox_now());
            if (function_exists('flow_auto_note')) {
                flow_auto_note($arende, 'Offerten låg kvar i offertkön utan att skickas. Titta i Skickat och skicka den manuellt om den saknas.');
            }
            flow_offert_logg_pa_paminnelse($arende, 'låg kvar i kön utan att skickas ' . date('j/n H:i') . '. Titta i Skickat och skicka manuellt om den saknas.', (string) $gammal['product']);
            $n++;
        }
    } catch (Throwable) {
        // Gamla tabellen saknas eller går inte att läsa: inget att flytta.
    }

    return $n;
}

/**
 * Tolkar svaret från flow_auto_send_quote till ett utfall för kön (se $skicka i flow_offert_logg_kor_inre).
 * $startat: utskicket började redan, så allt som inte är ja är osäkert.
 * redan_mailad och history_unread är stopp: offerten har gått, eller det går inte att visa att den inte gått. Tidsgränsen prövas först.
 */
function flow_offert_logg_tolka_svar(array $res, bool $startat): string
{
    $action = (string) ($res['action'] ?? '');
    $why = trim((string) ($res['why'] ?? $res['error'] ?? ''));
    if (!empty($res['queued']) || $action === 'waiting' || $why === 'send_guard_queued') {
        return $startat ? 'sparr' : 'nej';
    }
    if (!empty($res['sent']) || $action === 'quoted') {
        return 'skickad';
    }
    if ($startat) {
        return ''; // utskicket började och vi fick inget ja: osäkert
    }
    $liten = mb_strtolower($why);
    if ($action === 'retry' && !empty($res['draft'])) {
        return 'utkast'; // bara utkastet till kundens fråga hämtades, inget utskick försökte
    }
    if (str_contains($liten, 'tidsgr') || str_contains($liten, 'timeout')) {
        return 'tid';
    }
    $tid = $action === 'retry' || $why === '';
    if (in_array($action, ['redan_mailad', 'history_unread'], true)
        || (!$tid && (in_array($action, ['hold', 'skip', 'closed', 'blocked_duplicate'], true) || !empty($res['already_sent'])))) {
        return 'stopp:' . $why;
    }
    if ($action === '' && empty($res['ok']) && flow_offert_logg_permanent_fel($why)) {
        return 'perm:' . $why;
    }

    return $why === '' ? 'nej' : 'nej:' . mb_substr($why, 0, 24);
}

const FLOW_OFFERT_LOGG_SPARR_ANTECKNING = 'Utskickspärren har tagit offerten';

/** Rader som står manuell/sparr och är ändrade inom så här många dagar rättas efterhand. */
const FLOW_OFFERT_LOGG_RATTA_DAGAR = 7;

/**
 * Spärrens kö har skickat offerten för ärendet: sparr-raderna för samma produkt (familj) vars sparr-tid är före nu
 * blir skickade, och spärranteckningen byts mot «Offerten skickades HH:MM (via utskickspärren).».
 * Anteckningen byts bara om minst en rad ändrades, eller om ingen sparr-rad för produkten står kvar men en
 * skickad rad för samma produkt finns (offerten hör då till anteckningen). Skickar inget. Idempotent.
 * $radId begränsar till just den sparr-raden (efterhandsrättningen); $gransTs (> 0) rör bara sparr-rader med andrad <= gränsen
 * (köradens created_at: sparren skedde innan offerten köades), så en senare sparr-rad med väntande offert lämnas.
 * Skapar inte påminnelsen (det gör flow_quote_deliver_settle respektive flow_offert_logg_ratta_efterhand).
 */
function flow_offert_logg_ko_skickad(string $arende, string $klockan = '', string $produkt = '', int $radId = 0, int $gransTs = 0): bool
{
    $arende = trim($arende);
    $pdo = $arende !== '' ? flow_offert_logg_pdo() : null;
    $familj = flow_offert_logg_familj($produkt);
    if (!$pdo instanceof PDO || $familj === '') {
        return false;
    }
    $now = flow_offert_logg_now();
    $q = $pdo->prepare("SELECT id, produkt, andrad FROM offert_logg WHERE tenant_id = ? AND arende = ? AND lage = 'manuell' AND orsak = 'sparr' AND andrad <= ? ORDER BY id DESC");
    $q->execute([flow_tenant_param(), $arende, $gransTs > 0 ? min($now, $gransTs) : $now]);
    $andrat = false;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rad) {
        if ($radId > 0 && (int) $rad['id'] !== $radId) {
            continue;
        }
        if (flow_offert_logg_familj((string) $rad['produkt']) !== $familj) {
            continue;
        }
        if (flow_offert_logg_satt($pdo, (int) $rad['id'], 'manuell', 'skickad', '')) {
            $andrat = true;
        }
    }
    $hort = $andrat;
    if (!$hort) {
        // Ingen rad ändrades: anteckningen hör bara till offerten om en skickad rad för samma produkt finns och ingen sparr-rad för den väntar.
        $k = $pdo->prepare("SELECT produkt, lage, orsak FROM offert_logg WHERE tenant_id = ? AND arende = ? AND lage IN ('skickad', 'manuell')");
        $k->execute([flow_tenant_param(), $arende]);
        $skickad = false;
        foreach ($k->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rad) {
            if (flow_offert_logg_familj((string) $rad['produkt']) !== $familj) {
                continue;
            }
            if ((string) $rad['lage'] === 'manuell' && (string) $rad['orsak'] === 'sparr') {
                $skickad = false;
                break;
            }
            $skickad = $skickad || (string) $rad['lage'] === 'skickad';
        }
        $hort = $skickad;
    }
    if (!$hort) {
        return false;
    }
    $hhmm = preg_match('/^(\d{2}:\d{2})/', $klockan, $m) === 1 ? $m[1] : date('H:i', $now);
    $text = 'Offerten skickades ' . $hhmm . ' (via utskickspärren).';
    if (function_exists('flow_inkorg_thread_write')) {
        $byttes = false;
        try {
            flow_inkorg_thread_write($arende, static function (array $t) use ($text, &$byttes): array {
                $drafts = (array) ($t['drafts'] ?? []);
                foreach ($drafts as $i => $d) {
                    if (is_array($d) && ($d['kind'] ?? '') === 'note' && ($d['source'] ?? '') === 'grok-auto'
                        && str_starts_with(trim((string) ($d['body'] ?? '')), FLOW_OFFERT_LOGG_SPARR_ANTECKNING)) {
                        $drafts[$i]['body'] = $text;
                        $byttes = true;
                    }
                }
                $t['drafts'] = $drafts;

                return $t;
            });
        } catch (Throwable) {
        }
        $andrat = $andrat || $byttes;
    }

    return $andrat;
}

/**
 * Efterhandsrättning: sparr-rader (ändrade senaste FLOW_OFFERT_LOGG_RATTA_DAGAR dagarna) vars offert bevisligen gått ut
 * EFTER att raden spärrades. Bevis, per rad: (a) senaste offert-raden i mail_queue för tråden och produktens familj är
 * sent med sent_at efter sparr-tiden (en nyare väntande/skickande/misslyckad/stoppad rad gör att inget rättas), eller
 * (b) quote_outbox sent/reminder_created/done för tråden och familjen med updated_at efter sparr-tiden.
 * Utan bevis rörs raden inte. Bara med bevis markeras raden skickad, anteckningen byts och påminnelsen skapas.
 * Skickar INGET mejl. Idempotent. Högst $max rader per anrop. En fråga mot offert_logg, en mot mail_queue, en mot quote_outbox.
 */
function flow_offert_logg_ratta_efterhand(int $max = 5): int
{
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO) {
        return 0;
    }
    $now = flow_offert_logg_now();
    try {
        $q = $pdo->prepare("SELECT id, arende, produkt, andrad FROM offert_logg WHERE tenant_id = ? AND lage = 'manuell' AND orsak = 'sparr' AND andrad >= ? AND andrad <= ? ORDER BY id DESC" . flow_sql_limit_clause(max(1, $max) * 4));
        $q->execute([flow_tenant_param(), $now - FLOW_OFFERT_LOGG_RATTA_DAGAR * 86400, $now]);
        $rader = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return 0;
    }
    $trader = [];
    foreach ($rader as $rad) {
        if ((string) $rad['arende'] !== '') {
            $trader[(string) $rad['arende']] = true;
        }
    }
    if ($trader === []) {
        return 0;
    }
    $trader = array_keys($trader);
    $kopar = [];
    try {
        $mq = function_exists('flow_mail_queue_pdo') ? flow_mail_queue_pdo() : null;
        if ($mq instanceof PDO) {
            $kopar['mq'] = flow_mail_queue_repo($mq)->offerProofRows($trader);
        }
    } catch (Throwable) {
    }
    try {
        $ob = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
        if ($ob instanceof PDO) {
            $kopar['ob'] = flow_quote_repo($ob)->selectDeliveredForThreads($trader);
        }
    } catch (Throwable) {
    }
    $n = 0;
    foreach ($rader as $rad) {
        if ($n >= $max) {
            break;
        }
        $tid = (string) $rad['arende'];
        $produkt = (string) $rad['produkt'];
        $familj = flow_offert_logg_familj($produkt);
        $sparrTid = (int) $rad['andrad'];
        if ($tid === '' || $familj === '') {
            continue;
        }
        try {
            [$skickad, $klockan] = flow_offert_logg_bevis($kopar, $tid, $familj, $sparrTid);
            if (!$skickad) {
                continue;
            }
            // offertko-jobbet laddar inte quote_deliver.php självt: ladda den, annars hoppas påminnelsen tyst över.
            if (!function_exists('flow_quote_deliver_reminder') && is_file(__DIR__ . '/quote_deliver.php')) {
                require_once __DIR__ . '/quote_deliver.php';
            }
            if (function_exists('flow_quote_deliver_reminder')) {
                flow_quote_deliver_reminder($tid, $produkt, ['offer' => $produkt, 'via' => 'mail_queue']);
            }
            if (flow_offert_logg_ko_skickad($tid, $klockan, $produkt, (int) $rad['id'])) {
                $n++;
            }
        } catch (Throwable) {
        }
    }

    return $n;
}

/**
 * Bevis att offerten för tråden och familjen gått ut efter $sparrTid (0 = när som helst).
 * (a) senaste offert-raden i mail_queue är sent (sent_at >= $sparrTid), eller (b) outbox sent/reminder_created/done
 * uppdaterad >= $sparrTid och ingen nyare ej skickad rad i kön. Returnerar [bevisad, HH:MM].
 *
 * @param array<string, list<array<string, mixed>>> $kopar
 * @return array{0: bool, 1: string}
 */
function flow_offert_logg_bevis(array $kopar, string $tid, string $familj, int $sparrTid): array
{
    foreach ($kopar['mq'] ?? [] as $r) {
        if ((string) $r['thread_id'] !== $tid || flow_offert_logg_familj((string) $r['product']) !== $familj) {
            continue;
        }
        $sentTs = (string) $r['status'] === 'sent' ? (int) strtotime((string) ($r['sent_at'] ?? '')) : 0;
        if ($sentTs >= $sparrTid && $sentTs > 0) {
            return [true, substr((string) $r['sent_at'], 11, 5)];
        }
        break; // bara den senaste raden gäller
    }
    $skickad = false;
    foreach ($kopar['ob'] ?? [] as $r) {
        if ((string) $r['thread_id'] === $tid && flow_offert_logg_familj((string) $r['product']) === $familj
            && (int) strtotime((string) $r['updated_at']) >= $sparrTid) {
            $skickad = true;
            break;
        }
    }
    if ($skickad) {
        foreach ($kopar['mq'] ?? [] as $r) {
            if ((string) $r['thread_id'] === $tid && flow_offert_logg_familj((string) $r['product']) === $familj) {
                if ((string) $r['status'] !== 'sent') {
                    $skickad = false;
                }
                break;
            }
        }
    }

    return [$skickad, ''];
}

/**
 * Har ärendet spärrens ersatta anteckning «Offerten skickades HH:MM (via utskickspärren).» (grok-auto)?
 */
function flow_offert_logg_har_ersatt_anteckning(string $tid): bool
{
    if (!function_exists('flow_auto_thread_by_id')) {
        return false;
    }
    $t = flow_auto_thread_by_id($tid);
    foreach ((array) (is_array($t) ? ($t['drafts'] ?? []) : []) as $d) {
        if (is_array($d) && ($d['kind'] ?? '') === 'note' && ($d['source'] ?? '') === 'grok-auto'
            && preg_match('/^Offerten skickades \d{2}:\d{2} \(via utskickspärren\)\./u', trim((string) ($d['body'] ?? ''))) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * Andra passet: rader som redan rättats (lage=skickad, ändrade senaste dagarna) vars ärende har den ersatta anteckningen
 * men saknar påminnelse. Samma bevis som första passet (utan tidsgräns), skapar påminnelsen, skickar inget. Idempotent.
 */
function flow_offert_logg_ratta_pamin_saknas(int $max = 5): int
{
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO || $max < 1) {
        return 0;
    }
    $now = flow_offert_logg_now();
    try {
        $q = $pdo->prepare("SELECT id, arende, produkt FROM offert_logg WHERE tenant_id = ? AND lage = 'skickad' AND andrad >= ? AND andrad <= ? ORDER BY id DESC" . flow_sql_limit_clause($max * 8));
        $q->execute([flow_tenant_param(), $now - FLOW_OFFERT_LOGG_RATTA_DAGAR * 86400, $now]);
        $rader = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return 0;
    }
    $trader = [];
    foreach ($rader as $rad) {
        if ((string) $rad['arende'] !== '') {
            $trader[(string) $rad['arende']] = true;
        }
    }
    if ($trader === []) {
        return 0;
    }
    $trader = array_keys($trader);
    $kopar = [];
    try {
        $mq = function_exists('flow_mail_queue_pdo') ? flow_mail_queue_pdo() : null;
        if ($mq instanceof PDO) {
            $kopar['mq'] = flow_mail_queue_repo($mq)->offerProofRows($trader);
        }
    } catch (Throwable) {
    }
    try {
        $ob = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
        if ($ob instanceof PDO) {
            $kopar['ob'] = flow_quote_repo($ob)->selectDeliveredForThreads($trader);
        }
    } catch (Throwable) {
    }
    if (!function_exists('flow_quote_deliver_reminder') && is_file(__DIR__ . '/quote_deliver.php')) {
        require_once __DIR__ . '/quote_deliver.php';
    }
    if (!function_exists('flow_quote_deliver_reminder') || !function_exists('flow_quote_deliver_reminder_id')) {
        return 0;
    }
    $n = 0;
    $sedd = [];
    foreach ($rader as $rad) {
        if ($n >= $max) {
            break;
        }
        $tid = (string) $rad['arende'];
        $produkt = (string) $rad['produkt'];
        $familj = flow_offert_logg_familj($produkt);
        if ($tid === '' || $familj === '' || isset($sedd[$tid . '|' . $familj])) {
            continue;
        }
        $sedd[$tid . '|' . $familj] = true;
        try {
            if (!flow_offert_logg_har_ersatt_anteckning($tid)) {
                continue;
            }
            $finns = flow_quote_deliver_reminder_id($tid);
            if ($finns > 0) {
                if (function_exists('flow_quote_deliver_fix_unknown_title')) {
                    flow_quote_deliver_fix_unknown_title($finns, $produkt); // återanvänd «okänd produkt»-titel
                }
                continue;
            }
            [$bevisad] = flow_offert_logg_bevis($kopar, $tid, $familj, 0);
            if (!$bevisad) {
                continue;
            }
            if (flow_quote_deliver_reminder($tid, $produkt, ['offer' => $produkt, 'via' => 'mail_queue']) > 0) {
                $n++;
            }
        } catch (Throwable) {
        }
    }

    return $n;
}

/**
 * Jobbet offertko: en körning av kön mot det riktiga offertbygget (flow_auto_send_quote) och utskickspärren.
 *
 * @return array<string, mixed>
 */
function flow_offert_logg_jobb(?float $deadline): array
{
    $ut = ['ok' => true, 'ran' => 0, 'sent' => 0, 'count' => 0];
    // Test, demo och isolering skickar aldrig. Samma stopp som gamla kön hade.
    if (function_exists('flow_quote_transport_halt') && flow_quote_transport_halt()) {
        $hard = (function_exists('flow_isolation_active') && flow_isolation_active())
            || getenv('FLOW_ISOLATION') === '1';
        if ($hard || empty($GLOBALS['_FLOW_TICK'])) {
            return $ut + ['skipped' => 'av'];
        }
    }
    // Omslagspaus: ingen rad tas, annars stoppas den och spärras.
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return $ut + ['skipped' => 'omslag'];
    }
    $pdo = flow_offert_logg_pdo();
    if (!$pdo instanceof PDO) {
        return $ut + ['skipped' => 'sql'];
    }
    flow_offert_logg_flytta_gamla($pdo);
    try {
        flow_offert_logg_ratta_efterhand(5); // skickar inget: rättar bara rader där spärrens kö redan skickat
        flow_offert_logg_ratta_pamin_saknas(5); // skickar inget: påminnelse till rader som rättats utan påminnelse
    } catch (Throwable) {
    }
    // Takten: spärren släpper ett automatiskt mejl per fem minuter. Är det för tidigt väntar kön, så att spärren inte tar mejlet till sin egen kö.
    if (function_exists('flow_send_guard_latest_auto')) {
        try {
            $senast = flow_send_guard_latest_auto($pdo, 'email');
            if ($senast !== null && $senast > time() - 300) {
                return $ut + ['skipped' => 'takt'];
            }
        } catch (Throwable) {
        }
    }
    $prevDeadline = $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] ?? null;
    if ($deadline !== null) {
        $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $deadline;
    }
    $skicka = static function (array $rad, array $mejl, callable $markera): string {
        $annan = flow_offert_logg_paminnelse_annan_produkt((string) $rad['arende'], (string) $rad['produkt']);
        if ($annan !== '') {
            return 'stopp:' . $annan;
        }
        $startat = false;
        $GLOBALS['_FLOW_OFFERT_LOGG_RAD'] = (int) $rad['id'];
        $GLOBALS['_FLOW_OFFERT_LOGG_FORE_UTSKICK'] = static function (string $amne = '') use ($markera, &$startat): bool {
            $startat = $markera($amne);

            return $startat;
        };
        if (function_exists('flow_quote_drain_row_begin')) {
            flow_quote_drain_row_begin();
        }
        // Knappens rader körs i knappkontexten, som gamla synkrona vägen gjorde: automatikens spärrar (tidigare ärende, kedjedubblett,
        // Grok osäker, behöver granskas, no_auto, BRF/företag) gäller inte det en människa bett om. Dubblettspärren prövades vid trycket.
        $knapp = flow_offert_logg_knapp_rad($rad);
        $tvang = (string) ($rad['vag'] ?? '') === 'tvang';
        if ($knapp && function_exists('flow_quote_outbox_ctx_begin')) {
            flow_quote_outbox_ctx_begin();
        }
        try {
            $in = function_exists('flow_quote_outbox_send_input')
                ? flow_quote_outbox_send_input((string) $rad['arende'], (string) $rad['produkt'])
                : ['thread_id' => (string) $rad['arende'], 'dry' => 0];
            // Ingen force_product: den hoppar över klassningens håll och skriver en manuell klassning på ärendet.
            // Köad produkt går i stället med som queued_product, och bygget skickar inget om ärendet nu är en annan produkt.
            unset($in['product'], $in['force_product']);
            $in['queued_product'] = (string) $rad['produkt'];
            // Knappens rad (vag manuell) skickas som manuell offert, automatiska som automatiska.
            $in['automatic'] = $knapp ? 0 : 1;
            if ($tvang && function_exists('flow_offer_force_trust')) {
                // Skälet angavs och loggades när knappen trycktes (offer_send_one, händelsen override).
                $in['force_already_out'] = 1;
                $in['override_reason'] = 'Skicka offert: förbi dubblettspärren med skäl vid trycket';
                flow_offer_force_trust(true);
            }
            $res = flow_auto_send_quote($in);
        } finally {
            if ($tvang && function_exists('flow_offer_force_trust')) {
                flow_offer_force_trust(false);
            }
            if ($knapp && function_exists('flow_quote_outbox_ctx_end')) {
                flow_quote_outbox_ctx_end();
            }
            unset($GLOBALS['_FLOW_OFFERT_LOGG_RAD'], $GLOBALS['_FLOW_OFFERT_LOGG_FORE_UTSKICK']);
            if (function_exists('flow_quote_drain_row_clear')) {
                flow_quote_drain_row_clear();
            }
        }
        return flow_offert_logg_tolka_svar(is_array($res) ? $res : [], $startat);
    };
    $notera = static function (array $rad, string $text): void {
        if (function_exists('flow_auto_note')) {
            flow_auto_note((string) $rad['arende'], $text);
        }
    };
    try {
        $status = static function (array $rad, string $lage, string $orsak, int $forsok): void {
            flow_offert_logg_pa_paminnelse((string) $rad['arende'], flow_offert_logg_lagestext($lage, $orsak, $forsok, (string) ($rad['vag'] ?? 'auto')), (string) $rad['produkt']);
        };
        $kort = flow_offert_logg_kor(static fn (array $rad): array => ['rad' => (int) $rad['id']], $skicka, $notera, true, $status);
    } finally {
        if ($prevDeadline === null) {
            unset($GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE']);
        } else {
            $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $prevDeadline;
        }
    }
    if ($kort['rad'] > 0) {
        $ut['ran'] = $ut['count'] = 1;
        $ut['sent'] = $kort['lage'] === 'skickad' ? 1 : 0;
        $ut['lage'] = $kort['lage'];
        $ut['orsak'] = $kort['orsak'];
    }

    return $ut;
}
