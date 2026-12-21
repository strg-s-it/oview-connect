<?php

declare(strict_types=1);

/**
 * connect/public/internal/get_token.php
 *
 * Liefert der alten Welt den aktuellen Shopify-Access-Token eines Shops. Hintergrund: Shopify verlangt
 * ablaufende Offline-Tokens. Je Shop gibt es nur EIN gueltiges Tokenpaar, das Connect haelt und erneuert
 * (Connect\Shopify\TokenExchanger / TokenRefresher). Die alte Welt erneuert nie selbst, sondern holt sich den
 * Token hier (oview_shopify_get_token() / get_store_token() in der alten Welt, mit kurzem Cache).
 *
 * Body (JSON): {"shop": "<shop>", "ts": <unix>}, Signatur: Connect\Routing\InternalRequest.
 * Antwort:
 *   {"ok": true, "exchanged": false}                                 Shop noch nicht getauscht: alte Welt nutzt ihren eigenen Token
 *   {"ok": true, "exchanged": true, "access_token": "...", "expires_at": "<ISO 8601>"}
 *   {"ok": false, "error": "..."}                                    z.B. Erneuerung fehlgeschlagen (HTTP 500)
 *
 * Nebenwirkungsfrei fuer Shopify, ausser dass ein (fast) abgelaufener Token erneuert wird.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Connect\Config;
use Connect\Database;
use Connect\Routing\InternalRequest;
use Connect\Security\Crypto;
use Connect\Shopify\TokenRefresher;

$config = Config::load();
$data = InternalRequest::verifyOrDie($config->require('CONNECT_SHOPIFY_API_SECRET'));

$shop = strtolower(trim((string) ($data['shop'] ?? '')));
$shop = preg_replace('/\.myshopify\.com$/', '', $shop) ?? '';
if ($shop === '' || !preg_match('/^[a-z0-9][a-z0-9\-]*$/', $shop)) {
    InternalRequest::respond(400, ['ok' => false, 'error' => 'Ungültiger Shop.']);
}

// Der Token darf nirgends zwischengespeichert werden
header('Cache-Control: no-store');

try {
    $pdo = Database::connect($config)->pdo();
    $crypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));

    $stmt = $pdo->prepare(
        "SELECT c.id, c.credentials FROM connect_connections c
         JOIN connect_connector_types t ON t.id = c.connector_type_id
         WHERE c.shop = :shop AND t.type_key = 'shopify' ORDER BY c.id ASC LIMIT 1"
    );
    $stmt->execute(['shop' => $shop]);
    $row = $stmt->fetch();

    if ($row === false) {
        InternalRequest::respond(200, ['ok' => true, 'exchanged' => false]);
    }

    $credentials = $crypto->decryptArray((string) $row['credentials']);
    if (empty($credentials['refresh_token'])) {
        // Unbefristeter Token: Connect ist (noch) nicht Besitzer, die alte Welt nutzt ihren eigenen
        InternalRequest::respond(200, ['ok' => true, 'exchanged' => false]);
    }

    // Erneuert bei Bedarf (Zeilensperre, ein Prozess gleichzeitig). Mindestens 15 Min. Restlaufzeit: die Jobs der alten Welt laufen Minuten.
    $credentials = TokenRefresher::fromConfig($config)->ensureFresh($pdo, $crypto, (int) $row['id'], $credentials, 900);
} catch (\Throwable $e) {
    InternalRequest::respond(500, ['ok' => false, 'error' => 'Token holen fehlgeschlagen: ' . $e->getMessage()]);
}

InternalRequest::respond(200, [
    'ok' => true,
    'exchanged' => true,
    'access_token' => (string) ($credentials['header_value'] ?? ''),
    'expires_at' => (string) ($credentials['expires_at'] ?? ''),
]);
