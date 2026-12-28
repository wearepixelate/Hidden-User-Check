<?php
/**
 * The Users > Hidden User Check page.
 *
 * @package Hidden_User_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether this person may see the check. It shows everyone's details, so they need
 * to be allowed to see the Users screen as well as to manage the website.
 *
 * @return bool
 */
function pxuc_can_view() {
	return current_user_can( 'manage_options' ) && current_user_can( 'list_users' );
}

/**
 * Adds the page to the Users menu. Without it, WordPress refuses the address too.
 */
function pxuc_add_page() {
	if ( pxuc_can_view() ) {
		add_submenu_page(
			'users.php',
			__( 'Hidden User Check', 'we-are-pixelate-hidden-user-check' ),
			__( 'Hidden User Check', 'we-are-pixelate-hidden-user-check' ),
			'manage_options',
			'we-are-pixelate-hidden-user-check',
			'pxuc_render_page'
		);
	}
}

/**
 * Loads the styles and script, on this page only.
 *
 * @param string $hook The current admin page.
 */
function pxuc_enqueue_assets( $hook ) {
	if ( get_plugin_page_hookname( 'we-are-pixelate-hidden-user-check', 'users.php' ) === $hook ) {
		wp_enqueue_style( 'pxuc-admin', plugins_url( 'assets/admin.css', __DIR__ ), array(), PXUC_VERSION );
		wp_enqueue_script( 'pxuc-admin', plugins_url( 'assets/admin.js', __DIR__ ), array( 'wp-i18n' ), PXUC_VERSION, true );
		wp_set_script_translations( 'pxuc-admin', 'we-are-pixelate-hidden-user-check' );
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
		return __( 'Unknown', 'we-are-pixelate-hidden-user-check' );
	}
	/* translators: PHP date format, e.g. 18th December 2026, 14:05. See https://www.php.net/manual/datetime.format.php */
	return (string) wp_date( __( 'jS F Y, H:i', 'we-are-pixelate-hidden-user-check' ), $timestamp );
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
	if ( ! pxuc_can_view() ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to view this page.', 'we-are-pixelate-hidden-user-check' ) );
	}

	echo '<div class="wrap pxuc">';
	echo '<h1>' . esc_html__( 'Hidden User Check', 'we-are-pixelate-hidden-user-check' ) . '</h1>';

	if ( is_multisite() ) {
		pxuc_notice( 'warning', __( 'This version of Hidden User Check works on single websites only. This website is part of a WordPress multisite network, so nothing has been checked.', 'we-are-pixelate-hidden-user-check' ) );
	} else {
		pxuc_render_check();
	}

	echo '</div>';
}

/**
 * Runs the check and outputs the results.
 */
function pxuc_render_check() {
	echo '<p class="pxuc-intro">' . esc_html__( 'This page compares the accounts in your website’s database with the ones your Users screen shows. An account that’s in the database but not on the Users screen may have been hidden on purpose. This page only looks. It never changes anything.', 'we-are-pixelate-hidden-user-check' ) . '</p>';

	$database = pxuc_database_accounts();
	if ( null === $database ) {
		pxuc_notice( 'error', __( 'The users table couldn’t be read, so nothing has been checked. Please ask your developer or host to look at the database directly.', 'we-are-pixelate-hidden-user-check' ) );
		return;
	}

	$screen = pxuc_users_screen_accounts();
	$result = pxuc_compare( $database, $screen );

	// Read everything before showing a result, so a failure can't come after it.
	$view     = pxuc_current_view( $database, $result['missing'] );
	$accounts = pxuc_database_details( $view['ids'] );
	if ( null === $accounts ) {
		$result['problems'][] = 'read_failed';
	} elseif ( count( $accounts ) !== count( $view['ids'] ) ) {
		$result['problems'][] = 'changed';
	}

	// On a big website, opening every page of the Users screen would take too long.
	$check_all = count( $database['ids'] ) <= PXUC_PER_PAGE;
	$names     = pxuc_database_names( $check_all ? $database['ids'] : array_merge( $database['admins'], array_slice( $result['missing'], 0, PXUC_MAX_NAMES ) ) );
	if ( null === $names ) {
		$result['problems'][] = 'read_failed';
		$check_all            = false;
	}

	pxuc_render_summary( $database, $screen, $result, (array) $names, $check_all );
	pxuc_render_advice( $result['missing'] || $result['differs'] );
	pxuc_render_accounts( $view, $accounts, $database, $result['missing'] );
	pxuc_render_automatic_files();
}

/**
 * Explains why the check isn't complete.
 *
 * @param string $problem  One of the problems from pxuc_compare() or pxuc_render_check().
 * @param array  $database Result of pxuc_database_accounts().
 * @return string
 */
function pxuc_problem_text( $problem, array $database ) {
	switch ( $problem ) {
		case 'no_list':
			return __( 'WordPress didn’t give a usable list of accounts for the Users screen. Another plugin may be changing it.', 'we-are-pixelate-hidden-user-check' );
		case 'unknown_ids':
			return __( 'WordPress’s list includes accounts that aren’t in the database. Another plugin may be changing it.', 'we-are-pixelate-hidden-user-check' );
		case 'no_count':
			return __( 'WordPress’s own count of administrators wasn’t available, so it couldn’t be compared.', 'we-are-pixelate-hidden-user-check' );
		case 'unreadable':
			/* translators: %s: number of accounts. */
			return sprintf( _n( 'The role stored for %s account couldn’t be read, so it may have more access than it seems.', 'The roles stored for %s accounts couldn’t be read, so they may have more access than it seems.', count( $database['unreadable'] ), 'we-are-pixelate-hidden-user-check' ), number_format_i18n( count( $database['unreadable'] ) ) );
		case 'repeated':
			/* translators: %s: number of accounts. */
			return sprintf( _n( '%s account has more than one role record in the database. WordPress only uses the first, so ask your developer to look at it.', '%s accounts have more than one role record in the database. WordPress only uses the first, so ask your developer to look at them.', count( $database['repeated'] ), 'we-are-pixelate-hidden-user-check' ), number_format_i18n( count( $database['repeated'] ) ) );
		case 'changed':
			return __( 'An account was deleted while the check was running. Reload this page to check again.', 'we-are-pixelate-hidden-user-check' );
		default:
			return __( 'Part of the database couldn’t be read. Reload this page to try again.', 'we-are-pixelate-hidden-user-check' );
	}
}

/**
 * Outputs the headline result, and hands the script what it needs to check the
 * real Users screen.
 *
 * The result is one of: hidden accounts found, the numbers don't match, the check
 * isn't complete, or nothing found. The script has the last word, because until it
 * has opened the real screen the check can't be complete.
 *
 * @param array    $database  Result of pxuc_database_accounts().
 * @param array    $screen    Result of pxuc_users_screen_accounts().
 * @param array    $result    Result of pxuc_compare().
 * @param string[] $names     Usernames, keyed by account ID.
 * @param bool     $check_all Whether to check every account on the real screen, or only administrators.
 */
function pxuc_render_summary( array $database, array $screen, array $result, array $names, $check_all ) {
	$missing     = $result['missing'];
	$in_database = count( $database['admins'] );
	$on_screen   = count( array_diff( $database['admins'], $missing ) );
	$powerful    = count( $database['powerful'] );

	wp_add_inline_script(
		'pxuc-admin',
		'window.pxucData = ' . wp_json_encode(
			array(
				'usersUrl'   => admin_url( 'users.php' ),
				'checkAll'   => $check_all,
				'admins'     => $database['admins'],
				'missing'    => $missing,
				'names'      => (object) $names,
				'differs'    => $result['differs'],
				'incomplete' => (bool) $result['problems'],
				'powerful'   => $powerful > 0,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
		) . ';',
		'before'
	);

	$counts = null === $screen['ids'] ? '' : sprintf(
		/* translators: 1: number of administrators on the Users screen, 2: number of administrators in the database. */
		_n( 'Users screen: %1$s administrator. Database: %2$s.', 'Users screen: %1$s administrators. Database: %2$s.', $on_screen, 'we-are-pixelate-hidden-user-check' ),
		number_format_i18n( $on_screen ),
		number_format_i18n( $in_database )
	);

	if ( $missing ) {
		$state    = 'bad';
		$headline = $counts;
		$detail   = sprintf(
			/* translators: %s: number of accounts. */
			_n( '%s account is in the database but not on your Users screen:', '%s accounts are in the database but not on your Users screen:', count( $missing ), 'we-are-pixelate-hidden-user-check' ),
			number_format_i18n( count( $missing ) )
		);
	} else {
		$state    = $result['differs'] ? 'differs' : 'incomplete';
		$headline = $result['differs']
			? __( 'The number of administrators doesn’t match.', 'we-are-pixelate-hidden-user-check' )
			: __( 'No hidden accounts found so far, but the check isn’t complete.', 'we-are-pixelate-hidden-user-check' );
		$detail   = $counts;
	}

	echo '<div id="pxuc-summary" class="pxuc-summary pxuc-summary-' . esc_attr( $state ) . '">';
	echo '<p class="pxuc-headline">' . esc_html( $headline ) . '</p>';
	echo '<p class="pxuc-detail">' . esc_html( $detail ) . '</p>';

	echo '<ul class="pxuc-names">';
	foreach ( array_slice( $missing, 0, PXUC_MAX_NAMES ) as $id ) {
		/* translators: 1: username, 2: account ID number. */
		echo '<li>' . esc_html( sprintf( __( '%1$s (ID %2$s)', 'we-are-pixelate-hidden-user-check' ), $names[ $id ] ?? '?', $id ) ) . '</li>';
	}
	if ( count( $missing ) > PXUC_MAX_NAMES ) {
		/* translators: %s: number of accounts. */
		echo '<li>' . esc_html( sprintf( __( 'and %s more, marked “No” in the table below', 'we-are-pixelate-hidden-user-check' ), number_format_i18n( count( $missing ) - PXUC_MAX_NAMES ) ) ) . '</li>';
	}
	echo '</ul>';

	$notes = array();
	if ( $result['differs'] ) {
		$notes[] = sprintf(
			/* translators: 1: WordPress's own count of administrators, 2: number of administrators in the database. */
			__( 'WordPress counts %1$s administrators, but the database has %2$s. A plugin may be changing the count, or using an old one.', 'we-are-pixelate-hidden-user-check' ),
			number_format_i18n( $screen['admin_count'] ),
			number_format_i18n( $in_database )
		);
	}
	foreach ( array_unique( $result['problems'] ) as $problem ) {
		$notes[] = pxuc_problem_text( $problem, $database );
	}
	if ( $powerful ) {
		$notes[] = sprintf(
			/* translators: %s: number of accounts. */
			_n( '%s account has administrator powers without being an Administrator. That can be genuine, but make sure you know why.', '%s accounts have administrator powers without being Administrators. That can be genuine, but make sure you know why.', $powerful, 'we-are-pixelate-hidden-user-check' ),
			number_format_i18n( $powerful )
		);
	}
	echo '<div class="pxuc-notes">';
	foreach ( $notes as $note ) {
		echo '<p>' . esc_html( $note ) . '</p>';
	}
	echo '</div>';

	// The script replaces this once it has opened the real screen.
	echo '<p class="pxuc-status" role="status">' . esc_html__( 'Your real Users screen hasn’t been opened, because that part of the check needs JavaScript. Open the Users screen yourself and make sure every administrator listed here is on it.', 'we-are-pixelate-hidden-user-check' ) . '</p>';
	/* translators: %s: date and time. */
	echo '<p class="pxuc-time">' . esc_html( sprintf( __( 'Checked on %s. Reload this page to check again.', 'we-are-pixelate-hidden-user-check' ), pxuc_date( time() ) ) ) . '</p>';
	echo '</div>';
}

/**
 * Outputs what to do next, and what the check can't tell you.
 *
 * @param bool $found Whether any accounts are hidden or the numbers don't match.
 */
function pxuc_render_advice( $found ) {
	echo '<div class="pxuc-advice">';
	echo '<div>';

	// The script swaps these two if the real Users screen changes the result.
	echo '<div class="pxuc-if-hidden"' . ( $found ? '' : ' hidden' ) . '>';
	echo '<h2>' . esc_html__( 'If something looks wrong', 'we-are-pixelate-hidden-user-check' ) . '</h2>';
	echo '<p>' . esc_html__( 'Treat this as a possible break-in until someone has looked into it. A few genuine plugins hide accounts on purpose, such as a support login, so ask before assuming the worst.', 'we-are-pixelate-hidden-user-check' ) . '</p>';
	echo '<p>' . esc_html__( 'Show this page to your web developer or host. Don’t just delete the account: note its details first, and find the code that hid it, or it may come back.', 'we-are-pixelate-hidden-user-check' ) . '</p>';
	echo '</div>';

	echo '<div class="pxuc-if-clear"' . ( $found ? ' hidden' : '' ) . '>';
	echo '<h2>' . esc_html__( 'If you don’t recognise someone', 'we-are-pixelate-hidden-user-check' ) . '</h2>';
	echo '<p>' . esc_html__( 'Ask your web developer or host who the account belongs to before you delete it. Note its details first, in case it turns out to be a break-in.', 'we-are-pixelate-hidden-user-check' ) . '</p>';
	echo '</div>';

	printf(
		'<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
		esc_url( 'https://blog.sucuri.net/2026/12/rogue-admin-users-in-wordpress-how-to-find-remove-prevent-malicious-accounts.html' ),
		esc_html__( 'Sucuri’s guide to rogue administrators (opens in a new tab)', 'we-are-pixelate-hidden-user-check' )
	);

	echo '</div><div>';
	echo '<h2>' . esc_html__( 'A clean result isn’t proof', 'we-are-pixelate-hidden-user-check' ) . '</h2>';
	echo '<p>' . esc_html__( 'This check runs inside the same WordPress as any harmful code, and that code can load first. If it’s determined enough, it could change what you see here. After a hack, ask your host to check the database directly as well. Also look for administrators you don’t recognise, even if they’re marked “Yes”.', 'we-are-pixelate-hidden-user-check' ) . '</p>';
	echo '</div></div>';
}

/**
 * Works out which accounts to show in the table.
 *
 * @param array $database Result of pxuc_database_accounts().
 * @param int[] $missing  IDs that aren't on the Users screen.
 * @return array{views:array,name:string,page:int,pages:int,ids:int[]}
 */
function pxuc_current_view( array $database, array $missing ) {
	$views = array(
		'all'    => array( __( 'All', 'we-are-pixelate-hidden-user-check' ), $database['ids'] ),
		'admins' => array( __( 'Administrators', 'we-are-pixelate-hidden-user-check' ), $database['admins'] ),
	);
	if ( $missing ) {
		$views['missing'] = array( __( 'Not on Users screen', 'we-are-pixelate-hidden-user-check' ), $missing );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- These only choose which rows to show. Nothing is changed.
	$name = isset( $_GET['pxuc_view'] ) && is_string( $_GET['pxuc_view'] ) ? sanitize_key( wp_unslash( $_GET['pxuc_view'] ) ) : 'all';
	$page = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
	// phpcs:enable
	if ( ! isset( $views[ $name ] ) ) {
		$name = 'all';
	}
	$ids   = $views[ $name ][1];
	$pages = max( 1, (int) ceil( count( $ids ) / PXUC_PER_PAGE ) );
	$page  = min( max( 1, $page ), $pages );

	return array(
		'views' => $views,
		'name'  => $name,
		'page'  => $page,
		'pages' => $pages,
		'ids'   => array_slice( $ids, ( $page - 1 ) * PXUC_PER_PAGE, PXUC_PER_PAGE ),
	);
}

/**
 * Outputs the views, the accounts table and its page links.
 *
 * @param array        $view     Result of pxuc_current_view().
 * @param array[]|null $accounts Result of pxuc_database_details().
 * @param array        $database Result of pxuc_database_accounts().
 * @param int[]        $missing  IDs that aren't on the Users screen.
 */
function pxuc_render_accounts( array $view, $accounts, array $database, array $missing ) {
	$base_url = menu_page_url( 'we-are-pixelate-hidden-user-check', false );

	echo '<h2>' . esc_html__( 'Every account in the database', 'we-are-pixelate-hidden-user-check' ) . '</h2>';

	echo '<ul class="subsubsub">';
	foreach ( $view['views'] as $key => $item ) {
		printf(
			'<li class="%5$s">%6$s<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a></li>',
			esc_url( add_query_arg( 'pxuc_view', $key, $base_url ) ),
			$key === $view['name'] ? ' class="current" aria-current="page"' : '',
			esc_html( $item[0] ),
			esc_html( number_format_i18n( count( $item[1] ) ) ),
			esc_attr( 'pxuc-view-' . $key ),
			'all' === $key ? '' : ' | '
		);
	}
	echo '</ul>';

	if ( null === $accounts ) {
		pxuc_notice( 'error', __( 'The account details couldn’t be read from the database.', 'we-are-pixelate-hidden-user-check' ) );
		return;
	}

	$columns = array(
		__( 'ID', 'we-are-pixelate-hidden-user-check' ),
		__( 'Username', 'we-are-pixelate-hidden-user-check' ),
		__( 'On Users screen?', 'we-are-pixelate-hidden-user-check' ),
		__( 'Role', 'we-are-pixelate-hidden-user-check' ),
		__( 'Display name', 'we-are-pixelate-hidden-user-check' ),
		__( 'Email', 'we-are-pixelate-hidden-user-check' ),
		__( 'Registered', 'we-are-pixelate-hidden-user-check' ),
		__( 'Active session?', 'we-are-pixelate-hidden-user-check' ),
		__( 'Application passwords', 'we-are-pixelate-hidden-user-check' ),
		__( 'Published or private posts', 'we-are-pixelate-hidden-user-check' ),
	);

	echo '<div class="pxuc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Accounts', 'we-are-pixelate-hidden-user-check' ) . '">';
	echo '<table class="widefat pxuc-table"><thead><tr>';
	foreach ( $columns as $column ) {
		echo '<th scope="col">' . esc_html( $column ) . '</th>';
	}
	echo '</tr></thead><tbody>';

	if ( ! $accounts ) {
		echo '<tr><td colspan="' . esc_attr( (string) count( $columns ) ) . '">' . esc_html__( 'No accounts to show.', 'we-are-pixelate-hidden-user-check' ) . '</td></tr>';
	}
	$is_missing  = array_fill_keys( $missing, true );
	$is_powerful = array_fill_keys( $database['powerful'], true );
	foreach ( $accounts as $account ) {
		pxuc_render_account_row( $account, isset( $is_missing[ $account['id'] ] ), isset( $is_powerful[ $account['id'] ] ) );
	}
	echo '</tbody></table></div>';

	if ( $view['pages'] > 1 ) {
		$links = paginate_links(
			array(
				'base'    => add_query_arg(
					array(
						'pxuc_view' => $view['name'],
						'paged'     => '%#%',
					),
					$base_url
				),
				'format'  => '',
				'current' => $view['page'],
				'total'   => $view['pages'],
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
	$yes     = __( 'Yes', 'we-are-pixelate-hidden-user-check' );
	$no      = __( 'No', 'we-are-pixelate-hidden-user-check' );
	// Stored details that are damaged, too big or repeated.
	$unknown = __( 'Unknown', 'we-are-pixelate-hidden-user-check' );

	$class = $is_missing ? 'pxuc-missing' : ( $is_powerful ? 'pxuc-powerful' : '' );
	echo '<tr id="' . esc_attr( 'pxuc-account-' . $account['id'] ) . '" class="' . esc_attr( $class ) . '">';
	echo '<td>' . esc_html( (string) $account['id'] ) . '</td>';
	echo '<th scope="row">' . esc_html( $account['username'] );
	if ( get_current_user_id() === $account['id'] ) {
		echo ' <span class="pxuc-you">' . esc_html__( '(you)', 'we-are-pixelate-hidden-user-check' ) . '</span>';
	}
	echo '</th>';
	echo '<td class="pxuc-on-screen">' . esc_html( $is_missing ? $no : $yes ) . '</td>';
	echo '<td>' . esc_html( null === $account['roles'] ? $unknown : pxuc_role_names( $account['roles'] ) );
	if ( $is_powerful ) {
		echo '<strong class="pxuc-powers">' . esc_html__( 'Has administrator powers', 'we-are-pixelate-hidden-user-check' ) . '</strong>';
	}
	echo '</td>';
	echo '<td>' . esc_html( $account['display_name'] ) . '</td>';
	echo '<td>' . esc_html( $account['email'] ) . '</td>';
	// WordPress stores this date in UTC.
	echo '<td>' . esc_html( pxuc_date( max( 0, (int) strtotime( $account['registered'] . ' UTC' ) ) ) ) . '</td>';
	echo '<td>' . esc_html( null === $account['logged_in'] ? $unknown : ( $account['logged_in'] ? $yes : $no ) ) . '</td>';
	echo '<td>' . esc_html( null === $account['app_passwords'] ? $unknown : number_format_i18n( $account['app_passwords'] ) ) . '</td>';
	echo '<td>' . esc_html( number_format_i18n( $account['posts'] ) ) . '</td>';
	echo '</tr>';
}

/**
 * Turns stored roles and permissions into readable names.
 *
 * @param array $capabilities Result of pxuc_stored_capabilities().
 * @return string
 */
function pxuc_role_names( array $capabilities ) {
	$known = wp_roles()->get_names();
	$names = array();
	foreach ( $capabilities as $name => $granted ) {
		if ( isset( $known[ $name ] ) ) {
			// WordPress gives the role even if the stored value is false.
			$names[] = translate_user_role( $known[ $name ] );
		} elseif ( $granted ) {
			/* translators: %s: name of a WordPress permission, e.g. manage_options. */
			$names[] = sprintf( __( 'extra permission: %s', 'we-are-pixelate-hidden-user-check' ), $name );
		}
	}
	return $names ? implode( ', ', $names ) : __( 'None', 'we-are-pixelate-hidden-user-check' );
}

/**
 * Outputs the list of files WordPress loads by itself.
 */
function pxuc_render_automatic_files() {
	$files = pxuc_automatic_files();

	echo '<h2>' . esc_html__( 'Files WordPress loads by itself', 'we-are-pixelate-hidden-user-check' ) . '</h2>';
	echo '<p class="pxuc-intro">' . esc_html__( 'Must-use plugins run automatically and can’t be switched off from the Plugins screen. Drop-ins replace part of WordPress, such as how it talks to the database. Code that hides an account often lives in files like these. Hosts and genuine plugins use them too, so a file here isn’t a problem in itself. Ask about any you don’t recognise.', 'we-are-pixelate-hidden-user-check' ) . '</p>';

	if ( null === $files ) {
		pxuc_notice( 'warning', __( 'The must-use plugins folder exists but couldn’t be read.', 'we-are-pixelate-hidden-user-check' ) );
		return;
	}
	if ( ! $files ) {
		echo '<p>' . esc_html__( 'There are no must-use plugins or drop-ins on this website.', 'we-are-pixelate-hidden-user-check' ) . '</p>';
		return;
	}

	$unknown = __( 'Unknown', 'we-are-pixelate-hidden-user-check' );

	echo '<div class="pxuc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Files WordPress loads by itself', 'we-are-pixelate-hidden-user-check' ) . '">';
	echo '<table class="widefat striped pxuc-table pxuc-files"><thead><tr>';
	echo '<th scope="col">' . esc_html__( 'File', 'we-are-pixelate-hidden-user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Type', 'we-are-pixelate-hidden-user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Size', 'we-are-pixelate-hidden-user-check' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Last modified', 'we-are-pixelate-hidden-user-check' ) . '</th>';
	echo '</tr></thead><tbody>';
	foreach ( $files as $file ) {
		$size = null === $file['size'] ? $unknown : (string) size_format( $file['size'] );
		echo '<tr>';
		echo '<th scope="row">' . esc_html( $file['name'] ) . '</th>';
		echo '<td>' . esc_html( 'drop-in' === $file['type'] ? __( 'Drop-in', 'we-are-pixelate-hidden-user-check' ) : __( 'Must-use plugin', 'we-are-pixelate-hidden-user-check' ) ) . '</td>';
		echo '<td>' . esc_html( $file['folder'] ? __( 'Folder', 'we-are-pixelate-hidden-user-check' ) : $size ) . '</td>';
		echo '<td>' . esc_html( pxuc_date( $file['modified'] ) ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}
