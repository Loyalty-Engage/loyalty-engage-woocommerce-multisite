<?php

define('ABSPATH', __DIR__);
$GLOBALS['badge_settings'] = ['reward_badge_labels' => "OLIVE|Olijfolie\nBOSSEM|Overnachting\nVOUCHER|Cadeaukaart"];
$GLOBALS['personalized'] = false;
function get_current_network_id() { return 1; }
function get_network_option($network, $key, $default) { return $GLOBALS['badge_settings']; }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
class LEWM_Network { public static function connection() { return []; } }
class LEWM_Storefront {
    public static function get_cached_catalog_products() { return [['sku' => 'OLIVE'], ['sku' => 'BOSSEM'], ['sku' => 'VOUCHER'], ['sku' => 'OTHER']]; }
    public static function match_loyalty_product_to_wc_product($product) { return null; }
    public static function build_matched_product($product, $match) { return ['loyalty' => $product, 'storefront' => ['claimable' => false]]; }
    public static function personalize_products($products, $customer) { $GLOBALS['personalized'] = true; return $products; }
}
class WP_REST_Request {
    private $params;
    public function __construct($params) { $this->params = $params; }
    public function get_param($key) { return $this->params[$key] ?? null; }
}
class WP_REST_Response {
    public $data; public $status;
    public function __construct($data, $status = 200) { $this->data = $data; $this->status = $status; }
}
require_once dirname(__DIR__) . '/includes/class-lew-settings.php';
require_once dirname(__DIR__) . '/includes/class-lew-rest-api.php';
$response = LEWM_Rest_API::get_products(new WP_REST_Request(['includeAll' => 1]));
$products = $response->data['matchedProducts'];
foreach (['Olijfolie', 'Overnachting', 'Cadeaukaart'] as $index => $expected) {
    if ($products[$index]['storefront']['badgeLabel'] !== $expected || $products[$index]['storefront']['claimable'] !== false) {
        throw new RuntimeException('A badge must apply without a WC match and without changing claimability.');
    }
}
if (isset($products[3]['storefront']['badgeLabel']) || $GLOBALS['personalized']) {
    throw new RuntimeException('Unconfigured badges must fall back, and includeAll must bypass personalization.');
}
LEWM_Rest_API::get_products(new WP_REST_Request([]));
if (!$GLOBALS['personalized']) { throw new RuntimeException('Existing personalization flow must remain intact.'); }
$GLOBALS['badge_settings']['module_enabled'] = 'no';
if (LEWM_Rest_API::get_products(new WP_REST_Request([]))->status !== 503) {
    throw new RuntimeException('A disabled module must not expose the catalog.');
}
echo "Per-reward badge catalog mapping and fallback tests passed.\n";
