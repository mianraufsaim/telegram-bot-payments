<?php
    /**
     * Plugin Name: Telegram Bot Payment Bridge
     * Description: Creates payment links for Telegram bot orders and exposes API endpoints to check payment status using WooCommerce gateways.
     * Version: 1.0.0
     * Author: Mian Rauf
     * Author URI: https://raufahmad.com/
     * Requires Plugins: woocommerce
     */
    
    if (!defined('ABSPATH')) {
        exit;
    }
    
    if (!class_exists('TGBP_Bridge')) {
        class TGBP_Bridge
        {
            private const OPTION_GROUP = 'tgbp_settings_group';
            private const OPTION_NAME = 'tgbp_settings';
            private const META_TRANSACTION_ID = '_tgbp_transaction_id';
            private const META_IDEMPOTENCY_KEY = '_tgbp_idempotency_key';

            public function __construct()
            {
                add_action('rest_api_init', [$this, 'register_rest_routes']);
                add_action('admin_init', [$this, 'register_settings']);
                add_action('admin_menu', [$this, 'register_settings_page']);
                add_action('admin_notices', [$this, 'woocommerce_dependency_notice']);
            }
    
            public function woocommerce_dependency_notice(): void
            {
                if (!current_user_can('manage_options')) {
                    return;
                }
    
                if (!class_exists('WooCommerce')) {
                    echo '<div class="notice notice-error"><p>'
                        . esc_html__('Telegram Bot Payment Bridge requires WooCommerce to be installed and active.', 'telegram-bot-payment-bridge')
                        . '</p></div>';
                }
            }
    
            public function register_rest_routes(): void
            {
                register_rest_route('api', '/payment/initiate', [
                    'methods' => 'POST',
                    'callback' => [$this, 'initiate_payment'],
                    'permission_callback' => [$this, 'authenticate_request'],
                    'args' => [
                        'amount' => ['required' => true],
                        'currency' => ['required' => true],
                        'customer_email' => ['optional' => false],
                        'username' => ['optional' => false],
                        'idempotency_key' => ['required' => false],
                    ],
                ]);
    
                register_rest_route('api', '/payment/status/(?P<transaction_id>[a-zA-Z0-9_-]+)', [
                    'methods' => 'GET',
                    'callback' => [$this, 'payment_status'],
                    'permission_callback' => [$this, 'authenticate_request'],
                ]);
            }
    
            public function register_settings(): void
            {
                register_setting(self::OPTION_GROUP, self::OPTION_NAME, [
                    'sanitize_callback' => [$this, 'sanitize_settings'],
                    'default' => [
                        'api_key' => '',
                        'order_prefix' => 'TGBOT-',
                    ],
                ]);
    
                add_settings_section(
                    'tgbp_main_section',
                    __('Telegram Bot Payment Settings', 'telegram-bot-payment-bridge'),
                    function () {
                        echo '<p>' . esc_html__('Set your shared API key and optional order prefix used for bot-generated orders.', 'telegram-bot-payment-bridge') . '</p>';
                    },
                    'tgbp-settings'
                );
    
                add_settings_field(
                    'api_key',
                    __('Shared API Key', 'telegram-bot-payment-bridge'),
                    [$this, 'render_api_key_field'],
                    'tgbp-settings',
                    'tgbp_main_section'
                );
    
                add_settings_field(
                    'order_prefix',
                    __('Order Number Prefix', 'telegram-bot-payment-bridge'),
                    [$this, 'render_order_prefix_field'],
                    'tgbp-settings',
                    'tgbp_main_section'
                );
            }
    
            public function register_settings_page(): void
            {
                add_options_page(
                    __('Telegram Bot Payment Bridge', 'telegram-bot-payment-bridge'),
                    __('Telegram Payment Bridge', 'telegram-bot-payment-bridge'),
                    'manage_options',
                    'tgbp-settings',
                    [$this, 'render_settings_page']
                );
            }
    
            public function render_settings_page(): void
            {
                if (!current_user_can('manage_options')) {
                    return;
                }
                ?>
                <div class="wrap">
                    <h1><?php echo esc_html__('Telegram Bot Payment Bridge', 'telegram-bot-payment-bridge'); ?></h1>
                    <form method="post" action="options.php">
                        <?php
                        settings_fields(self::OPTION_GROUP);
                        do_settings_sections('tgbp-settings');
                        submit_button();
                        ?>
                    </form>
                    <hr />
                    <p><strong><?php echo esc_html__('API endpoints', 'telegram-bot-payment-bridge'); ?></strong></p>
                    <code>POST <?php echo esc_html(rest_url('api/payment/initiate')); ?></code><br />
                    <code>GET <?php echo esc_html(rest_url('api/payment/status/{transaction_id}')); ?></code>
                </div>
                <?php
            }
    
            public function render_api_key_field(): void
            {
                $settings = $this->get_settings();
                ?>
                <input type="password" name="<?php echo esc_attr(self::OPTION_NAME); ?>[api_key]" value="<?php echo esc_attr($settings['api_key']); ?>" class="regular-text" autocomplete="new-password" />
                <?php
            }
    
            public function render_order_prefix_field(): void
            {
                $settings = $this->get_settings();
                ?>
                <input type="text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[order_prefix]" value="<?php echo esc_attr($settings['order_prefix']); ?>" class="regular-text" />
                <?php
            }
    
            public function sanitize_settings(array $input): array
            {
                return [
                    'api_key' => isset($input['api_key']) ? sanitize_text_field($input['api_key']) : '',
                    'order_prefix' => isset($input['order_prefix']) ? sanitize_text_field($input['order_prefix']) : 'TGBOT-',
                ];
            }
    
            private function get_settings(): array
            {
                $settings = get_option(self::OPTION_NAME, []);
                return wp_parse_args($settings, [
                    'api_key' => '',
                    'order_prefix' => 'TGBOT-',
                ]);
            }
    
            public function authenticate_request(\WP_REST_Request $request)
            {
                $settings = $this->get_settings();
                $expected_key = trim((string) $settings['api_key']);
    
                if ($expected_key === '') {
                    return new \WP_Error('tgbp_no_api_key', 'API key is not configured.', ['status' => 500]);
                }
    
                $provided = trim((string) $request->get_header('x-tgbp-api-key'));
    
                if ($provided === '' || !hash_equals($expected_key, $provided)) {
                    return new \WP_Error('tgbp_unauthorized', 'Invalid API key.', ['status' => 401]);
                }
    
                return true;
            }
    
            public function initiate_payment(\WP_REST_Request $request)
            {
                if (!class_exists('WooCommerce') || !function_exists('wc_create_order')) {
                    return new \WP_REST_Response(['error' => 'WooCommerce is not active.'], 500);
                }
    
                $amount = (float) $request->get_param('amount');
                $currency = strtoupper(sanitize_text_field((string) $request->get_param('currency')));
                $customer_email = sanitize_email((string) $request->get_param('customer_email'));
                // $username = sanitize_text_field((string) $request->get_param('username'));
                $idempotency_key = sanitize_text_field((string) $request->get_param('idempotency_key'));
    
                if ($amount <= 0) {
                    return new \WP_REST_Response(['error' => 'Amount must be greater than zero.'], 400);
                }
    
                if ($currency === '' || strlen($currency) !== 3) {
                    return new \WP_REST_Response(['error' => 'Currency must be a 3-letter code.'], 400);
                }
    
                if ($customer_email !== '' && !is_email($customer_email)) {
                    // return new \WP_REST_Response(['error' => 'Please provide the customer email address.'], 400);
                    $customer_email = '';
                }
                
                // if ($username == '' || trim($username) == '') {
                    // return new \WP_REST_Response(['error' => 'Please provude the customer name.'], 400);
                // }
    
                if ($idempotency_key !== '') {
                    $existing_order_id = $this->find_order_by_meta(self::META_IDEMPOTENCY_KEY, $idempotency_key);
                    if ($existing_order_id > 0) {
                        $existing_order = wc_get_order($existing_order_id);
                        if ($existing_order) {
                            return new \WP_REST_Response($this->build_transaction_payload($existing_order), 200);
                        }
                    }
                }
    
                try {
                    $order = wc_create_order();
                    $order->set_currency($currency);
    
                    if ($customer_email !== '') {
                        $order->set_billing_email($customer_email);
                    }
    
                    $fee_item = new \WC_Order_Item_Fee();
                    // $fee_item->set_name($username);
                    $fee_item->set_amount($amount);
                    $fee_item->set_total($amount);
                    $fee_item->set_tax_class('');
                    $fee_item->set_tax_status('none');
                    $order->add_item($fee_item);
    
                    $transaction_id = $this->build_transaction_id($order->get_id());
                    $order->update_meta_data(self::META_TRANSACTION_ID, $transaction_id);
                    $order->update_meta_data('_tgbp_source', 'telegram_bot');
    
                    if ($idempotency_key !== '') {
                        $order->update_meta_data(self::META_IDEMPOTENCY_KEY, $idempotency_key);
                    }
    
                    $order->calculate_totals();
                    $order->set_status('pending');
                    $order->save();
    
                    return new \WP_REST_Response($this->build_transaction_payload($order), 200);
                } catch (\Throwable $exception) {
                    return new \WP_REST_Response([
                        'error' => 'Failed to create payment.',
                        'message' => $exception->getMessage(),
                    ], 500);
                }
            }
    
            public function payment_status(\WP_REST_Request $request)
            {
                if (!class_exists('WooCommerce')) {
                    return new \WP_REST_Response(['error' => 'WooCommerce is not active.'], 500);
                }
    
                $transaction_id = sanitize_text_field((string) $request->get_param('transaction_id'));
                $order_id = $this->find_order_by_meta(self::META_TRANSACTION_ID, $transaction_id);
    
                if ($order_id <= 0) {
                    return new \WP_REST_Response(['error' => 'Transaction not found.'], 404);
                }
    
                $order = wc_get_order($order_id);
                if (!$order) {
                    return new \WP_REST_Response(['error' => 'Transaction not found.'], 404);
                }
    
                return new \WP_REST_Response([
                    'transaction_id' => $transaction_id,
                    'status' => $this->map_order_status($order->get_status()),
                    'order_id' => $order->get_id(),
                ], 200);
            }
    
            private function find_order_by_meta(string $meta_key, string $meta_value): int
            {
                $orders = wc_get_orders([
                    'limit' => 1,
                    'meta_key' => $meta_key,
                    'meta_value' => $meta_value,
                    'return' => 'ids',
                ]);
    
                return empty($orders) ? 0 : (int) $orders[0];
            }
    
            private function build_transaction_payload(\WC_Order $order): array
            {
                $transaction_id = (string) $order->get_meta(self::META_TRANSACTION_ID);
    
                return [
                    'payment_url' => $order->get_checkout_payment_url(),
                    'transaction_id' => $transaction_id,
                    'status' => $this->map_order_status($order->get_status()),
                    'order_id' => $order->get_id(),
                ];
            }
    
            private function build_transaction_id(int $order_id): string
            {
                $settings = $this->get_settings();
                $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $settings['order_prefix']);
                $prefix = $prefix === '' ? 'TGBOT-' : $prefix;
    
                return $prefix . $order_id . '-' . wp_generate_password(6, false, false);
            }
    
            private function map_order_status(string $order_status): string
            {
                $paid_statuses = ['processing', 'completed'];
                $failed_statuses = ['failed', 'cancelled', 'refunded'];
    
                if (in_array($order_status, $paid_statuses, true)) {
                    return 'paid';
                }
    
                if (in_array($order_status, $failed_statuses, true)) {
                    return 'failed';
                }
    
                return 'pending';
            }
        }
    }
    
    new TGBP_Bridge();
