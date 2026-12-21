<?php

declare(strict_types=1);

/**
 * connect/bin/exchange_tokens.php
 *
 * Tauscht die unbefristeten Shopify-Offline-Tokens gegen ablaufende Tokens (Pflicht ab 1.1.2027).
 * Siehe Connect\Shopify\TokenExchanger. UNUMKEHRBAR: der alte Token ist danach sofort ungueltig, auch der
 * Token in oview_stores der alten Welt. Die alte Welt muss ihren Token deshalb von Connect holen
 * (public/internal/get_token.php) -- erst dann darf ein Shop mit live_in_connect = 0 getauscht werden.
 *
 * Aufruf (am Server, durch den Nutzer):
 *   php bin/exchange_tokens.php                          Trockenlauf: zeigt je Shop den Zustand
 *   php bin/exchange_tokens.php --shop=meinshop --execute            einen Shop tauschen
 *   php bin/exchange_tokens.php --all --execute                      alle Shops, die live in Connect sind
 *   php bin/exchange_tokens.php --all --execute --legacy-ready       zusaetzlich Shops der alten Welt
 *
 * --legacy-ready bestaetigt: die alte Welt mit get_token-Umstellung ist hochgeladen und getestet.
 * Ohne diese Angabe werden Shops mit live_in_connect = 0 uebersprungen.
 * Pro Shop wird nach dem Tausch die Shopify-Verbindung getestet. Bei einem Fehler wird abgebrochen.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('Nur per CLI ausfuehrbar.');
}

require dirname(__DIR__) . '/vendor/autoload.php';

use Connect\Config;
use Connect\Connector\ConnectorFactory;
use Connect\Database;
use Connect\Http\HttpClient;
use Connect\Security\Crypto;
use Connect\Shopify\TokenExchanger;
use Connect\Shopify\TokenRefresher;

$options = getopt('', ['shop:', 'all', 'execute', 'legacy-ready']);
$onlyShop = isset($options['shop']) ? strtolower(trim((string) $options['shop'])) : null;
$all = isset($options['all']);
$execute = isset($options['execute']);
$legacyReady = isset($options['legacy-ready']);

if ($execute && $onlyShop === null && !$all) {
    echo "Mit --execute bitte --shop=<name> oder --all angeben." . PHP_EOL;
    exit(2);
}

$config = Config::load();
HttpClient::configureOutboundIp($config->optional('CONNECT_OUTBOUND_IP'));
$pdo = Database::connect($config)->pdo();
$crypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));
$exchanger = TokenExchanger::fromConfig($config);
$factory = new ConnectorFactory($pdo, $crypto, new HttpClient(), TokenRefresher::fromConfig($config));

$sql = "SELECT c.id, c.shop, c.credentials, c.status, COALESCE(s.live_in_connect, 0) AS live
        FROM connect_connections c
        JOIN connect_connector_types t ON t.id = c.connector_type_id AND t.type_key = 'shopify'
        LEFT JOIN connect_shops s ON s.shop = c.shop";
$params = [];
if ($onlyShop !== null) {
    $sql .= ' WHERE c.shop = :shop';
    $params['shop'] = $onlyShop;
}
$sql .= ' ORDER BY c.shop';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

if ($rows === []) {
    echo 'Keine Shopify-Connection gefunden.' . PHP_EOL;
    exit(1);
}

printf("%-34s %-6s %-12s %s\n", 'Shop', 'Live', 'Token', 'Aktion');
$counts = ['exchanged' => 0, 'already' => 0, 'skipped' => 0, 'failed' => 0];

foreach ($rows as $row) {
    $shop = (string) $row['shop'];
    $live = (int) $row['live'] === 1;

    try {
        $credentials = $crypto->decryptArray((string) $row['credentials']);
    } catch (\Throwable) {
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', '?', 'Zugangsdaten nicht lesbar, übersprungen');
        $counts['skipped']++;
        continue;
    }

    $hasPair = !empty($credentials['refresh_token']);
    $state = $hasPair ? 'ablaufend' : 'unbefristet';
    if ($hasPair) {
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, 'nichts zu tun');
        $counts['already']++;
        continue;
    }
    if (empty($credentials['header_value'])) {
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', 'kein Token', 'übersprungen');
        $counts['skipped']++;
        continue;
    }
    if (!$live && !$legacyReady) {
        printf("%-34s %-6s %-12s %s\n", $shop, 'nein', $state, 'übersprungen (alte Welt, ohne --legacy-ready)');
        $counts['skipped']++;
        continue;
    }
    if (!$execute) {
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, 'würde getauscht (Trockenlauf)');
        continue;
    }

    try {
        $result = $exchanger->exchange($pdo, $crypto, (int) $row['id']);
        $test = $factory->forConnection((int) $row['id'])->testConnection();
        $pdo->prepare('UPDATE connect_connections SET status = :status, last_test_at = CURRENT_TIMESTAMP, last_test_result = :result WHERE id = :id')
            ->execute(['status' => $test->success ? 'active' : 'error', 'result' => $test->message, 'id' => $row['id']]);
        if (!$test->success) {
            printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, 'GETAUSCHT, aber Test fehlgeschlagen: ' . $test->message);
            $counts['failed']++;
            echo 'Abbruch nach Fehler.' . PHP_EOL;
            break;
        }
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, $result === TokenExchanger::RESULT_EXCHANGED ? 'getauscht, Test ok' : 'schon getauscht');
        $counts['exchanged']++;
    } catch (\Throwable $e) {
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, 'FEHLER: ' . $e->getMessage());
        $counts['failed']++;
        echo 'Abbruch nach Fehler.' . PHP_EOL;
        break;
    }
}

echo PHP_EOL . sprintf(
    'Getauscht: %d, schon ablaufend: %d, übersprungen: %d, Fehler: %d%s',
    $counts['exchanged'],
    $counts['already'],
    $counts['skipped'],
    $counts['failed'],
    $execute ? '' : ' (Trockenlauf, nichts geändert)'
) . PHP_EOL;

exit($counts['failed'] > 0 ? 1 : 0);
