-- =============================================================================
-- connect/migrations/0118_order_shipping_lines.sql
--
-- Kundenfall #12674 (Dezember 2026, Steuer-Kontrolle): Der Kunde bearbeitet Bestellungen
-- nachtraeglich, dabei entstehen mehrere Versandzeilen (eine entfernt, eine neue mit 3,09 EUR).
-- Connect las nur die ERSTE Versandzeile (shippingLines.edges.0) -- die Rechnung haette 3,09 EUR
-- Versand verschwiegen, die Steuer-Kontrolle hat sie gestoppt (88,85 EUR laut Shopify, 85,76 EUR
-- berechnet).
--
-- Neu: wiederholende Gruppe "shipping_lines" mit ALLEN Versandzeilen (bis 10):
--   shipping_line_title    Bezeichnung der Versandart
--   shipping_line_removed  Zeile durch Bestellbearbeitung entfernt (isRemoved)
--   shipping_line_price    AKTUELLER Preis nach Erstattungen und Rabatten (currentDiscountedPriceSet)
--   shipping_line_tax      Summe aller Steuerzeilen der Versandzeile (Pfad mit "*")
--   shipping_line_rate     Satz der ersten Steuerzeile
-- Die bisherigen Felder zur ersten Versandzeile bleiben unveraendert (Rueckfall).
--
-- Nur read_one (Rechnungen lesen die Bestellung per read_one). read_list bleibt unveraendert,
-- weil 100 Bestellungen x 10 Versandzeilen das GraphQL-Kostenlimit unnoetig belasten wuerden.
--
-- Wie 0117: per REPLACE auf dem Live-Stand (NICHT die ganze Abfrage ersetzen, siehe 0110/0106)
-- und idempotent. Reihenfolge ist egal: Code ohne Migration nutzt das alte Verhalten,
-- Migration ohne Code fuegt nur Felder hinzu, die der alte Code nicht kennt.
-- Hinweis: Der Installer trennt am Semikolon, deshalb steht in diesem Text keines.
-- =============================================================================

SET @shopify_order_object_id = (
    SELECT o.id FROM connect_objects o
    JOIN connect_connector_types t ON t.id = o.connector_type_id
    WHERE t.type_key = 'shopify' AND o.object_key = 'order'
);

-- Gruppe
INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'shipping_lines', 'Versandzeilen (alle)', 'array', 'node.shippingLines.edges', 1, NULL
FROM DUAL
WHERE @shopify_order_object_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_lines');

SET @shipping_lines_field_id = (SELECT id FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_lines');

-- Kind-Felder (Pfade relativ zum einzelnen Listen-Element, wie bei line_items)
INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'shipping_line_title', 'Versandart (Bezeichnung)', 'string', 'node.title', 0, @shipping_lines_field_id
FROM DUAL
WHERE @shipping_lines_field_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_line_title');

INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'shipping_line_removed', 'Versandzeile entfernt (Bestellbearbeitung)', 'bool', 'node.isRemoved', 0, @shipping_lines_field_id
FROM DUAL
WHERE @shipping_lines_field_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_line_removed');

INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'shipping_line_price', 'Versandzeile aktueller Preis (nach Erstattung und Rabatt)', 'number', 'node.currentDiscountedPriceSet.shopMoney.amount', 0, @shipping_lines_field_id
FROM DUAL
WHERE @shipping_lines_field_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_line_price');

INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'shipping_line_tax', 'Versandzeile Steuerbetrag (Summe aller Steuerzeilen)', 'number', 'node.taxLines.*.priceSet.shopMoney.amount', 0, @shipping_lines_field_id
FROM DUAL
WHERE @shipping_lines_field_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_line_tax');

INSERT INTO connect_object_fields (object_id, field_key, label, data_type, field_path, is_repeating_group, parent_field_id)
SELECT @shopify_order_object_id, 'shipping_line_rate', 'Versandzeile Steuersatz (erste Steuerzeile)', 'number', 'node.taxLines.0.rate', 0, @shipping_lines_field_id
FROM DUAL
WHERE @shipping_lines_field_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM connect_object_fields WHERE object_id = @shopify_order_object_id AND field_key = 'shipping_line_rate');

-- read_one: alle Versandzeilen (bis 10) mit Titel, Entfernt-Kennzeichen und aktuellem Preis
UPDATE connect_object_operations op
JOIN connect_objects o ON o.id = op.object_id
JOIN connect_connector_types t ON t.id = o.connector_type_id
SET op.body_template = REPLACE(op.body_template,
        'shippingLines(first: 1) { edges { node { originalPriceSet',
        'shippingLines(first: 10) { edges { node { title isRemoved currentDiscountedPriceSet { shopMoney { amount } } originalPriceSet')
WHERE t.type_key = 'shopify'
  AND o.object_key = 'order'
  AND op.operation_type = 'read_one'
  AND op.body_template LIKE '%shippingLines(first: 1) { edges { node { originalPriceSet%'
  AND op.body_template NOT LIKE '%isRemoved%';
