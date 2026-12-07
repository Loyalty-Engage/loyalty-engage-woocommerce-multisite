<?php

define('ABSPATH', __DIR__);
$GLOBALS['blog'] = 1;
$GLOBALS['settings'] = ['module_enabled' => 'yes', 'physical_reward_notifications_enabled' => 'yes', 'physical_reward_notification_email' => 'orders@example.test'];
$GLOBALS['options'] = $GLOBALS['mails'] = $GLOBALS['products'] = $GLOBALS['confirmed'] = $GLOBALS['hooks'] = [];
$GLOBALS['can_edit'] = true;
class LEWM_Settings {
    public static function get_settings() { return $GLOBALS['settings']; }
    public static function is_module_enabled() { return self::get_settings()['module_enabled'] === 'yes'; }
    public static function notification_email($value) { return filter_var(trim($value), FILTER_VALIDATE_EMAIL) ? trim($value) : ''; }
}
class LEWM_Logger { public static function info($message, $context = []) {} public static function warning($message, $context = []) {} }
function wc_get_is_paid_statuses() { return ['processing', 'completed']; }
function get_current_blog_id() { return $GLOBALS['blog']; }
function get_home_url($id) { return 'https://shop-' . $id . '.example.test'; }
function wp_json_encode($value) { return json_encode($value); }
function wp_generate_uuid4() { return uniqid('test-', true); }
function option_key($key) { return $GLOBALS['blog'] . ':' . $key; }
function add_option($key, $value, $deprecated = '', $autoload = false) { $key = option_key($key); if (isset($GLOBALS['options'][$key])) return false; $GLOBALS['options'][$key] = $value; return true; }
function get_option($key, $default = false) { return $GLOBALS['options'][option_key($key)] ?? $default; }
function delete_option($key) { unset($GLOBALS['options'][option_key($key)]); }
function wp_cache_delete($key, $group) {}
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function wp_mail($to, $subject, $message, $headers) { $GLOBALS['mails'][] = compact('to', 'subject', 'message', 'headers'); return $to !== ($GLOBALS['fail_email'] ?? ''); }
function wc_get_product($id) { return $GLOBALS['products'][$id] ?? false; }
function wc_get_order($id) { return $GLOBALS['orders'][$GLOBALS['blog']][$id] ?? false; }
function current_user_can($cap, $id) { return $GLOBALS['can_edit']; }
function wp_unslash($value) { return stripslashes($value); }
function woocommerce_wp_text_input($args) { $GLOBALS['field'] = $args; }
function add_action($name, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$name] = compact('callback', 'priority', 'args'); }
function add_filter($name, $callback, $priority = 10, $args = 1) { add_action($name, $callback, $priority, $args); }
class FakeMailDB {
    public $prefix = 'shop_';
    public $options = 'shop_options';
    public function prepare($sql, ...$args) { return compact('sql', 'args'); }
    public function get_col($query) { return $GLOBALS['confirmed'][$GLOBALS['blog']][$query['args'][0]] ?? []; }
    public function query($query) { [$key, $old] = $query['args']; if (get_option($key) !== $old) return 0; delete_option($key); return 1; }
}
$wpdb = new FakeMailDB();
class WC_Product {
    public $id; public $parent; public $meta = []; public $saved = false;
    public function __construct($id, $email = '', $parent = 0) { $this->id = $id; $this->parent = $parent; $this->meta['_lewm_reward_partner_email'] = $email; }
    public function get_id() { return $this->id; }
    public function get_parent_id() { return $this->parent; }
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save() { $this->saved = true; }
}
class WC_Order_Item_Product {
    public $id; public $name; public $product; public $meta; public $quantity = 1;
    public function __construct($id, $name, $sku, $product, $loyalty = true) { $this->id = $id; $this->name = $name; $this->product = $product; $this->meta = ['_lew_loyalty_reward' => $loyalty ? 'yes' : '', '_lew_loyalty_sku' => $sku]; }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_product() { return $this->product; }
    public function get_quantity() { return $this->quantity; }
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public function meta_exists($key) { return array_key_exists($key, $this->meta); }
    public function add_meta_data($key, $value, $unique) { $this->meta[$key] = $value; }
}
class WC_Order {
    public $id; public $items; public $status = 'processing'; public $meta = []; public $notes = [];
    public function __construct($id, $items) { $this->id = $id; $this->items = $items; $GLOBALS['orders'][$GLOBALS['blog']][$id] = $this; }
    public function get_id() { return $this->id; }
    public function get_order_number() { return $this->id; }
    public function get_items() { return $this->items; }
    public function has_status($statuses) { return in_array($this->status, $statuses, true); }
    public function read_meta_data($force) {}
    public function get_meta($key, $single) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save_meta_data() {}
    public function add_order_note($note) { $this->notes[] = $note; }
    public function get_billing_first_name() { return 'Test'; }
    public function get_billing_last_name() { return 'Klant'; }
    public function get_billing_email() { return 'customer@example.test'; }
    public function get_address($type) { return $type === 'shipping' ? ['address_1' => 'Teststraat 1', 'city' => 'Teststad'] : []; }
}
require_once dirname(__DIR__) . '/includes/class-lewm-physical-notifications.php';
function check_mail($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$a = $GLOBALS['products'][1] = new WC_Product(1, 'partner-a@example.test');
$b = $GLOBALS['products'][2] = new WC_Product(2, 'partner-b@example.test');
$items = [new WC_Order_Item_Product(11, 'Cadeau A', 'A', $a), new WC_Order_Item_Product(12, 'Cadeau B', 'B', $b), new WC_Order_Item_Product(13, 'Regulier geheim product', 'REGULAR', $a, false), new WC_Order_Item_Product(14, 'Onbevestigde beloning', 'PENDING', $a)];
$order = new WC_Order(100, $items);
$GLOBALS['confirmed'][1][100] = ['A', 'B', 'REGULAR'];
LEWM_Physical_Notifications::send_confirmed_order($order);
check_mail(count($GLOBALS['mails']) === 3, 'Expected one default mail and one mail per partner.');
foreach ($GLOBALS['mails'] as $mail) {
    check_mail(!str_contains($mail['message'], 'Regulier geheim product') && !str_contains($mail['message'], 'Onbevestigde beloning'), 'Only confirmed loyalty products may be shared.');
    if ($mail['to'] === 'orders@example.test') check_mail(str_contains($mail['message'], 'Cadeau A') && str_contains($mail['message'], 'Cadeau B'), 'Default recipient must receive both rewards.');
    if ($mail['to'] === 'partner-a@example.test') check_mail(str_contains($mail['message'], 'Cadeau A') && !str_contains($mail['message'], 'Cadeau B'), 'Partner A must not see partner B products.');
    if ($mail['to'] === 'partner-b@example.test') check_mail(str_contains($mail['message'], 'Cadeau B') && !str_contains($mail['message'], 'Cadeau A'), 'Partner B must not see partner A products.');
}
$order->status = 'completed';
LEWM_Physical_Notifications::send_confirmed_order($order);
check_mail(count($GLOBALS['mails']) === 3, 'Later statuses must not duplicate accepted messages.');
check_mail(get_option('lewm_reward_mail_lock_100') === false, 'The delivery lock must be released.');
foreach (['pending', 'failed', 'cancelled', 'refunded', 'on-hold'] as $status) {
    $fresh = new WC_Order(100, $items); $fresh->status = $status;
    LEWM_Physical_Notifications::send_confirmed_order($fresh);
}
check_mail(count($GLOBALS['mails']) === 3, 'Unpaid or cancelled orders must not send.');
$GLOBALS['settings']['physical_reward_notifications_enabled'] = 'no';
LEWM_Physical_Notifications::send_confirmed_order(new WC_Order(100, $items));
$GLOBALS['settings']['physical_reward_notifications_enabled'] = 'yes';
$GLOBALS['settings']['physical_reward_notification_email'] = '';
LEWM_Physical_Notifications::send_confirmed_order(new WC_Order(100, $items));
check_mail(count($GLOBALS['mails']) === 3, 'Disabled settings or missing default recipient must suppress all extra mail.');
$GLOBALS['settings']['physical_reward_notification_email'] = 'orders@example.test';
$retry = new WC_Order(100, $items);
$GLOBALS['fail_email'] = 'partner-a@example.test';
LEWM_Physical_Notifications::send_confirmed_order($retry);
$before = count($GLOBALS['mails']);
$GLOBALS['fail_email'] = '';
LEWM_Physical_Notifications::send_confirmed_order($retry);
check_mail(count($GLOBALS['mails']) === $before + 1 && end($GLOBALS['mails'])['to'] === 'partner-a@example.test', 'Only failed recipients must be retried.');
check_mail(count($retry->notes) === 1, 'Mail failures must leave an actionable order note.');
$GLOBALS['settings']['physical_reward_notification_email'] = 'PARTNER-A@example.test';
$dedup = new WC_Order(100, [$items[0]]); $before = count($GLOBALS['mails']);
LEWM_Physical_Notifications::send_confirmed_order($dedup);
check_mail(count($GLOBALS['mails']) === $before + 1, 'Identical default/partner recipients must be merged.');
$GLOBALS['settings']['physical_reward_notification_email'] = 'orders@example.test';
$snapshot = new WC_Order_Item_Product(20, 'Snapshot cadeau', 'A', $a);
LEWM_Physical_Notifications::snapshot_partner($snapshot, 'key', ['lew_loyalty_reward' => true], $order);
$a->meta[LEWM_Physical_Notifications::PARTNER_META] = 'new-partner@example.test';
$before = count($GLOBALS['mails']);
LEWM_Physical_Notifications::send_confirmed_order(new WC_Order(100, [$snapshot]));
check_mail(array_column(array_slice($GLOBALS['mails'], $before), 'to') === ['orders@example.test', 'partner-a@example.test'], 'Existing orders must retain their checkout partner snapshot.');
$variation = $GLOBALS['products'][3] = new WC_Product(3, '', 1);
check_mail(LEWM_Physical_Notifications::partner_for_product($variation) === 'new-partner@example.test', 'Variations must inherit the parent partner.');
$variation->meta[LEWM_Physical_Notifications::PARTNER_META] = 'variation@example.test';
check_mail(LEWM_Physical_Notifications::partner_for_product($variation) === 'variation@example.test', 'Variation overrides must take precedence.');
$_POST = [LEWM_Physical_Notifications::PARTNER_META => 'saved@example.test', '_lewm_reward_partner_email_variations' => [0 => 'variant-saved@example.test']];
LEWM_Physical_Notifications::save_product($a);
LEWM_Physical_Notifications::save_variation(3, 0);
check_mail($a->get_meta(LEWM_Physical_Notifications::PARTNER_META) === 'saved@example.test' && $variation->get_meta(LEWM_Physical_Notifications::PARTNER_META) === 'variant-saved@example.test', 'Product and variation fields must not overwrite each other.');
$GLOBALS['can_edit'] = false;
$_POST[LEWM_Physical_Notifications::PARTNER_META] = 'forbidden@example.test';
LEWM_Physical_Notifications::save_product($a);
check_mail($a->get_meta(LEWM_Physical_Notifications::PARTNER_META) === 'saved@example.test', 'Product edits must check permissions.');
add_option('lewm_reward_mail_lock_100', wp_json_encode(['time' => time(), 'token' => 'busy']), '', false);
$before = count($GLOBALS['mails']);
LEWM_Physical_Notifications::send_confirmed_order(new WC_Order(100, $items));
check_mail(count($GLOBALS['mails']) === $before, 'A concurrent worker must not send duplicate mail.');
delete_option('lewm_reward_mail_lock_100');
add_option('lewm_reward_mail_lock_100', wp_json_encode(['time' => time() - 700, 'token' => 'abandoned']), '', false);
LEWM_Physical_Notifications::send_confirmed_order(new WC_Order(100, [$items[0]]));
check_mail(count($GLOBALS['mails']) === $before + 2, 'Abandoned locks must recover.');
$GLOBALS['blog'] = 2;
$before = count($GLOBALS['mails']);
LEWM_Physical_Notifications::send_confirmed_order(new WC_Order(100, $items));
check_mail(count($GLOBALS['mails']) === $before, 'Confirmation records from another shop must not be used.');
LEWM_Physical_Notifications::boot();
check_mail($GLOBALS['hooks']['woocommerce_order_status_changed']['priority'] === 30, 'Notifications must run after physical confirmation.');
check_mail(isset(LEWM_Physical_Notifications::order_actions([])['lewm_send_reward_notifications']), 'Admins need a retry action for missing mail.');
echo "Physical notification routing, confirmation, deduplication, retry, privacy and product settings tests passed.\n";
