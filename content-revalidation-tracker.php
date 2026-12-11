<?php
/**
 * Content Revalidation Tracker
 *
 * Triggers frontend revalidation (e.g. Next.js on-demand ISR) when posts, terms, or users change.
 *
 * @package content_revalidation_tracker
 * @author Dropndot Solutions
 * @since 1.0.0
 * @license GPL-2.0+
 */

/**
 * Plugin Name: Content Revalidation Tracker
 * Plugin URI: https://wordpress.org/plugins/content-revalidation-tracker/
 * Description: Triggers frontend revalidation (e.g. Next.js on-demand ISR) when posts, terms, or users change.
 * Author: Dropndot Solutions
 * Version: 2.2.0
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
along with This program. If not, see https://www.gnu.org/licenses/gpl-2.0.html.
*/

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ========== CONSTANTS ==========

// Public constants since 1.x; renaming them would break third-party code (deferred, see implementation plan D-6).
define( 'CRT_VERSION', '2.2.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Backward-compatible public constant.
define( 'CRT_PLUGIN_FILE', __FILE__ ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Backward-compatible public constant.

// ========== HELPER FUNCTIONS ==========

/**
 * Gets allowed post types for revalidation.
 * By default, includes all public post types except attachments.
 *
 * @return array Array of allowed post type slugs.
 */
function content_revalidation_tracker_get_allowed_post_types() {
	$public_post_types = get_post_types(
		array(
			'public' => true,
		)
	);

	unset( $public_post_types['attachment'] );

	$public_post_types = array_values( $public_post_types );

	return apply_filters( 'content_revalidation_tracker_allowed_post_types', $public_post_types );
}

/**
 * Gets the custom post type prefix mapping.
 *
 * @return array Associative array of post_type => prefix
 */
function content_revalidation_tracker_get_post_type_prefixes() {
	$prefixes = get_option( 'content_revalidation_tracker_post_type_prefixes', array() );

	return apply_filters( 'content_revalidation_tracker_post_type_prefixes', $prefixes );
}

/**
 * Gets the custom taxonomy prefix mapping.
 *
 * @return array Associative array of taxonomy => prefix
 */
function content_revalidation_tracker_get_taxonomy_prefixes() {
	$prefixes = get_option( 'content_revalidation_tracker_taxonomy_prefixes', array() );

	return apply_filters( 'content_revalidation_tracker_taxonomy_prefixes', $prefixes );
}

/**
 * Gets the custom author archive prefix.
 *
 * An empty value means the default "author" base (/author/[nicename]/).
 *
 * @return string Prefix without surrounding slashes, or empty string.
 */
function content_revalidation_tracker_get_author_prefix() {
	$prefix = (string) get_option( 'content_revalidation_tracker_author_prefix', '' );

	return (string) apply_filters( 'content_revalidation_tracker_author_prefix', $prefix );
}

/**
 * Gets allowed taxonomies for revalidation.
 * By default, includes all public taxonomies except post formats.
 *
 * @return array Array of allowed taxonomy slugs.
 */
function content_revalidation_tracker_get_allowed_taxonomies() {
	$public_taxonomies = get_taxonomies(
		array(
			'public' => true,
		)
	);

	unset( $public_taxonomies['post_format'] );
	unset( $public_taxonomies['nav_menu'] );

	$public_taxonomies = array_values( $public_taxonomies );

	return apply_filters( 'content_revalidation_tracker_allowed_taxonomies', $public_taxonomies );
}

/**
 * Checks whether a post type is revalidated.
 *
 * @param string $post_type Post type slug.
 * @return bool
 */
function content_revalidation_tracker_is_post_type_allowed( $post_type ) {
	return in_array( $post_type, content_revalidation_tracker_get_allowed_post_types(), true );
}

/**
 * Checks whether a taxonomy is revalidated.
 *
 * @param string $taxonomy Taxonomy slug.
 * @return bool
 */
function content_revalidation_tracker_is_taxonomy_allowed( $taxonomy ) {
	return in_array( $taxonomy, content_revalidation_tracker_get_allowed_taxonomies(), true );
}

/**
 * Masks a secret for display.
 *
 * @param string $secret Secret.
 * @return string Masked secret.
 */
function content_revalidation_tracker_mask_secret( $secret ) {
	$secret = (string) $secret;

	if ( '' === $secret ) {
		return '';
	}

	if ( strlen( $secret ) <= 8 ) {
		return str_repeat( '*', 8 );
	}

	return str_repeat( '*', 8 ) . substr( $secret, -4 );
}

/**
 * Removes the configured secret (raw and URL-encoded forms) from a string.
 *
 * @param string $text Text that may contain the secret.
 * @return string Redacted text.
 */
function content_revalidation_tracker_redact( $text ) {
	$text   = (string) $text;
	$secret = (string) get_option( 'content_revalidation_tracker_secret_key', '' );

	if ( '' === $secret || '' === $text ) {
		return $text;
	}

	$encoded = rawurlencode( $secret );

	// Raw, RFC 3986-encoded and form-encoded (space as "+") variants.
	return str_replace(
		array_unique( array( $secret, $encoded, str_replace( '%20', '+', $encoded ) ) ),
		'[redacted]',
		$text
	);
}

/**
 * Converts an absolute URL into a path relative to the WordPress home URL.
 *
 * @param string $url Absolute URL.
 * @return string Relative path (with query string, if any) or empty string.
 */
function content_revalidation_tracker_get_relative_path( $url ) {
	$url = (string) $url;

	if ( '' === $url ) {
		return '';
	}

	$home = home_url();

	if ( 0 === strpos( $url, $home ) ) {
		$path = substr( $url, strlen( $home ) );
		return ( '' === $path ) ? '/' : $path;
	}

	// Scheme or host differs from home_url() (http/https mismatch, language domains).
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) ) {
		return '';
	}

	$path      = isset( $parts['path'] ) ? $parts['path'] : '/';
	$home_path = untrailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) );

	if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}

	if ( isset( $parts['query'] ) ) {
		$path .= '?' . $parts['query'];
	}

	return $path;
}

/**
 * Gets the WordPress rewrite base for a post type, when it is a fixed path segment.
 *
 * For posts, this is a literal leading segment in the permalink structure
 * (e.g. "blog" from /blog/%postname%/). Token-only structures (/%postname%/,
 * /%year%/...) have no base. For other types, it is the rewrite slug.
 *
 * @param string $post_type Post type slug.
 * @return string Base without surrounding slashes, or empty string.
 */
function content_revalidation_tracker_get_post_type_rewrite_base( $post_type ) {
	$post_type = (string) $post_type;

	if ( 'post' === $post_type ) {
		$structure = (string) get_option( 'permalink_structure' );
		if ( preg_match( '#^/([^%/]+)/#', $structure, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	$object = get_post_type_object( $post_type );
	if ( $object && is_array( $object->rewrite ) && ! empty( $object->rewrite['slug'] ) ) {
		return trim( (string) $object->rewrite['slug'], '/' );
	}

	return '';
}

/**
 * Applies a frontend post-type prefix while preserving multi-segment paths.
 *
 * - Paths that already start with the prefix are left unchanged.
 * - A matching WordPress rewrite base (including nested slugs like genre/book) is replaced with the frontend prefix.
 * - Remaining segments (parents, custom URI parts) are kept.
 * - An explicit "/" prefix means root-level routing: strip the WP base and keep remaining segments.
 * - Query-string permalinks (plain ?p=ID) are left unchanged.
 *
 * @param string $path          Relative WordPress path.
 * @param string $custom_prefix Frontend prefix, or "/" for an explicit root-level route.
 * @param string $post_type     Post type slug (used to detect the WP rewrite base).
 * @return string Prefixed path.
 */
function content_revalidation_tracker_apply_post_prefix( $path, $custom_prefix, $post_type = '' ) {
	$raw_prefix    = (string) $custom_prefix;
	$custom_prefix = trim( $raw_prefix, '/' );
	$is_root       = ( '' === $custom_prefix && '' !== $raw_prefix );
	$path          = (string) $path;

	if ( ( ! $is_root && '' === $custom_prefix ) || '' === $path || false !== strpos( $path, '?' ) ) {
		return $path;
	}

	$segments = array_values( array_filter( explode( '/', trim( $path, '/' ) ), 'strlen' ) );
	if ( empty( $segments ) ) {
		return $path;
	}

	// Already under the configured frontend prefix (not applicable to root).
	if ( ! $is_root && $segments[0] === $custom_prefix ) {
		return '/' . implode( '/', $segments ) . '/';
	}

	$wp_base = content_revalidation_tracker_get_post_type_rewrite_base( $post_type );
	if ( '' !== $wp_base ) {
		$base_segments = array_values( array_filter( explode( '/', $wp_base ), 'strlen' ) );
		$base_count    = count( $base_segments );

		// Strip the full rewrite base (including nested slugs like "genre/book").
		if ( $base_count > 0 && array_slice( $segments, 0, $base_count ) === $base_segments ) {
			$segments = array_slice( $segments, $base_count );
		}
	}

	if ( $is_root ) {
		if ( empty( $segments ) ) {
			return '/';
		}

		return '/' . implode( '/', $segments ) . '/';
	}

	if ( empty( $segments ) ) {
		return '/' . $custom_prefix . '/';
	}

	return '/' . $custom_prefix . '/' . implode( '/', $segments ) . '/';
}

/**
 * Builds the frontend path for a post.
 *
 * @param WP_Post|int $post Post object or ID.
 * @return string Path or empty string.
 */
function content_revalidation_tracker_get_post_path( $post ) {
	if ( ! $post instanceof WP_Post ) {
		$post = get_post( $post );
	}

	if ( ! $post ) {
		return '';
	}

	$path = content_revalidation_tracker_get_relative_path( get_permalink( $post ) );
	if ( '' === $path ) {
		return '';
	}

	$prefixes  = content_revalidation_tracker_get_post_type_prefixes();
	$post_type = $post->post_type;

	// Non-empty includes the explicit root sentinel "/"; empty/missing keeps the WordPress path.
	if ( isset( $prefixes[ $post_type ] ) && '' !== (string) $prefixes[ $post_type ] ) {
		$path = content_revalidation_tracker_apply_post_prefix( $path, $prefixes[ $post_type ], $post_type );
		content_revalidation_tracker_log( "Using custom prefix for {$post_type}: {$path}" );
	}

	/**
	 * Filters the frontend path for a post before it is queued for revalidation.
	 *
	 * @since 2.1.1
	 *
	 * @param string  $path Frontend path (with trailing slash when applicable).
	 * @param WP_Post $post Post object.
	 */
	return (string) apply_filters( 'content_revalidation_tracker_post_path', $path, $post );
}

/**
 * Builds the frontend path for a term.
 *
 * @param WP_Term $term Term object.
 * @return string Path or empty string.
 */
function content_revalidation_tracker_get_term_path( $term ) {
	if ( ! $term instanceof WP_Term ) {
		return '';
	}

	$taxonomy = $term->taxonomy;
	$prefixes = content_revalidation_tracker_get_taxonomy_prefixes();

	// Require a non-empty trimmed prefix so "/" (root sentinel) cannot produce "//{slug}/".
	if ( isset( $prefixes[ $taxonomy ] ) && '' !== trim( (string) $prefixes[ $taxonomy ], '/' ) ) {
		$custom_prefix = trim( (string) $prefixes[ $taxonomy ], '/' );
		$path          = '/' . $custom_prefix . '/' . $term->slug . '/';
		content_revalidation_tracker_log( "Using custom prefix for {$taxonomy}: {$path}" );
	} else {
		$path = '/' . $term->slug . '/';
		content_revalidation_tracker_log( "Using default slug-only path for {$taxonomy}: {$path}" );
	}

	return $path;
}

/**
 * Builds the frontend path for a user (author archive).
 *
 * Uses the custom author prefix when configured, otherwise /author/[nicename]/.
 *
 * @param WP_User|object $user User object (anything with a user_nicename property).
 * @return string Path or empty string.
 */
function content_revalidation_tracker_get_user_path( $user ) {
	if ( ! is_object( $user ) || empty( $user->user_nicename ) ) {
		return '';
	}

	$prefix = trim( content_revalidation_tracker_get_author_prefix(), '/' );

	if ( '' !== $prefix ) {
		$path = '/' . $prefix . '/' . $user->user_nicename . '/';
		content_revalidation_tracker_log( "Using custom prefix for author: {$path}" );
	} else {
		$path = '/author/' . $user->user_nicename . '/';
	}

	return $path;
}

/**
 * Request-scoped store for a term's path before it is edited.
 *
 * Passing a path stores it; omitting it returns (and forgets) the stored path.
 *
 * @param int         $term_id Term ID.
 * @param string|null $path    Path to store.
 * @return string Stored path or empty string.
 */
function content_revalidation_tracker_previous_term_path( $term_id, $path = null ) {
	static $paths = array();

	if ( null !== $path ) {
		$paths[ $term_id ] = $path;
		return $path;
	}

	$stored = isset( $paths[ $term_id ] ) ? $paths[ $term_id ] : '';
	unset( $paths[ $term_id ] );

	return $stored;
}

/**
 * Sanitizes a URL prefix for a post type or taxonomy.
 *
 * Empty input remains empty (WordPress permalink / default path). Slash-only
 * input ("/", "//") is preserved as "/" for an explicit root-level route.
 * Other values are returned without surrounding slashes.
 *
 * @param string $prefix Raw prefix.
 * @return string Prefix without surrounding slashes, or "/" for root, or "".
 */
function content_revalidation_tracker_sanitize_prefix( $prefix ) {
	$prefix = sanitize_text_field( (string) $prefix );
	$prefix = (string) preg_replace( '/[\s?#&]+/', '', $prefix );

	$trimmed = trim( $prefix, '/' );
	if ( '' === $trimmed ) {
		return ( '' === $prefix ) ? '' : '/';
	}

	return $trimmed;
}

// ========== REQUESTS ==========

/**
 * Gets the frontend revalidation endpoint URL.
 *
 * @return string Endpoint URL or empty string when no domain is configured.
 */
function content_revalidation_tracker_get_endpoint() {
	$domain = rtrim( (string) get_option( 'content_revalidation_tracker_domain', '' ), '/' );

	return ( '' === $domain ) ? '' : $domain . '/api/revalidate';
}

/**
 * Checks whether both the domain and the secret are configured.
 *
 * @return bool
 */
function content_revalidation_tracker_is_configured() {
	return '' !== (string) get_option( 'content_revalidation_tracker_secret_key', '' )
		&& '' !== content_revalidation_tracker_get_endpoint();
}

/**
 * Gets the authentication mode.
 *
 * @return string 'header' or 'header_and_query'.
 */
function content_revalidation_tracker_get_auth_mode() {
	return content_revalidation_tracker_sanitize_auth_mode( get_option( 'content_revalidation_tracker_auth_mode', 'header' ) );
}

/**
 * Gets the request timeout in seconds.
 *
 * @param bool $blocking Whether the request waits for a response.
 * @return int Timeout in seconds.
 */
function content_revalidation_tracker_get_request_timeout( $blocking ) {
	return (int) apply_filters( 'content_revalidation_tracker_request_timeout', $blocking ? 10 : 1 );
}

/**
 * Builds the revalidation request URL.
 *
 * Note: add_query_arg() does not encode values, so they are encoded here. The path is
 * decoded first so already-encoded permalinks (non-ASCII slugs) are not double-encoded.
 *
 * @param string $path           Path to revalidate.
 * @param bool   $include_secret Whether to add the legacy ?secret= parameter.
 * @return string URL.
 */
function content_revalidation_tracker_build_request_url( $path, $include_secret ) {
	$args = array(
		'path' => rawurlencode( rawurldecode( (string) $path ) ),
	);

	if ( $include_secret ) {
		$args['secret'] = rawurlencode( (string) get_option( 'content_revalidation_tracker_secret_key', '' ) );
	}

	return add_query_arg( $args, content_revalidation_tracker_get_endpoint() );
}

/**
 * Sends one revalidation request and returns its outcome.
 *
 * @param string $path Path to revalidate.
 * @param array  $args {
 *     Optional. Request overrides.
 *
 *     @type bool   $blocking  Wait for the response. Default from the request_blocking filter.
 *     @type int    $timeout   Timeout in seconds. Default from the request_timeout filter.
 *     @type bool   $is_test   Whether the request comes from the admin test tool.
 *     @type string $auth_mode 'header' or 'header_and_query'. Default from settings.
 * }
 * @return array {
 *     @type bool   $success Whether the frontend accepted the request.
 *     @type string $status  HTTP code, 'sent', 'error' or 'not_configured'.
 *     @type int    $code    HTTP status code (0 when unavailable).
 *     @type string $body    First 200 characters of the response body (redacted).
 *     @type string $error   Error message (redacted).
 * }
 */
function content_revalidation_tracker_send_request( $path, $args = array() ) {
	$result = array(
		'success' => false,
		'status'  => '',
		'code'    => 0,
		'body'    => '',
		'error'   => '',
	);

	if ( ! content_revalidation_tracker_is_configured() ) {
		$result['status'] = 'not_configured';
		$result['error']  = __( 'Missing secret key or domain configuration.', 'content-revalidation-tracker' );
		return $result;
	}

	$blocking = array_key_exists( 'blocking', $args )
		? (bool) $args['blocking']
		: (bool) apply_filters( 'content_revalidation_tracker_request_blocking', true );
	$timeout  = array_key_exists( 'timeout', $args )
		? (int) $args['timeout']
		: content_revalidation_tracker_get_request_timeout( $blocking );
	$mode     = isset( $args['auth_mode'] )
		? content_revalidation_tracker_sanitize_auth_mode( $args['auth_mode'] )
		: content_revalidation_tracker_get_auth_mode();

	$response = wp_remote_post(
		content_revalidation_tracker_build_request_url( $path, 'header_and_query' === $mode ),
		content_revalidation_tracker_get_request_args( $blocking, $timeout )
	);

	return content_revalidation_tracker_parse_response( $response, $blocking );
}

/**
 * Builds the HTTP API arguments for a revalidation request.
 *
 * @param bool $blocking Whether the request waits for a response.
 * @param int  $timeout  Timeout in seconds.
 * @return array Arguments for wp_remote_post().
 */
function content_revalidation_tracker_get_request_args( $blocking, $timeout ) {
	return array(
		'method'    => 'POST',
		'blocking'  => (bool) $blocking,
		'timeout'   => (int) $timeout,
		'sslverify' => '1' === get_option( 'content_revalidation_tracker_sslverify', '1' ),
		'headers'   => array(
			'User-Agent'          => apply_filters( 'content_revalidation_tracker_user_agent', 'WordPress/CRT-' . CRT_VERSION ),
			'X-Revalidate-Secret' => (string) get_option( 'content_revalidation_tracker_secret_key', '' ),
		),
	);
}

/**
 * Converts an HTTP API response into a revalidation result.
 *
 * @param array|WP_Error $response Response from the HTTP API.
 * @param bool           $blocking Whether the request waited for a response.
 * @return array Result, see content_revalidation_tracker_send_request().
 */
function content_revalidation_tracker_parse_response( $response, $blocking = true ) {
	$result = array(
		'success' => false,
		'status'  => '',
		'code'    => 0,
		'body'    => '',
		'error'   => '',
	);

	if ( is_wp_error( $response ) ) {
		$result['status'] = 'error';
		$result['error']  = content_revalidation_tracker_redact( $response->get_error_message() );
		return $result;
	}

	if ( ! $blocking ) {
		$result['success'] = true;
		$result['status']  = 'sent';
		return $result;
	}

	$code              = (int) wp_remote_retrieve_response_code( $response );
	$result['code']    = $code;
	$result['status']  = (string) $code;
	$result['body']    = content_revalidation_tracker_redact( substr( (string) wp_remote_retrieve_body( $response ), 0, 200 ) );
	$result['success'] = $code >= 200 && $code < 300;

	if ( 401 === $code || 403 === $code ) {
		$result['error'] = __( 'Authentication failed: check the Secret Key and Authentication method.', 'content-revalidation-tracker' );
	}

	return $result;
}

/**
 * Gets how many revalidation requests may be in flight at once.
 *
 * @return int At least 1.
 */
function content_revalidation_tracker_get_concurrency() {
	return max( 1, (int) apply_filters( 'content_revalidation_tracker_concurrency', 10 ) );
}

/**
 * Sends several blocking revalidation requests in parallel.
 *
 * Falls back to one-by-one requests through the WordPress HTTP API when
 * parallel requests cannot honour its settings (proxy, blocked external hosts).
 * The pre_http_request filter is applied to each request, as the HTTP API does.
 *
 * @param string[] $paths   Paths to revalidate.
 * @param int      $timeout Timeout in seconds for each request.
 * @return array Results in the same order (and with the same keys) as $paths.
 */
function content_revalidation_tracker_send_requests( $paths, $timeout ) {
	$results = array();

	if ( empty( $paths ) ) {
		return $results;
	}

	$mode      = content_revalidation_tracker_get_auth_mode();
	$args      = content_revalidation_tracker_get_request_args( true, $timeout );
	$endpoint  = content_revalidation_tracker_get_endpoint();
	$proxy     = new WP_HTTP_Proxy();
	$http      = _wp_http_get_object();
	$parallel  = count( $paths ) > 1 && content_revalidation_tracker_is_configured()
		&& ! ( $proxy->is_enabled() && $proxy->send_through_proxy( $endpoint ) )
		&& ! $http->block_request( $endpoint );

	if ( ! $parallel ) {
		foreach ( $paths as $key => $path ) {
			$results[ $key ] = content_revalidation_tracker_send_request(
				$path,
				array(
					'blocking' => true,
					'timeout'  => $timeout,
				)
			);
		}
		return $results;
	}

	$requests = array();

	foreach ( $paths as $key => $path ) {
		$url = content_revalidation_tracker_build_request_url( $path, 'header_and_query' === $mode );

		// Let short-circuiting filters (mocks, request blockers) answer, as wp_remote_post() would.
		$pre = apply_filters( 'pre_http_request', false, $args, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentionally invoking the WordPress core hook.
		if ( false !== $pre ) {
			$results[ $key ] = content_revalidation_tracker_parse_response( $pre );
			continue;
		}

		$requests[ $key ] = array(
			'url'     => $url,
			'type'    => \WpOrg\Requests\Requests::POST,
			'headers' => $args['headers'],
			'data'    => '',
		);
	}

	if ( ! empty( $requests ) ) {
		$responses = \WpOrg\Requests\Requests::request_multiple(
			$requests,
			array(
				'timeout'          => $timeout,
				'connect_timeout'  => $timeout,
				'useragent'        => $args['headers']['User-Agent'],
				'follow_redirects' => true,
				'redirects'        => 5,
				'verify'           => $args['sslverify'] ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : false,
				'verifyname'       => $args['sslverify'],
			)
		);

		foreach ( array_keys( $requests ) as $key ) {
			$response = isset( $responses[ $key ] ) ? $responses[ $key ] : null;

			if ( $response instanceof \WpOrg\Requests\Response ) {
				$response = ( new WP_HTTP_Requests_Response( $response ) )->to_array();
			} elseif ( $response instanceof Exception ) {
				$response = new WP_Error( 'http_request_failed', $response->getMessage() );
			} else {
				$response = new WP_Error( 'http_request_failed', __( 'No response.', 'content-revalidation-tracker' ) );
			}

			$results[ $key ] = content_revalidation_tracker_parse_response( $response );
		}
	}

	// Restore the caller's order.
	return array_replace( array_intersect_key( $paths, $results ), $results );
}

// ========== QUEUE, DISPATCH AND RETRIES ==========

/**
 * Request-scoped queue of paths to revalidate, de-duplicated by path.
 *
 * @param array|null $item  Item to add (keys: path, type, id, content_type, taxonomy, attempts).
 * @param bool       $flush Whether to empty the queue and return its items.
 * @return array Queued items.
 */
function content_revalidation_tracker_pending_queue( $item = null, $flush = false ) {
	static $queue = array();

	if ( null !== $item && ! isset( $queue[ $item['path'] ] ) ) {
		$queue[ $item['path'] ] = $item;
	}

	if ( $flush ) {
		$items = array_values( $queue );
		$queue = array();
		return $items;
	}

	return array_values( $queue );
}

/**
 * Queues a path for revalidation at the end of the current request.
 *
 * @param string $path    Path to revalidate.
 * @param array  $context Keys: type, id, content_type, taxonomy.
 * @return bool True if queued.
 */
function content_revalidation_tracker_revalidate_path( $path, $context ) {
	if ( '' === (string) $path ) {
		return false;
	}

	if ( ! content_revalidation_tracker_is_configured() ) {
		content_revalidation_tracker_log( 'Missing secret key or domain configuration' );
		return false;
	}

	$context = wp_parse_args(
		$context,
		array(
			'type'         => '',
			'id'           => 0,
			'content_type' => '',
			'taxonomy'     => '',
			'action'       => '',
		)
	);

	content_revalidation_tracker_pending_queue(
		array_merge(
			$context,
			array(
				'path'     => (string) $path,
				'attempts' => 0,
				'user_id'  => get_current_user_id(),
			)
		)
	);

	content_revalidation_tracker_log( "Revalidation queued for {$context['type']} #{$context['id']} (path: {$path})" );

	return true;
}

/**
 * Sends all queued revalidation requests. Runs on shutdown.
 *
 * @return void
 */
function content_revalidation_tracker_dispatch_queue() {
	$items = content_revalidation_tracker_pending_queue( null, true );

	if ( empty( $items ) ) {
		return;
	}

	// Release the browser/REST response first so editors and bulk actions never wait on the frontend.
	if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && apply_filters( 'content_revalidation_tracker_finish_request', true ) ) {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	content_revalidation_tracker_process_items( $items );
}
add_action( 'shutdown', 'content_revalidation_tracker_dispatch_queue', 1000 );

/**
 * Checks whether a failed request should be retried.
 *
 * @param array $result Result from content_revalidation_tracker_send_request().
 * @return bool
 */
function content_revalidation_tracker_is_retryable( $result ) {
	if ( 'error' === $result['status'] ) {
		return true;
	}

	$code = (int) $result['code'];

	return in_array( $code, array( 408, 425, 429 ), true ) || $code >= 500;
}

/**
 * Gets the delay before the next attempt.
 *
 * @param int $attempts Number of failed attempts so far.
 * @return int Delay in seconds.
 */
function content_revalidation_tracker_retry_delay( $attempts ) {
	$delays = array( 10, 60, 300 );

	return isset( $delays[ $attempts ] ) ? $delays[ $attempts ] : 300;
}

/**
 * Writes the outcome of a queued item to the activity log and debug log.
 *
 * @param array      $item    Queue item.
 * @param string     $status  Result status.
 * @param string     $message Message.
 * @param array|null $buffer  Optional. Collects the log entry instead of writing it immediately.
 * @return void
 */
function content_revalidation_tracker_record_result( $item, $status, $message, &$buffer = null ) {
	$message   = content_revalidation_tracker_redact( $message );
	$user_id   = isset( $item['user_id'] ) ? (int) $item['user_id'] : 0;
	$user_data = $user_id ? get_userdata( $user_id ) : false;
	$entry     = array(
		'time'         => current_time( 'mysql' ),
		'type'         => $item['type'],
		'id'           => $item['id'],
		'path'         => $item['path'],
		'content_type' => $item['content_type'],
		'taxonomy'     => ( 'term' === $item['type'] ) ? $item['taxonomy'] : 'N/A',
		'action'       => isset( $item['action'] ) ? (string) $item['action'] : '',
		'title'        => isset( $item['title'] ) ? substr( (string) $item['title'], 0, 150 ) : '',
		'user_id'      => $user_id,
		'user_name'    => $user_data ? $user_data->display_name : '',
		'result'       => (string) $status,
		'message'      => substr( $message, 0, 200 ),
	);

	if ( is_array( $buffer ) ) {
		$buffer[] = $entry;
	} else {
		content_revalidation_tracker_add_log_entry( $entry );
	}

	content_revalidation_tracker_log( "Revalidation {$status} for {$item['type']} #{$item['id']} (path: {$item['path']})" . ( '' !== $message ? ': ' . $message : '' ) );
}

/**
 * Sends queued items in parallel batches within a time budget; retryable
 * failures and items that did not fit in the budget go to the retry queue.
 *
 * @param array $items Queue items.
 * @return void
 */
function content_revalidation_tracker_process_items( $items ) {
	$start       = microtime( true );
	$time_limit  = (int) apply_filters( 'content_revalidation_tracker_batch_time_limit', 30 );
	$blocking    = (bool) apply_filters( 'content_revalidation_tracker_request_blocking', true );
	$timeout     = content_revalidation_tracker_get_request_timeout( $blocking );
	$batch_size  = $blocking ? content_revalidation_tracker_get_concurrency() : 1;
	$items       = array_values( $items );
	$total       = count( $items );
	$offset      = 0;
	$unreachable = false;
	$retry       = array();
	$succeeded   = array();
	$log         = array();

	while ( $offset < $total ) {
		// Defer (not fail) when the frontend is unreachable or the time budget would be exceeded.
		if ( $unreachable || ( microtime( true ) - $start + $timeout ) > $time_limit ) {
			$defer_reason = $unreachable
				? __( 'Frontend unreachable; deferred to the retry queue.', 'content-revalidation-tracker' )
				: __( 'Batch time budget reached; deferred to the retry queue.', 'content-revalidation-tracker' );

			foreach ( array_slice( $items, $offset ) as $item ) {
				$item['attempts'] = isset( $item['attempts'] ) ? (int) $item['attempts'] : 0;
				$delay            = content_revalidation_tracker_retry_delay( (int) $item['attempts'] );
				/* translators: 1: Deferral reason, 2: Seconds until the next attempt. */
				content_revalidation_tracker_record_result( $item, 'retry', sprintf( __( '%1$s Next attempt in %2$d seconds.', 'content-revalidation-tracker' ), $defer_reason, $delay ), $log );
				$retry[] = $item;
			}
			break;
		}

		$batch   = array_slice( $items, $offset, $batch_size );
		$offset += count( $batch );

		if ( $blocking ) {
			$results = content_revalidation_tracker_send_requests( wp_list_pluck( $batch, 'path' ), $timeout );
		} else {
			$results = array(
				content_revalidation_tracker_send_request(
					$batch[0]['path'],
					array(
						'blocking' => false,
						'timeout'  => $timeout,
					)
				),
			);
		}

		// The frontend is unreachable only when no request in the batch got an HTTP response.
		$unreachable = 'error' === $results[0]['status'] && count( array_unique( wp_list_pluck( $results, 'status' ) ) ) === 1;

		foreach ( $batch as $index => $item ) {
			$item['attempts'] = isset( $item['attempts'] ) ? (int) $item['attempts'] : 0;
			$result           = $results[ $index ];

			if ( 'not_configured' === $result['status'] ) {
				content_revalidation_tracker_log( 'Missing secret key or domain configuration' );
				content_revalidation_tracker_add_log_entries( $log );
				return;
			}

			if ( $result['success'] ) {
				content_revalidation_tracker_record_result( $item, $result['status'], $result['body'], $log );
				$succeeded[] = $item['path'];
				continue;
			}

			$reason = '' !== $result['error'] ? $result['error'] : 'HTTP ' . $result['status'];

			if ( ! content_revalidation_tracker_is_retryable( $result ) ) {
				content_revalidation_tracker_record_result( $item, $result['status'], '' !== $result['error'] ? $result['error'] : $result['body'], $log );
				continue;
			}

			++$item['attempts'];

			if ( $item['attempts'] >= 3 ) {
				/* translators: 1: Number of attempts, 2: Last error. */
				content_revalidation_tracker_record_result( $item, 'failed', sprintf( __( 'Gave up after %1$d attempts: %2$s', 'content-revalidation-tracker' ), $item['attempts'], $reason ), $log );
				continue;
			}

			content_revalidation_tracker_record_result(
				$item,
				'retry',
				/* translators: 1: Attempt number, 2: Error, 3: Seconds until the next attempt. */
				sprintf( __( 'Attempt %1$d failed (%2$s); retrying in %3$d seconds.', 'content-revalidation-tracker' ), $item['attempts'], $reason, content_revalidation_tracker_retry_delay( $item['attempts'] ) ),
				$log
			);
			$retry[] = $item;
		}
	}

	content_revalidation_tracker_add_log_entries( $log );

	if ( ! empty( $retry ) ) {
		content_revalidation_tracker_store_retries( $retry );
	}

	if ( ! empty( $succeeded ) ) {
		content_revalidation_tracker_remove_from_retry_queue( $succeeded );
	}
}

/**
 * Gets the retry queue.
 *
 * @return array Items keyed by path.
 */
function content_revalidation_tracker_get_retry_queue() {
	$queue = get_option( 'content_revalidation_tracker_retry_queue', array() );

	return is_array( $queue ) ? $queue : array();
}

/**
 * Gets the maximum number of paths kept in the retry queue.
 *
 * Paths that did not fit in a run's time budget wait in this queue too, so it must
 * hold a large bulk action (Bulk Edit/Trash of up to 999 posts, imports).
 *
 * @return int
 */
function content_revalidation_tracker_get_retry_queue_limit() {
	return max( 1, (int) apply_filters( 'content_revalidation_tracker_retry_queue_limit', 5000 ) );
}

/**
 * Adds items to the retry queue (de-duplicated by path, capped by
 * content_revalidation_tracker_get_retry_queue_limit()) and schedules processing.
 *
 * @param array $items Queue items.
 * @return void
 */
function content_revalidation_tracker_store_retries( $items ) {
	$queue = content_revalidation_tracker_get_retry_queue();
	$now   = time();

	foreach ( $items as $item ) {
		$path = $item['path'];

		if ( isset( $queue[ $path ]['attempts'] ) ) {
			$item['attempts'] = max( (int) $item['attempts'], (int) $queue[ $path ]['attempts'] );
		}

		$item['next_attempt'] = $now + content_revalidation_tracker_retry_delay( (int) $item['attempts'] );

		// Re-append so the newest items are kept when the queue is trimmed.
		unset( $queue[ $path ] );
		$queue[ $path ] = $item;
	}

	$overflow = count( $queue ) - content_revalidation_tracker_get_retry_queue_limit();
	if ( $overflow > 0 ) {
		$queue = array_slice( $queue, $overflow, null, true );
		content_revalidation_tracker_add_log_entry(
			array(
				'time'         => current_time( 'mysql' ),
				'type'         => 'queue',
				'id'           => 0,
				'path'         => '',
				'content_type' => 'N/A',
				'taxonomy'     => 'N/A',
				'result'       => 'dropped',
				/* translators: %d: Number of dropped paths. */
				'message'      => sprintf( __( 'Retry queue full: %d paths dropped; trigger a full frontend rebuild.', 'content-revalidation-tracker' ), $overflow ),
			)
		);
	}

	update_option( 'content_revalidation_tracker_retry_queue', $queue, false );
	content_revalidation_tracker_schedule_retry( $queue );
}

/**
 * Removes paths from the retry queue (e.g. after a fresh successful send).
 *
 * @param array $paths Paths.
 * @return void
 */
function content_revalidation_tracker_remove_from_retry_queue( $paths ) {
	$queue = content_revalidation_tracker_get_retry_queue();

	if ( empty( $queue ) ) {
		return;
	}

	$count = count( $queue );
	foreach ( $paths as $path ) {
		unset( $queue[ $path ] );
	}

	if ( count( $queue ) !== $count ) {
		update_option( 'content_revalidation_tracker_retry_queue', $queue, false );
		content_revalidation_tracker_schedule_retry( $queue );
	}
}

/**
 * Schedules (or clears) the retry cron event for the earliest due item.
 *
 * @param array $queue Retry queue.
 * @return void
 */
function content_revalidation_tracker_schedule_retry( $queue ) {
	$hook = 'content_revalidation_tracker_process_retry_queue';

	if ( empty( $queue ) ) {
		wp_clear_scheduled_hook( $hook );
		return;
	}

	$when = (int) min( wp_list_pluck( $queue, 'next_attempt' ) );
	$next = wp_next_scheduled( $hook );

	if ( $next && $next <= $when ) {
		return;
	}

	if ( $next ) {
		wp_unschedule_event( $next, $hook );
	}

	wp_schedule_single_event( $when, $hook );
}

/**
 * Processes due items from the retry queue. Runs via WP-Cron.
 *
 * @return void
 */
function content_revalidation_tracker_process_retry_queue() {
	$queue = content_revalidation_tracker_get_retry_queue();
	$now   = time();
	$due   = array();

	foreach ( $queue as $path => $item ) {
		if ( (int) $item['next_attempt'] <= $now ) {
			$due[] = $item;
			unset( $queue[ $path ] );
		}
	}

	update_option( 'content_revalidation_tracker_retry_queue', $queue, false );

	if ( ! empty( $due ) ) {
		content_revalidation_tracker_process_items( $due );
	}

	content_revalidation_tracker_schedule_retry( content_revalidation_tracker_get_retry_queue() );
}
add_action( 'content_revalidation_tracker_process_retry_queue', 'content_revalidation_tracker_process_retry_queue' );

/**
 * Appends an entry to the activity log (not autoloaded, capped by the log limit).
 *
 * @param array $entry Log entry.
 * @return void
 */
function content_revalidation_tracker_add_log_entry( $entry ) {
	content_revalidation_tracker_add_log_entries( array( $entry ) );
}

/**
 * Appends several entries to the activity log with a single option write.
 *
 * When a path is logged again, previous "retry" rows for that path are removed
 * so Activity shows one current retry state per path (matching the retry queue)
 * instead of stacking duplicate retry lines on each attempt.
 *
 * @param array $entries Log entries.
 * @return void
 */
function content_revalidation_tracker_add_log_entries( $entries ) {
	if ( empty( $entries ) ) {
		return;
	}

	$entries = array_values( $entries );

	$log = get_option( 'crt_last_revalidation', array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}

	$paths_updating = array();
	foreach ( $entries as $entry ) {
		if ( ! empty( $entry['path'] ) ) {
			$paths_updating[ (string) $entry['path'] ] = true;
		}
	}

	if ( ! empty( $paths_updating ) ) {
		$log = array_values(
			array_filter(
				$log,
				static function ( $entry ) use ( $paths_updating ) {
					if ( empty( $entry['path'] ) || empty( $paths_updating[ (string) $entry['path'] ] ) ) {
						return true;
					}

					return ! isset( $entry['result'] ) || 'retry' !== $entry['result'];
				}
			)
		);
	}

	$limit = absint( get_option( 'content_revalidation_tracker_log_limit', 10 ) );
	if ( $limit < 1 ) {
		$limit = 10;
	}
	$limit = min( $limit, 100 );

	$log = array_slice( array_merge( $log, $entries ), -$limit );

	update_option( 'crt_last_revalidation', $log, false );
}

// ========== REVALIDATION FUNCTION ==========

/**
 * Queues revalidation for a given content type and ID.
 *
 * The request is sent at the end of the current PHP request; its result is
 * recorded in the activity log.
 *
 * @param string $type     Content type ('post', 'user', or 'term').
 * @param int    $id       Content ID.
 * @param string $taxonomy Optional. Taxonomy name if type is 'term'.
 * @param string $action   Optional. Action label (e.g. 'create', 'update', 'delete').
 * @return bool True if the request was queued, false otherwise.
 */
function content_revalidation_tracker_trigger_revalidation( $type, $id, $taxonomy = '', $action = '' ) {
	if ( ! content_revalidation_tracker_is_configured() ) {
		content_revalidation_tracker_log( 'Missing secret key or domain configuration' );
		return false;
	}

	if ( 'post' === $type ) {
		$post = get_post( $id );
		if ( ! $post ) {
			content_revalidation_tracker_log( "Post #{$id} not found" );
			return false;
		}

		if ( ! content_revalidation_tracker_is_post_type_allowed( $post->post_type ) ) {
			content_revalidation_tracker_log( "Post #{$id} type '{$post->post_type}' not allowed for revalidation" );
			return false;
		}

		if ( ! in_array( $post->post_status, array( 'publish', 'trash' ), true ) ) {
			content_revalidation_tracker_log( "Post #{$id} status '{$post->post_status}' not eligible for revalidation" );
			return false;
		}

		$path         = content_revalidation_tracker_get_post_path( $post );
		$content_type = $post->post_type;
		$title        = get_the_title( $post );

	} elseif ( 'user' === $type ) {
		$user = get_userdata( $id );
		if ( ! $user ) {
			content_revalidation_tracker_log( "User #{$id} not found" );
			return false;
		}

		$path         = content_revalidation_tracker_get_user_path( $user );
		$content_type = 'user';
		$title        = $user->display_name;

	} elseif ( 'term' === $type ) {
		if ( empty( $taxonomy ) ) {
			content_revalidation_tracker_log( "Taxonomy not provided for term #{$id}" );
			return false;
		}

		if ( ! content_revalidation_tracker_is_taxonomy_allowed( $taxonomy ) ) {
			content_revalidation_tracker_log( "Taxonomy '{$taxonomy}' not allowed for revalidation" );
			return false;
		}

		$term = get_term( $id, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			content_revalidation_tracker_log( "Term #{$id} not found in taxonomy {$taxonomy}" );
			return false;
		}

		$path         = content_revalidation_tracker_get_term_path( $term );
		$content_type = $taxonomy;
		$title        = $term->name;

	} else {
		content_revalidation_tracker_log( "Invalid type: {$type}" );
		return false;
	}

	return content_revalidation_tracker_revalidate_path(
		$path,
		array(
			'type'         => $type,
			'id'           => (int) $id,
			'content_type' => $content_type,
			'taxonomy'     => ( 'term' === $type ) ? $taxonomy : '',
			'action'       => (string) $action,
			'title'        => isset( $title ) ? (string) $title : '',
		)
	);
}

/**
 * Writes debug messages (secret redacted) when WP_DEBUG is enabled: to debug.log
 * when WP_DEBUG_LOG is on, and as an admin notice for administrators.
 *
 * @param string $message The message.
 * @return void
 */
function content_revalidation_tracker_log( $message ) {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}

	$message = content_revalidation_tracker_redact( $message );

	if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
		error_log( '[CRT] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging only when WP_DEBUG_LOG is enabled.
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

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

// ========== UPGRADE & DEACTIVATION ==========

/**
 * Runs one-time data upgrades when the plugin version changes.
 *
 * @return void
 */
function content_revalidation_tracker_maybe_upgrade() {
	if ( CRT_VERSION === get_option( 'content_revalidation_tracker_version', '' ) ) {
		return;
	}

	// Remove request URLs (which contained the secret) from logs written by older versions.
	$log = get_option( 'crt_last_revalidation', null );
	if ( is_array( $log ) ) {
		$clean = array();
		foreach ( $log as $entry ) {
			if ( is_array( $entry ) ) {
				unset( $entry['url'] );
				$clean[] = $entry;
			}
		}
		delete_option( 'crt_last_revalidation' );
		add_option( 'crt_last_revalidation', $clean, '', false );
	}

	// Existing integrations keep the legacy ?secret= parameter until migrated; new installs use the header only.
	if ( false === get_option( 'content_revalidation_tracker_auth_mode', false ) ) {
		$configured = '' !== (string) get_option( 'content_revalidation_tracker_secret_key', '' );
		add_option( 'content_revalidation_tracker_auth_mode', $configured ? 'header_and_query' : 'header' );
	}

	update_option( 'content_revalidation_tracker_version', CRT_VERSION );
}
add_action( 'init', 'content_revalidation_tracker_maybe_upgrade' );

/**
 * Clears the retry queue and its cron event on deactivation.
 *
 * @return void
 */
function content_revalidation_tracker_deactivate() {
	wp_clear_scheduled_hook( 'content_revalidation_tracker_process_retry_queue' );
	delete_option( 'content_revalidation_tracker_retry_queue' );
}
register_deactivation_hook( CRT_PLUGIN_FILE, 'content_revalidation_tracker_deactivate' );

// ========== POST HOOKS ==========

/**
 * Builds the queue context for a post.
 *
 * @param WP_Post $post   Post.
 * @param string  $action Optional. Action label (e.g. 'publish', 'update', 'trash').
 * @return array Context.
 */
function content_revalidation_tracker_post_context( $post, $action = '' ) {
	return array(
		'type'         => 'post',
		'id'           => (int) $post->ID,
		'content_type' => $post->post_type,
		'taxonomy'     => '',
		'action'       => (string) $action,
		'title'        => get_the_title( $post ),
	);
}

/**
 * Remembers, per request, what happened to a post so the activity log can label
 * the revalidation (publish, update, trash or unpublish).
 *
 * @param int         $post_id Post ID.
 * @param string|null $action  Action to store, or null to read the stored value.
 * @return string Stored action, or '' when none was recorded.
 */
function content_revalidation_tracker_post_action( $post_id = 0, $action = null ) {
	static $actions = array();

	$post_id = (int) $post_id;

	if ( null !== $action ) {
		$actions[ $post_id ] = (string) $action;

		return (string) $action;
	}

	return isset( $actions[ $post_id ] ) ? $actions[ $post_id ] : '';
}

/**
 * Records the action behind a status change so later hooks (save_post,
 * post_updated) can label the activity log. Runs before those hooks fire.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Previous post status.
 * @param WP_Post $post       Post object.
 * @return void
 */
function content_revalidation_tracker_capture_post_action( $new_status, $old_status, $post ) {
	if ( ! $post instanceof WP_Post ) {
		return;
	}

	if ( 'publish' === $new_status ) {
		$action = ( 'publish' === $old_status ) ? 'update' : 'publish';
	} elseif ( 'trash' === $new_status ) {
		$action = 'trash';
	} elseif ( 'publish' === $old_status ) {
		$action = 'unpublish';
	} else {
		$action = '';
	}

	content_revalidation_tracker_post_action( $post->ID, $action );
}
add_action( 'transition_post_status', 'content_revalidation_tracker_capture_post_action', 10, 3 );

/**
 * Revalidates a published post after it is saved (priority 999, after meta is saved).
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Post object.
 * @return void
 */
function content_revalidation_tracker_on_post_save( $post_id, $post = null ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}

	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}

	if ( ! $post instanceof WP_Post ) {
		$post = get_post( $post_id );
	}

	if ( ! $post || 'publish' !== $post->post_status || ! content_revalidation_tracker_is_post_type_allowed( $post->post_type ) ) {
		return;
	}

	$action = content_revalidation_tracker_post_action( $post->ID );

	content_revalidation_tracker_revalidate_path(
		content_revalidation_tracker_get_post_path( $post ),
		content_revalidation_tracker_post_context( $post, '' !== $action ? $action : 'update' )
	);
}
add_action( 'save_post', 'content_revalidation_tracker_on_post_save', 999, 2 );

/**
 * Revalidates the previous URL of a published post when it is unpublished,
 * trashed, made private, or its slug/parent changes.
 *
 * @param int     $post_id     Post ID.
 * @param WP_Post $post_after  Post after the update.
 * @param WP_Post $post_before Post before the update.
 * @return void
 */
function content_revalidation_tracker_on_post_updated( $post_id, $post_after, $post_before ) {
	if ( ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post ) {
		return;
	}

	if ( wp_is_post_revision( $post_id ) || 'publish' !== $post_before->post_status ) {
		return;
	}

	if ( ! content_revalidation_tracker_is_post_type_allowed( $post_before->post_type ) ) {
		return;
	}

	$old_path = content_revalidation_tracker_get_post_path( $post_before );

	// Unchanged URL of a still-published post: the save_post handler covers it.
	if ( 'publish' === $post_after->post_status && content_revalidation_tracker_get_post_path( $post_after ) === $old_path ) {
		return;
	}

	// Still published but the URL changed: the slug/parent was renamed. Otherwise
	// fall back to what the status change was (trash or unpublish).
	if ( 'publish' === $post_after->post_status ) {
		$action = 'rename';
	} else {
		$captured = content_revalidation_tracker_post_action( $post_id );
		$action   = '' !== $captured ? $captured : 'unpublish';
	}

	content_revalidation_tracker_revalidate_path( $old_path, content_revalidation_tracker_post_context( $post_before, $action ) );
}
add_action( 'post_updated', 'content_revalidation_tracker_on_post_updated', 10, 3 );

/**
 * Handles post transition to trash.
 *
 * @deprecated 2.1.0 Trashing is handled by content_revalidation_tracker_on_post_updated().
 *
 * @param int $post_ID Post ID.
 * @return void
 */
function content_revalidation_tracker_on_post_trash( $post_ID ) {
	_deprecated_function( __FUNCTION__, '2.1.0', 'content_revalidation_tracker_on_post_updated' );

	if ( wp_is_post_revision( $post_ID ) ) {
		return;
	}

	content_revalidation_tracker_trigger_revalidation( 'post', $post_ID );
}

/**
 * Revalidates a published post that is deleted without going through the trash.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Post object.
 * @return void
 */
function content_revalidation_tracker_on_post_delete( $post_id, $post = null ) {
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}

	if ( ! $post instanceof WP_Post ) {
		$post = get_post( $post_id );
	}

	// Posts deleted from the trash were already revalidated when trashed.
	if ( ! $post || 'publish' !== $post->post_status || ! content_revalidation_tracker_is_post_type_allowed( $post->post_type ) ) {
		return;
	}

	content_revalidation_tracker_revalidate_path( content_revalidation_tracker_get_post_path( $post ), content_revalidation_tracker_post_context( $post, 'delete' ) );
}
add_action( 'before_delete_post', 'content_revalidation_tracker_on_post_delete', 10, 2 );

// ========== USER HOOKS ==========

/**
 * Checks whether a user has published content in the allowed post types.
 * Users without published posts have no author archive.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function content_revalidation_tracker_user_has_public_posts( $user_id ) {
	$types = content_revalidation_tracker_get_allowed_post_types();

	if ( empty( $types ) ) {
		return false;
	}

	return (int) count_user_posts( $user_id, $types, true ) > 0;
}

/**
 * Handles user profile updates and new user registration.
 *
 * When the nicename (author slug) changes, the old author URL is revalidated as well.
 *
 * @param int          $user_id       User ID.
 * @param WP_User|null $old_user_data User object before the update (profile_update only).
 * @return void
 */
function content_revalidation_tracker_on_user_update( $user_id, $old_user_data = null ) {
	if ( ! content_revalidation_tracker_user_has_public_posts( $user_id ) ) {
		return;
	}

	// profile_update passes the previous user object; user_register does not.
	$action = $old_user_data instanceof WP_User ? 'update' : 'create';

	content_revalidation_tracker_trigger_revalidation( 'user', $user_id, '', $action );

	if ( ! $old_user_data instanceof WP_User ) {
		return;
	}

	$old_path = content_revalidation_tracker_get_user_path( $old_user_data );
	$user     = get_userdata( $user_id );

	if ( '' !== $old_path && $user && $old_path !== content_revalidation_tracker_get_user_path( $user ) ) {
		content_revalidation_tracker_revalidate_path(
			$old_path,
			array(
				'type'         => 'user',
				'id'           => (int) $user_id,
				'content_type' => 'user',
				'action'       => 'rename',
				'title'        => $user->display_name,
			)
		);
	}
}
add_action( 'profile_update', 'content_revalidation_tracker_on_user_update', 10, 2 );
add_action( 'user_register', 'content_revalidation_tracker_on_user_update' );

/**
 * Handles user deletion (fires before the user's posts are removed or reassigned).
 *
 * @param int $user_id User ID.
 * @return void
 */
function content_revalidation_tracker_on_user_delete( $user_id ) {
	if ( ! content_revalidation_tracker_user_has_public_posts( $user_id ) ) {
		return;
	}

	content_revalidation_tracker_trigger_revalidation( 'user', $user_id, '', 'delete' );
}
add_action( 'delete_user', 'content_revalidation_tracker_on_user_delete' );

// ========== TAXONOMY HOOKS ==========

/**
 * Stores a term's path before it is edited, so a slug change can revalidate the old URL.
 *
 * @param int    $term_id  Term ID.
 * @param string $taxonomy Taxonomy slug.
 * @return void
 */
function content_revalidation_tracker_on_term_before_edit( $term_id, $taxonomy ) {
	if ( ! content_revalidation_tracker_is_taxonomy_allowed( $taxonomy ) ) {
		return;
	}

	$term = get_term( $term_id, $taxonomy );
	if ( $term instanceof WP_Term ) {
		content_revalidation_tracker_previous_term_path( $term_id, content_revalidation_tracker_get_term_path( $term ) );
	}
}
add_action( 'edit_terms', 'content_revalidation_tracker_on_term_before_edit', 10, 2 );

/**
 * Handles term creation and updates.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy slug.
 * @return void
 */
function content_revalidation_tracker_on_term_update( $term_id, $tt_id, $taxonomy ) {
	$action = ( 'created_term' === current_action() ) ? 'create' : 'update';

	content_revalidation_tracker_trigger_revalidation( 'term', $term_id, $taxonomy, $action );

	$old_path = content_revalidation_tracker_previous_term_path( $term_id );
	$term     = get_term( $term_id, $taxonomy );

	if ( '' !== $old_path && $term instanceof WP_Term && content_revalidation_tracker_get_term_path( $term ) !== $old_path ) {
		content_revalidation_tracker_revalidate_path(
			$old_path,
			array(
				'type'         => 'term',
				'id'           => (int) $term_id,
				'content_type' => $taxonomy,
				'taxonomy'     => $taxonomy,
				'action'       => 'rename',
				'title'        => $term->name,
			)
		);
	}
}
add_action( 'created_term', 'content_revalidation_tracker_on_term_update', 10, 3 );
add_action( 'edited_term', 'content_revalidation_tracker_on_term_update', 10, 3 );

/**
 * Handles term deletion. The term no longer exists in the database when this
 * fires, so the copy WordPress passes as $deleted_term is used.
 *
 * @param int     $term_id      Term ID.
 * @param int     $tt_id        Term taxonomy ID.
 * @param string  $taxonomy     Taxonomy slug.
 * @param WP_Term $deleted_term Copy of the deleted term.
 * @return void
 */
function content_revalidation_tracker_on_term_delete( $term_id, $tt_id, $taxonomy, $deleted_term = null ) {
	if ( ! $deleted_term instanceof WP_Term || ! content_revalidation_tracker_is_taxonomy_allowed( $taxonomy ) ) {
		return;
	}

	content_revalidation_tracker_revalidate_path(
		content_revalidation_tracker_get_term_path( $deleted_term ),
		array(
			'type'         => 'term',
			'id'           => (int) $term_id,
			'content_type' => $taxonomy,
			'taxonomy'     => $taxonomy,
			'action'       => 'delete',
			'title'        => $deleted_term->name,
		)
	);
}
add_action( 'delete_term', 'content_revalidation_tracker_on_term_delete', 10, 4 );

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
 * Prints an admin notice.
 *
 * @param string $type    Notice type (success, error, warning, info).
 * @param string $title   Bold title (plain text).
 * @param string $message Message (plain text).
 * @return void
 */
function content_revalidation_tracker_print_notice( $type, $title, $message ) {
	printf(
		'<div class="notice notice-%1$s is-dismissible"><p><strong>%2$s</strong> %3$s</p></div>',
		esc_attr( $type ),
		esc_html( $title ),
		esc_html( $message )
	);
}

/**
 * Handles the test-connection form (input is read and nonce-verified by the caller).
 *
 * @param string $test_path   Path to test.
 * @param bool   $header_only Whether to test header-only authentication.
 * @return void
 */
function content_revalidation_tracker_handle_test_request( $test_path, $header_only = false ) {
	if ( ! content_revalidation_tracker_is_configured() ) {
		content_revalidation_tracker_print_notice( 'error', __( 'Test failed:', 'content-revalidation-tracker' ), __( 'Set the Frontend Domain and Secret Key before testing.', 'content-revalidation-tracker' ) );
		return;
	}

	$args = array(
		'blocking' => true,
		'timeout'  => 30,
		'is_test'  => true,
	);
	if ( $header_only ) {
		$args['auth_mode'] = 'header';
	}

	$result = content_revalidation_tracker_send_request( $test_path, $args );

	if ( 'error' === $result['status'] ) {
		content_revalidation_tracker_print_notice( 'error', __( 'Test failed:', 'content-revalidation-tracker' ), $result['error'] );
		return;
	}

	if ( $result['success'] ) {
		content_revalidation_tracker_print_notice(
			'success',
			__( 'Test successful!', 'content-revalidation-tracker' ),
			/* translators: %s: The test path that was revalidated successfully. */
			sprintf( __( 'Path "%s" revalidated successfully.', 'content-revalidation-tracker' ), $test_path )
		);
		return;
	}

	echo '<div class="notice notice-warning is-dismissible"><p><strong>' .
		esc_html__( 'Test returned status:', 'content-revalidation-tracker' ) .
		'</strong> ' . esc_html( $result['code'] );
	if ( '' !== $result['error'] ) {
		echo '<br>' . esc_html( $result['error'] );
	}
	if ( '' !== $result['body'] ) {
		echo '<br><code>' . esc_html( $result['body'] ) . '</code>';
	}
	echo '</p></div>';
}

/**
 * Sanitizes a submitted prefix map, keeping only allowed keys and non-empty values.
 *
 * @param mixed $raw     Unslashed submitted map (key => prefix).
 * @param array $allowed Allowed keys (post types or taxonomies).
 * @return array Sanitized prefixes.
 */
function content_revalidation_tracker_sanitize_prefix_map( $raw, $allowed ) {
	$prefixes = array();

	if ( ! is_array( $raw ) ) {
		return $prefixes;
	}

	foreach ( $raw as $key => $prefix ) {
		$key = sanitize_key( $key );

		if ( ! is_string( $prefix ) || ! in_array( $key, $allowed, true ) ) {
			continue;
		}

		$prefix = content_revalidation_tracker_sanitize_prefix( $prefix );
		if ( '' !== $prefix ) {
			$prefixes[ $key ] = $prefix;
		}
	}

	return $prefixes;
}

/**
 * Enqueues the settings page assets.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function content_revalidation_tracker_admin_assets( $hook_suffix ) {
	if ( 'settings_page_content-revalidation-tracker' !== $hook_suffix ) {
		return;
	}

	$base = plugin_dir_url( CRT_PLUGIN_FILE ) . 'assets/';
	$dir  = plugin_dir_path( CRT_PLUGIN_FILE ) . 'assets/';

	// Version by file modification time so browsers never serve stale assets after an update.
	wp_enqueue_style( 'content-revalidation-tracker-admin', $base . 'admin.css', array( 'dashicons' ), CRT_VERSION . '.' . (int) filemtime( $dir . 'admin.css' ) );
	wp_enqueue_script( 'content-revalidation-tracker-admin', $base . 'admin.js', array(), CRT_VERSION . '.' . (int) filemtime( $dir . 'admin.js' ), true );
	wp_localize_script(
		'content-revalidation-tracker-admin',
		'crtAdmin',
		array(
			'i18n' => array(
				'copied'       => __( 'Copied!', 'content-revalidation-tracker' ),
				'copyFailed'   => __( 'Press Ctrl/Cmd+C to copy', 'content-revalidation-tracker' ),
				'show'         => __( 'Show', 'content-revalidation-tracker' ),
				'hide'         => __( 'Hide', 'content-revalidation-tracker' ),
				'generated'    => __( 'New secret generated. Save settings, then update the same value on your frontend.', 'content-revalidation-tracker' ),
				'confirmRegen' => __( 'Replace the current secret? Your frontend will reject requests until it uses the new value.', 'content-revalidation-tracker' ),
				'confirmClear' => __( 'Clear all activity log entries? This cannot be undone.', 'content-revalidation-tracker' ),
				'secretEmpty'  => __( 'No secret set: revalidation is off.', 'content-revalidation-tracker' ),
				/* translators: %d: number of characters. */
				'secretShort'  => __( 'Only %d characters: use at least 32 random characters.', 'content-revalidation-tracker' ),
				/* translators: %d: number of characters. */
				'secretGood'   => __( '%d characters: good length.', 'content-revalidation-tracker' ),
				'domainEmpty'  => __( 'No domain set: revalidation is off.', 'content-revalidation-tracker' ),
				'domainBad'    => __( 'Remove the query string (?) or fragment (#).', 'content-revalidation-tracker' ),
				'domainHttp'   => __( 'Plain http:// sends the secret unencrypted. Use https:// in production.', 'content-revalidation-tracker' ),
				'unsaved'      => __( 'You have unsaved changes.', 'content-revalidation-tracker' ),
				'noMatches'    => __( 'No entries match your filter.', 'content-revalidation-tracker' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'content_revalidation_tracker_admin_assets' );

/**
 * Adds a "Settings" link on the Plugins screen.
 *
 * @param array $links Plugin action links.
 * @return array
 */
function content_revalidation_tracker_action_links( $links ) {
	array_unshift(
		$links,
		sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'options-general.php?page=content-revalidation-tracker' ) ),
			esc_html__( 'Settings', 'content-revalidation-tracker' )
		)
	);

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( CRT_PLUGIN_FILE ), 'content_revalidation_tracker_action_links' );

/**
 * Classifies a logged result into success, retry, error or unknown.
 *
 * @param string $result Logged result (HTTP code, 'sent', 'retry', 'failed', 'error', 'dropped').
 * @return string
 */
function content_revalidation_tracker_classify_result( $result ) {
	$result = (string) $result;

	if ( '' === $result ) {
		return 'unknown';
	}

	if ( 'sent' === $result || preg_match( '/^2\d\d$/', $result ) ) {
		return 'success';
	}

	if ( 'retry' === $result ) {
		return 'retry';
	}

	return 'error';
}

/**
 * Formats a log time (site timezone, MySQL format) as "5 minutes ago".
 *
 * @param string $time Time string.
 * @return string
 */
function content_revalidation_tracker_time_ago( $time ) {
	$date = '' !== (string) $time ? date_create( (string) $time, wp_timezone() ) : false;

	if ( ! $date ) {
		return (string) $time;
	}

	$timestamp = $date->getTimestamp();

	if ( time() - $timestamp < 60 ) {
		return __( 'just now', 'content-revalidation-tracker' );
	}

	/* translators: %s: Human-readable time difference, e.g. "5 mins". */
	return sprintf( __( '%s ago', 'content-revalidation-tracker' ), human_time_diff( $timestamp, time() ) );
}

/**
 * Gets the edit link for the content a log entry refers to.
 *
 * @param array $log Log entry.
 * @return string URL or empty string.
 */
function content_revalidation_tracker_log_edit_link( $log ) {
	$id   = isset( $log['id'] ) ? (int) $log['id'] : 0;
	$type = isset( $log['type'] ) ? $log['type'] : '';

	if ( $id < 1 ) {
		return '';
	}

	if ( 'post' === $type ) {
		return (string) get_edit_post_link( $id, 'raw' );
	}

	if ( 'term' === $type && ! empty( $log['taxonomy'] ) && 'N/A' !== $log['taxonomy'] ) {
		$link = get_edit_term_link( $id, $log['taxonomy'] );
		return is_string( $link ) ? $link : '';
	}

	if ( 'user' === $type ) {
		return (string) get_edit_user_link( $id );
	}

	return '';
}

/**
 * Renders a status badge for a logged result.
 *
 * @param string $result Logged result.
 * @return void
 */
function content_revalidation_tracker_result_badge( $result ) {
	$result = (string) $result;
	$class  = content_revalidation_tracker_classify_result( $result );
	$labels = array(
		'success' => __( 'Success', 'content-revalidation-tracker' ),
		'retry'   => __( 'Retrying', 'content-revalidation-tracker' ),
		'error'   => __( 'Failed', 'content-revalidation-tracker' ),
		'unknown' => __( 'Not recorded', 'content-revalidation-tracker' ),
	);
	$detail = ( '' !== $result && 'retry' !== $result && 'failed' !== $result ) ? $result : '';

	printf(
		'<span class="crt-badge crt-badge--%1$s">%2$s%3$s</span>',
		esc_attr( $class ),
		esc_html( $labels[ $class ] ),
		'' !== $detail ? ' <span class="crt-badge__code">' . esc_html( $detail ) . '</span>' : ''
	);
}

/**
 * Maps an action key to a translated label.
 *
 * @param string $action Action key stored on the log entry.
 * @return string Human-readable label, or '' when unknown.
 */
function content_revalidation_tracker_action_label( $action ) {
	$labels = array(
		'publish'   => __( 'Published', 'content-revalidation-tracker' ),
		'update'    => __( 'Updated', 'content-revalidation-tracker' ),
		'create'    => __( 'Created', 'content-revalidation-tracker' ),
		'trash'     => __( 'Trashed', 'content-revalidation-tracker' ),
		'unpublish' => __( 'Unpublished', 'content-revalidation-tracker' ),
		'rename'    => __( 'Renamed', 'content-revalidation-tracker' ),
		'delete'    => __( 'Deleted', 'content-revalidation-tracker' ),
	);

	$action = (string) $action;

	return isset( $labels[ $action ] ) ? $labels[ $action ] : '';
}

/**
 * Renders a coloured badge for the action behind a revalidation.
 *
 * @param string $action Action key stored on the log entry.
 * @return void
 */
function content_revalidation_tracker_action_badge( $action ) {
	$label = content_revalidation_tracker_action_label( $action );

	if ( '' === $label ) {
		echo '<span class="crt-muted">&mdash;</span>';

		return;
	}

	$icons = array(
		'publish'   => 'dashicons-megaphone',
		'create'    => 'dashicons-plus-alt',
		'update'    => 'dashicons-edit',
		'rename'    => 'dashicons-tag',
		'trash'     => 'dashicons-trash',
		'unpublish' => 'dashicons-hidden',
		'delete'    => 'dashicons-no-alt',
	);
	$icon  = isset( $icons[ $action ] ) ? $icons[ $action ] : 'dashicons-marker';

	printf(
		'<span class="crt-badge crt-action crt-action--%1$s"><span class="dashicons %2$s" aria-hidden="true"></span>%3$s</span>',
		esc_attr( $action ),
		esc_attr( $icon ),
		esc_html( $label )
	);
}

/**
 * Returns a human-readable label for the content type of a log entry
 * (e.g. "Post", "Portfolio", "Category", "Author") instead of the raw slug.
 *
 * @param array $log Log entry.
 * @return string Label.
 */
function content_revalidation_tracker_type_label( $log ) {
	$type         = isset( $log['type'] ) ? (string) $log['type'] : '';
	$content_type = isset( $log['content_type'] ) ? (string) $log['content_type'] : '';

	if ( 'user' === $type ) {
		return __( 'Author', 'content-revalidation-tracker' );
	}

	if ( 'term' === $type ) {
		$taxonomy = taxonomy_exists( $content_type ) ? get_taxonomy( $content_type ) : false;
		if ( $taxonomy && isset( $taxonomy->labels->singular_name ) ) {
			return $taxonomy->labels->singular_name;
		}
	}

	if ( 'post' === $type || '' === $type ) {
		$post_type = post_type_exists( $content_type ) ? get_post_type_object( $content_type ) : false;
		if ( $post_type && isset( $post_type->labels->singular_name ) ) {
			return $post_type->labels->singular_name;
		}
	}

	// Fallback: prettify the raw slug ("trendy_pro_works" -> "Trendy Pro Works").
	return '' !== $content_type ? ucwords( str_replace( array( '_', '-' ), ' ', $content_type ) ) : __( 'Content', 'content-revalidation-tracker' );
}

/**
 * Turns a revalidation response body into a short, readable summary.
 *
 * The frontend returns JSON such as {"success":true,"message":"Revalidated
 * /path/ (paths: 6, tags: 4)."}; this surfaces the message, or a path/tag
 * count, rather than the raw payload. Non-JSON messages pass through.
 *
 * @param string $message Stored response body or error text.
 * @return string Readable summary ('' when there is nothing to show).
 */
function content_revalidation_tracker_format_message( $message ) {
	$message = trim( (string) $message );

	if ( '' === $message ) {
		return '';
	}

	if ( '{' === $message[0] || '[' === $message[0] ) {
		$data = json_decode( $message, true );
		if ( is_array( $data ) ) {
			if ( ! empty( $data['message'] ) && is_string( $data['message'] ) ) {
				if ( preg_match( '/\(([^)]*(?:paths|tags)[^)]*)\)/i', $data['message'], $m ) ) {
					return ucfirst( trim( $m[1] ) );
				}

				return $data['message'];
			}

			if ( isset( $data['revalidated'] ) ) {
				return $data['revalidated'] ? __( 'Revalidated', 'content-revalidation-tracker' ) : __( 'No change', 'content-revalidation-tracker' );
			}
		}
	}

	return $message;
}

/**
 * Renders the actor's avatar: a real profile photo when the user has one,
 * otherwise a neutral icon. The photo is requested with a 404 fallback so
 * Gravatar's generic placeholder never shows; a small script swaps a missing
 * photo for the icon.
 *
 * @param int    $user_id User ID (0 for automated/system changes).
 * @param string $name    Display name, used as the image alt text.
 * @return void
 */
function content_revalidation_tracker_user_avatar( $user_id, $name ) {
	$user_id = (int) $user_id;
	$url     = $user_id > 0 ? get_avatar_url( $user_id, array( 'size' => 40, 'default' => '404' ) ) : '';

	echo '<span class="crt-actor">';

	if ( '' !== $url ) {
		printf(
			'<img class="crt-avatar" src="%1$s" alt="%2$s" width="18" height="18" loading="lazy" data-crt-avatar>',
			esc_url( $url ),
			esc_attr( $name )
		);
	}

	echo '<span class="dashicons dashicons-admin-generic crt-actor__icon" aria-hidden="true"></span>';
	echo '</span>';
}

/**
 * Resolves the display name of the user who triggered a revalidation.
 *
 * Falls back to the stored snapshot (so deleted users still show), then to a
 * generic label for automated or unattributed changes (imports, cron, CLI).
 *
 * @param array $log Log entry.
 * @return string Display name, or '' when there is nothing to show.
 */
function content_revalidation_tracker_user_label( $log ) {
	$user_id = isset( $log['user_id'] ) ? (int) $log['user_id'] : 0;

	if ( $user_id > 0 ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			return $user->display_name;
		}

		if ( ! empty( $log['user_name'] ) ) {
			return (string) $log['user_name'];
		}

		/* translators: %d: WordPress user ID. */
		return sprintf( __( 'User #%d', 'content-revalidation-tracker' ), $user_id );
	}

	// Entries recorded before this field existed have no attribution at all.
	if ( ! isset( $log['user_id'] ) ) {
		return '';
	}

	return __( 'System', 'content-revalidation-tracker' );
}

/**
 * Renders the settings page.
 *
 * @return void
 */
function content_revalidation_tracker_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'content-revalidation-tracker' ) );
	}

	// Handle post type prefix updates.
	if ( isset( $_POST['update_post_type_prefixes'] ) && check_admin_referer( 'crt_post_type_prefixes' ) ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each key/value is sanitized by content_revalidation_tracker_sanitize_prefix_map().
		$raw_prefixes = isset( $_POST['crt_post_type_prefixes'] ) ? wp_unslash( $_POST['crt_post_type_prefixes'] ) : array();
		update_option(
			'content_revalidation_tracker_post_type_prefixes',
			content_revalidation_tracker_sanitize_prefix_map( $raw_prefixes, content_revalidation_tracker_get_allowed_post_types() )
		);
		content_revalidation_tracker_print_notice( 'success', __( 'Success!', 'content-revalidation-tracker' ), __( 'Post type prefixes updated.', 'content-revalidation-tracker' ) );
	}

	// Handle taxonomy prefix updates.
	if ( isset( $_POST['update_taxonomy_prefixes'] ) && check_admin_referer( 'crt_taxonomy_prefixes' ) ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each key/value is sanitized by content_revalidation_tracker_sanitize_prefix_map().
		$raw_prefixes = isset( $_POST['crt_taxonomy_prefixes'] ) ? wp_unslash( $_POST['crt_taxonomy_prefixes'] ) : array();
		update_option(
			'content_revalidation_tracker_taxonomy_prefixes',
			content_revalidation_tracker_sanitize_prefix_map( $raw_prefixes, content_revalidation_tracker_get_allowed_taxonomies() )
		);
		content_revalidation_tracker_print_notice( 'success', __( 'Success!', 'content-revalidation-tracker' ), __( 'Taxonomy prefixes updated.', 'content-revalidation-tracker' ) );
	}

	// Handle author prefix update.
	if ( isset( $_POST['update_author_prefix'] ) && check_admin_referer( 'crt_author_prefix' ) ) {
		$raw_prefix = isset( $_POST['crt_author_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['crt_author_prefix'] ) ) : '';
		update_option( 'content_revalidation_tracker_author_prefix', content_revalidation_tracker_sanitize_prefix( $raw_prefix ) );
		content_revalidation_tracker_print_notice( 'success', __( 'Success!', 'content-revalidation-tracker' ), __( 'Author prefix updated.', 'content-revalidation-tracker' ) );
	}

	// Handle log limit update.
	if ( isset( $_POST['update_log_limit'] ) && check_admin_referer( 'crt_log_limit' ) ) {
		$log_limit = isset( $_POST['crt_log_limit'] ) ? absint( $_POST['crt_log_limit'] ) : 10;
		$log_limit = min( 100, max( 1, $log_limit ) );

		update_option( 'content_revalidation_tracker_log_limit', $log_limit );

		content_revalidation_tracker_print_notice(
			'success',
			__( 'Success!', 'content-revalidation-tracker' ),
			// translators: %d: The new log limit number of entries.
			sprintf( __( 'Log limit updated to %d entries.', 'content-revalidation-tracker' ), $log_limit )
		);
	}

	// Handle clearing the activity log.
	if ( isset( $_POST['crt_clear_log'] ) && check_admin_referer( 'crt_clear_log' ) ) {
		update_option( 'crt_last_revalidation', array(), false );
		content_revalidation_tracker_print_notice( 'success', __( 'Success!', 'content-revalidation-tracker' ), __( 'Activity log cleared.', 'content-revalidation-tracker' ) );
	}

	// Handle "retry now" for the retry queue.
	if ( isset( $_POST['crt_retry_now'] ) && check_admin_referer( 'crt_retry_now' ) ) {
		$queue = content_revalidation_tracker_get_retry_queue();
		foreach ( $queue as $path => $item ) {
			$queue[ $path ]['next_attempt'] = 0;
		}
		update_option( 'content_revalidation_tracker_retry_queue', $queue, false );
		content_revalidation_tracker_process_retry_queue();
		content_revalidation_tracker_print_notice( 'info', __( 'Retry finished.', 'content-revalidation-tracker' ), __( 'See the activity log for the results.', 'content-revalidation-tracker' ) );
	}

	// Handle test revalidation.
	if ( isset( $_POST['test_revalidate'] ) && check_admin_referer( 'crt_test_revalidate' ) ) {
		content_revalidation_tracker_handle_test_request(
			sanitize_text_field( wp_unslash( $_POST['test_path'] ?? '/' ) ),
			! empty( $_POST['crt_test_header_only'] )
		);
	}

	$last_revalidations = get_option( 'crt_last_revalidation', array() );
	if ( ! is_array( $last_revalidations ) ) {
		$last_revalidations = array();
	}
	$last_revalidations = array_values( array_filter( array_reverse( $last_revalidations ), 'is_array' ) );

	$legacy_auth = 'header_and_query' === content_revalidation_tracker_get_auth_mode();
	$configured  = content_revalidation_tracker_is_configured();
	$domain      = (string) get_option( 'content_revalidation_tracker_domain', '' );
	$has_secret  = '' !== (string) get_option( 'content_revalidation_tracker_secret_key', '' );
	$ssl_on      = '1' === get_option( 'content_revalidation_tracker_sslverify', '1' );
	$retry_queue = content_revalidation_tracker_get_retry_queue();

	// Activity stats.
	$counts = array(
		'all'     => count( $last_revalidations ),
		'success' => 0,
		'retry'   => 0,
		'error'   => 0,
		'unknown' => 0,
	);
	foreach ( $last_revalidations as $log ) {
		++$counts[ content_revalidation_tracker_classify_result( isset( $log['result'] ) ? $log['result'] : '' ) ];
	}
	$finished     = $counts['success'] + $counts['error'];
	$success_rate = $finished > 0 ? (int) round( 100 * $counts['success'] / $finished ) : null;
	$latest       = isset( $last_revalidations[0] ) ? $last_revalidations[0] : null;
	$latest_class = $latest ? content_revalidation_tracker_classify_result( isset( $latest['result'] ) ? $latest['result'] : '' ) : '';

	// Overall status.
	if ( ! $configured ) {
		$status       = 'idle';
		$status_label = __( 'Not configured', 'content-revalidation-tracker' );
		$status_help  = __( 'Add your frontend domain and secret to start.', 'content-revalidation-tracker' );
	} elseif ( 'error' === $latest_class ) {
		$status       = 'error';
		$status_label = __( 'Needs attention', 'content-revalidation-tracker' );
		$status_help  = __( 'The last revalidation failed. Check the activity log.', 'content-revalidation-tracker' );
	} elseif ( ! empty( $retry_queue ) ) {
		$status       = 'warning';
		$status_label = __( 'Retrying', 'content-revalidation-tracker' );
		$status_help  = __( 'Some paths are waiting to be retried.', 'content-revalidation-tracker' );
	} else {
		$status       = 'success';
		$status_label = __( 'Active', 'content-revalidation-tracker' );
		$status_help  = __( 'Content changes are sent to your frontend automatically.', 'content-revalidation-tracker' );
	}

	$next_retry  = ! empty( $retry_queue ) ? (int) min( wp_list_pluck( $retry_queue, 'next_attempt' ) ) : 0;
	$type_icons  = array(
		'post'  => 'dashicons-admin-post',
		'term'  => 'dashicons-tag',
		'user'  => 'dashicons-admin-users',
		'queue' => 'dashicons-warning',
	);
	$frontend    = rtrim( $domain, '/' );
	$tabs        = array(
		'overview'   => array( __( 'Overview', 'content-revalidation-tracker' ), 'dashicons-dashboard' ),
		'connection' => array( __( 'Connection', 'content-revalidation-tracker' ), 'dashicons-admin-links' ),
		'mapping'    => array( __( 'URL Mapping', 'content-revalidation-tracker' ), 'dashicons-randomize' ),
		'activity'   => array( __( 'Activity', 'content-revalidation-tracker' ), 'dashicons-list-view' ),
		'system'     => array( __( 'System', 'content-revalidation-tracker' ), 'dashicons-info-outline' ),
	);
	?>
	<div class="wrap crt-wrap" id="crt-app">
		<header class="crt-header">
			<div class="crt-header__brand">
				<span class="crt-logo dashicons dashicons-update" aria-hidden="true"></span>
				<div>
					<h1 class="crt-title"><?php esc_html_e( 'Content Revalidation', 'content-revalidation-tracker' ); ?></h1>
					<p class="crt-subtitle"><?php esc_html_e( 'Keep your headless frontend fresh: pages refresh automatically when content changes.', 'content-revalidation-tracker' ); ?></p>
				</div>
			</div>
			<div class="crt-header__meta">
				<span class="crt-pill crt-pill--<?php echo esc_attr( $status ); ?>" title="<?php echo esc_attr( $status_help ); ?>">
					<span class="crt-dot" aria-hidden="true"></span><?php echo esc_html( $status_label ); ?>
				</span>
				<span class="crt-version">v<?php echo esc_html( CRT_VERSION ); ?></span>
			</div>
		</header>

		<hr class="wp-header-end">

		<?php if ( $legacy_auth ) : ?>
		<div class="crt-alert crt-alert--warning">
			<span class="dashicons dashicons-shield" aria-hidden="true"></span>
			<div>
				<strong><?php esc_html_e( 'Legacy query authentication is enabled.', 'content-revalidation-tracker' ); ?></strong>
				<p><?php esc_html_e( 'The secret is also sent in the request URL (?secret=), where proxies and access logs can record it. Update your frontend to read the X-Revalidate-Secret header, confirm with "Test header-only authentication" on the Connection tab, then set Authentication method to "Header only". Compatibility mode will be removed in version 3.0.0. See the plugin FAQ for the full migration steps.', 'content-revalidation-tracker' ); ?></p>
			</div>
		</div>
		<?php endif; ?>

		<nav class="crt-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Settings sections', 'content-revalidation-tracker' ); ?>">
			<?php foreach ( $tabs as $tab_id => $tab ) : ?>
			<a href="#<?php echo esc_attr( $tab_id ); ?>" class="crt-tab" role="tab" id="crt-tab-<?php echo esc_attr( $tab_id ); ?>" data-crt-tab="<?php echo esc_attr( $tab_id ); ?>" aria-controls="crt-panel-<?php echo esc_attr( $tab_id ); ?>">
				<span class="dashicons <?php echo esc_attr( $tab[1] ); ?>" aria-hidden="true"></span>
				<?php echo esc_html( $tab[0] ); ?>
				<?php if ( 'activity' === $tab_id && $counts['error'] > 0 ) : ?>
				<span class="crt-tab__count crt-tab__count--error"><?php echo esc_html( number_format_i18n( $counts['error'] ) ); ?></span>
				<?php elseif ( 'connection' === $tab_id && ! $configured ) : ?>
				<span class="crt-tab__count crt-tab__count--warning">!</span>
				<?php endif; ?>
			</a>
			<?php endforeach; ?>
		</nav>

		<?php // ================= OVERVIEW ================= ?>
		<section class="crt-panel" id="crt-panel-overview" data-crt-panel="overview" role="tabpanel" aria-labelledby="crt-tab-overview">
			<div class="crt-stats">
				<div class="crt-stat crt-stat--<?php echo esc_attr( $status ); ?>">
					<span class="crt-stat__label"><?php esc_html_e( 'Status', 'content-revalidation-tracker' ); ?></span>
					<span class="crt-stat__value"><?php echo esc_html( $status_label ); ?></span>
					<span class="crt-stat__help"><?php echo esc_html( $status_help ); ?></span>
				</div>
				<div class="crt-stat">
					<span class="crt-stat__label"><?php esc_html_e( 'Last revalidation', 'content-revalidation-tracker' ); ?></span>
					<?php if ( $latest ) : ?>
					<span class="crt-stat__value" title="<?php echo esc_attr( isset( $latest['time'] ) ? $latest['time'] : '' ); ?>"><?php echo esc_html( content_revalidation_tracker_time_ago( isset( $latest['time'] ) ? $latest['time'] : '' ) ); ?></span>
					<span class="crt-stat__help"><code><?php echo esc_html( isset( $latest['path'] ) && '' !== $latest['path'] ? $latest['path'] : '—' ); ?></code></span>
					<?php else : ?>
					<span class="crt-stat__value crt-muted">—</span>
					<span class="crt-stat__help"><?php esc_html_e( 'Nothing sent yet.', 'content-revalidation-tracker' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="crt-stat">
					<span class="crt-stat__label"><?php esc_html_e( 'Success rate', 'content-revalidation-tracker' ); ?></span>
					<span class="crt-stat__value"><?php echo null === $success_rate ? '—' : esc_html( $success_rate . '%' ); ?></span>
					<?php if ( null !== $success_rate ) : ?>
					<span class="crt-meter" aria-hidden="true"><span style="width: <?php echo esc_attr( $success_rate ); ?>%"></span></span>
					<?php endif; ?>
					<span class="crt-stat__help">
						<?php
						/* translators: %d: number of log entries. */
						echo esc_html( sprintf( _n( 'Across the last %d logged request', 'Across the last %d logged requests', $counts['all'], 'content-revalidation-tracker' ), $counts['all'] ) );
						?>
					</span>
				</div>
				<div class="crt-stat<?php echo ! empty( $retry_queue ) ? ' crt-stat--warning' : ''; ?>">
					<span class="crt-stat__label"><?php esc_html_e( 'Pending retries', 'content-revalidation-tracker' ); ?></span>
					<span class="crt-stat__value"><?php echo esc_html( number_format_i18n( count( $retry_queue ) ) ); ?></span>
					<span class="crt-stat__help">
						<?php
						if ( $next_retry ) {
							/* translators: %s: Human-readable time difference. */
							echo esc_html( $next_retry > time() ? sprintf( __( 'Next attempt in %s', 'content-revalidation-tracker' ), human_time_diff( time(), $next_retry ) ) : __( 'Next attempt is due now', 'content-revalidation-tracker' ) );
						} else {
							esc_html_e( 'Queue is empty.', 'content-revalidation-tracker' );
						}
						?>
					</span>
				</div>
			</div>

			<div class="crt-grid">
				<div class="crt-card">
					<?php if ( ! $configured ) : ?>
					<h2 class="crt-card__title"><?php esc_html_e( 'Get started', 'content-revalidation-tracker' ); ?></h2>
					<p class="crt-card__desc"><?php esc_html_e( 'Finish these steps to start revalidating your frontend automatically.', 'content-revalidation-tracker' ); ?></p>
					<?php else : ?>
					<h2 class="crt-card__title"><?php esc_html_e( 'Setup checklist', 'content-revalidation-tracker' ); ?></h2>
					<p class="crt-card__desc"><?php esc_html_e( 'Your connection is configured. Test it any time from the Connection tab.', 'content-revalidation-tracker' ); ?></p>
					<?php endif; ?>
					<ol class="crt-checklist">
						<li class="<?php echo '' !== $domain ? 'is-done' : ''; ?>">
							<span class="crt-checklist__icon dashicons <?php echo '' !== $domain ? 'dashicons-yes' : 'dashicons-marker'; ?>" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'Add your frontend domain', 'content-revalidation-tracker' ); ?></strong>
								<span><?php echo '' !== $domain ? esc_html( $domain ) : esc_html__( 'The site that serves your pages, e.g. https://example.com', 'content-revalidation-tracker' ); ?></span>
							</div>
						</li>
						<li class="<?php echo $has_secret ? 'is-done' : ''; ?>">
							<span class="crt-checklist__icon dashicons <?php echo $has_secret ? 'dashicons-yes' : 'dashicons-marker'; ?>" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'Set a shared secret', 'content-revalidation-tracker' ); ?></strong>
								<span><?php esc_html_e( 'The same value your /api/revalidate route checks.', 'content-revalidation-tracker' ); ?></span>
							</div>
						</li>
						<li class="<?php echo ( 'success' === $latest_class ) ? 'is-done' : ''; ?>">
							<span class="crt-checklist__icon dashicons <?php echo ( 'success' === $latest_class ) ? 'dashicons-yes' : 'dashicons-marker'; ?>" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'Send a successful request', 'content-revalidation-tracker' ); ?></strong>
								<span><?php esc_html_e( 'Use "Test connection", or update a post.', 'content-revalidation-tracker' ); ?></span>
							</div>
						</li>
					</ol>
					<a href="#connection" class="button button-primary" data-crt-goto="connection"><?php echo $configured ? esc_html__( 'Open connection settings', 'content-revalidation-tracker' ) : esc_html__( 'Configure connection', 'content-revalidation-tracker' ); ?></a>
				</div>

				<div class="crt-card">
					<h2 class="crt-card__title"><?php esc_html_e( 'How it works', 'content-revalidation-tracker' ); ?></h2>
					<p class="crt-card__desc"><?php esc_html_e( 'What happens each time content changes.', 'content-revalidation-tracker' ); ?></p>
					<ol class="crt-flow">
						<li><span class="dashicons dashicons-edit" aria-hidden="true"></span><span><?php esc_html_e( 'You publish, update or delete a post, term or author.', 'content-revalidation-tracker' ); ?></span></li>
						<li><span class="dashicons dashicons-randomize" aria-hidden="true"></span><span><?php esc_html_e( 'The plugin works out the page path using your URL mapping.', 'content-revalidation-tracker' ); ?></span></li>
						<li><span class="dashicons dashicons-upload" aria-hidden="true"></span><span>
							<?php
							printf(
								/* translators: %s: endpoint URL. */
								esc_html__( 'It sends a POST request to %s after the editor response is finished.', 'content-revalidation-tracker' ),
								'<code>' . esc_html( ( '' !== $frontend ? $frontend : 'https://example.com' ) . '/api/revalidate' ) . '</code>'
							);
							?>
						</span></li>
						<li><span class="dashicons dashicons-backup" aria-hidden="true"></span><span><?php esc_html_e( 'Failures are retried in the background, up to 3 times.', 'content-revalidation-tracker' ); ?></span></li>
					</ol>
				</div>
			</div>

			<div class="crt-card">
				<div class="crt-card__head">
					<h2 class="crt-card__title"><?php esc_html_e( 'Recent activity', 'content-revalidation-tracker' ); ?></h2>
					<?php if ( ! empty( $last_revalidations ) ) : ?>
					<a href="#activity" class="crt-link" data-crt-goto="activity"><?php esc_html_e( 'View all', 'content-revalidation-tracker' ); ?> &rarr;</a>
					<?php endif; ?>
				</div>
				<?php if ( empty( $last_revalidations ) ) : ?>
				<div class="crt-empty">
					<span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<p><?php esc_html_e( 'No revalidations recorded yet. Update a post, page, or taxonomy to see logs here.', 'content-revalidation-tracker' ); ?></p>
				</div>
				<?php else : ?>
				<ul class="crt-feed">
					<?php foreach ( array_slice( $last_revalidations, 0, 5 ) as $log ) : ?>
					<li>
						<span class="crt-feed__icon dashicons <?php echo esc_attr( isset( $log['type'], $type_icons[ $log['type'] ] ) ? $type_icons[ $log['type'] ] : 'dashicons-admin-generic' ); ?>" aria-hidden="true"></span>
						<div class="crt-feed__body">
							<?php
							$feed_title = isset( $log['title'] ) ? trim( (string) $log['title'] ) : '';
							$feed_main  = '' !== $feed_title ? $feed_title : ( isset( $log['path'] ) && '' !== $log['path'] ? $log['path'] : '—' );
							?>
							<strong class="crt-log-title"><?php echo esc_html( $feed_main ); ?></strong>
							<span class="crt-muted">
								<?php $feed_action = content_revalidation_tracker_action_label( isset( $log['action'] ) ? $log['action'] : '' ); ?><?php if ( '' !== $feed_action ) : ?><?php echo esc_html( $feed_action ); ?> &middot; <?php endif; ?><?php echo esc_html( content_revalidation_tracker_type_label( $log ) ); ?>
								&middot;
								<span title="<?php echo esc_attr( isset( $log['time'] ) ? $log['time'] : '' ); ?>"><?php echo esc_html( content_revalidation_tracker_time_ago( isset( $log['time'] ) ? $log['time'] : '' ) ); ?></span>
							</span>
						</div>
						<?php content_revalidation_tracker_result_badge( isset( $log['result'] ) ? $log['result'] : '' ); ?>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php endif; ?>
			</div>
		</section>

		<?php // ================= CONNECTION ================= ?>
		<section class="crt-panel" id="crt-panel-connection" data-crt-panel="connection" role="tabpanel" aria-labelledby="crt-tab-connection">
			<form method="post" action="options.php" class="crt-card" data-crt-dirty-check>
				<h2 class="crt-card__title"><?php esc_html_e( 'Frontend connection', 'content-revalidation-tracker' ); ?></h2>
				<p class="crt-card__desc"><?php esc_html_e( 'Configure your Frontend revalidation endpoint. The plugin will automatically trigger revalidation when posts, terms, or users are updated.', 'content-revalidation-tracker' ); ?></p>
				<?php settings_fields( 'content_revalidation_tracker_settings' ); ?>

				<div class="crt-field">
					<label class="crt-field__label" for="crt-domain"><?php esc_html_e( 'Frontend Domain', 'content-revalidation-tracker' ); ?></label>
					<div class="crt-field__control"><?php content_revalidation_tracker_domain_render(); ?></div>
				</div>
				<div class="crt-field">
					<label class="crt-field__label" for="crt-secret"><?php esc_html_e( 'Secret Key', 'content-revalidation-tracker' ); ?></label>
					<div class="crt-field__control"><?php content_revalidation_tracker_secret_key_render(); ?></div>
				</div>
				<div class="crt-field">
					<span class="crt-field__label"><?php esc_html_e( 'Authentication method', 'content-revalidation-tracker' ); ?></span>
					<div class="crt-field__control"><?php content_revalidation_tracker_auth_mode_render(); ?></div>
				</div>
				<div class="crt-field">
					<span class="crt-field__label"><?php esc_html_e( 'SSL Verification', 'content-revalidation-tracker' ); ?></span>
					<div class="crt-field__control"><?php content_revalidation_tracker_sslverify_render(); ?></div>
				</div>

				<div class="crt-card__footer">
					<?php submit_button( __( 'Save Settings', 'content-revalidation-tracker' ), 'primary', 'submit', false ); ?>
					<span class="crt-dirty-hint" hidden><?php esc_html_e( 'Unsaved changes', 'content-revalidation-tracker' ); ?></span>
				</div>
			</form>

			<div class="crt-grid">
				<div class="crt-card">
					<h2 class="crt-card__title"><?php esc_html_e( 'Test connection', 'content-revalidation-tracker' ); ?></h2>
					<p class="crt-card__desc"><?php esc_html_e( 'Send a real revalidation request for one path and see the response.', 'content-revalidation-tracker' ); ?></p>
					<?php if ( ! $configured ) : ?>
					<p class="crt-inline-note crt-inline-note--warning"><?php esc_html_e( 'Set the Frontend Domain and Secret Key before testing.', 'content-revalidation-tracker' ); ?></p>
					<?php endif; ?>
					<form method="post" action="#connection">
						<?php wp_nonce_field( 'crt_test_revalidate' ); ?>
						<div class="crt-input-group">
							<span class="crt-input-group__prefix"><?php echo esc_html( '' !== $frontend ? wp_parse_url( $frontend, PHP_URL_HOST ) : 'example.com' ); ?></span>
							<input type="text" name="test_path" value="/" class="crt-input" placeholder="/your-path/" aria-label="<?php esc_attr_e( 'Path to test', 'content-revalidation-tracker' ); ?>">
							<button type="submit" name="test_revalidate" value="1" class="button button-secondary" <?php disabled( ! $configured ); ?>>
								<span class="dashicons dashicons-controls-play" aria-hidden="true"></span><?php esc_html_e( 'Test Path', 'content-revalidation-tracker' ); ?>
							</button>
						</div>
						<?php if ( $legacy_auth ) : ?>
						<label class="crt-check">
							<input type="checkbox" name="crt_test_header_only" value="1">
							<?php esc_html_e( 'Test header-only authentication (does not change the live setting)', 'content-revalidation-tracker' ); ?>
						</label>
						<?php endif; ?>
					</form>
				</div>

				<div class="crt-card">
					<h2 class="crt-card__title"><?php esc_html_e( 'Example API Calls', 'content-revalidation-tracker' ); ?></h2>
					<p class="crt-card__desc"><?php esc_html_e( 'This is the request your frontend receives. The secret is masked.', 'content-revalidation-tracker' ); ?></p>
					<?php content_revalidation_tracker_instruction_field_callback(); ?>
				</div>
			</div>
		</section>

		<?php // ================= URL MAPPING ================= ?>
		<section class="crt-panel" id="crt-panel-mapping" data-crt-panel="mapping" role="tabpanel" aria-labelledby="crt-tab-mapping">
			<form method="post" action="#mapping" class="crt-card" data-crt-dirty-check>
				<?php wp_nonce_field( 'crt_post_type_prefixes' ); ?>
				<h2 class="crt-card__title"><?php esc_html_e( 'Custom Post Type Prefixes', 'content-revalidation-tracker' ); ?></h2>
				<p class="crt-card__desc"><?php esc_html_e( 'If your frontend framework uses different URL prefixes than WordPress, configure them here:', 'content-revalidation-tracker' ); ?></p>

				<div class="crt-table-wrap">
				<table class="crt-table crt-table--map">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Post Type', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'WordPress Path', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Frontend Prefix', 'content-revalidation-tracker' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$saved_prefixes = content_revalidation_tracker_get_post_type_prefixes();

						foreach ( content_revalidation_tracker_get_allowed_post_types() as $post_type ) {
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

							$wp_path = '';
							if ( ! empty( $sample_posts ) ) {
								$wp_path = content_revalidation_tracker_get_relative_path( get_permalink( $sample_posts[0] ) );
							}

							$current_prefix = isset( $saved_prefixes[ $post_type ] ) ? $saved_prefixes[ $post_type ] : '';
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( $post_type_obj->labels->name ); ?></strong>
									<code class="crt-slug"><?php echo esc_html( $post_type ); ?></code>
								</td>
								<td>
									<?php if ( '' !== $wp_path ) : ?>
									<code><?php echo esc_html( $wp_path ); ?></code>
									<?php else : ?>
									<span class="crt-muted"><?php esc_html_e( 'No published items yet', 'content-revalidation-tracker' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<div class="crt-prefix">
										<input type="text"
												name="crt_post_type_prefixes[<?php echo esc_attr( $post_type ); ?>]"
												value="<?php echo esc_attr( $current_prefix ); ?>"
												class="crt-input"
												data-crt-prefix
												data-crt-default="<?php esc_attr_e( 'WordPress path', 'content-revalidation-tracker' ); ?>"
												<?php /* translators: %s: example post type slug */ ?>
												placeholder="<?php echo esc_attr( sprintf( __( 'e.g., %s', 'content-revalidation-tracker' ), $post_type ) ); ?>"
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: post type label */ __( 'Frontend prefix for %s', 'content-revalidation-tracker' ), $post_type_obj->labels->name ) ); ?>" />
									</div>
									<span class="crt-preview" data-crt-preview>
										<?php
										if ( '/' === $current_prefix ) {
											echo esc_html( '/[slug]/' );
										} elseif ( '' !== $current_prefix ) {
											echo esc_html( '/' . trim( $current_prefix, '/' ) . '/[slug]/' );
										} else {
											esc_html_e( 'WordPress path', 'content-revalidation-tracker' );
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
				</div>

				<div class="crt-card__footer">
					<button type="submit" name="update_post_type_prefixes" value="1" class="button button-primary"><?php esc_html_e( 'Update Prefixes', 'content-revalidation-tracker' ); ?></button>
					<span class="crt-dirty-hint" hidden><?php esc_html_e( 'Unsaved changes', 'content-revalidation-tracker' ); ?></span>
				</div>
			</form>

			<form method="post" action="#mapping" class="crt-card" data-crt-dirty-check>
				<?php wp_nonce_field( 'crt_taxonomy_prefixes' ); ?>
				<h2 class="crt-card__title"><?php esc_html_e( 'Taxonomy Prefixes (Categories & Tags)', 'content-revalidation-tracker' ); ?></h2>
				<p class="crt-card__desc">
					<?php esc_html_e( 'By default, taxonomies use just the slug: /[slug]/', 'content-revalidation-tracker' ); ?>
					<?php esc_html_e( 'Configure custom URL prefixes only if your Frontend uses different paths:', 'content-revalidation-tracker' ); ?>
				</p>

				<div class="crt-table-wrap">
				<table class="crt-table crt-table--map">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Taxonomy', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Default Path', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Custom Prefix (Optional)', 'content-revalidation-tracker' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$saved_tax_prefixes = content_revalidation_tracker_get_taxonomy_prefixes();

						foreach ( content_revalidation_tracker_get_allowed_taxonomies() as $taxonomy ) {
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

							$default_path = '';
							if ( ! empty( $sample_terms ) && ! is_wp_error( $sample_terms ) ) {
								$default_path = '/' . $sample_terms[0]->slug . '/';
							}

							$current_prefix = isset( $saved_tax_prefixes[ $taxonomy ] ) ? $saved_tax_prefixes[ $taxonomy ] : '';
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( $tax_obj->labels->name ); ?></strong>
									<code class="crt-slug"><?php echo esc_html( $taxonomy ); ?></code>
								</td>
								<td>
									<?php if ( '' !== $default_path ) : ?>
									<code><?php echo esc_html( $default_path ); ?></code>
									<?php else : ?>
									<span class="crt-muted"><?php esc_html_e( 'No terms yet', 'content-revalidation-tracker' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<div class="crt-prefix">
										<input type="text"
												name="crt_taxonomy_prefixes[<?php echo esc_attr( $taxonomy ); ?>]"
												value="<?php echo esc_attr( $current_prefix ); ?>"
												class="crt-input"
												data-crt-prefix
												data-crt-default="/[slug]/"
												placeholder="<?php esc_attr_e( 'Leave empty for /[slug]/', 'content-revalidation-tracker' ); ?>"
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: taxonomy label */ __( 'Custom prefix for %s', 'content-revalidation-tracker' ), $tax_obj->labels->name ) ); ?>" />
									</div>
									<span class="crt-preview" data-crt-preview>
										<?php echo esc_html( '' !== trim( (string) $current_prefix, '/' ) ? '/' . trim( $current_prefix, '/' ) . '/[slug]/' : '/[slug]/' ); ?>
									</span>
								</td>
							</tr>
							<?php
						}
						?>
					</tbody>
				</table>
				</div>

				<div class="crt-card__footer">
					<button type="submit" name="update_taxonomy_prefixes" value="1" class="button button-primary"><?php esc_html_e( 'Update Taxonomy Prefixes', 'content-revalidation-tracker' ); ?></button>
					<span class="crt-dirty-hint" hidden><?php esc_html_e( 'Unsaved changes', 'content-revalidation-tracker' ); ?></span>
				</div>
			</form>

			<form method="post" action="#mapping" class="crt-card" data-crt-dirty-check>
				<?php wp_nonce_field( 'crt_author_prefix' ); ?>
				<h2 class="crt-card__title"><?php esc_html_e( 'Author Archive Prefix', 'content-revalidation-tracker' ); ?></h2>
				<p class="crt-card__desc">
					<?php esc_html_e( 'By default, author archives use: /author/[slug]/', 'content-revalidation-tracker' ); ?>
					<?php esc_html_e( 'Configure a custom URL prefix only if your Frontend uses a different path:', 'content-revalidation-tracker' ); ?>
				</p>

				<?php
				$current_author_prefix = (string) get_option( 'content_revalidation_tracker_author_prefix', '' );

				// Sample author (with published posts) to show the WordPress path.
				$sample_author_path = '';
				$sample_authors     = get_users(
					array(
						'has_published_posts' => content_revalidation_tracker_get_allowed_post_types(),
						'number'              => 1,
						'fields'              => array( 'ID' ),
					)
				);
				if ( ! empty( $sample_authors ) ) {
					$sample_author_path = content_revalidation_tracker_get_relative_path( get_author_posts_url( (int) $sample_authors[0]->ID ) );
				}
				?>

				<div class="crt-table-wrap">
				<table class="crt-table crt-table--map">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Archive', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'WordPress Path', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Custom Prefix (Optional)', 'content-revalidation-tracker' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td>
								<strong><?php esc_html_e( 'Authors', 'content-revalidation-tracker' ); ?></strong>
								<code class="crt-slug">author</code>
							</td>
							<td>
								<?php if ( '' !== $sample_author_path ) : ?>
								<code><?php echo esc_html( $sample_author_path ); ?></code>
								<?php else : ?>
								<span class="crt-muted"><?php esc_html_e( 'No authors with published posts yet', 'content-revalidation-tracker' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<div class="crt-prefix">
									<input type="text"
											name="crt_author_prefix"
											value="<?php echo esc_attr( $current_author_prefix ); ?>"
											class="crt-input"
											data-crt-prefix
											data-crt-default="/author/[slug]/"
											placeholder="<?php esc_attr_e( 'Leave empty for /author/[slug]/', 'content-revalidation-tracker' ); ?>"
											aria-label="<?php esc_attr_e( 'Custom prefix for author archives', 'content-revalidation-tracker' ); ?>" />
								</div>
								<span class="crt-preview" data-crt-preview>
									<?php echo esc_html( '' !== trim( (string) $current_author_prefix, '/' ) ? '/' . trim( $current_author_prefix, '/' ) . '/[slug]/' : '/author/[slug]/' ); ?>
								</span>
							</td>
						</tr>
					</tbody>
				</table>
				</div>

				<div class="crt-card__footer">
					<button type="submit" name="update_author_prefix" value="1" class="button button-primary"><?php esc_html_e( 'Update Author Prefix', 'content-revalidation-tracker' ); ?></button>
					<span class="crt-dirty-hint" hidden><?php esc_html_e( 'Unsaved changes', 'content-revalidation-tracker' ); ?></span>
				</div>
			</form>
		</section>

		<?php // ================= ACTIVITY ================= ?>
		<section class="crt-panel" id="crt-panel-activity" data-crt-panel="activity" role="tabpanel" aria-labelledby="crt-tab-activity">
			<?php if ( ! empty( $retry_queue ) ) : ?>
			<div class="crt-card crt-card--warning">
				<div class="crt-card__head">
					<div>
						<h2 class="crt-card__title"><?php esc_html_e( 'Retry queue', 'content-revalidation-tracker' ); ?></h2>
						<p class="crt-card__desc"><?php esc_html_e( 'These paths failed, or were waiting their turn after a large bulk action, and will be sent automatically by WP-Cron.', 'content-revalidation-tracker' ); ?></p>
					</div>
					<form method="post" action="#activity">
						<?php wp_nonce_field( 'crt_retry_now' ); ?>
						<button type="submit" name="crt_retry_now" value="1" class="button"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Retry now', 'content-revalidation-tracker' ); ?></button>
					</form>
				</div>
				<div class="crt-table-wrap">
				<table class="crt-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Path', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Content Type', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Attempts', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Next attempt', 'content-revalidation-tracker' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( array_slice( $retry_queue, 0, 100 ) as $item ) : ?>
						<tr>
							<td><code><?php echo esc_html( isset( $item['path'] ) ? $item['path'] : '' ); ?></code></td>
							<td><?php echo esc_html( isset( $item['content_type'] ) ? $item['content_type'] : '' ); ?></td>
							<td><?php echo esc_html( isset( $item['attempts'] ) ? (int) $item['attempts'] . ' / 3' : '' ); ?></td>
							<td>
								<?php
								$crt_next = isset( $item['next_attempt'] ) ? (int) $item['next_attempt'] : 0;
								/* translators: %s: Human-readable time difference. */
								echo esc_html( $crt_next > time() ? sprintf( __( 'in %s', 'content-revalidation-tracker' ), human_time_diff( time(), $crt_next ) ) : __( 'due now', 'content-revalidation-tracker' ) );
								?>
							</td>
						</tr>
						<?php endforeach; ?>
						<?php if ( count( $retry_queue ) > 100 ) : ?>
						<tr>
							<td colspan="4">
								<?php
								/* translators: %s: Number of paths not shown. */
								echo esc_html( sprintf( __( '…and %s more.', 'content-revalidation-tracker' ), number_format_i18n( count( $retry_queue ) - 100 ) ) );
								?>
							</td>
						</tr>
						<?php endif; ?>
					</tbody>
				</table>
				</div>
			</div>
			<?php endif; ?>

			<div class="crt-card">
				<div class="crt-card__head">
					<h2 class="crt-card__title"><?php esc_html_e( 'Recent Revalidations', 'content-revalidation-tracker' ); ?></h2>
				</div>

				<?php if ( empty( $last_revalidations ) ) : ?>
				<div class="crt-empty">
					<span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<p><?php esc_html_e( 'No revalidations recorded yet. Update a post, page, or taxonomy to see logs here.', 'content-revalidation-tracker' ); ?></p>
				</div>
				<?php else : ?>
				<div class="crt-toolbar">
					<div class="crt-filters" role="group" aria-label="<?php esc_attr_e( 'Filter by result', 'content-revalidation-tracker' ); ?>">
						<?php
						$crt_filters = array(
							'all'     => __( 'All', 'content-revalidation-tracker' ),
							'success' => __( 'Success', 'content-revalidation-tracker' ),
							'error'   => __( 'Failed', 'content-revalidation-tracker' ),
							'retry'   => __( 'Retrying', 'content-revalidation-tracker' ),
						);
						foreach ( $crt_filters as $filter_id => $filter_label ) :
							?>
						<button type="button" class="crt-chip<?php echo 'all' === $filter_id ? ' is-active' : ''; ?>" data-crt-filter="<?php echo esc_attr( $filter_id ); ?>" aria-pressed="<?php echo 'all' === $filter_id ? 'true' : 'false'; ?>">
							<?php echo esc_html( $filter_label ); ?>
							<span class="crt-chip__count"><?php echo esc_html( number_format_i18n( $counts[ $filter_id ] ) ); ?></span>
						</button>
						<?php endforeach; ?>
					</div>
					<label class="crt-search">
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php esc_html_e( 'Search activity', 'content-revalidation-tracker' ); ?></span>
						<input type="search" class="crt-input" placeholder="<?php esc_attr_e( 'Search path, type or message…', 'content-revalidation-tracker' ); ?>" data-crt-search>
					</label>
				</div>

				<div class="crt-table-wrap">
				<table class="crt-table crt-table--log" data-crt-log>
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Content', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Action', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Path', 'content-revalidation-tracker' ); ?></th>
							<th><?php esc_html_e( 'Result', 'content-revalidation-tracker' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $last_revalidations as $log ) : ?>
							<?php
							$log_result  = isset( $log['result'] ) ? (string) $log['result'] : '';
							$log_type    = isset( $log['type'] ) ? (string) $log['type'] : '';
							$log_content = isset( $log['content_type'] ) ? $log['content_type'] : ( isset( $log['post_type'] ) ? $log['post_type'] : 'N/A' );
							$log_path    = isset( $log['path'] ) ? (string) $log['path'] : '';
							$log_time    = isset( $log['time'] ) ? (string) $log['time'] : '';
							$log_message = isset( $log['message'] ) ? (string) $log['message'] : '';
							$edit_link   = content_revalidation_tracker_log_edit_link( $log );
							$log_action  = isset( $log['action'] ) ? (string) $log['action'] : '';
							$log_user    = content_revalidation_tracker_user_label( $log );
							$log_title   = isset( $log['title'] ) ? trim( (string) $log['title'] ) : '';
							$log_label   = content_revalidation_tracker_type_label( $log );
							$log_summary = content_revalidation_tracker_format_message( $log_message );
							?>
						<tr data-crt-status="<?php echo esc_attr( content_revalidation_tracker_classify_result( $log_result ) ); ?>"
							data-crt-text="<?php echo esc_attr( strtolower( implode( ' ', array( $log_type, $log_content, $log_label, $log_title, $log_action, content_revalidation_tracker_action_label( $log_action ), $log_user, $log_path, $log_result, $log_message, isset( $log['id'] ) ? '#' . $log['id'] : '' ) ) ) ); ?>">
							<td class="crt-nowrap">
								<span title="<?php echo esc_attr( $log_time ); ?>"><?php echo esc_html( content_revalidation_tracker_time_ago( $log_time ) ); ?></span>
								<span class="crt-sub"><?php echo esc_html( $log_time ); ?></span>
							</td>
							<td>
								<span class="crt-type">
									<span class="crt-type__icon dashicons <?php echo esc_attr( isset( $type_icons[ $log_type ] ) ? $type_icons[ $log_type ] : 'dashicons-admin-generic' ); ?>" aria-hidden="true"></span>
									<span class="crt-type__body">
										<strong class="crt-log-title"><?php echo esc_html( '' !== $log_title ? $log_title : $log_label ); ?></strong>
										<span class="crt-sub">
											<?php if ( '' !== $log_title ) : ?>
											<span class="crt-pill crt-pill--type"><?php echo esc_html( $log_label ); ?></span>
											<?php endif; ?>
											<?php if ( ! empty( $log['id'] ) ) : ?>
												<?php if ( $edit_link ) : ?>
												<a href="<?php echo esc_url( $edit_link ); ?>">#<?php echo esc_html( $log['id'] ); ?></a>
												<?php else : ?>
												#<?php echo esc_html( $log['id'] ); ?>
												<?php endif; ?>
											<?php endif; ?>
										</span>
									</span>
								</span>
							</td>
							<td>
								<?php content_revalidation_tracker_action_badge( $log_action ); ?>
								<?php if ( '' !== $log_user ) : ?>
								<span class="crt-sub crt-by">
									<?php content_revalidation_tracker_user_avatar( isset( $log['user_id'] ) ? $log['user_id'] : 0, $log_user ); ?>
									<?php echo esc_html( $log_user ); ?>
								</span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( '' !== $log_path ) : ?>
								<code><?php echo esc_html( $log_path ); ?></code>
									<?php if ( '' !== $frontend ) : ?>
									<a class="crt-icon-link" href="<?php echo esc_url( $frontend . $log_path ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Open on frontend', 'content-revalidation-tracker' ); ?>"><span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Open on frontend (opens in a new tab)', 'content-revalidation-tracker' ); ?></span></a>
									<?php endif; ?>
								<?php else : ?>
								<span class="crt-muted">—</span>
								<?php endif; ?>
							</td>
							<td>
								<?php content_revalidation_tracker_result_badge( $log_result ); ?>
								<?php if ( '' !== $log_summary ) : ?>
								<span class="crt-sub crt-message" title="<?php echo esc_attr( $log_message ); ?>"><?php echo esc_html( $log_summary ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
						<?php endforeach; ?>
						<tr class="crt-no-match" hidden><td colspan="5"><?php esc_html_e( 'No entries match your filter.', 'content-revalidation-tracker' ); ?></td></tr>
					</tbody>
				</table>
				</div>
				<?php endif; ?>

				<div class="crt-card__footer crt-card__footer--split">
					<form method="post" action="#activity" class="crt-inline-form">
						<?php wp_nonce_field( 'crt_log_limit' ); ?>
						<label for="crt_log_limit"><?php esc_html_e( 'Number of entries to store:', 'content-revalidation-tracker' ); ?></label>
						<select name="crt_log_limit" id="crt_log_limit">
							<?php
							$current_limit = absint( get_option( 'content_revalidation_tracker_log_limit', 10 ) );
							foreach ( array( 2, 5, 10, 15, 20, 25, 30, 50, 100 ) as $option ) {
								printf(
									'<option value="%d"%s>%d</option>',
									esc_attr( $option ),
									selected( $current_limit, $option, false ),
									esc_html( $option )
								);
							}
							?>
						</select>
						<button type="submit" name="update_log_limit" value="1" class="button"><?php esc_html_e( 'Update Limit', 'content-revalidation-tracker' ); ?></button>
						<?php if ( ! empty( $last_revalidations ) ) : ?>
						<span class="crt-muted">
							<?php
							/* translators: %d: number of log entries currently stored */
							printf( esc_html__( 'Currently storing: %d entries', 'content-revalidation-tracker' ), count( $last_revalidations ) );
							?>
						</span>
						<?php endif; ?>
					</form>
					<?php if ( ! empty( $last_revalidations ) ) : ?>
					<form method="post" action="#activity" data-crt-confirm="clear">
						<?php wp_nonce_field( 'crt_clear_log' ); ?>
						<button type="submit" name="crt_clear_log" value="1" class="button crt-button-danger"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Clear log', 'content-revalidation-tracker' ); ?></button>
					</form>
					<?php endif; ?>
				</div>
			</div>
		</section>

		<?php // ================= SYSTEM ================= ?>
		<section class="crt-panel" id="crt-panel-system" data-crt-panel="system" role="tabpanel" aria-labelledby="crt-tab-system">
			<?php
			$crt_blocking = (bool) apply_filters( 'content_revalidation_tracker_request_blocking', true );
			$crt_timeout  = content_revalidation_tracker_get_request_timeout( $crt_blocking );
			?>
			<div class="crt-card">
				<h2 class="crt-card__title"><?php esc_html_e( 'Plugin Information', 'content-revalidation-tracker' ); ?></h2>
				<dl class="crt-info">
					<div>
						<dt><?php esc_html_e( 'Version', 'content-revalidation-tracker' ); ?></dt>
						<dd><?php echo esc_html( CRT_VERSION ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Endpoint', 'content-revalidation-tracker' ); ?></dt>
						<dd><code><?php echo esc_html( '' !== content_revalidation_tracker_get_endpoint() ? content_revalidation_tracker_get_endpoint() : '—' ); ?></code></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Request Mode', 'content-revalidation-tracker' ); ?></dt>
						<dd>
							<strong><?php echo $crt_blocking ? esc_html__( 'Blocking', 'content-revalidation-tracker' ) : esc_html__( 'Non-blocking', 'content-revalidation-tracker' ); ?></strong>
							<p class="crt-muted">
								<?php
								if ( $crt_blocking ) {
									printf(
										/* translators: %d: Timeout in seconds. */
										esc_html__( 'Requests are sent after the page response is finished; each waits up to %d seconds for the frontend; failures are retried in the background.', 'content-revalidation-tracker' ),
										(int) $crt_timeout
									);
								} else {
									esc_html_e( 'Non-blocking: results are logged as "sent".', 'content-revalidation-tracker' );
								}
								?>
							</p>
						</dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Security', 'content-revalidation-tracker' ); ?></dt>
						<dd>
							<span class="crt-badge crt-badge--<?php echo $legacy_auth ? 'retry' : 'success'; ?>"><?php echo $legacy_auth ? esc_html__( 'Header + query (legacy)', 'content-revalidation-tracker' ) : esc_html__( 'Header only', 'content-revalidation-tracker' ); ?></span>
							<span class="crt-badge crt-badge--<?php echo $ssl_on ? 'success' : 'error'; ?>"><?php echo $ssl_on ? esc_html__( 'SSL verified', 'content-revalidation-tracker' ) : esc_html__( 'SSL not verified', 'content-revalidation-tracker' ); ?></span>
						</dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Allowed Post Types', 'content-revalidation-tracker' ); ?></dt>
						<dd>
							<span class="crt-tags">
								<?php foreach ( content_revalidation_tracker_get_allowed_post_types() as $crt_slug ) : ?>
								<code><?php echo esc_html( $crt_slug ); ?></code>
								<?php endforeach; ?>
							</span>
							<p class="crt-muted"><?php esc_html_e( 'All public post types are automatically tracked. Use the "content_revalidation_tracker_allowed_post_types" filter in your theme to customize.', 'content-revalidation-tracker' ); ?></p>
						</dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Allowed Taxonomies', 'content-revalidation-tracker' ); ?></dt>
						<dd>
							<span class="crt-tags">
								<?php foreach ( content_revalidation_tracker_get_allowed_taxonomies() as $crt_slug ) : ?>
								<code><?php echo esc_html( $crt_slug ); ?></code>
								<?php endforeach; ?>
							</span>
							<p class="crt-muted"><?php esc_html_e( 'All public taxonomies are automatically tracked. Use the "content_revalidation_tracker_allowed_taxonomies" filter in your theme to customize.', 'content-revalidation-tracker' ); ?></p>
						</dd>
					</div>
				</dl>
			</div>
		</section>
	</div>
	<?php
}

/**
 * Initializes plugin settings.
 *
 * @return void
 */
function content_revalidation_tracker_settings_init() {
	register_setting(
		'content_revalidation_tracker_settings',
		'content_revalidation_tracker_secret_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'content_revalidation_tracker_sanitize_secret',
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

	register_setting(
		'content_revalidation_tracker_settings',
		'content_revalidation_tracker_auth_mode',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'content_revalidation_tracker_sanitize_auth_mode',
			'default'           => 'header',
		)
	);

	// Fields are rendered directly by content_revalidation_tracker_settings_page().
}
add_action( 'admin_init', 'content_revalidation_tracker_settings_init' );

/**
 * Adds a settings error unless one with the same code already exists.
 *
 * @param string $setting Setting slug.
 * @param string $code    Error code.
 * @param string $message Message.
 * @return void
 */
function content_revalidation_tracker_add_settings_error_once( $setting, $code, $message ) {
	foreach ( get_settings_errors( $setting ) as $error ) {
		if ( $error['code'] === $code ) {
			return;
		}
	}

	add_settings_error( $setting, $code, $message, 'error' );
}

/**
 * Sanitizes domain URL. Empty clears it; a missing scheme defaults to https://.
 *
 * @param string $domain Domain URL.
 * @return string Sanitized domain.
 */
function content_revalidation_tracker_sanitize_domain( $domain ) {
	$domain = trim( (string) $domain );

	if ( '' === $domain ) {
		return '';
	}

	$has_scheme = (bool) preg_match( '#^https?://#i', $domain );

	// A scheme other than http(s) (e.g. ftp://) is invalid rather than a bare host.
	if ( ! $has_scheme && false === strpos( $domain, '://' ) ) {
		$domain     = 'https://' . $domain;
		$has_scheme = true;
	}

	$domain = $has_scheme ? untrailingslashit( esc_url_raw( $domain, array( 'http', 'https' ) ) ) : '';
	$parts  = wp_parse_url( $domain );

	if ( '' === $domain
		|| ! filter_var( $domain, FILTER_VALIDATE_URL )
		|| ! is_array( $parts )
		|| empty( $parts['host'] )
		|| isset( $parts['query'] )
		|| isset( $parts['fragment'] )
	) {
		content_revalidation_tracker_add_settings_error_once(
			'content_revalidation_tracker_domain',
			'invalid_url',
			__( 'Please enter a valid URL for the Frontend domain (no query string or #fragment).', 'content-revalidation-tracker' )
		);
		return (string) get_option( 'content_revalidation_tracker_domain', '' );
	}

	return $domain;
}

/**
 * Sanitizes the secret: removes control characters and surrounding whitespace.
 *
 * @param string $secret Secret.
 * @return string Sanitized secret.
 */
function content_revalidation_tracker_sanitize_secret( $secret ) {
	return trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $secret ) );
}

/**
 * Sanitizes the authentication mode.
 *
 * @param string $mode Mode.
 * @return string 'header' or 'header_and_query'.
 */
function content_revalidation_tracker_sanitize_auth_mode( $mode ) {
	return 'header_and_query' === $mode ? 'header_and_query' : 'header';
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
	echo '<p>' . esc_html__( 'Configure your Frontend revalidation endpoint. The plugin will automatically trigger revalidation when posts, terms, or users are updated.', 'content-revalidation-tracker' ) . '</p>';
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
			id="crt-domain"
			name="content_revalidation_tracker_domain"
			value="<?php echo esc_attr( $domain ); ?>"
			class="crt-input crt-input--wide"
			placeholder="https://example.com"
			autocomplete="url"
			spellcheck="false"
			data-crt-domain />
	<p class="crt-hint" data-crt-domain-hint aria-live="polite"></p>
	<p class="crt-help">
		<?php esc_html_e( 'Your frontend site URL (e.g. https://example.com). Leave empty to turn revalidation off.', 'content-revalidation-tracker' ); ?>
		<?php esc_html_e( 'Requests go to:', 'content-revalidation-tracker' ); ?>
		<code data-crt-endpoint><?php echo esc_html( ( '' !== $domain ? rtrim( $domain, '/' ) : 'https://example.com' ) . '/api/revalidate' ); ?></code>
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
	<div class="crt-input-group">
		<input type="password"
				id="crt-secret"
				name="content_revalidation_tracker_secret_key"
				value="<?php echo esc_attr( $secret_key ); ?>"
				class="crt-input crt-input--mono"
				autocomplete="new-password"
				spellcheck="false"
				data-crt-secret />
		<button type="button" class="button" data-crt-reveal aria-controls="crt-secret" aria-pressed="false">
			<span class="dashicons dashicons-visibility" aria-hidden="true"></span><span data-crt-reveal-label><?php esc_html_e( 'Show', 'content-revalidation-tracker' ); ?></span>
		</button>
		<button type="button" class="button" data-crt-generate>
			<span class="dashicons dashicons-randomize" aria-hidden="true"></span><?php esc_html_e( 'Generate', 'content-revalidation-tracker' ); ?>
		</button>
		<button type="button" class="button" data-crt-copy="#crt-secret" title="<?php esc_attr_e( 'Copy secret', 'content-revalidation-tracker' ); ?>">
			<span class="dashicons dashicons-admin-page" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Copy secret', 'content-revalidation-tracker' ); ?></span>
		</button>
	</div>
	<p class="crt-hint" data-crt-secret-hint aria-live="polite"></p>
	<p class="crt-help">
		<?php esc_html_e( 'Use the same value as the server-side secret your frontend revalidation route checks (for example REVALIDATE_SECRET). Use at least 32 random characters. Never use a NEXT_PUBLIC_ variable, because it can be exposed to browsers.', 'content-revalidation-tracker' ); ?>
	</p>
	<?php
}

/**
 * Renders SSL verification toggle.
 *
 * @return void
 */
function content_revalidation_tracker_sslverify_render() {
	$sslverify = get_option( 'content_revalidation_tracker_sslverify', '1' );
	?>
	<label class="crt-switch">
		<input type="checkbox"
				name="content_revalidation_tracker_sslverify"
				value="1"
				data-crt-ssl
				<?php checked( $sslverify, '1' ); ?> />
		<span class="crt-switch__track" aria-hidden="true"></span>
		<span class="crt-switch__label"><?php esc_html_e( 'Enable SSL certificate verification (recommended for production)', 'content-revalidation-tracker' ); ?></span>
	</label>
	<p class="crt-hint crt-hint--warning" data-crt-ssl-warning <?php echo '1' === $sslverify ? 'hidden' : ''; ?>>
		<?php esc_html_e( 'SSL verification is off. Only use this for local development with self-signed certificates.', 'content-revalidation-tracker' ); ?>
	</p>
	<p class="crt-help">
		<?php esc_html_e( 'Disable only for local development with self-signed certificates.', 'content-revalidation-tracker' ); ?>
	</p>
	<?php
}

/**
 * Renders the authentication method choice.
 *
 * @return void
 */
function content_revalidation_tracker_auth_mode_render() {
	$mode    = content_revalidation_tracker_get_auth_mode();
	$choices = array(
		'header'           => array(
			__( 'Header only', 'content-revalidation-tracker' ),
			__( 'Recommended. The secret is sent only in the X-Revalidate-Secret header.', 'content-revalidation-tracker' ),
		),
		'header_and_query' => array(
			__( 'Header + legacy query parameter', 'content-revalidation-tracker' ),
			__( 'Compatibility, deprecated. Also adds ?secret= to the URL; will be removed in version 3.0.0.', 'content-revalidation-tracker' ),
		),
	);
	?>
	<div class="crt-radio-cards">
		<?php foreach ( $choices as $value => $choice ) : ?>
		<label class="crt-radio-card">
			<input type="radio" name="content_revalidation_tracker_auth_mode" value="<?php echo esc_attr( $value ); ?>" <?php checked( $mode, $value ); ?> />
			<span class="crt-radio-card__body">
				<strong>
					<?php echo esc_html( $choice[0] ); ?>
					<?php if ( 'header' === $value ) : ?>
					<span class="crt-badge crt-badge--success"><?php esc_html_e( 'Recommended', 'content-revalidation-tracker' ); ?></span>
					<?php else : ?>
					<span class="crt-badge crt-badge--retry"><?php esc_html_e( 'Deprecated', 'content-revalidation-tracker' ); ?></span>
					<?php endif; ?>
				</strong>
				<span><?php echo esc_html( $choice[1] ); ?></span>
			</span>
		</label>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * Renders example API calls (the secret is masked).
 *
 * @return void
 */
function content_revalidation_tracker_instruction_field_callback() {
	$domain     = rtrim( (string) get_option( 'content_revalidation_tracker_domain', '' ), '/' );
	$secret_key = (string) get_option( 'content_revalidation_tracker_secret_key', '' );
	$endpoint   = ( '' !== $domain ? $domain : 'https://example.com' ) . '/api/revalidate';
	$secret     = '' !== $secret_key ? content_revalidation_tracker_mask_secret( $secret_key ) : 'your-secret-key';
	$url        = $endpoint . '?path=' . rawurlencode( '/your-slug/' );
	?>
	<div class="crt-code">
		<div class="crt-code__head">
			<span><?php esc_html_e( 'Single page revalidation:', 'content-revalidation-tracker' ); ?></span>
			<button type="button" class="crt-code__copy" data-crt-copy="#crt-example-curl"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span><?php esc_html_e( 'Copy', 'content-revalidation-tracker' ); ?></button>
		</div>
		<pre id="crt-example-curl"><?php echo esc_html( 'curl -X POST "' . $url . '" \\' . "\n" . '  -H "X-Revalidate-Secret: ' . $secret . '"' ); ?></pre>
	</div>
	<?php if ( 'header_and_query' === content_revalidation_tracker_get_auth_mode() ) : ?>
	<div class="crt-code">
		<div class="crt-code__head">
			<span><?php esc_html_e( 'Legacy (deprecated):', 'content-revalidation-tracker' ); ?></span>
		</div>
		<pre><?php echo esc_html( $url . '&secret=' . $secret ); ?></pre>
	</div>
	<?php endif; ?>
	<?php
}
