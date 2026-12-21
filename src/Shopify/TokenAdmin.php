<?php

declare(strict_types=1);

namespace Connect\Shopify;

use Connect\Config;
use Connect\Connector\ConnectorFactory;
use Connect\Http\HttpClient;
use Connect\Legacy\LegacyBridge;
use Connect\Legacy\ShopProvisioner;
use Connect\Security\Crypto;
use PDO;

/**
 * Admin-Hilfen zum Token-Umstieg (ablaufende Offline-Tokens, siehe TokenExchanger): Tokenstand je Shop
 * fuer die Anzeige (admin/shops.php, admin/transition.php) und der Tausch einzelner Shops per Button.
 */
final class TokenAdmin
{
    /**
     * Tokenstand der Shopify-Connection je Shop. Zugangsdaten werden nur gelesen, nie zurueckgegeben.
     * state: permanent (unbefristet) | expiring (ablaufend, Connect haelt das Paar) | none | unreadable
     *
     * @return array<string, array{state: string, expires_at: ?string, refresh_expires_at: ?string, exchanged_at: ?string, error: ?string}>
     */
    public static function states(PDO $pdo, Crypto $crypto): array
    {
        $out = [];
        try {
            $rows = $pdo->query(
                "SELECT c.shop, c.credentials, c.config FROM connect_connections c
                 JOIN connect_connector_types t ON t.id = c.connector_type_id AND t.type_key = 'shopify' ORDER BY c.id DESC"
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }
        foreach ($rows as $row) {
            $info = ['state' => 'none', 'expires_at' => null, 'refresh_expires_at' => null, 'exchanged_at' => null, 'error' => null];
            try {
                $creds = $crypto->decryptArray((string) $row['credentials']);
                if (!empty($creds['refresh_token'])) {
                    $info['state'] = 'expiring';
                    $info['expires_at'] = isset($creds['expires_at']) ? (string) $creds['expires_at'] : null;
                    $info['refresh_expires_at'] = isset($creds['refresh_token_expires_at']) ? (string) $creds['refresh_token_expires_at'] : null;
                } elseif (!empty($creds['header_value'])) {
                    $info['state'] = 'permanent';
                }
                $cfg = json_decode((string) ($row['config'] ?? ''), true);
                if (is_array($cfg)) {
                    $info['exchanged_at'] = isset($cfg['token_exchanged_at']) ? (string) $cfg['token_exchanged_at'] : null;
                    $info['error'] = isset($cfg['token_refresh']['error']) ? (string) $cfg['token_refresh']['error'] : null;
                }
            } catch (\Throwable) {
                $info['state'] = 'unreadable';
            }
            // ORDER BY id DESC: die letzte Zuweisung ist die aelteste Connection (wie get_token.php)
            $out[(string) $row['shop']] = $info;
        }

        return $out;
    }

    /**
     * Tauscht den Token eines Shops und testet danach die Verbindung. UNUMKEHRBAR (alter Token sofort ungueltig).
     * Shops, die nicht live in Connect laufen, nur mit $legacyAck (= die alte Welt holt ihren Token von Connect).
     * Gibt es noch keine Shopify-Connection (Shop nur in der alten Welt) und ist $adopt gesetzt, wird sie mit dem
     * Token aus oview_stores angelegt (ShopProvisioner::adoptLegacyConnection: nur Connection, kein connect_shops).
     *
     * @return array{message: string, type: string} type: success | info | danger
     */
    public static function exchangeShop(PDO $pdo, Config $config, string $shop, bool $legacyAck, bool $adopt): array
    {
        $shop = strtolower(trim($shop));
        try {
            if (preg_match('/^[a-z0-9][a-z0-9\-]*$/', $shop) !== 1) {
                throw new \RuntimeException('Ungültiger Shop-Name.');
            }
            $crypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));

            $find = $pdo->prepare(
                "SELECT c.id, COALESCE(s.live_in_connect, 0) AS live
                 FROM connect_connections c
                 JOIN connect_connector_types t ON t.id = c.connector_type_id AND t.type_key = 'shopify'
                 LEFT JOIN connect_shops s ON s.shop = c.shop
                 WHERE c.shop = :shop ORDER BY c.id ASC LIMIT 1"
            );
            $find->execute(['shop' => $shop]);
            $row = $find->fetch();

            if ($row === false && $adopt) {
                $legacy = LegacyBridge::findShopifyAccessToken($config, $shop);
                if ($legacy === null) {
                    throw new \RuntimeException('Kein Shopify-Token in der alten Welt gefunden.');
                }
                (new ShopProvisioner($pdo, $config))->adoptLegacyConnection($shop, $legacy['access_token']);
                $find->execute(['shop' => $shop]);
                $row = $find->fetch();
            }
            if ($row === false) {
                throw new \RuntimeException('Keine Shopify-Connection für diesen Shop.');
            }
            if ((int) $row['live'] !== 1 && !$legacyAck) {
                throw new \RuntimeException('Shop läuft noch in der alten Welt: erst bestätigen, dass die alte Welt umgestellt ist (Häkchen).');
            }

            $result = TokenExchanger::fromConfig($config)->exchange($pdo, $crypto, (int) $row['id']);
            if ($result === TokenExchanger::RESULT_ALREADY) {
                return ['message' => "Shop \"{$shop}\" hatte schon ein ablaufendes Token.", 'type' => 'info'];
            }

            $factory = new ConnectorFactory($pdo, $crypto, new HttpClient(), TokenRefresher::fromConfig($config));
            $test = $factory->forConnection((int) $row['id'])->testConnection();
            $pdo->prepare('UPDATE connect_connections SET status = :status, last_test_at = CURRENT_TIMESTAMP, last_test_result = :result WHERE id = :id')
                ->execute(['status' => $test->success ? 'active' : 'error', 'result' => $test->message, 'id' => $row['id']]);

            return $test->success
                ? ['message' => "Shop \"{$shop}\": Token getauscht, Verbindungstest ok.", 'type' => 'success']
                : ['message' => "Shop \"{$shop}\": Token getauscht, aber der Verbindungstest schlug fehl: " . $test->message, 'type' => 'danger'];
        } catch (\Throwable $e) {
            return ['message' => "Token-Tausch für \"{$shop}\" fehlgeschlagen: " . $e->getMessage(), 'type' => 'danger'];
        }
    }
}
