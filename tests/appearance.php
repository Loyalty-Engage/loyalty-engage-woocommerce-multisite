<?php

define('ABSPATH', __DIR__);
function get_current_network_id() { return 1; }
function get_network_option($network, $key, $default) { return $default; }
require_once dirname(__DIR__) . '/includes/class-lewm-network.php';
function wp_strip_all_tags($value) { return strip_tags($value); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function get_option($key, $default) { return $default; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function sanitize_textarea_field($value) { return trim(strip_tags($value)); }
function esc_url_raw($value) { return $value; }
function untrailingslashit($value) { return rtrim($value, '/'); }
function absint($value) { return abs((int) $value); }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function sanitize_email($value) { return trim($value); }
require_once dirname(__DIR__) . '/includes/class-lew-settings.php';
require_once dirname(__DIR__) . '/includes/class-lew-storefront.php';

$settings = LEWM_Settings::sanitize([
    'reward_badge_labels' => "OLIVE-1|<b>Olijfolie</b>\nBOSSEM-1|Overnachting",
    'ui_coins_label' => 'Smaakpunten',
    'ui_points_label' => 'Smaakpunten',
    'ui_current_level' => 'Jouw titel',
    'loyalty_section_order' => 'rewards_first',
    'loyalty_overview_style' => 'cards',
    'reward_uniform_cards_enabled' => 'yes',
    'levels_title' => 'Mijn titel',
    'levels_intro' => '',
    'rewards_title' => 'Onze cadeaus',
    'rewards_intro' => 'Je saldo: {{coins}} coins',
    'loyalty_custom_css' => '#lew-loyalty-page > .lew-section { color: red; }',
]);
if (LEWM_Settings::parse_reward_badges($settings['reward_badge_labels']) !== ['OLIVE-1' => 'Olijfolie', 'BOSSEM-1' => 'Overnachting']) {
    throw new RuntimeException('Per-reward badge settings must survive sanitization and strip markup.');
}
if (LEWM_Settings::parse_reward_badges("\nINVALID\n|Empty SKU\nA|\n A | First \n A | Last\n123|Numeric SKU") !== ['A' => 'Last', 123 => 'Numeric SKU']) {
    throw new RuntimeException('Badge rules must ignore empty entries and consistently resolve duplicate SKUs.');
}
foreach (['ui_coins_label' => 'Smaakpunten', 'ui_points_label' => 'Smaakpunten', 'ui_current_level' => 'Jouw titel', 'loyalty_section_order' => 'rewards_first', 'loyalty_overview_style' => 'cards', 'reward_uniform_cards_enabled' => 'yes'] as $key => $value) {
    if ($settings[$key] !== $value) { throw new RuntimeException('Custom page setting not preserved: ' . $key); }
}
$invalid = LEWM_Settings::sanitize(['loyalty_section_order' => 'injected', 'loyalty_overview_style' => 'injected', 'ui_coins_label' => '<script>Smaakpunten</script>']);
if ($invalid['loyalty_section_order'] !== 'levels_first' || $invalid['loyalty_overview_style'] !== 'list' || str_contains($invalid['ui_coins_label'], '<')) {
    throw new RuntimeException('Page settings must sanitize labels and validate layout choices.');
}
if (count(LEWM_Settings::section_orders()) !== 6 || count(array_unique(array_map('serialize', LEWM_Settings::section_orders()))) !== 6) {
    throw new RuntimeException('All six unique permutations must be available.');
}
foreach (LEWM_Settings::section_orders() as $key => $order) {
    $saved_order = LEWM_Settings::sanitize(['loyalty_section_order' => $key, 'loyalty_reward_layout' => 'banners']);
    if ($saved_order['loyalty_section_order'] !== $key || $saved_order['loyalty_reward_layout'] !== 'banners') {
        throw new RuntimeException('Layout choices must survive saving: ' . $key);
    }
}
foreach (['levels_title' => 'Mijn titel', 'levels_intro' => '', 'rewards_title' => 'Onze cadeaus', 'rewards_intro' => 'Je saldo: {{coins}} coins'] as $key => $expected) {
    if ($settings[$key] !== $expected) {
        throw new RuntimeException('Appearance setting did not survive sanitization: ' . $key);
    }
}
if (!str_contains($settings['loyalty_custom_css'], '> .lew-section')) {
    throw new RuntimeException('CSS child selectors must be preserved.');
}
if (str_contains(LEWM_Settings::sanitize_custom_css('</style><script>alert(1)</script>'), '<')) {
    throw new RuntimeException('CSS must not allow closing the style element.');
}
if (LEWM_Storefront::render_section_heading('', '') !== '') {
    throw new RuntimeException('Empty section text must be hidden.');
}
$html = LEWM_Storefront::render_section_heading('<script>alert(1)</script>', "Line 1\nLine 2");
if (str_contains($html, '<script>') || !str_contains($html, '<br')) {
    throw new RuntimeException('Section text must escape HTML and preserve line breaks.');
}
if (LEWM_Settings::get_settings()['levels_title'] !== 'Jouw titel') {
    throw new RuntimeException('Existing installs must receive default appearance settings.');
}
$current = array_replace(LEWM_Settings::defaults(), ['levels_title' => 'Existing title', 'order_export_enabled' => 'no', 'review_export_enabled' => 'yes']);
$fields = [];
foreach (LEWM_Settings::sections() as $section) { $fields = array_merge($fields, $section['fields']); }
$expected = array_diff(array_keys(LEWM_Settings::defaults()), LEWM_Network::KEYS);
if (array_diff($expected, $fields) || count($fields) !== count(array_unique($fields))) {
    throw new RuntimeException('Every preference must have exactly one central settings section.');
}
$saved = LEWM_Settings::prepare_section('algemeen', ['logger_enabled' => 'yes', 'levels_title' => 'INJECTED', 'client_secret' => 'INJECTED'], $current);
if ($saved['levels_title'] !== 'Existing title' || $saved['order_export_enabled'] !== 'no' || $saved['review_export_enabled'] !== 'yes' || isset($saved['client_secret'])) {
    throw new RuntimeException('Saving one section must preserve other sections and must not change credentials.');
}
if ($saved['module_enabled'] !== 'no' || $saved['logger_enabled'] !== 'yes') {
    throw new RuntimeException('Unchecked section toggles must turn off without affecting unrelated toggles.');
}
try {
    LEWM_Settings::prepare_section('unknown', [], $current);
    throw new RuntimeException('Unknown sections must be rejected.');
} catch (InvalidArgumentException $expected) {}
$saved = LEWM_Settings::prepare_section('voortgang', ['progress_button_url' => '/shops/', 'progress_button_label' => 'Ontdek {{currentTier}}', 'progress_intro' => '<b>Een tekst</b>'], array_replace($current, ['progress_block_enabled' => 'yes']));
if ($saved['progress_block_enabled'] !== 'yes' || $saved['progress_button_url'] !== '/shops/' || $saved['progress_button_label'] !== 'Ontdek {{currentTier}}' || $saved['progress_intro'] !== 'Een tekst' || $saved['levels_title'] !== 'Existing title') {
    throw new RuntimeException('Progress settings must save centrally and preserve other sections.');
}
if (LEWM_Settings::defaults()['progress_block_enabled'] !== 'no') {
    throw new RuntimeException('Existing installs must not gain an unsolicited fourth block.');
}
$saved = LEWM_Settings::prepare_section('voortgang', ['progress_block_enabled' => 'yes', 'progress_percentage_enabled' => 'no', 'progress_remaining_label' => '', 'progress_counter_label' => '{{points}} / {{target}} {{pointsLabel}}', 'progress_notice' => '<b>Geen invloed op je titel</b>'], $current);
if ($saved['progress_percentage_enabled'] !== 'no' || $saved['progress_remaining_label'] !== '' || $saved['progress_notice'] !== 'Geen invloed op je titel' || $saved['progress_counter_label'] !== '{{points}} / {{target}} {{pointsLabel}}') {
    throw new RuntimeException('Refined progress display settings must save without losing templates.');
}
$saved = LEWM_Settings::prepare_section('blokken', ['progress_block_enabled' => 'yes', 'rewards_block_enabled' => 'yes'], $current);
if ($saved['overview_block_enabled'] !== 'no' || $saved['levels_block_enabled'] !== 'no' || $saved['rewards_block_enabled'] !== 'yes' || $saved['progress_block_enabled'] !== 'yes' || $saved['levels_title'] !== 'Existing title' || $saved['review_export_enabled'] !== 'yes') {
    throw new RuntimeException('Each block must toggle independently without resetting unrelated settings.');
}
foreach (['overview_block_enabled', 'levels_block_enabled', 'rewards_block_enabled'] as $key) {
    if (LEWM_Settings::defaults()[$key] !== 'yes') { throw new RuntimeException('Existing page blocks must remain enabled by default.'); }
}
function current_user_can($capability) { return $capability === 'manage_network_options'; }
function network_admin_url($path) { return 'https://network.example/' . $path; }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_textarea($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function checked($value, $expected) { if ($value === $expected) { echo 'checked="checked"'; } }
function wp_nonce_field($action) {}
function submit_button($label) {}
ob_start();
LEWM_Settings::render_page('blokken');
$admin_html = ob_get_clean();
if (substr_count($admin_html, 'type="checkbox"') !== 4) {
    throw new RuntimeException('The block settings page must show all four switches.');
}
foreach (['overview', 'levels', 'rewards', 'progress'] as $block) {
    if (!preg_match('/<input[^>]*id="lewm-' . $block . '_block_enabled"[^>]*>/', $admin_html, $match) || str_contains($match[0], 'checked=') !== ($block !== 'progress')) {
        throw new RuntimeException('Incorrect block checkbox or legacy default: ' . $block);
    }
}
$saved = LEWM_Settings::prepare_section('reward-mails', ['physical_reward_notifications_enabled' => 'yes', 'physical_reward_notification_email' => ' orders@example.test '], $current);
if ($saved['physical_reward_notifications_enabled'] !== 'yes' || $saved['physical_reward_notification_email'] !== 'orders@example.test' || $saved['levels_title'] !== 'Existing title') {
    throw new RuntimeException('Physical notification settings must be central and preserve unrelated settings.');
}
if (LEWM_Settings::notification_email("orders@example.test\r\nBcc: other@example.test") !== '' || LEWM_Settings::defaults()['physical_reward_notifications_enabled'] !== 'no') {
    throw new RuntimeException('Notification email must reject invalid addresses and remain opt-in.');
}
ob_start();
LEWM_Settings::render_page('reward-mails');
$mail_admin = ob_get_clean();
if (!str_contains($mail_admin, 'id="lewm-physical_reward_notifications_enabled"') || !str_contains($mail_admin, 'type="email"')) {
    throw new RuntimeException('Network admins must be able to configure notification delivery.');
}
ob_start();
LEWM_Settings::render_page('teksten');
$text_admin = ob_get_clean();
if (!preg_match('/<textarea[^>]*id="lewm-reward_badge_labels"/', $text_admin)) {
    throw new RuntimeException('Network admins must be able to edit per-reward badge rules.');
}
$saved = LEWM_Settings::prepare_section('teksten', ['reward_badge_labels' => "OLIVE|Olijfolie\nBOSSEM|Overnachting"], $current);
if (LEWM_Settings::parse_reward_badges($saved['reward_badge_labels']) !== ['OLIVE' => 'Olijfolie', 'BOSSEM' => 'Overnachting'] || $saved['order_export_enabled'] !== 'no' || $saved['review_export_enabled'] !== 'yes') {
    throw new RuntimeException('Badge edits must preserve unrelated integration preferences.');
}
echo "Appearance settings and output tests passed.\n";
