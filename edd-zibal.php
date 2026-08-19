<?php
/**
 * Plugin Name: Zibal for Easy Digital Downloads
 * Author: zibal
 * Description: این افزونه، درگاه پرداخت آنلاین زیبال را فعال میکند
 * Version: 1.3.8
 * Author URI: https://zibal.ir
 * Requires at least: 6.2
 * Requires PHP: 5.6
 * Requires Plugins: easy-digital-downloads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EDD_ZIBAL_PLUGIN_NAME', 'Zibal for Easy Digital Downloads' );
define( 'EDD_ZIBAL_PLUGIN_VERSION', '1.3.8' );

$edd_zibal_plugin_dir = plugin_dir_path( __FILE__ );

require_once $edd_zibal_plugin_dir . 'includes/toman-currency.php';
require_once $edd_zibal_plugin_dir . 'gateways/zibal.php';
