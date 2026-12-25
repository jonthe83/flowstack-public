<?php

/**
 * Tom Fortnox-order för kundens egen Fortnox (gemensamma appen, konto 'App'). Bara kund, referens och en fast kommentar:
 * inga rader, priser, moms, artiklar eller skattereduktion (användaren fyller i ordern i Fortnox). Rör aldrig orderflödet,
 * Bekräfta-steget eller createOrder. Skapar aldrig en kund: finns kunden inte längre i Fortnox skapas ingen order.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

trait FortnoxOrderGenerell
{
    /** @return string Fortnox ordernummer (DocumentNumber) */
    public function createEmptyOrder(string $customerNumber, string $reference): string
    {
        if ($this->account !== 'App') {
            throw new LogicException('Skapa order hör bara till den gemensamma Fortnox-appen.');
        }
        $customerNumber = trim($customerNumber);
        if ($customerNumber === '') {
            throw new FlowFortnoxContactException('Skapa kund först.');
        }
        try {
            $this->request('GET', '/customers/' . rawurlencode($customerNumber));
        } catch (FortnoxApiException $e) {
            if ($e->httpStatus === 404) {
                throw new FlowFortnoxContactException('Kunden finns inte längre i Fortnox, så ingen order skapades. Kontrollera kunden i Fortnox.');
            }
            if ($e->httpStatus === 403) {
                function_exists('flow_log_app_error') && flow_log_app_error('fortnox', 'Fortnox Skapa order: ' . $e::class . ' http=403 kod=' . $e->fortnoxCode);
                throw new FlowFortnoxContactException(FLOW_FORTNOX_LINK_ERR_SCOPE); // kundbehörighet, inte orderbehörighet
            }
            throw $e;
        }
        $order = ['CustomerNumber' => $customerNumber, 'Comments' => 'Skapad från Flowstack'];
        if (trim($reference) !== '') {
            $order['YourReference'] = mb_substr(trim($reference), 0, 50); // Fortnox tillåter högst 50 tecken
        }
        $created = $this->request('POST', '/orders', ['Order' => $order]);
        $row = is_array($created['Order'] ?? null) ? $created['Order'] : $created;
        $number = trim((string) ($row['DocumentNumber'] ?? ''));
        // 'TEST' = det delade testledsfiltret i request() svalde skrivningen: ingen order finns.
        if (strcasecmp($number, 'TEST') === 0) {
            throw new Exception('Fortnox testfilter svalde skrivningen');
        }
        if ($number === '') {
            throw new Exception('Fortnox skapade ingen order');
        }

        return $number;
    }
}
