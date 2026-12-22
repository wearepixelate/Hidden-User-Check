<?php
/**
 * TEST ONLY. Never put this on a real website.
 *
 * Copy into wp-content/mu-plugins/ on a throwaway WordPress, on its own. It hides
 * "hidden_admin" only while the real Users screen is loading, so the list
 * WordPress would give that screen looks normal everywhere else. Hidden User Check has
 * to open the real screen to notice.
 */

add_action(
	'load-users.php',
	function () {
		add_action(
			'pre_user_query',
			function ( $query ) {
				$query->query_where .= " AND user_login != 'hidden_admin'";
			}
		);
	}
);
