<?php
/**
 * zenX Elite Shipper method-usage recording.
 *
 * Records completed-order usage for methods with a usage limit
 * (availability/shipping scheduling). The shipping module
 * stashes usage per quoted method id in the session; this
 * observer writes it on order creation. Several order
 * notifiers are attached; the unique key on
 * zenx_elite_shipping_method_usage makes repeats harmless.
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxMethodUsage extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ORDER_DURING_CREATE_ADDED_ORDER_HEADER',
            'NOTIFY_ORDER_AFTER_ORDER_CREATE',
            'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE',
            'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS',
        ]);
    }

    public function update(&$class, $eventID, $paramsArray = [])
    {
        if (str_contains((string)$eventID, 'ORDER_CREATE')
            || str_contains((string)$eventID, 'ADDED_ORDER_HEADER')) {
            self::recordEliteMethodUsage($paramsArray);
        }
    }

    /**
     * Record advanced-method usage for the just-created order.
     * The shipping module stashes usage per quoted method id in
     * the session; the chosen shipping id identifies the entry.
     * INSERT IGNORE + the (orders_id, method_ref, period_key)
     * unique key make this idempotent across notifiers.
     */
    public static function recordEliteMethodUsage($paramsArray = []): void
    {
        global $db, $order;
        if (!isset($db)) {
            return;
        }
        $ordersId = 0;
        if (is_numeric($paramsArray)) {
            $ordersId = (int)$paramsArray;
        } elseif (is_array($paramsArray)) {
            $ordersId = (int)($paramsArray['order_id']
                ?? $paramsArray['orders_id'] ?? $paramsArray['id'] ?? 0);
        }
        if ($ordersId < 1 && isset($order->info['order_id'])) {
            $ordersId = (int)$order->info['order_id'];
        }
        if ($ordersId < 1 && !empty($_SESSION['order_id'])) {
            $ordersId = (int)$_SESSION['order_id'];
        }
        if ($ordersId < 1) {
            return;
        }
        $usage = $_SESSION['shipping']['_zenx_usage'] ?? null;
        if (!is_array($usage) || $usage === []) {
            $shippingId = (string)($_SESSION['shipping']['id'] ?? '');
            $methodId = str_starts_with($shippingId, 'zenxeliteshipper_')
                ? substr($shippingId, strlen('zenxeliteshipper_')) : $shippingId;
            $usage = $_SESSION['zenx_elite_usage_map'][$methodId] ?? null;
        }
        if (!is_array($usage) || $usage === []) {
            return;
        }
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $table = null;
        foreach (array_unique([$prefix . 'zenx_elite_shipping_method_usage',
                'zenx_elite_shipping_method_usage']) as $candidate) {
            try {
                $row = $db->Execute(
                    "SELECT TABLE_NAME FROM information_schema.TABLES"
                    . " WHERE TABLE_SCHEMA = DATABASE()"
                    . " AND TABLE_NAME = '"
                    . $db->prepare_input($candidate) . "' LIMIT 1");
                if (!$row->EOF) {
                    $table = $candidate;
                    break;
                }
            } catch (Throwable $e) {
            }
        }
        if ($table === null) {
            return;
        }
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
            } elseif (is_string($ship) && strtotime($ship) !== false) {
                $shipSql = "'" . date('Y-m-d H:i:s', strtotime($ship)) . "'";
            }
            try {
                $db->Execute(
                    "INSERT IGNORE INTO " . $table
                    . " (method_ref, period_key, shipping_datetime, orders_id)"
                    . " VALUES (" . $ref . ", '"
                    . $db->prepare_input($period) . "', " . $shipSql
                    . ", " . $ordersId . ")");
            } catch (Throwable $e) {
            }
        }
    }

}
