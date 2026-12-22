<?php
/**
 * zenX Elite Shipper Box Manager — admin order screen.
 *
 * When Elite Shipper (with Box Manager on) is installed, the
 * admin order page shows a "Box to Ship" row directly under
 * the "Vendors — Order From" row (falling back to just above
 * Payment Method on stores without that row), naming the
 * warehouse box(es) the chosen rate was rated on, with
 * dimensions and weight, for every carrier (UPS/FedEx/USPS/
 * freight/pickup alike).
 *
 * Source order:
 *  1. Packages recorded at checkout in
 *     zenx_elite_shipping_order_packages (exact).
 *  2. Legacy advshipper_order_packages rows, when present.
 *  3. Recalculated from the order's products and the active
 *     Box Manager boxes (orders placed before recording).
 * Contents with no dimensions entered cannot be box-picked;
 * the row says so and names the product, instead of guessing
 * a box by weight alone.
 *
 * No core edits: the row is injected from the admin footer
 * notifier, so it appears only while this module is
 * installed and enabled.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class zcObserverZenxEliteOrderBox extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_ADMIN_FOOTER_END']);
    }

    public function updateNotifyAdminFooterEnd(&$callingClass, $notifier)
    {
        $cmd = (string)($_GET['cmd'] ?? '');
        $page = basename((string)($_SERVER['PHP_SELF'] ?? ''));
        if ($cmd !== 'orders' && $page !== 'orders.php') {
            return;
        }
        $oID = (int)($_GET['oID'] ?? 0);
        if ($oID < 1) {
            return;
        }
        // Only while Box Manager is on.
        $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_USE_BOX_MANAGER';
        if (defined($key)
            && strtolower(trim((string)constant($key))) === 'false') {
            return;
        }
        $lines = $this->boxLines($oID);
        if ($lines === []) {
            return;
        }
        $json = json_encode($lines, JSON_HEX_TAG | JSON_HEX_APOS
            | JSON_HEX_QUOT | JSON_HEX_AMP);
        echo '<script>(function(){var lines=' . $json . ';'
            . 'function rowAfter(label){var tds=document'
            . '.querySelectorAll("td");for(var i=0;i<tds.length;i++)'
            . '{var t=(tds[i].textContent||"").trim();'
            . 'if(t.indexOf(label)===0){var tr=tds[i].closest("tr");'
            . 'if(tr)return tr;}}return null;}'
            . 'var anchor=rowAfter("Vendors");var before=false;'
            . 'if(!anchor){anchor=rowAfter("Payment Method");'
            . 'before=!!anchor;}'
            . 'if(!anchor){anchor=rowAfter("Overall Weight");}'
            . 'if(!anchor||document.getElementById('
            . '"zenxEliteBoxToShip"))return;'
            . 'var tr=document.createElement("tr");'
            . 'tr.id="zenxEliteBoxToShip";'
            . 'var td1=document.createElement("td");'
            . 'td1.className="main";td1.style.verticalAlign="top";'
            . 'var strong=document.createElement("strong");'
            . 'strong.textContent="Box to Ship:";'
            . 'td1.appendChild(strong);'
            . 'var td2=document.createElement("td");'
            . 'td2.className="main";'
            . 'lines.forEach(function(line,i){'
            . 'if(i)td2.appendChild(document.createElement("br"));'
            . 'td2.appendChild(document.createTextNode('
            . '"\\u2022 "+line));});'
            . 'tr.appendChild(td1);tr.appendChild(td2);'
            . 'if(before){anchor.parentNode.insertBefore(tr,anchor);}'
            . 'else{anchor.parentNode.insertBefore(tr,'
            . 'anchor.nextSibling);}'
            . '})();</script>' . "\n";
    }

    /** Display lines for the Box to Ship row. */
    private function boxLines(int $oID): array
    {
        $recorded = $this->recordedPackages($oID);
        if ($recorded !== []) {
            return array_map([$this, 'formatPackage'], $recorded);
        }
        return $this->recalculatedLines($oID);
    }

    private function formatPackage(array $pkg): string
    {
        $name = trim((string)($pkg['box_name'] ?? ''));
        $l = (float)($pkg['length'] ?? 0);
        $w = (float)($pkg['width'] ?? 0);
        $h = (float)($pkg['height'] ?? 0);
        $weight = (float)($pkg['weight'] ?? 0);
        $weightText = $weight > 0
            ? ' - ' . $this->trimNumber($weight) . ' lb' : '';
        if ($l <= 0 || $w <= 0 || $h <= 0) {
            return 'No box picked - dimensions missing'
                . ($weight > 0
                    ? ' (' . $this->trimNumber($weight) . ' lb)' : '')
                . '. Enter length/width/height on the product'
                . ' and Box Manager will pick the box.';
        }
        $dims = $this->trimNumber($l) . 'x' . $this->trimNumber($w)
            . 'x' . $this->trimNumber($h);
        if (!empty($pkg['own_box']) && $name === '') {
            $name = 'Ships in Own Box';
        }
        if ($name === '') {
            return $dims . ' in' . $weightText;
        }
        if (str_contains($name, $dims)) {
            // "Warehouse Box 8x8x8" -> "...8x8x8 in";
            // "Ships in Own Box (48x7x5)" -> "...(48x7x5 in)".
            $name = str_contains($name, '(' . $dims . ')')
                ? str_replace('(' . $dims . ')',
                    '(' . $dims . ' in)', $name)
                : $name . ' in';
            return $name . $weightText;
        }
        return $name . ' (' . $dims . ' in)' . $weightText;
    }

    private function trimNumber(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.');
    }

    /** Existing table name (prefixed or not), or null. */
    private function table(string $base): ?string
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        foreach (array_unique([$prefix . $base, $base]) as $candidate) {
            try {
                $row = $db->Execute(
                    "SELECT TABLE_NAME FROM information_schema.TABLES"
                    . " WHERE TABLE_SCHEMA = DATABASE()"
                    . " AND TABLE_NAME = '"
                    . $db->prepare_input($candidate) . "' LIMIT 1");
                if (!$row->EOF) {
                    return $candidate;
                }
            } catch (Throwable $e) {
            }
        }
        return null;
    }

    /** Packages recorded at checkout (Elite, then legacy). */
    private function recordedPackages(int $oID): array
    {
        global $db;
        foreach (['zenx_elite_shipping_order_packages',
                'advshipper_order_packages'] as $base) {
            $table = $this->table($base);
            if ($table === null) {
                continue;
            }
            $rows = [];
            try {
                $query = $db->Execute(
                    "SELECT box_name, length, width, height, weight"
                    . ($base === 'zenx_elite_shipping_order_packages'
                        ? ", own_box" : ", 0 AS own_box")
                    . " FROM " . $table
                    . " WHERE orders_id = " . $oID
                    . " ORDER BY package_num ASC");
                while (!$query->EOF) {
                    $rows[] = $query->fields;
                    $query->MoveNext();
                }
            } catch (Throwable $e) {
            }
            if ($rows !== []) {
                return $rows;
            }
        }
        return [];
    }

    private function columnExists(string $table, string $column): bool
    {
        global $db;
        try {
            $row = $db->Execute(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . $db->prepare_input($table)
                . "' AND COLUMN_NAME = '"
                . $db->prepare_input($column) . "' LIMIT 1");
            return !$row->EOF;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Fallback for orders placed before package recording:
     * pick the smallest active Box Manager box each unit fits
     * (own-box items ship in their own dimensions), grouped.
     * Units with no dimensions are named, never guessed.
     */
    private function recalculatedLines(int $oID): array
    {
        global $db;
        $boxesTable = $this->table('zenx_elite_shipping_boxes');
        if ($boxesTable === null) {
            return [];
        }
        $boxes = [];
        try {
            $query = $db->Execute(
                "SELECT title, length, width, height, weight"
                . " FROM " . $boxesTable
                . " WHERE status = 1 ORDER BY volume ASC");
            while (!$query->EOF) {
                $boxes[] = $query->fields;
                $query->MoveNext();
            }
        } catch (Throwable $e) {
            return [];
        }
        $hasDims = $this->columnExists(TABLE_PRODUCTS, 'products_length')
            && $this->columnExists(TABLE_PRODUCTS, 'products_width')
            && $this->columnExists(TABLE_PRODUCTS, 'products_height');
        $hasOwnBox = $this->columnExists(
            TABLE_PRODUCTS, 'product_ships_in_own_box');
        $lines = [];
        $grouped = [];
        try {
            $query = $db->Execute(
                "SELECT op.products_quantity AS qty,"
                . " op.products_model AS model,"
                . " op.products_weight AS unit_weight"
                . ($hasDims
                    ? ", p.products_length AS length,"
                    . " p.products_width AS width,"
                    . " p.products_height AS height"
                    : ", 0 AS length, 0 AS width, 0 AS height")
                . ($hasOwnBox
                    ? ", p.product_ships_in_own_box AS own_box"
                    : ", 0 AS own_box")
                . " FROM " . TABLE_ORDERS_PRODUCTS . " op"
                . " LEFT JOIN " . TABLE_PRODUCTS . " p"
                . " ON p.products_id = op.products_id"
                . " WHERE op.orders_id = " . $oID);
            while (!$query->EOF) {
                $row = $query->fields;
                $query->MoveNext();
                $qty = max(1, (int)ceil((float)$row['qty']));
                $weight = (float)$row['unit_weight'];
                $dims = [(float)$row['length'], (float)$row['width'],
                    (float)$row['height']];
                if (min($dims) <= 0) {
                    $model = trim((string)$row['model']);
                    $lines[] = 'No box picked - dimensions missing'
                        . ($model !== '' ? ' for ' . $model : '')
                        . ' (' . $this->trimNumber($weight * $qty)
                        . ' lb). Enter length/width/height on the'
                        . ' product and Box Manager will pick the box.';
                    continue;
                }
                if (!empty($row['own_box'])) {
                    $pkg = ['box_name' => 'Ships in Own Box',
                        'length' => $dims[0], 'width' => $dims[1],
                        'height' => $dims[2], 'weight' => $weight,
                        'own_box' => 1];
                } else {
                    $pkg = null;
                    $need = $dims;
                    sort($need);
                    foreach ($boxes as $box) {
                        if ((float)$box['weight'] > 0
                            && (float)$box['weight'] < $weight) {
                            continue;
                        }
                        $have = [(float)$box['length'],
                            (float)$box['width'],
                            (float)$box['height']];
                        $sorted = $have;
                        sort($sorted);
                        if ($sorted[0] < $need[0]
                            || $sorted[1] < $need[1]
                            || $sorted[2] < $need[2]) {
                            continue;
                        }
                        $pkg = ['box_name' => (string)$box['title'],
                            'length' => $have[0], 'width' => $have[1],
                            'height' => $have[2], 'weight' => $weight,
                            'own_box' => 0];
                        break;
                    }
                    if ($pkg === null) {
                        $pkg = ['box_name' => '',
                            'length' => $dims[0], 'width' => $dims[1],
                            'height' => $dims[2], 'weight' => $weight,
                            'own_box' => 0];
                    }
                }
                $text = $this->formatPackage($pkg);
                $grouped[$text] = ($grouped[$text] ?? 0) + $qty;
            }
        } catch (Throwable $e) {
            return $lines;
        }
        foreach ($grouped as $text => $count) {
            $lines[] = $count > 1 ? $count . ' x ' . $text : $text;
        }
        return $lines;
    }
}
