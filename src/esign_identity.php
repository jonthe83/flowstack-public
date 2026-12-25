<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_esign_consent_text(): string
{
    return 'Jag har läst dokumentet och godkänner att signera det elektroniskt.';
}

/**
 * BankID och andra e-legitimationer. Ingen leverantör är kopplad.
 * available() är falsk tills en hubb konfigureras. Inget löfte i gränssnittet.
 */
interface FlowEsignIdentityProvider
{
    public function name(): string;

    public function available(): bool;

    /**
     * @param array<string, mixed> $signer
     * @return array{ok:bool,error:string,ref:string}
     */
    public function start(array $signer): array;

    /**
     * @param array<string, mixed> $signer
     * @return array{ok:bool,error:string}
     */
    public function complete(array $signer, string $ref): array;
}

final class FlowEsignBankIdHubProvider implements FlowEsignIdentityProvider
{
    public function name(): string
    {
        return 'bankid';
    }

    public function available(): bool
    {
        return false;
    }

    public function start(array $signer): array
    {
        unset($signer);

        return ['ok' => false, 'error' => 'not configured', 'ref' => ''];
    }

    public function complete(array $signer, string $ref): array
    {
        unset($signer, $ref);

        return ['ok' => false, 'error' => 'not configured'];
    }
}

function flow_esign_identity_provider(string $name): ?FlowEsignIdentityProvider
{
    if ($name === 'bankid') {
        return new FlowEsignBankIdHubProvider();
    }

    return null;
}

/**
 * @return array<string, string>
 */
function flow_esign_methods(): array
{
    return [
        'draw' => 'Ritad',
        'type' => 'Skriven',
        'click' => 'Klick',
        'otp' => 'Engångskod',
        'bankid' => 'BankID',
    ];
}

function flow_esign_method_label(string $method): string
{
    $map = flow_esign_methods();

    return $map[$method] ?? $method;
}

function flow_esign_normalize_method(string $raw): string
{
    $raw = strtolower(trim($raw));
    if ($raw === 'rita' || $raw === 'draw') {
        return 'draw';
    }
    if ($raw === 'skriv' || $raw === 'type') {
        return 'type';
    }
    if ($raw === 'click' || $raw === 'otp' || $raw === 'bankid') {
        return $raw;
    }

    return 'draw';
}
