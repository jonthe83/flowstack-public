<?php

declare(strict_types=1);

// Publik villkorssida (CLA-157): ingen inloggning, ingen tenant, ingen data. Går inte genom flow_gate.
require_once __DIR__ . '/src/villkor.php';

if (!headers_sent()) { // testet kör filen i samma process
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
}
echo flow_villkor_page();
