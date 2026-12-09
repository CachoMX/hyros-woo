<?php
defined('ABSPATH') || exit;

/**
 * WooCommerce refunds → Hyros.
 *
 * A partial refund with line items is applied to the exact Hyros sales of the
 * refunded products (PUT /sales). Whatever cannot be matched to a sale —
 * shipping, fees, unmapped lines — is recorded order-wide
 * (DELETE /orders/{id}?refundedAmount=).
 *
 * Each refund keeps a progress record in order meta: the amount Hyros has
 * accepted so far, the lines already applied and the retries used. A retry
 * therefore sends only what is still outstanding, never an amount Hyros
 * already has.
 */
class Hyros_Refunds {

    private const RETRY_HOOK = 'hyros_woo_retry_refund';

    /** Lock scope and lifetime: one refund per order is reported at a time. */
    private const LOCK_SCOPE = 'refund';
    private const LOCK_TTL   = 300;

    /** Delay before trying again when another request holds the order's refund lock. */
    private const LOCK_RETRY_DELAY = 60;

    /**
     * Track a full or partial refund.
     *
     * Hooked to woocommerce_order_partially_refunded (2 args, $refund_id set),
     * woocommerce_order_status_refunded (1 arg, $refund_id = 0) and the
     * hyros_woo_retry_refund cron event.
     *
     * @param int $order_id
     * @param int $refund_id WC_Order_Refund ID for partial refunds; 0 for full.
     * @return bool True when the refund is fully recorded in Hyros (or there was
     *              nothing to record). False when it is queued, scheduled for a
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
            // Another request is reporting a refund for this order right now.
            self::schedule_retry($order_id, $refund_id, self::LOCK_RETRY_DELAY);
            return false;
        }

        try {
            // Re-read the order: another request may have recorded a refund while we waited.
            $fresh = wc_get_order($order_id);
            return self::process_refund($fresh ? $fresh : $order, $refund_id);
        } finally {
            Hyros_Tracker::release_order_lock($order_id, self::LOCK_SCOPE);
        }
    }

    /**
     * Send whatever is still outstanding for one refund and persist the result.
     */
    private static function process_refund(\WC_Order $order, int $refund_id): bool {
        $order_id  = (int) $order->get_id();
        $processed = self::get_processed_refund_ids($order);
        if ($refund_id > 0 && in_array($refund_id, $processed, true)) {
            return true;
        }

        $api = Hyros_Tracker::get_api();
        if (null === $api) {
            return false;
        }

        $already_refunded = (float) $order->get_meta('_hyros_refunded_total', true);
        $all_progress     = self::get_all_progress($order);
        $progress         = $all_progress[$refund_id] ?? ['applied' => 0.0, 'lines' => [], 'attempts' => 0];

        $refund = $refund_id > 0 ? wc_get_order($refund_id) : null;
        if ($refund instanceof \WC_Order_Refund) {
            // Partial refund: this refund's own amount, minus what earlier attempts recorded.
            $outstanding = abs((float) $refund->get_total()) - $progress['applied'];
        } else {
            // Full refund: everything WooCommerce has refunded that Hyros has not been told about.
            $refund      = null;
            $outstanding = (float) $order->get_total_refunded() - $already_refunded;
        }
        $outstanding = self::money($outstanding);
        if ($outstanding <= 0) {
            return true;
        }

        $final_attempt = $progress['attempts'] >= Hyros_Tracker::MAX_RETRIES;

        $outcome = null !== $refund
            ? self::send_partial_refund($api, $order, $refund, $outstanding, $progress['lines'], $final_attempt)
            : self::send_order_level($api, $order_id, $outstanding);

        $applied   = self::money($outcome['applied']);
        $remaining = self::money($outstanding - $applied);

        if ($applied > 0) {
            $order->update_meta_data('_hyros_refunded_total', (string) self::money($already_refunded + $applied));
            $order->update_meta_data('_hyros_last_refund_at', gmdate('c'));
        }

        $log_meta = [
            'request_id' => implode(', ', array_filter($outcome['request_ids'])),
            'total'      => (string) $applied,
            'currency'   => $order->get_currency(),
        ];

        if ($remaining <= 0) {
            if ($refund_id > 0) {
                $processed[] = $refund_id;
                unset($all_progress[$refund_id]);
            } else {
                // The delta covered every refund of the order, including any
                // partial refund that was still waiting for a retry.
                $processed    = array_merge($processed, self::get_refund_ids($order));
                $all_progress = [];
            }
            $order->update_meta_data('_hyros_refund_event_ids', array_values(array_unique($processed)));
            self::save_all_progress($order, $all_progress);
            $order->save();

            Hyros_Logger::log($order_id, 'refund_tracked', self::describe($outcome), '', $log_meta);
            return true;
        }

        // Part of the refund is still owed to Hyros.
        $progress['applied'] = self::money($progress['applied'] + $applied);
        $progress['lines']   = array_values(array_unique(array_merge($progress['lines'], $outcome['lines'])));

        $will_retry = $outcome['retryable'] && !$final_attempt;
        $delay      = 0;
        if ($will_retry) {
            $delay = Hyros_Tracker::get_retry_delay_from_result($progress['attempts'], $outcome);
            $progress['attempts']++;
        }

        $all_progress[$refund_id] = $progress;
        self::save_all_progress($order, $all_progress);
        $order->save();

        $reason   = implode(' | ', array_unique(array_filter($outcome['errors'])));
        $currency = $order->get_currency();

        if ($will_retry) {
            self::schedule_retry($order_id, $refund_id, $delay);
            Hyros_Logger::log(
                $order_id,
                'refund_retry_scheduled',
                sprintf(
                    '%s %s of this refund not recorded yet (%s). Retry %d/%d in %ds.',
                    number_format($remaining, 2),
                    $currency,
                    $reason,
                    $progress['attempts'],
                    Hyros_Tracker::MAX_RETRIES,
                    $delay
                ),
                '',
                $applied > 0 ? $log_meta : []
            );
            return false;
        }

        Hyros_Logger::log(
            $order_id,
            'refund_failed',
            sprintf(
                '%s %s of this refund could not be recorded in Hyros: %s',
                number_format($remaining, 2),
                $currency,
                $reason
            ),
            '',
            $applied > 0 ? $log_meta : []
        );
        return false;
    }

    /**
     * Report a partial refund at the sale (product) level.
     *
     * Lines are matched to the order's Hyros sales by product tag. A line whose
     * sale-level call fails with a transient error is left for the retry so it
     * still lands on the right product; everything else that cannot be applied
     * to a sale goes out order-wide. On the final attempt nothing is deferred:
     * the whole outstanding amount is recorded order-wide instead of being lost.
     *
     * @param Hyros_API        $api
     * @param \WC_Order        $order
     * @param \WC_Order_Refund $refund
     * @param float            $outstanding   Amount of this refund Hyros does not have yet.
     * @param int[]            $applied_lines Refund line keys already applied by earlier attempts.
     * @param bool             $final_attempt True when no further retry will be scheduled.
     * @return array Outcome, see new_outcome().
     */
    private static function send_partial_refund(
        Hyros_API $api,
        \WC_Order $order,
        \WC_Order_Refund $refund,
        float $outstanding,
        array $applied_lines,
        bool $final_attempt
    ): array {
        $order_id = (int) $order->get_id();

        $item_level_enabled = (bool) apply_filters('hyros_woo_item_level_refunds', true, $order, $refund);
        $pending_lines      = [];
        if ($item_level_enabled) {
            foreach (self::collect_refund_lines($order, $refund) as $key => $line) {
                if (!in_array($key, $applied_lines, true)) {
                    $pending_lines[$key] = $line;
                }
            }
        }

        // Amount-only refund, or only the shipping/fee remainder is left.
        if (empty($pending_lines)) {
            return self::send_order_level($api, $order_id, $outstanding);
        }

        $lookup = self::resolve_order_sales($api, $order);
        if (!$lookup['success']) {
            if ($lookup['retryable'] && !$final_attempt) {
                return self::deferred_outcome($lookup['error'], $lookup['retry_after']);
            }
            // Missing API role, or out of retries — record it order-wide.
            return self::send_order_level($api, $order_id, $outstanding);
        }

        $sales_by_tag = $lookup['sales'];
        if (empty($sales_by_tag)) {
            if (!$final_attempt) {
                // Hyros creates orders asynchronously; the sales are not there yet.
                return self::deferred_outcome(__('Hyros sales not ingested yet.', 'hyros-woo'), 0);
            }
            return self::send_order_level($api, $order_id, $outstanding);
        }

        $outcome     = self::new_outcome();
        $deferred    = 0.0;
        $refund_date = gmdate('c');
        $currency    = $order->get_currency();

        foreach ($pending_lines as $key => $line) {
            // The cash the customer actually got back for this line. Hyros sale
            // prices include the distributed shipping share, so refunding a sale
            // WITHOUT an explicit amount would refund item + shipping even when
            // the shipping was not returned. Always send the exact amount.
            $cash = min($line['cash'], self::money($outstanding - $outcome['applied'] - $deferred));
            if ($cash <= 0) {
                continue;
            }

            $sale = self::take_unrefunded_sale($sales_by_tag, $line['tag']);
            if (null === $sale) {
                continue; // No un-refunded sale for this product — the remainder covers it.
            }

            $result = $api->refund_sales([$sale['id']], $cash, $refund_date);
            if ($result['success']) {
                $outcome['applied']      += $cash;
                $outcome['lines'][]       = $key;
                $outcome['request_ids'][] = $result['request_id'];
                $outcome['details'][]     = sprintf(
                    '%s (%s%s %s)',
                    $line['name'],
                    $line['qty'] >= $sale['quantity'] ? 'full line, ' : 'partial, ',
                    number_format($cash, 2),
                    $currency
                );
                continue;
            }

            $outcome['errors'][] = $result['error'];
            if (!empty($result['retryable']) && !$final_attempt) {
                // Keep this line for the retry so it still lands on its own sale.
                $deferred              += $cash;
                $outcome['retryable']   = true;
                $outcome['retry_after'] = max($outcome['retry_after'], (int) ($result['retry_after'] ?? 0));
            }
            // A rejected call (or the final attempt) falls into the remainder below.
        }

        // Shipping, fees, lines without a matching sale and rejected lines — order-wide.
        $remainder = self::money($outstanding - $outcome['applied'] - $deferred);
        if ($remainder > 0) {
            $rest = self::send_order_level($api, $order_id, $remainder);

            $outcome['applied']    += $rest['applied'];
            $outcome['request_ids'] = array_merge($outcome['request_ids'], $rest['request_ids']);
            $outcome['errors']      = array_merge($outcome['errors'], $rest['errors']);
            $outcome['retryable']   = $outcome['retryable'] || $rest['retryable'];
            $outcome['retry_after'] = max($outcome['retry_after'], $rest['retry_after']);
            if ($rest['applied'] > 0) {
                $outcome['details'][] = sprintf('remainder %s %s order-level', number_format($remainder, 2), $currency);
            }
        }

        return $outcome;
    }

    /**
     * Record an amount against the whole order (DELETE /orders/{id}?refundedAmount=).
     * Hyros spreads it evenly across the order's sales.
     *
     * @return array Outcome, see new_outcome().
     */
    private static function send_order_level(Hyros_API $api, int $order_id, float $amount): array {
        $outcome = self::new_outcome();
        $result  = $api->send_refund((string) $order_id, $amount);

        if ($result['success']) {
            $outcome['applied']       = $amount;
            $outcome['request_ids'][] = $result['request_id'] ?? '';
            return $outcome;
        }

        $outcome['errors'][]    = $result['error'] ?? '';
        $outcome['retryable']   = !empty($result['retryable']);
        $outcome['retry_after'] = (int) ($result['retry_after'] ?? 0);
        return $outcome;
    }

    /**
     * Result of one attempt at a refund.
     *
     * @return array{applied: float, lines: int[], request_ids: string[], details: string[], errors: string[], retryable: bool, retry_after: int}
     *         applied     Amount Hyros accepted in this attempt.
     *         lines       Refund line keys applied at sale level in this attempt.
     *         retryable   True when what is left failed for a transient reason.
     *         retry_after Seconds Hyros asked us to wait (0 when it did not say).
     */
    private static function new_outcome(): array {
        return [
            'applied'     => 0.0,
            'lines'       => [],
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
     * Activity-log text for a refund Hyros fully accepted.
     */
    private static function describe(array $outcome): string {
        if (!empty($outcome['lines'])) {
            return sprintf(
                /* translators: list of refunded products */
                __('Sale-level refund: %s', 'hyros-woo'),
                implode(', ', $outcome['details'])
            );
        }

        $request_ids = implode(', ', array_filter($outcome['request_ids']));
        return '' !== $request_ids
            ? 'Request ID: ' . $request_ids
            : __('Refund accepted by Hyros.', 'hyros-woo');
    }

    /**
     * Extract the product lines of a WC refund, matched back to the original
     * order lines so the Hyros product tag can be rebuilt identically to the
     * one sent at sale time.
     *
     * @param \WC_Order        $order
     * @param \WC_Order_Refund $refund
     * @return array<int, array{tag: string, name: string, qty: int, cash: float}>
     *         Keyed by the refund line's item id. `cash` is the amount returned
     *         to the customer for the line, tax included.
     */
    private static function collect_refund_lines(\WC_Order $order, \WC_Order_Refund $refund): array {
        $order_items = $order->get_items();

        // Fallback for refund lines that do not reference their original line.
        $by_product = [];
        foreach ($order_items as $item) {
            $by_product[self::product_key($item)] = $item;
        }

        $lines = [];
        foreach ($refund->get_items() as $key => $refund_item) {
            /** @var WC_Order_Item_Product $refund_item */
            $qty  = abs((int) $refund_item->get_quantity());
            $net  = abs((float) $refund_item->get_total());
            $cash = self::money($net + abs((float) $refund_item->get_total_tax()));
            if ($cash <= 0) {
                continue;
            }

            // WooCommerce stores the original line's item id on each refund line.
            // Matching on it keeps two lines of the same product apart.
            $original_id = (int) $refund_item->get_meta('_refunded_item_id', true);
            $source      = $original_id > 0 && isset($order_items[$original_id])
                ? $order_items[$original_id]
                : ($by_product[self::product_key($refund_item)] ?? null);

            if (null !== $source) {
                // Gross pre-discount unit price, exactly as send_sale() computes it.
                $source_qty = (int) $source->get_quantity();
                $subtotal   = (float) $source->get_subtotal();
                $unit       = $source_qty > 0 ? round($subtotal / $source_qty, 4) : $subtotal;
            } else {
                $source = $refund_item;
                $unit   = $qty > 0 ? round($net / $qty, 4) : $net;
            }

            $lines[(int) $key] = [
                'tag'  => Hyros_Tracker::build_product_tag($source, $unit),
                'name' => $refund_item->get_name(),
                'qty'  => $qty,
                'cash' => $cash,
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
     * Fetch this order's sales from Hyros, grouped by product tag.
     *
     * @param Hyros_API $api
     * @param \WC_Order $order
     * @return array{success: bool, sales: array<string, array<int, array{id: string, quantity: int, refunded: float}>>, error: string, retryable: bool, retry_after: int}
     *         `sales` is keyed by tag_key() of the product tag. It is empty when the lead has no sales for this order yet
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
        $by_tag   = [];
        foreach ($lookup['sales'] as $sale) {
            if (!is_array($sale) || (string) ($sale['orderId'] ?? '') !== $order_id) {
                continue;
            }
            $tag = (string) ($sale['product']['tag'] ?? '');
            $id  = (string) ($sale['id'] ?? '');
            if ('' === $tag || '' === $id) {
                continue;
            }
            $by_tag[self::tag_key($tag)][] = [
                'id'       => $id,
                'quantity' => (int) ($sale['quantity'] ?? 1),
                'refunded' => (float) ($sale['price']['refunded'] ?? 0),
            ];
        }

        return ['success' => true, 'sales' => $by_tag, 'error' => '', 'retryable' => false, 'retry_after' => 0];
    }

    /**
     * Take the first sale of a product that has no refund recorded yet, so two
     * refunds of the same product never land on the same sale.
     *
     * A sale that already carries a refund is never reused: whether
     * PUT /sales?refundedAmount replaces or adds to the recorded amount is not
     * documented, so a second refund of that product goes out order-wide.
     *
     * @param array  $sales_by_tag Modified in place: the returned sale is removed.
     * @param string $tag
     * @return array{id: string, quantity: int, refunded: float}|null
     */
    private static function take_unrefunded_sale(array &$sales_by_tag, string $tag): ?array {
        $key = self::tag_key($tag);
        foreach ($sales_by_tag[$key] ?? [] as $index => $sale) {
            if ($sale['refunded'] <= 0) {
                unset($sales_by_tag[$key][$index]);
                return $sale;
            }
        }
        return null;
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
     * Schedule a one-shot cron run of handle_refund() for this refund.
     */
    private static function schedule_retry(int $order_id, int $refund_id, int $delay): void {
        $args = [$order_id, $refund_id];
        if (wp_next_scheduled(self::RETRY_HOOK, $args)) {
            return;
        }
        wp_schedule_single_event(time() + $delay, self::RETRY_HOOK, $args);
    }

    /**
     * Queue refund events that happen before sale tracking succeeds.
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
     * Send the refunds that were queued while the sale was not tracked yet.
     * Called once sale tracking succeeds. From here on each refund owns its
     * own retries, so the queue is emptied whatever the outcome.
     */
    public static function flush_pending_refunds(\WC_Order $order): void {
        $pending = $order->get_meta('_hyros_pending_refunds', true);
        if (empty($pending) || !is_array($pending)) {
            return;
        }

        $order->delete_meta_data('_hyros_pending_refunds');
        $order->save();

        foreach ($pending as $entry) {
            self::handle_refund((int) $order->get_id(), isset($entry['refund_id']) ? (int) $entry['refund_id'] : 0);
        }
    }

    /**
     * @return int[] IDs of the WC refunds already fully recorded in Hyros.
     */
    private static function get_processed_refund_ids(\WC_Order $order): array {
        $processed = $order->get_meta('_hyros_refund_event_ids', true);
        return is_array($processed) ? array_map('intval', $processed) : [];
    }

    /**
     * @return int[] IDs of every WC refund of the order.
     */
    private static function get_refund_ids(\WC_Order $order): array {
        $ids = [];
        foreach ($order->get_refunds() as $refund) {
            $ids[] = (int) $refund->get_id();
        }
        return $ids;
    }

    /**
     * Progress of the refunds that are not fully recorded yet.
     *
     * @return array<int, array{applied: float, lines: int[], attempts: int}> Keyed by refund id (0 = full refund).
     */
    private static function get_all_progress(\WC_Order $order): array {
        $stored = $order->get_meta('_hyros_refund_progress', true);
        if (!is_array($stored)) {
            return [];
        }

        $progress = [];
        foreach ($stored as $refund_id => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $progress[(int) $refund_id] = [
                'applied'  => (float) ($entry['applied'] ?? 0),
                'lines'    => array_map('intval', is_array($entry['lines'] ?? null) ? $entry['lines'] : []),
                'attempts' => (int) ($entry['attempts'] ?? 0),
            ];
        }
        return $progress;
    }

    private static function save_all_progress(\WC_Order $order, array $progress): void {
        if (empty($progress)) {
            $order->delete_meta_data('_hyros_refund_progress');
            return;
        }
        $order->update_meta_data('_hyros_refund_progress', $progress);
    }

    /**
     * Round to the store's currency precision so float noise never shows up
     * as a phantom remainder.
     */
    private static function money(float $amount): float {
        $decimals = function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2;
        return round($amount, max(2, $decimals));
    }
}
