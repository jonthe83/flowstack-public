<?php

/**
 * Klassen FortnoxAPI: egenskaper, konstruktor och konstanter. Metoderna ligger i traits i samma katalog.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

class FortnoxAPI
{
    use FortnoxTransportToken;
    use FortnoxArtiklar;
    use FortnoxKunder;
    use FortnoxAdress;
    use FortnoxSkattereduktion;
    use FortnoxKundOrder;
    use FortnoxKopOrder;
    use FortnoxGronTeknikBelopp;
    use FortnoxGronTeknikTyper;
    use FortnoxSkattereduktionSkapa;
    use FortnoxSkattereduktionHydrera;
    use FortnoxSkattereduktionFel;
    use FortnoxGronTeknikSkriv;
    use FortnoxSkattereduktionRensa;
    use FortnoxGronTeknikNy;
    use FortnoxOrdrarFakturor;
    use FortnoxFakturaSkatt;
    use FortnoxKunderListor;
    use FortnoxKundGenerell;
    use FortnoxOrderGenerell;

    private string $account;
    private string $clientId;
    private string $clientSecret;
    private array $articles;
    private string $tokensFile;
    private ?string $accessToken = null;

    public function __construct(string $account = 'Hq')
    {
        if ($account === 'App') {
            // Flowstacks gemensamma app (src/fortnox_app_oauth.php): inga flow-nycklar, artiklar eller filer. Appens hemlighet hålls utanför objektet.
            $this->account = 'App';
            $this->clientId = '';
            $this->clientSecret = '';
            $this->articles = [];
            $this->tokensFile = '';

            return;
        }
        $configPath = flow_fortnox_config_path();
        $config = is_file($configPath) ? require $configPath : [];
        if (!is_array($config)) {
            $config = [];
        }
        $this->account = $account;
        $this->clientId = (string) ($config['clientId'] ?? $config['client_id'] ?? '');
        $this->clientSecret = (string) ($config['clientSecret'] ?? $config['client_secret'] ?? '');
        $allArticles = $config['articles'] ?? [];
        $this->articles = is_array($allArticles[$account] ?? null) ? $allArticles[$account] : (is_array($allArticles) ? $allArticles : []);
        // flow_fortnox_tokens_path() kan skriva flows tokens.json (gamla sökvägar): bara tenant 1.
        $this->tokensFile = flow_secret_file_fallback() ? flow_fortnox_tokens_path() : '';
    }

    private const WRITABLE_ROW_FIELDS = [
        'AccountNumber', 'ArticleNumber', 'CostCenter', 'DeliveredQuantity', 'Description', 'Discount',
        'DiscountType', 'HouseWork', 'HouseWorkHoursToReport', 'HouseWorkType', 'OrderedQuantity',
        'Price', 'Project', 'Unit', 'VAT',
    ];
}
