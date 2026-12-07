<?php

if (!defined('ABSPATH')) {
    exit;
}

class LEWM_Physical_Notifications
{
    public const PARTNER_META = '_lewm_reward_partner_email';
    private const VARIATION_FIELD = '_lewm_reward_partner_email_variations';
    private const SENT_META = '_lewm_reward_notification_deliveries';

    public static function boot(): void
    {
        add_action('woocommerce_product_options_general_product_data', [self::class, 'product_field']);
        add_action('woocommerce_admin_process_product_object', [self::class, 'save_product']);
        add_action('woocommerce_product_after_variable_attributes', [self::class, 'variation_field'], 10, 3);
        add_action('woocommerce_save_product_variation', [self::class, 'save_variation'], 10, 2);
        add_action('woocommerce_checkout_create_order_line_item', [self::class, 'snapshot_partner'], 30, 4);
        add_action('woocommerce_order_status_changed', [self::class, 'status_changed'], 30, 4);
        add_filter('woocommerce_order_actions', [self::class, 'order_actions']);
        add_action('woocommerce_order_action_lewm_send_reward_notifications', [self::class, 'send_confirmed_order']);
    }

    public static function product_field(): void
    {
        woocommerce_wp_text_input([
            'id' => self::PARTNER_META, 'type' => 'email', 'label' => 'Loyalty Engage partner e-mail',
            'description' => 'Extra ontvanger voor dit fysieke loyaltyproduct. Leeg = alleen de centrale standaardontvanger. Werkt wanneer Beloningsmails centraal is ingeschakeld.',
            'desc_tip' => true,
        ]);
    }

    public static function save_product(WC_Product $product): void
    {
        if (!current_user_can('edit_post', $product->get_id()) || !isset($_POST[self::PARTNER_META]) || !is_string($_POST[self::PARTNER_META])) {
            return;
        }
        $product->update_meta_data(self::PARTNER_META, LEWM_Settings::notification_email(wp_unslash($_POST[self::PARTNER_META])));
    }

    public static function variation_field($loop, $variation_data, $variation): void
    {
        $product = wc_get_product($variation->ID);
        woocommerce_wp_text_input([
            'id' => 'lewm_reward_partner_' . $loop, 'name' => self::VARIATION_FIELD . '[' . $loop . ']',
            'type' => 'email', 'label' => 'Loyalty Engage partner e-mail',
            'value' => $product ? $product->get_meta(self::PARTNER_META, true) : '',
            'description' => 'Optionele override. Leeg = partneradres van het hoofdproduct.', 'desc_tip' => true,
        ]);
    }

    public static function save_variation($variation_id, $loop): void
    {
        $values = $_POST[self::VARIATION_FIELD] ?? [];
        $value = is_array($values) ? ($values[$loop] ?? null) : null;
        if (!current_user_can('edit_post', $variation_id) || !is_string($value)) {
            return;
        }
        $product = wc_get_product($variation_id);
        if ($product) {
            $product->update_meta_data(self::PARTNER_META, LEWM_Settings::notification_email(wp_unslash($value)));
            $product->save();
        }
    }

    public static function partner_for_product($product): string
    {
        if (!$product instanceof WC_Product) {
            return '';
        }
        $email = LEWM_Settings::notification_email((string) $product->get_meta(self::PARTNER_META, true));
        if ($email === '' && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            return $parent ? LEWM_Settings::notification_email((string) $parent->get_meta(self::PARTNER_META, true)) : '';
        }
        return $email;
    }

    public static function snapshot_partner(WC_Order_Item_Product $item, string $cart_key, array $values, WC_Order $order): void
    {
        if (!empty($values['lew_loyalty_reward'])) {
            $item->add_meta_data(self::PARTNER_META, self::partner_for_product($item->get_product()), true);
        }
    }

    public static function status_changed(int $order_id, string $from, string $to, WC_Order $order): void
    {
        self::send_confirmed_order($order);
    }

    public static function order_actions(array $actions): array
    {
        if (LEWM_Settings::is_module_enabled() && (LEWM_Settings::get_settings()['physical_reward_notifications_enabled'] ?? 'no') === 'yes') {
            $actions['lewm_send_reward_notifications'] = 'Loyalty Engage: verstuur ontbrekende beloningsmails';
        }
        return $actions;
    }

    public static function send_confirmed_order(WC_Order $order): void
    {
        if (!LEWM_Settings::is_module_enabled() || !$order->has_status(wc_get_is_paid_statuses())) {
            return;
        }
        $settings = LEWM_Settings::get_settings();
        if (($settings['physical_reward_notifications_enabled'] ?? 'no') !== 'yes') {
            return;
        }
        $default = LEWM_Settings::notification_email((string) ($settings['physical_reward_notification_email'] ?? ''));
        if ($default === '') {
            LEWM_Logger::warning('Physical reward mail skipped: default recipient missing', ['order_id' => $order->get_id()]);
            return;
        }

        global $wpdb;
        $lock_key = 'lewm_reward_mail_lock_' . $order->get_id();
        $lock = wp_json_encode(['time' => time(), 'token' => wp_generate_uuid4()]);
        if (!add_option($lock_key, $lock, '', false)) {
            $old = get_option($lock_key, '');
            $data = is_string($old) ? json_decode($old, true) : null;
            // Recover abandoned locks atomically, without deleting another worker's lock.
            if (!is_array($data) || (int) ($data['time'] ?? time()) > time() - 600 || $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock_key, $old)) !== 1) {
                return;
            }
            wp_cache_delete($lock_key, 'options');
            if (!add_option($lock_key, $lock, '', false)) {
                return;
            }
        }

        try {
            // Do not discard unsaved metadata on the shared order-status hook object.
            $fresh_order = wc_get_order($order->get_id());
            if (!$fresh_order instanceof WC_Order || !$fresh_order->has_status(wc_get_is_paid_statuses())) {
                return;
            }
            $order = $fresh_order;
            $skus = $wpdb->get_col($wpdb->prepare("SELECT sku FROM {$wpdb->prefix}lewm_physical_redemptions WHERE wc_order_id = %d AND status = 'purchased'", $order->get_id()));
            if (!$skus) {
                return;
            }
            $order->read_meta_data(true);
            $sent = $order->get_meta(self::SENT_META, true);
            $sent = is_array($sent) ? $sent : [];
            $groups = [];
            foreach ($order->get_items() as $item) {
                if ($item->get_meta('_lew_loyalty_reward', true) !== 'yes' || !in_array((string) $item->get_meta('_lew_loyalty_sku', true), $skus, true) || $item->get_quantity() <= 0) {
                    continue;
                }
                $partner = $item->meta_exists(self::PARTNER_META)
                    ? LEWM_Settings::notification_email((string) $item->get_meta(self::PARTNER_META, true))
                    : self::partner_for_product($item->get_product());
                foreach (array_unique(array_filter([strtolower($default), strtolower($partner)])) as $email) {
                    $key = hash('sha256', $email);
                    $sent[$key] = is_array($sent[$key] ?? null) ? array_map('intval', $sent[$key]) : [];
                    if (in_array($item->get_id(), $sent[$key], true)) {
                        continue;
                    }
                    $groups[$key]['email'] = $email;
                    $groups[$key]['items'][$item->get_id()] = $item;
                }
            }
            foreach ($groups as $key => $group) {
                $subject = 'Bevestigde loyaltybeloning - bestelling #' . wp_strip_all_tags((string) $order->get_order_number());
                $accepted = wp_mail($group['email'], $subject, self::message($order, $group['items']), ['Content-Type: text/plain; charset=UTF-8']);
                if (!$accepted) {
                    LEWM_Logger::warning('Physical reward mail not accepted by mailer', ['order_id' => $order->get_id()]);
                    $order->add_order_note('Loyalty Engage: een extra beloningsmail kon niet worden verzonden. Controleer de mailinstellingen en gebruik de orderactie voor ontbrekende beloningsmails.');
                    continue;
                }
                $sent[$key] = array_values(array_unique(array_merge($sent[$key] ?? [], array_keys($group['items']))));
                $order->update_meta_data(self::SENT_META, $sent);
                $order->save_meta_data();
                LEWM_Logger::info('Physical reward mail accepted by mailer', ['order_id' => $order->get_id(), 'item_count' => count($group['items'])]);
            }
        } finally {
            if (get_option($lock_key) === $lock) {
                delete_option($lock_key);
            }
        }
    }

    private static function message(WC_Order $order, array $items): string
    {
        $lines = [
            'Loyalty Engage heeft de inwisseling van onderstaande fysieke beloningen bevestigd.',
            'Shop: ' . get_home_url(get_current_blog_id()),
            'Bestelling: #' . $order->get_order_number(),
            'Klant: ' . trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'E-mail: ' . $order->get_billing_email(), '', 'Beloningen:',
        ];
        foreach ($items as $item) {
            $lines[] = $item->get_quantity() . ' x ' . $item->get_name() . ' (SKU: ' . $item->get_meta('_lew_loyalty_sku', true) . ')';
        }
        $address = $order->get_address('shipping');
        if (empty($address['address_1'])) {
            $address = $order->get_address('billing');
        }
        if (!empty($address['address_1'])) {
            $lines[] = '';
            $lines[] = 'Afleveradres:';
            foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'postcode', 'city', 'state', 'country'] as $field) {
                if (!empty($address[$field])) { $lines[] = (string) $address[$field]; }
            }
        }
        $lines[] = '';
        $lines[] = 'Dit is een beloningsmelding, geen automatische opdracht in het bestelsysteem van een partner. Plan de levering of afspraak volgens de gemaakte afspraken.';
        return implode("\n", array_map('wp_strip_all_tags', $lines));
    }
}
