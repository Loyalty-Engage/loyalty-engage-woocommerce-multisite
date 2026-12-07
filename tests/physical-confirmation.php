<?php

define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
$GLOBALS['settings'] = ['module_enabled' => 'yes', 'order_export_enabled' => 'no', 'purchase_export_statuses' => 'processing,completed'];
$GLOBALS['requests'] = $GLOBALS['updates'] = [];
$GLOBALS['purchase_success'] = true;
class LEWM_Settings {
    public static function is_module_enabled() { return $GLOBALS['settings']['module_enabled'] === 'yes'; }
    public static function get_settings() { return $GLOBALS['settings']; }
}
class LEWM_Network { public static function reference($type, $id) { return 'N1-S2-' . $type . '-' . $id; } }
class LEWM_Logger { public static function info($message, $context = []) {} public static function warning($message, $context = []) {} }
class LEWM_Loyalty_Engage_Client { public function request($path, $method, $body) { $GLOBALS['requests'][] = compact('path', 'method', 'body'); return ['success' => $GLOBALS['purchase_success']]; } }
function current_time($type, $gmt) { return '2026-12-07 12:00:00'; }
class ConfirmationDB {
    public $prefix = 'shop2_';
    public function prepare($sql, ...$args) { return compact('sql', 'args'); }
    public function get_results($query, $format) { return [['id' => 1, 'sku' => 'GIFT', 'discount_code' => '']]; }
    public function update($table, $values, $where) { $GLOBALS['updates'][] = compact('table', 'values', 'where'); return 1; }
}
$wpdb = new ConfirmationDB();
class WC_Order {
    public function get_id() { return 100; }
    public function get_billing_email() { return 'customer@example.test'; }
    public function get_items() { return [new class { public function get_meta($key, $single) { return $key === '_lew_loyalty_sku' ? 'GIFT' : ''; } }]; }
}
require_once dirname(__DIR__) . '/includes/class-lew-webhooks.php';
$order = new WC_Order();
LEWM_Webhooks::handle_order_status_change(100, 'pending', 'processing', $order);
if (count($GLOBALS['requests']) !== 1 || $GLOBALS['requests'][0]['body']['orderId'] !== 'N1-S2-ORDER-100' || $GLOBALS['updates'][0]['values']['status'] !== 'purchased') {
    throw new RuntimeException('Physical confirmation must work independently of normal order-event export.');
}
$before = count($GLOBALS['requests']);
LEWM_Webhooks::handle_order_status_change(100, 'pending', 'on-hold', $order);
if (count($GLOBALS['requests']) !== $before) { throw new RuntimeException('Configured confirmation statuses must still apply.'); }
$GLOBALS['purchase_success'] = false;
$before = count($GLOBALS['updates']);
LEWM_Webhooks::handle_order_status_change(100, 'processing', 'completed', $order);
if (count($GLOBALS['updates']) !== $before) { throw new RuntimeException('Failed confirmation must not mark the reward purchased.'); }
$GLOBALS['settings']['module_enabled'] = 'no';
$before = count($GLOBALS['requests']);
LEWM_Webhooks::handle_order_status_change(100, 'pending', 'processing', $order);
if (count($GLOBALS['requests']) !== $before) { throw new RuntimeException('Disabled module must not confirm purchases.'); }
echo "Physical purchase confirmation and order-export independence tests passed.\n";
