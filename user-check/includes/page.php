<?php
/**
 * The Users > User Check page.
 *
 * @package User_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds the page to the Users menu.
 */
function pxuc_add_page() {
	add_users_page(
		__( 'User Check', 'user-check' ),
		__( 'User Check', 'user-check' ),
		'manage_options',
		'user-check',
		'pxuc_render_page'
	);
}

/**
 * Loads the styles, on this page only.
 *
 * @param string $hook The current admin page.
 */
function pxuc_enqueue_styles( $hook ) {
	if ( str_ends_with( $hook, '_page_user-check' ) ) {
		wp_enqueue_style( 'pxuc-admin', plugins_url( 'assets/admin.css', __DIR__ ), array(), PXUC_VERSION );
	}
}

/**
 * Formats a date in the website's own time zone.
 *
 * @param int|null $timestamp Unix time, or null if there isn't one.
 * @return string
 */
function pxuc_date( $timestamp ) {
	if ( ! $timestamp ) {
		return __( 'Unknown', 'user-check' );
	}
	/* translators: PHP date format, e.g. 18th December 2026, 14:05. See https://www.php.net/manual/datetime.format.php */
	return (string) wp_date( __( 'jS F Y, H:i', 'user-check' ), $timestamp );
}

/**
 * Shows a notice that stays where it's put on the page.
 *
 * @param string $type    One of 'error', 'warning', 'success' or 'info'.
 * @param string $message Plain text.
 */
function pxuc_notice( $type, $message ) {
	printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
}

/**
 * Outputs the whole page.
 */
function pxuc_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'user-check' ) );
	}

	echo '<div class="wrap pxuc">';
	echo '<h1>' . esc_html__( 'User Check', 'user-check' ) . '</h1>';

	if ( is_multisite() ) {
		pxuc_notice( 'warning', __( 'This version of User Check works on single websites only. This website is part of a WordPress multisite network, so nothing has been checked.', 'user-check' ) );
	} else {
		pxuc_render_check();
	}

	echo '</div>';
}

/**
 * Runs the check and outputs the results.
 */
function pxuc_render_check() {
	echo '<p class="pxuc-intro">' . esc_html__( 'This page compares the accounts in your website’s database with the ones your Users screen shows. An account that’s in the database but not on the Users screen may have been hidden on purpose. This page only looks. It never changes anything.', 'user-check' ) . '</p>';

	$database = pxuc_database_accounts();
	if ( null === $database ) {
		pxuc_notice( 'error', __( 'The users table couldn’t be read, so nothing has been checked. Please ask your developer or host to look at the database directly.', 'user-check' ) );
		return;
	}

	$screen  = pxuc_users_screen_accounts();
	$missing = array_values( array_diff( $database['ids'], $screen['ids'] ) );

	pxuc_render_summary( $database, $screen, $missing );

	pxuc_render_advice( (bool) $missing );
	pxuc_render_accounts( $database, $missing );
	pxuc_render_must_use_files();
}

/**
 * Outputs the headline result.
 *
 * @param array $database Result of pxuc_database_accounts().
 * @param array $screen   Result of pxuc_users_screen_accounts().
 * @param int[] $missing  IDs that aren't on the Users screen.
 */
function pxuc_render_summary( array $database, array $screen, array $missing ) {
	$in_database = count( $database['admins'] );
	$on_screen   = count( array_intersect( $database['admins'], $screen['ids'] ) );
	$is_problem  = $missing || $screen['admin_count'] !== $in_database;

	echo '<div class="pxuc-summary ' . ( $is_problem ? 'pxuc-summary-bad' : 'pxuc-summary-ok' ) . '">';
	echo '<p class="pxuc-headline">';
	printf(
		/* translators: 1: number of administrators on the Users screen, 2: number of administrators in the database. */
		esc_html( _n( 'Users screen: %1$s administrator. Database: %2$s.', 'Users screen: %1$s administrators. Database: %2$s.', $on_screen, 'user-check' ) ),
		esc_html( number_format_i18n( $on_screen ) ),
		esc_html( number_format_i18n( $in_database ) )
	);
	echo '</p><p>';

	if ( $missing ) {
		printf(
			/* translators: %s: number of accounts. */
			esc_html( _n( '%s account is in the database but not on your Users screen. It’s marked “No” in the table below.', '%s accounts are in the database but not on your Users screen. They’re marked “No” in the table below.', count( $missing ), 'user-check' ) ),
			esc_html( number_format_i18n( count( $missing ) ) )
		);
	} else {
		printf(
			/* translators: %s: number of accounts. */
			esc_html( _n( 'The only account in the database (%s) is on your Users screen.', 'All %s accounts in the database are on your Users screen.', count( $database['ids'] ), 'user-check' ) ),
			esc_html( number_format_i18n( count( $database['ids'] ) ) )
		);
	}
	echo '</p>';

	if ( $screen['admin_count'] !== $in_database ) {
		echo '<p>';
		printf(
			/* translators: 1: WordPress's own count of administrators, 2: number of administrators in the database. */
			esc_html__( 'WordPress’s own count of administrators is %1$s, but the database has %2$s. Something may be changing the count.', 'user-check' ),
			esc_html( number_format_i18n( $screen['admin_count'] ) ),
			esc_html( number_format_i18n( $in_database ) )
		);
		echo '</p>';
	}
	echo '</div>';
}

/**
 * Outputs what to do next, and what the check can't tell you.
 *
 * @param bool $found Whether any accounts are missing from the Users screen.
 */
function pxuc_render_advice( $found ) {
	echo '<div class="pxuc-advice">';
	echo '<div>';
	echo '<h2>' . esc_html__( 'If something looks wrong', 'user-check' ) . '</h2>';

	if ( $found ) {
		echo '<p>' . esc_html__( 'Treat the website as still hacked until someone has looked into it. A few genuine plugins hide accounts on purpose, such as a support login, so ask before assuming the worst.', 'user-check' ) . '</p>';
	}
	echo '<p>' . esc_html__( 'Show this page to your web developer or host. Don’t just delete the account: note its details first, and find the code that hid it, or it may come back.', 'user-check' ) . ' ';
	printf(
		'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
		esc_url( 'https://blog.sucuri.net/2026/12/rogue-admin-users-in-wordpress-how-to-find-remove-prevent-malicious-accounts.html' ),
		esc_html__( 'Sucuri’s guide to rogue administrators (opens in a new tab)', 'user-check' )
	);

	echo '</div><div>';
	echo '<h2>' . esc_html__( 'A clean result isn’t proof', 'user-check' ) . '</h2>';
	echo '<p>' . esc_html__( 'This check runs inside the same WordPress as any harmful code, and that code can load first. If it’s determined enough, it could change what you see here. After a hack, ask your host to check the database directly as well. Also look for administrators you don’t recognise, even if they’re marked “Yes”.', 'user-check' ) . '</p>';
	echo '</div></div>';
}

/**
 * Outputs the views, the accounts table and its page links.
 *
 * @param array $database Result of pxuc_database_accounts().
 * @param int[] $missing  IDs that aren't on the Users screen.
 */
function pxuc_render_accounts( array $database, array $missing ) {
	$views = array(
		'all'     => array( __( 'All', 'user-check' ), $database['ids'] ),
		'admins'  => array( __( 'Administrators', 'user-check' ), $database['admins'] ),
		'missing' => array( __( 'Not on Users screen', 'user-check' ), $missing ),
	);

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- These only choose which rows to show. Nothing is changed.
	$view = isset( $_GET['pxuc_view'] ) ? sanitize_key( wp_unslash( $_GET['pxuc_view'] ) ) : 'all';
	$page = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
	// phpcs:enable
	if ( ! isset( $views[ $view ] ) ) {
		$view = 'all';
	}

	$ids      = $views[ $view ][1];
	$pages    = max( 1, (int) ceil( count( $ids ) / PXUC_PER_PAGE ) );
	$page     = min( max( 1, $page ), $pages );
	$base_url = menu_page_url( 'user-check', false );
	$accounts = pxuc_database_details( array_slice( $ids, ( $page - 1 ) * PXUC_PER_PAGE, PXUC_PER_PAGE ) );

	echo '<h2>' . esc_html__( 'Every account in the database', 'user-check' ) . '</h2>';

	echo '<ul class="subsubsub">';
	foreach ( $views as $key => $item ) {
		printf(
			'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>%5$s</li>',
			esc_url( add_query_arg( 'pxuc_view', $key, $base_url ) ),
			$key === $view ? ' class="current" aria-current="page"' : '',
			esc_html( $item[0] ),
			esc_html( number_format_i18n( count( $item[1] ) ) ),
			'missing' === $key ? '' : ' | '
		);
	}
	echo '</ul>';

	if ( null === $accounts ) {
		pxuc_notice( 'error', __( 'The account details couldn’t be read from the database.', 'user-check' ) );
		return;
	}

	$columns = array(
		__( 'ID', 'user-check' ),
		__( 'Username', 'user-check' ),
		__( 'On Users screen?', 'user-check' ),
		__( 'Role', 'user-check' ),
		__( 'Display name', 'user-check' ),
		__( 'Email', 'user-check' ),
		__( 'Registered', 'user-check' ),
		__( 'Logged in now?', 'user-check' ),
		__( 'Application passwords', 'user-check' ),
		__( 'Posts', 'user-check' ),
	);

	echo '<div class="pxuc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Accounts', 'user-check' ) . '">';
	echo '<table class="widefat pxuc-table"><thead><tr>';
	foreach ( $columns as $column ) {
		echo '<th scope="col">' . esc_html( $column ) . '</th>';
	}
	echo '</tr></thead><tbody>';

	if ( ! $accounts ) {
		echo '<tr><td colspan="' . esc_attr( (string) count( $columns ) ) . '">' . esc_html__( 'No accounts to show.', 'user-check' ) . '</td></tr>';
	}
	$is_missing = array_fill_keys( $missing, true );
	foreach ( $accounts as $account ) {
		pxuc_render_account_row( $account, isset( $is_missing[ $account['id'] ] ) );
	}
	echo '</tbody></table></div>';

	if ( $pages > 1 ) {
		$links = paginate_links(
			array(
				'base'    => add_query_arg(
					array(
						'pxuc_view' => $view,
						'paged'     => '%#%',
					),
					$base_url
				),
				'format'  => '',
				'current' => $page,
				'total'   => $pages,
			)
		);
		echo '<div class="tablenav"><div class="tablenav-pages pxuc-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
	}
}

/**
 * Outputs one row of the accounts table.
 *
 * @param array $account    One account from pxuc_database_details().
 * @param bool  $is_missing Whether it's missing from the Users screen.
 */
function pxuc_render_account_row( array $account, $is_missing ) {
	$yes = __( 'Yes', 'user-check' );
	$no  = __( 'No', 'user-check' );

	echo '<tr' . ( $is_missing ? ' class="pxuc-missing"' : '' ) . '>';
	echo '<td>' . esc_html( (string) $account['id'] ) . '</td>';
	echo '<th scope="row">' . esc_html( $account['username'] );
	if ( get_current_user_id() === $account['id'] ) {
		echo ' <span class="pxuc-you">' . esc_html__( '(you)', 'user-check' ) . '</span>';
	}
	echo '</th>';
	echo '<td class="pxuc-on-screen">' . esc_html( $is_missing ? $no : $yes ) . '</td>';
	echo '<td>' . esc_html( pxuc_role_names( $account['roles'] ) ) . '</td>';
	echo '<td>' . esc_html( $account['display_name'] ) . '</td>';
	echo '<td>' . esc_html( $account['email'] ) . '</td>';
	// WordPress stores this date in UTC.
	echo '<td>' . esc_html( pxuc_date( max( 0, (int) strtotime( $account['registered'] . ' UTC' ) ) ) ) . '</td>';
	echo '<td>' . esc_html( $account['logged_in'] ? $yes : $no ) . '</td>';
	echo '<td>' . esc_html( number_format_i18n( $account['app_passwords'] ) ) . '</td>';
	echo '<td>' . esc_html( number_format_i18n( $account['posts'] ) ) . '</td>';
	echo '</tr>';
}

/**
 * Turns stored role keys into readable names.
 *
 * Permissions given to one account directly are stored in the same place, so
 * anything that isn't a known role is shown as an extra permission.
 *
 * @param string[] $keys Keys from the capabilities user meta.
 * @return string
 */
function pxuc_role_names( array $keys ) {
	$known = wp_roles()->get_names();
	$names = array();
	foreach ( array_unique( $keys ) as $key ) {
		$names[] = isset( $known[ $key ] )
			? translate_user_role( $known[ $key ] )
			/* translators: %s: name of a WordPress permission, e.g. manage_options. */
			: sprintf( __( 'extra permission: %s', 'user-check' ), $key );
	}
	return $names ? implode( ', ', $names ) : __( 'None', 'user-check' );
}

/**
 * Outputs the list of must-use plugin files.
 */
function pxuc_render_must_use_files() {
	$files = pxuc_must_use_files();

	echo '<h2>' . esc_html__( 'Must-use plugins', 'user-check' ) . '</h2>';
	echo '<p class="pxuc-intro">' . esc_html__( 'WordPress runs the PHP files in this folder automatically, and they can’t be switched off from the Plugins screen. Code that hides an account often lives here. Hosts and genuine plugins use the folder too, so a file here isn’t a problem in itself. Ask about any you don’t recognise.', 'user-check' ) . '</p>';

	if ( null === $files ) {
		pxuc_notice( 'warning', __( 'The must-use plugins folder exists but couldn’t be read.', 'user-check' ) );
		return;
	}
	if ( ! $files ) {
		echo '<p>' . esc_html__( 'There are no must-use plugins on this website.', 'user-check' ) . '</p>';
		return;
	}

	echo '<div class="pxuc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Must-use plugins', 'user-check' ) . '">';
	echo '<table class="widefat striped pxuc-table pxuc-files"><thead><tr>';
	echo '<th scope="col">' . esc_html__( 'File', 'user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Size', 'user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Last modified', 'user-check' ) . '</th>';
	echo '</tr></thead><tbody>';
	foreach ( $files as $file ) {
		$size = null === $file['size'] ? __( 'Unknown', 'user-check' ) : (string) size_format( $file['size'] );
		echo '<tr>';
		echo '<th scope="row">' . esc_html( $file['name'] ) . '</th>';
		echo '<td>' . esc_html( $file['folder'] ? __( 'Folder', 'user-check' ) : $size ) . '</td>';
		echo '<td>' . esc_html( pxuc_date( $file['modified'] ) ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}
