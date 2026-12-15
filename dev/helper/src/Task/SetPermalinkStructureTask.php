<?php
/**
 * Set permalink structure task
 *
 * @package Alondra/Helper
 */

namespace Midrinet\Alondra\Helper\Task;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Switches the site between plain permalinks and /%postname%/, so tests can
 * exercise the plugin where REST URLs carry `?rest_route=`.
 */
class SetPermalinkStructureTask extends Task {

	private const STRUCTURES = [
		'plain'    => '',
		'postname' => '/%postname%/',
	];

	/**
	 * Execute the task
	 *
	 * @param array<string, mixed> $args Webhook request args. `structure` is `plain`
	 *                                   or `postname`.
	 * @throws \Exception If the argument is missing or not one of the two structures.
	 */
	public function execute( array $args = [] ): void {
		$structure = isset( $args['structure'] ) ? sanitize_key( (string) wp_unslash( $args['structure'] ) ) : '';
		if ( ! isset( self::STRUCTURES[ $structure ] ) ) {
			throw new \Exception( 'Invalid "structure" argument: use "plain" or "postname"', 400 );
		}

		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( self::STRUCTURES[ $structure ] );
		delete_option( 'rewrite_rules' );

		// A hard flush while plain (WooCommerce queues one) empties .htaccess, so going back to
		// /%postname%/ alone leaves every pretty URL a 404: write it for the new structure.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		save_mod_rewrite_rules();
	}
}
