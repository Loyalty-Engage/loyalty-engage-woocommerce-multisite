<?php

if (!defined('ABSPATH')) {
    exit;
}

class LEWM_Storefront
{
    private const PRODUCT_CACHE_KEY = 'lewm_catalog_products_cache';
    private const PRODUCT_CACHE_TTL = 300;

    public static function boot(): void
    {
        add_action('wp', [LEWM_Network::class, 'refresh_current_customer'], 1);
        add_shortcode('loyalty_engage_page', [self::class, 'render_loyalty_page']);
        add_shortcode('loyalty_engage_order_points', [self::class, 'order_points_shortcode']);
        add_shortcode('loyalty_engage_product_usp', [self::class, 'product_usp_shortcode']);
        add_filter('elementor/widget/render_content', [self::class, 'render_elementor_points_shortcodes'], 20, 2);
        add_action('wp_enqueue_scripts', [self::class, 'register_assets']);
        add_filter('woocommerce_available_variation', [self::class, 'add_variation_loyalty_context'], 20, 3);
        add_action('woocommerce_single_product_summary', [self::class, 'render_product_earning_points'], 11);
        add_action('show_user_profile', [self::class, 'render_admin_loyalty_profile']);
        add_action('edit_user_profile', [self::class, 'render_admin_loyalty_profile']);
        add_action('woocommerce_before_calculate_totals', [self::class, 'apply_zero_price_to_loyalty_items'], 20);
        add_action('woocommerce_before_calculate_totals', [self::class, 'enforce_loyalty_cart_rules'], 30);
        add_action('woocommerce_cart_loaded_from_session', [self::class, 'apply_pending_loyalty_coupon'], 40);
        add_action('woocommerce_add_to_cart', [self::class, 'apply_pending_loyalty_coupon'], 40);
        add_action('woocommerce_checkout_create_order_line_item', [self::class, 'copy_loyalty_item_meta_to_order'], 20, 4);
        add_action('woocommerce_remove_cart_item', [self::class, 'maybe_release_reserved_loyalty_item'], 20, 2);
    }

    public static function register_assets(): void
    {
        wp_register_style('lew-loyalty-page', LEWM_PLUGIN_URL . 'assets/css/loyalty-page.css', [], LEWM_PLUGIN_VERSION);
        wp_register_style('lew-storefront', LEWM_PLUGIN_URL . 'assets/css/storefront.css', [], LEWM_PLUGIN_VERSION);
        wp_register_script('lew-loyalty-page', LEWM_PLUGIN_URL . 'assets/js/loyalty-page.js', [], LEWM_PLUGIN_VERSION, true);
        wp_register_script('lew-storefront-bridge', LEWM_PLUGIN_URL . 'assets/js/storefront-bridge.js', [], LEWM_PLUGIN_VERSION, true);

        if (!LEWM_Settings::is_module_enabled()) {
            return;
        }

        $user = wp_get_current_user();
        $settings = LEWM_Settings::get_settings();
        $frontend_context = self::get_frontend_context();
        if (is_product() && ($settings['pdp_points_enabled'] ?? 'no') === 'yes') {
            wp_enqueue_style('lew-storefront');
        }
        $discount_reward_mode = $settings['discount_reward_mode'] ?? 'woocommerce_coupon';
        $cart_url = esc_url_raw(wc_get_cart_url());

        wp_localize_script('lew-storefront-bridge', 'lewWooCommerce', [
            'restBase' => esc_url_raw(rest_url('loyalty-engage/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'customerId' => $user->exists() ? (int) $user->ID : 0,
            'customerEmail' => $user->exists() ? (string) $user->user_email : '',
            'identifier' => $user->exists() ? (string) $user->user_email : '',
            'loggedIn' => $user->exists(),
            'availableCoins' => $user->exists() ? (int) self::get_customer_loyalty_value($user->ID, 'lew_availableCoins') : 0,
            'points' => $user->exists() ? (int) self::get_customer_loyalty_value($user->ID, 'lew_points') : 0,
            'currentTier' => $user->exists() ? (string) self::get_customer_loyalty_value($user->ID, 'lew_current_tier') : '',
            'nextTier' => $user->exists() ? (string) self::get_customer_loyalty_value($user->ID, 'lew_next_tier') : '',
            'pointsToNextTier' => $user->exists() ? (int) self::get_customer_loyalty_value($user->ID, 'lew_points_to_next_tier') : 0,
            'pageType' => $frontend_context['pageType'],
            'cartValue' => $frontend_context['cartValue'],
            'cartValueBasis' => $frontend_context['cartValueBasis'],
            'currency' => $frontend_context['currency'],
            'product' => $frontend_context['product'],
            'cart' => $frontend_context['cart'],
            'pointsLocale' => str_replace('_', '-', get_locale()),
            'pageText' => array_intersect_key($settings, LEWM_Settings::page_text_defaults()),
            // Existing personalization blocks redirect to cartUrl after a claim.
            // Keep them on the loyalty shop when the voucher is delivered by e-mail.
            'cartUrl' => $discount_reward_mode === 'email_gift_card' ? '#loyalty-shop' : $cart_url,
            'actualCartUrl' => $cart_url,
            'discountRewardMode' => $discount_reward_mode,
            'checkoutUrl' => esc_url_raw(wc_get_checkout_url()),
            'loginUrl' => esc_url_raw(wc_get_page_permalink('myaccount')),
        ]);
        wp_enqueue_script('lew-storefront-bridge');
    }

    public static function get_frontend_context(string $requested_page_type = '', int $product_id = 0): array
    {
        $page_type = $requested_page_type;
        if ($page_type === '') {
            $page_type = is_order_received_page() ? 'thankyou' : (is_product() ? 'product' : (is_cart() ? 'cart' : (is_checkout() ? 'checkout' : 'other')));
        }
        if (!in_array($page_type, ['product', 'cart', 'checkout', 'thankyou', 'other'], true)) {
            $page_type = 'other';
        }

        $context = [
            'pageType' => $page_type,
            'cartValue' => 0.0,
            'cartValueBasis' => '',
            'currency' => get_woocommerce_currency(),
            'product' => null,
            'cart' => null,
        ];

        if ($page_type === 'product') {
            $product_id = $product_id ?: (int) get_queried_object_id();
            $product = $product_id > 0 ? wc_get_product($product_id) : null;
            if ($product instanceof WC_Product) {
                if ($product->is_type('variable')) {
                    $variation_prices = [];
                    foreach ($product->get_children() as $variation_id) {
                        $variation = wc_get_product($variation_id);
                        if (!$variation instanceof WC_Product_Variation || $variation->get_price() === '') {
                            continue;
                        }
                        $variation_prices[] = (float) wc_get_price_excluding_tax($variation);
                    }
                    $minimum_price = $variation_prices ? min($variation_prices) : 0.0;
                    $maximum_price = $variation_prices ? max($variation_prices) : 0.0;
                } else {
                    $minimum_price = (float) wc_get_price_excluding_tax($product);
                    $maximum_price = $minimum_price;
                }

                $context['cartValue'] = self::format_context_amount($minimum_price);
                $context['cartValueBasis'] = 'product_price_excluding_tax';
                $context['product'] = [
                    'id' => $product->get_id(),
                    'sku' => $product->get_sku(),
                    'type' => $product->get_type(),
                    'price' => self::format_context_amount($minimum_price),
                    'minPrice' => self::format_context_amount($minimum_price),
                    'maxPrice' => self::format_context_amount($maximum_price),
                    'variationId' => 0,
                ];
            }
        } elseif ($page_type === 'thankyou' && is_order_received_page()) {
            $order_id = absint(get_query_var('order-received'));
            $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
            $order = $order_id > 0 ? wc_get_order($order_id) : false;
            // Never expose order values solely from a guessable order ID.
            if ($order instanceof WC_Order && $key !== '' && hash_equals($order->get_order_key(), $key) &&
                ((int) $order->get_customer_id() === 0 || (is_user_logged_in() && (int) $order->get_customer_id() === get_current_user_id()))) {
                $total = 0.0;
                foreach ($order->get_items('line_item') as $item) {
                    $total += (float) $item->get_total();
                }
                $context['cartValue'] = self::format_context_amount(max(0, $total));
                $context['cartValueBasis'] = 'discounted_order_items_excluding_tax';
                $context['currency'] = $order->get_currency();
            }
        } elseif (in_array($page_type, ['cart', 'checkout'], true) && function_exists('WC') && WC()->cart instanceof WC_Cart) {
            $context['cartValue'] = self::format_context_amount((float) WC()->cart->get_cart_contents_total());
            $context['cartValueBasis'] = 'discounted_cart_contents_excluding_tax';
            $context['cart'] = [
                'itemCount' => (int) WC()->cart->get_cart_contents_count(),
            ];
        }

        return apply_filters('lew_frontend_context', $context, $page_type, $product_id);
    }

    public static function add_variation_loyalty_context(array $data, WC_Product $product, WC_Product_Variation $variation): array
    {
        $data['lew_award_price'] = self::format_context_amount((float) wc_get_price_excluding_tax($variation));
        return $data;
    }

    private static function format_context_amount(float $amount): float
    {
        return round(max(0, $amount), wc_get_price_decimals());
    }

    public static function render_product_earning_points(): void
    {
        if (!LEWM_Settings::is_module_enabled()) {
            return;
        }

        $settings = LEWM_Settings::get_settings();
        if (($settings['pdp_points_enabled'] ?? 'no') !== 'yes') {
            return;
        }

        global $product;
        if (!$product instanceof WC_Product) {
            return;
        }

        $points = self::get_product_earning_points_range($product, $settings);
        if ($points === null) {
            return;
        }
        $formatted_points = self::format_earning_points_range($points);
        $label = (string) ($settings['pdp_points_label'] ?? 'Met dit product verdien je {{points}} punten.');
        $message = str_replace('{{points}}', $formatted_points, $label);
        echo '<p class="lew-product-earning-points">' . esc_html($message) . '</p>';
    }

    public static function get_product_earning_points_range(WC_Product $product, array $settings): ?array
    {
        $rate = max(0, (float) ($settings['pdp_points_per_currency_unit'] ?? 0));
        if ($rate <= 0) {
            return null;
        }

        if ($product->is_type('variable')) {
            $minimum_price = (float) $product->get_variation_price('min', true);
            $maximum_price = (float) $product->get_variation_price('max', true);
        } else {
            $minimum_price = (float) wc_get_price_to_display($product);
            $maximum_price = $minimum_price;
        }

        $points = [
            'min' => (int) floor($minimum_price * $rate),
            'max' => (int) floor($maximum_price * $rate),
        ];
        $points = apply_filters('lew_product_earning_points_range', $points, $product, $rate);
        $minimum_points = max(0, (int) ($points['min'] ?? 0));
        $maximum_points = max($minimum_points, (int) ($points['max'] ?? $minimum_points));
        if ($maximum_points <= 0) {
            return null;
        }

        return ['min' => $minimum_points, 'max' => $maximum_points];
    }

    private static function format_earning_points_range(array $points): string
    {
        return number_format_i18n($points['min']) . ($points['max'] !== $points['min'] ? ' - ' . number_format_i18n($points['max']) : '');
    }

    public static function order_points_shortcode(): string
    {
        if (!LEWM_Settings::is_module_enabled() || !is_order_received_page()) {
            return '';
        }
        $context = self::get_frontend_context();
        if ($context['cartValueBasis'] !== 'discounted_order_items_excluding_tax') {
            return '';
        }
        $settings = LEWM_Settings::get_settings();
        $rate = max(0, (float) ($settings['pdp_points_per_currency_unit'] ?? 0));
        return $rate > 0 ? number_format_i18n((int) floor($context['cartValue'] * $rate)) : '';
    }

    public static function product_usp_shortcode(): string
    {
        if (!LEWM_Settings::is_module_enabled() || !is_product()) {
            return '';
        }
        $product = wc_get_product((int) get_queried_object_id());
        if (!$product instanceof WC_Product) {
            return '';
        }
        $settings = LEWM_Settings::get_settings();
        $points = self::get_product_earning_points_range($product, $settings);
        if ($points === null) {
            return '';
        }
        $label = (string) ($settings['pdp_usp_label'] ?? 'Ontvang {{points}} Smaakpunten');
        $text = str_replace(['{{points}}', '{X}'], self::format_earning_points_range($points), $label);
        wp_enqueue_script('lew-storefront-bridge');
        return '<span data-lewm-product-usp data-rate="' . esc_attr((string) $settings['pdp_points_per_currency_unit']) . '" data-label="' . esc_attr($label) . '" data-initial-text="' . esc_attr($text) . '" aria-live="polite">' . esc_html($text) . '</span>';
    }

    public static function render_elementor_points_shortcodes(string $content, $widget): string
    {
        // Only expand our text shortcodes; do not execute unrelated widget content.
        if (!str_contains($content, '[loyalty_engage_order_points') && !str_contains($content, '[loyalty_engage_product_usp')) {
            return $content;
        }
        return preg_replace_callback('/' . get_shortcode_regex(['loyalty_engage_order_points', 'loyalty_engage_product_usp']) . '/s', 'do_shortcode_tag', $content);
    }

    public static function render_loyalty_page(): string
    {
        if (!LEWM_Settings::is_module_enabled()) {
            return '<div class="lew-login-prompt"><p>Loyalty Engage is momenteel uitgeschakeld.</p></div>';
        }

        $user = wp_get_current_user();
        $logged_in = is_user_logged_in();
        $login_url = wc_get_page_permalink('myaccount');
        $guest_prompt = '<div class="lew-login-prompt"><p>Ontdek wat je kunt sparen. Log in of maak een account aan om je saldo te bekijken en beloningen in te wisselen.</p><a href="' . esc_url($login_url) . '">Inloggen of account aanmaken</a></div>';
        wp_enqueue_style('lew-loyalty-page');
        $settings = LEWM_Settings::get_settings();
        $custom_css = LEWM_Settings::sanitize_custom_css((string) ($settings['loyalty_custom_css'] ?? ''));
        if ($custom_css !== '') {
            wp_add_inline_style('lew-loyalty-page', $custom_css);
        }
        wp_enqueue_script('lew-loyalty-page');
        wp_add_inline_script('lew-loyalty-page', 'window.lewRestNonce = ' . wp_json_encode($logged_in ? wp_create_nonce('wp_rest') : '') . ';', 'before');
        wp_add_inline_script('lew-loyalty-page', 'window.lewLoyaltyLevels = ' . wp_json_encode(self::parse_loyalty_levels((string) (LEWM_Settings::get_settings()['loyalty_levels'] ?? '')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        wp_add_inline_script('lew-loyalty-page', 'window.lewLoyaltyText = ' . wp_json_encode(array_intersect_key($settings, LEWM_Settings::page_text_defaults()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');

        $intro = $logged_in ? strtr($settings['rewards_intro'], [
            '{{coins}}' => number_format_i18n((float) self::get_customer_loyalty_value($user->ID, 'lew_availableCoins')),
            '{{coinsLabel}}' => $settings['ui_coins_label'],
        ]) : $settings['ui_guest_intro'];
        $sections = [
            'overview' => ($settings['overview_block_enabled'] ?? 'yes') === 'yes' ? '<div id="lew-meta-block">' . ($logged_in ? self::render_loyalty_meta_block($user->ID) : $guest_prompt) . '</div>' : '',
            'levels' => ($settings['levels_block_enabled'] ?? 'yes') === 'yes' ? '<div id="lew-levels-section" class="lew-section" hidden>' . self::render_section_heading($settings['levels_title'], $settings['levels_intro']) . '<div id="lew-levels" class="lew-levels"></div></div>' : '',
            'rewards' => ($settings['rewards_block_enabled'] ?? 'yes') === 'yes' ? '<div id="lew-rewards-section" class="lew-section">' . self::render_section_heading($settings['rewards_title'], $intro) . '<div id="lew-rewards-grid" class="lew-rewards-grid"><p>Rewards laden...</p></div></div>' : '',
        ];
        $orders = LEWM_Settings::section_orders();
        $order = $orders[$settings['loyalty_section_order'] ?? 'levels_first'] ?? $orders['levels_first'];
        $sections_html = implode('', array_map(static fn ($key) => $sections[$key], $order));
        $sections_html .= $logged_in ? self::render_progress_block((int) $user->ID, $settings) : '';

        return sprintf(
            '<div id="lew-loyalty-page" class="%10$s" data-customer-id="%1$d" data-customer-email="%2$s" data-api-base="%3$s" data-coins="%4$s" data-points="%5$s" data-current-tier="%6$s" data-next-tier="%7$s" data-points-to-next-tier="%8$s" data-login-url="%11$s">%9$s<div id="lew-message" class="lew-message" aria-live="polite"></div></div>',
            (int) $user->ID,
            esc_attr($user->user_email),
            esc_url(rest_url('loyalty-engage/v1')),
            esc_attr($logged_in ? (string) self::get_customer_loyalty_value($user->ID, 'lew_availableCoins') : ''),
            esc_attr($logged_in ? (string) self::get_customer_loyalty_value($user->ID, 'lew_points') : ''),
            esc_attr($logged_in ? (string) self::get_customer_loyalty_value($user->ID, 'lew_current_tier') : ''),
            esc_attr($logged_in ? (string) self::get_customer_loyalty_value($user->ID, 'lew_next_tier') : ''),
            esc_attr($logged_in ? (string) self::get_customer_loyalty_value($user->ID, 'lew_points_to_next_tier') : ''),
            $sections_html,
            trim((($settings['reward_uniform_cards_enabled'] ?? 'no') === 'yes' ? 'lew-uniform-cards ' : '') . (($settings['loyalty_reward_layout'] ?? 'grid') === 'banners' ? 'lew-reward-banners' : '')),
            esc_url($login_url)
        );
    }

    public static function render_section_heading(string $title, string $intro): string
    {
        return ($title !== '' ? '<h2>' . esc_html($title) . '</h2>' : '') .
            ($intro !== '' ? '<p class="lew-section__intro">' . nl2br(esc_html($intro)) . '</p>' : '');
    }

    public static function level_progress(array $data, array $levels): array
    {
        $current = trim((string) ($data['current'] ?? ''));
        $next = trim((string) ($data['next'] ?? ''));
        $result = ['state' => 'unknown', 'current' => $current, 'next' => $next, 'points' => 0, 'target' => 0, 'remaining' => 0, 'percentage' => 0];
        if (!is_numeric($data['points'] ?? null) || (float) $data['points'] < 0) {
            return $result;
        }
        $points = max(0, (int) $data['points']);
        $result['points'] = $points;
        $current_index = null;
        foreach ($levels as $index => $level) {
            if ($current !== '' && strtolower($level['name']) === strtolower($current)) {
                $current_index = $index;
                break;
            }
        }
        $explicit_next = $next !== '';
        if (!$explicit_next && $current_index !== null) {
            if (!isset($levels[$current_index + 1])) {
                $result['state'] = 'complete';
                $result['percentage'] = 100;
                return $result;
            }
            $next = $levels[$current_index + 1]['name'];
        }
        if ($next === '' || strtolower($next) === strtolower($current)) {
            return $result;
        }
        $result['next'] = $next;
        $remaining = $data['remaining'] ?? '';
        if ($explicit_next && is_numeric($remaining) && (float) $remaining >= 0) {
            // The contact's remaining points take precedence over configured thresholds.
            $target = $points + (int) $remaining;
        } else {
            $target = 0;
            foreach ($levels as $level) {
                if (strtolower($level['name']) === strtolower($next)) {
                    $target = max(0, (int) $level['requiredPoints']);
                    break;
                }
            }
        }
        if ($target <= 0) {
            return $result;
        }
        $result['state'] = 'progress';
        $result['target'] = $target;
        $result['remaining'] = max(0, $target - $points);
        $result['percentage'] = min(100, max(0, round($points / $target * 100, 1)));
        return $result;
    }

    public static function render_progress_block(int $user_id, array $settings): string
    {
        if ($user_id <= 0 || ($settings['progress_block_enabled'] ?? 'no') !== 'yes') {
            return '';
        }
        $settings = array_merge(LEWM_Settings::progress_defaults(), $settings);
        $progress = self::level_progress([
            'current' => self::get_customer_loyalty_value($user_id, 'lew_current_tier'),
            'next' => self::get_customer_loyalty_value($user_id, 'lew_next_tier'),
            'points' => self::get_customer_loyalty_value($user_id, 'lew_points'),
            'remaining' => self::get_customer_loyalty_value($user_id, 'lew_points_to_next_tier'),
        ], self::parse_loyalty_levels((string) ($settings['loyalty_levels'] ?? '')));
        $variables = [
            '{{currentTier}}' => $progress['current'], '{{nextTier}}' => $progress['next'],
            '{{points}}' => number_format_i18n($progress['points']), '{{target}}' => number_format_i18n($progress['target']),
            '{{remaining}}' => number_format_i18n($progress['remaining']), '{{percentage}}' => number_format_i18n($progress['percentage'], 1),
            '{{pointsLabel}}' => (string) ($settings['ui_points_label'] ?? 'punten'),
        ];
        $text = static fn ($key) => esc_html(strtr((string) $settings[$key], $variables));
        $html = '<section id="lew-progress-section" class="lew-section lew-progress is-' . esc_attr($progress['state']) . '">';
        $html .= '<div class="lew-progress__header"><span class="lew-progress__icon" aria-hidden="true"><svg viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 27C5 29 5 10 18 12C21 2 41 2 45 12C59 9 61 29 45 27V36H20Z"/><path d="M21 36V45C21 61 44 61 44 45V36M27 48Q32 54 38 48"/><circle cx="27" cy="42" r="1"/><circle cx="38" cy="42" r="1"/></svg></span><div><p class="lew-progress__eyebrow">' . $text('progress_current_label') . '</p>';
        if ($progress['current'] !== '') {
            $html .= '<h2 class="lew-progress__title">' . esc_html($progress['current']) . '</h2>';
        }
        $html .= '</div></div>';
        if ($progress['state'] === 'progress') {
            $summary = $variables['{{points}}'] . ' / ' . $variables['{{target}}'];
            $html .= '<div class="lew-progress__summary"><span>' . $text('progress_next_label') . '</span>' . ($settings['progress_counter_label'] !== '' ? '<strong>' . $text('progress_counter_label') . '</strong>' : '') . '</div>';
            $html .= '<div class="lew-progress__track" role="progressbar" aria-label="' . $text('progress_next_label') . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr((string) $progress['percentage']) . '" aria-valuetext="' . esc_attr($summary . ' ' . $variables['{{pointsLabel}}']) . '"><span class="lew-progress__fill" style="--lew-progress-percent:' . esc_attr((string) $progress['percentage']) . '%"></span></div>';
            if ($settings['progress_percentage_enabled'] === 'yes') {
                $html .= '<p class="lew-progress__percentage">' . esc_html($variables['{{percentage}}']) . '%</p>';
            }
            if ($settings['progress_remaining_label'] !== '') {
                $html .= '<p class="lew-progress__message">' . $text('progress_remaining_label') . '</p>';
            }
        } else {
            $html .= '<p class="lew-progress__message">' . $text($progress['state'] === 'complete' ? 'progress_complete_label' : 'progress_unknown_label') . '</p>';
        }
        if ($settings['progress_intro'] !== '') {
            $html .= '<p class="lew-progress__intro">' . nl2br($text('progress_intro')) . '</p>';
        }
        if ($settings['progress_notice'] !== '') {
            $html .= '<p class="lew-progress__notice">' . nl2br($text('progress_notice')) . '</p>';
        }
        $url = esc_url((string) $settings['progress_button_url'], ['http', 'https']);
        if ($url !== '' && $settings['progress_button_label'] !== '') {
            $html .= '<a class="lew-progress__button" href="' . $url . '"><span>' . $text('progress_button_label') . '</span><span aria-hidden="true">&#8594;</span></a>';
        }
        return $html . '</section>';
    }

    public static function parse_loyalty_levels(string $input): array
    {
        $levels = [];
        $seen = [];
        foreach (preg_split('/\r\n|\r|\n/', $input) as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if (count($parts) !== 2 || $parts[0] === '' || !ctype_digit($parts[1])) {
                continue;
            }
            $key = strtolower($parts[0]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $levels[] = ['name' => $parts[0], 'requiredPoints' => (int) $parts[1]];
        }
        return $levels;
    }

    public static function resolve_customer(string $customer_ref): ?WP_User
    {
        $customer_ref = trim($customer_ref);
        if ($customer_ref === '') {
            return null;
        }

        if (is_email($customer_ref)) {
            $user = get_user_by('email', $customer_ref);
            return $user instanceof WP_User ? $user : null;
        }

        $user = get_user_by('id', (int) $customer_ref);
        return $user instanceof WP_User ? $user : null;
    }

    public static function match_loyalty_product_to_wc_product(array $loyalty_product): ?array
    {
        $sku = trim((string) ($loyalty_product['sku'] ?? ''));
        $title = trim((string) ($loyalty_product['title'] ?? ''));
        $variant_id = self::normalize_numeric_id($loyalty_product['variantId'] ?? $loyalty_product['sku'] ?? '');

        $product_id = $sku !== '' ? wc_get_product_id_by_sku($sku) : 0;
        if (!$product_id && $variant_id) {
            $product_id = $variant_id;
        }
        if (!$product_id && $sku !== '') {
            $product_id = self::find_product_id_by_barcode_or_meta($sku);
        }
        if (!$product_id && $title !== '') {
            $products = wc_get_products([
                'limit' => 1,
                'status' => 'publish',
                'name' => $title,
            ]);
            $product_id = !empty($products[0]) ? $products[0]->get_id() : 0;
        }

        if (!$product_id) {
            return null;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return null;
        }

        return self::format_wc_product_match($product, $sku);
    }

    public static function build_matched_product(array $loyalty_product, ?array $wc_match): array
    {
        $loyalty = [
            'title' => $loyalty_product['title'] ?? '',
            'coinPrice' => $loyalty_product['coinPrice'] ?? 0,
            'description' => $loyalty_product['shortDescription'] ?? '',
            'sku' => $loyalty_product['sku'] ?? '',
            'requiredTier' => $loyalty_product['requiredLoyaltyTierName'] ?? '',
            'requiredPoints' => $loyalty_product['requiredLoyaltyTierPoints'] ?? 0,
            'imageUrl' => $loyalty_product['imageUrl'] ?? '',
            'product_type' => $loyalty_product['type'] ?? '',
            'discountPercentage' => $loyalty_product['discountPercentage'] ?? null,
            'discountAmount' => $loyalty_product['discountAmount'] ?? null,
        ];

        return [
            'loyalty' => $loyalty,
            'shopify' => $wc_match ?: [
                'id' => null,
                'title' => $loyalty['title'],
                'variantId' => null,
                'sku' => $loyalty['sku'],
                'barcode' => '',
                'image' => $loyalty['imageUrl'],
                'tags' => [],
                'variants' => [],
                'hasMultipleVariants' => false,
            ],
            'personalization' => [
                'matchedTags' => [],
                'matchCount' => 0,
                'isMatch' => false,
            ],
            'storefront' => [
                'woocommerceMatched' => $wc_match !== null,
                'claimable' => ($loyalty['product_type'] ?? '') === 'discount_code' || $wc_match !== null,
            ],
        ];
    }

    public static function personalize_products(array $products, string $customer_ref): array
    {
        $settings = LEWM_Settings::get_settings();
        if ($settings['loyalty_shop_personalization_enabled'] !== 'yes') {
            return $products;
        }

        $selected_tags = array_values(array_filter(array_map('sanitize_title', array_map('trim', explode(',', (string) $settings['loyalty_shop_personalization_tags'])))));
        if (!$selected_tags) {
            return $products;
        }

        $customer = self::resolve_customer($customer_ref);
        if (!$customer) {
            return $products;
        }

        $customer_tags = get_user_meta($customer->ID, 'lewm_shop_' . get_current_blog_id() . '_purchase_tags', true);
        $customer_tags = is_array($customer_tags) ? array_values(array_unique(array_map('sanitize_title', $customer_tags))) : [];
        if (!$customer_tags) {
            return $products;
        }

        $ranked = [];
        foreach ($products as $index => $product) {
            $product_tags = isset($product['shopify']['tags']) && is_array($product['shopify']['tags']) ? $product['shopify']['tags'] : [];
            $product_tags = array_values(array_intersect(array_map('sanitize_title', $product_tags), $selected_tags));
            $matched_tags = array_values(array_intersect($product_tags, $customer_tags));

            $product['personalization'] = [
                'matchedTags' => $matched_tags,
                'matchCount' => count($matched_tags),
                'isMatch' => count($matched_tags) > 0,
            ];

            $ranked[] = [
                'index' => $index,
                'product' => $product,
            ];
        }

        $has_match = false;
        foreach ($ranked as $entry) {
            if (!empty($entry['product']['personalization']['isMatch'])) {
                $has_match = true;
                break;
            }
        }

        if (!$has_match) {
            return $products;
        }

        usort($ranked, static function (array $left, array $right): int {
            $diff = $right['product']['personalization']['matchCount'] - $left['product']['personalization']['matchCount'];
            if ($diff !== 0) {
                return $diff;
            }

            return $left['index'] - $right['index'];
        });

        if ($settings['loyalty_shop_display_mode'] === 'only_matching') {
            $ranked = array_values(array_filter($ranked, static function (array $entry): bool {
                return !empty($entry['product']['personalization']['isMatch']);
            }));
        }

        return array_values(array_map(static function (array $entry): array {
            return $entry['product'];
        }, $ranked));
    }

    public static function get_cached_catalog_products(): array
    {
        $cached = get_transient(self::PRODUCT_CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $client = new LEWM_Loyalty_Engage_Client();
        $response = $client->request('/loyalty/shop/available_products', 'GET');
        $body = is_array($response['body']) ? $response['body'] : [];
        if (isset($body['allProducts']) && is_array($body['allProducts'])) {
            $products = $body['allProducts'];
        } elseif (isset($body['products']) && is_array($body['products'])) {
            $products = $body['products'];
        } else {
            // The legacy global catalog endpoint names this field availableProducts,
            // although no contact-specific availability filter is applied.
            $products = isset($body['availableProducts']) && is_array($body['availableProducts']) ? $body['availableProducts'] : [];
        }

        set_transient(self::PRODUCT_CACHE_KEY, $products, self::PRODUCT_CACHE_TTL);
        return $products;
    }

    public static function get_cached_available_products(): array
    {
        return self::get_cached_catalog_products();
    }

    public static function find_reward_by_sku(string $sku): ?array
    {
        foreach (self::get_cached_catalog_products() as $reward) {
            if (!is_array($reward)) {
                continue;
            }

            if (strcasecmp((string) ($reward['sku'] ?? ''), $sku) === 0) {
                return $reward;
            }
        }

        return null;
    }

    public static function apply_pending_loyalty_coupon(): void
    {
        if (!function_exists('WC') || !WC()->cart instanceof WC_Cart || WC()->cart->is_empty()) {
            return;
        }

        $coupon_code = WC()->session ? (string) WC()->session->get('lewm_shop_' . get_current_blog_id() . '_pending_coupon', '') : '';
        $user_id = get_current_user_id();
        if ($coupon_code === '' && $user_id > 0) {
            $coupon_code = (string) get_user_meta($user_id, 'lewm_shop_' . get_current_blog_id() . '_pending_coupon', true);
        }
        if ($coupon_code === '') {
            return;
        }

        $applied = WC()->cart->has_discount($coupon_code) || WC()->cart->apply_coupon($coupon_code);
        if (!$applied) {
            LEWM_Logger::warning('Pending loyalty coupon could not be applied yet', [
                'discount_code' => $coupon_code,
                'user_id' => $user_id,
            ]);
            return;
        }

        if (WC()->session) {
            WC()->session->set('lewm_shop_' . get_current_blog_id() . '_pending_coupon', null);
        }
        if ($user_id > 0) {
            delete_user_meta($user_id, 'lewm_shop_' . get_current_blog_id() . '_pending_coupon');
        }

        self::persist_cart_session();
        LEWM_Logger::info('Pending loyalty coupon applied to cart', [
            'discount_code' => $coupon_code,
            'user_id' => $user_id,
        ]);
    }

    public static function persist_cart_session(): void
    {
        if (!function_exists('WC') || !WC()->session) {
            return;
        }

        if (WC()->cart instanceof WC_Cart) {
            WC()->cart->calculate_totals();
            WC()->session->set('applied_coupons', WC()->cart->get_applied_coupons());
            WC()->session->set('coupon_discount_totals', WC()->cart->get_coupon_discount_totals());
            WC()->session->set('coupon_discount_tax_totals', WC()->cart->get_coupon_discount_tax_totals());
            WC()->session->set('cart_totals', WC()->cart->get_totals());
        }

        if (is_callable([WC()->session, 'set_customer_session_cookie'])) {
            WC()->session->set_customer_session_cookie(true);
        }
        if (is_callable([WC()->session, 'save_data'])) {
            WC()->session->save_data();
        }
    }

    public static function apply_zero_price_to_loyalty_items(WC_Cart $cart): void
    {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            if (empty($cart_item['lew_loyalty_reward']) || empty($cart_item['data']) || !is_object($cart_item['data'])) {
                continue;
            }

            $cart_item['data']->set_price(0);
        }
    }

    public static function enforce_loyalty_cart_rules(WC_Cart $cart): void
    {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        if (!LEWM_Settings::is_module_enabled()) {
            return;
        }

        $minimum_order_value = self::get_minimum_order_value();
        if ($minimum_order_value <= 0) {
            return;
        }

        $subtotal = self::get_non_loyalty_cart_subtotal($cart);
        if ($subtotal >= $minimum_order_value) {
            return;
        }

        $removed = false;
        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            if (empty($cart_item['lew_loyalty_reward'])) {
                continue;
            }

            $cart->remove_cart_item($cart_item_key);
            $removed = true;
        }

        if ($removed && function_exists('wc_add_notice')) {
            wc_add_notice(self::format_minimum_value_message('loyalty_product_removed_message', $minimum_order_value, $subtotal), 'notice');
        }
    }

    public static function copy_loyalty_item_meta_to_order(WC_Order_Item_Product $item, string $cart_item_key, array $values, WC_Order $order): void
    {
        if (empty($values['lew_loyalty_reward'])) {
            return;
        }

        $item->add_meta_data('_lew_loyalty_reward', 'yes', true);
        $item->add_meta_data('_lew_loyalty_sku', (string) ($values['lew_loyalty_sku'] ?? ''), true);
        $item->add_meta_data('_lew_loyalty_discount_code', (string) ($values['lew_loyalty_discount_code'] ?? ''), true);
    }

    public static function maybe_release_reserved_loyalty_item(string $cart_item_key, WC_Cart $cart): void
    {
        $removed = method_exists($cart, 'get_removed_cart_contents') ? $cart->get_removed_cart_contents() : [];
        if (empty($removed[$cart_item_key])) {
            return;
        }

        $item = $removed[$cart_item_key];
        if (empty($item['lew_loyalty_reward']) || empty($item['lew_loyalty_sku'])) {
            return;
        }

        $user = wp_get_current_user();
        if (!$user || !$user->user_email) {
            return;
        }

        $client = new LEWM_Loyalty_Engage_Client();
        $client->request('/loyalty/shop/' . rawurlencode($user->user_email) . '/cart/remove', 'DELETE', [
            'sku' => (string) $item['lew_loyalty_sku'],
            'quantity' => 1,
        ]);
    }

    public static function can_add_loyalty_product(WC_Cart $cart, ?string &$message = null): bool
    {
        if (!LEWM_Settings::is_module_enabled()) {
            $message = 'Loyalty Engage is momenteel uitgeschakeld.';
            return false;
        }

        $settings = LEWM_Settings::get_settings();
        $max_products = absint((string) ($settings['max_loyalty_products_per_cart'] ?? '0'));
        if ($max_products > 0 && self::count_loyalty_items_in_cart($cart) >= $max_products) {
            $message = sprintf('Je kunt maximaal %d loyalty product(en) tegelijk in je winkelmand hebben.', $max_products);
            return false;
        }

        $minimum_order_value = self::get_minimum_order_value();
        if ($minimum_order_value > 0) {
            $subtotal = self::get_non_loyalty_cart_subtotal($cart);
            if ($subtotal < $minimum_order_value) {
                $message = self::format_minimum_value_message('minimum_order_value_message', $minimum_order_value, $subtotal);
                return false;
            }
        }

        return true;
    }

    public static function get_loyalty_meta_rows(int $user_id): array
    {
        $settings = LEWM_Settings::get_settings();
        if (($settings['expose_customer_meta'] ?? 'yes') !== 'yes') {
            return [];
        }

        $fields = self::get_loyalty_field_definitions();

        $rows = [];
        foreach ($fields as $field) {
            if (($settings[$field['enabled']] ?? 'no') !== 'yes') {
                continue;
            }

            $value = self::get_customer_loyalty_value($user_id, $field['meta']);
            if ($value === '' || $value === null) {
                continue;
            }

            $rows[] = [
                'label' => (string) ($settings[$field['label']] ?? ''),
                'value' => is_scalar($value) ? (string) $value : wp_json_encode($value),
            ];
        }

        return $rows;
    }

    public static function render_admin_loyalty_profile(WP_User $user): void
    {
        if (!current_user_can('manage_woocommerce') && !current_user_can('edit_users')) {
            return;
        }

        $settings = LEWM_Settings::get_settings();
        ?>
        <h2>Loyalty Engage</h2>
        <p>Deze gegevens worden beheerd door Loyalty Engage en zijn daarom alleen-lezen.</p>
        <table class="widefat striped" style="max-width: 900px; margin-bottom: 24px;">
            <thead>
                <tr>
                    <th scope="col">Veld</th>
                    <th scope="col">Meta-key</th>
                    <th scope="col">Waarde</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (self::get_loyalty_field_definitions() as $field) : ?>
                    <?php
                    $value = self::get_customer_loyalty_value((int) $user->ID, $field['meta']);
                    $display_value = is_scalar($value) ? (string) $value : wp_json_encode($value);
                    ?>
                    <tr>
                        <th scope="row"><?php echo esc_html((string) ($settings[$field['label']] ?? $field['meta'])); ?></th>
                        <td><code><?php echo esc_html($field['meta']); ?></code></td>
                        <td><?php echo $display_value !== '' ? esc_html($display_value) : '<em>Nog geen data ontvangen</em>'; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    public static function get_customer_loyalty_value(int $user_id, string $canonical_key)
    {
        $aliases = [
            'lew_current_tier' => ['lew_current_tier', 'lew_le_current_tier', 'lew_currenttier', 'lew_le_currenttier'],
            'lew_points' => ['lew_points', 'lew_le_points'],
            'lew_availableCoins' => ['lew_availableCoins', 'lew_available_coins', 'lew_le_available_coins', 'lew_le_availablecoins'],
            'lew_next_tier' => ['lew_next_tier', 'lew_le_next_tier', 'lew_nexttier', 'lew_le_nexttier'],
            'lew_points_to_next_tier' => ['lew_points_to_next_tier', 'lew_le_points_to_next_tier', 'lew_pointstonexttier', 'lew_le_pointstonexttier'],
            'lew_reserved_coins' => ['lew_reserved_coins', 'lew_le_reserved_coins', 'lew_reservedcoins', 'lew_le_reservedcoins'],
            'lew_expiring_points_30d' => ['lew_expiring_points_30d', 'lew_le_expiring_points_30d', 'lew_expiringpoints30d', 'lew_le_expiringpoints30d'],
        ];

        $keys = $aliases[$canonical_key] ?? [$canonical_key];
        foreach ($keys as $key) {
            $value = get_user_meta($user_id, LEWM_Network::meta_key($key), true);
            if ($value !== '' && $value !== null) {
                return $value;
            }
        }

        return '';
    }

    private static function get_loyalty_field_definitions(): array
    {
        return [
            'current_tier' => ['meta' => 'lew_current_tier', 'enabled' => 'le_current_tier_enabled', 'label' => 'le_current_tier_label'],
            'points' => ['meta' => 'lew_points', 'enabled' => 'le_points_enabled', 'label' => 'le_points_label'],
            'available_coins' => ['meta' => 'lew_availableCoins', 'enabled' => 'le_available_coins_enabled', 'label' => 'le_available_coins_label'],
            'next_tier' => ['meta' => 'lew_next_tier', 'enabled' => 'le_next_tier_enabled', 'label' => 'le_next_tier_label'],
            'points_to_next_tier' => ['meta' => 'lew_points_to_next_tier', 'enabled' => 'le_points_to_next_tier_enabled', 'label' => 'le_points_to_next_tier_label'],
            'reserved_coins' => ['meta' => 'lew_reserved_coins', 'enabled' => 'le_reserved_coins_enabled', 'label' => 'le_reserved_coins_label'],
            'expiring_points_30d' => ['meta' => 'lew_expiring_points_30d', 'enabled' => 'le_expiring_points_30d_enabled', 'label' => 'le_expiring_points_30d_label'],
        ];
    }

    private static function format_wc_product_match(WC_Product $product, string $fallback_sku = ''): array
    {
        $base_product_id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
        $base_product = $product->is_type('variation') ? wc_get_product($base_product_id) : $product;
        $image_id = $product->get_image_id() ?: ($base_product ? $base_product->get_image_id() : 0);
        $tags = wp_get_post_terms($base_product_id ?: $product->get_id(), 'product_tag', ['fields' => 'slugs']);
        $variants = [];
        $variant_id = $product->get_id();
        $has_multiple = false;

        if ($base_product && $base_product->is_type('variable')) {
            $has_multiple = true;
            foreach ($base_product->get_children() as $child_id) {
                $child = wc_get_product($child_id);
                if (!$child instanceof WC_Product_Variation) {
                    continue;
                }

                $variants[] = [
                    'id' => $child->get_id(),
                    'title' => wc_get_formatted_variation($child, true, false, true) ?: $child->get_name(),
                    'sku' => $child->get_sku(),
                    'barcode' => (string) $child->get_meta('_barcode'),
                    'price' => $child->get_price(),
                    'available' => $child->is_in_stock() && $child->is_purchasable(),
                    'options' => array_values($child->get_attributes()),
                ];
            }

            if ($product instanceof WC_Product_Variation) {
                $variant_id = $product->get_id();
            } elseif ($variants) {
                $variant_id = (int) $variants[0]['id'];
            }
        } else {
            $variants[] = [
                'id' => $product->get_id(),
                'title' => $product->get_name(),
                'sku' => $product->get_sku() ?: $fallback_sku,
                'barcode' => (string) $product->get_meta('_barcode'),
                'price' => $product->get_price(),
                'available' => $product->is_in_stock() && $product->is_purchasable(),
                'options' => [],
            ];
        }

        return [
            'id' => $base_product_id ?: $product->get_id(),
            'title' => $base_product ? $base_product->get_name() : $product->get_name(),
            'variantId' => $variant_id,
            'sku' => $product->get_sku() ?: $fallback_sku,
            'barcode' => (string) $product->get_meta('_barcode'),
            'image' => $image_id ? wp_get_attachment_image_url($image_id, 'medium') : '',
            'tags' => is_wp_error($tags) ? [] : $tags,
            'variants' => $variants,
            'hasMultipleVariants' => $has_multiple,
            'url' => $base_product ? get_permalink($base_product->get_id()) : get_permalink($product->get_id()),
        ];
    }

    private static function find_product_id_by_barcode_or_meta(string $value): int
    {
        global $wpdb;

        $meta_keys = ['_barcode', 'barcode', '_sku'];
        foreach ($meta_keys as $meta_key) {
            $product_id = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
                $meta_key,
                $value
            ));

            if ($product_id > 0) {
                return $product_id;
            }
        }

        return 0;
    }

    private static function normalize_numeric_id($value): int
    {
        $text = trim((string) $value);
        if ($text === '') {
            return 0;
        }

        if (preg_match('/(\d+)$/', $text, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    private static function count_loyalty_items_in_cart(WC_Cart $cart): int
    {
        $count = 0;
        foreach ($cart->get_cart() as $cart_item) {
            if (empty($cart_item['lew_loyalty_reward'])) {
                continue;
            }

            $count += max(1, (int) ($cart_item['quantity'] ?? 1));
        }

        return $count;
    }

    private static function get_non_loyalty_cart_subtotal(WC_Cart $cart): float
    {
        $subtotal = 0.0;
        foreach ($cart->get_cart() as $cart_item) {
            if (empty($cart_item['data']) || !is_object($cart_item['data']) || !method_exists($cart_item['data'], 'get_price')) {
                continue;
            }

            if (!empty($cart_item['lew_loyalty_reward'])) {
                continue;
            }

            $quantity = max(1, (int) ($cart_item['quantity'] ?? 1));
            $subtotal += (float) $cart_item['data']->get_price() * $quantity;
        }

        return round($subtotal, 2);
    }

    private static function get_minimum_order_value(): float
    {
        $settings = LEWM_Settings::get_settings();
        return max(0.0, (float) ($settings['minimum_order_value'] ?? 0));
    }

    private static function format_minimum_value_message(string $setting_key, float $minimum, float $current): string
    {
        $settings = LEWM_Settings::get_settings();
        $template = trim((string) ($settings[$setting_key] ?? ''));
        if ($template === '') {
            $template = 'Je winkelmand voldoet niet aan de loyalty voorwaarden.';
        }

        $replacements = [
            '{{minimum}}' => wc_format_decimal($minimum, 2),
            '{{current}}' => wc_format_decimal($current, 2),
        ];

        return strtr($template, $replacements);
    }

    private static function render_loyalty_meta_block(int $user_id): string
    {
        $settings = LEWM_Settings::get_settings();
        $rows = self::get_loyalty_meta_rows($user_id);
        if (($settings['expose_customer_meta'] ?? 'yes') !== 'yes') {
            return '';
        }

        $html = '<div class="lew-section lew-meta' . (($settings['loyalty_overview_style'] ?? 'list') === 'cards' ? ' lew-meta--cards' : '') . '"><h2>' . esc_html((string) ($settings['account_block_title'] ?? 'Loyalty overzicht')) . '</h2>';
        if (!$rows) {
            $html .= '<p>Er is nog geen loyalty data beschikbaar.</p></div>';
            return $html;
        }

        $html .= '<dl class="lew-meta__list">';
        foreach ($rows as $row) {
            $html .= '<div class="lew-meta__row"><dt>' . esc_html($row['label']) . '</dt><dd>' . esc_html($row['value']) . '</dd></div>';
        }
        $html .= '</dl></div>';

        return $html;
    }

}
