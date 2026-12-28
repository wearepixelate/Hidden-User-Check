<?php
/**
 * Plugin Name:       We are Pixelate Hidden User Check
 * Description:       Compares the accounts in your database with the ones your Users screen shows, so you can spot a hidden administrator. Read-only.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Author:            We are Pixelate
 * Author URI:        https://wearepixelate.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       we-are-pixelate-hidden-user-check
 *
 * @package Hidden_User_Check
 */

defined( 'ABSPATH' ) || exit;

const PXUC_VERSION = '1.0.0';

const PXUC_PER_PAGE  = 100;
const PXUC_MAX_NAMES = 20;

// Stored roles, sessions and so on bigger than this are reported as unknown.
const PXUC_MAX_BYTES = 1048576;

if ( is_admin() ) {
	require_once __DIR__ . '/includes/data.php';
	require_once __DIR__ . '/includes/page.php';

	add_action( 'admin_menu', 'pxuc_add_page' );
	add_action( 'admin_enqueue_scripts', 'pxuc_enqueue_assets' );
}
