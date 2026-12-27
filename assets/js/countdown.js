/**
 * Heralda promo countdown. Vanilla JS, loaded before frontend.js.
 *
 * Each promo bar's heraldaData entry carries `countdown` (see
 * includes/countdown.php):
 *   mode       'end_date' | 'daily'
 *   end        ms, the schedule's End date (end_date mode)
 *   deadlines  [ [ day start ms, deadline ms ], ... ] (daily mode)
 *   onEnd      'expired' | 'text' | 'hide' | 'next'
 *   endText    plain text shown instead of the message ('text')
 *   urgentMs   urgent window before the deadline, 0 = off
 *
 * Events on the bar element: hld:countdownend, hld:countdownurgent and
 * hld:barhidden (detail.reason 'countdown').
 */
( function () {
	'use strict';

	function pad( n ) {
		return n < 10 ? '0' + n : '' + n;
	}

	function strings() {
		return ( window.heraldaData && window.heraldaData.strings ) || {};
	}

	function format( ms ) {
		var totalSeconds = Math.max( 0, Math.floor( ms / 1000 ) );
		var days = Math.floor( totalSeconds / 86400 );
		var hours = Math.floor( ( totalSeconds % 86400 ) / 3600 );
		var minutes = Math.floor( ( totalSeconds % 3600 ) / 60 );
		var seconds = totalSeconds % 60;
		var time = pad( hours ) + ':' + pad( minutes ) + ':' + pad( seconds );

		return days > 0 ? days + ( strings().days || 'd' ) + ' ' + time : time;
	}

	/**
	 * Where a countdown stands at `now`.
	 *
	 * @return {{target: ?number, ended: boolean, resumeAt: ?number}}
	 *   target   deadline being counted to, null when nothing is counting;
	 *   ended    the "when the countdown ends" action applies now;
	 *   resumeAt when an ended daily countdown starts counting again.
	 */
	function stateAt( cd, now ) {
		if ( 'daily' === cd.mode ) {
			var list = cd.deadlines || [];
			for ( var i = 0; i < list.length; i++ ) {
				if ( list[ i ][ 1 ] > now ) {
					if ( 'next' === cd.onEnd || list[ i ][ 0 ] <= now ) {
						return { target: list[ i ][ 1 ], ended: false, resumeAt: null };
					}
					return { target: null, ended: true, resumeAt: list[ i ][ 0 ] };
				}
			}
			// Out of precomputed deadlines (a very old cached page, or no
			// ticked days): behave as ended, with nothing to resume.
			return { target: null, ended: list.length > 0 || 'next' !== cd.onEnd, resumeAt: null };
		}

		if ( ! cd.end ) {
			return { target: null, ended: false, resumeAt: null };
		}
		return cd.end > now
			? { target: cd.end, ended: false, resumeAt: null }
			: { target: null, ended: true, resumeAt: null };
	}

	function endAction( cd ) {
		if ( 'text' === cd.onEnd && ! cd.endText ) {
			return 'expired';
		}
		return cd.onEnd || 'expired';
	}

	/**
	 * A bar whose countdown has already ended and that is set to hide then
	 * never shows up, also on a cached page served after the deadline.
	 * Registered before frontend.js runs, so the bar isn't painted first.
	 */
	var endedOnArrival = {};

	( window.hldBarGates = window.hldBarGates || [] ).push( function ( id, info, el ) {
		var cd = info && info.countdown;
		if ( ! cd || 'hide' !== endAction( cd ) || ! stateAt( cd, Date.now() ).ended ) {
			return true;
		}
		// Remember bars that would have shown but for this gate (not ones
		// rendered hidden on purpose), so init() can still announce that
		// their countdown ended - a Pro campaign moves on to its next bar.
		if ( el && 'none' !== el.style.display ) {
			endedOnArrival[ id ] = el;
		}
		return false;
	} );

	function fire( barEl, name, detail ) {
		barEl.dispatchEvent( new window.CustomEvent( name, { bubbles: true, detail: detail } ) );
	}

	function restack() {
		if ( window.hldStackBars ) {
			window.hldStackBars();
		}
	}

	/**
	 * Message elements the "replace the message" action hides: the rotator
	 * (with its pause button) or the plain main text.
	 */
	function messageParts( barEl ) {
		var inner = barEl.querySelector( '.hld-bar__inner' );
		if ( ! inner ) {
			return [];
		}
		return Array.prototype.filter.call( inner.children, function ( child ) {
			return child.matches( '[data-hld-rotator], .hld-rotator__toggle, .hld-bar__text' ) && ! child.classList.contains( 'hld-bar__endtext' );
		} );
	}

	function setupBar( bar ) {
		var cd = bar.countdown;
		var barEl = document.querySelector( '.hld-bar[data-hld-bar-id="' + bar.id + '"]' );
		if ( ! barEl || 'none' === barEl.style.display ) {
			return false;
		}
		var el = barEl.querySelector( '[data-hld-countdown]' );
		if ( ! el ) {
			return false;
		}

		var action = endAction( cd );
		var lastTarget = null;
		var isEnded = false;
		var isUrgent = false;
		var endTextEl = null;
		var hiddenParts = [];
		var urgentNote = null;
		var timer = null;

		function showEndText() {
			if ( ! endTextEl ) {
				endTextEl = document.createElement( 'div' );
				endTextEl.className = 'hld-bar__text hld-bar__endtext';
				endTextEl.textContent = window.hldExpandTags ? window.hldExpandTags( cd.endText, bar.id ) : cd.endText;
				el.parentNode.insertBefore( endTextEl, el );
			}
			hiddenParts = messageParts( barEl ).filter( function ( part ) {
				return ! part.hidden;
			} );
			hiddenParts.forEach( function ( part ) {
				part.hidden = true;
			} );
			endTextEl.hidden = false;
			el.hidden = true;
		}

		function restoreMessage() {
			hiddenParts.forEach( function ( part ) {
				part.hidden = false;
			} );
			hiddenParts = [];
			if ( endTextEl ) {
				endTextEl.hidden = true;
			}
			el.hidden = false;
		}

		function setUrgent( on ) {
			if ( on === isUrgent ) {
				return;
			}
			isUrgent = on;
			barEl.classList.toggle( 'hld-bar--urgent', on );
			if ( on ) {
				// Outside the timer's aria-live="off", so the bar's own polite
				// live region reads this once.
				if ( ! urgentNote ) {
					urgentNote = document.createElement( 'span' );
					urgentNote.className = 'hld-bar__urgent-note';
					el.parentNode.insertBefore( urgentNote, el.nextSibling );
				}
				urgentNote.textContent = strings().urgent || '';
				fire( barEl, 'hld:countdownurgent', { id: bar.id } );
			} else if ( urgentNote ) {
				urgentNote.textContent = '';
			}
		}

		function enterEnded() {
			isEnded = true;
			setUrgent( false );
			fire( barEl, 'hld:countdownend', { id: bar.id } );

			if ( 'hide' === action ) {
				barEl.classList.add( 'hld-bar--hiding' );
				window.setTimeout( function () {
					barEl.style.display = 'none';
					restack();
					fire( barEl, 'hld:barhidden', { id: bar.id, reason: 'countdown' } );
				}, 200 );
				return false;
			}
			if ( 'text' === action ) {
				showEndText();
			} else {
				el.textContent = strings().expired || '';
			}
			restack();
			return true;
		}

		function leaveEnded() {
			isEnded = false;
			if ( 'text' === action ) {
				restoreMessage();
			}
			restack();
		}

		/**
		 * @return {boolean} Whether to keep ticking.
		 */
		function tick() {
			var now = Date.now();
			var state = stateAt( cd, now );

			if ( state.ended ) {
				if ( ! isEnded && ! enterEnded() ) {
					return false;
				}
				// A daily countdown comes back when the next ticked day starts.
				return !! state.resumeAt;
			}

			if ( isEnded ) {
				leaveEnded();
			}

			if ( null === state.target ) {
				el.textContent = '';
				return false;
			}

			if ( null !== lastTarget && state.target !== lastTarget ) {
				// Rolled over to the next cut-off ('next' action).
				setUrgent( false );
				fire( barEl, 'hld:countdownend', { id: bar.id } );
			}
			lastTarget = state.target;

			var remaining = state.target - now;
			el.textContent = format( remaining );
			setUrgent( cd.urgentMs > 0 && remaining <= cd.urgentMs );
			return true;
		}

		function loop() {
			if ( tick() ) {
				// Aligned to the next whole second so the display never skips one.
				timer = window.setTimeout( loop, 1000 - ( Date.now() % 1000 ) + 5 );
			} else {
				timer = null;
			}
		}

		loop();
		return true;
	}

	var started = {};

	function start( bar ) {
		if ( ! bar || ! bar.countdown || started[ bar.id ] ) {
			return false;
		}
		if ( setupBar( bar ) ) {
			started[ bar.id ] = true;
			return true;
		}
		return false;
	}

	// A bar rendered hidden and shown later (window.hldRevealBar, e.g. the
	// next bar of a Pro campaign) starts its countdown when it appears.
	document.addEventListener( 'hld:barshown', function ( event ) {
		if ( event.detail && event.detail.info && start( event.detail.info ) ) {
			restack();
		}
	} );

	function init() {
		var data = ( window.heraldaData && window.heraldaData.bars ) || [];
		var changed = false;

		data.forEach( function ( bar ) {
			if ( start( bar ) ) {
				changed = true;
			}
		} );

		Object.keys( endedOnArrival ).forEach( function ( id ) {
			fire( endedOnArrival[ id ], 'hld:countdownend', { id: parseInt( id, 10 ) } );
		} );

		// Filling in the timer (or the end text) changes the bar's height,
		// so bars stacked after it need their offsets worked out again.
		if ( changed ) {
			restack();
		}
	}

	if ( document.readyState === 'loading' || ! window.heraldaData ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
