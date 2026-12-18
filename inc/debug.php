<?php
/*
Debugging code
*/

/**
 * Log data using WooCommerce logger backend.
 *
 * @param string $logfile Log file name.
 * @param mixed  $str     Data to log.
 * @param bool   $print_array Whether to format arrays with print_r.
 */
function sew_log_data( $logfile = 'debug', $str = '', $print_array = false ) {
    global $sew_plugin_settings;

    // Check if we should log the data. Always log errors.
    if ( 'errors' !== $logfile && empty( $sew_plugin_settings['logging_enabled'] ) ) {
        return;
    }

    if ( $print_array || is_array( $str ) ) {
        $str = print_r( $str, true );
    }

    $logger = wc_get_logger();
    $prefix = 'slynk_';

    if ( 'errors' === $logfile ) {
        $logger->error( $str, array( 'source' => $prefix.$logfile ) );
    } else {
        $logger->info( $str, array( 'source' => $prefix.$logfile ) );
    }
}

