<?php
/**
 * Write gate: what every write route of wp2ai/v1 runs around its handler,
 * from dispatch_refusing_unclosed_elements() — the check of the target's
 * type before anything is written, the product backup of a general route
 * that writes a product, and the post_id / post_type of every write answer.
 *
 * Part of WP2AI_REST_API (includes/class-wp2ai-rest-api.php), which holds
 * the constants and the state this code uses.
 */

if (! defined('ABSPATH')) {
    exit;
}

trait WP2AI_Write_Gate_Module
{
    /**
     * Runs a wp2ai/v1 route handler through the write gate: a write route
     * first checks the type of each post it targets (write_target_refusal()),
     * and answers the refusal without calling the handler.
     *
     * Routes that target several posts (set-status) or that write through
     * execute_update_post() (update-post, execute-action, sync-content) check
     * each post there, so a list keeps its other entries.
     *
     * @param WP_REST_Request $request Request.
     * @param array           $handler Route handler.
     * @return mixed What the handler answers, or the refusal.
     */
    private function run_write_route($request, array $handler)
    {
        foreach ($this->write_route_targets($request) as $post_id) {
            $refusal = $this->write_target_refusal(get_post((int) $post_id));
            if (null !== $refusal) {
                return $this->refusal_response($refusal);
            }
        }
        $refusal = $this->product_rollback_refusal($request);
        if (null !== $refusal) {
            return $refusal;
        }
        // Read before the handler: a delete leaves no post to read after it.
        $subject = $this->write_response_subject($request);

        // A product written by a general route: its backup first.
        $backup_id = null;
        $target    = $this->product_backup_target($request);
        if (null !== $target && 'product' === get_post_type($target)) {
            $backup_id = $this->take_product_backup($target);
            if (is_wp_error($backup_id)) {
                return $this->refusal_response($backup_id);
            }
        }

        $response = call_user_func($handler['callback'], $request);
        if (null !== $backup_id) {
            $response = $this->with_product_backup_id($response, $backup_id, $target);
        }
        return null === $subject ? $response : $this->with_write_subject($response, $subject);
    }

    /**
     * The product a general route writes directly, whose backup the gate
     * takes before the handler: blocks, apply-revision, and patch-content
     * when it writes the live post (create_revision not true). Other routes
     * take it themselves after their own checks (update-post, set-status,
     * execute-action and sync-content in execute_update_post(), taxonomies),
     * or write nothing live (create-revision, patch-content as a revision).
     *
     * @param WP_REST_Request $request Request.
     * @return int|null Post id, null when none.
     */
    private function product_backup_target($request)
    {
        if (! $request instanceof WP_REST_Request || 'POST' !== strtoupper((string) $request->get_method())) {
            return null;
        }
        $route  = rtrim((string) $request->get_route(), '/');
        $prefix = '#^' . preg_quote('/' . self::NAMESPACE . '/', '#');
        $m      = array();
        if (preg_match($prefix . 'blocks/(\d+)$#', $route, $m)) {
            return (int) $m[1];
        }
        if (preg_match($prefix . 'patch-content/(\d+)$#', $route, $m)) {
            $body = $request->get_json_params();
            return is_array($body) && isset($body['create_revision']) && true === $body['create_revision'] ? null : (int) $m[1];
        }
        if (preg_match($prefix . 'apply-revision/(\d+)$#', $route, $m)) {
            return $this->revision_parent((int) $m[1]);
        }
        return null;
    }

    /**
     * Adds product_backup_id to a 2xx answer of a general route on a
     * product. An answer that refuses the write is left as it is: the
     * backup it did not need stays unused.
     *
     * @param mixed  $response  Handler's answer.
     * @param string $backup_id Backup taken.
     * @param int    $post_id   Product.
     * @return mixed
     */
    private function with_product_backup_id($response, $backup_id, $post_id)
    {
        if (! $response instanceof WP_REST_Response || $response->get_status() >= 300) {
            return $response;
        }
        $data = $response->get_data();
        if (! is_array($data) || isset($data['error'])) {
            return $response;
        }
        $data['product_backup_id'] = $backup_id;
        $response->set_data($data);
        $this->clear_product_caches((int) $post_id);
        return $response;
    }

    /**
     * A product is undone from its backup only (product_snapshot): a
     * revision, snapshot or trash_post undo of a product is refused with
     * use_product_snapshot. create_draft (trashing a draft wp2ai created)
     * stays allowed.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response|null
     */
    private function product_rollback_refusal($request)
    {
        if (! $request instanceof WP_REST_Request || 'POST' !== strtoupper((string) $request->get_method())
            || '/' . self::NAMESPACE . '/rollback' !== rtrim((string) $request->get_route(), '/')) {
            return null;
        }
        $body     = $request->get_json_params();
        $strategy = is_array($body) && isset($body['action_type']) ? sanitize_key((string) $body['action_type']) : '';
        if (! in_array($strategy, array('revision', 'snapshot', 'trash_post'), true)) {
            return null;
        }
        foreach ($this->rollback_targets($request) as $post_id) {
            if ('product' === get_post_type((int) $post_id)) {
                return $this->error_response('use_product_snapshot', sprintf('Product %d is undone from its product backup (action_type product_snapshot with its product_backup_id), never by a %s undo. Nothing was restored.', (int) $post_id, $strategy), 409, array('details' => array('post_id' => (int) $post_id, 'action_type' => $strategy)));
            }
        }
        return null;
    }

    /**
     * The post a write route's answer names, read before the handler runs:
     * {post_id, post_type}, post_id null when only the answer knows it (a
     * new draft, an upload). Null for a route that is not a write, or whose
     * write targets no post (manage-term: a term).
     *
     * @param WP_REST_Request $request Request.
     * @return array{post_id: int|null, post_type: string|null}|null
     */
    private function write_response_subject($request)
    {
        if (! $request instanceof WP_REST_Request || ! in_array(strtoupper((string) $request->get_method()), array('POST', 'DELETE'), true)) {
            return null;
        }
        $route  = rtrim((string) $request->get_route(), '/');
        $prefix = '#^' . preg_quote('/' . self::NAMESPACE . '/', '#');
        $id     = null;
        $m      = array();

        if (preg_match($prefix . '(update-post|blocks|patch-content|create-revision|taxonomies|update-media|media)/(\d+)$#', $route, $m)) {
            $id = (int) $m[2];
        } elseif (preg_match($prefix . '(apply-revision|delete-revision)/(\d+)$#', $route, $m)) {
            $id = $this->revision_parent((int) $m[2]);
        } elseif (preg_match($prefix . 'execute-action$#', $route)) {
            $body = $request->get_json_params();
            $id   = is_array($body) && isset($body['payload']['wp_post_id']) ? (int) $body['payload']['wp_post_id'] : null;
        } elseif (preg_match($prefix . 'rollback$#', $route)) {
            $targets = $this->rollback_targets($request);
            if (empty($targets)) {
                $body    = $request->get_json_params();
                $targets = is_array($body) && isset($body['post_id']) ? array((int) $body['post_id']) : array();
            }
            $id = empty($targets) ? null : (int) $targets[0];
        } elseif (! preg_match($prefix . '(create-draft(/\d+)?|media/upload|media/upload-from-url|set-status|sync-content)$#', $route)) {
            // Not a write of a post: revoke-connection, preview-token,
            // trigger-sync, sync-and-scrape, manage-term...
            return null;
        }

        $type = (null !== $id && $id > 0) ? get_post_type($id) : false;
        return array(
            'post_id'   => (null !== $id && $id > 0) ? $id : null,
            'post_type' => false !== $type ? (string) $type : null,
        );
    }

    /**
     * Adds post_id and post_type to a write's answer, and to each entry of
     * its results (set-status, sync-content), without replacing a value the
     * handler gave. Only a 2xx answer is completed; a refusal is left as is.
     *
     * @param mixed $response Handler's answer.
     * @param array $subject  write_response_subject().
     * @return mixed
     */
    private function with_write_subject($response, array $subject)
    {
        if (! $response instanceof WP_REST_Response || $response->get_status() >= 300) {
            return $response;
        }
        $data = $response->get_data();
        if (! is_array($data) || isset($data['error'])) {
            return $response;
        }

        $id = $subject['post_id'];
        if (null === $id) {
            if (isset($data['wp_post_id']) && (int) $data['wp_post_id'] > 0) {
                $id = (int) $data['wp_post_id'];
            } elseif (isset($data['media']['id']) && (int) $data['media']['id'] > 0) {
                $id = (int) $data['media']['id'];
            }
        }
        // update-post and execute-action answer the write in result: its
        // product backup is named at the top level too.
        if (! isset($data['product_backup_id']) && isset($data['result']['product_backup_id'])) {
            $data['product_backup_id'] = $data['result']['product_backup_id'];
        }
        if (null !== $id && ! isset($data['results'])) {
            if (! isset($data['post_id'])) {
                $data['post_id'] = $id;
            }
            if (! isset($data['post_type'])) {
                $type = null !== $subject['post_type'] && $id === $subject['post_id'] ? $subject['post_type'] : get_post_type($id);
                $data['post_type'] = false !== $type && null !== $type ? (string) $type : null;
            }
        }

        if (isset($data['results']) && is_array($data['results'])) {
            foreach ($data['results'] as $i => $entry) {
                if (! is_array($entry) || empty($entry['wp_post_id'])) {
                    continue;
                }
                $entry_id = (int) $entry['wp_post_id'];
                if (! isset($entry['post_id'])) {
                    $data['results'][$i]['post_id'] = $entry_id;
                }
                if (! isset($entry['post_type'])) {
                    $type = get_post_type($entry_id);
                    $data['results'][$i]['post_type'] = false !== $type ? (string) $type : null;
                }
            }
        }

        $response->set_data($data);
        return $response;
    }

    /**
     * The posts a write route changes, checked by the gate before its
     * handler runs. Empty for a read, for a route with no post target
     * (media, terms), and for the routes that check their posts themselves.
     * A target that does not exist is left to the handler, which answers 404.
     *
     * @param WP_REST_Request $request Request.
     * @return int[]
     */
    private function write_route_targets($request)
    {
        if (! $request instanceof WP_REST_Request || 'POST' !== strtoupper((string) $request->get_method())) {
            return array();
        }
        $route  = (string) $request->get_route();
        $prefix = '/' . self::NAMESPACE . '/';

        if (preg_match('#^' . preg_quote($prefix, '#') . '(blocks|patch-content|create-revision|taxonomies)/\d+/?$#', $route)) {
            return array((int) $request->get_param('post_id'));
        }
        if (preg_match('#^' . preg_quote($prefix, '#') . 'apply-revision/\d+/?$#', $route)) {
            $parent = $this->revision_parent((int) $request->get_param('revision_id'));
            return null === $parent ? array() : array($parent);
        }
        if ($prefix . 'rollback' === rtrim($route, '/')) {
            return $this->rollback_targets($request);
        }
        return array();
    }

    /**
     * The post an undo restores, as each strategy names it.
     *
     * @param WP_REST_Request $request Rollback request.
     * @return int[]
     */
    private function rollback_targets($request)
    {
        $body     = $request->get_json_params();
        $body     = is_array($body) ? $body : array();
        $strategy = isset($body['action_type']) ? sanitize_key((string) $body['action_type']) : '';
        switch ($strategy) {
            case 'revision':
                $parent = isset($body['revision_id']) ? $this->revision_parent((int) $body['revision_id']) : null;
                return null === $parent ? array() : array($parent);
            case 'snapshot':
            case 'trash_post':
            case 'create_draft':
                return isset($body['wp_post_id']) ? array((int) $body['wp_post_id']) : array();
            default:
                return array();
        }
    }

    /**
     * The post a revision belongs to, or null when the id is not a revision.
     * wp_get_post_revision() takes its argument by reference: it is given a
     * variable, never an expression (a fatal error on PHP 8).
     *
     * @param int $revision_id Revision id.
     * @return int|null
     */
    private function revision_parent($revision_id)
    {
        $revision_id = (int) $revision_id;
        $revision    = wp_get_post_revision($revision_id);
        return $revision ? (int) $revision->post_parent : null;
    }
}
