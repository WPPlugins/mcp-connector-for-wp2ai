<?php
/**
 * Product backup: the whole product, its variations and its SEO, kept by
 * the plugin before wp2ai writes a product — WordPress revisions cover
 * nothing on a product. The backup id goes back to wp2ai with the write
 * (product_backup_id) and is what the product_snapshot undo restores.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Product_Backup_Module
{
    /**
     * Takes a backup of a product as it is now and stores it on the product:
     * {format, product_id, taken_at, wc_version, type, data, meta_data, seo,
     * variations, trashed_variations, stock_delta, stock_settings_written,
 * restored_at}.
     *
     *   - data: WC_Product::get_data() with plain values (dates as
     *     timestamps, attributes and downloads as arrays), less the derived
     *     and counted props (PRODUCT_BACKUP_SKIPPED_PROPS);
     *   - meta_data: the product's own metas, kept for the record and never
     *     written back;
     *   - seo: rollback_state(), as the revision undo keeps it;
     *   - variations: every variation not in the trash, with its post_name,
     *     title and data; trashed_variations: the ids already in the trash;
     *   - stock_delta: filled by record_product_backup_stock() once a
     *     quantity is written;
     *   - stock_settings_written: target id => the PRODUCT_STOCK_SETTINGS
     *     the write changed on it, filled by record_product_backup_settings();
     *     the undo restores no other stock setting.
     *
     * Each WooCommerce call is caught: a backup that cannot be taken whole is
     * not stored, and the write it was taken for is refused.
     *
     * @param int $product_id Product.
     * @return string|WP_Error Backup id, or why it could not be taken.
     */
    private function take_product_backup($product_id)
    {
        $product_id = (int) $product_id;
        try {
            $product = wc_get_product($product_id);
            if (! $product instanceof WC_Product) {
                throw new RuntimeException('wc_get_product() returned no product.');
            }
            $backup = array(
                'format'             => 1,
                'product_id'         => $product_id,
                'taken_at'           => gmdate('c'),
                'wc_version'         => function_exists('WC') && is_object(WC()) && isset(WC()->version) ? (string) WC()->version : null,
                'type'               => (string) $product->get_type(),
                'data'               => $this->product_backup_data($product),
                'meta_data'          => $this->product_backup_meta($product),
                'seo'                => $this->rollback_state($product_id),
                'variations'         => array(),
                'trashed_variations' => array(),
                'stock_delta'        => array(),
                'stock_settings_written' => array(),
                'restored_at'        => null,
            );
            foreach ($this->product_variation_ids($product_id) as $variation_id => $status) {
                if ('trash' === $status) {
                    $backup['trashed_variations'][] = (int) $variation_id;
                    continue;
                }
                $variation = wc_get_product((int) $variation_id);
                if (! $variation instanceof WC_Product) {
                    throw new RuntimeException(sprintf('variation %d could not be loaded.', (int) $variation_id));
                }
                $post = get_post((int) $variation_id);
                $backup['variations'][(string) (int) $variation_id] = array(
                    'post_name' => $post ? (string) $post->post_name : '',
                    'title'     => $post ? (string) $post->post_title : '',
                    'data'      => $this->product_backup_data($variation),
                );
            }
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('product backup', $product_id, $e);
            return new WP_Error(
                'product_backup_failed',
                sprintf('WooCommerce could not read product %d whole, so no backup of it could be kept. Nothing was changed.', $product_id),
                array('status' => 500)
            );
        }

        $id = 'pbk_' . strtolower(wp_generate_password(20, false, false));
        if (! add_post_meta($product_id, self::PRODUCT_BACKUP_META_PREFIX . $id, wp_slash($backup), true)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: product backup of product %d could not be stored. The write it was taken for is refused.', $product_id));
            return new WP_Error(
                'product_backup_failed',
                sprintf('The backup of product %d could not be stored. Nothing was changed.', $product_id),
                array('status' => 500)
            );
        }
        $this->prune_product_backups($product_id, $id);
        return $id;
    }

    // ─── Undo: rollback product_snapshot ─────────────────────────────────────

    /**
     * POST rollback, action_type product_snapshot: puts a product back as
     * its backup holds it — status (out of the trash when it is there, with
     * its variations), type, the fields wp2ai writes, texts, image and
     * gallery, terms, SEO and variations. A variation gone is recreated
     * under its old id (or a new one when that id is taken, reported in
     * variations_recreated); one created since the backup is deleted.
     * backorders is never written, and the product's other metas are kept
     * in the backup for the record only. manage_stock and stock_status of
     * the product and of an existing variation are put back only when the
     * undone write changed them (stock_settings_written); a recreated
     * variation takes them all back.
     *
     * The quantity in stock wp2ai wrote is given back as a delta, before −
     * written applied to the quantity now, so sales made in between stay.
     * Every line is checked before anything is written: one that would go
     * below zero refuses the whole undo (stock_would_go_negative, 409).
     * restored_at is set before anything is written: the same backup is
     * never applied twice (already_restored, 409).
     *
     * @param array $body Rollback body: product_backup_id, post_id.
     * @return WP_REST_Response
     */
    private function rollback_product_snapshot(array $body)
    {
        $backup_id  = isset($body['product_backup_id']) && is_string($body['product_backup_id']) ? $body['product_backup_id'] : '';
        $product_id = isset($body['post_id']) ? (int) $body['post_id'] : (isset($body['wp_post_id']) ? (int) $body['wp_post_id'] : 0);
        if ('' === $backup_id || $product_id <= 0) {
            return $this->error_response('missing_product_backup_id', 'product_backup_id and post_id are required.', 400);
        }
        $post = get_post($product_id);
        if (! $post) {
            return $this->error_response('backup_not_found', sprintf('Product %d no longer exists, nor its backups. Nothing was restored.', $product_id), 404);
        }
        if (! $this->woocommerce_active()) {
            return $this->error_response('woocommerce_inactive', sprintf('Product %d cannot be restored while WooCommerce is inactive on this site. Nothing was restored.', $product_id), 409);
        }
        if ('product' !== $post->post_type) {
            return $this->error_response('not_a_product', sprintf('Content %d is a %s, not a product. Nothing was restored.', $product_id, $post->post_type), 422);
        }
        WP2AI_Product_Meta_Repair::before_product_load($product_id);
        $backup = $this->get_product_backup($product_id, $backup_id);
        if (null === $backup || (int) $backup['product_id'] !== $product_id) {
            return $this->error_response('backup_not_found', sprintf('Backup %s of product %d does not exist (or is no longer kept). Nothing was restored.', $backup_id, $product_id), 404);
        }
        if (! empty($backup['restored_at'])) {
            return $this->error_response('already_restored', sprintf('Backup %s was already restored, at %s. Nothing was restored again.', $backup_id, $backup['restored_at']), 409, array('details' => array('restored_at' => $backup['restored_at'])));
        }

        // Stock: every line checked before anything is written.
        $not_restored = array();
        $stock_plan   = array();
        $negative     = array();
        $variations   = isset($backup['variations']) && is_array($backup['variations']) ? $backup['variations'] : array();
        $statuses     = $this->product_variation_ids($product_id);
        try {
            foreach ((array) $backup['stock_delta'] as $target_id => $line) {
                $target_id    = (int) $target_id;
                $variation_id = $target_id === $product_id ? null : $target_id;
                if (null !== $variation_id && (! isset($statuses[$variation_id]))) {
                    // Gone: recreated below with its quantity by value.
                    continue;
                }
                $delta = (int) (null === $line['before'] ? 0 : $line['before']) - (int) $line['written'];
                if (0 === $delta) {
                    continue;
                }
                $target = wc_get_product($target_id);
                if (! $target instanceof WC_Product) {
                    $not_restored[] = array('field' => 'stock_quantity', 'code' => 'product_unreadable', 'variation_id' => $variation_id);
                    continue;
                }
                if (true !== $target->get_manage_stock('edit')) {
                    $not_restored[] = array('field' => 'stock_quantity', 'code' => 'manage_stock_disabled', 'variation_id' => $variation_id);
                    continue;
                }
                $current = (int) $target->get_stock_quantity('edit');
                if ($current + $delta < 0) {
                    $negative[] = array('variation_id' => $variation_id, 'current' => $current, 'delta' => $delta, 'result' => $current + $delta);
                }
                $stock_plan[] = array('target' => $target, 'variation_id' => $variation_id, 'current' => $current, 'delta' => $delta);
            }
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('product backup stock check', $product_id, $e);
            return $this->error_response('product_unreadable', sprintf('WooCommerce could not read the stock of product %d. Nothing was restored.', $product_id), 500);
        }
        if (! empty($negative)) {
            return $this->error_response(
                'stock_would_go_negative',
                sprintf('Undoing would take the quantity in stock below zero on %d line(s): units were sold since the write. Nothing was restored.', count($negative)),
                409,
                array('details' => array('lines' => $negative))
            );
        }

        $backup['restored_at'] = gmdate('c');
        if (! $this->put_product_backup($product_id, $backup_id, $backup)) {
            return $this->error_response('rollback_failed', sprintf('Backup %s could not be marked as restored, so it was not applied. Nothing was restored.', $backup_id), 500);
        }

        $restored            = array();
        $notes               = array();
        $variations_restored = array();
        $recreated           = array();
        $failures            = array();
        $slug_before         = (string) $post->post_name;

        // Out of the trash first: WooCommerce brings back the variations it
        // trashed with the product.
        if ('trash' === $post->post_status) {
            if (wp_untrash_post($product_id)) {
                $restored[] = 'trash';
            } else {
                $failures[] = array('field' => 'status', 'code' => 'untrash_failed');
            }
        }

        // The product, as the class of its saved type.
        try {
            $class   = WC_Product_Factory::get_product_classname($product_id, (string) $backup['type']);
            $product = new $class($product_id);
            if ((string) WC_Product_Factory::get_product_type($product_id) !== (string) $backup['type']) {
                $restored[] = 'type';
            }
            $restored = array_merge($restored, $this->restore_product_props($product, (array) $backup['data'], $this->product_restored_keys(self::PRODUCT_RESTORED_PROPS, $backup, $product_id), $failures));
            $product->save();
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('product backup restore', $product_id, $e);
            $failures[] = array('field' => 'product', 'code' => 'product_write_failed');
        }

        // Variations.
        try {
            $this->restore_product_variations($product_id, $backup, $restored, $variations_restored, $recreated, $failures);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('product backup variations restore', $product_id, $e);
            $failures[] = array('field' => 'variations', 'code' => 'product_write_failed');
        }
        if ('variable' === (string) $backup['type']) {
            $this->sync_variable_product($product_id);
        }

        // SEO, as the revision undo gives it back.
        if (isset($backup['seo']) && is_array($backup['seo'])) {
            $seo_not_restored = array();
            $seo_restored     = array();
            $meta_failed      = array();
            $this->apply_rollback_state($product_id, $backup['seo'], $seo_not_restored, $seo_restored, $meta_failed);
            $restored = array_merge($restored, $seo_restored);
            foreach ($seo_not_restored as $field => $why) {
                $failures[] = array('field' => (string) $field, 'code' => 'seo_not_restored', 'reasons' => $why);
            }
            foreach ($meta_failed as $entry) {
                $failures[] = array('field' => isset($entry['meta']) ? (string) $entry['meta'] : 'meta', 'code' => isset($entry['code']) ? (string) $entry['code'] : 'meta_not_restored');
            }
        }

        // The old slug WordPress kept for the slug the undo leaves.
        clean_post_cache($product_id);
        $slug_now = (string) get_post_field('post_name', $product_id);
        if ($slug_now !== $slug_before && '' !== $slug_before) {
            delete_post_meta($product_id, '_wp_old_slug', $slug_before);
        }

        // Stock deltas, last.
        $stock = array();
        foreach ($stock_plan as $line) {
            try {
                $after = wc_update_product_stock($line['target'], abs($line['delta']), $line['delta'] < 0 ? 'decrease' : 'increase');
            } catch (\Throwable $e) {
                $this->log_woocommerce_failure('wc_update_product_stock', $product_id, $e);
                $after = false;
            }
            if (false === $after || null === $after) {
                $failures[] = array('field' => 'stock_quantity', 'code' => 'stock_not_restored', 'variation_id' => $line['variation_id']);
                continue;
            }
            $stock[] = array('variation_id' => $line['variation_id'], 'before' => $line['current'], 'delta' => $line['delta'], 'after' => (int) $after);
        }
        if (! empty($stock)) {
            $restored[] = 'stock_quantity';
            if ('variable' === (string) $backup['type']) {
                $this->sync_variable_product($product_id);
            }
        }

        $to = isset($backup['data']['date_on_sale_to']) ? $backup['data']['date_on_sale_to'] : null;
        if (is_int($to) && $to < time()) {
            $notes[] = array('code' => 'sale_expired', 'message' => 'The sale put back ended before now: it is no longer running.');
        }

        $response = array(
            'success'              => empty($failures),
            'post_id'              => $product_id,
            'post_type'            => 'product',
            'strategy'             => 'product_snapshot',
            'product_backup_id'    => $backup_id,
            'restored'             => array_values(array_unique($restored)),
            'not_restored'         => array_merge($not_restored, $failures),
            'stock'                => $stock,
            'variations_recreated' => $recreated,
            'notes'                => $notes,
        );
        if (! empty($variations_restored)) {
            $response['variations_restored'] = $variations_restored;
        }
        if (! empty($failures)) {
            $response['code'] = 'rollback_partial';
        }
        return new WP_REST_Response($response, 200);
    }

    /**
     * Sets on a product or variation the backed-up value of each prop of
     * $keys that differs from its value now. A prop WooCommerce refuses
     * (an SKU taken since) is reported in $failures, the others still set.
     *
     * @param WC_Product $product  Object to set, not saved.
     * @param array      $data     Backed-up data.
     * @param string[]   $keys     Props to restore.
     * @param array      $failures Receives {field, code}.
     * @return string[] Props set.
     */
    private function restore_product_props($product, array $data, array $keys, array &$failures)
    {
        $set = array();
        foreach ($keys as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $getter = 'get_' . $key;
            $setter = 'set_' . $key;
            if (! is_callable(array($product, $setter)) || ! is_callable(array($product, $getter))) {
                continue;
            }
            $now = $this->product_backup_value($product->$getter('edit'));
            if ($now === $data[$key] || ('attributes' === $key && $this->same_backup_attributes($now, $data[$key]))) {
                continue;
            }
            try {
                $product->$setter($this->product_restore_value($key, $data[$key], $product));
                $set[] = $key;
            } catch (WC_Data_Exception $e) {
                $failures[] = array('field' => $key, 'code' => 'sku' === $key ? 'duplicate_sku' : 'invalid_value', 'message' => wp_strip_all_tags($e->getMessage()));
            }
        }
        return $set;
    }

    /**
     * The props an undo puts back on an existing product or variation: $keys
     * less the PRODUCT_STOCK_SETTINGS the undone write did not change on that
     * target. Such a setting is kept as it is now, without a not_restored:
     * there was nothing to undo.
     *
     * @param string[] $keys      Props restorable on that kind of target.
     * @param array    $backup    Backup.
     * @param int      $target_id Product or variation id.
     * @return string[]
     */
    private function product_restored_keys(array $keys, array $backup, $target_id)
    {
        $written = isset($backup['stock_settings_written'][(string) (int) $target_id]) ? (array) $backup['stock_settings_written'][(string) (int) $target_id] : array();
        $skipped = array_diff(self::PRODUCT_STOCK_SETTINGS, $written);
        return array_values(array_diff($keys, $skipped));
    }

    /**
     * Whether two backed-up attribute lists are the same.
     *
     * @param mixed $a List.
     * @param mixed $b List.
     * @return bool
     */
    private function same_backup_attributes($a, $b)
    {
        return wp_json_encode(array_values((array) $a)) === wp_json_encode(array_values((array) $b));
    }

    /**
     * A backed-up value as its setter takes it.
     *
     * @param string     $key     Prop.
     * @param mixed      $value   Backed-up value.
     * @param WC_Product $product Object set.
     * @return mixed
     */
    private function product_restore_value($key, $value, $product)
    {
        if (0 === strpos($key, 'date_')) {
            return null === $value ? '' : (int) $value;
        }
        if ('attributes' === $key) {
            if ($product instanceof WC_Product_Variation) {
                return (array) $value;
            }
            $objects = array();
            foreach ((array) $value as $k => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $attribute = new WC_Product_Attribute();
                $attribute->set_id(isset($entry['id']) ? (int) $entry['id'] : 0);
                $attribute->set_name(isset($entry['name']) ? (string) $entry['name'] : (string) $k);
                $attribute->set_options(isset($entry['options']) ? (array) $entry['options'] : array());
                $attribute->set_position(isset($entry['position']) ? (int) $entry['position'] : 0);
                $attribute->set_visible(! empty($entry['visible']));
                $attribute->set_variation(! empty($entry['variation']));
                $objects[$k] = $attribute;
            }
            return $objects;
        }
        if ('image_id' === $key) {
            return (int) $value > 0 ? (int) $value : '';
        }
        return $value;
    }

    /**
     * Puts the variations of a product back as its backup holds them.
     *
     * @param int   $product_id          Product.
     * @param array $backup              Backup.
     * @param array $restored            Receives 'variations' when one changed.
     * @param array $variations_restored Receives the ids brought out of the trash.
     * @param array $recreated           Receives {old_id, new_id}.
     * @param array $failures            Receives {field, code, variation_id}.
     * @return void
     */
    private function restore_product_variations($product_id, array $backup, array &$restored, array &$variations_restored, array &$recreated, array &$failures)
    {
        $saved    = isset($backup['variations']) && is_array($backup['variations']) ? $backup['variations'] : array();
        $trashed  = isset($backup['trashed_variations']) ? array_map('intval', (array) $backup['trashed_variations']) : array();
        $statuses = $this->product_variation_ids($product_id);
        $changed  = false;

        foreach ($saved as $old_id => $entry) {
            $old_id = (int) $old_id;
            $data   = isset($entry['data']) && is_array($entry['data']) ? $entry['data'] : array();
            if (isset($statuses[$old_id])) {
                if ('trash' === $statuses[$old_id]) {
                    wp_untrash_post($old_id);
                    $variations_restored[] = $old_id;
                    $changed = true;
                }
                $variation = wc_get_product($old_id);
                if (! $variation instanceof WC_Product_Variation) {
                    $failures[] = array('field' => 'variations', 'code' => 'product_unreadable', 'variation_id' => $old_id);
                    continue;
                }
                $set = $this->restore_product_props($variation, $data, $this->product_restored_keys(self::PRODUCT_VARIATION_RESTORED_PROPS, $backup, $old_id), $failures);
                if (! empty($set) || in_array($old_id, $variations_restored, true)) {
                    try {
                        $variation->save();
                        $changed = true;
                    } catch (\Throwable $e) {
                        $this->log_woocommerce_failure('WC_Product_Variation::save', $old_id, $e);
                        $failures[] = array('field' => 'variations', 'code' => 'product_write_failed', 'variation_id' => $old_id);
                    }
                }
                continue;
            }

            // Gone: recreated, under its old id when it is free.
            $status = isset($data['status']) && in_array($data['status'], array('publish', 'private'), true) ? $data['status'] : 'publish';
            $new_id = wp_insert_post(array(
                'import_id'   => $old_id,
                'post_type'   => 'product_variation',
                'post_parent' => $product_id,
                'post_status' => $status,
                'post_title'  => isset($entry['title']) ? (string) $entry['title'] : '',
                'post_name'   => isset($entry['post_name']) ? (string) $entry['post_name'] : '',
                'menu_order'  => isset($data['menu_order']) ? (int) $data['menu_order'] : 0,
            ), true);
            if (is_wp_error($new_id) || ! $new_id) {
                $failures[] = array('field' => 'variations', 'code' => 'variation_not_recreated', 'variation_id' => $old_id);
                continue;
            }
            try {
                $variation = new WC_Product_Variation((int) $new_id);
                $props     = array_merge(self::PRODUCT_VARIATION_RESTORED_PROPS, array('stock_quantity', 'tax_class', 'shipping_class_id', 'virtual', 'downloadable', 'low_stock_amount', 'menu_order'));
                $this->restore_product_props($variation, $data, $props, $failures);
                $variation->save();
            } catch (\Throwable $e) {
                $this->log_woocommerce_failure('WC_Product_Variation::save (recreated)', (int) $new_id, $e);
                $failures[] = array('field' => 'variations', 'code' => 'product_write_failed', 'variation_id' => $old_id);
                continue;
            }
            $recreated[] = array('old_id' => $old_id, 'new_id' => (int) $new_id);
            $changed     = true;
        }

        foreach ($this->product_variation_ids($product_id) as $vid => $status) {
            if (isset($saved[(string) $vid]) || isset($saved[$vid])) {
                continue;
            }
            if (in_array((int) $vid, $trashed, true)) {
                // In the trash before the backup: back there.
                if ('trash' !== $status) {
                    wp_trash_post((int) $vid);
                    $changed = true;
                }
                continue;
            }
            if (in_array((int) $vid, wp_list_pluck($recreated, 'new_id'), true)) {
                continue;
            }
            // Created since the backup.
            try {
                $variation = wc_get_product((int) $vid);
                if ($variation instanceof WC_Product) {
                    $variation->delete(true);
                } else {
                    wp_delete_post((int) $vid, true);
                }
                $changed = true;
            } catch (\Throwable $e) {
                $this->log_woocommerce_failure('WC_Product_Variation::delete', (int) $vid, $e);
                $failures[] = array('field' => 'variations', 'code' => 'variation_not_deleted', 'variation_id' => (int) $vid);
            }
        }
        if ($changed) {
            $restored[] = 'variations';
        }
    }

    /**
     * A stored backup, or null.
     *
     * @param int    $product_id Product.
     * @param string $backup_id  Backup id.
     * @return array|null
     */
    private function get_product_backup($product_id, $backup_id)
    {
        if (! is_string($backup_id) || ! preg_match('/^pbk_[a-z0-9]{20}$/', $backup_id)) {
            return null;
        }
        $backup = get_post_meta((int) $product_id, self::PRODUCT_BACKUP_META_PREFIX . $backup_id, true);
        return is_array($backup) && isset($backup['format']) ? $backup : null;
    }

    /**
     * Stores a changed backup back in place.
     *
     * @param int    $product_id Product.
     * @param string $backup_id  Backup id.
     * @param array  $backup     Backup.
     * @return bool Whether it landed.
     */
    private function put_product_backup($product_id, $backup_id, array $backup)
    {
        $key = self::PRODUCT_BACKUP_META_PREFIX . $backup_id;
        return $this->meta_write_landed(update_post_meta((int) $product_id, $key, wp_slash($backup)), 'post', (int) $product_id, $key, $backup);
    }

    /**
     * Records in a backup the quantity wp2ai wrote on the product or one of
     * its variations, for the undo to give back the difference (stock
     * restored as a delta): {before, written} under the id written. A second
     * write on the same id within the same backup keeps the first before.
     *
     * @param int      $product_id Product.
     * @param string   $backup_id  Backup taken for the write.
     * @param int      $target_id  Product or variation written.
     * @param int|null $before     Quantity before.
     * @param int      $written    Quantity written.
     * @return void
     */
    private function record_product_backup_stock($product_id, $backup_id, $target_id, $before, $written)
    {
        $this->update_product_backup_record($product_id, $backup_id, function (array $backup) use ($target_id, $before, $written) {
            $key = (string) (int) $target_id;
            if (! isset($backup['stock_delta'][$key])) {
                $backup['stock_delta'][$key] = array('before' => null === $before ? null : (int) $before, 'written' => (int) $written);
            } else {
                $backup['stock_delta'][$key]['written'] = (int) $written;
            }
            return $backup;
        }, sprintf('the stock written on %d (%s → %d) could not be recorded. Its undo will leave that quantity as it is.', (int) $target_id, null === $before ? 'null' : (string) (int) $before, (int) $written));
    }

    /**
     * Records in a backup the stock settings (PRODUCT_STOCK_SETTINGS) its
     * write changed, per target: product or variation id => fields. Only
     * these are put back by the undo; a setting left out is kept as it is
     * then. Not recorded (a failed write of the backup, logged): the undo
     * keeps those settings as they are.
     *
     * @param int                     $product_id Product.
     * @param string                  $backup_id  Backup taken for the write.
     * @param array<int, string[]>    $written    Target id => fields changed.
     * @return void
     */
    private function record_product_backup_settings($product_id, $backup_id, array $written)
    {
        $written = array_filter(array_map(function ($fields) {
            return array_values(array_intersect(self::PRODUCT_STOCK_SETTINGS, (array) $fields));
        }, $written));
        if (empty($written)) {
            return;
        }
        $this->update_product_backup_record($product_id, $backup_id, function (array $backup) use ($written) {
            $kept = isset($backup['stock_settings_written']) && is_array($backup['stock_settings_written']) ? $backup['stock_settings_written'] : array();
            foreach ($written as $target_id => $fields) {
                $key        = (string) (int) $target_id;
                $kept[$key] = array_values(array_unique(array_merge(isset($kept[$key]) ? (array) $kept[$key] : array(), $fields)));
            }
            $backup['stock_settings_written'] = $kept;
            return $backup;
        }, sprintf('the stock settings written (%s) could not be recorded. Its undo will leave them as they are.', wp_json_encode($written)));
    }

    /**
     * Reads a backup, changes it and stores it back; logged when it cannot.
     *
     * @param int      $product_id Product.
     * @param string   $backup_id  Backup.
     * @param callable $change     Takes the backup, returns it changed.
     * @param string   $lost       What is lost when it cannot be stored, for the log.
     * @return void
     */
    private function update_product_backup_record($product_id, $backup_id, callable $change, $lost)
    {
        $backup = $this->get_product_backup($product_id, $backup_id);
        if (null === $backup || ! $this->put_product_backup($product_id, $backup_id, $change($backup))) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: product backup %s of product %d: %s', $backup_id, (int) $product_id, $lost));
        }
    }

    /**
     * Keeps the PRODUCT_BACKUPS_KEPT most recent backups of a product.
     *
     * @param int    $product_id Product.
     * @param string $new_id     Backup just stored.
     * @return void
     */
    private function prune_product_backups($product_id, $new_id)
    {
        $index   = get_post_meta((int) $product_id, self::PRODUCT_BACKUP_INDEX_META, true);
        $index   = is_array($index) ? array_values(array_filter($index, 'is_string')) : array();
        $index[] = $new_id;
        while (count($index) > self::PRODUCT_BACKUPS_KEPT) {
            delete_post_meta((int) $product_id, self::PRODUCT_BACKUP_META_PREFIX . array_shift($index));
        }
        update_post_meta((int) $product_id, self::PRODUCT_BACKUP_INDEX_META, $index);
    }

    /**
     * The variations of a product, every status, trash included: id =>
     * post_status, in menu order.
     *
     * @param int $product_id Product.
     * @return array<int, string>
     */
    private function product_variation_ids($product_id)
    {
        $posts = get_posts(array(
            'post_type'        => 'product_variation',
            'post_parent'      => (int) $product_id,
            'post_status'      => array('publish', 'private', 'draft', 'pending', 'future', 'trash'),
            'numberposts'      => -1,
            'orderby'          => array('menu_order' => 'ASC', 'ID' => 'ASC'),
        ));
        $ids = array();
        foreach ($posts as $post) {
            $ids[(int) $post->ID] = (string) $post->post_status;
        }
        return $ids;
    }

    /**
     * WC_Product::get_data() of a product or variation with plain values,
     * so the backup reads back even with WooCommerce inactive.
     *
     * @param WC_Product $product Product or variation.
     * @return array<string, mixed>
     */
    private function product_backup_data($product)
    {
        $data = array();
        foreach ((array) $product->get_data() as $key => $value) {
            if (in_array($key, self::PRODUCT_BACKUP_SKIPPED_PROPS, true)) {
                continue;
            }
            $data[$key] = $this->product_backup_value($value);
        }
        // Props of a type's own, outside get_data() on older versions.
        foreach (array('children' => 'get_children', 'product_url' => 'get_product_url', 'button_text' => 'get_button_text') as $key => $method) {
            if (! array_key_exists($key, $data) && is_callable(array($product, $method)) && ! $product instanceof WC_Product_Variable) {
                $data[$key] = $this->product_backup_value($product->$method('edit'));
            }
        }
        if (is_callable(array($product, 'get_brand_ids')) && ! array_key_exists('brand_ids', $data)) {
            $data['brand_ids'] = array_values(array_map('intval', (array) $product->get_brand_ids('edit')));
        } elseif (! array_key_exists('brand_ids', $data) && taxonomy_exists('product_brand') && ! $product instanceof WC_Product_Variation) {
            $terms             = wp_get_post_terms((int) $product->get_id(), 'product_brand', array('fields' => 'ids'));
            $data['brand_ids'] = is_wp_error($terms) ? array() : array_values(array_map('intval', $terms));
        }
        return $data;
    }

    /**
     * A get_data() value as plain data: a date as its timestamp, an object
     * with get_data() (attribute, download) as that array.
     *
     * @param mixed $value Value.
     * @return mixed
     */
    private function product_backup_value($value)
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_object($value)) {
            return is_callable(array($value, 'get_data')) ? $this->product_backup_value($value->get_data()) : null;
        }
        if (is_array($value)) {
            $out = array();
            foreach ($value as $k => $v) {
                $out[$k] = $this->product_backup_value($v);
            }
            return $out;
        }
        return $value;
    }

    /**
     * The product's own metas, less wp2ai's: [{key, value}].
     *
     * @param WC_Product $product Product.
     * @return array[]
     */
    private function product_backup_meta($product)
    {
        $meta = array();
        foreach ((array) $product->get_meta_data() as $item) {
            if (! is_object($item) || ! isset($item->key) || 0 === strpos((string) $item->key, '_wp2ai_')) {
                continue;
            }
            $meta[] = array('key' => (string) $item->key, 'value' => $this->product_backup_value($item->value));
        }
        return $meta;
    }
}
