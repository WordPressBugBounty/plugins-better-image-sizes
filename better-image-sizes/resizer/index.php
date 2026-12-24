<?php

defined('ABSPATH') || exit;

if( ! class_exists('Better_image_sizes_resizer') ){
	class Better_image_sizes_resizer{
		private static $instance = null;
		private $detector = false;

		// shared instance, so hooks are registered only once
		public static function instance(){
			if( self::$instance === null ){
				self::$instance = new self();
			}
			return self::$instance;
		}

		function __construct(){
			add_action( 'admin_menu', array( $this, 'admin_menu_item' ) );
			add_filter( 'media_row_actions', array( $this, 'media_row_action' ), 10, 2 );
			add_filter( 'attachment_fields_to_edit', array( $this, 'attachment_fields_to_edit' ), 10, 2 );
			add_action( 'delete_attachment', array( $this, 'delete_attachment_bis_images' ) );
			add_filter( 'intermediate_image_sizes_advanced', array( $this, 'remove_disabled_image_sizes' ) );
			add_filter( 'bis_get_attachment_image_attributes', array( $this, 'retina_attribute' ), 10, 4 );

			add_filter( 'big_image_size_threshold', array( $this, 'big_image_size_threshold' ), 99 );
		}

		// disable or override big image size threshold
		function big_image_size_threshold( $threshold ){
			if( intval( get_option( 'bis_disable_big_image_size_threshold', 0 ) ) === 1 ){
				return false;
			}
			$custom_threshold = intval( get_option( 'bis_big_image_size_threshold', 0 ) );
			if( $custom_threshold > 0 ){
				return $custom_threshold;
			}
			return $threshold;
		}

		// threshold that would be used without this plugin's settings (WordPress default or other filters)
		function get_default_big_image_size_threshold(){
			remove_filter( 'big_image_size_threshold', array( $this, 'big_image_size_threshold' ), 99 );
			$threshold = apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 );
			add_filter( 'big_image_size_threshold', array( $this, 'big_image_size_threshold' ), 99 );
			return intval( $threshold );
		}

		// don't store the result, filter can be added later in the theme and folder is different for every site in multisite
		function get_bis_dir( $path = '' ){
			$wp_upload_dir = wp_upload_dir();
			$bis_dir = apply_filters( 'bis_dir_path', $wp_upload_dir['basedir'] . DIRECTORY_SEPARATOR . 'bis-images' );
			return $bis_dir . ( $path !== '' ? DIRECTORY_SEPARATOR . $path : '' );
		}

		function check_bis_dir(){
			$bis_dir = $this->get_bis_dir();
			if( ! is_dir( $bis_dir ) ){
				wp_mkdir_p( $bis_dir );
			}
		}

		function bis_dir_writable(){
			$bis_dir = $this->get_bis_dir();
			return is_dir( $bis_dir ) && wp_is_writable( $bis_dir );
		}

		function current_user_can_delete_images(){
			return current_user_can('manage_options') || current_user_can('regenerate_images');
		}

		// WP_Filesystem is not loaded everywhere (REST API, cron...) and it can require FTP credentials,
		// but these files were created directly by PHP, so they can be deleted the same way
		function delete_dir( $dir ){
			if( ! is_dir( $dir ) || is_link( $dir ) ){
				return false;
			}
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach( $items as $item ){
				if( $item->isDir() && ! $item->isLink() ){
					@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- files were created directly by PHP
				}else{
					wp_delete_file( $item->getPathname() );
				}
			}
			return @rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- files were created directly by PHP
		}

		// generated image dimensions, stored as [ file name => [ width, height ] ]
		function get_cached_size( $attachment_id, $file ){
			$sizes = get_post_meta( $attachment_id, '_bis_sizes', true );
			$name = basename( $file );
			if( is_array( $sizes ) && isset( $sizes[ $name ][0], $sizes[ $name ][1] ) ){
				return array( intval( $sizes[ $name ][0] ), intval( $sizes[ $name ][1] ) );
			}
			return false;
		}

		function set_cached_size( $attachment_id, $file, $width, $height ){
			$sizes = get_post_meta( $attachment_id, '_bis_sizes', true );
			if( ! is_array( $sizes ) ){
				$sizes = array();
			}
			$sizes[ basename( $file ) ] = array( intval( $width ), intval( $height ) );
			update_post_meta( $attachment_id, '_bis_sizes', $sizes );
		}

		function delete_all_bis_images(){
			$bis_dir = $this->get_bis_dir();
			$wp_upload_dir = wp_upload_dir();
			// custom folder can be anything, but never delete the whole uploads folder
			if( strpos( trailingslashit( wp_normalize_path( $wp_upload_dir['basedir'] ) ), trailingslashit( wp_normalize_path( $bis_dir ) ) ) === 0 ){
				return false;
			}
			delete_post_meta_by_key( '_bis_face_focal_point' );
			delete_post_meta_by_key( '_bis_sizes' );
			$deleted = ! is_dir( $bis_dir ) || $this->delete_dir( $bis_dir );
			$this->check_bis_dir();
			return $deleted;
		}

		function delete_attachment_bis_images( $attachment_id = 0 ){
			$attachment_id = intval( $attachment_id );
			if( $attachment_id < 1 ) return false;
			delete_post_meta( $attachment_id, '_bis_face_focal_point' );
			delete_post_meta( $attachment_id, '_bis_sizes' );
			return $this->delete_dir( $this->get_bis_dir( $attachment_id ) );
		}

		function admin_menu_item(){
			add_management_page(
				__( 'Better image sizes', 'better-image-sizes' ),
				__( 'Better image sizes', 'better-image-sizes' ),
				current_user_can('manage_options') ? 'manage_options' : 'regenerate_images',
				BIS_BASE,
				array( $this, 'options_page' )
			);

			add_filter( 'plugin_action_links_' . BIS_BASE, function( $links, $file ){
				array_unshift( $links, '<a href="tools.php?page=' . BIS_BASE . '">' . esc_html__( 'Settings', 'better-image-sizes' ) . '</a>' );
				return $links;
			}, 10, 2 );
		}

		function get_all_image_sizes(){
			global $_wp_additional_image_sizes;
			$sizes = array();
			foreach( get_intermediate_image_sizes() as $_size ){
				if( in_array( $_size, array( 'thumbnail', 'medium', 'medium_large', 'large' ) ) ){
					$sizes[ $_size ]['w'] = get_option( "{$_size}_size_w" );
					$sizes[ $_size ]['h'] = get_option( "{$_size}_size_h" );
				}elseif( isset( $_wp_additional_image_sizes[ $_size ] ) ){
					$sizes[ $_size ] = array(
						'w' => $_wp_additional_image_sizes[ $_size ]['width'],
						'h' => $_wp_additional_image_sizes[ $_size ]['height'],
					);
				}
			}
			return $sizes;
		}

		function options_page(){
			if( isset( $_POST['bis_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['bis_nonce'] ), 'delete_all_bis_images' ) ){
				if( $this->current_user_can_delete_images() ){
					if( $this->delete_all_bis_images() ){
						echo '<div class="updated"><p>' . esc_html__( 'All cached images have been deleted.', 'better-image-sizes' ) . '</p></div>';
					}else{
						echo '<div class="error"><p>' . esc_html__( 'Some cached images could not be deleted, please check permissions of the images directory.', 'better-image-sizes' ) . '</p></div>';
					}
				}
			}elseif( isset( $_POST['bis_disabled_upscaling_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['bis_disabled_upscaling_nonce'] ), 'disabled_upscaling' ) ){
				if( current_user_can('manage_options') ){
					update_option( 'bis_disabled_upscaling', empty( $_POST['bis_disabled_upscaling'] ) ? 0 : 1 );
					echo '<div class="updated"><p>' . esc_html__( 'Disable upscaling updated.', 'better-image-sizes' ) . '</p></div>';
				}
			}elseif( isset( $_POST['bis_disabled_sizes_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['bis_disabled_sizes_nonce'] ), 'disabled_sizes' ) ){
				if( current_user_can('manage_options') ){
					$sizes = $this->get_all_image_sizes();
					$bis_disabled_sizes = array();
					$posted_sizes = isset( $_POST['bis_disabled_sizes'] ) && is_array( $_POST['bis_disabled_sizes'] ) ? array_map( 'intval', wp_unslash( $_POST['bis_disabled_sizes'] ) ) : array();
					foreach( $posted_sizes as $key => $value ){
						if( isset( $sizes[ $key ] ) ){
							$bis_disabled_sizes[ $key ] = intval( $value );
						}
					}
					update_option( 'bis_disabled_sizes', $bis_disabled_sizes );
					echo '<div class="updated"><p>' . esc_html__( 'Disable autogenerated sizes updated.', 'better-image-sizes' ) . '</p></div>';
				}
			}elseif( isset( $_POST['bis_disable_threshold_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['bis_disable_threshold_nonce'] ), 'disable_threshold' ) ){
				if( current_user_can('manage_options') ){
					$disable_threshold = 0;
					if( isset( $_POST['bis_disable_big_image_size_threshold'] ) ){
						$disable_threshold = intval( $_POST['bis_disable_big_image_size_threshold'] );
					}
					update_option( 'bis_disable_big_image_size_threshold', $disable_threshold ? 1 : 0 );

					// keep the saved override when the field is hidden (disabled), empty or default value means no override
					if( ! $disable_threshold && isset( $_POST['bis_big_image_size_threshold'] ) ){
						$custom_threshold = absint( $_POST['bis_big_image_size_threshold'] );
						if( $custom_threshold === $this->get_default_big_image_size_threshold() ){
							$custom_threshold = 0;
						}
						update_option( 'bis_big_image_size_threshold', $custom_threshold );
					}
					echo '<div class="updated"><p>' . esc_html__( 'Big image threshold updated.', 'better-image-sizes' ) . '</p></div>';
				}
			}elseif( isset( $_GET['delete-bis-image'], $_GET['ids'], $_GET['bis_nonce'] ) && wp_verify_nonce( sanitize_key( $_GET['bis_nonce'] ), 'delete_bis_image' ) ){
				if( $this->current_user_can_delete_images() ){
					$ids = array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ) ) ) ) );
					if( ! empty( $ids ) ){
						foreach( $ids as $id ){
							$this->delete_attachment_bis_images( $id );
						}
						echo '<div class="updated"><p>' . esc_html__( 'All cached images for this media file have been deleted.', 'better-image-sizes' ) . '</p></div>';
					}
				}
			}

			if( current_user_can('manage_options') ){
				$this->check_bis_dir(); ?>
				<div class="wrap">
					<h2>Better image sizes</h2>

					<div class="card">
						<h3><?php esc_html_e( 'Images directory', 'better-image-sizes' ); ?></h3>
						<p><code><?php echo esc_html( $this->get_bis_dir() ) ?></code></p>
						<?php if( $this->bis_dir_writable() ): ?>
							<p style="color:#7AD03A"><?php esc_html_e( 'Writeable', 'better-image-sizes' ) ?></p>
						<?php else: ?>
							<p style="color:#A00"><?php esc_html_e( 'Not Writeable - please make sure this folder exists and is writeable!', 'better-image-sizes' ) ?></p>
						<?php endif ?>
					</div>

					<div class="card">
						<h3><?php esc_html_e( 'Disable upscaling images', 'better-image-sizes' ) ?></h3>
						<form method="post" action=""><?php
							wp_nonce_field( 'disabled_upscaling', 'bis_disabled_upscaling_nonce' );
							$bis_disabled_upscaling = get_option( 'bis_disabled_upscaling', 1 ); ?>
							<input type="hidden" name="bis_disabled_upscaling" value="0">
							<label>
								<input type="checkbox" name="bis_disabled_upscaling" value="1" <?php checked( $bis_disabled_upscaling, 1 ) ?>>
								<?php esc_html_e( 'return the full original image if it is smaller than the requested size', 'better-image-sizes' ) ?>
							</label><br>
							<br><input class="button button-primary" value="<?php esc_attr_e( 'Save', 'better-image-sizes' ) ?>" type="submit">
						</form>
					</div>

					<div class="card">
						<h3><?php esc_html_e( 'Disable autogenerated sizes', 'better-image-sizes' ) ?></h3>
						<p class="notice notice-info notice-large">
							<?php esc_html_e( 'You should not disable thumbnail size', 'better-image-sizes' ); ?>
						</p>
						<form method="post" action=""><?php
							wp_nonce_field( 'disabled_sizes', 'bis_disabled_sizes_nonce' );
							$bis_disabled_sizes = (array) get_option( 'bis_disabled_sizes', array() );
							$sizes = $this->get_all_image_sizes();
							foreach( $sizes as $size => $data ){
								if( ! isset( $bis_disabled_sizes[ $size ] ) ){
									$bis_disabled_sizes[ $size ] = 0;
								} ?>
								<label>
									<input type="checkbox" name="bis_disabled_sizes[<?php echo esc_attr( $size ) ?>]" value="1" <?php checked( $bis_disabled_sizes[ $size ], 1 ) ?>>
									<?php echo esc_html( $size ) ?> <small>(<?php echo esc_html( $data['w'] . 'x' . $data['h'] ) ?>)</small>
								</label><br><?php
							} ?>
							<br><input class="button button-primary" value="<?php esc_attr_e( 'Save', 'better-image-sizes' ) ?>" type="submit">
						</form>
					</div>

					<div class="card"><?php
						$threshold_disabled = intval( get_option( 'bis_disable_big_image_size_threshold', 0 ) ) === 1;
						$default_threshold = $this->get_default_big_image_size_threshold();
						$custom_threshold = intval( get_option( 'bis_big_image_size_threshold', 0 ) ); ?>
						<h3><?php esc_html_e( 'Big image size threshold', 'better-image-sizes' ) ?></h3>
						<p><?php esc_html_e( 'WordPress will automatically scale down your uploaded images, if the original image width or height is above this threshold (2560px by default)', 'better-image-sizes' ) ?></p>
						<form method="post" action="">
							<?php wp_nonce_field( 'disable_threshold', 'bis_disable_threshold_nonce' ) ?>
							<label>
								<input type="checkbox" name="bis_disable_big_image_size_threshold" value="1" id="bis-disable-big-image-size-threshold" <?php checked( $threshold_disabled ) ?>>
								<?php esc_html_e( 'disable auto-scaling of big images', 'better-image-sizes' ) ?>
							</label><br><br>
							<div id="bis-big-image-size-threshold-wrap"<?php echo $threshold_disabled ? ' style="display:none"' : '' ?>>
								<label for="bis-big-image-size-threshold"><?php esc_html_e( 'Threshold', 'better-image-sizes' ) ?></label><br>
								<input type="number" min="1" step="1" class="small-text" name="bis_big_image_size_threshold" id="bis-big-image-size-threshold" value="<?php echo esc_attr( $custom_threshold > 0 ? $custom_threshold : ( $default_threshold > 0 ? $default_threshold : '' ) ) ?>"<?php echo $default_threshold > 0 ? ' placeholder="' . esc_attr( $default_threshold ) . '"' : '' ?>> px
								<p class="description"><?php
									if( $default_threshold > 0 ){
										/* translators: %d: default threshold in pixels */
										printf( esc_html__( 'Leave empty to use the default value (%dpx)', 'better-image-sizes' ), intval( $default_threshold ) );
									}else{
										esc_html_e( 'Leave empty to use the default value', 'better-image-sizes' );
									} ?></p>
								<br>
							</div>
							<input class="button button-primary" value="<?php esc_attr_e( 'Save', 'better-image-sizes' ) ?>" type="submit">
						</form>
						<script>
						document.getElementById('bis-disable-big-image-size-threshold').addEventListener( 'change', function(){
							document.getElementById('bis-big-image-size-threshold-wrap').style.display = this.checked ? 'none' : '';
						});
						</script>
					</div>

					<div class="card">
						<h3><?php esc_html_e( 'Delete cached images', 'better-image-sizes' ) ?></h3>
						<p><?php esc_html_e( 'Delete all generated image sizes for all images', 'better-image-sizes' ) ?></p>
						<p><small><?php esc_html_e( '* they will be regenerated instantly when you visit your website', 'better-image-sizes' ) ?></small></p>
						<br>
						<form method="post" action="">
							<?php wp_nonce_field( 'delete_all_bis_images', 'bis_nonce' ) ?>
							<input class="button button-primary" value="<?php esc_attr_e( 'Delete all', 'better-image-sizes' ) ?>" type="submit">
						</form>
					</div>
				</div><?php
			}
		}

		function remove_disabled_image_sizes( $sizes ){
			$bis_disabled_sizes = (array) get_option( 'bis_disabled_sizes', array() );
			foreach( $bis_disabled_sizes as $key => $value ){
				if( intval( $value ) ){
					unset( $sizes[ $key ] );
				}
			}
			return $sizes;
		}

		function media_row_action( $actions, $post ){
			if( $this->current_user_can_delete_images() && in_array( $post->post_mime_type, bis_get_allowed_mime_types() ) ){
				$url = wp_nonce_url( admin_url( 'tools.php?page=' . BIS_BASE . '&delete-bis-image&ids=' . $post->ID ), 'delete_bis_image', 'bis_nonce' );
				$actions['bis-image-delete'] = '<a href="' . esc_url( $url ) . '" title="' . esc_attr( __( 'Delete all cached image sizes for this image', 'better-image-sizes' ) ) . '">' . esc_html__( 'Regenerate BIS images', 'better-image-sizes' ) . '</a>';
			}
			return $actions;
		}

		function attachment_fields_to_edit( $form_fields, $post ){
			if( $this->current_user_can_delete_images() && in_array( get_post_mime_type( $post->ID ), bis_get_allowed_mime_types() ) ){
				$url = wp_nonce_url( admin_url( 'tools.php?page=' . BIS_BASE . '&delete-bis-image&ids=' . $post->ID ), 'delete_bis_image', 'bis_nonce' );
				$form_fields['regenerate_bis_images'] = array(
					'value' => 1,
					'label' => __( 'Better image sizes', 'better-image-sizes' ),
					'input' => 'html',
					'html' => '<a class="button button-small" href="' . esc_url( $url ) . '" title="' . esc_attr( __( 'Delete all cached image sizes for this image', 'better-image-sizes' ) ) . '">' . esc_html__( 'Regenerate', 'better-image-sizes' ) . '</a>'
				);
			}
			return $form_fields;
		}

		// extension the image editor will really save, respecting 'image_editor_output_format' (e.g. JPEG -> WebP)
		function get_output_extension( $file, $mime_type ){
			$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
			if( function_exists('wp_get_image_editor_output_format') ){
				$output_formats = wp_get_image_editor_output_format( $file, $mime_type );
			}else{
				$output_formats = apply_filters( 'image_editor_output_format', array(), $file, $mime_type );
			}
			if( isset( $output_formats[ $mime_type ] ) && function_exists('wp_get_default_extension_for_mime_type') ){
				$output_extension = wp_get_default_extension_for_mime_type( $output_formats[ $mime_type ] );
				if( $output_extension ){
					$extension = $output_extension;
				}
			}
			return $extension;
		}

		function get_bis_file_name( $file_name, $width, $height, $crop, $extension = '' ){
			$file_name_only = pathinfo( $file_name, PATHINFO_FILENAME );
			$file_extension = $extension ? $extension : strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
			$crop_extension = '';
			if( $crop === true || $crop === 1 ){
				$crop_extension = '-c';
			}elseif( $crop === 'face' ){
				$crop_extension = '-fd';
			}elseif( is_array( $crop ) ){
				if( is_numeric( $crop[0] ) ){
					$crop_extension = '-f' . round( floatval( $crop[0] ) * 100 ) . '_' . round( floatval( $crop[1] ) * 100 );
				}else{
					$crop_extension = '-' . implode( '', array_map( function( $position ){
						return $position[0];
					}, $crop ) );
				}
			}
			return $file_name_only . '-' . intval( $width ) . 'x' . intval( $height ) . $crop_extension . '.' . $file_extension;
		}

		function get_bis_path( $absolute_path = '' ){
			$wp_upload_dir = wp_upload_dir();
			$path = $wp_upload_dir['baseurl'] . str_replace( $wp_upload_dir['basedir'], '', $absolute_path );
			return str_replace( DIRECTORY_SEPARATOR, '/', $path );
		}

		// detect face once per attachment and cache the result in post meta
		function get_face_focal_point( $attachment_id ){
			$cached = get_post_meta( $attachment_id, '_bis_face_focal_point', true );
			if( $cached === 'none' ){
				return false;
			}
			if( $cached !== '' ){
				return sanitize_focal_point( $cached );
			}

			// face detector needs GD
			if( ! function_exists('imagecreatetruecolor') ){
				return false;
			}

			$focal_point = false;
			$detected = false;
			$temp_files = array();
			try{
				$source = $this->get_face_detection_source( $attachment_id, $temp_files );
				if( $source ){
					require_once __DIR__ . '/face-detector.php';
					if( $this->detector === false ){
						$this->detector = new Better_image_sizes_face_detector();
					}
					$focal_point = $this->detector->faceDetect( $source );
					$detected = true;
				}
			}catch( \Throwable $e ){
				$focal_point = false;
			}

			foreach( $temp_files as $temp_file ){
				if( $temp_file && file_exists( $temp_file ) ){
					wp_delete_file( $temp_file );
				}
			}

			// don't remember result when detection failed because of some error
			if( $detected ) update_post_meta( $attachment_id, '_bis_face_focal_point', $focal_point ? implode( ';', sanitize_focal_point( $focal_point ) ) : 'none' );

			return $focal_point;
		}

		// small version of the image for face detection, so we don't load a huge original into GD
		function get_face_detection_source( $attachment_id, &$temp_files ){
			$wp_upload_dir = wp_upload_dir();
			foreach( array( 'medium_large', 'large', 'medium' ) as $size_name ){
				$intermediate = image_get_intermediate_size( $attachment_id, $size_name );
				if( ! empty( $intermediate['path'] ) && intval( $intermediate['width'] ) >= 320 ){
					$path = $wp_upload_dir['basedir'] . DIRECTORY_SEPARATOR . $intermediate['path'];
					if( file_exists( $path ) ){
						return $path;
					}
				}
			}

			// no usable intermediate size, create a temporary one
			$attached_file = get_attached_file( $attachment_id );
			$image_editor = wp_get_image_editor( $attached_file );
			if( is_wp_error( $image_editor ) ){
				return false;
			}
			$original_sizes = $image_editor->get_size();
			if( $original_sizes['width'] > 800 || $original_sizes['height'] > 800 ){
				$image_editor->resize( 800, 800, false );
			}
			// it's not loaded on the frontend
			if( ! function_exists('wp_tempnam') ){
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$temp_file = wp_tempnam( 'bis-face' );
			$temp_files[] = $temp_file;
			$saved = $image_editor->save( $temp_file . '.jpg', 'image/jpeg' );
			if( is_wp_error( $saved ) || empty( $saved['path'] ) ){
				return false;
			}
			$temp_files[] = $saved['path'];
			return $saved['path'];
		}

		function get_attachment_image_src( $attachment_id = 0, $size = '', $crop = null ){
			if( $attachment_id < 1 || empty( $size ) ){
				return array();
			}

			if( $size == 'full' || ! in_array( get_post_mime_type( $attachment_id ), bis_get_allowed_mime_types() ) ){
				$default_attachment = wp_get_attachment_image_src( $attachment_id, 'full' );
				if( is_array( $default_attachment ) ){
					return array_combine( array( 'src', 'width', 'height', 'resized' ), $default_attachment );
				}
				return array();
			}

			$image = wp_get_attachment_metadata( $attachment_id );
			if( $image ){
				switch( gettype( $size ) ){
					case 'array':
						$width = $size[0];
						$height = $size[1];
						break;
					default:
						return array();
				}

				// fix for images with 0 width or height - do not crop them
				if( intval( $width ) === 0 || intval( $height ) === 0 ){
					$crop = false;
				}

				// maybe load default focal point
				if( $crop === true || $crop === 1 ){
					$crop = sanitize_focal_point( get_post_meta( $attachment_id, 'focal_point', true ) );
				}

				$attached_file = get_attached_file( $attachment_id );
				$output_extension = $this->get_output_extension( $attached_file, get_post_mime_type( $attachment_id ) );
				$bis_dir = $this->get_bis_dir( $attachment_id );
				$bis_file_path = $bis_dir . DIRECTORY_SEPARATOR . $this->get_bis_file_name( basename( $image['file'] ), $width, $height, $crop, $output_extension );

				if( file_exists( $bis_file_path ) ){
					// dimensions are cached in attachment meta, so we don't need to read the file
					$image_size = $this->get_cached_size( $attachment_id, $bis_file_path );
					if( ! $image_size ){
						$image_size = getimagesize( $bis_file_path );
						if( empty( $image_size ) ){
							return array();
						}
						$this->set_cached_size( $attachment_id, $bis_file_path, $image_size[0], $image_size[1] );
					}
					return array(
						'src' => $this->get_bis_path( $bis_file_path ),
						'width' => intval( $image_size[0] ),
						'height' => intval( $image_size[1] ),
					);
				}

				// don't waste time with creating image that can't be saved
				$this->check_bis_dir();
				if( ! $this->bis_dir_writable() ){
					return array();
				}

				$image_editor = wp_get_image_editor( $attached_file );
				if( ! is_wp_error( $image_editor ) ){
					// maybe do face detection crop
					if( $crop === 'face' ){
						$focal_point = $this->get_face_focal_point( $attachment_id );
						if( $focal_point ){
							$crop = sanitize_focal_point( $focal_point );
						}else{
							$crop = sanitize_focal_point( get_post_meta( $attachment_id, 'focal_point', true ) );
						}
					}

					// create new image
					if( is_array( $crop ) && is_numeric( $crop[0] ) ){
						// get original image size
						$original_sizes = $image_editor->get_size();

						// sanitize and distribute parameters
						$dst_w = intval( $size[0] );
						$dst_h = intval( $size[1] );
						$focal_x = floatval( $crop[0] );
						$focal_y = floatval( $crop[1] );

						// maybe replace empty sizes
						if( ! $dst_w ) $dst_w = $original_sizes['width'];
						if( ! $dst_h ) $dst_h = $original_sizes['height'];

						// maybe disable upscaling
						if( intval( get_option( 'bis_disabled_upscaling', 1 ) ) ){
							if( $dst_w > $original_sizes['width'] || $dst_h > $original_sizes['height'] ){
								$dst_w = $original_sizes['width'];
								$dst_h = $original_sizes['height'];
							}
						}

						// calculate cropped image size
						$src_w = $original_sizes['width'];
						$src_h = $original_sizes['height'];

						if( $original_sizes['width'] / $original_sizes['height'] > $dst_w / $dst_h ){
							$src_w = round( $original_sizes['height'] * ( $dst_w / $dst_h ) );
						}else{
							$src_h = round( $original_sizes['width'] * ( $dst_h / $dst_w ) );
						}

						// calculate focal top left position
						$src_x = $original_sizes['width'] * $focal_x - $src_w * $focal_x;
						if( $src_x + $src_w > $original_sizes['width'] ){
							$src_x += $original_sizes['width'] - $src_w - $src_x;
						}
						if( $src_x < 0 ){
							$src_x = 0;
						}
						$src_x = round( $src_x );

						$src_y = $original_sizes['height'] * $focal_y - $src_h * $focal_y;
						if( $src_y + $src_h > $original_sizes['height'] ){
							$src_y += $original_sizes['height'] - $src_h - $src_y;
						}
						if( $src_y < 0 ){
							$src_y = 0;
						}
						$src_y = round( $src_y );

						// crop and resize
						$image_editor->crop( $src_x, $src_y, $src_w, $src_h, $dst_w, $dst_h );
					}else{
						$image_editor->resize( $width, $height, $crop );
					}
					$saved = $image_editor->save( $bis_file_path );
					if( is_wp_error( $saved ) || empty( $saved['path'] ) ){
						return array();
					}
					$bis_file_path = $saved['path'];
					$this->set_cached_size( $attachment_id, $bis_file_path, $saved['width'], $saved['height'] );

					// Trigger action
					do_action( 'bis_image_created', $attachment_id, $bis_file_path );

					// Image created, return its data
					return array(
						'src' => $this->get_bis_path( $bis_file_path ),
						'width' => intval( $saved['width'] ),
						'height' => intval( $saved['height'] ),
					);
				}
			}

			// Something went wrong
			return array();
		}

		function get_attachment_image( $attachment_id = 0, $size = '', $crop = null, $attr = array() ){
			if( $attachment_id < 1 || empty( $size ) ){
				return '';
			}

			if( $size == 'full' || ! in_array( get_post_mime_type( $attachment_id ), bis_get_allowed_mime_types() ) ){
				if( isset( $attr['retina'] ) ){
					unset( $attr['retina'] );
				}
				return wp_get_attachment_image( $attachment_id, $size, false, $attr );
			}

			$html = '';
			$image = $this->get_attachment_image_src( $attachment_id, $size, $crop );
			if( $image ){
				$hwstring = image_hwstring( $image['width'], $image['height'] );
				$size_class = $size;
				if( is_array( $size_class ) ){
					$size_class = join( 'x', $size );
				}
				$attachment = get_post( $attachment_id );
				// same as WordPress core: only the alt text field, empty alt is better than a file name or caption
				$default_attr = array(
					'src' => $image['src'],
					'class' => 'attachment-' . $size_class,
					'alt' => wp_strip_all_tags( get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ),
				);

				if( function_exists('wp_get_loading_optimization_attributes') ){
					// WP 6.3+ decides loading, fetchpriority and decoding (e.g. no lazy loading for the LCP image)
					$attr = wp_parse_args( $attr, $default_attr );
					$context = apply_filters( 'wp_get_attachment_image_context', 'wp_get_attachment_image' );
					$loading_attr = $attr;
					$loading_attr['width'] = $image['width'];
					$loading_attr['height'] = $image['height'];
					$attr = array_merge( $attr, wp_get_loading_optimization_attributes( 'img', $loading_attr, $context ) );
				}else{
					if( wp_lazy_loading_enabled( 'img', 'wp_get_attachment_image' ) ){
						$default_attr['loading'] = 'lazy';
					}
					$attr = wp_parse_args( $attr, $default_attr );
				}

				// passing false or empty value removes the attribute
				foreach( array( 'loading', 'fetchpriority', 'decoding' ) as $optimization_attr ){
					if( array_key_exists( $optimization_attr, $attr ) && ! $attr[ $optimization_attr ] ){
						unset( $attr[ $optimization_attr ] );
					}
				}

				$attr = apply_filters( 'bis_get_attachment_image_attributes', $attr, $attachment, $size, $crop );

				$attr = array_map( 'esc_attr', $attr );
				$html = rtrim( "<img $hwstring" );
				foreach( $attr as $name => $value ){
					$html .= " $name=" . '"' . $value . '"';
				}
				$html .= ' />';
			}

			return apply_filters( 'bis_get_attachment_image', $html, $attachment_id, $size, $attr );
		}

		function get_attachment_picture( $attachment_id = 0, $sizes = array(), $attr = array() ){
			if( $attachment_id < 1 || ! is_array( $sizes ) || count( $sizes ) === 0 ){
				return '';
			}
			ksort( $sizes );
			$last_breakpoint = 0;
			$html = '<picture>';
			foreach( $sizes as $breakpoint => $data ){
				if( intval( $breakpoint ) && count( $data ) >= 2 ){
					$maybe_alternative_attachment_id = isset( $data[3] ) && $data[3] ? $data[3] : $attachment_id;
					$img = bis_get_attachment_image_src( $maybe_alternative_attachment_id, array( $data[0], $data[1] ), isset( $data[2] ) ? $data[2] : false );
					if( $img ){
						if( isset( $attr['retina'] ) && $attr['retina'] ){
							$retina = bis_get_attachment_image_src( $maybe_alternative_attachment_id, array( $data[0] * 2, $data[1] * 2 ), isset( $data[2] ) ? $data[2] : false );
							$srcset = $img['src'] . ' 1x' . ( $retina ? ', ' . $retina['src'] . ' 2x' : '' );
						}else{
							$srcset = $img['src'];
						}
						$html .= '<source media="(max-width:' . intval( $breakpoint ) . 'px)" srcset="' . esc_attr( $srcset ) . '">';
						$last_breakpoint = intval( $breakpoint );
					}
				}
			}
			$html .= '<source media="(min-width:' . ( $last_breakpoint + 1 ) . 'px)" srcset="' . esc_attr( wp_get_attachment_url( $attachment_id ) ) . '">';
			if( isset( $attr['retina'] ) ){
				unset( $attr['retina'] );
			}
			if( isset( $sizes[0] ) && count( $sizes[0] ) >= 2 ){
				$maybe_alternative_attachment_id = isset( $sizes[0][3] ) && $sizes[0][3] ? $sizes[0][3] : $attachment_id;
				$html .= bis_get_attachment_image( $maybe_alternative_attachment_id, [ $sizes[0][0], $sizes[0][1] ], isset( $sizes[0][2] ) ? $sizes[0][2] : false, $attr );
			}else{
				$html .= wp_get_attachment_image( $attachment_id, 'full', false, $attr );
			}
			$html .= '</picture>';
			return apply_filters( 'bis_get_attachment_picture', $html, $attachment_id, $sizes, $attr );
		}

		function retina_attribute( $attr, $attachment, $size, $crop ){
			if( isset( $attr['retina'] ) ){
				$is_retina = $attr['retina'];
				unset( $attr['retina'] );
				$imgx2 = $is_retina ? bis_get_attachment_image_src( $attachment->ID, array( $size[0] * 2, $size[1] * 2 ), $crop ) : false;
				if( $imgx2 ){
					$attr['srcset'] = $attr['src'] . ' 1x, ' . $imgx2['src'] . ' 2x';
				}
			}
			return $attr;
		}
	}

	Better_image_sizes_resizer::instance();
}

if( ! function_exists('bis_get_attachment_image_src') ){
	function bis_get_attachment_image_src( $attachment_id = 0, $size = '', $crop = null ){
		return Better_image_sizes_resizer::instance()->get_attachment_image_src( $attachment_id, $size, $crop );
	}
}

if( ! function_exists('bis_get_attachment_image') ){
	function bis_get_attachment_image( $attachment_id = 0, $size = '', $crop = null, $attr = array() ){
		return Better_image_sizes_resizer::instance()->get_attachment_image( $attachment_id, $size, $crop, $attr );
	}
}

if( ! function_exists('bis_get_attachment_picture') ){
	function bis_get_attachment_picture( $attachment_id = 0, $sizes = array(), $attr = array() ){
		return Better_image_sizes_resizer::instance()->get_attachment_picture( $attachment_id, $sizes, $attr );
	}
}

// fallback for fly_ functions

if( ! function_exists('fly_get_attachment_image_src') ){
	function fly_get_attachment_image_src( $attachment_id = 0, $size = '', $crop = null ){
		return bis_get_attachment_image_src( $attachment_id, $size, $crop );
	}
}

if( ! function_exists('fly_get_attachment_image') ){
	function fly_get_attachment_image( $attachment_id = 0, $size = '', $crop = null, $attr = array() ){
		return bis_get_attachment_image( $attachment_id, $size, $crop, $attr );
	}
}