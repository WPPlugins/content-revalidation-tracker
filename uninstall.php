<?php
/**
 * Uninstall routine for Content Revalidation Tracker.
 *
 * Deletes all plugin options and the retry cron event (on every site in a network).
 *
 * @package content_revalidation_tracker
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$content_revalidation_tracker_options = array(
	'content_revalidation_tracker_secret_key',
	'content_revalidation_tracker_domain',
	'content_revalidation_tracker_sslverify',
	'content_revalidation_tracker_post_type_prefixes',
	'content_revalidation_tracker_taxonomy_prefixes',
	'content_revalidation_tracker_author_prefix',
	'content_revalidation_tracker_log_limit',
	'content_revalidation_tracker_version',
	'content_revalidation_tracker_auth_mode',
	'content_revalidation_tracker_retry_queue',
	'crt_last_revalidation',
);

$content_revalidation_tracker_site_ids = is_multisite()
	? get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	)
	: array( get_current_blog_id() );

foreach ( $content_revalidation_tracker_site_ids as $content_revalidation_tracker_site_id ) {
	if ( is_multisite() ) {
		switch_to_blog( $content_revalidation_tracker_site_id );
	}

	foreach ( $content_revalidation_tracker_options as $content_revalidation_tracker_option ) {
		delete_option( $content_revalidation_tracker_option );
	}

	wp_clear_scheduled_hook( 'content_revalidation_tracker_process_retry_queue' );

	if ( is_multisite() ) {
		restore_current_blog();
	}
}
