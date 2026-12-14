<?php
/**
 * Shared WordPress / WooCommerce / Hyros API fakes for the test harnesses.
 *
 * Not a test itself: required by tests/test-*.php. Uses PHP 8 syntax; the
 * tests are never shipped in the plugin zip.
 */

define('ABSPATH', __DIR__);
define('HYROS_WOO_API_BASE', 'https://api.hyros.com/v1/api/v1.0');
define('HYROS_WOO_VERSION', 'test');

// ------------------------------------------------------------------ WordPress

function __($text, $domain = null) { return $text; }
/** Filters: set $GLOBALS['test_filters'][$hook] to a callable to hook one. */
$GLOBALS['test_filters'] = [];
function apply_filters($hook, $value, ...$args) {
    $callback = $GLOBALS['test_filters'][$hook] ?? null;
    return $callback ? $callback($value, ...$args) : $value;
}
function remove_accents($string) { return $string; }
function sanitize_text_field($value) { return trim((string) $value); }
function wp_unslash($value) { return $value; }

/** Options are stateful so the option-based locks behave like the real thing. */
$GLOBALS['options'] = [];
function reset_options(array $overrides = []): void {
    $GLOBALS['options'] = $overrides + [
        'hyros_woo_api_key'             => 'test-key',
        'hyros_woo_send_cogs'           => 'no',
        'hyros_woo_track_subscriptions' => 'yes',
        'hyros_woo_require_consent'     => 'no',
    ];
}
reset_options();
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function add_option($name, $value = '', $deprecated = '', $autoload = 'yes') {
    if (array_key_exists($name, $GLOBALS['options'])) {
        return false;
    }
    $GLOBALS['options'][$name] = $value;
    return true;
}
function delete_option($name) { unset($GLOBALS['options'][$name]); return true; }

/** WP-Cron: events are recorded with the delay they were scheduled with. */
$GLOBALS['scheduled_events'] = [];
function wp_schedule_single_event($time, $hook, $args = []) {
    $GLOBALS['scheduled_events'][] = ['hook' => $hook, 'args' => $args, 'delay' => $time - time()];
    return true;
}
function wp_next_scheduled($hook, $args = []) {
    foreach ($GLOBALS['scheduled_events'] as $event) {
        if ($event['hook'] === $hook && $event['args'] === $args) {
            return time() + $event['delay'];
        }
    }
    return false;
}
/** Remove and return the scheduled events, as WP-Cron does before running them. */
function pop_scheduled(): array {
    $events = $GLOBALS['scheduled_events'];
    $GLOBALS['scheduled_events'] = [];
    return $events;
}

// ---------------------------------------------------------------- WooCommerce

$GLOBALS['order_registry'] = [];
function wc_get_order($id) { return $GLOBALS['order_registry'][$id] ?? null; }

class WC_Order_Item_Product {
    public function __construct(
        private string $name,
        private int $qty,
        private float $subtotal,   // before discount, excl. tax
        private float $total,      // after discount, excl. tax
        private float $tax,
        private int $product_id,
        private int $variation_id = 0,
        private array $meta = []
    ) {}
    /** Stored cost of goods of the line's product (_wc_cog_cost); 0 for none. */
    public float $cost = 0.0;
    public function get_name(): string { return $this->name; }
    public function get_quantity(): int { return $this->qty; }
    public function get_subtotal(): float { return $this->subtotal; }
    public function get_total(): float { return $this->total; }
    public function get_total_tax(): float { return $this->tax; }
    public function get_product_id(): int { return $this->product_id; }
    public function get_variation_id(): int { return $this->variation_id; }
    public function get_product() {
        if ($this->cost <= 0) {
            return null;
        }
        return new class($this->cost) {
            public function __construct(private float $cost) {}
            public function get_meta($key, $single = true) { return '_wc_cog_cost' === $key ? (string) $this->cost : ''; }
        };
    }
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
}

/** A shipping line of an order. The plugin only reads which method it is. */
class WC_Order_Item_Shipping {
    public function __construct(private string $method_id) {}
    public function get_method_id(): string { return $this->method_id; }
}

class WC_Order {
    public array $meta = [];
    /** @var WC_Order_Item_Shipping[] Empty for an order with nothing to ship. */
    public array $shipping_lines = [];
    /** @var WC_Order_Refund[] */
    public array $refunds = [];
    public float $total_refunded = 0.0;
    public float $shipping_total = 0.0;
    public float $shipping_tax = 0.0;
    public string $status = 'processing';

    /** @param array<int, WC_Order_Item_Product> $items Keyed by item id, as in WooCommerce. */
    public function __construct(private int $id, private array $items, private float $total) {}
    public function get_id(): int { return $this->id; }
    public function get_items(): array { return $this->items; }
    public function get_total(): float { return $this->total; }
    public function get_status(): string { return $this->status; }
    public function get_total_refunded(): float { return $this->total_refunded; }
    public function get_refunds(): array { return $this->refunds; }
    public function get_shipping_total(): float { return $this->shipping_total; }
    public function get_shipping_tax(): float { return $this->shipping_tax; }
    public function get_shipping_methods(): array { return $this->shipping_lines; }
    public function get_currency(): string { return 'USD'; }
    public function get_billing_email(): string { return 'buyer@example.com'; }
    public function get_billing_first_name(): string { return 'Test'; }
    public function get_billing_last_name(): string { return 'Buyer'; }
    public function get_billing_phone(): string { return ''; }
    public function get_customer_ip_address(): string { return ''; }
    public function get_date_paid() { return null; }
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
    public function delete_meta_data($key): void { unset($this->meta[$key]); }
    public function save(): void {}
    public function is_paid(): bool { return true; }
}

/** Refund line items carry negative quantities/totals in WooCommerce. */
class WC_Order_Refund extends WC_Order {
    public function __construct(int $refund_id, array $refund_items, float $refund_total) {
        parent::__construct($refund_id, $refund_items, $refund_total);
    }
}

// ---------------------------------------------------------------------- Hyros

class Hyros_Logger {
    public static array $entries = [];
    public static function log(...$args): void { self::$entries[] = $args; }
    /** @return string[] Event names logged so far. */
    public static function events(): array { return array_column(self::$entries, 1); }
}

/**
 * Records every API call instead of hitting Hyros. State is static because
 * the plugin builds its own instance (Hyros_Tracker::get_api()).
 */
class Hyros_API {
    public static array $calls = [];
    /** Response of get_sales_for_email(). */
    public static array $sales_response = [];
    /** Queue of send_refund() results; an empty queue means success. */
    public static array $refund_results = [];
    /** refund_sales() result per sale id; a missing id means success. */
    public static array $sale_results = [];

    public static function reset(): void {
        self::$calls          = [];
        self::$sales_response = self::sales_found([]);
        self::$refund_results = [];
        self::$sale_results   = [];
    }
    public static function ok(string $request_id): array {
        return ['success' => true, 'hyros_id' => '', 'request_id' => $request_id, 'error' => '', 'status_code' => 200, 'retryable' => false, 'retry_after' => 0];
    }
    public static function failed(string $error, bool $retryable, int $retry_after = 0, int $status = 500): array {
        return ['success' => false, 'hyros_id' => '', 'request_id' => '', 'error' => $error, 'status_code' => $status, 'retryable' => $retryable, 'retry_after' => $retry_after];
    }
    public static function sales_found(array $sales): array {
        return ['success' => true, 'sales' => $sales, 'error' => '', 'status_code' => 200, 'retryable' => false, 'retry_after' => 0];
    }
    public static function sales_failed(string $error, int $status, bool $retryable): array {
        return ['success' => false, 'sales' => [], 'error' => $error, 'status_code' => $status, 'retryable' => $retryable, 'retry_after' => 0];
    }
    /** @return array[] The recorded calls to one method. */
    public static function calls_to(string $method): array {
        return array_values(array_filter(self::$calls, fn($call) => $call[0] === $method));
    }

    public function __construct(string $api_key = '') {}

    public function send_refund(string $order_id, float $amount = 0.0): array {
        self::$calls[] = ['send_refund', $order_id, $amount];
        return array_shift(self::$refund_results) ?? self::ok('del-req');
    }
    public function get_sales_for_email(string $email): array {
        self::$calls[] = ['get_sales_for_email', $email];
        return self::$sales_response;
    }
    public function refund_sales(array $sale_ids, float $amount = 0.0, string $date = ''): array {
        self::$calls[] = ['refund_sales', $sale_ids, $amount];
        return self::$sale_results[$sale_ids[0] ?? ''] ?? self::ok('put-req');
    }
    public function send_order(array $payload): array {
        self::$calls[] = ['send_order', $payload];
        return self::ok('order-req');
    }
    public function send_cart(array $payload): array {
        return ['success' => true, 'cart_id' => '', 'hyros_id' => '', 'request_id' => '', 'error' => ''];
    }
}
Hyros_API::reset();

require_once __DIR__ . '/../includes/class-hyros-order-values.php';
require_once __DIR__ . '/../includes/class-hyros-tracker.php';
require_once __DIR__ . '/../includes/class-hyros-refunds.php';

// -------------------------------------------------------------------- harness

$failures = 0;
function check(string $label, $expected, $actual): void {
    global $failures;
    $ok = is_float($expected) || is_float($actual)
        ? abs((float) $expected - (float) $actual) < 0.001
        : $expected === $actual;
    if (!$ok) { $failures++; }
    printf("  %s %-66s expected=%-28s actual=%s\n",
        $ok ? 'PASS' : 'FAIL', $label,
        var_export($expected, true), var_export($actual, true));
}

function finish(): void {
    global $failures;
    echo "\n" . ($failures === 0 ? "All checks passed.\n" : "$failures check(s) failed.\n");
    exit($failures === 0 ? 0 : 1);
}
