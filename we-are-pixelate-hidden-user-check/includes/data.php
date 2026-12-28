<?php
/**
 * Reads the accounts, from the database and as the Users screen sees them.
 *
 * Everything in this file only reads. Nothing is written, saved or sent.
 *
 * @package Hidden_User_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs one SELECT over WordPress's own database connection and returns its rows.
 *
 * Code that hides an account can hook the 'query' filter, which rewrites the
 * SQL WordPress runs, including a direct SELECT on the users table. So that
 * filter is set aside while each of these reads runs, and put back exactly as it
 * was straight afterwards, including if the read fails.
 *
 * WordPress uses the same filter to tidy up its own % placeholders. It adds that
 * callback inside prepare(), so prepare() has to run after the filter is set aside.
 *
 * @param string $sql    SQL with $wpdb->prepare() placeholders.
 * @param array  $values Values for the placeholders.
 * @return array[]|null Rows (possibly none), or null if the read failed.
 */
function pxuc_select( $sql, array $values ) {
	global $wpdb, $wp_filter;

	$had_filter   = isset( $wp_filter['query'] );
	$query_filter = $had_filter ? $wp_filter['query'] : null;
	unset( $wp_filter['query'] );

	// Failures are reported in plain words on the page, never as raw SQL.
	$suppressed = $wpdb->suppress_errors( true );

	try {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is always a fixed string from this file, and is prepared here. The check has to read the live tables, not a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );

		return $wpdb->last_error || ! is_array( $rows ) ? null : $rows;
	} catch ( Throwable $error ) {
		return null;
	} finally {
		$wpdb->suppress_errors( $suppressed );
		unset( $wp_filter['query'] );
		if ( $had_filter ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Putting the original value back.
			$wp_filter['query'] = $query_filter;
		}
	}
}

/**
 * The real table names and the site's roles key, from wp-config.php.
 *
 * @return array{users:string,usermeta:string,posts:string,capabilities:string}
 */
function pxuc_tables() {
	global $table_prefix;

	return array(
		'users'        => defined( 'CUSTOM_USER_TABLE' ) ? CUSTOM_USER_TABLE : $table_prefix . 'users',
		'usermeta'     => defined( 'CUSTOM_USER_META_TABLE' ) ? CUSTOM_USER_META_TABLE : $table_prefix . 'usermeta',
		'posts'        => $table_prefix . 'posts',
		'capabilities' => $table_prefix . 'capabilities',
	);
}

/**
 * Turns a stored value back into an array, without ever creating objects.
 *
 * @param mixed $value Raw value from the usermeta table. Null if it was too big to read.
 * @return array|null Null if it isn't a readable array.
 */
function pxuc_stored_array( $value ) {
	if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
		return null;
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- WordPress stores these values serialised. Objects are refused, depth is limited, and damaged data is reported as unknown.
	$array = @unserialize(
		$value,
		array(
			'allowed_classes' => false,
			'max_depth'       => 10,
		)
	);

	return is_array( $array ) ? $array : null;
}

/**
 * Reads an account's stored roles and permissions.
 *
 * @param mixed $value Raw value of the capabilities user meta.
 * @return array<string,mixed>|null Null if it isn't in the form WordPress uses.
 */
function pxuc_stored_capabilities( $value ) {
	$capabilities = pxuc_stored_array( $value );
	if ( null === $capabilities ) {
		return null;
	}
	foreach ( $capabilities as $name => $granted ) {
		if ( ! is_string( $name ) || ! is_scalar( $granted ) ) {
			return null;
		}
	}
	return $capabilities;
}

/**
 * Permissions that would let somebody take over the website.
 *
 * @return string[]
 */
function pxuc_powerful_permissions() {
	return array( 'manage_options', 'edit_users', 'create_users', 'promote_users', 'install_plugins', 'activate_plugins', 'update_plugins', 'edit_plugins', 'edit_themes', 'edit_files' );
}

/**
 * The permissions a role gives.
 *
 * @param string $role Role key.
 * @return array<string,mixed>
 */
function pxuc_role_permissions( $role ) {
	$details = wp_roles()->get_role( $role );

	return $details ? (array) $details->capabilities : array();
}

/**
 * Whether an account is an administrator, or has similar powers.
 *
 * Follows WP_User::get_role_caps(). An account has a role if the role's name is
 * stored at all, even with the value false. Permissions stored on the account
 * itself then override the ones its roles give, so those can be denied.
 *
 * @param array $capabilities Result of pxuc_stored_capabilities().
 * @return string 'admin', 'powerful' or 'other'.
 */
function pxuc_access_level( array $capabilities ) {
	if ( array_key_exists( 'administrator', $capabilities ) ) {
		return 'admin';
	}

	$permissions = array();
	foreach ( array_keys( $capabilities ) as $name ) {
		$permissions = array_merge( $permissions, pxuc_role_permissions( $name ) );
	}
	$permissions = array_filter( array_merge( $permissions, $capabilities ) );

	return array_intersect( pxuc_powerful_permissions(), array_keys( $permissions ) ) ? 'powerful' : 'other';
}

/**
 * Lists every account ID in the database: administrators first, then accounts
 * with administrator powers, then the rest. Newest first within each group.
 *
 * Only the roles that could matter are read in full: ones that mention a powerful
 * role or permission, and ones that aren't in the usual form. Roles left behind by
 * deleted accounts are ignored, because nobody can log in with them.
 *
 * @return array{ids:int[],admins:int[],powerful:int[],unreadable:int[],repeated:int[]}|null Null if the tables couldn't be read.
 */
function pxuc_database_accounts() {
	global $wpdb;

	$tables = pxuc_tables();
	$names  = array_merge( array( 'administrator' ), pxuc_powerful_permissions() );
	foreach ( array_keys( wp_roles()->roles ) as $role ) {
		if ( array_intersect_key( array_filter( pxuc_role_permissions( (string) $role ) ), array_flip( pxuc_powerful_permissions() ) ) ) {
			$names[] = (string) $role;
		}
	}
	$likes = array();
	foreach ( array_unique( $names ) as $name ) {
		$likes[] = '%"' . $wpdb->esc_like( $name ) . '"%';
	}

	$users    = pxuc_select(
		'SELECT ID FROM %i ORDER BY user_registered DESC, ID DESC',
		array( $tables['users'] )
	);
	$roles    = pxuc_select(
		'SELECT user_id, IF( LENGTH( meta_value ) > %d, NULL, meta_value ) AS meta_value FROM %i WHERE meta_key = %s AND ( meta_value IS NULL OR LENGTH( meta_value ) > %d OR meta_value NOT LIKE %s OR ' . implode( ' OR ', array_fill( 0, count( $likes ), 'meta_value LIKE %s' ) ) . ' ) ORDER BY umeta_id',
		array_merge( array( PXUC_MAX_BYTES, $tables['usermeta'], $tables['capabilities'], PXUC_MAX_BYTES, 'a:%{%}' ), $likes )
	);
	$repeated = pxuc_select(
		'SELECT user_id FROM %i WHERE meta_key = %s GROUP BY user_id HAVING COUNT(*) > 1',
		array( $tables['usermeta'], $tables['capabilities'] )
	);
	if ( ! $users || null === $roles || null === $repeated ) {
		return null;
	}

	// WordPress only uses the first record, which may not be one of those above.
	$repeated = array_map( 'intval', array_column( $repeated, 'user_id' ) );
	if ( $repeated ) {
		$some  = array_slice( $repeated, 0, PXUC_PER_PAGE );
		$first = pxuc_select(
			'SELECT user_id, IF( LENGTH( meta_value ) > %d, NULL, meta_value ) AS meta_value FROM %i WHERE meta_key = %s AND user_id IN ( ' . implode( ', ', array_fill( 0, count( $some ), '%d' ) ) . ' ) ORDER BY umeta_id',
			array_merge( array( PXUC_MAX_BYTES, $tables['usermeta'], $tables['capabilities'] ), $some )
		);
		if ( null === $first ) {
			return null;
		}
		$roles = array_merge( $first, $roles );
	}

	$levels = array();
	foreach ( $roles as $row ) {
		$id = (int) $row['user_id'];
		if ( ! isset( $levels[ $id ] ) ) {
			$capabilities  = pxuc_stored_capabilities( $row['meta_value'] );
			$levels[ $id ] = null === $capabilities ? 'unreadable' : pxuc_access_level( $capabilities );
		}
	}

	$groups = array(
		'admin'      => array(),
		'powerful'   => array(),
		'unreadable' => array(),
		'other'      => array(),
	);
	foreach ( $users as $row ) {
		$id = (int) $row['ID'];

		$groups[ $levels[ $id ] ?? 'other' ][] = $id;
	}
	$ids = array_merge( $groups['admin'], $groups['powerful'], $groups['unreadable'], $groups['other'] );

	return array(
		'ids'        => $ids,
		'admins'     => $groups['admin'],
		'powerful'   => $groups['powerful'],
		'unreadable' => $groups['unreadable'],
		'repeated'   => $repeated ? array_values( array_intersect( $repeated, $ids ) ) : array(),
	);
}

/**
 * Reads which of these accounts are in the database at this moment.
 *
 * @param int[] $ids Account IDs.
 * @return string[]|null Usernames, keyed by account ID. Null if the table couldn't be read.
 */
function pxuc_database_names( array $ids ) {
	$names = array();
	foreach ( array_chunk( $ids, 1000 ) as $some ) {
		$rows = pxuc_select(
			'SELECT ID, user_login FROM %i WHERE ID IN ( ' . implode( ', ', array_fill( 0, count( $some ), '%d' ) ) . ' )',
			array_merge( array( pxuc_tables()['users'] ), $some )
		);
		if ( null === $rows ) {
			return null;
		}
		foreach ( $rows as $row ) {
			$names[ (int) $row['ID'] ] = (string) $row['user_login'];
		}
	}
	return $names;
}

/**
 * Reads the details of some accounts from the database.
 *
 * Roles, sessions and application passwords are null if what's stored can't be
 * relied on: it's damaged, too big, or there's more than one record.
 *
 * @param int[] $ids Account IDs, in the order wanted.
 * @return array[]|null One array per account found, or null if the tables couldn't be read.
 */
function pxuc_database_details( array $ids ) {
	if ( ! $ids ) {
		return array();
	}

	$tables = pxuc_tables();
	$marks  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

	$users = pxuc_select(
		"SELECT ID, user_login, display_name, user_email, user_registered FROM %i WHERE ID IN ( $marks )",
		array_merge( array( $tables['users'] ), $ids )
	);
	$meta  = pxuc_select(
		"SELECT user_id, meta_key, IF( LENGTH( meta_value ) > %d, NULL, meta_value ) AS meta_value FROM %i WHERE meta_key IN ( %s, 'session_tokens', '_application_passwords' ) AND user_id IN ( $marks )",
		array_merge( array( PXUC_MAX_BYTES, $tables['usermeta'], $tables['capabilities'] ), $ids )
	);
	$posts = pxuc_select(
		"SELECT post_author, COUNT(*) AS total FROM %i WHERE post_type = 'post' AND post_status IN ( 'publish', 'private' ) AND post_author IN ( $marks ) GROUP BY post_author",
		array_merge( array( $tables['posts'] ), $ids )
	);
	if ( null === $users || null === $meta || null === $posts ) {
		return null;
	}

	$stored = array();
	foreach ( $meta as $row ) {
		$stored[ (int) $row['user_id'] ][ $row['meta_key'] ][] = $row['meta_value'];
	}
	$totals   = array_column( $posts, 'total', 'post_author' );
	$accounts = array_fill_keys( $ids, null );
	foreach ( $users as $row ) {
		$id = (int) $row['ID'];

		$accounts[ $id ] = array(
			'id'            => $id,
			'username'      => (string) $row['user_login'],
			'display_name'  => (string) $row['display_name'],
			'email'         => (string) $row['user_email'],
			'registered'    => (string) $row['user_registered'],
			'roles'         => pxuc_only_value( $stored[ $id ][ $tables['capabilities'] ] ?? array(), 'pxuc_stored_capabilities' ),
			'logged_in'     => pxuc_has_live_session( pxuc_only_value( $stored[ $id ]['session_tokens'] ?? array(), 'pxuc_stored_array' ) ),
			'app_passwords' => pxuc_count_app_passwords( pxuc_only_value( $stored[ $id ]['_application_passwords'] ?? array(), 'pxuc_stored_array' ) ),
			'posts'         => (int) ( $totals[ $id ] ?? 0 ),
		);
	}

	return array_values( array_filter( $accounts ) );
}

/**
 * Decodes a value that should only be stored once.
 *
 * @param array    $values Raw values found.
 * @param callable $decode Function that decodes one.
 * @return array|null Empty if nothing is stored, null if it can't be relied on.
 */
function pxuc_only_value( array $values, $decode ) {
	if ( ! $values ) {
		return array();
	}
	return 1 === count( $values ) ? $decode( $values[0] ) : null;
}

/**
 * Whether any stored login session hasn't expired yet.
 *
 * @param array|null $sessions Value of the session_tokens user meta.
 * @return bool|null Null if that can't be told.
 */
function pxuc_has_live_session( $sessions ) {
	if ( null === $sessions ) {
		return null;
	}
	$live = false;
	foreach ( $sessions as $session ) {
		$expires = is_array( $session ) ? ( $session['expiration'] ?? null ) : $session;
		if ( ! is_numeric( $expires ) ) {
			return null;
		}
		$live = $live || $expires > time();
	}
	return $live;
}

/**
 * Counts application passwords. Only how many, never what they are.
 *
 * @param array|null $passwords Value of the _application_passwords user meta.
 * @return int|null Null if that can't be told.
 */
function pxuc_count_app_passwords( $passwords ) {
	if ( null === $passwords || array_filter( $passwords, 'is_array' ) !== $passwords ) {
		return null;
	}
	return count( $passwords );
}

/**
 * Lists the accounts WordPress gives the Users screen, with every filter active.
 *
 * This is the first half of the check, and only an approximation: it uses the
 * same arguments and filter as WP_Users_List_Table::prepare_items(), but asks for
 * every ID at once rather than one screenful of full accounts, and doesn't run the
 * rest of the screen. The second half, in assets/admin.js, opens the real screen.
 *
 * Hiding code often only runs on the Users screen itself. This page shares its
 * address (users.php), and while the list is being read WordPress is told the
 * current screen is the Users screen too. That's put back straight afterwards.
 *
 * WordPress's user query cache is left on, because the Users screen uses it too.
 *
 * @return array{ids:int[]|null,admin_count:int|null} Either is null if WordPress didn't give a usable answer.
 */
function pxuc_users_screen_accounts() {
	$had_screen      = array_key_exists( 'current_screen', $GLOBALS );
	$previous_screen = $had_screen ? $GLOBALS['current_screen'] : null;
	$ids             = null;
	$admin_count     = null;

	try {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary, and restored below: see the note above this function.
		$GLOBALS['current_screen'] = WP_Screen::get( 'users' );

		$args = array(
			'number' => -1,
			'offset' => 0,
			'role'   => '',
			'search' => '',
			'fields' => 'all_with_meta',
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A WordPress core filter, applied here because the Users screen applies it.
		$args = (array) apply_filters( 'users_list_table_query_args', $args );

		// Only the IDs are needed, and all of them rather than one screenful.
		$args['fields'] = 'ID';
		$args['number'] = -1;
		$args['offset'] = 0;
		unset( $args['paged'] );

		$ids    = pxuc_valid_ids( get_users( $args ) );
		$counts = count_users();
		if ( isset( $counts['total_users'], $counts['avail_roles'] ) && is_array( $counts['avail_roles'] ) ) {
			// WordPress leaves a role out if nobody has it.
			$count       = $counts['avail_roles']['administrator'] ?? 0;
			$admin_count = is_numeric( $count ) ? (int) $count : null;
		}
	} catch ( Throwable $error ) {
		// Another plugin's code failed. Whatever is still null is reported as unknown.
		unset( $error );
	} finally {
		if ( $had_screen ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Putting the original value back.
			$GLOBALS['current_screen'] = $previous_screen;
		} else {
			unset( $GLOBALS['current_screen'] );
		}
	}

	return array(
		'ids'         => $ids,
		'admin_count' => $admin_count,
	);
}

/**
 * Checks that a list from WordPress really is a list of account IDs.
 *
 * @param mixed $ids What get_users() returned. Other plugins can change it.
 * @return int[]|null Null if anything in it isn't an ID.
 */
function pxuc_valid_ids( $ids ) {
	if ( ! is_array( $ids ) ) {
		return null;
	}
	$valid = array();
	foreach ( $ids as $id ) {
		if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
			return null;
		}
		$valid[ (int) $id ] = true;
	}
	return array_keys( $valid );
}

/**
 * Compares the two lists.
 *
 * @param array $database Result of pxuc_database_accounts().
 * @param array $screen   Result of pxuc_users_screen_accounts().
 * @return array{missing:int[],differs:bool,problems:string[]} Hidden accounts, whether WordPress's
 *               administrator count is different, and reasons the check isn't complete.
 */
function pxuc_compare( array $database, array $screen ) {
	$missing  = array();
	$problems = array();

	if ( null === $screen['ids'] ) {
		$problems[] = 'no_list';
	} else {
		// Accounts can be added or deleted between the two reads, so look again.
		$missing = array_values( array_diff( $database['ids'], $screen['ids'] ) );
		$extra   = array_values( array_diff( $screen['ids'], $database['ids'] ) );
		$now     = pxuc_database_names( array_merge( $missing, $extra ) );
		if ( null === $now ) {
			$problems[] = 'read_failed';
		} else {
			$missing = array_values( array_filter( $missing, fn( $id ) => isset( $now[ $id ] ) ) );
			if ( array_diff( $extra, array_keys( $now ) ) ) {
				$problems[] = 'unknown_ids';
			}
		}
	}

	if ( null === $screen['admin_count'] ) {
		$problems[] = 'no_count';
	}
	if ( $database['unreadable'] ) {
		$problems[] = 'unreadable';
	}
	if ( $database['repeated'] ) {
		$problems[] = 'repeated';
	}

	return array(
		'missing'  => $missing,
		'differs'  => null !== $screen['admin_count'] && count( $database['admins'] ) !== $screen['admin_count'],
		'problems' => $problems,
	);
}

/**
 * Lists the files WordPress loads by itself: must-use plugins, and "drop-ins",
 * which replace parts of WordPress. Names, sizes and dates only, never contents.
 *
 * @return array[]|null Files and folders, or null if the must-use folder exists but can't be read.
 */
function pxuc_automatic_files() {
	$paths = array();
	// is_link() too, so a broken link still shows up.
	foreach ( array( 'advanced-cache.php', 'db.php', 'db-error.php', 'fatal-error-handler.php', 'install.php', 'maintenance.php', 'object-cache.php', 'php-error.php' ) as $name ) {
		$path = WP_CONTENT_DIR . '/' . $name;
		if ( file_exists( $path ) || is_link( $path ) ) {
			$paths[] = array( $path, 'drop-in' );
		}
	}

	if ( is_dir( WPMU_PLUGIN_DIR ) ) {
		try {
			foreach ( new DirectoryIterator( WPMU_PLUGIN_DIR ) as $item ) {
				if ( ! $item->isDot() ) {
					$paths[] = array( $item->getPathname(), 'must-use' );
				}
			}
		} catch ( Exception $error ) {
			return null;
		}
	}

	$files = array();
	foreach ( $paths as list( $path, $type ) ) {
		$file   = new SplFileInfo( $path );
		$folder = $file->isDir();
		try {
			$size     = $folder ? null : $file->getSize();
			$modified = $file->getMTime();
		} catch ( RuntimeException $error ) {
			// A broken link, or the file went or can't be read.
			$size     = null;
			$modified = null;
		}
		$files[] = array(
			'name'     => $file->getFilename(),
			'type'     => $type,
			'folder'   => $folder,
			'size'     => $size,
			'modified' => $modified,
		);
	}
	usort( $files, fn( $a, $b ) => array( $a['type'], $a['name'] ) <=> array( $b['type'], $b['name'] ) );

	return $files;
}
