<?php

declare(strict_types=1);

namespace Connect\Sync;

use Connect\Connector\ConnectorFactory;
use Connect\Connector\FieldDefinition;
use Connect\Connector\Generic\GenericHttpConnector;
use PDO;

/**
 * Stammdaten-Abgleich bereits zugeordneter Produkte: SKU, Barcode und Titel von einer Seite auf die andere
 * schreiben (Shopify -> Kassensystem oder Kassensystem -> Shopify), einzeln oder als Sammelaktion.
 * Das Gegenstueck zu Preisen (PriceWriter) und Bestand (StockSyncRunner) -- im alten oView der Menuepunkt
 * "Produkte" ("alles ausser dem Vergleichswert").
 *
 * Sicherheitsregeln (Produktion schreibt in echte Shops und Kassen):
 *   - Der shop-weit gewaehlte Vergleichswert wird NIE geaendert (er haelt das Paar zusammen).
 *   - Ein leerer Quellwert ueberschreibt nie einen vorhandenen Zielwert.
 *   - Das Limit der Zielseite (connect_object_fields.max_length) wird vor dem Schreiben geprueft.
 *   - Titel nur bei Produkten mit einer Variante (siehe ProductComparisonService, Flag title_diff).
 *   - Datengrundlage ist der Zwischenspeicher; nach jedem Schreiben wird er sofort nachgezogen, damit
 *     die Zeile aus der Abweichungsliste verschwindet. Jeder Schreibvorgang landet im Aktivitaets-Protokoll
 *     (Operation "update_fields").
 *
 * Schreiben:
 *   Shopify      SKU/Barcode: productVariantsBulkUpdate (inventoryItem.sku, barcode); Titel: productUpdate
 *   Zielsystem   Operation "update_fields" am Artikel-Object (Connector Builder). Gibt es sie nicht, wird
 *                "update_price" mitbenutzt, aber nur wenn das ein schlichter JSON-Schreibzugriff ist (z.B.
 *                helloCash PUT articles/{{id}}). Body = Kennung + je Rolle der Feldname aus field_path
 *                (letztes Segment, z.B. ean_code).
 */
final class ProductFieldSync
{
    public const ROLES = ['title' => 'Titel', 'sku' => 'SKU', 'barcode' => 'Barcode'];
    public const DIRECTIONS = ['shopify_to_target', 'target_to_shopify'];

    /** Zeilen je Durchgang (Webserver-Zeitlimit; die Seite ruft so lange erneut auf, bis nichts mehr uebrig ist). */
    public const BATCH_SIZE = 10;

    private const VARIANT_MUTATION = <<<'GRAPHQL'
mutation ($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  result: productVariantsBulkUpdate(productId: $productId, variants: $variants) {
    productVariants { id sku barcode }
    userErrors { field message }
  }
}
GRAPHQL;

    private const PRODUCT_MUTATION = <<<'GRAPHQL'
mutation ($product: ProductUpdateInput!) {
  result: productUpdate(product: $product) {
    product { id title }
    userErrors { field message }
  }
}
GRAPHQL;

    public function __construct(private readonly PDO $pdo, private readonly ConnectorFactory $factory)
    {
    }

    /**
     * Was geht fuer diesen Shop? Fuer die Anzeige (Felder, Richtungen) auf der Produkte-Seite.
     *
     * @return array{available: bool, message: ?string, target_operation: ?string, roles: array<string, array{label: string, target_writable: bool}>}
     */
    public function capabilities(string $shop): array
    {
        try {
            $context = ProductMatchContext::resolve($this->pdo, $this->factory, $shop);
        } catch (ProductMatchUnresolvedException $e) {
            return ['available' => false, 'message' => $e->getMessage(), 'target_operation' => null, 'roles' => []];
        }

        $operation = self::targetOperation($context);
        $roles = [];
        foreach (self::ROLES as $role => $label) {
            if ($role === $context->comparisonKey) {
                continue; // Vergleichswert wird nie geaendert
            }
            if (ProductMatchContext::fieldWithComparisonRole($context->shopifyObject, $role) === null
                || ProductMatchContext::fieldWithComparisonRole($context->targetObject, $role) === null) {
                continue;
            }
            $roles[$role] = ['label' => $label, 'target_writable' => $operation !== null];
        }

        return ['available' => $roles !== [], 'message' => $roles === [] ? 'Im Connector Builder sind SKU, Barcode und Titel noch nicht auf beiden Seiten markiert (oder nur der Vergleichswert).' : null, 'target_operation' => $operation, 'roles' => $roles];
    }

    /**
     * Operation, mit der Stammdaten ins Zielsystem geschrieben werden koennen (null = nicht moeglich).
     */
    public static function targetOperation(ProductMatchContext $context): ?string
    {
        $connector = $context->targetConnector;
        if (!$connector instanceof GenericHttpConnector) {
            return null;
        }
        $objectKey = $context->targetObject->key;
        if ($connector->hasOperation($objectKey, 'update_fields')) {
            return 'update_fields';
        }
        if ($connector->hasPlainJsonOperation($objectKey, 'update_price')) {
            return 'update_price';
        }

        return null;
    }

    /**
     * Einen Durchgang abgleichen.
     *
     * @param list<string>       $roles       title|sku|barcode
     * @param ?list<string>      $matchValues nur diese Vergleichswerte (Auswahl); null = alle mit Abweichung
     * @param list<string>       $skip        schon versuchte Vergleichswerte (Fehlschlag nicht endlos wiederholen)
     * @return array{error: ?string, results: list<array{match: string, label: string, success: bool, message: string}>, remaining: int}
     */
    public function run(string $shop, string $direction, array $roles, ?array $matchValues, array $skip, int $limit = self::BATCH_SIZE): array
    {
        $fail = static fn (string $message): array => ['error' => $message, 'results' => [], 'remaining' => 0];

        if (!in_array($direction, self::DIRECTIONS, true)) {
            return $fail('Ungültige Richtung.');
        }
        try {
            $context = ProductMatchContext::resolve($this->pdo, $this->factory, $shop);
        } catch (ProductMatchUnresolvedException $e) {
            return $fail($e->getMessage());
        }

        $roles = array_values(array_filter(
            array_unique($roles),
            static fn (string $role): bool => isset(self::ROLES[$role]) && $role !== $context->comparisonKey
        ));
        if ($roles === []) {
            return $fail('Keine Felder gewählt. Der Vergleichswert „' . $context->comparisonKey . '“ wird nie geändert.');
        }

        $targetOperation = self::targetOperation($context);
        if ($direction === 'shopify_to_target' && $targetOperation === null) {
            return $fail('Ins Kassensystem kann Connect Stammdaten noch nicht schreiben: Im Connector Builder fehlt am Artikel die Operation „Stammdaten aktualisieren“ (update_fields).');
        }

        $report = (new ProductComparisonService($this->pdo, $this->factory))->buildReport($shop);
        if ($report['status'] !== 'success') {
            return $fail($report['message'] ?? 'Vergleich nicht möglich.');
        }

        $wanted = $matchValues !== null ? array_flip(array_map('strval', $matchValues)) : null;
        $skipSet = array_flip(array_map('strval', $skip));

        // Zeilen mit etwas zu uebertragen (Abweichung UND Quellwert vorhanden)
        $pending = [];
        foreach ($report['rows'] as $row) {
            $matchValue = (string) ($row['match_value'] ?? '');
            if ($matchValue === '' || isset($skipSet[$matchValue]) || ($wanted !== null && !isset($wanted[$matchValue]))) {
                continue;
            }
            if (!in_array($row['status'], ['in_sync', 'diff', 'unknown'], true) || $row['shopify_id'] === null || $row['target_id'] === null) {
                continue;
            }
            $changes = [];
            foreach ($roles as $role) {
                if (!in_array($role . '_diff', $row['flags'], true)) {
                    continue;
                }
                $shopifyValue = $role === 'title' ? self::trimmedOrNull($row['shopify_title']) : $row['shopify_' . $role];
                $targetValue = $role === 'title' ? self::trimmedOrNull($row['target_label']) : $row['target_' . $role];
                // Kassenartikelname endet oft auf den Variantentitel ("Produkt Default Title"): fuer Shopify abschneiden
                $variantSuffix = self::trimmedOrNull($row['variant_title'] ?? null);
                if ($role === 'title' && $targetValue !== null && $variantSuffix !== null && str_ends_with($targetValue, ' ' . $variantSuffix)) {
                    $targetValue = trim(substr($targetValue, 0, -strlen(' ' . $variantSuffix)));
                }
                $source = $direction === 'shopify_to_target' ? $shopifyValue : $targetValue;
                if ($source !== null) { // leerer Quellwert ueberschreibt nie
                    $changes[$role] = $source;
                }
            }
            if ($changes !== []) {
                $pending[] = [$row, $changes];
            }
        }

        $batch = array_slice($pending, 0, max(1, $limit));
        $results = [];
        foreach ($batch as [$row, $changes]) {
            [$success, $message] = $direction === 'shopify_to_target'
                ? $this->writeToTarget($shop, $context, (string) $targetOperation, $row, $changes)
                : $this->writeToShopify($shop, $context, $row, $changes);
            $results[] = [
                'match' => (string) $row['match_value'],
                'label' => (string) ($row['label'] ?? $row['match_value']),
                'success' => $success,
                'message' => $message,
            ];
        }

        return ['error' => null, 'results' => $results, 'remaining' => count($pending) - count($batch)];
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $changes role => neuer Wert
     * @return array{0: bool, 1: string}
     */
    private function writeToTarget(string $shop, ProductMatchContext $context, string $operation, array $row, array $changes): array
    {
        $externalId = (string) $row['target_id'];
        $payloadKey = ObjectCache::requireIdentifierField($context->targetObject)->key;
        $payload = [$payloadKey => $externalId, 'id' => $externalId];
        $cacheUpdate = [];
        $labels = [];
        $errors = [];

        foreach ($changes as $role => $value) {
            $field = ProductMatchContext::fieldWithComparisonRole($context->targetObject, $role);
            if ($field === null) {
                $errors[] = self::ROLES[$role] . ': Feld im Zielsystem nicht markiert';
                continue;
            }
            $tooLong = self::lengthError($field, $value, self::ROLES[$role]);
            if ($tooLong !== null) {
                $errors[] = $tooLong;
                continue;
            }
            $payload[self::bodyKey($field)] = $value;
            $cacheUpdate[$field->key] = $value;
            $labels[] = self::ROLES[$role];
        }
        if ($labels === []) {
            return [false, implode('; ', $errors)];
        }

        $result = $context->targetConnector->write($context->targetObject->key, $operation, $payload);
        $summary = implode(', ', $labels);
        if (!$result->success) {
            ActivityLog::log($this->pdo, $shop, null, $context->targetObject->key, 'update_fields', false, "{$summary} nicht übertragen: " . $result->message, $externalId, $result->requestBody, $result->responseBody);

            return [false, mb_substr($result->message, 0, 300)];
        }
        ActivityLog::log($this->pdo, $shop, null, $context->targetObject->key, 'update_fields', true, "{$summary} aus Shopify übertragen.", $externalId, $result->requestBody, $result->responseBody);
        (new ObjectCache($this->pdo))->updateCachedFields($context->targetConnectionId, $context->targetObject->key, $externalId, $cacheUpdate);

        return $errors === [] ? [true, "{$summary} übertragen."] : [false, "{$summary} übertragen, aber: " . implode('; ', $errors)];
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $changes role => neuer Wert
     * @return array{0: bool, 1: string}
     */
    private function writeToShopify(string $shop, ProductMatchContext $context, array $row, array $changes): array
    {
        $connector = $context->shopifyConnector;
        if (!$connector instanceof GenericHttpConnector) {
            return [false, 'Shopify-Connector unbekannt'];
        }
        $variantId = (string) $row['shopify_id'];
        $productId = (string) ($row['shopify_product_id'] ?? '');
        if ($productId === '') {
            return [false, 'Produkt-ID fehlt im Zwischenspeicher (Shopify-Produkte neu abrufen).'];
        }

        $cache = new ObjectCache($this->pdo);
        $objectKey = $context->shopifyObject->key;
        $done = [];
        $errors = [];

        // --- SKU / Barcode: eine Variante, ein Aufruf -------------------------------------------
        $variant = ['id' => $variantId];
        $variantCache = [];
        $variantLabels = [];
        foreach (['sku', 'barcode'] as $role) {
            if (!isset($changes[$role])) {
                continue;
            }
            $field = ProductMatchContext::fieldWithComparisonRole($context->shopifyObject, $role);
            if ($field === null) {
                $errors[] = self::ROLES[$role] . ': Feld in Shopify nicht markiert';
                continue;
            }
            $tooLong = self::lengthError($field, $changes[$role], self::ROLES[$role]);
            if ($tooLong !== null) {
                $errors[] = $tooLong;
                continue;
            }
            if ($role === 'sku') {
                $variant['inventoryItem'] = ['sku' => $changes[$role]];
            } else {
                $variant['barcode'] = $changes[$role];
            }
            $variantCache[$field->key] = $changes[$role];
            $variantLabels[] = self::ROLES[$role];
        }
        if ($variantLabels !== []) {
            $error = $this->shopifyMutation($shop, $connector, $objectKey, self::VARIANT_MUTATION, ['productId' => $productId, 'variants' => [$variant]], $variantId, implode(', ', $variantLabels));
            if ($error === null) {
                $cache->updateCachedFields($context->shopifyConnectionId, $objectKey, $variantId, $variantCache);
                $done = array_merge($done, $variantLabels);
            } else {
                $errors[] = $error;
            }
        }

        // --- Titel: gehoert zum Produkt (nur bei einer Variante vorgeschlagen) -------------------
        if (isset($changes['title'])) {
            $field = ProductMatchContext::fieldWithComparisonRole($context->shopifyObject, 'title');
            if ($field === null) {
                $errors[] = 'Titel: Feld in Shopify nicht markiert';
            } elseif (($tooLong = self::lengthError($field, $changes['title'], 'Titel')) !== null) {
                $errors[] = $tooLong;
            } elseif (!empty($row['multi_variant'])) {
                $errors[] = 'Titel: Produkt hat mehrere Varianten, wird nicht überschrieben';
            } else {
                $error = $this->shopifyMutation($shop, $connector, $objectKey, self::PRODUCT_MUTATION, ['product' => ['id' => $productId, 'title' => $changes['title']]], $productId, 'Titel');
                if ($error === null) {
                    $cache->updateCachedFields($context->shopifyConnectionId, $objectKey, $variantId, [$field->key => $changes['title']]);
                    $done[] = 'Titel';
                } else {
                    $errors[] = $error;
                }
            }
        }

        if ($errors === []) {
            return [true, implode(', ', $done) . ' übertragen.'];
        }

        return [false, ($done !== [] ? implode(', ', $done) . ' übertragen, aber: ' : '') . implode('; ', $errors)];
    }

    /**
     * Eine Shopify-Mutation ausfuehren (mit Wiederholung bei Drosselung), Ergebnis ins Aktivitaets-Protokoll.
     *
     * @param array<string, mixed> $variables
     * @return ?string Fehlertext, null = geschrieben
     */
    private function shopifyMutation(string $shop, GenericHttpConnector $connector, string $objectKey, string $mutation, array $variables, string $externalId, string $summary): ?string
    {
        $requestJson = json_encode($variables, JSON_UNESCAPED_UNICODE) ?: null;
        try {
            $response = self::withThrottleRetry(static fn (): array => $connector->graphQlQuery($mutation, $variables));
        } catch (\Throwable $e) {
            ActivityLog::log($this->pdo, $shop, 'shopify', $objectKey, 'update_fields', false, "{$summary} nicht übertragen: " . $e->getMessage(), $externalId, $requestJson, null);

            return $summary . ': ' . mb_substr($e->getMessage(), 0, 300);
        }
        $responseJson = json_encode($response, JSON_UNESCAPED_UNICODE) ?: null;

        $userErrors = $response['data']['result']['userErrors'] ?? [];
        if (is_array($userErrors) && $userErrors !== []) {
            $message = implode('; ', array_map(static fn ($e): string => (string) ($e['message'] ?? 'Fehler'), $userErrors));
            ActivityLog::log($this->pdo, $shop, 'shopify', $objectKey, 'update_fields', false, "{$summary} nicht übertragen: {$message}", $externalId, $requestJson, $responseJson);

            return $summary . ': ' . mb_substr($message, 0, 300);
        }
        // Ohne "result" (z.B. unbekanntes Feld, Rechtefehler) gilt es nicht als geschrieben
        if (!isset($response['data']['result']) || !is_array($response['data']['result'])) {
            ActivityLog::log($this->pdo, $shop, 'shopify', $objectKey, 'update_fields', false, "{$summary} nicht übertragen: unerwartete Antwort von Shopify.", $externalId, $requestJson, $responseJson);

            return $summary . ': unerwartete Antwort von Shopify';
        }
        ActivityLog::log($this->pdo, $shop, 'shopify', $objectKey, 'update_fields', true, "{$summary} aus dem Kassensystem übertragen.", $externalId, $requestJson, $responseJson);

        return null;
    }

    /** Feldname im Schreib-Body: letztes Segment des field_path (wie PriceWriter::writeTarget). */
    private static function bodyKey(FieldDefinition $field): string
    {
        $path = (string) ($field->path ?? '');
        $bodyKey = $path !== '' ? (string) substr($path, (int) strrpos('.' . $path, '.')) : $field->key;

        return ltrim($bodyKey, '.');
    }

    private static function lengthError(FieldDefinition $field, string $value, string $label): ?string
    {
        if ($field->maxLength !== null && mb_strlen($value) > $field->maxLength) {
            return "{$label}: Wert hat " . mb_strlen($value) . " Zeichen, erlaubt sind {$field->maxLength}";
        }

        return null;
    }

    private static function trimmedOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Shopify drosselt GraphQL ("Throttled") -- kurz warten und erneut versuchen.
     *
     * @param callable(): array<string, mixed> $call
     * @return array<string, mixed>
     */
    private static function withThrottleRetry(callable $call): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $call();
            } catch (\RuntimeException $e) {
                if ($attempt < 5 && stripos($e->getMessage(), 'throttl') !== false) {
                    sleep(2 * $attempt);
                    continue;
                }
                throw $e;
            }
            $code = $response['errors'][0]['extensions']['code'] ?? null;
            if ($code === 'THROTTLED' && $attempt < 5) {
                sleep(2 * $attempt);
                continue;
            }

            return $response;
        }
    }
}
