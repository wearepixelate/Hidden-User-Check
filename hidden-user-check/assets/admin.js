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
	const status = box.querySelector( '.pxuc-status' );
	const firstHeadline = headline.textContent;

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
	 * Reads every page of one view of the Users screen.
	 *
	 * @param {HTMLIFrameElement} frame The hidden frame.
	 * @param {string}            role  Role to show, or empty for everyone.
	 * @return {Promise<Set<number>>} IDs of the accounts that can be seen.
	 */
	async function readView( frame, role ) {
		const seen = new Set();
		for ( let number = 1; number <= MAX_PAGES; number++ ) {
			const url = new URL( data.usersUrl, window.location.href );
			if ( role ) {
				url.searchParams.set( 'role', role );
			}
			if ( number > 1 ) {
				url.searchParams.set( 'paged', number );
			}
			const page = await load( frame, url.href );
			page.querySelectorAll( '#the-list > tr[id^="user-"]' ).forEach( ( row ) => {
				if ( isVisible( row ) ) {
					seen.add( Number( row.id.slice( 5 ) ) );
				}
			} );
			if ( ! page.querySelector( '.tablenav-pages a.next-page' ) ) {
				return seen;
			}
		}
		throw new Error( 'too many pages' );
	}

	/**
	 * Shows the accounts that are hidden.
	 *
	 * @param {number[]} hidden IDs from this check and the server's.
	 */
	function showHidden( hidden ) {
		const admins = data.admins.filter( ( id ) => ! hidden.includes( id ) ).length;

		box.className = 'pxuc-summary pxuc-summary-bad';
		headline.textContent = sprintf(
			/* translators: 1: number of administrators on the Users screen, 2: number of administrators in the database. */
			_n( 'Users screen: %1$s administrator. Database: %2$s.', 'Users screen: %1$s administrators. Database: %2$s.', admins, 'hidden-user-check' ),
			admins,
			data.admins.length
		);
		detail.textContent = sprintf(
			/* translators: %s: number of accounts. */
			_n( '%s account is in the database but not on your Users screen:', '%s accounts are in the database but not on your Users screen:', hidden.length, 'hidden-user-check' ),
			hidden.length
		);

		hidden.forEach( ( id ) => {
			if ( ! data.missing.includes( id ) ) {
				const item = document.createElement( 'li' );
				/* translators: 1: username, 2: account ID number. */
				item.textContent = sprintf( __( '%1$s (ID %2$s)', 'hidden-user-check' ), data.names[ id ], id );
				names.append( item );
			}
			const row = document.getElementById( 'pxuc-account-' + id );
			if ( row ) {
				row.className = 'pxuc-missing';
				row.querySelector( '.pxuc-on-screen' ).textContent = __( 'No', 'hidden-user-check' );
			}
		} );

		// This link only covers what the server found, so it would be incomplete.
		const link = document.querySelector( '.pxuc-view-missing' );
		if ( link && hidden.length !== data.missing.length ) {
			link.remove();
		}
		const alert = document.querySelector( '.pxuc-if-hidden' );
		if ( alert ) {
			alert.hidden = false;
		}
	}

	async function run() {
		const frame = document.createElement( 'iframe' );
		frame.className = 'pxuc-frame';
		frame.tabIndex = -1;
		frame.setAttribute( 'aria-hidden', 'true' );
		document.body.append( frame );

		if ( ! data.missing.length ) {
			headline.textContent = __( 'Checking your Users screen…', 'hidden-user-check' );
		}
		status.textContent = __( 'Opening your Users screen in the background to see which accounts it really shows. This can take a few seconds.', 'hidden-user-check' );

		const hidden = new Set( data.missing );
		let finished = true;
		try {
			const inAdmins = await readView( frame, 'administrator' );
			data.admins.forEach( ( id ) => inAdmins.has( id ) || hidden.add( id ) );

			if ( data.checkAll ) {
				const inAll = await readView( frame, '' );
				Object.keys( data.names ).map( Number ).forEach( ( id ) => inAll.has( id ) || hidden.add( id ) );
			}
		} catch ( error ) {
			finished = false;
		}
		frame.remove();

		if ( hidden.size ) {
			showHidden( [ ...hidden ] );
		} else if ( finished && ! box.classList.contains( 'pxuc-summary-bad' ) ) {
			headline.textContent = __( 'No hidden accounts found. Do you recognise all of these administrators?', 'hidden-user-check' );
		} else {
			headline.textContent = firstHeadline;
		}

		if ( ! finished ) {
			status.textContent = __( 'Your Users screen couldn’t be fully checked in the background, so this result is less certain. Open the Users screen yourself and make sure every administrator listed here is on it.', 'hidden-user-check' );
		} else if ( data.checkAll ) {
			status.textContent = __( 'Every account was checked against your real Users screen.', 'hidden-user-check' );
		} else {
			status.textContent = __( 'Every administrator was checked against your real Users screen. Because there are so many accounts, the others were only checked against the list WordPress gives that screen.', 'hidden-user-check' );
		}
	}

	run();
} )();
