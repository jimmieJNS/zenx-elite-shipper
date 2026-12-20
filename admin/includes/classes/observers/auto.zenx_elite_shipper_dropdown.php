<?php
/**
 * zenX Elite Shipper product-edit integration.
 *
 * Adds the documented product-page inputs, at the bottom
 * of the product edit page, with no core edits:
 *
 *  1. Custom product field dropdown — shown when a custom field
 *     column is configured (Modules > zenX Elite Shipper, applicable
 *     products section). The chosen value assigns the product to
 *     every method linked to that value.
 *  2. Individual rate textfields — one per products-table column
 *     listed in the functionality language file
 *     ($zenx_elite_individual_rate_fields), for use as
 *     products_table_value[column] in a region's table of rates.
 *     None are shown until columns are listed there.
 *
 *  3. Always Free Shipping / Never Free Shipping checkboxes —
 *     stored in the shared product_is_always_free_shipping
 *     column (1 = always free, 3 = never free, 0 = neither),
 *     honoured by the module when Honour Always/Never Free
 *     Shipping Product Flags is on.
 *  4. Units Per Pallet — only when no product-fields plugin
 *     (zenX Product Fields / Numinix Product Fields) is
 *     providing that field; stored in products_pallet_qty,
 *     which the installer adds automatically when missing.
 *
 * No shipping-tag dropdown, auto-tag fields or fixed-rate
 * fields: those are not part of the method/region model.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class zcObserverZenxEliteShipperDropdown extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_PRODUCT_COLLECT_INFO_EXTRA_INPUTS',
            'NOTIFY_MODULES_UPDATE_PRODUCT_END',
        ]);
    }

    /** Does a products column exist? */
    private function columnExists(string $column): bool
    {
        global $db;
        static $cache = [];
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return false;
        }
        if (!isset($cache[$column])) {
            try {
                $row = $db->Execute(
                    "SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                    . $db->prepare_input(TABLE_PRODUCTS)
                    . "' AND COLUMN_NAME = '" . $db->prepare_input($column)
                    . "' LIMIT 1"
                );
                $cache[$column] = !$row->EOF;
            } catch (Throwable $e) {
                $cache[$column] = false;
            }
        }
        return $cache[$column];
    }

    /** Module setting value (constant), '' when not installed. */
    private function cfg(string $suffix): string
    {
        $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $suffix;
        return defined($key) ? trim((string)constant($key)) : '';
    }

    /** Functionality language file values (loaded once). */
    private function functionality(): array
    {
        static $loaded = null;
        if ($loaded !== null) {
            return $loaded;
        }
        $loaded = ['values' => [], 'rate_fields' => []];
        $file = dirname(__DIR__, 2) . '/languages/'
            . (defined('DEFAULT_LANGUAGE') ? DEFAULT_LANGUAGE : 'english')
            . '/zenx_elite_shipper_custom_product_field_functionality.php';
        if (is_readable($file)) {
            $zenx_elite_custom_field_values = null;
            $zenx_elite_individual_rate_fields = null;
            include $file;
            if (isset($zenx_elite_custom_field_values)
                && is_array($zenx_elite_custom_field_values)) {
                foreach ($zenx_elite_custom_field_values as $value => $title) {
                    if (is_array($title)) {
                        $value = (string)($title['value'] ?? '');
                        $title = (string)($title['title'] ?? $value);
                    }
                    if ((string)$value !== '') {
                        $loaded['values'][(string)$value] = (string)$title;
                    }
                }
            }
            if (isset($zenx_elite_individual_rate_fields)
                && is_array($zenx_elite_individual_rate_fields)) {
                foreach ($zenx_elite_individual_rate_fields
                        as $column => $title) {
                    if (is_array($title)) {
                        $column = (string)($title['value'] ?? '');
                        $title = (string)($title['title'] ?? $column);
                    }
                    if (preg_match('/^[A-Za-z0-9_]+$/', (string)$column)) {
                        $loaded['rate_fields'][(string)$column]
                            = (string)$title;
                    }
                }
            }
        }
        return $loaded;
    }

    /** Configured custom product field column ('' when none/invalid). */
    private function customFieldName(): string
    {
        $name = $this->cfg('CUSTOM_FIELD_NAME');
        if ($name === '' || !preg_match('/^[A-Za-z0-9_]+$/', $name)
            || !$this->columnExists($name)) {
            return '';
        }
        return $name;
    }

    /** Selectable custom-field values: predefined + in use. */
    private function customFieldValues(string $name): array
    {
        global $db;
        $values = $this->functionality()['values'];
        $raw = $this->cfg('CUSTOM_FIELD_VALUES');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $value => $title) {
                    if ((string)$value !== '' && is_scalar($title)) {
                        $values[(string)$value] = (string)$title;
                    }
                }
            }
        }
        try {
            $rows = $db->Execute("SELECT DISTINCT " . $name
                . " AS field_value FROM " . TABLE_PRODUCTS
                . " WHERE " . $name . " IS NOT NULL AND " . $name
                . " <> '' ORDER BY " . $name . " LIMIT 500");
            while (!$rows->EOF) {
                $value = (string)$rows->fields['field_value'];
                if (!isset($values[$value])) {
                    $values[$value] = $value;
                }
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $values;
    }

    private function renderCustomField(
        array &$extraProductInputs, int $productsId): void
    {
        $name = $this->customFieldName();
        if ($name === '') {
            return;
        }
        global $db;
        $current = '';
        if ($productsId > 0) {
            try {
                $row = $db->Execute("SELECT " . $name
                    . " AS field_value FROM " . TABLE_PRODUCTS
                    . " WHERE products_id = " . $productsId . " LIMIT 1");
                if (!$row->EOF) {
                    $current = trim((string)($row->fields['field_value'] ?? ''));
                }
            } catch (Throwable $e) {
            }
        }
        $values = $this->customFieldValues($name);
        if ($current !== '' && !isset($values[$current])) {
            $values[$current] = $current;
        }
        $options = [['id' => '', 'text' => '(none)']];
        foreach ($values as $value => $title) {
            $options[] = ['id' => $value, 'text' => $title];
        }
        $label = $this->cfg('CUSTOM_FIELD_LABEL');
        if ($label === ''
            && defined('TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL')) {
            $label = (string)TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL;
        }
        $extraProductInputs[] = [
            'label' => ['text' => ($label !== '' ? $label : $name) . ':',
                'field_name' => 'zenx_custom_field_value'],
            'input' => zen_draw_pull_down_menu(
                'zenx_custom_field_value', $options, $current,
                'class="form-control" id="zenx_custom_field_value"')
                . '<div class="help-block">Assigns this product to the '
                . 'zenX Elite Shipper methods linked to this value.</div>',
        ];
    }

    private function saveCustomField(int $productsId): void
    {
        $name = $this->customFieldName();
        if ($name === '' || !isset($_POST['zenx_custom_field_value'])
            || !is_scalar($_POST['zenx_custom_field_value'])) {
            return;
        }
        global $db;
        $value = trim((string)$_POST['zenx_custom_field_value']);
        if ($value !== ''
            && !isset($this->customFieldValues($name)[$value])) {
            return;
        }
        try {
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . $name
                . " = " . ($value === '' ? 'NULL'
                    : "'" . $db->prepare_input($value) . "'")
                . " WHERE products_id = " . $productsId);
        } catch (Throwable $e) {
        }
    }

    /** Individual rate columns that exist, column => label. */
    private function individualRateFields(): array
    {
        $fields = [];
        foreach ($this->functionality()['rate_fields'] as $column => $label) {
            if ($this->columnExists($column)) {
                $fields[$column] = $label !== '' ? $label : $column;
            }
        }
        // Columns named in the module setting are also honoured.
        $raw = $this->cfg('INDIVIDUAL_RATE_FIELDS');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $column => $label) {
                    if (preg_match('/^[A-Za-z0-9_]+$/', (string)$column)
                        && $this->columnExists((string)$column)
                        && !isset($fields[$column])) {
                        $fields[(string)$column] = is_scalar($label)
                            && (string)$label !== ''
                            ? (string)$label : (string)$column;
                    }
                }
            }
        }
        return $fields;
    }

    private function renderIndividualRateFields(
        array &$extraProductInputs, int $productsId): void
    {
        global $db;
        $fields = $this->individualRateFields();
        if ($fields === []) {
            return;
        }
        $values = [];
        if ($productsId > 0) {
            try {
                $row = $db->Execute("SELECT "
                    . implode(', ', array_keys($fields))
                    . " FROM " . TABLE_PRODUCTS
                    . " WHERE products_id = " . $productsId . " LIMIT 1");
                if (!$row->EOF) {
                    $values = $row->fields;
                }
            } catch (Throwable $e) {
            }
        }
        foreach ($fields as $column => $label) {
            $value = $values[$column] ?? '';
            $extraProductInputs[] = [
                'label' => ['text' => $label . ':',
                    'field_name' => $column],
                'input' => zen_draw_input_field($column,
                    $value === null ? '' : (string)$value,
                    'class="form-control"')
                    . '<div class="help-block">Individual shipping '
                    . 'rate, used when a region table of rates returns '
                    . 'products_table_value[' . $column . ']. '
                    . 'Blank = no individual rate.</div>',
            ];
        }
    }

    private function saveIndividualRateFields(int $productsId): void
    {
        global $db;
        $sets = [];
        foreach (array_keys($this->individualRateFields()) as $column) {
            if (!isset($_POST[$column]) || !is_scalar($_POST[$column])) {
                continue;
            }
            $raw = trim(str_replace(['$', ','], '', (string)$_POST[$column]));
            if ($raw === '') {
                $sets[] = $column . " = NULL";
            } elseif (is_numeric($raw) && (float)$raw >= 0) {
                $sets[] = $column . " = "
                    . number_format((float)$raw, 4, '.', '');
            }
            // Invalid/negative input leaves the saved value untouched.
        }
        if ($sets === []) {
            return;
        }
        try {
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET "
                . implode(', ', $sets)
                . " WHERE products_id = " . $productsId);
        } catch (Throwable $e) {
        }
    }

    /** Always/Never Free Shipping checkboxes (shared flag column). */
    private function renderFreeShippingFlags(
        array &$extraProductInputs, int $productsId): void
    {
        if (!$this->columnExists('product_is_always_free_shipping')) {
            return;
        }
        foreach ($extraProductInputs as $existing) {
            if ((string)($existing['label']['field_name'] ?? '')
                    === 'zenx_elite_free_shipping_flags') {
                return;
            }
        }
        global $db;
        $current = 0;
        if ($productsId > 0) {
            try {
                $row = $db->Execute(
                    "SELECT product_is_always_free_shipping FROM "
                    . TABLE_PRODUCTS . " WHERE products_id = "
                    . $productsId . " LIMIT 1");
                if (!$row->EOF) {
                    $current = (int)$row->fields[
                        'product_is_always_free_shipping'];
                }
            } catch (Throwable $e) {
            }
        }
        $extraProductInputs[] = [
            'label' => ['text' => 'Always Free Shipping:',
                'field_name' => 'zenx_elite_free_shipping_flags'],
            'input' => '<label class="checkbox-inline">'
                . zen_draw_checkbox_field(
                    'zenx_elite_always_free_shipping', '1',
                    $current === 1)
                . ' Always Free Shipping</label>'
                . zen_draw_hidden_field(
                    'zenx_elite_free_shipping_flags_present', '1')
                . '<div class="help-block">This product always '
                . 'ships free on a free-shipping method, whatever '
                . 'the cart total or its method assignment.</div>',
        ];
        $extraProductInputs[] = [
            'label' => ['text' => 'Never Free Shipping:',
                'field_name' => 'zenx_elite_never_free_shipping'],
            'input' => '<label class="checkbox-inline">'
                . zen_draw_checkbox_field(
                    'zenx_elite_never_free_shipping', '1',
                    $current === 3)
                . ' Never Free Shipping</label>'
                . '<div class="help-block">This product never '
                . 'ships free and never counts toward a '
                . 'free-shipping threshold; it quotes its carrier '
                . 'rate instead. Pickup/local $0 methods still '
                . 'apply. Ticking one box unticks the other on '
                . 'save (Never wins if both are ticked).</div>',
        ];
    }

    private function saveFreeShippingFlags(int $productsId): void
    {
        if (!isset($_POST['zenx_elite_free_shipping_flags_present'])
            || !$this->columnExists(
                'product_is_always_free_shipping')) {
            return;
        }
        $value = !empty($_POST['zenx_elite_never_free_shipping'])
            ? 3 : (!empty($_POST['zenx_elite_always_free_shipping'])
                ? 1 : 0);
        global $db;
        try {
            // Only the flag values this module owns (0/1/3) are
            // written; an untouched other value (e.g. core 2)
            // survives when neither box is ticked.
            $row = $db->Execute(
                "SELECT product_is_always_free_shipping FROM "
                . TABLE_PRODUCTS . " WHERE products_id = "
                . $productsId . " LIMIT 1");
            $current = $row->EOF ? 0 : (int)$row->fields[
                'product_is_always_free_shipping'];
            if ($value === 0 && !in_array($current, [0, 1, 3], true)) {
                return;
            }
            $db->Execute("UPDATE " . TABLE_PRODUCTS
                . " SET product_is_always_free_shipping = " . $value
                . " WHERE products_id = " . $productsId);
        } catch (Throwable $e) {
        }
    }

    /** Is a product-fields plugin already providing Units Per Pallet? */
    private function productFieldsPresent(array $extraProductInputs): bool
    {
        foreach ($extraProductInputs as $existing) {
            if ((string)($existing['label']['field_name'] ?? '')
                    === 'products_pallet_qty') {
                return true;
            }
        }
        if (defined('NUMINIX_PRODUCT_FIELDS_VERSION')
            || class_exists('ZenxProductFieldsManager', false)) {
            return true;
        }
        global $db;
        try {
            $table = (defined('DB_PREFIX') ? DB_PREFIX : '')
                . 'plugin_control';
            $row = $db->Execute(
                "SELECT unique_key FROM " . $table
                . " WHERE unique_key IN ('ZenxProductFields',"
                . " 'NuminixProductFields') AND status = 1 LIMIT 1");
            return !$row->EOF;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Units Per Pallet field (skipped when Product Fields has it). */
    private function renderUnitsPerPallet(
        array &$extraProductInputs, int $productsId): void
    {
        if (!$this->columnExists('products_pallet_qty')
            || $this->productFieldsPresent($extraProductInputs)) {
            return;
        }
        global $db;
        $current = '';
        if ($productsId > 0) {
            try {
                $row = $db->Execute(
                    "SELECT products_pallet_qty FROM " . TABLE_PRODUCTS
                    . " WHERE products_id = " . $productsId . " LIMIT 1");
                if (!$row->EOF) {
                    $v = (float)($row->fields['products_pallet_qty'] ?? 0);
                    $current = $v > 0
                        ? rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.')
                        : '';
                }
            } catch (Throwable $e) {
            }
        }
        $extraProductInputs[] = [
            'label' => ['text' => 'Units Per Pallet:',
                'field_name' => 'zenx_elite_units_per_pallet'],
            'input' => zen_draw_input_field(
                'zenx_elite_units_per_pallet', $current,
                'class="form-control"')
                . zen_draw_hidden_field(
                    'zenx_elite_units_per_pallet_present', '1')
                . '<div class="help-block">How many units of this '
                . 'product fit on one pallet. zenX Elite Shipper '
                . 'uses it for freight pallet counts. Blank or 0 = '
                . 'not set. (If you install zenX Product Fields or '
                . 'Numinix Product Fields, that plugin shows this '
                . 'same field instead.)</div>',
        ];
    }

    private function saveUnitsPerPallet(int $productsId): void
    {
        if (!isset($_POST['zenx_elite_units_per_pallet_present'])
            || !isset($_POST['zenx_elite_units_per_pallet'])
            || !is_scalar($_POST['zenx_elite_units_per_pallet'])
            || !$this->columnExists('products_pallet_qty')
            || $this->productFieldsPresent([])) {
            return;
        }
        $raw = trim(str_replace(',', '',
            (string)$_POST['zenx_elite_units_per_pallet']));
        if ($raw === '') {
            $value = '0.00';
        } elseif (is_numeric($raw) && (float)$raw >= 0) {
            $value = number_format((float)$raw, 2, '.', '');
        } else {
            return; // invalid input leaves saved value untouched
        }
        global $db;
        try {
            $db->Execute("UPDATE " . TABLE_PRODUCTS
                . " SET products_pallet_qty = " . $value
                . " WHERE products_id = " . $productsId);
        } catch (Throwable $e) {
        }
    }

    public function update(
        &$class, $eventID, $paramsArray = [], &$extraProductInputs = null)
    {
        if ($eventID === 'NOTIFY_ADMIN_PRODUCT_COLLECT_INFO_EXTRA_INPUTS') {
            static $rendered = false;
            if ($rendered || !is_array($extraProductInputs)) {
                return;
            }
            foreach ($extraProductInputs as $existing) {
                if ((string)($existing['label']['field_name'] ?? '')
                        === 'zenx_custom_field_value') {
                    return;
                }
            }
            $rendered = true;
            $productsId = isset($paramsArray->products_id)
                ? (int)$paramsArray->products_id : 0;
            $this->renderCustomField($extraProductInputs, $productsId);
            $this->renderFreeShippingFlags(
                $extraProductInputs, $productsId);
            $this->renderIndividualRateFields(
                $extraProductInputs, $productsId);
            $this->renderUnitsPerPallet(
                $extraProductInputs, $productsId);
            return;
        }
        if ($eventID === 'NOTIFY_MODULES_UPDATE_PRODUCT_END') {
            $productsId = (int)($paramsArray['products_id'] ?? 0);
            if ($productsId <= 0) {
                return;
            }
            $this->saveCustomField($productsId);
            $this->saveFreeShippingFlags($productsId);
            $this->saveIndividualRateFields($productsId);
            $this->saveUnitsPerPallet($productsId);
        }
    }
}
