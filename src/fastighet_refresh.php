<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Omhämtning av fastighetsbeteckning och ägare från det befintliga Lantmäteriet-uppslaget.
 * dry=1 (standard) skriver inget. dry=0 skriver bara fält som skiljer sig, på ordern
 * och den kopplade kontakten. Gamla värden sparas så order.fastighet_undo kan lägga tillbaka dem.
 * Påminnelse, bokning och kontaktlänk rörs inte. Personnummer lämnar aldrig svar eller logg.
 * Sida, domän, repository och port ligger i src/fastighet/.
 */

require_once __DIR__ . '/fastighet/FastighetApi.php';
require_once __DIR__ . '/fastighet/FastighetPlace.php';
require_once __DIR__ . '/owner_pick_align.php';
require_once __DIR__ . '/owner_delete.php';
require_once __DIR__ . '/kontakter_set_region.php';
