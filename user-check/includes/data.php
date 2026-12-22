<?php
/**
 * Reads the accounts, from the database and as the Users screen sees them.
 *
 * Everything in this file only reads. Nothing is written, saved or sent.
 *
 * @package User_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs one SELECT over WordPress's own database connection and returns its rows.
 *
 * Code that hides an account can hook the 'query' filter, which rewrites the
 * SQL WordPress runs, including a direct SELECT on the users table. So that
 * filter is set aside while each of these reads runs, and put back straight
 * afterwards.
 *
 * @param string $sql    SQL with $wpdb->prepare() placeholders.
 * @param array  $values Values for the placeholders.
 * @return array[]|null Rows, or null if the query failed.
 */
function pxuc_select( $sql, array $values ) {
	global $wpdb, $wp_filter;

	$query_filter = $wp_filter['query'] ?? null;
	unset( $wp_filter['query'] );

	try {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is always a fixed string from this file, and is prepared here. The check has to read the live tables, not a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );
	} finally {
		if ( null !== $query_filter ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Putting the original value back.
			$wp_filter['query'] = $query_filter;
		}
	}

	return $wpdb->last_error ? null : $rows;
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
 * @param mixed $value Raw value from the usermeta table.
 * @return array
 */
function pxuc_stored_array( $value ) {
	if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
		return array();
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- WordPress stores these values serialised. Objects are refused, and damaged data is treated as empty.
	$array = @unserialize( $value, array( 'allowed_classes' => false ) );

	return is_array( $array ) ? $array : array();
}

/**
 * Lists every account ID in the database, administrators first, then newest first.
 *
 * @return array{ids:int[],admins:int[]}|null Null if the tables couldn't be read.
 */
function pxuc_database_accounts() {
	$tables = pxuc_tables();

	$users = pxuc_select(
		'SELECT ID FROM %i ORDER BY user_registered DESC, ID DESC',
		array( $tables['users'] )
	);
	$roles = pxuc_select(
		'SELECT user_id, meta_value FROM %i WHERE meta_key = %s AND meta_value LIKE %s',
		array( $tables['usermeta'], $tables['capabilities'], '%"administrator"%' )
	);
	if ( ! $users || null === $roles ) {
		return null;
	}

	$is_admin = array();
	foreach ( $roles as $row ) {
		if ( ! empty( pxuc_stored_array( $row['meta_value'] )['administrator'] ) ) {
			$is_admin[ (int) $row['user_id'] ] = true;
		}
	}

	$admins = array();
	$others = array();
	foreach ( $users as $row ) {
		$id = (int) $row['ID'];
		if ( isset( $is_admin[ $id ] ) ) {
			$admins[] = $id;
		} else {
			$others[] = $id;
		}
	}

	return array(
		'ids'    => array_merge( $admins, $others ),
		'admins' => $admins,
	);
}

/**
 * Reads the details of some accounts from the database.
 *
 * @param int[] $ids Account IDs, in the order wanted.
 * @return array[]|null One array per account, or null if the tables couldn't be read.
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
		"SELECT user_id, meta_key, meta_value FROM %i WHERE meta_key IN ( %s, 'session_tokens', '_application_passwords' ) AND user_id IN ( $marks )",
		array_merge( array( $tables['usermeta'], $tables['capabilities'] ), $ids )
	);
	$posts = pxuc_select(
		"SELECT post_author, COUNT(*) AS total FROM %i WHERE post_type = 'post' AND post_status IN ( 'publish', 'private' ) AND post_author IN ( $marks ) GROUP BY post_author",
		array_merge( array( $tables['posts'] ), $ids )
	);
	if ( null === $users || null === $meta || null === $posts ) {
		return null;
	}

	$accounts = array_fill_keys( $ids, null );
	foreach ( $users as $row ) {
		$accounts[ (int) $row['ID'] ] = array(
			'id'            => (int) $row['ID'],
			'username'      => (string) $row['user_login'],
			'display_name'  => (string) $row['display_name'],
			'email'         => (string) $row['user_email'],
			'registered'    => (string) $row['user_registered'],
			'roles'         => array(),
			'logged_in'     => false,
			'app_passwords' => 0,
			'posts'         => 0,
		);
	}
	$accounts = array_filter( $accounts );

	foreach ( $meta as $row ) {
		$id = (int) $row['user_id'];
		if ( ! isset( $accounts[ $id ] ) ) {
			continue;
		}
		$value = pxuc_stored_array( $row['meta_value'] );

		if ( 'session_tokens' === $row['meta_key'] ) {
			$accounts[ $id ]['logged_in'] = $accounts[ $id ]['logged_in'] || pxuc_has_live_session( $value );
		} elseif ( '_application_passwords' === $row['meta_key'] ) {
			$accounts[ $id ]['app_passwords'] += count( $value );
		} else {
			$accounts[ $id ]['roles'] = array_merge( $accounts[ $id ]['roles'], array_map( 'strval', array_keys( array_filter( $value ) ) ) );
		}
	}

	foreach ( $posts as $row ) {
		if ( isset( $accounts[ (int) $row['post_author'] ] ) ) {
			$accounts[ (int) $row['post_author'] ]['posts'] = (int) $row['total'];
		}
	}

	return array_values( $accounts );
}

/**
 * Whether any stored login session hasn't expired yet.
 *
 * @param array $sessions Value of the session_tokens user meta.
 * @return bool
 */
function pxuc_has_live_session( array $sessions ) {
	foreach ( $sessions as $session ) {
		$expires = is_array( $session ) ? ( $session['expiration'] ?? 0 ) : $session;
		if ( is_numeric( $expires ) && $expires > time() ) {
			return true;
		}
	}
	return false;
}

/**
 * Lists the accounts the Users screen would show, with every filter active.
 *
 * Hiding code often only runs on the Users screen itself. This page shares its
 * address (users.php), and while the list is being read WordPress is told the
 * current screen is the Users screen too. That's put back straight afterwards.
 *
 * @return array{ids:int[],admin_count:int} Account IDs, and WordPress's own count of administrators.
 */
function pxuc_users_screen_accounts() {
	$previous_screen = $GLOBALS['current_screen'] ?? null;

	try {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary, and restored below: see the note above this function.
		$GLOBALS['current_screen'] = WP_Screen::get( 'users' );

		// The same arguments, and the same filter, as WP_Users_List_Table::prepare_items().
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

		$ids    = array_map( 'intval', get_users( $args ) );
		$counts = count_users();
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Putting the original values back.
		$GLOBALS['current_screen'] = $previous_screen;
	}

	return array(
		'ids'         => $ids,
		'admin_count' => (int) ( $counts['avail_roles']['administrator'] ?? 0 ),
	);
}

/**
 * Lists what's in the must-use plugins folder. Names, sizes and dates only.
 *
 * @return array[]|null Files and folders, or null if the folder exists but can't be read.
 */
function pxuc_must_use_files() {
	if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
		return array();
	}
	if ( ! is_readable( WPMU_PLUGIN_DIR ) ) {
		return null;
	}

	$files = array();
	foreach ( (array) scandir( WPMU_PLUGIN_DIR ) as $name ) {
		if ( ! is_string( $name ) || '.' === $name || '..' === $name ) {
			continue;
		}
		$path   = WPMU_PLUGIN_DIR . '/' . $name;
		$folder = is_dir( $path );
		// A broken link has no size or date.
		$exists  = file_exists( $path );
		$files[] = array(
			'name'     => $name,
			'folder'   => $folder,
			'size'     => $exists && ! $folder ? (int) filesize( $path ) : null,
			'modified' => $exists ? (int) filemtime( $path ) : null,
		);
	}
	return $files;
}
