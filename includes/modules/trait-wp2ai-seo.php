<?php
/**
 * SEO: settings and templates of the active SEO plugin, reading and writing SEO values, and the SEO scrape queue.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Seo_Module
{
    /**
     * Computes an MD5 hash of the SEO settings that shape the rendered titles
     * and descriptions.
     *
     * Used to detect when they change between syncs so all posts can be
     * re-scraped. Two parts: the option(s) where the active plugin stores its
     * titles (RankMath, Yoast SEO, SEOPress, AIOSEO; site name and tagline
     * without one), and the seo_settings sent with the same request — so any
     * of its values that shape the rendering (seo_plugin, title_separator,
     * site_name, templates of every synced type, render_options) changes the
     * hash too. plugin_version is left out: a plugin update does not change a
     * rendered title, and would otherwise send every page of every site back
     * to the scraper.
     *
     * '' when any of it could not be read — a setting sent null because its
     * read threw (see guard_seo_setting_read()), or one of the options below:
     * a hash of unreadable settings is not the site's, and upsert_wp_posts
     * neither stores an empty hash nor treats it as a change, so nothing is
     * re-scraped for a failed read and the stored hash stays.
     *
     * @param array $settings What get_seo_settings() returned for this request.
     * @return string MD5 hash, or ''.
     */
    private function get_seo_template_hash(array $settings)
    {
        if ( $this->seo_settings_read_failed ) {
            return '';
        }
        try {
            $source = $this->seo_template_hash_source();
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: SEO template options read failed — %s: %s in %s:%d. seo_template_hash sent empty; the stored one stays.', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
            return '';
        }
        unset( $settings['plugin_version'] );
        return md5( $source . '|' . wp_json_encode( $settings ) );
    }

    /**
     * The option(s) where the active plugin stores its titles, as one string,
     * for get_seo_template_hash(). Throws when a read throws (an option filter
     * of another plugin).
     *
     * @return string
     */
    private function seo_template_hash_source()
    {
        if ( 'renders' === $this->squirrly_state() ) {
            // Its patterns and switches only: the rest of sq_options changes all
            // the time (sitemap cache, menu visits, onboarding).
            $tools  = 'SQ_Classes_Helpers_Tools';
            $source = wp_json_encode( array(
                'patterns'            => $tools::getOption( 'patterns' ),
                'sq_auto_title'       => $tools::getOption( 'sq_auto_title' ),
                'sq_auto_description' => $tools::getOption( 'sq_auto_description' ),
                'sq_auto_pattern'     => $tools::getOption( 'sq_auto_pattern' ),
                'sq_metas'            => $tools::getOption( 'sq_metas' ),
                'sq_ml_patterns'      => get_option( 'sq_ml_patterns', null ),
            ) );
        } elseif ( class_exists( 'RankMath' ) ) {
            $source = wp_json_encode( (array) get_option( 'rank-math-options-titles', array() ) );
        } elseif ( defined( 'WPSEO_VERSION' ) ) {
            $source = wp_json_encode( (array) get_option( 'wpseo_titles', array() ) );
        } elseif ( function_exists( 'seopress_init' ) ) {
            $source = wp_json_encode( (array) get_option( 'seopress_titles_option_name', array() ) );
        } elseif ( defined( 'AIOSEO_VERSION' ) ) {
            // The separator lives in aioseo_options (app/Common/Options/Options.php:537),
            // the post-type templates in aioseo_options_dynamic
            // (app/Common/Options/DynamicOptions.php:72) — not in aioseo_options_internal.
            $source = (string) get_option( 'aioseo_options', '' ) . '|' . (string) get_option( 'aioseo_options_dynamic', '' );
        } else {
            // No known SEO plugin — blog name + tagline as fallback template signal.
            $source = get_bloginfo( 'name' ) . get_bloginfo( 'description' );
        }
        return $source;
    }

    /**
     * Returns the SEO settings of the site for server-side projection, as the
     * active SEO plugin itself uses them.
     *
     * Used by the MCP submit_for_review tool to project the rendered SEO title
     * and description of a content before it is published. Sent on every sync
     * alongside seo_template_hash — overwrites the previous value in
     * wp_connections.seo_settings so it stays current with plugin config.
     *
     * The complete contract — every key, its possible values and what each
     * means, per plugin — is docs/seo-settings-contract.md. In short:
     *
     *   seo_plugin      'rankmath' | 'yoast' | 'seopress' | 'aioseo' | 'squirrly' | 'none',
     *                   or the slug of an unsupported SEO plugin.
     *   title_separator the separator as displayed in the <title> tag, with the
     *                   single spaces the default templates put around it.
     *   site_name       the raw blogname option, as every SEO plugin reads it with
     *                   get_bloginfo( 'name' ): stored HTML-escaped by WordPress,
     *                   sent unchanged, like render_options.site_tagline.
     *   post_title_tpl  equal to templates.post.title_tpl / desc_tpl.
     *   post_desc_tpl
     *   plugin_version  the wp2ai plugin version that produced these settings.
     *   templates       one entry per synced post type: {title_tpl, desc_tpl},
     *                   as stored in the SEO plugin, in its own syntax. '' = the
     *                   plugin holds no template for it and applies its native
     *                   fallback; null = unreadable or not applicable.
     *   render_options  every other setting, of the active plugin and of
     *                   WordPress, that changes the rendered title or description
     *                   of a post or a page (see read_seo_render_options()). In
     *                   each, null only means unreadable; a page ID is 0 when
     *                   there is no such page.
     *
     * Every value comes from the plugin's own API or storage. A value that
     * cannot be read is sent null — never a default — and reported as a
     * seo_read_warnings item (field null) on the first post of the batch.
     *
     * @param WP_Post|null $post First post of the batch, for the warnings.
     * @return array
     */
    private function get_seo_settings($post = null)
    {
        $this->seo_settings_read_failed = false;
        $plugin = $this->detect_active_seo_plugin();

        if ( null === $plugin ) {
            $unmanaged = $this->detect_unmanaged_seo_plugin();
            if ( null !== $unmanaged ) {
                // Its settings are as unreadable as its values: all null, one
                // warning shared with the posts (record_unmanaged_seo_plugin()).
                if ( $post ) {
                    $this->record_unmanaged_seo_plugin( $unmanaged, $post );
                }
                $templates = array();
                foreach ( self::SEO_SYNCED_POST_TYPES as $type ) {
                    $templates[ $type ] = array( 'title_tpl' => null, 'desc_tpl' => null );
                }
                return array(
                    'seo_plugin'      => $unmanaged,
                    'title_separator' => null,
                    'site_name'       => null,
                    'post_title_tpl'  => null,
                    'post_desc_tpl'   => null,
                    'plugin_version'  => WP2AI_CONNECTOR_VERSION,
                    'templates'       => $templates,
                    'render_options'  => $this->read_seo_render_options( $unmanaged, $post ),
                );
            }

            // WordPress native behaviour: the separator and site name of
            // wp_core_document_title(), wp2ai's generic title template, and no
            // description template: WordPress renders no meta description,
            // which is why resolve_post_seo() sends the description null.
            $templates = array();
            foreach ( self::SEO_SYNCED_POST_TYPES as $type ) {
                $templates[ $type ] = array( 'title_tpl' => '%title% %sep% %sitename%', 'desc_tpl' => null );
            }
            return array(
                'seo_plugin'      => 'none',
                // document_title_separator is a filter any plugin can hook.
                'title_separator' => $this->guard_seo_setting_read( 'none', 'title_separator', $post, function () {
                    return $this->wp_core_title_separator();
                } ),
                'site_name'       => $this->guard_seo_setting_read( 'none', 'site_name', $post, function () {
                    return $this->read_raw_bloginfo( 'name' );
                } ),
                'post_title_tpl'  => $templates['post']['title_tpl'],
                'post_desc_tpl'   => $templates['post']['desc_tpl'],
                'plugin_version'  => WP2AI_CONNECTOR_VERSION,
                'templates'       => $templates,
                'render_options'  => $this->read_seo_render_options( 'none', $post ),
            );
        }

        $templates = array();
        foreach ( self::SEO_SYNCED_POST_TYPES as $type ) {
            $templates[ $type ] = array(
                'title_tpl' => $this->read_seo_template( $plugin, $type, 'title', $post ),
                'desc_tpl'  => $this->read_seo_template( $plugin, $type, 'desc', $post ),
            );
        }

        return array(
            'seo_plugin'      => $plugin,
            'title_separator' => $this->read_seo_plugin_setting( $plugin, 'title_separator', $post ),
            'site_name'       => $this->read_seo_plugin_setting( $plugin, 'site_name', $post ),
            'post_title_tpl'  => $templates['post']['title_tpl'],
            'post_desc_tpl'   => $templates['post']['desc_tpl'],
            'plugin_version'  => WP2AI_CONNECTOR_VERSION,
            'templates'       => $templates,
            'render_options'  => $this->read_seo_render_options( $plugin, $post ),
        );
    }

    /**
     * Runs one site-level SEO setting read, guarded like read_seo_field(): any
     * failure yields null, a warning with field null on the first post of the
     * batch, and a line in the PHP error log. Never a default value.
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin(), or 'none'.
     * @param string       $label  What is read, for the log line.
     * @param WP_Post|null $post   First post of the batch, for the warning.
     * @param callable     $read   Returns the value; throws on failure.
     * @return mixed|null
     */
    private function guard_seo_setting_read($plugin, $label, $post, callable $read)
    {
        try {
            return $read();
        } catch ( \Throwable $e ) {
            $this->seo_settings_read_failed = true;
            if ( $post ) {
                $this->record_seo_read_failure( $plugin, null, $post, $e, $label . ' setting' );
            } else {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log( sprintf( 'wp2ai: %s %s setting read failed — %s: %s in %s:%d. Sent as null.', $plugin, $label, get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
            }
            return null;
        }
    }

    /**
     * Reads the separator or the site name from the active plugin
     * (read_seo_plugin_settings()), as a string, guarded.
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin().
     * @param string       $key    'title_separator' | 'site_name'.
     * @param WP_Post|null $post   First post of the batch, for the warning.
     * @return string|null
     */
    private function read_seo_plugin_setting($plugin, $key, $post)
    {
        return $this->guard_seo_setting_read( $plugin, $key, $post, function () use ( $plugin, $key ) {
            $value = $this->read_seo_plugin_settings( $plugin, $key );
            if ( ! is_string( $value ) ) {
                throw new \UnexpectedValueException( sprintf( 'The %s setting read returned %s instead of a string.', esc_html( $key ), esc_html( gettype( $value ) ) ) );
            }
            if ( 'site_name' === $key ) {
                // Sent as stored: no decoding, no trim.
                return $value;
            }
            $value = trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
            if ( '' === $value ) {
                throw new \UnexpectedValueException( 'The title separator read is empty.' );
            }
            return ' ' . $value . ' ';
        } );
    }

    /**
     * The raw read of the separator or the site name, per plugin. Throws on any
     * plugin error; the caller turns that into null plus a warning.
     *
     * Rank Math 1.0.279
     *   separator  rank_math()->variables->get_sep(): titles.title_separator
     *              through the rank_math/settings/title_separator filter, as
     *              htmlentities (includes/replace-variables/class-basic-variables.php:253-257)
     *   site name  %sitename% is get_sitename(): wp_strip_all_tags( get_bloginfo( 'name' ), true )
     *              (class-basic-variables.php:264-275)
     * Yoast SEO 28.6
     *   separator  YoastSEO()->helpers->options->get_title_separator(): the code
     *              stored in wpseo_titles['separator'] mapped to its character,
     *              as an HTML entity for the dashes (src/helpers/options-helper.php:60-85,
     *              inc/options/class-wpseo-option-titles.php:34 and :932-)
     *   site name  %%sitename%% is YoastSEO()->helpers->site->get_site_name():
     *              wp_strip_all_tags( get_bloginfo( 'name' ), true ) (src/helpers/site-helper.php:15-17,
     *              inc/class-wpseo-replace-vars.php:515-526)
     * SEOPress 10.2
     *   separator  TitleOption::getSeparator(), '-' when unset (src/Services/Options/TitleOption.php:79-86),
     *              through the seopress_get_tag_separator_value filter (src/Tags/Separator.php:34-43)
     *   site name  the %%sitetitle%% tag: get_bloginfo( 'name' ), raw (src/Tags/SiteTitle.php:34-35)
     * All in One SEO 5.0.2
     *   separator  options->searchAppearance->global->separator, entity-decoded as
     *              the #separator_sa tag does (app/Common/Utils/Tags.php:1215-1216,
     *              default app/Common/Options/Options.php:289)
     *   site name  the #site_title tag: decodeHtmlEntities( get_bloginfo( 'name' ) )
     *              (app/Common/Utils/Tags.php:1263-1265)
     * Squirrly SEO 14.2.7
     *   separator  the post pattern's: each pattern has its own (page and home
     *              in render_options), see squirrly_separator()
     *   site name  the {{sitename}} token: get_bloginfo( 'name' ), raw
     *              (models/domain/Patterns.php:99-101)
     *
     * Every plugin reads the site name from get_bloginfo( 'name' ): what is sent
     * is that raw value, as for render_options.site_tagline, never a plugin's
     * transformed one; each plugin's transformations are in the contract.
     * Rank Math's is still read only once Rank Math is set up: otherwise it
     * renders nothing, and the setting is sent null with the warning.
     *
     * @param string $plugin Value returned by detect_active_seo_plugin().
     * @param string $key    'title_separator' | 'site_name'.
     * @return mixed
     */
    private function read_seo_plugin_settings($plugin, $key)
    {
        switch ( $plugin ) {
            case 'rankmath':
                $this->assert_rankmath_set_up();
                return 'title_separator' === $key ? rank_math()->variables->get_sep() : $this->read_raw_bloginfo( 'name' );
            case 'yoast':
                return 'title_separator' === $key ? YoastSEO()->helpers->options->get_title_separator() : $this->read_raw_bloginfo( 'name' );
            case 'seopress':
                return 'title_separator' === $key
                    ? apply_filters( 'seopress_get_tag_separator_value', seopress_get_service( 'TitleOption' )->getSeparator(), null )
                    : $this->read_raw_bloginfo( 'name' );
            case 'aioseo':
                $aioseo = aioseo();
                return 'title_separator' === $key
                    ? $aioseo->helpers->decodeHtmlEntities( $aioseo->options->searchAppearance->global->separator )
                    : $this->read_raw_bloginfo( 'name' );
            case 'squirrly':
                return 'title_separator' === $key
                    ? $this->squirrly_separator( 'post' )
                    : $this->read_raw_bloginfo( 'name' );
        }
        throw new \UnexpectedValueException( 'No SEO settings reader for this plugin.' );
    }

    /**
     * Returns get_bloginfo( 'name' | 'description' ) raw: the blogname or
     * blogdescription option as WordPress stores it, HTML-escaped by
     * sanitize_option() (wp-includes/formatting.php:4988-5000), which is the
     * value every supported SEO plugin reads. No wptexturize, no decoding.
     *
     * @param string $show 'name' | 'description'.
     * @return string '' when the option is absent: nothing is rendered for it.
     * @throws \UnexpectedValueException When the read gives anything but a string.
     */
    private function read_raw_bloginfo($show)
    {
        $value = get_bloginfo( $show );
        if ( false === $value ) {
            return '';
        }
        if ( ! is_string( $value ) ) {
            throw new \UnexpectedValueException( sprintf( 'The %s read returned %s instead of a string.', 'name' === $show ? 'blogname' : 'blogdescription', esc_html( gettype( $value ) ) ) );
        }
        return $value;
    }

    /**
     * Reads the title or description template the active plugin stores for a
     * post type, as stored — never replaced by the plugin's fallback — guarded.
     *
     * '' means the plugin holds no template for that type (set empty, or never
     * set) and applies its native fallback when rendering:
     *
     * Rank Math 1.0.279  titles.pt_{type}_title / pt_{type}_description in
     *   rank-math-options-titles (includes/frontend/paper/class-singular.php:205, :241).
     *   Fallback: title '%title% %sep% %sitename%' (Paper::get_from_options(),
     *   includes/frontend/paper/class-paper.php:465-477, default given at
     *   class-singular.php:205); description none, after the post's own value
     *   and its excerpt (class-singular.php:228-241).
     * Yoast SEO 28.6  title-{type} / metadesc-{type} in wpseo_titles
     *   (src/presentations/indexable-post-type-presentation.php:154, :173).
     *   Fallback: title get_title_default('title-{type}'), Yoast's installation
     *   default (:159-160); description none.
     * SEOPress 10.2  seopress_titles_single_titles[{type}][title|description] in
     *   seopress_titles_option_name (src/Services/Options/TitleOption.php:162-180, :387-405).
     *   Fallback with the default front-end renderer (the seopress_old_* filters,
     *   inc/functions/options-titles-metas.php:420, :776 — see render_options):
     *   title none from SEOPress, so WordPress' own document title (:266-333,
     *   then pre_get_document_title returns ''); description the excerpt or
     *   content trimmed to excerpt_length words (:668-673).
     * Squirrly SEO 14.2.7  patterns.{type}.title / description of its sq_options
     *   (JSON), as stored — they may hold numeric entities (ent2ncr) — through
     *   squirrly_pattern(). Applied only when patterns are on (render_options
     *   patterns_enabled, {type}_do_pattern); otherwise the post title alone
     *   and the excerpt alone (models/domain/Post.php:88-102). The static
     *   front page uses the home pattern (render_options home_*).
     * All in One SEO 5.0.2  searchAppearance.postTypes.{type}.title / metaDescription
     *   in aioseo_options_dynamic, via Meta\Title::getPostTypeTitle() /
     *   Meta\Description::getPostTypeDescription() (app/Common/Meta/Title.php:206-219,
     *   Description.php:236-249). Fallback: title "post title - site name"
     *   (Title.php:163-166), or the site name on the static front page (:159-161);
     *   description the excerpt, else the content (Description.php:174-187).
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin().
     * @param string       $type   A post type of SEO_SYNCED_POST_TYPES.
     * @param string       $kind   'title' | 'desc'.
     * @param WP_Post|null $post   First post of the batch, for the warning.
     * @return string|null
     */
    private function read_seo_template($plugin, $type, $kind, $post)
    {
        return $this->guard_seo_setting_read( $plugin, $type . '.' . $kind . '_tpl', $post, function () use ( $plugin, $type, $kind ) {
            switch ( $plugin ) {
                case 'rankmath':
                    $value = \RankMath\Helper::get_settings( 'titles.pt_' . $type . ( 'title' === $kind ? '_title' : '_description' ) );
                    break;
                case 'yoast':
                    $value = YoastSEO()->helpers->options->get( ( 'title' === $kind ? 'title-' : 'metadesc-' ) . $type );
                    break;
                case 'seopress':
                    $singles = seopress_get_service( 'TitleOption' )->searchOptionByKey( 'seopress_titles_single_titles' );
                    $field   = 'title' === $kind ? 'title' : 'description';
                    $value   = isset( $singles[ $type ][ $field ] ) ? $singles[ $type ][ $field ] : null;
                    break;
                case 'aioseo':
                    $value = 'title' === $kind
                        ? aioseo()->meta->title->getPostTypeTitle( $type )
                        : aioseo()->meta->description->getPostTypeDescription( $type );
                    break;
                case 'squirrly':
                    $pattern = $this->squirrly_pattern( $type );
                    $field   = 'title' === $kind ? 'title' : 'description';
                    $value   = isset( $pattern[ $field ] ) ? $pattern[ $field ] : null;
                    break;
                default:
                    throw new \UnexpectedValueException( 'No SEO template reader for this plugin.' );
            }
            // Never set in the plugin's storage: same rendering as set empty.
            if ( null === $value || false === $value ) {
                return '';
            }
            if ( ! is_string( $value ) ) {
                throw new \UnexpectedValueException( sprintf( 'The %s %s template read returned %s instead of a string.', esc_html( $type ), esc_html( $kind ), esc_html( gettype( $value ) ) ) );
            }
            return $value;
        } );
    }

    /**
     * Squirrly's Automation pattern of a context ('post', 'page', 'home'), as
     * its front end reads it: sq_options['patterns'], defaults merged, through
     * the sq_option_patterns filter its multilingual compatibility uses
     * (classes/helpers/Tools.php:484-849, 1005-1016; models/Compatibility.php:188-217).
     * Throws when unreadable.
     *
     * @param string $context Pattern context.
     * @return array
     */
    private function squirrly_pattern($context)
    {
        $patterns = SQ_Classes_Helpers_Tools::getOption('patterns');
        if (!is_array($patterns)) {
            throw new \UnexpectedValueException('Squirrly patterns are not an array.');
        }
        return isset($patterns[$context]) && is_array($patterns[$context]) ? $patterns[$context] : array();
    }

    /**
     * The separator a Squirrly pattern prints for {{sep}}: its stored code
     * ('sc-pipe') mapped through SQ_ALL_SEP, or the literal it holds
     * (models/domain/Patterns.php:392-410, config/config.php:73-87),
     * entity-decoded, with the spaces around it.
     *
     * @param string $context Pattern context.
     * @return string
     */
    private function squirrly_separator($context)
    {
        $pattern = $this->squirrly_pattern($context);
        $raw     = isset($pattern['sep']) ? (string) $pattern['sep'] : '';
        $map     = defined('SQ_ALL_SEP') ? json_decode((string) SQ_ALL_SEP, true) : array();
        $sep     = is_array($map) && isset($map[$raw]) ? (string) $map[$raw] : ('' === $raw ? '-' : $raw);
        return ' ' . trim(html_entity_decode($sep, ENT_QUOTES | ENT_HTML5, 'UTF-8')) . ' ';
    }

    /**
     * Reads every setting — of the active plugin, and of WordPress — beyond the
     * separator, the site name and the templates, that changes the rendered
     * title or description of a post or a page.
     *
     * Convention, for every key: the value is the one in effect for the
     * rendering; null means only "unreadable", and comes with a seo_read_warnings
     * item (field null) and a log line. Booleans are true / false; strings are ''
     * when empty; page IDs are 0 when there is no such page. Full contract:
     * docs/seo-settings-contract.md.
     *
     * Every plugin, and none (WordPress settings)
     *   front_page_id      page_on_front when show_on_front = 'page', else 0
     *   posts_page_id      page_for_posts when show_on_front = 'page', else 0
     *   site_tagline       the raw blogdescription option, as the SEO plugins
     *                      read it with get_bloginfo( 'description' ); '' when none
     * Rank Math 1.0.279
     *   capitalize_titles  titles.capitalize_titles: every word capitalised in
     *                      the title (includes/frontend/paper/class-paper.php:167-169)
     *   set_up             false when the registration is invalid: Rank Math
     *                      renders nothing (rank-math.php:299-302,
     *                      includes/helpers/class-conditional.php:97-108)
     * Yoast SEO 28.6       nothing more: a post or a page — static front page and
     *                      posts page included, whose presentations extend
     *                      Indexable_Post_Type_Presentation — only depends on the
     *                      separator and the title-/metadesc-{type} templates.
     * SEOPress 10.2
     *   titles_module_enabled  the Titles & Metas module toggle: off, SEOPress
     *                      renders no title nor description (inc/functions/options.php:25)
     *   legacy_title_renderer / legacy_description_renderer  the
     *                      seopress_old_pre_get_document_title and
     *                      seopress_old_wp_head_description filters, true by
     *                      default: which renderer builds the page
     *                      (inc/functions/options-titles-metas.php:420, :776)
     *   home_site_title / home_site_description  used for the static front page
     *                      when it has no value of its own (:150-155, :499-503)
     *   excerpt_length     words of an excerpt-based description
     *                      (inc/functions/variables/dynamic-variables.php:54-55)
     * All in One SEO 5.0.2
     *   run_shortcodes     shortcodes executed, not stripped, in values
     *                      (app/Common/Traits/Helpers/Shortcodes.php:65)
     *   autogenerate_descriptions / use_content_for_autogenerated_descriptions /
     *   description_format  deprecated options, in effect only when listed in
     *                      internalOptions->deprecatedOptions; otherwise their
     *                      default behaviour is sent: true, false, ''
     *                      (app/Common/Meta/Description.php:158-195)
     * Squirrly SEO 14.2.7
     *   metas_enabled / title_enabled / description_enabled  sq_auto_metas,
     *                      sq_auto_title, sq_auto_description: the tags it prints
     *                      (models/Frontend.php:262-293)
     *   patterns_enabled   sq_auto_pattern: Automation patterns applied
     *   {post,page,home}_do_metas / _do_pattern / _seo_enabled / _sep_raw  the
     *                      pattern's switches (null seo_enabled: not set, the
     *                      post's own doseo applies) and stored separator
     *   page_title_separator / home_title_separator  each pattern's separator
     *   home_page_id / home_title_tpl / home_desc_tpl  the page_on_front page,
     *                      rendered on the home pattern whatever show_on_front says
     *   title_maxlength / description_maxlength  where {{title}} and
     *                      {{excerpt}} are cut (models/domain/Patterns.php:56-164)
     *   ignore_default_tagline  {{sitedesc}} empty for WordPress' default tagline
     * none (no SEO plugin) — WordPress core, wp-includes as of 7.1
     *   title_tag_support  current_theme_supports('title-tag'): WordPress prints
     *                      the <title> (general-template.php:1515-1520)...
     *   block_theme        ...or wp_is_block_theme(): a block template prints it
     *                      whatever the theme supports (block-template.php:133-135).
     *                      Both false: the theme prints its own <title>, if any.
     *
     * @param string       $plugin Value returned by detect_active_seo_plugin(), or 'none'.
     * @param WP_Post|null $post   First post of the batch, for the warnings.
     * @return object
     */
    private function read_seo_render_options($plugin, $post)
    {
        switch ( $plugin ) {
            case 'rankmath':
                $reads = array(
                    'capitalize_titles' => function () {
                        return (bool) \RankMath\Helper::get_settings( 'titles.capitalize_titles' );
                    },
                    'set_up'            => function () {
                        return ! \RankMath\Helper::is_invalid_registration();
                    },
                );
                break;
            case 'yoast':
                $reads = array();
                break;
            case 'seopress':
                $reads = array(
                    'titles_module_enabled'       => function () {
                        return '1' === (string) seopress_get_toggle_option( 'titles' );
                    },
                    'legacy_title_renderer'       => function () {
                        return (bool) apply_filters( 'seopress_old_pre_get_document_title', true );
                    },
                    'legacy_description_renderer' => function () {
                        return (bool) apply_filters( 'seopress_old_wp_head_description', true );
                    },
                    'home_site_title'             => function () {
                        return (string) seopress_get_service( 'TitleOption' )->getHomeSiteTitle();
                    },
                    'home_site_description'       => function () {
                        return (string) seopress_get_service( 'TitleOption' )->getHomeDescriptionTitle();
                    },
                    'excerpt_length'              => function () {
                        return (int) apply_filters( 'seopress_excerpt_length', 50 );
                    },
                );
                break;
            case 'aioseo':
                // The deprecated options only apply when AIOSEO lists them in
                // internalOptions->deprecatedOptions (Description.php:158-195);
                // otherwise AIOSEO behaves as with their default, which is what is
                // sent: descriptions generated, from the excerpt, no format.
                $deprecated = function ( $option, $group, $default, $cast ) {
                    return function () use ( $option, $group, $default, $cast ) {
                        if ( ! in_array( $option, (array) aioseo()->internalOptions->deprecatedOptions, true ) ) {
                            return $default;
                        }
                        $value = aioseo()->options->deprecated->searchAppearance->{ $group }->{ $option };
                        return 'bool' === $cast ? (bool) $value : (string) $value;
                    };
                };
                $reads = array(
                    'run_shortcodes'                             => function () {
                        return (bool) aioseo()->options->searchAppearance->advanced->runShortcodes;
                    },
                    'autogenerate_descriptions'                  => $deprecated( 'autogenerateDescriptions', 'advanced', true, 'bool' ),
                    'use_content_for_autogenerated_descriptions' => $deprecated( 'useContentForAutogeneratedDescriptions', 'advanced', false, 'bool' ),
                    'description_format'                         => $deprecated( 'descriptionFormat', 'global', '', 'string' ),
                );
                break;
            case 'squirrly':
                $tools = 'SQ_Classes_Helpers_Tools';
                $reads = array(
                    'metas_enabled'          => function () use ( $tools ) {
                        return (bool) $tools::getOption( 'sq_auto_metas' );
                    },
                    'title_enabled'          => function () use ( $tools ) {
                        return (bool) $tools::getOption( 'sq_auto_title' );
                    },
                    'description_enabled'    => function () use ( $tools ) {
                        return (bool) $tools::getOption( 'sq_auto_description' );
                    },
                    'patterns_enabled'       => function () use ( $tools ) {
                        return (bool) $tools::getOption( 'sq_auto_pattern' );
                    },
                    'title_maxlength'        => function () use ( $tools ) {
                        $metas = (array) $tools::getOption( 'sq_metas' );
                        return isset( $metas['title_maxlength'] ) ? (int) $metas['title_maxlength'] : 75;
                    },
                    'description_maxlength'  => function () use ( $tools ) {
                        $metas = (array) $tools::getOption( 'sq_metas' );
                        return isset( $metas['description_maxlength'] ) ? (int) $metas['description_maxlength'] : 320;
                    },
                    // Squirrly's front page: the page_on_front page, whatever
                    // show_on_front says (models/Frontend.php:432-437).
                    'home_page_id'           => function () {
                        return (int) get_option( 'page_on_front' );
                    },
                    'home_title_tpl'         => function () {
                        $pattern = $this->squirrly_pattern( 'home' );
                        return isset( $pattern['title'] ) ? (string) $pattern['title'] : '';
                    },
                    'home_desc_tpl'          => function () {
                        $pattern = $this->squirrly_pattern( 'home' );
                        return isset( $pattern['description'] ) ? (string) $pattern['description'] : '';
                    },
                    'page_title_separator'   => function () {
                        return $this->squirrly_separator( 'page' );
                    },
                    'home_title_separator'   => function () {
                        return $this->squirrly_separator( 'home' );
                    },
                    'ignore_default_tagline' => function () {
                        return (bool) apply_filters( 'sq_ignore_default_tagline', true );
                    },
                );
                foreach ( array( 'post', 'page', 'home' ) as $context ) {
                    // A missing do_metas switches the tags off; a missing
                    // do_pattern keeps the pattern; a doseo set on the pattern
                    // replaces the post's own (models/domain/Post.php:85-138).
                    $reads[ $context . '_do_metas' ] = function () use ( $context ) {
                        $pattern = $this->squirrly_pattern( $context );
                        return ! empty( $pattern['do_metas'] );
                    };
                    $reads[ $context . '_do_pattern' ] = function () use ( $context ) {
                        $pattern = $this->squirrly_pattern( $context );
                        return ! isset( $pattern['do_pattern'] ) || (bool) $pattern['do_pattern'];
                    };
                    $reads[ $context . '_seo_enabled' ] = function () use ( $context ) {
                        $pattern = $this->squirrly_pattern( $context );
                        return isset( $pattern['doseo'] ) ? (bool) $pattern['doseo'] : null;
                    };
                    $reads[ $context . '_sep_raw' ] = function () use ( $context ) {
                        $pattern = $this->squirrly_pattern( $context );
                        return isset( $pattern['sep'] ) ? (string) $pattern['sep'] : '';
                    };
                }
                break;
            case 'none':
                $reads = array(
                    'title_tag_support' => function () {
                        return (bool) current_theme_supports( 'title-tag' );
                    },
                    'block_theme'       => function () {
                        return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
                    },
                );
                break;
            default:
                // An unsupported SEO plugin: nothing of its own can be read, the
                // WordPress settings below still are.
                $reads = array();
        }

        // The WordPress settings every renderer depends on, sent whatever the
        // plugin. A page ID is 0 when there is none, as WordPress stores it in
        // page_on_front / page_for_posts: both only apply when the home page is
        // a static page (show_on_front = 'page').
        $reads['front_page_id'] = function () {
            return 'page' === get_option( 'show_on_front' ) ? max( 0, (int) get_option( 'page_on_front' ) ) : 0;
        };
        $reads['posts_page_id'] = function () {
            return 'page' === get_option( 'show_on_front' ) ? max( 0, (int) get_option( 'page_for_posts' ) ) : 0;
        };
        // The raw tagline, the value every SEO plugin reads with
        // get_bloginfo( 'description' ): no wptexturize, no escaping. Each
        // renderer applies its own transformations to it (see the contract).
        $reads['site_tagline'] = function () {
            return $this->read_raw_bloginfo( 'description' );
        };

        $options = array();
        foreach ( $reads as $name => $read ) {
            $options[ $name ] = $this->guard_seo_setting_read( $plugin, $name, $post, $read );
        }
        // An object in JSON even when empty (Yoast).
        return (object) $options;
    }

    /**
     * Reads queued published pages for SEO_SCRAPE_READ_BUDGET seconds each cron cycle.
     *
     * Reads wp_post_ids from the 'wp2ai_seo_scrape_queue' WP option, scrapes
     * each post's live HTML to extract real SEO meta values, then sends them
     * to Supabase via upsert_wp_posts (seo_only mode) — one single request for
     * the whole batch, not one per post. Sets seo_scraped = true on success so
     * the post won't be re-queued until the next sync.
     *
     * The batch leaves the queue only once upsert_wp_posts has answered 2xx.
     * A failed request — transport error or any other status, e.g. 500
     * stored_rows_read_failed when the server cannot read what it stores —
     * keeps it at the front of the queue, logs why, and holds the queue back
     * (state in SEO_SCRAPE_RETRY_OPTION): 5 min, then doubling, at most 1 h
     * between attempts (api_retry_delay()). After
     * SEO_SCRAPE_MAX_ATTEMPTS failures in a row the batch is dropped, logged:
     * its posts stay seo_scraped = false on the server, so the next sync queues
     * them again. A page that could not be read is not part of that batch: it
     * is logged with its cause, reported to wp2ai and stays in the queue to be
     * read again after its own backoff (note_page_read_failure()), while the
     * other pages go on.
     *
     * Called automatically by poll_and_execute_events() on every cron tick,
     * and by WordPress as the callback of the wp2ai_scrape_seo_immediate cron
     * event a full sync schedules when it ends. Public for that reason: the
     * hook is registered on WP2AI_Core, whose __call() can only forward to an
     * engine method callable from its scope; a private one fails there with
     * "Call to undefined method".
     *
     * @return void
     */
    public function scrape_seo_batch()
    {
        // Its option reads and writes run option filters any plugin can hook:
        // a throw ends this tick's scrape, logged; the queue is read again on
        // the next tick, and the poll that called it has already run its events.
        try {
            $this->run_seo_scrape_batch();
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf( 'wp2ai: SEO scrape batch stopped — %s: %s in %s:%d. The queue is kept for the next cron tick.', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) );
        }
    }

    /**
     * The work of scrape_seo_batch(), which guards it.
     *
     * @return void
     */
    private function run_seo_scrape_batch()
    {
        $connector_id     = (string) WP2AI_Storage::get( 'connector_id' );
        $connector_secret = (string) WP2AI_Storage::get( 'connector_secret' );

        if ( empty( $connector_id ) || empty( $connector_secret ) ) {
            return;
        }

        if ( $this->drop_foreign_seo_scrape_queue() ) {
            return;
        }

        // Read queue — stored as a flat array of wp_post_ids
        $queue = (array) get_option( self::SEO_SCRAPE_QUEUE_OPTION, array() );
        if ( empty( $queue ) ) {
            return;
        }

        // A previous batch failed: wait out its delay before trying again, so a
        // server that keeps refusing is not hit on every cron tick.
        $retry = (array) get_option( self::SEO_SCRAPE_RETRY_OPTION, array() );
        if ( ! empty( $retry['next_at'] ) && time() < (int) $retry['next_at'] ) {
            return;
        }

        // The pages to read in this pass, from the front of the queue, leaving
        // in place those whose last read failed and whose backoff is not over
        // yet (note_page_read_failure()). How many are actually read is set
        // by time, below; SEO_SCRAPE_MAX_PAGES_PER_PASS only bounds the
        // request that sends them.
        //
        // Only a published post has a public page. Any other status (future,
        // draft, pending, private, trash, or a post deleted since it was
        // queued) is not read and leaves the queue for good: its permalink
        // answers a 404 logged out, and reading it again could only fail
        // again. Publishing it later queues it anew through its sync.
        $failures    = (array) get_option( self::PAGE_READ_FAILURES_OPTION, array() );
        $batch       = array();
        $unpublished = array();
        foreach ( array_map( 'intval', $queue ) as $wp_post_id ) {
            if ( isset( $failures[ $wp_post_id ]['next_at'] ) && time() < (int) $failures[ $wp_post_id ]['next_at'] ) {
                continue;
            }
            if ( 'publish' !== get_post_status( $wp_post_id ) ) {
                $unpublished[] = $wp_post_id;
                continue;
            }
            $batch[] = $wp_post_id;
            if ( count( $batch ) >= self::SEO_SCRAPE_MAX_PAGES_PER_PASS ) {
                break;
            }
        }
        if ( ! empty( $unpublished ) ) {
            $this->remove_from_seo_scrape_queue( $unpublished );
        }
        if ( empty( $batch ) ) {
            return;
        }

        // Every page of the batch is read, whatever happens to the others. A
        // page that could not be read is logged with its cause, reported to
        // wp2ai and stays in the queue to be read again after its backoff —
        // until PAGE_READ_MAX_ATTEMPTS failures, when it leaves the queue
        // (wp2ai's own page-read sweep still reads it later).
        //
        // As many pages as fit in SEO_SCRAPE_READ_BUDGET seconds, one after the
        // other: a read is only started with at least SEO_SCRAPE_MIN_READ_TIME
        // left, and never given more than the time left (at most 10 s), so a
        // slow site cannot stretch the pass. The pages not reached stay at the
        // front of the queue for the next pass.
        $seo_data = array();
        $read_ids = array();
        $given_up = array();
        $deadline = microtime( true ) + self::SEO_SCRAPE_READ_BUDGET;
        // Zone HTML carried so far (rendered_zone_html): a page is read only
        // while one more zone of the largest size sent
        // (RENDERED_ZONE_HTML_MAX_BYTES) still fits in
        // SEO_SCRAPE_ZONE_HTML_BUDGET, so the push below never carries more
        // than that; the next pages are read on the next pass.
        $zone_bytes = 0;
        foreach ( $batch as $wp_post_id ) {
            if ( $zone_bytes > 0 && $zone_bytes + self::RENDERED_ZONE_HTML_MAX_BYTES > self::SEO_SCRAPE_ZONE_HTML_BUDGET ) {
                break;
            }
            $remaining = $deadline - microtime( true );
            if ( $remaining < self::SEO_SCRAPE_MIN_READ_TIME ) {
                break;
            }
            $timeout = min( 10, (int) floor( $remaining ) );
            $result  = $this->scrape_rendered_page_guarded( (int) $wp_post_id, $timeout );
            if ( $result !== null ) {
                $seo_data[] = $result;
                $read_ids[] = (int) $wp_post_id;
                if ( isset( $result['rendered_zone_html'] ) ) {
                    $zone_bytes += (int) $result['rendered_zone_html_bytes'];
                }
                continue;
            }
            $failure = null !== $this->page_read_failure
                ? $this->page_read_failure
                : array( 'cause' => 'unknown', 'http_status' => null, 'detail' => 'no cause recorded', 'url' => '' );
            // A read the budget cut short (less than the full 10 s) is not the
            // page's failure: the pass is over, and the page is read first,
            // with its full time, on the next one. No backoff, no report.
            if ( 'timeout' === $failure['cause'] && $timeout < 10 ) {
                break;
            }
            if ( ! $this->note_page_read_failure( (int) $wp_post_id, $failure, 'cron' ) ) {
                $given_up[] = (int) $wp_post_id;
            }
            $this->report_page_read_failure( (int) $wp_post_id, $failure );
        }
        if ( ! empty( $given_up ) ) {
            $this->remove_from_seo_scrape_queue( $given_up );
        }
        if ( ! empty( $read_ids ) ) {
            $this->clear_page_read_failures( $read_ids );
        }
        // From here on, the batch is the pages that were read: only they leave
        // the queue with the server's confirmation below.
        $batch = $read_ids;

        if ( empty( $seo_data ) ) {
            // Nothing could be read from these pages: nothing to send, nothing
            // the server could refuse.
            delete_option( self::SEO_SCRAPE_RETRY_OPTION );
            return;
        }

        // Send scraped SEO data to Supabase (seo_only mode). Blocking: a page
        // only leaves the queue on the server's confirmation. The request is
        // the one it always was (escaped JSON, 15 s); only when it fails in
        // transport are its pages resent in smaller pieces, within
        // SEO_SCRAPE_PUSH_BUDGET (push_seo_data()), as the sync push is on a
        // host whose large pushes fail. An HTTP API filter that throws is a
        // transport failure: the pages are kept and retried.
        $result = $this->push_seo_data( array(
            'connector_id'          => $connector_id,
            'connector_secret_hash' => hash( 'sha256', $connector_secret ),
            'seo_only'              => true,
            'seo_data'              => $seo_data,
        ), 15 );

        // The pages a piece got through leave the queue, whatever happened
        // to the others.
        $sent = array_map( 'intval', array_keys( $this->push_sent_ids ) );
        if ( true === $result ) {
            $this->remove_from_seo_scrape_queue( $batch );
            delete_option( self::SEO_SCRAPE_RETRY_OPTION );
            return;
        }
        if ( ! empty( $sent ) ) {
            $this->remove_from_seo_scrape_queue( $sent );
        }
        $batch      = array_values( array_diff( $batch, $sent ) );
        $data       = $result->get_error_data();
        $status     = is_array( $data ) && isset( $data['api_status'] ) ? (int) $data['api_status'] : 0;
        $transport  = $this->describe_push_transport_facts( $result );
        $resends    = (int) $this->push_split['resends'];
        $failure    = array(
            'status'    => $status,
            'code'      => 0 === $status ? (string) $result->get_error_code() : ( is_array( $data ) && isset( $data['api_code'] ) ? (string) $data['api_code'] : '' ),
            'message'   => (string) $result->get_error_message(),
            'transient' => is_array( $data ) && isset( $data['api_transient'] ) ? (bool) $data['api_transient'] : true,
        );
        $described  = $this->describe_api_failure( $failure ) . $transport
            . ( $resends > 0 ? sprintf( ', %d pieces resent, %d of %d pages confirmed', $resends, count( $sent ), count( $sent ) + count( $batch ) ) : '' );

        $attempts = ( isset( $retry['attempts'] ) ? (int) $retry['attempts'] : 0 ) + 1;
        if ( $attempts >= self::SEO_SCRAPE_MAX_ATTEMPTS ) {
            $this->remove_from_seo_scrape_queue( $batch );
            delete_option( self::SEO_SCRAPE_RETRY_OPTION );
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log( sprintf(
                'wp2ai: SEO scrape batch (post IDs %s) refused by upsert_wp_posts %d times in a row, last: %s. Dropped from the local queue; the posts stay unscraped on the server and the next sync queues them again.',
                implode( ', ', $batch ),
                $attempts,
                $described
            ) );
            return;
        }

        $delay = $this->api_retry_delay( $attempts );
        update_option( self::SEO_SCRAPE_RETRY_OPTION, array(
            'attempts'   => $attempts,
            'next_at'    => time() + $delay,
            'last_error' => $described,
        ), false );
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log( sprintf(
            'wp2ai: SEO scrape batch (post IDs %s) refused by upsert_wp_posts — %s. Kept in the queue, attempt %d of %d, next try in %ds.',
            implode( ', ', $batch ),
            $described,
            $attempts,
            self::SEO_SCRAPE_MAX_ATTEMPTS,
            $delay
        ) );
    }

    /**
     * Removes post IDs from the SEO scrape queue, re-reading it first so that IDs
     * queued meanwhile — by a sync that ran during the scrape — are kept.
     *
     * @param int[] $wp_post_ids Post IDs to remove.
     * @return void
     */
    private function remove_from_seo_scrape_queue( array $wp_post_ids )
    {
        $queue = array_map( 'intval', (array) get_option( self::SEO_SCRAPE_QUEUE_OPTION, array() ) );
        update_option( self::SEO_SCRAPE_QUEUE_OPTION, array_values( array_diff( $queue, array_map( 'intval', $wp_post_ids ) ) ), false );
    }

    /**
     * Adds a list of WordPress post IDs to the SEO scrape queue.
     *
     * Merges new IDs with any already queued, deduplicates, and persists.
     * The queue is consumed by scrape_seo_batch(), as many pages per cron cycle
     * as fit in SEO_SCRAPE_READ_BUDGET seconds.
     *
     * @param int[] $wp_post_ids  Array of WordPress post IDs to enqueue.
     * @return void
     */
    private function enqueue_seo_scrape( array $wp_post_ids )
    {
        if ( empty( $wp_post_ids ) ) {
            return;
        }
        $this->drop_foreign_seo_scrape_queue();
        update_option( self::SEO_SCRAPE_OWNER_OPTION, (string) WP2AI_Storage::get( 'connector_id' ), false );
        $existing = (array) get_option( self::SEO_SCRAPE_QUEUE_OPTION, array() );
        $merged   = array_values( array_unique( array_merge( $existing, $wp_post_ids ) ) );
        update_option( self::SEO_SCRAPE_QUEUE_OPTION, $merged, false );
    }

    /**
     * Drops the SEO scrape queue, its retry state and its read failures when
     * they were queued under another connection than the site's current one
     * (SEO_SCRAPE_OWNER_OPTION): an execution still running when the site was
     * disconnected can queue pages after clear_connection_queues(). A queue
     * with no owner recorded, from before owners were, is the current one's.
     *
     * @return bool Whether the queue was dropped.
     */
    private function drop_foreign_seo_scrape_queue()
    {
        $owner = get_option( self::SEO_SCRAPE_OWNER_OPTION, false );
        if ( false === $owner || (string) $owner === (string) WP2AI_Storage::get( 'connector_id' ) ) {
            return false;
        }
        delete_option( self::SEO_SCRAPE_QUEUE_OPTION );
        delete_option( self::SEO_SCRAPE_RETRY_OPTION );
        delete_option( self::PAGE_READ_FAILURES_OPTION );
        delete_option( self::SEO_SCRAPE_OWNER_OPTION );
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log( sprintf( 'wp2ai: the SEO scrape queue was queued under another connection (%s); dropped unread.', '' === (string) $owner ? 'none' : (string) $owner ) );
        return true;
    }

    /**
     * Returns the SEO plugin whose title and description the site renders, or
     * null when none of the four supported ones is active.
     *
     * Same checks, in the same order, as get_seo_settings(): the plugin read by
     * push_posts() is always the one reported in seo_settings.
     *
     * @return string|null 'squirrly' | 'rankmath' | 'yoast' | 'seopress' | 'aioseo' | null.
     */
    private function detect_active_seo_plugin()
    {
        // Squirrly first: when it renders, it rewrites the page's HTML and
        // removes every other <title> and meta description (see squirrly_state()).
        if ('renders' === $this->squirrly_state()) {
            return 'squirrly';
        }
        return $this->detect_active_seo_plugin_but_squirrly();
    }

    /**
     * detect_active_seo_plugin() without Squirrly: the plugin, if any, whose
     * tags a page shows when Squirrly prints none of its own.
     *
     * @return string|null 'rankmath' | 'yoast' | 'seopress' | 'aioseo' | null.
     */
    private function detect_active_seo_plugin_but_squirrly()
    {
        if (class_exists('RankMath')) {
            return 'rankmath';
        }
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (function_exists('seopress_init')) {
            return 'seopress';
        }
        if (defined('AIOSEO_VERSION')) {
            return 'aioseo';
        }
        return null;
    }

    /**
     * Whether Squirrly SEO renders the SEO tags of the site's pages
     * (reference: Squirrly SEO 14.2.7):
     *   null           not active (SQ_VERSION, squirrly.php:23);
     *   'renders'      14.2.7 or later, its sq_auto_metas switch on: its
     *                  front end buffers the page and, for every tag it prints,
     *                  removes the same tag printed by anyone else
     *                  (models/Frontend.php:84-169, 262-293);
     *   'silent'       14.2.7 or later, sq_auto_metas off (its default,
     *                  classes/helpers/Tools.php:349): it prints nothing, and
     *                  the page shows another plugin's tags or WordPress' own;
     *   'unsupported'  older, its API missing, or its options unreadable:
     *                  whether it renders cannot be told.
     * Its options are read through SQ_Classes_Helpers_Tools::getOption(), the
     * defaults merged as Squirrly merges them (Tools.php:852-856, 1005-1016).
     *
     * @return string|null
     */
    private function squirrly_state()
    {
        if (!defined('SQ_VERSION')) {
            return null;
        }
        if (version_compare((string) SQ_VERSION, self::SQUIRRLY_MIN_VERSION, '<')
            || !class_exists('SQ_Classes_Helpers_Tools') || !class_exists('SQ_Classes_ObjController')) {
            return 'unsupported';
        }
        try {
            return SQ_Classes_Helpers_Tools::getOption('sq_auto_metas') ? 'renders' : 'silent';
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: Squirrly SEO options unreadable — %s: %s in %s:%d. Its SEO values are sent as unavailable.', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
            return 'unsupported';
        }
    }

    /**
     * Every active SEO plugin wp2ai writes to, in detect_active_seo_plugin()'s
     * order, so the first one is the plugin the read follows. Usually one;
     * when several are active, each renders its own tags and any of them may
     * be the one the page shows, so all are written and the page stays right
     * whichever wins.
     *
     * Squirrly comes first when it renders (it then removes every other
     * plugin's tags from the page), and is listed when its version cannot be
     * written, so the write is refused; a Squirrly that prints nothing is not
     * written to (squirrly_state()).
     *
     * @return string[] 'squirrly' | 'rankmath' | 'yoast' | 'seopress' | 'aioseo'.
     */
    private function active_seo_write_targets()
    {
        $targets  = array();
        $squirrly = $this->squirrly_state();
        if ('renders' === $squirrly || 'unsupported' === $squirrly) {
            $targets[] = 'squirrly';
        }
        if (class_exists('RankMath')) {
            $targets[] = 'rankmath';
        }
        if (defined('WPSEO_VERSION')) {
            $targets[] = 'yoast';
        }
        if (function_exists('seopress_init')) {
            $targets[] = 'seopress';
        }
        if (defined('AIOSEO_VERSION')) {
            $targets[] = 'aioseo';
        }
        return $targets;
    }

    /**
     * The SEO plugins a title or description can be written to now, or the
     * reason none can, as a WP_Error seo_plugin_not_writable (status 409)
     * whose data names the plugin(s): data.seo_plugins, data.refused
     * (plugin => reason) and data.unmanaged (SEO plugins active that wp2ai
     * does not write to). All or nothing: when one active plugin cannot be
     * written, none is, or the page would depend on which one wins.
     *
     * @return string[]|WP_Error
     */
    private function seo_write_targets_or_error()
    {
        $targets = $this->active_seo_write_targets();
        $refused = array();
        foreach ($targets as $plugin) {
            $why = $this->seo_write_refusal($plugin);
            if (null !== $why) {
                $refused[$plugin] = $why;
            }
        }
        $unmanaged = array();
        foreach (self::UNMANAGED_SEO_PLUGINS as $slug => $plugin) {
            // Squirrly is listed (and refused) above unless it prints nothing.
            if ('squirrly-seo' !== $slug && defined($plugin['marker'])) {
                $unmanaged[] = $slug;
            }
        }
        if (!empty($targets) && empty($refused)) {
            return $targets;
        }
        if (!empty($refused)) {
            $message = 'The SEO title and description cannot be written: ' . implode('; ', array_map(function ($plugin, $why) {
                return $plugin . ' — ' . $why;
            }, array_keys($refused), $refused)) . '.';
        } elseif (!empty($unmanaged)) {
            $message = sprintf('The SEO title and description cannot be written: the active SEO plugin (%s) is not one wp2ai writes to, and writing elsewhere would not change the page.', implode(', ', $unmanaged));
        } elseif ('silent' === $this->squirrly_state()) {
            $message = 'The SEO title and description cannot be written: Squirrly SEO is active but prints no title nor description (its SEO metas are switched off), and no other SEO plugin is active, so writing would not change the page.';
        } else {
            $message = 'The SEO title and description cannot be written: no SEO plugin is active, and WordPress itself has no per-post SEO title or description.';
        }
        return new WP_Error('seo_plugin_not_writable', $message, array(
            'status'      => 409,
            'seo_plugins' => $targets,
            'refused'     => (object) $refused,
            'unmanaged'   => $unmanaged,
            // Active, but printing nothing: not written to.
            'silent'      => 'silent' === $this->squirrly_state() ? array('squirrly') : array(),
        ));
    }

    /**
     * Why an active SEO plugin cannot be written on this site, or null.
     *
     * @param string $plugin Plugin slug.
     * @return string|null
     */
    private function seo_write_refusal($plugin)
    {
        if ('squirrly' === $plugin) {
            if ('renders' !== $this->squirrly_state()) {
                return sprintf('Squirrly SEO %s is older than %s, or its settings cannot be read: whether it renders the page cannot be told', SQ_VERSION, self::SQUIRRLY_MIN_VERSION);
            }
            if (!SQ_Classes_ObjController::getClassPath('SQ_Models_Api_Seo')) {
                return sprintf('Squirrly SEO %s does not have the SQ_Models_Api_Seo service wp2ai writes through', SQ_VERSION);
            }
        }
        if ('aioseo' === $plugin) {
            if (!class_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post') || !method_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post', 'savePost') || !method_exists('\\AIOSEO\\Plugin\\Common\\Models\\Post', 'getPost')) {
                return 'All in One SEO ' . AIOSEO_VERSION . ' does not have the Models\Post::savePost() and getPost() wp2ai writes through';
            }
            if (version_compare((string) AIOSEO_VERSION, self::AIOSEO_WRITE_MIN_VERSION, '<')) {
                return sprintf('All in One SEO %s resets every other SEO setting of a post when one is saved; wp2ai writes to it from %s', AIOSEO_VERSION, self::AIOSEO_WRITE_MIN_VERSION);
            }
        }
        return null;
    }

    /**
     * The post's own SEO title or description in the first active SEO plugin
     * (the one the read follows), as stored: '' when it has none, or when
     * none is active or its value cannot be read (logged).
     *
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @return string
     */
    private function read_seo_own_field($post_id, $field)
    {
        $targets = $this->active_seo_write_targets();
        if (empty($targets)) {
            return '';
        }
        $value = $this->read_seo_own_value($targets[0], (int) $post_id, $field);
        return is_wp_error($value) ? '' : $value;
    }

    /**
     * The post's own SEO title or description in one SEO plugin, as stored
     * ('' when none): not the rendered value, which may come from a template.
     *
     * @param string $plugin  Plugin slug.
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @return string|WP_Error WP_Error, logged, when the plugin's read throws.
     */
    private function read_seo_own_value($plugin, $post_id, $field)
    {
        try {
            if (isset(self::SEO_META_KEYS[$plugin])) {
                return (string) get_post_meta((int) $post_id, self::SEO_META_KEYS[$plugin][$field], true);
            }
            return $this->read_seo_store_value($plugin, (int) $post_id, $field);
        } catch (\Throwable $e) {
            return $this->seo_write_failure($plugin, 'read', $post_id, $field, $e);
        }
    }

    /**
     * Reads the post's own value from an SEO plugin that keeps it outside
     * post meta. Throws on any plugin error.
     *
     * @param string $plugin  Plugin slug.
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @return string
     */
    private function read_seo_store_value($plugin, $post_id, $field)
    {
        if ('aioseo' === $plugin) {
            // The post's row of aioseo_posts (Models\Post::getPost(),
            // app/Common/Models/Post.php): its title / description column, null
            // when the post has no value of its own. AIOSEO's database layer
            // keeps every query's result for the rest of the PHP request
            // (Utils\Database::$cache): dropped first, so a value changed
            // earlier in this request is read as it is now.
            $aioseo = aioseo();
            if (isset($aioseo->core->db) && method_exists($aioseo->core->db, 'bustCache')) {
                $aioseo->core->db->bustCache('aioseo_posts');
            }
            $row   = \AIOSEO\Plugin\Common\Models\Post::getPost((int) $post_id);
            $value = 'seo_title' === $field ? $row->title : $row->description;
            return null === $value ? '' : (string) $value;
        }
        if ('squirrly' === $plugin) {
            // Squirrly's service layer (models/api/Seo.php getSeo()): the post's
            // qss row, decoded; without one, the legacy _sq_title /
            // _sq_description meta Squirrly renders as the post's own value
            // (models/domain/Sq.php:76-101).
            $seo = SQ_Classes_ObjController::getClass('SQ_Models_Api_Seo')->getSeo(array('post_id' => (int) $post_id));
            if (is_wp_error($seo) || !is_array($seo) || !isset($seo['seo']) || !is_array($seo['seo'])) {
                throw new \UnexpectedValueException(is_wp_error($seo) ? esc_html($seo->get_error_message()) : 'SQ_Models_Api_Seo::getSeo() gave no seo array.');
            }
            $column = 'seo_title' === $field ? 'title' : 'description';
            $value  = isset($seo['seo'][$column]) ? (string) $seo['seo'][$column] : '';
            if ('' === $value) {
                $value = html_entity_decode((string) get_post_meta((int) $post_id, 'seo_title' === $field ? '_sq_title' : '_sq_description', true), ENT_QUOTES, 'UTF-8');
            }
            return $value;
        }
        throw new \UnexpectedValueException(sprintf('No SEO store reader for %s.', esc_html($plugin)));
    }

    /**
     * Writes the post's own SEO title or description to one SEO plugin, ''
     * clearing it so the plugin falls back to its template.
     *
     * @param string $plugin  Plugin slug.
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @param string $value   Sanitized value, or ''.
     * @return true|WP_Error WP_Error, logged, when the plugin refused or threw.
     */
    private function write_seo_own_value($plugin, $post_id, $field, $value)
    {
        try {
            if (isset(self::SEO_META_KEYS[$plugin])) {
                $key = self::SEO_META_KEYS[$plugin][$field];
                if ('' === $value) {
                    delete_post_meta((int) $post_id, $key);
                } else {
                    update_post_meta((int) $post_id, $key, wp_slash($value));
                }
                return true;
            }
            return $this->write_seo_store_value($plugin, (int) $post_id, $field, $value);
        } catch (\Throwable $e) {
            return $this->seo_write_failure($plugin, 'write', $post_id, $field, $e);
        }
    }

    /**
     * Writes the post's own value to an SEO plugin that keeps it outside post
     * meta. Throws on any plugin error; returns a WP_Error when the plugin
     * answers one.
     *
     * @param string $plugin  Plugin slug.
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @param string $value   Sanitized value, or ''.
     * @return true|WP_Error
     */
    private function write_seo_store_value($plugin, $post_id, $field, $value)
    {
        if ('aioseo' === $plugin) {
            // AIOSEO's own save (app/Common/Models/Post.php savePost()): the
            // aioseo_save_post filter, the default-format check, the patch of
            // this one column ('' stored as null: the post-type template
            // applies), the _aioseo_title / _aioseo_description mirror, its meta
            // cache busted, then aioseo_insert_post. It answers a database
            // error as a string.
            $column = 'seo_title' === $field ? 'title' : 'description';
            $error  = \AIOSEO\Plugin\Common\Models\Post::savePost((int) $post_id, array($column => $value));
            if (is_string($error) && '' !== $error) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
                error_log(sprintf('wp2ai: SEO aioseo %s write of post %d refused by Models\Post::savePost() — %s', $field, (int) $post_id, wp_strip_all_tags($error)));
                return new WP_Error('seo_write_failed', sprintf('aioseo %s write of post %d refused: %s', $field, (int) $post_id, wp_strip_all_tags($error)));
            }
            return true;
        }
        if ('squirrly' === $plugin) {
            return $this->write_squirrly_value((int) $post_id, $field, $value);
        }
        throw new \UnexpectedValueException(sprintf('No SEO store writer for %s.', esc_html($plugin)));
    }

    /**
     * Writes a post's own title or description through Squirrly's service
     * layer, SQ_Models_Api_Seo::saveSeo() (models/api/Seo.php:315-406): only
     * this field changes, '' clears it, clearTitle() / clearDescription() and
     * wp_encode_emoji() store it as its own editor does, then
     * sq_seo_before_save and sq_save_seo_after run. Squirrly has no other
     * write path that keeps this logic: SQ_Models_Qss::updateSqSeo(), the
     * internal one that checks no user, skips those sanitizers, that filter
     * (through which Squirrly keeps its WooCommerce fields and internal
     * links) and that action.
     *
     * saveSeo() checks the current user may edit the post's SEO (canEdit():
     * sq_manage_snippets, or edit_post on the post). wp2ai's connector requests
     * carry no user, so when the current one cannot, the site's first
     * administrator (lowest ID) who can edit the post is the current user for
     * this one call: wp2ai keeps no record of who paired the site. Only the
     * saveSeo() call runs in that window — the service is fetched before —
     * and the previous user is put back in a finally block, after a refusal or
     * any Throwable as after a success. No administrator who can edit the
     * post: refused, nothing written.
     *
     * A cleared value also deletes the legacy _sq_title / _sq_description
     * meta, which Squirrly would otherwise render as the post's own value.
     *
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @param string $value   Sanitized value, or ''.
     * @return true|WP_Error
     */
    private function write_squirrly_value($post_id, $field, $value)
    {
        $service  = SQ_Classes_ObjController::getClass('SQ_Models_Api_Seo');
        if (!is_object($service) || !method_exists($service, 'saveSeo')) {
            return new WP_Error('seo_write_failed', 'squirrly write refused: SQ_Models_Api_Seo::saveSeo() is not available.');
        }
        $column   = 'seo_title' === $field ? 'title' : 'description';
        $target   = array('post_id' => (int) $post_id);
        $fields   = array($column => $value);
        $previous = get_current_user_id();
        $writer   = $previous;
        if (!SQ_Models_Api_Seo::canEdit((int) $post_id)) {
            $writer = $this->squirrly_writer_id((int) $post_id);
            if (0 === $writer) {
                return new WP_Error('seo_write_failed', sprintf('squirrly %s write of post %d refused: no administrator of the site can edit it, and Squirrly writes as a user who can.', $field, (int) $post_id));
            }
        }

        if ($writer !== $previous) {
            wp_set_current_user($writer);
        }
        try {
            $result = $service->saveSeo($target, $fields);
        } finally {
            if ($writer !== $previous) {
                wp_set_current_user($previous);
            }
        }

        if (is_wp_error($result)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf('wp2ai: SEO squirrly %s write of post %d refused by SQ_Models_Api_Seo::saveSeo() — %s: %s', $field, (int) $post_id, $result->get_error_code(), wp_strip_all_tags($result->get_error_message())));
            return new WP_Error('seo_write_failed', sprintf('squirrly %s write of post %d refused: %s', $field, (int) $post_id, wp_strip_all_tags($result->get_error_message())));
        }
        if ('' === $value) {
            delete_post_meta((int) $post_id, 'seo_title' === $field ? '_sq_title' : '_sq_description');
        }
        return true;
    }

    /**
     * The user Squirrly writes a post's SEO as, for write_squirrly_value():
     * the site's first administrator (lowest ID) who can edit the post, or 0.
     *
     * @param int $post_id Post ID.
     * @return int
     */
    private function squirrly_writer_id($post_id)
    {
        $ids = get_users(array(
            'role'    => 'administrator',
            'orderby' => 'ID',
            'order'   => 'ASC',
            'fields'  => 'ID',
            'number'  => 20,
        ));
        foreach ((array) $ids as $id) {
            if (user_can((int) $id, 'edit_post', (int) $post_id)) {
                return (int) $id;
            }
        }
        return 0;
    }

    /**
     * Writes a post's SEO title or description to every SEO plugin it can go
     * to now (seo_write_targets_or_error()).
     *
     * @param int    $post_id Post ID.
     * @param string $field   'seo_title' | 'seo_description'.
     * @param string $value   Sanitized value, or '' to clear.
     * @return array<string, string> plugin => why it was not written; empty
     *         when written everywhere.
     */
    private function write_seo_field($post_id, $field, $value)
    {
        $targets = $this->seo_write_targets_or_error();
        if (is_wp_error($targets)) {
            return array('*' => $targets->get_error_message());
        }
        $failures = array();
        foreach ($targets as $plugin) {
            $result = $this->write_seo_own_value($plugin, (int) $post_id, $field, (string) $value);
            if (is_wp_error($result)) {
                $failures[$plugin] = $result->get_error_message();
            }
        }
        return $failures;
    }

    /**
     * Logs a third-party SEO plugin call that threw during a read or write of
     * a post's own SEO value, and turns it into a WP_Error.
     *
     * @param string     $plugin  Plugin slug.
     * @param string     $what    'read' | 'write'.
     * @param int        $post_id Post ID.
     * @param string     $field   'seo_title' | 'seo_description'.
     * @param \Throwable $e       What was thrown.
     * @return WP_Error
     */
    private function seo_write_failure($plugin, $what, $post_id, $field, $e)
    {
        $message = sprintf('%s %s of post %d failed — %s: %s in %s:%d.', $plugin, $field . ' ' . $what, (int) $post_id, get_class($e), wp_strip_all_tags($e->getMessage()), basename($e->getFile()), $e->getLine());
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
        error_log('wp2ai: SEO ' . $message);
        return new WP_Error('seo_' . $what . '_failed', $message);
    }

    /**
     * Returns the slug of an active SEO plugin that is not one of the four
     * supported, or null. See UNMANAGED_SEO_PLUGINS for the criteria.
     *
     * @return string|null
     */
    private function detect_unmanaged_seo_plugin()
    {
        foreach (self::UNMANAGED_SEO_PLUGINS as $slug => $markers) {
            // A supported Squirrly that prints nothing is no renderer at all.
            if ('squirrly-seo' === $slug && 'unsupported' !== $this->squirrly_state()) {
                continue;
            }
            if (defined($markers['marker'])) {
                return $slug;
            }
        }
        return null;
    }

    /**
     * Records that the title and description of a post are rendered by an
     * unsupported SEO plugin: one warning with field null (both fields), and a
     * line in the PHP error log.
     *
     * The exception is always built here, so its message, file and line are the
     * same for every post and for the site settings: record_seo_read_failure()
     * merges them into one warning whose occurrences counts the posts.
     *
     * @param string  $slug Value returned by detect_unmanaged_seo_plugin().
     * @param WP_Post $post Post being serialised.
     * @return void
     */
    private function record_unmanaged_seo_plugin($slug, $post)
    {
        $e = new \RuntimeException(sprintf(
            'The active SEO plugin (%s) is not supported: the title and meta description it renders cannot be read.',
            $slug
        ));
        $this->record_seo_read_failure($slug, null, $post, $e, 'title and description');
    }

    /**
     * The document title WordPress itself renders for a post when no SEO plugin
     * is active — the logic of wp_get_document_title() for a singular page
     * (wp-includes/general-template.php): the post title (single_post_title
     * filter) and the site name, or the site name and tagline for the static
     * front page; the document_title_separator, document_title_parts and
     * document_title filters; wptexturize, which turns ' - ' into an en dash.
     * Returned as plain text, entities decoded.
     *
     * Not applied: pre_get_document_title. It short-circuits all of the above,
     * and whoever hooks it (an SEO plugin, a theme) answers for the current
     * request, which is not this post's page here.
     *
     * @param WP_Post $post Post being serialised.
     * @return string
     */
    private function wp_core_document_title($post)
    {
        $is_front_page = 'page' === get_option('show_on_front') && (int) get_option('page_on_front') === (int) $post->ID;

        if ($is_front_page) {
            $parts = array(
                'title'   => get_bloginfo('name', 'display'),
                'tagline' => get_bloginfo('description', 'display'),
            );
        } else {
            $parts = array(
                'title' => apply_filters('single_post_title', (string) $post->post_title, $post),
                'site'  => get_bloginfo('name', 'display'),
            );
        }

        $sep   = apply_filters('document_title_separator', '-');
        $parts = apply_filters('document_title_parts', $parts);
        $title = implode(" $sep ", array_filter((array) $parts));
        $title = apply_filters('document_title', $title);
        $title = wptexturize($title);

        return trim(html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The separator of wp_core_document_title(), as displayed: the
     * document_title_separator filter, then wptexturize on the spaced separator.
     *
     * @return string E.g. ' – ' for the default '-'.
     */
    private function wp_core_title_separator()
    {
        $sep = ' ' . apply_filters('document_title_separator', '-') . ' ';
        return html_entity_decode(wptexturize($sep), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Returns the running version of an SEO plugin, from the constant each one
     * defines at load time, or null when it is not available.
     *
     * @param string $plugin Value returned by detect_active_seo_plugin().
     * @return string|null
     */
    private function get_seo_plugin_version($plugin)
    {
        $constants = array(
            'rankmath' => 'RANK_MATH_VERSION',
            'yoast'    => 'WPSEO_VERSION',
            'seopress' => 'SEOPRESS_VERSION',
            'aioseo'   => 'AIOSEO_VERSION',
            'squirrly' => 'SQ_VERSION',
        );
        foreach (self::UNMANAGED_SEO_PLUGINS as $slug => $markers) {
            if (null !== $markers['version']) {
                $constants[$slug] = $markers['version'];
            }
        }
        if (!isset($constants[$plugin]) || !defined($constants[$plugin])) {
            return null;
        }
        $version = constant($constants[$plugin]);
        return is_scalar($version) && (string) $version !== '' ? substr((string) $version, 0, 32) : null;
    }

    /**
     * Resolves the SEO title and meta description of a post, as rendered in the
     * page of that post, with the source of each.
     *
     * With a supported SEO plugin active, each field is read from that plugin on
     * its own (see read_seo_field()):
     *   'custom'      — the plugin holds a value written for this post;
     *   'template'    — the plugin renders the value from its site template or
     *                   its own automatic fallback (e.g. the excerpt);
     *   'none'        — the plugin renders nothing for this field; value null;
     *   'unavailable' — the plugin could not be read; value null, never a guess.
     *
     * With an SEO plugin active that is not one of the four supported (see
     * detect_unmanaged_seo_plugin()), that plugin renders the page's title and
     * description and neither can be read: both are 'unavailable' with a null
     * value, and one warning with field null is recorded.
     *
     * Without any SEO plugin, WordPress renders its own document title
     * (wp_core_document_title()), so that generic title is the real one here,
     * and only here. WordPress renders no meta description at all, so the
     * description is null. Both sources are then 'none'. If a theme does print
     * a meta description, the seo_only scrape of the published page records it.
     *
     * @param WP_Post $post Post being serialised.
     * @return array{seo_title:?string, seo_description:?string, seo_title_source:string, seo_desc_source:string}
     */
    private function resolve_post_seo($post)
    {
        $plugin = $this->detect_active_seo_plugin();

        if (null === $plugin) {
            $unmanaged = $this->detect_unmanaged_seo_plugin();
            if (null !== $unmanaged) {
                $this->record_unmanaged_seo_plugin($unmanaged, $post);
                return array(
                    'seo_title'        => null,
                    'seo_description'  => null,
                    'seo_title_source' => 'unavailable',
                    'seo_desc_source'  => 'unavailable',
                );
            }

            // WordPress' own title runs get_bloginfo( 'display' ) and the title
            // filters, which any plugin or theme can hook: a filter that throws
            // makes the title unavailable, as with an SEO plugin, never the sync.
            try {
                $core_title   = $this->wp_core_document_title($post);
                $title_source = 'none';
            } catch (\Throwable $e) {
                $this->record_seo_read_failure('none', 'seo_title', $post, $e);
                $core_title   = null;
                $title_source = 'unavailable';
            }

            return array(
                'seo_title'        => $core_title,
                'seo_description'  => null,
                'seo_title_source' => $title_source,
                'seo_desc_source'  => 'none',
            );
        }

        $title = $this->read_seo_field($plugin, 'seo_title', $post);
        $desc  = $this->read_seo_field($plugin, 'seo_description', $post);

        return array(
            'seo_title'        => $title['value'],
            'seo_description'  => $desc['value'],
            'seo_title_source' => $title['source'],
            'seo_desc_source'  => $desc['source'],
        );
    }

    /**
     * Reads one SEO field of a post from the active SEO plugin, so that a failure
     * can never take the sync — or the other field — down with it.
     *
     * These APIs are not ours: a method renamed or removed in an update, or a
     * plugin that is not fully booted in a REST/loopback context, throws an
     * \Error — which a catch on \Exception does not see, and which as a fatal
     * ended the whole batch before a single post was sent (AIOSEO,
     * Meta\Title::get() on 2026-09-19). Catching \Throwable here turns any such
     * failure into 'unavailable' for this field only: the value is sent as null,
     * never replaced by a guess, and the failure is recorded as a warning for
     * wp2ai and in the PHP error log (record_seo_read_failure()).
     *
     * A reader returning anything but a string is a failure too: it means the
     * plugin API no longer behaves as the one this code was written against.
     *
     * @param string  $plugin Value returned by detect_active_seo_plugin().
     * @param string  $field  'seo_title' | 'seo_description'.
     * @param WP_Post $post   Post being serialised.
     * @return array{value:?string, source:string}
     */
    private function read_seo_field($plugin, $field, $post)
    {
        try {
            switch ($plugin) {
                case 'rankmath':
                    $read = $this->read_rankmath_seo_field($field, $post);
                    break;
                case 'yoast':
                    $read = $this->read_yoast_seo_field($field, $post);
                    break;
                case 'seopress':
                    $read = $this->read_seopress_seo_field($field, $post);
                    break;
                case 'aioseo':
                    $read = $this->read_aioseo_seo_field($field, $post);
                    break;
                case 'squirrly':
                    $read = $this->read_squirrly_seo_field($field, $post);
                    if (null === $read) {
                        // Squirrly prints no such tag for this post: the page shows
                        // another SEO plugin's, or WordPress' own title and no
                        // description.
                        $other = $this->detect_active_seo_plugin_but_squirrly();
                        if (null !== $other) {
                            return $this->read_seo_field($other, $field, $post);
                        }
                        if ('seo_description' === $field) {
                            return array('value' => null, 'source' => 'none');
                        }
                        $core = trim(html_entity_decode((string) $this->wp_core_document_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        return array('value' => '' === $core ? null : $core, 'source' => 'none');
                    }
                    break;
                default:
                    throw new \UnexpectedValueException('No SEO field reader for this plugin.');
            }

            if (!is_string($read['value'])) {
                throw new \UnexpectedValueException(sprintf(
                    'The %s API returned %s instead of a string.',
                    'seo_title' === $field ? 'title' : 'description',
                    gettype($read['value'])
                ));
            }

            // Same decoding as scrape_rendered_page(), so both passes compare equal.
            $value = trim(html_entity_decode($read['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($value === '') {
                return array('value' => null, 'source' => 'none');
            }
            return array('value' => $value, 'source' => $read['custom'] ? 'custom' : 'template');
        } catch (\Throwable $e) {
            $this->record_seo_read_failure($plugin, $field, $post, $e);
            return array('value' => null, 'source' => 'unavailable');
        }
    }

    /**
     * Yoast SEO: the value its front end renders for the post, through its public
     * Meta surface — the same indexable and presentation the <title> and meta
     * description presenters output (reference: Yoast SEO 28.6).
     *
     *   YoastSEO()->meta->for_post()        src/surfaces/meta-surface.php:196
     *   Meta::__get() → presenter->get()    src/surfaces/values/meta.php:163
     *   title: Title_Presenter::get()       src/presenters/title-presenter.php:38
     *   description: Meta_Description_Presenter::get()
     *                                       src/presenters/meta-description-presenter.php:50
     *
     * Storage: the post's own value is the indexable's title / description column
     * (wp_yoast_indexable, built from _yoast_wpseo_title / _yoast_wpseo_metadesc);
     * without it the presentation falls back to the title-{post_type} /
     * metadesc-{post_type} templates of the wpseo_titles option
     * (src/presentations/indexable-post-type-presentation.php:147 and :168).
     * A post value is 'custom', a template 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_yoast_seo_field($field, $post)
    {
        $meta = YoastSEO()->meta->for_post($post->ID);
        if (!is_object($meta)) {
            throw new \UnexpectedValueException('YoastSEO()->meta->for_post() returned no indexable for this post.');
        }

        if ('seo_title' === $field) {
            // Title_Presenter::get() goes through wp_get_document_title(), which
            // falls back to the title of the current request when the Yoast title
            // is empty. An empty raw title is therefore answered here: it would
            // otherwise come back as some other page's title.
            if (trim((string) $meta->presentation->title) === '') {
                return array('value' => '', 'custom' => false);
            }
            try {
                $value = $meta->title;
            } finally {
                $this->remove_leaked_yoast_title_filter();
            }
            return array(
                'value'  => $value,
                'custom' => trim((string) $meta->indexable->title) !== '',
            );
        }

        return array(
            'value'  => $meta->meta_description,
            'custom' => trim((string) $meta->indexable->description) !== '',
        );
    }

    /**
     * Removes a Yoast Title_Presenter left hooked on pre_get_document_title.
     *
     * Title_Presenter::get() adds [$presenter, 'get_title'] to that filter,
     * calls wp_get_document_title() and removes it afterwards, with nothing in
     * between to guarantee the removal (src/presenters/title-presenter.php:40-42).
     * When the read throws — a wpseo_title callback of another plugin, say —
     * the presenter of that post stays hooked, and every later title of the
     * batch goes through it: it fails again, or comes back as that post's
     * title. Only Title_Presenter callbacks are touched, at Yoast's priority.
     *
     * @return void
     */
    private function remove_leaked_yoast_title_filter()
    {
        global $wp_filter;
        if (!isset($wp_filter['pre_get_document_title']->callbacks[15]) || !class_exists('Yoast\WP\SEO\Presenters\Title_Presenter', false)) {
            return;
        }
        foreach ($wp_filter['pre_get_document_title']->callbacks[15] as $callback) {
            $function = isset($callback['function']) ? $callback['function'] : null;
            if (is_array($function) && $function[0] instanceof \Yoast\WP\SEO\Presenters\Title_Presenter && 'get_title' === $function[1]) {
                remove_filter('pre_get_document_title', $function, 15);
            }
        }
    }

    /**
     * Throws when Rank Math is installed but not set up, in terms a site owner
     * can act on.
     *
     * Rank Math 1.0.279 stops loading right after its registration check when
     * the registration is invalid (rank-math.php:299-302): no replacement
     * variables, no front end, nothing in the page's head. Invalid means
     * (includes/helpers/class-conditional.php:97-108): neither the
     * RANK_MATH_REGISTRATION_SKIP constant nor the rank_math_registration_skip
     * option — which "Skip" in its setup wizard sets
     * (includes/admin/class-registration.php:279-287) — and no connected Rank
     * Math account (is_site_connected(), class-conditional.php:86-90).
     *
     * The read of that post stays 'unavailable', as before: only the message of
     * the warning changes, from a bare "setup() on null" to the cause. Built in
     * one place so every read reports it with the same message, file and line,
     * and record_seo_read_failure() merges them.
     *
     * @return void
     * @throws \RuntimeException When Rank Math's registration is invalid.
     */
    private function assert_rankmath_set_up()
    {
        if (\RankMath\Helper::is_invalid_registration()) {
            throw new \RuntimeException('Rank Math is installed but not set up: its setup wizard was neither completed with a Rank Math account nor skipped, so Rank Math outputs no SEO title or meta description on the site.');
        }
    }

    /**
     * Rank Math: the value of its Singular paper — the class its front end uses
     * for a post — with the post context set up the way Rank Math's own
     * Singular::get_seo_meta() does it, then the frontend/title and
     * frontend/description filters and clean-up of Paper::get_title() /
     * get_description() (reference: Rank Math 1.0.279).
     *
     *   context set-up          includes/frontend/paper/class-singular.php:139-143
     *   Singular::title()       includes/frontend/paper/class-singular.php:38
     *   Singular::description() includes/frontend/paper/class-singular.php:47
     *   Paper::get_title()      includes/frontend/paper/class-paper.php:146
     *   Paper::get_description() includes/frontend/paper/class-paper.php:183
     *
     * Storage: the post's own value is the rank_math_title / rank_math_description
     * post meta, read through RankMath\Post::get_meta() — the exact test
     * Singular uses before any fallback (class-singular.php:199 and :228). Without
     * it: the pt_{post_type}_title template of rank-math-options-titles, and for
     * the description the excerpt, then the pt_{post_type}_description template
     * (class-singular.php:205 and :234-241). A post value is 'custom', anything
     * else 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_rankmath_seo_field($field, $post)
    {
        $previous_post   = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below, as Rank Math's get_seo_meta() does.
        setup_postdata($post);

        try {
            $this->assert_rankmath_set_up();
            rank_math()->variables->setup();

            $paper = new \RankMath\Paper\Singular();
            $paper->set_object($post);

            if ('seo_title' === $field) {
                $custom = \RankMath\Post::get_meta('title', $post->ID) !== '';
                $value  = apply_filters('rank_math/frontend/title', $paper->title());
                if (is_string($value) && $value !== '') {
                    $value = (string) preg_replace('[\s\s+]', ' ', $value);
                    if (\RankMath\Helper::get_settings('titles.capitalize_titles')) {
                        $value = \RankMath\Helpers\Str::mb_ucwords($value);
                    }
                    $value = wp_strip_all_tags(stripslashes($value), true);
                }
                return array('value' => $value, 'custom' => $custom);
            }

            $custom = \RankMath\Post::get_meta('description', $post->ID) !== '';
            $value  = apply_filters('rank_math/frontend/description', trim((string) $paper->description()));
            if (is_string($value) && $value !== '') {
                $value = wp_strip_all_tags(stripslashes($value), true);
            }
            return array('value' => $value, 'custom' => $custom);
        } finally {
            wp_reset_postdata();
            $GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        }
    }

    /**
     * SEOPress: the value of its Metas services, as its own REST API resolves a
     * post (src/Actions/Api/GetPost.php:79-82), with the post context built by
     * ContextPage::buildContextWithCurrentId() (src/Services/Context/ContextPage.php:183)
     * — reference: SEOPress 10.2.
     *
     * TitleMeta::getTitleForPost() and DescriptionMeta::getDescriptionForPost()
     * (src/Services/Metas/Title/TitleMeta.php:48, src/Services/Metas/Description/DescriptionMeta.php:66)
     * are walked here step by step — same specification services, same order,
     * same filters — for one reason: they take the post from the
     * seopress_dyn_variables_fn filter first, whose result is memoized for the
     * whole request from the global $post (seopress.php:316). In a loop over a
     * batch that would hand every post the values of the first one. The post
     * here always comes from the context built for this post.
     *
     * The global $post is set to the post for the duration of the read, as on
     * its own page: some SEOPress tags read it rather than their context —
     * %%post_excerpt%% calls get_the_excerpt() without a post
     * (src/Tags/PostExcerpt.php:44) and would otherwise skip the excerpt.
     *
     * Storage: the post's own value is the _seopress_titles_title /
     * _seopress_titles_desc post meta; without it the seopress_titles_single_titles
     * template of the post type (TitleOption::getTitleFromSingle() /
     * getSingleCptDesc()), else SEOPress' built-in default
     * (MetasDefaultValues), with %%tags%% replaced by TagsToString. A post value
     * is 'custom', anything else 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_seopress_seo_field($field, $post)
    {
        $previous_post   = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
        setup_postdata($post);

        try {
            return $this->read_seopress_seo_field_in_context($field, $post);
        } finally {
            wp_reset_postdata();
            $GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        }
    }

    /**
     * Body of read_seopress_seo_field(), run with the global $post set.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_seopress_seo_field_in_context($field, $post)
    {
        $context = seopress_get_service('ContextPage')->buildContextWithCurrentId($post->ID)->getContext();
        if (!isset($context['post']) || !is_object($context['post'])) {
            throw new \UnexpectedValueException('SEOPress ContextPage built no post context for this post.');
        }

        // SEOPress renders nothing for this field: the page shows WordPress' own
        // document title, and no meta description.
        if ($this->seopress_renders_nothing($field, $post, $context)) {
            return array(
                'value'  => 'seo_title' === $field ? $this->wp_core_document_title($post) : '',
                'custom' => false,
            );
        }

        if ('seo_title' === $field) {
            // Order of TitleMeta::createDefaultSpecifications() (TitleMeta.php:28-38).
            $specifications = array(
                'HomepageSpecification',
                'StaticHomepageSpecification',
                'SingularSpecification',
                'PostTypeArchiveSpecification',
                'TaxonomySpecification',
                'AuthorSpecification',
                'SearchSpecification',
                'NotFound404Specification',
                'DefaultTitleSpecification',
            );
            $param_key  = 'title';
            $meta_value = (string) get_post_meta($post->ID, '_seopress_titles_title', true);
        } else {
            // Order of DescriptionMeta::createDefaultSpecifications() (DescriptionMeta.php:39-54).
            $specifications = array(
                'StaticHomepageDescriptionSpecification',
                'HomepageDescriptionSpecification',
                'BlogPageDescriptionSpecification',
                'LatestPostsDescriptionSpecification',
                'BuddyPressDescriptionSpecification',
                'SingularDescriptionSpecification',
                'PostTypeArchiveDescriptionSpecification',
                'TaxonomyDescriptionSpecification',
                'AuthorDescriptionSpecification',
                'DateDescriptionSpecification',
                'SearchDescriptionSpecification',
                'NotFound404DescriptionSpecification',
                'DefaultDescriptionSpecification',
            );
            $param_key  = 'description';
            $meta_value = (string) get_post_meta($post->ID, '_seopress_titles_desc', true);
        }

        $value = $meta_value;
        foreach ($specifications as $service_name) {
            $specification = seopress_get_service($service_name);
            $params        = array('post' => $context['post'], $param_key => $value, 'context' => $context);
            if ($specification->isSatisfyBy($params)) {
                $value = $specification->getValue($params);
                break;
            }
        }

        if ('seo_title' === $field) {
            // TitleMeta.php:78-80, then the final replace of TitleMeta::getValue() (:151).
            if (has_filter('seopress_titles_title')) {
                $value = apply_filters('seopress_titles_title', $value, $context);
            }
            $value = seopress_get_service('TagsToString')->replace($value, $context);
        } elseif (has_filter('seopress_titles_desc')) {
            // DescriptionMeta.php:143-145.
            $value = apply_filters('seopress_titles_desc', $value, $context);
        }

        return array('value' => $value, 'custom' => trim($meta_value) !== '');
    }

    /**
     * Whether SEOPress outputs nothing for a field of this post, so that the page
     * shows WordPress' document title, or no meta description (SEOPress 10.2).
     *
     * - The Titles & Metas module is off: SEOPress does not load its title and
     *   description output at all (inc/functions/options.php:25).
     * - The default front-end renderers — seopress_titles_the_title() and
     *   seopress_titles_the_description_content(), used while the
     *   seopress_old_pre_get_document_title / seopress_old_wp_head_description
     *   filters are true (inc/functions/options-titles-metas.php:420, :776) —
     *   return '' when the post has no value of its own and:
     *     either field the post is the static posts page: not singular, so
     *                  only its own value is used (:157-163, :506-510);
     *     title        the post type has no title template ("DEFAULT GLOBAL",
     *                  :266-333), or the post is the static front page and the
     *                  home title is empty (:150-155); pre_get_document_title then
     *                  gets '' and WordPress builds its own title;
     *     description  the post is the static front page and the home
     *                  description is empty (:499-503). Elsewhere an empty
     *                  template falls back to the excerpt or content (:668-673),
     *                  which the Metas specifications render the same way.
     *   The Metas specifications read otherwise — MetasDefaultValues for an
     *   empty title template — so they only answer when this returns false.
     *
     * @param string  $field   'seo_title' | 'seo_description'.
     * @param WP_Post $post    Post being serialised.
     * @param array   $context SEOPress context built for the post.
     * @return bool
     */
    private function seopress_renders_nothing($field, $post, array $context)
    {
        if ('1' !== (string) seopress_get_toggle_option('titles')) {
            return true;
        }

        $is_title = 'seo_title' === $field;
        $legacy   = $is_title
            ? apply_filters('seopress_old_pre_get_document_title', true)
            : apply_filters('seopress_old_wp_head_description', true);
        if (!$legacy) {
            return false;
        }

        $own = get_post_meta($post->ID, $is_title ? '_seopress_titles_title' : '_seopress_titles_desc', true);
        if ('' !== (string) $own) {
            return false;
        }

        // The static posts page is not singular: only its own value is rendered
        // ("BLOG PAGE", options-titles-metas.php:157-163 and :506-510), whatever
        // the page template.
        if ($this->is_static_posts_page($post)) {
            return true;
        }

        $title_option = seopress_get_service('TitleOption');
        if (!empty($context['is_front_page'])) {
            $home = $is_title ? $title_option->getHomeSiteTitle() : $title_option->getHomeDescriptionTitle();
            return '' === (string) $home;
        }

        return $is_title && '' === (string) $title_option->getSingleCptTitle($post->ID);
    }

    /**
     * All in One SEO: Meta\Title::getPostTitle() and
     * Meta\Description::getPostDescription(), the methods its front end reaches
     * for a post (reference: AIOSEO 5.0.2).
     *
     *   Title::getPostTitle()             app/Common/Meta/Title.php:136
     *   Description::getPostDescription() app/Common/Meta/Description.php:142
     *   MetaData::getMetaData()           app/Common/Meta/MetaData.php:99
     *
     * Storage: the post's own value lives in AIOSEO's own aioseo_posts table
     * (Models\Post), read through MetaData::getMetaData() — the exact test both
     * methods use before any fallback (Title.php:150, Description.php:155).
     * Without it: the post-type template of the aioseo options, then the excerpt
     * or the content for the description, #tags replaced. A post value is
     * 'custom', anything else 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}
     */
    private function read_aioseo_seo_field($field, $post)
    {
        $aioseo    = aioseo();
        $meta_data = $aioseo->meta->metaData->getMetaData($post);
        $column    = 'seo_title' === $field ? 'title' : 'description';
        $custom    = is_object($meta_data) && !empty($meta_data->{$column});

        $value = 'seo_title' === $field
            ? $aioseo->meta->title->getPostTitle($post)
            : $aioseo->meta->description->getPostDescription($post);

        // The static posts page is rendered through the home page branch
        // (Meta\Description::getDescription(), is_home()): an empty description
        // becomes the site tagline there (app/Common/Meta/Description.php:43-47).
        // The post it reads is this page itself, not the front page:
        // getPostDescription(page_on_front) resolves through
        // helpers->getPost(), which returns page_for_posts while is_home()
        // (app/Common/Traits/Helpers/WpContext.php:229-240). The title needs
        // nothing: getPostTitle() is never empty (Title.php:163-166).
        if ('seo_description' === $field && is_string($value) && '' === trim($value) && $this->is_static_posts_page($post)) {
            $value = $aioseo->helpers->decodeHtmlEntities(get_bloginfo('description'));
        }

        return array('value' => $value, 'custom' => $custom);
    }

    /**
     * Squirrly SEO: the title or description its front end prints for the
     * post, built by its own pipeline (reference: Squirrly SEO 14.2.7).
     *
     *   SQ_Models_Api_Seo::resolveTarget()  models/api/Seo.php:99-117, through
     *     SQ_Models_Snippet::getCurrentSnippet() → SQ_Models_Frontend::setPost():
     *     the post's context ('home' for the page_on_front page, whatever
     *     show_on_front says; its post type otherwise, models/Frontend.php:432-474),
     *     its qss row (url_hash md5(ID)), then the Automation pattern of that
     *     context, tokens replaced (models/domain/Post.php:66-145,
     *     controllers/Patterns.php:33-99). The result is $post->sq.
     *   Output pass: SQ_Classes_Helpers_Sanitize::clearTitle() for the title
     *     (models/services/Title.php:18), clearDescription() for the
     *     description (models/services/Description.php:18), printed as is.
     *   Printed only when sq_auto_title / sq_auto_description, the effective
     *     doseo and do_metas all hold (models/Frontend.php:264-279,
     *     Title.php:10-21, Description.php:10-39); null otherwise.
     *
     * Storage: the post's own value is its qss row's title / description
     * (SQ_Models_Qss::getSqSeo()), or the legacy _sq_title / _sq_description
     * meta when the row has none (models/domain/Sq.php:76-101). A post value is
     * 'custom', a pattern-built one 'template'.
     *
     * @param string  $field 'seo_title' | 'seo_description'.
     * @param WP_Post $post  Post being serialised.
     * @return array{value:mixed, custom:bool}|null Null: Squirrly prints no such tag.
     */
    private function read_squirrly_seo_field($field, $post)
    {
        $is_title = 'seo_title' === $field;
        if (!SQ_Classes_Helpers_Tools::getOption($is_title ? 'sq_auto_title' : 'sq_auto_description')) {
            return null;
        }

        $api    = SQ_Classes_ObjController::getClass('SQ_Models_Api_Seo');
        $target = is_object($api) ? $api->resolveTarget(array('post_id' => (int) $post->ID)) : null;
        if (!is_object($target) || is_wp_error($target) || !isset($target->sq) || !is_object($target->sq)) {
            throw new \UnexpectedValueException(is_wp_error($target) ? esc_html($target->get_error_message()) : 'SQ_Models_Api_Seo::resolveTarget() gave no post.');
        }
        $sq = $target->sq;
        if (empty($sq->doseo) || empty($sq->do_metas)) {
            return null;
        }

        $value = $is_title
            ? SQ_Classes_Helpers_Sanitize::clearTitle((string) $sq->title)
            : SQ_Classes_Helpers_Sanitize::clearDescription((string) $sq->description);
        if ('' === trim((string) $value)) {
            return null;
        }

        $column = $is_title ? 'title' : 'description';
        $stored = SQ_Classes_ObjController::getClass('SQ_Models_Qss')->getSqSeo((string) $target->hash);
        $custom = (is_object($stored) && '' !== (string) $stored->{$column})
            || '' !== (string) get_post_meta((int) $post->ID, $is_title ? '_sq_title' : '_sq_description', true);

        return array('value' => $value, 'custom' => $custom);
    }

    /**
     * Whether a post is the static posts page: the page WordPress serves as the
     * blog home (is_home()) when the front page is a static page.
     *
     * @param WP_Post $post Post being serialised.
     * @return bool
     */
    private function is_static_posts_page($post)
    {
        return 'page' === get_option('show_on_front') && (int) get_option('page_for_posts') === (int) $post->ID;
    }

    /**
     * Records a failed SEO field read: one seo_read_warnings item for wp2ai, and
     * one line in the PHP error log.
     *
     * Warnings are deduplicated per request on the same identity the server
     * merges on — plugin, version, field, error class, message, file, line —
     * keeping the first post it happened on and counting the distinct posts it
     * happened on in occurrences: a broken plugin API fails identically on every
     * post of a batch, and one post can hit the same failure in several reads
     * (the site settings are four of them).
     *
     * What leaves the site is scrubbed first (scrub_seo_warning_text() and
     * scrub_seo_warning_file()): no post content, no personal data, no absolute
     * server path. The local log keeps the raw exception — it stays on the site.
     * It is written once per distinct failure per PHP request.
     *
     * @param string      $plugin Value returned by detect_active_seo_plugin().
     * @param string|null $field  'seo_title' | 'seo_description', or null when the
     *                            failure is not about one field of the post.
     * @param WP_Post     $post   Post being serialised (first of the batch for a
     *                            site-level read).
     * @param \Throwable  $e      The failure.
     * @param string|null $what   What was read, for the log line; defaults to $field.
     * @return void
     */
    private function record_seo_read_failure($plugin, $field, $post, $e, $what = null)
    {
        static $logged = array();

        $warning = array(
            'seo_plugin'         => $plugin,
            'seo_plugin_version' => $this->get_seo_plugin_version($plugin),
            'wp_post_id'         => (int) $post->ID,
            'occurrences'        => 1,
            'field'              => $field,
            'error_class'        => substr(get_class($e), 0, 200),
            'error_message'      => $this->scrub_seo_warning_text($e->getMessage(), $post),
            'error_file'         => $this->scrub_seo_warning_file($e->getFile()),
            'error_line'         => max(0, (int) $e->getLine()),
        );

        $key = md5((string) wp_json_encode(array(
            $warning['seo_plugin'],
            $warning['seo_plugin_version'],
            $warning['field'],
            $warning['error_class'],
            $warning['error_message'],
            $warning['error_file'],
            $warning['error_line'],
        )));

        if (!isset($this->seo_read_warnings[$key])) {
            $warning['_post_ids']          = array((int) $post->ID => true);
            $this->seo_read_warnings[$key] = $warning;
        } elseif (!isset($this->seo_read_warnings[$key]['_post_ids'][(int) $post->ID])) {
            $this->seo_read_warnings[$key]['_post_ids'][(int) $post->ID] = true;
            $this->seo_read_warnings[$key]['occurrences']++;
        }

        if (!isset($logged[$key])) {
            $logged[$key] = true;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic, not debug code; see the comment above.
            error_log(sprintf(
                'wp2ai: %s %s read failed while syncing post %d — %s: %s in %s:%d. The value is sent as null and reported to wp2ai; the sync continues. Logged once per request for this error.',
                $plugin,
                null !== $what ? $what : (null !== $field ? $field : 'SEO'),
                (int) $post->ID,
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }
    }

    /**
     * Returns the SEO read warnings of the request being built, as the
     * seo_read_warnings list, and clears them.
     *
     * Capped at SEO_READ_WARNINGS_MAX; what is left out is logged locally, since
     * the server would only have dropped it.
     *
     * @return array[]
     */
    private function take_seo_read_warnings()
    {
        $warnings = array();
        foreach ($this->seo_read_warnings as $warning) {
            unset($warning['_post_ids']);
            $warnings[] = $warning;
        }
        $this->seo_read_warnings = array();

        if (count($warnings) > self::SEO_READ_WARNINGS_MAX) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional production diagnostic.
            error_log(sprintf(
                'wp2ai: %d distinct SEO read warnings in one sync request; only the first %d are sent to wp2ai. Every one of them is in this log.',
                count($warnings),
                self::SEO_READ_WARNINGS_MAX
            ));
            $warnings = array_slice($warnings, 0, self::SEO_READ_WARNINGS_MAX);
        }

        return $warnings;
    }

    /**
     * Makes an exception message safe to send to wp2ai.
     *
     * Plugin error messages are about code, but may quote what they were working
     * on. Removed, in this order:
     * - the post's title and its slug: every occurrence, as a whole word
     *   (not inside a longer word), case-insensitively, whatever their length,
     *   replaced by "[post]";
     * - e-mail addresses, replaced by "[email]";
     * - every absolute path. Under the plugins directory, wp-content or the
     *   WordPress root it becomes relative to it ("plugins/some-plugin/a.php");
     *   any other one, anywhere in the message, Unix or Windows, becomes
     *   "[path]" (it can carry an account name). A path is a "/" that starts a
     *   word, after a space, a bracket, a quote or a colon, but not one inside a
     *   web URL, a relative path or a number; or a drive letter followed by
     *   ":\" or ":/".
     * Capped at the 1000 characters the server keeps.
     *
     * @param string  $text Raw message.
     * @param WP_Post $post Post being serialised.
     * @return string Never empty: the server rejects a warning without a message.
     */
    private function scrub_seo_warning_text($text, $post)
    {
        $text = (string) $text;

        foreach (array((string) $post->post_title, (string) $post->post_name) as $own) {
            $own = trim($own);
            if ('' === $own) {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($own, '/') . '(?![\p{L}\p{N}_])/iu';
            $scrubbed = preg_replace($pattern, '[post]', $text);
            if (is_string($scrubbed)) {
                $text = $scrubbed;
            }
        }

        $text = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text);

        foreach ($this->seo_warning_path_roots() as $root => $label) {
            $text = str_replace(array($root, str_replace('/', '\\', $root)), $label, $text);
        }

        // Any absolute path left: outside every WordPress root. Web URLs are
        // kept as they are; any other "/" starting a word (after a space, a
        // bracket, a quote, a colon as in path lists, file:// or phar://)
        // starts a path, as does a drive letter.
        $scrubbed = preg_replace_callback(
            '#(?:https?|ftp)://[^\s\'"<>]*|(?<![\w./\\\\\-])/[^\s\'"()<>,;:*?|]+|(?<![\w])[A-Za-z]:[\\\\/][^\s\'"()<>,;*?|]*#u',
            function ($match) {
                return preg_match('#^(?:https?|ftp)://#i', $match[0]) ? $match[0] : '[path]';
            },
            $text
        );
        if (is_string($scrubbed)) {
            $text = $scrubbed;
        }

        $text = trim($text);
        if ($text === '') {
            $text = '(no message)';
        }

        return function_exists('mb_substr') ? mb_substr($text, 0, 1000) : substr($text, 0, 1000);
    }

    /**
     * Returns a file path relative to the plugins directory, wp-content or the
     * WordPress root, for the error_file of a warning.
     *
     * A file outside all of them — a symlinked or shared library, a PHAR,
     * eval()'d code — yields null: no segment of a path outside WordPress ever
     * leaves the site.
     *
     * @param string $file Absolute path from the exception.
     * @return string|null
     */
    private function scrub_seo_warning_file($file)
    {
        $file = str_replace('\\', '/', (string) $file);
        if ($file === '') {
            return null;
        }

        foreach ($this->seo_warning_path_roots() as $root => $label) {
            if (strpos($file, $root) === 0) {
                $file = $label . substr($file, strlen($root));
                return strlen($file) > 500 ? substr($file, -500) : $file;
            }
        }

        return null;
    }

    /**
     * Server directories replaced by a neutral label in what is sent to wp2ai,
     * most specific first, with forward slashes and a trailing slash.
     *
     * @return array<string, string> Absolute root => label.
     */
    private function seo_warning_path_roots()
    {
        $roots = array();
        $known = array(
            'WP_PLUGIN_DIR'  => 'plugins/',
            'WP_CONTENT_DIR' => 'wp-content/',
            'ABSPATH'        => '',
        );
        foreach ($known as $constant => $label) {
            if (defined($constant)) {
                $root = rtrim(str_replace('\\', '/', (string) constant($constant)), '/') . '/';
                if ($root !== '/') {
                    $roots[$root] = $label;
                }
            }
        }
        return $roots;
    }
}
