<?php

declare(strict_types=1);

/**
 * connect/public/admin/shops.php
 *
 * Shop-Auswahl fuer den Admin-Bereich. Nutzt bewusst nicht admin_bootstrap.php
 * (das wuerde ohne ?shop= wieder hierher umleiten -- Zirkel), sondern nur
 * das Login, ohne Shop-Anforderung.
 *
 * Solange der echte Einstiegs-Button in der alten Welt (der connect_shops
 * befuellen wird) noch nicht existiert, gibt es hier zusaetzlich ein
 * simples Formular, um einen Test-Shop manuell einzutragen.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Connect\Auth\AdminAuth;
use Connect\Config;
use Connect\Connector\ConnectorFactory;
use Connect\Database;
use Connect\Http\HttpClient;
use Connect\Legacy\LegacyBridge;
use Connect\Security\Crypto;
use Connect\Shopify\TokenRefresher;

$config = Config::load();
$db = Database::connect($config);
$pdo = $db->pdo();

$auth = new AdminAuth($pdo);
$auth->requireLogin();

$bridgeMessage = null;
$bridgeMessageType = 'info';

// -----------------------------------------------------------------------
// POST: Shop aus der alten Welt uebernehmen (die eigentliche
// Migrationsbruecke, admin-ausgeloest -- kein App-Bridge-Session-Token
// noetig, wir kopieren den bereits vorhandenen Access-Token 1:1).
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'migrate_from_legacy') {
    $shopInput = trim((string) ($_POST['shop'] ?? ''));

    if ($shopInput === '') {
        $bridgeMessage = 'Bitte einen Shop-Namen angeben.';
        $bridgeMessageType = 'danger';
    } else {
        // Logik in Connect\Legacy\ShopProvisioner -- gemeinsam mit der automatischen
        // Anlage von Neuinstallationen (public/internal/provision_shop.php).
        try {
            $provisioned = (new \Connect\Legacy\ShopProvisioner($pdo, $config))->provisionFromLegacy($shopInput);
            $bridgeMessage = $provisioned['message'];
            $bridgeMessageType = 'success';
        } catch (\Throwable $e) {
            $bridgeMessage = 'Fehler bei der Migrationsbrücke: ' . $e->getMessage();
            $bridgeMessageType = 'danger';
        }
    }
}

// -----------------------------------------------------------------------
// POST: Schalter "Neuinstallationen direkt in Connect" (connect_settings, Migration 0076)
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_new_installs') {
    try {
        \Connect\Setup\Settings::set($pdo, \Connect\Setup\Settings::NEW_INSTALLS_TO_CONNECT, isset($_POST['new_installs_to_connect']) ? '1' : '0');
        $bridgeMessage = isset($_POST['new_installs_to_connect'])
            ? 'Neuinstallationen werden ab sofort direkt in Connect eingerichtet.'
            : 'Neuinstallationen landen wieder in der alten Welt.';
        $bridgeMessageType = 'success';
    } catch (\Throwable $e) {
        $bridgeMessage = 'Speichern fehlgeschlagen (Migration 0076 eingespielt?): ' . $e->getMessage();
        $bridgeMessageType = 'danger';
    }
}

// -----------------------------------------------------------------------
// POST: Anmelde-Hinweise eines Shops loeschen (nach einer Loesung, damit nur Neues angezeigt wird)
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_auth_issues') {
    \Connect\Auth\AuthIssueLog::clear($pdo, strtolower(trim((string) ($_POST['shop'] ?? ''))));
}

// -----------------------------------------------------------------------
// POST: Anmeldung ohne Session-Cookie (\Connect\Security\PageToken), leer = aus, * = alle, sonst Shop-Liste
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_cookieless') {
    $rawList = strtolower(trim((string) ($_POST['cookieless_auth_shops'] ?? '')));
    if ($rawList === '*') {
        $cleanList = '*';
    } else {
        $parts = [];
        foreach (explode(',', $rawList) as $part) {
            $part = preg_replace('/\.myshopify\.com$/', '', trim($part)) ?? '';
            if ($part !== '' && preg_match('/^[a-z0-9][a-z0-9-]*$/', $part) === 1) {
                $parts[$part] = $part;
            }
        }
        $cleanList = implode(',', $parts);
    }
    try {
        \Connect\Setup\Settings::set($pdo, \Connect\Setup\Settings::COOKIELESS_AUTH_SHOPS, $cleanList);
        $bridgeMessage = $cleanList === ''
            ? 'Cookielose Anmeldung ist aus: alle Shops nutzen wieder das Session-Cookie.'
            : ($cleanList === '*' ? 'Cookielose Anmeldung gilt jetzt für alle Shops.' : 'Cookielose Anmeldung gilt jetzt nur für: ' . $cleanList . '.');
        $bridgeMessageType = 'success';
    } catch (\Throwable $e) {
        $bridgeMessage = 'Speichern fehlgeschlagen (Migration 0076 eingespielt?): ' . $e->getMessage();
        $bridgeMessageType = 'danger';
    }
}

// -----------------------------------------------------------------------
// POST: Shop komplett aus Connect entfernen (z.B. fehlerhafte Test-Eintraege
// wie "crystalp" statt "crystalpjewellery"). Loescht Connections (kaskadiert
// per FK auf Sync Mappings/Field Mappings/Jobs/Runs), Webhook-Events und
// Lookup-Tabellen dieses Shops, zuletzt den Shop-Eintrag selbst.
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_shop') {
    $shopToRemove = trim((string) ($_POST['shop'] ?? ''));

    if ($shopToRemove === '') {
        $bridgeMessage = 'Kein Shop angegeben.';
        $bridgeMessageType = 'danger';
    } else {
        \Connect\Setup\ShopRemover::remove($pdo, $shopToRemove);

        $bridgeMessage = "Shop \"{$shopToRemove}\" und alle zugehörigen Daten wurden entfernt.";
        $bridgeMessageType = 'success';
    }
}

// -----------------------------------------------------------------------
// POST: Ziel-Connection fuer einen Shop setzen (z.B. MGM) -- damit weiss die
// Merchant-Oberflaeche (_sync_mappings_body.php), mit welchem System
// Lagerbestand/Auftraege abgeglichen werden sollen.
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_target_connection') {
    $targetShop = trim((string) ($_POST['shop'] ?? ''));
    $targetConnectionId = (int) ($_POST['target_connection_id'] ?? 0);

    // Shopify darf nie als Ziel-Connection gesetzt werden -- serverseitig
    // nochmal geprueft, nicht nur durch das gefilterte Dropdown.
    $isShopify = false;
    if ($targetConnectionId > 0) {
        $typeCheck = $pdo->prepare(
            "SELECT 1 FROM connect_connections c JOIN connect_connector_types t ON t.id = c.connector_type_id
             WHERE c.id = :id AND t.type_key = 'shopify'"
        );
        $typeCheck->execute(['id' => $targetConnectionId]);
        $isShopify = $typeCheck->fetchColumn() !== false;
    }

    if ($isShopify) {
        $bridgeMessage = 'Shopify kann nicht als Ziel-System gewählt werden (Shopify ist immer die Quelle).';
        $bridgeMessageType = 'danger';
    } else {
        $update = $pdo->prepare(
            'UPDATE connect_shops SET target_connection_id = :target_connection_id WHERE shop = :shop'
        );
        $update->execute([
            'target_connection_id' => $targetConnectionId > 0 ? $targetConnectionId : null,
            'shop' => $targetShop,
        ]);

        $bridgeMessage = "Ziel-Connection für \"{$targetShop}\" aktualisiert.";
        $bridgeMessageType = 'success';
    }
}

// -----------------------------------------------------------------------
// Routing-Schalter alte Welt <-> Connect (Migration 0050, Spalte
// connect_shops.live_in_connect). Die Spalte wird VOR dem Zugriff geprueft: laeuft
// dieser Code, bevor die Migration eingespielt ist, bleibt die Seite benutzbar
// (ohne Schalter) statt mit einem SQL-Fehler abzubrechen.
// -----------------------------------------------------------------------
$hasLiveColumn = $pdo->query("SHOW COLUMNS FROM connect_shops LIKE 'live_in_connect'")->fetch() !== false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_live_in_connect') {
    $liveShop = trim((string) ($_POST['shop'] ?? ''));
    $makeLive = ($_POST['live'] ?? '') === '1';

    if (!$hasLiveColumn) {
        $bridgeMessage = 'Der Schalter braucht die Migration 0050 (php connect/bin/install.php).';
        $bridgeMessageType = 'danger';
    } elseif ($liveShop === '') {
        $bridgeMessage = 'Kein Shop angegeben.';
        $bridgeMessageType = 'danger';
    } else {
        $canSwitch = true;

        // Umstellen auf Connect nur mit funktionierender Shopify-Connection --
        // serverseitig geprueft, nicht nur durch den Button. Zurueck zur alten
        // Welt geht immer (Rueckweg darf nie blockiert sein).
        if ($makeLive) {
            $activeCheck = $pdo->prepare(
                "SELECT 1 FROM connect_connections c
                 JOIN connect_connector_types t ON t.id = c.connector_type_id
                 WHERE c.shop = :shop AND t.type_key = 'shopify' AND c.status = 'active' LIMIT 1"
            );
            $activeCheck->execute(['shop' => $liveShop]);
            if ($activeCheck->fetchColumn() === false) {
                $canSwitch = false;
                $bridgeMessage = "Shop \"{$liveShop}\" hat keine aktive Shopify-Connection. Bitte zuerst unter Connections \"Verbindung testen\".";
                $bridgeMessageType = 'danger';
            }
        }

        if ($canSwitch) {
            $liveUpdate = $pdo->prepare(
                'UPDATE connect_shops SET live_in_connect = :live, live_changed_at = CURRENT_TIMESTAMP WHERE shop = :shop'
            );
            $liveUpdate->execute(['live' => $makeLive ? 1 : 0, 'shop' => $liveShop]);

            if ($liveUpdate->rowCount() === 0) {
                $bridgeMessage = "Shop \"{$liveShop}\" nicht gefunden oder Zustand unverändert.";
                $bridgeMessageType = 'info';
            } else {
                $bridgeMessage = $makeLive
                    ? "Shop \"{$liveShop}\" läuft jetzt in Connect."
                    : "Shop \"{$liveShop}\" läuft wieder in der alten Welt.";
                $bridgeMessageType = 'success';
            }

            // Webhook-Abos beider Welten passend zum Schalter (siehe
            // Connect\Routing\LiveSwitch) -- auch wenn der Zustand schon
            // stimmte, damit ein erneuter Klick als "Abos reparieren" dient.
            try {
                $liveSwitch = new \Connect\Routing\LiveSwitch(
                    $pdo,
                    new Crypto($config->require('CONNECT_ENCRYPTION_KEY')),
                    new HttpClient(),
                    $config->require('CONNECT_APP_URL'),
                    $config->optional('CONNECT_SHOPIFY_API_VERSION', '2026-07')
                );
                $webhookNotes = $liveSwitch->syncWebhooks($liveShop);
                if ($webhookNotes !== []) {
                    $bridgeMessage .= ' Webhooks: ' . implode(' ', $webhookNotes);
                }
            } catch (\Throwable $e) {
                $bridgeMessage .= ' (Webhook-Abos konnten nicht abgeglichen werden: ' . $e->getMessage() . ')';
            }
        }
    }
}

// -----------------------------------------------------------------------
// POST: Shopify-Token dieses Shops gegen ein ablaufendes Tokenpaar tauschen (Pflicht ab 1.1.2027,
// Connect\Shopify\TokenExchanger). UNUMKEHRBAR: der alte Token ist sofort ungueltig. Bei Shops der
// alten Welt (live_in_connect = 0) nur mit Bestaetigung "alte Welt umgestellt" (legacy_ack).
// -----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'exchange_token') {
    $exShop = strtolower(trim((string) ($_POST['shop'] ?? '')));
    try {
        $exStmt = $pdo->prepare(
            "SELECT c.id, COALESCE(s.live_in_connect, 0) AS live
             FROM connect_connections c
             JOIN connect_connector_types t ON t.id = c.connector_type_id AND t.type_key = 'shopify'
             LEFT JOIN connect_shops s ON s.shop = c.shop
             WHERE c.shop = :shop ORDER BY c.id ASC LIMIT 1"
        );
        $exStmt->execute(['shop' => $exShop]);
        $exRow = $exStmt->fetch();
        if ($exRow === false) {
            throw new \RuntimeException('Keine Shopify-Connection für diesen Shop.');
        }
        if ((int) $exRow['live'] !== 1 && ($_POST['legacy_ack'] ?? '') !== '1') {
            throw new \RuntimeException('Shop läuft noch in der alten Welt: erst bestätigen, dass die alte Welt umgestellt ist (Häkchen oben).');
        }
        $exCrypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));
        $exResult = \Connect\Shopify\TokenExchanger::fromConfig($config)->exchange($pdo, $exCrypto, (int) $exRow['id']);
        if ($exResult === \Connect\Shopify\TokenExchanger::RESULT_ALREADY) {
            $bridgeMessage = "Shop \"{$exShop}\" hatte schon ein ablaufendes Token.";
            $bridgeMessageType = 'info';
        } else {
            $exFactory = new ConnectorFactory($pdo, $exCrypto, new HttpClient(), TokenRefresher::fromConfig($config));
            $exTest = $exFactory->forConnection((int) $exRow['id'])->testConnection();
            $pdo->prepare('UPDATE connect_connections SET status = :status, last_test_at = CURRENT_TIMESTAMP, last_test_result = :result WHERE id = :id')
                ->execute(['status' => $exTest->success ? 'active' : 'error', 'result' => $exTest->message, 'id' => $exRow['id']]);
            $bridgeMessage = $exTest->success
                ? "Shop \"{$exShop}\": Token getauscht, Verbindungstest ok."
                : "Shop \"{$exShop}\": Token getauscht, aber der Verbindungstest schlug fehl: " . $exTest->message;
            $bridgeMessageType = $exTest->success ? 'success' : 'danger';
        }
    } catch (\Throwable $e) {
        $bridgeMessage = "Token-Tausch für \"{$exShop}\" fehlgeschlagen: " . $e->getMessage();
        $bridgeMessageType = 'danger';
    }
}
$shops = $pdo->query(
    'SELECT s.shop, s.display_name, s.first_seen_at, s.last_seen_at, s.target_connection_id,
            ' . ($hasLiveColumn ? 's.live_in_connect, s.live_changed_at' : '0 AS live_in_connect, NULL AS live_changed_at') . ',
            (SELECT COUNT(*) FROM connect_connections c WHERE c.shop = s.shop) AS connection_count
     FROM connect_shops s
     ORDER BY s.last_seen_at DESC'
)->fetchAll();

// Token-Stand der Shopify-Connection je Shop: unbefristet (alt), ablaufend (Connect haelt das Paar),
// Fehler beim Erneuern (config.token_refresh). Zugangsdaten werden nur gelesen, nie angezeigt.
$tokenByShop = [];
try {
    $tokenCrypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));
    foreach ($pdo->query(
        "SELECT c.shop, c.credentials, c.config FROM connect_connections c
         JOIN connect_connector_types t ON t.id = c.connector_type_id AND t.type_key = 'shopify' ORDER BY c.id DESC"
    )->fetchAll() as $tokenRow) {
        $tokenShop = (string) $tokenRow['shop'];
        $info = ['state' => 'none', 'expires_at' => null, 'refresh_expires_at' => null, 'exchanged_at' => null, 'error' => null];
        try {
            $tokenCreds = $tokenCrypto->decryptArray((string) $tokenRow['credentials']);
            if (!empty($tokenCreds['refresh_token'])) {
                $info['state'] = 'expiring';
                $info['expires_at'] = $tokenCreds['expires_at'] ?? null;
                $info['refresh_expires_at'] = $tokenCreds['refresh_token_expires_at'] ?? null;
            } elseif (!empty($tokenCreds['header_value'])) {
                $info['state'] = 'permanent';
            }
            $tokenCfg = json_decode((string) ($tokenRow['config'] ?? ''), true);
            if (is_array($tokenCfg)) {
                $info['exchanged_at'] = $tokenCfg['token_exchanged_at'] ?? null;
                $info['error'] = isset($tokenCfg['token_refresh']['error']) ? (string) $tokenCfg['token_refresh']['error'] : null;
            }
        } catch (\Throwable) {
            $info['state'] = 'unreadable';
        }
        $tokenByShop[$tokenShop] = $info; // aelteste Connection je Shop gewinnt (ORDER BY id DESC, letzte Zuweisung)
    }
} catch (\Throwable) {
    $tokenByShop = [];
}
$tokenCounts = ['expiring' => 0, 'permanent' => 0, 'error' => 0];
foreach ($shops as $tokenShopRow) {
    $ti = $tokenByShop[$tokenShopRow['shop']] ?? null;
    if ($ti === null) {
        continue;
    }
    if ($ti['state'] === 'permanent') {
        $tokenCounts['permanent']++;
    } elseif ($ti['state'] === 'expiring') {
        $tokenCounts['expiring']++;
        if ($ti['error'] !== null) {
            $tokenCounts['error']++;
        }
    }
}
// Abo je Shop (Migration 0079): plan = Name-Schluessel, plan_status = none -> Shopify meldet kein
// aktives Abo, NULL = noch nie abgefragt. Fehlt die Migration, bleibt die Spalte leer.
$plansByShop = [];
try {
    foreach ($pdo->query('SELECT shop, plan, plan_status, plan_checked_at FROM connect_shops')->fetchAll() as $planRow) {
        $plansByShop[(string) $planRow['shop']] = $planRow;
    }
} catch (\PDOException) {
    // Migration 0079 fehlt
}

// Alle Connections gruppiert nach Shop, fuer die Ziel-Connection-Auswahl
// unten (ein Shop hat meist nur eine Handvoll Connections, kein Problem,
// das komplett im Speicher zu gruppieren statt pro Zeile nachzuladen).
// Shopify bewusst ausgeschlossen -- das ist immer die feste Quelle, niemals
// ein gueltiges Ziel-System fuer Lagerbestand/Auftraege.
$connectionsByShop = [];
foreach ($pdo->query("SELECT c.id, c.shop, c.label, c.config, t.name AS type_name FROM connect_connections c JOIN connect_connector_types t ON t.id = c.connector_type_id WHERE t.type_key != 'shopify' ORDER BY c.label")->fetchAll() as $connectionRow) {
    $connectionsByShop[$connectionRow['shop']][] = $connectionRow;
}

// Verbindungsstatus (Heartbeat, Migration 0105): je Shop die Shopify-Connection und das Ziel-System.
// Ohne die Migration bleibt die Spalte leer.
$healthByShop = [];
$healthAvailable = true;
try {
    foreach ($pdo->query(
        "SELECT c.id, c.shop, c.label, c.health_status, c.health_checked_at, c.health_since, c.health_message, c.health_failures, c.health_notified_at, t.type_key, t.name AS type_name
         FROM connect_connections c JOIN connect_connector_types t ON t.id = c.connector_type_id"
    )->fetchAll() as $healthRow) {
        $healthByShop[(string) $healthRow['shop']][] = $healthRow;
    }
} catch (\PDOException) {
    $healthAvailable = false;
}

// Anmelde-Hinweise der letzten 7 Tage (Migration 0107) und der Stand des Cookie-Schalters
$authIssuesByShop = \Connect\Auth\AuthIssueLog::recent($pdo, 7);
$cookielessRaw = trim((string) \Connect\Setup\Settings::get($pdo, \Connect\Setup\Settings::COOKIELESS_AUTH_SHOPS, ''));

/**
 * Kompakter Status-Chip fuer eine Connection (gruen = ok, rot = Fehler, grau = nicht geprueft).
 * Details (Zeitpunkt, Fehlertext) im Tooltip. Ohne Connection: leer.
 *
 * @param array<string, mixed>|null $connection
 */
$healthChip = static function (string $name, ?array $connection): string {
    if ($connection === null) {
        return '';
    }
    $status = $connection['health_status'];
    $checked = $connection['health_checked_at'] !== null ? date('d.m. H:i', (int) strtotime((string) $connection['health_checked_at'])) : null;
    if ($status === 'ok') {
        $class = 'bg-green-lt';
        $dot = '●';
        $title = 'In Ordnung' . ($checked !== null ? ', geprüft ' . $checked : '');
    } elseif ($status === 'error') {
        $since = $connection['health_since'] !== null ? date('d.m. H:i', (int) strtotime((string) $connection['health_since'])) : '?';
        $class = 'bg-red-lt';
        $dot = '●';
        $title = 'Fehler seit ' . $since . ': ' . (string) ($connection['health_message'] ?? '');
    } else {
        $class = 'bg-secondary-lt';
        $dot = '○';
        $title = 'Noch nicht geprüft';
    }

    return '<span class="badge ' . $class . ' me-1" title="' . htmlspecialchars($title) . '">' . $dot . ' ' . htmlspecialchars($name) . '</span>';
};

// Shops mit einer fehlerhaften Verbindung zuerst (stabil: sonst bleibt die Reihenfolge "zuletzt gesehen")
// Deinstallierte Apps (app/uninstalled, Connect\Privacy\UninstallState) sind kein Verbindungsproblem: Token ungueltig ist dort erwartet.
$uninstalledAtByShop = \Connect\Privacy\UninstallState::all($pdo);
$uninstalledShops = [];
$problemShops = [];
foreach ($healthByShop as $healthShop => $healthConnections) {
    $shopifyRow = null;
    foreach ($healthConnections as $healthConnection) {
        if ($healthConnection['type_key'] === 'shopify') {
            $shopifyRow = $healthConnection;
            break;
        }
    }
    if (\Connect\Privacy\UninstallState::isUninstalled($uninstalledAtByShop[(string) $healthShop] ?? null, $shopifyRow)) {
        $uninstalledShops[(string) $healthShop] = $uninstalledAtByShop[(string) $healthShop];
        continue;
    }
    foreach ($healthConnections as $healthConnection) {
        if ($healthConnection['health_status'] === 'error') {
            $problemShops[(string) $healthShop] = true;
        }
    }
}
usort($shops, static fn (array $x, array $y): int => (int) isset($problemShops[$y['shop']]) <=> (int) isset($problemShops[$x['shop']]));
$liveShopCount = count(array_filter($shops, static fn (array $x): bool => (int) $x['live_in_connect'] === 1));
$pageTitle = 'Shops';
$homeUrl = 'shops.php';
$adminNavItems = require __DIR__ . '/_nav.php';
$navItems = []; // kein Shop-Bezug auf dieser Seite (Shop-Auswahl selbst)
$topRightHtml = '<span class="text-secondary me-3">' . htmlspecialchars((string) $auth->currentEmail()) . '</span>'
    . '<a href="logout.php" class="btn btn-sm btn-outline-secondary">Logout</a>';
$flashMessage = $bridgeMessage;
$flashType = $bridgeMessageType;

require dirname(__DIR__) . '/app/_header.php';
?>

<div class="row row-cards">
    <div class="col-12">
        <div class="card">
            <div class="card-header flex-wrap gap-2">
                <h3 class="card-title">Shops, die Connect nutzen</h3>
                <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                    <span class="badge bg-secondary-lt"><?php echo count($shops); ?> Shops</span>
                    <span class="badge bg-green-lt"><?php echo $liveShopCount; ?> in Connect</span>
                    <span class="badge <?php echo $tokenCounts['permanent'] === 0 ? 'bg-green-lt' : 'bg-yellow-lt'; ?>" title="Shopify verlangt ablaufende Tokens (Pflicht ab 1.1.2027)"><?php echo $tokenCounts['expiring']; ?> Token ablaufend · <?php echo $tokenCounts['permanent']; ?> unbefristet</span>
                    <?php if ($tokenCounts['error'] > 0): ?>
                        <span class="badge bg-red-lt"><?php echo $tokenCounts['error']; ?> Token-Fehler</span>
                    <?php endif; ?>
                    <label class="form-check form-check-inline m-0 small" title="Erst ankreuzen, wenn die alte Welt (inc/connect_token.php) hochgeladen ist: sonst steht sie nach dem Tausch ohne gültigen Token da">
                        <input type="checkbox" id="legacy-ready" class="form-check-input">
                        <span class="form-check-label">alte Welt umgestellt</span>
                    </label>
                    <?php if ($problemShops !== []): ?>
                        <span class="badge bg-red-lt"><?php echo count($problemShops); ?> mit Verbindungsproblem</span>
                    <?php endif; ?>
                    <input type="search" id="shop-filter" class="form-control form-control-sm" style="width:180px" placeholder="Shop suchen …" autocomplete="off">
                    <label class="form-check form-check-inline m-0 small">
                        <input type="checkbox" id="shop-problems-only" class="form-check-input">
                        <span class="form-check-label">nur Probleme</span>
                    </label>
                </div>
            </div>
            <?php if (count($shops) === 0): ?>
                <div class="card-body text-secondary">Noch kein Shop erfasst.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table" id="shop-table">
                        <thead>
                            <tr>
                                <th>Shop</th>
                                <th>Zuständig</th>
                                <th>Verbindung</th>
                                <th>Token</th>
                                <th>Ziel-System</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($shops as $row): ?>
                                <?php
                                $hasProblem = isset($problemShops[$row['shop']]);
                                $planRow = $plansByShop[$row['shop']] ?? null;
                                if ($planRow === null || $planRow['plan_status'] === null) {
                                    $planText = 'Abo unbekannt';
                                } elseif ($planRow['plan_status'] === 'none') {
                                    $planText = 'kein Abo (seit ' . (int) floor((time() - (int) strtotime((string) $row['first_seen_at'])) / 86400) . ' Tagen dabei)';
                                } else {
                                    $planText = $planRow['plan'] !== null && isset(\Connect\Billing\Plans::PLANS[(string) $planRow['plan']]) ? \Connect\Billing\Plans::PLANS[(string) $planRow['plan']]['name'] : 'aktiv (Sondervereinbarung)';
                                }
                                $isLive = (int) $row['live_in_connect'] === 1;

                                $shopConnections = $healthByShop[$row['shop']] ?? [];
                                $shopifyHealth = null;
                                $targetHealth = null;
                                foreach ($shopConnections as $healthConnection) {
                                    if ($healthConnection['type_key'] === 'shopify' && $shopifyHealth === null) {
                                        $shopifyHealth = $healthConnection;
                                    }
                                    if ($row['target_connection_id'] !== null && (int) $row['target_connection_id'] === (int) $healthConnection['id']) {
                                        $targetHealth = $healthConnection;
                                    }
                                }
                                $firstError = null;
                                foreach ([$shopifyHealth, $targetHealth] as $candidate) {
                                    if ($candidate !== null && $candidate['health_status'] === 'error' && $firstError === null) {
                                        $firstError = $candidate;
                                    }
                                }
                                ?>
                                <tr data-shop="<?php echo htmlspecialchars(strtolower((string) $row['shop'])); ?>" data-problem="<?php echo $hasProblem ? '1' : '0'; ?>"<?php echo $hasProblem ? ' style="box-shadow: inset 3px 0 0 #d63939"' : ''; ?>>
                                    <td>
                                        <a href="connections.php?shop=<?php echo urlencode($row['shop']); ?>" class="fw-bold text-reset text-decoration-none"><?php echo htmlspecialchars($row['shop']); ?></a>
                                        <div class="small text-secondary"><?php echo htmlspecialchars($planText); ?></div>
                                        <div class="small text-secondary">
                                            <?php echo (int) $row['connection_count']; ?> Connections ·
                                            gesehen <?php echo $row['last_seen_at'] !== null ? htmlspecialchars(date('d.m. H:i', (int) strtotime((string) $row['last_seen_at']))) : '–'; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!$hasLiveColumn): ?>
                                            <span class="badge bg-yellow-lt" title="php connect/bin/install.php ausführen">Migration 0050 fehlt</span>
                                        <?php else: ?>
                                            <?php
                                            $liveConfirmText = $isLive
                                                ? 'Shop "' . $row['shop'] . '" wieder der ALTEN Welt zuordnen? Connect verarbeitet ihn dann nicht mehr.'
                                                : 'Shop "' . $row['shop'] . '" auf CONNECT umstellen? Ab dann ist Connect für diesen Shop zuständig, die alte Welt verarbeitet ihn nicht mehr.';
                                            ?>
                                            <div>
                                                <span class="badge <?php echo $isLive ? 'bg-green-lt' : 'bg-secondary-lt'; ?>"><?php echo $isLive ? 'Connect' : 'Alte Welt'; ?></span>
                                                <?php if ($row['live_changed_at'] !== null): ?>
                                                    <span class="small text-secondary">seit <?php echo htmlspecialchars(date('d.m.', (int) strtotime((string) $row['live_changed_at']))); ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <form method="post" class="m-0 mt-1" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($liveConfirmText, JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>);">
                                                <input type="hidden" name="action" value="set_live_in_connect">
                                                <input type="hidden" name="shop" value="<?php echo htmlspecialchars($row['shop']); ?>">
                                                <input type="hidden" name="live" value="<?php echo $isLive ? '0' : '1'; ?>">
                                                <button type="submit" class="btn btn-sm py-0 <?php echo $isLive ? 'btn-link text-secondary' : 'btn-outline-success'; ?>">
                                                    <?php echo $isLive ? 'Zur alten Welt' : 'In Connect aktivieren'; ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!$healthAvailable): ?>
                                            <span class="badge bg-yellow-lt" title="php connect/bin/install.php ausführen">Migration 0105 fehlt</span>
                                        <?php else: ?>
                                            <div class="text-nowrap">
                                                <?php echo $healthChip('Shopify', $shopifyHealth); ?>
                                                <?php echo $healthChip($targetHealth !== null ? (string) $targetHealth['type_name'] : 'Ziel', $targetHealth); ?>
                                            </div>
                                            <?php if (isset($uninstalledShops[(string) $row['shop']])): ?>
                                                <?php $uninstalledTs = (int) strtotime($uninstalledShops[(string) $row['shop']]); ?>
                                                <div class="small mt-1" style="max-width:230px">
                                                    <span class="badge bg-yellow-lt">App deinstalliert</span>
                                                    am <?php echo htmlspecialchars(date('d.m. H:i', $uninstalledTs)); ?> –
                                                    Automatik gestoppt, Daten löscht Shopify-<code>shop/redact</code> ca. <?php echo htmlspecialchars(date('d.m.', $uninstalledTs + 48 * 3600)); ?>. Keine Fehlermails.
                                                </div>
                                            <?php elseif ($firstError !== null): ?>
                                                <div class="small text-danger mt-1" style="max-width:230px" title="<?php echo htmlspecialchars((string) ($firstError['health_message'] ?? '')); ?>">
                                                    <?php if (\Connect\Shopify\ShopBlock::matches((string) ($firstError['health_message'] ?? ''))): ?>
                                                        <?php echo htmlspecialchars(\Connect\Shopify\ShopBlock::label((string) $firstError['health_message'])); ?> – Aufhebung nur durch Shopify, oView versucht es alle <?php echo \Connect\Shopify\ShopBlock::RETRY_HOURS; ?> Std. neu
                                                    <?php else: ?>
                                                        <?php echo htmlspecialchars(mb_strimwidth(preg_replace('/^Verbindung fehlgeschlagen:\s*/', '', (string) ($firstError['health_message'] ?? '')) ?? '', 0, 70, '…')); ?>
                                                    <?php endif; ?>
                                                </div>
                                                <?php
                                                // Mail-Stand zur Störung (Connect\Sync\ConnectionHealth): Ziel-Connection -> Händler + Kopie an Admin
                                                // ab dem 3. Fehlschlag, Shopify -> nur Admin ab dem 2.
                                                $errIsTarget = $targetHealth !== null && (int) $firstError['id'] === (int) $targetHealth['id'];
                                                $errThreshold = $errIsTarget ? 3 : 2;
                                                $errFailures = (int) ($firstError['health_failures'] ?? 0);
                                                if ($firstError['health_notified_at'] !== null) {
                                                    $mailInfo = ($errIsTarget ? 'Mail an Händler (Kopie Admin)' : 'Mail an Admin') . ' gesendet ' . date('d.m. H:i', (int) strtotime((string) $firstError['health_notified_at']));
                                                } elseif (!$isLive) {
                                                    $mailInfo = 'Keine Mail: Shop läuft in der alten Welt';
                                                } else {
                                                    $mailInfo = 'Fehlschlag ' . $errFailures . ' von ' . $errThreshold . ' – danach Mail an ' . ($errIsTarget ? 'Händler (Kopie Admin)' : 'Admin');
                                                }
                                                ?>
                                                <div class="small text-secondary" style="max-width:230px"><?php echo htmlspecialchars($mailInfo); ?></div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php
                                        // Anmelde-Hinweise (Browser blockiert das Cookie usw.), siehe Connect\Auth\AuthIssueLog
                                        $issues = $authIssuesByShop[(string) $row['shop']] ?? [];
                                        $shopCookieless = \Connect\Setup\Settings::cookielessMatches($cookielessRaw, (string) $row['shop']);
                                        $issueLabels = [
                                            'cookie_fehlt' => ['Cookie-Problem', $shopCookieless ? 'bg-secondary-lt' : 'bg-red-lt', 'Der Browser hat das Session-Cookie nicht mitgeschickt, die Anfrage scheiterte (401/403).' . ($shopCookieless ? ' Cookielose Anmeldung ist für diesen Shop an, das war vermutlich davor.' : ' Lösung: unten „Anmeldung ohne Cookie“ für diesen Shop eintragen.')],
                                            'cookie_blockiert' => ['Cookie blockiert · läuft über Token', 'bg-yellow-lt', 'Der Browser schickt das Cookie nicht mit, die Anfragen laufen dank Seiten-Token trotzdem durch.'],
                                            'link_abgelaufen' => ['Link abgelaufen', 'bg-secondary-lt', 'Zugangslink länger als 5 Minuten alt und keine Session (401). Meist harmlos: App neu aus Shopify öffnen.'],
                                            'sitzung_abgelaufen' => ['Sitzung abgelaufen', 'bg-secondary-lt', 'Das Cookie kam an, die Session passt aber nicht (401).'],
                                            'csrf' => ['Anfrage abgelehnt', 'bg-orange-lt', 'Das Cookie kam an, das Sicherheitstoken passte nicht (403).'],
                                        ];
                                        ?>
                                        <?php if ($issues !== []): ?>
                                            <div class="mt-1">
                                                <?php foreach ($issues as $issue): ?>
                                                    <?php
                                                    $label = $issueLabels[$issue['kind']] ?? [$issue['kind'], 'bg-secondary-lt', ''];
                                                    $issueTitle = $label[2] . ' ' . $issue['hits'] . '× seit ' . date('d.m. H:i', (int) strtotime($issue['first_seen_at']))
                                                        . ', zuletzt ' . date('d.m. H:i', (int) strtotime($issue['last_seen_at']))
                                                        . ($issue['detail'] !== '' ? ' · ' . $issue['detail'] : '');
                                                    ?>
                                                    <span class="badge <?php echo htmlspecialchars($label[1]); ?> me-1 mb-1" title="<?php echo htmlspecialchars(trim($issueTitle)); ?>"><?php echo htmlspecialchars($label[0]); ?> · <?php echo (int) $issue['hits']; ?>×<?php echo $issue['detail'] !== '' ? ' · ' . htmlspecialchars($issue['detail']) : ''; ?></span>
                                                <?php endforeach; ?>
                                                <form method="post" class="d-inline m-0">
                                                    <input type="hidden" name="action" value="clear_auth_issues">
                                                    <input type="hidden" name="shop" value="<?php echo htmlspecialchars((string) $row['shop']); ?>">
                                                    <button type="submit" class="btn btn-link btn-sm p-0 text-secondary" title="Hinweise für diesen Shop löschen">zurücksetzen</button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $ti = $tokenByShop[(string) $row['shop']] ?? null;
                                        $fmtTime = static fn ($v): string => $v !== null && $v !== '' ? date('d.m.Y H:i', (int) strtotime((string) $v)) : '–';
                                        ?>
                                        <?php if ($ti === null || $ti['state'] === 'none'): ?>
                                            <span class="badge bg-secondary-lt">keine Shopify-Connection</span>
                                        <?php elseif ($ti['state'] === 'unreadable'): ?>
                                            <span class="badge bg-red-lt" title="Zugangsdaten nicht entschlüsselbar">nicht lesbar</span>
                                        <?php elseif ($ti['state'] === 'permanent'): ?>
                                            <span class="badge bg-yellow-lt" title="Unbefristeter Offline-Token: muss gegen ein ablaufendes Token getauscht werden (Pflicht ab 1.1.2027)">unbefristet</span>
                                            <?php
                                            $exConfirm = 'Shopify-Token von "' . $row['shop'] . '" JETZT tauschen? Das ist unumkehrbar: der alte Token wird sofort ungültig.'
                                                . ($isLive ? '' : ' Der Shop läuft in der ALTEN Welt, die danach ihren Token von Connect holt (inc/connect_token.php muss dort hochgeladen sein).');
                                            ?>
                                            <form method="post" class="m-0 mt-1" onsubmit="<?php echo $isLive ? '' : 'if (!document.getElementById(\'legacy-ready\').checked) { alert(\'Erst oben „alte Welt umgestellt“ ankreuzen.\'); return false; } this.legacy_ack.value = \'1\'; '; ?>return confirm(<?php echo htmlspecialchars(json_encode($exConfirm, JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>);">
                                                <input type="hidden" name="action" value="exchange_token">
                                                <input type="hidden" name="shop" value="<?php echo htmlspecialchars((string) $row['shop']); ?>">
                                                <input type="hidden" name="legacy_ack" value="">
                                                <button type="submit" class="btn btn-sm py-0 btn-outline-primary">Jetzt tauschen</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="badge <?php echo $ti['error'] !== null ? 'bg-red-lt' : 'bg-green-lt'; ?>"><?php echo $ti['error'] !== null ? 'Erneuern fehlgeschlagen' : 'ablaufend'; ?></span>
                                            <div class="small text-secondary text-nowrap" title="Access-Token läuft ca. stündlich ab und wird bei Bedarf erneuert">Access bis <?php echo htmlspecialchars($fmtTime($ti['expires_at'])); ?></div>
                                            <div class="small text-secondary text-nowrap" title="Jede Erneuerung verlängert den Refresh-Token um 90 Tage">Refresh bis <?php echo htmlspecialchars($fmtTime($ti['refresh_expires_at'])); ?></div>
                                            <?php if ($ti['exchanged_at'] !== null): ?>
                                                <div class="small text-secondary">getauscht <?php echo htmlspecialchars($fmtTime($ti['exchanged_at'])); ?></div>
                                            <?php endif; ?>
                                            <?php if ($ti['error'] !== null): ?>
                                                <div class="small text-danger" style="max-width:230px" title="<?php echo htmlspecialchars($ti['error']); ?>"><?php echo htmlspecialchars(mb_strimwidth($ti['error'], 0, 80, '…')); ?></div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td style="min-width:200px">
                                        <form method="post" class="m-0">
                                            <input type="hidden" name="action" value="set_target_connection">
                                            <input type="hidden" name="shop" value="<?php echo htmlspecialchars($row['shop']); ?>">
                                            <select name="target_connection_id" class="form-select form-select-sm" style="max-width:240px" onchange="this.form.submit()">
                                                <option value="">-- keine --</option>
                                                <?php foreach (($connectionsByShop[$row['shop']] ?? []) as $connectionOption): ?>
                                                    <option value="<?php echo (int) $connectionOption['id']; ?>" <?php echo ((int) $row['target_connection_id'] === (int) $connectionOption['id']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($connectionOption['label'] . ' (' . $connectionOption['type_name'] . ')'); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </form>
                                        <?php foreach (($connectionsByShop[$row['shop']] ?? []) as $connectionOption): ?>
                                            <?php if ((int) $row['target_connection_id'] === (int) $connectionOption['id']): ?>
                                                <?php $accountSummary = \Connect\Setup\ConnectionAccount::summary($connectionOption['config'] ?? null); ?>
                                                <?php if ($accountSummary !== ''): ?>
                                                    <div class="text-secondary small mt-1 text-truncate" style="max-width:240px" title="<?php echo htmlspecialchars($accountSummary); ?>"><?php echo htmlspecialchars($accountSummary); ?></div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-flex flex-column align-items-end gap-1">
                                            <a href="connections.php?shop=<?php echo urlencode($row['shop']); ?>" class="btn btn-sm btn-outline-primary">Ansehen</a>
                                            <form method="post" class="m-0" onsubmit="return confirm('Shop \'<?php echo htmlspecialchars(addslashes($row['shop'])); ?>\' und ALLE zugehörigen Connect-Daten (Connections, Webhooks, Lookup-Tabellen) unwiderruflich entfernen?');">
                                                <input type="hidden" name="action" value="remove_shop">
                                                <input type="hidden" name="shop" value="<?php echo htmlspecialchars($row['shop']); ?>">
                                                <button type="submit" class="btn btn-sm btn-link text-danger py-0">Entfernen</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <script>
                    (function () {
                        var input = document.getElementById('shop-filter');
                        var onlyProblems = document.getElementById('shop-problems-only');
                        var rows = document.querySelectorAll('#shop-table tbody tr');
                        function apply() {
                            var needle = input.value.trim().toLowerCase();
                            rows.forEach(function (row) {
                                var matches = needle === '' || row.getAttribute('data-shop').indexOf(needle) !== -1;
                                var problem = !onlyProblems.checked || row.getAttribute('data-problem') === '1';
                                row.style.display = matches && problem ? '' : 'none';
                            });
                        }
                        input.addEventListener('input', apply);
                        onlyProblems.addEventListener('change', apply);
                    })();
                </script>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Shop aus der alten Welt übernehmen</h3>
            </div>
            <div class="card-body">
                <p class="text-secondary">
                    Übernimmt den bereits vorhandenen Shopify-Access-Token aus der alten oView-Installation
                    (<code>oview_stores</code>) 1:1 in eine neue Connect-Connection — ohne dass die App im
                    Shopify-Adminbereich geöffnet werden muss. Voraussetzung: die App ist für diesen Shop
                    bereits in der alten Welt installiert.
                </p>
                <form method="post" class="row g-2">
                    <input type="hidden" name="action" value="migrate_from_legacy">
                    <div class="col-auto">
                        <input type="text" name="shop" class="form-control" placeholder="z.B. crystalp oder crystalp.myshopify.com" required>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-primary">Token übernehmen</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php $newInstallsSetting = \Connect\Setup\Settings::get($pdo, \Connect\Setup\Settings::NEW_INSTALLS_TO_CONNECT); ?>
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Neuinstallationen</h3>
                <div class="card-actions">
                    <span class="badge <?php echo $newInstallsSetting === '1' ? 'bg-green-lt' : 'bg-secondary-lt'; ?>"><?php echo $newInstallsSetting === '1' ? 'scharf' : 'aus'; ?></span>
                </div>
            </div>
            <div class="card-body">
                <p class="text-secondary">
                    Ist das an, wird ein Shop, der die App neu installiert und in der alten Welt noch keine Einstellungen hat,
                    beim ersten Öffnen automatisch in Connect angelegt, umgestellt (live) und landet im ersten Fenster
                    (Software wählen, Rechtstexte). Bestehende Shops der alten Welt sind nicht betroffen – die ziehst du weiter
                    über „Umzug“ um. Aus = Neuinstallationen landen wie bisher in der alten Welt.
                </p>
                <form method="post" class="d-flex gap-2 align-items-center">
                    <input type="hidden" name="action" value="save_new_installs">
                    <label class="form-check mb-0">
                        <input type="checkbox" name="new_installs_to_connect" class="form-check-input" <?php echo $newInstallsSetting === '1' ? 'checked' : ''; ?>>
                        <span class="form-check-label">Neuinstallationen direkt in Connect einrichten</span>
                    </label>
                    <button type="submit" class="btn btn-primary" onclick="return this.form.new_installs_to_connect.checked === <?php echo $newInstallsSetting === '1' ? 'true' : 'false'; ?> || confirm(this.form.new_installs_to_connect.checked ? 'Neuinstallationen ab sofort direkt in Connect einrichten?' : 'Neuinstallationen wieder in der alten Welt einrichten?');">Speichern</button>
                </form>
            </div>
        </div>
    </div>

    <?php $cookielessSetting = trim((string) \Connect\Setup\Settings::get($pdo, \Connect\Setup\Settings::COOKIELESS_AUTH_SHOPS, '')); ?>
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Anmeldung ohne Cookie</h3>
                <div class="card-actions">
                    <span class="badge <?php echo $cookielessSetting === '' ? 'bg-secondary-lt' : 'bg-green-lt'; ?>"><?php echo $cookielessSetting === '' ? 'aus' : ($cookielessSetting === '*' ? 'alle Shops' : 'Pilot'); ?></span>
                </div>
            </div>
            <div class="card-body">
                <p class="text-secondary">
                    Im Shopify-Fenster blockieren manche Browser das Session-Cookie (Folge: „Nicht angemeldet“ oder „Anfrage abgelehnt“).
                    Ist das hier an, tragen Links, Formulare und Abfragen der Händler-Seiten stattdessen einen kurzlebigen Token
                    (30 Minuten, wird bei jeder Seite erneuert). <strong>Leer = aus</strong> (wie bisher, nur Cookie) –
                    damit steigst du jederzeit zurück. <code>*</code> = alle Shops, sonst Shop-Kürzel durch Komma getrennt (Pilot, z. B.
                    <code>strgs-s-it-demo,p2sqyv-d5</code>). Gilt sofort, ohne Upload.
                </p>
                <form method="post" class="d-flex gap-2 align-items-center flex-wrap" autocomplete="off">
                    <input type="hidden" name="action" value="save_cookieless">
                    <input type="text" name="cookieless_auth_shops" class="form-control" style="max-width: 32rem;" value="<?php echo htmlspecialchars($cookielessSetting); ?>" placeholder="leer = aus · * = alle · shop1,shop2" autocomplete="off">
                    <button type="submit" class="btn btn-primary">Speichern</button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require dirname(__DIR__) . '/app/_footer.php'; ?>
