<?php
defined('ABSPATH') || exit;

/**
 * WooCommerce refunds → Hyros.
 *
 * Hyros stores a refund as an absolute amount, not a running sum (verified
 * against the live API, 2026-12-09):
 *
 *  - PUT /sales?ids={id}&isRefunded=true&refundedAmount=X sets that sale's
 *    refunded amount to X. A second call replaces the first.
 *  - DELETE /orders/{id}?refundedAmount=X sets the whole order's refunded
 *    amount to X, split across its sales in proportion to their price. It
 *    overwrites whatever each sale had, including sale-level refunds.
 *  - DELETE /orders/{id} without an amount refunds every sale in full.
 *
 * Hyros also spreads an order's shipping evenly into the price of its sales,
 * so a sale's price is the most that can be refunded on it.
 *
 * So a refund is never sent as "this event's amount". Every run works out
 * what each Hyros sale of the order should show for everything WooCommerce
 * has refunded so far, and sets the sales that differ. Running it twice is
 * harmless, which is also what makes retries safe.
 */
class Hyros_Refunds {

    private const RETRY_HOOK = 'hyros_woo_retry_refund';

    /** Lock scope and lifetime: one refund sync per order at a time. */
    private const LOCK_SCOPE = 'refund';
    private const LOCK_TTL   = 300;

    /** Delay before trying again when another request holds the order's refund lock. */
    private const LOCK_RETRY_DELAY = 60;

    /** Amounts closer than this are the same amount. */
    private const EPSILON = 0.005;

    /**
     * Bring Hyros in line with what WooCommerce has refunded for an order.
     *
     * Hooked to woocommerce_order_partially_refunded, woocommerce_order_status_refunded
     * and the hyros_woo_retry_refund cron event.
     *
     * @param int $order_id
     * @param int $refund_id The WC refund that triggered the call (0 for a full
     *                       refund or a retry). Only used while the sale is not
     *                       tracked yet; the sync itself always covers every
     *                       refund of the order.
     * @return bool True when Hyros matches WooCommerce (or there is nothing to
     *              record). False when the sync is queued, scheduled for a
     *              retry, or failed.
     */
    public static function handle_refund(int $order_id, int $refund_id = 0): bool {
        $order = wc_get_order($order_id);
        if (!$order) {
            return false;
        }

        // Only report refunds for orders that were previously tracked.
        if (!Hyros_Tracker::is_sale_tracked($order)) {
            self::queue_pending_refund($order, $refund_id);
            return false;
        }

        if (!Hyros_Tracker::acquire_order_lock($order_id, self::LOCK_SCOPE, self::LOCK_TTL)) {
            // Another request is syncing this order's refunds right now.
            self::schedule_retry($order_id, self::LOCK_RETRY_DELAY);
            return false;
        }

        try {
            // Re-read the order: another request may have synced it while we waited.
            $fresh = wc_get_order($order_id);
            return self::process_refund($fresh ? $fresh : $order);
        } finally {
            Hyros_Tracker::release_order_lock($order_id, self::LOCK_SCOPE);
        }
    }

    /**
     * Sync the order's refunded total to Hyros and persist the result.
     */
    private static function process_refund(\WC_Order $order): bool {
        $order_id = (int) $order->get_id();
        $total    = self::money((float) $order->get_total());
        $refunded = self::money((float) $order->get_total_refunded());
        $recorded = (float) $order->get_meta('_hyros_refunded_total', true);
        $attempts = (int) $order->get_meta('_hyros_refund_attempts', true);

        // A "refunded" status is a full refund even when WooCommerce has not
        // written its refund record yet.
        $is_full = 'refunded' === $order->get_status()
            || ($total > 0 && $refunded >= $total - self::EPSILON);
        $target  = $is_full ? max($total, $refunded) : $refunded;

        if ($target <= 0) {
            return true;
        }
        // Hyros already shows this total and no retry is pending.
        if (0 === $attempts && abs($target - $recorded) < self::EPSILON) {
            return true;
        }

        $api = Hyros_Tracker::get_api();
        if (null === $api) {
            return false;
        }

        $final_attempt = $attempts >= Hyros_Tracker::MAX_RETRIES;
        $outcome       = $is_full
            ? self::refund_whole_order($api, $order_id)
            : self::sync_refunds($api, $order, $target, $final_attempt);
        $currency      = $order->get_currency();

        if ($outcome['synced']) {
            $order->update_meta_data('_hyros_refunded_total', (string) $target);
            $order->update_meta_data('_hyros_last_refund_at', gmdate('c'));
            $order->delete_meta_data('_hyros_refund_attempts');
            $order->save();

            Hyros_Logger::log(
                $order_id,
                'refund_tracked',
                self::describe($outcome),
                '',
                [
                    'request_id' => implode(', ', array_filter($outcome['request_ids'])),
                    'total'      => (string) $target,
                    'currency'   => $currency,
                ]
            );
            return true;
        }

        $reason = implode(' | ', array_unique(array_filter($outcome['errors'])));

        if ($outcome['retryable'] && !$final_attempt) {
            $delay = Hyros_Tracker::get_retry_delay_from_result($attempts, $outcome);
            $order->update_meta_data('_hyros_refund_attempts', $attempts + 1);
            $order->save();
            self::schedule_retry($order_id, $delay);

            Hyros_Logger::log(
                $order_id,
                'refund_retry_scheduled',
                sprintf(
                    'Refunded total %s %s not fully recorded yet (%s). Retry %d/%d in %ds.',
                    number_format($target, 2),
                    $currency,
                    $reason,
                    $attempts + 1,
                    Hyros_Tracker::MAX_RETRIES,
                    $delay
                )
            );
            return false;
        }

        Hyros_Logger::log(
            $order_id,
            'refund_failed',
            sprintf(
                'Refunded total %s %s could not be recorded in Hyros: %s',
                number_format($target, 2),
                $currency,
                $reason
            )
        );
        return false;
    }

    /**
     * Set every Hyros sale of a partly refunded order to the amount it should show.
     *
     * Refunded product lines land on their own sale. The rest of the refunded
     * total (shipping, fees, amount-only refunds, lines without a matching
     * sale) is spread evenly over the order's sales, the same way Hyros
     * spreads the order's shipping into the sale prices.
     *
     * The order-level call is only a fallback: it records the right total but
     * splits it by price across every product, and it overwrites sale-level
     * amounts. It is used when the sales cannot be resolved or a sale-level
     * call is rejected, and never alongside sale-level calls.
     *
     * @param Hyros_API $api
     * @param \WC_Order $order
     * @param float     $target        Everything WooCommerce has refunded for the order.
     * @param bool      $final_attempt True when no further retry will be scheduled.
     * @return array Outcome, see new_outcome().
     */
    private static function sync_refunds(Hyros_API $api, \WC_Order $order, float $target, bool $final_attempt): array {
        $order_id = (int) $order->get_id();

        $item_level_enabled = (bool) apply_filters('hyros_woo_item_level_refunds', true, $order);
        $lines              = $item_level_enabled ? self::collect_refunded_lines($order) : [];

        // Only amount-only refunds so far: nothing to attribute to a product.
        if (empty($lines)) {
            return self::set_order_total($api, $order_id, $target);
        }

        $lookup = self::resolve_order_sales($api, $order);
        if (!$lookup['success']) {
            if ($lookup['retryable'] && !$final_attempt) {
                return self::deferred_outcome($lookup['error'], $lookup['retry_after']);
            }
            // Missing API role, or out of retries — record the total order-wide.
            return self::set_order_total($api, $order_id, $target);
        }

        $sales = $lookup['sales'];
        if (empty($sales)) {
            if (!$final_attempt) {
                // Hyros creates orders asynchronously; the sales are not there yet.
                return self::deferred_outcome(__('Hyros sales not ingested yet.', 'hyros-woo'), 0);
            }
            return self::set_order_total($api, $order_id, $target);
        }

        $desired = self::desired_refunds($sales, $lines, $target);

        // A sale that should show no refund but already has one (left by an
        // earlier order-level split) cannot be cleared at sale level. Setting
        // the order total replaces every sale's amount, so nothing is counted twice.
        foreach ($sales as $sale) {
            if ($desired[$sale['id']] <= 0 && $sale['refunded'] > self::EPSILON) {
                return self::set_order_total($api, $order_id, $target);
            }
        }

        $outcome     = self::new_outcome();
        $refund_date = gmdate('c');
        $currency    = $order->get_currency();
        $rejected    = false;

        foreach ($sales as $sale) {
            $want = $desired[$sale['id']];
            if ($want <= 0 || abs($want - $sale['refunded']) < self::EPSILON) {
                continue; // Nothing to refund on this sale, or Hyros already shows it.
            }

            $result = $api->refund_sales([$sale['id']], $want, $refund_date);
            if ($result['success']) {
                $outcome['request_ids'][] = $result['request_id'];
                $outcome['details'][]     = sprintf('%s %s %s', $sale['name'], number_format($want, 2), $currency);
                continue;
            }

            $outcome['errors'][] = $result['error'];
            if (!empty($result['retryable'])) {
                $outcome['retryable']   = true;
                $outcome['retry_after'] = max($outcome['retry_after'], (int) ($result['retry_after'] ?? 0));
            } else {
                $rejected = true;
            }
        }

        if (empty($outcome['errors'])) {
            $outcome['synced'] = true;
            $outcome['level']  = 'sale';
            return $outcome;
        }

        // A transient failure is retried: the amounts are absolute, so sending
        // them again is harmless and keeps each refund on its own product.
        if ($outcome['retryable'] && !$rejected && !$final_attempt) {
            return $outcome;
        }

        // A sale-level call was rejected, or retries ran out: at least record
        // the right total. This replaces the per-product split.
        $fallback           = self::set_order_total($api, $order_id, $target);
        $fallback['errors'] = array_merge($outcome['errors'], $fallback['errors']);
        return $fallback;
    }

    /**
     * Work out the refunded amount each Hyros sale should show.
     *
     * No sale is ever set above its own price: Hyros cannot give back more
     * income than it recorded. When WooCommerce refunded more than that (for
     * example tax that was never sent to Hyros), every sale ends up fully
     * refunded and the difference is left out.
     *
     * @param array $sales  The order's sales: id, tag_key, price, refunded, name.
     * @param array $lines  Refunded product lines: tag, cash (cumulative over every refund).
     * @param float $target Everything refunded for the order.
     * @return array<string, float> Sale id => refunded amount.
     */
    private static function desired_refunds(array $sales, array $lines, float $target): array {
        $desired = [];
        $room    = [];
        foreach ($sales as $sale) {
            $desired[$sale['id']] = 0.0;
            $room[$sale['id']]    = $sale['price'];
        }
        $rest = $target;

        // 1. Each refunded line goes to its own sale. Two lines with the same
        //    tag take two different sales, in order.
        $taken = [];
        foreach ($lines as $line) {
            $key = self::tag_key($line['tag']);
            foreach ($sales as $sale) {
                $id = $sale['id'];
                if ($sale['tag_key'] !== $key || isset($taken[$id])) {
                    continue;
                }
                $taken[$id]    = true;
                $give          = max(0.0, min($line['cash'], $room[$id], $rest));
                $desired[$id] += $give;
                $room[$id]    -= $give;
                $rest         -= $give;
                break;
            }
        }

        // 2. Whatever is left (shipping, fees, amount-only refunds, unmatched
        //    lines) is spread evenly over the sales that still have room.
        while ($rest > self::EPSILON) {
            $open = [];
            foreach ($room as $id => $left) {
                if ($left > self::EPSILON) {
                    $open[] = $id;
                }
            }
            if (empty($open)) {
                break; // Every sale is fully refunded.
            }

            $share = $rest / count($open);
            foreach ($open as $id) {
                $give          = min($share, $room[$id]);
                $desired[$id] += $give;
                $room[$id]    -= $give;
                $rest         -= $give;
            }
        }

        // Round, then settle the rounding difference on one sale so the
        // amounts add up to exactly what was assigned.
        $assigned = $target - max(0.0, $rest);
        foreach ($desired as $id => $amount) {
            $desired[$id] = self::money($amount);
        }
        $difference = self::money($assigned - array_sum($desired));
        if (abs($difference) > 0) {
            $pick = null;
            foreach ($sales as $sale) {
                $id = $sale['id'];
                // Adding goes to the sale with the most room, removing to the largest amount.
                $score = $difference > 0 ? $sale['price'] - $desired[$id] : $desired[$id];
                if (null === $pick || $score > $pick['score']) {
                    $pick = ['id' => $id, 'score' => $score];
                }
            }
            $desired[$pick['id']] = self::money($desired[$pick['id']] + $difference);
        }

        return $desired;
    }

    /**
     * Refund the whole order (DELETE /orders/{id} without an amount): Hyros
     * marks every sale of the order as fully refunded, whatever it had before.
     *
     * @return array Outcome, see new_outcome().
     */
    private static function refund_whole_order(Hyros_API $api, int $order_id): array {
        $outcome = self::order_call_outcome($api->send_refund((string) $order_id));
        if ($outcome['synced']) {
            $outcome['level'] = 'full';
        }
        return $outcome;
    }

    /**
     * Set the order's total refunded amount (DELETE /orders/{id}?refundedAmount=).
     * Hyros splits it across the order's sales in proportion to their price.
     *
     * @return array Outcome, see new_outcome().
     */
    private static function set_order_total(Hyros_API $api, int $order_id, float $total): array {
        return self::order_call_outcome($api->send_refund((string) $order_id, $total));
    }

    /**
     * Outcome of one DELETE /orders call.
     */
    private static function order_call_outcome(array $result): array {
        $outcome = self::new_outcome();

        if ($result['success']) {
            $outcome['synced']        = true;
            $outcome['level']         = 'order';
            $outcome['request_ids'][] = $result['request_id'] ?? '';
            return $outcome;
        }

        $outcome['errors'][]    = $result['error'] ?? '';
        $outcome['retryable']   = !empty($result['retryable']);
        $outcome['retry_after'] = (int) ($result['retry_after'] ?? 0);
        return $outcome;
    }

    /**
     * Result of one sync attempt.
     *
     * @return array{synced: bool, level: string, request_ids: string[], details: string[], errors: string[], retryable: bool, retry_after: int}
     *         synced      True when Hyros now matches WooCommerce.
     *         level       'sale', 'order' or 'full': how the amounts were recorded.
     *         retryable   True when the failure was transient.
     *         retry_after Seconds Hyros asked us to wait (0 when it did not say).
     */
    private static function new_outcome(): array {
        return [
            'synced'      => false,
            'level'       => '',
            'request_ids' => [],
            'details'     => [],
            'errors'      => [],
            'retryable'   => false,
            'retry_after' => 0,
        ];
    }

    /**
     * Outcome for an attempt that sent nothing and should be tried again later.
     */
    private static function deferred_outcome(string $reason, int $retry_after): array {
        $outcome                = self::new_outcome();
        $outcome['errors'][]    = $reason;
        $outcome['retryable']   = true;
        $outcome['retry_after'] = $retry_after;
        return $outcome;
    }

    /**
     * Activity-log text for a sync Hyros fully accepted.
     */
    private static function describe(array $outcome): string {
        if ('sale' === $outcome['level']) {
            return empty($outcome['details'])
                ? __('Hyros already showed the refunded amounts.', 'hyros-woo')
                : sprintf(
                    /* translators: list of products with their refunded amount */
                    __('Sale-level refund: %s', 'hyros-woo'),
                    implode(', ', $outcome['details'])
                );
        }

        $text        = 'full' === $outcome['level']
            ? __('Full refund: every sale of the order.', 'hyros-woo')
            : __('Order-level refund: the total is split across the order\'s sales.', 'hyros-woo');
        $request_ids = implode(', ', array_filter($outcome['request_ids']));
        return '' !== $request_ids ? $text . ' Request ID: ' . $request_ids : $text;
    }

    /**
     * The order's refunded product lines, summed over every refund, each with
     * the Hyros tag rebuilt exactly as it was sent at sale time.
     *
     * @param \WC_Order $order
     * @return array<int, array{tag: string, name: string, cash: float}>
     *         Keyed by the original order line's item id. `cash` is what the
     *         customer got back for the line so far, tax included.
     */
    private static function collect_refunded_lines(\WC_Order $order): array {
        $order_items = $order->get_items();

        // Fallback for refund lines that do not reference their original line.
        $by_product = [];
        foreach ($order_items as $item_id => $item) {
            $by_product[self::product_key($item)] = $item_id;
        }

        $cash = [];
        foreach ($order->get_refunds() as $refund) {
            foreach ($refund->get_items() as $refund_item) {
                /** @var WC_Order_Item_Product $refund_item */
                $amount = abs((float) $refund_item->get_total()) + abs((float) $refund_item->get_total_tax());
                if ($amount <= 0) {
                    continue;
                }

                // WooCommerce stores the original line's item id on each refund
                // line. Matching on it keeps two lines of the same product apart.
                $item_id = (int) $refund_item->get_meta('_refunded_item_id', true);
                if ($item_id <= 0 || !isset($order_items[$item_id])) {
                    $item_id = $by_product[self::product_key($refund_item)] ?? null;
                }
                if (null === $item_id) {
                    continue; // Unknown line — its amount is spread with the rest.
                }

                $cash[$item_id] = ($cash[$item_id] ?? 0.0) + $amount;
            }
        }

        // Order-line order, so two lines with the same tag always pair with the
        // same sales, whichever was refunded first.
        ksort($cash);

        $lines = [];
        foreach ($cash as $item_id => $amount) {
            $item = $order_items[$item_id];
            // Gross pre-discount unit price, exactly as send_sale() computes it.
            $qty      = (int) $item->get_quantity();
            $subtotal = (float) $item->get_subtotal();
            $unit     = $qty > 0 ? round($subtotal / $qty, 4) : $subtotal;

            $lines[$item_id] = [
                'tag'  => Hyros_Tracker::build_product_tag($item, $unit),
                'name' => $item->get_name(),
                'cash' => self::money($amount),
            ];
        }

        return $lines;
    }

    /**
     * Product identity of a line item: the variation when there is one.
     *
     * @param \WC_Order_Item_Product $item
     */
    private static function product_key($item): int {
        return $item->get_variation_id() > 0 ? (int) $item->get_variation_id() : (int) $item->get_product_id();
    }

    /**
     * Fetch this order's sales from Hyros.
     *
     * @param Hyros_API $api
     * @param \WC_Order $order
     * @return array{success: bool, sales: array<int, array{id: string, tag_key: string, name: string, price: float, refunded: float}>, error: string, retryable: bool, retry_after: int}
     *         `sales` is empty when the lead has no sales for this order yet
     *         (not ingested). `success` is false when the lookup itself failed.
     */
    private static function resolve_order_sales(Hyros_API $api, \WC_Order $order): array {
        $failed = ['success' => false, 'sales' => [], 'error' => '', 'retryable' => false, 'retry_after' => 0];

        $email = $order->get_billing_email();
        if (empty($email)) {
            $failed['error'] = __('Order has no billing email.', 'hyros-woo');
            return $failed;
        }

        $lookup = $api->get_sales_for_email($email);
        if (!$lookup['success']) {
            Hyros_Logger::log(
                $order->get_id(),
                'refund_sales_lookup_failed',
                sprintf('GET /sales failed (%d): %s', $lookup['status_code'], $lookup['error'])
            );
            $failed['error']       = $lookup['error'];
            $failed['retryable']   = !empty($lookup['retryable']);
            $failed['retry_after'] = (int) ($lookup['retry_after'] ?? 0);
            return $failed;
        }

        $order_id = (string) $order->get_id();
        $sales    = [];
        foreach ($lookup['sales'] as $sale) {
            if (!is_array($sale) || (string) ($sale['orderId'] ?? '') !== $order_id) {
                continue;
            }
            $id = (string) ($sale['id'] ?? '');
            if ('' === $id) {
                continue;
            }
            $sales[] = [
                'id'       => $id,
                'tag_key'  => self::tag_key((string) ($sale['product']['tag'] ?? '')),
                'name'     => (string) ($sale['product']['name'] ?? $id),
                'price'    => max(0.0, (float) ($sale['price']['price'] ?? 0)),
                'refunded' => (float) ($sale['price']['refunded'] ?? 0),
            ];
        }

        return ['success' => true, 'sales' => $sales, 'error' => '', 'retryable' => false, 'retry_after' => 0];
    }

    /**
     * Comparable form of a product tag.
     *
     * Hyros does not return a tag exactly as it was sent: the decimal point of
     * the price is dropped ("$woocommerce-bracelet-89.42" comes back as
     * "$woocommerce-bracelet-8942"). Comparing letters and digits only keeps
     * the match independent of that normalisation.
     */
    private static function tag_key(string $tag): string {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $tag));
    }

    /**
     * Schedule a one-shot cron run of handle_refund() for this order.
     */
    private static function schedule_retry(int $order_id, int $delay): void {
        $args = [$order_id, 0];
        if (wp_next_scheduled(self::RETRY_HOOK, $args)) {
            return;
        }
        wp_schedule_single_event(time() + $delay, self::RETRY_HOOK, $args);
    }

    /**
     * Remember that a refund happened before sale tracking succeeded.
     */
    private static function queue_pending_refund(\WC_Order $order, int $refund_id): void {
        $pending = $order->get_meta('_hyros_pending_refunds', true);
        if (!is_array($pending)) {
            $pending = [];
        }

        foreach ($pending as $entry) {
            $queued_refund_id = isset($entry['refund_id']) ? (int) $entry['refund_id'] : 0;
            if ($queued_refund_id === $refund_id) {
                return;
            }
        }

        $pending[] = [
            'refund_id' => $refund_id,
            'queued_at' => time(),
        ];
        $order->update_meta_data('_hyros_pending_refunds', $pending);
        $order->save();

        Hyros_Logger::log(
            $order->get_id(),
            'refund_queued',
            $refund_id > 0
                ? sprintf('Queued partial refund #%d until sale is tracked.', $refund_id)
                : __('Queued refund event until sale is tracked.', 'hyros-woo')
        );
    }

    /**
     * Sync the refunds that happened while the sale was not tracked yet.
     * Called once sale tracking succeeds. One sync covers every queued refund.
     */
    public static function flush_pending_refunds(\WC_Order $order): void {
        $pending = $order->get_meta('_hyros_pending_refunds', true);
        if (empty($pending) || !is_array($pending)) {
            return;
        }

        $order->delete_meta_data('_hyros_pending_refunds');
        $order->save();

        self::handle_refund((int) $order->get_id());
    }

    /**
     * Round to the store's currency precision so float noise never shows up
     * as a phantom difference.
     */
    private static function money(float $amount): float {
        $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
        return round($amount, max(2, $decimals));
    }
}
