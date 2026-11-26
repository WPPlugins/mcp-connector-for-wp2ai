<?php
/**
 * WooCommerce: what a product is for wp2ai, and the checks every write runs
 * before it touches one.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses (WOOCOMMERCE_PRODUCT_TYPES...).
 *
 * Every call into WooCommerce is third-party code: it is wrapped, alone, in a
 * catch of \Throwable, logged with the call and the product
 * (log_woocommerce_failure()), and a value it could not give is null, never a
 * default that would pass for real data.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_WooCommerce_Module
{
    /**
     * Whether WooCommerce is active and its product API usable. Tested at
     * every product entry point: once WooCommerce is deactivated its
     * functions are gone, and calling one is a critical error.
     *
     * @return bool
     */
    private function woocommerce_active()
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    /**
     * Logs a WooCommerce call that threw, so it can be acted on: the call,
     * the product, the exception class, its cleaned message and file:line.
     *
     * @param string     $call       What was called (e.g. "WC_Product::get_sku").
     * @param int        $product_id Product or variation concerned, 0 for none.
     * @param \Throwable $e          What it threw.
     * @return void
     */
    private function log_woocommerce_failure($call, $product_id, $e)
    {
        $post    = $product_id > 0 ? get_post((int) $product_id) : null;
        $message = $post instanceof WP_Post ? $this->scrub_seo_warning_text($e->getMessage(), $post) : substr((string) $e->getMessage(), 0, 500);
        $file    = $this->scrub_seo_warning_file($e->getFile());
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log(sprintf(
            'wp2ai: WooCommerce call %s failed for product %d — %s: %s in %s:%d.',
            $call,
            (int) $product_id,
            get_class($e),
            $message,
            null !== $file ? $file : 'unknown file',
            (int) $e->getLine()
        ));
    }

    /**
     * The WooCommerce type of a product ('simple', 'variable'... or a type
     * another extension adds), read by WooCommerce's own factory.
     *
     * @param int $product_id Product ID.
     * @return string|null Null when WooCommerce could not tell.
     */
    private function woocommerce_product_type($product_id)
    {
        try {
            $type = WC_Product_Factory::get_product_type((int) $product_id);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('WC_Product_Factory::get_product_type', (int) $product_id, $e);
            return null;
        }
        return is_string($type) && '' !== $type ? $type : null;
    }

    /**
     * Why a write must not touch this post, checked before anything is
     * written, on every write route:
     *   - a variation is part of its product, never a content of its own:
     *     not_a_product (422);
     *   - a product while WooCommerce is inactive: woocommerce_inactive (409),
     *     since nothing could keep its WooCommerce data consistent;
     *   - a product of a type another extension adds (bundle, subscription...):
     *     unsupported_product_type (422), with the type received;
     *   - a product WooCommerce cannot tell the type of: product_unreadable
     *     (500), logged.
     * Any other post passes.
     *
     * @param WP_Post $post Target of the write.
     * @return WP_Error|null The refusal, its data holding status and details.
     */
    private function write_target_refusal($post)
    {
        if (! $post instanceof WP_Post) {
            return null;
        }
        if ('product_variation' === $post->post_type) {
            return new WP_Error(
                'not_a_product',
                sprintf('Content %d is a product variation: it is changed through its product (product/{id}/variations or product/{id}/stock), never as a content of its own. Nothing was changed.', (int) $post->ID),
                array('status' => 422, 'details' => array('post_id' => (int) $post->ID, 'parent_id' => (int) $post->post_parent))
            );
        }
        if ('product' !== $post->post_type) {
            return null;
        }
        if (! $this->woocommerce_active()) {
            return new WP_Error(
                'woocommerce_inactive',
                sprintf('Product %d cannot be changed while WooCommerce is inactive on this site. Nothing was changed.', (int) $post->ID),
                array('status' => 409)
            );
        }
        $type = $this->woocommerce_product_type((int) $post->ID);
        if (null === $type) {
            return new WP_Error(
                'product_unreadable',
                sprintf('WooCommerce could not read the type of product %d. Nothing was changed.', (int) $post->ID),
                array('status' => 500)
            );
        }
        if (! in_array($type, self::WOOCOMMERCE_PRODUCT_TYPES, true)) {
            return new WP_Error(
                'unsupported_product_type',
                sprintf('Product %d is of type "%s", added by another extension: wp2ai changes only the types WooCommerce provides (%s). Nothing was changed.', (int) $post->ID, $type, implode(', ', self::WOOCOMMERCE_PRODUCT_TYPES)),
                array('status' => 422, 'details' => array('received' => $type))
            );
        }
        return null;
    }

    // ─── Sync: the product as upsert_wp_posts reads it ──────────────────────

    /**
     * Calls one WooCommerce read, alone, and gives null when it throws: the
     * failure is logged and its field named in $warnings (read_warnings),
     * so the product is still sent, with that one fact unknown.
     *
     * @param string   $call       What is called, for the log.
     * @param int      $product_id Product or variation read.
     * @param callable $read       The read.
     * @param string[] $warnings   Receives $field on failure.
     * @param string   $field      Field the value is sent as.
     * @return mixed
     */
    private function woocommerce_read($call, $product_id, callable $read, array &$warnings, $field)
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure($call, (int) $product_id, $e);
            $warnings[] = $field;
            return null;
        }
    }

    /**
     * A WooCommerce date as upsert_wp_posts takes it: ISO 8601, or null.
     *
     * @param mixed $date WC_DateTime|null.
     * @return string|null
     */
    private function woocommerce_iso_date($date)
    {
        return $date instanceof DateTimeInterface ? $date->format('c') : null;
    }

    /**
     * Reads the props of a product or variation that both share, as stored
     * ('edit' context: the values themselves, no display filter), each
     * through woocommerce_read().
     *
     * @param WC_Product $product  Product or variation.
     * @param string[]   $warnings Receives the fields not read.
     * @param string     $prefix   Prefix of the warning names ("" or "variations[31].").
     * @return array<string, mixed>
     */
    private function woocommerce_common_props($product, array &$warnings, $prefix)
    {
        $id    = (int) $product->get_id();
        $props = array();
        $plain = array(
            'sku'           => 'get_sku',
            'regular_price' => 'get_regular_price',
            'sale_price'    => 'get_sale_price',
            'manage_stock'  => 'get_manage_stock',
            'stock_quantity' => 'get_stock_quantity',
            'stock_status'  => 'get_stock_status',
            'backorders'    => 'get_backorders',
            'weight'        => 'get_weight',
            'length'        => 'get_length',
            'width'         => 'get_width',
            'height'        => 'get_height',
        );
        foreach ($plain as $field => $method) {
            $props[$field] = $this->woocommerce_read('WC_Product::' . $method, $id, function () use ($product, $method) {
                return $product->$method('edit');
            }, $warnings, $prefix . $field);
        }
        foreach (array('regular_price', 'sale_price', 'sku', 'weight', 'length', 'width', 'height') as $field) {
            if (null !== $props[$field]) {
                $props[$field] = (string) $props[$field];
            }
        }
        $props['manage_stock']   = null === $props['manage_stock'] ? null : (bool) $props['manage_stock'];
        $props['stock_quantity'] = null === $props['stock_quantity'] || '' === $props['stock_quantity'] ? null : (int) $props['stock_quantity'];
        foreach (array('stock_status' => array('instock', 'outofstock', 'onbackorder'), 'backorders' => array('no', 'notify', 'yes')) as $field => $allowed) {
            if (null !== $props[$field] && ! in_array($props[$field], $allowed, true)) {
                $warnings[]     = $prefix . $field;
                $props[$field]  = null;
            }
        }
        foreach (array('date_on_sale_from' => 'get_date_on_sale_from', 'date_on_sale_to' => 'get_date_on_sale_to') as $field => $method) {
            $props[$field] = $this->woocommerce_read('WC_Product::' . $method, $id, function () use ($product, $method) {
                return $this->woocommerce_iso_date($product->$method('edit'));
            }, $warnings, $prefix . $field);
        }
        $props['image_id'] = $this->woocommerce_read('WC_Product::get_image_id', $id, function () use ($product) {
            $image = (int) $product->get_image_id('edit');
            return $image > 0 ? $image : null;
        }, $warnings, $prefix . 'image_id');
        return $props;
    }

    /**
     * The woocommerce block of a product for upsert_wp_posts (contract of
     * wp2ai-supabase, upsert_wp_posts: type, prices, stock, attributes,
     * variations...). A value WooCommerce could not give is null and named
     * in read_warnings; the product is sent all the same.
     *
     * @param WP_Post $post Product.
     * @return array<string, mixed>
     * @throws RuntimeException When WooCommerce cannot load the product or
     *                          tell its type: the product is left out of the
     *                          batch (push_posts()), never sent half-read.
     */
    private function product_woocommerce_block($post)
    {
        $id       = (int) $post->ID;
        $warnings = array();
        $product  = null;
        try {
            $product = wc_get_product($id);
        } catch (\Throwable $e) {
            $this->log_woocommerce_failure('wc_get_product', $id, $e);
        }
        if (! $product instanceof WC_Product) {
            throw new RuntimeException(esc_html(sprintf('WooCommerce could not load product %d.', $id)));
        }
        $type = $this->woocommerce_read('WC_Product::get_type', $id, function () use ($product) {
            return $product->get_type();
        }, $warnings, 'type');
        if (! is_string($type) || '' === $type) {
            throw new RuntimeException(esc_html(sprintf('WooCommerce could not tell the type of product %d.', $id)));
        }
        $block = array('type' => $type);
        if (! in_array($type, self::WOOCOMMERCE_PRODUCT_TYPES, true)) {
            // Refused by wp2ai (unsupported_product_type): nothing else to read.
            return $block;
        }

        $block['global_unique_id'] = is_callable(array($product, 'get_global_unique_id'))
            ? $this->woocommerce_read('WC_Product::get_global_unique_id', $id, function () use ($product) {
                return (string) $product->get_global_unique_id('edit');
            }, $warnings, 'global_unique_id')
            : null;
        $block = array_merge($block, $this->woocommerce_common_props($product, $warnings, ''));
        $block['price'] = $this->woocommerce_read('WC_Product::get_price', $id, function () use ($product) {
            return (string) $product->get_price();
        }, $warnings, 'price');
        $block['on_sale'] = $this->woocommerce_read('WC_Product::is_on_sale', $id, function () use ($product) {
            return (bool) $product->is_on_sale();
        }, $warnings, 'on_sale');

        $block['gallery'] = $this->woocommerce_read('WC_Product::get_gallery_image_ids', $id, function () use ($product) {
            $gallery = array();
            foreach ((array) $product->get_gallery_image_ids('edit') as $image_id) {
                $alt       = get_post_meta((int) $image_id, '_wp_attachment_image_alt', true);
                $gallery[] = array('id' => (int) $image_id, 'alt' => is_string($alt) ? $alt : null);
            }
            return $gallery;
        }, $warnings, 'gallery');
        if (null === $block['gallery']) {
            $block['gallery'] = array();
        }

        $block['catalog_visibility'] = $this->woocommerce_read('WC_Product::get_catalog_visibility', $id, function () use ($product) {
            $v = (string) $product->get_catalog_visibility('edit');
            return in_array($v, array('visible', 'catalog', 'search', 'hidden'), true) ? $v : null;
        }, $warnings, 'catalog_visibility');
        $block['featured'] = $this->woocommerce_read('WC_Product::get_featured', $id, function () use ($product) {
            return (bool) $product->get_featured('edit');
        }, $warnings, 'featured');
        $block['reviews_allowed'] = $this->woocommerce_read('WC_Product::get_reviews_allowed', $id, function () use ($product) {
            return (bool) $product->get_reviews_allowed('edit');
        }, $warnings, 'reviews_allowed');

        foreach (array('category_ids' => 'get_category_ids', 'tag_ids' => 'get_tag_ids', 'upsell_ids' => 'get_upsell_ids', 'cross_sell_ids' => 'get_cross_sell_ids') as $field => $method) {
            $ids = $this->woocommerce_read('WC_Product::' . $method, $id, function () use ($product, $method) {
                return array_values(array_map('intval', (array) $product->$method('edit')));
            }, $warnings, $field);
            $block[$field] = null === $ids ? array() : $ids;
        }
        $brands = $this->woocommerce_read('product brands', $id, function () use ($product, $id) {
            if (is_callable(array($product, 'get_brand_ids'))) {
                return array_values(array_map('intval', (array) $product->get_brand_ids('edit')));
            }
            if (taxonomy_exists('product_brand')) {
                $terms = wp_get_post_terms($id, 'product_brand', array('fields' => 'ids'));
                return is_wp_error($terms) ? null : array_values(array_map('intval', $terms));
            }
            return array();
        }, $warnings, 'brand_ids');
        $block['brand_ids'] = null === $brands ? array() : $brands;

        $attributes = $this->woocommerce_read('WC_Product::get_attributes', $id, function () use ($product) {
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
                    'taxonomy'  => $attribute->is_taxonomy() ? (string) $attribute->get_name() : null,
                    'options'   => $options,
                    'visible'   => (bool) $attribute->get_visible(),
                    'variation' => (bool) $attribute->get_variation(),
                    'position'  => (int) $attribute->get_position(),
                );
            }
            return $list;
        }, $warnings, 'attributes');
        $block['attributes'] = null === $attributes ? array() : $attributes;

        if ('variable' === $type) {
            $block['default_attributes'] = $this->woocommerce_read('WC_Product::get_default_attributes', $id, function () use ($product) {
                return array_map('strval', (array) $product->get_default_attributes('edit'));
            }, $warnings, 'default_attributes');
            $block['variations'] = $this->product_variations_block($product, $warnings);
        }
        if ('grouped' === $type) {
            $children = $this->woocommerce_read('WC_Product::get_children', $id, function () use ($product) {
                return array_values(array_map('intval', (array) $product->get_children('edit')));
            }, $warnings, 'children');
            $block['children'] = null === $children ? array() : $children;
        }
        if ('external' === $type) {
            foreach (array('product_url' => 'get_product_url', 'button_text' => 'get_button_text') as $field => $method) {
                $block[$field] = $this->woocommerce_read('WC_Product::' . $method, $id, function () use ($product, $method) {
                    return (string) $product->$method('edit');
                }, $warnings, $field);
            }
        }

        $block['read_warnings'] = array_values(array_unique($warnings));
        return $block;
    }

    /**
     * The variations of a variable product for its woocommerce block, each
     * read on its own: one WooCommerce cannot load is left out and named in
     * read_warnings, the others are sent.
     *
     * @param WC_Product $product  Variable product.
     * @param string[]   $warnings Receives the fields not read.
     * @return array[]
     */
    private function product_variations_block($product, array &$warnings)
    {
        $parent_id = (int) $product->get_id();
        $ids       = $this->woocommerce_read('WC_Product_Variable::get_children', $parent_id, function () use ($product) {
            return array_values(array_map('intval', (array) $product->get_children('edit')));
        }, $warnings, 'variations');
        $list = array();
        foreach ((array) $ids as $variation_id) {
            $prefix    = 'variations[' . (int) $variation_id . '].';
            $variation = $this->woocommerce_read('wc_get_product', (int) $variation_id, function () use ($variation_id) {
                return wc_get_product((int) $variation_id);
            }, $warnings, 'variations[' . (int) $variation_id . ']');
            if (! $variation instanceof WC_Product) {
                if (! in_array('variations[' . (int) $variation_id . ']', $warnings, true)) {
                    $warnings[] = 'variations[' . (int) $variation_id . ']';
                }
                continue;
            }
            $entry = array(
                'id'     => (int) $variation_id,
                'status' => $this->woocommerce_read('WC_Product_Variation::get_status', (int) $variation_id, function () use ($variation) {
                    return (string) $variation->get_status('edit');
                }, $warnings, $prefix . 'status'),
                'attributes' => $this->woocommerce_read('WC_Product_Variation::get_attributes', (int) $variation_id, function () use ($variation) {
                    return array_map('strval', (array) $variation->get_attributes('edit'));
                }, $warnings, $prefix . 'attributes'),
            );
            $entry = array_merge($entry, $this->woocommerce_common_props($variation, $warnings, $prefix));
            $entry['description'] = $this->woocommerce_read('WC_Product_Variation::get_description', (int) $variation_id, function () use ($variation) {
                return (string) $variation->get_description('edit');
            }, $warnings, $prefix . 'description');
            $list[] = $entry;
        }
        return $list;
    }

    /**
     * A product's entry of upsert_wp_posts: the post entry push_posts()
     * built, with the woocommerce block, the category facts read on
     * product_cat against default_product_cat, has_media that counts the
     * product image and gallery, and a content_hash that also covers the
     * product's content family (slug, gallery, attributes, terms, linked
     * products) — never its prices or stock, which the server's own
     * fingerprint covers.
     *
     * @param array   $item Entry built by push_posts().
     * @param WP_Post $post Product.
     * @return array
     * @throws RuntimeException When WooCommerce is inactive or cannot load
     *                          the product: left out of the batch.
     */
    private function product_sync_item(array $item, $post)
    {
        if (! $this->woocommerce_active()) {
            throw new RuntimeException(sprintf('Product %d is not sent while WooCommerce is inactive.', (int) $post->ID));
        }
        $block             = $this->product_woocommerce_block($post);
        $item['woocommerce'] = $block;

        $categories = $this->product_category_facts((int) $post->ID);
        $item['categories_count']          = $categories['count'];
        $item['has_default_category_only'] = $categories['default_only'];

        $has_image = !empty($block['image_id']) || !empty($block['gallery']);
        if ($has_image) {
            $item['has_media'] = true;
        }

        $family = array(
            (string) $post->post_name,
            isset($block['image_id']) ? $block['image_id'] : null,
            isset($block['gallery']) ? $block['gallery'] : array(),
            isset($block['attributes']) ? $block['attributes'] : array(),
            isset($block['default_attributes']) ? $block['default_attributes'] : null,
            $categories['keys'],
            isset($block['tag_ids']) ? $block['tag_ids'] : array(),
            isset($block['brand_ids']) ? $block['brand_ids'] : array(),
            isset($block['upsell_ids']) ? $block['upsell_ids'] : array(),
            isset($block['cross_sell_ids']) ? $block['cross_sell_ids'] : array(),
            isset($block['children']) ? $block['children'] : array(),
            isset($block['product_url']) ? $block['product_url'] : null,
            isset($block['button_text']) ? $block['button_text'] : null,
        );
        // Serialized, as content_hash_v2() does: stable whatever the encoding.
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only, never stored nor unserialized.
        $item['content_hash'] = 'v2:' . hash('sha256', serialize(array((string) $item['content_hash'], $family)));
        return $item;
    }

    /**
     * categories_count and has_default_category_only of a product, on
     * product_cat: the categories other than default_product_cat (the one
     * WooCommerce gives a product with none), and "id:slug:name" of each for
     * the content hash.
     *
     * @param int $product_id Product ID.
     * @return array{count: int|null, default_only: bool|null, keys: string[]}
     */
    private function product_category_facts($product_id)
    {
        $terms = taxonomy_exists('product_cat') ? wp_get_post_terms((int) $product_id, 'product_cat') : array();
        if (is_wp_error($terms)) {
            return array('count' => null, 'default_only' => null, 'keys' => array());
        }
        $default = (int) get_option('default_product_cat', 0);
        $count   = 0;
        $keys    = array();
        foreach ((array) $terms as $term) {
            if (! $term instanceof WP_Term) {
                continue;
            }
            $keys[] = (int) $term->term_id . ':' . (string) $term->slug . ':' . (string) $term->name;
            if ((int) $term->term_id !== $default) {
                $count++;
            }
        }
        sort($keys, SORT_STRING);
        return array('count' => $count, 'default_only' => 0 === $count, 'keys' => $keys);
    }

    /**
     * The WooCommerce state of the site for every upsert_wp_posts envelope:
     * woocommerce_active always (false makes wp2ai mark the products
     * unavailable, never delete them), and when active its version, the
     * shop's currency code and its symbol, decoded (an HTML entity such as
     * &euro; is sent as €). A value that cannot be read is left out: the
     * stored one is kept.
     *
     * @return array<string, mixed>
     */
    private function woocommerce_envelope()
    {
        if (! $this->woocommerce_active()) {
            return array('woocommerce_active' => false);
        }
        $envelope = array('woocommerce_active' => true);
        $warnings = array();
        $version  = $this->woocommerce_read('WC()->version', 0, function () {
            return defined('WC_VERSION') ? (string) WC_VERSION : (string) WC()->version;
        }, $warnings, 'woocommerce_version');
        if (is_string($version) && preg_match('/^[0-9A-Za-z.+-]{1,32}$/', $version)) {
            $envelope['woocommerce_version'] = $version;
        }
        $currency = function_exists('get_woocommerce_currency') ? $this->woocommerce_read('get_woocommerce_currency', 0, function () {
            return (string) get_woocommerce_currency();
        }, $warnings, 'woocommerce_currency') : null;
        if (is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency)) {
            $envelope['woocommerce_currency'] = $currency;
        }
        $symbol = function_exists('get_woocommerce_currency_symbol') ? $this->woocommerce_read('get_woocommerce_currency_symbol', 0, function () {
            return trim(html_entity_decode((string) get_woocommerce_currency_symbol(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }, $warnings, 'woocommerce_currency_symbol') : null;
        if (is_string($symbol) && '' !== $symbol && (function_exists('mb_strlen') ? mb_strlen($symbol, 'UTF-8') : strlen($symbol)) <= 8) {
            $envelope['woocommerce_currency_symbol'] = $symbol;
        }
        return $envelope;
    }

    // ─── Sync: stock-only push (sales) ──────────────────────────────────────

    /**
     * The stock facts of a product or variation, as stored: manage_stock,
     * stock_quantity, stock_status, backorders (read, never written).
     *
     * @param WC_Product $product  Product or variation.
     * @param string[]   $warnings Receives the fields not read.
     * @return array<string, mixed>
     */
    private function woocommerce_stock_facts($product, array &$warnings)
    {
        $props = $this->woocommerce_common_props($product, $warnings, '');
        return array(
            'manage_stock'   => $props['manage_stock'],
            'stock_quantity' => $props['stock_quantity'],
            'stock_status'   => $props['stock_status'],
            'backorders'     => $props['backorders'],
        );
    }

    /**
     * Sends the stock of the products and variations whose stock changed in
     * this request (a sale, a refund, an edit) as a stock-only push of
     * upsert_wp_posts: {stock_only: true, stock_data: [{wp_post_id,
     * manage_stock, stock_quantity, stock_status, backorders, variations:
     * [{id, ...}]}]}, one entry per product. A product whose full push also
     * leaves at the end of this request is left to it: it carries the same
     * facts. A product or variation WooCommerce cannot load is left out,
     * logged: its stock reaches wp2ai with its next sync.
     *
     * Runs at shutdown, after the response is handed back when the server
     * allows it, with the short timeout of the save push.
     *
     * @param int[] $ids Product and variation IDs.
     * @return void
     */
    public function flush_stock_pushes(array $ids)
    {
        if (! $this->woocommerce_active()) {
            return;
        }
        $connector_id     = (string) WP2AI_Storage::get('connector_id');
        $connector_secret = (string) WP2AI_Storage::get('connector_secret');
        if ('' === $connector_id || '' === $connector_secret) {
            return;
        }

        $entries = array();
        foreach ($ids as $id) {
            $warnings = array();
            $product  = $this->woocommerce_read('wc_get_product', (int) $id, function () use ($id) {
                return wc_get_product((int) $id);
            }, $warnings, 'product');
            if (! $product instanceof WC_Product) {
                continue;
            }
            $facts = $this->woocommerce_stock_facts($product, $warnings);
            if ($product instanceof WC_Product_Variation) {
                $parent_id = (int) $product->get_parent_id();
                if ($parent_id <= 0) {
                    continue;
                }
                if (! isset($entries[$parent_id])) {
                    $entries[$parent_id] = array('wp_post_id' => $parent_id);
                }
                $entries[$parent_id]['variations'][] = array_merge(array('id' => (int) $id), $facts);
            } else {
                $entries[(int) $id] = array_merge(isset($entries[(int) $id]) ? $entries[(int) $id] : array(), array('wp_post_id' => (int) $id), $facts);
            }
        }
        foreach (array_keys($entries) as $product_id) {
            $post = get_post((int) $product_id);
            if (isset(self::$pending_push_ids[(int) $product_id]) && $post && 'publish' === $post->post_status) {
                unset($entries[$product_id]);
            }
        }
        if (empty($entries)) {
            return;
        }

        $body = array_merge(array(
            'connector_id'          => $connector_id,
            'connector_secret_hash' => hash('sha256', $connector_secret),
            'stock_only'            => true,
            'stock_data'            => array_values($entries),
        ), $this->get_version_payload(), $this->woocommerce_envelope(), $this->blocking_diagnostic_envelope());

        $this->finish_response_to_visitor();
        try {
            $response = wp_remote_post(
                trailingslashit(WP2AI_API_BASE_URL) . 'upsert_wp_posts',
                array(
                    'timeout'  => self::POST_PUSH_TIMEOUT,
                    'blocking' => true,
                    'headers'  => array('Content-Type' => 'application/json'),
                    'body'     => wp_json_encode($body),
                )
            );
        } catch (\Throwable $e) {
            $response = new WP_Error('http_request_failed', sprintf('The HTTP request to upsert_wp_posts threw %s: %s', get_class($e), $e->getMessage()));
        }
        $failure = $this->api_response_failure($response);
        if (null !== $failure) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: the stock push of products %s failed — %s. Their stock reaches wp2ai with each product\'s next sync.',
                implode(', ', array_keys($entries)),
                $this->describe_api_failure($failure)
            ));
        }
    }

    /**
     * Whether an error is a refusal built with its own HTTP status
     * (write_target_refusal()...), answered as is by refusal_response().
     *
     * @param mixed $error Value to test.
     * @return bool
     */
    private function is_refusal($error)
    {
        if (! is_wp_error($error)) {
            return false;
        }
        $data = $error->get_error_data();
        return is_array($data) && isset($data['status']);
    }

    /**
     * A WP_Error built with a status and details (write_target_refusal()...)
     * as a REST error response: {success: false, error: {code, message,
     * details?}}.
     *
     * @param WP_Error $error          The refusal.
     * @param int      $default_status Status when the error carries none.
     * @return WP_REST_Response
     */
    private function refusal_response(WP_Error $error, $default_status = 422)
    {
        $data   = $error->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : (int) $default_status;
        $extra  = is_array($data) && isset($data['details']) && is_array($data['details']) ? array('details' => $data['details']) : array();
        return $this->error_response($error->get_error_code(), $error->get_error_message(), $status, $extra);
    }
}
