<?php
/*
	Plugin Name: Better image sizes
	Plugin URI: https://wp-speedup.eu
	Description: Better image sizes
	Version: 4.1
	Author: KubiQ
	Author URI: https://kubiq.sk
	Text Domain: better-image-sizes
	Requires at least: 5.5
	Requires PHP: 7.4
	License: GPLv2 or later
*/

defined('ABSPATH') || exit;

define( 'BIS_BASE', plugin_basename( __FILE__ ) );
define( 'BIS_VERSION', '4.1' );

// themes are loaded after plugins, so wait for them, they can define their own mime types in functions.php
add_action( 'after_setup_theme', function(){
	if( ! defined('BIS_ALLOWED_MIME_TYPES') ){
		define( 'BIS_ALLOWED_MIME_TYPES', bis_get_allowed_mime_types() );
	}
}, 999 );

if( ! function_exists('bis_get_allowed_mime_types') ){
	function bis_get_allowed_mime_types(){
		return defined('BIS_ALLOWED_MIME_TYPES') ? (array) BIS_ALLOWED_MIME_TYPES : [ 'image/jpeg', 'image/png', 'image/webp' ];
	}
}

if( ! class_exists('Better_image_sizes') ){
	class Better_image_sizes{
		function __construct(){
			// translations are loaded automatically by WordPress from translate.wordpress.org
			require_once __DIR__ . '/focal-point/index.php';
			require_once __DIR__ . '/resizer/index.php';
		}
	}
	new Better_image_sizes();
}