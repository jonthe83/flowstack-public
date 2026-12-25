<?php

declare(strict_types=1);

/**
 * Filnamn som giltig UTF-8. Redan giltig UTF-8 lämnas orörd, annars tolkas namnet som Windows-1252
 * (uppladdningar och gamla rader kan ha «Huvudkontor» som byte E4). Rör aldrig filen eller raden, bara visningen och mejlet.
 * Egen fil utan bieffekter så att system_mail, inkorg_outbound och inkorg_attachment fungerar utan bootstrap.
 */
if (!function_exists('flow_filnamn_utf8')) {
    function flow_filnamn_utf8(string $name): string
    {
        if ($name === '' || preg_match('//u', $name) === 1) {
            return $name;
        }

        return mb_convert_encoding($name, 'UTF-8', 'Windows-1252');
    }
}
