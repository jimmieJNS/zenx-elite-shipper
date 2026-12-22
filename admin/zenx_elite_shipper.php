<?php
/**
 * Modules > zenX Elite Shipper — Method Management and method
 * configuration utility.
 *
 * Layout/flow mirror the classic method-and-region configuration
 * utility: Method Management opens first (numbered method list,
 * Edit per method, Insert at the top and bottom of every page, and a
 * "Show Method Summary & Other Controls" expander per method for
 * insert / copy / delete). Editing a method is one long page —
 * titles, applicable categories/manufacturers/products, region
 * panels (with per-region carrier calculator configuration),
 * availability scheduling, shipping scheduling — saved with the
 * Save button at the bottom.
 *
 * Box Manager is a tab inside this page (screen=boxes,
 * with Method
 * Management / Box Manager tabs at the top): loose items pack
 * into the smallest active box that fits, own-box products
 * ship alone. There are deliberately no vendor
 * origins, pickup addresses, a zenX insurance module, processing days or
 * auto-tag tools here: carrier calculators
 * (UPS, USPS, FedEx, Freight) are configured per region, with a
 * source country/postcode per calculator, and invoked from a
 * region's table of rates by their rate flag (ups / usps / fedex /
 * freight). Module-level settings (enable, sort order, server-time
 * compensation, debugging output, carrier account credentials)
 * live on the standard Modules > Shipping edit screen.
 *
 * Clean-room implementation: layout, labels and field order follow
 * the documented behaviour of the reference utility; no third-party
 * code, assets or prose are reproduced.
 *
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
global $db, $messageStack;

/* ----------------------------------------------------------------
 * Small helpers
 * -------------------------------------------------------------- */

/** Decode entity-encoded POST values (admin sanitizer) repeatedly. */
function zenx_elite_decode($s)
{
    $s = is_scalar($s) ? (string)$s : '';
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        if ($decoded === $s) {
            break;
        }
        $s = $decoded;
    }
    return $s;
}
function zenx_elite_e($s)
{
    return htmlspecialchars(zenx_elite_decode($s), ENT_QUOTES, 'UTF-8');
}
function zenx_elite_esc($value)
{
    global $db;
    return $db->prepare_input(is_scalar($value) ? (string)$value : '');
}
function zenx_elite_clean($v, $max = 191)
{
    return substr(trim(preg_replace('/\s+/', ' ', zenx_elite_decode($v))), 0, $max);
}
function zenx_elite_post($key, $default = '')
{
    $value = $_POST[$key] ?? null;
    return is_scalar($value) ? zenx_elite_decode($value) : $default;
}
function zenx_elite_get($key, $default = '')
{
    $value = $_GET[$key] ?? null;
    return is_scalar($value) ? (string)$value : $default;
}
/** POST array value as decoded scalars (one level). */
function zenx_elite_post_list($key)
{
    $value = $_POST[$key] ?? [];
    if (!is_array($value)) {
        return is_scalar($value) ? [zenx_elite_decode($value)] : [];
    }
    $out = [];
    foreach ($value as $item) {
        if (is_scalar($item)) {
            $out[] = zenx_elite_decode($item);
        }
    }
    return $out;
}

/* ----------------------------------------------------------------
 * Table access (schema-guarded; only existing columns are written)
 * -------------------------------------------------------------- */
function zenx_elite_table_exists($table)
{
    global $db;
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$table)) {
        return false;
    }
    if (!isset($cache[$table])) {
        try {
            $row = $db->Execute(
                "SELECT TABLE_NAME FROM information_schema.TABLES"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . zenx_elite_esc($table) . "' LIMIT 1");
            $cache[$table] = !$row->EOF;
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}
/** Actual name of a zenx_elite_shipping_* table, DB_PREFIX included. */
function zenx_elite_table($suffix)
{
    $allowed = ['methods', 'regions', 'carrier_configs',
        'method_selections', 'postcode_geo', 'method_usage', 'boxes'];
    if (!in_array($suffix, $allowed, true)) {
        throw new InvalidArgumentException('Unknown table: ' . $suffix);
    }
    $base = 'zenx_elite_shipping_' . $suffix;
    $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    if ($prefix === '') {
        return $base;
    }
    $prefixed = $prefix . $base;
    return (zenx_elite_table_exists($prefixed)
        || !zenx_elite_table_exists($base)) ? $prefixed : $base;
}
function zenx_elite_has_table($suffix)
{
    try {
        return zenx_elite_table_exists(zenx_elite_table($suffix));
    } catch (Throwable $e) {
        return false;
    }
}
function zenx_elite_columns($table)
{
    global $db;
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$table)) {
        return [];
    }
    if (!isset($cache[$table])) {
        $cache[$table] = [];
        try {
            $rows = $db->Execute(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . zenx_elite_esc($table) . "'");
            while (!$rows->EOF) {
                $cache[$table][(string)$rows->fields['COLUMN_NAME']] = true;
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
            $cache[$table] = [];
        }
    }
    return $cache[$table];
}
function zenx_elite_has_col($suffix, $column)
{
    return zenx_elite_has_table($suffix)
        && isset(zenx_elite_columns(zenx_elite_table($suffix))[$column]);
}
function zenx_elite_rows($sql)
{
    global $db;
    $out = [];
    try {
        $rows = $db->Execute($sql);
        while (!$rows->EOF) {
            $out[] = $rows->fields;
            $rows->MoveNext();
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}
function zenx_elite_sql_value($value)
{
    if ($value === null) {
        return 'NULL';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    return "'" . zenx_elite_esc($value) . "'";
}
function zenx_elite_filter_cols($suffix, array $data)
{
    if (!zenx_elite_has_table($suffix)) {
        return [];
    }
    $cols = zenx_elite_columns(zenx_elite_table($suffix));
    return array_filter($data,
        static fn($k) => isset($cols[$k]), ARRAY_FILTER_USE_KEY);
}
/**
 * INSERT existing columns only; returns the new auto-increment id,
 * or 1 when the insert succeeded on a table without one (methods is
 * keyed by method_ref, so Insert_ID() is 0 there even on success —
 * treating that as failure made Insert create a blank method and
 * bounce back to the list). Returns 0 only on failure.
 */
function zenx_elite_insert_row($suffix, array $data)
{
    global $db;
    $data = zenx_elite_filter_cols($suffix, $data);
    if ($data === []) {
        return 0;
    }
    try {
        $db->Execute("INSERT INTO " . zenx_elite_table($suffix)
            . " (" . implode(', ', array_keys($data)) . ") VALUES ("
            . implode(', ', array_map('zenx_elite_sql_value',
                array_values($data))) . ")");
        $id = method_exists($db, 'Insert_ID')
            ? (int)$db->Insert_ID() : 0;
        return $id > 0 ? $id : 1;
    } catch (Throwable $e) {
        return 0;
    }
}
function zenx_elite_update_row($suffix, array $data, $where)
{
    global $db;
    $data = zenx_elite_filter_cols($suffix, $data);
    if ($data === []) {
        return false;
    }
    $sets = [];
    foreach ($data as $col => $value) {
        $sets[] = $col . " = " . zenx_elite_sql_value($value);
    }
    try {
        $db->Execute("UPDATE " . zenx_elite_table($suffix)
            . " SET " . implode(', ', $sets) . " WHERE " . $where);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
function zenx_elite_delete_rows($suffix, $where)
{
    global $db;
    if (!zenx_elite_has_table($suffix)) {
        return false;
    }
    try {
        $db->Execute("DELETE FROM " . zenx_elite_table($suffix)
            . " WHERE " . $where);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/* ----------------------------------------------------------------
 * Module settings (configuration table)
 * -------------------------------------------------------------- */
function zenx_elite_db_cfg($suffix)
{
    global $db;
    $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $suffix;
    try {
        $row = $db->Execute(
            "SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . zenx_elite_esc($key)
            . "' LIMIT 1");
        return $row->EOF ? null : (string)$row->fields['configuration_value'];
    } catch (Throwable $e) {
        return null;
    }
}
function zenx_elite_save_cfg($suffix, $value, $title = '')
{
    global $db;
    $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $suffix;
    if (zenx_elite_db_cfg($suffix) === null) {
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
            . " (configuration_title, configuration_key,"
            . " configuration_value, configuration_description,"
            . " configuration_group_id, sort_order, date_added) VALUES ('"
            . zenx_elite_esc($title !== '' ? $title : $suffix) . "', '"
            . zenx_elite_esc($key) . "', '" . zenx_elite_esc($value)
            . "', '', '6', '0', now())");
    } else {
        $db->Execute("UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_value = '" . zenx_elite_esc($value)
            . "', last_modified = now() WHERE configuration_key = '"
            . zenx_elite_esc($key) . "'");
    }
}

/* ----------------------------------------------------------------
 * Domain loaders
 * -------------------------------------------------------------- */
function zenx_elite_methods_ordered()
{
    if (!zenx_elite_has_table('methods')) {
        return [];
    }
    $order = zenx_elite_has_col('methods', 'sort_order')
        ? 'sort_order ASC, method_ref ASC' : 'method_ref ASC';
    return zenx_elite_rows("SELECT * FROM " . zenx_elite_table('methods')
        . " ORDER BY " . $order);
}
function zenx_elite_regions_of($methodRef)
{
    if (!zenx_elite_has_table('regions')) {
        return [];
    }
    $order = zenx_elite_has_col('regions', 'sort_order')
        ? 'sort_order ASC, region ASC, id ASC' : 'region ASC, id ASC';
    return zenx_elite_rows("SELECT * FROM " . zenx_elite_table('regions')
        . " WHERE method_ref = " . (int)$methodRef . " ORDER BY " . $order);
}
function zenx_elite_selections_of($methodRef)
{
    if (!zenx_elite_has_table('method_selections')) {
        return [];
    }
    return zenx_elite_rows("SELECT * FROM "
        . zenx_elite_table('method_selections')
        . " WHERE method_ref = " . (int)$methodRef
        . " ORDER BY selection_type, selection_id, selection_value");
}
function zenx_elite_carrier_configs_of($methodRef)
{
    if (!zenx_elite_has_table('carrier_configs')) {
        return [];
    }
    return zenx_elite_rows("SELECT * FROM "
        . zenx_elite_table('carrier_configs')
        . " WHERE method_ref = " . (int)$methodRef
        . " ORDER BY carrier, region_ref, id");
}
function zenx_elite_renumber_methods(array $orderedRefs)
{
    if (!zenx_elite_has_col('methods', 'sort_order')) {
        return;
    }
    $sort = 10;
    foreach ($orderedRefs as $ref) {
        zenx_elite_update_row('methods', ['sort_order' => $sort],
            'method_ref = ' . (int)$ref);
        $sort += 10;
    }
}
function zenx_elite_renumber_regions($methodRef)
{
    $sort = 1;
    foreach (zenx_elite_regions_of($methodRef) as $region) {
        zenx_elite_update_row('regions',
            ['sort_order' => $sort, 'region' => $sort],
            'id = ' . (int)$region['id']);
        $sort++;
    }
}
function zenx_elite_language_id()
{
    return (int)($_SESSION['languages_id'] ?? 1) ?: 1;
}
/** id => [name, parent] for categories (current admin language). */
function zenx_elite_category_names()
{
    $names = [];
    if (!defined('TABLE_CATEGORIES')
        || !defined('TABLE_CATEGORIES_DESCRIPTION')) {
        return $names;
    }
    foreach (zenx_elite_rows(
        "SELECT c.categories_id, c.parent_id, cd.categories_name FROM "
        . TABLE_CATEGORIES . " c LEFT JOIN "
        . TABLE_CATEGORIES_DESCRIPTION . " cd"
        . " ON cd.categories_id = c.categories_id"
        . " AND cd.language_id = " . zenx_elite_language_id()
        . " ORDER BY cd.categories_name") as $row) {
        $names[(int)$row['categories_id']] = [
            'name' => (string)($row['categories_name'] ?? ''),
            'parent' => (int)($row['parent_id'] ?? 0),
        ];
    }
    return $names;
}
function zenx_elite_manufacturer_names()
{
    $names = [];
    if (!defined('TABLE_MANUFACTURERS')) {
        return $names;
    }
    foreach (zenx_elite_rows(
        "SELECT manufacturers_id, manufacturers_name FROM "
        . TABLE_MANUFACTURERS . " ORDER BY manufacturers_name") as $row) {
        $names[(int)$row['manufacturers_id']]
            = (string)$row['manufacturers_name'];
    }
    return $names;
}
function zenx_elite_product_name($productsId)
{
    if (!defined('TABLE_PRODUCTS_DESCRIPTION')) {
        return '';
    }
    $rows = zenx_elite_rows(
        "SELECT products_name FROM " . TABLE_PRODUCTS_DESCRIPTION
        . " WHERE products_id = " . (int)$productsId
        . " AND language_id = " . zenx_elite_language_id() . " LIMIT 1");
    return (string)($rows[0]['products_name'] ?? '');
}
function zenx_elite_tax_classes()
{
    $classes = [0 => '-- none --'];
    if (defined('TABLE_TAX_CLASS')) {
        foreach (zenx_elite_rows(
            "SELECT tax_class_id, tax_class_title FROM " . TABLE_TAX_CLASS
            . " ORDER BY tax_class_title") as $row) {
            $classes[(int)$row['tax_class_id']]
                = (string)$row['tax_class_title'];
        }
    }
    return $classes;
}
function zenx_elite_countries()
{
    $countries = ['' => '-- store country --'];
    if (defined('TABLE_COUNTRIES')) {
        foreach (zenx_elite_rows(
            "SELECT countries_iso_code_2, countries_name FROM "
            . TABLE_COUNTRIES . " ORDER BY countries_name") as $row) {
            $countries[strtoupper((string)$row['countries_iso_code_2'])]
                = (string)$row['countries_name'];
        }
    }
    return $countries;
}

/**
 * Custom product field: the products-table column named in the
 * applicable-products section (global setting), its label, and the
 * selectable values — predefined values from the functionality
 * language file / setting, plus every value already in use.
 */
function zenx_elite_custom_field()
{
    $name = trim((string)(zenx_elite_db_cfg('CUSTOM_FIELD_NAME') ?? ''));
    if ($name !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        $name = '';
    }
    $label = trim((string)(zenx_elite_db_cfg('CUSTOM_FIELD_LABEL') ?? ''));
    if ($label === '' && defined('TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL')) {
        $label = (string)TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL;
    }
    $values = [];
    $file = __DIR__ . '/includes/languages/'
        . (defined('DEFAULT_LANGUAGE') ? DEFAULT_LANGUAGE : 'english')
        . '/zenx_elite_shipper_custom_product_field_functionality.php';
    if (is_readable($file)) {
        $zenx_elite_custom_field_values = null;
        include $file;
        if (isset($zenx_elite_custom_field_values)
            && is_array($zenx_elite_custom_field_values)) {
            foreach ($zenx_elite_custom_field_values as $value => $title) {
                if (is_array($title)) {
                    $value = (string)($title['value'] ?? '');
                    $title = (string)($title['title'] ?? $value);
                }
                if ((string)$value !== '') {
                    $values[(string)$value] = (string)$title;
                }
            }
        }
    }
    $raw = trim((string)(zenx_elite_db_cfg('CUSTOM_FIELD_VALUES') ?? ''));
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
    if ($name !== '' && defined('TABLE_PRODUCTS')
        && isset(zenx_elite_columns(TABLE_PRODUCTS)[$name])) {
        foreach (zenx_elite_rows("SELECT DISTINCT " . $name
            . " AS field_value FROM " . TABLE_PRODUCTS
            . " WHERE " . $name . " IS NOT NULL AND " . $name
            . " <> '' ORDER BY " . $name . " LIMIT 500") as $row) {
            $value = (string)$row['field_value'];
            if (!isset($values[$value])) {
                $values[$value] = $value;
            }
        }
    }
    return ['name' => $name,
        'label' => $label !== '' ? $label : $name, 'values' => $values];
}

/* ----------------------------------------------------------------
 * Carrier calculator definitions (per-region configuration panels)
 * -------------------------------------------------------------- */
function zenx_elite_carriers()
{
    return [
        'ups' => [
            'title' => 'UPS Calculator Configuration',
            'flag' => 'ups',
            'services' => [
                'ups_ground' => 'UPS Ground',
                'ups_3_day_select' => 'UPS 3 Day Select',
                'ups_2nd_day_air' => 'UPS 2nd Day Air',
                'ups_2nd_day_air_am' => 'UPS 2nd Day Air A.M.',
                'ups_next_day_air_saver' => 'UPS Next Day Air Saver',
                'ups_next_day_air' => 'UPS Next Day Air',
                'ups_next_day_air_early' => 'UPS Next Day Air Early',
                'ups_standard' => 'UPS Standard',
                'ups_worldwide_expedited' => 'UPS Worldwide Expedited',
                'ups_worldwide_express' => 'UPS Worldwide Express',
                'ups_worldwide_express_plus' => 'UPS Worldwide Express Plus',
                'ups_worldwide_saver' => 'UPS Worldwide Saver',
            ],
            'pickup_label' => 'Pickup Type',
            'pickup_options' => [
                '' => '-- module default --',
                'daily_pickup' => 'Daily Pickup',
                'customer_counter' => 'Customer Counter',
                'one_time_pickup' => 'One Time Pickup',
                'letter_center' => 'Letter Center',
                'air_service_center' => 'Air Service Center',
            ],
            'negotiated_label' => 'Account (Negotiated) Rates',
        ],
        'usps' => [
            'title' => 'USPS Calculator Configuration',
            'flag' => 'usps',
            'services' => [
                'usps_ground_advantage' => 'USPS Ground Advantage',
                'usps_priority_mail' => 'USPS Priority Mail',
                'usps_priority_mail_express' => 'USPS Priority Mail Express',
                'usps_first_class_mail' => 'USPS First-Class Mail',
                'usps_media_mail' => 'USPS Media Mail',
                'usps_library_mail' => 'USPS Library Mail',
                'usps_priority_mail_international'
                    => 'USPS Priority Mail International',
                'usps_priority_mail_express_international'
                    => 'USPS Priority Mail Express International',
                'usps_first_class_package_international'
                    => 'USPS First-Class Package International',
            ],
            'pickup_label' => 'Destination Entry',
            'pickup_options' => [
                '' => '-- carrier default --',
                'destination_network_distribution_center'
                    => 'Destination Network Distribution Center',
                'destination_sectional_center_facility'
                    => 'Destination Sectional Center Facility',
                'destination_delivery_unit' => 'Destination Delivery Unit',
            ],
            'negotiated_label' => 'Account Pricing',
        ],
        'fedex' => [
            'title' => 'FedEx Calculator Configuration',
            'flag' => 'fedex',
            'services' => [
                'fedex_ground' => 'FedEx Ground',
                'fedex_home_delivery' => 'FedEx Home Delivery',
                'fedex_ground_economy' => 'FedEx Ground Economy',
                'fedex_express_saver' => 'FedEx Express Saver',
                'fedex_2_day' => 'FedEx 2Day',
                'fedex_2_day_am' => 'FedEx 2Day A.M.',
                'fedex_standard_overnight' => 'FedEx Standard Overnight',
                'fedex_priority_overnight' => 'FedEx Priority Overnight',
                'fedex_first_overnight' => 'FedEx First Overnight',
                'fedex_international_economy' => 'FedEx International Economy',
                'fedex_international_priority' => 'FedEx International Priority',
                'fedex_international_first' => 'FedEx International First',
            ],
            'pickup_label' => 'Drop-Off Type',
            'pickup_options' => [
                '' => '-- module default --',
                'DROPOFF_AT_FEDEX_LOCATION' => 'Drop off at FedEx location',
                'CONTACT_FEDEX_TO_SCHEDULE' => 'Contact FedEx to schedule',
                'USE_SCHEDULED_PICKUP' => 'Use scheduled pickup',
            ],
            'negotiated_label' => 'Rate Request Type: Account Rates',
        ],
        'freight' => [
            'title' => 'Freight Calculator Configuration',
            'flag' => 'freight',
            'services' => [],
            'pickup_label' => '',
            'pickup_options' => [],
            'negotiated_label' => '',
        ],
    ];
}

/* ----------------------------------------------------------------
 * Validation helpers
 * -------------------------------------------------------------- */
function zenx_elite_datetime_or_empty($raw)
{
    $raw = trim(str_replace('T', ' ', zenx_elite_decode($raw)));
    if ($raw === '') {
        return '';
    }
    $ts = strtotime($raw);
    if ($ts === false || !preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) {
        return null;
    }
    return date('Y-m-d H:i:s', $ts);
}
function zenx_elite_time_or_empty($raw)
{
    $raw = trim(zenx_elite_decode($raw));
    if ($raw === '') {
        return '';
    }
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/',
            $raw, $m)) {
        return null;
    }
    return sprintf('%02d:%02d:%02d', (int)$m[1], (int)$m[2],
        (int)($m[3] ?? 0));
}
/** Region definition: country/postcode terms, ranges, negators, *. */
function zenx_elite_definition_valid($definition)
{
    $definition = trim((string)$definition);
    return $definition === ''
        || (bool)preg_match("/^[A-Za-z0-9:,!.'\\-*\\/_() +]+$/", $definition);
}
/**
 * Structural rate-table check: balanced calculation-method wrappers
 * and safe characters. Grammar: <weight>/<price>/<numitems>/
 * <totalorderprice>/<length>/<width>/<height> wrappers
 * (nestable), limit:rate bands, flat /
 * percentage / flat+percentage / block / combination rates, min/max
 * suffixes, contact / contact_after_order messages, carrier flags
 * (ups/usps/fedex/freight) and products_table_value[column].
 */
function zenx_elite_rate_table_valid($rates)
{
    $rates = trim((string)$rates);
    if ($rates === '') {
        return true;
    }
    if (preg_match('/[;\'"\\\\]|<(?!\\/?(weight|numitems|price|'
            . 'totalorderprice|length|width|height|shipping|'
            . 'numpackages)>)/i', $rates)) {
        return false;
    }
    $stack = [];
    if (preg_match_all('/<(\/?)(weight|numitems|price|totalorderprice|'
            . 'length|width|height|shipping|numpackages)>/i',
            $rates, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $tag = strtolower($match[2]);
            if ($match[1] === '/') {
                if (array_pop($stack) !== $tag) {
                    return false;
                }
            } else {
                $stack[] = $tag;
            }
        }
    }
    return $stack === [] && (bool)preg_match('/[:\[]/', $rates);
}
/** Packaging-weight / surcharge expression check. */
function zenx_elite_band_table_valid($expr)
{
    $expr = trim((string)$expr);
    if ($expr === '') {
        return true;
    }
    if (strpos($expr, '<') !== false || strpos($expr, '[') !== false
        || preg_match('/products_table_value/i', $expr)) {
        return zenx_elite_rate_table_valid($expr);
    }
    $simple = '-?\d+(\.\d+)?%?(\s*[+-]\s*\d+(\.\d+)?%?)?';
    if (preg_match('/^' . $simple . '$/', $expr)) {
        return true;
    }
    foreach (preg_split('/[,\s]+/', $expr) ?: [] as $band) {
        if ($band === '') {
            continue;
        }
        if (!preg_match('/^(\*|\d+(\.\d+)?(-\*|-\d+(\.\d+)?)?):' . $simple
                . '(\s+(min|max)\s+\d+(\.\d+)?)?$/', $band)) {
            return false;
        }
    }
    return true;
}
function zenx_elite_day_options()
{
    return ['' => '--', '1' => 'Monday', '2' => 'Tuesday',
        '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday',
        '6' => 'Saturday', '7' => 'Sunday'];
}
function zenx_elite_availability_summary(array $method)
{
    $mode = (string)($method['availability_mode'] ?? '');
    if ($mode === 'once') {
        $text = 'Once Only';
        if (!empty($method['availability_end'])) {
            $text .= ' until ' . $method['availability_end'];
        }
    } elseif ($mode === 'weekly') {
        $days = zenx_elite_day_options();
        $text = 'Recurring weekly';
        if (!empty($method['weekly_cutoff_day'])) {
            $text .= ', cut-off '
                . ($days[(string)$method['weekly_cutoff_day']] ?? '')
                . ' ' . substr((string)($method['weekly_cutoff_time'] ?? ''), 0, 5);
        }
    } else {
        $text = 'Always Available';
    }
    if (!empty($method['usage_limit'])) {
        $text .= '; usage limit ' . (int)$method['usage_limit'];
    }
    return $text;
}

/* ----------------------------------------------------------------
 * Selection-popup data endpoints (JSON; same admin page, so the
 * admin login and page permission apply as usual)
 * -------------------------------------------------------------- */
$zenxEliteAjax = zenx_elite_get('ajax');
if ($zenxEliteAjax !== '') {
    header('Content-Type: application/json; charset=utf-8');
    $out = [];
    if ($zenxEliteAjax === 'products'
        && defined('TABLE_PRODUCTS')
        && defined('TABLE_PRODUCTS_DESCRIPTION')
        && defined('TABLE_PRODUCTS_TO_CATEGORIES')) {
        $categoriesId = (int)zenx_elite_get('categories_id', '0');
        if ($categoriesId > 0) {
            foreach (zenx_elite_rows(
                "SELECT p.products_id, pd.products_name, p.products_model"
                . " FROM " . TABLE_PRODUCTS . " p"
                . " JOIN " . TABLE_PRODUCTS_TO_CATEGORIES . " p2c"
                . " ON p2c.products_id = p.products_id"
                . " AND p2c.categories_id = " . $categoriesId
                . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
                . " ON pd.products_id = p.products_id"
                . " AND pd.language_id = " . zenx_elite_language_id()
                . " ORDER BY pd.products_name LIMIT 1000") as $row) {
                $out[] = ['id' => (int)$row['products_id'],
                    'name' => (string)($row['products_name'] ?? ''),
                    'model' => (string)($row['products_model'] ?? '')];
            }
        }
    } elseif ($zenxEliteAjax === 'attributes'
        && defined('TABLE_PRODUCTS_ATTRIBUTES')
        && defined('TABLE_PRODUCTS_OPTIONS')
        && defined('TABLE_PRODUCTS_OPTIONS_VALUES')) {
        $productsId = (int)zenx_elite_get('products_id', '0');
        if ($productsId > 0) {
            $options = [];
            foreach (zenx_elite_rows(
                "SELECT pa.options_id, pa.options_values_id,"
                . " po.products_options_name,"
                . " pov.products_options_values_name"
                . " FROM " . TABLE_PRODUCTS_ATTRIBUTES . " pa"
                . " LEFT JOIN " . TABLE_PRODUCTS_OPTIONS . " po"
                . " ON po.products_options_id = pa.options_id"
                . " AND po.language_id = " . zenx_elite_language_id()
                . " LEFT JOIN " . TABLE_PRODUCTS_OPTIONS_VALUES . " pov"
                . " ON pov.products_options_values_id"
                . " = pa.options_values_id"
                . " AND pov.language_id = " . zenx_elite_language_id()
                . " WHERE pa.products_id = " . $productsId
                . " ORDER BY po.products_options_name,"
                . " pov.products_options_values_name") as $row) {
                $oid = (int)$row['options_id'];
                if (!isset($options[$oid])) {
                    $options[$oid] = ['id' => $oid,
                        'name' => (string)($row['products_options_name'] ?? ''),
                        'values' => []];
                }
                $options[$oid]['values'][] = [
                    'id' => (int)$row['options_values_id'],
                    'name' => (string)($row['products_options_values_name'] ?? ''),
                ];
            }
            $out = array_values($options);
        }
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    require DIR_WS_INCLUDES . 'application_bottom.php';
    exit;
}

/* ----------------------------------------------------------------
 * Actions
 * -------------------------------------------------------------- */
function zenx_elite_url(array $params = [])
{
    return zen_href_link(FILENAME_ZENX_ELITE_SHIPPER,
        $params === [] ? '' : http_build_query($params));
}
function zenx_elite_blank_region($methodRef, $sort)
{
    return zenx_elite_insert_row('regions', [
        'method_ref' => (int)$methodRef, 'region' => (int)$sort,
        'sort_order' => (int)$sort, 'admin_title' => '',
        'region_title' => '', 'definition_type' => 'address',
        'countries_postcodes' => '', 'table_of_rates' => '',
    ]);
}
function zenx_elite_create_method($insertBeforeRef = 0)
{
    $row = zenx_elite_rows("SELECT COALESCE(MAX(method_ref), 0) + 1 AS n"
        . " FROM " . zenx_elite_table('methods'));
    $ref = (int)($row[0]['n'] ?? 1);
    $methods = zenx_elite_methods_ordered();
    $sort = $methods === [] ? 10
        : (int)($methods[count($methods) - 1]['sort_order'] ?? 0) + 10;
    if (!zenx_elite_insert_row('methods', [
            'method_ref' => $ref, 'admin_title' => '',
            'method_title' => '', 'enabled' => 1,
            'method_type' => 'advanced', 'fallover' => 0,
            'source_city' => '', 'source_state' => '',
            'source_postcode' => '', 'processing_days' => 0,
            'show_package_size' => 1, 'show_processing_days' => 1,
            'sort_order' => $sort, 'availability_mode' => '',
            'shipping_mode' => '', 'weeks_to_show' => 1,
        ])) {
        return 0;
    }
    zenx_elite_blank_region($ref, 1);
    if ($insertBeforeRef > 0) {
        $refs = [];
        foreach (zenx_elite_methods_ordered() as $m) {
            if ((int)$m['method_ref'] === $insertBeforeRef) {
                $refs[] = $ref;
            }
            if ((int)$m['method_ref'] !== $ref) {
                $refs[] = (int)$m['method_ref'];
            }
        }
        if (!in_array($ref, $refs, true)) {
            $refs[] = $ref;
        }
        zenx_elite_renumber_methods($refs);
    }
    return $ref;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sessionToken = is_scalar($_SESSION['securityToken'] ?? null)
        ? (string)$_SESSION['securityToken'] : '';
    if ($sessionToken === '' || !isset($_POST['securityToken'])
        || !is_scalar($_POST['securityToken'])
        || !hash_equals($sessionToken, (string)$_POST['securityToken'])) {
        $messageStack->add_session(
            'Security token mismatch. Please try again.', 'error');
        zen_redirect(zenx_elite_url());
    }
    $action = zenx_elite_post('zenx_action');
    $fail = static function ($msg, array $params = [])
        use ($messageStack) {
        $messageStack->add_session($msg, 'error');
        zen_redirect(zenx_elite_url($params));
    };
    $isBoxAction = in_array($action,
        ['box_save', 'box_delete', 'box_toggle', 'box_flex_save'], true);
    if (!$isBoxAction && !zenx_elite_has_table('methods')) {
        $fail('The zenX Elite Shipper tables are not installed yet. '
            . 'Install/enable the module under Modules > Shipping first.');
    }

    if ($action === 'method_insert') {
        $ref = zenx_elite_create_method(
            (int)zenx_elite_post('insert_before_ref', '0'));
        if ($ref <= 0) {
            $fail('The new method could not be created.');
        }
        zen_redirect(zenx_elite_url(
            ['screen' => 'edit', 'method_ref' => $ref]));
    } elseif ($action === 'method_move') {
        $ref = (int)zenx_elite_post('method_ref', '0');
        $dir = zenx_elite_post('direction') === 'up' ? -1 : 1;
        $refs = [];
        foreach (zenx_elite_methods_ordered() as $m) {
            $refs[] = (int)$m['method_ref'];
        }
        $pos = array_search($ref, $refs, true);
        $swap = $pos === false ? -1 : $pos + $dir;
        if ($pos === false || $swap < 0 || $swap >= count($refs)) {
            $fail('That method is already at the '
                . ($dir < 0 ? 'top' : 'bottom') . ' of the list.');
        }
        $tmp = $refs[$pos];
        $refs[$pos] = $refs[$swap];
        $refs[$swap] = $tmp;
        zenx_elite_renumber_methods($refs);
        $messageStack->add_session('Method moved '
            . ($dir < 0 ? 'up' : 'down')
            . '. Method order is the order methods are '
            . 'considered and shown.', 'success');
        $back = [];
        foreach (['view', 'group', 'q', 'page', 'per_page'] as $k) {
            $v = trim(zenx_elite_post('back_' . $k));
            if ($v !== '') {
                $back[$k] = $v;
            }
        }
        zen_redirect(zenx_elite_url($back));
    } elseif ($action === 'method_toggle') {
        $ref = (int)zenx_elite_post('method_ref', '0');
        $rows = $ref > 0 ? zenx_elite_rows("SELECT admin_title, enabled FROM "
            . zenx_elite_table('methods')
            . " WHERE method_ref = " . $ref . " LIMIT 1") : [];
        if ($rows === []) {
            $fail('Pick a method first.');
        }
        $nowEnabled = empty($rows[0]['enabled']) ? 1 : 0;
        zenx_elite_update_row('methods', ['enabled' => $nowEnabled],
            'method_ref = ' . $ref);
        $messageStack->add_session('Method "'
            . trim((string)$rows[0]['admin_title']) . '" '
            . ($nowEnabled ? 'enabled - it will quote again.'
                : 'disabled - it will not quote until enabled.'),
            'success');
        $back = [];
        foreach (['view', 'group', 'q', 'page', 'per_page'] as $k) {
            $v = trim(zenx_elite_post('back_' . $k));
            if ($v !== '') {
                $back[$k] = $v;
            }
        }
        zen_redirect(zenx_elite_url($back));
    } elseif ($action === 'method_copy' || $action === 'method_delete') {
        $ref = (int)zenx_elite_post('method_ref', '0');
        if ($ref <= 0) {
            $fail('Pick a method first.');
        }
        if ($action === 'method_delete') {
            zenx_elite_delete_rows('regions', 'method_ref = ' . $ref);
            zenx_elite_delete_rows('carrier_configs',
                'method_ref = ' . $ref);
            zenx_elite_delete_rows('method_selections',
                'method_ref = ' . $ref);
            zenx_elite_delete_rows('method_usage',
                'method_ref = ' . $ref);
            zenx_elite_delete_rows('methods', 'method_ref = ' . $ref);
            $messageStack->add_session(
                'Method deleted with its regions, selections and '
                . 'calculator configurations.', 'success');
            zen_redirect(zenx_elite_url());
        }
        $source = zenx_elite_rows("SELECT * FROM "
            . zenx_elite_table('methods')
            . " WHERE method_ref = " . $ref . " LIMIT 1");
        if ($source === []) {
            $fail('Method to copy was not found.');
        }
        $row = zenx_elite_rows(
            "SELECT COALESCE(MAX(method_ref), 0) + 1 AS n FROM "
            . zenx_elite_table('methods'));
        $newRef = (int)($row[0]['n'] ?? 1);
        $copy = $source[0];
        $copy['method_ref'] = $newRef;
        $copy['admin_title'] = substr(
            trim((string)$copy['admin_title']) . ' (clone)', 0, 191);
        $methods = zenx_elite_methods_ordered();
        $copy['sort_order'] = $methods === [] ? 10
            : (int)($methods[count($methods) - 1]['sort_order'] ?? 0) + 10;
        if (!zenx_elite_insert_row('methods', $copy)) {
            $fail('Method copy could not be created.');
        }
        $regionMap = [];
        foreach (zenx_elite_regions_of($ref) as $region) {
            $oldId = (int)$region['id'];
            unset($region['id']);
            $region['method_ref'] = $newRef;
            $newId = zenx_elite_insert_row('regions', $region);
            if ($newId > 0) {
                $regionMap[$oldId] = $newId;
            }
        }
        foreach (zenx_elite_carrier_configs_of($ref) as $config) {
            unset($config['id']);
            $config['method_ref'] = $newRef;
            if (isset($config['region_ref'])
                && (int)$config['region_ref'] > 0) {
                $config['region_ref']
                    = $regionMap[(int)$config['region_ref']] ?? 0;
            }
            zenx_elite_insert_row('carrier_configs', $config);
        }
        foreach (zenx_elite_selections_of($ref) as $selection) {
            unset($selection['id']);
            $selection['method_ref'] = $newRef;
            zenx_elite_insert_row('method_selections', $selection);
        }
        // Usage history is not copied: the copy starts unused.
        $messageStack->add_session('Method cloned as "'
            . $copy['admin_title'] . '".', 'success');
        zen_redirect(zenx_elite_url(
            ['screen' => 'edit', 'method_ref' => $newRef]));
    } elseif ($action === 'box_save' || $action === 'box_delete'
        || $action === 'box_toggle') {
        if (!zenx_elite_has_table('boxes')) {
            $fail('Box Manager needs the boxes table (added by the '
                . 'module installer).', ['screen' => 'boxes']);
        }
        $boxBack = ['screen' => 'boxes'];
        $boxQ = trim(zenx_elite_post('box_q'));
        if ($boxQ !== '') {
            $boxBack['box_q'] = $boxQ;
        }
        $boxBackPage = max(1, (int)zenx_elite_post('box_page', '1'));
        if ($boxBackPage > 1) {
            $boxBack['box_page'] = $boxBackPage;
        }
        $boxBackPerPage = trim(zenx_elite_post('box_per_page', '25'));
        if (in_array($boxBackPerPage, ['25', '50', '100', 'all'], true)
            && $boxBackPerPage !== '25') {
            $boxBack['box_per_page'] = $boxBackPerPage;
        }
        $boxId = (int)zenx_elite_post('box_id', '0');
        if ($action === 'box_delete') {
            if ($boxId > 0) {
                zenx_elite_delete_rows('boxes', 'id = ' . $boxId);
            }
            $messageStack->add_session('Box deleted.', 'success');
        } elseif ($action === 'box_toggle') {
            $rows = $boxId > 0 ? zenx_elite_rows(
                "SELECT title, status FROM " . zenx_elite_table('boxes')
                . " WHERE id = " . $boxId . " LIMIT 1") : [];
            if ($rows === []) {
                $fail('Pick a box first.', $boxBack);
            }
            $now = empty($rows[0]['status']) ? 1 : 0;
            zenx_elite_update_row('boxes', ['status' => $now],
                'id = ' . $boxId);
            $messageStack->add_session('Box "'
                . trim((string)$rows[0]['title']) . '" '
                . ($now ? 'activated.' : 'deactivated - it will not '
                    . 'be chosen for packing.'), 'success');
        } else {
            $title = zenx_elite_clean($_POST['box_title'] ?? '', 100);
            $length = max(0.0, min(1000.0,
                (float)zenx_elite_post('box_length', '0')));
            $width = max(0.0, min(1000.0,
                (float)zenx_elite_post('box_width', '0')));
            $height = max(0.0, min(1000.0,
                (float)zenx_elite_post('box_height', '0')));
            $weight = max(0.0, min(10000.0,
                (float)zenx_elite_post('box_weight', '0')));
            $status = !empty($_POST['box_status']) ? 1 : 0;
            if ($title === '' || $length <= 0 || $width <= 0
                || $height <= 0) {
                $fail('Box needs a name and length/width/height.',
                    $boxBack);
            }
            $data = ['title' => $title, 'length' => $length,
                'width' => $width, 'height' => $height,
                'weight' => $weight,
                'volume' => $length * $width * $height,
                'box_type' => 'custom_box', 'status' => $status];
            if ($boxId > 0) {
                zenx_elite_update_row('boxes', $data, 'id = ' . $boxId);
            } else {
                zenx_elite_insert_row('boxes', $data);
            }
            $messageStack->add_session('Box saved: ' . $title . '.',
                'success');
        }
        zen_redirect(zenx_elite_url($boxBack));
    } elseif ($action === 'box_flex_save') {
        $boxBack = ['screen' => 'boxes'];
        $boxQ = trim(zenx_elite_post('box_q'));
        if ($boxQ !== '') {
            $boxBack['box_q'] = $boxQ;
        }
        $boxBackPage = max(1, (int)zenx_elite_post('box_page', '1'));
        if ($boxBackPage > 1) {
            $boxBack['box_page'] = $boxBackPage;
        }
        $boxBackPerPage = trim(zenx_elite_post('box_per_page', '25'));
        if (in_array($boxBackPerPage, ['25', '50', '100', 'all'], true)
            && $boxBackPerPage !== '25') {
            $boxBack['box_per_page'] = $boxBackPerPage;
        }
        $flexFields = [
            'USPS_PRIORITY_ENVELOPE_FLEX_INCHES' => [
                'box_envelope_flex_inches',
                'USPS Priority Envelope Flex Allowance (in)'],
            'USPS_PRIORITY_BOX_FLEX_INCHES' => [
                'box_box_flex_inches',
                'USPS Priority Box Flex Allowance (in)'],
        ];
        $flexValues = [];
        foreach ($flexFields as $suffix => [$field, $title]) {
            $raw = trim(zenx_elite_post($field));
            if ($raw === '' || !is_numeric($raw)) {
                $fail('Enter both padding / flex allowances in inches '
                    . '(0 to 2; 0 = strict inside dimensions).',
                    $boxBack);
            }
            $value = max(0.0, min(2.0, (float)$raw));
            $flexValues[$suffix] = [$title,
                rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.')];
            if ($flexValues[$suffix][1] === '') {
                $flexValues[$suffix][1] = '0';
            }
        }
        foreach ($flexValues as $suffix => [$title, $value]) {
            zenx_elite_save_cfg($suffix, $value, $title);
        }
        $messageStack->add_session(
            'Padding / flex allowances saved: envelope '
            . $flexValues['USPS_PRIORITY_ENVELOPE_FLEX_INCHES'][1]
            . ' in, box '
            . $flexValues['USPS_PRIORITY_BOX_FLEX_INCHES'][1]
            . ' in.', 'success');
        zen_redirect(zenx_elite_url($boxBack));
    } elseif ($action === 'geo_import' || $action === 'geo_clear') {
        if (!zenx_elite_has_table('postcode_geo')) {
            $fail('Postcode geolocation data needs the postcode_geo '
                . 'table (added by the module installer).');
        }
        if ($action === 'geo_clear') {
            zenx_elite_delete_rows('postcode_geo', '1 = 1');
            $messageStack->add_session(
                'Postcode geolocation data cleared.', 'success');
            zen_redirect(zenx_elite_url());
        }
        $raw = trim(zenx_elite_post('geo_import'));
        if ($raw === '') {
            $fail('Paste CSV lines: country,prefix,latitude,longitude');
        }
        $saved = 0;
        $skipped = 0;
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || stripos($line, 'country') === 0) {
                continue;
            }
            $parts = array_map('trim', str_getcsv($line));
            if (count($parts) < 4
                || !preg_match('/^[A-Za-z]{2}$/', $parts[0])
                || $parts[1] === ''
                || !is_numeric($parts[2]) || !is_numeric($parts[3])
                || (float)$parts[2] < -90 || (float)$parts[2] > 90
                || (float)$parts[3] < -180 || (float)$parts[3] > 180) {
                $skipped++;
                continue;
            }
            $country = strtoupper($parts[0]);
            $prefix = strtoupper(substr($parts[1], 0, 20));
            zenx_elite_delete_rows('postcode_geo',
                "country = '" . zenx_elite_esc($country)
                . "' AND postcode_prefix = '" . zenx_elite_esc($prefix)
                . "'");
            if (zenx_elite_insert_row('postcode_geo', [
                    'country' => $country, 'postcode_prefix' => $prefix,
                    'latitude' => (float)$parts[2],
                    'longitude' => (float)$parts[3],
                ])) {
                $saved++;
            } else {
                $skipped++;
            }
        }
        $messageStack->add_session('Postcode geolocation data: '
            . $saved . ' row(s) saved'
            . ($skipped > 0 ? ', ' . $skipped . ' line(s) skipped' : '')
            . '.', $saved > 0 ? 'success' : 'warning');
        zen_redirect(zenx_elite_url());
    } elseif ($action === 'method_save') {
        $ref = (int)zenx_elite_post('method_ref', '0');
        $editParams = ['screen' => 'edit', 'method_ref' => $ref];
        $op = zenx_elite_post('op', 'save');

        /* ---- titles + applicability ---- */
        $adminTitle = zenx_elite_clean($_POST['admin_title'] ?? '', 191);
        $methodTitle = substr(trim(zenx_elite_decode(
            $_POST['method_title'] ?? '')), 0, 2000);
        if ($adminTitle === '' && $methodTitle === '') {
            $fail('Give the method a Method Admin Title or a Method '
                . 'Title.', $editParams);
        }
        $customFieldName = trim(zenx_elite_post('custom_field_name'));
        if ($customFieldName !== ''
            && (!preg_match('/^[A-Za-z0-9_]+$/', $customFieldName)
                || !defined('TABLE_PRODUCTS')
                || !isset(zenx_elite_columns(TABLE_PRODUCTS)
                    [$customFieldName]))) {
            $fail('The custom product field must name an existing '
                . 'column on the products table (add the column first), '
                . 'or be left blank.', $editParams);
        }

        /* ---- method source (ships from) ---- */
        $sourceCity = zenx_elite_clean($_POST['source_city'] ?? '', 100);
        $sourceState = strtoupper(zenx_elite_clean(
            $_POST['source_state'] ?? '', 10));
        $sourcePostcode = zenx_elite_clean(
            $_POST['source_postcode'] ?? '', 20);
        if ($sourceState !== ''
            && !preg_match('/^[A-Z0-9][A-Z0-9 \-]*$/', $sourceState)) {
            $fail('Source State needs the state/province code, '
                . 'e.g. FL, or blank.', $editParams);
        }
        if ($sourcePostcode !== ''
            && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-]*$/',
                $sourcePostcode)) {
            $fail('Source Postcode/ZIP needs a postcode, or blank.',
                $editParams);
        }
        $processingRaw = trim(zenx_elite_decode(
            $_POST['processing_days'] ?? '0'));
        if ($processingRaw === '') {
            $processingRaw = '0';
        }
        if (!preg_match('/^\d+$/', $processingRaw)
            || (int)$processingRaw > 365) {
            $fail('Processing Days needs a whole number of days '
                . '(0 hides processing display).', $editParams);
        }
        $methodProcessingDays = (int)$processingRaw;

        /* ---- scheduling ---- */
        $availabilityMode = strtolower(zenx_elite_post('availability_mode'));
        if (!in_array($availabilityMode, ['', 'once', 'weekly'], true)) {
            $fail('Availability must be Always Available, Once Only or '
                . 'Recurring.', $editParams);
        }
        $dates = [];
        foreach (['availability_start', 'availability_end',
                  'shipping_datetime'] as $field) {
            $dates[$field] = zenx_elite_datetime_or_empty(
                $_POST[$field] ?? '');
            if ($dates[$field] === null) {
                $fail(ucwords(str_replace('_', ' ', $field))
                    . ' needs a date/time, or blank.', $editParams);
            }
        }
        $times = [];
        foreach (['weekly_start_time', 'weekly_cutoff_time',
                  'weekly_shipping_time'] as $field) {
            $times[$field] = zenx_elite_time_or_empty($_POST[$field] ?? '');
            if ($times[$field] === null) {
                $fail(ucwords(str_replace('_', ' ', $field))
                    . ' needs a time like 14:30, or blank.', $editParams);
            }
        }
        $day = static function ($field) {
            $raw = trim(zenx_elite_post($field));
            return $raw === '' ? null
                : (preg_match('/^[1-7]$/', $raw) ? (int)$raw : false);
        };
        $weeklyStartDay = $day('weekly_start_day');
        $weeklyCutoffDay = $day('weekly_cutoff_day');
        $weeklyShippingDay = $day('weekly_shipping_day');
        if ($weeklyStartDay === false || $weeklyCutoffDay === false
            || $weeklyShippingDay === false) {
            $fail('Weekly days must be a day of the week.', $editParams);
        }
        $usageLimitRaw = trim(zenx_elite_post('usage_limit'));
        $weeksRaw = trim(zenx_elite_post('weeks_to_show'));
        if (($usageLimitRaw !== ''
                && !preg_match('/^\d{1,7}$/', $usageLimitRaw))
            || ($weeksRaw !== '' && !preg_match('/^\d{1,2}$/', $weeksRaw))) {
            $fail('Method Usage Limit and Number of Weeks to Show need '
                . 'whole numbers, or blank.', $editParams);
        }
        if ($availabilityMode === 'once') {
            if ($dates['availability_end'] === '') {
                $fail('Once Only availability needs an end date/time.',
                    $editParams);
            }
            if ($dates['availability_start'] !== ''
                && $dates['availability_start'] > $dates['availability_end']) {
                $fail('Availability start is after availability end.',
                    $editParams);
            }
            if ($dates['shipping_datetime'] === '') {
                $fail('Shipping Scheduling needs the Shipping Date/Time '
                    . 'for a Once Only method.', $editParams);
            }
        } elseif ($availabilityMode === 'weekly') {
            if ($weeklyCutoffDay === null
                || $times['weekly_cutoff_time'] === '') {
                $fail('Recurring availability needs a Weekly Cut-off '
                    . 'Day/Time.', $editParams);
            }
            if (($weeklyStartDay === null)
                !== ($times['weekly_start_time'] === '')) {
                $fail('Weekly Start needs both a day and a time, or '
                    . 'neither (cut-off only).', $editParams);
            }
            if ($weeklyShippingDay === null
                || $times['weekly_shipping_time'] === '') {
                $fail('Shipping Scheduling needs the Weekly Shipping '
                    . 'Day/Time for a Recurring method.', $editParams);
            }
        }

        /* ---- regions + calculator configurations ---- */
        $regionPosts = isset($_POST['regions']) && is_array($_POST['regions'])
            ? array_values($_POST['regions']) : [];
        if ($regionPosts === []) {
            $fail('A method needs at least one region.', $editParams);
        }
        $carriers = zenx_elite_carriers();
        $regionsData = [];
        foreach ($regionPosts as $i => $rp) {
            if (!is_array($rp)) {
                continue;
            }
            $n = $i + 1;
            $definitionType = strtolower(zenx_elite_clean(
                $rp['definition_type'] ?? 'address', 20));
            if (!in_array($definitionType,
                    ['address', 'geolocation'], true)) {
                $fail('Region ' . $n . ': definition must be Address '
                    . 'Matching or Geolocation.', $editParams);
            }
            $definition = zenx_elite_clean(
                $rp['countries_postcodes'] ?? '', 2000);
            if (!zenx_elite_definition_valid($definition)) {
                $fail('Region ' . $n . ': the definition has unexpected '
                    . 'characters. Use terms like US, US:75-79, GB:BT, '
                    . '!US, * (comma-separated; negators before the '
                    . 'catch-all).', $editParams);
            }
            $distanceRaw = trim(zenx_elite_decode($rp['distance'] ?? ''));
            $distance = $distanceRaw === '' ? null
                : (is_numeric($distanceRaw) ? (float)$distanceRaw : false);
            if ($distance === false || ($distance !== null && $distance < 0)) {
                $fail('Region ' . $n . ': Distance From Store needs a '
                    . 'number, or blank.', $editParams);
            }
            if ($definitionType === 'geolocation'
                && ($distance === null || $distance <= 0)) {
                $fail('Region ' . $n . ': a Geolocation region needs a '
                    . 'Distance From Store greater than 0.', $editParams);
            }
            $distanceUnit = strtolower(zenx_elite_clean(
                $rp['distance_unit'] ?? 'mi', 4));
            if (!in_array($distanceUnit, ['mi', 'km'], true)) {
                $fail('Region ' . $n . ': distance unit must be miles '
                    . 'or kilometres.', $editParams);
            }
            $rates = substr(trim(zenx_elite_decode(
                $rp['table_of_rates'] ?? '')), 0, 8000);
            if (!zenx_elite_rate_table_valid($rates)) {
                $fail('Region ' . $n . ': Table of Rates syntax looks '
                    . 'wrong. Examples: <weight>5:4.99,*:ups</weight> '
                    . 'or <price>50:2.50,*:0</price> or '
                    . '<numitems>3:contact,*:5.99</numitems>.',
                    $editParams);
            }
            $packaging = zenx_elite_clean($rp['packaging_weights'] ?? '', 500);
            if (!zenx_elite_band_table_valid($packaging)) {
                $fail('Region ' . $n . ': Packaging Weights need bands '
                    . 'like 0-4:0.3, *:5%, or blank.', $editParams);
            }
            $surcharge = zenx_elite_clean($rp['surcharge'] ?? '', 500);
            if (!zenx_elite_band_table_valid($surcharge)) {
                $fail('Region ' . $n . ': Surcharge/Discount needs an '
                    . 'amount, a percentage (negative = discount), '
                    . 'bands, or a wrapped table like '
                    . '<shipping>*:1%+0.50</shipping>, or blank.',
                    $editParams);
            }
            $maxWeightRaw = trim(zenx_elite_decode(
                $rp['max_package_weight'] ?? ''));
            $maxWeight = $maxWeightRaw === '' ? null
                : (is_numeric($maxWeightRaw) ? (float)$maxWeightRaw : false);
            if ($maxWeight === false
                || ($maxWeight !== null && $maxWeight < 0)) {
                $fail('Region ' . $n . ': Maximum Weight Per Package '
                    . 'needs a number, or blank.', $editParams);
            }
            $limitInclusivity = strtolower(zenx_elite_clean(
                $rp['limit_inclusivity'] ?? '', 20));
            if (!in_array($limitInclusivity,
                    ['', 'inclusive', 'exclusive'], true)) {
                $fail('Region ' . $n . ': Rate Limits Inclusivity must '
                    . 'be Inclusive or Exclusive.', $editParams);
            }
            $region = [
                'id' => (int)($rp['id'] ?? 0),
                'data' => [
                    'admin_title' => zenx_elite_clean(
                        $rp['admin_title'] ?? '', 191),
                    'region_title' => substr(trim(zenx_elite_decode(
                        $rp['region_title'] ?? '')), 0, 500),
                    'definition_type' => $definitionType,
                    'countries_postcodes' => $definition,
                    'distance' => $distance,
                    'distance_unit' => $distanceUnit,
                    'table_of_rates' => $rates,
                    'tax_class_id' => max(0, (int)($rp['tax_class_id'] ?? 0)),
                    'rates_include_tax'
                        => !empty($rp['rates_include_tax']) ? 1 : 0,
                    'limit_inclusivity' => $limitInclusivity,
                    'price_includes_tax'
                        => !empty($rp['price_includes_tax']) ? 1 : 0,
                    'max_package_weight' => $maxWeight,
                    'packaging_weights' => $packaging,
                    'surcharge' => $surcharge,
                    'surcharge_title' => substr(trim(zenx_elite_decode(
                        $rp['surcharge_title'] ?? '')), 0, 500),
                    'source_city' => zenx_elite_clean(
                        $rp['source_city'] ?? '', 100),
                    'source_state' => strtoupper(zenx_elite_clean(
                        $rp['source_state'] ?? '', 10)),
                    'source_postcode' => zenx_elite_clean(
                        $rp['source_postcode'] ?? '', 20),
                ],
                'carriers' => [],
            ];
            $carrierPosts = isset($rp['carrier']) && is_array($rp['carrier'])
                ? $rp['carrier'] : [];
            foreach ($carriers as $carrier => $def) {
                $cp = isset($carrierPosts[$carrier])
                    && is_array($carrierPosts[$carrier])
                    ? $carrierPosts[$carrier] : [];
                if (empty($cp['enabled'])) {
                    $region['carriers'][$carrier] = null;
                    continue;
                }
                $sourceCountry = strtoupper(zenx_elite_clean(
                    $cp['source_country'] ?? '', 2));
                if ($sourceCountry !== ''
                    && !preg_match('/^[A-Z]{2}$/', $sourceCountry)) {
                    $fail('Region ' . $n . ' ' . strtoupper($carrier)
                        . ': Source Country needs the 2-letter code.',
                        $editParams);
                }
                $services = [];
                foreach ((array)($cp['services'] ?? []) as $service) {
                    $service = strtolower(trim(zenx_elite_decode($service)));
                    if ($service !== ''
                        && preg_match('/^[a-z0-9_\-]+$/', $service)) {
                        $services[$service] = $service;
                    }
                }
                foreach (preg_split('/[\r\n,]+/', zenx_elite_decode(
                        $cp['services_custom'] ?? '')) ?: [] as $service) {
                    $service = strtolower(trim($service));
                    if ($service === '') {
                        continue;
                    }
                    if (!preg_match('/^[a-z0-9_\-]+$/', $service)) {
                        $fail('Region ' . $n . ' ' . strtoupper($carrier)
                            . ': service codes may only contain letters, '
                            . 'numbers, underscores and hyphens.',
                            $editParams);
                    }
                    $services[$service] = $service;
                }
                $declaredRaw = trim(zenx_elite_decode(
                    $cp['declared_value'] ?? ''));
                if ($declaredRaw !== '' && !is_numeric($declaredRaw)) {
                    $fail('Region ' . $n . ' ' . strtoupper($carrier)
                        . ': Declared Value needs an amount, or blank.',
                        $editParams);
                }
                $config = [
                    'source_country' => $sourceCountry,
                    'pickup_type' => zenx_elite_clean(
                        $cp['pickup_type'] ?? '', 60),
                    'residential' => in_array(
                        strtolower(zenx_elite_clean(
                            $cp['residential'] ?? 'inherit', 10)),
                        ['inherit', 'yes', 'no'], true)
                        ? strtolower(zenx_elite_clean(
                            $cp['residential'] ?? 'inherit', 10))
                        : 'inherit',
                    'negotiated_rates' => !empty($cp['negotiated']) ? 1 : 0,
                    'declared_value' => $declaredRaw === ''
                        ? null : (float)$declaredRaw,
                    'signature' => zenx_elite_clean(
                        $cp['signature'] ?? '', 60),
                    'packaging_type' => zenx_elite_clean(
                        $cp['packaging_type'] ?? '', 60),
                    'saturday' => !empty($cp['saturday']) ? 1 : 0,
                    'freight_class' => zenx_elite_clean(
                        $cp['freight_class'] ?? '', 10),
                    'liftgate' => !empty($cp['liftgate']) ? 1 : 0,
                    'origin_liftgate' => !empty($cp['origin_liftgate']) ? 1 : 0,
                    'inside_delivery' => !empty($cp['inside_delivery']) ? 1 : 0,
                    'delivery_location' => in_array(
                        zenx_elite_clean($cp['delivery_location'] ?? '', 40),
                        ['Residence', 'Commercial - No Dock',
                         'Commercial - With Dock', 'Construction Site',
                         'Terminal Pickup'], true)
                        ? zenx_elite_clean($cp['delivery_location'], 40) : '',
                ];
                $config = array_filter($config,
                    static fn($v) => $v !== '' && $v !== null && $v !== 0);
                $region['carriers'][$carrier] = [
                    'processing_days' => $methodProcessingDays,
                    'services' => implode(',', array_values($services)),
                    // Source city/state/postcode live on the
                    // method now, not per calculator.
                    'source_postcode' => $sourcePostcode,
                    'source_country' => $sourceCountry,
                    'config' => $config,
                ];
            }
            $regionsData[] = $region;
        }

        /* ---- write method ---- */
        $methodData = [
            'admin_title' => $adminTitle,
            'method_title' => $methodTitle,
            'enabled' => !empty($_POST['method_enabled']) ? 1 : 0,
            'method_type' => 'advanced',
            'fallover' => !empty($_POST['fallover']) ? 1 : 0,
            'source_city' => $sourceCity,
            'source_state' => $sourceState,
            'source_postcode' => $sourcePostcode,
            'processing_days' => $methodProcessingDays,
            'show_package_size'
                => !empty($_POST['show_package_size']) ? 1 : 0,
            'show_processing_days'
                => !empty($_POST['show_processing_days']) ? 1 : 0,
            'availability_mode' => $availabilityMode,
            'availability_start' => $availabilityMode === 'once'
                && $dates['availability_start'] !== ''
                ? $dates['availability_start'] : null,
            'availability_end' => $availabilityMode === 'once'
                ? $dates['availability_end'] : null,
            'weekly_start_day' => $availabilityMode === 'weekly'
                ? $weeklyStartDay : null,
            'weekly_start_time' => $availabilityMode === 'weekly'
                && $times['weekly_start_time'] !== ''
                ? $times['weekly_start_time'] : '',
            'weekly_cutoff_day' => $availabilityMode === 'weekly'
                ? $weeklyCutoffDay : null,
            'weekly_cutoff_time' => $availabilityMode === 'weekly'
                && $times['weekly_cutoff_time'] !== ''
                ? $times['weekly_cutoff_time'] : '',
            'usage_limit' => $availabilityMode === ''
                || $usageLimitRaw === '' ? 0 : (int)$usageLimitRaw,
            'shipping_mode' => $availabilityMode,
            'shipping_datetime' => $availabilityMode === 'once'
                ? $dates['shipping_datetime'] : null,
            'weekly_shipping_day' => $availabilityMode === 'weekly'
                ? $weeklyShippingDay : null,
            'weekly_shipping_time' => $availabilityMode === 'weekly'
                && $times['weekly_shipping_time'] !== ''
                ? $times['weekly_shipping_time'] : '',
            'weeks_to_show' => $availabilityMode === 'weekly'
                && $weeklyStartDay === null && $weeksRaw !== ''
                ? max(1, (int)$weeksRaw) : 1,
        ];
        if ($ref <= 0) {
            $ref = zenx_elite_create_method(
                (int)zenx_elite_post('insert_before_ref', '0'));
            if ($ref <= 0) {
                $fail('The method could not be created.', $editParams);
            }
            $editParams['method_ref'] = $ref;
            // The blank starter region is replaced by the posted set.
            zenx_elite_delete_rows('regions', 'method_ref = ' . $ref);
            foreach ($regionsData as &$region) {
                $region['id'] = 0;
            }
            unset($region);
        }
        if (!zenx_elite_update_row('methods', $methodData,
                'method_ref = ' . $ref)) {
            $fail('Method could not be saved (not found?).', $editParams);
        }
        zenx_elite_save_cfg('CUSTOM_FIELD_NAME', $customFieldName,
            'Custom Product Field Name');
        zenx_elite_save_cfg('CUSTOM_FIELD_LABEL',
            zenx_elite_clean($_POST['custom_field_label'] ?? '', 191),
            'Custom Product Field Label');

        /* ---- write selections (replace the whole set) ---- */
        if (zenx_elite_has_table('method_selections')) {
            zenx_elite_delete_rows('method_selections',
                'method_ref = ' . $ref);
            foreach (zenx_elite_post_list('sel_category') as $id) {
                if ((int)$id > 0) {
                    zenx_elite_insert_row('method_selections', [
                        'method_ref' => $ref,
                        'selection_type' => 'category',
                        'selection_id' => (int)$id,
                        'selection_value' => '', 'attributes_json' => '',
                    ]);
                }
            }
            foreach (zenx_elite_post_list('sel_manufacturer') as $id) {
                if ((int)$id > 0) {
                    zenx_elite_insert_row('method_selections', [
                        'method_ref' => $ref,
                        'selection_type' => 'manufacturer',
                        'selection_id' => (int)$id,
                        'selection_value' => '', 'attributes_json' => '',
                    ]);
                }
            }
            foreach (zenx_elite_post_list('sel_product') as $entry) {
                $parts = explode('|', $entry, 2);
                $productId = (int)($parts[0] ?? 0);
                if ($productId <= 0) {
                    continue;
                }
                $attributesJson = '';
                if (isset($parts[1]) && trim($parts[1]) !== '') {
                    $decoded = json_decode($parts[1], true);
                    if (is_array($decoded) && $decoded !== []) {
                        $clean = [];
                        foreach ($decoded as $oid => $vid) {
                            if ((int)$oid > 0 && (int)$vid > 0) {
                                $clean[(int)$oid] = (int)$vid;
                            }
                        }
                        if ($clean !== []) {
                            $attributesJson = json_encode($clean);
                        }
                    }
                }
                zenx_elite_insert_row('method_selections', [
                    'method_ref' => $ref, 'selection_type' => 'product',
                    'selection_id' => $productId, 'selection_value' => '',
                    'attributes_json' => $attributesJson,
                ]);
            }
            if ($customFieldName !== '') {
                foreach (zenx_elite_post_list('sel_custom') as $value) {
                    $value = substr(trim($value), 0, 191);
                    if ($value !== '') {
                        zenx_elite_insert_row('method_selections', [
                            'method_ref' => $ref,
                            'selection_type' => 'custom_field',
                            'selection_id' => 0,
                            'selection_value' => $value,
                            'attributes_json' => '',
                        ]);
                    }
                }
            }
        }

        /* ---- write regions + calculator configurations ---- */
        $savedRegionIds = [];
        foreach ($regionsData as $i => $region) {
            $data = $region['data'];
            $data['method_ref'] = $ref;
            $data['sort_order'] = $i + 1;
            $data['region'] = $i + 1;
            // Region source postcode mirrors the method source
            // (engine/geolocation fallback); source country still
            // comes from the first configured calculator.
            $data['source_country'] = '';
            $data['source_postcode'] = $sourcePostcode;
            foreach ($region['carriers'] as $carrierData) {
                if ($carrierData !== null
                    && $carrierData['source_country'] !== '') {
                    $data['source_country']
                        = $carrierData['source_country'];
                    break;
                }
            }
            $regionId = (int)$region['id'];
            if ($regionId > 0) {
                zenx_elite_update_row('regions', $data,
                    'id = ' . $regionId . ' AND method_ref = ' . $ref);
            } else {
                $regionId = zenx_elite_insert_row('regions', $data);
            }
            $savedRegionIds[] = $regionId;
            if ($regionId <= 0
                || !zenx_elite_has_table('carrier_configs')) {
                continue;
            }
            foreach ($region['carriers'] as $carrier => $carrierData) {
                $where = 'method_ref = ' . $ref . " AND carrier = '"
                    . zenx_elite_esc($carrier) . "'";
                $hasRegionRef = zenx_elite_has_col(
                    'carrier_configs', 'region_ref');
                $legacyWhere = $where;
                if ($hasRegionRef) {
                    $legacyWhere .= ' AND region_ref = 0';
                    $where .= ' AND region_ref = ' . $regionId;
                }
                // A legacy method-level row (region_ref = 0) is the
                // same calculator config until a save adopts it
                // into this region; match either, region row first.
                $matchWhere = $hasRegionRef
                    ? '((' . $where . ') OR (' . $legacyWhere . '))'
                    : $where;
                $matchOrder = $hasRegionRef
                    ? ' ORDER BY (region_ref = ' . $regionId
                        . ') DESC'
                    : '';
                if ($carrierData === null) {
                    zenx_elite_delete_rows('carrier_configs', $where);
                    if ($hasRegionRef) {
                        zenx_elite_delete_rows(
                            'carrier_configs', $legacyWhere);
                    }
                    continue;
                }
                // Preserve calculator options this screen does not
                // manage; never keep credentials or the removed
                // rate-source/processing extras in the stored JSON.
                $config = $carrierData['config'];
                $existing = zenx_elite_rows(
                    "SELECT config_json, source_city,"
                    . " source_state, source_postcode FROM "
                    . zenx_elite_table('carrier_configs')
                    . " WHERE " . $matchWhere . $matchOrder
                    . " LIMIT 1");
                $old = json_decode(
                    (string)($existing[0]['config_json'] ?? ''), true);
                if (is_array($old)) {
                    foreach ($old as $key => $value) {
                        if (!isset($config[$key])
                            && !preg_match('/(secret|password|token|'
                                . 'api_?key|client_?id|credential|'
                                . 'rate_source|processing)/i',
                                (string)$key)
                            && !in_array($key, ['source_address',
                                'source_city', 'source_state',
                                'source_postcode', 'source_country',
                                'pickup_type', 'residential',
                                'negotiated_rates', 'declared_value',
                                'signature', 'packaging_type', 'saturday',
                                'freight_class', 'liftgate', 'origin_liftgate',
                                'inside_delivery', 'delivery_location'], true)) {
                            $config[$key] = $value;
                        }
                    }
                }
                // Method source wins; blank method source keeps
                // whatever this calculator already had. There is
                // no source street address: the legacy column is
                // always written blank.
                $rowPostcode = $sourcePostcode !== '' ? $sourcePostcode
                    : trim((string)($existing[0]['source_postcode'] ?? ''));
                $row = [
                    'method_ref' => $ref, 'region_ref' => $regionId,
                    'carrier' => $carrier,
                    'services' => $carrierData['services'],
                    'processing_days' => (int)($carrierData['processing_days'] ?? 0),
                    'source_address' => '',
                    'source_city' => $sourcePostcode !== ''
                        ? $sourceCity
                        : (string)($existing[0]['source_city'] ?? ''),
                    'source_state' => $sourcePostcode !== ''
                        ? $sourceState
                        : (string)($existing[0]['source_state'] ?? ''),
                    'source_postcode' => $rowPostcode,
                    'rate_source' => $carrier === 'freight'
                        ? 'inherit' : 'direct',
                    'config_json' => $config === [] ? ''
                        : json_encode($config, JSON_UNESCAPED_SLASHES
                            | JSON_UNESCAPED_UNICODE),
                ];
                $found = zenx_elite_rows("SELECT id FROM "
                    . zenx_elite_table('carrier_configs')
                    . " WHERE " . $matchWhere . $matchOrder
                    . " LIMIT 1");
                if ($found !== []) {
                    zenx_elite_update_row('carrier_configs', $row,
                        'id = ' . (int)$found[0]['id']);
                } else {
                    zenx_elite_insert_row('carrier_configs', $row);
                }
            }
        }

        /* ---- sync method source to every calculator row ---- */
        // Includes legacy region_ref = 0 rows the panels do not
        // show, so rating never sees a stale ships-from ZIP.
        if ($sourcePostcode !== ''
            && zenx_elite_has_table('carrier_configs')) {
            foreach (zenx_elite_carrier_configs_of($ref) as $configRow) {
                zenx_elite_update_row('carrier_configs', [
                    'source_address' => '',
                    'source_city' => $sourceCity,
                    'source_state' => $sourceState,
                    'source_postcode' => $sourcePostcode,
                ], 'id = ' . (int)$configRow['id']);
            }
        }

        /* ---- region panel operations (after saving the page) ---- */
        if (preg_match('/^region_(insert_above|delete|move_up|move_down)'
                . ':(\d+)$/', $op, $m)) {
            $index = (int)$m[2];
            $ids = $savedRegionIds;
            if ($m[1] === 'insert_above' && isset($ids[$index])) {
                $newId = zenx_elite_blank_region($ref, $index + 1);
                array_splice($ids, $index, 0, [$newId]);
            } elseif ($m[1] === 'delete' && isset($ids[$index])) {
                if (count($ids) <= 1) {
                    $messageStack->add_session('A method needs at '
                        . 'least one region; the last region was kept.',
                        'warning');
                } else {
                    zenx_elite_delete_rows('regions',
                        'id = ' . (int)$ids[$index]
                        . ' AND method_ref = ' . $ref);
                    if (zenx_elite_has_col('carrier_configs',
                            'region_ref')) {
                        zenx_elite_delete_rows('carrier_configs',
                            'method_ref = ' . $ref
                            . ' AND region_ref = ' . (int)$ids[$index]);
                    }
                    array_splice($ids, $index, 1);
                }
            } elseif ($m[1] === 'move_up' && $index > 0
                && isset($ids[$index])) {
                [$ids[$index - 1], $ids[$index]]
                    = [$ids[$index], $ids[$index - 1]];
            } elseif ($m[1] === 'move_down'
                && isset($ids[$index], $ids[$index + 1])) {
                [$ids[$index + 1], $ids[$index]]
                    = [$ids[$index], $ids[$index + 1]];
            }
            $sort = 1;
            foreach ($ids as $id) {
                if ((int)$id > 0) {
                    zenx_elite_update_row('regions',
                        ['sort_order' => $sort, 'region' => $sort],
                        'id = ' . (int)$id);
                }
                $sort++;
            }
            $messageStack->add_session('Method saved.', 'success');
            zen_redirect(zenx_elite_url($editParams));
        }
        if ($op === 'region_insert_end') {
            zenx_elite_blank_region($ref, count($savedRegionIds) + 1);
            zenx_elite_renumber_regions($ref);
            $messageStack->add_session('Method saved.', 'success');
            zen_redirect(zenx_elite_url($editParams));
        }
        $messageStack->add_session('Method saved: '
            . ($adminTitle !== '' ? $adminTitle : $methodTitle) . '.',
            'success');
        zen_redirect(zenx_elite_url());
    } else {
        $fail('Unknown zenX Elite Shipper action.');
    }
}

/* ----------------------------------------------------------------
 * Rendering
 * -------------------------------------------------------------- */
$zenxEliteToken = '<input type="hidden" name="securityToken" value="'
    . zenx_elite_e($_SESSION['securityToken'] ?? '') . '">';
$zenxEliteScreen = zenx_elite_get('screen');
$zenxEliteInstalled = defined('MODULE_SHIPPING_ZENXELITESHIPPER_STATUS');
$zenxEliteHasTables = zenx_elite_has_table('methods');

function zenx_elite_field($label, $input, $help = '')
{
    echo '<tr><td style="width:300px;vertical-align:top"><label>'
        . zenx_elite_e($label) . '</label>'
        . ($help !== '' ? '<br><small>' . $help . '</small>' : '')
        . '</td><td>' . $input . '</td></tr>' . "\n";
}
function zenx_elite_input($name, $value, $extra = '')
{
    // Explicit type/autocomplete: a bare <input> inside the admin
    // skin can end up unfocusable-looking in some browsers; every
    // Elite field is a plain editable text field unless the caller
    // passes its own type (number/datetime-local/time).
    $type = strpos($extra, 'type=') === false ? ' type="text"' : '';
    return '<input class="form-control zenx-elite-editable"' . $type
        . ' autocomplete="off" name="' . zenx_elite_e($name)
        . '" value="' . zenx_elite_e($value ?? '') . '" ' . $extra . '>';
}
function zenx_elite_select($name, array $options, $current, $extra = '')
{
    $html = '<select class="form-control" name="' . zenx_elite_e($name)
        . '" ' . $extra . '>';
    $found = false;
    foreach ($options as $value => $label) {
        $selected = (string)$value === (string)($current ?? '');
        $found = $found || $selected;
        $html .= '<option value="' . zenx_elite_e($value) . '"'
            . ($selected ? ' selected' : '') . '>'
            . zenx_elite_e($label) . '</option>';
    }
    if (!$found && (string)($current ?? '') !== '') {
        $html .= '<option value="' . zenx_elite_e($current)
            . '" selected>' . zenx_elite_e($current)
            . ' (current value)</option>';
    }
    return $html . '</select>';
}
function zenx_elite_check($name, $checked, $label, $value = '1')
{
    return '<label style="font-weight:normal"><input type="checkbox" name="'
        . zenx_elite_e($name) . '" value="' . zenx_elite_e($value) . '"'
        . ($checked ? ' checked' : '') . '> ' . zenx_elite_e($label)
        . '</label>';
}
function zenx_elite_radio($name, $value, $current, $label)
{
    return '<label style="font-weight:normal"><input type="radio" name="'
        . zenx_elite_e($name) . '" value="' . zenx_elite_e($value) . '"'
        . ((string)$value === (string)$current ? ' checked' : '')
        . '> ' . zenx_elite_e($label) . '</label>';
}
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<meta charset="<?php echo CHARSET; ?>">
<title>zenX Elite Shipper</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-elite table.fields{width:100%;border-collapse:collapse}
.zenx-elite table.fields>tbody>tr>td{padding:6px 8px;vertical-align:top}
.zenx-elite .panel{border:1px solid #ccc;padding:10px 14px;margin:14px 0}
.zenx-elite .panel>h3,.zenx-elite .panel>h4{margin-top:0}
.zenx-elite details summary{cursor:pointer}
.zenx-elite .method-row{border-bottom:1px solid #ddd;padding:8px 0}
.zenx-elite .sel-list{margin:4px 0;padding-left:18px}
.zenx-elite dialog{max-width:640px;width:92%}
.zenx-elite .popup-list{max-height:320px;overflow:auto;border:1px solid #ccc;padding:8px}
.zenx-elite .popup-list label{display:block;font-weight:normal}
/* Editable fields must always accept clicks, focus and typing,
   even if a skin overlay/scrim or a global admin rule is in play. */
.zenx-elite{position:relative;z-index:1}
.zenx-elite input[type="text"],.zenx-elite input[type="search"],
.zenx-elite input[type="number"],.zenx-elite textarea,
.zenx-elite select{pointer-events:auto !important;
  -webkit-user-select:text !important;user-select:text !important;
  position:relative;z-index:2}
.zenx-elite input[type="text"],.zenx-elite input[type="search"],
.zenx-elite textarea{cursor:text}
/* Method list filter bar: keep every control inside its own box at
   tablet widths so the bar's border cannot stray into the Insert
   row below it. */
.zenx-elite .method-filter{display:flex;flex-wrap:wrap;
  gap:10px 14px;align-items:flex-end;margin:12px 0;padding:12px;
  border:1px solid #ccc;clear:both;overflow:hidden}
.zenx-elite .method-filter label{display:flex;flex-direction:column;
  gap:4px;margin:0;border:0;max-width:100%}
.zenx-elite .method-filter select,.zenx-elite .method-filter input{
  max-width:100%}
.zenx-elite .method-filter .method-filter-note{flex-basis:100%}
.zenx-elite .method-insert{clear:both;margin:12px 0;padding:0;
  border:0}
.zenx-elite .zenx-elite-tabs{margin:10px 0 16px}
.zenx-elite .zenx-elite-tabs .btn{margin-right:6px}
.zenx-elite .zenx-elite-tabs .btn.active{font-weight:bold}

/* v1.1.2 organized method list (layout only). Explicit colours on
   every control so nothing is white-on-white in light or dark admin
   skins (Bootstrap outline variants are absent on this admin). */
.zenx-elite .btn-default{background:#e2e8f0;color:#0f172a;
  border:1px solid #94a3b8}
.zenx-elite .btn-default:hover,.zenx-elite .btn-default:focus{
  background:#cbd5e1;color:#0f172a}
.zenx-elite .btn-primary{background:#1d4ed8;color:#fff;
  border:1px solid #1e40af}
.zenx-elite .btn-primary:hover,.zenx-elite .btn-primary:focus{
  background:#1e40af;color:#fff}
.zenx-elite .btn-danger{background:#b91c1c;color:#fff;
  border:1px solid #7f1d1d}
.zenx-elite .btn-danger:hover,.zenx-elite .btn-danger:focus{
  background:#991b1b;color:#fff}
.zenx-elite .btn-success{background:#15803d;color:#fff;
  border:1px solid #14532d}
.zenx-elite .btn-success:hover,.zenx-elite .btn-success:focus{
  background:#166534;color:#fff}
.zenx-elite .zenx-elite-tabs .btn.active{background:#1d4ed8;color:#fff;
  border-color:#1e40af}
.zenx-elite select,.zenx-elite input[type="text"],
.zenx-elite input[type="search"],.zenx-elite input[type="number"],
.zenx-elite textarea{background:#fff;color:#111827;
  border:1px solid #94a3b8;border-radius:4px;padding:4px 6px}
.zenx-elite .method-head{display:flex;flex-wrap:wrap;gap:8px 14px;
  align-items:center;margin:6px 0 4px}
.zenx-elite .method-head h2{margin:0}
.zenx-elite .method-counts{display:flex;flex-wrap:wrap;gap:6px}
.zenx-elite .method-chip{background:#334155;color:#f8fafc;
  border-radius:999px;padding:2px 10px;font-size:12px;font-weight:bold}
.zenx-elite .method-chip-on{background:#14532d;color:#dcfce7}
.zenx-elite .method-chip-off{background:#7f1d1d;color:#fee2e2}
.zenx-elite .method-intro{max-width:980px;margin:4px 0 10px}
.zenx-elite .method-filter{position:sticky;top:8px;z-index:60;
  background:#1f2937;color:#f8fafc;border:1px solid #475569;
  border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,.35)}
.zenx-elite .method-filter label{color:#f8fafc;font-weight:bold}
.zenx-elite .method-filter .method-filter-note{color:#e5e7eb}
.zenx-elite .method-help{flex-basis:100%}
.zenx-elite .method-help>summary{cursor:pointer;color:#93c5fd;
  font-weight:bold}
.zenx-elite .method-help .method-filter-note{margin-top:6px}
.zenx-elite .method-listbar{display:flex;flex-wrap:wrap;gap:8px 16px;
  align-items:center;justify-content:space-between;margin:10px 0}
.zenx-elite .method-listbar .method-insert{margin:0}
.zenx-elite .method-pagination{margin:0;display:flex;flex-wrap:wrap;
  gap:4px;align-items:center}
.zenx-elite .method-pagination .btn{margin:0}
.zenx-elite .method-group-head{background:#334155;color:#f8fafc;
  border-radius:6px;padding:6px 12px;margin:16px 0 8px;font-size:16px}
.zenx-elite .method-row{border:1px solid #94a3b8;border-radius:8px;
  padding:10px 12px;margin:0 0 8px;
  background:rgba(127,127,127,.07)}
.zenx-elite .method-row-off{opacity:.78;border-style:dashed}
.zenx-elite .method-row-main{display:flex;flex-wrap:wrap;gap:8px 14px;
  align-items:flex-start}
.zenx-elite .method-num{background:#1d4ed8;color:#fff;font-weight:bold;
  border-radius:6px;padding:3px 9px;min-width:44px;text-align:center}
.zenx-elite .method-row-off .method-num{background:#64748b}
.zenx-elite .method-titlebox{flex:1 1 280px;min-width:220px}
.zenx-elite .method-title{font-size:16px;font-weight:bold;
  overflow-wrap:anywhere}
.zenx-elite .method-meta{font-size:12px;opacity:.85;margin-top:2px;
  overflow-wrap:anywhere}
.zenx-elite .method-badge{display:inline-block;border-radius:999px;
  padding:1px 9px;font-size:11px;font-weight:bold;vertical-align:middle;
  margin-left:6px}
.zenx-elite .method-badge-on{background:#14532d;color:#dcfce7}
.zenx-elite .method-badge-off{background:#7f1d1d;color:#fee2e2}
.zenx-elite .method-actions{display:flex;flex-wrap:wrap;gap:5px;
  align-items:center}
.zenx-elite .method-actions form{margin:0}
.zenx-elite .method-summary{margin-top:8px}
.zenx-elite .method-summary>summary{cursor:pointer;color:#2563eb;
  font-weight:bold;font-size:13px}
.zenx-elite .method-summary table.fields{margin-top:8px}
.zenx-elite .method-summary table.fields>tbody>tr>td:first-child{
  font-weight:bold;width:220px;max-width:40%}
.zenx-elite .method-geo{margin-top:24px;border:1px solid #94a3b8;
  border-radius:8px;padding:10px 14px}
.zenx-elite .method-geo>summary{cursor:pointer;font-weight:bold}
/* v1.1.4 Box Manager tabs (layout only): each section its own
   tab page, sticky tab/search/save bars, explicit colours. */
.zenx-elite .box-head{display:flex;flex-wrap:wrap;gap:8px 14px;
  align-items:center;margin:6px 0 4px}
.zenx-elite .box-head h2{margin:0}
.zenx-elite .box-tabs{position:sticky;top:8px;z-index:60;
  display:flex;flex-wrap:wrap;gap:6px;margin:12px 0;padding:10px;
  background:#1f2937;border:1px solid #475569;border-radius:8px;
  box-shadow:0 2px 8px rgba(0,0,0,.35)}
.zenx-elite .box-tabs .btn.active{background:#1d4ed8;color:#fff;
  border-color:#1e40af;font-weight:bold}
.zenx-elite .box-section{border:1px solid #94a3b8;border-radius:8px;
  padding:14px;margin:0 0 14px;background:rgba(127,127,127,.07)}
.zenx-elite .box-section>h3{margin-top:0}
.zenx-elite .box-section .box-help{max-width:980px}
.zenx-elite .box-search{position:sticky;top:64px;z-index:55;
  display:flex;flex-wrap:wrap;gap:10px 14px;align-items:flex-end;
  margin:12px 0;padding:12px;background:#1f2937;color:#f8fafc;
  border:1px solid #475569;border-radius:8px;
  box-shadow:0 2px 8px rgba(0,0,0,.35)}
.zenx-elite .box-search label{display:flex;flex-direction:column;
  gap:4px;margin:0;color:#f8fafc;font-weight:bold}
.zenx-elite .box-savebar{position:sticky;bottom:8px;z-index:55;
  margin:14px 0 0;padding:10px 12px;background:#1f2937;
  border:1px solid #475569;border-radius:8px;
  box-shadow:0 2px 8px rgba(0,0,0,.35)}
.zenx-elite .box-savebar.box-dirty{border-color:#f59e0b;
  box-shadow:0 0 0 2px rgba(245,158,11,.45)}
.zenx-elite .box-table{width:100%}
.zenx-elite .box-table th{background:#334155;color:#f8fafc;
  padding:8px;text-align:left}
.zenx-elite .box-table td{padding:8px;vertical-align:top;
  border-bottom:1px solid #94a3b8}
.zenx-elite .box-row-off{opacity:.75}
.zenx-elite .box-badge{display:inline-block;border-radius:999px;
  padding:1px 9px;font-size:11px;font-weight:bold}
.zenx-elite .box-badge-on{background:#14532d;color:#dcfce7}
.zenx-elite .box-badge-off{background:#7f1d1d;color:#fee2e2}
.zenx-elite .box-pagination{display:flex;flex-wrap:wrap;gap:4px;
  align-items:center;margin:10px 0}
.zenx-elite .box-edit>summary{cursor:pointer;color:#2563eb;
  font-weight:bold}
.zenx-elite table.fields>tbody>tr>td:first-child{width:300px;
  max-width:40%}
@media (max-width:700px){
  .zenx-elite .box-tabs,.zenx-elite .box-search{position:static}
  .zenx-elite table.fields>tbody>tr>td:first-child{width:auto}
  .zenx-elite .method-filter{position:static}
  .zenx-elite .method-actions{flex-basis:100%}
  .zenx-elite .method-summary table.fields>tbody>tr>td:first-child{
    width:auto}
}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-elite">
<h1>zenX Elite Shipper</h1>
<p class="zenx-elite-tabs">
<a class="btn btn-default<?php echo $zenxEliteScreen !== 'boxes'
    ? ' active' : ''; ?>" href="<?php
    echo zenx_elite_e(zenx_elite_url()); ?>">Method Management</a>
<a class="btn btn-default<?php echo $zenxEliteScreen === 'boxes'
    ? ' active' : ''; ?>" href="<?php
    echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes']));
    ?>">Box Manager</a>
<a class="btn btn-default" target="_blank" rel="noopener"
href="../zc_plugins/ZenxEliteShipper/v1.1.4/INSTRUCTIONS.html">Instructions</a>
</p>
<?php if (!$zenxEliteInstalled) { ?>
<div class="alert alert-warning">Shipping module not installed yet. Go to
<strong>Modules &gt; Shipping</strong> and install
<strong>zenX Elite Shipper</strong> first. Enable/disable, sort order,
Compensate for Server Time, Debugging Output and the carrier account
credentials are set on that module edit screen.</div>
<?php } elseif (!$zenxEliteHasTables) { ?>
<div class="alert alert-warning">The zenX Elite Shipper tables are not
installed yet. Re-run the plugin installer / enable the module under
<strong>Modules &gt; Shipping</strong>.</div>
<?php }
if ($zenxEliteScreen === 'boxes') {
    /* ---------------- Box Manager (own tab) ---------------- */
    $boxCount = 0;
    $boxActive = 0;
    $boxRows = [];
    $boxFiltered = 0;
    $boxQuery = trim(zenx_elite_get('box_q'));
    $boxPerPageChoice = trim(zenx_elite_get('box_per_page', '25'));
    if (!in_array($boxPerPageChoice, ['25', '50', '100', 'all'], true)) {
        $boxPerPageChoice = '25';
    }
    if (zenx_elite_has_table('boxes')) {
        $rows = zenx_elite_rows("SELECT COUNT(*) AS c, "
            . "COALESCE(SUM(status = 1), 0) AS a FROM "
            . zenx_elite_table('boxes'));
        $boxCount = (int)($rows[0]['c'] ?? 0);
        $boxActive = (int)($rows[0]['a'] ?? 0);
        $where = '';
        if ($boxQuery !== '') {
            $like = "'%" . zenx_elite_esc($boxQuery) . "%'";
            $where = " WHERE title LIKE " . $like
                . " OR CAST(length AS CHAR) LIKE " . $like
                . " OR CAST(width AS CHAR) LIKE " . $like
                . " OR CAST(height AS CHAR) LIKE " . $like;
        }
        $countRows = zenx_elite_rows(
            "SELECT COUNT(*) AS c FROM "
            . zenx_elite_table('boxes') . $where);
        $boxFiltered = (int)($countRows[0]['c'] ?? 0);
    }
    $boxPerPage = $boxPerPageChoice === 'all'
        ? max(1, $boxFiltered) : (int)$boxPerPageChoice;
    $boxPageCount = max(1, (int)ceil($boxFiltered / $boxPerPage));
    $boxPage = min($boxPageCount,
        max(1, (int)zenx_elite_get('box_page', '1')));
    if (zenx_elite_has_table('boxes')) {
        $boxRows = zenx_elite_rows(
            "SELECT id, title, length, width, height, weight, status FROM "
            . zenx_elite_table('boxes') . $where
            . " ORDER BY volume ASC, length ASC LIMIT "
            . $boxPerPage . " OFFSET "
            . (($boxPage - 1) * $boxPerPage));
    }
    $boxPaginationHtml = static function () use (
        $boxPage, $boxPageCount, $boxPerPage, $boxFiltered,
        $boxQuery, $boxPerPageChoice) {
        if ($boxFiltered === 0) {
            return '';
        }
        $url = static function ($pg, $pp = null) use (
            $boxQuery, $boxPerPageChoice) {
            return zenx_elite_e(zenx_elite_url(array_filter([
                'screen' => 'boxes', 'box_page' => $pg,
                'box_q' => $boxQuery,
                'box_per_page' => $pp ?? $boxPerPageChoice])));
        };
        $from = ($boxPage - 1) * $boxPerPage + 1;
        $to = min($boxFiltered, $boxPage * $boxPerPage);
        $html = '<p class="box-pagination">Showing ' . $from
            . '-' . $to . ' of ' . $boxFiltered
            . ' box(es), smallest first &middot; Page ' . $boxPage
            . ' of ' . $boxPageCount . ' ';
        if ($boxPage > 1) {
            $html .= '<a class="btn btn-default btn-sm" href="'
                . $url($boxPage - 1) . '">&laquo; Prev</a> ';
        }
        for ($pg = 1; $pg <= $boxPageCount; $pg++) {
            $html .= $pg === $boxPage
                ? '<strong>' . $pg . '</strong> '
                : '<a href="' . $url($pg) . '">' . $pg . '</a> ';
        }
        if ($boxPage < $boxPageCount) {
            $html .= '<a class="btn btn-default btn-sm" href="'
                . $url($boxPage + 1) . '">Next &raquo;</a> ';
        }
        $html .= $boxPerPageChoice === 'all'
            ? '<a href="' . $url(1, '25') . '">Show 25 per page</a>'
            : '<a href="' . $url(1, 'all') . '">Show All</a>';
        return $html . '</p>';
    };
    $boxNum = static function ($v) {
        return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    };
?>
<div class="panel" id="zenx-boxes">
<div class="box-head"><h2>Box Manager</h2>
<span class="method-counts">
<span class="method-chip"><?php echo $boxCount; ?> boxes</span>
<span class="method-chip method-chip-on"><?php echo $boxActive; ?> active</span>
<span class="method-chip method-chip-off"><?php
    echo max(0, $boxCount - $boxActive); ?> inactive</span>
</span></div>
<p class="box-help">Loose items are packed into the smallest active box that the
actual contents units pack into (any rotation, stacked items
pack-tested) and whose max weight covers the contents; the chosen
box dimensions are what carriers rate. Products flagged
ships-in-own-box always ship alone in their own dimensions. Turn the
whole packer off with <strong>Use Box Manager</strong> under
Modules &gt; Shipping &gt; zenX Elite Shipper.</p>
<nav class="box-tabs" aria-label="Box Manager sections">
<button type="button" class="btn btn-default active"
  data-box-tab="boxes-list">Boxes</button>
<button type="button" class="btn btn-default"
  data-box-tab="add-box">Add a Box</button>
<button type="button" class="btn btn-default"
  data-box-tab="padding-flex">Padding / Flex Allowance</button>
</nav>
<?php
    $boxEnvelopeFlex = zenx_elite_db_cfg(
        'USPS_PRIORITY_ENVELOPE_FLEX_INCHES');
    $boxEnvelopeFlex = $boxEnvelopeFlex === null
        || !is_numeric(trim($boxEnvelopeFlex)) ? '0.5'
        : rtrim(rtrim(number_format(max(0.0, min(2.0,
            (float)$boxEnvelopeFlex)), 4, '.', ''), '0'), '.');
    $boxBoxFlex = zenx_elite_db_cfg('USPS_PRIORITY_BOX_FLEX_INCHES');
    $boxBoxFlex = $boxBoxFlex === null
        || !is_numeric(trim($boxBoxFlex)) ? '0.25'
        : rtrim(rtrim(number_format(max(0.0, min(2.0,
            (float)$boxBoxFlex)), 4, '.', ''), '0'), '.');
?>
<section class="box-section" id="padding-flex" data-box-section="padding-flex">
<h3>Padding / Flex Allowance</h3>
<p>Enter your own measurements for how much extra thickness USPS
Priority flat-rate envelopes and boxes may bulge or flex when contents
are fit-tested. The allowance is added to thickness only; the footprint
and rated container size stay true. Set 0 for strict inside dimensions.
The container must still close within its normal folds - this is your
packing judgement, not a USPS guarantee. These measurements are edited
here in Box Manager only.</p>
<form method="post" autocomplete="off"
      action="<?php echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes'])); ?>">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="box_flex_save">
<input type="hidden" name="box_q"
  value="<?php echo zenx_elite_e($boxQuery); ?>">
<input type="hidden" name="box_page"
  value="<?php echo $boxPage; ?>">
<input type="hidden" name="box_per_page"
  value="<?php echo zenx_elite_e($boxPerPageChoice); ?>">
<table class="fields"><tbody>
<?php
    zenx_elite_field('Envelope flex allowance (in)',
        zenx_elite_input('box_envelope_flex_inches', $boxEnvelopeFlex,
            'type="number" min="0" max="2" step="0.01" inputmode="decimal"'),
        'Extra envelope thickness allowed for bulge/padding. '
        . 'Default 0.5 in.');
    zenx_elite_field('Box flex allowance (in)',
        zenx_elite_input('box_box_flex_inches', $boxBoxFlex,
            'type="number" min="0" max="2" step="0.01" inputmode="decimal"'),
        'Extra box thickness allowed for lid flex/padding. '
        . 'Default 0.25 in.');
?>
</tbody></table>
<div class="box-savebar"><button type="submit" class="btn btn-success">Save padding / flex</button></div>
</form>
</section>
<section class="box-section" id="add-box" data-box-section="add-box">
<h3>Add a Box</h3>
<p class="box-help">One warehouse carton: name it the way the shelf is
labelled, enter inside dimensions, and leave it active to let the
packer choose it.</p>
<form method="post" autocomplete="off"
      action="<?php echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes'])); ?>">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="box_save">
<table class="fields"><tbody>
<?php
    zenx_elite_field('Box name', zenx_elite_input('box_title', '',
        'placeholder="e.g. Warehouse Box 12x12x12"'),
        'Shown in this list only; customers never see it.');
    zenx_elite_field('Length (in)', zenx_elite_input('box_length', ''),
        'Inside length of the carton.');
    zenx_elite_field('Width (in)', zenx_elite_input('box_width', ''),
        'Inside width of the carton.');
    zenx_elite_field('Height (in)', zenx_elite_input('box_height', ''),
        'Inside height of the carton.');
    zenx_elite_field('Max weight (lb)',
        zenx_elite_input('box_weight', ''),
        '0 = no weight limit for this box.');
    zenx_elite_field('Active',
        zenx_elite_check('box_status', true, 'Active'));
?>
</tbody></table>
<div class="box-savebar"><button type="submit" class="btn btn-success">Save box</button></div>
</form></section>
<section class="box-section" id="boxes-list" data-box-section="boxes-list">
<h3>Boxes</h3>
<p class="box-help">Smallest first. Disable a box to stop the packer
choosing it without deleting it; Edit changes its name, dimensions,
max weight or active state.</p>
<form method="get" class="box-search" action="<?php echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes'])); ?>">
<input type="hidden" name="cmd" value="zenx_elite_shipper">
<input type="hidden" name="screen" value="boxes">
<label>Search boxes <input type="search" autocomplete="off"
  class="form-control zenx-elite-editable" name="box_q"
  value="<?php echo zenx_elite_e($boxQuery); ?>"
  placeholder="e.g. 12x12" style="max-width:260px;display:inline-block"></label>
<label>Per page
<select name="box_per_page">
<?php foreach (['25', '50', '100', 'all'] as $pp) { ?>
<option value="<?php echo $pp; ?>"<?php
    echo $boxPerPageChoice === $pp ? ' selected' : ''; ?>><?php
    echo $pp === 'all' ? 'Show All' : $pp; ?></option>
<?php } ?>
</select></label>
<button type="submit" class="btn btn-primary btn-sm">Search</button>
<?php if ($boxQuery !== '') { ?>
<a class="btn btn-default btn-sm" href="<?php
    echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes'])); ?>">Clear</a>
<?php } ?>
</form>
<?php echo $boxPaginationHtml(); ?>
<table class="box-table">
<tr><th>Box</th><th>Dimensions (in)</th><th>Max lb</th><th>Active</th>
<th>Controls</th></tr>
<?php foreach ($boxRows as $box) { ?>
<tr<?php echo (int)$box['status'] === 1 ? '' : ' class="box-row-off"'; ?>><td><strong><?php echo zenx_elite_e($box['title']); ?></strong></td>
<td><?php echo zenx_elite_e($boxNum($box['length']) . 'x'
    . $boxNum($box['width']) . 'x' . $boxNum($box['height'])); ?></td>
<td><?php echo zenx_elite_e($boxNum($box['weight'])); ?></td>
<td><?php echo (int)$box['status'] === 1
    ? '<span class="box-badge box-badge-on">Active</span>'
    : '<span class="box-badge box-badge-off">Inactive</span>'; ?></td>
<td>
<form method="post" style="display:inline"
      action="<?php echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes'])); ?>">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="box_toggle">
<input type="hidden" name="box_id" value="<?php echo (int)$box['id']; ?>">
<input type="hidden" name="box_q"
  value="<?php echo zenx_elite_e($boxQuery); ?>">
<input type="hidden" name="box_page"
  value="<?php echo $boxPage; ?>">
<input type="hidden" name="box_per_page"
  value="<?php echo zenx_elite_e($boxPerPageChoice); ?>">
<button type="submit" class="btn btn-default btn-sm"><?php
    echo (int)$box['status'] === 1 ? 'Disable' : 'Enable'; ?></button>
</form>
<details class="box-edit" style="display:inline-block"><summary>Edit</summary>
<form method="post" autocomplete="off"
      action="<?php echo zenx_elite_e(zenx_elite_url(['screen' => 'boxes'])); ?>">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="box_save">
<input type="hidden" name="box_id" value="<?php echo (int)$box['id']; ?>">
<input type="hidden" name="box_q"
  value="<?php echo zenx_elite_e($boxQuery); ?>">
<input type="hidden" name="box_page"
  value="<?php echo $boxPage; ?>">
<input type="hidden" name="box_per_page"
  value="<?php echo zenx_elite_e($boxPerPageChoice); ?>">
<table class="fields"><tbody>
<?php
    zenx_elite_field('Box name',
        zenx_elite_input('box_title', $box['title']));
    zenx_elite_field('Length (in)',
        zenx_elite_input('box_length', $boxNum($box['length'])));
    zenx_elite_field('Width (in)',
        zenx_elite_input('box_width', $boxNum($box['width'])));
    zenx_elite_field('Height (in)',
        zenx_elite_input('box_height', $boxNum($box['height'])));
    zenx_elite_field('Max weight (lb)',
        zenx_elite_input('box_weight', $boxNum($box['weight'])));
    zenx_elite_field('Active', zenx_elite_check('box_status',
        (int)$box['status'] === 1, 'Active'));
?>
</tbody></table>
<p><button type="submit" class="btn btn-success btn-sm">Save</button>
<button type="submit" class="btn btn-danger btn-sm"
  name="zenx_action" value="box_delete"
  onclick="return confirm('Delete this box?');">Delete box</button></p>
</form></details>
</td></tr>
<?php } ?>
</table>
<?php echo $boxPaginationHtml(); ?>
</section>
<script>
(function () {
  var tabs = document.querySelectorAll('[data-box-tab]');
  var sections = document.querySelectorAll('[data-box-section]');
  if (!tabs.length || !sections.length) { return; }
  function show(id) {
    var found = false;
    sections.forEach(function (sec) {
      var on = sec.getAttribute('data-box-section') === id;
      sec.style.display = on ? '' : 'none';
      if (on) { found = true; }
    });
    if (!found) { return show('boxes-list'); }
    tabs.forEach(function (tab) {
      var on = tab.getAttribute('data-box-tab') === id;
      tab.classList.toggle('active', on);
      tab.setAttribute('aria-selected', on ? 'true' : 'false');
    });
  }
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      var id = tab.getAttribute('data-box-tab');
      show(id);
      if (history.replaceState) {
        history.replaceState(null, '', '#' + id);
      }
    });
  });
  show((location.hash || '').replace('#', '') || 'boxes-list');
  document.querySelectorAll('#add-box form, #padding-flex form')
    .forEach(function (form) {
      var dirty = false;
      form.addEventListener('input', function () {
        dirty = true;
        var bar = form.querySelector('.box-savebar');
        if (bar) { bar.classList.add('box-dirty'); }
      });
      form.addEventListener('submit', function () { dirty = false; });
      window.addEventListener('beforeunload', function (e) {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
      });
    });
})();
</script>
</div>
<?php } elseif ($zenxEliteScreen !== 'edit') {
    /* ---------------- Method Management ---------------- */
    $methods = $zenxEliteHasTables ? zenx_elite_methods_ordered() : [];
    // Sorting / grouping view. Method order is functional (the
    // order methods are considered and shown at checkout), so
    // searching, filtering by a custom-field value (e.g. every
    // method covering "Stock" products) and grouping only change
    // what this list shows, never the stored order. Move Up/Down
    // is the control that changes the stored order.
    $listView = zenx_elite_get('view', 'order');
    if (!in_array($listView, ['order', 'name', 'grouped'], true)) {
        $listView = 'order';
    }
    $listGroup = trim(zenx_elite_get('group'));
    $listSearch = trim(zenx_elite_get('q'));
    $listPerPage = trim(zenx_elite_get('per_page', '25'));
    if (!in_array($listPerPage, ['25', '50', '100', 'all'], true)) {
        $listPerPage = '25';
    }
    $methodValues = [];
    $allValues = [];
    if (zenx_elite_has_table('method_selections')) {
        foreach (zenx_elite_rows(
            "SELECT method_ref, selection_value FROM "
            . zenx_elite_table('method_selections')
            . " WHERE selection_type = 'custom_field'"
            . " ORDER BY selection_value") as $r) {
            $v = (string)$r['selection_value'];
            if ($v === '') {
                continue;
            }
            $methodValues[(int)$r['method_ref']][] = $v;
            $allValues[$v] = true;
        }
    }
    $allValues = array_keys($allValues);
    sort($allValues, SORT_NATURAL | SORT_FLAG_CASE);
    $customFieldLabel = 'Custom Field';
    if (function_exists('zenx_elite_custom_field')) {
        $cf = zenx_elite_custom_field();
        if (!empty($cf['label'])) {
            $customFieldLabel = (string)$cf['label'];
        }
    }
    $positions = [];
    foreach ($methods as $i => $m) {
        $positions[(int)$m['method_ref']] = $i + 1;
    }
    $visible = $methods;
    if ($listGroup !== '') {
        $visible = array_values(array_filter($visible,
            static function ($m) use ($methodValues, $listGroup) {
                return in_array($listGroup,
                    $methodValues[(int)$m['method_ref']] ?? [], true);
            }));
    }
    if ($listSearch !== '') {
        $needle = strtolower($listSearch);
        $visible = array_values(array_filter($visible,
            static function ($m) use ($needle, $methodValues) {
                $hay = strtolower((string)($m['admin_title'] ?? '')
                    . ' ' . strip_tags((string)($m['method_title'] ?? ''))
                    . ' ' . implode(' ',
                        $methodValues[(int)$m['method_ref']] ?? []));
                return strpos($hay, $needle) !== false;
            }));
    }
    if ($listView === 'name') {
        usort($visible, static function ($a, $b) {
            return strnatcasecmp((string)($a['admin_title'] ?? ''),
                (string)($b['admin_title'] ?? ''));
        });
    }
    $filtered = $listGroup !== '' || $listSearch !== ''
        || $listView !== 'order';
    // Every view paginates, filtered or not; Show All is opt-in.
    $perPage = $listPerPage === 'all'
        ? max(1, count($visible)) : (int)$listPerPage;
    $pageCount = max(1, (int)ceil(count($visible) / $perPage));
    $page = min($pageCount, max(1, (int)zenx_elite_get('page', '1')));
    $pageMethods = array_slice($visible, ($page - 1) * $perPage, $perPage);
    $paginationHtml = static function () use (
        $page, $pageCount, $perPage, $visible,
        $listView, $listGroup, $listSearch, $listPerPage) {
        if ($visible === []) {
            return '';
        }
        $url = static function ($p, $pp = null) use (
            $listView, $listGroup, $listSearch, $listPerPage) {
            return zenx_elite_e(zenx_elite_url(array_filter([
                'page' => $p, 'view' => $listView,
                'group' => $listGroup, 'q' => $listSearch,
                'per_page' => $pp ?? $listPerPage])));
        };
        $from = ($page - 1) * $perPage + 1;
        $to = min(count($visible), $page * $perPage);
        $html = '<p class="method-pagination"><span>Showing ' . $from
            . '-' . $to . ' of ' . count($visible)
            . ' method(s) &middot; Page ' . $page . ' of '
            . $pageCount . '</span> ';
        if ($page > 1) {
            $html .= '<a class="btn btn-default btn-sm" href="'
                . $url($page - 1) . '">&laquo; Prev</a> ';
        }
        for ($p = 1; $p <= $pageCount; $p++) {
            $html .= $p === $page
                ? '<span class="btn btn-primary btn-sm"'
                    . ' aria-current="page">' . $p . '</span> '
                : '<a class="btn btn-default btn-sm" href="'
                    . $url($p) . '">' . $p . '</a> ';
        }
        if ($page < $pageCount) {
            $html .= '<a class="btn btn-default btn-sm" href="'
                . $url($page + 1) . '">Next &raquo;</a> ';
        }
        $html .= $listPerPage === 'all'
            ? '<a class="btn btn-default btn-sm" href="'
                . $url(1, '25') . '">Show 25 per page</a>'
            : '<a class="btn btn-default btn-sm" href="'
                . $url(1, 'all') . '">Show All</a>';
        return $html . '</p>';
    };
    // Grouped view: [heading => methods], a method with several
    // custom-field values appears under each of its values.
    $groupedMethods = null;
    if ($listView === 'grouped') {
        $groupedMethods = [];
        foreach ($pageMethods as $m) {
            $vals = $methodValues[(int)$m['method_ref']] ?? [];
            if ($vals === []) {
                $groupedMethods['(no ' . $customFieldLabel
                    . ' value)'][] = $m;
            }
            foreach ($vals as $v) {
                $groupedMethods[$v][] = $m;
            }
        }
        uksort($groupedMethods, 'strnatcasecmp');
    }
    $categoryNames = zenx_elite_category_names();
    $manufacturerNames = zenx_elite_manufacturer_names();
    $regionCounts = [];
    $selectionCounts = [];
    if (zenx_elite_has_table('regions')) {
        foreach (zenx_elite_rows("SELECT method_ref, COUNT(*) AS c FROM "
            . zenx_elite_table('regions') . " GROUP BY method_ref") as $r) {
            $regionCounts[(int)$r['method_ref']] = (int)$r['c'];
        }
    }
    // Rate tables per method for the summary expander, so the table
    // can be read without opening Edit. One query for visible methods.
    $regionRates = [];
    if (zenx_elite_has_table('regions') && $pageMethods !== []) {
        $visibleRefs = implode(',', array_unique(array_map(
            static function ($m) { return (int)$m['method_ref']; },
            $pageMethods)));
        $rateOrder = zenx_elite_has_col('regions', 'sort_order')
            ? 'method_ref ASC, sort_order ASC, region ASC, id ASC'
            : 'method_ref ASC, region ASC, id ASC';
        foreach (zenx_elite_rows(
            "SELECT * FROM " . zenx_elite_table('regions')
            . " WHERE method_ref IN (" . $visibleRefs . ")"
            . " ORDER BY " . $rateOrder) as $r) {
            $regionRates[(int)$r['method_ref']][] = $r;
        }
    }
    if (zenx_elite_has_table('method_selections')) {
        foreach (zenx_elite_rows(
            "SELECT method_ref, selection_type, COUNT(*) AS c FROM "
            . zenx_elite_table('method_selections')
            . " GROUP BY method_ref, selection_type") as $r) {
            $selectionCounts[(int)$r['method_ref']]
                [(string)$r['selection_type']] = (int)$r['c'];
        }
    }
    $geoCount = 0;
    if (zenx_elite_has_table('postcode_geo')) {
        $rows = zenx_elite_rows("SELECT COUNT(*) AS c FROM "
            . zenx_elite_table('postcode_geo'));
        $geoCount = (int)($rows[0]['c'] ?? 0);
    }
?>
<?php
    $zeEnabledCount = 0;
    foreach ($methods as $zeM) {
        if (!isset($zeM['enabled']) || !empty($zeM['enabled'])) {
            $zeEnabledCount++;
        }
    }
?>
<div class="method-head">
<h2>Method Management</h2>
<span class="method-counts">
<span class="method-chip"><?php echo count($methods); ?> method(s)</span>
<span class="method-chip method-chip-on"><?php echo $zeEnabledCount; ?> enabled</span>
<span class="method-chip method-chip-off"><?php
    echo count($methods) - $zeEnabledCount; ?> disabled</span>
</span>
</div>
<p class="method-intro">Shipping methods in order. Each method covers the products selected
for it (a fallover method covers everything not covered by another
method) and quotes through its regions, first matching region first.
Carrier calculators are invoked from a region's table of rates with the
<code>ups</code>, <code>usps</code>, <code>fedex</code> or
<code>freight</code> rate flag.</p>
<form method="get" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      class="method-filter">
<input type="hidden" name="cmd" value="zenx_elite_shipper">
<label>Show
<select name="view">
<option value="order"<?php echo $listView === 'order' ? ' selected' : ''; ?>>Method order</option>
<option value="grouped"<?php echo $listView === 'grouped' ? ' selected' : ''; ?>>Grouped by <?php echo zenx_elite_e($customFieldLabel); ?> value</option>
<option value="name"<?php echo $listView === 'name' ? ' selected' : ''; ?>>Name A-Z</option>
</select></label>
<label>Only <?php echo zenx_elite_e($customFieldLabel); ?>
<select name="group">
<option value="">All values</option>
<?php foreach ($allValues as $v) { ?>
<option value="<?php echo zenx_elite_e($v); ?>"<?php
    echo $listGroup === $v ? ' selected' : ''; ?>><?php
    echo zenx_elite_e($v); ?></option>
<?php } ?>
</select></label>
<label>Per page
<select name="per_page">
<?php foreach (['25' => '25', '50' => '50', '100' => '100',
        'all' => 'Show All'] as $ppValue => $ppLabel) { ?>
<option value="<?php echo $ppValue; ?>"<?php
    echo $listPerPage === $ppValue ? ' selected' : ''; ?>><?php
    echo $ppLabel; ?></option>
<?php } ?>
</select></label>
<label>Search <input type="text" class="form-control zenx-elite-editable"
  autocomplete="off" name="q" value="<?php
    echo zenx_elite_e($listSearch); ?>" placeholder="e.g. Stock"
  style="max-width:260px;display:inline-block"></label>
<button type="submit" class="btn btn-primary btn-sm">Show</button>
<?php if ($filtered) { ?>
<a class="btn btn-default btn-sm" href="<?php
    echo zenx_elite_e(zenx_elite_url()); ?>">Clear</a>
<strong><?php echo count($visible); ?> of <?php echo count($methods); ?> method(s)</strong>
<?php } ?>
<details class="method-help">
<summary>How ordering, Clone, Disable and Delete work</summary>
<div class="method-filter-note">Grouping, filtering and Name A-Z only change
this list. The number beside each method is its real position in method
order; use the <strong>Move Up / Move Down</strong> buttons beside each
method to change that order. <strong>Clone</strong> duplicates a method
with its regions and calculators; <strong>Disable</strong> stops it
quoting without deleting it; <strong>Delete</strong> removes the method
with its regions, selections and calculator configurations (it asks
first).</div>
</details>
</form>
<div class="method-listbar">
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      class="method-insert">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_insert">
<button type="submit" class="btn btn-primary">Insert</button>
</form>
<?php echo $paginationHtml(); ?>
</div>
<?php if ($methods === []) { ?>
<p>No methods yet. Insert the first method below.</p>
<?php }
    $sections = $groupedMethods !== null ? $groupedMethods
        : ['' => $pageMethods];
    foreach ($sections as $sectionTitle => $sectionMethods) {
        if ($sectionTitle !== '') {
            echo '<h3 class="method-group-head">' . zenx_elite_e($customFieldLabel) . ': '
                . zenx_elite_e($sectionTitle) . ' ('
                . count($sectionMethods) . ' method(s))</h3>';
        }
    foreach ($sectionMethods as $i => $method) {
        $ref = (int)$method['method_ref'];
        $number = $positions[$ref] ?? ($i + 1);
        $adminTitle = trim((string)($method['admin_title'] ?? ''));
        $counts = $selectionCounts[$ref] ?? [];
        $selectionSummary = [];
        foreach (['category' => 'categories',
                  'manufacturer' => 'manufacturers',
                  'product' => 'products',
                  'custom_field' => 'custom-field values'] as $type => $label) {
            if (!empty($counts[$type])) {
                $selectionSummary[] = $counts[$type] . ' ' . $label;
            }
        }
        if (!empty($method['fallover'])) {
            $selectionSummary[] = 'fallover (all other products)';
        }
        if ($selectionSummary === []) {
            $selectionSummary[] = 'no products selected';
        }
?>
<?php $zeOff = isset($method['enabled']) && empty($method['enabled']); ?>
<div class="method-row<?php echo $zeOff ? ' method-row-off' : ''; ?>">
<div class="method-row-main">
<span class="method-num"><?php echo $number; ?>.</span>
<div class="method-titlebox">
<span class="method-title"><?php echo $adminTitle !== ''
    ? zenx_elite_e($adminTitle) : '(no admin title)'; ?></span>
<?php if ($zeOff) { ?>
<span class="method-badge method-badge-off">Disabled</span>
<?php } else { ?>
<span class="method-badge method-badge-on">Enabled</span>
<?php } ?>
<div class="method-meta"><?php
    echo zenx_elite_e(implode('; ', $selectionSummary));
    echo ' &middot; ' . (int)($regionCounts[$ref] ?? 0) . ' region(s)';
    if (!empty($methodValues[$ref])) {
        echo ' &middot; ' . zenx_elite_e($customFieldLabel) . ': '
            . zenx_elite_e(implode(', ', $methodValues[$ref]));
    } ?></div>
</div>
<div class="method-actions">
<a class="btn btn-primary btn-sm" href="<?php
    echo zenx_elite_e(zenx_elite_url(
        ['screen' => 'edit', 'method_ref' => $ref])); ?>">Edit</a>
<?php foreach (['up' => 'Move Up', 'down' => 'Move Down']
        as $moveDir => $moveLabel) { ?>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      style="display:inline">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_move">
<input type="hidden" name="method_ref" value="<?php echo $ref; ?>">
<input type="hidden" name="direction" value="<?php echo $moveDir; ?>">
<input type="hidden" name="back_view" value="<?php
    echo zenx_elite_e($listView); ?>">
<input type="hidden" name="back_group" value="<?php
    echo zenx_elite_e($listGroup); ?>">
<input type="hidden" name="back_q" value="<?php
    echo zenx_elite_e($listSearch); ?>">
<input type="hidden" name="back_page" value="<?php echo $page; ?>">
<input type="hidden" name="back_per_page" value="<?php
    echo zenx_elite_e($listPerPage); ?>">
<button type="submit" class="btn btn-default btn-sm"><?php
    echo $moveLabel; ?></button>
</form>
<?php } ?>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      style="display:inline">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_copy">
<input type="hidden" name="method_ref" value="<?php echo $ref; ?>">
<button type="submit" class="btn btn-default btn-sm">Clone</button>
</form>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      style="display:inline">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_toggle">
<input type="hidden" name="method_ref" value="<?php echo $ref; ?>">
<input type="hidden" name="back_view" value="<?php
    echo zenx_elite_e($listView); ?>">
<input type="hidden" name="back_group" value="<?php
    echo zenx_elite_e($listGroup); ?>">
<input type="hidden" name="back_q" value="<?php
    echo zenx_elite_e($listSearch); ?>">
<input type="hidden" name="back_page" value="<?php echo $page; ?>">
<input type="hidden" name="back_per_page" value="<?php
    echo zenx_elite_e($listPerPage); ?>">
<button type="submit" class="btn btn-default btn-sm"><?php
    echo (isset($method['enabled']) && empty($method['enabled']))
        ? 'Enable' : 'Disable'; ?></button>
</form>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      style="display:inline"
      onsubmit="return confirm('Delete this method, its regions, '
        + 'selections and calculator configurations?');">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_delete">
<input type="hidden" name="method_ref" value="<?php echo $ref; ?>">
<button type="submit" class="btn btn-danger btn-sm">Delete</button>
</form>
</div>
</div>
<details class="method-summary">
<summary>Show Method Summary &amp; Other Controls</summary>
<table class="fields">
<?php
        zenx_elite_field('Method Title',
            zenx_elite_e(strip_tags((string)($method['method_title'] ?? ''))));
        zenx_elite_field('Applicable Products',
            zenx_elite_e(implode('; ', $selectionSummary)));
        if (!empty($methodValues[$ref])) {
            zenx_elite_field($customFieldLabel . ' values',
                zenx_elite_e(implode(', ', $methodValues[$ref])));
        }
        $methodSource = trim(implode(' ', array_filter([
            trim((string)($method['source_city'] ?? '')) !== ''
                ? trim((string)$method['source_city']) . ',' : '',
            trim((string)($method['source_state'] ?? '')),
            trim((string)($method['source_postcode'] ?? '')),
        ])));
        zenx_elite_field('Source (Ships From)',
            zenx_elite_e($methodSource !== '' ? $methodSource
                : 'Not set (Zen Cart shipping origin ZIP)'));
        zenx_elite_field('Regions',
            (int)($regionCounts[$ref] ?? 0) . ' region(s)');
        $rateLines = [];
        foreach (($regionRates[$ref] ?? []) as $rr) {
            $rrLabel = trim((string)($rr['admin_title'] ?? ''));
            if ($rrLabel === '') {
                $rrLabel = trim(strip_tags(
                    (string)($rr['region_title'] ?? '')));
            }
            if ($rrLabel === '') {
                $rrLabel = 'Region ' . (int)($rr['region'] ?? 0);
            }
            $rrTable = trim((string)($rr['table_of_rates'] ?? ''));
            $rateLines[] = '<div style="margin-bottom:6px"><strong>'
                . zenx_elite_e($rrLabel) . ':</strong> '
                . ($rrTable !== ''
                    ? '<code style="white-space:pre-wrap;'
                        . 'word-break:break-all">'
                        . zenx_elite_e($rrTable) . '</code>'
                    : '<em>(blank rate table)</em>')
                . '</div>';
        }
        zenx_elite_field('Rate Table(s)',
            $rateLines !== [] ? implode('', $rateLines)
                : '<em>No regions</em>');
        zenx_elite_field('Availability',
            zenx_elite_e(zenx_elite_availability_summary($method)));
?>
</table>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      style="display:inline">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_insert">
<input type="hidden" name="insert_before_ref" value="<?php echo $ref; ?>">
<button type="submit" class="btn btn-default btn-sm">Insert</button>
</form>
</details>
</div>
<?php } } ?>
<div class="method-listbar">
<?php echo $paginationHtml(); ?>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      class="method-insert">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_insert">
<button type="submit" class="btn btn-primary">Insert</button>
</form>
</div>
<details class="method-geo">
<summary>Postcode Geolocation Data (<?php echo $geoCount; ?> row(s))</summary>
<p>Geolocation regions measure the distance from the store to the
customer's postcode, which needs postcode coordinates. Import CSV lines
of <code>country,prefix,latitude,longitude</code> (for example
<code>US,62701,39.781,-89.650</code>); existing rows for the same
country/prefix are replaced.</p>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="geo_import">
<textarea class="form-control" name="geo_import" rows="6"
  placeholder="country,prefix,latitude,longitude"></textarea>
<p><button type="submit" class="btn btn-default">Import</button></p>
</form>
<?php if ($geoCount > 0) { ?>
<form method="post" action="<?php echo zenx_elite_e(zenx_elite_url()); ?>"
      onsubmit="return confirm('Clear all postcode geolocation data?');">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="geo_clear">
<button type="submit" class="btn btn-danger btn-sm">Clear All</button>
</form>
<?php } ?>
</details>
<?php
} else {
    /* ---------------- Method Configuration ---------------- */
    $ref = (int)zenx_elite_get('method_ref', '0');
    $method = null;
    if ($ref > 0 && $zenxEliteHasTables) {
        $rows = zenx_elite_rows("SELECT * FROM "
            . zenx_elite_table('methods')
            . " WHERE method_ref = " . $ref . " LIMIT 1");
        $method = $rows[0] ?? null;
    }
    if ($method === null) {
        echo '<div class="alert alert-warning">Method not found. '
            . '<a class="btn btn-default" href="'
            . zenx_elite_e(zenx_elite_url())
            . '">&laquo; Back to Method Management</a></div>';
    } else {
        $regions = zenx_elite_regions_of($ref);
        if ($regions === []) {
            $regions = [['id' => 0, 'admin_title' => '',
                'region_title' => '', 'definition_type' => 'address',
                'countries_postcodes' => '', 'distance' => '',
                'distance_unit' => 'mi', 'table_of_rates' => '',
                'tax_class_id' => 0, 'rates_include_tax' => 0,
                'limit_inclusivity' => 'inclusive',
                'price_includes_tax' => 0,
                'max_package_weight' => '', 'packaging_weights' => '',
                'surcharge' => '', 'surcharge_title' => '',
                'source_country' => '', 'source_postcode' => '']];
        }
        $selections = ['category' => [], 'manufacturer' => [],
            'product' => [], 'custom_field' => []];
        foreach (zenx_elite_selections_of($ref) as $sel) {
            $type = (string)$sel['selection_type'];
            if (isset($selections[$type])) {
                $selections[$type][] = $sel;
            }
        }
        $carrierConfigs = [];
        foreach (zenx_elite_carrier_configs_of($ref) as $config) {
            $carrierConfigs[(int)($config['region_ref'] ?? 0)]
                [strtolower((string)$config['carrier'])] = $config;
        }
        $categoryNames = zenx_elite_category_names();
        $manufacturerNames = zenx_elite_manufacturer_names();
        $taxClasses = zenx_elite_tax_classes();
        $countries = zenx_elite_countries();
        $customField = zenx_elite_custom_field();
        $carriers = zenx_elite_carriers();
        $availabilityMode = (string)($method['availability_mode'] ?? '');
        $dt = static function ($value) {
            $value = trim((string)($value ?? ''));
            return $value === '' ? ''
                : str_replace(' ', 'T', substr($value, 0, 16));
        };
        $tm = static function ($value) {
            return substr(trim((string)($value ?? '')), 0, 5);
        };
?>
<h2>Method Configuration</h2>
<p><a class="btn btn-default" href="<?php
    echo zenx_elite_e(zenx_elite_url()); ?>">&laquo;
Back to Method Management</a></p>
<form method="post" id="zenx-elite-method-form"
      action="<?php echo zenx_elite_e(zenx_elite_url()); ?>">
<?php echo $zenxEliteToken; ?>
<input type="hidden" name="zenx_action" value="method_save">
<input type="hidden" name="method_ref" value="<?php echo $ref; ?>">
<table class="fields">
<?php
        zenx_elite_field('Method Admin Title',
            zenx_elite_input('admin_title', $method['admin_title'] ?? ''),
            'Shown beside the method number in Method Management only; '
            . 'customers never see it.');
        zenx_elite_field('Enabled',
            zenx_elite_check('method_enabled',
                !isset($method['enabled']) || !empty($method['enabled']),
                'Method is enabled (untick to disable - a disabled '
                . 'method never quotes)'),
            'Same as the Disable/Enable button beside the method in '
            . 'Method Management.');
        zenx_elite_field('Method Title',
            zenx_elite_input('method_title', $method['method_title'] ?? ''),
            'Customer-facing title recorded on the order. HTML is '
            . 'allowed. Placement tags: {method_total}, '
            . '{rate_calc_desc}, {surcharge_info}, {region_title}, '
            . '{package_weights_desc}, {method_extra_title}, '
            . '{package_size}, {processing_days}, {ready_date}, '
            . '{processing_info}. Package size and processing info '
            . 'are appended automatically unless placed here or '
            . 'unticked below. Scheduled '
            . 'methods may use date/time specifiers such as %a %d %b '
            . '%H:%M.');
?>
</table>

<div class="panel">
<h3>Source (Ships From)</h3>
<p><small>Where this method's parcels ship from. Applies to every
region and carrier calculator in this method, and Copy Method
duplicates it, so each vendor/drop-ship method carries its own
source. No street address is needed &mdash; city, state and
postcode only (plus Source Country on each calculator). There is
no module-level source setting; blank falls back only to Zen
Cart's core shipping-origin ZIP.</small></p>
<table class="fields">
<?php
        zenx_elite_field('Source City',
            zenx_elite_input('source_city', $method['source_city'] ?? ''),
            'City parcels ship from for this method, e.g. the vendor '
            . 'or distribution centre city.');
        zenx_elite_field('Source State',
            zenx_elite_input('source_state', $method['source_state'] ?? '',
                'style="width:120px"'),
            'State/province code parcels ship from, e.g. FL.');
        zenx_elite_field('Source Postcode/ZIP',
            zenx_elite_input('source_postcode',
                $method['source_postcode'] ?? '', 'style="width:180px"'),
            'Postcode/ZIP parcels ship from for this method. Live '
            . 'carrier rates and distance-from-source regions use it.');
        zenx_elite_field('Processing Days',
            zenx_elite_input('processing_days',
                $method['processing_days'] ?? 0,
                'type="number" min="0" max="365" step="1" '
                . 'style="width:120px"'),
            'Warehouse processing (business) days for every rate '
            . 'on this method - pickup, flat and carrier rates '
            . 'alike. Set once here; the carrier calculators below '
            . 'do not repeat it. Shown as "Processing: N days | '
            . 'Ready by <date>". 0 hides processing display.');
        zenx_elite_field('Show Package Size',
            zenx_elite_check('show_package_size',
                !isset($method['show_package_size'])
                    || !empty($method['show_package_size']),
                'Show package size in rate titles'),
            'Untick to disable the "Package: 20x6x6 in, 4.4 lb" '
            . 'part for this method. The module setting Show '
            . 'Package Size can also turn it off everywhere.');
        zenx_elite_field('Show Processing Days',
            zenx_elite_check('show_processing_days',
                !isset($method['show_processing_days'])
                    || !empty($method['show_processing_days']),
                'Show processing days / ready date in rate titles'),
            'Untick to disable processing display for this method. '
            . 'Processing days of 0 also hides it per rate.');
?>
</table>
</div>

<div class="panel">
<h3>Applicable Categories/Manufacturers/Products</h3>
<p><?php echo zenx_elite_check('fallover', !empty($method['fallover']),
    'Apply this method for all products not covered by another method '
    . '(fallover method)'); ?><br>
<small>A fallover method may also list categories, manufacturers,
products or custom-field values below; those products are then covered
by both this method and any specific method. Without an explicit
listing, a product covered by a specific method is not covered by the
fallover.</small></p>

<h4>Categories</h4>
<ul class="sel-list" id="sel-category-list">
<?php foreach ($selections['category'] as $sel) {
            $id = (int)$sel['selection_id'];
            echo '<li data-id="' . $id . '">'
                . zenx_elite_e($categoryNames[$id]['name'] ?? ('#' . $id))
                . '</li>';
        } ?>
</ul>
<div id="sel-category-inputs">
<?php foreach ($selections['category'] as $sel) {
            echo '<input type="hidden" name="sel_category[]" value="'
                . (int)$sel['selection_id'] . '">';
        } ?>
</div>
<button type="button" class="btn btn-default btn-sm"
  data-popup="category">Insert</button>

<h4>Manufacturers</h4>
<ul class="sel-list" id="sel-manufacturer-list">
<?php foreach ($selections['manufacturer'] as $sel) {
            $id = (int)$sel['selection_id'];
            echo '<li data-id="' . $id . '">'
                . zenx_elite_e($manufacturerNames[$id] ?? ('#' . $id))
                . '</li>';
        } ?>
</ul>
<div id="sel-manufacturer-inputs">
<?php foreach ($selections['manufacturer'] as $sel) {
            echo '<input type="hidden" name="sel_manufacturer[]" value="'
                . (int)$sel['selection_id'] . '">';
        } ?>
</div>
<button type="button" class="btn btn-default btn-sm"
  data-popup="manufacturer">Insert</button>

<h4>Products</h4>
<ul class="sel-list" id="sel-product-list">
<?php foreach ($selections['product'] as $sel) {
            $id = (int)$sel['selection_id'];
            $attrs = trim((string)($sel['attributes_json'] ?? ''));
            echo '<li data-entry="' . zenx_elite_e($id
                . ($attrs !== '' ? '|' . $attrs : '')) . '">'
                . zenx_elite_e(zenx_elite_product_name($id) ?: ('#' . $id))
                . ($attrs !== '' ? ' (exact attribute set)'
                    : ' (all options)')
                . ' <button type="button" class="btn btn-default btn-xs"'
                . ' data-remove-product>Remove</button></li>';
        } ?>
</ul>
<div id="sel-product-inputs">
<?php foreach ($selections['product'] as $sel) {
            $attrs = trim((string)($sel['attributes_json'] ?? ''));
            echo '<input type="hidden" name="sel_product[]" value="'
                . zenx_elite_e((int)$sel['selection_id']
                    . ($attrs !== '' ? '|' . $attrs : '')) . '">';
        } ?>
</div>
<button type="button" class="btn btn-default btn-sm"
  data-popup="product">Insert</button>

<h4>Custom Product Field</h4>
<table class="fields">
<?php
        zenx_elite_field('Custom Product Field Name',
            zenx_elite_input('custom_field_name', $customField['name']),
            'Name of the products-table column whose per-product value '
            . 'assigns products to methods (for example a nullable '
            . 'VARCHAR column). This setting is global: once set, a '
            . 'value selection appears here on every method, and the '
            . 'product edit page offers a dropdown for the field. '
            . 'Leave blank to switch custom-field selection off.');
        zenx_elite_field('Custom Product Field Label',
            zenx_elite_input('custom_field_label',
                trim((string)(zenx_elite_db_cfg('CUSTOM_FIELD_LABEL')
                    ?? ''))),
            'Label shown for this field in this section and on the '
            . 'product edit page. Blank = the field name ('
            . ($customField['name'] !== ''
                ? $customField['name'] : 'column name') . ').');
?>
</table>
<?php if ($customField['name'] !== '') { ?>
<h4><?php echo zenx_elite_e($customField['label']); ?> values</h4>
<p><small>Products whose <?php echo zenx_elite_e($customField['label']); ?>
value is listed here are covered by this method. Insert adds a value;
the same values appear in the product edit dropdown.</small></p>
<ul class="sel-list" id="sel-custom-list">
<?php foreach ($selections['custom_field'] as $sel) {
            $value = (string)$sel['selection_value'];
            echo '<li data-id="' . zenx_elite_e($value) . '">'
                . zenx_elite_e($customField['values'][$value] ?? $value)
                . '</li>';
        } ?>
</ul>
<div id="sel-custom-inputs">
<?php foreach ($selections['custom_field'] as $sel) {
            echo '<input type="hidden" name="sel_custom[]" value="'
                . zenx_elite_e($sel['selection_value']) . '">';
        } ?>
</div>
<button type="button" class="btn btn-default btn-sm"
  data-popup="custom">Insert</button>
<?php } ?>
</div>

<?php foreach ($regions as $i => $region) {
            $regionId = (int)($region['id'] ?? 0);
            $prefix = 'regions[' . $i . ']';
            $definitionType = (string)($region['definition_type'] ?? 'address');
?>
<div class="panel">
<h3>Region <?php echo $i + 1;
            echo trim((string)($region['admin_title'] ?? '')) !== ''
                ? ' — ' . zenx_elite_e($region['admin_title']) : ''; ?></h3>
<p>
<button type="submit" class="btn btn-default btn-sm" name="op"
  value="region_insert_above:<?php echo $i; ?>">Insert Region Above</button>
<button type="submit" class="btn btn-default btn-sm" name="op"
  value="region_move_up:<?php echo $i; ?>"<?php
    echo $i === 0 ? ' disabled' : ''; ?>>Move Up</button>
<button type="submit" class="btn btn-default btn-sm" name="op"
  value="region_move_down:<?php echo $i; ?>"<?php
    echo $i === count($regions) - 1 ? ' disabled' : ''; ?>>Move Down</button>
<button type="submit" class="btn btn-danger btn-sm" name="op"
  value="region_delete:<?php echo $i; ?>"
  onclick="return confirm('Delete this region?');">Delete Region</button>
</p>
<input type="hidden" name="<?php echo $prefix; ?>[id]"
  value="<?php echo $regionId; ?>">
<table class="fields">
<?php
            zenx_elite_field('Region Admin Title',
                zenx_elite_input($prefix . '[admin_title]',
                    $region['admin_title'] ?? ''),
                'Shown beside the region number here only.');
            zenx_elite_field('Region Title',
                zenx_elite_input($prefix . '[region_title]',
                    $region['region_title'] ?? ''),
                'Pickup location: shown automatically after the '
                . 'method title (e.g. Pickup at Vendor Warehouse - '
                . 'Shelbyville), or place it yourself with the '
                . '{region_title} tag in the Method Title.');
            zenx_elite_field('Definition Method',
                zenx_elite_radio($prefix . '[definition_type]', 'address',
                    $definitionType, 'Address Matching')
                . '<br>'
                . zenx_elite_radio($prefix . '[definition_type]',
                    'geolocation', $definitionType, 'Geolocation'));
            zenx_elite_field('Countries/Postcodes',
                zenx_elite_input($prefix . '[countries_postcodes]',
                    $region['countries_postcodes'] ?? ''),
                'Address Matching: comma-separated terms, any term '
                . 'matches — country code (US), country:postcode prefix '
                . '(GB:BT), country:range (US:980-994), mixed terms '
                . '(US:75-79,MX). Prefix a term with ! to exclude it; '
                . 'exclusions must come before the catch-all '
                . '(!US,!CA,*). * matches any address. The first '
                . 'matching region wins, so put specific regions before '
                . 'general ones.');
            zenx_elite_field('Radius Centre City',
                zenx_elite_input($prefix . '[source_city]',
                    $region['source_city'] ?? ''),
                'Geolocation only: this region\'s own radius centre '
                . '(e.g. a vendor branch). One method can carry '
                . 'several radius regions, each measuring from its '
                . 'own centre. Blank = the method Source above.');
            zenx_elite_field('Radius Centre State',
                zenx_elite_input($prefix . '[source_state]',
                    $region['source_state'] ?? '',
                    'style="width:80px"'));
            zenx_elite_field('Radius Centre Postcode',
                zenx_elite_input($prefix . '[source_postcode]',
                    $region['source_postcode'] ?? '',
                    'style="width:140px"'),
                'Postcode coordinates for the centre and the '
                . 'destination come from Postcode Geolocation Data '
                . 'on Method Management.');
            zenx_elite_field('Distance From Radius Centre',
                zenx_elite_input($prefix . '[distance]',
                    $region['distance'] ?? '', 'style="width:140px"')
                . ' ' . zenx_elite_select($prefix . '[distance_unit]',
                    ['mi' => 'miles', 'km' => 'kilometres'],
                    $region['distance_unit'] ?? 'mi',
                    'style="width:160px;display:inline-block"'),
                'Geolocation only: addresses within this distance of '
                . 'this region\'s radius centre match this region. '
                . 'First matching region wins.');
            zenx_elite_field('Table of Rates',
                '<textarea class="form-control" rows="3" name="'
                . $prefix . '[table_of_rates]">'
                . zenx_elite_e($region['table_of_rates'] ?? '')
                . '</textarea>',
                'Comma-separated limit:rate bands inside a calculation '
                . 'tag: &lt;weight&gt;, &lt;price&gt;, &lt;numitems&gt;, '
                . '&lt;totalorderprice&gt;, &lt;length&gt;, &lt;width&gt; '
                . 'or &lt;height&gt; (tables may nest). Length/width/'
                . 'height are the contents dimensions in inches, '
                . 'longest/middle/shortest side, before Box Manager '
                . 'chooses a carton - e.g. with Rate Limits '
                . 'Inclusivity set to Exclusive, '
                . '&lt;length&gt;0-11:usps,11-*:ups&lt;/length&gt; '
                . 'sends contents under 11 in long by USPS '
                . '(Priority Mail envelope) and contents 11 in or '
                . 'longer by UPS, no 11.01 needed; nest '
                . 'length/width/height to test '
                . 'a full envelope fit. Products with no dimensions '
                . 'entered never match a low dimension band. Limits '
                . 'are a maximum, a min-max range, or * for catch-all. '
                . 'Carrier flags in every matching band quote; for '
                . 'flat rates the first matching band wins, and no '
                . 'match makes the method unavailable. Rates may be '
                . 'flat, a percentage, '
                . 'flat+percentage, a block [size:rate], a combination '
                . '(band:rate)(band:rate), with min/max suffixes. '
                . 'Message flags: contact (checkout blocked) and '
                . 'contact_after_order (priced zero, message shown). '
                . 'Carrier flags: ups, usps, fedex, freight. '
                . 'Individual rates: products_table_value[column].');
            zenx_elite_field('Tax Class',
                zenx_elite_select($prefix . '[tax_class_id]', $taxClasses,
                    (int)($region['tax_class_id'] ?? 0)),
                'All methods that can combine for one address must use '
                . 'the same tax class.');
            zenx_elite_field('Rates Include Tax',
                zenx_elite_check($prefix . '[rates_include_tax]',
                    !empty($region['rates_include_tax']),
                    'Entered rates and surcharge include tax'));
            // Blank is the pre-existing converted-band behaviour
            // (upper limit included, lower limit excluded except
            // 0), kept only so existing regions do not change
            // when this page is saved. It is not Inclusive, so
            // it must never share that label.
            $limitInclusivityOptions =
                (($region['limit_inclusivity'] ?? '') === ''
                    ? ['' => 'Default (existing bands)'] : [])
                + ['inclusive' => 'Inclusive',
                   'exclusive' => 'Exclusive'];
            zenx_elite_field('Rate Limits Inclusivity',
                zenx_elite_select($prefix . '[limit_inclusivity]',
                    $limitInclusivityOptions,
                    $region['limit_inclusivity'] ?? ''),
                'Exclusive: the upper limit hands over to the next '
                . 'band - 0-11 then 11-* needs no 11.01, and exactly '
                . '11 matches only the 11-* band (a 100-200 band '
                . 'covers 100.000 to 199.999). Inclusive: both ends '
                . 'count, so exactly 11 matches both 0-11 and 11-* '
                . '(carrier flags in both bands quote; the first '
                . 'flat rate wins). Default (existing bands) keeps '
                . 'converted regions as they were: upper limit '
                . 'included, lower limit excluded except 0.');
            zenx_elite_field('Total Up Price Including Tax',
                zenx_elite_check($prefix . '[price_includes_tax]',
                    !empty($region['price_includes_tax']),
                    'Include product tax in price limit comparisons'));
            zenx_elite_field('Maximum Weight Per Package',
                zenx_elite_input($prefix . '[max_package_weight]',
                    $region['max_package_weight'] ?? '',
                    'style="width:140px"'),
                'Blank or 0 = one package. Otherwise the applicable '
                . 'products are split into the fewest packages possible '
                . '(packaging weight counts) and each package is rated '
                . 'separately.');
            zenx_elite_field('Packaging Weights',
                zenx_elite_input($prefix . '[packaging_weights]',
                    $region['packaging_weights'] ?? ''),
                'Added per package before rating, e.g. 0-4:0.3, *:5%. '
                . 'Counts toward package splitting, surcharge weight '
                . 'and carrier quoted weight.');
            zenx_elite_field('Surcharge/Discount',
                zenx_elite_input($prefix . '[surcharge]',
                    $region['surcharge'] ?? ''),
                'Added to (or, when negative, deducted from) the rate '
                . 'after calculation; never applied when no band '
                . 'matched. A flat amount, a percentage, bands, or a '
                . 'wrapped table keyed by &lt;price&gt;, '
                . '&lt;numitems&gt;, &lt;totalorderprice&gt;, '
                . '&lt;length&gt;, &lt;width&gt;, &lt;height&gt;, '
                . '&lt;shipping&gt; (the calculated rate), '
                . '&lt;weight&gt; or &lt;numpackages&gt;. This is also '
                . 'the handling / extra-charge mechanism.');
            zenx_elite_field('Surcharge/Discount Title',
                zenx_elite_input($prefix . '[surcharge_title]',
                    $region['surcharge_title'] ?? ''),
                'Must contain {surcharge_amount}; replaces the default '
                . 'surcharge wording in {surcharge_info}.');
?>
</table>
<?php foreach ($carriers as $carrier => $def) {
                // Legacy method-level rows (region_ref = 0) are the
                // converted calculator configs; the rating engine
                // falls back to them, so the panel must show them
                // too or they look unconfigured and never save.
                $config = $carrierConfigs[$regionId][$carrier]
                    ?? $carrierConfigs[0][$carrier] ?? null;
                $cp = $prefix . '[carrier][' . $carrier . ']';
                $json = [];
                if ($config !== null
                    && trim((string)($config['config_json'] ?? '')) !== '') {
                    $decoded = json_decode(
                        (string)$config['config_json'], true);
                    $json = is_array($decoded) ? $decoded : [];
                }
                $selectedServices = $config !== null
                    ? array_filter(array_map('trim', explode(',',
                        (string)($config['services'] ?? ''))))
                    : [];
                $knownServices = array_keys($def['services']);
                $customServices = array_diff($selectedServices,
                    $knownServices);
                $flagUsed = (bool)preg_match('/(^|[:,(])\s*'
                    . $def['flag'] . '\b/i',
                    (string)($region['table_of_rates'] ?? ''));
?>
<details<?php echo ($config !== null || $flagUsed) ? ' open' : ''; ?>>
<summary><strong><?php echo zenx_elite_e($def['title']); ?></strong>
<?php echo $flagUsed ? ' (rate flag "' . $def['flag']
    . '" used in this region)'
    : ($config !== null
        ? ' <span style="color:#b00020;font-weight:bold;">'
            . '(configured, but rate flag "' . $def['flag']
            . '" is not in this region\'s Table of Rates - '
            . 'it will not quote until a band returns :'
            . $def['flag'] . ')</span>'
        : ''); ?></summary>
<table class="fields">
<?php
                zenx_elite_field('Use ' . strtoupper($carrier)
                        . ' Calculator',
                    zenx_elite_check($cp . '[enabled]',
                        $config !== null,
                        'Configure this calculator for this region'),
                    'The calculator is invoked only when a rate band '
                    . 'in the Table of Rates above returns the "'
                    . $def['flag'] . '" flag - ticking this box alone '
                    . 'does not add it. To offer several carriers in '
                    . 'one band, repeat the band per carrier, e.g. '
                    . '&lt;totalorderprice&gt;0-100:usps,0-100:ups,'
                    . '0-100:fedex&lt;/totalorderprice&gt;. Account '
                    . 'credentials are entered once on the module edit '
                    . 'screen (Modules &gt; Shipping); they are never '
                    . 'stored here.');
                zenx_elite_field('Source Country',
                    zenx_elite_select($cp . '[source_country]', $countries,
                        strtoupper((string)($json['source_country']
                            ?? $region['source_country'] ?? ''))),
                    'Country parcels ship from for this calculator. '
                    . 'Blank = Zen Cart shipping-origin country.');
                $methodSourceText = trim(implode(' ', array_filter([
                    trim((string)($method['source_city'] ?? '')) !== ''
                        ? trim((string)$method['source_city']) . ',' : '',
                    trim((string)($method['source_state'] ?? '')),
                    trim((string)($method['source_postcode'] ?? '')),
                ])));
                zenx_elite_field('Source City/State/Postcode',
                    zenx_elite_e($methodSourceText !== ''
                        ? $methodSourceText
                        : 'Not set on this method'),
                    'Set once for the whole method in Source (Ships '
                    . 'From) at the top of this page; every calculator '
                    . 'in the method rates from there. No street '
                    . 'address is needed.');
                if ($def['services'] !== []) {
                    $serviceChecks = '';
                    foreach ($def['services'] as $code => $label) {
                        $serviceChecks .= zenx_elite_check(
                            $cp . '[services][]',
                            in_array($code, $selectedServices, true),
                            $label, $code) . '<br>';
                    }
                    zenx_elite_field('Services To Be Quoted For',
                        $serviceChecks,
                        'Each selected service the carrier returns '
                        . 'becomes a separate checkout option, named by '
                        . 'the {method_extra_title} placement tag. None '
                        . 'selected = module default services.');
                    zenx_elite_field('Additional Service Codes',
                        zenx_elite_input($cp . '[services_custom]',
                            implode(',', $customServices)),
                        'Comma-separated carrier service codes not listed '
                        . 'above.');
                } else {
                    zenx_elite_field('Services To Be Quoted For',
                        zenx_elite_input($cp . '[services_custom]',
                            implode(',', $selectedServices)),
                        'Comma-separated freight carrier SCAC codes '
                        . 'to offer; blank = the Rate Type setting for '
                        . 'the selected Rate Source (cheapest carrier, '
                        . 'or all carriers).');
                }
                if ($def['pickup_options'] !== []) {
                    zenx_elite_field($def['pickup_label'],
                        zenx_elite_select($cp . '[pickup_type]',
                            $def['pickup_options'],
                            $json['pickup_type'] ?? ''));
                }
                if ($carrier === 'fedex') {
                    zenx_elite_field('Packaging Type',
                        zenx_elite_select($cp . '[packaging_type]', [
                            '' => '-- module default --',
                            'YOUR_PACKAGING' => 'Your Packaging',
                            'FEDEX_ENVELOPE' => 'FedEx Envelope',
                            'FEDEX_PAK' => 'FedEx Pak',
                            'FEDEX_BOX' => 'FedEx Box',
                            'FEDEX_TUBE' => 'FedEx Tube',
                            'FEDEX_10KG_BOX' => 'FedEx 10kg Box',
                            'FEDEX_25KG_BOX' => 'FedEx 25kg Box',
                        ], $json['packaging_type'] ?? ''));
                    zenx_elite_field('Saturday Delivery',
                        zenx_elite_check($cp . '[saturday]',
                            !empty($json['saturday']),
                            'Allow Saturday-delivery quoting'));
                }
                if ($carrier === 'freight') {
                    zenx_elite_field('Freight Class',
                        zenx_elite_input($cp . '[freight_class]',
                            $json['freight_class'] ?? '',
                            'style="width:120px"'),
                        'Default freight class for this region; blank = '
                        . 'per-product/module class.');
                    zenx_elite_field('Liftgate Delivery',
                        zenx_elite_check($cp . '[liftgate]',
                            !empty($json['liftgate']),
                            'Quote with liftgate delivery'));
                    zenx_elite_field('Origin Liftgate Pickup',
                        zenx_elite_check($cp . '[origin_liftgate]',
                            !empty($json['origin_liftgate']),
                            'Pickup at the method source needs a liftgate'));
                    zenx_elite_field('Delivery Location',
                        zenx_elite_select($cp . '[delivery_location]', [
                            '' => '-- module default --',
                            'Residence' => 'Residence',
                            'Commercial - No Dock' => 'Commercial - No Dock',
                            'Commercial - With Dock' => 'Commercial - With Dock',
                            'Construction Site' => 'Construction Site',
                            'Terminal Pickup' => 'Terminal Pickup',
                        ], $json['delivery_location'] ?? ''),
                        'Freight delivery-location type for this '
                        . 'region; blank = module default. Residential '
                        . 'Delivery below can still force residence/'
                        . 'commercial when this is blank.');
                    zenx_elite_field('Inside Delivery',
                        zenx_elite_check($cp . '[inside_delivery]',
                            !empty($json['inside_delivery']),
                            'Quote with inside delivery'));
                }
                if ($def['negotiated_label'] !== '') {
                    zenx_elite_field($def['negotiated_label'],
                        zenx_elite_check($cp . '[negotiated]',
                            !empty($json['negotiated_rates']),
                            'Use account rates for this calculator'));
                }
                zenx_elite_field('Residential Delivery',
                    zenx_elite_select($cp . '[residential]', [
                        'inherit' => 'As entered by the customer',
                        'yes' => 'Always residential',
                        'no' => 'Always commercial',
                    ], $json['residential'] ?? 'inherit'));
                zenx_elite_field('Declared Value',
                    zenx_elite_input($cp . '[declared_value]',
                        $json['declared_value'] ?? '',
                        'style="width:140px"'),
                    'Per package; blank = module default. Carrier '
                    . 'declared-value fees may apply.');
                zenx_elite_field('Delivery Confirmation',
                    zenx_elite_select($cp . '[signature]', [
                        '' => '-- module default --',
                        'inherit' => 'Module default',
                        'none' => 'None',
                        'delivery' => 'Delivery confirmation',
                        'signature' => 'Signature required',
                        'adult_signature' => 'Adult signature required',
                    ], $json['signature'] ?? ''));
?>
</table>
</details>
<?php } ?>
</div>
<?php } ?>
<p><button type="submit" class="btn btn-default" name="op"
  value="region_insert_end">Insert Region</button></p>

<div class="panel">
<h3>Method Availability Scheduling</h3>
<p>
<?php echo zenx_elite_radio('availability_mode', '', $availabilityMode,
    'Always Available'); ?><br>
<?php echo zenx_elite_radio('availability_mode', 'once',
    $availabilityMode, 'Once Only'); ?><br>
<?php echo zenx_elite_radio('availability_mode', 'weekly',
    $availabilityMode, 'Recurring'); ?>
</p>
<div data-availability="once">
<table class="fields">
<?php
        zenx_elite_field('Availability Start',
            zenx_elite_input('availability_start',
                $dt($method['availability_start'] ?? ''),
                'type="datetime-local" style="width:240px"'),
            'Optional; blank = available immediately.');
        zenx_elite_field('Availability End',
            zenx_elite_input('availability_end',
                $dt($method['availability_end'] ?? ''),
                'type="datetime-local" style="width:240px"'),
            'Required for Once Only.');
?>
</table>
</div>
<div data-availability="weekly">
<table class="fields">
<?php
        zenx_elite_field('Weekly Start Day/Time',
            zenx_elite_select('weekly_start_day', zenx_elite_day_options(),
                $method['weekly_start_day'] ?? '',
                'style="width:160px;display:inline-block"')
            . ' ' . zenx_elite_input('weekly_start_time',
                $tm($method['weekly_start_time'] ?? ''),
                'type="time" style="width:130px;display:inline-block"'),
            'With a start day/time the method is offered only inside '
            . 'that weekly window. Leave blank for cut-off only, which '
            . 'repeats weekly and can be offered several weeks ahead.');
        zenx_elite_field('Weekly Cut-off Day/Time',
            zenx_elite_select('weekly_cutoff_day',
                zenx_elite_day_options(),
                $method['weekly_cutoff_day'] ?? '',
                'style="width:160px;display:inline-block"')
            . ' ' . zenx_elite_input('weekly_cutoff_time',
                $tm($method['weekly_cutoff_time'] ?? ''),
                'type="time" style="width:130px;display:inline-block"'));
?>
</table>
</div>
<div data-availability="limited">
<table class="fields">
<?php
        zenx_elite_field('Method Usage Limit',
            zenx_elite_input('usage_limit', $method['usage_limit'] ?? '',
                'style="width:120px"'),
            'Maximum completed orders in the availability period '
            . '(per weekly window for Recurring). Blank or 0 = no '
            . 'limit.');
?>
</table>
</div>
<small>All scheduling is evaluated in store time; use Compensate for
Server Time on the module edit screen if the server clock differs.</small>
</div>

<div class="panel" id="zenx-elite-shipping-scheduling">
<h3>Method Shipping Scheduling</h3>
<div data-availability="once">
<table class="fields">
<?php
        zenx_elite_field('Shipping Date/Time',
            zenx_elite_input('shipping_datetime',
                $dt($method['shipping_datetime'] ?? ''),
                'type="datetime-local" style="width:240px"'),
            'The expected shipping date/time, recorded on the order. '
            . 'Use date/time specifiers in the Method Title to show '
            . 'it to the customer.');
?>
</table>
</div>
<div data-availability="weekly">
<table class="fields">
<?php
        zenx_elite_field('Weekly Shipping Day/Time',
            zenx_elite_select('weekly_shipping_day',
                zenx_elite_day_options(),
                $method['weekly_shipping_day'] ?? '',
                'style="width:160px;display:inline-block"')
            . ' ' . zenx_elite_input('weekly_shipping_time',
                $tm($method['weekly_shipping_time'] ?? ''),
                'type="time" style="width:130px;display:inline-block"'));
        zenx_elite_field('Number of Weeks to Show',
            zenx_elite_input('weeks_to_show',
                $method['weeks_to_show'] ?? 1, 'style="width:120px"'),
            'Cut-off-only Recurring methods repeat as one option per '
            . 'week for this many weeks; the customer picks the week. '
            . 'Do not give two methods the same shipping date/time in '
            . 'a week — offset them by a minute.');
?>
</table>
</div>
</div>

<p>
<button type="submit" class="btn btn-primary" name="op" value="save">Save</button>
<a class="btn btn-default" href="<?php
    echo zenx_elite_e(zenx_elite_url()); ?>">&laquo;
Back to Method Management</a>
</p>
</form>

<!-- Selection popups -->
<dialog id="zenx-elite-popup-category">
<h3>Category Selection</h3>
<p><input type="search" class="form-control" data-filter
  placeholder="Filter categories"></p>
<div class="popup-list">
<?php $selectedCats = array_map(
            static fn($s) => (int)$s['selection_id'],
            $selections['category']);
        foreach ($categoryNames as $id => $cat) { ?>
<label data-name="<?php echo zenx_elite_e(strtolower($cat['name'])); ?>">
<input type="checkbox" value="<?php echo $id; ?>"
  data-label="<?php echo zenx_elite_e($cat['name']); ?>"<?php
    echo in_array($id, $selectedCats, true) ? ' checked' : ''; ?>>
<?php echo zenx_elite_e($cat['name']); ?></label>
<?php } ?>
</div>
<p><button type="button" class="btn btn-primary"
  data-confirm="category">Insert</button>
<button type="button" class="btn btn-default"
  data-cancel>Cancel</button></p>
</dialog>

<dialog id="zenx-elite-popup-manufacturer">
<h3>Manufacturer Selection</h3>
<p><input type="search" class="form-control" data-filter
  placeholder="Filter manufacturers"></p>
<div class="popup-list">
<?php $selectedMans = array_map(
            static fn($s) => (int)$s['selection_id'],
            $selections['manufacturer']);
        foreach ($manufacturerNames as $id => $name) { ?>
<label data-name="<?php echo zenx_elite_e(strtolower($name)); ?>">
<input type="checkbox" value="<?php echo $id; ?>"
  data-label="<?php echo zenx_elite_e($name); ?>"<?php
    echo in_array($id, $selectedMans, true) ? ' checked' : ''; ?>>
<?php echo zenx_elite_e($name); ?></label>
<?php } ?>
</div>
<p><button type="button" class="btn btn-primary"
  data-confirm="manufacturer">Insert</button>
<button type="button" class="btn btn-default"
  data-cancel>Cancel</button></p>
</dialog>

<?php if ($customField['name'] !== '') { ?>
<dialog id="zenx-elite-popup-custom">
<h3><?php echo zenx_elite_e($customField['label']); ?> Selection</h3>
<p><input type="search" class="form-control" data-filter
  placeholder="Filter values"></p>
<div class="popup-list">
<?php $selectedCustom = array_map(
            static fn($s) => (string)$s['selection_value'],
            $selections['custom_field']);
        foreach ($customField['values'] as $value => $title) { ?>
<label data-name="<?php echo zenx_elite_e(strtolower($title)); ?>">
<input type="checkbox" value="<?php echo zenx_elite_e($value); ?>"
  data-label="<?php echo zenx_elite_e($title); ?>"<?php
    echo in_array((string)$value, $selectedCustom, true)
        ? ' checked' : ''; ?>>
<?php echo zenx_elite_e($title); ?></label>
<?php } ?>
</div>
<p><button type="button" class="btn btn-primary"
  data-confirm="custom">Insert</button>
<button type="button" class="btn btn-default"
  data-cancel>Cancel</button></p>
</dialog>
<?php } ?>

<dialog id="zenx-elite-popup-product">
<h3>Product Selection</h3>
<p><label>Category<br>
<select class="form-control" id="zenx-elite-product-category">
<option value="">-- select a category --</option>
<?php foreach ($categoryNames as $id => $cat) { ?>
<option value="<?php echo $id; ?>"><?php
    echo zenx_elite_e($cat['name']); ?></option>
<?php } ?>
</select></label></p>
<p><label>Product<br>
<select class="form-control" id="zenx-elite-product-product" size="8">
</select></label></p>
<div id="zenx-elite-product-attributes"></div>
<p><label style="font-weight:normal">
<input type="checkbox" id="zenx-elite-product-all-options" checked>
Apply For All Product Options</label></p>
<p><button type="button" class="btn btn-primary"
  id="zenx-elite-product-confirm">Insert</button>
<button type="button" class="btn btn-default"
  data-cancel>Cancel</button></p>
</dialog>

<script>
(function () {
  var base = <?php echo json_encode(zenx_elite_url(),
      JSON_UNESCAPED_SLASHES); ?>;
  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',
        "'":'&#39;'}[c];
    });
  }
  // Availability / shipping scheduling visibility.
  function syncScheduling() {
    var mode = '';
    document.querySelectorAll('input[name="availability_mode"]')
      .forEach(function (r) { if (r.checked) { mode = r.value; } });
    document.querySelectorAll('[data-availability]').forEach(function (el) {
      var want = el.getAttribute('data-availability');
      el.style.display = (want === mode
        || (want === 'limited' && mode !== '')) ? '' : 'none';
    });
    var ship = document.getElementById('zenx-elite-shipping-scheduling');
    if (ship) { ship.style.display = mode === '' ? 'none' : ''; }
  }
  document.querySelectorAll('input[name="availability_mode"]')
    .forEach(function (r) { r.addEventListener('change', syncScheduling); });
  syncScheduling();

  // Checkbox selection popups (categories / manufacturers / values).
  var kinds = {
    category: ['sel-category-list', 'sel-category-inputs', 'sel_category[]'],
    manufacturer: ['sel-manufacturer-list', 'sel-manufacturer-inputs',
      'sel_manufacturer[]'],
    custom: ['sel-custom-list', 'sel-custom-inputs', 'sel_custom[]']
  };
  document.querySelectorAll('[data-popup]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var dlg = document.getElementById(
        'zenx-elite-popup-' + btn.getAttribute('data-popup'));
      if (dlg && dlg.showModal) { dlg.showModal(); }
    });
  });
  document.querySelectorAll('dialog [data-cancel]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      btn.closest('dialog').close();
    });
  });
  document.querySelectorAll('dialog [data-filter]').forEach(function (input) {
    input.addEventListener('input', function () {
      var q = input.value.toLowerCase();
      input.closest('dialog').querySelectorAll('.popup-list label')
        .forEach(function (label) {
          label.style.display = label.getAttribute('data-name')
            .indexOf(q) === -1 ? 'none' : '';
        });
    });
  });
  document.querySelectorAll('dialog [data-confirm]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var kind = btn.getAttribute('data-confirm');
      var dlg = btn.closest('dialog');
      var list = document.getElementById(kinds[kind][0]);
      var inputs = document.getElementById(kinds[kind][1]);
      list.innerHTML = '';
      inputs.innerHTML = '';
      dlg.querySelectorAll('.popup-list input[type="checkbox"]:checked')
        .forEach(function (box) {
          var li = document.createElement('li');
          li.textContent = box.getAttribute('data-label');
          list.appendChild(li);
          var hidden = document.createElement('input');
          hidden.type = 'hidden';
          hidden.name = kinds[kind][2];
          hidden.value = box.value;
          inputs.appendChild(hidden);
        });
      dlg.close();
    });
  });

  // Product selection popup: category -> product -> attribute set.
  var catSel = document.getElementById('zenx-elite-product-category');
  var prodSel = document.getElementById('zenx-elite-product-product');
  var attrBox = document.getElementById('zenx-elite-product-attributes');
  var allOptions = document.getElementById('zenx-elite-product-all-options');
  if (catSel) {
    catSel.addEventListener('change', function () {
      prodSel.innerHTML = '';
      attrBox.innerHTML = '';
      if (!catSel.value) { return; }
      fetch(base + (base.indexOf('?') === -1 ? '?' : '&')
          + 'ajax=products&categories_id='
          + encodeURIComponent(catSel.value),
          {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (products) {
          products.forEach(function (p) {
            var opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.name
              + (p.model ? ' (' + p.model + ')' : '');
            opt.setAttribute('data-name', p.name);
            prodSel.appendChild(opt);
          });
        });
    });
    prodSel.addEventListener('change', function () {
      attrBox.innerHTML = '';
      if (!prodSel.value) { return; }
      fetch(base + (base.indexOf('?') === -1 ? '?' : '&')
          + 'ajax=attributes&products_id='
          + encodeURIComponent(prodSel.value),
          {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (options) {
          options.forEach(function (option) {
            var p = document.createElement('p');
            var html = '<label>' + esc(option.name) + '<br>'
              + '<select class="form-control" data-option="'
              + option.id + '"><option value="">-- select --</option>';
            option.values.forEach(function (v) {
              html += '<option value="' + v.id + '">'
                + esc(v.name) + '</option>';
            });
            p.innerHTML = html + '</select></label>';
            attrBox.appendChild(p);
          });
        });
    });
    document.getElementById('zenx-elite-product-confirm')
      .addEventListener('click', function () {
        if (!prodSel.value) { return; }
        var entry = prodSel.value;
        var label = prodSel.options[prodSel.selectedIndex]
          .getAttribute('data-name') || ('#' + prodSel.value);
        if (!allOptions.checked) {
          var attrs = {};
          var complete = true;
          attrBox.querySelectorAll('select[data-option]')
            .forEach(function (sel) {
              if (!sel.value) { complete = false; }
              attrs[sel.getAttribute('data-option')] = parseInt(sel.value, 10);
            });
          if (!complete && Object.keys(attrs).length > 0) {
            alert('Choose a value for every option, or tick '
              + '"Apply For All Product Options".');
            return;
          }
          if (Object.keys(attrs).length > 0) {
            entry += '|' + JSON.stringify(attrs);
            label += ' (exact attribute set)';
          } else {
            label += ' (all options)';
          }
        } else {
          label += ' (all options)';
        }
        var list = document.getElementById('sel-product-list');
        var inputs = document.getElementById('sel-product-inputs');
        var li = document.createElement('li');
        li.setAttribute('data-entry', entry);
        li.innerHTML = esc(label)
          + ' <button type="button" class="btn btn-default btn-xs"'
          + ' data-remove-product>Remove</button>';
        list.appendChild(li);
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'sel_product[]';
        hidden.value = entry;
        inputs.appendChild(hidden);
        document.getElementById('zenx-elite-popup-product').close();
      });
  }
  document.getElementById('sel-product-list')
    .addEventListener('click', function (event) {
      var btn = event.target.closest('[data-remove-product]');
      if (!btn) { return; }
      var li = btn.closest('li');
      var entry = li.getAttribute('data-entry');
      li.remove();
      document.querySelectorAll('#sel-product-inputs input')
        .forEach(function (input) {
          if (input.value === entry) { input.remove(); }
        });
    });
})();
</script>
<?php
    }
}
?>
</div>
<script>
/* Typing guard (2026-12-19 report: "doesn't let me type anything,
   can't undo, can't backspace" on Method Management). Nothing in
   Elite intercepts keys, so clear any stuck state that makes the
   page inert -- a modal dialog left open, an inert/readonly/
   disabled attribute, the admin skin's pending/sidebar overlay --
   and shield keystrokes in Elite fields from global admin
   shortcut handlers. Default typing/backspace/undo is untouched:
   we only stop propagation, never preventDefault. */
(function () {
  function editable(el) {
    return el && el.closest && el.closest('.zenx-elite') &&
      /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) &&
      el.type !== 'hidden' && el.type !== 'checkbox' &&
      el.type !== 'radio' && el.type !== 'submit' &&
      el.type !== 'button';
  }
  function clearStuck() {
    document.documentElement.classList.remove('zenx-pending');
    if (window.innerWidth > 991) {
      document.body.classList.remove('zenx-sidebar-open');
    }
    var scrim = document.getElementById('zenx-scrim');
    if (scrim && window.innerWidth > 991) { scrim.style.display = 'none'; }
    document.querySelectorAll('.zenx-elite dialog[open]')
      .forEach(function (d) { try { d.close(); } catch (e) {} });
    document.querySelectorAll('.zenx-elite [inert]')
      .forEach(function (el) { el.removeAttribute('inert'); });
    document.querySelectorAll(
      '.zenx-elite input, .zenx-elite textarea, .zenx-elite select')
      .forEach(function (el) {
        if (!editable(el)) { return; }
        el.removeAttribute('readonly');
        el.disabled = false;
      });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', clearStuck);
  } else {
    clearStuck();
  }
  window.addEventListener('load', clearStuck);
  var root = document.querySelector('.zenx-elite');
  if (!root) { return; }
  ['keydown', 'keypress', 'keyup'].forEach(function (type) {
    root.addEventListener(type, function (ev) {
      if (editable(ev.target)) { ev.stopPropagation(); }
    }, true);
  });
  root.addEventListener('click', function (ev) {
    if (editable(ev.target) && ev.target.tagName !== 'SELECT' &&
        document.activeElement !== ev.target) {
      ev.target.focus();
    }
  }, true);
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
