<?php
class SEW_REST_Authentication extends WC_REST_Authentication {
    public static function check_request($request) {
        $authentication = parent::instance();

        // Reuse Woo's authenticated API key to avoid consuming an OAuth nonce twice.
        // WordPress cookies/application passwords alone are not credentials for this namespace.
        if (!$authentication->user) {
            $user_id = $authentication->authenticate(false);
            $error = $authentication->check_authentication_error(null);
            if (is_wp_error($error)) {
                return $error;
            }
            if (!$user_id) {
                return new WP_Error('sew_rest_unauthorized', 'Slynk WC API authorisation failed', ['status' => 401]);
            }
        }

        // A logged-in WordPress user can differ from the API key owner; authorize the key owner.
        wp_set_current_user($authentication->user->user_id);
        $permissions = $authentication->check_user_permissions(null, rest_get_server(), $request);
        if (is_wp_error($permissions)) {
            return $permissions;
        }
        if (!current_user_can('manage_woocommerce')) {
            return new WP_Error('sew_rest_forbidden', 'Slynk WC API access requires store management permissions', ['status' => 403]);
        }

        return true;
    }
}
