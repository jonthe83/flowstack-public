<?php

declare(strict_types=1);

/**
 * Kontakter, CSV: knapparna i sidhuvudet och importdialogen (ren vy).
 * All text som kommer från filen går genom e() i PHP och textContent i skriptet.
 * Läsning, skrivning och tenant ligger i csv_import.php och csv_export.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/csv_import.php';
require_once __DIR__ . '/csv_export.php';

const FLOW_KONTAKTER_CSV_ICON_IN = '<svg class="kt-ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3M7 8l5-5 5 5"/><path d="M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/></svg>';
const FLOW_KONTAKTER_CSV_ICON_OUT = '<svg class="kt-ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/></svg>';

/**
 * Knappen «Importera CSV», formuläret «Exportera CSV» (Nytt) och tooltippen. Ligger före «+ Ny kontakt».
 *
 * @param array<string,list<string>> $filterValues kf/ko/kv/kj som listan använder
 */
function flow_kontakter_csv_buttons(int $total, string $sok, string $filter, string $rel, string $sort, array $filterValues): string
{
    $hidden = static fn (string $name, string $value): string => '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
    $fields = flow_csrf_field() . '<input type="hidden" name="action" value="kontakter.csv_export">'
        . $hidden('q', $sok)
        . ($filter !== 'alla' ? $hidden('f', $filter) : '')
        . ($rel !== '' ? $hidden('rel', $rel) : '')
        . ($sort === 'relation' ? $hidden('sort', 'relation') : '');
    foreach (['kf', 'ko', 'kv', 'kj'] as $key) {
        foreach ((array) ($filterValues[$key] ?? []) as $value) {
            $fields .= $hidden($key . '[]', (string) $value);
        }
    }
    $tip = ($total === 1 ? 'Laddar ner kontakten som en CSV-fil.' : 'Laddar ner de ' . $total . ' kontakterna som en CSV-fil.')
        . ' Söker eller filtrerar du först, ingår bara det som visas.';

    return '<button type="button" class="kt-csv-btn kt-csv-btn-import" data-kt-csv-open aria-haspopup="dialog">' . FLOW_KONTAKTER_CSV_ICON_IN . 'Importera CSV</button>'
        . '<form class="kt-csv-export" method="post" action="' . e(flow_url('index.php')) . '">' . $fields
        . '<span class="kt-csv-wrap"><button type="submit" class="kt-csv-btn" aria-describedby="kt-csv-export-tip">' . FLOW_KONTAKTER_CSV_ICON_OUT . 'Exportera CSV</button>'
        . '<span class="kt-csv-new">Nytt</span>'
        . '<span class="kt-csv-tip" role="tooltip" id="kt-csv-export-tip">' . e($tip) . '</span></span></form>';
}

/** Mappningen som upload gör: förslag ur rubrikerna. @return array{map:array<int,string>,error:string} */
function flow_kontakter_csv_guess_state(array $state): array
{
    $cols = count((array) $state['header']);
    // Sparad mappning (avbruten import) går genom samma vita lista som POST, annars gissas den.
    $map = is_array($state['map'] ?? null)
        ? flow_kontakter_csv_mapping_from_post(['map' => $state['map']], $cols)['map']
        : flow_kontakter_csv_guess_mapping(array_values((array) $state['header']));
    $err = flow_kontakter_csv_mapping_from_post(['map' => $map], count($map))['error'];

    return ['map' => $map, 'error' => $err];
}

/** Sammanfattningsrutan. Samma text som skriptet ritar efter ändring. @param array<string,mixed> $sum */
function flow_kontakter_csv_sum_html(array $sum): string
{
    if ($sum['mapping_error'] !== '') {
        return '<p class="kt-csv-err" role="alert">' . e((string) $sum['mapping_error']) . '</p>';
    }
    $parts = [(int) $sum['new'] . ' nya kontakter importeras'];
    if ($sum['mode'] === 'update') {
        $parts[] = (int) $sum['update'] . ' uppdateras';
    }
    $parts[] = (int) $sum['skip'] . ' hoppas över';
    $parts[] = count($sum['errors']) . ' rader med fel';
    $html = '<p><b>' . e(implode(' · ', $parts)) . '</b></p>';
    if ($sum['errors'] !== []) {
        $html .= '<ul class="kt-csv-errs">';
        foreach (array_slice($sum['errors'], 0, 20) as $err) {
            $html .= '<li>' . e('Rad ' . (int) $err['row'] . ': ' . (string) $err['msg']) . '</li>';
        }
        $html .= '</ul>';
    }

    return $html;
}

/**
 * Importdialogen #kt-csv. Steg 1 utan mellanläge, steg 2/3 med förhandsvisning. Öppen om mellanläget finns.
 *
 * @param array<string,mixed>|null $state flow_kontakter_csv_session()
 */
function flow_kontakter_csv_dialog(?array $state): string
{
    $open = $state !== null;
    $h = '<dialog class="kt-csv-dlg" id="kt-csv" aria-labelledby="kt-csv-h"' . ($open ? ' open data-kt-csv-auto' : '') . '>'
        . '<div class="kt-csv-dh"><h2 id="kt-csv-h">Importera kontakter</h2><span class="kt-csv-new">Nytt</span>'
        . '<button type="button" class="kt-csv-x" data-kt-csv-close aria-label="Stäng">×</button></div>'
        . '<ol class="kt-csv-steps">'
        . '<li class="' . ($open ? 'is-done' : 'is-on') . '">1 Välj fil</li>'
        . '<li class="' . ($open ? 'is-on' : '') . '">2 Para ihop kolumner</li>'
        . '<li>3 Granska och importera</li></ol>';

    if ($state === null) {
        $template = flow_kontakter_csv_template_string();
        $h .= '<form class="kt-csv-up" method="post" action="' . e(flow_url('index.php')) . '" enctype="multipart/form-data">'
            . flow_csrf_field() . '<input type="hidden" name="action" value="kontakter.csv_upload">'
            . '<label class="kt-csv-drop"><span>Välj en CSV-fil</span><input type="file" name="csv" accept=".csv,.txt,text/csv" required></label>'
            . '<div class="kt-csv-df"><a download="kontakter-mall.csv" href="' . e('data:text/csv;charset=utf-8,' . rawurlencode($template)) . '">Ladda ner mall (CSV)</a>'
            . '<span class="kt-csv-sp"></span><button type="submit" class="kt-csv-chip kt-csv-chip-primary">Fortsätt</button></div></form>';

        return $h . '</dialog>';
    }

    $guess = flow_kontakter_csv_guess_state($state);
    $mode = ($state['mode'] ?? 'skip') === 'update' ? 'update' : 'skip';
    $sum = flow_kontakter_csv_summary($state, $guess['map'], $mode, $guess['error']);
    $header = array_values((array) $sum['header']);
    $example = array_values((array) $sum['example']);
    $file = $sum['file'];
    $go = (int) $sum['new'] + (int) $sum['update'];
    $disabled = $sum['mapping_error'] !== '' || $go === 0;

    $h .= '<div class="kt-csv-file"><span class="kt-csv-fileico" aria-hidden="true">▤</span><b>' . e((string) $file['name']) . '</b>'
        . '<span>' . (int) $file['rows'] . ' rader · ' . (int) $file['cols'] . ' kolumner · ' . e((string) $file['enc']) . ', ' . e((string) $file['delim_label']) . '</span>'
        . '<form class="kt-csv-byt" method="post" action="' . e(flow_url('index.php')) . '">' . flow_csrf_field()
        . '<button type="submit" name="action" value="kontakter.csv_clear" class="kt-csv-link">Byt fil</button></form></div>';

    $h .= '<form class="kt-csv-map" method="post" action="' . e(flow_url('index.php')) . '" data-kt-csv-form>' . flow_csrf_field()
        . '<input type="hidden" name="nonce" value="' . e((string) $sum['nonce']) . '">'
        . '<table class="kt-csv-table"><thead><tr><th scope="col">Kolumn i filen</th><th scope="col">Exempel</th><th scope="col">Blir i Flowstack</th></tr></thead><tbody>';
    foreach ($header as $i => $name) {
        $h .= '<tr><td class="kt-csv-c">' . e((string) $name) . '</td><td class="kt-csv-ex">' . e((string) ($example[$i] ?? '')) . '</td><td>'
            . '<label class="kt-csv-sr" for="kt-csv-map-' . (int) $i . '">Blir i Flowstack för ' . e((string) $name) . '</label>'
            . '<select class="kt-csv-sel" id="kt-csv-map-' . (int) $i . '" name="map[' . (int) $i . ']">'
            . '<option value="">Hoppa över kolumnen</option>';
        foreach ($sum['targets'] as $key => $label) {
            $h .= '<option value="' . e((string) $key) . '"' . (($sum['mapping'][$i] ?? '') === $key ? ' selected' : '') . '>' . e((string) $label) . '</option>';
        }
        $h .= '</select></td></tr>';
    }
    $h .= '</tbody></table>'
        . '<div class="kt-csv-opts">'
        . '<label><input type="radio" name="mode" value="skip"' . ($mode === 'skip' ? ' checked' : '') . '> Hoppa över dubletter <small>Matchar på e-post eller telefon.</small></label>'
        . '<label><input type="radio" name="mode" value="update"' . ($mode === 'update' ? ' checked' : '') . '> Uppdatera befintliga kontakter</label></div>'
        . '<div class="kt-csv-sum" data-kt-csv-sum aria-live="polite">' . flow_kontakter_csv_sum_html($sum) . '</div>'
        . '<div class="kt-csv-df"><button type="submit" name="action" value="kontakter.csv_clear" formnovalidate class="kt-csv-chip">Tillbaka</button>'
        . '<span class="kt-csv-sp"></span><button type="submit" name="action" value="kontakter.csv_import" class="kt-csv-chip kt-csv-chip-primary" data-kt-csv-go'
        . ($disabled ? ' disabled' : '') . '>Importera ' . $go . ' kontakter</button></div></form>';

    return $h . '</dialog>';
}

/** Skriptet: öppna och stäng dialogen, och ändrad mappning eller läge uppdaterar sammanfattningen via csv_preview. */
function flow_kontakter_csv_script(): string
{
    return <<<'HTML'
<script>
(function () {
  var dlg = document.getElementById('kt-csv');
  if (!dlg) return;
  function openDlg() {
    if (dlg.showModal) { dlg.removeAttribute('open'); dlg.showModal(); } else { dlg.setAttribute('open', ''); }
  }
  function closeDlg() { if (dlg.close) dlg.close(); else dlg.removeAttribute('open'); }
  document.querySelectorAll('[data-kt-csv-open]').forEach(function (btn) { btn.addEventListener('click', openDlg); });
  dlg.querySelectorAll('[data-kt-csv-close]').forEach(function (btn) { btn.addEventListener('click', closeDlg); });
  if (dlg.hasAttribute('data-kt-csv-auto')) openDlg();
  var form = dlg.querySelector('[data-kt-csv-form]');
  if (!form) return;
  var box = dlg.querySelector('[data-kt-csv-sum]');
  var go = dlg.querySelector('[data-kt-csv-go]');
  function el(tag, text) { var n = document.createElement(tag); n.textContent = text; return n; }
  function paint(r) {
    box.textContent = '';
    if (!r.ok) { box.appendChild(el('p', r.error || 'Något gick fel.')); go.disabled = true; return; }
    if (r.mapping_error) { var p = el('p', r.mapping_error); p.className = 'kt-csv-err'; p.setAttribute('role', 'alert'); box.appendChild(p); go.disabled = true; return; }
    var parts = [r.new + ' nya kontakter importeras'];
    if (r.mode === 'update') parts.push(r.update + ' uppdateras');
    parts.push(r.skip + ' hoppas över');
    parts.push(r.errors.length + ' rader med fel');
    box.appendChild(el('p', parts.join(' · ')));
    if (r.errors.length) {
      var ul = document.createElement('ul'); ul.className = 'kt-csv-errs';
      r.errors.slice(0, 20).forEach(function (er) { ul.appendChild(el('li', 'Rad ' + er.row + ': ' + er.msg)); });
      box.appendChild(ul);
    }
    go.textContent = 'Importera ' + (r.new + r.update) + ' kontakter';
    go.disabled = (r.new + r.update) === 0;
  }
  form.addEventListener('change', function () {
    var fd = new FormData(form);
    fd.set('action', 'kontakter.csv_preview');
    fetch(form.getAttribute('action'), {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (res) { return res.json(); })
      .then(function (data) { if (data && data.row) paint(data.row); })
      .catch(function () {});
  });
})();
</script>
HTML;
}
