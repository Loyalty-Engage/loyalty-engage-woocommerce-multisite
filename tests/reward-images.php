<?php

define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-lew-storefront.php';

$url = 'https://images.example/rewards/experience.png';
$reward = LEWM_Storefront::build_matched_product(['title' => 'Experience', 'type' => 'physical', 'imageUrl' => $url], null);
if ($reward['loyalty']['imageUrl'] !== $url || $reward['shopify']['image'] !== $url) {
    throw new RuntimeException('API imageUrl must be passed through without a WooCommerce match.');
}
$reward = LEWM_Storefront::build_matched_product(['title' => 'Voucher', 'imageUrl' => null], null);
if ($reward['loyalty']['imageUrl'] !== '') {
    throw new RuntimeException('No image may be fabricated when the API returns null.');
}
echo "Reward image mapping tests passed.\n";
