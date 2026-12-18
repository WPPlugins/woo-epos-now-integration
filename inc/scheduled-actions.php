<?php
function sew_get_scheduled_actions(WP_REST_Request $request) {

    $args_map = [
        'hook',
        'args',
        'date',
        'date_compare',
        'modified',
        'modified_compare',
        'group',
        'status',
        'claimed',
        'per_page',
        'page',
        'orderby',
        'order',
    ];

    $query_args = [];

    foreach ($args_map as $key) {
        $value = $request->get_param($key);
        if ($value !== null && $value !== '') {
            if (in_array($key, ['date', 'modified'])) {
                try {
                    $query_args[$key] = new DateTime($value);
                } catch (Exception $e) {
                    return new WP_Error('invalid_date', 'Invalid date format for ' . $key, ['status' => 400]);
                }
            } elseif ($key === 'args') {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $query_args[$key] = $decoded;
                }
            } elseif ($key === 'claimed') {
                if ($value === '0') {
                    $query_args[$key] = false;
                } elseif ($value === '1') {
                    $query_args[$key] = true;
                } else {
                    $query_args[$key] = $value;
                }
            } else {
                $query_args[$key] = $value;
            }
        }
    }

    $per_page = isset($query_args['per_page']) ? (int) $query_args['per_page'] : 10;
    $page = isset($query_args['page']) ? max(1, (int) $query_args['page']) : 1;
    if ($per_page === 0 || $per_page < -1) {
        return new WP_Error('invalid_per_page', 'per_page must be positive or -1', ['status' => 400]);
    }

    $actions = [];
    $total_actions = 0;
    $webhook_owners = [];
    $offset = $per_page === -1 ? 0 : ($page - 1) * $per_page;

    // Check ownership before pagination; WooCommerce shares its delivery group with other integrations.
    // Fetch ordered IDs once, then load one action at a time to avoid holding unrelated payloads in memory.
    $query_args['per_page'] = -1;
    $query_args['offset'] = 0;
    $store = ActionScheduler::store();
    $action_ids = $store->query_actions($query_args);
    foreach ($action_ids as $action_id) {
        $action = $store->fetch_action($action_id);
        if (!is_object($action) || !method_exists($action, 'get_hook')) {
            continue;
        }

        $ours = $action->get_group() === 'sew_product_webhooks';
        if (!$ours && $action->get_group() === 'woocommerce-webhooks'
            && $action->get_hook() === 'woocommerce_deliver_webhook_async') {
            $action_args = $action->get_args();
            $webhook_id = isset($action_args['webhook_id']) ? $action_args['webhook_id'] : null;
            if ((is_int($webhook_id) || is_string($webhook_id))
                && ctype_digit((string) $webhook_id) && (int) $webhook_id > 0) {
                $webhook_id = (int) $webhook_id;
                if (!array_key_exists($webhook_id, $webhook_owners)) {
                    // Missing or deleted webhooks have no provable owner and must be excluded.
                    $webhook_owners[$webhook_id] = false;
                    try {
                        $webhook = wc_get_webhook($webhook_id);
                        $webhook_owners[$webhook_id] = $webhook && sew_check_webhook_ours($webhook->get_data());
                    } catch (Exception $e) {
                        // Fail closed if WooCommerce cannot load the webhook.
                    }
                }
                $ours = $webhook_owners[$webhook_id];
            }
        }

        if (!$ours) {
            continue;
        }
        if ($per_page === -1 || ($total_actions >= $offset && count($actions) < $per_page)) {
            $actions[$action_id] = $action;
        }
        $total_actions++;
    }

    $results = [];

    foreach ($actions as $action_id => $action) {
        if (!is_object($action) || !method_exists($action, 'get_hook')) {
            continue;
        }

        $schedule = $action->get_schedule();

        $interval = method_exists($schedule, 'get_recurrence')
            ? $schedule->get_recurrence()
            : null;

        $scheduled_dt = $store->get_date($action_id, 'scheduled_date_gmt');
        $scheduled_date_gmt = $scheduled_dt instanceof DateTime
            ? $scheduled_dt->format('Y-m-d H:i:s')
            : null;


        // Use the store to get last attempt
        $last_attempt_dt = $store->get_date( $action_id, 'last_attempt_gmt' );
        $last_attempt_gmt = $last_attempt_dt instanceof DateTime
            ? $last_attempt_dt->format('Y-m-d H:i:s')
            : null;


        $results[] = [
            'id' => $action_id,
            'hook' => $action->get_hook(),
            'args' => $action->get_args(),
            'status' => $store->get_status($action_id),
            'group' => $action->get_group(),
            'scheduled_date' => $store->get_date($action_id, 'scheduled_date') ? $store->get_date($action_id, 'scheduled_date')->format('Y-m-d H:i:s') : null,
            'scheduled_date_gmt' => $scheduled_date_gmt,
            'interval' => $interval,
            'last_attempt' => $store->get_date($action_id, 'last_attempt') ? $store->get_date($action_id, 'last_attempt')->format('Y-m-d H:i:s') : null,
            'last_attempt_gmt' => $last_attempt_gmt,
            'claim_id' => $store->get_claim_id($action_id),
            'is_recurring' => $schedule instanceof ActionScheduler_RecurringSchedule,
        ];
    }

    return rest_ensure_response([
        'actions' => $results,
        'pagination' => [
            'total' => $total_actions,
            'per_page' => $per_page,
            'current_page' => $page,
            'total_pages' => $per_page === -1 ? ($total_actions > 0 ? 1 : 0) : ceil($total_actions / $per_page),
        ],
    ]);

}