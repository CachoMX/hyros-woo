<?php
defined('ABSPATH') || exit;

/**
 * What a store wants sent to Hyros for shipping, taxes and costs.
 *
 * WooCommerce holds every amount net and its tax separately. Which of the two
 * a store wants to see in Hyros depends on how it enters prices and costs, so
 * it is a setting ("Order values") rather than a guess. With nothing stored,
 * every method returns what HyrosWoo sent before the setting existed.
 *
 * The calculations take plain numbers, not a WC_Order, so they can be tested
 * without WooCommerce.
 */
class Hyros_Order_Values {

    public const OPTION = 'hyros_woo_order_values';

    public const SHIPPING_TAX_MODES = ['exclude', 'in_shipping', 'in_taxes'];
    public const COGS_TAX_MODES     = ['as_stored', 'remove_tax', 'add_tax'];
    public const ADJUST_TYPES       = ['none', 'percent', 'fixed'];

    /** A percentage adjustment below -100 would make an amount negative. */
    private const PERCENT_MIN = -100.0;
    private const PERCENT_MAX = 1000.0;

    /** Upper bound for any fixed amount; only there to stop absurd input. */
    private const AMOUNT_MAX = 1000000.0;

    private const PROCESSING_PERCENT_MAX = 100.0;

    private array $settings;

    /**
     * @param mixed $settings Stored or posted settings; anything invalid falls back to its default.
     */
    public function __construct($settings = []) {
        $this->settings = self::sanitize($settings);
    }

    /**
     * The store's saved settings.
     */
    public static function from_options(): self {
        return new self(get_option(self::OPTION, []));
    }

    /**
     * Settings that reproduce what HyrosWoo sent before 1.3.0. A stored
     * option that lacks a key (one saved by an older version) gets its default.
     */
    public static function defaults(): array {
        return [
            'shipping_tax'       => 'exclude',
            'shipping_adjust'    => ['type' => 'none', 'value' => 0.0],
            'cogs_tax'           => 'as_stored',
            'cogs_adjust'        => ['type' => 'none', 'value' => 0.0],
            'processing_percent' => 0.0,
            'processing_fixed'   => 0.0,
            'free_shipping_cost' => 0.0,
        ];
    }

    /**
     * Turn stored or posted settings into a complete, valid set.
     *
     * Unknown modes and non-numeric values become the default; numbers are
     * clamped to their range. Never returns raw input.
     *
     * @param mixed $raw
     */
    public static function sanitize($raw): array {
        $raw = is_array($raw) ? $raw : [];

        return [
            'shipping_tax'       => self::choice($raw['shipping_tax'] ?? null, self::SHIPPING_TAX_MODES),
            'shipping_adjust'    => self::adjustment($raw['shipping_adjust'] ?? null),
            'cogs_tax'           => self::choice($raw['cogs_tax'] ?? null, self::COGS_TAX_MODES),
            'cogs_adjust'        => self::adjustment($raw['cogs_adjust'] ?? null),
            'processing_percent' => self::clamp(self::number($raw['processing_percent'] ?? 0), 0.0, self::PROCESSING_PERCENT_MAX),
            'processing_fixed'   => self::clamp(self::number($raw['processing_fixed'] ?? 0), 0.0, self::AMOUNT_MAX),
            'free_shipping_cost' => self::clamp(self::number($raw['free_shipping_cost'] ?? 0), 0.0, self::AMOUNT_MAX),
        ];
    }

    /**
     * The sanitised settings.
     */
    public function to_array(): array {
        return $this->settings;
    }

    /**
     * True when the settings are the defaults, so nothing differs from 1.2.x.
     */
    public function is_default(): bool {
        return $this->settings === self::defaults();
    }

    /**
     * Shipping amount to report for an order.
     *
     * WooCommerce stores shipping net. Whether its tax belongs in the shipping
     * figure is the store's call.
     */
    public function shipping_cost(float $shipping_net, float $shipping_tax): float {
        $adjustment = $this->settings['shipping_adjust'];
        if ('exclude' === $this->settings['shipping_tax'] && 'none' === $adjustment['type']) {
            // Untouched, exactly as 1.2.x sent it.
            return max(0.0, $shipping_net);
        }

        $amount = 'in_shipping' === $this->settings['shipping_tax'] ? $shipping_net + $shipping_tax : $shipping_net;
        if ($amount <= 0) {
            return 0.0; // Free shipping stays free: no adjustment on nothing.
        }
        return max(0.0, round(self::adjust($amount, $adjustment), 4));
    }

    /**
     * Order-level taxes to report: the shipping tax, when the store wants it
     * kept apart from the shipping amount. Hyros adds it to the item taxes
     * and counts it as income (verified against the live API).
     */
    public function order_taxes(float $shipping_tax): float {
        if ('in_taxes' !== $this->settings['shipping_tax']) {
            return 0.0;
        }
        return max(0.0, round($shipping_tax, 4));
    }

    /**
     * Cost of goods to report for one unit of an order line.
     *
     * A store enters its costs either with or without tax; Hyros should get
     * them on the basis the store reports on. The rate is the order line's
     * own (line tax ÷ line total), so no tax rate has to be configured and a
     * line that carried no tax is left alone.
     *
     * @param float $stored     Cost as stored on the product.
     * @param float $line_total Line total after discount, excluding tax.
     * @param float $line_tax   Tax charged on the line.
     */
    public function cost_of_goods(float $stored, float $line_total, float $line_tax): float {
        if ($stored <= 0) {
            return 0.0;
        }

        $rate = $line_total > 0 ? max(0.0, $line_tax) / $line_total : 0.0;
        $cost = $stored;
        if ('remove_tax' === $this->settings['cogs_tax']) {
            $cost = $stored / (1 + $rate);
        } elseif ('add_tax' === $this->settings['cogs_tax']) {
            $cost = $stored * (1 + $rate);
        }

        return max(0.0, round(self::adjust($cost, $this->settings['cogs_adjust']), 4));
    }

    /**
     * Payment-processing cost of an order, reported as its hard cost.
     *
     * Hyros keeps a hard cost out of income and shows it with the sale's
     * other costs (verified against the live API). An order nobody paid for
     * has no processing cost.
     */
    public function hard_cost(float $order_total): float {
        if ($order_total <= 0) {
            return 0.0;
        }
        $cost = $order_total * $this->settings['processing_percent'] / 100 + $this->settings['processing_fixed'];
        return max(0.0, round($cost, 4));
    }

    /**
     * What the store pays the carrier for an order it shipped without
     * charging the customer for shipping. Zero for every other order.
     *
     * Hyros adds a shipping charge to a sale's income and to its costs, so a
     * charge the customer paid leaves profit alone. A free-shipping order has
     * neither, and its profit is too high by what the parcel cost the store.
     *
     * @param float $shipping_charged What the customer paid for shipping, excluding tax.
     * @param bool  $ships_by_carrier False for local pickup and for orders with nothing to ship.
     */
    public function free_shipping_cost(float $shipping_charged, bool $ships_by_carrier): float {
        if (!$ships_by_carrier || $shipping_charged > 0) {
            return 0.0;
        }
        return $this->settings['free_shipping_cost'];
    }

    /**
     * The non-default options, in words, for a sale's activity-log entry.
     * Empty when nothing differs from the defaults.
     *
     * @param bool  $cogs_sent          Whether cost of goods is sent at all ("Send COGS").
     * @param float $free_shipping_cost The free-shipping cost added to this order; 0 for an order that got none.
     */
    public function describe(bool $cogs_sent, float $free_shipping_cost = 0.0): string {
        $parts = [];

        if ('in_shipping' === $this->settings['shipping_tax']) {
            $parts[] = 'shipping tax included in shipping';
        } elseif ('in_taxes' === $this->settings['shipping_tax']) {
            $parts[] = 'shipping tax added to taxes';
        }
        if ('none' !== $this->settings['shipping_adjust']['type']) {
            $parts[] = 'shipping ' . self::describe_adjustment($this->settings['shipping_adjust']);
        }

        if ($cogs_sent) {
            if ('remove_tax' === $this->settings['cogs_tax']) {
                $parts[] = 'cost of goods sent without tax';
            } elseif ('add_tax' === $this->settings['cogs_tax']) {
                $parts[] = 'cost of goods sent with tax';
            }
            if ('none' !== $this->settings['cogs_adjust']['type']) {
                $parts[] = 'cost of goods ' . self::describe_adjustment($this->settings['cogs_adjust']);
            }
        }

        if ($this->settings['processing_percent'] > 0 || $this->settings['processing_fixed'] > 0) {
            $parts[] = sprintf(
                'processing cost %s%% + %s',
                self::plain($this->settings['processing_percent']),
                self::plain($this->settings['processing_fixed'])
            );
        }

        // Unlike the options above, this one applies to some orders only.
        if ($free_shipping_cost > 0) {
            $parts[] = 'free-shipping cost ' . self::plain($free_shipping_cost);
        }

        return empty($parts) ? '' : 'Order values: ' . implode('; ', $parts);
    }

    /**
     * "+23%" or "-0.5 fixed".
     *
     * @param array{type: string, value: float} $adjustment
     */
    private static function describe_adjustment(array $adjustment): string {
        $value = ($adjustment['value'] > 0 ? '+' : '') . self::plain($adjustment['value']);
        return 'percent' === $adjustment['type'] ? $value . '%' : $value . ' fixed';
    }

    /**
     * A number without trailing zeros, whatever the server locale.
     */
    private static function plain(float $number): string {
        $text = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
        return '' === $text || '-' === $text ? '0' : $text;
    }

    /**
     * Apply a percentage or fixed-amount adjustment.
     *
     * @param array{type: string, value: float} $adjustment
     */
    private static function adjust(float $amount, array $adjustment): float {
        if ('percent' === $adjustment['type']) {
            return $amount * (1 + $adjustment['value'] / 100);
        }
        if ('fixed' === $adjustment['type']) {
            return $amount + $adjustment['value'];
        }
        return $amount;
    }

    /**
     * One of the allowed values, or the first of them (the default).
     *
     * @param mixed    $value
     * @param string[] $allowed
     */
    private static function choice($value, array $allowed): string {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $allowed[0];
    }

    /**
     * A percentage or fixed-amount adjustment. A zero adjustment is no adjustment.
     *
     * @param mixed $raw
     * @return array{type: string, value: float}
     */
    private static function adjustment($raw): array {
        $none = ['type' => 'none', 'value' => 0.0];
        if (!is_array($raw)) {
            return $none;
        }

        $type = self::choice($raw['type'] ?? null, self::ADJUST_TYPES);
        if ('none' === $type) {
            return $none;
        }

        $value = self::number($raw['value'] ?? 0);
        $value = 'percent' === $type
            ? self::clamp($value, self::PERCENT_MIN, self::PERCENT_MAX)
            : self::clamp($value, -self::AMOUNT_MAX, self::AMOUNT_MAX);

        return 0.0 === $value ? $none : ['type' => $type, 'value' => $value];
    }

    /**
     * A posted number. Accepts a decimal comma; anything else non-numeric is 0.
     *
     * @param mixed $value
     */
    private static function number($value): float {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function clamp(float $value, float $min, float $max): float {
        return round(max($min, min($max, $value)), 4);
    }
}
