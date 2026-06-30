<?php
/**
 * Plugin Name: Zibal for Easy Digital Downloads
 * Author: zibal
 * Description: این افزونه، درگاه پرداخت آنلاین زیبال را فعال میکند
 * Version: 1.3.7
 * Author URI: https://zibal.ir
 * Requires PHP: 7.4
 * Requires Plugins: easy-digital-downloads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EDD_ZIBAL_PLUGIN_NAME', 'Zibal for Easy Digital Downloads' );
define( 'EDD_ZIBAL_PLUGIN_VERSION', '1.3.7' );

$edd_zibal_plugin_dir = plugin_dir_path( __FILE__ );

require_once $edd_zibal_plugin_dir . 'includes/toman-currency.php';
require_once $edd_zibal_plugin_dir . 'gateways/zibal.php';
