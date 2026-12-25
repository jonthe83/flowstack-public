<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Ärendet: tråd, meddelanden, personalsvar, intern anteckning, öppen/stängd.
 * Samma resultat som tidigare. Sidan och API:t anropar den här, inte SQL.
 */

function flow_inbox_case_owns(string $action): bool
{
    return in_array($action, [
        'inkorg.handled',
        'inkorg.thread',
        'inkorg.read',
        'inkorg.trash',
        'inkorg.restore',
        'inkorg.junk',
        'inkorg.not_junk',
        'inkorg.panel_choice',
        'inkorg.assign',
        'inkorg.set_subject',
        'inkorg.contact_person',
        'inkorg.case_new',
        'inkorg.reply',
        'inkorg.pamin_change',
        'inkorg.pamin_delete',
        'inkorg.approve',
        'inkorg.draft_delete',
        'inkorg.draft_undo',
        'inkorg.link_customer',
        'inkorg.merge_candidates',
        'inkorg.merge',
        'inkorg.forward',
    ], true);
}

function flow_inbox_case_action(string $action): string
{
    $p = $_POST;
    // Vidarebefordran byggs bara på servern (flow_inkorg_forward_send); klienten får aldrig styra mottagare/ämne i ett vanligt svar.
    unset($p['forward_to'], $p['forward_subject'], $p['forward_message']);
    switch ($action) {
        case 'inkorg.handled':
            $row = flow_inkorg_set_handled((string) ($p['id'] ?? ''), !empty($p['handled']));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $row['id']];
            return !empty($row['handled']) ? 'Markerad som klar.' : 'Öppnad igen.';
        case 'inkorg.thread':
            $tid = (string) ($p['thread'] ?? '');
            $tags = isset($p['tags_present']) ? (array) ($p['tags'] ?? []) : null;
            unset($GLOBALS['_FLOW_INKORG_LEARN']);
            $face = (string) ($p['status'] ?? 'open');
            if ((string) ($p['status_ui'] ?? '') === '1' && isset(flow_inkorg_status_faces()[$face])) {
                $row = flow_inkorg_thread_face_save($tid, $face, (string) ($p['park_until'] ?? ''), $tags, (string) ($p['status_force'] ?? '') === '1');
            } else {
                $row = flow_inkorg_thread_set($tid, $face, $tags, true, true);
            }
            if ((string) ($p['case_product'] ?? '') === '1' && is_array($tags)) {
                flow_inkorg_case_product_labels($tid, $tags);
            }
            if (array_key_exists('assignee', $p)) {
                flow_inkorg_assign($tid, (string) $p['assignee'], true);
            }
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $tid, 'status' => (string) ($row['status'] ?? '')];
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            $learn = flow_inkorg_learn_take();
            if ($learn !== null) {
                $GLOBALS['_FLOW_LAST_ROW'] = ['learn' => true, 'undo' => flow_inkorg_learn_remember($learn), 'thread' => $tid];
                return 'Sparat – Grok lär sig av detta';
            }
            return 'Ärendet sparat.';
        case 'inkorg.read':
            unset($GLOBALS['_FLOW_INKORG_LEARN']);
            $tid = (string) ($p['thread'] ?? '');
            if (function_exists('flow_request_is_prefetch') && flow_request_is_prefetch()) {
                $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $tid, 'read' => 0, 'skipped' => 'prefetch'];
                $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];

                return 'Oläst.';
            }
            $me = flow_inkorg_me_id();
            if ($me === '') {
                // Ingen person: läst-status sparas per person, så det finns inget att skriva (som flow_inkorg_mark_read).
                $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $tid, 'read' => 0, 'skipped' => 'no_person'];
                $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];

                return 'Oläst.';
            }
            $meta = flow_inkorg_threads_meta();
            $cur = (array) ($meta[$tid] ?? []);
            $unread = flow_inkorg_is_unread($cur, $me);
            $seen = array_key_exists('read', $p) ? (string) $p['read'] === '1' : $unread;
            flow_inkorg_set_seen($tid, $seen, $me);
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $tid, 'read' => $seen ? 1 : 0, 'unread' => $seen ? 0 : 1];
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return $seen ? 'Markerat som läst.' : 'Markerat som oläst.';
        case 'inkorg.trash':
        case 'inkorg.restore':
            $tid = (string) ($p['thread'] ?? '');
            $full = function_exists('flow_inkorg_thread_one') ? flow_inkorg_thread_one($tid) : null;
            $protected = $action === 'inkorg.trash' && is_array($full) && function_exists('flow_lead_trash_protected') && flow_lead_trash_protected($full);
            if ($protected && (string) ($p['confirm_lead'] ?? '') !== '1') {
                throw new InvalidArgumentException('Ett lead med produkt kräver en extra bekräftelse innan det flyttas till papperskorgen.');
            }
            $who = flow_inkorg_me();
            flow_inkorg_trash($tid, $action === 'inkorg.trash', $who);
            if ($action === 'inkorg.restore') {
                flow_inkorg_unmerge_if_merged($tid); // ihopslaget ärende blir eget igen (kopiorna i det behållna tas bort)
            }
            if ($protected) {
                flow_inkorg_add_draft($tid, ['kind' => 'note', 'body' => $who . ' flyttade leadet till papperskorgen ' . date('Y-m-d H:i') . '.'], $who, 'manual');
            }
            $GLOBALS['_FLOW_INKORG_NEXT'] = $action === 'inkorg.trash' ? ['view' => (string) ($p['view'] ?? '')] : ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return $action === 'inkorg.trash' ? 'Ärendet flyttat till papperskorgen. Det kan återställas därifrån.' : 'Ärendet återställt.';
        case 'inkorg.junk':
        case 'inkorg.not_junk':
            $tid = (string) ($p['thread'] ?? '');
            $junk = $action === 'inkorg.junk';
            $full = $junk ? flow_inkorg_thread_one($tid) : null;
            $protected = is_array($full) && function_exists('flow_lead_trash_protected') && flow_lead_trash_protected($full);
            if ($protected && (string) ($p['confirm_lead'] ?? '') !== '1') {
                throw new InvalidArgumentException('Ett lead med produkt kräver en extra bekräftelse innan det flyttas till Skräppost.');
            }
            $who = flow_inkorg_me();
            $moved = flow_inkorg_junk_set($tid, $junk, $who !== '' ? $who : 'okänd');
            if ($protected) {
                flow_inkorg_add_draft($tid, ['kind' => 'note', 'body' => $who . ' flyttade leadet till Skräppost ' . date('Y-m-d H:i') . '.'], $who, 'manual');
            }
            $GLOBALS['_FLOW_INKORG_NEXT'] = $junk ? ['view' => (string) ($p['view'] ?? '')] : ['id' => $tid, 'view' => 'att-gora'];

            return ($junk ? 'Ärendet flyttat till Skräppost.' : 'Mejlet flyttat till Inkorgen.')
                . ($moved === 'failed' ? ' Mejlet kunde inte flyttas i Outlook, så där ligger det kvar i samma mapp som förut.' : '');
        case 'inkorg.panel_choice':
            unset($GLOBALS['_FLOW_INKORG_LEARN']);
            $tid = (string) ($p['thread'] ?? '');
            $saved = flow_inkorg_panel_choice_save($tid, (string) ($p['panel_class'] ?? ''), flow_inkorg_me());
            $GLOBALS['_FLOW_LAST_ROW'] = $saved;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];

            return 'Klassning sparad.';
        case 'inkorg.assign':
            flow_inkorg_assign((string) ($p['thread'] ?? ''), (string) ($p['assignee'] ?? ''), true);
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => (string) ($p['thread'] ?? ''), 'view' => (string) ($p['view'] ?? '')];
            return 'Tilldelning sparad.';
        case 'inkorg.set_subject':
            $tid = (string) ($p['thread'] ?? '');
            $row = flow_inkorg_set_custom_subject($tid, (string) ($p['subject'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = $row + ['subject' => flow_inkorg_custom_subject_clean((string) ($p['subject'] ?? ''))];
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return $row['custom_subject'] === '' ? 'Originalrubriken visas igen.' : 'Rubriken sparad.';
        case 'inkorg.contact_person':
            $tid = (string) ($p['thread'] ?? '');
            $res = flow_inkorg_set_contact_person($tid, $p, flow_inkorg_me());
            $GLOBALS['_FLOW_LAST_ROW'] = $res;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return (string) $res['flash'];
        case 'inkorg.case_new':
            // Skapar ärendet; text blir anteckning, eller skickas via flow_inkorg_send_in_thread bara vid kind=reply.
            $r = flow_inkorg_case_create($p, flow_inkorg_me());
            $x = flow_inkorg_case_new_text($r['thread_id'], $p, flow_inkorg_me(), $r['created']);
            $GLOBALS['_FLOW_LAST_ROW'] = $r + ['text' => $x['text'], 'flash' => $x['flash'], 'notice' => $x['notice']];
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $r['thread_id'], 'view' => (string) ($p['view'] ?? '')];
            if ($x['flash'] !== '') {
                return $x['flash'];
            }
            return $r['created'] ? 'Ärendet skapat. Inget är skickat.' : 'Ärendet fanns redan.';
        case 'inkorg.reply':
            if (($p['kind'] ?? 'reply') !== 'note' && ($p['do'] ?? '') === 'send') {
                $p['attachments'] = flow_inkorg_posted_files();
                if ((string) ($p['status_after'] ?? 'closed') === 'parked') {
                    $p['park_until'] = flow_inkorg_park_date((string) ($p['park_until'] ?? ''));
                    $p['status_after'] = 'waiting_supplier';
                }
                // Påminnelsen valideras före sändningen (fel val => inget skickas) och sparas efter den, aldrig tvärtom.
                $paminDue = flow_inkorg_pamin_due((string) ($p['pamin'] ?? ''), (string) ($p['pamin_date'] ?? ''));
                $d = flow_inkorg_send_in_thread((string) ($p['thread'] ?? ''), $p, flow_inkorg_me());
                $paminNote = flow_inkorg_pamin_after_send((string) ($p['thread'] ?? ''), $d, $paminDue, flow_inkorg_me());
                $GLOBALS['_FLOW_LAST_ROW'] = $d;
                $next = ['view' => (string) ($p['view'] ?? '')];
                if (($d['status_after'] ?? '') !== 'closed') {
                    $next['id'] = (string) ($p['thread'] ?? '');
                }
                $GLOBALS['_FLOW_INKORG_NEXT'] = $next;
                return 'Skickat från ' . $d['from'] . ' till ' . $d['to'] . ($d['status_after'] === 'closed' ? '. Ärendet stängt.' : '.') . $paminNote;
            }
            $d = flow_inkorg_add_draft((string) ($p['thread'] ?? ''), ['kind' => $p['kind'] ?? 'reply', 'body' => $p['body'] ?? '', 'cc' => $p['cc'] ?? '', 'status_after' => $p['status_after'] ?? ''], flow_inkorg_me());
            // Redigera utkast = nytt utkast ersätter det gamla (godkända utkast tas aldrig bort).
            if (($p['replace'] ?? '') !== '' && $d['kind'] === 'reply') {
                flow_inkorg_draft_delete((string) ($p['thread'] ?? ''), (string) $p['replace']);
            }
            $GLOBALS['_FLOW_LAST_ROW'] = $d;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => (string) ($p['thread'] ?? ''), 'view' => (string) ($p['view'] ?? '')];
            if ($d['kind'] === 'note') {
                require_once __DIR__ . '/InboxMentions.php';
                $mentionStaff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
                $mentions = flow_inbox_mentions_parse((string) ($p['body'] ?? ''), $mentionStaff);
                if ($mentions !== []) {
                    $mentionStore = function_exists('flow_store') ? flow_store() : null;
                    $mentionPdo = ($mentionStore instanceof FlowPdoStore) ? $mentionStore->pdo() : null;
                    if ($mentionPdo instanceof PDO) {
                        $mc = flow_inbox_mentions_process($mentions, (string) ($p['thread'] ?? ''), flow_inkorg_me(), $mentionPdo);
                        if ($mc > 0) {
                            return 'Anteckning sparad. ' . $mc . ' att-göra skapad' . ($mc > 1 ? 'e' : '') . '.';
                        }
                    }
                }
                return 'Anteckning sparad.';
            }
            // Påminnelsen sätts först när svaret skickas (inte vid utkast eller godkännande): säg det i stället för att tappa den tyst.
            $paminChosen = !in_array(trim((string) ($p['pamin'] ?? '')), ['', 'none'], true);

            return 'Utkast sparat. Inget skickat.' . ($paminChosen ? ' Ingen påminnelse sparades – den sätts när svaret skickas.' : '');
        case 'inkorg.pamin_change':
            // Ändrar bara datumet på en väntande påminnelse. Skickar ingenting.
            $tid = (string) ($p['thread'] ?? '');
            $flash = flow_inkorg_pamin_change($tid, (string) ($p['pamin'] ?? ''), (string) ($p['pamin_date'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return $flash;
        case 'inkorg.pamin_delete':
            $tid = (string) ($p['thread'] ?? '');
            $flash = flow_inkorg_pamin_delete($tid);
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return $flash;
        case 'inkorg.approve':
            if (!flow_inkorg_can_approve()) {
                throw new InvalidArgumentException('Bara Sam kan godkänna.');
            }
            $d = flow_inkorg_approve((string) ($p['thread'] ?? ''), (string) ($p['draft'] ?? ''), flow_inkorg_me());
            $GLOBALS['_FLOW_LAST_ROW'] = $d;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => (string) ($p['thread'] ?? ''), 'view' => (string) ($p['view'] ?? '')];
            return 'Godkänd, ej skickad.';
        case 'inkorg.draft_delete':
            $draftTid = (string) ($p['thread'] ?? '');
            $removedDraft = flow_inkorg_draft_delete($draftTid, (string) ($p['draft'] ?? ''));
            if (is_array($removedDraft)) {
                $GLOBALS['_FLOW_LAST_ROW'] = ['undo' => flow_inkorg_draft_undo_remember($draftTid, $removedDraft), 'thread' => $draftTid];
            }
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $draftTid, 'view' => (string) ($p['view'] ?? '')];
            return 'Utkastet borttaget.';
        case 'inkorg.draft_undo':
            $draftSnap = flow_inkorg_draft_undo_pull((string) ($p['token'] ?? ''));
            if ($draftSnap === null) {
                throw new InvalidArgumentException('Inget att ångra.');
            }
            $undoTid = (string) ($draftSnap['thread'] ?? '');
            $undoDraft = is_array($draftSnap['draft'] ?? null) ? $draftSnap['draft'] : null;
            if ($undoTid === '' || $undoDraft === null || (string) ($undoDraft['id'] ?? '') === '') {
                throw new InvalidArgumentException('Inget att ångra.');
            }
            flow_inkorg_thread_write($undoTid, static function (array $t) use ($undoDraft): array {
                $drafts = array_values((array) ($t['drafts'] ?? []));
                foreach ($drafts as $d) {
                    if (is_array($d) && (string) ($d['id'] ?? '') === (string) ($undoDraft['id'] ?? '')) {
                        return $t;
                    }
                }
                $drafts[] = $undoDraft;
                $t['drafts'] = $drafts;

                return $t;
            });
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $undoTid, 'view' => (string) ($p['view'] ?? '')];
            return 'Utkastet är tillbaka.';
        case 'inkorg.link_customer':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_link_same_customer((string) ($p['thread'] ?? ''), (string) ($p['other'] ?? ''));
            return 'Ärendena länkade som samma kund.';
        case 'inkorg.merge_candidates':
            // Läsning: förslag + förhandsdata till dialogen. Skriver och skickar ingenting.
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_merge_candidates((string) ($p['thread'] ?? ''), (string) ($p['q'] ?? ''));
            return 'Förslag hämtade.';
        case 'inkorg.merge':
            $keep = (string) ($p['thread'] ?? '');
            $r = flow_inkorg_merge_threads($keep, (string) ($p['other'] ?? ''), flow_inkorg_me());
            $GLOBALS['_FLOW_LAST_ROW'] = $r;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $keep, 'view' => (string) ($p['view'] ?? '')];
            return $r['already'] ? 'Ärendena är redan ihopslagna.' : 'Ärendena är ihopslagna. «' . $r['other_subject'] . '» ligger i papperskorgen och kan återställas därifrån.';
        case 'inkorg.forward':
            // Skickar bara på det här POST:et (användarens klick på Vidarebefordra). Ingen kö, ingen automatik.
            $tid = (string) ($p['thread'] ?? '');
            $d = flow_inkorg_forward_send($p, flow_inkorg_me());
            $GLOBALS['_FLOW_LAST_ROW'] = $d;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return !empty($d['already_sent']) ? 'Redan vidarebefordrat.' : 'Vidarebefordrat till ' . $d['to'] . '.';
        default:
            throw new InvalidArgumentException('Okänd åtgärd.');
    }
}
