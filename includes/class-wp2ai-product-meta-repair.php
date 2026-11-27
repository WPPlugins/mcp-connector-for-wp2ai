<?php
/**
 * Removes the postmeta rows that product writes of 0.6.143 and 0.6.144
 * duplicated. Those versions planned a product write on a clone of the
 * product, and WC_Data::__clone() clears the ids of the metas it copies: the
 * save added every meta of the product again, its backups included, so their
 * number doubled with each write until loading the product exhausted PHP's
 * memory.
 *
 * Only the products wp2ai wrote are looked at (those holding
 * _wp2ai_pbk_index, set by every product backup). On each, a row is removed
 * only when an older row of the same product has the same key and exactly
 * the same value, compared byte for byte by the database: the oldest row of
 * each value stays, and a key holding several different values keeps every
 * one of them. Nothing here loads the product through WooCommerce, nor its
 * metas into PHP: the database compares the values, PHP only handles ids.
 *
 * Runs on init until every product is clean, within a time and row budget
 * per request, then never again (option wp2ai_product_meta_repair = done).
 * Any failure is caught and logged: it never stops the request.
 */

if (! defined('ABSPATH')) {
    exit;
}

class WP2AI_Product_Meta_Repair
{
    /** Option holding the state: absent, array('after' => last product done), or 'done'. */
    const OPTION = 'wp2ai_product_meta_repair';

    /** Key every product backup sets on the product it was taken of. */
    const BACKUP_INDEX_META = '_wp2ai_pbk_index';

    /** Rows removed per DELETE. */
    const BATCH = 500;

    /** Budget of one request: seconds, rows removed. */
    const TIME_BUDGET = 8;
    const ROW_BUDGET  = 50000;

    /** Requests that may fail before the repair is given up, logged. */
    const MAX_FAILURES = 5;

    /** Products already cleaned during this request. */
    private static $cleaned = array();

    /**
     * init: one bounded pass while the repair is not done.
     *
     * @return void
     */
    public static function maybe_run()
    {
        try {
            $state = get_option(self::OPTION);
            if ('done' === $state) {
                return;
            }
            $state = is_array($state) ? $state : array();
            // A soft lock: concurrent passes would remove the same rows, never
            // more (the oldest row of a value is never removed), but would
            // only load the database for nothing.
            if (get_transient('wp2ai_product_meta_repair_lock')) {
                return;
            }
            set_transient('wp2ai_product_meta_repair_lock', 1, 2 * self::TIME_BUDGET);
            $state = self::run_pass($state);
            delete_transient('wp2ai_product_meta_repair_lock');
            update_option(self::OPTION, $state, true);
        } catch (\Throwable $e) {
            self::log_failure('pass', 0, $e);
        }
    }

    /**
     * Cleans one product whole, unbounded, when the repair is not done yet:
     * for a route about to load it through WooCommerce.
     *
     * @param int $product_id Product.
     * @return void
     */
    public static function before_product_load($product_id)
    {
        $product_id = (int) $product_id;
        if ($product_id <= 0 || isset(self::$cleaned[$product_id])) {
            return;
        }
        try {
            if ('done' === get_option(self::OPTION)) {
                return;
            }
            $deadline = null;
            $rows     = PHP_INT_MAX;
            self::repair_product($product_id, $deadline, $rows);
        } catch (\Throwable $e) {
            self::log_failure('product', $product_id, $e);
        }
    }

    /**
     * One pass over the products wp2ai wrote, from where the last one
     * stopped.
     *
     * @param array $state State.
     * @return array|string New state, or 'done'.
     */
    private static function run_pass(array $state)
    {
        global $wpdb;
        $after    = isset($state['after']) ? (int) $state['after'] : 0;
        $deadline = microtime(true) + self::TIME_BUDGET;
        $rows     = self::ROW_BUDGET;
        $removed  = isset($state['removed']) ? (int) $state['removed'] : 0;

        while (true) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair, ids only.
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = %s AND p.post_type = 'product' AND pm.post_id > %d ORDER BY pm.post_id ASC LIMIT 100",
                self::BACKUP_INDEX_META,
                $after
            ));
            if ('' !== (string) $wpdb->last_error) {
                return self::failed_state($state, 'list products: ' . $wpdb->last_error);
            }
            if (empty($ids)) {
                if ($removed > 0) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                    error_log(sprintf('wp2ai: duplicated product metas repaired, %d row(s) removed in all.', $removed));
                }
                return 'done';
            }
            foreach ($ids as $product_id) {
                $product_id = (int) $product_id;
                $result     = self::repair_product($product_id, $deadline, $rows);
                if (is_string($result)) {
                    return self::failed_state(array_merge($state, array('after' => $after, 'removed' => $removed)), $result);
                }
                $removed += $result['removed'];
                if (! $result['complete']) {
                    return array('after' => $after, 'removed' => $removed);
                }
                $after = $product_id;
                if (microtime(true) > $deadline || $rows <= 0) {
                    return array('after' => $after, 'removed' => $removed);
                }
            }
        }
    }

    /**
     * Removes the duplicated rows of one product: for each key with several
     * rows, the rows whose value is exactly that of an older row of the same
     * key.
     *
     * @param int        $product_id Product.
     * @param float|null $deadline   microtime() to stop at, null for none.
     * @param int        $rows       Rows still allowed, decremented.
     * @return array{removed: int, complete: bool}|string Result, or the database error.
     */
    private static function repair_product($product_id, $deadline, &$rows)
    {
        global $wpdb;
        $removed = 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair, keys only.
        $keys = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d GROUP BY meta_key HAVING COUNT(*) > 1",
            $product_id
        ));
        if ('' !== (string) $wpdb->last_error) {
            return 'list keys of product ' . $product_id . ': ' . $wpdb->last_error;
        }
        foreach ($keys as $key) {
            $kept = 0;
            while (true) {
                // The oldest row of the key not yet compared: kept, and every
                // later row with exactly its value removed.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair, ids only.
                $kept = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT MIN(meta_id) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_id > %d",
                    $product_id,
                    $key,
                    $kept
                ));
                if ('' !== (string) $wpdb->last_error) {
                    return 'read product ' . $product_id . ': ' . $wpdb->last_error;
                }
                if ($kept <= 0) {
                    break;
                }
                while (true) {
                    if ($rows <= 0 || (null !== $deadline && microtime(true) > $deadline)) {
                        self::clear_caches($product_id, $removed);
                        return array('removed' => $removed, 'complete' => false);
                    }
                    // Compared as bytes, NULL-safe: never by the column's
                    // collation, which would match "A" and "a".
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair, ids only.
                    $dups = $wpdb->get_col($wpdb->prepare(
                        "SELECT d.meta_id FROM {$wpdb->postmeta} d INNER JOIN {$wpdb->postmeta} k ON k.meta_id = %d
                         WHERE d.post_id = %d AND d.meta_key = k.meta_key AND d.meta_id > k.meta_id
                           AND CAST(d.meta_value AS BINARY) <=> CAST(k.meta_value AS BINARY)
                         ORDER BY d.meta_id ASC LIMIT %d",
                        $kept,
                        $product_id,
                        min(self::BATCH, $rows)
                    ));
                    if ('' !== (string) $wpdb->last_error) {
                        return 'compare product ' . $product_id . ': ' . $wpdb->last_error;
                    }
                    if (empty($dups)) {
                        break;
                    }
                    $dups         = array_map('intval', $dups);
                    $placeholders = implode(',', array_fill(0, count($dups), '%d'));
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a %d list built by array_fill() from a count, never from data; every id goes through prepare().
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair, ids only.
                    $done = $wpdb->query($wpdb->prepare(
                        "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_id IN ($placeholders)",
                        array_merge(array((int) $product_id), $dups)
                    ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                    if (false === $done) {
                        return 'remove rows of product ' . $product_id . ': ' . $wpdb->last_error;
                    }
                    $removed += (int) $done;
                    $rows    -= count($dups);
                }
            }
        }
        self::clear_caches($product_id, $removed);
        self::$cleaned[$product_id] = true;
        return array('removed' => $removed, 'complete' => true);
    }

    /**
     * After rows of a product were removed: its caches cleared, and the
     * count logged.
     *
     * @param int $product_id Product.
     * @param int $removed    Rows removed.
     * @return void
     */
    private static function clear_caches($product_id, $removed)
    {
        if ($removed <= 0) {
            return;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: product %d: %d duplicated meta row(s) removed (same key, same value as an older row).', (int) $product_id, (int) $removed));
        try {
            wp_cache_delete((int) $product_id, 'post_meta');
            clean_post_cache((int) $product_id);
            if (class_exists('WC_Cache_Helper') && is_callable(array('WC_Cache_Helper', 'invalidate_cache_group'))) {
                WC_Cache_Helper::invalidate_cache_group('object_' . (int) $product_id);
            }
            if (function_exists('wc_delete_product_transients')) {
                wc_delete_product_transients((int) $product_id);
            }
        } catch (\Throwable $e) {
            self::log_failure('cache', (int) $product_id, $e);
        }
    }

    /**
     * A pass that hit a database error: counted, logged, given up after
     * MAX_FAILURES passes.
     *
     * @param array  $state State.
     * @param string $error What failed.
     * @return array|string
     */
    private static function failed_state(array $state, $error)
    {
        $failures = isset($state['failures']) ? (int) $state['failures'] + 1 : 1;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf('wp2ai: repair of duplicated product metas failed (%s), attempt %d of %d.', $error, $failures, self::MAX_FAILURES));
        if ($failures >= self::MAX_FAILURES) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log('wp2ai: repair of duplicated product metas given up; the products not reached keep their duplicated rows.');
            return 'done';
        }
        $state['failures'] = $failures;
        return $state;
    }

    /**
     * Logs a failure of the repair.
     *
     * @param string     $where      Step.
     * @param int        $product_id Product, 0 for none.
     * @param \Throwable $e          What was thrown.
     * @return void
     */
    private static function log_failure($where, $product_id, $e)
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: repair of duplicated product metas (%s%s) threw %s: %s at %s:%d',
            $where,
            $product_id > 0 ? ', product ' . (int) $product_id : '',
            get_class($e),
            wp_strip_all_tags($e->getMessage()),
            basename($e->getFile()),
            $e->getLine()
        ));
    }
}
