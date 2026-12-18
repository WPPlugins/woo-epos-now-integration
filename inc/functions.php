<?php
/**
 * General functions
 */

function sew_print_pre($content){
	return '<pre>'.$content.'</pre>';
}

function sew_get_positive_numeric_option($option_name, $default){
    $value = get_option($option_name, $default);

    // WordPress only applies get_option's default when the option is absent, not when it is saved blank.
    if(!is_numeric($value) || (float) $value <= 0){
        return $default;
    }

    return $value;
}


function sew_get_super_admin_id(){

	//work out the ID for the super admin
	$super_admins = get_super_admins();

	foreach ($super_admins as $admin) {

		$super_admin = get_user_by('login', $admin);

		if(!empty($super_admin)){
			$super_admin_id = $super_admin->ID;
		}

		break;
	}

	if(empty($super_admin_id)){
		$super_admin_id = 1;
	}

	return $super_admin_id;

}

// Remove initial character from woocommerce order statuses key/string
// woocommerce order status always have wc- prefix i.e completed have wc-completed
function sew_filter_wc_order_status_keys($array = []){
    if(empty($array)) return;
    $return = [];
    foreach ($array as $wc_slug => $wc_title){
        $wc_slug = substr($wc_slug, 3); // removes wc- from string
        $return[$wc_slug] = $wc_title;
    }
    return $return;
}

function sew_schedule_single_event($event_name, $hook, $args= array( false ), $time_diff=0){

	$timestamp = time() + $time_diff;

	sew_log_data('scheduled_actions', "sew_schedule_single_event called for event: $event_name, hook: $hook, time_diff: $time_diff");
	sew_log_data('scheduled_actions', $args, true);
	sew_log_data('scheduled_actions', "timestamp: $timestamp");

	//check if the action is already scheduled
	if ( !WC()->queue()->get_next($hook,$args, 'sew_product_webhooks') ) {
		//event not scheduled so we can schedule it
		sew_log_data('scheduled_actions', "scheduling event");
		WC()->queue()->schedule_single($timestamp,$hook,$args, 'sew_product_webhooks');
	}
}

function sew_get_woo_categories($selected_value = ''){
	$args = array(
		'id'                => 'sln_product_category_master',
		'name'              => 'sln_product_category_master',
		'class'             => 'form-field short',
		'taxonomy'          => "product_cat",
		'hide_empty'        => 0,
		'hierarchical'      => 1,
		'echo'              => 0,
		'show_option_none'  => 'Select master category',
		'option_none_value' => '-1',
		'orderby'           => 'name',
		'order'             => 'ASC'
	);

	if($selected_value){
		$args['selected'] = $selected_value;
	}

/*	$product_categories = get_terms($args);

	return $product_categories;*/

	$cat_select = wp_dropdown_categories($args);
/*	sew_log_data('product_cat','post id:'.get_the_id());
	sew_log_data('product_cat',$cat_select);*/

	return $cat_select;
}

function sew_get_wp_options($request)
{


    $query_params = $request->get_query_params();

    if (empty($query_params['option_name'])) {
        return new WP_REST_Response('no option_name specified', 500);
    }

    if (empty($query_params['search_type'])) {
        $query_params['search_type'] = 'equal';
    }

    if (empty($query_params['default_options'])) {
        $query_params['default_options'] = 'false';
    }

    global $wpdb;

    if ($query_params['search_type'] == 'like') {
        $option_name = '%' . $wpdb->esc_like($query_params['option_name']) . '%';
        $query = $wpdb->prepare("SELECT * FROM {$wpdb->prefix}options WHERE option_name LIKE %s", $option_name);
    } else {
        $query = $wpdb->prepare("SELECT * FROM {$wpdb->prefix}options WHERE option_name = %s", $query_params['option_name']);
    }

    $options = $wpdb->get_results($query, ARRAY_A);

    //add the available order statuses to the response
    if ($query_params['default_options'] == 'true') {
        $wc_get_order_statuses = wc_get_order_statuses();
        $wc_get_order_statuses = sew_filter_wc_order_status_keys($wc_get_order_statuses);

        $option['option_name'] = 'sew_order_status_options';

        foreach ($wc_get_order_statuses as $order_status_key => $order_status_title) {
            $option['option_value'][$order_status_key] = $order_status_title;
        }

        $options[] = $option;
    }

	return new WP_REST_Response($options,200);

}

function sew_update_options($request){
    sew_log_data('api', $_SERVER, true);
    sew_log_data('api', $request, true);

    $result = array();

    //define default null array to collect result
    $updated = [];
    $failed = [];

    // define valid slynk key prefixes
    $prefixToCheck = ['sew', 'sln'];
    //Get body data from request
    $sew_options = json_decode($request->get_body(), true);
    sew_log_data('api', $sew_options, true);
    //if body data is not null than process
    if(is_array($sew_options)){
        // loop through each option key and value
        foreach ($sew_options as $sew_option_key => $sew_option_value){
            //explode key and only get first index value (mean 0 index)
            $sew_option_key_prefix = explode("_", $sew_option_key)[0];
            if (in_array($sew_option_key_prefix, $prefixToCheck)) {
                update_option($sew_option_key, $sew_option_value, true);
                $updated[] = $sew_option_key;
            }else{
                $failed[] = $sew_option_key;;
                $sew_error_message = "Option key {$sew_option_key} is not valid so it was not updated";
                sew_log_data('api', $sew_error_message,true);
            }
        }
    }

    return new WP_REST_Response(['updated' => $updated, 'failed' => $failed],200);
}

function sew_regenerate_webhooks($request){

    global $sew_plugin_settings;

    sew_log_data('api', $_SERVER, true);
    sew_log_data('api', $request, true);

    $result = array();


    // Tag the resulting delete/create hooks with the initiating workflow for the lifecycle audit log.
    $previous_webhook_context = sew_webhook_change_context();
    sew_webhook_change_context( 'Slynk regenerate webhooks API endpoint' );
    try {
        sew_delete_all_webhooks( 'Slynk webhook removed by the regenerate webhooks API endpoint' );
        sew_check_webhooks();
    } finally {
        sew_webhook_change_context( $previous_webhook_context );
    }

    return new WP_REST_Response("Webhooks recreated",200);
}
function sew_check_webhooks_api_trigger($request){

    global $sew_plugin_settings;

    sew_log_data('api', $_SERVER, true);
    sew_log_data('api', $request, true);

    $result = array();


    $previous_webhook_context = sew_webhook_change_context();
    sew_webhook_change_context( 'Slynk check webhooks API endpoint' );
    try {
        sew_check_webhooks();
    } finally {
        sew_webhook_change_context( $previous_webhook_context );
    }

    return new WP_REST_Response("Webhook checks completed",200);
}

/*
 * Returns new feature is active on woocommerce or not!
 *
 * */
function sew_is_custom_order_table(){
    if ( class_exists( Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class ) &&
        function_exists( 'wc_get_container' ) &&
        wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled() ) {
       return true;
    }
    return false;
}
