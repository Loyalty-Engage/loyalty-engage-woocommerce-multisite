<?php

define('ABSPATH', __DIR__);
class LEWM_Settings
{
    public static function section_orders() {
        return [
            'levels_first' => ['overview', 'levels', 'rewards'], 'rewards_first' => ['overview', 'rewards', 'levels'],
            'levels_overview_rewards' => ['levels', 'overview', 'rewards'], 'levels_rewards_overview' => ['levels', 'rewards', 'overview'],
            'rewards_overview_levels' => ['rewards', 'overview', 'levels'], 'rewards_levels_overview' => ['rewards', 'levels', 'overview'],
        ];
    }
    public static $overrides = [];
    public static function page_text_defaults() { return ['ui_coins_label' => 'coins', 'ui_guest_intro' => 'Alle beloningen']; }
    public static function is_module_enabled() { return true; }
    public static function get_settings() {
        return array_replace(self::page_text_defaults(), ['levels_title' => 'Jouw titel', 'levels_intro' => 'Alle titels', 'rewards_title' => 'Beloningen', 'rewards_intro' => 'Saldo {{coins}}'], self::$overrides);
    }
    public static function sanitize_custom_css($css) { return $css; }
}
function wp_get_current_user() { return (object) ['ID' => 0, 'user_email' => '']; }
function is_user_logged_in() { return false; }
function wc_get_page_permalink($page) { return 'https://shop.example/my-account/'; }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
function rest_url($path) { return 'https://shop.example/wp-json/' . $path; }
function wp_enqueue_style($handle) {}
function wp_enqueue_script($handle) {}
function wp_add_inline_script($handle, $script, $position) {}
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function get_user_meta() { throw new RuntimeException('Guests must not read customer balances.'); }
function wp_create_nonce() { throw new RuntimeException('Guest catalog must not depend on an expiring nonce.'); }
require_once dirname(__DIR__) . '/includes/class-lew-storefront.php';

$html = LEWM_Storefront::render_loyalty_page();
foreach (['id="lew-loyalty-page"', 'id="lew-rewards-grid"', 'id="lew-levels"', 'data-customer-id="0"', 'data-login-url="https://shop.example/my-account/"', 'Inloggen of account aanmaken'] as $expected) {
    if (!str_contains($html, $expected)) {
        throw new RuntimeException('Missing guest page element: ' . $expected);
    }
}
if (str_contains($html, 'Saldo ')) {
    throw new RuntimeException('Guests must not see a personal balance introduction.');
}
LEWM_Settings::$overrides = ['loyalty_section_order' => 'rewards_first', 'reward_uniform_cards_enabled' => 'yes', 'ui_guest_intro' => '<script>test</script>'];
LEWM_Settings::$overrides['progress_block_enabled'] = 'yes';
$html = LEWM_Storefront::render_loyalty_page();
if (str_contains($html, 'id="lew-progress-section"')) {
    throw new RuntimeException('Guests must never get the personal fourth block.');
}
if (strpos($html, 'id="lew-rewards-section"') > strpos($html, 'id="lew-levels-section"') || !str_contains($html, 'lew-uniform-cards') || str_contains($html, '<script>')) {
    throw new RuntimeException('Section order, card setting or escaped guest intro failed.');
}
$ids = ['overview' => 'lew-meta-block', 'levels' => 'lew-levels-section', 'rewards' => 'lew-rewards-section'];
foreach (LEWM_Settings::section_orders() as $key => $order) {
    LEWM_Settings::$overrides['loyalty_section_order'] = $key;
    LEWM_Settings::$overrides['loyalty_reward_layout'] = 'banners';
    $html = LEWM_Storefront::render_loyalty_page();
    $positions = array_map(static fn ($section) => strpos($html, 'id="' . $ids[$section] . '"'), $order);
    if (!($positions[0] < $positions[1] && $positions[1] < $positions[2]) || !str_contains($html, 'lew-reward-banners')) {
        throw new RuntimeException('Incorrect rendered section order: ' . $key);
    }
}
for ($mask = 0; $mask < 8; $mask++) {
    foreach (array_keys($ids) as $index => $section) {
        LEWM_Settings::$overrides[$section . '_block_enabled'] = ($mask & (1 << $index)) ? 'yes' : 'no';
    }
    $html = LEWM_Storefront::render_loyalty_page();
    foreach (array_keys($ids) as $index => $section) {
        if (str_contains($html, 'id="' . $ids[$section] . '"') !== (bool) ($mask & (1 << $index))) {
            throw new RuntimeException('Disabled blocks must be absent from HTML, not merely hidden: ' . $section);
        }
    }
}
echo "Guest loyalty page checks passed.\n";
