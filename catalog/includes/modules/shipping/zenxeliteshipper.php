<?php
/**
 * zenX Elite Shipper for Zen Cart — v1.1.0
 *
 * A method/region shipping engine with a classic
 * method-and-region configuration model: unlimited ordered
 * methods, each with an admin title, a customer title, product
 * applicability (category / manufacturer / product + attribute
 * set / custom product field value, or fallover for everything
 * not assigned elsewhere), ordered first-match regions, and
 * availability + shipping scheduling with usage limits.
 * Multi-shipment carts name every shipment and where it ships
 * from; Mixed Cart Combinations = curated (default) keeps the
 * cheapest pickup/shipped pattern per shipment instead of the
 * full cross product, = all offers every viable combination.
 *
 * Regions are defined by address matching (country ISO codes,
 * country:postcode prefixes and ranges, negators, rest-of-world
 * wildcard) or by distance-from-store geolocation. Each region
 * carries its own rate table and settings: tax class, rates
 * include tax, limit inclusivity, price-including-tax totalling,
 * maximum weight per package (least-packages splitting),
 * packaging-weight table, surcharge/discount table with custom
 * title, and calculator source country/postcode.
 *
 * Rate tables key on <weight>, <price>, <numitems>,
 * <totalorderprice>, <length>, <width> or <height>, nest inside
 * each other, and support flat,
 * percentage, flat+percentage, block and combination (cumulative
 * tier) rates, min/max on any rate, the contact (blocks
 * checkout) and contact_after_order (completes at $0 for that
 * leg) message flags including numbered variants,
 * products_table_value[column] individual rates, and live
 * carrier flags: ups, usps and fedex invoke the carrier
 * calculators (per-region source country/postcode, services to
 * quote for, pickup/drop-off type, account vs list rates,
 * residential, declared value, signature). The Rate Source
 * switch in the module settings chooses where live parcel rates
 * come from: direct with the store's own carrier credentials,
 * or ShipStation v2 with a ShipStation API key. With no
 * credentials entered for the chosen source a carrier flag
 * simply yields no rate. Markup/handling/extra charges are expressed
 * as region surcharge tables; free shipping is a zero rate.
 *
 * One deliberate addition beyond that model: a minimal freight
 * rate flag. `freight` in a rate table invokes a freight
 * calculator hook (see freightCarrierRates()); no freight
 * provider is bundled, so with none configured the flag yields
 * no rate and a debug note. There is no delivery-location
 * picker and no vendor-origin routing.
 *
 * Elite is a separate module from zenX Shipping, with its own
 * identity throughout: module code zenxeliteshipper,
 * MODULE_SHIPPING_ZENXELITESHIPPER_* settings,
 * zenx_elite_shipping_* tables and its own language defines, so
 * both modules install and run side by side. Field names differ
 * from any legacy shipping schema. Quote only: this module does not purchase labels,
 * provide tracking, or book freight.
 *
 * @license GNU General Public License v2.0
 */

class zenxeliteshipper extends base
{
    public $code;
    public $title;
    public $description;
    public $icon;
    public $enabled;
    public $sort_order;
    public $tax_class;
    public $tax_basis;
    public $quotes = [];
    protected $_check;
    private $_zenxTables = null;
    private $_columnCache = [];
    private $_tableCache = [];
    private $_coreOriginCountry = null;
    private static $_directTokens = [];
    private static $_addressClassifications = [];
    private $_shipstationCarriers = null;
    private $_shipstationFreightProviderId = null;

    public function __construct()
    {
        $this->code = 'zenxeliteshipper';
        $this->title = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_TITLE')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_TITLE : 'zenX Elite Shipper';
        $this->description = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DESCRIPTION')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DESCRIPTION : '';
        $this->sort_order = defined('MODULE_SHIPPING_ZENXELITESHIPPER_SORT_ORDER')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_SORT_ORDER : null;
        if ($this->sort_order === null) {
            return;
        }
        $this->icon = '';
        $this->tax_class = (int)$this->cfg('TAX_CLASS', '0');
        $this->tax_basis = $this->cfg('TAX_BASIS', 'Shipping');
        $this->enabled = $this->cfg('STATUS') === 'True';
        if ($this->enabled && function_exists('zen_get_shipping_enabled')) {
            $this->enabled = zen_get_shipping_enabled($this->code);
        }
        $this->update_status();
    }

    private function cfg(string $suffix, string $default = ''): string
    {
        $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $suffix;
        return defined($key) ? trim((string)constant($key)) : $default;
    }

    private function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    }

    private function esc($value): string
    {
        global $db;
        return $db->prepare_input(is_scalar($value) ? (string)$value : '');
    }

    private function requestScalar(array $source, string $key, string $default = ''): string
    {
        $value = $source[$key] ?? null;
        return is_scalar($value) ? (string)$value : $default;
    }

    private function tableExistsActual(string $table): bool
    {
        global $db;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }
        if (!isset($this->_tableCache[$table])) {
            try {
                $row = $db->Execute(
                    "SELECT TABLE_NAME FROM information_schema.TABLES" .
                    " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                    $this->esc($table) . "' LIMIT 1"
                );
                $this->_tableCache[$table] = !$row->EOF;
            } catch (Throwable $e) {
                $this->_tableCache[$table] = false;
            }
        }
        return $this->_tableCache[$table];
    }

    /**
     * Actual name of a zenX-owned table. Uses DB_PREFIX; on a
     * prefixed store where only a pre-DB_PREFIX unprefixed table
     * exists (and the installer has not adopted it yet), that table
     * keeps being used so existing data is never orphaned.
     * Tables: methods, regions, carrier_configs,
     * method_selections, postcode_geo, method_usage, boxes
     * (Box Manager, incorporated into Elite Shipper) and
     * address_classifications (hashed residential/commercial
     * address-classification cache; no raw address stored).
     */
    private function zenxTable(string $suffix): string
    {
        $allowed = ['methods', 'regions', 'carrier_configs',
            'method_selections', 'postcode_geo', 'method_usage', 'boxes',
            'address_classifications'];
        if (!in_array($suffix, $allowed, true)) {
            throw new InvalidArgumentException('Unknown zenX Elite Shipper table: ' . $suffix);
        }
        $base = 'zenx_elite_shipping_' . $suffix;
        $prefix = $this->dbPrefix();
        if ($prefix === '') {
            return $base;
        }
        $prefixed = $prefix . $base;
        if ($this->tableExistsActual($prefixed) || !$this->tableExistsActual($base)) {
            return $prefixed;
        }
        return $base;
    }

    private function columnExists(string $table, string $column): bool
    {
        global $db;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)
            || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return false;
        }
        $key = $table . '.' . $column;
        if (!isset($this->_columnCache[$key])) {
            try {
                $row = $db->Execute(
                    "SELECT COLUMN_NAME FROM information_schema.COLUMNS" .
                    " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                    $this->esc($table) . "' AND COLUMN_NAME = '" .
                    $this->esc($column) . "' LIMIT 1"
                );
                $this->_columnCache[$key] = !$row->EOF;
            } catch (Throwable $e) {
                $this->_columnCache[$key] = false;
            }
        }
        return $this->_columnCache[$key];
    }

    private function cfgBool(string $suffix, bool $default = false): bool
    {
        $v = $this->cfg($suffix, $default ? 'True' : 'False');
        return strcasecmp($v, 'True') === 0 || $v === '1';
    }

    private function cfgFloat(string $suffix, float $default = 0.0): float
    {
        $value = $this->cfg($suffix, (string)$default);
        return is_numeric($value) ? (float)$value : $default;
    }

    /**
     * Parse a multi-select setting (Services / Default Services /
     * Carriers). Stored as "code=Label, code=Label" by the admin
     * checkbox picker; plain comma codes from older installs work too.
     */
    private function cfgList(string $suffix, string $default = ''): array
    {
        $out = [];
        foreach (explode(',', strtolower($this->cfg($suffix, $default))) as $entry) {
            $code = trim(explode('=', trim($entry), 2)[0]);
            if ($code !== '' && $code !== '--none--') {
                $out[] = $code;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Evaluate a carrier-rule table of rates.
     *
     * Plain bands are weight bands: "5:usps,5-149.99:ups,150-*:freight"
     * (5 = up to 5, 5-150 = over 5 up to 150, 150-* = 150 and up,
     * * = any). Bands may be wrapped to test another measure and
     * nested, in nested form:
     *   <numitems>3:contact <weight>150-*:freight</weight></numitems>
     *     = 3 items or less: contact the store (no online carrier
     *       quote); more than 3: freight at 150 lb and up, silent
     *       (no carrier from this method) under 150 lb.
     *   <numitems>4-*: <weight>150-*:freight</weight></numitems>
     *     = freight only from 4 items and 150 lb up.
     *   <price>...</price> / <totalorderprice>...</totalorderprice>
     *     test the shipment subtotal the same way.
     *   <length>0-11:usps,11.01-*:ups</length> tests the longest
     *     contents dimension (inches), so an item that fits a
     *     Priority Mail envelope can go USPS by size instead of
     *     by a weight proxy. <width> is the middle contents
     *     dimension and <height> the shortest; nest all three to
     *     test an envelope/package fit. Dimensions are the
     *     contents dimensions before Box Manager chooses a carton
     *     (own-box products use their own dimensions). With
     *     several packages each package is tested separately,
     *     like weight; a shipment-level (freight) table tests
     *     the largest dimension across its packages. Missing
     *     product dimensions never match a low dimension band:
     *     they fall through to an over-limit/catch-all band.
     * A bare nested wrapper after band entries is the else branch:
     * it is evaluated only when no band in its wrapper matched.
     * Actions: ups, fedex, usps, freight, contact,
     * contact_after_order (each optionally followed by a number
     * for a custom language message, e.g. contact1,
     * contact_after_order1), or a flat amount. The legacy action
     * name for freight is still accepted on import and
     * normalised to freight. numitems counts shipment units -
     * area-sold lines count cartons, not area.
     *
     * contact means the customer cannot check out with this
     * shipment at all - no option from this module
     * completes the order; the contact
     * message is shown instead of a rate. contact_after_order
     * lets the customer complete the order: the shipment rate
     * is $0 and the after-order message is shown, so the store
     * finalises shipping after the order is placed.
     *
     * Flat/percentage/block/combination rates follow the same
     * docs: "2.50", "15%" (percent of the wrapper metric:
     * weight, price, numitems, totalorderprice, length, width
     * or height), "5.99+5%"
     * or "25%+2.99", block rate "[0.5:1.50]" (per 0.5 of the
     * metric or part thereof), combination rate
     * "(1-5:8.99)(6-*:125%)" (bands partition the metric in
     * order), and any rate may carry "min 6" / "max 130"
     * (including carrier flags, e.g. "ups min 8.50"). The first
     * matching flat rate in a table is the rate; carrier flags
     * accumulate, so one table can offer UPS and FedEx in the
     * same band (a zenX extension of the one-rate-per-method
     * model). price tests the shipment subtotal;
     * totalorderprice tests the whole cart subtotal.
     *
     * Returns carriers, carrier_min, carrier_max, flat_rate
     * (null when no flat band matched), contact,
     * contact_variant, contact_after_order,
     * contact_after_order_variant, matched,
     * has_carrier_action, has_flat_action, weight bands (for
     * the Priority-fit next carrier) and valid.
     */
    public static function evaluateRateTable(string $rates, array $metrics): array
    {
        $out = ['carriers' => [], 'carrier_min' => [], 'carrier_max' => [],
            'flat_rate' => null, 'contact' => false, 'contact_variant' => '',
            'contact_after_order' => false, 'contact_after_order_variant' => '',
            'matched' => false, 'has_carrier_action' => false,
            'has_flat_action' => false, 'bands' => [], 'valid' => true,
            'rate_calc_desc' => '', 'package_weights_desc' => '',
            'flat_expr' => '', 'flat_metric' => ''];
        $rates = trim($rates);
        if ($rates === '') {
            return $out;
        }
        $metrics = [
            'weight' => (float)($metrics['weight'] ?? 0),
            'numitems' => (float)($metrics['numitems'] ?? 0),
            'price' => (float)($metrics['price'] ?? $metrics['subtotal'] ?? 0),
            'totalorderprice' => (float)($metrics['totalorderprice']
                ?? $metrics['price'] ?? $metrics['subtotal'] ?? 0),
            // Contents dimensions in inches. Zero/missing means
            // unknown, never "fits": use an over-limit sentinel
            // so <length>0-11:usps</length> cannot match a
            // product with no dimensions entered.
            'length' => (float)($metrics['length'] ?? 0) > 0
                ? (float)$metrics['length'] : 999999.0,
            'width' => (float)($metrics['width'] ?? 0) > 0
                ? (float)$metrics['width'] : 999999.0,
            'height' => (float)($metrics['height'] ?? 0) > 0
                ? (float)$metrics['height'] : 999999.0,
            // Surcharge tables may test the shipping rate itself
            // and/or the package count.
            'shipping' => (float)($metrics['shipping'] ?? 0),
            'numpackages' => (float)($metrics['numpackages'] ?? 1),
            // products_table_value[column]: pre-summed per-unit
            // values for the applicable products, by column.
            'product_values' => is_array($metrics['product_values'] ?? null)
                ? $metrics['product_values'] : [],
            'package_weights' => is_array($metrics['package_weights'] ?? null)
                ? array_values($metrics['package_weights']) : [],
            'limit_inclusivity' => strtolower(trim((string)(
                $metrics['limit_inclusivity'] ?? ''))),
        ];
        if ($metrics['package_weights'] !== []) {
            $unit = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT')
                ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT : 'lb';
            $parts = [];
            foreach ($metrics['package_weights'] as $w) {
                $parts[] = rtrim(rtrim(number_format((float)$w, 2), '0'), '.')
                    . ' ' . $unit;
            }
            $out['package_weights_desc'] = count($parts) . ' x ('
                . implode(', ', $parts) . ')';
        }
        self::evalRateSequence($rates, 'weight', $metrics, $out);
        if (!empty($out['contact']) || !empty($out['contact_after_order'])) {
            // Contact (and contact-after-order) in this method
            // wins over its own carrier bands (e.g. an
            // overlapping 3:contact / 3-*:freight pair at
            // exactly 3 items): contact blocks checkout,
            // contact_after_order rates $0 - neither quotes a
            // carrier for this shipment.
            $out['carriers'] = [];
            $out['flat_rate'] = null;
        }
        if (!empty($out['contact'])) {
            // The stronger flag wins if both matched.
            $out['contact_after_order'] = false;
            $out['contact_after_order_variant'] = '';
        }
        $out['carriers'] = array_keys($out['carriers']);
        return $out;
    }

    public static function validateRateTable(string $rates): bool
    {
        if (trim($rates) === '') {
            return true;
        }
        $result = self::evaluateRateTable($rates,
            ['weight' => 1, 'numitems' => 1, 'price' => 1,
             'length' => 1, 'width' => 1, 'height' => 1]);
        return !empty($result['valid']);
    }

    private static function rateBandMatches(
        float $value, string $low, string $high, string $inclusivity = ''
    ): bool {
        if ($low === '*') {
            return true;
        }
        if ($inclusivity === 'inclusive') {
            // Both ends inclusive: 100-200 covers 100 and 200;
            // a single limit 5 covers up to and including 5.
            if ($high === '') {
                return $value <= (float)$low;
            }
            if ($high === '*') {
                return $value >= (float)$low;
            }
            return $value >= (float)$low && $value <= (float)$high;
        }
        if ($inclusivity === 'exclusive') {
            // Upper end exclusive (contiguous bands hand over at
            // the boundary), lower end inclusive.
            if ($high === '') {
                return $value < (float)$low;
            }
            if ($high === '*') {
                return $value >= (float)$low;
            }
            return $value >= (float)$low && $value < (float)$high;
        }
        // Legacy zenX bands (blank inclusivity, existing data):
        if ($high === '') {
            return $value <= (float)$low; // "3:contact" = 3 or less
        }
        if ($high === '*') {
            return $value >= (float)$low; // "150-*" = 150 and up
        }
        // "5-150" = over 5, up to 150; a 0 low is inclusive so
        // "0-100" still matches a $0 / 0-item shipment.
        return ((float)$low <= 0.0 ? $value >= 0.0 : $value > (float)$low)
            && $value <= (float)$high;
    }

    private static function rateWrapperEnd(string $s, int $start): ?array
    {
        if (!preg_match('/\G<(numitems|weight|price|totalorderprice|length|width|height|shipping|numpackages)>/i',
                $s, $m, 0, $start)) {
            return null;
        }
        $tag = strtolower($m[1]);
        $stack = [$tag];
        $pos = $start + strlen($m[0]);
        while (preg_match('/<(\/?)(numitems|weight|price|totalorderprice|length|width|height|shipping|numpackages)>/i',
                $s, $mm, PREG_OFFSET_CAPTURE, $pos)) {
            $at = $mm[0][1];
            $name = strtolower($mm[2][0]);
            if ($mm[1][0] === '/') {
                if (end($stack) !== $name) {
                    return null; // mismatched close tag
                }
                array_pop($stack);
                if ($stack === []) {
                    return ['tag' => $tag,
                        'inner' => substr($s, $start + strlen($m[0]),
                            $at - $start - strlen($m[0])),
                        'end' => $at + strlen($mm[0][0])];
                }
            } else {
                $stack[] = $name;
            }
            $pos = $at + strlen($mm[0][0]);
        }
        return null;
    }

    /**
     * Value of a simple rate expression against a metric:
     * "2.50", "15%", "5.99+5%", "25%+2.99", "[0.5:1.50]"
     * (block rate). Null when the expression is not one.
     */
    private static function simpleRateValue(string $expr, float $metric): ?float
    {
        $expr = trim($expr);
        if (preg_match('/^\[\s*([0-9]*\.?[0-9]+)\s*:\s*(-?[0-9]*\.?[0-9]+)\s*\]$/',
                $expr, $m)) {
            $block = (float)$m[1];
            if ($block <= 0) {
                return null;
            }
            return ceil($metric / $block) * (float)$m[2];
        }
        $total = 0.0;
        // Signed terms, so discounts work: "-10%", "2.99-5%",
        // "-2.50+5%" as well as the usual flat+percent forms.
        if (!preg_match_all('/[+-]?[^+-]+/', $expr, $terms)) {
            return null;
        }
        foreach ($terms[0] as $part) {
            $part = trim($part);
            if (preg_match('/^([+-]?[0-9]*\.?[0-9]+)%$/', $part, $m)) {
                $total += $metric * (float)$m[1] / 100;
            } elseif (is_numeric($part)) {
                $total += (float)$part;
            } else {
                return null;
            }
        }
        return $total;
    }

    /**
     * Parse one rate expression at $start: a carrier/contact
     * flag, a flat/percentage/block rate, or a combination rate
     * "(1-5:8.99)(6-*:125%)" whose bands partition the metric
     * in order (flat part charged once per band entered,
     * percentage part on that band's slice). Any rate may end
     * with "min X" and/or "max X". Returns action, value
     * (flat rates), min, max and end offset; null if invalid.
     */
    private static function parseRateExpression(
        string $s, int $start, float $metric, array $metrics = []
    ): ?array {
        $rest = substr($s, $start);
        $action = 'flat';
        $value = null;
        $len = 0;
        $unavailable = false;
        if (preg_match('/\Gproducts_table_value\[([A-Za-z0-9_]+)\]/i', $rest, $m)) {
            // Individual per-product rate column, pre-summed over
            // the applicable products (per unit) by the caller.
            $column = $m[1];
            $len = strlen($m[0]);
            if (isset($metrics['product_values'])
                && is_array($metrics['product_values'])
                && array_key_exists($column, $metrics['product_values'])
                && $metrics['product_values'][$column] !== null) {
                $value = (float)$metrics['product_values'][$column];
            } else {
                $unavailable = true; // no value: method unavailable
            }
        } elseif (false) {
        }
        elseif (str_starts_with($rest, '(')) {
            // Combination rate: one or more (limits:rate) bands.
            $covered = 0.0;
            $total = 0.0;
            $pos = 0;
            $bands = 0;
            while (preg_match('/\G\(\s*(\*|[0-9]*\.?[0-9]+)(?:\s*-\s*(\*|[0-9]*\.?[0-9]+))?\s*:\s*([^()]+)\)/',
                    $rest, $m, 0, $pos)) {
                $low = $m[1];
                $high = $m[2] ?? '';
                $bandHigh = $low === '*' ? PHP_FLOAT_MAX
                    : ($high === '' ? (float)$low
                        : ($high === '*' ? PHP_FLOAT_MAX : (float)$high));
                $slice = max(0.0, min($metric, $bandHigh) - $covered);
                if ($slice > 0) {
                    // Percentage parts price this band's slice;
                    // flat parts charge once for entering it.
                    $bandValue = self::simpleRateValue(trim($m[3]), $slice);
                    if ($bandValue === null) {
                        return null;
                    }
                    $total += $bandValue;
                } elseif (self::simpleRateValue(trim($m[3]), 0.0) === null) {
                    return null; // still validate unentered bands
                }
                $covered = max($covered, $bandHigh);
                $pos += strlen($m[0]);
                $bands++;
            }
            if ($bands === 0) {
                return null;
            }
            if ($metric > $covered + 0.000000001) {
                // The combination's own top limit caps the rate:
                // above it this band gives no rate at all (the
                // method is unavailable), it does not charge the
                // capped total. E.g. (5-10:150%)(10-30:125%)
                // prices up to 30; at 31 there is no rate.
                $unavailable = true;
                $value = null;
            } else {
                $value = $total;
            }
            $len = $pos;
        } elseif (preg_match('/\G\[[^\]]+\]/', $rest, $m)) {
            $value = self::simpleRateValue($m[0], $metric);
            if ($value === null) {
                return null;
            }
            $len = strlen($m[0]);
        } elseif (preg_match('/\G[A-Za-z][A-Za-z0-9_]*/', $rest, $m)) {
            $action = strtolower($m[0]);
            $len = strlen($m[0]);
        } elseif (preg_match('/\G[+-]?[0-9]*\.?[0-9]+(?:%|\s*[+-]\s*[0-9]*\.?[0-9]+%?)*/',
                $rest, $m)) {
            $value = self::simpleRateValue($m[0], $metric);
            if ($value === null) {
                return null;
            }
            $len = strlen($m[0]);
        } else {
            return null;
        }
        $min = null;
        $max = null;
        while (preg_match('/\G\s+(min|max)\s+(-?[0-9]*\.?[0-9]+)/i',
                $rest, $m, 0, $len)) {
            if (strtolower($m[1]) === 'min') {
                $min = (float)$m[2];
            } else {
                $max = (float)$m[2];
            }
            $len += strlen($m[0]);
        }
        if ($value !== null) {
            if ($min !== null) {
                $value = max($value, $min);
            }
            if ($max !== null) {
                $value = min($value, $max);
            }
        }
        return ['action' => $action, 'value' => $value,
            'min' => $min, 'max' => $max, 'end' => $start + $len,
            'expr' => substr($s, $start, $len),
            'unavailable' => $unavailable];
    }

    private static function evalRateSequence(
        string $s, string $metric, array $metrics, array &$out
    ): void {
        $len = strlen($s);
        $i = 0;
        $bandMatched = false;
        $hasBand = false;
        $elseBranches = [];
        while ($i < $len) {
            while ($i < $len && (ctype_space($s[$i]) || $s[$i] === ','
                    || $s[$i] === ';')) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            if ($s[$i] === '<') {
                $wrap = self::rateWrapperEnd($s, $i);
                if ($wrap === null) {
                    $out['valid'] = false;
                    return;
                }
                $elseBranches[] = $wrap;
                $i = $wrap['end'];
                continue;
            }
            if (!preg_match('/\G(\*|[0-9]*\.?[0-9]+)(?:\s*-\s*(\*|[0-9]*\.?[0-9]+))?\s*:\s*/',
                    $s, $m, 0, $i)) {
                $out['valid'] = false;
                return;
            }
            $hasBand = true;
            $low = $m[1];
            $high = $m[2] ?? '';
            $i += strlen($m[0]);
            $matched = self::rateBandMatches(
                (float)($metrics[$metric] ?? 0), $low, $high,
                (string)($metrics['limit_inclusivity'] ?? ''));
            if ($i < $len && $s[$i] === '<') {
                $wrap = self::rateWrapperEnd($s, $i);
                if ($wrap === null) {
                    $out['valid'] = false;
                    return;
                }
                if ($matched) {
                    $bandMatched = true;
                    $out['matched'] = true;
                    self::evalRateSequence($wrap['inner'], $wrap['tag'],
                        $metrics, $out);
                } else {
                    // Still record carrier actions inside a gated
                    // wrapper so callers know this is a carrier
                    // method even when the gate is closed.
                    $probe = ['carriers' => [], 'contact' => false,
                        'contact_variant' => '', 'contact_after_order' => false,
                        'contact_after_order_variant' => '', 'matched' => false,
                        'has_carrier_action' => false, 'has_flat_action' => false,
                        'carrier_min' => [], 'carrier_max' => [],
                        'flat_rate' => null, 'bands' => [], 'valid' => true];
                    self::evalRateSequence($wrap['inner'], $wrap['tag'],
                        $metrics, $probe);
                    $out['has_carrier_action'] = $out['has_carrier_action']
                        || $probe['has_carrier_action'];
                    $out['has_flat_action'] = $out['has_flat_action']
                        || $probe['has_flat_action'];
                    $out['valid'] = $out['valid'] && $probe['valid'];
                }
                $i = $wrap['end'];
                continue;
            }
            $expr = self::parseRateExpression($s, $i,
                (float)($metrics[$metric] ?? 0), $metrics);
            if ($expr === null) {
                $out['valid'] = false;
                return;
            }
            $i = $expr['end'];
            $action = $expr['action'];
            if ($action === 'freightquote') {
                $action = 'freight'; // legacy action name
            }
            if (in_array($action, ['ups', 'fedex', 'usps', 'freight'], true)) {
                $out['has_carrier_action'] = true;
                if ($metric === 'weight') {
                    $out['bands'][] = [
                        'carrier' => $action,
                        'start' => ($low === '*' || $high === '')
                            ? 0.0 : (float)$low,
                        'in_band' => $matched,
                    ];
                }
                if ($matched) {
                    $out['carriers'][$action] = true;
                    if ($expr['min'] !== null) {
                        $out['carrier_min'][$action] = max(
                            $out['carrier_min'][$action] ?? 0.0, $expr['min']);
                    }
                    if ($expr['max'] !== null) {
                        $out['carrier_max'][$action] = min(
                            $out['carrier_max'][$action] ?? PHP_FLOAT_MAX,
                            $expr['max']);
                    }
                }
            } elseif (preg_match('/^contact(\d*)$/', $action, $cm)) {
                if ($matched && empty($out['contact'])) {
                    $out['contact'] = true;
                    $out['contact_variant'] = $cm[1];
                }
            } elseif (preg_match('/^contact_after_order(\d*)$/', $action, $cm)) {
                if ($matched && empty($out['contact_after_order'])) {
                    $out['contact_after_order'] = true;
                    $out['contact_after_order_variant'] = $cm[1];
                }
            } elseif ($action === 'flat') {
                $out['has_flat_action'] = true;
                // First matching flat rate in the table is the
                // rate (docs: first set of limits to match). A
                // products_table_value with no value leaves the
                // method unavailable (flat_rate stays null).
                if ($matched && $out['flat_rate'] === null
                    && empty($expr['unavailable']) && $expr['value'] !== null) {
                    $out['flat_rate'] = round($expr['value'], 2);
                    $out['flat_expr'] = (string)($expr['expr'] ?? '');
                    $out['flat_metric'] = $metric;
                    $metricValue = (float)($metrics[$metric] ?? 0);
                    $unit = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT')
                        ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT : 'lb';
                    $metricText = rtrim(rtrim(
                        number_format($metricValue, 2), '0'), '.');
                    $out['rate_calc_desc'] = $metric === 'weight'
                        ? $metricText . ' ' . $unit . ' : '
                            . $out['flat_expr']
                        : (in_array($metric,
                                ['length', 'width', 'height'], true)
                            ? $metric . ' ' . $metricText . ' in : '
                                . $out['flat_expr']
                            : $metric . ' ' . $metricText . ' : '
                                . $out['flat_expr']);
                }
            } else {
                $out['valid'] = false;
                return;
            }
            if ($matched) {
                $bandMatched = true;
                $out['matched'] = true;
            }
        }
        // Bare wrappers are the else branch when band entries are
        // present; with no bands they simply evaluate.
        if (!$hasBand || !$bandMatched) {
            foreach ($elseBranches as $wrap) {
                self::evalRateSequence($wrap['inner'], $wrap['tag'],
                    $metrics, $out);
            }
        } else {
            foreach ($elseBranches as $wrap) {
                $probe = ['carriers' => [], 'contact' => false,
                    'contact_variant' => '', 'contact_after_order' => false,
                    'contact_after_order_variant' => '', 'matched' => false,
                    'has_carrier_action' => false, 'has_flat_action' => false,
                    'carrier_min' => [], 'carrier_max' => [],
                    'flat_rate' => null, 'bands' => [], 'valid' => true];
                self::evalRateSequence($wrap['inner'], $wrap['tag'],
                    $metrics, $probe);
                $out['has_carrier_action'] = $out['has_carrier_action']
                    || $probe['has_carrier_action'];
                $out['has_flat_action'] = $out['has_flat_action']
                    || $probe['has_flat_action'];
                $out['valid'] = $out['valid'] && $probe['valid'];
            }
        }
    }

    public function update_status()
    {
        global $order, $db;
        if (!$this->enabled || (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG === true)) {
            return;
        }
        $zone = (int)$this->cfg('ZONE', '0');
        if ($zone > 0 && isset($order->delivery['country']['id'])) {
            $check = $db->Execute(
                "SELECT zone_id FROM " . TABLE_ZONES_TO_GEO_ZONES .
                " WHERE geo_zone_id = " . $zone .
                " AND zone_country_id = " . (int)$order->delivery['country']['id']
            );
            $ok = false;
            while (!$check->EOF) {
                if ((int)$check->fields['zone_id'] < 1
                    || (int)$check->fields['zone_id'] === (int)($order->delivery['zone_id'] ?? 0)) {
                    $ok = true;
                    break;
                }
                $check->MoveNext();
            }
            if (!$ok) {
                $this->enabled = false;
            }
        }
    }

    private function debugLog(string $title, $data = ''): void
    {
        if (strtolower($this->cfg('DEBUG_OUTPUT', 'off')) !== 'extended') {
            return;
        }
        $dir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : sys_get_temp_dir();
        $body = is_string($data) ? $data : json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @file_put_contents(
            $dir . '/zenxeliteshipper_debug.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $title . "\n" . $body . "\n\n",
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * Core store origin fallback. There is deliberately no
     * module-level Store Source setting: source city/state/
     * postcode live on each method (see methodOrigin()). Only
     * Zen Cart's own store name and shipping-origin ZIP/country
     * remain as a last-resort fallback for a method whose source
     * fields are still blank. No street address is ever needed
     * or used for the source: city/state/postcode/country only.
     */
    public function storeOrigin(): array
    {
        $origin = [
            'name' => defined('STORE_NAME')
                && trim((string)STORE_NAME) !== ''
                ? trim((string)STORE_NAME) : 'Store',
            'address' => '',
            'city' => '',
            'state' => '',
            'postcode' => defined('SHIPPING_ORIGIN_ZIP')
                ? trim((string)SHIPPING_ORIGIN_ZIP) : '',
            'country' => $this->coreOriginCountry(),
            'source' => 'Zen Cart shipping origin',
        ];
        $origin['label'] = trim($origin['state'] . ' ' . $origin['postcode']);
        return $origin;
    }

    private function coreOriginCountry(): string
    {
        if ($this->_coreOriginCountry !== null) {
            return $this->_coreOriginCountry;
        }
        $raw = defined('SHIPPING_ORIGIN_COUNTRY')
            ? trim((string)SHIPPING_ORIGIN_COUNTRY) : '';
        if (preg_match('/^[A-Za-z]{2}$/', $raw)) {
            return $this->_coreOriginCountry = strtoupper($raw);
        }
        if (preg_match('/^\d+$/', $raw)) {
            global $db;
            $table = defined('TABLE_COUNTRIES')
                ? TABLE_COUNTRIES : $this->dbPrefix() . 'countries';
            try {
                $row = $db->Execute(
                    "SELECT countries_iso_code_2 FROM " . $table
                    . " WHERE countries_id = " . (int)$raw . " LIMIT 1");
                if (!$row->EOF
                    && preg_match('/^[A-Za-z]{2}$/',
                        trim((string)$row->fields['countries_iso_code_2']))) {
                    return $this->_coreOriginCountry = strtoupper(
                        trim((string)$row->fields['countries_iso_code_2']));
                }
            } catch (Throwable $e) {
            }
        }
        return $this->_coreOriginCountry = 'US';
    }

    /**
     * Method source (ships-from) city/state/postcode. These live
     * on the method, so every region and carrier calculator in
     * that method rates from the same place and Copy Method
     * duplicates them. Blank fields fall back only to Zen
     * Cart's core shipping-origin ZIP/country; there is no
     * module-level source setting and no source street address
     * anywhere -- rating uses city/state/postcode/country only.
     */
    public function methodOrigin(array $method): array
    {
        $origin = $this->storeOrigin();
        $city = trim((string)($method['source_city'] ?? ''));
        $state = strtoupper(trim((string)($method['source_state'] ?? '')));
        $postcode = trim((string)($method['source_postcode'] ?? ''));
        if ($city === '' && $state === '' && $postcode === '') {
            return $origin;
        }
        if ($city !== '') {
            $origin['city'] = $city;
        }
        if ($state !== '') {
            $origin['state'] = $state;
        }
        if ($postcode !== '') {
            $origin['postcode'] = $postcode;
        }
        $origin['address'] = '';
        $origin['source'] = 'method source';
        $origin['label'] = trim(($origin['city'] !== '' ? $origin['city'] . ', ' : '')
            . $origin['state'] . ' ' . $origin['postcode']);
        return $origin;
    }

    private function zenxTablesExist(): bool
    {
        global $db;
        if ($this->_zenxTables !== null) {
            return $this->_zenxTables;
        }
        $this->_zenxTables = false;
        try {
            $names = array_map(fn($suffix) => "'" . $this->esc($this->zenxTable($suffix)) . "'",
                ['methods', 'regions', 'carrier_configs', 'method_selections']);
            $row = $db->Execute(
                "SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()" .
                " AND TABLE_NAME IN (" . implode(',', $names) . ")"
            );
            $this->_zenxTables = !$row->EOF && (int)$row->fields['c'] >= 4;
        } catch (Throwable $e) {
            $this->_zenxTables = false;
        }
        return $this->_zenxTables;
    }

    private function defaultServicesForCarrier(string $carrier): array
    {
        return [
            'ups' => ['ups_ground'],
            'fedex' => ['fedex_ground', 'fedex_home_delivery'],
            'usps' => ['usps_ground_advantage', 'usps_priority_mail'],
            'freight' => [],
        ][$carrier] ?? [];
    }

    private function normalizeKey(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);
        return trim(preg_replace('/\s+/', ' ', (string)$value));
    }

    /**
     * Postcode token: exact, prefix (GB:BT, GB:EX), numeric or
     * alphanumeric range (34650-34660, US:980-994 prefix range,
     * GB:PA20-49) or wildcard (346*, BT*).
     */
    private function postcodeTokenMatches(
        string $token, string $zip, string $country = ''
    ): bool {
        $country = strtoupper(trim($country));
        // Per-country compared part (documented postcode shapes):
        // US first 5 (ZIP+4 ignored), CA FSA (first 3), PT first
        // 4, NL digits only, country prefixes stripped for
        // DK/EE/LV/LT/SI, hyphens stripped for PL/BR.
        if ($country === 'US') {
            $zip = substr(preg_replace('/[^0-9]/', '', $zip), 0, 5);
        } elseif ($country === 'CA') {
            $zip = substr(strtoupper(preg_replace('/\s+/', '', $zip)), 0, 3);
            if (!str_contains($token, '*') && !str_contains($token, '-')) {
                $token = substr(strtoupper(preg_replace('/\s+/', '', $token)), 0, 3);
            }
        } elseif ($country === 'PT') {
            $zip = substr(preg_replace('/[^0-9]/', '', $zip), 0, 4);
        } elseif ($country === 'NL') {
            $zip = preg_replace('/[^0-9]/', '', $zip);
            if (preg_match('/[A-Za-z]/', $token)) {
                return false; // letters in a NL definition never match
            }
        } elseif (in_array($country, ['DK', 'EE', 'LV', 'LT', 'SI'], true)) {
            $zip = preg_replace('/^' . $country . '-?/i', '', trim($zip));
        } elseif (in_array($country, ['PL', 'BR'], true)) {
            $zip = str_replace('-', '', $zip);
        } elseif ($country === 'IE') {
            // Dublin districts only: "Dublin 1" / "Dublin".
            $want = $this->normalizeKey($token);
            $have = $this->normalizeKey($zip);
            return $want !== '' && ($have === $want
                || str_starts_with($have, $want . ' '));
        }
        $token = strtoupper(preg_replace('/\s+/', '', trim($token)));
        $zip = strtoupper(preg_replace('/\s+/', '', trim($zip)));
        if ($token === '' || $zip === '') {
            return false;
        }
        if ($token === '*') {
            return true;
        }
        if (str_contains($token, '*')) {
            $pattern = '/^' . str_replace('\*', '.*', preg_quote($token, '/')) . '$/';
            return (bool)preg_match($pattern, $zip);
        }
        if (preg_match('/^([A-Z0-9]+)-([A-Z0-9]+)$/', $token, $m)) {
            $low = $m[1];
            $high = $m[2];
            // PA20-49: the high end inherits the alpha prefix.
            if (strlen($high) < strlen($low)
                && preg_match('/^([A-Z]+)([0-9]+)$/', $low, $lm)
                && ctype_digit($high)) {
                $high = $lm[1] . str_pad($high, strlen($lm[2]), '0', STR_PAD_LEFT);
            }
            // Compare the same-length prefix of the postcode, so
            // 980-994 matches 98023 and PA20-PA49 matches PA234FT.
            $prefix = substr($zip, 0, strlen($low));
            if (strlen($prefix) < strlen($low)) {
                return false;
            }
            if (ctype_digit($low) && ctype_digit($high) && ctype_digit($prefix)) {
                return (int)$prefix >= (int)$low && (int)$prefix <= (int)$high;
            }
            return strcmp($prefix, $low) >= 0 && strcmp($prefix, $high) <= 0;
        }
        if ($token === $zip) {
            return true;
        }
        // Alpha / alphanumeric prefix token: BT covers BT1 2AB,
        // EX covers EX4 ... (exact full postcodes matched above).
        if (preg_match('/^[A-Z][A-Z0-9]*$/', $token)
            && str_starts_with($zip, $token)) {
            return true;
        }
        return false;
    }

    /**
     * Address-matching region definition: comma-separated terms,
     * any term matches subject to negators. Terms are whole
     * country ISO codes (US), groups (US,CA,MX),
     * country:postcode-prefix (GB:BT), country:range
     * (GB:PA20-49, US:980-994), mixed terms (US:75-79,MX),
     * negators (!US, GB:!BT — a negator only carves out when it
     * precedes the matching catch-all) and the rest-of-world
     * wildcard (*, e.g. !US,!CA,*). An empty definition matches
     * every address. Postcode parsing is per country (see
     * postcodeTokenMatches()).
     */
    public function regionMatches(string $definition, array $dest): bool
    {
        $definition = trim($definition);
        if ($definition === '') {
            return true;
        }
        $zip = strtoupper(trim((string)($dest['postcode'] ?? '')));
        $country = strtoupper(trim((string)($dest['country'] ?? 'US')));
        $countries = []; // [code, order]
        $postcodes = []; // [value, gate, order]
        $excluded = []; // [kind, value, gate, order]
        $order = 0;
        foreach (explode(',', $definition) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $order++;
            $negate = false;
            if ($entry[0] === '!') {
                $negate = true;
                $entry = trim(substr($entry, 1));
            }
            if ($entry === '*') {
                if ($negate) {
                    $excluded[] = ['country', '*', '', $order];
                } else {
                    $countries[] = ['*', $order];
                }
                continue;
            }
            if (preg_match('/^country:([A-Za-z]{2})$/i', $entry, $m)) {
                if ($negate) {
                    $excluded[] = ['country', strtoupper($m[1]), '', $order];
                } else {
                    $countries[] = [strtoupper($m[1]), $order];
                }
                continue;
            }
            if (preg_match('/^([A-Za-z]{2}):(.+)$/', $entry, $m)) {
                // "US:62701" = country gate + postcode;
                // "GB:!BT" negates that postcode prefix in GB.
                $gate = strtoupper($m[1]);
                $value = trim($m[2]);
                if (str_starts_with($value, '!')) {
                    $negate = true;
                    $value = trim(substr($value, 1));
                }
                if ($negate) {
                    $excluded[] = ['postcode', $value, $gate, $order];
                } else {
                    $countries[] = [$gate, $order];
                    $postcodes[] = [$value, $gate, $order];
                }
                continue;
            }
            if (preg_match('/^[A-Za-z]{2}$/', $entry)) {
                if ($negate) {
                    $excluded[] = ['country', strtoupper($entry), '', $order];
                } else {
                    $countries[] = [strtoupper($entry), $order];
                }
                continue;
            }
            // Bare postcode term, matched in the destination country.
            if ($negate) {
                $excluded[] = ['postcode', $entry, '', $order];
            } else {
                $postcodes[] = [$entry, '', $order];
            }
        }
        $countryCodes = array_map(static fn($c) => $c[0], $countries);
        if ($countries !== [] && !in_array('*', $countryCodes, true)
            && !in_array($country, $countryCodes, true)) {
            return false;
        }
        // First match wins: find the earliest positive entry that
        // covers this address, then only exclusions placed BEFORE
        // it can carve the address back out. A catch-all placed
        // first ("GB,GB:!BT") therefore never excludes, while
        // "GB:!BT,GB" and "!US,!CA,*" do.
        $positiveOrder = null;
        foreach ($postcodes as [$value, $gate, $entryOrder]) {
            if ($gate !== '' && strcasecmp($gate, $country) !== 0) {
                continue;
            }
            if ($this->postcodeTokenMatches($value, $zip,
                    $gate !== '' ? $gate : $country)
                && ($positiveOrder === null || $entryOrder < $positiveOrder)) {
                $positiveOrder = $entryOrder;
            }
        }
        if ($postcodes === []) {
            foreach ($countries as [$code, $entryOrder]) {
                if (($code === '*' || strcasecmp($code, $country) === 0)
                    && ($positiveOrder === null
                        || $entryOrder < $positiveOrder)) {
                    $positiveOrder = $entryOrder;
                }
            }
            if ($positiveOrder === null && $countries === []) {
                // Exclusions only, e.g. "!US": everywhere else.
                $positiveOrder = PHP_INT_MAX;
            }
        }
        if ($positiveOrder === null) {
            return false;
        }
        foreach ($excluded as [$kind, $value, $gate, $entryOrder]) {
            if ($entryOrder > $positiveOrder) {
                continue; // placed after the match: never excludes
            }
            if ($gate !== '' && strcasecmp($gate, $country) !== 0) {
                continue;
            }
            $hit = $kind === 'country'
                ? ($value === '*' || strcasecmp($value, $country) === 0)
                : $this->postcodeTokenMatches($value, $zip,
                    $gate !== '' ? $gate : $country);
            if ($hit) {
                return false;
            }
        }
        return true;
    }

    /**
     * Region-row match: address definition, or geolocation
     * distance from the store postcode when the region is defined
     * that way. Coordinates come from zenx_elite_shipping_postcode_geo
     * (longest postcode-prefix match); without coordinates for
     * either end the region does not match (debug explains).
     */
    public function regionRowMatches(array $region, array $dest, array $method = []): bool
    {
        $type = strtolower(trim((string)($region['definition_type'] ?? '')));
        $distance = $region['distance'] ?? null;
        if ($type === 'geolocation'
            || ($distance !== null && $distance !== '' && (float)$distance > 0)) {
            if ($distance === null || $distance === '' || (float)$distance <= 0) {
                return false;
            }
            $storeCountry = strtoupper(trim((string)(
                $region['source_country'] ?? '')))
                ?: $this->coreOriginCountry();
            // A region's own source postcode is its radius centre,
            // so one method can carry several radius regions
            // (e.g. five vendor branches), each measuring from
            // itself. Blank falls back to the method source.
            $storePostcode = trim((string)($region['source_postcode'] ?? ''))
                ?: trim((string)($method['source_postcode'] ?? ''))
                ?: (defined('SHIPPING_ORIGIN_ZIP')
                    ? trim((string)SHIPPING_ORIGIN_ZIP) : '');
            $destCountry = strtoupper(trim((string)($dest['country'] ?? 'US')));
            if ($storePostcode === '' || $destCountry !== $storeCountry) {
                $this->debugLog('Geolocation region skipped',
                    'store postcode/country not usable for destination');
                return false;
            }
            $from = $this->postcodeCoordinates($storeCountry, $storePostcode);
            $to = $this->postcodeCoordinates($destCountry,
                (string)($dest['postcode'] ?? ''));
            if ($from === null || $to === null) {
                $this->debugLog('Geolocation region skipped',
                    'no postcode_geo coordinates for store or destination');
                return false;
            }
            $unit = strtolower(trim((string)($region['distance_unit'] ?? '')));
            if ($unit === '') {
                $unit = in_array($storeCountry, ['US', 'GB'], true) ? 'mi' : 'km';
            }
            $actual = self::geoDistance($from[0], $from[1], $to[0], $to[1], $unit);
            return $actual <= (float)$distance;
        }
        return $this->regionMatches(
            (string)($region['countries_postcodes'] ?? ''), $dest);
    }

    public function postcodeCoordinates(string $country, string $postcode): ?array
    {
        global $db;
        $country = strtoupper(trim($country));
        $postcode = strtoupper(preg_replace('/\s+/', '', trim($postcode)));
        if ($country === '' || $postcode === '' || !isset($db)
            || !$this->tableExistsActual($this->zenxTable('postcode_geo'))) {
            return null;
        }
        try {
            $row = $db->Execute(
                "SELECT postcode_prefix, latitude, longitude FROM "
                . $this->zenxTable('postcode_geo')
                . " WHERE country = '" . $this->esc($country) . "'"
                . " AND '" . $this->esc($postcode)
                . "' LIKE CONCAT(postcode_prefix, '%')"
                . " ORDER BY LENGTH(postcode_prefix) DESC LIMIT 1");
            if (!$row->EOF) {
                return [(float)$row->fields['latitude'],
                    (float)$row->fields['longitude']];
            }
        } catch (Throwable $e) {
        }
        return null;
    }

    public static function geoDistance(
        float $lat1, float $lng1, float $lat2, float $lng2, string $unit = 'mi'
    ): float {
        $earth = strtolower($unit) === 'km' ? 6371.0 : 3958.8;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $earth * 2 * asin(min(1.0, sqrt($a)));
    }

    private function storePhone(): string
    {
        foreach (['STORE_TELEPHONE_CUSTSERVICE', 'STORE_PHONE'] as $key) {
            if (defined($key) && trim((string)constant($key)) !== '') {
                return trim((string)constant($key));
            }
        }
        return '';
    }

    /**
     * Customer message for a contact / contact_after_order rate.
     * Wording lives in the language file:
     *   MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE
     *   MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE_AFTER_ORDER
     * A numbered flag (contact1, contact_after_order1) uses the
     * same define with the number appended
     * (..._TEXT_CONTACT_STORE1) when the store defines it,
     * otherwise the base message. %1$s is the store name,
     * %2$s is " at <phone>" (empty when no phone is configured).
     */
    public function contactMessage(bool $afterOrder, string $variant = ''): string
    {
        $base = $afterOrder
            ? 'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE_AFTER_ORDER'
            : 'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE';
        $text = '';
        foreach ([$base . $variant, $base . '_' . $variant, $base] as $key) {
            if ($variant === '' && $key !== $base) {
                continue;
            }
            if (defined($key) && trim((string)constant($key)) !== '') {
                $text = trim((string)constant($key));
                break;
            }
        }
        if ($text === '') {
            $text = $afterOrder
                ? 'Please contact %1$s%2$s after completing your order to finalise shipping arrangements and costs.'
                : 'Please contact %1$s%2$s for a personal shipping arrangement before completing your order.';
        }
        if (!str_contains($text, '%')) {
            return $text;
        }
        $storeName = defined('STORE_NAME')
            && trim((string)STORE_NAME) !== ''
            ? trim((string)STORE_NAME) : 'the store';
        $phone = $this->storePhone();
        return vsprintf($text, [$storeName,
            $phone !== '' ? ' at ' . $phone : '']);
    }

    /**
     * Create the mirror product columns when missing (installer /
     * module install only, never at quote time): the configured
     * custom product field column (nullable VARCHAR(32), the
     * method-assignment field) and any configured
     * individual-rate columns (nullable FLOAT, read by
     * products_table_value[column]). Existing columns and data
     * are left untouched; nothing else is added to products.
     */
    public function ensureShippingColumns(): void
    {
        global $db;
        if (!isset($db) || !defined('TABLE_PRODUCTS')) {
            return;
        }
        $customField = trim($this->cfg('CUSTOM_FIELD_NAME'));
        if (preg_match('/^[A-Za-z0-9_]+$/', $customField)
            && !$this->columnExists(TABLE_PRODUCTS, $customField)) {
            $db->Execute("ALTER TABLE " . TABLE_PRODUCTS
                . " ADD COLUMN " . $customField . " varchar(32) NULL DEFAULT NULL");
            $this->_columnCache[TABLE_PRODUCTS . '.' . $customField] = true;
        }
        if (!$this->columnExists(TABLE_PRODUCTS,
                'product_is_always_free_shipping')) {
            $db->Execute("ALTER TABLE " . TABLE_PRODUCTS
                . " ADD COLUMN product_is_always_free_shipping"
                . " tinyint(1) NOT NULL DEFAULT 0");
            $this->_columnCache[TABLE_PRODUCTS
                . '.product_is_always_free_shipping'] = true;
        }
        // Units Per Pallet: freight pallet counts read this column.
        // Added automatically when missing so no separate product
        // fields plugin is required (zenX Product Fields and
        // Numinix Product Fields use the same column/label).
        if (!$this->columnExists(TABLE_PRODUCTS,
                'products_pallet_qty')) {
            $db->Execute("ALTER TABLE " . TABLE_PRODUCTS
                . " ADD COLUMN products_pallet_qty"
                . " decimal(10,2) NOT NULL DEFAULT 0.00");
            $this->_columnCache[TABLE_PRODUCTS
                . '.products_pallet_qty'] = true;
        }
        foreach ($this->individualRateColumns() as $column) {
            if (!$this->columnExists(TABLE_PRODUCTS, $column)) {
                $db->Execute("ALTER TABLE " . TABLE_PRODUCTS
                    . " ADD COLUMN " . $column . " float NULL DEFAULT NULL");
                $this->_columnCache[TABLE_PRODUCTS . '.' . $column] = true;
            }
        }
    }

    /**
     * Cart lines for the method engine, from the session cart.
     * Virtual / free-shipping-flagged lines still count as lines
     * a method must cover (a zero-rate or fallover method covers
     * them); only truly virtual products are skipped, as core
     * does not ship them. Area-sold lines (quantity in SF/SY with
     * products_quantity_order_min = coverage per carton and
     * products_weight per SF/SY) count cartons as units, so
     * <numitems> bands see cartons.
     */
    protected function buildCartLines(): array
    {
        global $db;
        $lines = [];
        $contents = $_SESSION['cart']->contents ?? [];
        if (!is_array($contents)) {
            return $lines;
        }
        foreach ($contents as $uprid => $item) {
            if (!is_array($item)) {
                continue;
            }
            // Zen Cart cart contents are keyed by uprid
            // (products_id, or products_id:hash with attributes)
            // and each item holds only qty/attributes - there is
            // no 'id' element. Fall back to the key.
            $pid = (int)($item['id'] ?? $uprid);
            if ($pid < 1) {
                continue;
            }
            $dimSelect = '';
            foreach (['products_length', 'products_width', 'products_height',
                      'product_ships_in_own_box',
                      'product_is_always_free_shipping'] as $dim) {
                $dimSelect .= ', ' . ($this->columnExists(TABLE_PRODUCTS, $dim)
                    ? $dim : '0 AS ' . $dim);
            }
            $row = $db->Execute(
                "SELECT products_model, products_price, products_weight, products_quantity_order_min,"
                . " products_virtual, manufacturers_id, master_categories_id"
                . $dimSelect
                . " FROM " . TABLE_PRODUCTS . " WHERE products_id = " . $pid . " LIMIT 1");
            if ($row->EOF) {
                continue;
            }
            $f = $row->fields;
            if ((int)($f['products_virtual'] ?? 0) === 1) {
                continue;
            }
            $qtyRaw = (float)($item['qty'] ?? $item['quantity'] ?? 1);
            $orderMin = (float)($f['products_quantity_order_min'] ?? 0);
            if ($orderMin > 1) {
                $units = max(1, (int)ceil($qtyRaw / $orderMin - 0.000001));
                $unitWeight = (float)$f['products_weight'] * $orderMin;
            } else {
                $units = max(1, (int)ceil($qtyRaw - 0.000001));
                $unitWeight = (float)$f['products_weight'];
            }
            $length = (float)($f['products_length'] ?? 0);
            $width = (float)($f['products_width'] ?? 0);
            $height = (float)($f['products_height'] ?? 0);
            if (!empty($item['attributes']) && is_array($item['attributes'])) {
                foreach ($item['attributes'] as $optionId => $valueId) {
                    $attr = $db->Execute(
                        "SELECT options_values_weight, options_values_weight_prefix"
                        . " FROM " . TABLE_PRODUCTS_ATTRIBUTES
                        . " WHERE products_id = " . $pid
                        . " AND options_id = " . (int)$optionId
                        . " AND options_values_id = " . (int)$valueId . " LIMIT 1");
                    if (!$attr->EOF) {
                        $adj = (float)$attr->fields['options_values_weight'];
                        $unitWeight += ($attr->fields['options_values_weight_prefix'] === '-')
                            ? -$adj : $adj;
                    }
                }
            }
            $price = (float)($item['final_price'] ?? $item['price'] ?? 0);
            if ($price <= 0 && function_exists('zen_get_products_discount_price_qty')) {
                $price = (float)zen_get_products_discount_price_qty($pid, $qtyRaw);
            }
            if ($price <= 0) {
                $price = (float)($f['products_price'] ?? 0);
            }
            if (!empty($item['attributes'])
                && isset($_SESSION['cart'])
                && method_exists($_SESSION['cart'], 'attributes_price')) {
                $price += (float)$_SESSION['cart']->attributes_price($uprid);
            }
            $lines[] = [
                'pid' => $pid,
                'model' => (string)$f['products_model'],
                'units' => $units,
                'unit_weight' => max(0.0, $unitWeight),
                'quantity' => $qtyRaw,
                'price' => $price,
                'line_total' => $price * $qtyRaw,
                'attributes' => is_array($item['attributes'] ?? null)
                    ? $item['attributes'] : [],
                'manufacturer_id' => (int)($f['manufacturers_id'] ?? 0),
                'master_category_id' => (int)($f['master_categories_id'] ?? 0),
                'length' => $length, 'width' => $width, 'height' => $height,
                'own_box' => (int)($f['product_ships_in_own_box'] ?? 0) === 1,
                // Free-shipping product flag (same column/values
                // as zenX Shipping and core): 1 = always free
                // shipping, 3 = never free shipping. Honoured
                // when HONOUR_FREE_SHIPPING_FLAGS is on; set per
                // product with the Always/Never Free Shipping
                // checkboxes on the product edit page.
                'always_free' => (int)($f['product_is_always_free_shipping'] ?? 0) === 1,
                'never_free' => (int)($f['product_is_always_free_shipping'] ?? 0) === 3,
            ];
        }
        return $lines;
    }

    public function quote($method = '')
    {
        if (isset($_SESSION) && is_array($_SESSION)) {
            unset($_SESSION['zenx_elite_terminal']);
            // The delivery-location picker is freight-only. Reset
            // this on every quote so a prior freight cart cannot
            // leave it showing on a later parcel-only cart; it is
            // set again below only when a final quoted method
            // actually contains a freight leg.
            $_SESSION['zenx_elite_has_freight_quote'] = false;
        }
        global $order;
        // Customer-facing module label is the generic "Shipping",
        // never the plugin name. Templates print
        // "{module} ({method title})" and skip quotes whose module
        // label is empty, so the label stays non-empty here and
        // the Elite label observer strips the "Shipping (...)"
        // wrapper on the rendered page: shoppers see just the
        // method/service title, no parentheses. $this->title
        // stays "zenX Elite Shipper" for the admin listing.
        $this->quotes = ['id' => $this->code,
            'module' => 'Shipping', 'methods' => []];
        $errorText = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR
            : 'Shipping rates are unavailable for this order right now.';

        $lines = $this->buildCartLines();
        if ($lines === []) {
            $this->quotes['error'] = $errorText;
            return $this->quotes;
        }

        $destPostcode = trim((string)($order->delivery['postcode'] ?? ''));
        if ($destPostcode === '' && isset($_REQUEST['zone_postcode'])) {
            $destPostcode = trim($this->requestScalar($_REQUEST, 'zone_postcode'));
        }
        if ($destPostcode === '' && !empty($_SESSION['cart_zip_code'])
            && is_scalar($_SESSION['cart_zip_code'])) {
            $destPostcode = trim((string)$_SESSION['cart_zip_code']);
        }
        $zoneId = (int)($order->delivery['zone_id'] ?? 0);
        $countryId = (int)($order->delivery['country']['id'] ?? 223);
        $destState = '';
        if ($zoneId > 0 && function_exists('zen_get_zone_code')) {
            $destState = (string)zen_get_zone_code($countryId, $zoneId, '');
        }
        if ($destState === '') {
            // Estimator / one-page checkout can carry the state
            // name (or code) without a zone_id; freight and
            // address classification need the code.
            $stateName = trim((string)($order->delivery['state'] ?? ''));
            if (preg_match('/^[A-Za-z]{2}$/', $stateName)) {
                $destState = strtoupper($stateName);
            } elseif ($stateName !== '' && isset($GLOBALS['db'])) {
                global $db;
                $zonesTable = defined('TABLE_ZONES')
                    ? TABLE_ZONES : $this->dbPrefix() . 'zones';
                try {
                    $zoneRow = $db->Execute(
                        "SELECT zone_code FROM " . $zonesTable
                        . " WHERE zone_country_id = " . (int)$countryId
                        . " AND zone_name = '" . $this->esc($stateName)
                        . "' LIMIT 1");
                    if (!$zoneRow->EOF) {
                        $destState = strtoupper((string)(
                            $zoneRow->fields['zone_code'] ?? ''));
                    }
                } catch (Throwable $e) {
                    $destState = '';
                }
            }
        }
        $dest = [
            'name' => trim((string)($order->delivery['name'] ?? 'Customer')),
            'address' => trim((string)($order->delivery['street_address'] ?? '')),
            'street' => trim((string)($order->delivery['street_address'] ?? '')),
            'address2' => trim((string)($order->delivery['suburb'] ?? '')),
            'postcode' => strtoupper($destPostcode),
            'city' => trim((string)($order->delivery['city'] ?? '')) !== ''
                ? trim((string)$order->delivery['city'])
                : trim($this->requestScalar($_REQUEST, 'zone_city',
                    is_scalar($_SESSION['cart_city'] ?? null)
                        ? (string)$_SESSION['cart_city'] : '')),
            'state' => $destState,
            'state_name' => trim((string)($order->delivery['state'] ?? '')),
            'country' => strtoupper((string)(
                $order->delivery['country']['iso_code_2'] ?? 'US')),
            'country_id' => $countryId,
            'zone_id' => $zoneId,
            // Placeholder only: resolveResidentialCommercial()
            // below decides from the Residential/Commercial
            // Auto Detection mode (company name and/or carrier
            // address classification), never from the company
            // field alone when classification is required.
            'residential' => true,
            'company' => trim((string)($order->delivery['company'] ?? '')),
            'phone' => trim((string)($order->delivery['telephone']
                ?? $order->customer['telephone'] ?? '')),
        ];

        $dest = $this->resolveResidentialCommercial($dest);

        $cartTotal = isset($order->info['subtotal'])
            ? (float)$order->info['subtotal'] : 0.0;
        if ($cartTotal <= 0) {
            foreach ($lines as $line) {
                $cartTotal += (float)$line['line_total'];
            }
        }

        $result = $this->advancedQuote($lines, $dest, $cartTotal);
        $debug = $result['debug'] ?? [];
        if ($result === null || ($result['combos'] ?? []) === []) {
            $this->quotes['error'] = ($result['contact_error'] ?? null)
                ?: (($result['error'] ?? null) ?: $errorText);
            $this->appendDebug($debug);
            return $this->quotes;
        }
        foreach ($result['combos'] as $combo) {
            $this->quotes['methods'][] = [
                'id' => self::methodId((string)$combo['id']),
                'title' => (string)$combo['title'],
                'cost' => (float)$combo['cost'],
                '_zenx_usage' => $combo['usage'] ?? [],
                '_zenx_packages' => $combo['packages'] ?? [],
                '_zenx_tax_rate' => $combo['tax_rate'] ?? null,
                '_zenx_freight' => !empty($combo['freight']),
            ];
        }
        // Uniform region tax rate across legs wins; mixed rates
        // were already grossed into the combo costs.
        $taxRates = array_values(array_unique(array_map(
            static fn($m) => (string)($m['_zenx_tax_rate'] ?? ''),
            $this->quotes['methods'])));
        if (count($taxRates) === 1 && $taxRates[0] !== '') {
            $this->quotes['tax'] = (float)$taxRates[0];
        } elseif ($this->tax_class > 0
            && isset($order->delivery['country']['id'], $order->delivery['zone_id'])
            && function_exists('zen_get_tax_rate')) {
            $this->quotes['tax'] = zen_get_tax_rate($this->tax_class,
                $order->delivery['country']['id'],
                $order->delivery['zone_id']);
        }
        // Remember usage for the chosen method so the order-
        // completion observer can record it exactly once.
        if (isset($_SESSION) && is_array($_SESSION)) {
            foreach ($this->quotes['methods'] as $quotedMethod) {
                if (!empty($quotedMethod['_zenx_usage'])) {
                    $_SESSION['zenx_elite_usage_map']
                        [(string)$quotedMethod['id']]
                        = $quotedMethod['_zenx_usage'];
                }
                if (!empty($quotedMethod['_zenx_packages'])) {
                    $_SESSION['zenx_elite_packages_map']
                        [(string)$quotedMethod['id']]
                        = $quotedMethod['_zenx_packages'];
                }
            }
        }
        foreach ($this->quotes['methods'] as &$m) {
            unset($m['_zenx_usage'], $m['_zenx_tax_rate'],
                $m['_zenx_packages']);
        }
        unset($m);
        $this->appendDebug($debug);
        // Core re-quotes a single chosen method as quote($method).
        if ((string)$method !== '') {
            $want = self::methodId((string)$method);
            $this->quotes['methods'] = array_values(array_filter(
                $this->quotes['methods'],
                static fn($m) => ($m['id'] ?? '') === $want
            ));
            if ($this->quotes['methods'] === []) {
                $this->quotes['error'] = $errorText;
            }
        }
        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['zenx_elite_has_freight_quote'] = false;
            foreach ($this->quotes['methods'] as $quotedMethod) {
                if (!empty($quotedMethod['_zenx_freight'])) {
                    $_SESSION['zenx_elite_has_freight_quote'] = true;
                    break;
                }
            }
        }
        foreach ($this->quotes['methods'] as &$m) {
            unset($m['_zenx_freight']);
        }
        unset($m);
        return $this->quotes;
    }

    /** Debugging Output (off/on/extended) on the shipping step. */
    private function appendDebug(array $debug): void
    {
        $debugOutput = strtolower($this->cfg('DEBUG_OUTPUT', 'off'));
        if ($debugOutput !== 'on' && $debugOutput !== 'extended') {
            return;
        }
        $text = $debugOutput === 'extended'
            ? implode(' | ', $debug)
            : count($this->quotes['methods']) . ' combination(s) quoted';
        if ($text === '') {
            return;
        }
        $label = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DEBUG')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DEBUG : 'Debug';
        $suffix = '<br />' . $label . ': '
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        if (($this->quotes['methods'] ?? []) !== []) {
            $this->quotes['methods'][0]['title'] .= $suffix;
        } elseif (!empty($this->quotes['error'])) {
            $this->quotes['error'] .= $suffix;
        }
    }

    public function check()
    {
        global $db;
        if (!isset($this->_check)) {
            $row = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
                " WHERE configuration_key = 'MODULE_SHIPPING_ZENXELITESHIPPER_STATUS'");
            $this->_check = $row->RecordCount();
        }
        return $this->_check;
    }

    public function createZenxTables(): void
    {
        global $db;
        $ddl = [
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('methods') . " (
                method_ref int NOT NULL, admin_title varchar(191) NOT NULL DEFAULT '',
                method_title text, enabled tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (method_ref)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('regions') . " (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                region int NOT NULL DEFAULT 1, region_title varchar(191) NOT NULL DEFAULT '',
                countries_postcodes text, table_of_rates text,
                PRIMARY KEY (id), KEY idx_method (method_ref)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('carrier_configs') . " (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                carrier varchar(20) NOT NULL, services varchar(255) NOT NULL DEFAULT '',
                source_address varchar(191) NOT NULL DEFAULT '',
                source_city varchar(100) NOT NULL DEFAULT '',
                source_state varchar(10) NOT NULL DEFAULT '',
                source_postcode varchar(20) NOT NULL DEFAULT '',
                PRIMARY KEY (id), UNIQUE KEY idx_method_carrier (method_ref, carrier)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('method_selections') . " (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                selection_type varchar(20) NOT NULL DEFAULT '',
                selection_id int NOT NULL DEFAULT 0,
                selection_value varchar(191) NOT NULL DEFAULT '',
                attributes_json text,
                PRIMARY KEY (id), KEY idx_method (method_ref),
                KEY idx_type_id (selection_type, selection_id)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('postcode_geo') . " (
                id int NOT NULL AUTO_INCREMENT,
                country varchar(2) NOT NULL DEFAULT '',
                postcode_prefix varchar(20) NOT NULL DEFAULT '',
                latitude decimal(10,6) NOT NULL DEFAULT 0,
                longitude decimal(10,6) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY idx_country_prefix (country, postcode_prefix)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('boxes') . " (
                id int NOT NULL AUTO_INCREMENT, title varchar(100) NOT NULL DEFAULT '',
                length decimal(8,2) NOT NULL DEFAULT 0, width decimal(8,2) NOT NULL DEFAULT 0,
                height decimal(8,2) NOT NULL DEFAULT 0, weight decimal(8,2) NOT NULL DEFAULT 0,
                volume decimal(12,2) NOT NULL DEFAULT 0,
                box_type varchar(40) NOT NULL DEFAULT 'custom_box',
                status tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (id), KEY idx_volume (volume), KEY idx_status (status)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('address_classifications') . " (
                address_hash char(64) NOT NULL,
                classification varchar(20) NOT NULL DEFAULT 'unknown',
                source varchar(40) NOT NULL DEFAULT '',
                checked_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (address_hash), KEY idx_checked (checked_at)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('method_usage') . " (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                period_key varchar(64) NOT NULL DEFAULT '',
                shipping_datetime datetime NULL DEFAULT NULL,
                orders_id int NOT NULL DEFAULT 0,
                created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY idx_order_method_period (orders_id, method_ref, period_key),
                KEY idx_method_period (method_ref, period_key)
                ) DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($ddl as $sql) {
            $db->Execute($sql);
        }
        // Additive, idempotent Elite Shipper columns. Blank/zero
        // defaults reproduce existing behaviour exactly; a column
        // is only ever added, never altered or dropped here.
        $addColumns = [
            'methods' => [
                'sort_order' => "int NOT NULL DEFAULT 0",
                'fallover' => "tinyint NOT NULL DEFAULT 0",
                'availability_mode' => "varchar(20) NOT NULL DEFAULT ''",
                'availability_start' => "datetime NULL DEFAULT NULL",
                'availability_end' => "datetime NULL DEFAULT NULL",
                'weekly_start_day' => "tinyint NULL DEFAULT NULL",
                'weekly_start_time' => "varchar(5) NOT NULL DEFAULT ''",
                'weekly_cutoff_day' => "tinyint NULL DEFAULT NULL",
                'weekly_cutoff_time' => "varchar(5) NOT NULL DEFAULT ''",
                'usage_limit' => "int NOT NULL DEFAULT 0",
                'shipping_mode' => "varchar(20) NOT NULL DEFAULT ''",
                'shipping_datetime' => "datetime NULL DEFAULT NULL",
                'weekly_shipping_day' => "tinyint NULL DEFAULT NULL",
                'weekly_shipping_time' => "varchar(5) NOT NULL DEFAULT ''",
                'weeks_to_show' => "int NOT NULL DEFAULT 1",
                'source_city' => "varchar(100) NOT NULL DEFAULT ''",
                'source_state' => "varchar(10) NOT NULL DEFAULT ''",
                'source_postcode' => "varchar(20) NOT NULL DEFAULT ''",
                'processing_days' => "int NOT NULL DEFAULT 0",
                'show_package_size' => "tinyint NOT NULL DEFAULT 1",
                'show_processing_days' => "tinyint NOT NULL DEFAULT 1",
            ],
            'regions' => [
                'sort_order' => "int NOT NULL DEFAULT 0",
                'admin_title' => "varchar(191) NOT NULL DEFAULT ''",
                'definition_type' => "varchar(20) NOT NULL DEFAULT 'address'",
                'distance' => "decimal(10,2) NULL DEFAULT NULL",
                'distance_unit' => "varchar(10) NOT NULL DEFAULT ''",
                'tax_class_id' => "int NULL DEFAULT NULL",
                'rates_include_tax' => "tinyint NOT NULL DEFAULT 0",
                'limit_inclusivity' => "varchar(20) NOT NULL DEFAULT ''",
                'price_includes_tax' => "tinyint NOT NULL DEFAULT 0",
                'max_package_weight' => "decimal(10,2) NULL DEFAULT NULL",
                'packaging_weights' => "text",
                'surcharge' => "text",
                'surcharge_title' => "text",
                'source_country' => "varchar(2) NOT NULL DEFAULT ''",
                'source_city' => "varchar(100) NOT NULL DEFAULT ''",
                'source_state' => "varchar(10) NOT NULL DEFAULT ''",
                'source_postcode' => "varchar(20) NOT NULL DEFAULT ''",
            ],
            'carrier_configs' => [
                'region_ref' => "int NOT NULL DEFAULT 0",
                'config_json' => "text",
                'processing_days' => "int NOT NULL DEFAULT 0",
            ],
        ];
        foreach ($addColumns as $suffix => $columns) {
            $table = $this->zenxTable($suffix);
            foreach ($columns as $column => $definition) {
                if ($this->columnExists($table, $column)) {
                    continue;
                }
                // Re-check with SHOW COLUMNS: a duplicate-column
                // error is fatal in Zen Cart's db layer, and
                // information_schema can lag a just-run DDL.
                $shown = $db->Execute("SHOW COLUMNS FROM " . $table
                    . " LIKE '" . $column . "'");
                if (!$shown->EOF) {
                    $this->_columnCache[$table . '.' . $column] = true;
                    continue;
                }
                $db->Execute("ALTER TABLE " . $table . " ADD COLUMN "
                    . $column . " " . $definition);
                $this->_columnCache[$table . '.' . $column] = true;
            }
        }
        // Per-region carrier configs need the unique key widened
        // from (method_ref, carrier) to include region_ref
        // (0 = all regions, the legacy row). Idempotent.
        try {
            $table = $this->zenxTable('carrier_configs');
            $idx = $db->Execute(
                "SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols"
                . " FROM information_schema.STATISTICS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . $this->esc($table) . "' AND NON_UNIQUE = 0"
                . " AND INDEX_NAME <> 'PRIMARY' GROUP BY INDEX_NAME");
            $hasWidened = false;
            $drop = [];
            while (!$idx->EOF) {
                $cols = (string)$idx->fields['cols'];
                if ($cols === 'method_ref,carrier,region_ref') {
                    $hasWidened = true;
                } elseif ($cols === 'method_ref,carrier') {
                    $drop[] = (string)$idx->fields['INDEX_NAME'];
                }
                $idx->MoveNext();
            }
            foreach ($drop as $name) {
                if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                    continue;
                }
                // Re-check at drop time: another installer pass
                // may already have widened the key, and a failed
                // DROP INDEX is fatal in Zen Cart's db layer.
                $still = $db->Execute("SHOW INDEX FROM " . $table
                    . " WHERE Key_name = '" . $name . "'");
                if (!$still->EOF) {
                    $db->Execute("ALTER TABLE " . $table
                        . " DROP INDEX " . $name);
                }
            }
            if (!$hasWidened) {
                // information_schema.STATISTICS can lag DDL run
                // earlier in this process; SHOW INDEX is current.
                // A duplicate-key ADD is fatal in Zen Cart's db
                // layer, so re-check by index name first.
                $still = $db->Execute("SHOW INDEX FROM " . $table
                    . " WHERE Key_name = 'idx_method_carrier_region'");
                if ($still->EOF) {
                    $db->Execute("ALTER TABLE " . $table
                        . " ADD UNIQUE KEY idx_method_carrier_region"
                        . " (method_ref, carrier, region_ref)");
                }
            }
        } catch (Throwable $e) {
            // Index widening is best-effort; legacy rows still work.
        }
        $this->_zenxTables = null;
    }


    /** Every enabled method quotes through the method engine. */
    public function advancedMethodRefs(): array
    {
        global $db;
        if (!isset($db) || !$this->zenxTablesExist()) {
            return [];
        }
        $refs = [];
        try {
            $rows = $db->Execute(
                "SELECT method_ref FROM " . $this->zenxTable('methods')
                . " WHERE enabled = 1 ORDER BY sort_order, method_ref");
            while (!$rows->EOF) {
                $refs[] = (int)$rows->fields['method_ref'];
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
            return [];
        }
        return $refs;
    }

    protected function loadAdvancedMethods(array $refs): array
    {
        global $db;
        $out = [];
        if ($refs === []) {
            return $out;
        }
        $rows = $db->Execute(
            "SELECT * FROM " . $this->zenxTable('methods')
            . " WHERE enabled = 1 AND method_ref IN (" . implode(',', $refs) . ")"
            . " ORDER BY sort_order, method_ref");
        while (!$rows->EOF) {
            $row = $rows->fields;
            $out[(int)$row['method_ref']] = $row;
            $rows->MoveNext();
        }
        return $out;
    }

    protected function loadAdvancedSelections(array $refs): array
    {
        global $db;
        $out = [];
        if ($refs === []
            || !$this->tableExistsActual($this->zenxTable('method_selections'))) {
            return $out;
        }
        try {
            $rows = $db->Execute(
                "SELECT * FROM " . $this->zenxTable('method_selections')
                . " WHERE method_ref IN (" . implode(',', $refs) . ")"
                . " ORDER BY id");
            while (!$rows->EOF) {
                $out[(int)$rows->fields['method_ref']][] = $rows->fields;
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    protected function loadAdvancedRegions(array $refs): array
    {
        global $db;
        $out = [];
        if ($refs === []) {
            return $out;
        }
        $order = $this->columnExists($this->zenxTable('regions'), 'sort_order')
            ? " ORDER BY sort_order, id" : " ORDER BY id";
        $rows = $db->Execute(
            "SELECT * FROM " . $this->zenxTable('regions')
            . " WHERE method_ref IN (" . implode(',', $refs) . ")" . $order);
        while (!$rows->EOF) {
            $out[(int)$rows->fields['method_ref']][] = $rows->fields;
            $rows->MoveNext();
        }
        return $out;
    }

    protected function loadCarrierConfigs(array $refs): array
    {
        global $db;
        $out = [];
        if ($refs === []) {
            return $out;
        }
        try {
            $rows = $db->Execute(
                "SELECT * FROM " . $this->zenxTable('carrier_configs')
                . " WHERE method_ref IN (" . implode(',', $refs) . ")");
            while (!$rows->EOF) {
                $out[(int)$rows->fields['method_ref']]
                    [strtolower((string)$rows->fields['carrier'])]
                    [(int)($rows->fields['region_ref'] ?? 0)] = $rows->fields;
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    protected function methodUsageCounts(array $refs): array
    {
        global $db;
        $out = [];
        if ($refs === []
            || !$this->tableExistsActual($this->zenxTable('method_usage'))) {
            return $out;
        }
        try {
            $rows = $db->Execute(
                "SELECT method_ref, period_key, COUNT(*) AS c FROM "
                . $this->zenxTable('method_usage')
                . " WHERE method_ref IN (" . implode(',', $refs) . ")"
                . " GROUP BY method_ref, period_key");
            while (!$rows->EOF) {
                $out[(int)$rows->fields['method_ref'] . '|'
                    . (string)$rows->fields['period_key']]
                    = (int)$rows->fields['c'];
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /**
     * Record method usage for a completed order. Idempotent per
     * order+method+period (unique key), so duplicate notifiers
     * cannot double-count. $usage entries: method_ref,
     * period_key, shipping_datetime (timestamp or string).
     */
    public function recordMethodUsage(int $ordersId, array $usage): int
    {
        global $db;
        if ($ordersId < 1 || $usage === [] || !isset($db)
            || !$this->tableExistsActual($this->zenxTable('method_usage'))) {
            return 0;
        }
        $recorded = 0;
        foreach ($usage as $entry) {
            $ref = (int)($entry['method_ref'] ?? 0);
            if ($ref < 1) {
                continue;
            }
            $period = (string)($entry['period_key'] ?? '');
            $ship = $entry['shipping_datetime'] ?? null;
            $shipSql = 'NULL';
            if (is_numeric($ship) && (int)$ship > 0) {
                $shipSql = "'" . date('Y-m-d H:i:s', (int)$ship) . "'";
            } elseif (is_string($ship) && trim($ship) !== ''
                && strtotime($ship) !== false) {
                $shipSql = "'" . date('Y-m-d H:i:s', strtotime($ship)) . "'";
            }
            try {
                $db->Execute(
                    "INSERT IGNORE INTO " . $this->zenxTable('method_usage')
                    . " (method_ref, period_key, shipping_datetime, orders_id)"
                    . " VALUES (" . $ref . ", '" . $this->esc($period)
                    . "', " . $shipSql . ", " . $ordersId . ")");
                $recorded++;
            } catch (Throwable $e) {
            }
        }
        return $recorded;
    }

    /**
     * Configured individual-rate column names. The admin utility
     * stores INDIVIDUAL_RATE_FIELDS as a JSON column=>title map;
     * a plain comma list ("col, col2=Title, col3|Title") from
     * module settings is accepted too.
     */
    private function individualRateColumns(): array
    {
        $raw = trim($this->cfg('INDIVIDUAL_RATE_FIELDS'));
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        $entries = is_array($decoded) ? array_keys($decoded)
            : explode(',', $raw);
        $columns = [];
        foreach ($entries as $entry) {
            $col = trim(preg_split('/[=|]/', trim((string)$entry), 2)[0]);
            if (preg_match('/^[A-Za-z0-9_]+$/', $col)) {
                $columns[$col] = true;
            }
        }
        return array_keys($columns);
    }

    /**
     * Per-unit products-table values for items, summed over units,
     * for every products_table_value[column] in $tableText (plus
     * configured individual rate fields). A column missing from
     * the products table is omitted so the rate flag reads as
     * unavailable; a blank/null value on a product counts as 0.
     */
    public function productValuesForItems(array $items, string $tableText = ''): array
    {
        global $db;
        $columns = [];
        if (preg_match_all('/products_table_value\[([A-Za-z0-9_]+)\]/i',
                $tableText, $m)) {
            foreach ($m[1] as $col) {
                $columns[$col] = true;
            }
        }
        foreach ($this->individualRateColumns() as $col) {
            $columns[$col] = true;
        }
        if ($columns === [] || $items === [] || !isset($db)
            || !defined('TABLE_PRODUCTS')) {
            return [];
        }
        $out = [];
        foreach (array_keys($columns) as $col) {
            if (!$this->columnExists(TABLE_PRODUCTS, $col)) {
                continue;
            }
            $sum = 0.0;
            $ok = true;
            foreach ($items as $item) {
                $value = $item['product_values'][$col] ?? null;
                if ($value === null && !isset($item['product_values'])) {
                    try {
                        $row = $db->Execute(
                            "SELECT " . $col . " AS v FROM " . TABLE_PRODUCTS
                            . " WHERE products_id = " . (int)($item['pid'] ?? 0)
                            . " LIMIT 1");
                        $value = $row->EOF ? null : $row->fields['v'];
                    } catch (Throwable $e) {
                        $value = null;
                    }
                }
                if ($value === null || $value === '') {
                    $value = 0;
                }
                if (!is_numeric($value)) {
                    $ok = false;
                    break;
                }
                $sum += (float)$value * max(1, (int)($item['units'] ?? 1));
            }
            if ($ok) {
                $out[$col] = round($sum, 4);
            }
        }
        return $out;
    }

    protected function enrichAdvancedLines(array $lines, array $regionsByMethod): array
    {
        global $db;
        $rateColumns = [];
        foreach ($regionsByMethod as $regions) {
            foreach ($regions as $region) {
                foreach (['table_of_rates', 'surcharge'] as $field) {
                    if (preg_match_all(
                            '/products_table_value\[([A-Za-z0-9_]+)\]/i',
                            (string)($region[$field] ?? ''), $m)) {
                        foreach ($m[1] as $col) {
                            $rateColumns[$col] = true;
                        }
                    }
                }
            }
        }
        foreach ($this->individualRateColumns() as $col) {
            $rateColumns[$col] = true;
        }
        $customField = trim($this->cfg('CUSTOM_FIELD_NAME'));
        if (!preg_match('/^[A-Za-z0-9_]+$/', $customField)) {
            $customField = '';
        }
        foreach ($lines as &$line) {
            $pid = (int)($line['pid'] ?? 0);
            $line['category_ids'] = [];
            $line['custom_field_value'] = null;
            $line['product_values'] = [];
            if ($pid < 1 || !isset($db)) {
                continue;
            }
            // Linked categories plus every ancestor, so selecting
            // a category covers its subcategories' products.
            try {
                if (defined('TABLE_PRODUCTS_TO_CATEGORIES')
                    && defined('TABLE_CATEGORIES')) {
                    $rows = $db->Execute(
                        "SELECT categories_id FROM "
                        . TABLE_PRODUCTS_TO_CATEGORIES
                        . " WHERE products_id = " . $pid);
                    $queue = [];
                    while (!$rows->EOF) {
                        $queue[] = (int)$rows->fields['categories_id'];
                        $rows->MoveNext();
                    }
                    if ((int)($line['master_category_id'] ?? 0) > 0) {
                        $queue[] = (int)$line['master_category_id'];
                    }
                    $seen = [];
                    while ($queue !== []) {
                        $cat = array_pop($queue);
                        if ($cat < 1 || isset($seen[$cat])) {
                            continue;
                        }
                        $seen[$cat] = true;
                        $row = $db->Execute(
                            "SELECT parent_id FROM " . TABLE_CATEGORIES
                            . " WHERE categories_id = " . $cat . " LIMIT 1");
                        if (!$row->EOF && (int)$row->fields['parent_id'] > 0) {
                            $queue[] = (int)$row->fields['parent_id'];
                        }
                    }
                    $line['category_ids'] = array_keys($seen);
                }
            } catch (Throwable $e) {
            }
            $select = [];
            if ($customField !== ''
                && $this->columnExists(TABLE_PRODUCTS, $customField)) {
                $select[] = $customField . ' AS __custom';
            }
            foreach (array_keys($rateColumns) as $col) {
                if ($this->columnExists(TABLE_PRODUCTS, $col)) {
                    $select[] = $col . ' AS __pv_' . $col;
                }
            }
            if ($select !== []) {
                try {
                    $row = $db->Execute(
                        "SELECT " . implode(', ', $select) . " FROM "
                        . TABLE_PRODUCTS . " WHERE products_id = " . $pid
                        . " LIMIT 1");
                    if (!$row->EOF) {
                        if (array_key_exists('__custom', $row->fields)) {
                            $line['custom_field_value'] = $row->fields['__custom'];
                        }
                        foreach (array_keys($rateColumns) as $col) {
                            $line['product_values'][$col]
                                = $row->fields['__pv_' . $col] ?? null;
                        }
                    }
                } catch (Throwable $e) {
                }
            }
        }
        unset($line);
        return $lines;
    }

    public static function lineMatchesSelections(array $line, array $selections): bool
    {
        foreach ($selections as $sel) {
            $type = strtolower(trim((string)($sel['selection_type'] ?? '')));
            $id = (int)($sel['selection_id'] ?? 0);
            $value = trim((string)($sel['selection_value'] ?? ''));
            if ($type === 'category' && $id > 0
                && in_array($id, array_map('intval',
                    $line['category_ids'] ?? []), true)) {
                return true;
            }
            if ($type === 'manufacturer' && $id > 0
                && (int)($line['manufacturer_id'] ?? 0) === $id) {
                return true;
            }
            if ($type === 'custom_field') {
                $want = $value !== '' ? $value : (string)$id;
                $have = $line['custom_field_value'] ?? null;
                if ($have !== null && (string)$have === $want) {
                    return true;
                }
            }
            if ($type === 'product' && $id > 0
                && (int)($line['pid'] ?? 0) === $id) {
                $attrs = trim((string)($sel['attributes_json'] ?? ''));
                if ($attrs === '' || $attrs === '[]' || $attrs === '{}') {
                    return true; // all options
                }
                $want = json_decode($attrs, true);
                if (!is_array($want) || $want === []) {
                    return true;
                }
                if (isset($want['options']) && is_array($want['options'])) {
                    $want = $want['options'];
                }
                if (isset($want['legacy_attributes_id'])) {
                    // Migrated single-attribute binding: match only
                    // a line carrying that products_attributes_id;
                    // re-bind in the admin as an option/value set.
                    $legacyId = (int)$want['legacy_attributes_id'];
                    $haveAttrs = is_array($line['attributes'] ?? null)
                        ? $line['attributes'] : [];
                    if ((int)($line['attributes_id'] ?? 0) === $legacyId
                        || in_array($legacyId,
                            array_map('intval', array_values($haveAttrs)),
                            true)) {
                        return true;
                    }
                    continue;
                }
                $have = is_array($line['attributes'] ?? null)
                    ? $line['attributes'] : [];
                $match = true;
                foreach ($want as $optionId => $valueId) {
                    if (!isset($have[$optionId])
                        || (string)$have[$optionId] !== (string)$valueId) {
                        $match = false;
                        break;
                    }
                }
                if ($match) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Availability/shipping instances for a method.
     * Modes: ''/none (always, one instance), once (fixed window),
     * recurring (weekly start/cutoff). Shipping: ''/none, once
     * (fixed datetime), weekly (day/time). Cutoff-only recurring
     * methods repeat for weeks_to_show weeks. Usage limit is per
     * period (shipping datetime, else cutoff/availability end).
     * Weekdays: 1=Monday .. 7=Sunday. $now is server time;
     * $compensationHours shifts it to store time.
     * Returns [['shipping_datetime'=>?int,'period_key'=>string,
     *           'cutoff'=>?int], ...] available instances only.
     */
    public static function scheduleInstances(
        array $method, ?int $now = null, float $compensationHours = 0.0,
        array $usageCounts = []
    ): array {
        $now = ($now ?? time()) + (int)round($compensationHours * 3600);
        $mode = strtolower(trim((string)($method['availability_mode'] ?? '')));
        if ($mode === 'weekly') {
            $mode = 'recurring'; // admin wording for the same mode
        }
        $shipMode = strtolower(trim((string)($method['shipping_mode'] ?? '')));
        if ($shipMode === 'recurring') {
            $shipMode = 'weekly';
        }
        $limit = max(0, (int)($method['usage_limit'] ?? 0));
        $ref = (int)($method['method_ref'] ?? 0);
        $parse = static function ($value): ?int {
            if ($value === null || trim((string)$value) === '') {
                return null;
            }
            $ts = strtotime((string)$value);
            return $ts === false ? null : $ts;
        };
        $weeklyTs = static function (int $weekStart, $day, string $time): ?int {
            $day = (int)$day;
            if ($day < 1 || $day > 7) {
                return null;
            }
            $parts = explode(':', trim($time) !== '' ? trim($time) : '00:00');
            $hour = max(0, min(23, (int)($parts[0] ?? 0)));
            $minute = max(0, min(59, (int)($parts[1] ?? 0)));
            return $weekStart + ($day - 1) * 86400 + $hour * 3600 + $minute * 60;
        };
        // Monday 00:00 of the week containing $now (store time).
        $dow = (int)date('N', $now);
        $weekStart = strtotime(date('Y-m-d', $now) . ' 00:00:00')
            - ($dow - 1) * 86400;
        $instances = [];
        $add = static function (?int $shipTs, ?int $cutoffTs) use (
            &$instances, $limit, $ref, $usageCounts
        ): void {
            $periodTs = $shipTs ?? $cutoffTs;
            $period = $periodTs !== null
                ? date('Y-m-d H:i:s', $periodTs) : 'always';
            if ($limit > 0
                && (int)($usageCounts[$ref . '|' . $period] ?? 0) >= $limit) {
                return;
            }
            $instances[] = ['shipping_datetime' => $shipTs,
                'period_key' => $period, 'cutoff' => $cutoffTs];
        };
        $fixedShip = $shipMode === 'once'
            ? $parse($method['shipping_datetime'] ?? null) : null;
        if ($mode === '' || $mode === 'none') {
            if ($shipMode === 'weekly') {
                // Next weekly shipping slot from now.
                for ($w = 0; $w < 2; $w++) {
                    $ts = $weeklyTs($weekStart + $w * 604800,
                        $method['weekly_shipping_day'] ?? null,
                        (string)($method['weekly_shipping_time'] ?? ''));
                    if ($ts !== null && $ts >= $now) {
                        $add($ts, null);
                        break;
                    }
                }
                if ($instances === []) {
                    $add(null, null);
                }
            } else {
                $add($fixedShip, null);
            }
            return $instances;
        }
        if ($mode === 'once') {
            $start = $parse($method['availability_start'] ?? null);
            $end = $parse($method['availability_end'] ?? null);
            if (($start === null || $now >= $start)
                && ($end === null || $now <= $end)) {
                $add($fixedShip, $end);
            }
            return $instances;
        }
        if ($mode === 'recurring') {
            $hasStart = (int)($method['weekly_start_day'] ?? 0) >= 1;
            $hasCutoff = (int)($method['weekly_cutoff_day'] ?? 0) >= 1;
            $weeks = max(1, (int)($method['weeks_to_show'] ?? 1));
            if (!$hasStart && $hasCutoff) {
                // Cutoff-only: offer the next N weekly slots.
                $shown = 0;
                for ($w = 0; $w < $weeks + 1 && $shown < $weeks; $w++) {
                    $cutoff = $weeklyTs($weekStart + $w * 604800,
                        $method['weekly_cutoff_day'] ?? null,
                        (string)($method['weekly_cutoff_time'] ?? ''));
                    if ($cutoff === null || $now > $cutoff) {
                        continue;
                    }
                    $ship = $fixedShip;
                    if ($shipMode === 'weekly') {
                        $ship = $weeklyTs($weekStart + $w * 604800,
                            $method['weekly_shipping_day'] ?? null,
                            (string)($method['weekly_shipping_time'] ?? ''));
                        if ($ship !== null && $ship < $cutoff) {
                            $ship += 604800;
                        }
                    }
                    $before = count($instances);
                    $add($ship ?? $cutoff, $cutoff);
                    if (count($instances) > $before) {
                        $shown++;
                    } else {
                        $shown++; // full week still consumes a slot shown
                    }
                }
                return $instances;
            }
            // Start (and optional cutoff): available inside the
            // weekly window, which may wrap over the weekend.
            for ($w = -1; $w <= 0; $w++) {
                $start = $hasStart ? $weeklyTs($weekStart + $w * 604800,
                    $method['weekly_start_day'] ?? null,
                    (string)($method['weekly_start_time'] ?? '')) : null;
                $cutoff = $hasCutoff ? $weeklyTs($weekStart + $w * 604800,
                    $method['weekly_cutoff_day'] ?? null,
                    (string)($method['weekly_cutoff_time'] ?? '')) : null;
                if ($start !== null && $cutoff !== null && $cutoff < $start) {
                    $cutoff += 604800;
                }
                if ($start === null && $cutoff === null) {
                    continue;
                }
                $windowStart = $start ?? ($cutoff - 604800);
                $windowEnd = $cutoff ?? ($start + 604800);
                if ($now >= $windowStart && $now <= $windowEnd) {
                    $ship = $fixedShip;
                    if ($shipMode === 'weekly') {
                        $ship = $weeklyTs($weekStart + $w * 604800,
                            $method['weekly_shipping_day'] ?? null,
                            (string)($method['weekly_shipping_time'] ?? ''));
                        if ($ship !== null && $ship < $now) {
                            $ship += 604800;
                        }
                    }
                    $add($ship, $cutoff ?? $windowEnd);
                    break;
                }
            }
            return $instances;
        }
        // Unknown mode: treat as always available (never hide a
        // method on a typo the admin has not been warned about).
        $add($fixedShip, null);
        return $instances;
    }

    public static function formatMoney(float $amount): string
    {
        global $currencies;
        if (isset($currencies) && is_object($currencies)
            && method_exists($currencies, 'format')) {
            try {
                return (string)$currencies->format($amount);
            } catch (Throwable $e) {
            }
        }
        $symbol = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CURRENCY_SYMBOL')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CURRENCY_SYMBOL : '$';
        return ($amount < 0 ? '-' : '') . $symbol
            . number_format(abs($amount), 2);
    }

    /**
     * Render a method title. Placement tags: {method_total},
     * {rate_calc_desc}, {surcharge_info} (with {surcharge_amount}
     * inside the surcharge title), {region_title},
     * {package_weights_desc}, {method_extra_title}, {method_title},
     * {package_size}, {processing_days}, {ready_date},
     * {processing_info}. Package size and processing info are
     * appended automatically unless the title places the tag
     * itself or the show flags in $data are false; processing
     * days of 0 hides the processing part entirely.
     * HTML in the title is preserved. strftime-style date
     * specifiers (%a %A %b %B %d %e %H %I %M %p %r %Y %y %m %j
     * %U %w %%) are substituted from the shipping datetime.
     * Using any trigger tag switches off the default template
     * (Title (total) [(calc desc)] [surcharge] [extra title]);
     * {region_title} alone does not.
     */
    public static function renderMethodTitle(string $template, array $data): string
    {
        $title = trim($template);
        if ($title === '') {
            $title = trim((string)($data['method_title'] ?? 'Shipping'));
        }
        $total = self::formatMoney((float)($data['method_total'] ?? 0));
        $calc = trim((string)($data['rate_calc_desc'] ?? ''));
        $surchargeAmount = (float)($data['surcharge_amount'] ?? 0);
        $surchargeInfo = '';
        if (abs($surchargeAmount) > 0.0001) {
            $surchargeTitle = trim((string)($data['surcharge_title'] ?? ''));
            if ($surchargeTitle === '') {
                $surchargeTitle = defined(
                    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_SURCHARGE')
                    ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_SURCHARGE
                    : ($surchargeAmount < 0
                        ? 'Discount: {surcharge_amount}'
                        : 'Surcharge: {surcharge_amount}');
            }
            $surchargeInfo = str_replace('{surcharge_amount}',
                self::formatMoney($surchargeAmount), $surchargeTitle);
        }
        $regionTitle = trim((string)($data['region_title'] ?? ''));
        $packageDesc = trim((string)($data['package_weights_desc'] ?? ''));
        $extraTitle = trim((string)($data['method_extra_title'] ?? ''));
        $packageSize = trim((string)($data['package_size'] ?? ''));
        $processingInfo = trim((string)($data['processing_info'] ?? ''));
        $triggers = ['{method_total}', '{rate_calc_desc}',
            '{surcharge_info}', '{package_weights_desc}',
            '{method_extra_title}'];
        $hasTrigger = false;
        foreach ($triggers as $tag) {
            if (str_contains($title, $tag)) {
                $hasTrigger = true;
                break;
            }
        }
        $replacements = [
            '{method_total}' => $total,
            '{rate_calc_desc}' => $calc,
            '{surcharge_info}' => $surchargeInfo,
            '{surcharge_amount}' => self::formatMoney($surchargeAmount),
            '{region_title}' => $regionTitle,
            '{package_weights_desc}' => $packageDesc,
            '{method_extra_title}' => $extraTitle,
            // {method_title} inside the method title itself is
            // self-referential (converted templates such as
            // "{method_title} {method_extra_title}"): it must
            // not re-insert the template and leave raw tags in
            // the customer title.
            '{method_title}' => str_contains(
                trim((string)($data['method_title'] ?? '')),
                '{method_title}')
                ? '' : trim((string)($data['method_title'] ?? '')),
            '{package_size}' => $packageSize,
            '{processing_days}' => (string)max(0,
                (int)($data['processing_days'] ?? 0)),
            '{ready_date}' => trim((string)($data['ready_date'] ?? '')),
            '{processing_info}' => $processingInfo,
        ];
        $rendered = str_replace(array_keys($replacements),
            array_values($replacements), $title);
        if (!$hasTrigger) {
            $template = defined(
                'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_METHOD_TEMPLATE')
                ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_METHOD_TEMPLATE : '';
            if ($template !== '' && str_contains($template, '{method_title}')) {
                $rendered = str_replace(
                    ['{method_title}', '{method_total}', '{region_title}'],
                    [$rendered, $total, $regionTitle], $template);
            }
            // No parenthesised total by default: the rate column /
            // checkout total already shows the price. A merchant
            // who wants it in the title tags {method_total}
            // explicitly in the method title or template.
            if (!empty($data['show_calc_desc']) && $calc !== '') {
                $rendered .= ' (' . $calc . ')';
            }
            if ($surchargeInfo !== '') {
                $rendered .= ' (' . $surchargeInfo . ')';
            }
            if ($extraTitle !== '') {
                $rendered .= ' - ' . $extraTitle;
            }
        }
        // A title made only of tags that resolved empty (e.g.
        // {method_extra_title} on a flat/free rate, where there
        // is no carrier service name) must not render blank:
        // fall back to the method's own name so the shopper
        // sees e.g. "FREE Shipping", not just "| Package: ...".
        if (trim((string)preg_replace('/[\s\|\-–—:]+/u', '',
                strip_tags((string)$rendered))) === '') {
            $fallback = trim((string)(
                $data['method_admin_title'] ?? ''));
            if ($fallback === ''
                || str_contains($fallback, '{')) {
                $fallback = trim((string)(
                    $data['method_title'] ?? ''));
            }
            $rendered = ($fallback === ''
                || str_contains($fallback, '{'))
                ? 'Shipping' : $fallback;
        }
        // Converted pickup titles can repeat the city in both
        // lines, e.g. "Pickup at Our Store - Springfield<br>
        // 123 Main Street, Springfield, IL 62701". Keep the full
        // address line and drop the repeated trailing city.
        if (preg_match('/^(.*?)(\s*[-–—]\s*)([^<]{2,80})'
                . '(<br\s*\/?>.*)$/is', $rendered, $pickupParts)
            && stripos(strip_tags($pickupParts[4]),
                trim($pickupParts[3])) !== false) {
            $rendered = $pickupParts[1] . $pickupParts[4];
        }
        // Package size the rate was quoted on, then warehouse
        // processing days / ready date. Each is appended unless
        // the method title places its tag itself or its show
        // checkbox (method + module setting, resolved by the
        // caller into $data) is off. Processing days 0 produces
        // an empty $processingInfo, so nothing shows.
        if ($packageSize !== '' && !empty($data['show_package_size'])
            && !str_contains($title, '{package_size}')
            && !str_contains($rendered, $packageSize)) {
            $rendered = trim($rendered) . ' | ' . $packageSize;
        }
        if ($processingInfo !== ''
            && !empty($data['show_processing_days'])
            && !str_contains($title, '{processing_info}')
            && !str_contains($title, '{processing_days}')
            && !str_contains($title, '{ready_date}')
            && !str_contains($rendered, $processingInfo)) {
            $rendered = trim($rendered) . ' | ' . $processingInfo;
        }
        // Region title is the pickup location (e.g. a vendor
        // branch): show it automatically when the method title
        // does not place {region_title} itself, so pickup
        // options name the location without every method title
        // needing the tag.
        if ($regionTitle !== ''
            && !str_contains($title, '{region_title}')
            && !str_contains($rendered, $regionTitle)) {
            $rendered = trim($rendered) . ' - ' . $regionTitle;
        }
        // Date/time specifiers from the shipping datetime.
        $shipTs = $data['shipping_datetime'] ?? null;
        if (is_numeric($shipTs) && (int)$shipTs > 0
            && str_contains($rendered, '%')) {
            $ts = (int)$shipTs;
            $map = [
                '%a' => date('D', $ts), '%A' => date('l', $ts),
                '%b' => date('M', $ts), '%B' => date('F', $ts),
                '%d' => date('d', $ts),
                '%e' => str_pad(date('j', $ts), 2, ' ', STR_PAD_LEFT),
                '%H' => date('H', $ts), '%I' => date('h', $ts),
                '%M' => date('i', $ts), '%p' => date('A', $ts),
                '%r' => date('h:i:s A', $ts), '%Y' => date('Y', $ts),
                '%y' => date('y', $ts), '%m' => date('m', $ts),
                '%j' => str_pad((string)((int)date('z', $ts) + 1), 3, '0', STR_PAD_LEFT),
                '%U' => date('W', $ts), '%w' => date('w', $ts),
                '%F' => date('Y-m-d', $ts), '%T' => date('H:i:s', $ts),
                '%%' => '%',
            ];
            $rendered = str_replace(array_keys($map), array_values($map), $rendered);
        }
        // Clean empty brackets left by absent pieces.
        $rendered = preg_replace('/\(\s*\)/', '', $rendered);
        $rendered = preg_replace('/[ \t]{2,}/', ' ', (string)$rendered);
        return trim((string)$rendered, " \t\n\r\0\x0B-");
    }

    /**
     * Evaluate a surcharge/discount table. A bare flat/percentage
     * amount ("3.50", "-10%") needs no band; otherwise the full
     * rate-table grammar applies with shipping / weight / price /
     * numitems / totalorderprice / numpackages metrics. Negative
     * results are discounts. No matching band = no surcharge.
     */
    public static function evaluateSurcharge(string $table, array $metrics): float
    {
        $table = trim($table);
        if ($table === '') {
            return 0.0;
        }
        if (!str_contains($table, ':') && !str_contains($table, '<')) {
            $value = self::simpleRateValue($table,
                (float)($metrics['shipping'] ?? 0));
            return $value === null ? 0.0 : round($value, 2);
        }
        $eval = self::evaluateRateTable($table, $metrics);
        return $eval['flat_rate'] === null
            ? 0.0 : round((float)$eval['flat_rate'], 2);
    }

    /**
     * Packaging weight for one package from a packaging-weights
     * table ("0-4:0.3, *:5%"): bands test the package contents
     * weight; percentages are of that weight.
     */
    public static function evaluatePackagingWeight(
        string $table, float $packageWeight, array $metrics = []
    ): float {
        $table = trim($table);
        if ($table === '') {
            return 0.0;
        }
        if (!str_contains($table, ':') && !str_contains($table, '<')) {
            $value = self::simpleRateValue($table, $packageWeight);
            return $value === null ? 0.0 : max(0.0, round($value, 4));
        }
        $metrics['weight'] = $packageWeight;
        $eval = self::evaluateRateTable($table, $metrics);
        return $eval['flat_rate'] === null
            ? 0.0 : max(0.0, round((float)$eval['flat_rate'], 4));
    }

    /* ---------------- Box Manager ---------------- */

    private $_eliteBoxes = null;

    /** Active Box Manager boxes, smallest first. */
    public function eliteBoxes(): array
    {
        if ($this->_eliteBoxes !== null) {
            return $this->_eliteBoxes;
        }
        $this->_eliteBoxes = [];
        if (!$this->cfgBool('USE_BOX_MANAGER', true)
            || !$this->tableExistsActual($this->zenxTable('boxes'))) {
            return $this->_eliteBoxes;
        }
        global $db;
        try {
            $rows = $db->Execute(
                "SELECT title, length, width, height, weight, volume, box_type"
                . " FROM " . $this->zenxTable('boxes')
                . " WHERE status = 1 AND length > 0 AND width > 0 AND height > 0"
                . " ORDER BY volume ASC, length ASC");
            while (!$rows->EOF) {
                $this->_eliteBoxes[] = $rows->fields;
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $this->_eliteBoxes;
    }

    /**
     * Smallest active box that fits the contents (any rotation)
     * and whose max weight covers the contents. When the
     * individual contents units are known, the units themselves
     * are pack-tested into the box (stacked/rotated), not just
     * the largest unit's dimensions — eight 6x3x3 items must
     * not rate in the 8x4x4 box one item fits. Null when Box
     * Manager is off, no boxes are defined, or nothing fits —
     * the caller then uses a stacked bounding box.
     */
    public static function chooseEliteBox(
        array $boxes, float $length, float $width, float $height,
        float $weight, array $units = []
    ): ?array {
        $need = [$length, $width, $height];
        sort($need);
        if ($need[2] <= 0) {
            return null;
        }
        $knownUnits = [];
        foreach ($units as $unit) {
            if (!is_array($unit) || count($unit) < 3
                || min((float)$unit[0], (float)$unit[1],
                    (float)$unit[2]) <= 0) {
                $knownUnits = [];
                break;
            }
            $knownUnits[] = [(float)$unit[0], (float)$unit[1],
                (float)$unit[2]];
        }
        $contentsVolume = 0.0;
        foreach ($knownUnits as $unit) {
            $contentsVolume += $unit[0] * $unit[1] * $unit[2];
        }
        static $packCache = [];
        $unitsKey = $knownUnits === [] ? ''
            : md5(json_encode($knownUnits));
        foreach ($boxes as $box) {
            if ((float)($box['weight'] ?? 0) > 0
                && (float)$box['weight'] < $weight) {
                continue;
            }
            $have = [(float)($box['length'] ?? 0),
                (float)($box['width'] ?? 0), (float)($box['height'] ?? 0)];
            $sorted = $have;
            sort($sorted);
            if ($sorted[0] < $need[0] || $sorted[1] < $need[1]
                || $sorted[2] < $need[2]) {
                continue;
            }
            if (count($knownUnits) > 1) {
                if ($have[0] * $have[1] * $have[2]
                        < $contentsVolume - 0.001) {
                    continue;
                }
                $cacheKey = $unitsKey . '|'
                    . implode('x', $sorted);
                if (!isset($packCache[$cacheKey])) {
                    $container = $sorted;
                    rsort($container);
                    $packCache[$cacheKey] = self::contentsPackInto(
                        $knownUnits, $container);
                }
                if (!$packCache[$cacheKey]) {
                    continue;
                }
            }
            return ['title' => (string)($box['title'] ?? ''),
                'length' => (float)$box['length'],
                'width' => (float)$box['width'],
                'height' => (float)$box['height']];
        }
        return null;
    }

    /**
     * Feasible bounding box for multi-unit contents when no
     * Box Manager box fits (or Box Manager is off): units
     * stacked on the largest footprint. Never rate several
     * units at one unit's dimensions.
     */
    public static function stackedBoundingBox(array $units): array
    {
        $length = 0.0;
        $width = 0.0;
        $height = 0.0;
        foreach ($units as $unit) {
            if (!is_array($unit) || count($unit) < 3) {
                continue;
            }
            $dims = [(float)$unit[0], (float)$unit[1],
                (float)$unit[2]];
            if (min($dims) <= 0) {
                continue;
            }
            rsort($dims);
            $length = max($length, $dims[0]);
            $width = max($width, $dims[1]);
            $height += $dims[2];
        }
        return [$length, $width, $height];
    }

    /** Trim a dimension/weight for display: 20.00 -> 20, 4.40 -> 4.4. */
    public static function trimNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }

    /**
     * Package size a rate was quoted on, e.g.
     * "Package: 20x6x6 in, 4.4 lb" (box title first when Box
     * Manager chose the box). Identical packages are grouped
     * with a count (e.g. "24 x 48x7x5 in, 26.15 lb each").
     * Empty when no package has dimensions.
     */
    public static function packageSizeDesc(array $packages): string
    {
        $unit = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT')
            ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT : 'lb';
        $parts = [];
        $grouped = [];
        foreach ($packages as $package) {
            $l = (float)($package['length'] ?? 0);
            $w = (float)($package['width'] ?? 0);
            $h = (float)($package['height'] ?? 0);
            if ($l <= 0 || $w <= 0 || $h <= 0) {
                continue;
            }
            $size = self::trimNumber($l) . 'x' . self::trimNumber($w)
                . 'x' . self::trimNumber($h) . ' in';
            $boxTitle = trim((string)($package['box_title'] ?? ''));
            if ($boxTitle !== ''
                && !str_contains(strtolower($boxTitle),
                    strtolower(str_replace(' in', '', $size)))) {
                $size = $boxTitle . ' ' . $size;
            }
            $weight = (float)($package['weight'] ?? 0);
            if (!isset($grouped[$size])) {
                $grouped[$size] = ['count' => 0, 'weight' => $weight];
            }
            $grouped[$size]['count']++;
        }
        if ($grouped === []) {
            // No dimensions entered on the contents, so Box
            // Manager cannot pick a box. Still show the rated
            // weight in the title instead of nothing, so the
            // order screen shows what shipped (e.g. UPS Ground
            // | Package: 50 lb) and the missing dimensions are
            // obvious. Box size appears once the product has
            // length/width/height entered.
            $weights = [];
            foreach ($packages as $package) {
                $weight = (float)($package['weight'] ?? 0);
                if ($weight > 0) {
                    $weights[] = self::trimNumber($weight)
                        . ' ' . $unit;
                }
            }
            if ($weights === []) {
                return '';
            }
            return (count($weights) > 1 ? 'Packages: ' : 'Package: ')
                . implode('; ', $weights);
        }
        $totalPackages = 0;
        foreach ($grouped as $size => $info) {
            $totalPackages += $info['count'];
            $part = $size;
            if ($info['count'] > 1) {
                $part = $info['count'] . ' x ' . $size;
            }
            if ($info['weight'] > 0) {
                $part .= ', ' . self::trimNumber($info['weight'])
                    . ' ' . $unit . ($info['count'] > 1 ? ' each' : '');
                if ($info['count'] > 1) {
                    $part .= ' (' . self::trimNumber(
                        $info['weight'] * $info['count'])
                        . ' ' . $unit . ' total)';
                }
            }
            $parts[] = $part;
        }
        return ($totalPackages > 1 ? 'Packages: ' : 'Package: ')
            . implode('; ', $parts);
    }

    /**
     * Freight shipment summary, clean like zenX Shipping:
     * "1 Pallet 48x40x36" - pallet count (1 unless over
     * 2,000 lb per pallet), standard 48x40 footprint, stack
     * height from the carton height (at least 36, at most 72).
     * No weight, no carton count: freight cartons ride on
     * pallet(s), they are never shown as packages.
     */
    public static function palletDesc(array $packages, float $totalWeight): string
    {
        $cartons = count($packages);
        if ($cartons === 0 && $totalWeight <= 0) {
            return '';
        }
        $pallets = max(1, (int)ceil(max(1.0, $totalWeight) / 2000));
        $height = 36.0;
        foreach ($packages as $package) {
            $height = max($height, min(72.0,
                (float)($package['height'] ?? 0)
                * max(1, (int)ceil($cartons / 4))));
        }
        return $pallets . ' Pallet' . ($pallets === 1 ? '' : 's')
            . ' 48x40x' . self::trimNumber($height);
    }

    /**
     * Clean freight carrier/service name, like zenX Shipping:
     * "Freight — Tforce Freight Standard". Long ALL-CAPS
     * words are title-cased (short acronyms and USPS stay),
     * generic Transportation/Transport is dropped, and a
     * trailing "(Freight)" never repeats.
     */
    public static function cleanFreightName(
        string $carrier, string $service = ''
    ): string {
        $short = static function (string $name): string {
            $name = preg_replace_callback('/\b[A-Z]{3,}\b/',
                static function ($m) {
                    // Carrier acronyms stay; ordinary words
                    // title-case (FORWARD AIR -> Forward Air).
                    $keep = ['AAA', 'ABF', 'DHL', 'UPS', 'USPS',
                        'XPO', 'SAIA', 'YRC'];
                    return in_array($m[0], $keep, true) ? $m[0]
                        : ucfirst(strtolower($m[0]));
                }, trim(strip_tags($name)));
            $name = preg_replace(
                '/\bTransportation\b|\bTransport\b/', '', (string)$name);
            return trim((string)preg_replace('/\s+/', ' ', (string)$name));
        };
        $carrier = $short(preg_replace(
            ['/\s*\(Freight\)\s*$/i',
             '/,?\s+(Inc|LLC|L\.L\.C\.|Corp|Corporation|Company|Co)\.?$/i'],
            '', trim($carrier)));
        $service = $short($service);
        if ($carrier === '') {
            $carrier = $service !== '' ? $service : 'Freight';
            $service = '';
        }
        if ($service !== ''
            && stripos($carrier, $service) === false) {
            $carrier .= ' ' . $service;
        }
        return 'Freight — ' . $carrier;
    }

    /**
     * Clean freight ETA line, like zenX Shipping:
     * "ETA: arrive by Dec 24 (incl. 2-day processing)".
     * Processing + carrier transit business days (weekends
     * skipped); a transit range uses its far end, so the
     * date is a by-date. Empty when the carrier gave no
     * transit estimate - never guessed.
     */
    public static function etaArriveByInfo(
        int $processingDays, ?int $transitMin, ?int $transitMax = null,
        int $fromTs = 0
    ): string {
        if ($transitMin === null || $transitMin < 0) {
            return '';
        }
        $addBusiness = static function (int $ts, int $days): int {
            $added = 0;
            while ($added < $days) {
                $ts = strtotime('+1 day', $ts);
                if ((int)date('N', $ts) < 6) {
                    $added++;
                }
            }
            return $ts;
        };
        $from = $fromTs > 0 ? $fromTs : time();
        $ready = $addBusiness($from, max(0, $processingDays));
        $transit = max($transitMin, (int)($transitMax ?? 0));
        $arrive = $addBusiness($ready, $transit);
        $text = 'ETA: arrive by ' . date('M j', $arrive);
        if ($processingDays > 0) {
            $text .= ' (incl. ' . $processingDays . '-day processing)';
        }
        return $text;
    }

    /**
     * Ready date after N warehouse processing (business) days,
     * skipping Saturday/Sunday, from $fromTs (default now).
     * Returns [ready date text, processing info text]; both
     * empty when $days is 0 (zero hides processing display).
     */
    public static function processingInfo(int $days, int $fromTs = 0): array
    {
        $days = max(0, $days);
        if ($days === 0) {
            return ['', ''];
        }
        $ts = $fromTs > 0 ? $fromTs : time();
        $added = 0;
        while ($added < $days) {
            $ts = strtotime('+1 day', $ts);
            if ((int)date('N', $ts) < 6) {
                $added++;
            }
        }
        $ready = date('M j', $ts);
        $info = 'Processing: ' . $days . ($days === 1 ? ' day' : ' days')
            . ' | Ready by ' . $ready;
        return [$ready, $info];
    }

    /**
     * Rate-table dimension metrics for one package: contents
     * dimensions sorted longest / middle / shortest (inches),
     * before Box Manager carton choice, so <length> can test
     * whether the contents fit an envelope. Unknown dimensions
     * return the over-limit sentinel used by evaluateRateTable().
     */
    public static function dimensionMetricsForPackage(array $package): array
    {
        if (isset($package['dimension_length'],
                $package['dimension_width'], $package['dimension_height'])) {
            return [
                'length' => (float)$package['dimension_length'],
                'width' => (float)$package['dimension_width'],
                'height' => (float)$package['dimension_height'],
            ];
        }
        $dims = [
            (float)($package['contents_length']
                ?? $package['length'] ?? 0),
            (float)($package['contents_width']
                ?? $package['width'] ?? 0),
            (float)($package['contents_height']
                ?? $package['height'] ?? 0),
        ];
        if (min($dims) <= 0) {
            return ['length' => 999999.0, 'width' => 999999.0,
                'height' => 999999.0];
        }
        rsort($dims);
        return ['length' => $dims[0], 'width' => $dims[1],
            'height' => $dims[2]];
    }

    /** Largest dimension metrics across a shipment's packages. */
    public static function dimensionMetricsForPackages(array $packages): array
    {
        $out = ['length' => 0.0, 'width' => 0.0, 'height' => 0.0];
        foreach ($packages as $package) {
            $dims = self::dimensionMetricsForPackage($package);
            foreach ($out as $key => $value) {
                $out[$key] = max($value, (float)$dims[$key]);
            }
        }
        return $out;
    }

    /**
     * Split applicable lines into the least packages under a max
     * package weight (first-fit decreasing by unit weight;
     * over-max units ship alone), then add each package's
     * packaging weight. Price/numitems totals are unaffected.
     * Returns packages with weight (incl. packaging),
     * contents_weight, packaging_weight and max dims.
     */
    public static function advancedPackages(
        array $lines, float $maxWeight, string $packagingTable = '',
        array $metrics = [], array $boxManagerBoxes = []
    ): array {
        $units = [];
        foreach ($lines as $line) {
            $count = max(1, (int)($line['units'] ?? 1));
            for ($i = 0; $i < $count; $i++) {
                $units[] = [
                    'weight' => max(0.01, (float)($line['unit_weight'] ?? 0)),
                    'length' => (float)($line['length'] ?? 0),
                    'width' => (float)($line['width'] ?? 0),
                    'height' => (float)($line['height'] ?? 0),
                    'own_box' => !empty($line['own_box']),
                ];
            }
        }
        if ($units === []) {
            $units[] = ['weight' => 0.01, 'length' => 0, 'width' => 0,
                'height' => 0, 'own_box' => false];
        }
        $pack = static function (float $limit) use ($units): array {
            $sorted = $units;
            usort($sorted, static fn($a, $b) => $b['weight'] <=> $a['weight']);
            $boxes = [];
            foreach ($sorted as $unit) {
                if (!empty($unit['own_box'])
                    || $limit <= 0 || $unit['weight'] >= $limit) {
                    $boxes[] = [$unit];
                    continue;
                }
                $placed = false;
                foreach ($boxes as &$box) {
                    if (!empty($box[0]['own_box'])) {
                        continue;
                    }
                    $boxWeight = array_sum(array_column($box, 'weight'));
                    if ($boxWeight + $unit['weight'] <= $limit) {
                        $box[] = $unit;
                        $placed = true;
                        break;
                    }
                }
                unset($box);
                if (!$placed) {
                    $boxes[] = [$unit];
                }
            }
            return $boxes;
        };
        $boxes = $pack($maxWeight);
        // If packaging pushes a multi-unit package over the max,
        // re-split once with the packaging allowance reserved.
        if ($packagingTable !== '' && $maxWeight > 0) {
            $reserve = 0.0;
            foreach ($boxes as $box) {
                $contents = array_sum(array_column($box, 'weight'));
                $boxMetrics = array_merge($metrics,
                    self::dimensionMetricsForPackage([
                        'contents_length' => max(array_column($box, 'length')),
                        'contents_width' => max(array_column($box, 'width')),
                        'contents_height' => max(array_column($box, 'height')),
                    ]));
                $reserve = max($reserve, self::evaluatePackagingWeight(
                    $packagingTable, $contents, $boxMetrics));
            }
            if ($reserve > 0 && $reserve < $maxWeight) {
                $repacked = $pack($maxWeight - $reserve);
                // Only accept the re-split when it does not create
                // more packages than necessary beyond one extra.
                if (count($repacked) <= count($boxes) + 1) {
                    $boxes = $repacked;
                }
            }
        }
        $packages = [];
        foreach ($boxes as $box) {
            $contents = array_sum(array_column($box, 'weight'));
            $contentsLength = max(array_column($box, 'length'));
            $contentsWidth = max(array_column($box, 'width'));
            $contentsHeight = max(array_column($box, 'height'));
            // Sorted contents dimensions for <length>/<width>/
            // <height>. Any unit with a missing dimension makes
            // the package dimensions unknown (over-limit), even
            // if another unit in the package has dimensions.
            $dimensionsKnown = true;
            $dimensionLength = 0.0;
            $dimensionWidth = 0.0;
            $dimensionHeight = 0.0;
            foreach ($box as $unit) {
                $unitDims = [(float)$unit['length'],
                    (float)$unit['width'], (float)$unit['height']];
                if (min($unitDims) <= 0) {
                    $dimensionsKnown = false;
                    continue;
                }
                rsort($unitDims);
                $dimensionLength = max($dimensionLength, $unitDims[0]);
                $dimensionWidth = max($dimensionWidth, $unitDims[1]);
                $dimensionHeight = max($dimensionHeight, $unitDims[2]);
            }
            if (!$dimensionsKnown) {
                $dimensionLength = $dimensionWidth
                    = $dimensionHeight = 999999.0;
            }
            $packaging = self::evaluatePackagingWeight(
                $packagingTable, $contents, array_merge($metrics, [
                    'length' => $dimensionLength,
                    'width' => $dimensionWidth,
                    'height' => $dimensionHeight,
                ]));
            $contentsVolume = 0.0;
            foreach ($box as $unit) {
                $contentsVolume += (float)$unit['length']
                    * (float)$unit['width'] * (float)$unit['height'];
            }
            $ownBox = !empty($box[0]['own_box']);
            $unitDims = array_map(static fn($unit) => [
                (float)$unit['length'], (float)$unit['width'],
                (float)$unit['height']], $box);
            // Box Manager: loose contents ship in the smallest
            // active box the actual units pack into; own-box
            // items keep their own dimensions and ship alone.
            $chosen = $ownBox ? null : self::chooseEliteBox(
                $boxManagerBoxes, (float)$contentsLength, (float)$contentsWidth,
                (float)$contentsHeight, $contents, $unitDims);
            if ($chosen === null && !$ownBox
                && count($unitDims) > 1 && $dimensionsKnown) {
                [$stackL, $stackW, $stackH]
                    = self::stackedBoundingBox($unitDims);
                if ($stackL > 0 && $stackW > 0 && $stackH > 0) {
                    $chosen = ['title' => '', 'length' => $stackL,
                        'width' => $stackW, 'height' => $stackH];
                }
            }
            $packages[] = [
                'weight' => round($contents + $packaging, 4),
                'contents_weight' => round($contents, 4),
                'packaging_weight' => $packaging,
                'length' => $chosen['length'] ?? $contentsLength,
                'width' => $chosen['width'] ?? $contentsWidth,
                'height' => $chosen['height'] ?? $contentsHeight,
                'contents_length' => $contentsLength,
                'contents_width' => $contentsWidth,
                'contents_height' => $contentsHeight,
                'contents_volume' => round($contentsVolume, 4),
                'contents_units' => array_map(static fn($unit) => [
                    (float)$unit['length'], (float)$unit['width'],
                    (float)$unit['height']], $box),
                'contents_unit_weights' => array_map(
                    static fn($unit) => (float)$unit['weight'], $box),
                'dimension_length' => $dimensionLength,
                'dimension_width' => $dimensionWidth,
                'dimension_height' => $dimensionHeight,
                'dimensions_known' => $dimensionsKnown,
                'box_title' => $chosen['title'] ?? '',
                'own_box' => $ownBox,
                'units' => count($box),
            ];
        }
        return $packages;
    }

    /**
     * Exact-cover combinations: every line covered exactly once,
     * each method used at most once. Options carry 'lines'
     * (line keys), 'method_ref' and 'cost'. Returns combinations
     * (lists of option indexes) cheapest first, capped.
     */
    public static function exactCoverCombinations(
        array $options, array $lineKeys, int $cap = 50
    ): array {
        $lineKeys = array_values($lineKeys);
        if ($lineKeys === []) {
            return [[]];
        }
        $results = [];
        $search = static function (
            array $uncovered, array $chosen, array $usedMethods
        ) use (&$search, &$results, $options, $cap): void {
            if (count($results) >= $cap * 4) {
                return;
            }
            if ($uncovered === []) {
                $results[] = $chosen;
                return;
            }
            $first = $uncovered[0];
            foreach ($options as $idx => $option) {
                if (!in_array($first, $option['lines'] ?? [], true)) {
                    continue;
                }
                $ref = (int)($option['method_ref'] ?? 0);
                if ($ref > 0 && isset($usedMethods[$ref])) {
                    continue;
                }
                $remaining = array_values(array_diff(
                    $uncovered, $option['lines'] ?? []));
                if (count($remaining)
                    !== count($uncovered) - count($option['lines'] ?? [])) {
                    continue; // option covers an already-covered line
                }
                $nextUsed = $usedMethods;
                if ($ref > 0) {
                    $nextUsed[$ref] = true;
                }
                $search($remaining, [...$chosen, $idx], $nextUsed);
            }
        };
        $search($lineKeys, [], []);
        usort($results, static function ($a, $b) use ($options) {
            $cost = static fn($combo) => array_sum(array_map(
                static fn($i) => (float)($options[$i]['cost'] ?? 0), $combo));
            return $cost($a) <=> $cost($b);
        });
        return array_slice($results, 0, $cap);
    }

    /**
     * Customer-facing origin label for one leg of a mixed cart,
     * e.g. "Our Store (Springfield, IL)" or
     * "Vendor Warehouse (Shelbyville, IL)". Derived from the method
     * admin title and its Source city/state; a pickup region's
     * centre (branch) city wins over the method source, because
     * that is where the customer actually collects. Stock /
     * local-delivery / free-shipping methods sourced at the
     * store read as "Our Store", never as a vendor.
     */
    public static function shipmentLabel(
        array $method, array $region
    ): string {
        $admin = trim((string)($method['admin_title'] ?? ''));
        $title = trim(strip_tags(
            (string)($method['method_title'] ?? '')));
        $regionTitle = trim((string)($region['region_title'] ?? ''));
        $isPickup = (bool)preg_match(
            '/pick\s*-?\s*up|will\s*call/i',
            $admin . ' ' . $title . ' ' . $regionTitle);
        $city = trim((string)($method['source_city'] ?? ''));
        $state = strtoupper(trim((string)(
            $method['source_state'] ?? '')));
        if ($isPickup
            && trim((string)($region['source_city'] ?? '')) !== '') {
            $city = trim((string)$region['source_city']);
            $state = strtoupper(trim((string)(
                $region['source_state'] ?? $state)));
        }
        $name = '';
        if (preg_match('/^vendor\s+pick\s*-?\s*up\s*[-–—:]\s*(.+)$/i',
                $admin, $m)) {
            $name = trim($m[1]);
        } elseif (preg_match(
                '/pick\s*-?\s*up\s+at\s+(.+?)(?:\s*\{|\s*<br|\s*$)/i',
                (string)($method['method_title'] ?? ''), $m)) {
            $name = trim(strip_tags($m[1]));
            $name = trim((string)preg_replace(
                '/\s*[-–—]\s*[^<]+$/', '', $name));
        }
        if ($name === '' || strcasecmp($name, 'our store') === 0
            || preg_match('/^(stock|stock\s*[-–—]\s*local|'
                . 'local\s+delivery.*|free\s+shipping)$/i', $admin)) {
            $name = preg_match('/^(stock|stock\s*[-–—]\s*local|'
                    . 'local\s+delivery.*|free\s+shipping)$/i', $admin)
                || strcasecmp($name, 'our store') === 0
                ? 'Our Store' : $admin;
        }
        if (strcasecmp($name, 'Our Store') !== 0) {
            $name = str_replace('_', ' ', $name);
            $name = trim((string)preg_replace(
                '/\s*[-–—]?\s*(freight\s+shipping|freight|shipping|'
                . 'standard|not\s*-?\s*free(\s+shipping)?|'
                . 'ready\s+to\s+ship|parcel)$/i', '', $name));
            $name = trim((string)preg_replace(
                '/\s+/', ' ', $name), " \t-–—");
            if ($name === '') {
                $name = $city !== '' ? $city : 'Warehouse';
            }
        }
        $location = trim($city . ($state !== ''
            ? ($city !== '' ? ', ' : '') . $state : ''));
        if ($location !== ''
            && stripos($name, $city) === false) {
            $name .= ' (' . $location . ')';
        }
        return $name;
    }

    /**
     * Compact one leg title for a multi-shipment combination:
     * package-size clutter (repeated on every combination) and
     * a trailing region title already named in the shipment
     * label come out; service, pallet, processing and ETA stay.
     */
    public static function compactLegTitle(array $leg): string
    {
        $title = trim((string)($leg['title'] ?? ''));
        $title = (string)preg_replace(
            '/\s*\|\s*Packages?:\s*[^|]+/i', '', $title);
        $regionTitle = trim((string)($leg['region_title'] ?? ''));
        if ($regionTitle !== '') {
            $title = (string)preg_replace(
                '/\s*[-–—]\s*' . preg_quote($regionTitle, '/')
                . '\s*$/', '', $title);
        }
        // A pickup address sits on its own <br> line in the
        // leg title; keep it as an indented line instead of
        // gluing it to the service name with a dash.
        $title = (string)preg_replace(
            '/<br\s*\/?>/i', '<br>&nbsp;&nbsp;&nbsp;', $title);
        $title = strip_tags($title,
            '<strong><em><span><br>');
        // Removing the package segment can leave the next
        // segment glued to its pipe ("Ground Advantage|
        // Processing"); normalise pipe spacing.
        $title = (string)preg_replace('/\s*\|\s*/', ' | ', $title);
        $title = (string)preg_replace('/[ \t]{2,}/', ' ', $title);
        $title = trim($title, " \t|");
        // Split every pipe segment onto its own indented line
        // (service/address, pallet, processing, ETA), so a
        // shipment block reads as short stacked lines instead
        // of one long pipe chain wrapping mid-phrase.
        return str_replace(' | ',
            '<br>&nbsp;&nbsp;&nbsp;', $title);
    }

    /**
     * Title for a combination. Single-leg combinations keep
     * their leg title untouched. Multi-shipment combinations
     * name every shipment, where it ships from, and what that
     * shipment's shipping costs, one line per shipment, with
     * the combined total up top — so a pickup+pickup option
     * reading $0.00 is plainly two free pickups, not a free-
     * shipping qualification, and the price in the Rates
     * column is plainly the sum of the shipment prices:
     *   2 shipments — Total shipping $6.01
     *
     *   Shipment 1 — from Our Store (Springfield, IL) — $6.01
     *     USPS Ground Advantage …
     *     Processing: 2 days | ETA: arrive by …
     *
     *   Shipment 2 — from Vendor Warehouse (Shelbyville, IL) — $0.00
     *     Pickup at Vendor Warehouse
     */
    public static function mixedComboTitle(array $legs): string
    {
        if (count($legs) < 2) {
            return trim((string)($legs[0]['title'] ?? 'Shipping'));
        }
        $legs = array_values($legs);
        $legCost = static fn(array $leg): float => round(
            (float)($leg['cost_gross'] ?? $leg['cost'] ?? 0), 2);
        $total = round(array_sum(array_map($legCost, $legs)), 2);
        $parts = ['<strong>' . count($legs) . ' shipments'
            . ' — Total shipping '
            . self::formatMoney($total) . '</strong>'];
        foreach ($legs as $i => $leg) {
            $label = trim((string)($leg['shipment_label'] ?? ''));
            // One block per shipment, blank line between blocks:
            // a bold heading naming the shipment, where it ships
            // from and its price, then the service indented
            // under it. Run together as one paragraph the
            // shipments blur into each other.
            $parts[] = '<strong>Shipment ' . ($i + 1)
                . ($label !== '' ? ' — from ' . $label : '')
                . ' — ' . self::formatMoney($legCost($leg))
                . '</strong><br>&nbsp;&nbsp;&nbsp;'
                . self::compactLegTitle($leg);
        }
        $allPickup = true;
        foreach ($legs as $leg) {
            if (empty($leg['pickup'])) {
                $allPickup = false;
                break;
            }
        }
        if ($allPickup && $total <= 0.0) {
            $parts[] = '<em>'
                . (count($legs) === 2
                    ? 'Both shipments are pickup'
                    : 'All shipments are pickup')
                . ' — no shipping charge.</em>';
        }
        return implode('<br><br>', $parts);
    }

    /**
     * Curate mixed-cart combinations down to a short, readable
     * list instead of the full cross product (every store
     * option × every vendor option). The cheapest combination
     * for each pickup/shipped pattern per shipment partition
     * is kept — two shipments give at most four: pickup+pickup,
     * shipped+pickup, pickup+shipped, shipped+shipped — plus
     * the fastest all-shipped combination when it arrives
     * sooner than the cheapest all-shipped one. Carts with no
     * multi-shipment combination are returned untouched, so
     * single-shipment service choice (Ground vs Priority vs
     * Local) is never curated away. Set Mixed Cart
     * Combinations = all for every viable combination.
     */
    public static function curateMixedCombos(array $combos): array
    {
        $hasMulti = false;
        foreach ($combos as $combo) {
            if (count($combo['legs'] ?? []) > 1) {
                $hasMulti = true;
                break;
            }
        }
        if (!$hasMulti) {
            return $combos;
        }
        $byCost = $combos;
        usort($byCost, static fn($a, $b) =>
            (float)($a['cost_gross'] ?? $a['cost'] ?? 0)
            <=> (float)($b['cost_gross'] ?? $b['cost'] ?? 0));
        $kept = [];
        $keptIds = [];
        $keep = static function (array $combo)
            use (&$kept, &$keptIds): void {
            $id = (string)($combo['id'] ?? '');
            if ($id === '' || isset($keptIds[$id])) {
                return;
            }
            $keptIds[$id] = true;
            $kept[] = $combo;
        };
        $seenPatterns = [];
        foreach ($byCost as $combo) {
            $legs = array_values($combo['legs'] ?? []);
            $patternParts = [];
            foreach ($legs as $leg) {
                $lines = array_map('intval', $leg['lines'] ?? []);
                sort($lines);
                $patternParts[] = implode(',', $lines) . ':'
                    . (!empty($leg['pickup']) ? 'pickup' : 'shipped');
            }
            sort($patternParts);
            $pattern = implode('|', $patternParts);
            if (isset($seenPatterns[$pattern])) {
                continue;
            }
            $seenPatterns[$pattern] = true;
            $keep($combo);
        }
        // Fastest all-shipped, when it beats the cheapest
        // all-shipped on arrival (e.g. Priority vs Ground).
        $etaOf = static function (array $combo): int {
            $eta = 0;
            foreach (($combo['legs'] ?? []) as $leg) {
                $eta = max($eta, (int)($leg['eta_days'] ?? 999));
            }
            return $eta;
        };
        $allShipped = array_values(array_filter($byCost,
            static function ($combo) {
                foreach (($combo['legs'] ?? []) as $leg) {
                    if (!empty($leg['pickup'])) {
                        return false;
                    }
                }
                return ($combo['legs'] ?? []) !== [];
            }));
        if ($allShipped !== []) {
            $cheapestShippedEta = $etaOf($allShipped[0]);
            // Same methods only: a faster service of the same
            // method (Priority vs Ground) earns its place; a
            // different method that merely looks fast on paper
            // (Local Delivery at $150 beside Ground at $6) does
            // not add another combination back.
            $cheapestRefs = array_map(
                static fn($leg) => (int)($leg['method_ref'] ?? 0),
                $allShipped[0]['legs'] ?? []);
            sort($cheapestRefs);
            $fastest = null;
            foreach ($allShipped as $combo) {
                $refs = array_map(
                    static fn($leg) => (int)($leg['method_ref'] ?? 0),
                    $combo['legs'] ?? []);
                sort($refs);
                if ($refs !== $cheapestRefs) {
                    continue;
                }
                if ($fastest === null
                    || $etaOf($combo) < $etaOf($fastest)) {
                    $fastest = $combo;
                }
            }
            if ($fastest !== null
                && $etaOf($fastest) < $cheapestShippedEta) {
                $keep($fastest);
            }
        }
        if (count($kept) > 6) {
            // Three or more shipments: keep the essentials —
            // cheapest overall, all-pickup, all-shipped and
            // fastest — then the cheapest remaining patterns.
            $essential = [];
            $essentialIds = [];
            $addEssential = static function (?array $combo)
                use (&$essential, &$essentialIds): void {
                if ($combo === null) {
                    return;
                }
                $id = (string)($combo['id'] ?? '');
                if ($id === '' || isset($essentialIds[$id])) {
                    return;
                }
                $essentialIds[$id] = true;
                $essential[] = $combo;
            };
            $addEssential($byCost[0] ?? null);
            foreach ($kept as $combo) {
                $pickups = 0;
                foreach (($combo['legs'] ?? []) as $leg) {
                    $pickups += !empty($leg['pickup']) ? 1 : 0;
                }
                if ($pickups === count($combo['legs'] ?? [])) {
                    $addEssential($combo);
                    break;
                }
            }
            $addEssential($allShipped[0] ?? null);
            foreach ($kept as $combo) {
                if (count($essential) >= 6) {
                    break;
                }
                $addEssential($combo);
            }
            $kept = array_slice($essential, 0, 6);
        }
        usort($kept, static fn($a, $b) =>
            (float)($a['cost_gross'] ?? $a['cost'] ?? 0)
            <=> (float)($b['cost_gross'] ?? $b['cost'] ?? 0));
        return $kept;
    }

    private function taxRateForClass(int $taxClassId, array $dest): float
    {
        if ($taxClassId < 1 || !function_exists('zen_get_tax_rate')) {
            return 0.0;
        }
        try {
            return (float)zen_get_tax_rate($taxClassId,
                (int)($dest['country_id'] ?? 0), (int)($dest['zone_id'] ?? 0));
        } catch (Throwable $e) {
            return 0.0;
        }
    }

    private function carrierConfigFor(
        array $configs, int $methodRef, string $carrier, int $regionId
    ): array {
        $byRegion = $configs[$methodRef][$carrier] ?? [];
        $row = $byRegion[$regionId] ?? $byRegion[0] ?? [];
        $json = [];
        if (!empty($row['config_json'])) {
            $decoded = json_decode((string)$row['config_json'], true);
            if (is_array($decoded)) {
                // Secrets never belong in config_json; ignore them.
                foreach (array_keys($decoded) as $key) {
                    if (preg_match('/secret|password|api_?key|token/i',
                            (string)$key)) {
                        unset($decoded[$key]);
                    }
                }
                $json = $decoded;
            }
        }
        return ['row' => $row, 'json' => $json];
    }

    /**
     * Method/region quote for the method-covered cart lines.
     * Returns null when no method is configured (legacy
     * path untouched). Otherwise:
     * ['combos'=>[...], 'covered_refs'=>['group:item',...],
     *  'contact_error'=>?string, 'error'=>?string, 'debug'=>[...]]
     * Combo cost is gross (incl. its tax); cost_net/tax_rate are
     * carried for the caller's tax presentation.
     */
    public function advancedQuote(
        array $lines, array $dest, float $cartTotal, array $opts = []
    ): ?array {
        $refs = $this->advancedMethodRefs();
        if ($refs === []) {
            return null;
        }
        $debug = [];
        if (trim((string)($dest['residential_debug'] ?? '')) !== '') {
            $debug[] = (string)$dest['residential_debug'];
        }
        $methods = $this->loadAdvancedMethods($refs);
        if ($methods === []) {
            return null;
        }
        $selections = $this->loadAdvancedSelections($refs);
        $regionsByMethod = $this->loadAdvancedRegions($refs);
        $configs = $this->loadCarrierConfigs($refs);
        $usageCounts = $this->methodUsageCounts($refs);
        $compensation = (float)$this->cfg(
            'SERVER_TIME_COMPENSATION_HOURS', '0');
        $now = isset($opts['now']) ? (int)$opts['now'] : time();

        foreach ($lines as $i => &$line) {
            $line['line_key'] = $i;
        }
        unset($line);
        if ($lines === []) {
            return null;
        }
        $lines = $this->enrichAdvancedLines($lines, $regionsByMethod);

        // Active methods: at least one schedule instance available.
        $active = [];
        foreach ($methods as $ref => $method) {
            $instances = self::scheduleInstances(
                $method, $now, $compensation, $usageCounts);
            if ($instances === []) {
                $debug[] = 'Method ' . $ref . ' unavailable (schedule/usage)';
                continue;
            }
            $method['instances'] = $instances;
            $active[$ref] = $method;
        }
        if ($active === []) {
            return ['combos' => [], 'covered_keys' => [],
                'contact_error' => null,
                'error' => defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR')
                    ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR
                    : 'Shipping rates are unavailable for this order right now.',
                'debug' => $debug];
        }
        // Explicit applicability per active method.
        $explicit = [];
        $assignedToSpecific = [];
        foreach ($active as $ref => $method) {
            $methodSelections = $selections[$ref] ?? [];
            $keys = [];
            foreach ($lines as $line) {
                if ($methodSelections !== []) {
                    $match = self::lineMatchesSelections(
                        $line, $methodSelections);
                } elseif (!empty($method['fallover'])) {
                    // Fallover with no explicit selections covers
                    // only unassigned lines (added below).
                    $match = false;
                } else {
                    // No selections and not fallover: applies to
                    // every product (single-method stores).
                    $match = true;
                }
                if ($match) {
                    $keys[] = (int)$line['line_key'];
                }
            }
            $explicit[$ref] = $keys;
            if (empty($method['fallover'])) {
                foreach ($keys as $key) {
                    $assignedToSpecific[$key] = true;
                }
            }
        }
        // Always-free products ship free whatever their method
        // assignment: a free-shipping method (title says free,
        // not "not free", and a region table contains a zero
        // flat rate) also covers always-free lines, so they can
        // ride its $0 rate even with no selection matching them.
        $honourFreeFlags = $this->cfgBool(
            'HONOUR_FREE_SHIPPING_FLAGS', true);
        if ($honourFreeFlags) {
            foreach ($active as $ref => $method) {
                $titleHay = strtolower(trim(
                    (string)($method['admin_title'] ?? '') . ' '
                    . (string)($method['method_title'] ?? '')));
                if (!str_contains($titleHay, 'free')
                    || str_contains($titleHay, 'not free')
                    || preg_match('/pick\s*-?\s*up|will\s*call/',
                        $titleHay)) {
                    continue;
                }
                $hasZeroFlat = false;
                foreach (($regionsByMethod[$ref] ?? []) as $regionRow) {
                    if (preg_match('/(^|[:,])0(\.0+)?([,\]<]|$)/',
                            (string)($regionRow['table_of_rates'] ?? ''))) {
                        $hasZeroFlat = true;
                        break;
                    }
                }
                if (!$hasZeroFlat) {
                    continue;
                }
                foreach ($lines as $line) {
                    if (!empty($line['always_free'])
                        && !in_array((int)$line['line_key'],
                            $explicit[$ref], true)) {
                        $explicit[$ref][] = (int)$line['line_key'];
                    }
                }
            }
        }
        $applicable = [];
        $coveredKeys = [];
        foreach ($active as $ref => $method) {
            $keys = $explicit[$ref];
            if (!empty($method['fallover'])) {
                foreach ($lines as $line) {
                    $key = (int)$line['line_key'];
                    if (!isset($assignedToSpecific[$key])
                        && !in_array($key, $keys, true)) {
                        $keys[] = $key;
                    }
                }
            }
            sort($keys);
            $applicable[$ref] = $keys;
            foreach ($keys as $key) {
                $coveredKeys[$key] = true;
            }
            $debug[] = 'Method ' . $ref . ' ('
                . trim((string)($method['admin_title'] ?? '')) . ') covers lines '
                . implode(',', $keys);
        }
        $coveredKeys = array_keys($coveredKeys);
        sort($coveredKeys);
        if (count($coveredKeys) !== count($lines)) {
            // Every item must be covered by some method; a
            // partial cover cannot quote the cart.
            $debug[] = 'Not every cart line is covered by a method';
            return ['combos' => [], 'covered_keys' => $coveredKeys,
                'contact_error' => null,
                'error' => defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR')
                    ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR
                    : 'Shipping rates are unavailable for this order right now.',
                'debug' => $debug];
        }

        $options = [];
        $contactOptions = [];

        foreach ($active as $ref => $method) {
            $keys = $applicable[$ref];
            if ($keys === []) {
                continue;
            }
            // First matching region, in configured order.
            $region = null;
            foreach (($regionsByMethod[$ref] ?? []) as $candidate) {
                if ($this->regionRowMatches($candidate, $dest, $method)) {
                    $region = $candidate;
                    break;
                }
            }
            if ($region === null) {
                $debug[] = 'Method ' . $ref . ': no region matches destination';
                continue;
            }
            $regionId = (int)($region['id'] ?? 0);
            $debug[] = 'Method ' . $ref . ': region ' . $regionId . ' ('
                . trim((string)($region['admin_title']
                    ?? $region['region_title'] ?? '')) . ')';
            // Subsets this method may take in a combination.
            $subsets = [];
            if (count($keys) <= 8) {
                $total = 1 << count($keys);
                for ($mask = 1; $mask < $total; $mask++) {
                    $subset = [];
                    foreach ($keys as $i => $key) {
                        if ($mask & (1 << $i)) {
                            $subset[] = $key;
                        }
                    }
                    $subsets[] = $subset;
                }
            } else {
                $subsets[] = $keys;
                foreach ($keys as $key) {
                    $subsets[] = [$key];
                }
            }
            foreach ($subsets as $subset) {
                $subsetLines = array_map(
                    static fn($key) => $lines[$key], $subset);
                foreach ($method['instances'] as $instance) {
                    $this->advancedOptionsForSubset(
                        $method, $region, $subset, $subsetLines, $instance,
                        $dest, $cartTotal, $configs,
                        ['full_applicable' => $subset === $keys],
                        $options, $contactOptions, $debug);
                }
            }
        }

        $combos = [];
        $curateMixed = strtolower($this->cfg(
            'MIXED_CART_COMBINATIONS', 'curated')) !== 'all';
        // Curated mode searches deeper so the cheapest
        // all-shipped pattern is not crowded out of the cap
        // by dozens of cheaper pickup variants.
        foreach (self::exactCoverCombinations($options, $coveredKeys,
                $curateMixed ? 200 : 50) as $comboIdx) {
            $legs = array_map(static fn($i) => $options[$i], $comboIdx);
            $gross = array_sum(array_column($legs, 'cost_gross'));
            $net = array_sum(array_column($legs, 'cost_net'));
            $taxRates = array_values(array_unique(array_map(
                static fn($leg) => (string)$leg['tax_rate'], $legs)));
            $title = self::mixedComboTitle($legs);
            $usage = [];
            $freight = false;
            $comboPackages = [];
            foreach ($legs as $leg) {
                $usage[] = ['method_ref' => $leg['method_ref'],
                    'period_key' => $leg['period_key'],
                    'shipping_datetime' => $leg['shipping_datetime']];
                $freight = $freight || !empty($leg['freight']);
                foreach ((array)($leg['packages'] ?? []) as $pkg) {
                    $comboPackages[] = [
                        'box_name' => trim((string)(
                            $pkg['box_title'] ?? '')),
                        'length' => (float)($pkg['length'] ?? 0),
                        'width' => (float)($pkg['width'] ?? 0),
                        'height' => (float)($pkg['height'] ?? 0),
                        'weight' => (float)($pkg['weight'] ?? 0),
                        'own_box' => !empty($pkg['own_box']) ? 1 : 0,
                    ];
                }
            }
            $idSource = implode('|', array_map(static fn($leg) =>
                $leg['method_ref'] . ':' . implode(',', $leg['lines'])
                . ':' . $leg['service_code'] . ':' . $leg['period_key'],
                $legs));
            $combos[] = [
                'id' => 'elite' . substr(md5($idSource), 0, 16),
                'title' => $title,
                'cost' => round($gross, 2),
                'cost_gross' => round($gross, 2),
                'cost_net' => round($net, 2),
                'tax_rate' => count($taxRates) === 1
                    ? (float)$taxRates[0] : null,
                'usage' => $usage,
                'packages' => $comboPackages,
                'freight' => $freight,
                'legs' => $legs,
            ];
        }
        // Dedupe identical title+cost combos (subset permutations).
        $seen = [];
        $combos = array_values(array_filter($combos,
            static function ($combo) use (&$seen) {
                $key = $combo['title'] . '|' . $combo['cost_gross'];
                if (isset($seen[$key])) {
                    return false;
                }
                $seen[$key] = true;
                return true;
            }));
        if ($curateMixed) {
            $beforeCurate = count($combos);
            $combos = self::curateMixedCombos($combos);
            if (count($combos) !== $beforeCurate) {
                $debug[] = 'Mixed cart combinations curated: '
                    . $beforeCurate . ' -> ' . count($combos)
                    . ' (cheapest per pickup/shipped pattern;'
                    . ' Mixed Cart Combinations = all shows every'
                    . ' viable combination)';
            }
        }

        $contactError = null;
        $error = null;
        // Contact veto: a method whose full applicable set hits a
        // contact band blocks checkout (one applicable item
        // triggers it), even when another method could quote.
        foreach ($contactOptions as $contactOption) {
            if (!empty($contactOption['full_applicable'])) {
                $contactError = $this->contactMessage(false,
                    (string)($contactOption['contact_variant'] ?? ''));
                break;
            }
        }
        if ($combos === [] && $contactError === null) {
            // Contact veto: a cover exists only through a contact
            // option, so checkout blocks with the contact message.
            $withContact = array_merge($options, $contactOptions);
            $covers = self::exactCoverCombinations(
                $withContact, $coveredKeys, 5);
            foreach ($covers as $cover) {
                foreach ($cover as $idx) {
                    if (!empty($withContact[$idx]['contact'])) {
                        $contactError = $this->contactMessage(false,
                            (string)($withContact[$idx]['contact_variant'] ?? ''));
                        break 2;
                    }
                }
            }
            if ($contactError === null) {
                $error = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR')
                    ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR
                    : 'Shipping rates are unavailable for this order right now.';
            }
        }
        return ['combos' => $combos,
            'covered_keys' => $coveredKeys,
            'contact_error' => $contactError, 'error' => $error,
            'debug' => $debug];
    }

    private function advancedOptionsForSubset(
        array $method, array $region, array $subset, array $subsetLines,
        array $instance, array $dest, float $cartTotal, array $configs,
        array $fees, array &$options, array &$contactOptions, array &$debug
    ): void {
        $ref = (int)$method['method_ref'];
        $regionId = (int)($region['id'] ?? 0);
        $table = trim((string)($region['table_of_rates'] ?? ''));
        $taxClassId = ($region['tax_class_id'] ?? null) === null
            || ($region['tax_class_id'] ?? '') === ''
            ? (int)$this->tax_class : (int)$region['tax_class_id'];
        $taxRate = $this->taxRateForClass($taxClassId, $dest);
        $priceInclTax = !empty($region['price_includes_tax']);
        $subtotal = array_sum(array_map(
            static fn($line) => (float)($line['line_total'] ?? 0), $subsetLines));
        $priceMetric = $priceInclTax ? $subtotal * (1 + $taxRate / 100) : $subtotal;
        $totalMetric = $priceInclTax ? $cartTotal * (1 + $taxRate / 100) : $cartTotal;
        $numItems = array_sum(array_map(
            static fn($line) => max(1, (int)($line['units'] ?? 1)), $subsetLines));
        $maxPackage = (float)($region['max_package_weight'] ?? 0);
        if ($maxPackage <= 0) {
            $maxPackage = 1000000000.0; // no per-package limit set
        }
        $packagingTable = trim((string)($region['packaging_weights'] ?? ''));
        $baseMetrics = [
            'numitems' => $numItems, 'price' => $priceMetric,
            'totalorderprice' => $totalMetric,
            'product_values' => $this->productValuesForItems($subsetLines, $table),
            'limit_inclusivity' => (string)($region['limit_inclusivity'] ?? ''),
        ];
        $packages = self::advancedPackages(
            $subsetLines, $maxPackage, $packagingTable, $baseMetrics,
            $this->eliteBoxes());
        $packageWeights = array_column($packages, 'weight');
        $totalWeight = array_sum($packageWeights);
        $baseMetrics['numpackages'] = count($packages);
        $baseMetrics['package_weights'] = $packageWeights;
        // Shipment-level dimension metrics; the per-package loop
        // below overrides them package by package, like weight.
        $baseMetrics = array_merge($baseMetrics,
            self::dimensionMetricsForPackages($packages));

        $weightBased = (bool)preg_match('/<weight>/i', $table)
            || (bool)preg_match('/^\s*(\*|[0-9])/', $table);
        $eval = null;
        $flatRate = null;
        $carriers = [];
        $carrierMin = [];
        $carrierMax = [];
        $contact = false;
        $contactVariant = '';
        $contactAfter = false;
        $contactAfterVariant = '';
        $calcDescs = [];
        $showCalc = false;
        $evaluate = function (array $metrics) use ($table) {
            return self::evaluateRateTable($table, $metrics);
        };
        // Freight is a shipment-level quote: a table containing
        // the freight flag evaluates once on total shipment
        // weight, so own-box cartons (each under a contact/
        // freight threshold) still freight together over it.
        $shipmentLevel = (bool)preg_match('/\bfreight\b/i', $table);
        if (count($packages) > 1 && !$shipmentLevel) {
            // Rate each package separately by its own weight and
            // contents dimensions; price/numitems/totalorderprice
            // metrics stay at subset totals for every package
            // (documented).
            $flatSum = 0.0;
            $flatSeen = false;
            foreach ($packages as $package) {
                $metrics = array_merge($baseMetrics,
                    self::dimensionMetricsForPackage($package));
                $metrics['weight'] = (float)$package['weight'];
                $one = $evaluate($metrics);
                $eval = $one;
                if (!empty($one['contact'])) {
                    $contact = true;
                    $contactVariant = (string)$one['contact_variant'];
                }
                if (!empty($one['contact_after_order'])) {
                    $contactAfter = true;
                    $contactAfterVariant = (string)$one['contact_after_order_variant'];
                }
                foreach ($one['carriers'] as $carrier) {
                    $carriers[$carrier] = true;
                }
                foreach ($one['carrier_min'] as $carrier => $min) {
                    $carrierMin[$carrier] = max($carrierMin[$carrier] ?? 0.0, $min);
                }
                foreach ($one['carrier_max'] as $carrier => $max) {
                    $carrierMax[$carrier] = min(
                        $carrierMax[$carrier] ?? PHP_FLOAT_MAX, $max);
                }
                if ($one['flat_rate'] !== null) {
                    $flatSum += (float)$one['flat_rate'];
                    $flatSeen = true;
                    if (($one['rate_calc_desc'] ?? '') !== '') {
                        $calcDescs[] = $one['rate_calc_desc'];
                    }
                }
            }
            $flatRate = $flatSeen ? round($flatSum, 2) : null;
            $showCalc = true;
        } else {
            $metrics = $baseMetrics;
            $metrics['weight'] = $totalWeight;
            $eval = $evaluate($metrics);
            $flatRate = $eval['flat_rate'];
            $carriers = array_fill_keys($eval['carriers'], true);
            $carrierMin = $eval['carrier_min'];
            $carrierMax = $eval['carrier_max'];
            $contact = !empty($eval['contact']);
            $contactVariant = (string)($eval['contact_variant'] ?? '');
            $contactAfter = !empty($eval['contact_after_order']);
            $contactAfterVariant = (string)($eval['contact_after_order_variant'] ?? '');
            if (($eval['rate_calc_desc'] ?? '') !== '') {
                $calcDescs[] = $eval['rate_calc_desc'];
            }
            $showCalc = $weightBased
                || (bool)preg_match(
                    '/%|\(|\[|products_table_value|<(length|width|height)>/i',
                    $table);
        }
        if ($eval === null || empty($eval['valid'])) {
            $debug[] = 'Method ' . $ref . ': rate table invalid';
            return;
        }
        $calcDesc = count($calcDescs) > 1
            ? count($packages) . ' packages: ' . implode(' + ', $calcDescs)
            : ($calcDescs[0] ?? '');
        $packageDesc = $eval['package_weights_desc'] ?? '';
        if ($packageDesc === '' && $packageWeights !== []) {
            $unit = defined('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT')
                ? MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT : 'lb';
            $packageDesc = count($packageWeights) . ' x ('
                . implode(', ', array_map(static fn($w) =>
                    rtrim(rtrim(number_format((float)$w, 2), '0'), '.')
                    . ' ' . $unit, $packageWeights)) . ')';
        }
        $methodTitle = trim((string)($method['method_title'] ?? ''));
        if ($methodTitle === '') {
            $methodTitle = trim((string)($method['admin_title'] ?? 'Shipping'));
        }
        $baseOption = [
            'method_ref' => $ref, 'lines' => $subset,
            'period_key' => (string)$instance['period_key'],
            'shipping_datetime' => $instance['shipping_datetime'],
            'tax_rate' => $taxRate, 'tax_class_id' => $taxClassId,
            'service_code' => '', 'freight' => false,
            // Mixed-cart presentation/curation metadata: where
            // this leg ships from, whether the customer collects
            // it, and its processing+transit business days.
            'shipment_label' => self::shipmentLabel($method, $region),
            'region_title' => trim((string)(
                $region['region_title'] ?? '')),
            'pickup' => false, 'eta_days' => 999,
        ];
        if ($contact) {
            $contactOptions[] = $baseOption + [
                'contact' => true, 'contact_variant' => $contactVariant,
                'full_applicable' => !empty($fees['full_applicable']),
                'cost' => 0.0, 'cost_gross' => 0.0, 'cost_net' => 0.0,
                'title' => $this->contactMessage(false, $contactVariant),
            ];
            return;
        }
        if ($contactAfter) {
            $variant = $contactAfterVariant;
            $options[] = $baseOption + [
                'cost' => 0.0, 'cost_gross' => 0.0, 'cost_net' => 0.0,
                'title' => $this->contactMessage(true, $variant),
                'contact_after_order' => true,
            ];
            return;
        }
        // Origin for carrier rating: the method's source
        // city/state/postcode, over the store source fallback.
        // A legacy region postcode only fills in when the method
        // has none; region/carrier source country still applies.
        $origin = $this->methodOrigin($method);
        $methodPostcode = trim((string)($method['source_postcode'] ?? ''));
        if (($methodPostcode === ''
                && trim((string)($region['source_postcode'] ?? '')) !== '')
            || trim((string)($region['source_country'] ?? '')) !== '') {
            $regionPostcode = trim((string)($region['source_postcode'] ?? ''));
            $origin = array_merge(is_array($origin) ? $origin : [], [
                'postcode' => $methodPostcode !== ''
                    ? $methodPostcode
                    : ($regionPostcode !== '' ? $regionPostcode
                        : (string)($origin['postcode'] ?? '')),
                'country' => strtoupper(trim((string)(
                    $region['source_country'] ?? '')))
                    ?: (string)($origin['country'] ?? 'US'),
                'warehouse_id' => '',
                'address' => '',
                'source' => $methodPostcode !== ''
                    ? 'method source' : 'region source',
            ]);
        }
        $surchargeTable = trim((string)($region['surcharge'] ?? ''));
        $packageSize = self::packageSizeDesc($packages);
        $methodProcessing = max(0,
            (int)($method['processing_days'] ?? 0));
        $showPackage = $this->cfgBool('SHOW_PACKAGE_SIZE', true)
            && (!isset($method['show_package_size'])
                || !empty($method['show_package_size']));
        $showProcessing = $this->cfgBool('SHOW_PROCESSING_DAYS', true)
            && (!isset($method['show_processing_days'])
                || !empty($method['show_processing_days']));
        $makeOption = function (
            float $base, string $extraTitle, string $serviceCode,
            bool $isCarrier, bool $isFreight, int $processingDays = -1,
            ?int $transitDays = null, ?int $transitDaysMax = null,
            ?array $terminal = null, string $packageDescOverride = '',
            bool $hidePackageSize = false, string $deliveryLocation = ''
        ) use (
            $baseOption, $methodTitle, $region, $calcDesc, $packageDesc,
            $showCalc, $instance, $surchargeTable, $totalWeight, $numItems,
            $priceMetric, $totalMetric, $packages, $baseMetrics, $taxRate,
            $fees, $subsetLines, $packageSize, $methodProcessing,
            $showPackage, $showProcessing, $method
        ): array {
            if ($processingDays < 0) {
                $processingDays = $methodProcessing;
            }
            $showPackageForOption = $showPackage && !$hidePackageSize;
            [$readyDate, $processingInfo] = self::processingInfo(
                $processingDays,
                is_numeric($instance['shipping_datetime'] ?? null)
                    ? (int)$instance['shipping_datetime'] : 0);
            $surcharge = self::evaluateSurcharge($surchargeTable, [
                'shipping' => $base, 'weight' => $totalWeight,
                'numitems' => $numItems, 'price' => $priceMetric,
                'totalorderprice' => $totalMetric,
                'length' => $baseMetrics['length'] ?? 999999.0,
                'width' => $baseMetrics['width'] ?? 999999.0,
                'height' => $baseMetrics['height'] ?? 999999.0,
                'numpackages' => count($packages),
                'product_values' => $baseMetrics['product_values'],
                'limit_inclusivity' => $baseMetrics['limit_inclusivity'],
            ]);
            $total = $base + $surcharge;
            $total = max(0.0, round($total, 2));
            if (!empty($region['rates_include_tax'])) {
                $net = $taxRate > 0 ? $total / (1 + $taxRate / 100) : $total;
                $gross = $total;
            } else {
                $net = $total;
                $gross = $total * (1 + $taxRate / 100);
            }
            // Clean freight titles, like zenX Shipping:
            // "Freight — Tforce Freight Standard | 1 Pallet
            // 48x40x36 | ETA: arrive by Dec 24 (incl. 2-day
            // processing)". No vendor/method prefix, no weight
            // or carton clutter, no Delivery:/ETA:/Ready-by
            // sentences, and the terminal address lives only
            // in the picker box above the rates, never in the
            // carrier row. Turn Clean Freight Titles off to
            // use the method title template instead.
            $customerLocation = $isFreight
                ? $this->customerDeliveryLocation() : '';
            $cleanFreight = $isFreight
                && $this->cfgBool('CLEAN_FREIGHT_TITLES', true);
            if ($cleanFreight) {
                $parts = [trim($extraTitle) !== ''
                    ? trim($extraTitle) : 'Freight'];
                if ($showPackageForOption) {
                    $pallet = self::palletDesc($packages, $totalWeight);
                    if ($pallet !== '') {
                        $parts[] = $pallet;
                    }
                }
                if ($deliveryLocation !== ''
                    && $deliveryLocation !== 'Terminal Pickup') {
                    // No location sentence on Terminal Pickup -
                    // the dropdown already says it. The label is
                    // the picker choice, or the auto-detected
                    // residential/commercial default when the
                    // customer has not chosen.
                    $parts[] = self::deliveryLocationLabel(
                        $deliveryLocation);
                }
                if ($showProcessing) {
                    $delivery = $this->cfgBool('SHOW_ETA', true)
                        ? self::etaArriveByInfo($processingDays,
                            $transitDays, $transitDaysMax,
                            is_numeric(
                                $instance['shipping_datetime'] ?? null)
                                ? (int)$instance['shipping_datetime'] : 0)
                        : '';
                    if ($delivery === '' && $readyDate !== '') {
                        // No transit estimate: ready date only,
                        // never a guessed arrival.
                        $delivery = 'Ready by ' . $readyDate
                            . ($processingDays > 0
                                ? ' (incl. ' . $processingDays
                                    . '-day processing)' : '');
                    }
                    if ($delivery !== '') {
                        $parts[] = $delivery;
                    }
                }
                if ($showCalc && $calcDesc !== '') {
                    $parts[] = '(' . $calcDesc . ')';
                }
                $title = implode(' | ', $parts);
                if (abs($surcharge) > 0.0001) {
                    $surchargeTitle = trim((string)(
                        $region['surcharge_title'] ?? ''));
                    $title .= ' (' . str_replace(
                        '{surcharge_amount}',
                        self::formatMoney($surcharge),
                        $surchargeTitle !== '' ? $surchargeTitle
                            : ($surcharge < 0
                                ? 'Discount: {surcharge_amount}'
                                : 'Surcharge: {surcharge_amount}'))
                        . ')';
                }
                // Terminal address for the picker box only
                // (cheapest freight carrier wins the box).
                if ($customerLocation === 'Terminal Pickup'
                    && !empty($terminal['address'])
                    && $this->cfgBool('SHOW_TERMINAL_ADDRESS', true)
                    && isset($_SESSION) && is_array($_SESSION)) {
                    $existing = $_SESSION['zenx_elite_terminal'] ?? null;
                    if (!is_array($existing)
                        || ($existing['cost'] ?? PHP_FLOAT_MAX) > $total) {
                        $_SESSION['zenx_elite_terminal'] = [
                            'carrier' => trim($extraTitle),
                            'name' => (string)($terminal['name'] ?? ''),
                            'address' => (string)$terminal['address'],
                            'phone' => (string)($terminal['phone'] ?? ''),
                            'cost' => $total,
                        ];
                    }
                }
            } else {
            $eta = ($showProcessing
                && $this->cfgBool('SHOW_ETA', true))
                ? self::etaInfo($processingDays, $transitDays,
                    $transitDaysMax,
                    is_numeric($instance['shipping_datetime'] ?? null)
                        ? (int)$instance['shipping_datetime'] : 0)
                : '';
            $processingInfoForTitle = $processingInfo;
            if ($eta !== ''
                && !str_contains($methodTitle, '{processing_info}')
                && !str_contains($methodTitle, '{ready_date}')) {
                // ETA already includes the processing time, so
                // do not also show "Ready by ..." beside it.
                // Pickup/flat rates have no transit ETA and keep
                // their ready date.
                $processingInfoForTitle = trim((string)preg_replace(
                    '/\s*\|\s*Ready by [^|]+$/', '',
                    $processingInfoForTitle));
            }
            $title = self::renderMethodTitle($methodTitle, [
                'method_title' => $methodTitle,
                'method_admin_title' => trim((string)(
                    $method['admin_title'] ?? '')),
                'method_total' => !empty($region['rates_include_tax'])
                    ? $gross : $net,
                'rate_calc_desc' => $calcDesc,
                'show_calc_desc' => $showCalc,
                'surcharge_amount' => $surcharge,
                'surcharge_title' => (string)($region['surcharge_title'] ?? ''),
                'region_title' => (string)($region['region_title'] ?? ''),
                'package_weights_desc' => $hidePackageSize
                    ? '' : $packageDesc,
                'method_extra_title' => $extraTitle,
                'shipping_datetime' => $instance['shipping_datetime'],
                // Freight cartons ride on pallet(s): show
                // "1 Pallet 48x40x36", never the carton count
                // as packages. Parcel shows packages, except
                // flat-rate USPS Priority, which shows name
                // only with no package size or weight (own-
                // package Priority shows size and pounds).
                'package_size' => $hidePackageSize ? ''
                    : ($isFreight
                        ? self::palletDesc($packages, $totalWeight)
                        : ($packageDescOverride !== ''
                            ? $packageDescOverride : $packageSize)),
                'show_package_size' => $showPackageForOption,
                'processing_days' => $processingDays,
                'ready_date' => $readyDate,
                'processing_info' => $processingInfoForTitle,
                'show_processing_days' => $showProcessing,
            ]);
            if ($eta !== '' && !str_contains($title, 'ETA:')) {
                $title .= ' | ' . $eta;
            }
            if ($isFreight) {
                if ($deliveryLocation !== ''
                    && $deliveryLocation !== 'Terminal Pickup') {
                    $label = self::deliveryLocationLabel(
                        $deliveryLocation);
                    if (!str_contains($title, $label)) {
                        $title .= ' | ' . $label;
                    }
                }
                // Terminal address only in the picker box
                // above the rates, never in the carrier row.
                if ($customerLocation === 'Terminal Pickup'
                    && !empty($terminal['address'])
                    && $this->cfgBool('SHOW_TERMINAL_ADDRESS', true)
                    && isset($_SESSION) && is_array($_SESSION)) {
                    $existing = $_SESSION['zenx_elite_terminal'] ?? null;
                    if (!is_array($existing)
                        || ($existing['cost'] ?? PHP_FLOAT_MAX) > $total) {
                        $_SESSION['zenx_elite_terminal'] = [
                            'carrier' => trim($extraTitle),
                            'name' => (string)($terminal['name'] ?? ''),
                            'address' => (string)$terminal['address'],
                            'phone' => (string)($terminal['phone'] ?? ''),
                            'cost' => $total,
                        ];
                    }
                }
            }
            }
            // array_merge, not union: $baseOption carries
            // service_code '' / freight false defaults that the
            // real carrier values must override (union would
            // keep the defaults and every leg would read as
            // non-freight).
            return array_merge($baseOption, [
                'cost' => round($gross, 2),
                'cost_gross' => round($gross, 2),
                'cost_net' => round($net, 2),
                'title' => $title,
                'service_code' => $serviceCode,
                'freight' => $isFreight,
                'surcharge' => $surcharge,
                'pickup' => !$isCarrier && (bool)preg_match(
                    '/pick\s*-?\s*up|will\s*call/i',
                    trim((string)($method['admin_title'] ?? ''))
                    . ' ' . $methodTitle . ' '
                    . trim((string)($region['region_title'] ?? ''))),
                'eta_days' => $processingDays
                    + max(0, (int)($transitDaysMax
                        ?? $transitDays ?? 0)),
                // Box Manager packages this leg was rated on,
                // recorded on the order at checkout so admin
                // can show the box to ship.
                'packages' => $packages,
            ]);
        };
        // Always/Never Free Shipping product flags: a subset of
        // only always-free lines rides a free-shipping method at
        // $0 whatever its price band says; a $0 flat rate never
        // covers a never-free line (pickup/local $0 methods are
        // exempt - collecting it yourself is still free). Mixed
        // carts split through the combination engine: eligible
        // lines can still qualify, never-free lines quote their
        // carrier method instead.
        $honourFreeFlags = $this->cfgBool(
            'HONOUR_FREE_SHIPPING_FLAGS', true);
        $subsetAlwaysFree = $subsetLines !== [];
        $subsetNeverFree = false;
        foreach ($subsetLines as $subsetLine) {
            if (empty($subsetLine['always_free'])) {
                $subsetAlwaysFree = false;
            }
            if (!empty($subsetLine['never_free'])) {
                $subsetNeverFree = true;
            }
        }
        $methodHay = strtolower(trim(
            (string)($method['admin_title'] ?? '') . ' '
            . (string)($method['method_title'] ?? '')));
        $isPickupMethod = (bool)preg_match(
            '/pick\s*-?\s*up|will\s*call|\blocal\b/', $methodHay);
        $isFreeMethod = str_contains($methodHay, 'free')
            && !str_contains($methodHay, 'not free')
            && !$isPickupMethod
            && (bool)preg_match('/(^|[:,])0(\.0+)?([,\]<]|$)/', $table);
        if ($honourFreeFlags && $subsetAlwaysFree && $isFreeMethod) {
            $options[] = $makeOption(0.0, '', '', false, false);
        } elseif ($flatRate !== null) {
            $flatOption = $makeOption(
                (float)$flatRate, '', '', false, false);
            if (!($honourFreeFlags && $subsetNeverFree
                    && !$isPickupMethod
                    && (float)($flatOption['cost_gross'] ?? 0) <= 0.0)) {
                $options[] = $flatOption;
            } else {
                $debug[] = 'Method ' . $ref
                    . ': $0 flat rate withheld - never-free product';
            }
        }
        foreach (array_keys($carriers) as $carrier) {
            $rates = $this->advancedCarrierRates(
                $carrier, $method, $region, $subsetLines, $packages,
                $origin, $dest, $configs, $debug);
            foreach ($rates as $code => $rate) {
                $cost = (float)$rate['cost'];
                if (isset($carrierMin[$carrier])) {
                    $cost = max($cost, (float)$carrierMin[$carrier]);
                }
                if (isset($carrierMax[$carrier])) {
                    $cost = min($cost, (float)$carrierMax[$carrier]);
                }
                $options[] = $makeOption($cost,
                    (string)($rate['name'] ?? $code), (string)$code,
                    true, $carrier === 'freight', -1,
                    isset($rate['days']) && $rate['days'] !== null
                        ? (int)$rate['days'] : null,
                    isset($rate['days_max']) && $rate['days_max'] !== null
                        ? (int)$rate['days_max'] : null,
                    !empty($rate['terminal_address']) ? [
                        'carrier' => (string)($rate['carrier_name'] ?? ''),
                        'name' => (string)($rate['terminal_name'] ?? ''),
                        'address' => (string)$rate['terminal_address'],
                        'phone' => (string)($rate['terminal_phone'] ?? ''),
                    ] : null,
                    (string)($rate['package_desc'] ?? ''),
                    // Only flat-rate Priority hides its package
                    // size/weight (that rate sets
                    // hide_package_size). Priority in your own
                    // package (regular Priority: fit rule off,
                    // unknown dimensions, Express) shows the
                    // box size and pounds like other carriers.
                    !empty($rate['hide_package_size']),
                    (string)($rate['delivery_location'] ?? ''));
            }
            if ($rates === []) {
                $debug[] = 'Method ' . $ref . ': no ' . $carrier . ' rates';
            }
        }
    }

    private function advancedCarrierRates(
        string $carrier, array $method, array $region, array $subsetLines,
        array $packages, array $origin, array $dest, array $configs,
        array &$debug
    ): array {
        $ref = (int)$method['method_ref'];
        $regionId = (int)($region['id'] ?? 0);
        $config = $this->carrierConfigFor($configs, $ref, $carrier, $regionId);
        $row = $config['row'];
        $json = $config['json'];
        // Method source city/state/postcode is authoritative.
        // Carrier-config source is only a legacy fallback when
        // the method has no postcode, and its source country
        // still applies either way. No source street address is
        // used: any legacy source_address still stored on a
        // calculator row / in its JSON is ignored, so rating is
        // city/state/postcode/country only.
        $methodPostcode = trim((string)($method['source_postcode'] ?? ''));
        $configPostcode = trim((string)($json['source_postcode']
            ?? $row['source_postcode'] ?? ''));
        if ($methodPostcode === '' && $configPostcode !== '') {
            $origin = array_merge($origin, [
                'address' => '',
                'city' => (string)($json['source_city']
                    ?? $row['source_city'] ?? $origin['city'] ?? ''),
                'state' => strtoupper((string)($json['source_state']
                    ?? $row['source_state'] ?? $origin['state'] ?? '')),
                'postcode' => $configPostcode,
                'country' => strtoupper((string)($json['source_country']
                    ?? $region['source_country'] ?? $origin['country'] ?? 'US')),
                'warehouse_id' => '',
                'source' => 'carrier config source',
            ]);
        } else {
            $origin['address'] = '';
            if (trim((string)($json['source_country'] ?? '')) !== '') {
                $origin['country'] = strtoupper(trim((string)$json['source_country']));
            }
            $origin['label'] = trim((($origin['city'] ?? '') !== ''
                ? $origin['city'] . ', ' : '')
                . ($origin['state'] ?? '') . ' '
                . ($origin['postcode'] ?? ''));
        }
        $subtotal = 0.0;
        $units = 0;
        foreach ($subsetLines as $line) {
            $subtotal += (float)($line['line_total'] ?? 0);
            $units += max(1, (int)($line['units'] ?? 1));
        }
        $group = [
            'key' => 'elite|' . $ref . '|' . $carrier,
            'type' => $carrier === 'freight' ? 'freight' : 'parcel',
            'origin' => $origin,
            'packages' => $packages,
            'items' => $subsetLines,
            'weight' => array_sum(array_column($packages, 'weight')),
            'subtotal' => $subtotal,
            'units' => $units,
        ];
        if ($carrier === 'freight') {
            return $this->freightCarrierRates(
                $method, $region, $group, $dest, $row, $json, $debug);
        }
        $services = [];
        $serviceText = (string)($json['services'] ?? $row['services'] ?? '');
        if (is_array($json['services'] ?? null)) {
            $serviceText = implode(',', $json['services']);
        }
        foreach (explode(',', strtolower($serviceText)) as $code) {
            $code = trim(explode('=', trim($code), 2)[0]);
            if ($code !== '') {
                $services[] = $code;
            }
        }
        if ($services === []) {
            $services = $this->cfgList(
                'DIRECT_' . strtoupper($carrier) . '_SERVICES');
        }
        if ($services === []) {
            $services = $this->defaultServicesForCarrier($carrier);
        }
        if ($this->rateSource() === 'shipstation') {
            $debug[] = 'Method ' . $ref . ': ShipStation ' . $carrier
                . ' rating';
            return $this->shipstationCarrierRates(
                $carrier, $group, $dest, $services, $json, $debug);
        }
        $debug[] = 'Method ' . $ref . ': direct ' . $carrier . ' rating';
        return $this->directCarrierRates(
            $carrier, $group, $dest, $services, $json);
    }

    /** Live parcel rate source: 'direct' (default) or 'shipstation'. */
    public function rateSource(): string
    {
        return strtolower($this->cfg('RATE_SOURCE', 'direct'))
            === 'shipstation' ? 'shipstation' : 'direct';
    }


    /**
     * USPS Priority Mail flat-rate packaging, smallest inside
     * volume first. Envelopes carry a practical contents-
     * thickness limit as the third dimension (the flaps must
     * close within their normal folds). The Large Board Game
     * box is deliberately not listed: most stores do not stock
     * it, and including it would make long items Priority
     * eligible that cannot actually be packed that way.
     * 'inside' is the fit test, 'outside' is what is rated /
     * shown, package_code is ShipStation's package type, and
     * packaging_type / rate_indicator are the direct USPS
     * Prices API container identifiers. Optional flex
     * allowances (inches) are added to the container's
     * thickness only for the fit test - envelopes and boxes
     * can bulge a little - while the footprint and the rated
     * outside dimensions stay the true container size.
     * 'price_weight' is a unitless relative flat-rate price
     * (envelope = 100) used only to choose between split
     * partitions; the customer is always charged the live
     * carrier price for the containers actually chosen.
     */
    public static function uspsPriorityPackaging(
        float $envelopeFlex = 0.0, float $boxFlex = 0.0
    ): array
    {
        $containers = [
            ['code' => 'small_flat_rate_envelope', 'type' => 'envelope',
                'price_weight' => 100,
                'name' => 'Small Flat Rate Envelope',
                'inside' => [10.0, 6.0, 0.75],
                'outside' => [10.0, 6.0, 0.75],
                'package_code' => 'flat_rate_envelope',
                'packaging_type' => 'FLAT_RATE_ENVELOPE',
                'rate_indicator' => 'FE'],
            ['code' => 'small_flat_rate_box', 'type' => 'box',
                'price_weight' => 106,
                'name' => 'Small Flat Rate Box',
                'inside' => [8.625, 5.375, 1.625],
                'outside' => [8.6875, 5.4375, 1.75],
                'package_code' => 'small_flat_rate_box',
                'packaging_type' => 'SM_FLAT_RATE_BOX',
                'rate_indicator' => 'FS'],
            ['code' => 'legal_flat_rate_envelope', 'type' => 'envelope',
                'price_weight' => 103,
                'name' => 'Legal Flat Rate Envelope',
                'inside' => [15.0, 9.5, 0.75],
                'outside' => [15.0, 9.5, 0.75],
                'package_code' => 'flat_rate_legal_envelope',
                'packaging_type' => 'LEGAL_FLAT_RATE_ENVELOPE',
                'rate_indicator' => 'FA'],
            ['code' => 'flat_rate_envelope', 'type' => 'envelope',
                'price_weight' => 100,
                'name' => 'Flat Rate Envelope',
                'inside' => [12.5, 9.5, 1.0],
                'outside' => [12.5, 9.5, 1.0],
                'package_code' => 'flat_rate_envelope',
                'packaging_type' => 'FLAT_RATE_ENVELOPE',
                'rate_indicator' => 'FE'],
            ['code' => 'padded_flat_rate_envelope', 'type' => 'envelope',
                'price_weight' => 109,
                'name' => 'Padded Flat Rate Envelope',
                'inside' => [12.5, 9.5, 2.5],
                'outside' => [12.5, 9.5, 2.5],
                'package_code' => 'flat_rate_padded_envelope',
                'packaging_type' => 'PADDED_FLAT_RATE_ENVELOPE',
                'rate_indicator' => 'FP'],
            ['code' => 'medium_flat_rate_box_top', 'type' => 'box',
                'price_weight' => 183,
                'name' => 'Medium Flat Rate Box (top-loading)',
                'inside' => [11.0, 8.5, 5.5],
                'outside' => [11.25, 8.75, 6.0],
                'package_code' => 'medium_flat_rate_box',
                'packaging_type' => 'MD_FLAT_RATE_BOX',
                'rate_indicator' => 'FB'],
            ['code' => 'medium_flat_rate_box_side', 'type' => 'box',
                'price_weight' => 183,
                'name' => 'Medium Flat Rate Box (side-loading)',
                'inside' => [13.625, 11.875, 3.375],
                'outside' => [14.125, 12.0, 3.5],
                'package_code' => 'medium_flat_rate_box',
                'packaging_type' => 'MD_FLAT_RATE_BOX',
                'rate_indicator' => 'FB'],
            ['code' => 'large_flat_rate_box', 'type' => 'box',
                'price_weight' => 247,
                'name' => 'Large Flat Rate Box',
                'inside' => [12.0, 11.75, 5.5],
                'outside' => [12.25, 12.0, 6.0],
                'package_code' => 'large_flat_rate_box',
                'packaging_type' => 'LG_FLAT_RATE_BOX',
                'rate_indicator' => 'PL'],
        ];
        $envelopeFlex = max(0.0, min(2.0, $envelopeFlex));
        $boxFlex = max(0.0, min(2.0, $boxFlex));
        foreach ($containers as &$container) {
            $flex = ($container['type'] ?? '') === 'envelope'
                ? $envelopeFlex : $boxFlex;
            if ($flex > 0) {
                $inside = $container['inside'];
                $thickness = array_search(min($inside), $inside, true);
                $inside[$thickness] += $flex;
                $container['inside'] = $inside;
                $container['flex_allowance'] = $flex;
            }
        }
        unset($container);
        usort($containers, static function ($a, $b) {
            $volume = static fn($c) => $c['inside'][0]
                * $c['inside'][1] * $c['inside'][2];
            return $volume($a) <=> $volume($b);
        });
        return $containers;
    }

    /**
     * Can these rectangular contents units actually pack into
     * one container (any rotation)? Exact placement search at
     * candidate corner points for ordinary unit counts, with a
     * node cap so a huge cart can never hang checkout; over
     * the cap the answer is the greedy placement result.
     */
    public static function contentsPackInto(
        array $units, array $container
    ): bool {
        $units = array_values(array_filter($units, static fn($u) =>
            is_array($u) && count($u) >= 3
            && min((float)$u[0], (float)$u[1], (float)$u[2]) > 0));
        if ($units === []) {
            return false;
        }
        // Partition searches re-test the same contents against
        // the same containers many times (identical units in
        // different subsets especially); cache by sorted unit
        // dimensions + container dimensions for this request.
        static $packCache = [];
        $cacheUnits = array_map(static function ($u) {
            $dims = [(float)$u[0], (float)$u[1], (float)$u[2]];
            sort($dims);
            return implode('x', array_map(
                static fn($d) => round($d, 4), $dims));
        }, $units);
        sort($cacheUnits);
        $cacheKey = implode(',', $cacheUnits) . '|'
            . implode('x', array_map(
                static fn($d) => round((float)$d, 4), $container));
        if (array_key_exists($cacheKey, $packCache)) {
            return $packCache[$cacheKey];
        }
        $result = self::contentsPackIntoUncached($units, $container);
        if (count($packCache) < 20000) {
            $packCache[$cacheKey] = $result;
        }
        return $result;
    }

    private static function contentsPackIntoUncached(
        array $units, array $container
    ): bool {
        $volume = 0.0;
        foreach ($units as $unit) {
            $volume += (float)$unit[0] * (float)$unit[1]
                * (float)$unit[2];
        }
        if ($volume > $container[0] * $container[1] * $container[2]
                + 0.001) {
            return false;
        }
        // Identical units in a uniform grid are the common
        // case (quantity of one product); if a grid fits, no
        // placement search is needed. Mixed orientations can
        // still fit when no grid does, so fall through then.
        $first = [(float)$units[0][0], (float)$units[0][1],
            (float)$units[0][2]];
        $identical = true;
        foreach ($units as $unit) {
            $dims = [(float)$unit[0], (float)$unit[1],
                (float)$unit[2]];
            $sortedFirst = $first;
            sort($dims);
            sort($sortedFirst);
            if ($dims !== $sortedFirst) {
                $identical = false;
                break;
            }
        }
        if ($identical) {
            foreach ([[0,1,2],[0,2,1],[1,0,2],[1,2,0],[2,0,1],
                    [2,1,0]] as $order) {
                $capacity = 1;
                for ($axis = 0; $axis < 3; $axis++) {
                    $capacity *= (int)floor(
                        ((float)$container[$axis] + 0.001)
                        / $first[$order[$axis]]);
                }
                if ($capacity >= count($units)) {
                    return true;
                }
            }
            if (count($units) === 1) {
                return false;
            }
        }
        usort($units, static fn($a, $b) =>
            ((float)$b[0] * (float)$b[1] * (float)$b[2])
            <=> ((float)$a[0] * (float)$a[1] * (float)$a[2]));
        $rotations = static function (array $unit): array {
            $dims = [(float)$unit[0], (float)$unit[1],
                (float)$unit[2]];
            $out = [];
            foreach ([[0,1,2],[0,2,1],[1,0,2],[1,2,0],[2,0,1],
                    [2,1,0]] as $order) {
                $rot = [$dims[$order[0]], $dims[$order[1]],
                    $dims[$order[2]]];
                $out[implode('x', $rot)] = $rot;
            }
            return array_values($out);
        };
        if (count($units) > 10) {
            // Exhaustive placement search explodes on large
            // identical-unit counts (proving a container does
            // NOT fit is the expensive direction) and would
            // hang checkout. Large contents use greedy
            // first-fit placement at candidate corner points;
            // uniform grids already returned true above.
            $placed = [];
            foreach ($units as $unit) {
                $points = [[0.0, 0.0, 0.0]];
                foreach ($placed as $box) {
                    $points[] = [$box[0] + $box[3], $box[1], $box[2]];
                    $points[] = [$box[0], $box[1] + $box[4], $box[2]];
                    $points[] = [$box[0], $box[1], $box[2] + $box[5]];
                }
                $done = false;
                foreach ($points as $point) {
                    foreach ($rotations($unit) as $rot) {
                        if ($point[0] + $rot[0] > $container[0] + 0.001
                            || $point[1] + $rot[1]
                                > $container[1] + 0.001
                            || $point[2] + $rot[2]
                                > $container[2] + 0.001) {
                            continue;
                        }
                        $overlap = false;
                        foreach ($placed as $box) {
                            if ($point[0] < $box[0] + $box[3] - 0.001
                                && $point[0] + $rot[0]
                                    > $box[0] + 0.001
                                && $point[1] < $box[1] + $box[4]
                                    - 0.001
                                && $point[1] + $rot[1]
                                    > $box[1] + 0.001
                                && $point[2] < $box[2] + $box[5]
                                    - 0.001
                                && $point[2] + $rot[2]
                                    > $box[2] + 0.001) {
                                $overlap = true;
                                break;
                            }
                        }
                        if (!$overlap) {
                            $placed[] = [$point[0], $point[1],
                                $point[2], $rot[0], $rot[1], $rot[2]];
                            $done = true;
                            break 2;
                        }
                    }
                }
                if (!$done) {
                    return false;
                }
            }
            return true;
        }
        $nodes = 0;
        $place = function (int $index, array $placed) use (
            &$place, $units, $container, $rotations, &$nodes
        ): bool {
            if ($index >= count($units)) {
                return true;
            }
            if (++$nodes > 30000) {
                return false;
            }
            $points = [[0.0, 0.0, 0.0]];
            foreach ($placed as $box) {
                $points[] = [$box[0] + $box[3], $box[1], $box[2]];
                $points[] = [$box[0], $box[1] + $box[4], $box[2]];
                $points[] = [$box[0], $box[1], $box[2] + $box[5]];
            }
            $seenPoints = [];
            foreach ($points as $point) {
                $pointKey = implode(',', $point);
                if (isset($seenPoints[$pointKey])) {
                    continue;
                }
                $seenPoints[$pointKey] = true;
                foreach ($rotations($units[$index]) as $rot) {
                    if ($point[0] + $rot[0] > $container[0] + 0.001
                        || $point[1] + $rot[1] > $container[1] + 0.001
                        || $point[2] + $rot[2] > $container[2] + 0.001) {
                        continue;
                    }
                    $overlap = false;
                    foreach ($placed as $box) {
                        if ($point[0] < $box[0] + $box[3] - 0.001
                            && $point[0] + $rot[0] > $box[0] + 0.001
                            && $point[1] < $box[1] + $box[4] - 0.001
                            && $point[1] + $rot[1] > $box[1] + 0.001
                            && $point[2] < $box[2] + $box[5] - 0.001
                            && $point[2] + $rot[2] > $box[2] + 0.001) {
                            $overlap = true;
                            break;
                        }
                    }
                    if ($overlap) {
                        continue;
                    }
                    $placed[] = [$point[0], $point[1], $point[2],
                        $rot[0], $rot[1], $rot[2]];
                    if ($place($index + 1, $placed)) {
                        return true;
                    }
                    array_pop($placed);
                    if ($nodes > 30000) {
                        return false;
                    }
                }
            }
            return false;
        };
        return $place(0, []);
    }

    /**
     * Sort through every USPS Priority Mail flat-rate envelope
     * and box, smallest first, for one package's contents.
     * Returns the chosen container, '' when nothing fits, or
     * null when dimensions are unknown (cannot be fit-tested).
     * Own-box contents and over-70-lb packages never fit: they
     * ship in their own box, not USPS flat-rate packaging.
     */
    public static function uspsPriorityFit(
        array $package, float $envelopeFlex = 0.0,
        float $boxFlex = 0.0
    ): ?array
    {
        if (!empty($package['own_box'])
            || (float)($package['weight'] ?? 0) > 70.0) {
            return [];
        }
        $units = $package['contents_units'] ?? null;
        if (!is_array($units) || $units === []) {
            $dims = [
                (float)($package['contents_length']
                    ?? $package['length'] ?? 0),
                (float)($package['contents_width']
                    ?? $package['width'] ?? 0),
                (float)($package['contents_height']
                    ?? $package['height'] ?? 0),
            ];
            if (min($dims) <= 0) {
                return null;
            }
            $units = [$dims];
        }
        foreach ($units as $unit) {
            if (!is_array($unit) || count($unit) < 3
                || min((float)$unit[0], (float)$unit[1],
                    (float)$unit[2]) <= 0) {
                return null;
            }
        }
        foreach (self::uspsPriorityPackaging(
                $envelopeFlex, $boxFlex) as $container) {
            if (self::contentsPackInto($units, $container['inside'])) {
                return $container;
            }
        }
        return [];
    }

    /** Smallest Priority container these units fit, or null. */
    public static function uspsPriorityContainerForUnits(
        array $units, float $weight, float $envelopeFlex = 0.0,
        float $boxFlex = 0.0, bool $cheapest = false
    ): ?array {
        if ($weight > 70.0) {
            return null;
        }
        $best = null;
        foreach (self::uspsPriorityPackaging(
                $envelopeFlex, $boxFlex) as $container) {
            if (!self::contentsPackInto($units, $container['inside'])) {
                continue;
            }
            if (!$cheapest) {
                // Containers are sorted smallest inside volume
                // first: the first fit is the next size up that
                // holds everything, never a split.
                return $container;
            }
            // Split partitions compare relative flat-rate
            // price first (a Legal envelope can be cheaper
            // than a Small box it is larger than), then volume.
            $inside = $container['inside'];
            $volume = $inside[0] * $inside[1] * $inside[2];
            if ($best === null
                || (int)($container['price_weight'] ?? 999)
                    < (int)($best['price_weight'] ?? 999)
                || ((int)($container['price_weight'] ?? 999)
                        === (int)($best['price_weight'] ?? 999)
                    && $volume < $best['_volume'] - 0.001)) {
                $container['_volume'] = $volume;
                $best = $container;
            }
        }
        if ($best !== null) {
            unset($best['_volume']);
        }
        return $best;
    }

    /**
     * Partition contents units across Priority flat-rate
     * containers. The smallest single container that holds
     * everything always wins - contents are never split when
     * a next-size-up envelope/box fits them all. Only when no
     * single container fits do the contents split, across the
     * fewest containers, then the cheapest relative flat-rate
     * total, then the smallest total container volume; mixed
     * containers are allowed (e.g. Medium box + Padded
     * envelope). Returns groups of
     * ['units','weight','container'], or null when a single
     * unit fits no container / over 70 lb.
     */
    public static function uspsPriorityPartition(
        array $units, array $weights, float $envelopeFlex = 0.0,
        float $boxFlex = 0.0
    ): ?array {
        $units = array_values($units);
        $weights = array_values($weights);
        $count = count($units);
        if ($count === 0) {
            return null;
        }
        $groupFor = static function (array $idx, bool $cheapest)
            use ($units, $weights, $envelopeFlex, $boxFlex)
        {
            $groupUnits = array_map(static fn($i) => $units[$i], $idx);
            $groupWeight = 0.0;
            foreach ($idx as $i) {
                $groupWeight += (float)($weights[$i] ?? 0);
            }
            $container = self::uspsPriorityContainerForUnits(
                $groupUnits, $groupWeight, $envelopeFlex, $boxFlex,
                $cheapest);
            return $container === null ? null : [
                'units' => $groupUnits,
                'weight' => round($groupWeight, 4),
                'container' => $container,
            ];
        };
        // Next size up first: one container for everything.
        $single = $groupFor(range(0, $count - 1), false);
        if ($single !== null) {
            return [$single];
        }
        // A unit that fits nothing (or is over 70 lb alone)
        // can never be partitioned.
        for ($i = 0; $i < $count; $i++) {
            if ($groupFor([$i], true) === null) {
                return null;
            }
        }
        $score = static function (array $groups): array {
            $price = 0;
            $volume = 0.0;
            foreach ($groups as $group) {
                $price += (int)($group['container']['price_weight']
                    ?? 999);
                $inside = $group['container']['inside'];
                $volume += $inside[0] * $inside[1] * $inside[2];
            }
            return [count($groups), $price, $volume];
        };
        $better = static function (?array $a, ?array $b)
            use ($score): bool
        {
            if ($a === null) {
                return false;
            }
            if ($b === null) {
                return true;
            }
            [$aCount, $aPrice, $aVolume] = $score($a);
            [$bCount, $bPrice, $bVolume] = $score($b);
            return $aCount < $bCount
                || ($aCount === $bCount && $aPrice < $bPrice)
                || ($aCount === $bCount && $aPrice === $bPrice
                    && $aVolume < $bVolume - 0.001);
        };
        if ($count <= 10) {
            // Exact set partition over subsets. Subsets with
            // the same unit dimensions/weights (identical
            // products) share one cached group.
            $subsetCache = [];
            $subsetGroup = static function (int $mask) use (
                $count, $units, $weights, $groupFor, &$subsetCache
            ) {
                $idx = [];
                $signature = [];
                for ($i = 0; $i < $count; $i++) {
                    if ($mask & (1 << $i)) {
                        $idx[] = $i;
                        $dims = [(float)$units[$i][0],
                            (float)$units[$i][1],
                            (float)$units[$i][2]];
                        sort($dims);
                        $signature[] = implode('x', $dims) . '@'
                            . round((float)($weights[$i] ?? 0), 4);
                    }
                }
                sort($signature);
                $key = implode(',', $signature);
                if (!array_key_exists($key, $subsetCache)) {
                    $subsetCache[$key] = $groupFor($idx, true);
                }
                $group = $subsetCache[$key];
                if ($group === null) {
                    return null;
                }
                // Cached group may carry another subset's unit
                // order; rebuild units/weight for this subset.
                $group['units'] = array_map(
                    static fn($i) => $units[$i], $idx);
                $groupWeight = 0.0;
                foreach ($idx as $i) {
                    $groupWeight += (float)($weights[$i] ?? 0);
                }
                $group['weight'] = round($groupWeight, 4);
                return $group;
            };
            $dpCache = [0 => []];
            $solve = static function (int $mask) use (
                &$solve, $subsetGroup, &$dpCache, $better
            ) {
                if (array_key_exists($mask, $dpCache)) {
                    return $dpCache[$mask];
                }
                $lowest = 0;
                while (!($mask & (1 << $lowest))) {
                    $lowest++;
                }
                $best = null;
                for ($sub = $mask; $sub > 0; $sub = ($sub - 1) & $mask) {
                    if (!($sub & (1 << $lowest))) {
                        continue;
                    }
                    $group = $subsetGroup($sub);
                    if ($group === null) {
                        continue;
                    }
                    $rest = $solve($mask ^ $sub);
                    if ($rest === null) {
                        continue;
                    }
                    $candidate = array_merge([$group], $rest);
                    if ($better($candidate, $best)) {
                        $best = $candidate;
                    }
                }
                return $dpCache[$mask] = $best;
            };
            return $solve((1 << $count) - 1);
        }
        // Larger carts: best-fit decreasing under several
        // orderings. Each unit joins the existing container
        // whose relative price rises least (mixed containers
        // allowed), or starts a new one when that is no dearer
        // than upsizing an existing container. The best of the
        // strategies by fewest/cheapest/smallest wins.
        $unitVolume = static fn($i) => (float)$units[$i][0]
            * (float)$units[$i][1] * (float)$units[$i][2];
        $orderings = [];
        $byVolume = range(0, $count - 1);
        usort($byVolume, static fn($a, $b) =>
            $unitVolume($b) <=> $unitVolume($a));
        $orderings[] = $byVolume;
        $byLongest = range(0, $count - 1);
        usort($byLongest, static fn($a, $b) =>
            max((float)$units[$b][0], (float)$units[$b][1],
                (float)$units[$b][2])
            <=> max((float)$units[$a][0], (float)$units[$a][1],
                (float)$units[$a][2]));
        $orderings[] = $byLongest;
        $orderings[] = range(0, $count - 1);
        $best = null;
        foreach ($orderings as $order) {
            $groups = []; // list of index lists
            $groupCache = [];
            $cachedGroup = static function (array $idx) use (
                $groupFor, &$groupCache
            ) {
                sort($idx);
                $key = implode(',', $idx);
                if (!array_key_exists($key, $groupCache)) {
                    $groupCache[$key] = $groupFor($idx, true);
                }
                return $groupCache[$key];
            };
            foreach ($order as $i) {
                $alone = $cachedGroup([$i]);
                $alonePrice = (int)($alone['container']
                    ['price_weight'] ?? 999);
                $choice = null; // [increment, group index]
                foreach ($groups as $g => $idx) {
                    $before = $cachedGroup($idx);
                    $after = $cachedGroup(array_merge($idx, [$i]));
                    if ($after === null) {
                        continue;
                    }
                    $increment = (int)($after['container']
                        ['price_weight'] ?? 999)
                        - (int)($before['container']
                            ['price_weight'] ?? 999);
                    if ($choice === null
                        || $increment < $choice[0]) {
                        $choice = [$increment, $g];
                    }
                }
                if ($choice !== null && $choice[0] < $alonePrice) {
                    $groups[$choice[1]][] = $i;
                } else {
                    $groups[] = [$i];
                }
            }
            $candidate = [];
            foreach ($groups as $idx) {
                $group = $cachedGroup($idx);
                if ($group === null) {
                    $candidate = null;
                    break;
                }
                $candidate[] = $group;
            }
            if ($candidate !== null && $better($candidate, $best)) {
                $best = $candidate;
            }
        }
        return $best;
    }

    /**
     * Priority plan for a shipment group when the fit rule is
     * on: ['containers' => [container, ...]] when every
     * package's contents fit flat-rate packaging (splitting
     * across multiple containers when one cannot hold them),
     * ['unknown' => true] when a package cannot be fit-tested
     * (regular Priority is kept), or [] when Priority must be
     * dropped because a unit fits nothing. Expanded container
     * entries carry _package_index and _weight for rating.
     */
    /**
     * USPS Priority Mail packaging choice:
     *  your_package  = Priority in your own package only
     *                  (size/pounds shown), no flat-rate sorting;
     *  flat_rate_fit = sort the Priority flat-rate envelopes/
     *                  boxes; when the contents fit, that
     *                  container-named flat-rate rate is the Priority
     *                  rate and your package does not activate;
     *                  your package activates only when nothing
     *                  fits (or dimensions are unknown);
     *  cheapest      = quote both ways internally, show only
     *                  the cheaper Priority rate;
     *  both          = show both Priority rates and let the
     *                  customer choose (two Priority rows).
     * The legacy USPS_PRIORITY_FIT_ONLY True/False setting is
     * honoured when the choice setting is absent
     * (True = cheapest, False = your_package).
     */
    public function uspsPriorityPackagingMode(): string
    {
        $mode = strtolower(trim($this->cfg('USPS_PRIORITY_PACKAGING')));
        $aliases = [
            'own_package' => 'your_package',
            'own' => 'your_package',
            'flat_rate' => 'flat_rate_fit',
            'flat' => 'flat_rate_fit',
            'fit' => 'flat_rate_fit',
            'cheaper' => 'cheapest',
        ];
        $mode = $aliases[$mode] ?? $mode;
        if (in_array($mode, ['your_package', 'flat_rate_fit',
            'cheapest', 'both'], true)) {
            return $mode;
        }
        return $this->cfgBool('USPS_PRIORITY_FIT_ONLY', false)
            ? 'cheapest' : 'your_package';
    }

    /**
     * Merchant flex allowances for Priority flat-rate fit:
     * [envelope inches, box inches], added to container
     * thickness only. Defaults: envelopes 0.5 in (they bulge),
     * boxes 0.25 in (lid flex). 0 = strict inside dimensions.
     */
    public function uspsPriorityFlexAllowances(): array
    {
        return [
            max(0.0, min(2.0, $this->cfgFloat(
                'USPS_PRIORITY_ENVELOPE_FLEX_INCHES', 0.5))),
            max(0.0, min(2.0, $this->cfgFloat(
                'USPS_PRIORITY_BOX_FLEX_INCHES', 0.25))),
        ];
    }

    public function uspsPriorityPlan(array $group): array
    {
        if ($this->uspsPriorityPackagingMode() === 'your_package') {
            return ['unknown' => true];
        }
        // Flat-rate containers replace the rating packages, so
        // contents are recombined across every package in the
        // shipment before fit-testing: Box Manager splitting a
        // cart into two warehouse cartons must not stop the
        // next-size-up flat-rate container holding it all.
        $units = [];
        $weights = [];
        foreach ((array)($group['packages'] ?? []) as $package) {
            $package = (array)$package;
            if (!empty($package['own_box'])) {
                return [];
            }
            $packageUnits = $package['contents_units'] ?? null;
            if (!is_array($packageUnits) || $packageUnits === []) {
                $dims = [
                    (float)($package['contents_length']
                        ?? $package['length'] ?? 0),
                    (float)($package['contents_width']
                        ?? $package['width'] ?? 0),
                    (float)($package['contents_height']
                        ?? $package['height'] ?? 0),
                ];
                if (min($dims) <= 0) {
                    return ['unknown' => true];
                }
                $packageUnits = [$dims];
            }
            foreach ($packageUnits as $unit) {
                if (!is_array($unit) || count($unit) < 3
                    || min((float)$unit[0], (float)$unit[1],
                        (float)$unit[2]) <= 0) {
                    return ['unknown' => true];
                }
            }
            $packageWeights = $package['contents_unit_weights']
                ?? null;
            if (!is_array($packageWeights)
                || count($packageWeights) !== count($packageUnits)) {
                $each = count($packageUnits) > 0
                    ? (float)($package['weight'] ?? 0)
                        / count($packageUnits)
                    : 0.0;
                $packageWeights = array_fill(
                    0, count($packageUnits), $each);
            }
            $units = array_merge($units, array_values($packageUnits));
            $weights = array_merge(
                $weights, array_values($packageWeights));
        }
        if ($units === []) {
            return ['unknown' => true];
        }
        [$envelopeFlex, $boxFlex] =
            $this->uspsPriorityFlexAllowances();
        $groups = self::uspsPriorityPartition(
            $units, $weights, $envelopeFlex, $boxFlex);
        if ($groups === null) {
            return [];
        }
        $containers = [];
        foreach ($groups as $groupPart) {
            $container = $groupPart['container'];
            $container['_package_index'] = 0;
            $container['_weight'] = $groupPart['weight'];
            $container['_units'] = $groupPart['units'];
            $containers[] = $container;
        }
        return ['containers' => $containers];
    }

    /** Customer name / code / package description for a flat-rate plan. */
    public static function uspsPriorityFlatRateRate(
        array $containers, array $packages, float $cost, ?int $days
    ): array {
        $names = [];
        $codes = [];
        $descPackages = [];
        foreach ($containers as $i => $container) {
            $names[] = $container['name'];
            $codes[] = $container['code'];
            $descPackages[] = [
                'length' => $container['outside'][0],
                'width' => $container['outside'][1],
                'height' => $container['outside'][2],
                'weight' => (float)($container['_weight']
                    ?? $packages[$container['_package_index'] ?? $i]['weight']
                    ?? 0),
                'box_title' => $container['name'],
            ];
        }
        $nameCounts = array_count_values($names);
        $uniqueNames = [];
        foreach ($nameCounts as $name => $nameCount) {
            $uniqueNames[] = $nameCount > 1
                ? $nameCount . ' x ' . $name : $name;
        }
        // Customer title names the chosen flat-rate container
        // (e.g. "USPS Priority Mail - Medium Flat Rate Box
        // (top-loading)" or "... - Flat Rate Envelope"), with
        // no package size or weight on the flat-rate row.
        $containerName = implode(' + ', $uniqueNames);
        return [
            'name' => 'USPS Priority Mail - ' . $containerName,
            'container_name' => $containerName,
            'hide_package_size' => true,
            'cost' => round($cost, 2),
            'days' => $days,
            'carrier' => 'usps',
            'package_desc' => self::packageSizeDesc($descPackages),
            'service_code' => 'usps_priority_mail_'
                . implode('_', array_values(array_unique($codes))),
        ];
    }

    /**
     * Connected ShipStation carrier accounts as
     * [carrier_id => carrier code (ups/fedex/usps/'')], discovered
     * once per request from GET /v2/carriers. Pinned
     * SHIPSTATION_CARRIER_IDS skip discovery (code unknown, so
     * every pinned account is rated and the returned rates are
     * filtered by carrier/service instead).
     */
    private function shipstationCarriers(string $apiKey): array
    {
        if ($this->_shipstationCarriers !== null) {
            return $this->_shipstationCarriers;
        }
        $pinned = array_values(array_filter(array_map('trim',
            explode(',', $this->cfg('SHIPSTATION_CARRIER_IDS')))));
        if ($pinned !== []) {
            return $this->_shipstationCarriers =
                array_fill_keys($pinned, '');
        }
        $carriers = [];
        [$status, $resp] = $this->directHttpJson('GET',
            'https://api.shipstation.com/v2/carriers',
            ['Content-Type: application/json', 'api-key: ' . $apiKey],
            null);
        if ($status >= 200 && $status < 300 && is_array($resp)) {
            foreach ((array)($resp['carriers'] ?? []) as $row) {
                if (!empty($row['disabled_by_billing_plan'])
                    || (isset($row['send_rates'])
                        && $row['send_rates'] === false)
                    || empty($row['carrier_id'])) {
                    continue;
                }
                $code = strtolower((string)($row['carrier_code']
                    ?? $row['code'] ?? ''));
                if ($code === '' && !empty($row['friendly_name'])) {
                    $name = strtolower((string)$row['friendly_name']);
                    $code = str_contains($name, 'ups') ? 'ups'
                        : (str_contains($name, 'fedex') ? 'fedex'
                        : ((str_contains($name, 'usps')
                            || str_contains($name, 'stamps'))
                            ? 'usps' : ''));
                }
                if ($code === 'stamps_com') {
                    $code = 'usps';
                }
                $code = (string)preg_replace('/_walleted$/', '', $code);
                $carriers[(string)$row['carrier_id']] = $code;
            }
        }
        return $this->_shipstationCarriers = $carriers;
    }

    /** Canonical customer-facing service names by service code. */
    public static function carrierServiceNames(): array
    {
        $names = [];
        foreach ([self::directUpsServices(),
            self::directFedExServices(),
            self::directUspsServices()] as $map) {
            foreach ($map as [$code, $name]) {
                $names[$code] = $name;
            }
        }
        return $names;
    }

    /**
     * Parse a ShipStation v2 rates response into
     * [code => [name, cost, days, carrier]], keeping only the
     * requested carrier's selected services. Cheapest account
     * wins when several accounts return the same service.
     */
    public static function parseShipstationRates(
        array $resp, string $carrier, array $services = [],
        string $packageType = ''
    ): array {
        $allow = array_fill_keys(array_map(
            static fn($v) => strtolower((string)$v), $services), true);
        $names = self::carrierServiceNames();
        $rates = [];
        foreach ((array)($resp['rate_response']['rates'] ?? []) as $row) {
            $code = strtolower((string)($row['service_code'] ?? ''));
            if ($code === ''
                || ($allow !== [] && !isset($allow[$code]))) {
                continue;
            }
            $rowCarrier = strtolower((string)($row['carrier_code'] ?? ''));
            if ($rowCarrier === 'stamps_com') {
                $rowCarrier = 'usps';
            }
            $rowCarrier = (string)preg_replace(
                '/_walleted$/', '', $rowCarrier);
            if ($rowCarrier !== '' && $rowCarrier !== $carrier) {
                continue;
            }
            // ShipStation returns every Priority package-type
            // variant (package, thick_envelope, each flat-rate
            // container) for one service code; a flat-rate fit
            // must take its own container's price, not the
            // cheapest variant.
            $rowPackageType = strtolower((string)(
                $row['package_type'] ?? ''));
            if ($packageType === 'own_package') {
                // Priority in your own package: ShipStation
                // returns every flat-rate variant beside the
                // own-package price for the same service code;
                // never price your own package at a flat-rate
                // container's price.
                if (in_array($rowPackageType, [
                    'flat_rate_envelope',
                    'flat_rate_legal_envelope',
                    'flat_rate_padded_envelope',
                    'small_flat_rate_box',
                    'medium_flat_rate_box',
                    'large_flat_rate_box',
                    'regional_rate_box_a',
                    'regional_rate_box_b',
                ], true)) {
                    continue;
                }
            } elseif ($packageType !== ''
                && $rowPackageType !== strtolower($packageType)) {
                continue;
            }
            $cost = 0.0;
            foreach (['shipping_amount', 'insurance_amount',
                'confirmation_amount', 'other_amount'] as $key) {
                $cost += (float)($row[$key]['amount'] ?? 0);
            }
            if ($cost <= 0) {
                continue;
            }
            if (!isset($rates[$code]) || $cost < $rates[$code]['cost']) {
                $rates[$code] = [
                    'name' => $names[$code]
                        ?? (string)($row['service_type'] ?? $code),
                    'cost' => round($cost, 2),
                    'days' => isset($row['delivery_days'])
                        ? (int)$row['delivery_days']
                        : (!empty($row['estimated_delivery_date'])
                            ? max(0, (int)ceil((strtotime(
                                (string)$row['estimated_delivery_date'])
                                - time()) / 86400))
                            : null),
                    'carrier' => $carrier,
                ];
            }
        }
        return $rates;
    }

    /**
     * Live parcel rates through ShipStation v2 (POST /v2/rates,
     * quote only — never buys a label). The method's source
     * city/state/postcode is the ship-from, exactly as in direct
     * rating; no street address is sent. Services, residential,
     * declared value and signature follow the same per-region
     * carrier configuration as direct rating.
     */
    public function shipstationCarrierRates(
        string $carrier, array $group, array $dest,
        array $services = [], array $overrides = [],
        array &$debug = []
    ): array {
        $carrier = strtolower($carrier);
        if (!in_array($carrier, ['ups', 'fedex', 'usps'], true)) {
            return [];
        }
        $apiKey = $this->cfg('SHIPSTATION_API_KEY');
        if ($apiKey === '') {
            $debug[] = 'ShipStation rating selected but no '
                . 'ShipStation API key is entered';
            return [];
        }
        $carrierIds = [];
        foreach ($this->shipstationCarriers($apiKey) as $id => $code) {
            if ($code === '' || $code === $carrier) {
                $carrierIds[] = $id;
            }
        }
        if ($carrierIds === []) {
            $debug[] = 'ShipStation: no connected ' . $carrier
                . ' carrier account';
            return [];
        }
        $config = $this->directConfig($carrier, $overrides);
        if ($carrier === 'fedex') {
            // ShipStation prices both FedEx Ground (commercial)
            // and Home Delivery (residential) whatever the
            // residential indicator says; offer only the one
            // matching the auto/forced residential decision,
            // exactly as direct FedEx rating behaves. A fake
            // company name at a house therefore cannot pick
            // commercial Ground.
            $drop = $this->directResidential($config, $dest)
                ? 'fedex_ground' : 'fedex_home_delivery';
            $services = array_values(array_diff($services, [$drop]));
            if ($services === []) {
                return [];
            }
        }
        $declared = $this->directDeclaredPerPackage($config, $group);
        $packages = [];
        foreach ((array)($group['packages'] ?? []) as $package) {
            $pkg = ['weight' => [
                'value' => round(max(0.01,
                    (float)($package['weight'] ?? 0)), 2),
                'unit' => 'pound',
            ]];
            if ((float)($package['length'] ?? 0) > 0
                && (float)($package['width'] ?? 0) > 0
                && (float)($package['height'] ?? 0) > 0) {
                $pkg['dimensions'] = [
                    'unit' => 'inch',
                    'length' => (float)$package['length'],
                    'width' => (float)$package['width'],
                    'height' => (float)$package['height'],
                ];
            }
            if ($declared !== null && $declared > 0) {
                $pkg['insured_value'] = [
                    'amount' => $declared, 'currency' => 'USD',
                ];
            }
            $packages[] = $pkg;
        }
        if ($packages === []) {
            return [];
        }
        $origin = $group['origin'] ?? $this->storeOrigin();
        $storePhone = $this->storePhone();
        $address = static function (
            array $addr, bool $residential, string $fallback
        ) use ($storePhone): array {
            $name = trim((string)($addr['name'] ?? $addr['label'] ?? ''));
            $company = trim((string)($addr['company'] ?? ''));
            return [
                'name' => $name !== '' ? $name : $fallback,
                // The customer's company name, when entered -
                // never invented from their personal name.
                'company_name' => $company !== '' ? $company
                    : ($name !== '' ? $name : $fallback),
                // ShipStation rejects rate requests with an
                // empty phone.
                'phone' => trim((string)($addr['phone'] ?? '')) !== ''
                    ? (string)$addr['phone'] : $storePhone,
                'address_line1' => trim((string)(
                    $addr['address'] ?? $addr['street'] ?? ''))
                    !== '' ? (string)($addr['address']
                        ?? $addr['street']) : 'Warehouse',
                'address_line2' => trim((string)(
                    $addr['address2'] ?? '')),
                'city_locality' => (string)($addr['city'] ?? ''),
                'state_province' => (string)($addr['state'] ?? ''),
                'postal_code' => (string)($addr['postcode'] ?? ''),
                'country_code' => strtoupper(is_array(
                    $addr['country'] ?? null)
                    ? (string)($addr['country']['iso_code_2']
                        ?? 'US')
                    : (string)($addr['country'] ?? 'US')),
                'address_residential_indicator' => $residential
                    ? 'yes' : 'no',
            ];
        };
        $shipFrom = $address($origin, false,
            defined('STORE_NAME') && trim((string)STORE_NAME) !== ''
                ? trim((string)STORE_NAME) : 'Warehouse');
        // Method source is city/state/postcode only — never send
        // a street address for the ship-from.
        $shipFrom['address_line1'] = 'Warehouse';
        $signature = $this->directSignature($config);
        $requestRates = function (
            array $requestPackages, array $requestServices,
            string $packageType = ''
        ) use ($carrierIds, $apiKey, $address, $dest, $config,
                $shipFrom, $signature, $carrier, &$debug): array {
            $rateOptions = ['carrier_ids' => $carrierIds];
            if ($requestServices !== []) {
                $rateOptions['service_codes']
                    = array_values($requestServices);
            }
            [$status, $resp] = $this->directHttpJson('POST',
                'https://api.shipstation.com/v2/rates',
                ['Content-Type: application/json',
                    'api-key: ' . $apiKey],
                [
                    'rate_options' => $rateOptions,
                    'shipment' => [
                        'validate_address' => 'no_validation',
                        'ship_to' => $address($dest,
                            $this->directResidential($config, $dest),
                            'Customer'),
                        'ship_from' => $shipFrom,
                        'confirmation' => $signature === 'none'
                            ? 'none' : $signature,
                        'packages' => $requestPackages,
                    ],
                ]);
            if ($status < 200 || $status >= 300 || !is_array($resp)) {
                $debug[] = 'ShipStation ' . $carrier
                    . ' rating failed: HTTP ' . $status;
                $this->debugLog('ShipStation ' . $carrier
                    . ' rating failed', 'HTTP ' . $status);
                return [];
            }
            if ($packageType !== '') {
                $seen = [];
                foreach ((array)($resp['rate_response']['rates']
                    ?? []) as $row) {
                    $seen[strtolower((string)($row['service_code']
                        ?? '')) . '/' . strtolower((string)(
                        $row['package_type'] ?? ''))] = true;
                }
                $debug[] = 'ShipStation flat-rate request '
                    . $packageType . ' returned: '
                    . ($seen === [] ? '(no rates)'
                        : implode(', ', array_keys($seen)));
            }
            return self::parseShipstationRates(
                $resp, $carrier, $requestServices, $packageType);
        };
        // USPS Priority Mail is quoted both ways internally
        // (fit setting on): your own package by
        // weight/dimensions, showing package size and pounds,
        // and the smallest Priority flat-rate envelope/box
        // the contents fit, priced as that container
        // (package_code). Only ONE Priority rate is shown to
        // the customer: the cheaper of the two (your package
        // wins ties). With Ground Advantage that is two USPS
        // rows, never three. Nothing fits / unknown
        // dimensions = your-own-package Priority only.
        $priorityPlan = null;
        $normalServices = $services;
        if ($carrier === 'usps'
            && in_array('usps_priority_mail', $services, true)) {
            $priorityPlan = $this->uspsPriorityPlan($group);
            $normalServices = array_values(array_diff(
                $services, ['usps_priority_mail']));
        }
        $rates = $normalServices === []
            ? [] : $requestRates($packages, $normalServices);
        if ($priorityPlan === null) {
            return $rates;
        }
        $ownRates = $requestRates($packages,
            ['usps_priority_mail'], 'own_package');
        $own = null;
        if (isset($ownRates['usps_priority_mail'])) {
            $own = $ownRates['usps_priority_mail'];
            $own['name'] = 'USPS Priority Mail (Your Package)';
            $own['service_code']
                = 'usps_priority_mail_own_package';
            $own['hide_package_size'] = false;
        } else {
            $debug[] = 'USPS Priority Mail (Your Package): '
                . 'ShipStation returned no own-package price';
        }
        if (!empty($priorityPlan['unknown'])) {
            if ($own !== null) {
                $rates[$own['service_code']] = $own;
            }
            return $rates;
        }
        if (empty($priorityPlan['containers'])) {
            $debug[] = 'USPS Priority Mail flat-rate: contents '
                . 'fit no Priority flat-rate envelope or box; '
                . 'your-own-package Priority only';
            if ($own !== null) {
                $rates[$own['service_code']] = $own;
            }
            return $rates;
        }
        $containers = $priorityPlan['containers'];
        $flatPackages = [];
        foreach ($containers as $i => $container) {
            $pkg = $packages[$container['_package_index'] ?? $i]
                ?? $packages[0];
            if (isset($container['_weight'])) {
                $pkg['weight'] = [
                    'value' => round(max(0.01,
                        (float)$container['_weight']), 2),
                    'unit' => 'pound',
                ];
            }
            $pkg['package_code'] = $container['package_code'];
            // No dimensions with a flat-rate package_code:
            // ShipStation knows the container, and sending the
            // side-loading Medium's outside dimensions
            // (14.125x12x3.5) with medium_flat_rate_box makes
            // it return no flat-rate price at all (four
            // 6x3x3 items lost Priority that way), while the
            // top-loading dimensions happened to be accepted.
            unset($pkg['dimensions']);
            $flatPackages[$i] = $pkg;
        }
        $packageTypes = array_values(array_unique(array_map(
            static fn($c) => $c['package_code'], $containers)));
        $flatRates = count($packageTypes) === 1
            ? $requestRates(array_values($flatPackages),
                ['usps_priority_mail'], $packageTypes[0])
            : [];
        $flat = $flatRates['usps_priority_mail'] ?? null;
        if ($flat === null && count($flatPackages) > 1) {
            // Some accounts price flat-rate package types one
            // package at a time; sum the per-package rates.
            $total = 0.0;
            $days = null;
            foreach ($flatPackages as $i => $pkg) {
                $one = $requestRates([$pkg],
                    ['usps_priority_mail'],
                    $containers[$i]['package_code']);
                if (!isset($one['usps_priority_mail'])) {
                    $total = 0.0;
                    break;
                }
                $total += (float)$one['usps_priority_mail']['cost'];
                $days = $one['usps_priority_mail']['days'] ?? $days;
            }
            if ($total > 0) {
                $flat = ['cost' => $total, 'days' => $days];
            }
        }
        if ($flat !== null) {
            $rate = self::uspsPriorityFlatRateRate($containers,
                (array)($group['packages'] ?? []),
                (float)$flat['cost'],
                isset($flat['days']) && $flat['days'] !== null
                    ? (int)$flat['days'] : null);
            $mode = $this->uspsPriorityPackagingMode();
            if ($mode === 'both') {
                if ($own !== null) {
                    $rates[$own['service_code']] = $own;
                }
                $rates[$rate['service_code']] = $rate;
                $debug[] = 'USPS Priority Mail: packaging choice '
                    . 'is both; your-package and flat-rate '
                    . ($rate['container_name'] ?? $rate['name'])
                    . ' rates both shown';
            } elseif ($mode === 'flat_rate_fit' || $own === null
                || (float)$rate['cost'] < (float)$own['cost']) {
                $rates[$rate['service_code']] = $rate;
                $debug[] = 'USPS Priority Mail: flat-rate '
                    . ($rate['container_name'] ?? $rate['name'])
                    . ($mode === 'flat_rate_fit'
                        ? ' fits; your package does not activate'
                        : ' is cheaper than your package; '
                            . 'one Priority rate shown');
            } else {
                $rates[$own['service_code']] = $own;
                $debug[] = 'USPS Priority Mail (Your Package) '
                    . 'is cheaper than flat-rate; '
                    . 'one Priority rate shown';
            }
        } else {
            $debug[] = 'USPS Priority Mail flat-rate fit found '
                . 'but ShipStation returned no flat-rate price';
            if ($own !== null) {
                $rates[$own['service_code']] = $own;
            }
        }
        return $rates;
    }

    /**
     * Freight calculator. A `freight` rate flag follows the Rate
     * Source switch, exactly like parcel flags: direct uses the
     * bundled Freightquote (Navisphere) LTL calculator with the
     * Direct Freightquote module settings; shipstation uses the
     * freight provider connected in ShipStation (POST
     * /v2/freight/quotes). Either source is bypassed when
     * FREIGHT_CALCULATOR_CLASS
     * (or a per-region config_json "calculator_class") names an
     * override class exposing:
     *   public static function quote(array $context): array
     * returning [code => ['name' => string, 'cost' => float]].
     * Quote only: no freight is booked/tendered. Missing
     * credentials or an API failure yields no rate and a debug
     * note — never a fatal, never a guessed price. Credentials
     * and tokens are never logged.
     */
    protected function freightCarrierRates(
        array $method, array $region, array $group, array $dest,
        array $row, array $json, array &$debug
    ): array {
        $class = trim((string)($json['calculator_class']
            ?? $this->cfg('FREIGHT_CALCULATOR_CLASS')));
        if ($class !== '') {
            if (!class_exists($class) || !method_exists($class, 'quote')) {
                $debug[] = 'Method ' . (int)($method['method_ref'] ?? 0)
                    . ': freight calculator class not found';
                return [];
            }
            try {
                $rates = $class::quote([
                    'method' => $method, 'region' => $region,
                    'group' => $group, 'dest' => $dest,
                    'config' => $row, 'config_json' => $json,
                ]);
            } catch (Throwable $e) {
                $debug[] = 'Freight calculator failed: ' . $e->getMessage();
                return [];
            }
            $out = [];
            foreach ((array)$rates as $code => $rate) {
                if (is_array($rate) && isset($rate['cost'])
                    && is_numeric($rate['cost'])) {
                    $out[(string)$code] = [
                        'name' => (string)($rate['name'] ?? $code),
                        'cost' => (float)$rate['cost'],
                    ];
                }
            }
            return $out;
        }
        if ($this->rateSource() === 'shipstation') {
            $debug[] = 'Method ' . (int)($method['method_ref'] ?? 0)
                . ': ShipStation freight rating';
            return $this->shipstationFreightRates(
                $method, $region, $group, $dest, $row, $json, $debug);
        }
        $debug[] = 'Method ' . (int)($method['method_ref'] ?? 0)
            . ': direct Freightquote rating';
        return $this->freightquoteCarrierRates(
            $method, $region, $group, $dest, $row, $json, $debug);
    }

    /** Snap a freight class to a ShipStation-accepted value. */
    private function shipstationFreightClass(string $class): string
    {
        $valid = ['50', '55', '60', '65', '70', '77.5', '85', '92.5',
            '100', '110', '125', '150', '175', '200', '250', '300',
            '400', '500'];
        $class = trim($class);
        if (in_array($class, $valid, true)) {
            return $class;
        }
        $default = trim($this->cfg(
            'SHIPSTATION_FREIGHT_DEFAULT_CLASS', '55'));
        return in_array($default, $valid, true) ? $default : '55';
    }

    /**
     * Freight provider account connected in ShipStation: the
     * pinned SHIPSTATION_FREIGHT_PROVIDER_ACCOUNT_ID setting, or
     * the first account from GET /v2/freight/provider_accounts.
     */
    private function shipstationFreightProviderId(
        string $apiKey, array &$debug
    ): string {
        if ($this->_shipstationFreightProviderId !== null) {
            return $this->_shipstationFreightProviderId;
        }
        $pinned = trim($this->cfg(
            'SHIPSTATION_FREIGHT_PROVIDER_ACCOUNT_ID'));
        if ($pinned !== '') {
            return $this->_shipstationFreightProviderId = $pinned;
        }
        [$status, $resp] = $this->directHttpJson('GET',
            'https://api.shipstation.com/v2/freight/provider_accounts',
            ['Content-Type: application/json', 'api-key: ' . $apiKey],
            null);
        $accounts = is_array($resp)
            ? (array)($resp['freight_provider_accounts'] ?? []) : [];
        $first = (string)($accounts[0]['freight_provider_account_id']
            ?? '');
        if ($first === '') {
            $debug[] = 'ShipStation freight: no freight provider '
                . 'account connected (HTTP ' . $status . ')';
        }
        return $this->_shipstationFreightProviderId = $first;
    }

    /**
     * Destination city/state for freight when the estimator was
     * used ZIP-only. A typed city/state is never overridden.
     * ZIP-only lookup (zippopotam.us, session-cached) can be
     * turned off with SHIPSTATION_FREIGHT_ZIP_CITY_LOOKUP.
     */
    private function shipstationFreightDest(array $dest): array
    {
        if ((trim((string)($dest['city'] ?? '')) !== ''
                && trim((string)($dest['state'] ?? '')) !== '')
            || !$this->cfgBool(
                'SHIPSTATION_FREIGHT_ZIP_CITY_LOOKUP', true)) {
            return $dest;
        }
        $zip = substr((string)preg_replace('/[^0-9]/', '',
            (string)($dest['postcode'] ?? '')), 0, 5);
        if (strlen($zip) !== 5
            || strtoupper((string)($dest['country'] ?? 'US')) !== 'US') {
            return $dest;
        }
        $found = $_SESSION['zenx_elite_zip_city'][$zip] ?? null;
        if (!is_array($found) && function_exists('curl_init')) {
            $ch = curl_init('https://api.zippopotam.us/us/' . $zip);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $found = [];
            if ($body !== false && $status === 200) {
                $decoded = json_decode((string)$body, true);
                $place = $decoded['places'][0] ?? null;
                if (is_array($place)
                    && trim((string)($place['place name'] ?? '')) !== '') {
                    $found = [
                        'city' => trim((string)$place['place name']),
                        'state' => strtoupper(trim((string)(
                            $place['state abbreviation'] ?? ''))),
                    ];
                }
            }
            if (isset($_SESSION) && is_array($_SESSION)) {
                $_SESSION['zenx_elite_zip_city'][$zip] = $found;
            }
        }
        if (is_array($found) && ($found['city'] ?? '') !== '') {
            if (trim((string)($dest['city'] ?? '')) === '') {
                $dest['city'] = $found['city'];
            }
            if (trim((string)($dest['state'] ?? '')) === ''
                && ($found['state'] ?? '') !== '') {
                $dest['state'] = $found['state'];
            }
        }
        return $dest;
    }

    /**
     * Parse a ShipStation freight quotes response into
     * [code => ['name','cost','days','carrier']], cheapest first.
     * $allowScacs (region Services) limits carriers; otherwise
     * the Rate Type setting decides cheapest-only vs all.
     */
    public static function parseShipstationFreightRates(
        array $resp, array $allowScacs = [], bool $allCarriers = false,
        float $modifier = 1.0, float $handling = 0.0
    ): array {
        $allow = array_fill_keys(array_map(
            static fn($v) => strtolower(trim((string)$v)),
            $allowScacs), true);
        $rates = [];
        foreach ((array)($resp['quotes'] ?? []) as $row) {
            $cost = (float)($row['total_charges'] ?? 0);
            if ($cost <= 0) {
                continue;
            }
            $scac = strtolower(trim((string)(
                $row['carrier_scac'] ?? '')));
            if ($allow !== [] && !isset($allow[$scac])) {
                continue;
            }
            $carrier = trim((string)($row['carrier_name'] ?? ''));
            $service = trim((string)($row['service_name'] ?? ''));
            $code = 'freight_' . ($scac !== '' ? $scac
                : strtolower((string)preg_replace('/[^a-z0-9]+/i', '_',
                    trim($carrier . ' ' . $service))));
            $cost = round(($cost * ($modifier > 0 ? $modifier : 1.0))
                + $handling, 2);
            if (!isset($rates[$code]) || $cost < $rates[$code]['cost']) {
                $terminal = self::terminalFromQuoteRow($row);
                $rates[$code] = [
                    'name' => self::cleanFreightName($carrier,
                        $service !== '' ? $service : 'Standard'),
                    'cost' => $cost,
                    'days' => isset($row['transit_days'])
                        ? (int)$row['transit_days'] : null,
                    'carrier' => 'freight',
                    'carrier_name' => $carrier,
                    'terminal_name' => $terminal['name'] ?? '',
                    'terminal_address' => $terminal['address'] ?? '',
                    'terminal_phone' => $terminal['phone'] ?? '',
                ];
            }
        }
        uasort($rates, static fn($a, $b) => $a['cost'] <=> $b['cost']);
        if ($allow === [] && !$allCarriers && count($rates) > 1) {
            $rates = array_slice($rates, 0, 1, true);
        }
        return $rates;
    }

    /**
     * ShipStation freight (LTL) rating: POST /v2/freight/quotes
     * against the freight provider connected in ShipStation,
     * quote only — no freight is booked. Used when Rate Source
     * is shipstation, so the switch controls parcel and freight
     * alike (direct freight is Freightquote). Origin is the
     * method Source city/state/postcode (no street address);
     * delivery location, liftgate, inside delivery and
     * residential follow the region calculator, then the
     * ShipStation Freight module defaults. Product freight
     * class, pallet dimensions, NMFC and pallet quantity come
     * from the same product freight fields as direct rating.
     */
    protected function shipstationFreightRates(
        array $method, array $region, array $group, array $dest,
        array $row, array $json, array &$debug
    ): array {
        $apiKey = $this->cfg('SHIPSTATION_API_KEY');
        if ($apiKey === '') {
            $debug[] = 'ShipStation freight rating selected but no '
                . 'ShipStation API key is entered';
            return [];
        }
        $origin = (array)($group['origin'] ?? []);
        $dest = $this->shipstationFreightDest($dest);
        if (trim((string)($origin['postcode'] ?? '')) === ''
            || trim((string)($dest['postcode'] ?? '')) === ''
            || trim((string)($dest['city'] ?? '')) === ''
            || trim((string)($dest['state'] ?? '')) === '') {
            $debug[] = 'ShipStation freight rating skipped: origin '
                . 'postcode or destination city/state/postcode missing';
            return [];
        }
        $providerId = $this->shipstationFreightProviderId(
            $apiKey, $debug);
        if ($providerId === '') {
            return [];
        }
        $items = $this->freightquoteItems($group, $json,
            (float)$this->cfg('SHIPSTATION_FREIGHT_PALLET_TARE_LBS', '40'),
            $this->cfg('SHIPSTATION_FREIGHT_DEFAULT_CLASS', '55'));
        if ($items === []) {
            return [];
        }
        [$location, $locationSource] = $this->freightDeliveryLocation(
            $json, $dest, $this->cfg(
                'SHIPSTATION_FREIGHT_DELIVERY_LOCATION', 'Residence'));
        $isResidential = $location === 'Residence';
        $isTerminal = $location === 'Terminal Pickup';
        $isConstruction = $location === 'Construction Site';
        $liftgate = array_key_exists('liftgate', $json)
            ? !empty($json['liftgate'])
            : $this->cfgBool('SHIPSTATION_FREIGHT_LIFTGATE', true);
        if ($location === 'Commercial - No Dock') {
            $liftgate = true;
        }
        if ($isTerminal || $location === 'Commercial - With Dock') {
            $liftgate = false;
        }
        $handlingUnits = [];
        foreach ($items as $item) {
            $pallets = max(1, (int)($item['pallets'] ?? 1));
            $commodity = [
                'description' => (string)($item['description']
                    ?? 'Freight'),
                'quantity' => max(1, (int)ceil(
                    (int)($item['pieces'] ?? 1) / $pallets)),
                'weight' => round(max(1.0,
                    (float)($item['actualWeight'] ?? 1)) / $pallets, 2),
                'weight_unit' => 'pound',
                'packaging_type' => 'carton',
                'freight_class' => $this->shipstationFreightClass(
                    (string)($item['freightClassExact']
                        ?? $item['freightClass'] ?? '')),
            ];
            if (trim((string)($item['nmfc'] ?? '')) !== '') {
                $commodity['nmfc_code'] = (string)$item['nmfc'];
            }
            $handlingUnits[] = [
                'type' => 'pallet',
                'quantity' => $pallets,
                'length' => (int)($item['length'] ?? 48),
                'width' => (int)($item['width'] ?? 40),
                'height' => (int)($item['height'] ?? 48),
                'dimension_unit' => 'inch',
                'stackable' => false,
                'commodities' => [$commodity],
            ];
        }
        $storeName = defined('STORE_NAME')
            && trim((string)STORE_NAME) !== ''
            ? trim((string)STORE_NAME) : 'Warehouse';
        $payload = [
            'freight_provider_account_id' => $providerId,
            'ship_from' => [
                'name' => trim((string)($origin['name'] ?? '')) !== ''
                    ? (string)$origin['name'] : $storeName,
                'company_name' => trim((string)(
                    $origin['name'] ?? '')) !== ''
                    ? (string)$origin['name'] : $storeName,
                'phone' => $this->storePhone(),
                // Method source is city/state/postcode only.
                'address_line1' => 'Warehouse',
                'city_locality' => (string)($origin['city'] ?? ''),
                'state_province' => strtoupper(
                    (string)($origin['state'] ?? '')),
                'postal_code' => (string)$origin['postcode'],
                'country_code' => strtoupper(
                    (string)($origin['country'] ?? 'US')),
                'location_type' => 'commercial',
            ],
            'ship_to' => [
                'name' => trim((string)($dest['name'] ?? '')) !== ''
                    ? (string)$dest['name'] : 'Customer',
                'company_name' => trim((string)(
                    $dest['company'] ?? '')) !== ''
                    ? (string)$dest['company']
                    : (trim((string)($dest['name'] ?? '')) !== ''
                        ? (string)$dest['name'] : 'Customer'),
                'phone' => trim((string)($dest['phone'] ?? '')) !== ''
                    ? (string)$dest['phone'] : $this->storePhone(),
                'address_line1' => trim((string)(
                    $dest['address'] ?? '')) !== ''
                    ? (string)$dest['address'] : 'Customer Address',
                'city_locality' => (string)$dest['city'],
                'state_province' => strtoupper((string)$dest['state']),
                'postal_code' => (string)$dest['postcode'],
                'country_code' => strtoupper(
                    (string)($dest['country'] ?? 'US')),
                'location_type' => $isResidential ? 'residential'
                    : ($isConstruction ? 'construction'
                    : ($isTerminal ? 'carrier_terminal' : 'commercial')),
            ],
            'handling_units' => $handlingUnits,
            'accessorials' => [
                'liftgate_delivery' => $liftgate,
                'liftgate_pickup' => !empty($json['origin_liftgate']),
                'notify_before_delivery' => $this->cfgBool(
                    'SHIPSTATION_FREIGHT_NOTIFY', true),
                'residential_delivery' => $isResidential,
                'construction_site_delivery' => $isConstruction,
                'hold_at_terminal' => $isTerminal,
                'inside_delivery' => !empty($json['inside_delivery']),
            ],
        ];
        [$status, $resp] = $this->directHttpJson('POST',
            'https://api.shipstation.com/v2/freight/quotes',
            ['Content-Type: application/json', 'api-key: ' . $apiKey],
            $payload);
        if ($status < 200 || $status >= 300 || !is_array($resp)
            || empty($resp['quotes'])) {
            $apiError = self::apiErrorMessage($resp);
            $debug[] = 'ShipStation freight rating failed: HTTP '
                . $status
                . ($apiError !== '' ? ' - ' . $apiError : '');
            $this->debugLog('ShipStation freight rating failed',
                'HTTP ' . $status . ' ' . $apiError);
            return [];
        }
        $allowScacs = array_filter(array_map('trim', explode(',',
            strtolower((string)($row['services'] ?? '')))));
        $rates = self::parseShipstationFreightRates($resp, $allowScacs,
            strtolower($this->cfg(
                'SHIPSTATION_FREIGHT_RATE_TYPE', 'cheapest')) === 'all',
            (float)$this->cfg('SHIPSTATION_FREIGHT_PRICE_MODIFIER', '1'),
            (float)$this->cfg('SHIPSTATION_FREIGHT_HANDLING_FEE', '0'));
        $debug[] = 'Method ' . (int)($method['method_ref'] ?? 0)
            . ': ShipStation freight ' . count($resp['quotes'])
            . ' carrier(s) returned, ' . count($rates) . ' offered';
        if ($locationSource === 'picker' || $locationSource === 'auto') {
            foreach ($rates as &$rateRow) {
                $rateRow['delivery_location'] = $location;
            }
            unset($rateRow);
        }
        return $this->attachTerminalInfo($rates, $dest, $location);
    }

    /**
     * Estimated arrive-by date: processing business days plus
     * carrier transit business days (weekends skipped). A
     * transit range gives a date range. Empty when the carrier
     * gave no transit estimate - never guessed.
     */
    public static function etaInfo(
        int $processingDays, ?int $transitMin, ?int $transitMax = null,
        int $fromTs = 0
    ): string {
        if ($transitMin === null || $transitMin < 0) {
            return '';
        }
        $addBusiness = static function (int $ts, int $days): int {
            $added = 0;
            while ($added < $days) {
                $ts = strtotime('+1 day', $ts);
                if ((int)date('N', $ts) < 6) {
                    $added++;
                }
            }
            return $ts;
        };
        $from = $fromTs > 0 ? $fromTs : time();
        $ready = $addBusiness($from, max(0, $processingDays));
        $arriveMin = $addBusiness($ready, $transitMin);
        $text = 'ETA: arrive by ' . date('M j', $arriveMin);
        if ($transitMax !== null && $transitMax > $transitMin) {
            $arriveMax = $addBusiness($ready, $transitMax);
            $text = 'ETA: arrive ' . date('M j', $arriveMin)
                . ' - ' . date('M j', $arriveMax);
        }
        return $text;
    }

    /**
     * Customer-chosen freight delivery location from the
     * estimator/checkout picker (Residential / Commercial /
     * Terminal Pickup). A valid customer choice overrides the
     * region and module defaults for freight rating. Empty
     * when the picker is off or nothing was chosen.
     */
    public function customerDeliveryLocation(): string
    {
        if (!$this->cfgBool('CUSTOMER_DELIVERY_PICKER', true)) {
            return '';
        }
        $valid = ['Residence', 'Commercial - No Dock',
            'Commercial - With Dock', 'Construction Site',
            'Terminal Pickup'];
        $aliases = [
            'residential' => 'Residence',
            'residence' => 'Residence',
            'commercial' => 'Commercial - No Dock',
            'commercial - no dock' => 'Commercial - No Dock',
            'commercial - with dock' => 'Commercial - With Dock',
            'construction' => 'Construction Site',
            'construction site' => 'Construction Site',
            'terminal' => 'Terminal Pickup',
            'terminal pickup' => 'Terminal Pickup',
        ];
        $candidates = [
            $_REQUEST['zenx_elite_delivery_location'] ?? '',
            $_SESSION['zenx_elite_delivery_location'] ?? '',
            $_COOKIE['zenx_elite_delivery_location'] ?? '',
        ];
        foreach ($candidates as $candidate) {
            $value = trim((string)$candidate);
            if (in_array($value, $valid, true)) {
                $_SESSION['zenx_elite_delivery_location'] = $value;
                return $value;
            }
            $alias = $aliases[strtolower($value)] ?? '';
            if ($alias !== '') {
                $_SESSION['zenx_elite_delivery_location'] = $alias;
                return $alias;
            }
        }
        return '';
    }


    /** Terminal details straight from a freight quote row, if present. */
    public static function terminalFromQuoteRow(array $q): ?array
    {
        foreach (['destination_terminal', 'destinationTerminal', 'terminal',
                  'hold_at_terminal', 'pickup_terminal', 'destination'] as $key) {
            $node = $q[$key] ?? null;
            if (!is_array($node)) {
                continue;
            }
            $street = (string)($node['address_line1'] ?? $node['addressLines'] ?? $node['address'] ?? $node['street'] ?? '');
            if ($street === '') {
                continue;
            }
            $city = (string)($node['city_locality'] ?? $node['city'] ?? '');
            $state = (string)($node['state_province'] ?? $node['stateProvinceCode'] ?? $node['state'] ?? '');
            $zip = (string)($node['postal_code'] ?? $node['postalCode'] ?? $node['zip'] ?? '');
            return [
                'name' => (string)($node['name'] ?? $node['locationName'] ?? $node['company_name'] ?? ''),
                'address' => trim($street . ($city !== '' ? ', ' . $city : '')
                    . ($state !== '' ? ', ' . $state : '') . ($zip !== '' ? ' ' . $zip : '')),
                'phone' => (string)($node['phone'] ?? $node['phone_number'] ?? ''),
            ];
        }
        return null;
    }

    /**
     * On Terminal Pickup, attach each offered carrier's terminal
     * name, street address and phone to its rate (cheapest 6;
     * session-cached). Quote-supplied terminal wins for the
     * address; Google Places lookup near the customer ZIP fills
     * the rest. Blank Places key = no lookup, no address shown.
     */
    private function attachTerminalInfo(array $rates, array $dest, string $location): array
    {
        if ($location !== 'Terminal Pickup'
            || !$this->cfgBool('SHOW_TERMINAL_ADDRESS', true)) {
            return $rates;
        }
        $sorted = $rates;
        uasort($sorted, static fn($a, $b) => ($a['cost'] ?? PHP_FLOAT_MAX) <=> ($b['cost'] ?? PHP_FLOAT_MAX));
        $done = 0;
        foreach (array_keys($sorted) as $code) {
            if ($done >= 6) {
                break;
            }
            $done++;
            if (!empty($rates[$code]['terminal_address'])
                && !empty($rates[$code]['terminal_phone'])) {
                continue;
            }
            $carrierName = (string)($rates[$code]['carrier_name'] ?? '');
            if ($carrierName === '') {
                $carrierName = trim(preg_replace('/\s*\(Freight\)\s*$/', '',
                    (string)($rates[$code]['name'] ?? '')));
            }
            $terminal = $this->resolveTerminal($carrierName, $dest);
            if ($terminal !== null) {
                if (empty($rates[$code]['terminal_address'])) {
                    $rates[$code]['terminal_name'] = $terminal['name'];
                    $rates[$code]['terminal_address'] = $terminal['address'];
                }
                if (empty($rates[$code]['terminal_phone'])) {
                    $rates[$code]['terminal_phone'] = $terminal['phone'];
                }
            }
        }
        return $rates;
    }

    /** Parse one Places API place row; null when no street address. */
    private function parseTerminalPlace(array $place): ?array
    {
        if (empty($place['formattedAddress'])) {
            return null;
        }
        $parts = array_map('trim', explode(',', (string)$place['formattedAddress']));
        if (count($parts) < 2 || $parts[0] === '') {
            return null;
        }
        $out = ['street' => $parts[0], 'city' => $parts[1] ?? '', 'state' => '', 'zip' => '',
            'id' => (string)($place['id'] ?? ''),
            'name' => (string)($place['displayName']['text'] ?? ''),
            'phone' => (string)($place['nationalPhoneNumber']
                ?? ($place['internationalPhoneNumber'] ?? ''))];
        if (isset($parts[2]) && preg_match('/^([A-Za-z]{2})\s+(\d{5})/', $parts[2], $m)) {
            $out['state'] = strtoupper($m[1]);
            $out['zip'] = $m[2];
        }
        return $out;
    }

    /** One Google Places API (New) text search; up to 5 candidates. */
    protected function lookupTerminalPlaces(string $query): array
    {
        $apiKey = $this->cfg('GOOGLE_PLACES_API_KEY');
        if ($apiKey === '' || trim($query) === '') {
            return [];
        }
        [$status, $data] = $this->directHttpJson('POST',
            'https://places.googleapis.com/v1/places:searchText', [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . $apiKey,
                'X-Goog-FieldMask: places.id,places.displayName,places.formattedAddress,places.nationalPhoneNumber,places.internationalPhoneNumber',
            ], ['textQuery' => $query, 'regionCode' => 'US']);
        if ($status !== 200 || !is_array($data)) {
            return [];
        }
        $out = [];
        foreach (array_slice($data['places'] ?? [], 0, 5) as $place) {
            $parsed = $this->parseTerminalPlace(is_array($place) ? $place : []);
            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }
        return $out;
    }

    /** Place Details phone fallback when a search hit carries none. */
    protected function lookupTerminalPhone(string $placeId): string
    {
        $apiKey = $this->cfg('GOOGLE_PLACES_API_KEY');
        if ($apiKey === '' || $placeId === '') {
            return '';
        }
        [$status, $data] = $this->directHttpJson('GET',
            'https://places.googleapis.com/v1/places/' . urlencode($placeId), [
                'X-Goog-Api-Key: ' . $apiKey,
                'X-Goog-FieldMask: nationalPhoneNumber,internationalPhoneNumber',
            ], null);
        if ($status !== 200 || !is_array($data)) {
            return '';
        }
        return (string)($data['nationalPhoneNumber']
            ?? ($data['internationalPhoneNumber'] ?? ''));
    }

    /**
     * Carrier terminal closest to the customer: name, street
     * address and phone, validated to belong to that carrier (a
     * wrong address is worse than none). Session-cached per
     * carrier + destination ZIP. Null when nothing trustworthy.
     */
    public function resolveTerminal(string $carrierName, array $dest): ?array
    {
        $carrierName = trim(preg_replace('/\s+/', ' ', str_replace(['—', '(Demo)'], ' ', $carrierName)));
        if ($carrierName === '' || $this->cfg('GOOGLE_PLACES_API_KEY') === '') {
            return null;
        }
        // v2: v1 cached failed lookups as empty for the whole
        // session, so one transient Places failure (or a lookup
        // made before the Places key was set) hid the terminal
        // address until the session expired. Only successful
        // lookups are cached now; failures retry next quote.
        $cacheKey = 'v2|' . strtolower($carrierName) . '|' . ($dest['postcode'] ?? '');
        if (isset($_SESSION['zenx_elite_terminal_cache'][$cacheKey])) {
            return $_SESSION['zenx_elite_terminal_cache'][$cacheKey] ?: null;
        }
        $core = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ]/', ' ', $carrierName)));
        $generic = ['freight', 'logistics', 'transportation', 'lines', 'line',
            'express', 'standard', 'economy', 'priority', 'service', 'services',
            'inc', 'llc', 'corp', 'corporation', 'co', 'company', 'ltd'];
        $tokens = array_values(array_filter(
            explode(' ', strtolower($core)),
            static fn($t) => $t !== '' && !in_array($t, $generic, true)
        ));
        if ($tokens === []) {
            $tokens = [strtolower(strtok($core, ' ') ?: '')];
        }
        $nameNeedle = implode(' ', array_slice($tokens, 0, 2));
        $needleSquash = str_replace(' ', '', $nameNeedle);
        $near = trim(($dest['city'] ?? '') . ' ' . ($dest['state'] ?? '') . ' ' . ($dest['postcode'] ?? ''));
        $coreVariant = preg_match('/^RL\b/i', $core)
            ? preg_replace('/^RL\b/i', 'R+L', $core) : '';
        $queries = array_unique(array_filter([
            trim($core . ' terminal ' . $near),
            $coreVariant !== '' ? trim($coreVariant . ' terminal ' . $near) : '',
            trim($carrierName . ' freight terminal near ' . $near),
            trim($carrierName . ' service center near ' . trim(($dest['city'] ?? '') . ' ' . ($dest['state'] ?? ''))),
            trim($carrierName . ' terminal ' . ($dest['state'] ?? '')),
        ]));
        $destState = strtoupper(trim((string)($dest['state'] ?? '')));
        $place = null;
        $fallback = null;
        foreach ($queries as $query) {
            foreach ($this->lookupTerminalPlaces($query) as $candidate) {
                $placeName = trim(preg_replace('/\s+/', ' ',
                    preg_replace('/[^a-z0-9 ]/', ' ', strtolower((string)($candidate['name'] ?? '')))));
                if ($nameNeedle !== '' && !str_contains($placeName, $nameNeedle)
                    && !str_contains(str_replace(' ', '', $placeName), $needleSquash)) {
                    continue;
                }
                if (preg_match('/shipsite|onsite|drop box|office|store|authorized|insurance|member services/', $placeName)) {
                    continue;
                }
                if ($candidate['phone'] === '' && $candidate['id'] !== '') {
                    $candidate['phone'] = $this->lookupTerminalPhone($candidate['id']);
                }
                $inState = $destState === '' || $candidate['state'] === ''
                    || $candidate['state'] === $destState;
                if ($inState && $candidate['phone'] !== '') {
                    $place = $candidate;
                    break 2;
                }
                $fallback ??= $candidate;
            }
        }
        $place ??= $fallback;
        $terminal = null;
        if ($place !== null) {
            $address = $place['street']
                . ($place['city'] !== '' ? ', ' . $place['city'] : '')
                . ($place['state'] !== '' ? ', ' . $place['state'] : '')
                . ($place['zip'] !== '' ? ' ' . $place['zip'] : '');
            $terminal = [
                'name' => $place['name'] !== '' ? $place['name'] : $carrierName . ' Terminal',
                'address' => $address,
                'phone' => $place['phone'],
            ];
        }
        if ($terminal !== null && isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['zenx_elite_terminal_cache'][$cacheKey] = $terminal;
        }
        return $terminal;
    }

    /** Short customer label for a freight delivery location. */
    public static function deliveryLocationLabel(string $location): string
    {
        return [
            'Residence' => 'Residential curbside liftgate',
            'Commercial - No Dock' => 'Commercial, no dock/forklift',
            'Commercial - With Dock' => 'Commercial w/ dock',
            'Construction Site' => 'Construction/limited access',
            'Terminal Pickup' => 'Terminal pickup',
        ][$location] ?? $location;
    }

    /**
     * Extract a short, safe error message from a carrier API
     * error response (list, errors[], error{}, message/detail
     * shapes). Never includes credentials: only message-like
     * fields are read, length-capped.
     */
    public static function apiErrorMessage($resp): string
    {
        $found = [];
        $walk = static function ($node, int $depth) use (&$walk, &$found): void {
            if ($depth > 4 || count($found) >= 3) {
                return;
            }
            if (is_array($node)) {
                foreach ($node as $key => $value) {
                    if (is_string($value) && trim($value) !== ''
                        && in_array(strtolower((string)$key),
                            ['message', 'detail', 'error', 'title',
                             'description', 'reason'], true)) {
                        $found[] = trim($value);
                    } elseif (is_array($value)) {
                        $walk($value, $depth + 1);
                    }
                    if (count($found) >= 3) {
                        return;
                    }
                }
            }
        };
        $walk($resp, 0);
        $message = implode(' - ', array_unique($found));
        return substr(preg_replace('/\s+/', ' ', $message), 0, 300);
    }

    private function freightquoteApiBase(): string
    {
        return strtolower($this->cfg('DIRECT_FREIGHTQUOTE_MODE', 'sandbox'))
            === 'production'
            ? 'https://api.navisphere.com'
            : 'https://sandbox-api.navisphere.com';
    }

    private function freightquoteToken(array &$debug): ?string
    {
        $clientId = $this->cfg('DIRECT_FREIGHTQUOTE_CLIENT_ID');
        $clientSecret = $this->cfg('DIRECT_FREIGHTQUOTE_CLIENT_SECRET');
        if ($clientId === '' || $clientSecret === '') {
            $debug[] = 'Freightquote rating skipped: credentials not configured';
            return null;
        }
        $cacheKey = 'freightquote|' . $this->freightquoteApiBase() . '|'
            . hash('sha256', $clientId);
        $cached = self::$_directTokens[$cacheKey]
            ?? ($_SESSION['zenx_elite_direct_tokens'][$cacheKey] ?? null);
        if (is_array($cached) && !empty($cached['token'])
            && (int)($cached['expires'] ?? 0) > time() + 60) {
            return (string)$cached['token'];
        }
        [$status, $resp] = $this->directHttpJson('POST',
            $this->freightquoteApiBase() . '/v1/oauth/token', [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ], [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'audience' => 'https://inavisphere.chrobinson.com',
                'grant_type' => 'client_credentials',
            ], true);
        $token = (string)($resp['access_token'] ?? '');
        if ($status < 200 || $status >= 300 || $token === '') {
            $debug[] = 'Freightquote authentication failed: HTTP ' . $status;
            $this->debugLog('Freightquote authentication failed',
                'HTTP ' . $status);
            return null;
        }
        $ttl = isset($resp['expires_in'])
            ? max(60, (int)$resp['expires_in'] - 300) : 3300;
        $entry = ['token' => $token, 'expires' => time() + $ttl];
        self::$_directTokens[$cacheKey] = $entry;
        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['zenx_elite_direct_tokens'][$cacheKey] = $entry;
        }
        return $token;
    }

    /**
     * Freight line items for the applicable cart lines. Product
     * freight data is read from zenx_freight_* columns when present,
     * else the legacy products_freightquote_* columns; dimensions
     * fall back to the product dimensions, then a standard pallet.
     * Products are never mixed on a pallet.
     */
    private function freightquoteItems(
        array $group, array $json, ?float $tareOverride = null,
        ?string $defaultClassOverride = null
    ): array {
        global $db;
        $tare = max(0.0, $tareOverride ?? (float)$this->cfg(
            'DIRECT_FREIGHTQUOTE_PALLET_TARE_LBS', '40'));
        $regionClass = trim((string)($json['freight_class'] ?? ''));
        $items = [];
        foreach ((array)($group['items'] ?? []) as $line) {
            $pid = (int)($line['pid'] ?? 0);
            $f = [];
            if ($pid > 0 && isset($db) && is_object($db)) {
                $cols = ['products_quantity_order_min', 'products_pallet_qty'];
                foreach (['zenx_freight_class', 'zenx_freight_length',
                    'zenx_freight_width', 'zenx_freight_height',
                    'zenx_freight_nmfc', 'zenx_freight_hzmt',
                    'zenx_freight_package_type',
                    'products_freightquote_class',
                    'products_freightquote_length',
                    'products_freightquote_width',
                    'products_freightquote_height',
                    'products_freightquote_nmfc',
                    'products_freightquote_hzmt',
                    'products_freightquote_package_type'] as $col) {
                    $cols[] = $this->columnExists(TABLE_PRODUCTS, $col)
                        ? $col : "'' AS " . $col;
                }
                if (!$this->columnExists(TABLE_PRODUCTS, 'products_pallet_qty')) {
                    $cols[1] = '0 AS products_pallet_qty';
                }
                try {
                    $row = $db->Execute('SELECT ' . implode(',', $cols)
                        . ' FROM ' . TABLE_PRODUCTS
                        . ' WHERE products_id = ' . $pid . ' LIMIT 1');
                    if (!$row->EOF) {
                        $f = $row->fields;
                    }
                } catch (Throwable $e) {
                    $f = [];
                }
            }
            $pick = static function (array $keys) use ($f): string {
                foreach ($keys as $key) {
                    $value = trim((string)($f[$key] ?? ''));
                    if ($value !== '' && $value !== '0') {
                        return $value;
                    }
                }
                return '';
            };
            $units = max(1, (int)($line['units'] ?? 1));
            $qtyRaw = (float)($line['quantity'] ?? $units);
            $lineWeight = max(1.0, ceil(
                (float)($line['unit_weight'] ?? 0) * $units));
            $perPallet = (float)($f['products_pallet_qty'] ?? 0);
            $orderMin = (float)($f['products_quantity_order_min'] ?? 1);
            if ($perPallet > 0 && $orderMin > 1
                && $perPallet / $orderMin < 10) {
                // Pallet quantity stored as boxes on an area-sold
                // product: convert to cart (area) units.
                $perPallet *= $orderMin;
            }
            $pallets = max(1, (int)ceil($lineWeight / 2000));
            if ($perPallet > 0) {
                $pallets = max($pallets,
                    (int)ceil($qtyRaw / $perPallet - 0.000001));
            }
            $class = $regionClass !== '' ? $regionClass
                : $pick(['zenx_freight_class',
                    'products_freightquote_class']);
            if ($class === '') {
                $class = $defaultClassOverride
                    ?? $this->cfg('DIRECT_FREIGHTQUOTE_DEFAULT_CLASS', '70');
            }
            $dim = function (array $keys, string $lineKey, int $fallback)
                use ($pick, $line): int {
                $value = (float)$pick($keys);
                if ($value <= 0) {
                    $value = (float)($line[$lineKey] ?? 0);
                }
                return max(1, (int)ceil($value > 0 ? $value : $fallback));
            };
            $haz = strtolower($pick(['zenx_freight_hzmt',
                'products_freightquote_hzmt']));
            $items[] = [
                'description' => trim((string)($line['model'] ?? '')) !== ''
                    ? (string)$line['model'] : 'Freight',
                'freightClass' => max(1, (int)round((float)$class)),
                'freightClassExact' => trim((string)$class),
                'actualWeight' => $lineWeight + ($pallets * $tare),
                'weightUnit' => 'Pounds',
                'length' => $dim(['zenx_freight_length',
                    'products_freightquote_length'], 'length', 48),
                'width' => $dim(['zenx_freight_width',
                    'products_freightquote_width'], 'width', 40),
                'height' => $dim(['zenx_freight_height',
                    'products_freightquote_height'], 'height', 48),
                'linearUnit' => 'Inches',
                'pallets' => $pallets,
                'pieces' => $units,
                'productCode' => (string)$pid,
                'packagingType' => strtoupper($pick([
                    'zenx_freight_package_type',
                    'products_freightquote_package_type']) ?: 'PLT'),
                'palletSpaces' => $pallets,
                'isStackable' => 'true',
                'isUsedGood' => 'false',
                'isHazardous' => in_array($haz, ['true', '1', 'yes'], true)
                    ? 'true' : 'false',
                'temperatureSensitive' => 'Dry',
                'nmfc' => $pick(['zenx_freight_nmfc',
                    'products_freightquote_nmfc']) ?: '156600',
            ];
        }
        return $items;
    }

    /**
     * Parse a Freightquote quote response into
     * [scac => ['name','cost','days','carrier']], cheapest first.
     * $allowScacs (region Services) limits carriers; otherwise the
     * Rate Type setting decides cheapest-only vs all carriers.
     */
    public static function parseFreightquoteRates(
        array $resp, array $allowScacs = [], bool $allCarriers = false,
        float $modifier = 1.0, float $handling = 0.0
    ): array {
        $allow = array_fill_keys(array_map(
            static fn($v) => strtolower(trim((string)$v)), $allowScacs), true);
        $rates = [];
        foreach ((array)($resp['quoteSummaries'] ?? []) as $row) {
            $cost = (float)($row['totalCharge'] ?? 0);
            if ($cost <= 0) {
                continue;
            }
            $scac = strtolower(trim((string)(
                $row['carrier']['scac'] ?? '')));
            if ($allow !== [] && !isset($allow[$scac])) {
                continue;
            }
            $code = $scac !== '' ? 'freight_' . $scac
                : 'freight_' . (count($rates) + 1);
            $cost = round(($cost * ($modifier > 0 ? $modifier : 1.0))
                + $handling, 2);
            if (!isset($rates[$code]) || $cost < $rates[$code]['cost']) {
                $name = trim((string)(
                    $row['carrier']['carrierName'] ?? ''));
                $terminal = self::terminalFromQuoteRow($row);
                $rates[$code] = [
                    'name' => self::cleanFreightName($name),
                    'cost' => $cost,
                    'days' => isset($row['transit']['minimumTransitDays'])
                        ? (int)$row['transit']['minimumTransitDays'] : null,
                    'days_max' => isset($row['transit']['maximumTransitDays'])
                        ? (int)$row['transit']['maximumTransitDays'] : null,
                    'carrier' => 'freight',
                    'carrier_name' => $name,
                    'terminal_name' => $terminal['name'] ?? '',
                    'terminal_address' => $terminal['address'] ?? '',
                    'terminal_phone' => $terminal['phone'] ?? '',
                ];
            }
        }
        uasort($rates, static fn($a, $b) => $a['cost'] <=> $b['cost']);
        if ($allow === [] && !$allCarriers && count($rates) > 1) {
            $rates = array_slice($rates, 0, 1, true);
        }
        return $rates;
    }

    /**
     * Bundled Freightquote (Navisphere) LTL rating: OAuth token,
     * POST /v1/quotes, quote only. Origin is the method Source
     * city/state/postcode (no street address); destination is the
     * customer address. Delivery location, liftgate, inside
     * delivery and residential follow the region calculator,
     * then the module defaults.
     */
    protected function freightquoteCarrierRates(
        array $method, array $region, array $group, array $dest,
        array $row, array $json, array &$debug
    ): array {
        $customerCode = $this->cfg('DIRECT_FREIGHTQUOTE_CUSTOMER_CODE');
        if ($customerCode === '') {
            $debug[] = 'Freightquote rating skipped: customer code not configured';
            return [];
        }
        $origin = (array)($group['origin'] ?? []);
        if (trim((string)($origin['postcode'] ?? '')) === ''
            || trim((string)($dest['postcode'] ?? '')) === '') {
            $debug[] = 'Freightquote rating skipped: origin/destination postcode missing';
            return [];
        }
        $items = $this->freightquoteItems($group, $json);
        if ($items === []) {
            return [];
        }
        // Internal keys ShipStation freight uses; the
        // Freightquote API rejects unknown item fields
        // (HTTP 400: "items[0].freightClassExact" is not allowed).
        foreach ($items as &$item) {
            unset($item['freightClassExact'], $item['pallets'],
                $item['pieces']);
        }
        unset($item);
        $token = $this->freightquoteToken($debug);
        if ($token === null) {
            return [];
        }
        [$location, $locationSource] = $this->freightDeliveryLocation(
            $json, $dest, $this->cfg(
                'DIRECT_FREIGHTQUOTE_DELIVERY_LOCATION', 'Residence'));
        $isResidential = $location === 'Residence';
        $isTerminal = $location === 'Terminal Pickup';
        $isConstruction = $location === 'Construction Site';
        $liftgate = array_key_exists('liftgate', $json)
            ? !empty($json['liftgate'])
            : $this->cfgBool('DIRECT_FREIGHTQUOTE_LIFTGATE', false);
        if ($location === 'Commercial - No Dock') {
            $liftgate = true;
        }
        if ($isTerminal || $location === 'Commercial - With Dock') {
            $liftgate = false;
        }
        $accessorials = [];
        if ($liftgate) {
            $accessorials[] = 'LFT';
        }
        if ($isResidential) {
            $accessorials[] = 'RES';
        }
        if (!empty($json['inside_delivery'])) {
            $accessorials[] = 'IDL';
        }
        if ($isConstruction) {
            $accessorials[] = 'CON';
        }
        $delay = max(0, (int)($method['processing_days'] ?? 0));
        $shipTimestamp = strtotime('+' . $delay . ' days');
        if ((int)date('N', $shipTimestamp) === 6) {
            $shipTimestamp = strtotime('+2 days', $shipTimestamp);
        } elseif ((int)date('N', $shipTimestamp) === 7) {
            $shipTimestamp = strtotime('+1 day', $shipTimestamp);
        }
        $declared = isset($json['declared_value'])
            && is_numeric($json['declared_value'])
            && (float)$json['declared_value'] > 0
            ? (float)$json['declared_value']
            : (float)($group['subtotal'] ?? 0);
        $bool = static fn(bool $v): string => $v ? 'true' : 'false';
        $body = [
            'customerCode' => $customerCode,
            'shipDate' => date('Y-m-d\TH:i:s.000\Z', $shipTimestamp),
            'declaredValue' => (int)max($declared, 100),
            'transportModes' => [[
                'mode' => 'LTL',
                'equipments' => [['equipmentType' => 'Van', 'quantity' => 1]],
            ]],
            'referenceNumbers' => [[
                'type' => 'MBOL', 'value' => 'FQ' . time()]],
            'optionalAccessorials' => $accessorials,
            'specialServices' => [],
            'origin' => [
                'locationName' => trim((string)($origin['name'] ?? ''))
                    !== '' ? (string)$origin['name']
                    : (defined('STORE_NAME') ? (string)STORE_NAME : 'Warehouse'),
                // Method source is city/state/postcode only.
                'address1' => 'Warehouse',
                'city' => (string)($origin['city'] ?? ''),
                'stateProvinceCode' => strtoupper(
                    (string)($origin['state'] ?? '')),
                'countryCode' => strtoupper(
                    (string)($origin['country'] ?? 'US')),
                'postalCode' => (string)$origin['postcode'],
                'isPort' => 'false',
                'specialRequirement' => [
                    'liftGate' => $bool(!empty($json['origin_liftgate'])),
                    'insidePickup' => 'false',
                    'residentialNonCommercial' => 'false',
                    'limitedAccess' => 'false',
                    'tradeShoworConvention' => 'false',
                    'constructionSite' => 'false',
                    'dropOffAtCarrierTerminal' => 'false',
                ],
            ],
            'destination' => [
                'locationName' => $isTerminal
                    ? 'Destination Terminal Facility'
                    : (trim((string)($dest['company'] ?? '')) !== ''
                        ? (string)$dest['company']
                        : (string)($dest['name'] ?? 'Customer')),
                'address1' => trim((string)($dest['address'] ?? '')) !== ''
                    ? (string)$dest['address'] : 'Customer Address',
                'city' => (string)($dest['city'] ?? ''),
                'stateProvinceCode' => strtoupper(
                    (string)($dest['state'] ?? '')),
                'countryCode' => strtoupper(
                    (string)($dest['country'] ?? 'US')),
                'postalCode' => (string)$dest['postcode'],
                'isPort' => 'false',
                'specialRequirement' => [
                    'liftGate' => $bool($liftgate),
                    'insideDelivery' => $bool(
                        !empty($json['inside_delivery'])),
                    'residentialNonCommercial' => $bool($isResidential),
                    'limitedAccess' => $bool($isConstruction),
                    'tradeShoworConvention' => 'false',
                    'constructionSite' => $bool($isConstruction),
                    'pickupAtCarrierTerminal' => $bool($isTerminal),
                ],
            ],
            'items' => $items,
        ];
        [$status, $resp] = $this->directHttpJson('POST',
            $this->freightquoteApiBase() . '/v1/quotes', [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'Accept: application/json',
            ], $body);
        if (($status !== 200 && $status !== 201)
            || !is_array($resp) || empty($resp['quoteSummaries'])) {
            $apiError = self::apiErrorMessage($resp);
            $debug[] = 'Freightquote rating failed: HTTP ' . $status
                . ($apiError !== '' ? ' - ' . $apiError : '');
            $this->debugLog('Freightquote rating failed',
                'HTTP ' . $status . ' ' . $apiError);
            return [];
        }
        $allowScacs = array_filter(array_map('trim', explode(',',
            strtolower((string)($row['services'] ?? '')))));
        $rates = self::parseFreightquoteRates($resp, $allowScacs,
            strtolower($this->cfg('DIRECT_FREIGHTQUOTE_RATE_TYPE', 'cheapest'))
                === 'all',
            (float)$this->cfg('DIRECT_FREIGHTQUOTE_PRICE_MODIFIER', '1'),
            (float)$this->cfg('DIRECT_FREIGHTQUOTE_HANDLING_FEE', '0'));
        $debug[] = 'Method ' . (int)($method['method_ref'] ?? 0)
            . ': Freightquote ' . count($resp['quoteSummaries'])
            . ' carrier(s) returned, ' . count($rates) . ' offered';
        if ($locationSource === 'picker' || $locationSource === 'auto') {
            foreach ($rates as &$rateRow) {
                $rateRow['delivery_location'] = $location;
            }
            unset($rateRow);
        }
        return $this->attachTerminalInfo($rates, $dest, $location);
    }


    /** Residential/Commercial Auto Detection mode. */
    public function residentialCommercialMode(): string
    {
        $mode = strtolower($this->cfg(
            'RESIDENTIAL_COMMERCIAL_MODE', 'company'));
        return in_array($mode,
            ['off', 'company', 'address', 'company_address'], true)
            ? $mode : 'company';
    }

    /**
     * Decide residential vs commercial for parcel rating (and
     * the freight delivery-location default) from the mode:
     *   off             = always residential (a per-carrier
     *                     Residential force can still override)
     *   company         = company name filled in = commercial,
     *                     blank = residential (legacy behaviour)
     *   address         = carrier address classification alone;
     *                     unknown = residential
     *   company_address = commercial only when a company name
     *                     is entered AND the address itself
     *                     classifies commercial, so typing a
     *                     made-up company at a house cannot win
     *                     commercial rates; anything else, and
     *                     every unknown, is residential.
     * Estimator quotes with no street address cannot classify:
     * residential, no classification call made. The result is
     * stored on $dest (residential, residential_informed,
     * residential_source, residential_debug) for every carrier
     * leg of the quote, both Rate Sources alike.
     */
    public function resolveResidentialCommercial(array $dest): array
    {
        $mode = $this->residentialCommercialMode();
        $company = trim((string)($dest['company'] ?? ''));
        $street = trim((string)($dest['street']
            ?? $dest['address'] ?? ''));
        $dest['residential_mode'] = $mode;
        $dest['residential_informed'] = false;
        $dest['address_classification'] = '';
        if ($mode === 'off') {
            $dest['residential'] = true;
            $dest['residential_source'] = 'off';
            $dest['residential_debug'] =
                'Residential/commercial: residential (auto detection off)';
            return $dest;
        }
        if ($mode === 'company') {
            $dest['residential'] = $company === '';
            $dest['residential_informed'] =
                $street !== '' || $company !== '';
            $dest['residential_source'] = 'company';
            $dest['residential_debug'] = 'Residential/commercial: '
                . ($dest['residential'] ? 'residential' : 'commercial')
                . ' (company name ' . ($company === '' ? 'blank' : 'entered')
                . ')';
            return $dest;
        }
        // address / company_address need a street to classify.
        if ($mode === 'company_address' && $company === '') {
            $dest['residential'] = true;
            $dest['residential_informed'] = $street !== '';
            $dest['residential_source'] = 'company_address';
            $dest['residential_debug'] =
                'Residential/commercial: residential '
                . '(no company name entered)';
            return $dest;
        }
        if ($street === '') {
            $dest['residential'] = true;
            $dest['residential_source'] = $mode;
            $dest['residential_debug'] =
                'Residential/commercial: residential '
                . '(no street address to classify yet)';
            return $dest;
        }
        [$classification, $source] =
            $this->classifyAddress($dest);
        $dest['address_classification'] = $classification;
        $dest['residential_informed'] = true;
        $dest['residential_source'] = $mode;
        if ($classification === 'commercial') {
            $dest['residential'] = false;
            $dest['residential_debug'] =
                'Residential/commercial: commercial (address '
                . 'classified commercial by ' . $source
                . ($mode === 'company_address'
                    ? ', company name entered' : '') . ')';
        } elseif ($classification === 'residential') {
            $dest['residential'] = true;
            $dest['residential_debug'] =
                'Residential/commercial: residential (address '
                . 'classified residential by ' . $source . ')';
        } else {
            // Unknown is never commercial: a made-up company
            // name at an unclassifiable address rates residential.
            $dest['residential'] = true;
            $dest['residential_debug'] =
                'Residential/commercial: residential (address '
                . 'classification unknown, safe fallback)';
        }
        return $dest;
    }

    /**
     * Freight delivery location + where it came from. The
     * customer's picker choice always wins; then a region
     * calculator delivery location / residential force; then
     * the auto residential/commercial decision when it was
     * informed by a real address (commercial = Commercial -
     * No Dock, because a company name and a commercial address
     * do not prove a dock; residential = Residence); then the
     * module default. ZIP-only estimator quotes keep the
     * module default until a street address exists.
     *
     * @return array{0:string,1:string} [location, source]
     */
    private function freightDeliveryLocation(
        array $json, array $dest, string $moduleDefault
    ): array {
        $customerLocation = $this->customerDeliveryLocation();
        if ($customerLocation !== '') {
            return [$customerLocation, 'picker'];
        }
        $location = trim((string)($json['delivery_location'] ?? ''));
        if ($location !== '') {
            return [$location, 'region'];
        }
        $residential = strtolower((string)(
            $json['residential'] ?? 'inherit'));
        if ($residential === 'yes') {
            return ['Residence', 'region'];
        }
        if ($residential === 'no') {
            return ['Commercial - With Dock', 'region'];
        }
        if (!empty($dest['residential_informed'])
            && ($dest['residential_mode'] ?? 'company') !== 'off') {
            return [empty($dest['residential'])
                ? 'Commercial - No Dock' : 'Residence', 'auto'];
        }
        return [$moduleDefault !== '' ? $moduleDefault : 'Residence',
            'module'];
    }

    /**
     * Classify a destination address residential/commercial
     * through whichever configured service answers first
     * (Rate Source order first, then the others, so both
     * direct and ShipStation rating classify the same way):
     * ShipStation address validation, Google Address
     * Validation (business/residential metadata, using the
     * Google Places API Key), UPS Address Validation Street
     * Level, FedEx Address Validation, USPS Addresses. A
     * source the store's account is not authorised for simply
     * answers unknown and the chain moves on.
     * Only a definitive answer stops the chain. Results are
     * cached by hashed address (no raw address stored):
     * definitive 90 days, unknown 7 days.
     *
     * @return array{0:string,1:string}
     *         [residential|commercial|unknown, source]
     */
    public function classifyAddress(array $dest): array
    {
        $street = trim((string)($dest['street']
            ?? $dest['address'] ?? ''));
        $city = trim((string)($dest['city'] ?? ''));
        $state = strtoupper(trim((string)($dest['state'] ?? '')));
        $postcode = strtoupper(trim((string)(
            $dest['postcode'] ?? '')));
        $country = strtoupper(trim((string)(
            $dest['country'] ?? 'US')));
        if ($street === '' || $postcode === ''
            || !in_array($country, ['US', 'PR', 'CA'], true)) {
            return ['unknown', 'none'];
        }
        $normalise = static fn(string $v): string => trim(
            (string)preg_replace('/[^A-Z0-9]+/', ' ',
                strtoupper($v)));
        $hash = hash('sha256', implode('|', [
            $normalise($street),
            $normalise((string)($dest['address2'] ?? '')),
            $normalise($city), $state,
            substr(preg_replace('/[^0-9]/', '', $postcode), 0, 5),
            $country,
        ]));
        if (isset(self::$_addressClassifications[$hash])) {
            return self::$_addressClassifications[$hash];
        }
        $cached = $this->cachedAddressClassification($hash);
        if ($cached !== null) {
            return self::$_addressClassifications[$hash] = $cached;
        }
        $order = $this->rateSource() === 'shipstation'
            ? ['shipstation', 'google', 'ups', 'fedex', 'usps']
            : ['ups', 'fedex', 'google', 'shipstation', 'usps'];
        $result = ['unknown', 'none'];
        foreach ($order as $source) {
            $classification = 'unknown';
            try {
                if ($source === 'shipstation') {
                    $classification =
                        $this->classifyViaShipstation($dest);
                } elseif ($source === 'google') {
                    $classification = $this->classifyViaGoogle($dest);
                } elseif ($source === 'ups') {
                    $classification = $this->classifyViaUps($dest);
                } elseif ($source === 'fedex') {
                    $classification = $this->classifyViaFedex($dest);
                } else {
                    $classification = $this->classifyViaUsps($dest);
                }
            } catch (Throwable $e) {
                $classification = 'unknown';
            }
            if ($classification === 'residential'
                || $classification === 'commercial') {
                $result = [$classification, $source];
                break;
            }
        }
        $this->storeAddressClassification(
            $hash, $result[0], $result[1]);
        return self::$_addressClassifications[$hash] = $result;
    }

    private function cachedAddressClassification(
        string $hash
    ): ?array {
        global $db;
        if (!isset($db)
            || !$this->tableExistsActual(
                $this->zenxTable('address_classifications'))) {
            return null;
        }
        try {
            $row = $db->Execute(
                "SELECT classification, source, checked_at FROM "
                . $this->zenxTable('address_classifications')
                . " WHERE address_hash = '" . $this->esc($hash)
                . "' LIMIT 1");
            if ($row->EOF) {
                return null;
            }
            $classification = strtolower((string)(
                $row->fields['classification'] ?? 'unknown'));
            $age = time() - (int)strtotime((string)(
                $row->fields['checked_at'] ?? ''));
            $ttl = $classification === 'unknown'
                ? 7 * 86400 : 90 * 86400;
            if ($age < 0 || $age > $ttl) {
                return null;
            }
            return [$classification,
                (string)($row->fields['source'] ?? 'cache')
                . ' (cached)'];
        } catch (Throwable $e) {
            return null;
        }
    }

    private function storeAddressClassification(
        string $hash, string $classification, string $source
    ): void {
        global $db;
        if (!isset($db)
            || !$this->tableExistsActual(
                $this->zenxTable('address_classifications'))) {
            return;
        }
        try {
            $db->Execute(
                "INSERT INTO "
                . $this->zenxTable('address_classifications')
                . " (address_hash, classification, source, checked_at)"
                . " VALUES ('" . $this->esc($hash) . "', '"
                . $this->esc($classification) . "', '"
                . $this->esc($source) . "', NOW())"
                . " ON DUPLICATE KEY UPDATE classification = VALUES(classification),"
                . " source = VALUES(source), checked_at = NOW()");
        } catch (Throwable $e) {
            // Cache is best-effort; rating never depends on it.
        }
    }

    /** ShipStation v2 POST /v2/addresses/validate. */
    private function classifyViaShipstation(array $dest): string
    {
        $apiKey = $this->cfg('SHIPSTATION_API_KEY');
        if ($apiKey === '') {
            return 'unknown';
        }
        [$status, $resp] = $this->directHttpJson('POST',
            'https://api.shipstation.com/v2/addresses/validate',
            ['Content-Type: application/json',
                'api-key: ' . $apiKey],
            [[
                'name' => trim((string)($dest['name'] ?? ''))
                    !== '' ? (string)$dest['name'] : 'Customer',
                'company_name' => trim((string)(
                    $dest['company'] ?? '')),
                'phone' => trim((string)($dest['phone'] ?? ''))
                    !== '' ? (string)$dest['phone']
                    : $this->storePhone(),
                'address_line1' => (string)($dest['street']
                    ?? $dest['address'] ?? ''),
                'address_line2' => trim((string)(
                    $dest['address2'] ?? '')),
                'city_locality' => (string)($dest['city'] ?? ''),
                'state_province' => strtoupper((string)(
                    $dest['state'] ?? '')),
                'postal_code' => (string)($dest['postcode'] ?? ''),
                'country_code' => strtoupper((string)(
                    $dest['country'] ?? 'US')),
                'address_residential_indicator' => 'unknown',
            ]], false, 8);
        if ($status < 200 || $status >= 300 || !is_array($resp)) {
            return 'unknown';
        }
        $row = $resp[0] ?? $resp;
        if (!is_array($row)) {
            return 'unknown';
        }
        $indicator = strtolower((string)(
            $row['matched_address']['address_residential_indicator']
            ?? $row['address_residential_indicator'] ?? 'unknown'));
        if ($indicator === 'yes') {
            return 'residential';
        }
        if ($indicator === 'no') {
            return 'commercial';
        }
        return 'unknown';
    }


    /**
     * Google Address Validation metadata (business/residential)
     * using the Google Places API Key. Business-only metadata
     * is commercial; residential (or business+residential
     * mixed) is residential; no metadata is unknown.
     */
    private function classifyViaGoogle(array $dest): string
    {
        $apiKey = $this->cfg('GOOGLE_PLACES_API_KEY');
        if ($apiKey === '') {
            return 'unknown';
        }
        $addressLines = array_values(array_filter([
            trim((string)($dest['street']
                ?? $dest['address'] ?? '')),
            trim((string)($dest['address2'] ?? '')),
        ]));
        [$status, $resp] = $this->directHttpJson('POST',
            'https://addressvalidation.googleapis.com'
            . '/v1:validateAddress?key=' . urlencode($apiKey),
            ['Content-Type: application/json'],
            ['address' => [
                'regionCode' => strtoupper((string)(
                    $dest['country'] ?? 'US')),
                'locality' => (string)($dest['city'] ?? ''),
                'administrativeArea' => strtoupper((string)(
                    $dest['state'] ?? '')),
                'postalCode' => (string)($dest['postcode'] ?? ''),
                'addressLines' => $addressLines,
            ]], false, 8);
        if ($status < 200 || $status >= 300 || !is_array($resp)) {
            return 'unknown';
        }
        $granularity = strtoupper((string)(
            $resp['result']['verdict']['validationGranularity']
            ?? ''));
        if (!in_array($granularity,
            ['PREMISE', 'SUB_PREMISE', 'PREMISE_PROXIMITY'], true)) {
            return 'unknown';
        }
        $metadata = $resp['result']['metadata'] ?? [];
        $business = !empty($metadata['business']);
        $residential = !empty($metadata['residential']);
        if ($business && !$residential) {
            return 'commercial';
        }
        if ($residential) {
            return 'residential';
        }
        return 'unknown';
    }

    /** UPS Address Validation Street Level, request option 3. */
    private function classifyViaUps(array $dest): string
    {
        $config = $this->directConfig('ups');
        if ($config['client_id'] === ''
            || $config['client_secret'] === '') {
            return 'unknown';
        }
        $token = $this->directToken('ups', $config);
        if ($token === null) {
            return 'unknown';
        }
        $sandbox = $config['mode'] !== 'production';
        $postcode = preg_replace('/[^0-9]/', '',
            (string)($dest['postcode'] ?? ''));
        $addressLine = array_values(array_filter([
            trim((string)($dest['street']
                ?? $dest['address'] ?? '')),
            trim((string)($dest['address2'] ?? '')),
        ]));
        $keyFormat = [
            'AddressLine' => $addressLine,
            'PoliticalDivision2' => (string)($dest['city'] ?? ''),
            'PoliticalDivision1' => strtoupper((string)(
                $dest['state'] ?? '')),
            'PostcodePrimaryLow' => substr($postcode, 0, 5),
            'CountryCode' => strtoupper((string)(
                $dest['country'] ?? 'US')),
        ];
        if (strlen($postcode) > 5) {
            $keyFormat['PostcodeExtendedLow'] =
                substr($postcode, 5, 4);
        }
        if (trim((string)($dest['company'] ?? '')) !== '') {
            $keyFormat['ConsigneeName'] = (string)$dest['company'];
        }
        [$status, $resp] = $this->directHttpJson('POST',
            ($sandbox ? 'https://wwwcie.ups.com'
                : 'https://onlinetools.ups.com')
            . '/api/addressvalidation/v2/3'
            . '?regionalrequestindicator=false'
            . '&maximumcandidatelistsize=15',
            ['Content-Type: application/json',
                'Authorization: Bearer ' . $token,
                'transId: zenx-' . bin2hex(random_bytes(8)),
                'transactionSrc: zenX Elite Shipper'],
            ['XAVRequest' => ['AddressKeyFormat' => $keyFormat]],
            false, 8);
        if ($status < 200 || $status >= 300 || !is_array($resp)) {
            return 'unknown';
        }
        $xav = $resp['XAVResponse'] ?? $resp;
        $codes = [];
        $collect = static function ($node) use (&$codes): void {
            $code = (string)($node['AddressClassification']['Code']
                ?? '');
            if ($code === '1' || $code === '2') {
                $codes[] = $code;
            }
        };
        $collect($xav);
        $candidates = $xav['Candidate'] ?? [];
        if (is_array($candidates)
            && isset($candidates['AddressKeyFormat'])) {
            $candidates = [$candidates];
        }
        foreach ((array)$candidates as $candidate) {
            if (is_array($candidate)) {
                $collect($candidate);
                $collect($candidate['AddressKeyFormat'] ?? []);
            }
        }
        $codes = array_values(array_unique($codes));
        // Ambiguous candidates that disagree are unknown, never
        // a commercial win for a made-up company name.
        if ($codes === ['1']) {
            return 'commercial';
        }
        if ($codes === ['2']) {
            return 'residential';
        }
        return 'unknown';
    }

    /** FedEx Address Validation POST /address/v1/addresses/resolve. */
    private function classifyViaFedex(array $dest): string
    {
        $config = $this->directConfig('fedex');
        if ($config['client_id'] === ''
            || $config['client_secret'] === '') {
            return 'unknown';
        }
        $token = $this->directToken('fedex', $config);
        if ($token === null) {
            return 'unknown';
        }
        $sandbox = $config['mode'] !== 'production';
        $streetLines = array_values(array_filter([
            trim((string)($dest['street']
                ?? $dest['address'] ?? '')),
            trim((string)($dest['address2'] ?? '')),
        ]));
        [$status, $resp] = $this->directHttpJson('POST',
            ($sandbox ? 'https://apis-sandbox.fedex.com'
                : 'https://apis.fedex.com')
            . '/address/v1/addresses/resolve',
            ['Content-Type: application/json',
                'Authorization: Bearer ' . $token,
                'X-locale: en_US'],
            [
                'inEffectAsOfTimestamp' => date('Y-m-d'),
                'addressesToValidate' => [[
                    'address' => [
                        'streetLines' => $streetLines,
                        'city' => (string)($dest['city'] ?? ''),
                        'stateOrProvinceCode' => strtoupper(
                            (string)($dest['state'] ?? '')),
                        'postalCode' => (string)(
                            $dest['postcode'] ?? ''),
                        'countryCode' => strtoupper((string)(
                            $dest['country'] ?? 'US')),
                    ],
                ]],
            ], false, 8);
        if ($status < 200 || $status >= 300 || !is_array($resp)) {
            return 'unknown';
        }
        $resolved = $resp['output']['resolvedAddresses'][0]
            ?? $resp['resolvedAddresses'][0] ?? null;
        if (!is_array($resolved)) {
            return 'unknown';
        }
        $classification = strtoupper((string)(
            $resolved['classification'] ?? 'UNKNOWN'));
        if ($classification === 'BUSINESS') {
            return 'commercial';
        }
        if ($classification === 'RESIDENTIAL'
            || $classification === 'MIXED') {
            // Mixed = multi-tenant business + residential; the
            // safe anti-fake answer is residential.
            return 'residential';
        }
        return 'unknown';
    }

    /** USPS Addresses v3 DPV business flag (last resort). */
    private function classifyViaUsps(array $dest): string
    {
        $config = $this->directConfig('usps');
        if ($config['client_id'] === ''
            || $config['client_secret'] === ''
            || strtoupper((string)($dest['country'] ?? 'US'))
                !== 'US') {
            return 'unknown';
        }
        $token = $this->directToken('usps', $config);
        if ($token === null) {
            return 'unknown';
        }
        $sandbox = $config['mode'] !== 'production';
        $query = http_build_query([
            'streetAddress' => (string)($dest['street']
                ?? $dest['address'] ?? ''),
            'secondaryAddress' => trim((string)(
                $dest['address2'] ?? '')),
            'city' => (string)($dest['city'] ?? ''),
            'state' => strtoupper((string)($dest['state'] ?? '')),
            'ZIPCode' => substr(preg_replace('/[^0-9]/', '',
                (string)($dest['postcode'] ?? '')), 0, 5),
        ]);
        [$status, $resp] = $this->directHttpJson('GET',
            ($sandbox ? 'https://apis-tem.usps.com'
                : 'https://apis.usps.com')
            . '/addresses/v3/address?' . $query,
            ['Authorization: Bearer ' . $token], null, false, 8);
        if ($status < 200 || $status >= 300 || !is_array($resp)) {
            return 'unknown';
        }
        $info = $resp['additionalInfo'] ?? $resp['address']
            ['additionalInfo'] ?? [];
        $dpv = strtoupper((string)(
            $info['DPVConfirmation'] ?? ''));
        $business = strtoupper((string)(
            $info['DPVBusiness'] ?? $info['business'] ?? ''));
        if (!in_array($dpv, ['Y', 'S', 'D'], true)) {
            return 'unknown';
        }
        if ($business === 'Y') {
            return 'commercial';
        }
        if ($business === 'N') {
            return 'residential';
        }
        return 'unknown';
    }

    private function directConfig(string $carrier, array $overrides = []): array
    {
        $prefix = 'DIRECT_' . strtoupper($carrier) . '_';
        // config_json keys written by the admin utility and the
        // legacy migration (pickup_type, negotiated_rates, ...)
        // are accepted as aliases of the short internal keys.
        $aliases = [
            'mode' => ['mode', 'server', 'legacy_mode'],
            'account' => ['account', 'account_number', 'shipper_number'],
            'pickup' => ['pickup', 'pickup_type', 'pickup_method',
                'drop_off_type'],
            'residential' => ['residential', 'residential_delivery'],
            'negotiated' => ['negotiated', 'negotiated_rates'],
            'declared_value' => ['declared_value'],
            'signature' => ['signature'],
        ];
        $pick = function (string $key, string $suffix, string $default = '')
            use ($overrides, $prefix, $aliases): string {
            foreach ($aliases[$key] ?? [$key] as $alias) {
                if (isset($overrides[$alias]) && is_scalar($overrides[$alias])
                    && trim((string)$overrides[$alias]) !== '') {
                    return trim((string)$overrides[$alias]);
                }
            }
            return $this->cfg($prefix . $suffix, $default);
        };
        $negotiatedRaw = strtolower($pick('negotiated', 'NEGOTIATED', 'False'));
        $residentialRaw = strtolower(
            $pick('residential', 'RESIDENTIAL', 'inherit'));
        return [
            'mode' => strtolower($pick('mode', 'MODE', 'sandbox')),
            'client_id' => $this->cfg($prefix . 'CLIENT_ID'),
            'client_secret' => $this->cfg($prefix . 'CLIENT_SECRET'),
            'account' => $pick('account', 'ACCOUNT'),
            'pickup' => $pick('pickup', 'PICKUP'),
            'residential' => in_array($residentialRaw,
                ['1', 'true', 'yes'], true) ? 'yes'
                : (in_array($residentialRaw, ['0', 'false', 'no'], true)
                    ? 'no' : $residentialRaw),
            'negotiated' => in_array($negotiatedRaw,
                ['1', 'true', 'yes', 'account'], true) ? 'True' : 'False',
            'declared_value' => $pick('declared_value', 'DECLARED_VALUE'),
            'signature' => strtolower($pick('signature', 'SIGNATURE', 'inherit')),
        ];
    }

    /**
     * Per-carrier Residential force wins; inherit uses the
     * auto residential/commercial decision on $dest (company
     * name + address classification per the module mode).
     * Applies to ShipStation parcel rating too, which shares
     * this config. USPS prices do not split, but the flag is
     * still sent consistently.
     */
    private function directResidential(array $config, array $dest): bool
    {
        if (($config['residential'] ?? 'inherit') === 'yes') {
            return true;
        }
        if (($config['residential'] ?? 'inherit') === 'no') {
            return false;
        }
        return !empty($dest['residential']);
    }

    private function directSignature(array $config): string
    {
        $signature = strtolower((string)($config['signature'] ?? 'inherit'));
        return in_array($signature,
            ['none', 'delivery', 'signature', 'adult_signature'], true)
            ? $signature : 'none';
    }

    private function directDeclaredPerPackage(
        array $config, array $group
    ): ?float {
        $declared = trim((string)($config['declared_value'] ?? ''));
        if ($declared === '') {
            return null;
        }
        $packages = max(1, count($group['packages'] ?? []));
        if (strtolower($declared) === 'subtotal') {
            return round((float)($group['subtotal'] ?? 0) / $packages, 2);
        }
        return is_numeric($declared) && (float)$declared > 0
            ? round((float)$declared, 2) : null;
    }

    protected function directHttpJson(
        string $method, string $url, array $headers, $payload,
        bool $formEncoded = false, int $timeout = 30
    ): array {
        $body = $formEncoded
            ? http_build_query(is_array($payload) ? $payload : [])
            : json_encode($payload);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => max(1, $timeout),
                // FedEx returns a compressed body; without this
                // curl hands back binary and json_decode fails.
                CURLOPT_ENCODING => '',
            ]);
            $response = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($response === false) {
                return [0, null];
            }
            $decoded = json_decode((string)$response, true);
            return [$status, is_array($decoded) ? $decoded : null];
        }
        $context = stream_context_create(['http' => [
            'timeout' => max(1, $timeout),
            'method' => $method,
            'header' => implode("\r\n", array_merge($headers,
                ['Accept-Encoding: identity'])),
            'content' => $body,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            return [0, null];
        }
        $status = 0;
        foreach (($http_response_header ?? []) as $header) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $header, $m)) {
                $status = (int)$m[1];
            }
        }
        $decoded = json_decode($response, true);
        return [$status, is_array($decoded) ? $decoded : null];
    }

    private function directToken(string $carrier, array $config): ?string
    {
        $cacheKey = $carrier . '|' . $config['mode'] . '|'
            . hash('sha256', (string)$config['client_id']);
        $cached = self::$_directTokens[$cacheKey]
            ?? ($_SESSION['zenx_elite_direct_tokens'][$cacheKey] ?? null);
        if (is_array($cached) && !empty($cached['token'])
            && (int)($cached['expires'] ?? 0) > time() + 60) {
            return (string)$cached['token'];
        }
        if ($config['client_id'] === '' || $config['client_secret'] === '') {
            $this->debugLog('Direct ' . $carrier . ' rating skipped',
                'credentials not configured');
            return null;
        }
        $sandbox = $config['mode'] !== 'production';
        if ($carrier === 'ups') {
            $url = ($sandbox ? 'https://wwwcie.ups.com'
                : 'https://onlinetools.ups.com') . '/security/v1/oauth/token';
            [$status, $resp] = $this->directHttpJson('POST', $url, [
                'Content-Type: application/x-www-form-urlencoded',
                'Authorization: Basic ' . base64_encode(
                    $config['client_id'] . ':' . $config['client_secret']),
            ], ['grant_type' => 'client_credentials'], true);
        } elseif ($carrier === 'fedex') {
            $url = ($sandbox ? 'https://apis-sandbox.fedex.com'
                : 'https://apis.fedex.com') . '/oauth/token';
            [$status, $resp] = $this->directHttpJson('POST', $url, [
                'Content-Type: application/x-www-form-urlencoded',
            ], ['grant_type' => 'client_credentials',
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret']], true);
        } else {
            $url = ($sandbox ? 'https://apis-tem.usps.com'
                : 'https://apis.usps.com') . '/oauth2/v3/token';
            [$status, $resp] = $this->directHttpJson('POST', $url, [
                'Content-Type: application/json',
            // No scope: USPS rejects scope=prices
            // (invalid_scope); omitting it grants the app's
            // approved scopes (incl. domestic-prices).
            ], ['grant_type' => 'client_credentials',
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret']]);
        }
        $token = (string)($resp['access_token'] ?? '');
        if ($status < 200 || $status >= 300 || $token === '') {
            $this->debugLog('Direct ' . $carrier . ' token failed',
                'HTTP ' . $status);
            return null;
        }
        $entry = ['token' => $token,
            'expires' => time() + max(60, (int)($resp['expires_in'] ?? 3600))];
        self::$_directTokens[$cacheKey] = $entry;
        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['zenx_elite_direct_tokens'][$cacheKey] = $entry;
        }
        return $token;
    }

    public function directCarrierRates(
        string $carrier, array $group, array $dest,
        array $services = [], array $overrides = []
    ): array {
        $carrier = strtolower($carrier);
        if (!in_array($carrier, ['ups', 'fedex', 'usps'], true)) {
            return [];
        }
        $config = $this->directConfig($carrier, $overrides);
        $token = $this->directToken($carrier, $config);
        if ($token === null) {
            return [];
        }
        $sandbox = $config['mode'] !== 'production';
        $residential = $this->directResidential($config, $dest);
        $signature = $this->directSignature($config);
        $declared = $this->directDeclaredPerPackage($config, $group);
        $origin = $group['origin'] ?? $this->storeOrigin();
        if ($carrier === 'ups') {
            $payload = self::directUpsRequest($group, $dest, $origin, [
                'account' => $config['account'],
                'pickup' => $config['pickup'],
                'residential' => $residential,
                'negotiated' => $config['negotiated'] === 'True',
                'declared_value' => $declared,
                'signature' => $signature,
            ]);
            $url = ($sandbox ? 'https://wwwcie.ups.com'
                : 'https://onlinetools.ups.com') . '/api/rating/v1/Shop';
            [$status, $resp] = $this->directHttpJson('POST', $url, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
                'transId: zenx-' . bin2hex(random_bytes(8)),
                'transactionSrc: zenX Elite Shipper',
            ], $payload);
            if ($status < 200 || $status >= 300 || $resp === null) {
                $this->debugLog('Direct ups rating failed', 'HTTP ' . $status);
                return [];
            }
            return self::parseDirectUpsResponse($resp, $services);
        }
        if ($carrier === 'fedex') {
            $payload = self::directFedExRequest($group, $dest, $origin, [
                'account' => $config['account'],
                'pickup' => $config['pickup'],
                'residential' => $residential,
                'negotiated' => $config['negotiated'] === 'True',
                'declared_value' => $declared,
                'signature' => $signature,
                'services' => $services,
                'packaging_type' => (string)($overrides['packaging_type'] ?? ''),
                'saturday' => !empty($overrides['saturday']),
            ]);
            $url = ($sandbox ? 'https://apis-sandbox.fedex.com'
                : 'https://apis.fedex.com') . '/rate/v1/rates/quotes';
            [$status, $resp] = $this->directHttpJson('POST', $url, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
                'X-locale: en_US',
            ], $payload);
            if (($status < 200 || $status >= 300 || $resp === null)
                && !empty($overrides['saturday'])) {
                // SATURDAY_DELIVERY as a required special service
                // is invalid for Ground/Home on most lanes and
                // 400s the whole quote; retry without it.
                $payload = self::directFedExRequest($group, $dest,
                    $origin, [
                        'account' => $config['account'],
                        'pickup' => $config['pickup'],
                        'residential' => $residential,
                        'negotiated' => $config['negotiated'] === 'True',
                        'declared_value' => $declared,
                        'signature' => $signature,
                        'services' => $services,
                        'packaging_type' => (string)(
                            $overrides['packaging_type'] ?? ''),
                        'saturday' => false,
                    ]);
                [$status, $resp] = $this->directHttpJson('POST', $url, [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token,
                    'X-locale: en_US',
                ], $payload);
            }
            if ($status < 200 || $status >= 300 || $resp === null) {
                $this->debugLog('Direct fedex rating failed',
                    'HTTP ' . $status . ' '
                    . (string)($resp['errors'][0]['code'] ?? '') . ' '
                    . (string)($resp['errors'][0]['message'] ?? ''));
                return [];
            }
            return self::parseDirectFedExResponse($resp, $services);
        }
        $url = ($sandbox ? 'https://apis-tem.usps.com'
            : 'https://apis.usps.com') . '/prices/v3/total-rates/search';
        $requestUsps = function (
            array $requestGroup, array $requestServices,
            ?array $container = null, bool $ownPackage = false
        ) use ($dest, $origin, $config, $declared, $signature,
                $url, $token): array {
            $payload = self::directUspsRequest(
                $requestGroup, $dest, $origin, [
                    'account' => $config['account'],
                    'pickup' => $config['pickup'],
                    'negotiated' => $config['negotiated'] === 'True',
                    'declared_value' => $declared,
                    'signature' => $signature,
                    'services' => $requestServices,
                    'flat_rate_container' => $container,
                ]);
            [$status, $resp] = $this->directHttpJson('POST', $url, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ], $payload);
            if ($status < 200 || $status >= 300 || $resp === null) {
                $this->debugLog('Direct usps rating failed',
                    'HTTP ' . $status);
                return [];
            }
            $rates = self::parseDirectUspsResponse($resp,
                $requestServices,
                (string)($container['rate_indicator'] ?? ''),
                $ownPackage
                    ? ['FE', 'FS', 'FA', 'FP', 'FB', 'PL'] : []);
            if ($container !== null && $rates === []) {
                // Older USPS app products may not accept the
                // container fields on a price search; retry
                // with the container dimensions alone and take
                // the Priority price USPS returns for them.
                $payload = self::directUspsRequest(
                    $requestGroup, $dest, $origin, [
                        'account' => $config['account'],
                        'pickup' => $config['pickup'],
                        'negotiated' => $config['negotiated']
                            === 'True',
                        'declared_value' => $declared,
                        'signature' => $signature,
                        'services' => $requestServices,
                    ]);
                [$status, $resp] = $this->directHttpJson(
                    'POST', $url, [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $token,
                    ], $payload);
                if ($status >= 200 && $status < 300
                    && is_array($resp)) {
                    $rates = self::parseDirectUspsResponse(
                        $resp, $requestServices);
                }
            }
            return $rates;
        };
        // Same Priority rule as ShipStation: quote your own
        // package (size and pounds shown) and the flat-rate
        // fit internally, show only the cheaper Priority
        // rate; no fit / unknown dimensions =
        // your-own-package Priority only.
        $priorityPlan = null;
        $normalServices = $services;
        if (in_array('usps_priority_mail', $services, true)) {
            $priorityPlan = $this->uspsPriorityPlan($group);
            $normalServices = array_values(array_diff(
                $services, ['usps_priority_mail']));
        }
        $rates = $normalServices === []
            ? [] : $requestUsps($group, $normalServices);
        if ($priorityPlan === null) {
            return $rates;
        }
        $ownRates = $requestUsps($group,
            ['usps_priority_mail'], null, true);
        $own = null;
        if (isset($ownRates['usps_priority_mail'])) {
            $own = $ownRates['usps_priority_mail'];
            $own['name'] = 'USPS Priority Mail (Your Package)';
            $own['service_code']
                = 'usps_priority_mail_own_package';
            $own['hide_package_size'] = false;
        }
        if (!empty($priorityPlan['unknown'])
            || empty($priorityPlan['containers'])) {
            if ($own !== null) {
                $rates[$own['service_code']] = $own;
            }
            return $rates;
        }
        $containers = $priorityPlan['containers'];
        $total = 0.0;
        foreach ($containers as $i => $container) {
            $package = (array)(($group['packages'] ?? [])[
                $container['_package_index'] ?? $i] ?? []);
            $flatGroup = $group;
            $flatGroup['packages'] = [[
                'weight' => (float)($container['_weight']
                    ?? $package['weight'] ?? 0),
                'length' => $container['outside'][0],
                'width' => $container['outside'][1],
                'height' => $container['outside'][2],
            ]];
            $one = $requestUsps($flatGroup,
                ['usps_priority_mail'], $container);
            if (!isset($one['usps_priority_mail'])) {
                if ($own !== null) {
                    $rates[$own['service_code']] = $own;
                }
                return $rates;
            }
            $total += (float)$one['usps_priority_mail']['cost'];
        }
        $rate = self::uspsPriorityFlatRateRate($containers,
            (array)($group['packages'] ?? []), $total, null);
        $mode = $this->uspsPriorityPackagingMode();
        if ($mode === 'both') {
            if ($own !== null) {
                $rates[$own['service_code']] = $own;
            }
            $rates[$rate['service_code']] = $rate;
        } elseif ($mode === 'flat_rate_fit' || $own === null
            || (float)$rate['cost'] < (float)$own['cost']) {
            $rates[$rate['service_code']] = $rate;
        } else {
            $rates[$own['service_code']] = $own;
        }
        return $rates;
    }

    public static function directUpsServices(): array
    {
        return [
            '03' => ['ups_ground', 'UPS Ground'],
            '12' => ['ups_3_day_select', 'UPS 3 Day Select'],
            '02' => ['ups_2nd_day_air', 'UPS 2nd Day Air'],
            '01' => ['ups_next_day_air', 'UPS Next Day Air'],
            '13' => ['ups_next_day_air_saver', 'UPS Next Day Air Saver'],
            '11' => ['ups_standard', 'UPS Standard'],
            '93' => ['ups_ground_saver', 'UPS Ground Saver'],
        ];
    }

    public static function directUpsRequest(
        array $group, array $dest, array $origin, array $config
    ): array {
        $address = static function (array $addr, bool $residential): array {
            $out = [
                'AddressLine' => array_values(array_filter([
                    (string)($addr['address'] ?? $addr['street'] ?? '')])),
                'City' => (string)($addr['city'] ?? ''),
                'StateProvinceCode' => strtoupper((string)($addr['state'] ?? '')),
                'PostalCode' => (string)($addr['postcode'] ?? ''),
                'CountryCode' => strtoupper((string)($addr['country'] ?? 'US')),
            ];
            if ($residential) {
                $out['ResidentialAddressIndicator'] = 'Y';
            }
            return $out;
        };
        $packages = [];
        foreach (($group['packages'] ?? []) as $package) {
            $pkg = [
                'PackagingType' => ['Code' => '02'],
                'PackageWeight' => [
                    'UnitOfMeasurement' => ['Code' => 'LBS'],
                    'Weight' => (string)max(0.1, (float)($package['weight'] ?? 0)),
                ],
            ];
            if ((float)($package['length'] ?? 0) > 0
                && (float)($package['width'] ?? 0) > 0
                && (float)($package['height'] ?? 0) > 0) {
                $pkg['Dimensions'] = [
                    'UnitOfMeasurement' => ['Code' => 'IN'],
                    'Length' => (string)$package['length'],
                    'Width' => (string)$package['width'],
                    'Height' => (string)$package['height'],
                ];
            }
            $options = [];
            if (($config['declared_value'] ?? null) !== null) {
                $options['DeclaredValue'] = [
                    'CurrencyCode' => 'USD',
                    'MonetaryValue' => (string)$config['declared_value'],
                ];
            }
            $signatureCodes = ['delivery' => '1', 'signature' => '2',
                'adult_signature' => '3'];
            if (isset($signatureCodes[$config['signature'] ?? ''])) {
                $options['DeliveryConfirmation'] = [
                    'DCISType' => $signatureCodes[$config['signature']],
                ];
            }
            if ($options !== []) {
                $pkg['PackageServiceOptions'] = $options;
            }
            $packages[] = $pkg;
        }
        $pickupCodes = ['daily_pickup' => '01', 'customer_counter' => '03',
            'one_time_pickup' => '06', 'on_call_air' => '07',
            'letter_center' => '19', 'air_service_center' => '20'];
        $request = [
            'Request' => ['TransactionReference' => [
                'CustomerContext' => 'zenX Elite Shipper']],
            'Shipment' => [
                'Shipper' => [
                    'Name' => (string)($origin['name'] ?? 'Store'),
                    'ShipperNumber' => (string)($config['account'] ?? ''),
                    'Address' => $address($origin, false),
                ],
                'ShipTo' => [
                    'Name' => (string)($dest['name'] ?? 'Customer'),
                    'Address' => $address($dest, !empty($config['residential'])),
                ],
                'ShipFrom' => [
                    'Name' => (string)($origin['name'] ?? 'Store'),
                    'Address' => $address($origin, false),
                ],
                'Package' => $packages,
            ],
        ];
        $pickup = strtolower(trim((string)($config['pickup'] ?? '')));
        if (isset($pickupCodes[$pickup])) {
            $request['PickupType'] = ['Code' => $pickupCodes[$pickup]];
        }
        if (!empty($config['negotiated'])
            && trim((string)($config['account'] ?? '')) !== '') {
            $request['Shipment']['ShipmentRatingOptions']
                = ['NegotiatedRatesIndicator' => 'Y'];
        }
        return ['RateRequest' => $request];
    }

    public static function parseDirectUpsResponse(
        array $resp, array $services = []
    ): array {
        $map = self::directUpsServices();
        $allow = array_fill_keys(array_map(
            static fn($s) => strtolower((string)$s), $services), true);
        $rates = [];
        $shipments = $resp['RateResponse']['RatedShipment'] ?? [];
        if (isset($shipments['Service'])) {
            $shipments = [$shipments];
        }
        foreach ((array)$shipments as $shipment) {
            $code = (string)($shipment['Service']['Code'] ?? '');
            if (!isset($map[$code])) {
                continue;
            }
            [$zenCode, $name] = $map[$code];
            if ($allow !== [] && !isset($allow[$zenCode])) {
                continue;
            }
            $cost = (float)($shipment['NegotiatedRateCharges']['TotalCharge']
                ['MonetaryValue']
                ?? $shipment['TotalCharges']['MonetaryValue'] ?? 0);
            if ($cost <= 0) {
                continue;
            }
            $days = isset($shipment['GuaranteedDelivery']
                ['BusinessDaysInTransit'])
                ? (int)$shipment['GuaranteedDelivery']['BusinessDaysInTransit']
                : null;
            if (!isset($rates[$zenCode]) || $cost < $rates[$zenCode]['cost']) {
                $rates[$zenCode] = ['name' => $name, 'cost' => round($cost, 2),
                    'days' => $days, 'carrier' => 'ups'];
            }
        }
        return $rates;
    }

    public static function directFedExServices(): array
    {
        return [
            'FEDEX_GROUND' => ['fedex_ground', 'FedEx Ground'],
            'GROUND_HOME_DELIVERY' => ['fedex_home_delivery', 'FedEx Home Delivery'],
            'FEDEX_GROUND_ECONOMY' => ['fedex_ground_economy', 'FedEx Ground Economy'],
            'SMART_POST' => ['fedex_ground_economy', 'FedEx Ground Economy'],
            'FEDEX_2_DAY' => ['fedex_2_day', 'FedEx 2Day'],
            'FEDEX_EXPRESS_SAVER' => ['fedex_express_saver', 'FedEx Express Saver'],
            'STANDARD_OVERNIGHT' => ['fedex_standard_overnight', 'FedEx Standard Overnight'],
            'PRIORITY_OVERNIGHT' => ['fedex_priority_overnight', 'FedEx Priority Overnight'],
        ];
    }

    public static function directFedExRequest(
        array $group, array $dest, array $origin, array $config
    ): array {
        $address = static function (array $addr, bool $residential): array {
            return [
                'streetLines' => array_values(array_filter([
                    (string)($addr['address'] ?? $addr['street'] ?? '')])),
                'city' => (string)($addr['city'] ?? ''),
                'stateOrProvinceCode' => strtoupper((string)($addr['state'] ?? '')),
                'postalCode' => (string)($addr['postcode'] ?? ''),
                'countryCode' => strtoupper((string)($addr['country'] ?? 'US')),
                'residential' => $residential,
            ];
        };
        $signatureTypes = ['delivery' => 'NO_SIGNATURE_REQUIRED',
            'signature' => 'DIRECT', 'adult_signature' => 'ADULT'];
        $items = [];
        foreach (($group['packages'] ?? []) as $package) {
            $item = [
                'groupPackageCount' => 1,
                'weight' => ['units' => 'LB',
                    'value' => max(0.1, (float)($package['weight'] ?? 0))],
            ];
            if ((float)($package['length'] ?? 0) > 0
                && (float)($package['width'] ?? 0) > 0
                && (float)($package['height'] ?? 0) > 0) {
                $item['dimensions'] = [
                    'length' => (int)ceil((float)$package['length']),
                    'width' => (int)ceil((float)$package['width']),
                    'height' => (int)ceil((float)$package['height']),
                    'units' => 'IN',
                ];
            }
            if (($config['declared_value'] ?? null) !== null) {
                $item['declaredValue'] = ['amount' => (float)$config['declared_value'],
                    'currency' => 'USD'];
            }
            if (isset($signatureTypes[$config['signature'] ?? ''])
                && ($config['signature'] ?? '') !== 'delivery') {
                $item['packageSpecialServices'] = [
                    'specialServiceTypes' => ['SIGNATURE_OPTION'],
                    'signatureOptionType' => $signatureTypes[$config['signature']],
                ];
            }
            $items[] = $item;
        }
        $serviceTypes = [];
        $reverse = [];
        foreach (self::directFedExServices() as $type => [$zenCode]) {
            $reverse[$zenCode] = $type;
        }
        foreach (($config['services'] ?? []) as $code) {
            if (isset($reverse[strtolower((string)$code)])) {
                $serviceTypes[] = $reverse[strtolower((string)$code)];
            }
        }
        $pickup = strtoupper(trim((string)($config['pickup'] ?? '')));
        if (!in_array($pickup, ['DROPOFF_AT_FEDEX_LOCATION',
                'USE_SCHEDULED_PICKUP', 'CONTACT_FEDEX_TO_SCHEDULE'], true)) {
            $pickup = 'DROPOFF_AT_FEDEX_LOCATION';
        }
        $shipment = [
            'shipper' => ['address' => $address($origin, false)],
            'recipient' => ['address' => $address(
                $dest, !empty($config['residential']))],
            'pickupType' => $pickup,
            'packagingType' => trim((string)($config['packaging_type'] ?? '')) !== ''
                ? strtoupper(trim((string)$config['packaging_type']))
                : 'YOUR_PACKAGING',
            'rateRequestType' => !empty($config['negotiated'])
                ? ['ACCOUNT', 'LIST'] : ['LIST'],
            'requestedPackageLineItems' => $items,
        ];
        if (count($serviceTypes) === 1) {
            $shipment['serviceType'] = $serviceTypes[0];
        }
        if (!empty($config['saturday'])) {
            $shipment['shipmentSpecialServices'] = [
                'specialServiceTypes' => ['SATURDAY_DELIVERY'],
            ];
        }
        return [
            'accountNumber' => ['value' => (string)($config['account'] ?? '')],
            'rateRequestControlParameters' => [
                'returnTransitTimes' => true,
                'servicesNeededOnRateFailure' => true,
            ],
            'requestedShipment' => $shipment,
        ];
    }

    public static function parseDirectFedExResponse(
        array $resp, array $services = []
    ): array {
        $map = self::directFedExServices();
        $allow = array_fill_keys(array_map(
            static fn($s) => strtolower((string)$s), $services), true);
        $rates = [];
        foreach (($resp['output']['rateReplyDetails'] ?? []) as $detail) {
            $type = strtoupper((string)($detail['serviceType'] ?? ''));
            if (!isset($map[$type])) {
                continue;
            }
            [$zenCode, $name] = $map[$type];
            if ($allow !== [] && !isset($allow[$zenCode])) {
                continue;
            }
            $best = null;
            foreach (($detail['ratedShipmentDetails'] ?? []) as $rated) {
                $cost = (float)($rated['totalNetCharge'] ?? 0);
                if ($cost > 0 && ($best === null || $cost < $best)) {
                    $best = $cost;
                }
            }
            if ($best === null) {
                continue;
            }
            $days = null;
            $transit = (string)($detail['operationalDetail']['transitTime']
                ?? $detail['commit']['transitTime'] ?? '');
            if (preg_match('/(\d+)/', $transit, $m)) {
                $days = (int)$m[1];
            }
            if (!isset($rates[$zenCode]) || $best < $rates[$zenCode]['cost']) {
                // Canonical service name (FedEx returns e.g.
                // "FedEx Ground (R)"); keep titles clean and
                // consistent across carriers.
                $rates[$zenCode] = [
                    'name' => $name,
                    'cost' => round($best, 2), 'days' => $days,
                    'carrier' => 'fedex'];
            }
        }
        return $rates;
    }

    public static function directUspsServices(): array
    {
        return [
            'USPS_GROUND_ADVANTAGE' => ['usps_ground_advantage', 'USPS Ground Advantage'],
            'GROUND_ADVANTAGE' => ['usps_ground_advantage', 'USPS Ground Advantage'],
            'PRIORITY_MAIL' => ['usps_priority_mail', 'USPS Priority Mail'],
            'PRIORITY_MAIL_EXPRESS' => ['usps_priority_mail_express', 'USPS Priority Mail Express'],
            'FIRST_CLASS_PACKAGE_SERVICE' => ['usps_first_class_mail', 'USPS First-Class Mail'],
            'MEDIA_MAIL' => ['usps_media_mail', 'USPS Media Mail'],
        ];
    }

    public static function directUspsRequest(
        array $group, array $dest, array $origin, array $config
    ): array {
        $packages = $group['packages'] ?? [];
        $weight = array_sum(array_column($packages, 'weight'));
        $length = 0.0;
        $width = 0.0;
        $height = 0.0;
        foreach ($packages as $package) {
            $length = max($length, (float)($package['length'] ?? 0));
            $width = max($width, (float)($package['width'] ?? 0));
            $height += (float)($package['height'] ?? 0);
        }
        $mailClasses = [];
        $reverse = [];
        foreach (self::directUspsServices() as $class => [$zenCode]) {
            $reverse[$zenCode] ??= $class;
        }
        foreach (($config['services'] ?? []) as $code) {
            if (isset($reverse[strtolower((string)$code)])) {
                $mailClasses[] = $reverse[strtolower((string)$code)];
            }
        }
        if ($mailClasses === []) {
            $mailClasses = ['USPS_GROUND_ADVANTAGE', 'PRIORITY_MAIL'];
        }
        $extraServices = [];
        if (in_array($config['signature'] ?? '', ['signature'], true)) {
            $extraServices[] = 910; // Signature Confirmation
        } elseif (($config['signature'] ?? '') === 'adult_signature') {
            $extraServices[] = 911; // Adult Signature Required
        }
        if (($config['declared_value'] ?? null) !== null) {
            $extraServices[] = 930; // USPS declared-value extra service
        }
        $request = [
            'originZIPCode' => substr(preg_replace('/[^0-9]/', '',
                (string)($origin['postcode'] ?? '')), 0, 5),
            'destinationZIPCode' => substr(preg_replace('/[^0-9]/', '',
                (string)($dest['postcode'] ?? '')), 0, 5),
            'weight' => max(0.1, round($weight, 2)),
            'length' => max(1.0, round($length, 2)),
            'width' => max(1.0, round($width, 2)),
            'height' => max(1.0, round($height, 2)),
            'mailClasses' => array_values(array_unique($mailClasses)),
            'processingCategory' => 'MACHINABLE',
            'destinationEntryFacilityType' => trim((string)(
                $config['pickup'] ?? '')) !== ''
                ? strtoupper(trim((string)$config['pickup'])) : 'NONE',
            'priceType' => !empty($config['negotiated'])
                ? 'COMMERCIAL' : 'RETAIL',
            'mailingDate' => date('Y-m-d'),
        ];
        if (trim((string)($config['account'] ?? '')) !== '') {
            $request['accountType'] = 'EPS';
            $request['accountNumber'] = (string)$config['account'];
        }
        if ($extraServices !== []) {
            $request['extraServices'] = $extraServices;
        }
        if (!empty($config['flat_rate_container'])
            && is_array($config['flat_rate_container'])) {
            $container = $config['flat_rate_container'];
            $request['packagingType']
                = (string)$container['packaging_type'];
            $request['rateIndicator']
                = (string)$container['rate_indicator'];
        }
        return $request;
    }

    public static function parseDirectUspsResponse(
        array $resp, array $services = [],
        string $rateIndicator = '',
        array $excludeRateIndicators = []
    ): array {
        $map = self::directUspsServices();
        $allow = array_fill_keys(array_map(
            static fn($s) => strtolower((string)$s), $services), true);
        $rates = [];
        $options = $resp['rateOptions'] ?? $resp['prices'] ?? [];
        foreach ((array)$options as $option) {
            // total-rates/search nests each option's rate rows
            // under 'rates' (older shapes used 'prices').
            $prices = $option['rates'] ?? $option['prices'] ?? [$option];
            foreach ((array)$prices as $price) {
                $class = strtoupper((string)($price['mailClass']
                    ?? $option['mailClass'] ?? ''));
                if (!isset($map[$class])) {
                    continue;
                }
                [$zenCode, $name] = $map[$class];
                if ($allow !== [] && !isset($allow[$zenCode])) {
                    continue;
                }
                $rowIndicator = strtoupper((string)(
                    $price['rateIndicator']
                    ?? $option['rateIndicator'] ?? ''));
                if ($rateIndicator !== ''
                    && $rowIndicator
                        !== strtoupper($rateIndicator)) {
                    continue;
                }
                if ($rowIndicator !== ''
                    && in_array($rowIndicator, array_map(
                        static fn($v) => strtoupper((string)$v),
                        $excludeRateIndicators), true)) {
                    // Priority in your own package must never
                    // take a flat-rate container's price.
                    continue;
                }
                $cost = (float)($option['totalBasePrice']
                    ?? $price['totalBasePrice'] ?? $price['price'] ?? 0);
                if ($cost <= 0) {
                    continue;
                }
                if (!isset($rates[$zenCode])
                    || $cost < $rates[$zenCode]['cost']) {
                    // Canonical service name, not the raw USPS
                    // description ("Priority Mail Machinable
                    // Cubic Soft Pack Tier 2" - no USPS prefix,
                    // packing jargon customers do not need).
                    $rates[$zenCode] = [
                        'name' => $name,
                        'cost' => round($cost, 2), 'days' => null,
                        'carrier' => 'usps'];
                }
            }
        }
        return $rates;
    }

    /**
     * Checkout-safe method id. Zen Cart checkout splits the posted
     * "module_method" choice at the first underscore, so neither
     * the module code (zenxeliteshipper) nor any method id may contain
     * an underscore. Only the id handed to checkout is flattened.
     */
    public static function methodId(string $code): string
    {
        $id = strtolower(preg_replace('/[^a-z0-9]+/i', '', $code));
        return $id !== '' ? $id : 'rate';
    }

    private function settings(): array
    {
        return [
            ['STATUS', 'Enable zenX Elite Shipper', 'False',
                'Method/region shipping engine: configure methods (including each method\'s Source city/state/postcode), regions, product selection, rate tables and scheduling in Modules > zenX Elite Shipper. Carrier flags (ups/usps/fedex) rate from the Rate Source below: direct carrier credentials, or ShipStation. A flag with no credentials for the chosen source yields no rate. Leave disabled until methods are configured.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['TAX_CLASS', 'Tax Class', '0', 'Use the following tax class on the shipping fee.',
                'zen_cfg_pull_down_tax_classes('],
            ['TAX_BASIS', 'Tax Basis', 'Shipping', 'On what basis is Shipping Tax calculated.',
                "zen_cfg_select_option(array('Shipping', 'Billing', 'Store'), "],
            ['ZONE', 'Shipping Zone', '0', 'If a zone is selected, only enable this method for that zone.',
                'zen_cfg_pull_down_zone_classes('],
            ['RATE_SOURCE', 'Rate Source', 'direct',
                'Where live rates come from, parcel and freight alike: direct = parcel with your own UPS/FedEx/USPS credentials below and freight with the Direct Freightquote settings below; shipstation = parcel and freight through ShipStation v2 with the ShipStation API key below (carriers and freight provider connected in ShipStation). Methods, regions, rate tables, services and method source city/state/postcode are the same either way. An optional Freight Calculator Class overrides freight for both sources.',
                "zen_cfg_select_option(array('direct', 'shipstation'), "],
            ['RESIDENTIAL_COMMERCIAL_MODE', 'Residential/Commercial Auto Detection', 'company',
                'How parcel rating (UPS/FedEx/USPS, direct and ShipStation alike) and the freight delivery-location default decide residential vs commercial. company (default, legacy behaviour) = company name filled in rates commercial, blank rates residential. company_address (recommended) = commercial only when a company name is entered AND the street address itself classifies commercial through ShipStation/Google/UPS/FedEx/USPS address validation (whichever credentials are entered; results cached by hashed address, no raw address stored), so a made-up company name at a house still rates residential; unknown classification also rates residential. address = address classification alone, company name ignored, unknown rates residential. off = always residential. Estimator quotes with no street address rate residential and make no classification call. A per-carrier Residential setting forced to yes/no still overrides this; leave it on inherit for auto detection. Freight: the customer delivery-location picker still wins, then a region delivery location; otherwise an informed auto decision defaults freight to Residence or Commercial - No Dock (a commercial address does not prove a dock).',
                "zen_cfg_select_option(array('company', 'company_address', 'address', 'off'), "],
            ['CUSTOMER_DELIVERY_PICKER', 'Customer Freight Delivery Picker', 'True',
                'True = shoppers choose Residential / Commercial / Terminal Pickup in the shipping estimator and at checkout when a freight (LTL) rate is quoted, and that choice overrides the freight delivery-location defaults below. The picker is hidden on parcel-only, pickup, local-delivery and free-shipping quotes. Non-terminal choices show short on the freight rate (e.g. Residential curbside liftgate); Terminal Pickup shows in the dropdown and its address in the box above the rates. False = freight uses the region delivery location, else the auto residential/commercial default when a street address is known, else the module delivery location.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHOW_TERMINAL_ADDRESS', 'Show Terminal Pickup Address + Phone', 'True',
                'On Terminal Pickup freight, show the carrier terminal street address and phone only in the delivery-location box under the Available Shipping Methods title (cheapest freight carrier), never in a carrier row, looked up near the customer ZIP through Google Places. Needs the Google Places API Key below; blank key = no lookup and no terminal address.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['GOOGLE_PLACES_API_KEY', 'Google Places / Address Validation API Key (optional)', '',
                'Optional. Used for Terminal Pickup freight (carrier-terminal search near the customer ZIP through Google Places, showing terminal address + phone) and, when Residential/Commercial Auto Detection needs address classification, Google Address Validation business/residential metadata for the delivery address. Leave blank to make no Google call. Keep it private.', ''],
            ['SHIPSTATION_API_KEY', 'ShipStation API Key', '',
                'ShipStation v2 API key (ShipStation > Settings > Account > API Settings > API Version V2), used only when Rate Source is shipstation. Keep it private.', ''],
            ['SHIPSTATION_CARRIER_IDS', 'ShipStation Carrier IDs (optional)', '',
                'Optional comma-separated ShipStation carrier account IDs to rate with. Blank = auto-discover the UPS/FedEx/USPS accounts connected in ShipStation.', ''],
            ['SHIPSTATION_FREIGHT_PROVIDER_ACCOUNT_ID', 'ShipStation Freight Provider Account ID (optional)', '',
                'Freight provider account in ShipStation used for freight flags when Rate Source is shipstation. Blank = auto-discover the first connected freight provider.', ''],
            ['SHIPSTATION_FREIGHT_DELIVERY_LOCATION', 'ShipStation Freight Delivery Location', 'Residence',
                'Default ShipStation freight delivery location; a region calculator can override it.',
                "zen_cfg_select_option(array('Residence', 'Commercial - No Dock', 'Commercial - With Dock', 'Construction Site', 'Terminal Pickup'), "],
            ['SHIPSTATION_FREIGHT_LIFTGATE', 'ShipStation Freight Liftgate Delivery', 'True',
                'Quote ShipStation freight with liftgate delivery by default (never for Commercial - With Dock or Terminal Pickup).',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHIPSTATION_FREIGHT_NOTIFY', 'ShipStation Freight Notify Before Delivery', 'True',
                'Quote ShipStation freight with notify-before-delivery.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHIPSTATION_FREIGHT_DEFAULT_CLASS', 'ShipStation Freight Default Class', '55',
                'Fallback freight class for ShipStation freight when neither the region nor the product provides one.', ''],
            ['SHIPSTATION_FREIGHT_PALLET_TARE_LBS', 'ShipStation Freight Pallet Tare (lb)', '40',
                'Pallet weight added per pallet before ShipStation freight rating.', ''],
            ['SHIPSTATION_FREIGHT_PRICE_MODIFIER', 'ShipStation Freight Price Modifier', '1',
                'Multiplier applied to ShipStation freight carrier rates. 1 = straight carrier rates.', ''],
            ['SHIPSTATION_FREIGHT_HANDLING_FEE', 'ShipStation Freight Handling Fee', '0',
                'Flat amount added to each ShipStation freight rate.', ''],
            ['SHIPSTATION_FREIGHT_RATE_TYPE', 'ShipStation Freight Rate Type', 'cheapest',
                'cheapest = only the lowest ShipStation freight carrier; all = every returned carrier. Region carrier SCACs limit the carriers offered.',
                "zen_cfg_select_option(array('cheapest', 'all'), "],
            ['SHIPSTATION_FREIGHT_ZIP_CITY_LOOKUP', 'ShipStation Freight ZIP City Lookup', 'True',
                'True = when the estimator is used ZIP-only, resolve the destination city/state from the ZIP for freight rating. A typed city/state is never overridden.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['DIRECT_UPS_MODE', 'Direct UPS Mode', 'sandbox',
                'sandbox or production for direct UPS rating.', "zen_cfg_select_option(array('sandbox', 'production'), "],
            ['DIRECT_UPS_CLIENT_ID', 'Direct UPS Client ID', '', 'UPS developer app client ID. Keep it private.', ''],
            ['DIRECT_UPS_CLIENT_SECRET', 'Direct UPS Client Secret', '', 'UPS developer app client secret. Keep it private.', ''],
            ['DIRECT_UPS_ACCOUNT', 'Direct UPS Account Number', '', 'UPS shipper account number for negotiated/account rates.', ''],
            ['DIRECT_UPS_SERVICES', 'Direct UPS Services', '',
                'Pick the UPS services to offer from the dropdown (Ctrl/Cmd-click for several). None selected = module default services; a method/region carrier configuration can narrow this list.',
                "zen_cfg_zenx_elite_services('ups', "],
            ['DIRECT_UPS_PICKUP', 'Direct UPS Pickup Type', '',
                'How UPS collects parcels, sent with direct rate requests.',
                "zen_cfg_zenx_elite_pickup('ups', "],
            ['DIRECT_UPS_RESIDENTIAL', 'Direct UPS Residential', 'inherit',
                'inherit = Residential/Commercial Auto Detection decides (company name and/or address classification); yes/no forces residential/commercial rating for this carrier.',
                'zen_cfg_zenx_elite_residential('],
            ['DIRECT_UPS_NEGOTIATED', 'Direct UPS Negotiated Rates', 'True',
                'Request negotiated/account rates when an account number is set.', "zen_cfg_select_option(array('True', 'False'), "],
            ['DIRECT_UPS_DECLARED_VALUE', 'Direct UPS Declared Value', '',
                'Blank = none. A number = declared value per package; subtotal = package share of the shipment subtotal.', ''],
            ['DIRECT_UPS_SIGNATURE', 'Direct UPS Signature', 'inherit',
                'inherit/none, or delivery/signature/adult_signature to force it.', "zen_cfg_select_option(array('inherit', 'none', 'delivery', 'signature', 'adult_signature'), "],
            ['DIRECT_FEDEX_MODE', 'Direct FedEx Mode', 'sandbox',
                'sandbox or production for direct FedEx rating.', "zen_cfg_select_option(array('sandbox', 'production'), "],
            ['DIRECT_FEDEX_CLIENT_ID', 'Direct FedEx Client ID (API Key)', '', 'FedEx developer project API key. Keep it private.', ''],
            ['DIRECT_FEDEX_CLIENT_SECRET', 'Direct FedEx Client Secret', '', 'FedEx developer project secret key. Keep it private.', ''],
            ['DIRECT_FEDEX_ACCOUNT', 'Direct FedEx Account Number', '', 'FedEx account number for account rates.', ''],
            ['DIRECT_FEDEX_SERVICES', 'Direct FedEx Services', '',
                'Pick the FedEx services to offer from the dropdown (Ctrl/Cmd-click for several). None selected = module default services; a method/region carrier configuration can narrow this list.',
                "zen_cfg_zenx_elite_services('fedex', "],
            ['DIRECT_FEDEX_PICKUP', 'Direct FedEx Pickup Type', '',
                'How FedEx receives parcels, sent with direct rate requests.',
                "zen_cfg_zenx_elite_pickup('fedex', "],
            ['DIRECT_FEDEX_RESIDENTIAL', 'Direct FedEx Residential', 'inherit',
                'inherit = Residential/Commercial Auto Detection decides (company name and/or address classification); yes forces residential (Home Delivery), no forces commercial (Ground).',
                'zen_cfg_zenx_elite_residential('],
            ['DIRECT_FEDEX_NEGOTIATED', 'Direct FedEx Account Rates', 'True',
                'Request account rates (ACCOUNT) as well as list rates; the account rate is used when returned.', "zen_cfg_select_option(array('True', 'False'), "],
            ['DIRECT_FEDEX_DECLARED_VALUE', 'Direct FedEx Declared Value', '',
                'Blank = none. A number = declared value per package; subtotal = package share of the shipment subtotal.', ''],
            ['DIRECT_FEDEX_SIGNATURE', 'Direct FedEx Signature', 'inherit',
                'inherit/none, or delivery/signature/adult_signature to force it.', "zen_cfg_select_option(array('inherit', 'none', 'delivery', 'signature', 'adult_signature'), "],
            ['DIRECT_USPS_MODE', 'Direct USPS Mode', 'sandbox',
                'sandbox or production for direct USPS rating.', "zen_cfg_select_option(array('sandbox', 'production'), "],
            ['DIRECT_USPS_CLIENT_ID', 'Direct USPS Client ID', '', 'USPS developer app client ID. Keep it private.', ''],
            ['DIRECT_USPS_CLIENT_SECRET', 'Direct USPS Client Secret', '', 'USPS developer app client secret. Keep it private.', ''],
            ['DIRECT_USPS_ACCOUNT', 'Direct USPS Account Number', '', 'USPS account number (EPS/meter) when account pricing applies.', ''],
            ['DIRECT_USPS_SERVICES', 'Direct USPS Services', '',
                'Pick the USPS services to offer from the dropdown (Ctrl/Cmd-click for several). None selected = module default services; a method/region carrier configuration can narrow this list.',
                "zen_cfg_zenx_elite_services('usps', "],
            ['DIRECT_USPS_PICKUP', 'Direct USPS Destination Entry', '',
                'Optional USPS destination-entry facility type for direct price requests.',
                "zen_cfg_zenx_elite_pickup('usps', "],
            ['DIRECT_USPS_RESIDENTIAL', 'Direct USPS Residential', 'inherit',
                'USPS prices do not split residential/commercial; inherit follows Residential/Commercial Auto Detection, kept for per-region config symmetry.',
                'zen_cfg_zenx_elite_residential('],
            ['DIRECT_USPS_NEGOTIATED', 'Direct USPS Account Pricing', 'False',
                'Use account pricing (priceType COMMERCIAL/account) when an account number is set.', "zen_cfg_select_option(array('True', 'False'), "],
            ['DIRECT_USPS_DECLARED_VALUE', 'Direct USPS Declared Value', '',
                'Blank = none. A number = declared value per package; subtotal = package share of the shipment subtotal.', ''],
            ['DIRECT_USPS_SIGNATURE', 'Direct USPS Signature', 'inherit',
                'inherit/none, or delivery/signature/adult_signature to force extra services.', "zen_cfg_select_option(array('inherit', 'none', 'delivery', 'signature', 'adult_signature'), "],
            ['USE_BOX_MANAGER', 'Use Box Manager', 'True',
                'True = loose items are packed into the smallest active box defined in Modules > zenX Elite Shipper > Box Manager tab that the actual contents units pack into (any rotation, stacked items pack-tested, not just the largest unit) and whose max weight covers them; the chosen box dimensions are what carriers rate. Products flagged ships-in-own-box always ship alone in their own dimensions. False / no box fits = a stacked bounding box for multi-unit contents, never one unit\'s dimensions for several units.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['USPS_PRIORITY_PACKAGING', 'USPS Priority Mail Packaging', 'your_package',
                'Choose how USPS Priority Mail is packaged. your_package (default) = Priority in your own package only, quoted by weight/dimensions and showing package size and pounds, no flat-rate sorting. flat_rate_fit = sort through every USPS Priority flat-rate envelope and box (smallest first, actual contents pack-tested, the smallest single container that holds everything always wins, and only when no single container fits do contents split across the fewest, then cheapest, containers (mixed containers allowed)); when the contents fit, the flat-rate Priority rate naming the chosen container (e.g. \"USPS Priority Mail - Medium Flat Rate Box (top-loading)\", no package size or weight) is shown and your package does not activate - your package activates only when nothing fits, dimensions are unknown, or the package is own-box/over 70 lb. cheapest = quote both ways internally and show only the cheaper Priority rate (your package wins ties). both = show both Priority rates (your package with size/pounds, and flat-rate container-named) and let the customer choose. With Ground Advantage, your_package/flat_rate_fit/cheapest show two USPS rows; both shows three. Other USPS services are not affected.',
                "zen_cfg_select_option(array('your_package', 'flat_rate_fit', 'cheapest', 'both'), "],
            ['USPS_PRIORITY_ENVELOPE_FLEX_INCHES', 'USPS Priority Envelope Flex Allowance (in)', '0.5',
                'Edited in Modules > zenX Elite Shipper > Box Manager tab (Padding / Flex Allowance), not on this module settings page. Extra thickness (inches) flat-rate envelopes are allowed to bulge when Priority contents are fit-tested: added to the envelope thickness only, footprint unchanged, and the container is still rated at its true size. 0.5 lets a 3 in thick item use the Padded Flat Rate Envelope (2.5 in practical thickness + 0.5 flex). Set 0 for strict inside dimensions. The envelope must still close within its normal folds - this is your packing judgement, not a USPS guarantee.', ''],
            ['USPS_PRIORITY_BOX_FLEX_INCHES', 'USPS Priority Box Flex Allowance (in)', '0.25',
                'Edited in Modules > zenX Elite Shipper > Box Manager tab (Padding / Flex Allowance), not on this module settings page. Extra thickness (inches) flat-rate boxes are allowed to flex when Priority contents are fit-tested: added to the box thickness only (lid bulge), footprint unchanged, and the container is still rated at its true size. Set 0 for strict inside dimensions. The box must still close within its normal folds - this is your packing judgement, not a USPS guarantee.', ''],
            ['HONOUR_FREE_SHIPPING_FLAGS', 'Honour Always/Never Free Shipping Product Flags', 'True',
                'True = the Always Free Shipping / Never Free Shipping checkboxes on the product edit page are honoured: an always-free product ships at $0 on a free-shipping method whatever the cart total or its method assignment, and a never-free product is never covered by a $0 free-shipping rate (it quotes its carrier method instead; pickup/local $0 methods still apply). Eligible items in a mixed cart can still qualify for free shipping on their own. False = flags ignored, method/region tables alone decide.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHOW_PACKAGE_SIZE', 'Show Package Size in Rate Title', 'True',
                'True = each quoted rate title shows the package size it was rated on (Box Manager box or product dimensions, with weight), e.g. "Package: 20x6x6 in, 4.4 lb". A method can also untick Show Package Size on its edit page. A method title placing {package_size} itself controls the position.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHOW_PROCESSING_DAYS', 'Show Processing Days in Rate Title', 'True',
                'True = each quoted rate title shows warehouse processing days and one date: pickup/flat rates show the ready date, e.g. "Processing: 2 days | Ready by Dec 22", while carrier rates with a transit ETA show "Processing: 2 days | ETA: arrive by Dec 24" instead of both dates (business days, weekends skipped). Freight with Clean Freight Titles reads "ETA: arrive by Dec 24 (incl. 2-day processing)" instead. Processing Days is set once per method and applies to pickup, flat and carrier rates alike; 0 hides the processing part. A method can also untick Show Processing Days on its edit page.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHOW_ETA', 'Show ETA (Arrive By) in Rate Title', 'True',
                'True = carrier/freight rate titles show an estimated arrive-by date (processing business days + carrier transit business days, weekends skipped) when the carrier returns a transit estimate, replacing the Ready by date so only one date shows. Freight with Clean Freight Titles reads "ETA: arrive by Dec 24 (incl. 2-day processing)". No transit estimate from the carrier = no arrival date shown, never guessed. A method with Show Processing Days unticked shows no ETA either.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['CLEAN_FREIGHT_TITLES', 'Clean Freight Titles', 'True',
                'True = freight carrier rows read clean like zenX Shipping: "Freight — Tforce Freight Standard | 1 Pallet 48x40x36 | ETA: arrive by Dec 24 (incl. 2-day processing)" - no vendor/method prefix, no weight or carton clutter, terminal address only in the delivery-location box above the rates. False = freight rows use the method title template with package/processing/ETA parts appended.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['MIXED_CART_COMBINATIONS', 'Mixed Cart Combinations', 'curated',
                'How multi-shipment carts (items shipping from different places, e.g. store stock plus a vendor drop-ship) are offered. curated (default) = a short readable list: the cheapest combination for each pickup/shipped pattern (two shipments = at most pickup+pickup, shipped+pickup, pickup+shipped, shipped+shipped), plus the fastest all-shipped combination when it arrives sooner; each option names every shipment and where it ships from ("Shipment 1 — from Our Store … / Shipment 2 — from Vendor …"). all = every viable combination of methods covering the cart (the full cross product, in full). Single-shipment carts always show every service either way.',
                "zen_cfg_select_option(array('curated', 'all'), "],
            ['INDIVIDUAL_RATE_FIELDS', 'Individual Rate Fields', '',
                'Optional products-table rate columns usable as products_table_value[column] in rate tables, comma-separated or column=Label pairs.', ''],
            ['SERVER_TIME_COMPENSATION_HOURS', 'Compensate for Server Time (hours)', '0',
                'Hours added to server time before availability/shipping scheduling is evaluated, so windows follow store time. 0 = no compensation.', ''],
            ['DEBUG_OUTPUT', 'Debugging Output', 'off',
                'off/on/extended: explain method/region/rate decisions on the shipping step and estimator. Never shows credentials. Keep off on a live store.', "zen_cfg_select_option(array('off', 'on', 'extended'), "],
            ['SORT_ORDER', 'Sort Order', '0', 'Sort order of display.', ''],
            ['DIRECT_FREIGHTQUOTE_MODE', 'Direct Freightquote Mode', 'sandbox',
                'sandbox = Freightquote/Navisphere test environment; production = live Freightquote LTL rates.',
                "zen_cfg_select_option(array('sandbox', 'production'), "],
            ['DIRECT_FREIGHTQUOTE_CLIENT_ID', 'Direct Freightquote Client ID', '', 'Navisphere API client ID. Keep it private.', ''],
            ['DIRECT_FREIGHTQUOTE_CLIENT_SECRET', 'Direct Freightquote Client Secret', '', 'Navisphere API client secret. Keep it private.', ''],
            ['DIRECT_FREIGHTQUOTE_CUSTOMER_CODE', 'Direct Freightquote Customer Code', '', 'Navisphere customer code.', ''],
            ['DIRECT_FREIGHTQUOTE_DELIVERY_LOCATION', 'Direct Freightquote Delivery Location', 'Residence',
                'Default freight delivery location; a region calculator can override it.',
                "zen_cfg_select_option(array('Residence', 'Commercial - No Dock', 'Commercial - With Dock', 'Construction Site', 'Terminal Pickup'), "],
            ['DIRECT_FREIGHTQUOTE_LIFTGATE', 'Direct Freightquote Liftgate Delivery', 'False',
                'Quote Freightquote LTL with liftgate delivery by default.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['DIRECT_FREIGHTQUOTE_DEFAULT_CLASS', 'Direct Freightquote Default Class', '70',
                'Fallback freight class when neither the region nor the product provides one.', ''],
            ['DIRECT_FREIGHTQUOTE_PALLET_TARE_LBS', 'Direct Freightquote Pallet Tare (lb)', '40',
                'Pallet weight added per pallet before Freightquote rating.', ''],
            ['DIRECT_FREIGHTQUOTE_PRICE_MODIFIER', 'Direct Freightquote Price Modifier', '1',
                'Multiplier applied to Freightquote carrier rates. 1 = straight carrier rates.', ''],
            ['DIRECT_FREIGHTQUOTE_HANDLING_FEE', 'Direct Freightquote Handling Fee', '0',
                'Flat amount added to each Freightquote rate.', ''],
            ['DIRECT_FREIGHTQUOTE_RATE_TYPE', 'Direct Freightquote Rate Type', 'cheapest',
                'cheapest = only the lowest Freightquote carrier; all = every returned carrier. Region carrier SCACs limit the carriers offered.',
                "zen_cfg_select_option(array('cheapest', 'all'), "],
            ['FREIGHT_CALCULATOR_CLASS', 'Freight Calculator Class (optional override)', '',
                'Optional PHP class overriding freight rating for both rate sources (static quote(array $context): array). Blank = direct Freightquote or ShipStation freight, following Rate Source.',
                ''],
        ];
    }

    public function install(): void
    {
        global $db;
        $this->createZenxTables();
        $this->ensureShippingColumns(); // custom-field/rate columns only
        $sort = 0;
        foreach ($this->settings() as [$suffix, $title, $default, $description, $setFunction]) {
            $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $suffix;
            $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION .
                " WHERE configuration_key = '" . $key . "' LIMIT 1");
            if (!$exists->EOF) {
                // Refresh title/description so renamed settings
                // (e.g. v1.1.4 generic labels) reach existing
                // installs; the merchant's value is never touched.
                $db->Execute("UPDATE " . TABLE_CONFIGURATION .
                    " SET configuration_title = '" . $db->prepare_input($title) . "'," .
                    " configuration_description = '" . $db->prepare_input($description) . "'," .
                    " set_function = '" . $db->prepare_input($setFunction) . "'" .
                    " WHERE configuration_key = '" . $key . "'");
                $sort++;
                continue;
            }
            $useFunction = '';
            if ($suffix === 'TAX_CLASS') {
                $useFunction = 'zen_get_tax_class_title';
            } elseif ($suffix === 'ZONE') {
                $useFunction = 'zen_get_zone_class_title';
            }
            $db->Execute("INSERT IGNORE INTO " . TABLE_CONFIGURATION .
                " (configuration_title, configuration_key, configuration_value, configuration_description," .
                " configuration_group_id, sort_order, use_function, set_function, date_added) VALUES ('" .
                $db->prepare_input($title) . "', '" . $key . "', '" . $db->prepare_input($default) . "', '" .
                $db->prepare_input($description) . "', '6', '" . $sort . "', '" .
                $db->prepare_input($useFunction) . "', '" . $db->prepare_input($setFunction) . "', now())");
            $sort++;
        }
    }

    public function remove(): void
    {
        global $db;
        // Settings (credentials included) go; zenX tables and
        // product shipping columns/data are retained (see README).
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if (!$installed->EOF) {
            $list = array_filter(array_map('trim',
                explode(';', (string)$installed->fields['configuration_value'])));
            $list = array_values(array_diff($list, ['zenxeliteshipper.php']));
            $db->Execute(
                "UPDATE " . TABLE_CONFIGURATION .
                " SET configuration_value = '" . $this->esc(implode(';', $list)) . "'" .
                " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'"
            );
        }
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXELITESHIPPER_%'");
    }

    public function keys(): array
    {
        // Padding/flex allowances keep their configuration keys and
        // stored values, but are deliberately not module-settings
        // fields: Modules > zenX Elite Shipper > Box Manager tab is their only
        // editor. install() still creates the keys when missing.
        $boxManagerOnly = [
            'USPS_PRIORITY_ENVELOPE_FLEX_INCHES' => true,
            'USPS_PRIORITY_BOX_FLEX_INCHES' => true,
        ];
        $keys = [];
        foreach ($this->settings() as $setting) {
            if (isset($boxManagerOnly[$setting[0]])) {
                continue;
            }
            $keys[] = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $setting[0];
        }
        return $keys;
    }

}
