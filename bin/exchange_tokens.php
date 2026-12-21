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
 *   php bin/exchange_tokens.php --adopt-legacy ...                   Shops, die nur in der alten Welt stehen (noch keine
 *                                                                    Connection in Connect), mit ihrem Token aufnehmen
 *                                                                    (nur Connection, kein connect_shops-Eintrag)
 *   --continue-on-error                                              nach einem Fehler beim naechsten Shop weitermachen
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
use Connect\Legacy\LegacyBridge;
use Connect\Legacy\ShopProvisioner;
use Connect\Security\Crypto;
use Connect\Shopify\TokenExchanger;
use Connect\Shopify\TokenRefresher;

$options = getopt('', ['shop:', 'all', 'execute', 'legacy-ready', 'adopt-legacy', 'continue-on-error']);
$onlyShop = isset($options['shop']) ? strtolower(trim((string) $options['shop'])) : null;
$all = isset($options['all']);
$execute = isset($options['execute']);
$legacyReady = isset($options['legacy-ready']);
$adoptLegacy = isset($options['adopt-legacy']);
$continueOnError = isset($options['continue-on-error']);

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

// Shops, die nur in der alten Welt stehen: Connection mit dem Token aus oview_stores anlegen (nur mit --execute)
if ($adoptLegacy) {
    try {
        $provisioner = new ShopProvisioner($pdo, $config);
        $known = $pdo->query("SELECT DISTINCT c.shop FROM connect_connections c JOIN connect_connector_types t ON t.id = c.connector_type_id AND t.type_key = 'shopify'")->fetchAll(PDO::FETCH_COLUMN);
        $known = array_flip(array_map('strval', $known));
        foreach (LegacyBridge::listShopifyTokens($config) as $legacyShop => $legacyToken) {
            if ($onlyShop !== null && $legacyShop !== $onlyShop) {
                continue;
            }
            if (isset($known[$legacyShop])) {
                continue;
            }
            if ($execute) {
                $provisioner->adoptLegacyConnection($legacyShop, $legacyToken);
                echo "Aus alter Welt aufgenommen: {$legacyShop}" . PHP_EOL;
            } else {
                echo "Würde aus alter Welt aufgenommen: {$legacyShop} (Trockenlauf)" . PHP_EOL;
            }
        }
    } catch (\Throwable $e) {
        echo 'FEHLER bei --adopt-legacy: ' . $e->getMessage() . PHP_EOL;
        exit(1);
    }
    echo PHP_EOL;
}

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
    if ($adoptLegacy && !$execute) {
        echo 'Trockenlauf: Es wurde nichts angelegt, deshalb gibt es noch keine Connection zum Tauschen.' . PHP_EOL
            . 'Mit --execute (und --legacy-ready) wird der Shop aufgenommen und getauscht.' . PHP_EOL;
        exit(0);
    }
    echo 'Keine Shopify-Connection gefunden.' . ($adoptLegacy ? ' In der alten Welt wurde dazu auch kein Token gefunden.' : ' Shops, die nur in der alten Welt stehen, mit --adopt-legacy aufnehmen.') . PHP_EOL;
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
            if (!$continueOnError) {
                echo 'Abbruch nach Fehler.' . PHP_EOL;
                break;
            }
            continue;
        }
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, $result === TokenExchanger::RESULT_EXCHANGED ? 'getauscht, Test ok' : 'schon getauscht');
        $counts['exchanged']++;
    } catch (\Throwable $e) {
        printf("%-34s %-6s %-12s %s\n", $shop, $live ? 'ja' : 'nein', $state, 'FEHLER: ' . $e->getMessage());
        $counts['failed']++;
        if (!$continueOnError) {
            echo 'Abbruch nach Fehler.' . PHP_EOL;
            break;
        }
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
