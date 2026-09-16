<?php
/**
 * Content Revalidation Tracker
 *
 * Content Revalidation Tracker builds post after creation or edition.
 *
 * @package content_revalidation_tracker
 * @author Dropndot Solutions
 * @since 1.0.0
 * @license GPL-2.0+
 */

/**
 * Plugin Name: Content Revalidation Tracker
 * Plugin URI: https://wordpress.org/plugins/content-revalidation-tracker/
 * Description: Content Revalidation Tracker builds post after creation or edition
 * Author: Dropndot Solutions
 * Version: 2.0.1
 * Author URI: https://dropndot.com/
 * Text Domain: content-revalidation-tracker
 * License: GPL-2.0+
 * Requires at least: 6.3
 * Requires PHP: 7.4
 */

/*
This program is free software: you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation, either version 2 of the License, or
any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with This program. If not, see https://www.gnu.org/licenses/gpl-3.0.html.
*/

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ========== CONSTANTS ==========

define( 'CRT_VERSION', '2.0.1' );
define( 'CRT_PLUGIN_FILE', __FILE__ );

// ========== HELPER FUNCTIONS ==========

/**
 * Gets allowed post types for revalidation.
 * By default, includes all public post types except attachments.
 *
 * @return array Array of allowed post type slugs.
 */
function content_revalidation_tracker_get_allowed_post_types() {
	// Get all public post types.
	$public_post_types = get_post_types(
		array(
			'public' => true,
		)
	);

	// Remove attachment and revision post types.
	unset( $public_post_types['attachment'] );
	unset( $public_post_types['revision'] );
	unset( $public_post_types['nav_menu_item'] );

	// Convert to array values (remove keys).
	$public_post_types = array_values( $public_post_types );

	// Apply filter to allow customization.
	return apply_filters( 'content_revalidation_tracker_allowed_post_types', $public_post_types );
}

/**
 * Gets the custom post type prefix mapping.
 *
 * @return array Associative array of post_type => prefix
 */
function content_revalidation_tracker_get_post_type_prefixes() {
	$prefixes = get_option( 'content_revalidation_tracker_post_type_prefixes', array() );

	// Apply filter to allow code-based customization.
	return apply_filters( 'content_revalidation_tracker_post_type_prefixes', $prefixes );
}

/**
 * Gets the custom taxonomy prefix mapping.
 *
 * @return array Associative array of taxonomy => prefix
 */
function content_revalidation_tracker_get_taxonomy_prefixes() {
	$prefixes = get_option( 'content_revalidation_tracker_taxonomy_prefixes', array() );

	// Apply filter to allow code-based customization.
	return apply_filters( 'content_revalidation_tracker_taxonomy_prefixes', $prefixes );
}

/**
 * Gets allowed taxonomies for revalidation.
 * By default, includes category and post_tag.
 *
 * @return array Array of allowed taxonomy slugs.
 */
function content_revalidation_tracker_get_allowed_taxonomies() {
	// Get all public taxonomies.
	$public_taxonomies = get_taxonomies(
		array(
			'public' => true,
		)
	);

	// Remove unwanted taxonomies.
	unset( $public_taxonomies['post_format'] );
	unset( $public_taxonomies['nav_menu'] );

	// Convert to array values.
	$public_taxonomies = array_values( $public_taxonomies );

	// Apply filter to allow customization.
	return apply_filters( 'content_revalidation_tracker_allowed_taxonomies', $public_taxonomies );
}

// ========== REVALIDATION FUNCTION ==========

/**
 * Triggers revalidation for a given content type and ID.
 *
 * @param string $type Content type ('post', 'user', or 'term').
 * @param int    $id   Content ID.
 * @param string $taxonomy Optional. Taxonomy name if type is 'term'.
 * @return bool True if request was sent, false otherwise.
 */
function content_revalidation_tracker_trigger_revalidation( $type, $id, $taxonomy = '' ) {
	$secret_key = get_option( 'content_revalidation_tracker_secret_key', '' );
	$domain     = rtrim( get_option( 'content_revalidation_tracker_domain', '' ), '/' );

	if ( empty( $secret_key ) || empty( $domain ) ) {
		content_revalidation_tracker_log( 'Missing secret key or domain configuration' );
		return false;
	}

	$path         = '';
	$content_type = $type;

	if ( 'post' === $type ) {
		$post = get_post( $id );
		if ( ! $post ) {
			content_revalidation_tracker_log( "Post #{$id} not found" );
			return false;
		}

		// Check if post type is allowed.
		$allowed_post_types = content_revalidation_tracker_get_allowed_post_types();
		if ( ! in_array( get_post_type( $id ), $allowed_post_types, true ) ) {
			content_revalidation_tracker_log( "Post #{$id} type '" . get_post_type( $id ) . "' not allowed for revalidation" );
			return false;
		}

		$status = get_post_status( $id );
		if ( ! in_array( $status, array( 'publish', 'trash' ), true ) ) {
			content_revalidation_tracker_log( "Post #{$id} status '{$status}' not eligible for revalidation" );
			return false;
		}

		// Get the permalink path.
		$path = str_replace( home_url(), '', get_permalink( $id ) );

		// Check if this post type has a custom prefix.
		$prefixes  = content_revalidation_tracker_get_post_type_prefixes();
		$post_type = get_post_type( $id );

		if ( isset( $prefixes[ $post_type ] ) && ! empty( $prefixes[ $post_type ] ) ) {
			$custom_prefix = trim( $prefixes[ $post_type ], '/' );

			// Extract the slug from the path.
			$path_parts = explode( '/', trim( $path, '/' ) );
			$slug       = end( $path_parts );

			// Rebuild path with custom prefix.
			$path = '/' . $custom_prefix . '/' . $slug . '/';

			content_revalidation_tracker_log( "Using custom prefix for {$post_type}: {$path}" );
		}

		$content_type = $post_type;

	} elseif ( 'user' === $type ) {
		$user = get_userdata( $id );
		if ( ! $user ) {
			content_revalidation_tracker_log( "User #{$id} not found" );
			return false;
		}
		$path = '/author/' . $user->user_nicename . '/';

	} elseif ( 'term' === $type ) {
		if ( empty( $taxonomy ) ) {
			content_revalidation_tracker_log( "Taxonomy not provided for term #{$id}" );
			return false;
		}

		// Check if taxonomy is allowed.
		$allowed_taxonomies = content_revalidation_tracker_get_allowed_taxonomies();
		if ( ! in_array( $taxonomy, $allowed_taxonomies, true ) ) {
			content_revalidation_tracker_log( "Taxonomy '{$taxonomy}' not allowed for revalidation" );
			return false;
		}

		$term = get_term( $id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			content_revalidation_tracker_log( "Term #{$id} not found in taxonomy {$taxonomy}" );
			return false;
		}

		// Check if this taxonomy has a custom prefix.
		$prefixes = content_revalidation_tracker_get_taxonomy_prefixes();

		if ( isset( $prefixes[ $taxonomy ] ) && ! empty( $prefixes[ $taxonomy ] ) ) {
			// User has set a custom prefix.
			$custom_prefix = trim( $prefixes[ $taxonomy ], '/' );
			$path          = '/' . $custom_prefix . '/' . $term->slug . '/';
			content_revalidation_tracker_log( "Using custom prefix for {$taxonomy}: {$path}" );
		} else {
			// Default: just /[slug]/ without any prefix.
			$path = '/' . $term->slug . '/';
			content_revalidation_tracker_log( "Using default slug-only path for {$taxonomy}: {$path}" );
		}

		$content_type = $taxonomy;

	} else {
		content_revalidation_tracker_log( "Invalid type: {$type}" );
		return false;
	}

	// Build URL with parameters (do NOT double-encode path).
	// add_query_arg will handle encoding, so pass the raw path.
	$url = add_query_arg(
		array(
			'path'   => $path,
			'secret' => $secret_key,
		),
		$domain . '/api/revalidate'
	);

	// Determine SSL verification setting.
	$sslverify = get_option( 'content_revalidation_tracker_sslverify', '1' ) === '1';

	// Allow plugins/themes to override whether the request should be blocking.
	// (useful for local development where you want to observe logs).
	$blocking = apply_filters( 'content_revalidation_tracker_request_blocking', true );

	// Allow override of timeout. If blocking, keep a longer timeout.
	$timeout = apply_filters( 'content_revalidation_tracker_request_timeout', $blocking ? 45 : 1 );

	// User-Agent header can be filtered too.
	$user_agent = apply_filters( 'content_revalidation_tracker_user_agent', 'WordPress/CRT-' . CRT_VERSION );

	// Show admin notice for outgoing request (visible to admins only).
	if ( current_user_can( 'manage_options' ) ) {
		$notice_message = sprintf(
			/* translators: 1: Request URL, 2: Blocking (true/false), 3: Timeout value, 4: SSL verify (true/false). */
			esc_html__( 'Sending revalidation request: %1$s (blocking=%2$s, timeout=%3$s, sslverify=%4$s)', 'content-revalidation-tracker' ),
			esc_url_raw( $url ),
			$blocking ? 'true' : 'false',
			intval( $timeout ),
			$sslverify ? 'true' : 'false'
		);

		add_action(
			'admin_notices',
			function () use ( $notice_message ) {
				printf(
					'<div class="notice notice-info is-dismissible"><p><strong>[CRT]</strong> %s</p></div>',
					esc_html( $notice_message )
				);
			}
		);
	}

	// Make the request (non-blocking by default to keep admin fast).
	$response = wp_remote_post(
		$url,
		array(
			'blocking'  => $blocking,
			'timeout'   => $timeout,
			'sslverify' => $sslverify,
			'headers'   => array(
				'User-Agent' => $user_agent,
			),
		)
	);

	// Note: With blocking=false, response will always be empty array.
	// We just check if the request was queued successfully.
	if ( is_wp_error( $response ) ) {
		content_revalidation_tracker_log( 'Error queuing revalidation: ' . $response->get_error_message() );
		return false;
	}

	content_revalidation_tracker_log( "Revalidation queued for {$type} #{$id} (path: {$path})" );

	// ✅ Store last revalidation attempt for debugging.
	$log_option         = 'crt_last_revalidation';
	$last_revalidations = get_option( $log_option, array() );

	// Get user-defined log limit (default: 10).
	$log_limit = absint( get_option( 'content_revalidation_tracker_log_limit', 10 ) );
	if ( $log_limit < 1 ) {
		$log_limit = 10; // Minimum 1.
	}

	// Keep only the specified number of recent revalidations.
	$last_revalidations = array_slice( $last_revalidations, -( $log_limit - 1 ) );

	$last_revalidations[] = array(
		'time'         => current_time( 'mysql' ),
		'type'         => $type,
		'id'           => $id,
		'path'         => $path,
		'url'          => $url,
		'content_type' => $content_type,
		'taxonomy'     => ( 'term' === $type ) ? $taxonomy : 'N/A',
	);

	update_option( $log_option, $last_revalidations );

	return true;
}

/**
 * Displays debug messages as admin notices when WP_DEBUG is enabled.
 *
 * @param string $message The message to display.
 * @return void
 */
function content_revalidation_tracker_log( $message ) {
	// Only show to admins and only when debugging is on.
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG && current_user_can( 'manage_options' ) ) {
		$sanitized_message = sanitize_text_field( $message );

		add_action(
			'admin_notices',
			function () use ( $sanitized_message ) {
				printf(
					'<div class="notice notice-info is-dismissible"><p><strong>[CRT]</strong> %s</p></div>',
					esc_html( $sanitized_message )
				);
			}
		);
	}
}

// ========== POST HOOKS ==========

/**
 * Handles post save events.
 *
 * @param int $post_ID Post ID.
 * @return void
 */
function content_revalidation_tracker_on_post_save( $post_ID ) {
	// Avoid auto-saves and revisions.
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}

	if ( wp_is_post_revision( $post_ID ) ) {
		return;
	}

	// Check if post type is allowed.
	$allowed_post_types = content_revalidation_tracker_get_allowed_post_types();
	if ( ! in_array( get_post_type( $post_ID ), $allowed_post_types, true ) ) {
		return;
	}

	$status = get_post_status( $post_ID );
	if ( in_array( $status, array( 'publish', 'trash' ), true ) ) {
		content_revalidation_tracker_trigger_revalidation( 'post', $post_ID );
	}
}
add_action( 'save_post', 'content_revalidation_tracker_on_post_save', 999, 3 );

/**
 * Handles post transition to trash.
 *
 * @param int $post_ID Post ID.
 * @return void
 */
function content_revalidation_tracker_on_post_trash( $post_ID ) {
	if ( wp_is_post_revision( $post_ID ) ) {
		return;
	}

	content_revalidation_tracker_trigger_revalidation( 'post', $post_ID );
}
add_action( 'wp_trash_post', 'content_revalidation_tracker_on_post_trash', 10, 1 );

/**
 * Handles post deletion.
 *
 * @param int $post_ID Post ID.
 * @return void
 */
function content_revalidation_tracker_on_post_delete( $post_ID ) {
	if ( wp_is_post_revision( $post_ID ) ) {
		return;
	}

	content_revalidation_tracker_trigger_revalidation( 'post', $post_ID );
}
add_action( 'before_delete_post', 'content_revalidation_tracker_on_post_delete', 10, 1 );

// ========== USER HOOKS ==========

/**
 * Handles user profile updates and new user registration.
 *
 * @param int $user_id User ID.
 * @return void
 */
function content_revalidation_tracker_on_user_update( $user_id ) {
	content_revalidation_tracker_trigger_revalidation( 'user', $user_id );
}
add_action( 'profile_update', 'content_revalidation_tracker_on_user_update' );
add_action( 'user_register', 'content_revalidation_tracker_on_user_update' );

/**
 * Handles user deletion.
 *
 * @param int $user_id User ID.
 * @return void
 */
function content_revalidation_tracker_on_user_delete( $user_id ) {
	content_revalidation_tracker_trigger_revalidation( 'user', $user_id );
}
add_action( 'delete_user', 'content_revalidation_tracker_on_user_delete' );

// ========== TAXONOMY HOOKS ==========

/**
 * Handles term creation and updates.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy slug.
 * @return void
 */
function content_revalidation_tracker_on_term_update( $term_id, $tt_id, $taxonomy ) {
	content_revalidation_tracker_trigger_revalidation( 'term', $term_id, $taxonomy );
}
add_action( 'created_term', 'content_revalidation_tracker_on_term_update', 10, 3 );
add_action( 'edited_term', 'content_revalidation_tracker_on_term_update', 10, 3 );

/**
 * Handles term deletion.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy slug.
 * @return void
 */
function content_revalidation_tracker_on_term_delete( $term_id, $tt_id, $taxonomy ) {
	content_revalidation_tracker_trigger_revalidation( 'term', $term_id, $taxonomy );
}
add_action( 'delete_term', 'content_revalidation_tracker_on_term_delete', 10, 3 );

// ========== ADMIN SETTINGS PAGE ==========

/**
 * Adds plugin menu to WordPress admin.
 *
 * @return void
 */
function content_revalidation_tracker_menu() {
	add_options_page(
		__( 'Content Revalidation Tracker', 'content-revalidation-tracker' ),
		__( 'Content Revalidation', 'content-revalidation-tracker' ),
		'manage_options',
		'content-revalidation-tracker',
		'content_revalidation_tracker_settings_page'
	);
}
add_action( 'admin_menu', 'content_revalidation_tracker_menu' );

/**
 * Renders the settings page.
 *
 * @return void
 */
function content_revalidation_tracker_settings_page() {
	// Check user capabilities.
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'content-revalidation-tracker' ) );
	}

	// Handle post type prefix updates.
	if ( isset( $_POST['update_post_type_prefixes'] ) && check_admin_referer( 'crt_post_type_prefixes' ) ) {
		$prefixes = array();

		if ( isset( $_POST['crt_post_type_prefixes'] ) && is_array( $_POST['crt_post_type_prefixes'] ) ) {
			// Unsplash all values before sanitization.
			$crt_post_type_prefixes = array_map( 'sanitize_text_field', wp_unslash( $_POST['crt_post_type_prefixes'] ) );

			foreach ( $crt_post_type_prefixes as $post_type => $prefix ) {
				$post_type = sanitize_key( $post_type );
				$prefix    = sanitize_text_field( $prefix );

				if ( ! empty( $prefix ) ) {
					$prefixes[ $post_type ] = $prefix;
				}
			}
		}

		update_option( 'content_revalidation_tracker_post_type_prefixes', $prefixes );

		echo '<div class="notice notice-success is-dismissible"><p><strong>' .
			esc_html__( 'Success!', 'content-revalidation-tracker' ) .
			'</strong> ' . esc_html__( 'Post type prefixes updated.', 'content-revalidation-tracker' ) .
			'</p></div>';
	}

	// Handle taxonomy prefix updates.
	if ( isset( $_POST['update_taxonomy_prefixes'] ) && check_admin_referer( 'crt_taxonomy_prefixes' ) ) {
		$prefixes = array();

		if ( isset( $_POST['crt_taxonomy_prefixes'] ) && is_array( $_POST['crt_taxonomy_prefixes'] ) ) {
			$crt_sanitized_taxonomy_prefixes = array_map( 'sanitize_text_field', wp_unslash( $_POST['crt_taxonomy_prefixes'] ) );

			foreach ( $crt_sanitized_taxonomy_prefixes as $taxonomy => $prefix ) {
				$taxonomy = sanitize_key( $taxonomy );
				$prefix   = sanitize_text_field( $prefix );

				if ( ! empty( $prefix ) ) {
					$prefixes[ $taxonomy ] = $prefix;
				}
			}
		}

		update_option( 'content_revalidation_tracker_taxonomy_prefixes', $prefixes );

		echo '<div class="notice notice-success is-dismissible"><p><strong>' .
			esc_html__( 'Success!', 'content-revalidation-tracker' ) .
			'</strong> ' . esc_html__( 'Taxonomy prefixes updated.', 'content-revalidation-tracker' ) .
			'</p></div>';
	}

	// Handle log limit update.
	if ( isset( $_POST['update_log_limit'] ) && check_admin_referer( 'crt_log_limit' ) ) {
		$log_limit = isset( $_POST['crt_log_limit'] ) ? absint( $_POST['crt_log_limit'] ) : 10;

		if ( $log_limit < 1 ) {
			$log_limit = 1;
		} elseif ( $log_limit > 100 ) {
			$log_limit = 100;
		}

		update_option( 'content_revalidation_tracker_log_limit', $log_limit );

		echo '<div class="notice notice-success is-dismissible"><p><strong>' .
			esc_html__( 'Success!', 'content-revalidation-tracker' ) .
			'</strong> ' . sprintf(
				// translators: %d: The new log limit number of entries.
				esc_html__( 'Log limit updated to %d entries.', 'content-revalidation-tracker' ),
				esc_html( $log_limit )
			) . '</p></div>';
	}

	// Handle test revalidation.
	if ( isset( $_POST['test_revalidate'] ) && check_admin_referer( 'crt_test_revalidate' ) ) {
		$test_path  = sanitize_text_field( wp_unslash( $_POST['test_path'] ?? '/' ) );
		$secret_key = get_option( 'content_revalidation_tracker_secret_key', '' );
		$domain     = rtrim( get_option( 'content_revalidation_tracker_domain', '' ), '/' );

		if ( ! empty( $secret_key ) && ! empty( $domain ) ) {
			$url = add_query_arg(
				array(
					'path'   => rawurlencode( $test_path ),
					'secret' => $secret_key,
				),
				$domain . '/api/revalidate'
			);

			$sslverify = get_option( 'content_revalidation_tracker_sslverify', '1' ) === '1';

			// ✅ For testing, use blocking to show results.
			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => 30,
					'sslverify' => $sslverify,
				)
			);

			if ( is_wp_error( $response ) ) {
				$error_message = $response->get_error_message();
				echo '<div class="notice notice-error is-dismissible"><p><strong>' .
					esc_html__( 'Test failed:', 'content-revalidation-tracker' ) .
					'</strong> ' . esc_html( $error_message ) . '</p></div>';
			} else {
				$code = wp_remote_retrieve_response_code( $response );
				$body = wp_remote_retrieve_body( $response );

				if ( 200 === $code ) {
					echo '<div class="notice notice-success is-dismissible"><p><strong>' .
						esc_html__( 'Test successful!', 'content-revalidation-tracker' ) .
						'</strong> ' .

						sprintf(
							// translators: %s: The test path that was revalidated successfully.
							esc_html__( 'Path "%s" revalidated successfully.', 'content-revalidation-tracker' ),
							esc_html( $test_path )
						) . '</p></div>';
				} else {
					echo '<div class="notice notice-warning is-dismissible"><p><strong>' .
						esc_html__( 'Test returned status:', 'content-revalidation-tracker' ) .
						'</strong> ' . esc_html( $code );
					if ( ! empty( $body ) ) {
						echo '<br><code>' . esc_html( substr( $body, 0, 200 ) ) . '</code>';
					}
					echo '</p></div>';
				}
			}
		}
	}

	// ✅ Display last revalidations for debugging.
	$last_revalidations = get_option( 'crt_last_revalidation', array() );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Content Revalidation Tracker Settings', 'content-revalidation-tracker' ); ?></h1>
		
		<form method="post" action="options.php">
			<?php
			settings_fields( 'content_revalidation_tracker_settings' );
			do_settings_sections( 'content-revalidation-tracker' );
			submit_button( __( 'Save Settings', 'content-revalidation-tracker' ) );
			?>
		</form>

		<hr style="margin: 30px 0;">

		<h2><?php esc_html_e( 'Custom Post Type Prefixes', 'content-revalidation-tracker' ); ?></h2>
		<p><?php esc_html_e( 'If your frontend framework uses different URL prefixes than WordPress, configure them here:', 'content-revalidation-tracker' ); ?></p>
		
		<form method="post">
			<?php wp_nonce_field( 'crt_post_type_prefixes' ); ?>
			
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post Type', 'content-revalidation-tracker' ); ?></th>
						<th><?php esc_html_e( 'WordPress Path', 'content-revalidation-tracker' ); ?></th>
						<th><?php esc_html_e( 'Frontend Prefix', 'content-revalidation-tracker' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$allowed_post_types = content_revalidation_tracker_get_allowed_post_types();
					$saved_prefixes     = content_revalidation_tracker_get_post_type_prefixes();

					foreach ( $allowed_post_types as $post_type ) {
						$post_type_obj = get_post_type_object( $post_type );
						if ( ! $post_type_obj ) {
							continue;
						}

						// Get a sample post to show the WordPress path.
						$sample_posts = get_posts(
							array(
								'post_type'      => $post_type,
								'posts_per_page' => 1,
								'post_status'    => 'publish',
							)
						);

						$wp_path = 'N/A';
						if ( ! empty( $sample_posts ) ) {
							$sample_permalink = get_permalink( $sample_posts[0] );
							$wp_path          = str_replace( home_url(), '', $sample_permalink );
						}

						$current_prefix = isset( $saved_prefixes[ $post_type ] ) ? $saved_prefixes[ $post_type ] : '';
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( $post_type_obj->labels->name ); ?></strong>
								<br><code style="font-size: 11px; color: #666;"><?php echo esc_html( $post_type ); ?></code>
							</td>
							<td>
								<code><?php echo esc_html( $wp_path ); ?></code>
							</td>
							<td>
								<input type="text" 
										name="crt_post_type_prefixes[<?php echo esc_attr( $post_type ); ?>]" 
										value="<?php echo esc_attr( $current_prefix ); ?>"
										class="regular-text"
										<?php /* translators: %s: example post type slug */ ?>
										placeholder="<?php echo esc_attr( sprintf( __( 'e.g., %s', 'content-revalidation-tracker' ), $post_type ) ); ?>" 
										style="width: 100%; max-width: 300px;" />
								<br>
								<span class="description" style="font-size: 12px;">
									<?php
									if ( ! empty( $current_prefix ) ) {
										printf(
											// translators: %s: Custom prefix for the post type or taxonomy.
											esc_html__( 'Will use: /%s/[slug]/', 'content-revalidation-tracker' ),
											esc_html( trim( $current_prefix, '/' ) )
										);
									} else {
										esc_html_e( 'Leave empty to use WordPress path', 'content-revalidation-tracker' );
									}
									?>
								</span>
							</td>
						</tr>
						<?php
					}
					?>
				</tbody>
			</table>
			
			<p class="submit">
				<input type="submit" name="update_post_type_prefixes" class="button button-primary" 
						value="<?php esc_attr_e( 'Update Prefixes', 'content-revalidation-tracker' ); ?>">
			</p>
		</form>

		<hr style="margin: 30px 0;">

		<h2><?php esc_html_e( 'Taxonomy Prefixes (Categories & Tags)', 'content-revalidation-tracker' ); ?></h2>
		<p>
			<?php esc_html_e( 'By default, taxonomies use just the slug: /[slug]/', 'content-revalidation-tracker' ); ?>
			<br>
			<?php esc_html_e( 'Configure custom URL prefixes only if your Frontend uses different paths:', 'content-revalidation-tracker' ); ?>
		</p>
		
		<form method="post">
			<?php wp_nonce_field( 'crt_taxonomy_prefixes' ); ?>
			
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Taxonomy', 'content-revalidation-tracker' ); ?></th>
						<th><?php esc_html_e( 'Default Path', 'content-revalidation-tracker' ); ?></th>
						<th><?php esc_html_e( 'Custom Prefix (Optional)', 'content-revalidation-tracker' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$allowed_taxonomies = content_revalidation_tracker_get_allowed_taxonomies();
					$saved_tax_prefixes = content_revalidation_tracker_get_taxonomy_prefixes();

					foreach ( $allowed_taxonomies as $taxonomy ) {
						$tax_obj = get_taxonomy( $taxonomy );
						if ( ! $tax_obj ) {
							continue;
						}

						// Get a sample term to show the default path.
						$sample_terms = get_terms(
							array(
								'taxonomy'   => $taxonomy,
								'number'     => 1,
								'hide_empty' => false,
							)
						);

						$default_path = 'N/A';
						if ( ! empty( $sample_terms ) && ! is_wp_error( $sample_terms ) ) {
							$default_path = '/' . $sample_terms[0]->slug . '/';
						}

						$current_prefix = isset( $saved_tax_prefixes[ $taxonomy ] ) ? $saved_tax_prefixes[ $taxonomy ] : '';
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( $tax_obj->labels->name ); ?></strong>
								<br><code style="font-size: 11px; color: #666;"><?php echo esc_html( $taxonomy ); ?></code>
							</td>
							<td>
								<code><?php echo esc_html( $default_path ); ?></code>
								<br><span style="font-size: 11px; color: #666;"><?php esc_html_e( '(Default: slug only)', 'content-revalidation-tracker' ); ?></span>
							</td>
							<td>
								<input type="text" 
										name="crt_taxonomy_prefixes[<?php echo esc_attr( $taxonomy ); ?>]" 
										value="<?php echo esc_attr( $current_prefix ); ?>"
										class="regular-text"
										placeholder="<?php esc_attr_e( 'Leave empty for /[slug]/', 'content-revalidation-tracker' ); ?>" 
										style="width: 100%; max-width: 300px;" />
								<br>
								<span class="description" style="font-size: 12px;">
									<?php
									if ( ! empty( $current_prefix ) ) {
										printf(
											// translators: %s: Custom prefix for the taxonomy.
											esc_html__( 'Will use: /%s/[slug]/', 'content-revalidation-tracker' ),
											esc_html( trim( $current_prefix, '/' ) )
										);
									} else {
										esc_html_e( 'Default: /[slug]/ (no prefix)', 'content-revalidation-tracker' );
									}
									?>
								</span>
							</td>
						</tr>
						<?php
					}
					?>
				</tbody>
			</table>
			
			<p class="submit">
				<input type="submit" name="update_taxonomy_prefixes" class="button button-primary" 
						value="<?php esc_attr_e( 'Update Taxonomy Prefixes', 'content-revalidation-tracker' ); ?>">
			</p>
		</form>

		<hr style="margin: 30px 0;">

		<h2><?php esc_html_e( 'Test Connection', 'content-revalidation-tracker' ); ?></h2>
		<p><?php esc_html_e( 'Test revalidation with a specific path:', 'content-revalidation-tracker' ); ?></p>
		<form method="post" style="margin-bottom: 20px;">
			<?php wp_nonce_field( 'crt_test_revalidate' ); ?>
			<input type="text" name="test_path" value="/" class="regular-text" placeholder="/your-path/">
			<input type="submit" name="test_revalidate" class="button button-secondary" 
					value="<?php esc_attr_e( 'Test Path', 'content-revalidation-tracker' ); ?>">
		</form>

		<hr style="margin: 30px 0;">

		<?php if ( ! empty( $last_revalidations ) ) : ?>
		<h2><?php esc_html_e( 'Recent Revalidations', 'content-revalidation-tracker' ); ?></h2>
		
		<form method="post" style="margin-bottom: 15px;">
			<?php wp_nonce_field( 'crt_log_limit' ); ?>
			<label for="crt_log_limit">
				<strong><?php esc_html_e( 'Number of entries to store:', 'content-revalidation-tracker' ); ?></strong>
			</label>
			<select name="crt_log_limit" id="crt_log_limit" style="margin: 0 10px;">
				<?php
				$current_limit = absint( get_option( 'content_revalidation_tracker_log_limit', 10 ) );
				$options       = array( 2, 5, 10, 15, 20, 25, 30, 50, 100 );

				foreach ( $options as $option ) {
					printf(
						'<option value="%d"%s>%d</option>',
						esc_attr( $option ),
						selected( $current_limit, $option, false ),
						esc_html( $option )
					);
				}
				?>
			</select>
			<input type="submit" name="update_log_limit" class="button button-secondary" 
					value="<?php esc_attr_e( 'Update Limit', 'content-revalidation-tracker' ); ?>">
			<span class="description" style="margin-left: 10px;">
				<?php
				/* translators: %d: number of log entries currently stored */
				printf( esc_html__( 'Currently storing: %d entries', 'content-revalidation-tracker' ), count( $last_revalidations ) );
				?>
			</span>
		</form>
		
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'content-revalidation-tracker' ); ?></th>
					<th><?php esc_html_e( 'Type', 'content-revalidation-tracker' ); ?></th>
					<th><?php esc_html_e( 'Content Type', 'content-revalidation-tracker' ); ?></th>
					<th><?php esc_html_e( 'ID', 'content-revalidation-tracker' ); ?></th>
					<th><?php esc_html_e( 'Path', 'content-revalidation-tracker' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( array_reverse( $last_revalidations ) as $log ) : ?>
				<tr>
					<td><?php echo esc_html( $log['time'] ); ?></td>
					<td><?php echo esc_html( $log['type'] ); ?></td>
					<td><strong><?php echo esc_html( isset( $log['content_type'] ) ? $log['content_type'] : ( isset( $log['post_type'] ) ? $log['post_type'] : 'N/A' ) ); ?></strong></td>
					<td><?php echo esc_html( $log['id'] ); ?></td>
					<td><code><?php echo esc_html( $log['path'] ); ?></code></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<hr style="margin: 30px 0;">
		<?php else : ?>
		<h2><?php esc_html_e( 'Recent Revalidations', 'content-revalidation-tracker' ); ?></h2>
		<p><?php esc_html_e( 'No revalidations recorded yet. Update a post, page, or taxonomy to see logs here.', 'content-revalidation-tracker' ); ?></p>
		
		<form method="post" style="margin-bottom: 15px;">
			<?php wp_nonce_field( 'crt_log_limit' ); ?>
			<label for="crt_log_limit">
				<strong><?php esc_html_e( 'Number of entries to store:', 'content-revalidation-tracker' ); ?></strong>
			</label>
			<select name="crt_log_limit" id="crt_log_limit" style="margin: 0 10px;">
				<?php
				$current_limit = absint( get_option( 'content_revalidation_tracker_log_limit', 10 ) );
				$options       = array( 2, 5, 10, 15, 20, 25, 30, 50, 100 );

				foreach ( $options as $option ) {
					printf(
						'<option value="%d"%s>%d</option>',
						esc_attr( $option ),
						selected( $current_limit, $option, false ),
						esc_html( $option )
					);
				}
				?>
			</select>
			<input type="submit" name="update_log_limit" class="button button-secondary" 
					value="<?php esc_attr_e( 'Update Limit', 'content-revalidation-tracker' ); ?>">
		</form>
		<hr style="margin: 30px 0;">
		<?php endif; ?>

		<h2><?php esc_html_e( 'Plugin Information', 'content-revalidation-tracker' ); ?></h2>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Version:', 'content-revalidation-tracker' ); ?></th>
				<td><?php echo esc_html( CRT_VERSION ); ?></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Request Mode:', 'content-revalidation-tracker' ); ?></th>
				<td>
					<strong><?php esc_html_e( 'Non-blocking (Fast)', 'content-revalidation-tracker' ); ?></strong>
					<p class="description">
						<?php esc_html_e( 'WordPress sends revalidation requests instantly without waiting for response. This keeps your admin fast.', 'content-revalidation-tracker' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Allowed Post Types:', 'content-revalidation-tracker' ); ?></th>
				<td>
					<?php
					$allowed_post_types = content_revalidation_tracker_get_allowed_post_types();
					echo '<code>' . esc_html( implode( ', ', $allowed_post_types ) ) . '</code>';
					?>
					<p class="description"><?php esc_html_e( 'All public post types are automatically tracked. Use the "content_revalidation_tracker_allowed_post_types" filter in your theme to customize.', 'content-revalidation-tracker' ); ?></p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Allowed Taxonomies:', 'content-revalidation-tracker' ); ?></th>
				<td>
					<?php
					$allowed_taxonomies = content_revalidation_tracker_get_allowed_taxonomies();
					echo '<code>' . esc_html( implode( ', ', $allowed_taxonomies ) ) . '</code>';
					?>
					<p class="description"><?php esc_html_e( 'All public taxonomies are automatically tracked. Use the "content_revalidation_tracker_allowed_taxonomies" filter in your theme to customize.', 'content-revalidation-tracker' ); ?></p>
				</td>
			</tr>
		</table>
	</div>
	<?php
}

/**
 * Initializes plugin settings.
 *
 * @return void
 */
function content_revalidation_tracker_settings_init() {
	// Register settings with sanitization callbacks.
	register_setting(
		'content_revalidation_tracker_settings',
		'content_revalidation_tracker_secret_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		)
	);

	register_setting(
		'content_revalidation_tracker_settings',
		'content_revalidation_tracker_domain',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'content_revalidation_tracker_sanitize_domain',
			'default'           => '',
		)
	);

	register_setting(
		'content_revalidation_tracker_settings',
		'content_revalidation_tracker_sslverify',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'content_revalidation_tracker_sanitize_checkbox',
			'default'           => '1',
		)
	);

	// Add settings section.
	add_settings_section(
		'content_revalidation_tracker_settings_section',
		__( 'API Settings', 'content-revalidation-tracker' ),
		'content_revalidation_tracker_settings_description',
		'content-revalidation-tracker'
	);

	// Add settings fields.
	add_settings_field(
		'content_revalidation_tracker_domain',
		__( 'Frontend Domain', 'content-revalidation-tracker' ),
		'content_revalidation_tracker_domain_render',
		'content-revalidation-tracker',
		'content_revalidation_tracker_settings_section'
	);

	add_settings_field(
		'content_revalidation_tracker_secret_key',
		__( 'Secret Key', 'content-revalidation-tracker' ),
		'content_revalidation_tracker_secret_key_render',
		'content-revalidation-tracker',
		'content_revalidation_tracker_settings_section'
	);

	add_settings_field(
		'content_revalidation_tracker_sslverify',
		__( 'SSL Verification', 'content-revalidation-tracker' ),
		'content_revalidation_tracker_sslverify_render',
		'content-revalidation-tracker',
		'content_revalidation_tracker_settings_section'
	);

	add_settings_field(
		'content_revalidation_tracker_instruction_field',
		__( 'Example API Calls', 'content-revalidation-tracker' ),
		'content_revalidation_tracker_instruction_field_callback',
		'content-revalidation-tracker',
		'content_revalidation_tracker_settings_section'
	);
}
add_action( 'admin_init', 'content_revalidation_tracker_settings_init' );

/**
 * Sanitizes domain URL.
 *
 * @param string $domain Domain URL.
 * @return string Sanitized domain.
 */
function content_revalidation_tracker_sanitize_domain( $domain ) {
	$domain = esc_url_raw( $domain );
	$domain = rtrim( $domain, '/' );

	// Validate URL format.
	if ( ! filter_var( $domain, FILTER_VALIDATE_URL ) ) {
		add_settings_error(
			'content_revalidation_tracker_domain',
			'invalid_url',
			__( 'Please enter a valid URL for the Frontend domain.', 'content-revalidation-tracker' ),
			'error'
		);
		return get_option( 'content_revalidation_tracker_domain', '' );
	}

	return $domain;
}

/**
 * Sanitizes checkbox value.
 *
 * @param string $value Checkbox value.
 * @return string Sanitized value ('1' or '0').
 */
function content_revalidation_tracker_sanitize_checkbox( $value ) {
	return '1' === $value ? '1' : '0';
}

/**
 * Displays settings section description.
 *
 * @return void
 */
function content_revalidation_tracker_settings_description() {
	echo '<p>' . esc_html__( 'Configure your Frontend revalidation endpoint. The plugin will automatically trigger revalidation when posts or users are updated.', 'content-revalidation-tracker' ) . '</p>';
}

/**
 * Renders domain field.
 *
 * @return void
 */
function content_revalidation_tracker_domain_render() {
	$domain = get_option( 'content_revalidation_tracker_domain', '' );
	?>
	<input type="url" 
			name="content_revalidation_tracker_domain" 
			value="<?php echo esc_attr( $domain ); ?>" 
			class="regular-text" 
			placeholder="https://example.com" 
			required />
	<p class="description">
		<?php esc_html_e( 'Your frontend site URL (e.g. https://example.com)', 'content-revalidation-tracker' ); ?>
	</p>
	<?php
}

/**
 * Renders secret key field.
 *
 * @return void
 */
function content_revalidation_tracker_secret_key_render() {
	$secret_key = get_option( 'content_revalidation_tracker_secret_key', '' );
	?>
	<input type="text" 
			name="content_revalidation_tracker_secret_key" 
			value="<?php echo esc_attr( $secret_key ); ?>" 
			class="regular-text" 
			placeholder="your-secret-token" 
			required />
	<p class="description">
		<?php esc_html_e( 'Match this with NEXT_PUBLIC_REVALIDATE_TOKEN in your .env file (e.g. ad43d49b3f2e4847a6f6)', 'content-revalidation-tracker' ); ?>
	</p>
	<?php
}

/**
 * Renders SSL verification checkbox.
 *
 * @return void
 */
function content_revalidation_tracker_sslverify_render() {
	$sslverify = get_option( 'content_revalidation_tracker_sslverify', '1' );
	?>
	<label>
		<input type="checkbox" 
				name="content_revalidation_tracker_sslverify" 
				value="1" 
				<?php checked( $sslverify, '1' ); ?> />
		<?php esc_html_e( 'Enable SSL certificate verification (recommended for production)', 'content-revalidation-tracker' ); ?>
	</label>
	<p class="description">
		<?php esc_html_e( 'Disable only for local development with self-signed certificates.', 'content-revalidation-tracker' ); ?>
	</p>
	<?php
}

/**
 * Renders example API calls.
 *
 * @return void
 */
function content_revalidation_tracker_instruction_field_callback() {
	$domain     = get_option( 'content_revalidation_tracker_domain', 'https://example.com' );
	$secret_key = get_option( 'content_revalidation_tracker_secret_key', 'your-secret-key' );
	$domain     = rtrim( $domain, '/' );

	$single_url = add_query_arg(
		array(
			'path'   => '/your-slug/',
			'secret' => $secret_key,
		),
		$domain . '/api/revalidate'
	);

	?>
	<div style="background: #f5f5f5; padding: 15px; border-left: 4px solid #0073aa; margin-top: 5px;">
		<p style="margin-top: 0;"><strong><?php esc_html_e( 'Single page revalidation:', 'content-revalidation-tracker' ); ?></strong></p>
		<code style="display: block; margin: 5px 0; padding: 8px; background: #fff; overflow-x: auto;">
			<?php echo esc_html( $single_url ); ?>
		</code>
	</div>
	<?php
}