<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add Toman currency for EDD
 *
 * @param 				array $currencies Currencies list
 * @return 				array
 */
if ( ! function_exists( 'zibal_add_tomain_currency' ) ) :
function zibal_add_tomain_currency( $currencies ) {
	$currencies['IRT'] = 'تومان';
	return $currencies;
}
endif;
add_filter( 'edd_currencies', 'zibal_add_tomain_currency' );

/**
 * Format decimals
 */
add_filter( 'edd_sanitize_amount_decimals', function( $decimals ) {
	
	$currency = function_exists( 'edd_get_currency' ) ? edd_get_currency() : '';
	
	global $edd_options;
	
	$selected_currency = isset( $edd_options['currency'] ) ? $edd_options['currency'] : '';
	
	if ( 'IRT' === $selected_currency || 'IRT' === $currency || 'RIAL' === $selected_currency || 'RIAL' === $currency ) {
		return 0;
	}

	return $decimals;
} );

add_filter( 'edd_format_amount_decimals', function( $decimals ) {
	
	$currency = function_exists( 'edd_get_currency' ) ? edd_get_currency() : '';
	
	global $edd_options;
	
	$selected_currency = isset( $edd_options['currency'] ) ? $edd_options['currency'] : '';
	
	if ( 'IRT' === $selected_currency || 'IRT' === $currency || 'RIAL' === $selected_currency || 'RIAL' === $currency ) {
		return 0;
	}
	
	return $decimals;
} );

if ( function_exists('per_number') ) {
	add_filter( 'edd_irt_currency_filter_after', 'per_number', 10, 2 );
}

add_filter( 'edd_irt_currency_filter_after', 'toman_postfix_zibal', 10, 2 );
function toman_postfix_zibal( $price, $did ) {
	return str_replace( 'IRT', 'تومان', $price );
}

add_filter( 'edd_rial_currency_filter_after', 'rial_postfix_zibal', 10, 2 );
function rial_postfix_zibal( $price, $did ) {
	return str_replace( 'RIAL', 'ریال', $price );
}
