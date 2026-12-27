/**
 * Heralda frontend behavior: dismiss (localStorage TTL, or sessionStorage
 * for "0 days") + visibility gates + sticky spacing + stacking multiple
 * simultaneous bars. Free's own bar-selection query only
 * ever returns one bar (see bar-query.php), but Heralda Pro's priority queue
 * (see heralda-pro/includes/priority-queue.php) can hand back several, all
 * rendered here via the same wp_footer hook - so this file can't assume a
 * single `.hld-bar--top` / `.hld-bar--bottom` exists on the page.
 * Vanilla JS, no jQuery dependency.
 */
( function () {
	'use strict';

	function dismissKey( id ) {
		return 'hrld_dismissed_' + id;
	}

	function isDismissed( id ) {
		try {
			if ( window.sessionStorage.getItem( dismissKey( id ) ) ) {
				return true;
			}
			var raw = window.localStorage.getItem( dismissKey( id ) );
			if ( ! raw ) {
				return false;
			}
			var data = JSON.parse( raw );
			return !! ( data && data.expires && Date.now() < data.expires );
		} catch ( e ) {
			return false;
		}
	}

	/**
	 * 0 days means "until the browser is closed": sessionStorage clears
	 * itself then, whereas a localStorage entry expiring right now would
	 * bring the bar back on the very next page load.
	 */
	function dismiss( id, days ) {
		try {
			if ( days > 0 ) {
				window.localStorage.setItem( dismissKey( id ), JSON.stringify( { expires: Date.now() + days * 86400000 } ) );
			} else {
				window.sessionStorage.setItem( dismissKey( id ), '1' );
			}
		} catch ( e ) {
			// Storage unavailable (private mode etc.) - bar simply won't stay dismissed.
		}
	}

	var dataById = {};
	( ( window.heraldaData && window.heraldaData.bars ) || [] ).forEach( function ( bar ) {
		dataById[ bar.id ] = bar;
	} );

	function barId( el ) {
		return parseInt( el.getAttribute( 'data-hld-bar-id' ), 10 );
	}

	/**
	 * Visibility gates: extra client-side show/hide rules (Heralda Pro's
	 * frequency cap and UTM/referrer targeting) that can't be decided in PHP
	 * because a page cache would freeze the answer into the HTML. Each gate
	 * is `function ( id, info, el ) { return false to hide; }`, where `info`
	 * is this bar's entry in heraldaData.bars (extendable server-side via the
	 * hrld_frontend_bar_data filter). Register with
	 * `( window.hldBarGates = window.hldBarGates || [] ).push( fn )` from a
	 * script loaded before this one; a gate pushed later still applies, it
	 * just can't prevent the bar from flashing first.
	 */
	var gates = window.hldBarGates || [];

	function passesGates( el, list ) {
		var id = barId( el );
		var info = dataById[ id ] || {};
		for ( var i = 0; i < list.length; i++ ) {
			try {
				if ( false === list[ i ]( id, info, el ) ) {
					return false;
				}
			} catch ( e ) {
				// A broken gate never hides a bar.
			}
		}
		return true;
	}

	function isSuppressed( el ) {
		return isDismissed( barId( el ) ) || ! passesGates( el, gates );
	}

	/**
	 * Stacks every visible bar sharing an edge (top or bottom) instead of
	 * letting each one independently claim `top:0`/`bottom:0` and overlap -
	 * DOM order already matches priority order (render.php's foreach over the
	 * already-sorted queue), so a plain running total is enough. Each bar's
	 * own CSS-defined inset (plain 0, or the "floating" style's 1em) is read
	 * via getComputedStyle *before* any inline override is applied, so
	 * stacking adapts to whatever base inset a bar's style already has
	 * instead of this file having to know those values itself. Only sticky
	 * bars reserve body padding (matching the previous single-bar behavior);
	 * non-sticky ("static") bars still stack visually but don't push
	 * page content down while they're temporarily showing.
	 */
	function stackBars() {
		[ 'top', 'bottom' ].forEach( function ( position ) {
			var bars = Array.prototype.filter.call(
				document.querySelectorAll( '.hld-bar--' + position ),
				function ( el ) {
					return el.style.display !== 'none';
				}
			);

			var runningOffset = 0;
			var stickyOffset  = 0;

			bars.forEach( function ( el ) {
				el.style[ position ] = '';
				var base = parseFloat( window.getComputedStyle( el )[ position ] ) || 0;
				el.style[ position ] = ( base + runningOffset ) + 'px';
				// The next bar's offset has to clear THIS bar's own inset
				// too, not just its height - otherwise a "floating" bar's
				// base inset (CSS top:1em) is applied to its own position
				// but never added to the running total, so the next bar
				// starts that many pixels too early and overlaps this
				// bar's bottom edge by exactly its inset amount.
				runningOffset += base + el.getBoundingClientRect().height;
				if ( el.classList.contains( 'hld-bar--sticky' ) ) {
					stickyOffset = runningOffset;
				}
			} );

			document.documentElement.style.setProperty(
				'--hld-bar-offset-' + position,
				stickyOffset + 'px'
			);
		} );
	}

	function debounce( fn, wait ) {
		var t;
		return function () {
			var args = arguments;
			clearTimeout( t );
			t = setTimeout( function () {
				fn.apply( null, args );
			}, wait );
		};
	}

	var reduceMotion = !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );

	/**
	 * Dynamic tags (includes/dynamic-tags.php). PHP rendered each tag's value
	 * when the page was built; on a cached page that can be days ago, so the
	 * current value is picked here from the days PHP wrote out in advance.
	 *
	 * @return {?string} null when unknown: the rendered value then stays.
	 */
	function tagValue( tag, id ) {
		var tags = ( window.heraldaData && window.heraldaData.tags ) || {};
		var now = Date.now();

		if ( 'site_name' === tag ) {
			return 'string' === typeof tags.siteName ? tags.siteName : null;
		}

		if ( 'days_left' === tag ) {
			var left = ( dataById[ id ] || {} ).daysLeft;
			if ( ! left ) {
				return null;
			}
			var label = left.labels[ 'd' + Math.max( 0, Math.ceil( ( left.end - now ) / 86400000 ) ) ];
			return undefined === label ? null : label;
		}

		var column = { date: 1, weekday: 2, year: 3 }[ tag ];
		var days = tags.days || [];
		if ( ! column || ! days.length || now >= days[ days.length - 1 ][ 0 ] + 86400000 ) {
			return null;
		}
		var today = days[ 0 ];
		for ( var i = 1; i < days.length && days[ i ][ 0 ] <= now; i++ ) {
			today = days[ i ];
		}
		return today[ column ];
	}

	function refreshTags( root, id ) {
		root.querySelectorAll( '[data-hld-tag]' ).forEach( function ( el ) {
			var value = tagValue( el.getAttribute( 'data-hld-tag' ), id );
			// Written only when it differs: the bar is a live region.
			if ( null !== value && el.textContent !== value ) {
				el.textContent = value;
			}
		} );
	}

	/**
	 * Replaces tags in a plain text that a script is about to show.
	 */
	function expandTags( text, id ) {
		return String( text ).replace( /\{(weekday|date|year|days_left|site_name)\}/g, function ( match, tag ) {
			var value = tagValue( tag, id );
			return null === value ? '' : value;
		} );
	}

	function refreshAllTags() {
		document.querySelectorAll( '.hld-bar[data-hld-bar-id]' ).forEach( function ( el ) {
			refreshTags( el, barId( el ) );
		} );
	}

	/**
	 * Types a message out character by character across all its text nodes,
	 * so inline markup (bold, links) survives. Returns a handle whose
	 * finish() shows the whole message at once.
	 */
	function typewriter( item, budgetMs ) {
		var walker = document.createTreeWalker( item, window.NodeFilter.SHOW_TEXT, null );
		var nodes = [];
		var full = [];
		var total = 0;
		var node;
		while ( ( node = walker.nextNode() ) ) {
			nodes.push( node );
			full.push( node.nodeValue );
			total += node.nodeValue.length;
			node.nodeValue = '';
		}

		var delay = Math.max( 12, Math.min( 45, Math.floor( budgetMs / Math.max( 1, total ) ) ) );
		var nodeIndex = 0;
		var charIndex = 0;
		var timer = null;
		item.classList.add( 'is-typing' );

		function finish() {
			window.clearTimeout( timer );
			nodes.forEach( function ( n, i ) {
				n.nodeValue = full[ i ];
			} );
			item.classList.remove( 'is-typing' );
		}

		function step() {
			while ( nodeIndex < nodes.length && charIndex >= full[ nodeIndex ].length ) {
				nodeIndex++;
				charIndex = 0;
			}
			if ( nodeIndex >= nodes.length ) {
				finish();
				return;
			}
			charIndex++;
			nodes[ nodeIndex ].nodeValue = full[ nodeIndex ].slice( 0, charIndex );
			timer = window.setTimeout( step, delay );
		}

		step();
		return { finish: finish };
	}

	/**
	 * Rotating messages (includes/messages.php). Pauses on hover, on focus
	 * inside the bar and with the visible toggle; with the toggle paused the
	 * rotator becomes a polite live region, so stepping is announced only
	 * when the visitor asked for it. Reduced motion: message 1 stays, no
	 * rotation and no toggle. Fires `hld:messagechange` on the bar for each
	 * message shown, including the first.
	 */
	function setupRotator( barEl ) {
		var rotator = barEl.querySelector( '[data-hld-rotator]' );
		if ( ! rotator ) {
			return;
		}
		var items = Array.prototype.filter.call( rotator.children, function ( child ) {
			return child.classList.contains( 'hld-bar__text' );
		} );
		if ( items.length < 2 ) {
			return;
		}

		var id = barId( barEl );
		var effect = rotator.getAttribute( 'data-hld-effect' ) || 'fade';
		var interval = Math.max( 2000, parseInt( rotator.getAttribute( 'data-hld-interval' ), 10 ) || 5000 );
		var toggle = barEl.querySelector( '.hld-rotator__toggle' );
		var index = 0;
		var timer = null;
		var typing = null;
		var userPaused = false;
		var hoverPaused = false;
		var focusPaused = false;

		function announce() {
			barEl.dispatchEvent( new window.CustomEvent( 'hld:messagechange', { bubbles: true, detail: { id: id, index: index, item: items[ index ] } } ) );
		}

		function show( next ) {
			if ( typing ) {
				typing.finish();
				typing = null;
			}
			items[ index ].setAttribute( 'aria-hidden', 'true' );
			index = next;
			var item = items[ index ];
			if ( 'typewriter' === effect ) {
				typing = typewriter( item, interval * 0.6 );
			}
			item.removeAttribute( 'aria-hidden' );
			rotator.setAttribute( 'data-hld-active', String( index ) );
			announce();
		}

		function running() {
			return ! userPaused && ! hoverPaused && ! focusPaused && 'none' !== barEl.style.display;
		}

		function schedule() {
			window.clearTimeout( timer );
			if ( running() ) {
				timer = window.setTimeout( tick, interval );
			}
		}

		function tick() {
			timer = null;
			if ( ! running() ) {
				return;
			}
			if ( ! document.hidden ) {
				show( ( index + 1 ) % items.length );
			}
			schedule();
		}

		function hold() {
			window.clearTimeout( timer );
			if ( typing ) {
				typing.finish();
				typing = null;
			}
		}

		items.forEach( function ( item, i ) {
			if ( i > 0 ) {
				item.setAttribute( 'aria-hidden', 'true' );
			}
		} );
		rotator.setAttribute( 'data-hld-active', '0' );

		if ( reduceMotion ) {
			announce();
			return;
		}

		if ( toggle ) {
			toggle.hidden = false;
			toggle.addEventListener( 'click', function () {
				userPaused = ! userPaused;
				toggle.setAttribute( 'aria-pressed', userPaused ? 'true' : 'false' );
				toggle.setAttribute( 'aria-label', toggle.getAttribute( userPaused ? 'data-hld-label-play' : 'data-hld-label-pause' ) );
				rotator.setAttribute( 'aria-live', userPaused ? 'polite' : 'off' );
				if ( userPaused ) {
					hold();
				} else {
					schedule();
				}
			} );
		}

		barEl.addEventListener( 'mouseenter', function () {
			hoverPaused = true;
			hold();
		} );
		barEl.addEventListener( 'mouseleave', function () {
			hoverPaused = false;
			schedule();
		} );
		barEl.addEventListener( 'focusin', function () {
			focusPaused = true;
			hold();
		} );
		barEl.addEventListener( 'focusout', function ( event ) {
			if ( ! barEl.contains( event.relatedTarget ) ) {
				focusPaused = false;
				schedule();
			}
		} );

		announce();
		schedule();
	}

	/**
	 * "Hide automatically after N seconds" (includes/countdown.php). Counts
	 * only while nothing holds the bar: the clock stops while the pointer or
	 * keyboard focus is on it, and while the tab is in the background.
	 */
	function setupAutoHide( el, id, ms ) {
		var left = ms;
		var startedAt = 0;
		var timer = null;
		var holds = { hover: false, focus: false };

		function held() {
			return holds.hover || holds.focus || document.hidden;
		}

		function stop() {
			if ( timer ) {
				window.clearTimeout( timer );
				timer = null;
				left -= Date.now() - startedAt;
			}
		}

		function hide() {
			timer = null;
			if ( 'none' === el.style.display ) {
				return;
			}
			el.classList.add( 'hld-bar--hiding' );
			window.setTimeout( function () {
				el.style.display = 'none';
				stackBars();
				el.dispatchEvent( new window.CustomEvent( 'hld:barhidden', { bubbles: true, detail: { id: id, reason: 'autohide' } } ) );
			}, 200 );
		}

		function start() {
			if ( timer || held() ) {
				return;
			}
			startedAt = Date.now();
			timer = window.setTimeout( hide, Math.max( 0, left ) );
		}

		el.addEventListener( 'mouseenter', function () {
			holds.hover = true;
			stop();
		} );
		el.addEventListener( 'mouseleave', function () {
			holds.hover = false;
			start();
		} );
		el.addEventListener( 'focusin', function () {
			holds.focus = true;
			stop();
		} );
		el.addEventListener( 'focusout', function ( event ) {
			if ( ! el.contains( event.relatedTarget ) ) {
				holds.focus = false;
				start();
			}
		} );
		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) {
				stop();
			} else {
				start();
			}
		} );

		start();
	}

	/**
	 * Runs immediately, not on DOMContentLoaded: this file is printed in the
	 * footer after every bar's markup (render.php hooks wp_footer at the
	 * default priority, footer scripts print later), so hiding suppressed
	 * bars here means a dismissed or gated bar is never painted at all.
	 */
	function hideSuppressedBars() {
		document.querySelectorAll( '.hld-bar[data-hld-bar-id]' ).forEach( function ( el ) {
			if ( isSuppressed( el ) ) {
				el.style.display = 'none';
			}
		} );
	}

	/**
	 * Wires up one bar the visitor gets to see: the hld:barshown event,
	 * rotation, auto-hide and the dismiss button. Runs once per bar.
	 */
	function setupBar( el ) {
		if ( el.hldReady ) {
			return;
		}
		el.hldReady = true;

		var id = barId( el );
		var info = dataById[ id ] || {};

		// Fired once per bar a visitor actually gets to see - after
		// dismiss and gates have had their say - so anything counting
		// impressions (Pro's frequency cap) counts real ones only.
		el.dispatchEvent( new window.CustomEvent( 'hld:barshown', { bubbles: true, detail: { id: id, info: info } } ) );

		setupRotator( el );

		if ( info.autoHide > 0 ) {
			setupAutoHide( el, id, info.autoHide * 1000 );
		}

		var dismissBtn = el.querySelector( '.hld-bar__dismiss' );
		if ( dismissBtn ) {
			dismissBtn.addEventListener( 'click', function () {
				dismiss( id, info.dismissDays || 0 );
				el.classList.add( 'hld-bar--hiding' );
				window.setTimeout( function () {
					el.style.display = 'none';
					stackBars();
				}, 200 );
			} );
		}
	}

	/**
	 * Shows a bar that was rendered hidden (inline display:none), for
	 * example the next bar of a campaign once the current one's countdown
	 * ends. Dismissal and gates still apply. Returns whether it is shown.
	 *
	 * @param {number} id Bar ID.
	 * @return {boolean}
	 */
	function revealBar( id ) {
		var el = document.querySelector( '.hld-bar[data-hld-bar-id="' + parseInt( id, 10 ) + '"]' );
		if ( ! el || isSuppressed( el ) ) {
			return false;
		}
		el.classList.remove( 'hld-bar--hiding' );
		el.style.display = '';
		if ( domReady ) {
			setupBar( el );
			stackBars();
		}
		return true;
	}

	var domReady = false;

	function init() {
		domReady = true;
		var bars = document.querySelectorAll( '.hld-bar[data-hld-bar-id]' );

		bars.forEach( function ( el ) {
			if ( 'none' === el.style.display || isSuppressed( el ) ) {
				el.style.display = 'none';
				return;
			}
			setupBar( el );
		} );

		stackBars();

		window.addEventListener( 'resize', debounce( stackBars, 100 ) );

		// From here on, a newly pushed gate is applied on the spot.
		gates.push = function ( fn ) {
			Array.prototype.push.call( gates, fn );
			var changed = false;
			document.querySelectorAll( '.hld-bar[data-hld-bar-id]' ).forEach( function ( el ) {
				if ( 'none' !== el.style.display && ! passesGates( el, [ fn ] ) ) {
					el.style.display = 'none';
					changed = true;
				}
			} );
			if ( changed ) {
				stackBars();
			}
			return gates.length;
		};
	}

	// Exposed so countdown.js (and Pro's woo-live-cart.js) can trigger a
	// re-stack after they asynchronously fill in content that changes a
	// bar's height - the countdown span and the free-shipping message are
	// both still empty at the point stackBars() first runs here, so
	// anything that fills them in afterwards has to ask for a re-stack
	// itself or every following bar keeps the stale, too-small offset.
	window.hldStackBars = stackBars;
	window.hldBarGates = gates;
	window.hldRevealBar = revealBar;
	window.hldExpandTags = expandTags;

	hideSuppressedBars();
	refreshAllTags();

	// A tab left open overnight catches up when the visitor returns to it.
	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden ) {
			refreshAllTags();
		}
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
