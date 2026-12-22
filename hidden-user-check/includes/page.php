<?php
/**
 * The Users > Hidden User Check page.
 *
 * @package Hidden_User_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds the page to the Users menu.
 */
function pxuc_add_page() {
	add_users_page(
		__( 'Hidden User Check', 'hidden-user-check' ),
		__( 'Hidden User Check', 'hidden-user-check' ),
		'manage_options',
		'hidden-user-check',
		'pxuc_render_page'
	);
}

/**
 * Loads the styles and script, on this page only.
 *
 * @param string $hook The current admin page.
 */
function pxuc_enqueue_assets( $hook ) {
	if ( str_ends_with( $hook, '_page_hidden-user-check' ) ) {
		wp_enqueue_style( 'pxuc-admin', plugins_url( 'assets/admin.css', __DIR__ ), array(), PXUC_VERSION );
		wp_enqueue_script( 'pxuc-admin', plugins_url( 'assets/admin.js', __DIR__ ), array( 'wp-i18n' ), PXUC_VERSION, true );
		wp_set_script_translations( 'pxuc-admin', 'hidden-user-check' );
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
		return __( 'Unknown', 'hidden-user-check' );
	}
	/* translators: PHP date format, e.g. 18th December 2026, 14:05. See https://www.php.net/manual/datetime.format.php */
	return (string) wp_date( __( 'jS F Y, H:i', 'hidden-user-check' ), $timestamp );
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
		wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'hidden-user-check' ) );
	}

	echo '<div class="wrap pxuc">';
	echo '<h1>' . esc_html__( 'Hidden User Check', 'hidden-user-check' ) . '</h1>';

	if ( is_multisite() ) {
		pxuc_notice( 'warning', __( 'This version of Hidden User Check works on single websites only. This website is part of a WordPress multisite network, so nothing has been checked.', 'hidden-user-check' ) );
	} else {
		pxuc_render_check();
	}

	echo '</div>';
}

/**
 * Runs the check and outputs the results.
 */
function pxuc_render_check() {
	echo '<p class="pxuc-intro">' . esc_html__( 'This page compares the accounts in your website’s database with the ones your Users screen shows. An account that’s in the database but not on the Users screen may have been hidden on purpose. This page only looks. It never changes anything.', 'hidden-user-check' ) . '</p>';

	$database = pxuc_database_accounts();
	if ( null === $database ) {
		pxuc_notice( 'error', __( 'The users table couldn’t be read, so nothing has been checked. Please ask your developer or host to look at the database directly.', 'hidden-user-check' ) );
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
 * Outputs the headline result, and hands the script what it needs to check the
 * real Users screen.
 *
 * @param array $database Result of pxuc_database_accounts().
 * @param array $screen   Result of pxuc_users_screen_accounts().
 * @param int[] $missing  IDs that aren't on the Users screen.
 */
function pxuc_render_summary( array $database, array $screen, array $missing ) {
	$total       = count( $database['ids'] );
	$in_database = count( $database['admins'] );
	$on_screen   = count( array_intersect( $database['admins'], $screen['ids'] ) );
	$wrong_count = $screen['admin_count'] !== $in_database;
	$powerful    = count( $database['powerful'] );

	// On a big website, opening every page of the Users screen would take too long.
	$check_all = $total <= PXUC_PER_PAGE;
	$names     = array();
	$details   = pxuc_database_details( array_unique( array_merge( $check_all ? $database['ids'] : $database['admins'], array_slice( $missing, 0, PXUC_MAX_NAMES ) ) ) );
	foreach ( (array) $details as $account ) {
		$names[ $account['id'] ] = $account['username'];
	}
	// Only claim to have checked everyone if everyone could be read.
	$check_all = $check_all && count( $names ) === $total;

	wp_add_inline_script(
		'pxuc-admin',
		'window.pxucData = ' . wp_json_encode(
			array(
				'usersUrl' => admin_url( 'users.php' ),
				'checkAll' => $check_all,
				'admins'   => $database['admins'],
				'missing'  => $missing,
				'names'    => (object) $names,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
		) . ';',
		'before'
	);

	$counts = sprintf(
		/* translators: 1: number of administrators on the Users screen, 2: number of administrators in the database. */
		_n( 'Users screen: %1$s administrator. Database: %2$s.', 'Users screen: %1$s administrators. Database: %2$s.', $on_screen, 'hidden-user-check' ),
		number_format_i18n( $on_screen ),
		number_format_i18n( $in_database )
	);

	if ( $missing ) {
		$state    = 'bad';
		$headline = $counts;
		$detail   = sprintf(
			/* translators: %s: number of accounts. */
			_n( '%s account is in the database but not on your Users screen:', '%s accounts are in the database but not on your Users screen:', count( $missing ), 'hidden-user-check' ),
			number_format_i18n( count( $missing ) )
		);
	} else {
		$state    = $wrong_count ? 'bad' : ( $powerful ? 'warn' : 'clear' );
		$headline = $wrong_count ? $counts : __( 'No hidden accounts found so far, but the check isn’t complete.', 'hidden-user-check' );
		$detail   = $wrong_count ? '' : $counts;
	}

	echo '<div id="pxuc-summary" class="pxuc-summary pxuc-summary-' . esc_attr( $state ) . '">';
	echo '<p class="pxuc-headline">' . esc_html( $headline ) . '</p>';
	echo '<p class="pxuc-detail">' . esc_html( $detail ) . '</p>';

	echo '<ul class="pxuc-names">';
	foreach ( array_slice( $missing, 0, PXUC_MAX_NAMES ) as $id ) {
		/* translators: 1: username, 2: account ID number. */
		echo '<li>' . esc_html( sprintf( __( '%1$s (ID %2$s)', 'hidden-user-check' ), $names[ $id ] ?? '?', $id ) ) . '</li>';
	}
	if ( count( $missing ) > PXUC_MAX_NAMES ) {
		/* translators: %s: number of accounts. */
		echo '<li>' . esc_html( sprintf( __( 'and %s more, marked “No” in the table below', 'hidden-user-check' ), number_format_i18n( count( $missing ) - PXUC_MAX_NAMES ) ) ) . '</li>';
	}
	echo '</ul>';

	if ( $wrong_count ) {
		echo '<p>';
		printf(
			/* translators: 1: WordPress's own count of administrators, 2: number of administrators in the database. */
			esc_html__( 'WordPress’s own count of administrators is %1$s, but the database has %2$s. Something may be changing the count.', 'hidden-user-check' ),
			esc_html( number_format_i18n( $screen['admin_count'] ) ),
			esc_html( number_format_i18n( $in_database ) )
		);
		echo '</p>';
	}
	if ( $powerful ) {
		echo '<p>';
		printf(
			/* translators: %s: number of accounts. */
			esc_html( _n( '%s account has administrator powers without being an Administrator. That can be genuine, but make sure you know why.', '%s accounts have administrator powers without being Administrators. That can be genuine, but make sure you know why.', $powerful, 'hidden-user-check' ) ),
			esc_html( number_format_i18n( $powerful ) )
		);
		echo '</p>';
	}

	// The script replaces this once it has opened the real screen.
	echo '<p class="pxuc-status" role="status">' . esc_html__( 'Your real Users screen hasn’t been opened, because that part of the check needs JavaScript. Open the Users screen yourself and make sure every administrator listed here is on it.', 'hidden-user-check' ) . '</p>';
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
	echo '<h2>' . esc_html__( 'If something looks wrong', 'hidden-user-check' ) . '</h2>';

	echo '<p class="pxuc-if-hidden"' . ( $found ? '' : ' hidden' ) . '>' . esc_html__( 'Treat the website as still hacked until someone has looked into it. A few genuine plugins hide accounts on purpose, such as a support login, so ask before assuming the worst.', 'hidden-user-check' ) . '</p>';
	echo '<p>' . esc_html__( 'Show this page to your web developer or host. Don’t just delete the account: note its details first, and find the code that hid it, or it may come back.', 'hidden-user-check' ) . ' ';
	printf(
		'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
		esc_url( 'https://blog.sucuri.net/2026/12/rogue-admin-users-in-wordpress-how-to-find-remove-prevent-malicious-accounts.html' ),
		esc_html__( 'Sucuri’s guide to rogue administrators (opens in a new tab)', 'hidden-user-check' )
	);

	echo '</div><div>';
	echo '<h2>' . esc_html__( 'A clean result isn’t proof', 'hidden-user-check' ) . '</h2>';
	echo '<p>' . esc_html__( 'This check runs inside the same WordPress as any harmful code, and that code can load first. If it’s determined enough, it could change what you see here. After a hack, ask your host to check the database directly as well. Also look for administrators you don’t recognise, even if they’re marked “Yes”.', 'hidden-user-check' ) . '</p>';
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
		'all'    => array( __( 'All', 'hidden-user-check' ), $database['ids'] ),
		'admins' => array( __( 'Administrators', 'hidden-user-check' ), $database['admins'] ),
	);
	if ( $missing ) {
		$views['missing'] = array( __( 'Not on Users screen', 'hidden-user-check' ), $missing );
	}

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
	$base_url = menu_page_url( 'hidden-user-check', false );
	$accounts = pxuc_database_details( array_slice( $ids, ( $page - 1 ) * PXUC_PER_PAGE, PXUC_PER_PAGE ) );

	echo '<h2>' . esc_html__( 'Every account in the database', 'hidden-user-check' ) . '</h2>';

	echo '<ul class="subsubsub">';
	foreach ( $views as $key => $item ) {
		printf(
			'<li class="%5$s">%6$s<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a></li>',
			esc_url( add_query_arg( 'pxuc_view', $key, $base_url ) ),
			$key === $view ? ' class="current" aria-current="page"' : '',
			esc_html( $item[0] ),
			esc_html( number_format_i18n( count( $item[1] ) ) ),
			esc_attr( 'pxuc-view-' . $key ),
			'all' === $key ? '' : ' | '
		);
	}
	echo '</ul>';

	if ( null === $accounts ) {
		pxuc_notice( 'error', __( 'The account details couldn’t be read from the database.', 'hidden-user-check' ) );
		return;
	}

	$columns = array(
		__( 'ID', 'hidden-user-check' ),
		__( 'Username', 'hidden-user-check' ),
		__( 'On Users screen?', 'hidden-user-check' ),
		__( 'Role', 'hidden-user-check' ),
		__( 'Display name', 'hidden-user-check' ),
		__( 'Email', 'hidden-user-check' ),
		__( 'Registered', 'hidden-user-check' ),
		__( 'Logged in now?', 'hidden-user-check' ),
		__( 'Application passwords', 'hidden-user-check' ),
		__( 'Posts', 'hidden-user-check' ),
	);

	echo '<div class="pxuc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Accounts', 'hidden-user-check' ) . '">';
	echo '<table class="widefat pxuc-table"><thead><tr>';
	foreach ( $columns as $column ) {
		echo '<th scope="col">' . esc_html( $column ) . '</th>';
	}
	echo '</tr></thead><tbody>';

	if ( ! $accounts ) {
		echo '<tr><td colspan="' . esc_attr( (string) count( $columns ) ) . '">' . esc_html__( 'No accounts to show.', 'hidden-user-check' ) . '</td></tr>';
	}
	$is_missing  = array_fill_keys( $missing, true );
	$is_powerful = array_fill_keys( $database['powerful'], true );
	foreach ( $accounts as $account ) {
		pxuc_render_account_row( $account, isset( $is_missing[ $account['id'] ] ), isset( $is_powerful[ $account['id'] ] ) );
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
 * @param array $account     One account from pxuc_database_details().
 * @param bool  $is_missing  Whether it's missing from the Users screen.
 * @param bool  $is_powerful Whether it has administrator powers without the role.
 */
function pxuc_render_account_row( array $account, $is_missing, $is_powerful ) {
	$yes = __( 'Yes', 'hidden-user-check' );
	$no  = __( 'No', 'hidden-user-check' );

	$class = $is_missing ? 'pxuc-missing' : ( $is_powerful ? 'pxuc-powerful' : '' );
	echo '<tr id="' . esc_attr( 'pxuc-account-' . $account['id'] ) . '" class="' . esc_attr( $class ) . '">';
	echo '<td>' . esc_html( (string) $account['id'] ) . '</td>';
	echo '<th scope="row">' . esc_html( $account['username'] );
	if ( get_current_user_id() === $account['id'] ) {
		echo ' <span class="pxuc-you">' . esc_html__( '(you)', 'hidden-user-check' ) . '</span>';
	}
	echo '</th>';
	echo '<td class="pxuc-on-screen">' . esc_html( $is_missing ? $no : $yes ) . '</td>';
	echo '<td>' . esc_html( pxuc_role_names( $account['roles'] ) );
	if ( $is_powerful ) {
		echo '<strong class="pxuc-powers">' . esc_html__( 'Has administrator powers', 'hidden-user-check' ) . '</strong>';
	}
	echo '</td>';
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
			: sprintf( __( 'extra permission: %s', 'hidden-user-check' ), $key );
	}
	return $names ? implode( ', ', $names ) : __( 'None', 'hidden-user-check' );
}

/**
 * Outputs the list of must-use plugin files.
 */
function pxuc_render_must_use_files() {
	$files = pxuc_must_use_files();

	echo '<h2>' . esc_html__( 'Must-use plugins', 'hidden-user-check' ) . '</h2>';
	echo '<p class="pxuc-intro">' . esc_html__( 'WordPress runs the PHP files in this folder automatically, and they can’t be switched off from the Plugins screen. Code that hides an account often lives here. Hosts and genuine plugins use the folder too, so a file here isn’t a problem in itself. Ask about any you don’t recognise.', 'hidden-user-check' ) . '</p>';

	if ( null === $files ) {
		pxuc_notice( 'warning', __( 'The must-use plugins folder exists but couldn’t be read.', 'hidden-user-check' ) );
		return;
	}
	if ( ! $files ) {
		echo '<p>' . esc_html__( 'There are no must-use plugins on this website.', 'hidden-user-check' ) . '</p>';
		return;
	}

	echo '<div class="pxuc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Must-use plugins', 'hidden-user-check' ) . '">';
	echo '<table class="widefat striped pxuc-table pxuc-files"><thead><tr>';
	echo '<th scope="col">' . esc_html__( 'File', 'hidden-user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Size', 'hidden-user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Last modified', 'hidden-user-check' ) . '</th>';
	echo '</tr></thead><tbody>';
	foreach ( $files as $file ) {
		$size = null === $file['size'] ? __( 'Unknown', 'hidden-user-check' ) : (string) size_format( $file['size'] );
		echo '<tr>';
		echo '<th scope="row">' . esc_html( $file['name'] ) . '</th>';
		echo '<td>' . esc_html( $file['folder'] ? __( 'Folder', 'hidden-user-check' ) : $size ) . '</td>';
		echo '<td>' . esc_html( pxuc_date( $file['modified'] ) ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}
