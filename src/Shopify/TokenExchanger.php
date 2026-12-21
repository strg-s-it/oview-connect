<?php

declare(strict_types=1);

namespace Connect\Shopify;

use Connect\Http\HttpClient;
use Connect\Security\Crypto;
use PDO;

/**
 * Tauscht den unbefristeten Offline-Token einer Shopify-Connection EINMALIG gegen ein
 * ablaufendes Tokenpaar (access_token + refresh_token), serverseitig, ohne Zutun des Haendlers.
 * Doku: https://shopify.dev/docs/apps/build/authentication-authorization/migrate-to-expiring-offline-access-tokens
 *
 * WICHTIG:
 *  - Der alte Token ist nach dem Tausch SOFORT und endgueltig ungueltig (auch der Token-Eintrag
 *    in oview_stores der alten Welt). Die alte Welt muss ihren Token daher von Connect holen
 *    (public/internal/get_token.php), BEVOR hier getauscht wird.
 *  - Nach dem Tausch haelt Connect das Tokenpaar allein; erneuert wird es von TokenRefresher.
 *  - Eine Connection mit refresh_token gilt als "schon getauscht" und wird nicht nochmals getauscht.
 *  - Antwort verloren (Netzwerk, DB-Fehler nach dem Aufruf)? Die Zugangsdaten bleiben dann
 *    unveraendert (Rollback), derselbe Tausch kann laut Shopify 7 Tage lang wiederholt werden und
 *    liefert dasselbe Paar.
 *
 * Sperre wie bei TokenRefresher: SELECT ... FOR UPDATE auf die Connection-Zeile (kein GET_LOCK, MariaDB 5.5).
 */
final class TokenExchanger
{
    public const RESULT_EXCHANGED = 'exchanged';
    public const RESULT_ALREADY = 'already';

    public function __construct(
        private readonly HttpClient $httpClient,
        private readonly string $clientId,
        private readonly string $clientSecret
    ) {
    }

    public static function fromConfig(\Connect\Config $config): self
    {
        return new self(
            new HttpClient(),
            $config->optional('CONNECT_SHOPIFY_API_KEY'),
            $config->optional('CONNECT_SHOPIFY_API_SECRET')
        );
    }

    /**
     * @return string RESULT_EXCHANGED | RESULT_ALREADY
     * @throws \RuntimeException bei jedem Fehler -- Zugangsdaten der Connection bleiben dann unveraendert
     */
    public function exchange(PDO $pdo, Crypto $crypto, int $connectionId): string
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new \RuntimeException('CONNECT_SHOPIFY_API_KEY/CONNECT_SHOPIFY_API_SECRET fehlen in der .env.');
        }

        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare('SELECT credentials, config FROM connect_connections WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $connectionId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new \RuntimeException("Connection {$connectionId} nicht gefunden.");
            }
            $credentials = $crypto->decryptArray((string) $row['credentials']);

            if (!empty($credentials['refresh_token'])) {
                if ($ownTransaction) {
                    $pdo->commit();
                }

                return self::RESULT_ALREADY;
            }

            $oldToken = (string) ($credentials['header_value'] ?? '');
            if ($oldToken === '') {
                throw new \RuntimeException("Connection {$connectionId}: kein Access-Token gespeichert.");
            }

            // Das App-Secret geht nur an eine echte <shop>.myshopify.com-Adresse (wie bei TokenRefresher)
            $host = parse_url((string) ($credentials['base_url'] ?? ''), PHP_URL_HOST);
            if (!is_string($host) || preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/i', $host) !== 1) {
                throw new \RuntimeException("Connection {$connectionId}: Token-Tausch nur fuer *.myshopify.com erlaubt.");
            }

            $response = $this->httpClient->request(
                'POST',
                "https://{$host}/admin/oauth/access_token",
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                http_build_query([
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
                    'subject_token' => $oldToken,
                    'subject_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
                    'requested_token_type' => 'urn:shopify:params:oauth:token-type:offline-access-token',
                    'expiring' => '1',
                ])
            );

            if (!$response->isSuccess()) {
                throw new \RuntimeException("Token-Tausch fuer Connection {$connectionId} fehlgeschlagen: HTTP {$response->statusCode} - " . mb_substr($response->body, 0, 300));
            }
            $decoded = json_decode($response->body, true);
            if (!is_array($decoded) || empty($decoded['access_token']) || empty($decoded['refresh_token']) || !isset($decoded['expires_in'])) {
                // Antwort ohne Paar: nichts speichern. Der alte Token ist moeglicherweise schon tot,
                // der Tausch ist aber 7 Tage lang wiederholbar.
                throw new \RuntimeException("Token-Tausch fuer Connection {$connectionId}: Antwort ohne access_token/refresh_token/expires_in.");
            }

            $credentials['header_value'] = (string) $decoded['access_token'];
            $credentials['refresh_token'] = (string) $decoded['refresh_token'];
            $credentials['expires_at'] = date('c', time() + (int) $decoded['expires_in']);
            if (isset($decoded['refresh_token_expires_in'])) {
                $credentials['refresh_token_expires_at'] = date('c', time() + (int) $decoded['refresh_token_expires_in']);
            }

            $config = json_decode((string) ($row['config'] ?? ''), true);
            $config = is_array($config) ? $config : [];
            unset($config['token_refresh']);
            $config['token_exchanged_at'] = date('Y-m-d H:i:s');

            $pdo->prepare('UPDATE connect_connections SET credentials = :credentials, config = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
                ->execute([
                    'credentials' => $crypto->encryptArray($credentials),
                    'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
                    'id' => $connectionId,
                ]);
            if ($ownTransaction) {
                $pdo->commit();
            }

            return self::RESULT_EXCHANGED;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                try {
                    $pdo->rollBack(); // schon beendet (z.B. nach commit-Fehler)? Dann wirft das, ist aber egal
                } catch (\Throwable) {
                }
            }

            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Wandelt eine Token-Antwort von Shopify (oder der alten Welt) in Connect-Credentials um.
     * Genutzt bei Neuinstallation: generate_token.php der alten Welt reicht das frische Paar durch.
     *
     * @param array<string, mixed> $pair access_token, refresh_token, expires_in, refresh_token_expires_in
     * @param array<string, mixed> $base bestehende Credentials (base_url/header_name bleiben erhalten)
     * @return array<string, mixed>
     */
    public static function credentialsFromPair(array $pair, array $base): array
    {
        $base['header_value'] = (string) $pair['access_token'];
        $base['refresh_token'] = (string) $pair['refresh_token'];
        $base['expires_at'] = date('c', time() + (int) ($pair['expires_in'] ?? 3600));
        unset($base['refresh_token_expires_at']);
        if (isset($pair['refresh_token_expires_in'])) {
            $base['refresh_token_expires_at'] = date('c', time() + (int) $pair['refresh_token_expires_in']);
        }

        return $base;
    }
}
