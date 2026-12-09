-- =============================================================================
-- connect/migrations/0117_order_tax_total_and_line_pagination.sql
--
-- Drei Folgen aus den Kundenfaellen #12238, #12144, #12292 (Steuer-Kontrolle):
--
--  1. Neues Feld "line_tax_total" (Position): SUMME aller Steuerzeilen der Bestellposition
--     (Pfad mit "*", siehe GenericHttpConnector::extractByPath). "line_tax_amount" liest nur die
--     erste Zeile; nach "Bestellung bearbeiten" (Menge erhoeht) legt Shopify eine zweite Zeile an.
--     "line_tax_amount" bleibt unveraendert (Rueckfall, wenn das neue Feld fehlt).
--  2. read_one der Bestellung: Positionen blaettern. lineItems bekommt "after: $lineCursor" und
--     pageInfo; die read_one-Operation bekommt static_params "_nested_pages", der Connector laedt
--     weitere Seiten nach (bisher nur die ersten 50 Positionen, #12144).
--  3. Neues Feld "line_items_has_more" (lineItems.pageInfo.hasNextPage) auch in read_list, damit
--     eine unvollstaendige Positionsliste erkannt wird (OrderPreparer bricht dann ab).
--
-- Wie 0051/0114: per REPLACE auf dem Live-Stand, NICHT die ganze Abfrage ersetzen (siehe 0110/0106),
-- und idempotent (ohne Wirkung, wenn schon angewandt oder von Hand veraendert).
-- Reihenfolge ist egal: Code ohne Migration nutzt das alte Verhalten, Migration ohne Code aendert
-- nur Felder, die der alte Code nicht kennt.
-- =============================================================================

SET @shopify_order_object_id = (
    SELECT o.id FROM connect_objects o
    JOIN connect_connector_types t ON t.id = o.connector_type_id
    WHERE t.type_key = 'shopify' AND o.object_key = 'order'
);

SET @shopify_line_items_field_id = (SELECT id FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'line_items');

-- 1. Feld: Summe aller Steuerzeilen der Position
INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'line_tax_total', 'Steuerbetrag Summe aller Steuerzeilen', 'number', 'node.taxLines.*.priceSet.shopMoney.amount', 0, @shopify_line_items_field_id
FROM DUAL
WHERE @shopify_order_object_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'line_tax_total');

-- 3. Feld: Positionsliste unvollstaendig?
INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'line_items_has_more', 'Weitere Positionen vorhanden (Positionsliste unvollstaendig)', 'bool', 'node.lineItems.pageInfo.hasNextPage', 0, NULL
FROM DUAL
WHERE @shopify_order_object_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'line_items_has_more');

-- read_list: pageInfo an lineItems (nur dieser Teil der Abfrage wird ersetzt)
UPDATE connect_object_operations op
JOIN connect_objects o ON o.id = op.object_id
JOIN connect_connector_types t ON t.id = o.connector_type_id
SET op.body_template = REPLACE(op.body_template, 'variant { barcode } } }', 'variant { barcode } } } pageInfo { hasNextPage endCursor }')
WHERE t.type_key = 'shopify'
  AND o.object_key = 'order'
  AND op.operation_type = 'read_list'
  AND op.body_template LIKE '%variant { barcode } } } }%'
  AND op.body_template NOT LIKE '%variant { barcode } } } pageInfo%';

-- read_one: Variable $lineCursor, "after:" und pageInfo an lineItems
UPDATE connect_object_operations op
JOIN connect_objects o ON o.id = op.object_id
JOIN connect_connector_types t ON t.id = o.connector_type_id
SET op.body_template = REPLACE(REPLACE(REPLACE(op.body_template,
        'query($id: ID!)', 'query($id: ID!, $lineCursor: String)'),
        'lineItems(first: 50)', 'lineItems(first: 50, after: $lineCursor)'),
        'variant { barcode } } }', 'variant { barcode } } } pageInfo { hasNextPage endCursor }')
WHERE t.type_key = 'shopify'
  AND o.object_key = 'order'
  AND op.operation_type = 'read_one'
  AND op.body_template LIKE '%query($id: ID!) {%'
  AND op.body_template LIKE '%lineItems(first: 50)%'
  AND op.body_template NOT LIKE '%lineCursor%';

-- read_one: Blaettern der Positionen im Connector einschalten
UPDATE connect_object_operations op
JOIN connect_objects o ON o.id = op.object_id
JOIN connect_connector_types t ON t.id = o.connector_type_id
SET op.static_params = '{"_nested_pages":{"connection":"node.lineItems","cursor_variable":"lineCursor","max_pages":10}}'
WHERE t.type_key = 'shopify'
  AND o.object_key = 'order'
  AND op.operation_type = 'read_one'
  AND op.body_template LIKE '%$lineCursor%'
  AND (op.static_params IS NULL OR op.static_params = '' OR op.static_params = '[]' OR op.static_params = '{}');
