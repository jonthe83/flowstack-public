<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
/** Interna anteckningar för kunder (tenant ≥ 2). Flow har src/pages/notes.php. Beteendet ligger i assets/js/notes-team.js. */
/** @var array{notes:list<array<string,mixed>>,sections:list<array<string,mixed>>,openId:int,me:string,people:list<array{id:string,name:string}>,kinds:array<string,string>} $seed */
/** @var string|null $error */

$ico = static fn (string $d): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';

ob_start();
?>
<div class="nt" data-js="nt" data-action="<?= e(flow_url('index.php')) ?>">
<?php if ((string) $error !== ''): ?>
  <p class="nt-alert" role="alert"><?= e((string) $error) ?></p>
<?php endif; ?>
  <nav class="nt-rail" aria-label="Avsnitt och etiketter">
    <h1>Interna anteckningar</h1>
    <div class="nt-views" data-js="nt-views"></div>
    <div class="nt-rail-head"><h2>Avsnitt</h2><button type="button" class="nt-ico-btn" data-js="nt-sec-new" aria-label="Nytt avsnitt" title="Nytt avsnitt"><?= $ico('<path d="M12 5v14M5 12h14"/>') ?></button></div>
    <div class="nt-views" data-js="nt-secs"></div>
    <div class="nt-rail-head" data-js="nt-tags-head" hidden><h2>Etiketter</h2></div>
    <div class="nt-views" data-js="nt-tags"></div>
    <details class="nt-archived" data-js="nt-archived" hidden>
      <summary>Arkiverade avsnitt</summary>
      <div data-js="nt-archived-list"></div>
    </details>
  </nav>

  <section class="nt-list" aria-label="Anteckningar">
    <header class="nt-list-head">
      <div class="nt-list-title"><h2 data-js="nt-title"></h2><span data-js="nt-count"></span></div>
      <button type="button" class="nt-new" data-js="nt-new"><?= $ico('<path d="M12 5v14M5 12h14"/>') ?>Ny anteckning</button>
      <div class="nt-sec-tools" data-js="nt-sec-tools" hidden>
        <button type="button" class="nt-link" data-js="nt-sec-rename">Byt namn</button>
        <button type="button" class="nt-link" data-js="nt-sec-archive">Arkivera avsnittet</button>
      </div>
      <label class="nt-search"><?= $ico('<circle cx="11" cy="11" r="6.5"/><path d="M16.2 16.2 21 21"/>') ?><span class="visually-hidden">Sök anteckningar</span><input type="search" data-js="nt-q" placeholder="Sök i titel, text och etiketter" autocomplete="off"></label>
    </header>
    <div class="nt-rows" data-js="nt-rows"></div>
  </section>

  <section class="nt-note" aria-label="Vald anteckning">
    <div class="nt-none" data-js="nt-none"><b>Välj en anteckning</b><span>Eller skapa en ny. Teamet ser den tills du gör den privat.</span></div>
    <article data-js="nt-editor" hidden>
      <div class="nt-bar">
        <button type="button" class="nt-back" data-js="nt-back"><?= $ico('<path d="M15 5l-7 7 7 7"/>') ?>Lista</button>
        <label class="nt-sec-pick"><span class="visually-hidden">Avsnitt</span><select data-js="nt-section"></select></label>
        <span class="nt-status" data-js="nt-status" role="status"></span>
        <button type="button" class="nt-share" data-js="nt-share" aria-pressed="false"><?= $ico('<path class="nt-share-lock" d="M7 11V8a5 5 0 0 1 10 0v3M5.5 11h13v9h-13z"/><path class="nt-share-team" d="M9 11a3.2 3.2 0 1 0 0-6.4A3.2 3.2 0 0 0 9 11zM3 19c0-3 2.6-5 6-5s6 2 6 5M16 5.2a3 3 0 0 1 0 5.6M18 14.6c1.8.7 3 2.2 3 4.4"/>') ?><span data-js="nt-share-text"></span></button>
        <button type="button" class="nt-ico-btn" data-js="nt-pin" aria-pressed="false" aria-label="Fäst överst" title="Fäst överst"><?= $ico('<path d="M9 4h6l-1 6 3 3H7l3-3-1-6zM12 13v7"/>') ?></button>
        <button type="button" class="nt-ico-btn" data-js="nt-history" aria-label="Tidigare versioner" title="Tidigare versioner"><?= $ico('<path d="M4 12a8 8 0 1 0 2.6-5.9M4 4v4h4M12 8v4.5l3 1.8"/>') ?></button>
        <button type="button" class="nt-ico-btn is-danger" data-js="nt-delete" aria-label="Flytta till papperskorgen" title="Flytta till papperskorgen"><?= $ico('<path d="M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12"/>') ?></button>
      </div>
      <div class="nt-banner" data-js="nt-trashed" hidden><p>Anteckningen ligger i papperskorgen.</p><div><button type="button" class="nt-btn is-primary" data-js="nt-restore">Återställ</button></div></div>
      <div class="nt-banner is-warn" data-js="nt-conflict" role="alert" hidden>
        <p data-js="nt-conflict-text"></p>
        <div>
          <button type="button" class="nt-btn is-primary" data-js="nt-diff-btn" aria-expanded="false">Visa ändringar</button>
          <button type="button" class="nt-btn" data-js="nt-force">Spara ändå</button>
          <button type="button" class="nt-btn" data-js="nt-theirs">Använd den sparade</button>
        </div>
        <div class="nt-diff" data-js="nt-diff" hidden></div>
      </div>
      <input class="nt-h" data-js="nt-h" maxlength="200" placeholder="Titel" aria-label="Titel">
      <div class="nt-when">
        <input type="date" data-js="nt-date" aria-label="Datum">
        <input type="time" data-js="nt-start" aria-label="Starttid">
        <span aria-hidden="true">–</span>
        <input type="time" data-js="nt-end" aria-label="Sluttid">
      </div>
      <div class="nt-links">
        <span data-js="nt-links"></span>
        <button type="button" class="nt-link" data-js="nt-link-btn">+ Koppla</button>
      </div>
      <div class="nt-tagrow">
        <span data-js="nt-note-tags"></span>
        <input data-js="nt-tag-in" list="nt-tag-list" maxlength="30" placeholder="+ Etikett" aria-label="Lägg till etikett" enterkeyhint="done">
        <datalist id="nt-tag-list" data-js="nt-tag-list"></datalist>
      </div>
      <div class="nt-tools" data-js="nt-tools" role="toolbar" aria-label="Formatering">
        <button type="button" data-kind="is-check" aria-pressed="false" title="Checklista. Ctrl+Enter bockar av raden."><?= $ico('<path d="M4 5h6v6H4zM5.5 8l1.2 1.2L9 6.8M4 14h6v6H4zM13.5 8H20M13.5 17H20"/>') ?><span>Checklista</span></button>
        <button type="button" data-kind="" aria-pressed="false" title="Punktlista"><?= $ico('<path d="M9 6.5h11M9 12h11M9 17.5h11M4.5 6.5h.01M4.5 12h.01M4.5 17.5h.01"/>') ?><span>Punktlista</span></button>
        <button type="button" data-kind="is-head" aria-pressed="false" title="Rubrik"><?= $ico('<path d="M6 5v14M18 5v14M6 12h12"/>') ?><span>Rubrik</span></button>
        <button type="button" data-js="nt-bold" aria-pressed="false" title="Fetstil (Ctrl+B)"><?= $ico('<path d="M7 5h6a3.5 3.5 0 0 1 0 7H7zM7 12h7a3.5 3.5 0 0 1 0 7H7z"/>') ?><span>Fetstil</span></button>
        <button type="button" class="nt-task" data-js="nt-task" hidden>Gör till uppgift</button>
      </div>
      <div class="nt-write">
        <ul class="nt-body" data-js="nt-body" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Text"></ul>
        <div class="nt-at" data-js="nt-at" role="listbox" aria-label="Nämn en kollega" hidden></div>
      </div>
      <section class="nt-photos" aria-label="Bilder">
        <div class="nt-photo-grid" data-js="nt-photos"></div>
        <button type="button" class="nt-photo-add" data-js="nt-photo-btn"><?= $ico('<path d="M4 8.2A2.2 2.2 0 0 1 6.2 6h2l1.4-2h4.8l1.4 2h2A2.2 2.2 0 0 1 20 8.2v9.6a2.2 2.2 0 0 1-2.2 2.2H6.2A2.2 2.2 0 0 1 4 17.8z"/><circle cx="12" cy="13" r="3.2"/>') ?>Lägg till bild</button>
        <input type="file" accept="image/png,image/jpeg,image/webp" data-js="nt-file" hidden>
      </section>
      <p class="nt-foot" data-js="nt-foot"></p>
    </article>
  </section>

  <dialog class="nt-dialog" data-js="nt-sec-dialog" aria-labelledby="nt-sec-dialog-h">
    <form method="dialog" data-js="nt-sec-form">
      <h2 id="nt-sec-dialog-h" data-js="nt-sec-dialog-h"></h2>
      <input data-js="nt-sec-name" maxlength="60" required aria-label="Avsnittets namn" placeholder="Till exempel Möten eller Rutiner" autocomplete="off">
      <p class="nt-err" data-js="nt-sec-err" role="alert"></p>
      <div class="nt-dialog-foot"><button type="button" class="nt-btn" data-js="nt-sec-cancel">Avbryt</button><button type="submit" class="nt-btn is-primary">Spara</button></div>
    </form>
  </dialog>
  <dialog class="nt-dialog" data-js="nt-link-dialog" aria-labelledby="nt-link-h">
    <h2 id="nt-link-h">Koppla anteckningen</h2>
    <div class="nt-kinds" data-js="nt-kinds" role="group" aria-label="Koppla till"></div>
    <input class="nt-find" type="search" data-js="nt-link-q" aria-label="Sök" autocomplete="off">
    <div class="nt-hits" data-js="nt-hits" aria-live="polite"></div>
    <p class="nt-err" data-js="nt-link-err" role="alert"></p>
    <div class="nt-dialog-foot"><button type="button" class="nt-btn" data-js="nt-link-close">Stäng</button></div>
  </dialog>
  <dialog class="nt-dialog is-wide" data-js="nt-hist-dialog" aria-labelledby="nt-hist-h">
    <h2 id="nt-hist-h">Tidigare versioner</h2>
    <div class="nt-hist"><div class="nt-hist-list" data-js="nt-hist-list"></div><div class="nt-hist-view" data-js="nt-hist-view"></div></div>
    <p class="nt-err" data-js="nt-hist-err" role="alert"></p>
    <div class="nt-dialog-foot"><button type="button" class="nt-btn" data-js="nt-hist-close">Stäng</button><button type="button" class="nt-btn is-primary" data-js="nt-hist-restore" disabled>Återställ versionen</button></div>
  </dialog>
  <div class="nt-toast" data-js="nt-toast" role="status" hidden><span data-js="nt-toast-text"></span><button type="button" data-js="nt-toast-undo">Ångra</button></div>
  <script type="application/json" data-js="nt-seed"><?= json_encode($seed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
</div>
<script src="<?= e(flow_asset_url('assets/js/notes-team.js')) ?>" defer></script>
<script>if (window.flowNotesMount) { window.flowNotesMount(); }</script>
<?php
return ob_get_clean();
