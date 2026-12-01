<?php

define('ABSPATH', __DIR__);
class LEWM_Network { public static function meta_key($key) { return 'shared_' . $key; } }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value, $protocols = []) {
    $scheme = parse_url($value, PHP_URL_SCHEME);
    return $scheme && !in_array($scheme, ['http', 'https'], true) ? '' : esc_attr($value);
}
function number_format_i18n($value, $decimals = 0) { return number_format($value, $decimals, '.', ','); }
function get_user_meta($id, $key, $single) {
    if ($id === 0 || str_contains(strtolower($key), 'coin')) {
        throw new RuntimeException('Progress must never read guest balances or coins.');
    }
    return $GLOBALS['progress_meta'][$key] ?? '';
}
require_once dirname(__DIR__) . '/includes/class-lew-settings.php';
require_once dirname(__DIR__) . '/includes/class-lew-storefront.php';

function expect_progress($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
$levels = LEWM_Storefront::parse_loyalty_levels("Levensgenieter|0\nFijnproever|200\nChef|1000");
$data = ['current' => 'Levensgenieter', 'next' => 'Fijnproever', 'points' => 168, 'remaining' => 32];
$progress = LEWM_Storefront::level_progress($data, $levels);
expect_progress($progress['state'] === 'progress' && $progress['target'] === 200 && $progress['remaining'] === 32 && $progress['percentage'] == 84, 'Example must produce 168/200, 32 remaining and 84%.');
$progress = LEWM_Storefront::level_progress(array_replace($data, ['remaining' => 50]), $levels);
expect_progress($progress['target'] === 218 && $progress['remaining'] === 50, 'Contact remaining points must take precedence over local thresholds.');
$progress = LEWM_Storefront::level_progress(array_replace($data, ['next' => '', 'remaining' => 0]), $levels);
expect_progress($progress['next'] === 'Fijnproever' && $progress['target'] === 200, 'A stale remaining=0 must not override configured fallback when next tier is missing.');
$progress = LEWM_Storefront::level_progress(array_replace($data, ['current' => 'Bourgondier', 'next' => '', 'points' => 99999]), $levels);
expect_progress($progress['state'] === 'unknown', 'Unknown current titles must never be treated as highest.');
$progress = LEWM_Storefront::level_progress(['current' => 'Chef', 'next' => '', 'points' => 1000], $levels);
expect_progress($progress['state'] === 'complete', 'Known last configured tier may show completion.');
$progress = LEWM_Storefront::level_progress(['current' => 'Chef', 'next' => 'Master', 'points' => 1000, 'remaining' => 100], $levels);
expect_progress($progress['state'] === 'progress', 'Explicit next tier must override local highest tier.');
foreach ([[], ['points' => ''], ['points' => -5], ['current' => 'Unknown', 'points' => 99], ['current' => 'Chef', 'next' => 'Chef', 'points' => 1000]] as $incomplete) {
    expect_progress(LEWM_Storefront::level_progress($incomplete, $levels)['state'] === 'unknown', 'Invalid or missing data must not fabricate progression.');
}
$progress = LEWM_Storefront::level_progress(array_replace($data, ['points' => 0, 'remaining' => 200]), $levels);
expect_progress($progress['percentage'] == 0, 'Zero points must be supported.');
$progress = LEWM_Storefront::level_progress(array_replace($data, ['remaining' => 0]), $levels);
expect_progress($progress['percentage'] == 100 && $progress['state'] === 'progress', 'Fully earned next tier is not the same as highest tier.');
$progress = LEWM_Storefront::level_progress(array_replace($data, ['points' => 500, 'remaining' => '']), $levels);
expect_progress($progress['percentage'] == 100 && $progress['remaining'] === 0, 'Percentages must stay clamped at 100.');

$GLOBALS['progress_meta'] = [
    'shared_lew_current_tier' => 'Levensgenieter', 'shared_lew_next_tier' => 'Fijnproever',
    'shared_lew_points' => 168, 'shared_lew_points_to_next_tier' => 32,
];
$settings = array_replace(LEWM_Settings::defaults(), [
    'progress_block_enabled' => 'yes', 'ui_points_label' => 'Smaakpunten', 'loyalty_levels' => "Levensgenieter|0\nFijnproever|200",
    'progress_button_url' => '/shops/', 'progress_button_label' => 'Ontdek de wereld van Smaak',
]);
$html = LEWM_Storefront::render_progress_block(1, $settings);
foreach (['id="lew-progress-section"', '168 / 200', '32 Smaakpunten', 'aria-valuenow="84"', '--lew-progress-percent:84%', 'href="/shops/"'] as $expected) {
    expect_progress(str_contains($html, $expected), 'Missing progress output: ' . $expected);
}
expect_progress(LEWM_Storefront::render_progress_block(0, $settings) === '', 'Guests must not get a personal progress block.');
expect_progress(LEWM_Storefront::render_progress_block(1, array_replace($settings, ['progress_block_enabled' => 'no'])) === '', 'The block must be optional.');
foreach (['', 'javascript:alert(1)'] as $bad_link) {
    expect_progress(!str_contains(LEWM_Storefront::render_progress_block(1, array_replace($settings, ['progress_button_url' => $bad_link])), '<a '), 'Missing or unsafe URLs must not produce a button.');
}
$html = LEWM_Storefront::render_progress_block(1, array_replace($settings, ['progress_current_label' => '<script>alert(1)</script>', 'progress_intro' => '<img src=x>']));
expect_progress(!str_contains($html, '<script>') && !str_contains($html, '<img'), 'Custom text must be escaped.');
$refined = array_replace($settings, [
    'progress_current_label' => 'Jouw titel',
    'progress_next_label' => 'Nog {{remaining}} {{pointsLabel}} tot {{nextTier}}',
    'progress_counter_label' => '{{points}} / {{target}} {{pointsLabel}}',
    'progress_percentage_enabled' => 'no',
    'progress_remaining_label' => '',
    'progress_notice' => 'Het inwisselen van {{pointsLabel}} heeft geen invloed op je titel of voortgang.',
]);
$html = LEWM_Storefront::render_progress_block(1, $refined);
foreach (['Jouw titel', 'Nog 32 Smaakpunten tot Fijnproever', '168 / 200 Smaakpunten', 'Het inwisselen van Smaakpunten heeft geen invloed op je titel of voortgang.', 'aria-valuenow="84"'] as $expected) {
    expect_progress(str_contains($html, $expected), 'Missing configurable refined text: ' . $expected);
}
expect_progress(!str_contains($html, 'lew-progress__percentage') && !str_contains($html, 'lew-progress__message'), 'Disabled percentage and empty remaining message must not render.');
$html = LEWM_Storefront::render_progress_block(1, array_replace($refined, ['progress_counter_label' => '', 'progress_notice' => '']));
expect_progress(!str_contains($html, '<strong>') && !str_contains($html, 'lew-progress__notice') && str_contains($html, 'aria-valuetext="168 / 200 Smaakpunten"'), 'Empty optional text must leave the progressbar accessible.');
$html = LEWM_Storefront::render_progress_block(1, array_replace($refined, ['progress_notice' => '<script>alert(1)</script>', 'progress_counter_label' => '<img src=x>']));
expect_progress(!str_contains($html, '<script>') && !str_contains($html, '<img'), 'Notice and counter templates must be escaped.');
echo "Progress calculations, settings, rendering and privacy checks passed.\n";
