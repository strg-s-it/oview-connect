<?php

declare(strict_types=1);

/**
 * connect/public/admin/transition.php
 *
 * Betrieb -> Umstieg: je Shop (alte + neue Welt), ob die Vorbereitung fuer den Umzug erledigt ist:
 *   Shopify-Berechtigungen  Connect\Notify\MerchantDirectory (Connect-Pruefung + oview_stores.scopes
 *                           der alten Welt, die generate_token.php jetzt beim Bestaetigen speichert)
 *   helloCash-Token         Connect\Setup\TargetAccessCheck (neu generiert, v2-Zugriff vollstaendig)
 *   letzte Nachricht        connect_message_recipients
 * "Berechtigungen jetzt pruefen" fragt die Scopes ALLER Shops live bei Shopify ab: Connect-Shops
 * ueber ScopeCheck, Shops nur der alten Welt mit deren Token aus oview_stores (nur lesend,
 * Ergebnis in connect_legacy_scope_checks, Migration 0085).
 * "helloCash-Token pruefen" probiert bei Shops nur der alten Welt deren bestehenden helloCash-Token
 * gegen die API v2 (nur lesend, Schnellpruefung): hat ihn der Merchant schon neu generiert, muss er
 * fuer den Umzug nichts mehr tun (Ergebnis in connect_legacy_hellocash_checks, Migration 0094).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Connect\Auth\AdminAuth;
use Connect\Config;
use Connect\Database;
use Connect\Notify\MerchantDirectory;
use Connect\Security\Crypto;
use Connect\Shopify\ScopeCheck;

$config = Config::load();
$pdo = Database::connect($config)->pdo();
$auth = new AdminAuth($pdo);
$auth->requireLogin();
$adminEmail = (string) $auth->currentEmail();
$e = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES);

$flashMessage = null;
$flashType = 'info';

// "In Connect anlegen": uebernimmt den Token der alten Welt (wie Shops -> "Token uebernehmen") und
// springt direkt auf die Umzug-Seite. Schaltet NICHT live (live_in_connect bleibt 0).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'provision_legacy') {
    try {
        $provisioned = (new \Connect\Legacy\ShopProvisioner($pdo, $config))->provisionFromLegacy(trim((string) ($_POST['shop'] ?? '')));
        header('Location: migrate.php?shop=' . rawurlencode($provisioned['shop']));
        exit;
    } catch (\Throwable $ex) {
        $flashMessage = 'Anlegen in Connect fehlgeschlagen: ' . $ex->getMessage();
        $flashType = 'danger';
    }
}

$directory = new MerchantDirectory($pdo, $config);
$merchants = $directory->all();

// "Token tauschen": Shopify-Token gegen ein ablaufendes Paar tauschen (Pflicht ab 1.1.2027, UNUMKEHRBAR).
// Alle Shops dieser Seite laufen noch nicht in Connect -> nur mit Bestaetigung "alte Welt umgestellt".
// Shops nur der alten Welt werden dabei mit ihrem Token aufgenommen (nur Connection, kein connect_shops).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'exchange_token') {
    $exchangeResult = \Connect\Shopify\TokenAdmin::exchangeShop($pdo, $config, (string) ($_POST['shop'] ?? ''), ($_POST['legacy_ack'] ?? '') === '1', true);
    $flashMessage = $exchangeResult['message'];
    $flashType = $exchangeResult['type'];
}
$tokenByShop = \Connect\Shopify\TokenAdmin::states($pdo, new Crypto($config->require('CONNECT_ENCRYPTION_KEY')));

// "Abo beenden": beendet das Shopify-Abo eines noch nicht umgestellten Shops (wirklich, bei Shopify).
// Die App bleibt installiert und laeuft weiter, Connect sperrt nichts. Nur mit eingetipptem Shop-Namen.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_subscription') {
    $cancelShop = trim((string) ($_POST['shop'] ?? ''));
    $target = null;
    foreach ($merchants as $m) {
        if ($m['shop'] === $cancelShop) {
            $target = $m;
            break;
        }
    }
    if ($target === null || $target['world'] === 'live') {
        $flashMessage = 'Abo beenden nur für Shops auf dieser Liste (noch nicht umgestellt).';
        $flashType = 'danger';
    } elseif (trim((string) ($_POST['confirm_shop'] ?? '')) !== $cancelShop) {
        $flashMessage = 'Abo von ' . $cancelShop . ' NICHT beendet: der eingetippte Shop-Name hat nicht gepasst.';
        $flashType = 'danger';
    } else {
        try {
            $http = new \Connect\Http\HttpClient();
            if ($target['world'] === 'legacy') {
                $result = $directory->cancelLegacySubscription($cancelShop, $http);
            } else {
                $crypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));
                $result = (new \Connect\Billing\BillingService(
                    $pdo,
                    new \Connect\Connector\ConnectorFactory($pdo, $crypto, $http, \Connect\Shopify\TokenRefresher::fromConfig($config)),
                    $config
                ))->cancel($cancelShop);
            }
            $summary = $result['cancelled'] !== [] ? 'beendet: ' . implode(', ', $result['cancelled']) : 'kein aktives Abo gefunden';
            $summary .= $result['errors'] !== [] ? ' | Fehler: ' . implode(' ', $result['errors']) : '';
            \Connect\Sync\ActivityLog::log($pdo, $cancelShop, 'shopify', null, 'subscription_cancelled', $result['errors'] === [], 'Abo vom Admin (' . $adminEmail . ') beendet, ' . $summary);
            $flashMessage = 'Abo von ' . $cancelShop . ': ' . $summary . '. Die App bleibt installiert und läuft weiter.';
            $flashType = $result['errors'] === [] ? 'success' : 'warning';
        } catch (\Throwable $ex) {
            $flashMessage = 'Abo von ' . $cancelShop . ' konnte nicht beendet werden: ' . $ex->getMessage();
            $flashType = 'danger';
        }
        $merchants = $directory->all();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_scopes') {
    // In Etappen (ca. 100 Shops): hoechstens ~45 s je Klick, damit kein Gateway-Timeout (oft 60 s)
    // zuschlaegt. In den letzten 15 Min. gepruefte Shops werden uebersprungen -- jeder weitere
    // Klick macht dort weiter, wo der letzte aufgehoert hat.
    @set_time_limit(90);
    $scopeCheck = new ScopeCheck($pdo, new Crypto($config->require('CONNECT_ENCRYPTION_KEY')), $config);
    $http = new \Connect\Http\HttpClient();
    // Abo (letzte Abbuchung) der in Connect angelegten Shops: ueber deren Connection, wie im Dashboard
    $crypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));
    $billing = new \Connect\Billing\BillingService(
        $pdo,
        new \Connect\Connector\ConnectorFactory($pdo, $crypto, $http, \Connect\Shopify\TokenRefresher::fromConfig($config)),
        $config
    );
    $checked = 0;
    $recent = 0;
    $remaining = 0;
    $failed = [];
    $started = time();
    foreach ($merchants as $m) {
        if ($m['world'] === 'live') {
            continue;
        }
        $checkedAt = $m['scopes_checked_at'] !== null ? strtotime((string) $m['scopes_checked_at']) : false;
        // Kuerzlich geprueft zaehlt nur, wenn auch die Abo-Daten (letzte Abbuchung) da sind: Shops, die vor
        // dem Einbau gepruefte wurden oder deren Abo nie abgefragt wurde, kommen trotzdem noch einmal dran.
        // Shops mit Fehler (Token ungueltig usw.) nicht, sonst wuerden sie jeden Klick Zeit kosten.
        $chargeMissing = $m['scopes_error'] === null && $m['charge_state'] !== 'none'
            && $m['last_charge_at'] === null && $m['next_charge_at'] === null;
        if ($checkedAt !== false && $checkedAt > time() - 900 && !$chargeMissing) {
            $recent++;
            continue;
        }
        if (time() - $started > 45) {
            $remaining++;
            continue;
        }
        if ($m['world'] === 'legacy') {
            $error = $directory->checkLegacyScopes($m['shop'], $http);
        } else {
            $result = $scopeCheck->check($m['shop']);
            $error = $result['ok'] === null ? (string) $result['error'] : null;
            try {
                $billing->refresh($m['shop']);
            } catch (\Throwable) {
                // Abo nicht abfragbar -- die Berechtigungspruefung zaehlt trotzdem
            }
        }
        if ($error !== null) {
            $failed[] = $m['shop'] . ': ' . $error;
        } else {
            $checked++;
        }
    }
    $flashMessage = "{$checked} Shop(s) live bei Shopify geprüft"
        . ($recent > 0 ? ", {$recent} waren schon aktuell (letzte 15 Min.)" : '') . '.'
        . ($remaining > 0 ? " Noch {$remaining} offen – bitte noch einmal klicken." : ' Alle Shops sind geprüft.')
        . ($failed !== [] ? ' Nicht prüfbar: ' . implode(' · ', $failed) : '');
    $flashType = $remaining > 0 || $failed !== [] ? 'warning' : 'success';
    $merchants = $directory->all();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_hellocash') {
    // In Etappen: hoechstens MAX_PER_CLICK Shops je Klick. Das helloCash-Anfrage-Limit (Connector
    // Type) teilen sich alle Shops -- auch Lagerabgleich und Rechnungen aus dem Webhook, und als
    // Web-Aufruf darf diese Pruefung sogar deren Reserve nutzen. Deshalb wenige Shops je Klick und
    // beim ersten Limit-Treffer sofort aufhoeren. Ein alter Token kostet einen Aufruf (Konto-
    // Abfrage). Erledigte und in den letzten 24 h eindeutig gepruefte Shops werden uebersprungen.
    @set_time_limit(90);
    $maxPerClick = 20;
    $rateLimited = false;
    $crypto = new Crypto($config->require('CONNECT_ENCRYPTION_KEY'));
    $http = new \Connect\Http\HttpClient();
    $accessCheck = new \Connect\Setup\TargetAccessCheck($pdo, $crypto, new \Connect\Connector\ConnectorFactory($pdo, $crypto, $http), $config, $http);
    $checked = 0;
    $recent = 0;
    $remaining = 0;
    $failed = [];
    $started = time();
    foreach ($merchants as $m) {
        if ($m['world'] !== 'legacy' || $m['token'] === 'ok') {
            continue;
        }
        $checkedAt = $m['token_checked_at'] !== null ? strtotime((string) $m['token_checked_at']) : false;
        if ($checkedAt !== false && $checkedAt > time() - 86400) {
            $recent++;
            continue;
        }
        if ($rateLimited || $checked + count($failed) >= $maxPerClick || time() - $started > 45) {
            $remaining++;
            continue;
        }
        try {
            $error = $directory->checkLegacyHelloCash($m['shop'], $accessCheck);
        } catch (\Throwable $ex) {
            $error = $ex->getMessage(); // z.B. Migration 0094 fehlt
        }
        if ($error !== null && str_starts_with($error, \Connect\Http\RateLimiter::LIMIT_MESSAGE_PREFIX)) {
            $rateLimited = true; // Shop bleibt offen, kommt beim naechsten Klick dran
            $remaining++;
        } elseif ($error !== null) {
            $failed[] = $m['shop'] . ': ' . $error;
        } else {
            $checked++;
        }
    }
    $flashMessage = "{$checked} helloCash-Token gegen die API v2 geprüft"
        . ($recent > 0 ? ", {$recent} waren schon aktuell (letzte 24 Std.)" : '') . '.'
        . ($rateLimited ? ' helloCash-Anfrage-Limit erreicht – abgebrochen, damit Lagerabgleich und Rechnungen Vorrang haben. Bitte in einer Minute weiterklicken.' : '')
        . ($remaining > 0 ? " Noch {$remaining} offen – bitte noch einmal klicken." : ' Alle Shops der alten Welt sind geprüft.')
        . ($failed !== [] ? ' Nicht prüfbar: ' . implode(' · ', array_slice($failed, 0, 15)) . (count($failed) > 15 ? ' …' : '') : '');
    $flashType = $remaining > 0 || $failed !== [] ? 'warning' : 'success';
    $merchants = $directory->all();
}

$lastMessages = [];
try {
    foreach ($pdo->query(
        "SELECT r.shop, MAX(r.sent_at) AS last_sent, COUNT(*) AS sent FROM connect_message_recipients r WHERE r.status = 'sent' GROUP BY r.shop"
    )->fetchAll() as $row) {
        $lastMessages[(string) $row['shop']] = $row;
    }
} catch (\PDOException) {
    // Migration 0082 fehlt
}

$isReady = static fn (array $m): bool => $m['scopes_missing'] === [] && $m['token'] === 'ok';
$show = in_array($_GET['show'] ?? '', ['open', 'ready'], true) ? (string) $_GET['show'] : 'all';
$world = in_array($_GET['world'] ?? '', ['legacy', 'connect'], true) ? (string) $_GET['world'] : 'all';
$counts = ['all' => 0, 'ready' => 0, 'scopes' => 0, 'token' => 0, 'exchanged' => 0];
$rows = [];
foreach ($merchants as $m) {
    if ($m['world'] === 'live') {
        continue; // schon umgestellt
    }
    $counts['all']++;
    $counts['ready'] += $isReady($m) ? 1 : 0;
    $counts['scopes'] += $m['scopes_missing'] === [] ? 1 : 0;
    $counts['token'] += $m['token'] === 'ok' ? 1 : 0;
    $counts['exchanged'] += ($tokenByShop[$m['shop']]['state'] ?? '') === 'expiring' ? 1 : 0;
    if (($show === 'ready' && !$isReady($m)) || ($show === 'open' && $isReady($m))) {
        continue;
    }
    if (($world === 'legacy' && $m['world'] !== 'legacy') || ($world === 'connect' && $m['world'] === 'legacy')) {
        continue;
    }
    $rows[] = $m;
}
$query = static fn (array $over): string => '?' . http_build_query(array_merge(['show' => $show, 'world' => $world], $over));

$pageTitle = 'Umstieg';
$homeUrl = 'shops.php';
$adminNavItems = require __DIR__ . '/_nav.php';
$navItems = [];
$topRightHtml = '<span class="text-secondary me-3">' . $e($adminEmail) . '</span><a href="logout.php" class="btn btn-sm btn-outline-secondary">Logout</a>';
require dirname(__DIR__) . '/app/_header.php';
?>

<?php if ($directory->legacyError() !== null): ?>
    <div class="alert alert-warning"><?php echo $e($directory->legacyError()); ?></div>
<?php endif; ?>

<div class="row row-cards mb-3">
    <?php foreach ([
        ['Noch nicht umgestellt', $counts['all'], null],
        ['Shopify-Berechtigungen erledigt', $counts['scopes'], $counts['all']],
        ['helloCash-Token erledigt', $counts['token'], $counts['all']],
        ['Shopify-Token ablaufend (Pflicht ab 1.1.2027)', $counts['exchanged'], $counts['all']],
        ['Bereit zum Umzug', $counts['ready'], $counts['all']],
    ] as [$label, $value, $of]): ?>
        <div class="col-sm-6 col-lg">
            <div class="card card-sm"><div class="card-body">
                <div class="text-secondary small"><?php echo $e($label); ?></div>
                <div class="h2 mb-0"><?php echo (int) $value; ?><?php echo $of !== null ? '<span class="text-secondary fs-4"> / ' . (int) $of . '</span>' : ''; ?></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card-header flex-wrap gap-2">
        <div class="btn-group" role="group" aria-label="Status">
            <?php foreach (['all' => 'Alle', 'open' => 'Offen', 'ready' => 'Bereit'] as $key => $label): ?>
                <a href="<?php echo $e($query(['show' => $key])); ?>" class="btn btn-sm<?php echo $show === $key ? ' btn-primary' : ''; ?>"><?php echo $e($label); ?></a>
            <?php endforeach; ?>
        </div>
        <div class="btn-group" role="group" aria-label="Welt">
            <?php foreach (['all' => 'Beide Welten', 'legacy' => 'Nur alte Welt', 'connect' => 'In Connect angelegt'] as $key => $label): ?>
                <a href="<?php echo $e($query(['world' => $key])); ?>" class="btn btn-sm<?php echo $world === $key ? ' btn-primary' : ''; ?>"><?php echo $e($label); ?></a>
            <?php endforeach; ?>
        </div>
        <div class="card-actions d-flex gap-2 align-items-center">
            <label class="form-check m-0 small" title="Erst ankreuzen, wenn die alte Welt (inc/connect_token.php und die geänderten Dateien) hochgeladen ist: sonst steht sie nach dem Tausch ohne gültigen Token da"><input type="checkbox" id="legacy-ready" class="form-check-input"><span class="form-check-label">alte Welt umgestellt</span></label>
            <form method="post" class="m-0"><input type="hidden" name="action" value="check_scopes"><button type="submit" class="btn btn-sm" title="Scopes aller noch nicht umgestellten Shops (alte und neue Welt) live bei Shopify abfragen">Berechtigungen jetzt prüfen</button></form>
            <form method="post" class="m-0"><input type="hidden" name="action" value="check_hellocash"><button type="submit" class="btn btn-sm" title="Bestehenden helloCash-Token der Shops der alten Welt gegen die API v2 prüfen (nur lesend) – wer schon einen neuen Token hat, muss nichts mehr tun">helloCash-Token prüfen</button></form>
            <a href="cleanup.php" class="btn btn-sm">Aufräumen (nicht erreichbare Shops)</a>
            <a href="messages.php?new=1&amp;template=prepare" class="btn btn-sm btn-primary">Nachricht an Offene</a>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><th>Shop</th><th>Welt</th><th>Shopify-Berechtigungen</th><th>Shopify-Token</th><th>helloCash-Token</th><th>Letzte Abbuchung</th><th>Letzte Nachricht</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($rows as $m): ?>
                    <?php $last = $lastMessages[$m['shop']] ?? null; ?>
                    <tr>
                        <td>
                            <?php if (preg_match('/^[a-z0-9][a-z0-9\-]*$/i', (string) $m['shop']) === 1): ?>
                                <a href="https://<?php echo $e($m['shop']); ?>.myshopify.com" target="_blank" rel="noopener noreferrer" title="Shop im neuen Tab öffnen"><?php echo $e($m['shop']); ?> ↗</a>
                            <?php else: ?>
                                <?php echo $e($m['shop']); ?>
                            <?php endif; ?>
                            <div class="small text-secondary"><?php echo $e($m['company'] ?? $m['name'] ?? ''); ?><?php echo $m['email'] !== null ? ' · ' . $e($m['email']) : ' · <span class="text-danger">keine Mail-Adresse</span>'; ?></div>
                        </td>
                        <td class="small"><?php echo $m['world'] === 'legacy' ? 'alte Welt' : 'in Connect, nicht umgestellt'; ?></td>
                        <td class="small">
                            <?php if ($m['scopes_error'] !== null && $m['scopes_missing'] === null): ?>
                                <span class="badge bg-yellow-lt">nicht prüfbar</span>
                                <div class="text-secondary"><?php echo $e($m['scopes_error']); ?></div>
                            <?php elseif ($m['scopes_missing'] === null): ?>
                                <span class="badge bg-secondary-lt">unbekannt</span>
                            <?php elseif ($m['scopes_missing'] === []): ?>
                                <span class="badge bg-green-lt">✓ erledigt</span>
                            <?php else: ?>
                                <span class="badge bg-red-lt">offen</span>
                                <div class="text-secondary">fehlt: <?php echo $e(implode(', ', $m['scopes_missing'])); ?></div>
                            <?php endif; ?>
                            <div class="text-secondary"><?php echo $m['scopes_checked_at'] !== null ? 'geprüft ' . $e(substr((string) $m['scopes_checked_at'], 0, 16)) : ($m['scopes_missing'] !== null ? 'Stand alte Welt' : ''); ?></div>
                        </td>
                        <td class="small">
                            <?php
                            $ti = $tokenByShop[(string) $m['shop']] ?? null;
                            $fmtTime = static fn ($v): string => $v !== null && $v !== '' ? date('d.m.Y H:i', (int) strtotime((string) $v)) : '–';
                            ?>
                            <?php if ($ti !== null && $ti['state'] === 'expiring'): ?>
                                <span class="badge <?php echo $ti['error'] !== null ? 'bg-red-lt' : 'bg-green-lt'; ?>"><?php echo $ti['error'] !== null ? 'Erneuern fehlgeschlagen' : '✓ ablaufend'; ?></span>
                                <div class="text-secondary text-nowrap">Access bis <?php echo $e($fmtTime($ti['expires_at'])); ?></div>
                                <div class="text-secondary text-nowrap" title="Jede Erneuerung verlängert den Refresh-Token um 90 Tage">Refresh bis <?php echo $e($fmtTime($ti['refresh_expires_at'])); ?></div>
                                <?php if ($ti['exchanged_at'] !== null): ?><div class="text-secondary">getauscht <?php echo $e($fmtTime($ti['exchanged_at'])); ?></div><?php endif; ?>
                                <?php if ($ti['error'] !== null): ?><div class="text-danger" style="max-width:220px" title="<?php echo $e($ti['error']); ?>"><?php echo $e(mb_strimwidth($ti['error'], 0, 80, '…')); ?></div><?php endif; ?>
                            <?php elseif ($ti !== null && $ti['state'] === 'unreadable'): ?>
                                <span class="badge bg-red-lt">nicht lesbar</span>
                            <?php else: ?>
                                <span class="badge bg-yellow-lt" title="Unbefristeter Offline-Token: muss gegen ein ablaufendes Token getauscht werden (Pflicht ab 1.1.2027)">unbefristet</span>
                                <?php if ($ti === null || $ti['state'] === 'none'): ?><div class="text-secondary">noch nicht in Connect aufgenommen</div><?php endif; ?>
                                <?php $exConfirm = 'Shopify-Token von "' . $m['shop'] . '" JETZT tauschen? Das ist unumkehrbar: der alte Token wird sofort ungültig, die alte Welt holt ihren Token danach von Connect.'; ?>
                                <form method="post" class="m-0 mt-1" onsubmit="if (!document.getElementById('legacy-ready').checked) { alert('Erst oben „alte Welt umgestellt“ ankreuzen.'); return false; } this.legacy_ack.value = '1'; return confirm(<?php echo $e(json_encode($exConfirm, JSON_UNESCAPED_UNICODE)); ?>);">
                                    <input type="hidden" name="action" value="exchange_token">
                                    <input type="hidden" name="shop" value="<?php echo $e($m['shop']); ?>">
                                    <input type="hidden" name="legacy_ack" value="">
                                    <button type="submit" class="btn btn-sm py-0 btn-outline-primary"><?php echo $ti === null || $ti['state'] === 'none' ? 'Aufnehmen und tauschen' : 'Jetzt tauschen'; ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <?php echo [
                                'ok' => '<span class="badge bg-green-lt">✓ erledigt</span>',
                                'missing' => '<span class="badge bg-red-lt">unvollständig</span>',
                                'unknown' => '<span class="badge bg-secondary-lt">offen</span>',
                            ][$m['token']] ?? ''; ?>
                            <?php if ($m['token_note'] !== null): ?>
                                <div class="text-secondary"><?php echo $e($m['token_note']); ?></div>
                            <?php endif; ?>
                            <?php if ($m['token_checked_at'] !== null): ?>
                                <div class="text-secondary">geprüft <?php echo $e(substr((string) $m['token_checked_at'], 0, 16)); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <?php $charge = \Connect\Billing\ChargeInfo::describe($m['last_charge_at'], $m['next_charge_at'], (string) $m['charge_state']); ?>
                            <span class="badge bg-<?php echo $e($charge['class']); ?>-lt"><?php echo $e($charge['text']); ?></span>
                            <?php if ($m['plan_label'] !== 'unbekannt'): ?><div class="text-secondary"><?php echo $e($m['plan_label']); ?></div><?php endif; ?>
                        </td>
                        <td class="small text-secondary"><?php echo $last !== null ? $e(substr((string) $last['last_sent'], 0, 10)) . ((int) $last['sent'] > 1 ? ' (' . (int) $last['sent'] . ' gesamt)' : '') : '–'; ?></td>
                        <td class="text-end">
                            <?php if ($m['charge_state'] === 'active'): ?>
                                <form method="post" class="m-0 d-inline" onsubmit="var n = prompt('Abo von <?php echo $e($m['shop']); ?> bei Shopify BEENDEN? Die App bleibt installiert und läuft weiter, der Merchant zahlt nur nichts mehr. Zur Bestätigung den Shop-Namen eintippen:'); if (n === null) { return false; } this.confirm_shop.value = n; return true;">
                                    <input type="hidden" name="action" value="cancel_subscription">
                                    <input type="hidden" name="shop" value="<?php echo $e($m['shop']); ?>">
                                    <input type="hidden" name="confirm_shop" value="">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Beendet das Shopify-Abo dieses Shops sofort, ohne Rückerstattung">Abo beenden</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($m['world'] !== 'legacy'): ?>
                                <a href="migrate.php?shop=<?php echo $e(rawurlencode($m['shop'])); ?>" class="btn btn-sm<?php echo $isReady($m) ? ' btn-primary' : ''; ?>">Umzug</a>
                            <?php else: ?>
                                <form method="post" class="m-0 d-inline">
                                    <input type="hidden" name="action" value="provision_legacy">
                                    <input type="hidden" name="shop" value="<?php echo $e($m['shop']); ?>">
                                    <button type="submit" class="btn btn-sm<?php echo $isReady($m) ? ' btn-primary' : ''; ?>" title="Übernimmt den Shopify-Token aus der alten Welt und öffnet danach den Umzug. Schaltet noch nichts live.">In Connect anlegen</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rows === []): ?>
                    <tr><td colspan="8" class="text-secondary">Keine Shops in dieser Ansicht.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small text-secondary">
        Bereits umgestellte Shops sind ausgeblendet. Letzte Abbuchung: aus dem Ende der Abrechnungsperiode bei Shopify abgeleitet (Periodenende minus 30 Tage), nicht aus einer Buchung gelesen; gefüllt beim Klick auf „Berechtigungen jetzt prüfen“. „kein aktives Abo“ = Shopify meldet keines (gekündigt, ausgesetzt oder nie bestätigt). Im Testzeitraum gab es noch keine Abbuchung. Shopify-Berechtigungen: „geprüft“ = live bei Shopify abgefragt („Berechtigungen jetzt prüfen“, auch für Shops nur der alten Welt), „Stand alte Welt“ = vom letzten Bestätigen bzw. Öffnen der App.
        helloCash-Token: „erledigt“ = Zugriff für Connect (API v2) vollständig – entweder neu generiert und hinterlegt oder der bestehende Token der alten Welt hat ihn schon („helloCash-Token prüfen“, nur lesend; ändert sich der Token in der alten Welt, gilt die Prüfung nicht mehr).
    </div>
</div>

<?php require dirname(__DIR__) . '/app/_footer.php'; ?>
