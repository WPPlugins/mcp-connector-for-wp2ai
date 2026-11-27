<?php
/**
 * Product routes: POST product/{id}, product/{id}/variations and
 * product/{id}/stock. Every write goes through WooCommerce's CRUD
 * (wc_get_product(), setters, save(), wc_update_product_stock()), never
 * through update_post_meta(), and is preceded by a product backup
 * (take_product_backup()) whose id the answer carries.
 *
 * Each route validates the whole request before anything is written: a
 * refused request leaves the product as it was, with no backup taken.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Product_Writes_Module
{
    // ─── Shared ─────────────────────────────────────────────────────────────

    /**
     * The product a product route targets, or why it cannot be written:
     * post_not_found 404, not_a_product 422 (a variation, or a content that
     * is not a product), then write_target_refusal() (WooCommerce inactive,
     * another extension's type).
     *
     * @param int $post_id Route id.
     * @return WC_Product|WP_REST_Response
     */
    private function product_route_target($post_id)
    {
        $post = get_post((int) $post_id);
        if (! $post) {
            return $this->error_response('post_not_found', sprintf('Content %d not found. Nothing was changed.', (int) $post_id), 404);
        }
        $refusal = $this->write_target_refusal($post);
        if (null !== $refusal) {
            return $this->refusal_response($refusal);
        }
        if ('product' !== $post->post_type) {
            return $this->error_response('not_a_product', sprintf('Content %d is a %s, not a product: the product routes write WooCommerce products only. Nothing was changed.', (int) $post_id, $post->post_type), 422, array('details' => array('post_id' => (int) $post_id, 'post_type' => (string) $post->post_type)));
        }
        // Duplicated metas left by 0.6.143 or 0.6.144 removed first: loading
        // a product holding thousands of them exhausts PHP's memory.
        WP2AI_Product_Meta_Repair::before_product_load((int) $post_id);
        try {
            $product = wc_get_product((int) $post_id);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('wc_get_product', (int) $post_id, $e);
            $product = null;
        }
        if (! $product instanceof WC_Product) {
            return $this->error_response('product_unreadable', sprintf('WooCommerce could not load product %d. Nothing was changed.', (int) $post_id), 500);
        }
        return $product;
    }

    /**
     * An invalid_product_field refusal (400).
     *
     * @param string $field   Field refused.
     * @param string $message Why, for the AI.
     * @param array  $more    More details.
     * @return WP_Error
     */
    private function invalid_product_field($field, $message, array $more = array())
    {
        return new WP_Error('invalid_product_field', $message . ' Nothing was changed.', array('status' => 400, 'details' => array_merge(array('field' => (string) $field), $more)));
    }

    /**
     * A WooCommerce write failed after the backup was taken: logged, and
     * answered with the backup id so the write can still be undone.
     *
     * @param string     $call       What was called.
     * @param int        $product_id Product.
     * @param \Throwable $e          What was thrown.
     * @param string     $backup_id  Backup taken before.
     * @return WP_REST_Response
     */
    private function product_write_failure($call, $product_id, $e, $backup_id)
    {
        $this->log_woocommerce_failure($call, (int) $product_id, $e);
        return $this->error_response(
            'product_write_failed',
            sprintf('WooCommerce failed while writing product %d (%s). Part of the change may have been written: undo it with product_backup_id %s.', (int) $product_id, $call, $backup_id),
            500,
            array('details' => array('product_backup_id' => $backup_id))
        );
    }

    /**
     * A price as WooCommerce stores it: '' or a decimal ≥ 0, or null when
     * the value is not one.
     *
     * @param mixed $value Value received.
     * @return string|null
     */
    private function product_price_value($value)
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        if (! preg_match('/^\d+(\.\d+)?$/', $value)) {
            return null;
        }
        return (string) wc_format_decimal($value);
    }

    /**
     * An ISO 8601 date as a timestamp, null for null, false when invalid.
     *
     * @param mixed $value Value received.
     * @return int|null|false
     */
    private function product_date_value($value)
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return false;
        }
        $ts = strtotime($value);
        return false === $ts ? false : (int) $ts;
    }

    /**
     * A list of ids: ints > 0, deduplicated, order kept; null when the value
     * is not a list of ids.
     *
     * @param mixed $value Value received.
     * @return int[]|null
     */
    private function product_id_list($value)
    {
        if (! is_array($value)) {
            return null;
        }
        $ids = array();
        foreach ($value as $id) {
            if (! is_numeric($id) || (int) $id <= 0 || (string) (int) $id !== (string) $id && ! is_int($id)) {
                return null;
            }
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * A strict boolean (true/false, 1/0), null otherwise.
     *
     * @param mixed $value Value received.
     * @return bool|null
     */
    private function product_bool_value($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        if (0 === $value || 1 === $value || '0' === $value || '1' === $value) {
            return (bool) (int) $value;
        }
        return null;
    }

    /**
     * A measure: '' or a decimal ≥ 0.
     *
     * @param mixed $value Value received.
     * @return string|null
     */
    private function product_measure_value($value)
    {
        return $this->product_price_value($value);
    }

    /**
     * Reads one field of a product as the routes name it, for before/after.
     *
     * @param WC_Product $product Product (or variation).
     * @param string     $field   Field.
     * @return mixed
     */
    private function product_field_value($product, $field)
    {
        $id = (int) $product->get_id();
        switch ($field) {
            case 'title':
                return (string) $product->get_name('edit');
            case 'content':
            case 'description':
                return (string) $product->get_description('edit');
            case 'excerpt':
                return (string) $product->get_short_description('edit');
            case 'slug':
                return (string) $product->get_slug('edit');
            case 'status':
                return (string) $product->get_status('edit');
            case 'type':
                return (string) $product->get_type();
            case 'image_id':
                return (int) $product->get_image_id('edit');
            case 'date_on_sale_from':
            case 'date_on_sale_to':
                $method = 'get_' . $field;
                return $this->woocommerce_iso_date($product->$method('edit'));
            case 'manage_stock':
            case 'featured':
            case 'reviews_allowed':
                $method = 'get_' . $field;
                return (bool) $product->$method('edit');
            case 'gallery_image_ids':
            case 'upsell_ids':
            case 'cross_sell_ids':
            case 'category_ids':
            case 'tag_ids':
                $method = 'get_' . $field;
                return array_values(array_map('intval', (array) $product->$method('edit')));
            case 'brand_ids':
                if (is_callable(array($product, 'get_brand_ids'))) {
                    return array_values(array_map('intval', (array) $product->get_brand_ids('edit')));
                }
                $terms = taxonomy_exists('product_brand') ? wp_get_post_terms($id, 'product_brand', array('fields' => 'ids')) : array();
                return is_wp_error($terms) ? array() : array_values(array_map('intval', $terms));
            case 'children':
                return is_callable(array($product, 'get_children')) && ! $product instanceof WC_Product_Variable ? array_values(array_map('intval', (array) $product->get_children('edit'))) : array();
            case 'product_url':
            case 'button_text':
                $method = 'get_' . $field;
                return is_callable(array($product, $method)) ? (string) $product->$method('edit') : null;
            case 'global_unique_id':
                return is_callable(array($product, 'get_global_unique_id')) ? (string) $product->get_global_unique_id('edit') : null;
            case 'attributes':
                return $this->product_attributes_value($product);
            case 'default_attributes':
                return array_map('strval', (array) $product->get_default_attributes('edit'));
            case 'seo_title':
            case 'seo_description':
                return $this->read_seo_own_field($id, $field);
            case 'stock_quantity':
                $q = $product->get_stock_quantity('edit');
                return null === $q ? null : (int) $q;
            default:
                $method = 'get_' . $field;
                return is_callable(array($product, $method)) ? $product->$method('edit') : null;
        }
    }

    /**
     * A product's attributes as the routes give them: for a product
     * [{name, options, visible, variation, position}] (global attribute
     * options as term slugs); for a variation {attribute => value}.
     *
     * @param WC_Product $product Product or variation.
     * @return array
     */
    private function product_attributes_value($product)
    {
        if ($product instanceof WC_Product_Variation) {
            return array_map('strval', (array) $product->get_attributes('edit'));
        }
        $list = array();
        foreach ((array) $product->get_attributes('edit') as $attribute) {
            if (! $attribute instanceof WC_Product_Attribute) {
                continue;
            }
            $options = array();
            if ($attribute->is_taxonomy()) {
                foreach ((array) $attribute->get_terms() as $term) {
                    if ($term instanceof WP_Term) {
                        $options[] = (string) $term->slug;
                    }
                }
            } else {
                $options = array_values(array_map('strval', (array) $attribute->get_options()));
            }
            $list[] = array(
                'name'      => (string) $attribute->get_name(),
                'options'   => $options,
                'visible'   => (bool) $attribute->get_visible(),
                'variation' => (bool) $attribute->get_variation(),
                'position'  => (int) $attribute->get_position(),
            );
        }
        return $list;
    }

    /**
     * Builds the WC_Product_Attribute objects of an attributes field, or why
     * it is refused: a global attribute (pa_*) takes existing terms only,
     * by slug or name — a term is never created by a product write.
     *
     * @param mixed $value Field value.
     * @return WC_Product_Attribute[]|WP_Error
     */
    private function product_attributes_objects($value)
    {
        if (! is_array($value) || (array() !== $value && array_keys($value) !== range(0, count($value) - 1))) {
            return $this->invalid_product_field('attributes', 'attributes is the complete list of the product\'s attributes: [{name, options, visible?, variation?, position?}].');
        }
        $objects = array();
        foreach ($value as $i => $entry) {
            if (! is_array($entry) || ! isset($entry['name']) || ! is_string($entry['name']) || '' === trim($entry['name'])
                || ! isset($entry['options']) || ! is_array($entry['options'])) {
                return $this->invalid_product_field('attributes', sprintf('attributes[%d] needs a name and a list of options.', $i), array('index' => $i));
            }
            $name      = trim($entry['name']);
            $attribute = new WC_Product_Attribute();
            if (0 === strpos($name, 'pa_')) {
                if (! taxonomy_exists($name)) {
                    return $this->invalid_product_field('attributes', sprintf('The global attribute %s does not exist on this site.', $name), array('index' => $i, 'attribute' => $name));
                }
                $term_ids = array();
                foreach ($entry['options'] as $option) {
                    if (! is_string($option) && ! is_numeric($option)) {
                        return $this->invalid_product_field('attributes', sprintf('attributes[%d]: each option is a term slug or name.', $i), array('index' => $i));
                    }
                    $term = get_term_by('slug', sanitize_title((string) $option), $name);
                    if (! $term) {
                        $term = get_term_by('name', (string) $option, $name);
                    }
                    if (! $term instanceof WP_Term) {
                        return $this->invalid_product_field('attributes', sprintf('The term "%s" does not exist in %s: a product write never creates a term.', (string) $option, $name), array('index' => $i, 'attribute' => $name, 'option' => (string) $option));
                    }
                    $term_ids[] = (int) $term->term_id;
                }
                $attribute->set_id((int) wc_attribute_taxonomy_id_by_name($name));
                $attribute->set_name($name);
                $attribute->set_options(array_values(array_unique($term_ids)));
            } else {
                $options = array();
                foreach ($entry['options'] as $option) {
                    if (! is_string($option) && ! is_numeric($option)) {
                        return $this->invalid_product_field('attributes', sprintf('attributes[%d]: each option is a text.', $i), array('index' => $i));
                    }
                    $option = sanitize_text_field((string) $option);
                    if ('' !== $option) {
                        $options[] = $option;
                    }
                }
                $attribute->set_id(0);
                $attribute->set_name(sanitize_text_field($name));
                $attribute->set_options(array_values(array_unique($options)));
            }
            foreach (array('visible', 'variation') as $flag) {
                if (array_key_exists($flag, $entry)) {
                    $bool = $this->product_bool_value($entry[$flag]);
                    if (null === $bool) {
                        return $this->invalid_product_field('attributes', sprintf('attributes[%d].%s is true or false.', $i, $flag), array('index' => $i));
                    }
                    $method = 'set_' . $flag;
                    $attribute->$method($bool);
                } elseif ('visible' === $flag) {
                    $attribute->set_visible(true);
                }
            }
            $attribute->set_position(isset($entry['position']) && is_numeric($entry['position']) ? (int) $entry['position'] : $i);
            $objects[sanitize_title($attribute->get_name())] = $attribute;
        }
        return $objects;
    }

    // ─── POST product/{id} ──────────────────────────────────────────────────

    /**
     * Writes the fields of a product, each to its final value, through the
     * CRUD; see the contract (MCP § 6.1) for the list. backorders is never
     * written: received, it is refused.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function handle_update_product($request)
    {
        $product = $this->product_route_target((int) $request->get_param('post_id'));
        if ($product instanceof WP_REST_Response) {
            return $product;
        }
        $product_id = (int) $product->get_id();
        $body       = $request->get_json_params();
        $body       = is_array($body) ? $body : array();
        $fields     = isset($body['fields']) ? $body['fields'] : null;
        if (! is_array($fields) || empty($fields)) {
            return $this->refusal_response($this->invalid_product_field('fields', 'fields is an object of the product fields to write, each with its final value.'));
        }
        $confirm = ! empty($body['confirm_delete_variations']);

        // Values before, read first: the plan then sets the fields on this
        // same object. Never on a clone: cloning a WC_Data object duplicates
        // it (WC_Data::__clone() clears the ids of its metas), and saving the
        // clone would add every meta of the product a second time. Only the
        // writable fields are read; any other one refuses the plan below.
        $before = array();
        foreach (array_keys($fields) as $field) {
            $before[$field] = in_array($field, self::PRODUCT_WRITABLE_FIELDS, true) ? $this->product_field_value($product, $field) : null;
        }

        $plan = $this->plan_product_update($product, $fields, $confirm);
        if (is_wp_error($plan)) {
            return $this->refusal_response($plan);
        }

        $backup_id = $this->take_product_backup($product_id);
        if (is_wp_error($backup_id)) {
            return $this->refusal_response($backup_id);
        }

        /** @var WC_Product $target */
        $target = $plan['product'];
        try {
            $target->save();
        } catch (\Throwable $e) {
            return $this->product_write_failure('WC_Product::save', $product_id, $e, $backup_id);
        }
        if ($plan['variable_sync']) {
            $this->sync_variable_product($product_id);
        }

        $notes  = array();
        $failed = array();
        foreach ($plan['seo'] as $field => $value) {
            $failures = $this->write_seo_field($product_id, $field, $value);
            if (! empty($failures)) {
                $failed[$field] = $failures;
            }
        }

        try {
            $after_product = wc_get_product($product_id);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('wc_get_product', $product_id, $e);
            $after_product = null;
        }
        $after   = array();
        $changed = array();
        foreach (array_keys($fields) as $field) {
            $after[$field] = $after_product instanceof WC_Product ? $this->product_field_value($after_product, $field) : null;
            if ($after[$field] !== $before[$field]) {
                $changed[] = $field;
            }
        }
        // The stock settings this write changed: the only ones its undo puts back.
        $this->record_product_backup_settings($product_id, $backup_id, array($product_id => $changed));
        if (isset($fields['sale_price']) && '' !== (string) $plan['sale_price'] && $after_product instanceof WC_Product && '' === (string) $after_product->get_sale_price('edit')) {
            $notes[] = array('code' => 'sale_price_removed', 'message' => 'WooCommerce removed the sale price: it was not below the regular price.');
        }

        $response = array(
            'success'           => empty($failed),
            'post_id'           => $product_id,
            'post_type'         => 'product',
            'product_backup_id' => $backup_id,
            'changed'           => $changed,
            'before'            => array_intersect_key($before, array_flip($changed)),
            'after'             => array_intersect_key($after, array_flip($changed)),
            'notes'             => $notes,
        );
        if (! empty($failed)) {
            $response['code']          = 'seo_not_written';
            $response['fields_failed'] = $failed;
        }
        return new WP_REST_Response($this->with_removed_elements($response), 200);
    }

    /**
     * Validates every field of a product write and sets them on the product
     * object, in memory: nothing is saved. A type change gives the object
     * of the new class.
     *
     * @param WC_Product $product Product as it is.
     * @param array      $fields  Fields received.
     * @param bool       $confirm confirm_delete_variations.
     * @return array{product: WC_Product, seo: array, variable_sync: bool, sale_price: string|null}|WP_Error
     */
    private function plan_product_update($product, array $fields, $confirm)
    {
        $product_id = (int) $product->get_id();
        foreach (array_keys($fields) as $field) {
            if ('backorders' === $field) {
                return $this->invalid_product_field('backorders', 'backorders is a sales setting that wp2ai reads and never writes.');
            }
            if (! in_array($field, self::PRODUCT_WRITABLE_FIELDS, true)) {
                return $this->invalid_product_field((string) $field, sprintf('%s is not a product field wp2ai writes.', (string) $field));
            }
        }

        $type = (string) $product->get_type();
        if (array_key_exists('type', $fields)) {
            if (! is_string($fields['type']) || ! in_array($fields['type'], self::WOOCOMMERCE_PRODUCT_TYPES, true)) {
                return new WP_Error('unsupported_product_type', sprintf('type is one of %s. Nothing was changed.', implode(', ', self::WOOCOMMERCE_PRODUCT_TYPES)), array('status' => 422, 'details' => array('field' => 'type', 'received' => is_scalar($fields['type']) ? (string) $fields['type'] : null)));
            }
            if ($fields['type'] !== $type && 'variable' === $type && ! $confirm) {
                $count = 0;
                foreach ($this->product_variation_ids($product_id) as $status) {
                    if ('trash' !== $status) {
                        $count++;
                    }
                }
                if ($count > 0) {
                    return new WP_Error('variations_would_be_deleted', sprintf('Product %d has %d variations: WooCommerce deletes them for good when a variable product changes type. Nothing was changed; send confirm_delete_variations: true to change the type anyway.', $product_id, $count), array('status' => 409, 'details' => array('variation_count' => $count)));
                }
            }
            if ($fields['type'] !== $type) {
                try {
                    $class = WC_Product_Factory::get_product_classname($product_id, $fields['type']);
                    $product = new $class($product_id);
                } catch (\Throwable $e) {
                    $this->log_woocommerce_failure('WC_Product_Factory::get_product_classname', $product_id, $e);
                    return new WP_Error('product_unreadable', sprintf('WooCommerce could not load product %d as %s. Nothing was changed.', $product_id, $fields['type']), array('status' => 500));
                }
                $type = $fields['type'];
            }
        }

        $seo        = array();
        $sale_price = null;
        $regular    = (string) $product->get_regular_price('edit');
        $sale       = (string) $product->get_sale_price('edit');
        $from       = $product->get_date_on_sale_from('edit');
        $to         = $product->get_date_on_sale_to('edit');
        $from       = $from instanceof DateTimeInterface ? $from->getTimestamp() : null;
        $to         = $to instanceof DateTimeInterface ? $to->getTimestamp() : null;

        try {
            foreach ($fields as $field => $value) {
                switch ($field) {
                    case 'title':
                        if (! is_string($value)) {
                            return $this->invalid_product_field($field, 'title is a text.');
                        }
                        $product->set_name(sanitize_text_field($this->remove_undisplayed_elements($value)));
                        break;
                    case 'content':
                    case 'excerpt':
                        if (! is_string($value)) {
                            return $this->invalid_product_field($field, $field . ' is a text.');
                        }
                        $clean = $this->kses_written_content($value);
                        'content' === $field ? $product->set_description($clean) : $product->set_short_description($clean);
                        break;
                    case 'slug':
                        $slug = is_string($value) ? sanitize_title($value) : '';
                        if ('' === $slug) {
                            return $this->invalid_product_field($field, 'slug is a non-empty text.');
                        }
                        $product->set_slug($slug);
                        break;
                    case 'status':
                        if (! in_array($value, array('publish', 'draft', 'pending', 'private'), true)) {
                            return $this->invalid_product_field($field, 'status is publish, draft, pending or private.');
                        }
                        $product->set_status($value);
                        break;
                    case 'type':
                        break;
                    case 'image_id':
                        if (! is_numeric($value) || (int) $value < 0 || ((int) $value > 0 && ! wp_attachment_is_image((int) $value))) {
                            return $this->invalid_product_field($field, 'image_id is the id of an image of the media library, or 0 to remove the image.');
                        }
                        $product->set_image_id((int) $value > 0 ? (int) $value : '');
                        break;
                    case 'gallery_image_ids':
                        $ids = $this->product_id_list($value);
                        if (null === $ids) {
                            return $this->invalid_product_field($field, 'gallery_image_ids is a list of image ids.');
                        }
                        foreach ($ids as $id) {
                            if (! wp_attachment_is_image($id)) {
                                return $this->invalid_product_field($field, sprintf('%d is not an image of the media library.', $id), array('id' => $id));
                            }
                        }
                        $product->set_gallery_image_ids($ids);
                        break;
                    case 'regular_price':
                    case 'sale_price':
                        if ('variable' === $type || 'grouped' === $type) {
                            return $this->invalid_product_field($field, sprintf('A %s product has no price of its own: its price comes from its %s.', $type, 'variable' === $type ? 'variations' : 'children'));
                        }
                        $price = $this->product_price_value($value);
                        if (null === $price) {
                            return $this->invalid_product_field($field, $field . ' is a decimal ≥ 0 as a text, or "" to remove it.');
                        }
                        if ('regular_price' === $field) {
                            $regular = $price;
                            $product->set_regular_price($price);
                        } else {
                            $sale = $sale_price = $price;
                            $product->set_sale_price($price);
                        }
                        break;
                    case 'date_on_sale_from':
                    case 'date_on_sale_to':
                        $ts = $this->product_date_value($value);
                        if (false === $ts) {
                            return $this->invalid_product_field($field, $field . ' is an ISO 8601 date, or null.');
                        }
                        if ('date_on_sale_from' === $field) {
                            $from = $ts;
                        } else {
                            $to = $ts;
                        }
                        $method = 'set_' . $field;
                        $product->$method(null === $ts ? '' : $ts);
                        break;
                    case 'sku':
                        if (! is_string($value) && ! is_numeric($value)) {
                            return $this->invalid_product_field($field, 'sku is a text, "" to remove it.');
                        }
                        $sku = wc_clean((string) $value);
                        if ('' !== $sku && ! wc_product_has_unique_sku($product_id, $sku)) {
                            return new WP_Error('duplicate_sku', sprintf('The SKU "%s" is already used by another product. Nothing was changed.', $sku), array('status' => 409, 'details' => array('field' => 'sku', 'sku' => $sku)));
                        }
                        $product->set_sku($sku);
                        break;
                    case 'global_unique_id':
                        if (! is_callable(array($product, 'set_global_unique_id'))) {
                            return $this->invalid_product_field($field, 'global_unique_id needs WooCommerce 9.2 or later on this site.', array('reason' => 'unsupported_by_woocommerce_version'));
                        }
                        if (! is_string($value) && ! is_numeric($value)) {
                            return $this->invalid_product_field($field, 'global_unique_id is a text (GTIN, UPC, EAN or ISBN), "" to remove it.');
                        }
                        $product->set_global_unique_id(wc_clean((string) $value));
                        break;
                    case 'manage_stock':
                    case 'featured':
                    case 'reviews_allowed':
                        $bool = $this->product_bool_value($value);
                        if (null === $bool) {
                            return $this->invalid_product_field($field, $field . ' is true or false.');
                        }
                        $method = 'set_' . $field;
                        $product->$method($bool);
                        break;
                    case 'stock_status':
                        if (! in_array($value, array('instock', 'outofstock', 'onbackorder'), true)) {
                            return $this->invalid_product_field($field, 'stock_status is instock, outofstock or onbackorder.');
                        }
                        $product->set_stock_status($value);
                        break;
                    case 'weight':
                    case 'length':
                    case 'width':
                    case 'height':
                        $measure = $this->product_measure_value($value);
                        if (null === $measure) {
                            return $this->invalid_product_field($field, $field . ' is a decimal ≥ 0 as a text, or "" to remove it.');
                        }
                        $method = 'set_' . $field;
                        $product->$method($measure);
                        break;
                    case 'attributes':
                        $objects = $this->product_attributes_objects($value);
                        if (is_wp_error($objects)) {
                            return $objects;
                        }
                        $product->set_attributes($objects);
                        break;
                    case 'default_attributes':
                        if (! is_array($value)) {
                            return $this->invalid_product_field($field, 'default_attributes is an object attribute => value.');
                        }
                        $defaults = array();
                        foreach ($value as $key => $option) {
                            if (! is_string($key) || (! is_string($option) && ! is_numeric($option))) {
                                return $this->invalid_product_field($field, 'default_attributes is an object attribute => value.');
                            }
                            $defaults[sanitize_title($key)] = 0 === strpos($key, 'pa_') ? sanitize_title((string) $option) : sanitize_text_field((string) $option);
                        }
                        $product->set_default_attributes($defaults);
                        break;
                    case 'upsell_ids':
                    case 'cross_sell_ids':
                    case 'children':
                        if ('children' === $field && 'grouped' !== $type) {
                            return $this->invalid_product_field($field, 'children is written on a grouped product only.', array('reason' => 'not_for_type', 'type' => $type));
                        }
                        $ids = $this->product_id_list($value);
                        if (null === $ids) {
                            return $this->invalid_product_field($field, $field . ' is a list of product ids.');
                        }
                        foreach ($ids as $id) {
                            if ($id === $product_id || 'product' !== get_post_type($id)) {
                                return $this->invalid_product_field($field, sprintf('%d is not another product.', $id), array('id' => $id));
                            }
                        }
                        $method = 'set_' . $field;
                        $product->$method($ids);
                        break;
                    case 'product_url':
                    case 'button_text':
                        if ('external' !== $type) {
                            return $this->invalid_product_field($field, $field . ' is written on an external product only.', array('reason' => 'not_for_type', 'type' => $type));
                        }
                        if (! is_string($value)) {
                            return $this->invalid_product_field($field, $field . ' is a text.');
                        }
                        'product_url' === $field ? $product->set_product_url(esc_url_raw($value)) : $product->set_button_text(sanitize_text_field($value));
                        break;
                    case 'category_ids':
                    case 'tag_ids':
                    case 'brand_ids':
                        $taxonomy = array('category_ids' => 'product_cat', 'tag_ids' => 'product_tag', 'brand_ids' => 'product_brand')[$field];
                        if ('brand_ids' === $field && ! is_callable(array($product, 'set_brand_ids'))) {
                            return $this->invalid_product_field($field, 'brand_ids needs WooCommerce brands (WooCommerce 9.6 or later) on this site.', array('reason' => 'unsupported_by_woocommerce_version'));
                        }
                        $ids = $this->product_id_list($value);
                        if (null === $ids) {
                            return $this->invalid_product_field($field, $field . ' is a list of term ids.');
                        }
                        foreach ($ids as $id) {
                            if (! term_exists($id, $taxonomy)) {
                                return $this->invalid_product_field($field, sprintf('%d is not a term of %s.', $id, $taxonomy), array('id' => $id));
                            }
                        }
                        $method = 'set_' . $field;
                        $product->$method($ids);
                        break;
                    case 'catalog_visibility':
                        if (! in_array($value, array('visible', 'catalog', 'search', 'hidden'), true)) {
                            return $this->invalid_product_field($field, 'catalog_visibility is visible, catalog, search or hidden.');
                        }
                        $product->set_catalog_visibility($value);
                        break;
                    case 'seo_title':
                    case 'seo_description':
                        if (! is_string($value)) {
                            return $this->invalid_product_field($field, $field . ' is a text.');
                        }
                        $seo[$field] = sanitize_text_field($value);
                        break;
                }
            }
        } catch (WC_Data_Exception $e) {
            return $this->invalid_product_field((string) $field, sprintf('WooCommerce refused %s: %s', (string) $field, wp_strip_all_tags($e->getMessage())));
        } catch (WP2AI_Unclosed_Element_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('WC_Product setter for ' . (string) $field, $product_id, $e);
            return new WP_Error('product_unreadable', sprintf('WooCommerce failed while preparing %s of product %d. Nothing was changed.', (string) $field, $product_id), array('status' => 500));
        }

        if ('' !== $sale && '' !== $regular && (float) $sale >= (float) $regular) {
            return $this->invalid_product_field('sale_price', sprintf('The sale price (%s) must be below the regular price (%s).', $sale, $regular));
        }
        if (null !== $from && null !== $to && $to < $from) {
            return $this->invalid_product_field('date_on_sale_to', 'date_on_sale_to comes before date_on_sale_from.');
        }
        if (! empty($seo)) {
            $targets = $this->seo_write_targets_or_error();
            if (is_wp_error($targets)) {
                return new WP_Error($targets->get_error_code(), $targets->get_error_message(), array('status' => 409, 'details' => array('field' => (string) key($seo))));
            }
        }

        return array(
            'product'       => $product,
            'seo'           => $seo,
            'variable_sync' => 'variable' === $type,
            'sale_price'    => $sale_price,
        );
    }

    /**
     * Brings a variable product's price range and stock state in line with
     * its variations now, not at the end of the request.
     *
     * @param int $product_id Variable product.
     * @return void
     */
    private function sync_variable_product($product_id)
    {
        try {
            if (class_exists('WC_Product_Variable')) {
                WC_Product_Variable::sync((int) $product_id);
            }
            wc_delete_product_transients((int) $product_id);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('WC_Product_Variable::sync', (int) $product_id, $e);
        }
    }

    /**
     * After a general route wrote a product outside the CRUD (its post, its
     * terms, its description blocks): WooCommerce's caches of it cleared,
     * as its own save does.
     *
     * @param int $product_id Product.
     * @return void
     */
    private function clear_product_caches($product_id)
    {
        try {
            if (function_exists('wc_delete_product_transients')) {
                wc_delete_product_transients((int) $product_id);
            }
            clean_post_cache((int) $product_id);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('wc_delete_product_transients', (int) $product_id, $e);
        }
    }

    // ─── POST product/{id}/variations ───────────────────────────────────────

    /**
     * Creates, changes and trashes the variations of a variable product.
     * A creation is identified by its combination of attributes, refused
     * when a variation not in the trash already has it (variation_exists):
     * sent twice, it creates one variation. delete moves to the trash.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function handle_product_variations($request)
    {
        $product = $this->product_route_target((int) $request->get_param('post_id'));
        if ($product instanceof WP_REST_Response) {
            return $product;
        }
        $product_id = (int) $product->get_id();
        if (! $product instanceof WC_Product_Variable) {
            return $this->error_response('not_a_variable_product', sprintf('Product %d is %s, not variable: it has no variations. Nothing was changed.', $product_id, $product->get_type()), 409, array('details' => array('type' => (string) $product->get_type())));
        }
        $body   = $request->get_json_params();
        $body   = is_array($body) ? $body : array();
        $upsert = isset($body['upsert']) ? $body['upsert'] : array();
        $delete = isset($body['delete']) ? $body['delete'] : array();
        if (! is_array($upsert) || ! is_array($delete) || (empty($upsert) && empty($delete))) {
            return $this->refusal_response($this->invalid_product_field('upsert', 'upsert is a list of variations to create or change, delete a list of variation ids: at least one is needed.'));
        }

        $existing = array();
        foreach ($this->product_variation_ids($product_id) as $vid => $status) {
            if ('trash' !== $status) {
                $existing[$vid] = true;
            }
        }
        $variation_attributes = $this->product_variation_attribute_options($product);

        // Validate everything first.
        $planned  = array();
        $combos   = $this->product_variation_combinations($existing);
        $delete_ids = array();
        foreach ($delete as $vid) {
            if (! is_numeric($vid) || ! isset($existing[(int) $vid])) {
                return $this->error_response('variation_not_found', sprintf('Variation %s is not a variation of product %d (or is already in the trash). Nothing was changed.', is_scalar($vid) ? (string) $vid : '?', $product_id), 404, array('details' => array('variation_id' => is_numeric($vid) ? (int) $vid : null)));
            }
            $delete_ids[] = (int) $vid;
        }
        foreach ($upsert as $i => $entry) {
            if (! is_array($entry)) {
                return $this->refusal_response($this->invalid_product_field('upsert', sprintf('upsert[%d] is an object.', $i), array('index' => $i)));
            }
            $plan = $this->plan_variation($product_id, $entry, $i, $existing, $variation_attributes, $combos, $delete_ids);
            if (is_wp_error($plan)) {
                return $this->refusal_response($plan);
            }
            if (isset($plan['combo'])) {
                if ($plan['id']) {
                    $combos = array_filter($combos, function ($owner) use ($plan) {
                        return $owner !== $plan['id'];
                    });
                }
                $combos[$plan['combo']] = $plan['id'] ? $plan['id'] : -1 - $i;
            }
            $planned[] = $plan;
        }

        $backup_id = $this->take_product_backup($product_id);
        if (is_wp_error($backup_id)) {
            return $this->refusal_response($backup_id);
        }

        $created         = array();
        $updated         = array();
        $updated_objects = array();
        $trashed         = array();
        foreach ($planned as $plan) {
            try {
                $plan['variation']->save();
            } catch (\Throwable $e) {
                return $this->product_write_failure('WC_Product_Variation::save', $product_id, $e, $backup_id);
            }
            $vid = (int) $plan['variation']->get_id();
            if ($plan['id']) {
                $updated[] = $vid;
                $updated_objects[$vid] = $plan['variation'];
            } else {
                $created[] = array('id' => $vid, 'attributes' => array_map('strval', (array) $plan['variation']->get_attributes('edit')));
            }
        }
        foreach ($delete_ids as $vid) {
            if (! wp_trash_post($vid)) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: variation %d of product %d could not be moved to the trash.', $vid, $product_id));
                return $this->error_response('product_write_failed', sprintf('Variation %d could not be moved to the trash. Undo the rest with product_backup_id %s.', $vid, $backup_id), 500, array('details' => array('product_backup_id' => $backup_id, 'variation_id' => $vid)));
            }
            $trashed[] = $vid;
        }
        $this->sync_variable_product($product_id);
        $this->record_variation_settings_written($product_id, $backup_id, $updated_objects);

        return new WP_REST_Response($this->with_removed_elements(array(
            'success'           => true,
            'post_id'           => $product_id,
            'post_type'         => 'product',
            'product_backup_id' => $backup_id,
            'created'           => $created,
            'updated'           => $updated,
            'trashed'           => $trashed,
        )), 200);
    }

    /**
     * Records the stock settings each updated variation now holds differently
     * from its backup: those the write changed, the only ones its undo puts
     * back. A variation WooCommerce cannot read is logged and left out: its
     * settings are kept by the undo.
     *
     * @param int                          $product_id Product.
     * @param string                       $backup_id  Backup taken for the write.
     * @param array<int, WC_Product_Variation> $variations Id => variation saved.
     * @return void
     */
    private function record_variation_settings_written($product_id, $backup_id, array $variations)
    {
        $backup  = $this->get_product_backup($product_id, $backup_id);
        $written = array();
        foreach ($variations as $vid => $variation) {
            $saved = isset($backup['variations'][(string) (int) $vid]['data']) ? (array) $backup['variations'][(string) (int) $vid]['data'] : array();
            foreach (self::PRODUCT_STOCK_SETTINGS as $field) {
                try {
                    $now = $this->product_backup_value($variation->{'get_' . $field}('edit'));
                } catch (\Throwable $e) {
                    $this->log_woocommerce_failure('WC_Product_Variation::get_' . $field, (int) $vid, $e);
                    continue;
                }
                if (array_key_exists($field, $saved) && $now !== $saved[$field]) {
                    $written[(int) $vid][] = $field;
                }
            }
        }
        $this->record_product_backup_settings($product_id, $backup_id, $written);
    }

    /**
     * The attributes a variable product's variations take: attribute key
     * (pa_color, or the sanitized name of a local attribute) => allowed
     * values (term slugs, or the local options), from the attributes marked
     * for variations.
     *
     * @param WC_Product_Variable $product Product.
     * @return array<string, string[]>
     */
    private function product_variation_attribute_options($product)
    {
        $options = array();
        foreach ((array) $product->get_attributes('edit') as $attribute) {
            if (! $attribute instanceof WC_Product_Attribute || ! $attribute->get_variation()) {
                continue;
            }
            if ($attribute->is_taxonomy()) {
                $values = array();
                foreach ((array) $attribute->get_terms() as $term) {
                    if ($term instanceof WP_Term) {
                        $values[] = (string) $term->slug;
                    }
                }
                $options[(string) $attribute->get_name()] = $values;
            } else {
                $options[sanitize_title($attribute->get_name())] = array_values(array_map('strval', (array) $attribute->get_options()));
            }
        }
        return $options;
    }

    /**
     * The combinations of the given variations: combination key => id.
     *
     * @param array<int, true> $existing Variation ids.
     * @return array<string, int>
     */
    private function product_variation_combinations(array $existing)
    {
        $combos = array();
        foreach (array_keys($existing) as $vid) {
            $variation = wc_get_product((int) $vid);
            if ($variation instanceof WC_Product_Variation) {
                $combos[$this->variation_combination_key((array) $variation->get_attributes('edit'))] = (int) $vid;
            }
        }
        return $combos;
    }

    /**
     * A combination of attributes as a comparable key.
     *
     * @param array $attributes attribute => value.
     * @return string
     */
    private function variation_combination_key(array $attributes)
    {
        $norm = array();
        foreach ($attributes as $key => $value) {
            $norm[strtolower((string) $key)] = strtolower((string) $value);
        }
        ksort($norm);
        return wp_json_encode($norm);
    }

    /**
     * Validates one upsert entry and sets it on a variation object, in
     * memory: {id (0 for a creation), variation, combo?}.
     *
     * @param int    $product_id Parent.
     * @param array  $entry      Entry received.
     * @param int    $i          Index, for the details.
     * @param array  $existing   Variations not in the trash.
     * @param array  $allowed    product_variation_attribute_options().
     * @param array  $combos     Combinations taken.
     * @param int[]  $delete_ids Variations the same request trashes.
     * @return array|WP_Error
     */
    private function plan_variation($product_id, array $entry, $i, array $existing, array $allowed, array $combos, array $delete_ids)
    {
        $id = isset($entry['id']) ? $entry['id'] : null;
        if (null !== $id) {
            if (! is_numeric($id) || ! isset($existing[(int) $id])) {
                return new WP_Error('variation_not_found', sprintf('Variation %s is not a variation of product %d (or is in the trash). Nothing was changed.', is_scalar($id) ? (string) $id : '?', $product_id), array('status' => 404, 'details' => array('variation_id' => is_numeric($id) ? (int) $id : null)));
            }
            $id        = (int) $id;
            $variation = wc_get_product($id);
            if (! $variation instanceof WC_Product_Variation) {
                return new WP_Error('variation_not_found', sprintf('Variation %d could not be loaded. Nothing was changed.', $id), array('status' => 404, 'details' => array('variation_id' => $id)));
            }
        } else {
            $id        = 0;
            $variation = new WC_Product_Variation();
            $variation->set_parent_id($product_id);
            if (! isset($entry['attributes'])) {
                return $this->invalid_product_field('attributes', sprintf('upsert[%d] creates a variation: its attributes are needed.', $i), array('index' => $i));
            }
        }

        $plan = array('id' => $id, 'variation' => $variation);
        foreach ($entry as $field => $value) {
            if ('id' === $field) {
                continue;
            }
            if ('backorders' === $field) {
                return $this->invalid_product_field('backorders', 'backorders is a sales setting that wp2ai reads and never writes.', array('index' => $i));
            }
            if (! in_array($field, self::PRODUCT_VARIATION_WRITABLE_FIELDS, true)) {
                return $this->invalid_product_field((string) $field, sprintf('%s is not a variation field wp2ai writes.', (string) $field), array('index' => $i));
            }
            try {
                switch ($field) {
                    case 'status':
                        if (! in_array($value, array('publish', 'private'), true)) {
                            return $this->invalid_product_field($field, 'A variation status is publish or private.', array('index' => $i));
                        }
                        $variation->set_status($value);
                        break;
                    case 'sku':
                        if (! is_string($value) && ! is_numeric($value)) {
                            return $this->invalid_product_field($field, 'sku is a text.', array('index' => $i));
                        }
                        $sku = wc_clean((string) $value);
                        if ('' !== $sku && ! wc_product_has_unique_sku($id, $sku)) {
                            return new WP_Error('duplicate_sku', sprintf('The SKU "%s" is already used by another product. Nothing was changed.', $sku), array('status' => 409, 'details' => array('field' => 'sku', 'sku' => $sku, 'index' => $i)));
                        }
                        $variation->set_sku($sku);
                        break;
                    case 'regular_price':
                    case 'sale_price':
                    case 'weight':
                    case 'length':
                    case 'width':
                    case 'height':
                        $decimal = $this->product_price_value($value);
                        if (null === $decimal) {
                            return $this->invalid_product_field($field, $field . ' is a decimal ≥ 0 as a text, or "".', array('index' => $i));
                        }
                        $method = 'set_' . $field;
                        $variation->$method($decimal);
                        break;
                    case 'date_on_sale_from':
                    case 'date_on_sale_to':
                        $ts = $this->product_date_value($value);
                        if (false === $ts) {
                            return $this->invalid_product_field($field, $field . ' is an ISO 8601 date, or null.', array('index' => $i));
                        }
                        $method = 'set_' . $field;
                        $variation->$method(null === $ts ? '' : $ts);
                        break;
                    case 'manage_stock':
                        $bool = $this->product_bool_value($value);
                        if (null === $bool) {
                            return $this->invalid_product_field($field, 'manage_stock is true or false.', array('index' => $i));
                        }
                        $variation->set_manage_stock($bool);
                        break;
                    case 'stock_status':
                        if (! in_array($value, array('instock', 'outofstock', 'onbackorder'), true)) {
                            return $this->invalid_product_field($field, 'stock_status is instock, outofstock or onbackorder.', array('index' => $i));
                        }
                        $variation->set_stock_status($value);
                        break;
                    case 'stock_quantity':
                        if ($id) {
                            return $this->invalid_product_field($field, 'The quantity of an existing variation is written by product/{id}/stock, against the quantity expected.', array('index' => $i, 'variation_id' => $id));
                        }
                        if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/', $value))) {
                            return $this->invalid_product_field($field, 'stock_quantity is an integer.', array('index' => $i));
                        }
                        $variation->set_manage_stock(true);
                        $variation->set_stock_quantity((int) $value);
                        break;
                    case 'image_id':
                        if (! is_numeric($value) || (int) $value < 0 || ((int) $value > 0 && ! wp_attachment_is_image((int) $value))) {
                            return $this->invalid_product_field($field, 'image_id is the id of an image of the media library, or 0.', array('index' => $i));
                        }
                        $variation->set_image_id((int) $value > 0 ? (int) $value : '');
                        break;
                    case 'description':
                        if (! is_string($value)) {
                            return $this->invalid_product_field($field, 'description is a text.', array('index' => $i));
                        }
                        $variation->set_description($this->kses_written_content($value));
                        break;
                    case 'attributes':
                        if (! is_array($value) || empty($value)) {
                            return $this->invalid_product_field($field, 'attributes is an object attribute => value.', array('index' => $i));
                        }
                        $set = array();
                        foreach ($value as $key => $option) {
                            $key = 0 === strpos((string) $key, 'pa_') ? (string) $key : sanitize_title((string) $key);
                            if (! isset($allowed[$key])) {
                                return $this->invalid_product_field($field, sprintf('%s is not an attribute product %d uses for its variations.', $key, $product_id), array('index' => $i, 'attribute' => $key));
                            }
                            $option = (string) $option;
                            $match  = null;
                            foreach ($allowed[$key] as $candidate) {
                                if (0 === strcasecmp($candidate, $option) || (0 === strpos($key, 'pa_') && $candidate === sanitize_title($option))) {
                                    $match = $candidate;
                                    break;
                                }
                            }
                            if (null === $match && '' !== $option) {
                                return $this->invalid_product_field($field, sprintf('"%s" is not a value of %s on product %d.', $option, $key, $product_id), array('index' => $i, 'attribute' => $key));
                            }
                            $set[$key] = null === $match ? '' : $match;
                        }
                        $variation->set_attributes($set);
                        $combo = $this->variation_combination_key($set);
                        if (isset($combos[$combo]) && $combos[$combo] !== $id && ! in_array($combos[$combo], $delete_ids, true)) {
                            return new WP_Error('variation_exists', sprintf('A variation of product %d already has these attributes. Nothing was changed.', $product_id), array('status' => 409, 'details' => array('variation_id' => $combos[$combo] > 0 ? $combos[$combo] : null, 'attributes' => $set)));
                        }
                        $plan['combo'] = $combo;
                        break;
                }
            } catch (WC_Data_Exception $e) {
                return $this->invalid_product_field((string) $field, sprintf('WooCommerce refused %s: %s', (string) $field, wp_strip_all_tags($e->getMessage())), array('index' => $i));
            }
        }
        if (! $id && ! isset($entry['status'])) {
            $variation->set_status('publish');
        }
        return $plan;
    }

    // ─── POST create-draft, for a product ───────────────────────────────────

    /**
     * create-draft of a product: an empty WooCommerce product, as a draft,
     * of the type asked (product_type: simple by default, variable, grouped,
     * external), created through the CRUD with the right WC_Product_* class.
     * Like a post or page draft, it is never a copy: from a source product
     * it takes the source's title and, without product_type, its type —
     * nothing else (no price, SKU or variation). The description starts as
     * a page draft does: an empty paragraph where the block editor edits
     * products. No backup: nothing exists before a creation.
     *
     * @param int    $source_post_id Source, 0 for none.
     * @param array  $body           Request body.
     * @param string $title          Title received, sanitized ('' for none).
     * @return WP_REST_Response
     */
    private function create_product_draft($source_post_id, array $body, $title)
    {
        $asked_type = isset($body['post_type']) ? sanitize_key((string) $body['post_type']) : null;
        $source     = $source_post_id > 0 ? get_post($source_post_id) : null;
        if ($source_post_id > 0 && ! $source) {
            return $this->error_response('post_not_found', "Source post {$source_post_id} not found.", 404);
        }
        $source_is_product = $source && in_array($source->post_type, array('product', 'product_variation'), true);

        if (array_key_exists('product_type', $body) && 'product' !== $asked_type && ! $source_is_product) {
            return $this->refusal_response($this->invalid_product_field('product_type', 'product_type is given with post_type "product" only.'));
        }
        if ($source && ! $source_is_product) {
            return $this->error_response('not_a_product', sprintf('Source %d is a %s, not a product: a product draft takes its title and type from a product. Nothing was created.', $source_post_id, $source->post_type), 422, array('details' => array('source_post_id' => $source_post_id, 'post_type' => (string) $source->post_type)));
        }
        if (! $this->woocommerce_active()) {
            return $this->error_response('woocommerce_inactive', 'A product cannot be created while WooCommerce is inactive on this site. Nothing was created.', 409);
        }
        if ($source) {
            $refusal = $this->write_target_refusal($source);
            if (null !== $refusal) {
                return $this->refusal_response($refusal);
            }
        }

        $type = null;
        if (array_key_exists('product_type', $body) && null !== $body['product_type']) {
            if (! is_string($body['product_type']) || ! preg_match('/^[a-z0-9_-]{1,40}$/', $body['product_type'])) {
                return $this->refusal_response($this->invalid_product_field('product_type', 'product_type is simple, variable, grouped or external.'));
            }
            if (! in_array($body['product_type'], self::WOOCOMMERCE_PRODUCT_TYPES, true)) {
                return $this->error_response('unsupported_product_type', sprintf('product_type "%s" is not one wp2ai creates: simple, variable, grouped or external. Nothing was created.', $body['product_type']), 422, array('details' => array('field' => 'product_type', 'received' => $body['product_type'])));
            }
            $type = $body['product_type'];
        }
        if (null === $type) {
            $type = $source ? (string) $this->woocommerce_product_type((int) $source->ID) : 'simple';
        }

        $post_title = '' !== $title ? $title : ($source ? (string) $source->post_title . ' (copie)' : '');
        try {
            $class = WC_Product_Factory::get_classname_from_product_type($type);
            if (! $class || ! class_exists($class)) {
                throw new RuntimeException(sprintf('no class for the product type %s.', $type));
            }
            /** @var WC_Product $product */
            $product = new $class();
            $product->set_name($post_title);
            $product->set_status('draft');
            if ('' !== $post_title) {
                // Same rationale as a post draft: never an empty slug in the index.
                $product->set_slug(sanitize_title($post_title));
            }
            // Same deliberate empty-paragraph placeholder as a post or page
            // draft (see handle_create_draft()), where the block editor
            // edits products.
            if (function_exists('use_block_editor_for_post_type') && use_block_editor_for_post_type('product')) {
                $product->set_description('<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->');
            }
            // WooCommerce names an untitled product "Product": the draft
            // keeps the empty title it was asked with, as a post draft would.
            $keep_title = function ($data) use ($post_title) {
                if ('' === $post_title && is_array($data)) {
                    $data['post_title'] = '';
                }
                return $data;
            };
            // WordPress refuses a post with no title, content or excerpt:
            // allowed for this one insert, an untitled draft being asked.
            $allow_empty = '__return_false';
            add_filter('woocommerce_new_product_data', $keep_title);
            if ('' === $post_title) {
                add_filter('wp_insert_post_empty_content', $allow_empty);
            }
            try {
                $new_id = (int) $product->save();
            } finally {
                remove_filter('woocommerce_new_product_data', $keep_title);
                remove_filter('wp_insert_post_empty_content', $allow_empty);
            }
            $created_type = (string) $product->get_type();
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('create product draft (' . $type . ')', $source_post_id, $e);
            return $this->error_response('draft_create_failed', sprintf('WooCommerce could not create the %s product draft. Nothing was created.', $type), 500);
        }
        if ($new_id <= 0) {
            return $this->error_response('draft_create_failed', 'WooCommerce did not create the product draft. Nothing was created.', 500);
        }

        return new WP_REST_Response($this->with_removed_elements(array(
            'success'        => true,
            'wp_post_id'     => $new_id,
            'post_id'        => $new_id,
            'post_title'     => $post_title,
            'post_type'      => 'product',
            'product_type'   => $created_type,
            'source_post_id' => $source_post_id ?: null,
            'preview_url'    => get_preview_post_link($new_id),
        )), 201);
    }

    // ─── POST product/{id}/stock ────────────────────────────────────────────

    /**
     * Writes the quantity in stock of a product or one of its variations,
     * as an absolute value ('set'), only when the quantity now is the one
     * expected: otherwise stock_changed, with the current quantity. A
     * quantity sent twice leaves the same final state.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function handle_product_stock($request)
    {
        $product = $this->product_route_target((int) $request->get_param('post_id'));
        if ($product instanceof WP_REST_Response) {
            return $product;
        }
        $product_id = (int) $product->get_id();
        $body       = $request->get_json_params();
        $body       = is_array($body) ? $body : array();

        $quantity = isset($body['stock_quantity']) ? $body['stock_quantity'] : null;
        if (! is_int($quantity) && ! (is_string($quantity) && preg_match('/^-?\d+$/', $quantity))) {
            return $this->refusal_response($this->invalid_product_field('stock_quantity', 'stock_quantity is the integer quantity to write.'));
        }
        if (! array_key_exists('expected_quantity', $body) || (null !== $body['expected_quantity'] && ! is_int($body['expected_quantity']) && ! (is_string($body['expected_quantity']) && preg_match('/^-?\d+$/', $body['expected_quantity'])))) {
            return $this->refusal_response($this->invalid_product_field('expected_quantity', 'expected_quantity is the quantity read before this write.'));
        }
        $quantity = (int) $quantity;
        $expected = null === $body['expected_quantity'] ? null : (int) $body['expected_quantity'];

        $variation_id = isset($body['variation_id']) && null !== $body['variation_id'] ? $body['variation_id'] : null;
        $target       = $product;
        if (null !== $variation_id) {
            $statuses = $this->product_variation_ids($product_id);
            if (! is_numeric($variation_id) || ! isset($statuses[(int) $variation_id]) || 'trash' === $statuses[(int) $variation_id]) {
                return $this->error_response('variation_not_found', sprintf('Variation %s is not a variation of product %d. Nothing was changed.', is_scalar($variation_id) ? (string) $variation_id : '?', $product_id), 404, array('details' => array('variation_id' => is_numeric($variation_id) ? (int) $variation_id : null)));
            }
            $variation_id = (int) $variation_id;
            $target       = wc_get_product($variation_id);
            if (! $target instanceof WC_Product_Variation) {
                return $this->error_response('variation_not_found', sprintf('Variation %d could not be loaded. Nothing was changed.', $variation_id), 404, array('details' => array('variation_id' => $variation_id)));
            }
        }

        if (true !== $target->get_manage_stock('edit')) {
            return $this->error_response('manage_stock_disabled', sprintf('%s %d does not manage its stock: it has no quantity to write. Nothing was changed.', null === $variation_id ? 'Product' : 'Variation', (int) $target->get_id()), 409, array('details' => array('variation_id' => $variation_id)));
        }
        $current = $target->get_stock_quantity('edit');
        $current = null === $current ? null : (int) $current;
        if ($current !== $expected) {
            return $this->error_response('stock_changed', sprintf('The quantity in stock is %s, not the %s expected: it changed since it was read. Nothing was changed.', null === $current ? 'unset' : (string) $current, null === $expected ? 'unset' : (string) $expected), 409, array('details' => array('current_quantity' => $current, 'variation_id' => $variation_id)));
        }

        $backup_id = $this->take_product_backup($product_id);
        if (is_wp_error($backup_id)) {
            return $this->refusal_response($backup_id);
        }
        try {
            $result = wc_update_product_stock($target, $quantity, 'set');
        } catch (\Throwable $e) {
            return $this->product_write_failure('wc_update_product_stock', $product_id, $e, $backup_id);
        }
        if (false === $result || null === $result) {
            return $this->error_response('product_write_failed', sprintf('WooCommerce did not write the quantity of %d. Nothing was changed; product_backup_id %s holds the state before.', (int) $target->get_id(), $backup_id), 500, array('details' => array('product_backup_id' => $backup_id)));
        }
        $this->record_product_backup_stock($product_id, $backup_id, (int) $target->get_id(), $current, $quantity);
        if (null !== $variation_id) {
            $this->sync_variable_product($product_id);
        }

        $after = wc_get_product((int) $target->get_id());
        return new WP_REST_Response(array(
            'success'           => true,
            'post_id'           => $product_id,
            'post_type'         => 'product',
            'product_backup_id' => $backup_id,
            'variation_id'      => $variation_id,
            'before'            => $current,
            'after'             => $after instanceof WC_Product && null !== $after->get_stock_quantity('edit') ? (int) $after->get_stock_quantity('edit') : $quantity,
            'stock_status'      => $after instanceof WC_Product ? (string) $after->get_stock_status('edit') : null,
        ), 200);
    }
}
