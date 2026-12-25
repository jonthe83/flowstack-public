<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contacts_inbox_strip.php';
require_once __DIR__ . '/inkorg_trace.php';
require_once __DIR__ . '/inkorg_view_logic.php';
require_once __DIR__ . '/inkorg_design.php';

/**
 * Inkorgens lista: en vy i taget, 50 rader (Historik 20), från en lätt projektion.
 * Sidan visar en cachad lista direkt och hämtar om den i bakgrunden när den är äldre än några sekunder.
 * Ingen kundtext skrivs till loggen.
 */

const FLOW_INKORG_FAST_FRESH = 20;

/** Räknarcache. Nyckeln följer inte meddelandenas fingerprint. Efter den här tiden räknas bara ix_part=counts om. */
const FLOW_INKORG_COUNT_TTL = 60;
const FLOW_INKORG_FAST_STALE = 120;
require_once __DIR__ . '/inkorg_fast/grund.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/projektion.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/raknare_nyckel.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/raknare_lasa.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/menyrakning.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/sidofalt_rakning.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/arbetsrader.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/varm.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/importer_hook.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/lista_rader.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/lista_html.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/sql_lista.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/historik.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/arbete.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/forbered.php'; // uppdelning
require_once __DIR__ . '/inkorg_fast/probe.php'; // uppdelning
