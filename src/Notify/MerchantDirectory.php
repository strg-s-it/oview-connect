<?php

declare(strict_types=1);

namespace Connect\Notify;

use Connect\Billing\Plans;
use Connect\Config;
use Connect\Database;
use Connect\Legacy\LegacyBridge;
use Connect\Shopify\ScopeCheck;
use PDO;

/**
 * Alle Merchants der alten UND neuen Welt in einer Liste -- Grundlage fuer Nachrichten
 * (admin/messages.php). Connect-Shops aus connect_shops, Shops nur der alten Welt aus deren
 * oview_stores (ueber LEGACY_DB_*, nur lesend, wie beim Umzug). Ein Shop, der in beiden
 * steht, zaehlt als Connect-Shop.
 *
 * Je Merchant: shop, world (live = laeuft in Connect, pending = in Connect angelegt, noch nicht
 * umgestellt, legacy = nur alte Welt), name, email + email_source, extra_emails (Shop-/Kontakt-Mail
 * laut Shopify aus connect_shop_contacts, Migration 0108 -- siehe addresses()), plan, plan_label, system,
 * scopes_missing (null = unbekannt), setup (done/open/null), installed (Y-m-d|null),
 * stock_paused, optout, token (ok|missing|unknown: helloCash-Token mit Zugriff fuer API v2, siehe
 * Connect\Setup\TargetAccessCheck -- vorab hinterlegt, an der Connection geprueft oder, bei Shops
 * der alten Welt, deren Token schon v2-tauglich: token_note, token_checked_at, Migration 0094).
 * Nur bei Shops der alten Welt (sonst null): subscription (aktives Abo laut Live-Pruefung, '' =
 * keines, Migration 0098), charge_active (Abo laut oview_stores), has_binding (hellocash_binding).
 * Shops nur noch in hellocash_binding fehlen in all() -- siehe bindingOnlyShops() (Aufraeumen).
 */
final class MerchantDirectory
{
    public const WORLD_LABELS = ['live' => 'läuft in Connect', 'pending' => 'in Connect, noch nicht umgestellt', 'legacy' => 'nur alte Welt'];

    private ?string $legacyError = null;

    /** @var array<string, string> Shopify-Token der alten Welt je Shop (nur fuer checkLegacyScopes, nie in all()) */
    private array $legacyTokens = [];

    /** @var array<string, ?string> frischer Token aus Connect je Shop (nur getauschte Shops), null = keiner */
    private array $connectTokens = [];

    /** @var array<string, string> helloCash-Token der alten Welt je Shop (hellocash_binding, nur fuer die Pruefung, nie in all()) */
    private array $legacyHelloCashTokens = [];

    /** @var array<string, string> letzter erfolgreicher helloCash-Aufruf der alten Welt je Shop (hellocash_binding.hellocash_heartbeat, nur gueltige Zeitpunkte) */
    private array $legacyHelloCashHeartbeats = [];

    /** @var array<string, true>|null Shops mit Zeile in hellocash_binding (null = nicht lesbar) */
    private ?array $legacyBindings = null;

    /** @var list<string> Shops nur in hellocash_binding -- weder in oview_stores noch in Connect (nach all()) */
    private array $bindingOnly = [];

    public function __construct(private readonly PDO $pdo, private readonly Config $config)
    {
    }

    /**
     * Shopify-Token eines Shops der alten Welt (nur fuer Abfragen, nie anzeigen). Vorher all() aufrufen.
     * Ist der Token schon gegen ein ablaufendes Paar getauscht (Connect\Shopify\TokenExchanger), ist der Token in
     * oview_stores tot -- dann kommt der frische aus der Shopify-Connection in Connect.
     */
    public function legacyToken(string $shop): ?string
    {
        if (!array_key_exists($shop, $this->connectTokens)) {
            $this->connectTokens[$shop] = null;
            try {
                $stmt = $this->pdo->prepare(
                    "SELECT c.id, c.credentials FROM connect_connections c
                     JOIN connect_connector_types t ON t.id = c.connector_type_id
                     WHERE c.shop = :shop AND t.type_key = 'shopify' ORDER BY c.id ASC LIMIT 1"
                );
                $stmt->execute(['shop' => $shop]);
                $row = $stmt->fetch();
                if ($row !== false) {
                    $crypto = new \Connect\Security\Crypto($this->config->require('CONNECT_ENCRYPTION_KEY'));
                    $credentials = $crypto->decryptArray((string) $row['credentials']);
                    if (!empty($credentials['refresh_token'])) {
                        $credentials = \Connect\Shopify\TokenRefresher::fromConfig($this->config)
                            ->ensureFresh($this->pdo, $crypto, (int) $row['id'], $credentials);
                        $token = trim((string) ($credentials['header_value'] ?? ''));
                        $this->connectTokens[$shop] = $token !== '' ? $token : null;
                    }
                }
            } catch (\Throwable) {
                // dann bleibt der Token aus der alten Welt (wie bisher)
            }
        }

        return $this->connectTokens[$shop] ?? ($this->legacyTokens[$shop] ?? null);
    }

    /** Fehler beim Lesen der alten Welt (dann fehlen deren Shops in der Liste). */
    public function legacyError(): ?string
    {
        return $this->legacyError;
    }

    /**
     * Shops, die in der alten Welt nur noch in hellocash_binding stehen (kein oview_stores, nicht in
     * Connect) -- ohne Shopify-Token, also ohne nutzbares Konto. Vorher all() aufrufen.
     *
     * @return list<string>
     */
    public function bindingOnlyShops(): array
    {
        return $this->bindingOnly;
    }

    /** false = hellocash_binding nicht lesbar (dann fehlen bindingOnlyShops() und has_binding). Vorher all() aufrufen. */
    public function legacyBindingsReadable(): bool
    {
        return $this->legacyBindings !== null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $required = (new ScopeCheck($this->pdo, new \Connect\Security\Crypto($this->config->require('CONNECT_ENCRYPTION_KEY')), $this->config))->required();
        $legacy = $this->legacyStores();
        $optouts = $this->optouts();
        $prepared = $this->preparedTokens();
        $liveChecks = $this->legacyScopeChecks();
        $contactEmails = $this->shopContactEmails();
        $notifier = new Notifier($this->pdo, $this->config);

        $merchants = [];
        $connectShops = [];
        foreach ($this->pdo->query('SELECT * FROM connect_shops ORDER BY shop')->fetchAll() as $s) {
            $shop = (string) $s['shop'];
            $settings = $notifier->settings($shop);
            $legacyRow = $legacy[$shop] ?? null;

            $email = $settings['effective'];
            $source = $settings['custom'] !== null ? 'Benachrichtigungen' : ($settings['shopify'] !== null ? 'Shopify' : null);
            if ($email === null && $legacyRow !== null && $legacyRow['email'] !== null) {
                [$email, $source] = [$legacyRow['email'], 'alte Welt'];
            }

            $shopify = $this->shopifyConnection($shop);
            // Beide Quellen zusammen: Connect prueft nur auf Knopfdruck (ScopeCheck), die alte Welt
            // speichert die Scopes bei jedem Bestaetigen (generate_token.php) und Oeffnen der App --
            // die Berechtigungen gehoeren zur Installation, nicht zum Token.
            $granted = $shopify['granted'];
            if ($legacyRow !== null && $legacyRow['granted'] !== null) {
                $granted = array_values(array_unique(array_merge($granted ?? [], $legacyRow['granted'])));
            }
            if (($liveChecks[$shop]['granted'] ?? null) !== null) {
                $granted = array_values(array_unique(array_merge($granted ?? [], $liveChecks[$shop]['granted'])));
            }

            $plan = isset($s['plan']) && isset(Plans::PLANS[(string) $s['plan']]) ? (string) $s['plan'] : null;
            if ($plan === null && $legacyRow !== null) {
                $plan = $legacyRow['plan'];
            }
            $guard = isset($s['stock_guard']) ? (json_decode((string) $s['stock_guard'], true) ?: []) : [];

            $merchants[] = [
                'shop' => $shop,
                'world' => (int) ($s['live_in_connect'] ?? 0) === 1 ? 'live' : 'pending',
                'name' => $shopify['name'] ?? ($legacyRow['name'] ?? null) ?? $shop,
                'company' => $this->companyName((int) ($s['target_connection_id'] ?? 0)),
                'email' => $email,
                'email_source' => $source,
                'extra_emails' => $contactEmails[$shop] ?? [],
                'plan' => $plan,
                'plan_label' => $plan !== null ? Plans::PLANS[$plan]['name'] : (($s['plan_status'] ?? null) === 'none' ? 'kein Abo' : 'unbekannt'),
                'system' => $this->systemName((int) ($s['target_connection_id'] ?? 0)),
                'scopes_missing' => $granted !== null ? ScopeCheck::missing($granted, $required) : null,
                'setup' => array_key_exists('setup_completed_at', $s) ? ($s['setup_completed_at'] !== null ? 'done' : 'open') : null,
                'installed' => isset($s['first_seen_at']) ? substr((string) $s['first_seen_at'], 0, 10) : ($legacyRow['installed'] ?? null),
                'stock_paused' => ($guard['state'] ?? null) === 'paused',
                'optout' => isset($optouts[$shop]),
                'token' => $this->tokenState((int) ($s['target_connection_id'] ?? 0), $prepared[$shop] ?? null),
                'token_note' => null,
                'token_checked_at' => null,
                'scopes_checked_at' => $shopify['checked_at'] ?? null,
                'scopes_error' => null,
                'subscription' => null,
                'charge_active' => null,
                'has_binding' => null,
                'charge_state' => !isset($s['plan_status']) ? 'unknown' : ((string) $s['plan_status'] === 'none' ? 'none' : ((string) $s['plan_status'] === 'ACTIVE' ? 'active' : 'unknown')),
                'last_charge_at' => isset($s['plan_last_charge_at']) ? (string) $s['plan_last_charge_at'] : null,
                'next_charge_at' => isset($s['plan_next_charge_at']) ? (string) $s['plan_next_charge_at'] : null,
            ];
            unset($legacy[$shop]);
            $connectShops[$shop] = true;
        }

        // Reste nur in hellocash_binding (z.B. frueher deinstalliert, Zeile in oview_stores weg)
        $this->bindingOnly = [];
        foreach (array_keys($this->legacyBindings ?? []) as $bindingShop) {
            $bindingShop = (string) $bindingShop;
            if (!isset($legacy[$bindingShop]) && !isset($connectShops[$bindingShop])) {
                $this->bindingOnly[] = $bindingShop;
            }
        }
        sort($this->bindingOnly);

        $helloCashChecks = $this->legacyHelloCashChecks();
        foreach ($legacy as $shop => $row) {
            $shop = (string) $shop; // PHP macht aus rein numerischen Array-Schluesseln (Shop "12345") ein int
            // Live-Pruefung (Umstieg -> "Berechtigungen jetzt pruefen") vor dem Stand in oview_stores
            $live = $liveChecks[$shop] ?? null;
            $granted = $live !== null && $live['granted'] !== null ? $live['granted'] : $row['granted'];
            [$token, $tokenNote, $tokenCheckedAt] = $this->legacyTokenState($shop, $prepared[$shop] ?? null, $helloCashChecks[$shop] ?? null);
            $merchants[] = [
                'shop' => $shop,
                'world' => 'legacy',
                'name' => $row['name'] ?? $shop,
                'company' => null,
                'email' => $row['email'],
                'email_source' => $row['email'] !== null ? 'alte Welt' : null,
                'extra_emails' => $contactEmails[$shop] ?? [],
                'plan' => $row['plan'],
                'plan_label' => $row['plan'] !== null ? Plans::PLANS[$row['plan']]['name'] : ($row['charge_name'] !== '' ? $row['charge_name'] : 'kein Abo'),
                'system' => 'HelloCash',
                'scopes_missing' => $granted !== null ? ScopeCheck::missing($granted, $required) : null,
                'setup' => null,
                'installed' => $row['installed'],
                'stock_paused' => false,
                'optout' => isset($optouts[$shop]),
                'token' => $token,
                'token_note' => $tokenNote,
                'token_checked_at' => $tokenCheckedAt,
                'scopes_checked_at' => $live['checked_at'] ?? null,
                'scopes_error' => $live['error'] ?? null,
                'subscription' => $live['subscription'] ?? null,
                'charge_active' => $row['charge_active'],
                'has_binding' => $this->legacyBindings !== null ? isset($this->legacyBindings[$shop]) : null,
                // Abo laut letzter Live-Pruefung: '' = keines, Name = aktiv, null = nie geprueft/nicht pruefbar
                'charge_state' => $live === null || $live['subscription'] === null ? 'unknown' : ($live['subscription'] === '' ? 'none' : 'active'),
                'last_charge_at' => $live['last_charge_at'] ?? null,
                'next_charge_at' => $live['next_charge_at'] ?? null,
            ];
        }

        usort($merchants, static fn (array $a, array $b): int => strcmp((string) $a['shop'], (string) $b['shop']));

        return $merchants;
    }

    /**
     * Filter anwenden. Leere Werte = kein Filter.
     *
     * @param list<array<string, mixed>> $merchants
     * @param array<string, mixed> $f world[], plan[], system, scopes (missing|ok|unknown), setup (done|open),
     *        installed_from, installed_to (Y-m-d), stock_paused (1), q (Suchtext), only[] (Shops)
     * @return list<array<string, mixed>>
     */
    public static function filter(array $merchants, array $f): array
    {
        $worlds = array_filter((array) ($f['world'] ?? []));
        $plans = array_filter((array) ($f['plan'] ?? []));
        $q = mb_strtolower(trim((string) ($f['q'] ?? '')));

        return array_values(array_filter($merchants, static function (array $m) use ($f, $worlds, $plans, $q): bool {
            if ($worlds !== [] && !in_array($m['world'], $worlds, true)) {
                return false;
            }
            if ($plans !== [] && !in_array($m['plan'] ?? 'none', $plans, true)) {
                return false;
            }
            if (($f['system'] ?? '') !== '' && strcasecmp((string) ($m['system'] ?? ''), (string) $f['system']) !== 0) {
                return false;
            }
            $scopes = (string) ($f['scopes'] ?? '');
            if ($scopes === 'missing' && ($m['scopes_missing'] === null || $m['scopes_missing'] === [])) {
                return false;
            }
            if ($scopes === 'ok' && $m['scopes_missing'] !== []) {
                return false;
            }
            if ($scopes === 'unknown' && $m['scopes_missing'] !== null) {
                return false;
            }
            $token = (string) ($f['token'] ?? '');
            if ($token === 'ok' && $m['token'] !== 'ok') {
                return false;
            }
            if ($token === 'open' && $m['token'] === 'ok') {
                return false;
            }
            if (($f['setup'] ?? '') !== '' && $m['setup'] !== $f['setup']) {
                return false;
            }
            if (($f['installed_from'] ?? '') !== '' && ($m['installed'] === null || $m['installed'] < $f['installed_from'])) {
                return false;
            }
            if (($f['installed_to'] ?? '') !== '' && ($m['installed'] === null || $m['installed'] > $f['installed_to'])) {
                return false;
            }
            if (!empty($f['stock_paused']) && !$m['stock_paused']) {
                return false;
            }
            if ($q !== '' && !str_contains(mb_strtolower($m['shop'] . ' ' . $m['name'] . ' ' . ($m['company'] ?? '') . ' ' . ($m['email'] ?? '')), $q)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Shops der alten Welt (oview_stores), je Shop die neueste Zeile.
     *
     * @return array<string, array{email: ?string, name: ?string, plan: ?string, charge_name: string, granted: ?list<string>, installed: ?string, charge_active: bool}>
     */
    private function legacyStores(): array
    {
        $this->legacyBindings = null;
        if (!LegacyBridge::isConfigured($this->config)) {
            $this->legacyError = 'LEGACY_DB_* fehlt in connect/.env – Shops der alten Welt können nicht gelesen werden.';

            return [];
        }
        try {
            $legacyPdo = Database::connectTo(
                $this->config->require('LEGACY_DB_HOST'),
                $this->config->optional('LEGACY_DB_PORT', '3306'),
                $this->config->require('LEGACY_DB_NAME'),
                $this->config->require('LEGACY_DB_USER'),
                $this->config->optional('LEGACY_DB_PASS')
            )->pdo();
            $rows = $legacyPdo->query(
                'SELECT store_url, access_token, email, shop_name, charge_name, charge_status, scopes, install_date FROM oview_stores ORDER BY install_date DESC'
            )->fetchAll();
        } catch (\Throwable $e) {
            $this->legacyError = 'Alte Welt nicht lesbar: ' . $e->getMessage();

            return [];
        }

        $stores = [];
        foreach ($rows as $row) {
            $storeUrl = (string) $row['store_url'];
            $shop = str_contains($storeUrl, '.') ? substr($storeUrl, 0, (int) strpos($storeUrl, '.')) : $storeUrl;
            if ($shop === '' || isset($stores[$shop])) {
                continue; // neueste Zeile je Shop
            }
            $granted = null;
            $scopesJson = json_decode((string) ($row['scopes'] ?? ''), true);
            if (is_array($scopesJson) && isset($scopesJson['access_scopes']) && is_array($scopesJson['access_scopes'])) {
                $granted = [];
                foreach ($scopesJson['access_scopes'] as $scope) {
                    if (is_array($scope) && ($scope['handle'] ?? '') !== '') {
                        $granted[] = (string) $scope['handle'];
                    }
                }
            }
            $email = trim((string) ($row['email'] ?? ''));
            $active = ($row['charge_status'] ?? '') === 'active';
            if (trim((string) ($row['access_token'] ?? '')) !== '') {
                $this->legacyTokens[$shop] = trim((string) $row['access_token']);
            }
            $stores[$shop] = [
                'email' => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
                'name' => trim((string) ($row['shop_name'] ?? '')) !== '' ? (string) $row['shop_name'] : null,
                'plan' => $active ? Plans::keyForName((string) ($row['charge_name'] ?? '')) : null,
                'charge_name' => $active ? (string) ($row['charge_name'] ?? '') : '',
                'granted' => $granted,
                'installed' => !empty($row['install_date']) ? substr((string) $row['install_date'], 0, 10) : null,
                'charge_active' => $active,
            ];
        }

        // helloCash-Token je Shop (fuer die v2-Pruefung, Migration 0094) -- eigener Versuch, damit
        // die Liste auch ohne Leserecht auf hellocash_binding erscheint
        try {
            $bindings = [];
            try {
                $bindingRows = $legacyPdo->query('SELECT shop, token, hellocash_heartbeat FROM hellocash_binding')->fetchAll();
            } catch (\Throwable) {
                $bindingRows = $legacyPdo->query('SELECT shop, token FROM hellocash_binding')->fetchAll(); // Spalte hellocash_heartbeat fehlt
            }
            foreach ($bindingRows as $row) {
                $bindingShop = (string) $row['shop'];
                $bindingShop = str_contains($bindingShop, '.') ? substr($bindingShop, 0, (int) strpos($bindingShop, '.')) : $bindingShop;
                $token = trim((string) ($row['token'] ?? ''));
                if ($bindingShop !== '') {
                    $bindings[$bindingShop] = true;
                    // 2000-01-01 = letzter Aufruf gescheitert (alte Welt), nur echte Zeitpunkte merken
                    $heartbeat = (string) ($row['hellocash_heartbeat'] ?? '');
                    if ($heartbeat > '2001-01-01') {
                        $this->legacyHelloCashHeartbeats[$bindingShop] = $heartbeat;
                    }
                }
                if ($bindingShop !== '' && $token !== '') {
                    $this->legacyHelloCashTokens[$bindingShop] = $token;
                }
            }
            $this->legacyBindings = $bindings;
        } catch (\Throwable) {
            $this->legacyHelloCashTokens = [];
            $this->legacyBindings = null;
        }

        return $stores;
    }

    /**
     * helloCash-Token eines Shops der alten Welt gegen die API v2 pruefen (nur lesend, siehe
     * TargetAccessCheck::quickCheckToken) und in connect_legacy_hellocash_checks merken
     * (Migration 0094). Vorher all() aufrufen.
     *
     * @return string|null Fehler (nicht pruefbar), null = geprueft
     */
    public function checkLegacyHelloCash(string $shop, \Connect\Setup\TargetAccessCheck $check): ?string
    {
        $token = $this->legacyHelloCashTokens[$shop] ?? null;
        if ($token === null) {
            $result = ['ok' => null, 'missing' => [], 'error' => 'kein helloCash-Token in der alten Welt'];
        } else {
            $result = $check->quickCheckToken($shop, $token);
        }
        // Limit erreicht: keine Aussage ueber den Token -- bisheriges Ergebnis behalten
        if ($result['ok'] === null && str_starts_with((string) $result['error'], \Connect\Http\RateLimiter::LIMIT_MESSAGE_PREFIX)) {
            return (string) $result['error'];
        }
        $this->pdo->prepare(
            'INSERT INTO connect_legacy_hellocash_checks (shop, token_hash, access_ok, missing, error, checked_at)
             VALUES (:shop, :hash, :ok, :missing, :error, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), access_ok = VALUES(access_ok), missing = VALUES(missing),
                                     error = VALUES(error), checked_at = CURRENT_TIMESTAMP'
        )->execute([
            'shop' => $shop,
            'hash' => $token !== null ? hash('sha256', $token) : null,
            'ok' => $result['ok'] === null ? null : ($result['ok'] ? 1 : 0),
            'missing' => json_encode($result['missing'], JSON_UNESCAPED_UNICODE),
            'error' => $result['error'] !== null ? mb_substr($result['error'], 0, 250) : null,
        ]);

        return $result['ok'] === null ? (string) $result['error'] : null;
    }

    /**
     * Token-Status eines Shops der alten Welt: vorab hinterlegter Token (prepare.php) zuerst, sonst
     * die v2-Pruefung seines bestehenden Tokens -- gilt nur, solange der Token in der alten Welt
     * derselbe ist wie bei der Pruefung.
     *
     * @param array{token_hash: ?string, access_ok: ?bool, missing: list<string>, error: ?string, checked_at: string}|null $check
     * @return array{0: string, 1: ?string, 2: ?string} [ok|missing|unknown, Hinweis, geprueft am]
     */
    private function legacyTokenState(string $shop, ?bool $prepared, ?array $check): array
    {
        if ($prepared === true) {
            return ['ok', 'neu generiert und hinterlegt', null];
        }
        $current = $this->legacyHelloCashTokens[$shop] ?? null;
        if ($check === null) {
            return [$this->tokenState(0, $prepared), null, null];
        }
        if ($current === null) {
            return [$this->tokenState(0, $prepared), 'kein helloCash-Token in der alten Welt', $check['checked_at']];
        }
        if ($check['token_hash'] !== hash('sha256', $current)) {
            // Token seit der Pruefung geaendert -- altes Ergebnis zaehlt nicht
            return [$this->tokenState(0, $prepared), 'Token seit der Prüfung geändert – bitte neu prüfen', null];
        }
        if ($check['access_ok'] === true) {
            return ['ok', 'bestehender Token hat schon vollen v2-Zugriff', $check['checked_at']];
        }
        if ($check['access_ok'] === false) {
            $note = $check['error'] ?? ('alter Token' . ($check['missing'] !== [] ? ', fehlt z. B.: ' . implode(', ', $check['missing']) : ''));
            // 401 von v2, obwohl die alte Welt den Token noch erfolgreich nutzt: kein toter Token,
            // sondern ein v1-Token, den die API v2 gar nicht kennt
            $heartbeat = $this->legacyHelloCashHeartbeats[$shop] ?? null;
            if ($heartbeat !== null && str_contains((string) $check['error'], 'HTTP 401') && strtotime($heartbeat) > time() - 3 * 86400) {
                $note = 'v1-Token: v2 lehnt ihn ab (HTTP 401), in der alten Welt funktioniert er noch (zuletzt ' . substr($heartbeat, 0, 16) . ') – neuer Token nötig';
            }

            return ['missing', $note, $check['checked_at']];
        }

        // Ohne Datum: "nicht pruefbar" soll beim naechsten Klick gleich wieder drankommen
        return [$this->tokenState(0, $prepared), 'nicht prüfbar (' . substr($check['checked_at'], 0, 16) . '): ' . (string) $check['error'], null];
    }

    /** @return array<string, array{token_hash: ?string, access_ok: ?bool, missing: list<string>, error: ?string, checked_at: string}> */
    private function legacyHelloCashChecks(): array
    {
        try {
            $out = [];
            foreach ($this->pdo->query('SELECT shop, token_hash, access_ok, missing, error, checked_at FROM connect_legacy_hellocash_checks')->fetchAll() as $row) {
                $missing = json_decode((string) ($row['missing'] ?? ''), true);
                $out[(string) $row['shop']] = [
                    'token_hash' => $row['token_hash'] !== null ? (string) $row['token_hash'] : null,
                    'access_ok' => $row['access_ok'] === null ? null : (int) $row['access_ok'] === 1,
                    'missing' => is_array($missing) ? array_values(array_map('strval', $missing)) : [],
                    'error' => $row['error'] !== null ? (string) $row['error'] : null,
                    'checked_at' => (string) $row['checked_at'],
                ];
            }

            return $out;
        } catch (\PDOException) {
            return []; // Migration 0094 fehlt
        }
    }

    /**
     * Shopify-Berechtigungen eines Shops der alten Welt live abfragen (Token aus oview_stores,
     * nur lesend) und in connect_legacy_scope_checks merken (Migration 0085). Vorher all() aufrufen.
     *
     * @return string|null Fehler, null = geprueft
     */
    public function checkLegacyScopes(string $shop, \Connect\Http\HttpClient $http): ?string
    {
        return $this->checkLegacyShop($shop, $http)['error'];
    }

    /**
     * Wie checkLegacyScopes, zusaetzlich das aktive Abo laut Shopify (Migration 0098).
     *
     * @return array{error: ?string, subscription: ?string} subscription: Name, '' = kein aktives Abo, null = unbekannt
     */
    public function checkLegacyShop(string $shop, \Connect\Http\HttpClient $http): array
    {
        $token = $this->legacyToken($shop);
        $granted = null;
        $error = null;
        $subscription = null;
        $charge = ['last' => null, 'next' => null];
        if ($token === null) {
            $error = 'kein Shopify-Token in der alten Welt';
        } elseif (preg_match('/^[a-z0-9][a-z0-9\-]*$/i', $shop) !== 1) {
            $error = 'ungültiger Shop-Name';
        } else {
            try {
                $response = $http->request('GET', 'https://' . $shop . '.myshopify.com/admin/oauth/access_scopes.json', ['X-Shopify-Access-Token' => $token]);
                if ($response->isSuccess()) {
                    $granted = [];
                    foreach ((array) (json_decode($response->body, true)['access_scopes'] ?? []) as $scope) {
                        if (is_array($scope) && ($scope['handle'] ?? '') !== '') {
                            $granted[] = (string) $scope['handle'];
                        }
                    }
                    $sub = $this->legacySubscription($shop, $token, $http);
                    $subscription = $sub['label'] ?? null;
                    $charge = $sub !== null ? ['last' => $sub['last'], 'next' => $sub['next']] : $charge;
                } else {
                    $error = 'Shopify HTTP ' . $response->statusCode . ($response->statusCode === 401 ? ' (Token ungültig – App deinstalliert?)' : '');
                }
            } catch (\Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 250);
            }
        }
        $params = ['shop' => $shop, 'granted' => $granted !== null ? json_encode($granted) : null, 'error' => $error];
        $subscriptionValue = $subscription !== null ? mb_substr($subscription, 0, 255) : null;
        try {
            $this->pdo->prepare(
                'INSERT INTO connect_legacy_scope_checks (shop, granted, error, subscription, last_charge_at, next_charge_at, checked_at)
                 VALUES (:shop, :granted, :error, :subscription, :last_charge, :next_charge, CURRENT_TIMESTAMP)
                 ON DUPLICATE KEY UPDATE granted = VALUES(granted), error = VALUES(error), subscription = VALUES(subscription),
                     last_charge_at = VALUES(last_charge_at), next_charge_at = VALUES(next_charge_at), checked_at = CURRENT_TIMESTAMP'
            )->execute($params + ['subscription' => $subscriptionValue, 'last_charge' => $charge['last'], 'next_charge' => $charge['next']]);
        } catch (\PDOException) {
            // Migration 0116 fehlt -- ohne Abbuchungsdaten merken
            try {
                $this->pdo->prepare(
                    'INSERT INTO connect_legacy_scope_checks (shop, granted, error, subscription, checked_at) VALUES (:shop, :granted, :error, :subscription, CURRENT_TIMESTAMP)
                     ON DUPLICATE KEY UPDATE granted = VALUES(granted), error = VALUES(error), subscription = VALUES(subscription), checked_at = CURRENT_TIMESTAMP'
                )->execute($params + ['subscription' => $subscriptionValue]);
            } catch (\PDOException) {
                // Migration 0098 fehlt -- ohne Abo merken
                $this->pdo->prepare(
                    'INSERT INTO connect_legacy_scope_checks (shop, granted, error, checked_at) VALUES (:shop, :granted, :error, CURRENT_TIMESTAMP)
                     ON DUPLICATE KEY UPDATE granted = VALUES(granted), error = VALUES(error), checked_at = CURRENT_TIMESTAMP'
                )->execute($params);
            }
        }

        return ['error' => $error, 'subscription' => $subscription];
    }

    /**
     * Beendet das Abo eines Shops, der nur in der alten Welt steht (Token aus oview_stores), bei Shopify
     * (Connect\Billing\SubscriptionCanceller) und liest danach den Stand neu. Vorher all() aufrufen.
     *
     * @return array{cancelled: list<string>, errors: list<string>}
     * @throws \RuntimeException ohne Token oder bei unlesbarer Antwort
     */
    public function cancelLegacySubscription(string $shop, \Connect\Http\HttpClient $http): array
    {
        $token = $this->legacyToken($shop);
        if ($token === null || preg_match('/^[a-z0-9][a-z0-9\-]*$/i', $shop) !== 1) {
            throw new \RuntimeException('Kein Shopify-Token in der alten Welt für diesen Shop.');
        }
        $url = 'https://' . $shop . '.myshopify.com/admin/api/' . $this->config->optional('CONNECT_SHOPIFY_API_VERSION', '2026-07') . '/graphql.json';
        $result = \Connect\Billing\SubscriptionCanceller::run(function (string $query, array $variables) use ($http, $url, $token): array {
            $response = $http->request('POST', $url, ['X-Shopify-Access-Token' => $token, 'Content-Type' => 'application/json'], (string) json_encode(['query' => $query, 'variables' => (object) $variables]));
            $decoded = json_decode($response->body, true);
            if (!$response->isSuccess() || !is_array($decoded)) {
                throw new \RuntimeException('Shopify HTTP ' . $response->statusCode . ($response->statusCode === 401 ? ' (Token ungültig – App deinstalliert?)' : ''));
            }
            if (!empty($decoded['errors']) && empty($decoded['data'])) {
                throw new \RuntimeException('GraphQL-Fehler: ' . mb_substr((string) json_encode($decoded['errors']), 0, 300));
            }

            return $decoded;
        });
        try {
            $this->checkLegacyShop($shop, $http); // Stand (Abo, Abbuchung) neu merken
        } catch (\Throwable) {
            // Abo ist beendet, nur die Anzeige ist noch alt
        }

        return $result;
    }

    /**
     * Aktives App-Abo eines Shops der alten Welt (GraphQL, nur lesend). Umfasst auch die per REST
     * angelegten recurring_application_charges der alten Welt.
     *
     * @return array{label: string, last: ?string, next: ?string}|null label = Name des Abos, '' = keines aktiv;
     *         last/next = letzte/naechste Abbuchung (ChargeInfo); null = nicht pruefbar
     */
    private function legacySubscription(string $shop, string $token, \Connect\Http\HttpClient $http): ?array
    {
        try {
            $response = $http->request(
                'POST',
                'https://' . $shop . '.myshopify.com/admin/api/' . $this->config->optional('CONNECT_SHOPIFY_API_VERSION', '2026-07') . '/graphql.json',
                ['X-Shopify-Access-Token' => $token, 'Content-Type' => 'application/json'],
                (string) json_encode(['query' => '{ currentAppInstallation { activeSubscriptions { name status ' . \Connect\Billing\ChargeInfo::GRAPHQL_FIELDS . ' } } }'])
            );
        } catch (\Throwable) {
            return null;
        }
        $data = json_decode($response->body, true);
        $list = is_array($data) ? ($data['data']['currentAppInstallation']['activeSubscriptions'] ?? null) : null;
        if (!$response->isSuccess() || !is_array($list)) {
            return null;
        }
        foreach ($list as $sub) {
            if (is_array($sub) && strtoupper((string) ($sub['status'] ?? '')) === 'ACTIVE') {
                $name = trim((string) ($sub['name'] ?? ''));
                $charge = \Connect\Billing\ChargeInfo::fromSubscription($sub);

                return [
                    'label' => ($name !== '' ? $name : 'aktiv') . (!empty($sub['test']) ? ' (Test)' : ''),
                    'last' => $charge['last'],
                    'next' => $charge['next'],
                ];
            }
        }

        return ['label' => '', 'last' => null, 'next' => null];
    }

    /** @return array<string, array{granted: ?list<string>, error: ?string, subscription: ?string, last_charge_at: ?string, next_charge_at: ?string, checked_at: string}> */
    private function legacyScopeChecks(): array
    {
        try {
            try {
                $rows = $this->pdo->query('SELECT shop, granted, error, subscription, last_charge_at, next_charge_at, checked_at FROM connect_legacy_scope_checks')->fetchAll();
            } catch (\PDOException) {
                try {
                    $rows = $this->pdo->query('SELECT shop, granted, error, subscription, checked_at FROM connect_legacy_scope_checks')->fetchAll(); // Migration 0116 fehlt
                } catch (\PDOException) {
                    $rows = $this->pdo->query('SELECT shop, granted, error, checked_at FROM connect_legacy_scope_checks')->fetchAll(); // Migration 0098 fehlt
                }
            }
            $out = [];
            foreach ($rows as $row) {
                $granted = json_decode((string) ($row['granted'] ?? ''), true);
                $out[(string) $row['shop']] = [
                    'granted' => is_array($granted) ? array_values(array_map('strval', $granted)) : null,
                    'error' => $row['error'] !== null ? (string) $row['error'] : null,
                    'subscription' => isset($row['subscription']) ? (string) $row['subscription'] : null,
                    'last_charge_at' => isset($row['last_charge_at']) ? (string) $row['last_charge_at'] : null,
                    'next_charge_at' => isset($row['next_charge_at']) ? (string) $row['next_charge_at'] : null,
                    'checked_at' => (string) $row['checked_at'],
                ];
            }

            return $out;
        } catch (\PDOException) {
            return []; // Migration 0085 fehlt
        }
    }

    /** @return array{granted: ?list<string>, name: ?string, checked_at: ?string} */
    private function shopifyConnection(string $shop): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.config FROM connect_connections c JOIN connect_connector_types t ON t.id = c.connector_type_id
             WHERE c.shop = :shop AND t.type_key = 'shopify' LIMIT 1"
        );
        $stmt->execute(['shop' => $shop]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['granted' => null, 'name' => null, 'checked_at' => null];
        }
        $config = json_decode((string) ($row['config'] ?? ''), true);
        $granted = is_array($config) && isset($config['shopify_scopes']['granted']) && is_array($config['shopify_scopes']['granted'])
            ? array_values(array_map('strval', $config['shopify_scopes']['granted'])) : null;

        $name = null;
        $cache = $this->pdo->prepare("SELECT data FROM connect_object_records WHERE connection_id = :id AND object_key = 'shop' ORDER BY fetched_at DESC LIMIT 1");
        $cache->execute(['id' => (int) $row['id']]);
        $data = json_decode((string) $cache->fetchColumn(), true);
        if (is_array($data) && trim((string) ($data['name'] ?? '')) !== '') {
            $name = (string) $data['name'];
        }

        return ['granted' => $granted, 'name' => $name, 'checked_at' => is_array($config) && isset($config['shopify_scopes']['checked_at']) ? (string) $config['shopify_scopes']['checked_at'] : null];
    }

    private function companyName(int $connectionId): ?string
    {
        if ($connectionId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT config FROM connect_connections WHERE id = :id');
        $stmt->execute(['id' => $connectionId]);

        return \Connect\Setup\ConnectionAccount::fromConfig((string) $stmt->fetchColumn())['name'];
    }

    private function systemName(int $connectionId): ?string
    {
        if ($connectionId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT t.name FROM connect_connections c JOIN connect_connector_types t ON t.id = c.connector_type_id WHERE c.id = :id');
        $stmt->execute(['id' => $connectionId]);
        $name = $stmt->fetchColumn();

        return $name !== false ? (string) $name : null;
    }

    /** @return array<string, ?bool> shop => access_ok (null = nie versucht) */
    private function preparedTokens(): array
    {
        try {
            $out = [];
            foreach ($this->pdo->query('SELECT shop, access_ok, access FROM connect_prepared_credentials')->fetchAll() as $row) {
                $out[(string) $row['shop']] = $row['access'] === null ? null : (int) $row['access_ok'] === 1;
            }

            return $out;
        } catch (\PDOException) {
            return []; // Migration 0084 fehlt
        }
    }

    /** ok = Token mit vollem Zugriff vorhanden, missing = nachweislich unvollstaendig, unknown = nie geprueft */
    private function tokenState(int $connectionId, ?bool $prepared): string
    {
        if ($prepared === true) {
            return 'ok';
        }
        if ($connectionId > 0) {
            $stmt = $this->pdo->prepare('SELECT config FROM connect_connections WHERE id = :id');
            $stmt->execute(['id' => $connectionId]);
            $access = \Connect\Setup\TargetAccessCheck::stored((string) $stmt->fetchColumn());
            if ($access !== null) {
                return !empty($access['ok']) ? 'ok' : 'missing';
            }
        }

        return $prepared === false ? 'missing' : 'unknown';
    }

    /**
     * Alle Adressen, an die eine Nachricht fuer diesen Merchant geht: die bekannte Adresse (email) und,
     * wenn gewuenscht, die Shop- und Kontakt-Mail laut Shopify. Ohne Doppelte (Gross-/Kleinschreibung egal).
     *
     * @param array<string, mixed> $m Eintrag aus all()
     * @return list<string>
     */
    public static function addresses(array $m, bool $withContacts): array
    {
        $candidates = [];
        if (($m['email'] ?? null) !== null) {
            $candidates[] = (string) $m['email'];
        }
        if ($withContacts) {
            foreach ((array) ($m['extra_emails'] ?? []) as $extra) {
                $candidates[] = (string) $extra;
            }
        }
        $out = [];
        $seen = [];
        foreach ($candidates as $address) {
            $key = mb_strtolower($address);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $address;
            }
        }

        return $out;
    }

    /**
     * Shop- und Kontakt-Mail je Shop laut Shopify (connect_shop_contacts, gefuellt ueber "Kontaktdaten abrufen").
     *
     * @return array<string, list<string>>
     */
    private function shopContactEmails(): array
    {
        try {
            $out = [];
            foreach ($this->pdo->query('SELECT shop, email, contact_email FROM connect_shop_contacts')->fetchAll() as $row) {
                $list = [];
                foreach ([$row['email'] ?? null, $row['contact_email'] ?? null] as $candidate) {
                    $candidate = trim((string) $candidate);
                    if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false && !in_array($candidate, $list, true)) {
                        $list[] = $candidate;
                    }
                }
                if ($list !== []) {
                    $out[(string) $row['shop']] = $list;
                }
            }

            return $out;
        } catch (\PDOException) {
            return []; // Migration 0108 fehlt
        }
    }

    /** @return array<string, true> */
    private function optouts(): array
    {
        try {
            return array_fill_keys($this->pdo->query('SELECT shop FROM connect_message_optouts')->fetchAll(PDO::FETCH_COLUMN), true);
        } catch (\PDOException) {
            return [];
        }
    }
}
