/**
 * Opens the real Users screen in a hidden frame and checks which accounts can
 * actually be seen there. It only looks: it loads the same pages the owner would
 * see by choosing Users in the menu, and nothing is saved or sent elsewhere.
 */
( function () {
	'use strict';

	const data = window.pxucData;
	const box = document.getElementById( 'pxuc-summary' );
	if ( ! data || ! box ) {
		return;
	}

	const { __, _n, sprintf } = wp.i18n;
	const MAX_PAGES = 50;
	const TIMEOUT = 20000;
	const headline = box.querySelector( '.pxuc-headline' );
	const detail = box.querySelector( '.pxuc-detail' );
	const names = box.querySelector( '.pxuc-names' );
	const notes = box.querySelector( '.pxuc-notes' );
	const status = box.querySelector( '.pxuc-status' );

	/**
	 * Loads one page in the frame.
	 *
	 * @param {HTMLIFrameElement} frame The hidden frame.
	 * @param {string}            url   Page to load.
	 * @return {Promise<Document>} The loaded page.
	 */
	function load( frame, url ) {
		return new Promise( ( resolve, reject ) => {
			const timer = setTimeout( () => reject( new Error( 'timeout' ) ), TIMEOUT );
			frame.onload = () => {
				// A moment for the page's own scripts, which could hide rows too.
				setTimeout( () => {
					clearTimeout( timer );
					const page = frame.contentDocument;
					if ( page && page.getElementById( 'the-list' ) ) {
						resolve( page );
					} else {
						reject( new Error( 'not the Users screen' ) );
					}
				}, 400 );
			};
			frame.src = url;
		} );
	}

	/**
	 * Whether somebody looking at the page could see this row.
	 *
	 * @param {Element} row Table row.
	 * @return {boolean} True if it's visible.
	 */
	function isVisible( row ) {
		const view = row.ownerDocument.defaultView;
		const area = row.getBoundingClientRect();
		if ( area.width < 2 || area.height < 2 || area.right < 0 || area.bottom + view.scrollY < 0 ) {
			return false;
		}
		if ( 'visible' !== view.getComputedStyle( row ).visibility ) {
			return false;
		}
		for ( let element = row; element; element = element.parentElement ) {
			if ( Number( view.getComputedStyle( element ).opacity ) < 0.1 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reads the number the screen shows next to "Administrator".
	 *
	 * @param {Document} page The Users screen.
	 * @return {number|null} Null if it isn't shown, as on very big websites.
	 */
	function shownCount( page ) {
		const count = page.querySelector( '.subsubsub .administrator .count' );
		const digits = count ? count.textContent.replace( /[^0-9]/g, '' ) : '';
		return digits ? Number( digits ) : null;
	}

	/**
	 * Reads every page of one view of the Users screen.
	 *
	 * @param {HTMLIFrameElement} frame The hidden frame.
	 * @param {string}            role  Role to show, or empty for everyone.
	 * @return {Promise<{seen: Set<number>, count: number|null}>} IDs that can be seen, and the administrator count shown.
	 */
	async function readView( frame, role ) {
		const seen = new Set();
		let count = null;
		for ( let number = 1; number <= MAX_PAGES; number++ ) {
			const url = new URL( data.usersUrl, window.location.href );
			if ( role ) {
				url.searchParams.set( 'role', role );
			}
			if ( number > 1 ) {
				url.searchParams.set( 'paged', number );
			}
			const page = await load( frame, url.href );
			count = count ?? shownCount( page );
			page.querySelectorAll( '#the-list > tr[id^="user-"]' ).forEach( ( row ) => {
				if ( isVisible( row ) ) {
					seen.add( Number( row.id.slice( 5 ) ) );
				}
			} );
			if ( ! page.querySelector( '.tablenav-pages a.next-page' ) ) {
				return { seen, count };
			}
		}
		throw new Error( 'too many pages' );
	}

	/**
	 * Shows the accounts that are hidden.
	 *
	 * @param {Set<number>} hidden IDs from this check and the server's.
	 */
	function showHidden( hidden ) {
		const admins = data.admins.filter( ( id ) => ! hidden.has( id ) ).length;
		const known = new Set( data.missing );
		const found = [ ...hidden ].filter( ( id ) => ! known.has( id ) );

		box.className = 'pxuc-summary pxuc-summary-bad';
		headline.textContent = sprintf(
			/* translators: 1: number of administrators on the Users screen, 2: number of administrators in the database. */
			_n( 'Users screen: %1$s administrator. Database: %2$s.', 'Users screen: %1$s administrators. Database: %2$s.', admins, 'we-are-pixelate-hidden-user-check' ),
			admins,
			data.admins.length
		);
		detail.textContent = sprintf(
			/* translators: %s: number of accounts. */
			_n( '%s account is in the database but not on your Users screen:', '%s accounts are in the database but not on your Users screen:', hidden.size, 'we-are-pixelate-hidden-user-check' ),
			hidden.size
		);

		// The server has already listed and marked the ones it found.
		found.forEach( ( id ) => {
			const item = document.createElement( 'li' );
			/* translators: 1: username, 2: account ID number. */
			item.textContent = sprintf( __( '%1$s (ID %2$s)', 'we-are-pixelate-hidden-user-check' ), data.names[ id ], id );
			names.append( item );

			const row = document.getElementById( 'pxuc-account-' + id );
			if ( row ) {
				row.className = 'pxuc-missing';
				row.querySelector( '.pxuc-on-screen' ).textContent = __( 'No', 'we-are-pixelate-hidden-user-check' );
			}
		} );

		// This link only covers what the server found, so it would be incomplete.
		const link = document.querySelector( '.pxuc-view-missing' );
		if ( link && found.length ) {
			link.remove();
		}
	}

	async function run() {
		const frame = document.createElement( 'iframe' );
		frame.className = 'pxuc-frame';
		frame.tabIndex = -1;
		frame.setAttribute( 'aria-hidden', 'true' );
		document.body.append( frame );

		if ( ! data.missing.length ) {
			headline.textContent = __( 'Checking your Users screen…', 'we-are-pixelate-hidden-user-check' );
		}
		status.textContent = __( 'Opening your Users screen in the background to see which accounts it really shows. This can take a few seconds.', 'we-are-pixelate-hidden-user-check' );

		const hidden = new Set( data.missing );
		let differs = data.differs;
		let finished = true;
		try {
			const admins = await readView( frame, 'administrator' );
			data.admins.forEach( ( id ) => admins.seen.has( id ) || hidden.add( id ) );

			if ( null !== admins.count && admins.count !== data.admins.length ) {
				differs = true;
				const note = document.createElement( 'p' );
				note.textContent = sprintf(
					/* translators: 1: number shown on the Users screen, 2: number of administrators in the database. */
					__( 'The number next to “Administrator” on your Users screen is %1$s, but the database has %2$s.', 'we-are-pixelate-hidden-user-check' ),
					admins.count,
					data.admins.length
				);
				notes.prepend( note );
			}

			if ( data.checkAll ) {
				const all = await readView( frame, '' );
				Object.keys( data.names ).map( Number ).forEach( ( id ) => all.seen.has( id ) || hidden.add( id ) );
			}
		} catch ( error ) {
			finished = false;
		}
		frame.remove();

		if ( hidden.size ) {
			showHidden( hidden );
		} else if ( differs ) {
			box.className = 'pxuc-summary pxuc-summary-differs';
			headline.textContent = __( 'The number of administrators doesn’t match.', 'we-are-pixelate-hidden-user-check' );
		} else if ( data.incomplete || ! finished ) {
			box.className = 'pxuc-summary pxuc-summary-incomplete';
			headline.textContent = __( 'No hidden accounts found so far, but the check isn’t complete.', 'we-are-pixelate-hidden-user-check' );
		} else {
			box.className = 'pxuc-summary pxuc-summary-' + ( data.powerful ? 'warn' : 'clear' );
			headline.textContent = __( 'No hidden accounts found. Do you recognise all of these administrators?', 'we-are-pixelate-hidden-user-check' );
		}
		const found = hidden.size > 0 || differs;
		document.querySelector( '.pxuc-if-hidden' ).hidden = ! found;
		document.querySelector( '.pxuc-if-clear' ).hidden = found;

		if ( ! finished ) {
			status.textContent = __( 'Your Users screen couldn’t be fully checked in the background, so this result is less certain. Open the Users screen yourself and make sure every administrator listed here is on it.', 'we-are-pixelate-hidden-user-check' );
		} else if ( data.checkAll ) {
			status.textContent = __( 'Every account was checked against your real Users screen.', 'we-are-pixelate-hidden-user-check' );
		} else {
			status.textContent = __( 'Every administrator was checked against your real Users screen. Because there are so many accounts, the others were only checked against the list WordPress gives that screen.', 'we-are-pixelate-hidden-user-check' );
		}
	}

	run();
} )();
