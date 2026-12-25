<?php

declare(strict_types=1);

require_once __DIR__ . '/CrmRelations.php';

/** Gamla CRM-länkar (p=crm) till Kontakter: bara f (giltig relation) → rel, id och co följer med, allt annat släpps. */
function crm_legacy_redirect_url(array $get): string
{
    $q = ['p' => 'kontakter'];
    $f = $get['f'] ?? null;
    if (is_string($f) && crm_relation_valid($f)) {
        $q['rel'] = $f;
    }
    $id = $get['id'] ?? null;
    if (is_string($id) && trim($id) !== '') {
        $q['id'] = trim($id);
    }
    $co = $get['co'] ?? null;
    if (is_string($co)) {
        $q['co'] = $co;
    }

    return flow_url('index.php?' . http_build_query($q));
}
