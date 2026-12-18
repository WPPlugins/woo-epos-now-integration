<?php

/**
 * Duplicate protection for Epos Now images imported through WooCommerce REST.
 *
 * The worker remains the source of truth for image mappings. These attachment fields
 * are a recovery layer for an uncertain HTTP response or restored worker database.
 * WordPress still downloads directly from the Epos Now URL; Slynk never handles bytes.
 */

function sew_is_slynk_image_sync_request( $request ) {
    if ( ! $request instanceof WP_REST_Request ) {
        return false;
    }

    $user_agent = (string) $request->get_header( 'user-agent' );

    return '1' === (string) $request->get_header( 'x-slynk-image-sync' )
        && 'Slynk/1.0' === trim( $user_agent );
}

function sew_image_sync_request_key( $request ) {
    return function_exists( 'spl_object_hash' ) ? spl_object_hash( $request ) : md5( $request->get_route() );
}

function sew_canonical_image_sync_url( $url ) {
    $url   = trim( (string) $url );
    $parts = wp_parse_url( $url );
    if ( false === $parts || empty( $parts['host'] ) ) {
        return $url;
    }

    $scheme = strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' );
    $host   = strtolower( $parts['host'] );
    $port   = '';
    if ( isset( $parts['port'] )
        && ! ( 'https' === $scheme && 443 === (int) $parts['port'] )
        && ! ( 'http' === $scheme && 80 === (int) $parts['port'] ) ) {
        $port = ':' . (int) $parts['port'];
    }

    $query = array();
    if ( ! empty( $parts['query'] ) ) {
        parse_str( $parts['query'], $query );
        foreach ( array_keys( $query ) as $key ) {
            $normalised_key = strtolower( $key );
            if ( 0 === strpos( $normalised_key, 'x-amz-' )
                || in_array(
                    $normalised_key,
                    array( 'expires', 'signature', 'key-pair-id', 'policy', 'token', 'sig', 'se', 'sp', 'spr', 'sr', 'st', 'sv', 'skoid', 'sktid', 'skt', 'ske', 'sks', 'skv' ),
                    true
                ) ) {
                unset( $query[ $key ] );
            }
        }
        ksort( $query );
    }

    $canonical = $scheme . '://' . $host . $port . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
    if ( ! empty( $query ) ) {
        $canonical .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
    }

    return $canonical;
}

function sew_find_slynk_image_attachment( $source, $source_url = '' ) {
    $source_id = isset( $source['epos_product_image_id'] ) ? absint( $source['epos_product_image_id'] ) : 0;
    $url_hash  = isset( $source['source_url_hash'] ) ? sanitize_text_field( $source['source_url_hash'] ) : '';
    if ( $url_hash && ! preg_match( '/^[a-f0-9]{64}$/', $url_hash ) ) {
        $url_hash = '';
    }

    $meta_query = array();
    // The canonical URL hash is the durable identity. Epos Now can reassign its image
    // IDs when a gallery is replaced, so requiring both values would create duplicates.
    if ( $url_hash ) {
        $meta_query[] = array(
            'key'   => '_slynk_eposnow_image_url_hash',
            'value' => $url_hash,
        );
    } elseif ( $source_id ) {
        $meta_query[] = array(
            'key'   => '_slynk_eposnow_image_id',
            'value' => (string) $source_id,
        );
    } else {
        return 0;
    }

    $attachment_ids = get_posts(
        array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'DESC',
            'meta_query'     => $meta_query,
        )
    );

    $attachment_id = empty( $attachment_ids ) ? 0 : absint( $attachment_ids[0] );

    // An image may already belong to this Woo site before image sync is enabled or
    // after the worker state is restored. Reuse that attachment instead of asking
    // WooCommerce to download its own URL and creating a duplicate media record.
    if ( ! $attachment_id && $source_url && $url_hash ) {
        $source_url_hash = hash( 'sha256', sew_canonical_image_sync_url( $source_url ) );
        if ( hash_equals( $url_hash, $source_url_hash ) ) {
            $attachment_id = absint( attachment_url_to_postid( $source_url ) );
        }
    }

    return $attachment_id && wp_attachment_is_image( $attachment_id ) ? $attachment_id : 0;
}

function sew_prepare_slynk_image_sync_request( $response, $handler, $request ) {
    if ( ! sew_is_slynk_image_sync_request( $request ) ) {
        return $response;
    }

    if ( ! preg_match( '#^/wc/v3/products/\d+(?:/variations/\d+)?$#', $request->get_route() ) ) {
        return $response;
    }

    $meta_data = $request->get_param( 'meta_data' );
    if ( ! is_array( $meta_data ) ) {
        return $response;
    }

    $sources        = array();
    $remaining_meta = array();
    foreach ( $meta_data as $meta ) {
        if ( isset( $meta['key'] ) && '_slynk_eposnow_image_sources' === $meta['key'] ) {
            $sources = is_string( $meta['value'] ) ? json_decode( $meta['value'], true ) : $meta['value'];
            continue;
        }
        $remaining_meta[] = $meta;
    }

    // This metadata is request-scoped and must never be stored on the product itself.
    $request->set_param( 'meta_data', $remaining_meta );
    if ( ! is_array( $sources ) ) {
        return $response;
    }
    $is_variation = false !== strpos( $request->get_route(), '/variations/' );
    $image_param  = $is_variation ? 'image' : 'images';
    $image_value  = $request->get_param( $image_param );
    $images       = $is_variation
        ? ( is_array( $image_value ) && ! empty( $image_value ) ? array( $image_value ) : array() )
        : $image_value;
    if ( ! is_array( $images ) ) {
        return $response;
    }

    foreach ( $images as $position => &$image ) {
        if ( ! empty( $image['id'] ) || empty( $sources[ $position ] ) ) {
            continue;
        }

        $attachment_id = sew_find_slynk_image_attachment(
            $sources[ $position ],
            isset( $image['src'] ) ? $image['src'] : ''
        );
        if ( $attachment_id ) {
            // Replacing src with the known ID prevents WooCommerce from sideloading a duplicate.
            $image['id'] = $attachment_id;
            unset( $image['src'] );
        }
    }
    unset( $image );

    $request->set_param( $image_param, $is_variation ? ( isset( $images[0] ) ? $images[0] : array() ) : $images );
    if ( ! isset( $GLOBALS['sew_image_sync_request_sources'] ) || ! is_array( $GLOBALS['sew_image_sync_request_sources'] ) ) {
        $GLOBALS['sew_image_sync_request_sources'] = array();
    }
    $GLOBALS['sew_image_sync_request_sources'][ sew_image_sync_request_key( $request ) ] = $sources;

    return $response;
}
add_filter( 'rest_request_before_callbacks', 'sew_prepare_slynk_image_sync_request', 10, 3 );

function sew_record_slynk_image_identity( $product, $request, $creating ) {
    if ( ! sew_is_slynk_image_sync_request( $request ) || ! $product instanceof WC_Product ) {
        return;
    }

    $key     = sew_image_sync_request_key( $request );
    $sources = isset( $GLOBALS['sew_image_sync_request_sources'][ $key ] )
        ? $GLOBALS['sew_image_sync_request_sources'][ $key ]
        : array();
    unset( $GLOBALS['sew_image_sync_request_sources'][ $key ] );

    if ( empty( $sources ) ) {
        return;
    }

    $attachment_ids = array();
    if ( $product->get_image_id() ) {
        $attachment_ids[] = absint( $product->get_image_id() );
    }
    foreach ( $product->get_gallery_image_ids() as $attachment_id ) {
        $attachment_ids[] = absint( $attachment_id );
    }

    foreach ( $sources as $position => $source ) {
        if ( empty( $attachment_ids[ $position ] ) ) {
            continue;
        }

        $attachment_id = $attachment_ids[ $position ];
        if ( ! empty( $source['epos_product_image_id'] ) ) {
            update_post_meta( $attachment_id, '_slynk_eposnow_image_id', absint( $source['epos_product_image_id'] ) );
        }
        $url_hash = isset( $source['source_url_hash'] ) ? sanitize_text_field( $source['source_url_hash'] ) : '';
        if ( preg_match( '/^[a-f0-9]{64}$/', $url_hash ) ) {
            update_post_meta(
                $attachment_id,
                '_slynk_eposnow_image_url_hash',
                $url_hash
            );
        }
        update_post_meta( $attachment_id, '_slynk_image_sync_managed', 1 );
    }
}
add_action( 'woocommerce_rest_insert_product_object', 'sew_record_slynk_image_identity', 10, 3 );
add_action( 'woocommerce_rest_insert_product_variation_object', 'sew_record_slynk_image_identity', 10, 3 );
