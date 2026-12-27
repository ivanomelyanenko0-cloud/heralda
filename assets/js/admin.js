/**
 * Heralda admin metabox UX: color pickers, contrast check, "all pages" toggle.
 */
( function ( $ ) {
	'use strict';

	// Seam for Heralda Pro to extend the live preview (background gradient,
	// secondary CTA, etc.) without this file knowing Pro exists - the same
	// "Free defines the seam, Pro fills it" pattern as the PHP hooks in
	// extension-api.php, just for the admin-only preview instead of the
	// frontend render. Initialized here (not only in hldRebuildPreview())
	// so Pro's own script can safely push onto it regardless of script load
	// order.
	window.heraldaPreviewFilters = window.heraldaPreviewFilters || [];

	// WCAG 2.x contrast math, shared with Heralda Pro (gradient stops) via
	// window.heraldaContrast. Colors come in as #rgb, #rrggbb or rgb()/rgba()
	// strings (the preset swatches report computed rgb() values).
	var AA_RATIO = 4.5;

	function parseColor( value ) {
		var v = $.trim( String( value || '' ) ).toLowerCase();
		var m = v.match( /^#([0-9a-f]{3}|[0-9a-f]{6})$/ );
		if ( m ) {
			var hex = 3 === m[ 1 ].length ? m[ 1 ].replace( /(.)/g, '$1$1' ) : m[ 1 ];
			return [ parseInt( hex.substr( 0, 2 ), 16 ), parseInt( hex.substr( 2, 2 ), 16 ), parseInt( hex.substr( 4, 2 ), 16 ) ];
		}
		m = v.match( /^rgba?\(\s*(\d{1,3})[\s,]+(\d{1,3})[\s,]+(\d{1,3})(?:[\s,\/]+([\d.]+%?))?\s*\)$/ );
		if ( m ) {
			if ( undefined !== m[ 4 ] && parseFloat( m[ 4 ] ) < ( -1 !== m[ 4 ].indexOf( '%' ) ? 100 : 1 ) ) {
				return null; // A see-through color depends on what is behind it.
			}
			return [ Math.min( 255, +m[ 1 ] ), Math.min( 255, +m[ 2 ] ), Math.min( 255, +m[ 3 ] ) ];
		}
		return null;
	}

	function luminance( rgb ) {
		var c = rgb.map( function ( channel ) {
			var s = channel / 255;
			return s <= 0.04045 ? s / 12.92 : Math.pow( ( s + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
	}

	function ratio( a, b ) {
		var la = luminance( a );
		var lb = luminance( b );
		return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
	}

	function minRatio( text, backgrounds ) {
		return Math.min.apply( null, backgrounds.map( function ( bg ) {
			return ratio( text, bg );
		} ) );
	}

	function toHex( rgb ) {
		return '#' + rgb.map( function ( c ) {
			return ( '0' + Math.round( c ).toString( 16 ) ).slice( -2 );
		} ).join( '' );
	}

	function rgbToHsl( rgb ) {
		var r = rgb[ 0 ] / 255, g = rgb[ 1 ] / 255, b = rgb[ 2 ] / 255;
		var max = Math.max( r, g, b ), min = Math.min( r, g, b );
		var h = 0, s = 0, l = ( max + min ) / 2;
		if ( max !== min ) {
			var d = max - min;
			s = l > 0.5 ? d / ( 2 - max - min ) : d / ( max + min );
			if ( max === r ) {
				h = ( g - b ) / d + ( g < b ? 6 : 0 );
			} else if ( max === g ) {
				h = ( b - r ) / d + 2;
			} else {
				h = ( r - g ) / d + 4;
			}
			h /= 6;
		}
		return [ h, s, l ];
	}

	function hslToRgb( hsl ) {
		var h = hsl[ 0 ], s = hsl[ 1 ], l = hsl[ 2 ];
		if ( 0 === s ) {
			return [ l * 255, l * 255, l * 255 ];
		}
		function hue( p, q, t ) {
			if ( t < 0 ) { t += 1; }
			if ( t > 1 ) { t -= 1; }
			if ( t < 1 / 6 ) { return p + ( q - p ) * 6 * t; }
			if ( t < 1 / 2 ) { return q; }
			if ( t < 2 / 3 ) { return p + ( q - p ) * ( 2 / 3 - t ) * 6; }
			return p;
		}
		var q = l < 0.5 ? l * ( 1 + s ) : l + s - l * s;
		var p = 2 * l - q;
		return [ hue( p, q, h + 1 / 3 ) * 255, hue( p, q, h ) * 255, hue( p, q, h - 1 / 3 ) * 255 ];
	}

	// The readable text color closest to the current one: same hue and
	// saturation, lightness moved the shortest distance (darker or lighter)
	// that reaches AA on every background. null when no lightness works.
	function nearestReadable( text, backgrounds ) {
		var hsl = rgbToHsl( text );
		var best = null;
		[ -1, 1 ].forEach( function ( dir ) {
			for ( var step = 1; step <= 100; step++ ) {
				var l = hsl[ 2 ] + dir * step / 100;
				if ( l < 0 || l > 1 ) {
					break;
				}
				var rgb = hslToRgb( [ hsl[ 0 ], hsl[ 1 ], l ] ).map( Math.round );
				if ( minRatio( rgb, backgrounds ) >= AA_RATIO ) {
					if ( ! best || step < best.step ) {
						best = { step: step, rgb: rgb };
					}
					break;
				}
			}
		} );
		return best ? best.rgb : null;
	}

	window.heraldaContrast = { parse: parseColor, ratio: ratio, minRatio: minRatio, AA: AA_RATIO };

	$( function () {
		// Iris reports drag changes through this callback, not as a change
		// event on the input, and updates the input's value only afterwards.
		$( '.hld-color-field' ).wpColorPicker( {
			change: function ( event ) {
				var input = event.target;
				setTimeout( function () {
					$( input ).trigger( 'hld:color' );
				}, 0 );
			},
			clear: function () {
				setTimeout( function () {
					if ( window.hldRebuildPreview ) {
						window.hldRebuildPreview();
					}
				}, 0 );
			}
		} );

		var $allToggle = $( '#hrld_target_all' );
		var $list      = $( '#hrld_target_pages_list' );

		function syncTargetList() {
			$list.toggle( ! $allToggle.is( ':checked' ) );
		}

		$allToggle.on( 'change', syncTargetList );
		syncTargetList();

		// Swatch pickers (color preset, icon): keep the .is-selected class in
		// sync with the checked radio, since the visual selection state lives
		// on the wrapping <label>, not on the (visually hidden) <input>.
		$( '.hld-swatches' ).each( function () {
			var $group = $( this );
			$group.on( 'change', 'input[type="radio"]', function () {
				$group.find( '.hld-swatch' ).removeClass( 'is-selected' );
				$( this ).closest( '.hld-swatch' ).addClass( 'is-selected' );
			} );
		} );

		var $colorSwatches = $( '#hrld_color_swatches' );
		var $customRow      = $( '#hrld_custom_colors_row' );

		function syncCustomColorsRow() {
			var preset = $colorSwatches.find( 'input[type="radio"]:checked' ).val();
			$customRow.toggle( ! preset );
		}

		$colorSwatches.on( 'change', 'input[type="radio"]', syncCustomColorsRow );
		syncCustomColorsRow();

		// Content templates: one-shot "insert starting content" buttons, not
		// persisted radio state like the swatches above, so they don't need
		// the .is-selected toggling pattern.
		var templates = ( window.heraldaAdminTemplates && window.heraldaAdminTemplates.templates ) || {};

		function hldEditorHasContent() {
			if ( typeof tinymce !== 'undefined' && tinymce.get( 'content' ) && ! tinymce.get( 'content' ).isHidden() ) {
				return tinymce.get( 'content' ).getContent( { format: 'text' } ).trim().length > 0;
			}
			return $.trim( $( '#content' ).val() ).length > 0;
		}

		function hldInsertTemplate( html ) {
			if ( typeof tinymce !== 'undefined' && tinymce.get( 'content' ) && ! tinymce.get( 'content' ).isHidden() ) {
				var editor = tinymce.get( 'content' );
				editor.setContent( html );
				editor.fire( 'change' );
			} else {
				$( '#content' ).val( html );
			}
		}

		$( '.hld-content-template-btn' ).on( 'click', function () {
			var tpl = templates[ $( this ).data( 'hld-template' ) ];
			if ( ! tpl ) {
				return;
			}
			if ( hldEditorHasContent() && ! window.confirm( window.heraldaAdminTemplates.confirmMessage ) ) {
				return;
			}
			hldInsertTemplate( tpl.html );
		} );

		// Design presets: one-click bundle of the individual decoration
		// fields (color/style/CTA/animation/font/text style) below - a
		// starting point, not a locked mode, so this just fills in the same
		// fields those controls already write to and lets their own change
		// handlers (swatch highlighting, live preview) take it from there.
		var designPresets = ( window.heraldaDesignPresets && window.heraldaDesignPresets.presets ) || {};

		$( '.hld-design-preset-btn' ).on( 'click', function () {
			var preset = designPresets[ $( this ).data( 'hld-preset' ) ];
			if ( ! preset ) {
				return;
			}

			$( '#hrld_color_swatches input[value="' + preset.color_preset + '"]' )
				.prop( 'checked', true )
				.trigger( 'change' );
			$( '#hrld_bar_style' ).val( preset.bar_style ).trigger( 'change' );
			$( '#hrld_cta_style' ).val( preset.cta_style ).trigger( 'change' );
			$( '#hrld_animation' ).val( preset.animation ).trigger( 'change' );
			$( '#hrld_align' ).val( preset.align ).trigger( 'change' );
			$( '#hrld_font' ).val( preset.font ).trigger( 'change' );
			$( '#hrld_text_style' ).val( preset.text_style ).trigger( 'change' );
		} );

		// Live preview: mirrors the current decoration + content selections
		// into #hrld_preview_bar, reading colors/icons straight from the
		// already-rendered swatch DOM rather than duplicating decorations.php's
		// option arrays a second time here.
		function hldPreviewColors() {
			var $checked = $( '#hrld_color_swatches input:checked' );
			if ( $checked.val() ) {
				var $preview = $checked.closest( '.hld-swatch' ).find( '.hld-swatch__preview' );
				return { bg: $preview.css( 'background-color' ), text: $preview.css( 'color' ) };
			}
			return {
				bg: $( 'input[name="_hrld_bg_color"]' ).val() || '#1e1e1e',
				text: $( 'input[name="_hrld_text_color"]' ).val() || '#ffffff'
			};
		}

		function hldPreviewIconSvg() {
			var $checked = $( '.hld-swatches--icons input:checked' );
			if ( ! $checked.val() ) {
				return '';
			}
			var $svg = $checked.closest( '.hld-swatch' ).find( '.hld-swatch__preview--icon svg' );
			return $svg.length ? $svg.clone()[ 0 ].outerHTML : '';
		}

		function hldPreviewContent() {
			if ( typeof tinymce !== 'undefined' && tinymce.get( 'content' ) && ! tinymce.get( 'content' ).isHidden() ) {
				return tinymce.get( 'content' ).getContent();
			}
			return $( '#content' ).val();
		}

		// Dynamic tags: the preview shows their current values, in text only,
		// the same way the real bar does.
		var tagValues = ( window.heraldaDynamicTags && window.heraldaDynamicTags.values ) || {};

		function hldPreviewTags( root ) {
			if ( ! root ) {
				return;
			}
			var walker = document.createTreeWalker( root, window.NodeFilter.SHOW_TEXT, null );
			var node;
			while ( ( node = walker.nextNode() ) ) {
				if ( -1 !== node.nodeValue.indexOf( '{' ) ) {
					node.nodeValue = node.nodeValue.replace( /\{([a-z_]+)\}/g, function ( match, tag ) {
						return Object.prototype.hasOwnProperty.call( tagValues, tag ) ? tagValues[ tag ] : match;
					} );
				}
			}
		}

		function hldRebuildPreview() {
			var colors = hldPreviewColors();
			var iconSvg = hldPreviewIconSvg();
			var barStyle = $( '#hrld_bar_style' ).val();
			var ctaStyle = $( '#hrld_cta_style' ).val();
			var animation = $( '#hrld_animation' ).val();
			var align = $( '#hrld_align' ).val();
			var ctaPosition = $( '#hrld_cta_position' ).val();
			var font = $( '#hrld_font' ).val();
			var textStyle = $( '#hrld_text_style' ).val();
			var border = $( '#hrld_border' ).val();
			var iconAnim = $( '#hrld_icon_animation' ).val();
			var type = $( '#hrld_type' ).val();
			var dismissible = $( '#hrld_dismissible' ).is( ':checked' );
			var ctaText = $( 'input[name="_hrld_cta_text"]' ).val();
			var ctaUrl = $( 'input[name="_hrld_cta_url"]' ).val() || '#';

			var classes = [ 'hld-bar', 'hld-bar--preview', 'hld-bar--static' ];
			if ( 'floating' === barStyle ) {
				classes.push( 'hld-bar--floating' );
			} else if ( 'pill' === barStyle ) {
				classes.push( 'hld-bar--pill' );
			}
			if ( 'none' !== animation ) {
				classes.push( 'hld-bar--anim-' + animation );
			}
			if ( 'center' !== align ) {
				classes.push( 'hld-bar--align-' + align );
			}
			if ( 'inline' !== ctaPosition ) {
				classes.push( 'hld-bar--cta-' + ctaPosition );
			}
			if ( iconSvg ) {
				classes.push( 'hld-bar--has-icon' );
				if ( 'none' !== iconAnim ) {
					classes.push( 'hld-bar--icon-' + iconAnim );
				}
			}
			if ( 'none' !== border ) {
				classes.push( 'hld-bar--border-' + border );
			}
			if ( font ) {
				classes.push( 'hld-bar--font-' + font );
			}
			if ( 'normal' !== textStyle ) {
				classes.push( 'hld-bar--textstyle-' + textStyle );
			}

			var body = '<div class="hld-bar__text">' + hldPreviewContent() + '</div>';
			if ( 'promo' === type ) {
				body += '<span class="hld-bar__countdown">00:00:00</span>';
			}
			var inner = ( iconSvg ? '<span class="hld-bar__icon">' + iconSvg + '</span>' : '' ) + body;
			if ( ctaText ) {
				inner += '<a class="hld-bar__cta hld-bar__cta--' + ctaStyle + '" href="' + ctaUrl + '">' + $( '<div>' ).text( ctaText ).html() + '</a>';
			}
			if ( dismissible ) {
				inner += '<button type="button" class="hld-bar__dismiss">&times;</button>';
			}

			// Mutable state passed through window.heraldaPreviewFilters before
			// anything is written to the DOM, so a registered filter (Pro's
			// gradient background / secondary CTA) can override or append to
			// what Free already computed. bgLayer is a seam for a filter that
			// wants to paint over state.bg (e.g. Pro's gradient background
			// presets) without it becoming the color --hld-bg exposes for
			// contrast (see below) - mirrors how hrld_bar_container_style on
			// the PHP side appends its own `background:` after Free's rather
			// than replacing it, so a gradient there doesn't touch the solid
			// color computed into --hld-bg from get_post_meta() either.
			// contrastBackgrounds: every color the text can sit on. A filter
			// that paints a gradient (Pro) replaces it with the gradient's
			// stops, or sets contrastUnknown when it can't read them.
			var state = { classes: classes, bg: colors.bg, text: colors.text, innerHtml: inner, bgLayer: '', contrastBackgrounds: [ colors.bg ], contrastUnknown: false };
			$.each( window.heraldaPreviewFilters, function ( i, fn ) {
				fn( state );
			} );

			var $bar = $( '#hrld_preview_bar' );
			$bar.attr( 'class', state.classes.join( ' ' ) );
			// --hld-bg/--hld-text (not just the plain background/color props)
			// mirror the style string render.php outputs on the real bar -
			// .hld-bar__cta--solid reads those custom properties to pick
			// readable colors, and without them here it fell back to
			// currentColor/#1e1e1e for both background and text, producing an
			// unreadable same-on-same button in the preview only. Always set
			// from state.bg/state.text specifically (never state.bgLayer),
			// so they stay a plain, valid color even when bgLayer is a
			// gradient - `color: var(--hld-bg)` with a gradient value is an
			// invalid declaration a browser drops, which silently breaks
			// Solid CTA contrast the same way omitting these vars did.
			$bar.css( {
				background: state.bg,
				color: state.text,
				'--hld-bg': state.bg,
				'--hld-text': state.text
			} );
			if ( state.bgLayer ) {
				$bar.css( 'background', state.bgLayer );
			}
			$( '#hrld_preview_inner' ).html( state.innerHtml );
			hldPreviewTags( $( '#hrld_preview_inner' )[ 0 ] );
			hldUpdateContrastNotice( state );
		}

		var l10n = window.heraldaContrastL10n || {};
		var $notice = $( '#hrld_contrast_notice' );
		var fixColor = null;

		function formatRatio( value ) {
			return ( Math.floor( value * 10 ) / 10 ).toFixed( 1 ) + ':1';
		}

		function hldUpdateContrastNotice( state ) {
			var $message = $notice.find( '.hld-contrast__message' );
			var $fix = $notice.find( '.hld-contrast__fix' );
			var text = parseColor( state.text );
			var backgrounds = $.map( state.contrastBackgrounds || [], function ( bg ) {
				var rgb = parseColor( bg );
				return rgb ? [ rgb ] : null;
			} );

			fixColor = null;
			$notice.prop( 'hidden', false ).removeClass( 'is-failing' );
			$fix.prop( 'hidden', true );

			if ( state.contrastUnknown || ! text || ! backgrounds.length ) {
				$message.text( l10n.unknown || '' );
				return;
			}

			var lowest = minRatio( text, backgrounds );
			if ( lowest >= AA_RATIO ) {
				$message.text( ( l10n.pass || '%s' ).replace( '%s', formatRatio( lowest ) ) );
				return;
			}

			$notice.addClass( 'is-failing' );
			var message = ( ( backgrounds.length > 1 ? l10n.failMulti : l10n.fail ) || '%s' ).replace( '%s', formatRatio( lowest ) );
			fixColor = nearestReadable( text, backgrounds );
			if ( fixColor ) {
				$fix.prop( 'hidden', false );
			} else {
				message += ' ' + ( l10n.noFix || '' );
			}
			$message.text( message );
		}

		$notice.on( 'click', '.hld-contrast__fix', function () {
			if ( ! fixColor ) {
				return;
			}
			var bg = parseColor( hldPreviewColors().bg );
			var newText = toHex( fixColor );
			// A preset's colors live in the preset, not in the fields, so switch to Custom and carry the preset's background over.
			var $custom = $( '#hrld_color_swatches input[value=""]' );
			if ( ! $custom.is( ':checked' ) ) {
				$custom.prop( 'checked', true ).trigger( 'change' );
				if ( bg ) {
					$( 'input[name="_hrld_bg_color"]' ).wpColorPicker( 'color', toHex( bg ) );
				}
			}
			$( 'input[name="_hrld_text_color"]' ).wpColorPicker( 'color', newText );
			hldRebuildPreview();
			$( 'input[name="_hrld_text_color"]' ).closest( '.wp-picker-container' ).find( '.wp-color-result' ).trigger( 'focus' );
		} );

		// Exposed so Pro's own field listeners can trigger a refresh without
		// this file needing to know which Pro fields exist.
		window.hldRebuildPreview = hldRebuildPreview;

		// TinyMCE loads async, so its change/input listeners attach via the
		// 'tinymce-editor-setup' event WP fires for each editor instance,
		// not at document-ready time.
		$( '#hrld_color_swatches, .hld-swatches--icons' ).on( 'change', 'input[type="radio"]', hldRebuildPreview );
		$( '.hld-color-field' ).on( 'change hld:color', hldRebuildPreview );
		$( '#hrld_bar_style, #hrld_cta_style, #hrld_animation, #hrld_align, #hrld_cta_position, #hrld_font, #hrld_text_style, #hrld_border, #hrld_icon_animation, #hrld_type, #hrld_dismissible' ).on( 'change', hldRebuildPreview );
		$( 'input[name="_hrld_cta_text"], input[name="_hrld_cta_url"]' ).on( 'input', hldRebuildPreview );
		$( '#content' ).on( 'input', hldRebuildPreview );
		$( document ).on( 'tinymce-editor-setup', function ( event, editor ) {
			if ( 'content' !== editor.id ) {
				return;
			}
			editor.on( 'input change keyup SetContent', hldRebuildPreview );
		} );
		hldRebuildPreview();
	} );
} )( jQuery );

/**
 * Rotating messages box (includes/messages.php): "Add message" clones the
 * <template> row with a fresh index, "Remove message" drops a row. Numbers
 * shown next to each row come from a CSS counter, so nothing to renumber.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	ready( function () {
		var list = document.getElementById( 'hrld_messages' );
		var template = document.getElementById( 'hrld_message_template' );
		var addBtn = document.getElementById( 'hrld_add_message' );
		if ( ! list || ! template || ! addBtn ) {
			return;
		}

		var next = parseInt( list.getAttribute( 'data-next-index' ), 10 ) || 0;

		addBtn.addEventListener( 'click', function () {
			var html = template.innerHTML.replace( /__i__/g, String( next ) );
			next++;
			var wrap = document.createElement( 'div' );
			wrap.innerHTML = html.trim();
			var row = wrap.firstElementChild;
			list.appendChild( row );
			var field = row.querySelector( 'textarea' );
			if ( field ) {
				field.focus();
			}
		} );

		list.addEventListener( 'click', function ( event ) {
			var btn = event.target.closest( '.hld-message__remove' );
			if ( ! btn ) {
				return;
			}
			var row = btn.closest( '.hld-message' );
			if ( row ) {
				row.parentNode.removeChild( row );
				addBtn.focus();
			}
		} );
	} );
} )();

/**
 * Countdown and timing box: shows the countdown rows for the Promo type
 * only, the daily cut-off row for that mode only, and the end-text field
 * only when the message is to be replaced.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	ready( function () {
		var rows = document.querySelector( '.hld-countdown-rows' );
		if ( ! rows ) {
			return;
		}
		var type = document.getElementById( 'hrld_type' );
		var daily = rows.querySelector( '.hld-daily-row' );
		var onEnd = document.getElementById( 'hrld_countdown_on_end' );
		var endText = document.getElementById( 'hrld_countdown_end_text' );
		var nextOption = onEnd ? onEnd.querySelector( 'option[value="next"]' ) : null;

		function mode() {
			var checked = rows.querySelector( 'input[name="_hrld_countdown_mode"]:checked' );
			return checked ? checked.value : 'end_date';
		}

		function sync() {
			var isDaily = 'daily' === mode();
			rows.style.display = type && 'promo' !== type.value ? 'none' : '';
			daily.style.display = isDaily ? '' : 'none';
			if ( nextOption ) {
				nextOption.disabled = ! isDaily;
				if ( ! isDaily && 'next' === onEnd.value ) {
					onEnd.value = 'expired';
				}
			}
			if ( endText ) {
				endText.closest( 'p' ).style.display = onEnd && 'text' === onEnd.value ? '' : 'none';
			}
		}

		rows.addEventListener( 'change', sync );
		if ( type ) {
			type.addEventListener( 'change', sync );
		}
		sync();
	} );
} )();

/**
 * Dynamic tags (includes/dynamic-tags.php): the buttons above the editor
 * insert a tag into the bar text field used last (the main text until
 * another one gets focus), and a note appears while {days_left} is used
 * without an End date.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		var FIELDS = '.hld-message textarea, input[name="_hrld_cta_text"], #hrld_countdown_end_text, input[name="_hrld_pro_cta2_text"], textarea[name="_hrld_pro_ab_variant_b_content"], .hld-message input[name$="[cta_text]"]';
		var $warning = $( '#hrld_days_left_warning' );
		var $end = $( 'input[name="_hrld_schedule_end"]' );
		var target = null;

		if ( ! $warning.length ) {
			return;
		}

		function visualEditor() {
			var editor = typeof tinymce !== 'undefined' ? tinymce.get( 'content' ) : null;
			return editor && ! editor.isHidden() ? editor : null;
		}

		function insertIntoField( field, text ) {
			var start = 'number' === typeof field.selectionStart ? field.selectionStart : field.value.length;
			var end = 'number' === typeof field.selectionEnd ? field.selectionEnd : start;
			field.value = field.value.slice( 0, start ) + text + field.value.slice( end );
			field.focus();
			field.setSelectionRange( start + text.length, start + text.length );
			$( field ).trigger( 'input' );
		}

		function syncWarning() {
			var editor = visualEditor();
			var text = editor ? editor.getContent() : String( $( '#content' ).val() || '' );
			$( FIELDS ).each( function () {
				text += ' ' + this.value;
			} );
			$warning.prop( 'hidden', -1 === text.indexOf( '{days_left}' ) || !! $end.val() );
		}

		$( document ).on( 'focusin', FIELDS, function () {
			target = this;
		} );
		$( '#content' ).on( 'focus', function () {
			target = null;
		} );
		$( document ).on( 'tinymce-editor-setup', function ( event, editor ) {
			if ( 'content' === editor.id ) {
				editor.on( 'focus', function () {
					target = null;
				} );
				editor.on( 'input change keyup SetContent', syncWarning );
			}
		} );

		$( '.hld-dynamic-tag-btn' ).on( 'click', function () {
			var tag = $( this ).attr( 'data-hld-insert-tag' );
			var editor = visualEditor();
			if ( target && document.body.contains( target ) ) {
				insertIntoField( target, tag );
			} else if ( editor ) {
				editor.focus();
				editor.insertContent( tag );
			} else {
				insertIntoField( document.getElementById( 'content' ), tag );
			}
			syncWarning();
		} );

		$( document ).on( 'input change', FIELDS + ', #content, input[name="_hrld_schedule_end"]', syncWarning );
		syncWarning();
	} );
} )( jQuery );
