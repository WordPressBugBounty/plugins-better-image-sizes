<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

/*
	Removes plugin options, internal post meta and generated images.
	Focal points (post meta "focal_point") are kept, they are your data.
	To keep generated images, add this to wp-config.php:
	define( 'BIS_UNINSTALL_KEEP_IMAGES', true );
*/

if( ! function_exists('bis_uninstall_delete_dir') ){
	function bis_uninstall_delete_dir( $dir ){
		if( ! is_dir( $dir ) || is_link( $dir ) ){
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach( $items as $item ){
			if( $item->isDir() && ! $item->isLink() ){
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- files were created directly by PHP
			}else{
				@unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- files were created directly by PHP
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- files were created directly by PHP
	}
}

if( ! function_exists('bis_uninstall_site') ){
	function bis_uninstall_site(){
		foreach( array( 'bis_disabled_upscaling', 'bis_disabled_sizes', 'bis_disable_big_image_size_threshold', 'bis_big_image_size_threshold' ) as $option ){
			delete_option( $option );
		}

		delete_post_meta_by_key( '_bis_face_focal_point' );
		delete_post_meta_by_key( '_bis_sizes' );

		if( defined('BIS_UNINSTALL_KEEP_IMAGES') && BIS_UNINSTALL_KEEP_IMAGES ){
			return;
		}

		$wp_upload_dir = wp_upload_dir( null, false );
		$basedir = realpath( $wp_upload_dir['basedir'] );
		$default_dir = $wp_upload_dir['basedir'] . DIRECTORY_SEPARATOR . 'bis-images';
		$dir = realpath( apply_filters( 'bis_dir_path', $default_dir ) );

		// delete only a folder inside uploads, never uploads itself
		if( $basedir && $dir && $dir !== $basedir && strpos( $dir, $basedir . DIRECTORY_SEPARATOR ) === 0 ){
			bis_uninstall_delete_dir( $dir );
		}
	}
}

if( is_multisite() ){
	foreach( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ){
		switch_to_blog( $site_id );
		bis_uninstall_site();
		restore_current_blog();
	}
}else{
	bis_uninstall_site();
}
