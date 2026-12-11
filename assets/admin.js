/* Content Revalidation Tracker – settings page interactions. */
( function () {
	'use strict';

	var app = document.getElementById( 'crt-app' );
	if ( ! app ) {
		return;
	}

	var i18n = ( window.crtAdmin && window.crtAdmin.i18n ) || {};
	var STORAGE_KEY = 'crtActiveTab';

	function $( selector, root ) {
		return ( root || app ).querySelector( selector );
	}

	function $$( selector, root ) {
		return Array.prototype.slice.call( ( root || app ).querySelectorAll( selector ) );
	}

	function format( str, value ) {
		return String( str || '' ).replace( '%d', value ).replace( '%s', value );
	}

	function storage( value ) {
		try {
			if ( undefined === value ) {
				return window.sessionStorage.getItem( STORAGE_KEY );
			}
			window.sessionStorage.setItem( STORAGE_KEY, value );
		} catch ( e ) {}
		return null;
	}

	/* ---------- Tabs ---------- */

	var tabs = $$( '[data-crt-tab]' );
	var panels = $$( '[data-crt-panel]' );
	var tabIds = tabs.map( function ( tab ) {
		return tab.getAttribute( 'data-crt-tab' );
	} );

	function activate( id, focus ) {
		if ( tabIds.indexOf( id ) === -1 ) {
			id = tabIds[ 0 ];
		}

		tabs.forEach( function ( tab ) {
			var active = tab.getAttribute( 'data-crt-tab' ) === id;
			tab.classList.toggle( 'is-active', active );
			tab.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', active ? '0' : '-1' );
			if ( active && focus ) {
				tab.focus();
			}
		} );

		panels.forEach( function ( panel ) {
			panel.classList.toggle( 'is-active', panel.getAttribute( 'data-crt-panel' ) === id );
		} );

		storage( id );

		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', '#' + id );
		}
	}

	app.classList.add( 'crt-js' );

	tabs.forEach( function ( tab, index ) {
		tab.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			activate( tab.getAttribute( 'data-crt-tab' ) );
		} );

		// Arrow-key navigation between tabs.
		tab.addEventListener( 'keydown', function ( event ) {
			var next = null;
			if ( 'ArrowRight' === event.key ) {
				next = ( index + 1 ) % tabIds.length;
			} else if ( 'ArrowLeft' === event.key ) {
				next = ( index - 1 + tabIds.length ) % tabIds.length;
			} else if ( 'Home' === event.key ) {
				next = 0;
			} else if ( 'End' === event.key ) {
				next = tabIds.length - 1;
			}
			if ( null !== next ) {
				event.preventDefault();
				activate( tabIds[ next ], true );
			}
		} );
	} );

	$$( '[data-crt-goto]' ).forEach( function ( link ) {
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			activate( link.getAttribute( 'data-crt-goto' ) );
			window.scrollTo( { top: 0, behavior: 'smooth' } );
		} );
	} );

	// Remember the tab across form submissions (options.php redirects drop the hash).
	$$( 'form' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function () {
			var panel = form.closest( '[data-crt-panel]' );
			if ( panel ) {
				storage( panel.getAttribute( 'data-crt-panel' ) );
			}
		} );
	} );

	var initial = window.location.hash.replace( '#', '' );
	if ( tabIds.indexOf( initial ) === -1 ) {
		initial = storage() || tabIds[ 0 ];
	}
	activate( initial );

	/* ---------- Copy to clipboard ---------- */

	function flash( button, text ) {
		var original = button.getAttribute( 'data-crt-original' );
		if ( null === original ) {
			original = button.innerHTML;
			button.setAttribute( 'data-crt-original', original );
		}
		button.innerHTML = '<span class="dashicons dashicons-yes" aria-hidden="true"></span>' + text;
		window.clearTimeout( button.crtTimer );
		button.crtTimer = window.setTimeout( function () {
			button.innerHTML = original;
		}, 1600 );
	}

	$$( '[data-crt-copy]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var target = document.querySelector( button.getAttribute( 'data-crt-copy' ) );
			if ( ! target ) {
				return;
			}
			var text = 'value' in target && 'PRE' !== target.tagName ? target.value : target.textContent;

			var done = function () {
				flash( button, i18n.copied || 'Copied!' );
			};
			var fail = function () {
				flash( button, i18n.copyFailed || 'Copy failed' );
			};

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( done, fail );
				return;
			}

			var area = document.createElement( 'textarea' );
			area.value = text;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild( area );
			area.select();
			try {
				document.execCommand( 'copy' ) ? done() : fail();
			} catch ( e ) {
				fail();
			}
			document.body.removeChild( area );
		} );
	} );

	/* ---------- Domain field ---------- */

	var domain = $( '[data-crt-domain]' );
	var domainHint = $( '[data-crt-domain-hint]' );
	var endpoint = $( '[data-crt-endpoint]' );

	function setHint( el, text, state ) {
		if ( ! el ) {
			return;
		}
		el.textContent = text || '';
		el.classList.remove( 'is-good', 'is-warning', 'is-error' );
		if ( state ) {
			el.classList.add( 'is-' + state );
		}
	}

	function updateDomain() {
		var value = domain.value.trim();

		if ( endpoint ) {
			var base = value || 'https://example.com';
			if ( ! /^[a-z][a-z0-9+.-]*:\/\//i.test( base ) ) {
				base = 'https://' + base;
			}
			endpoint.textContent = base.replace( /\/+$/, '' ) + '/api/revalidate';
		}

		if ( '' === value ) {
			setHint( domainHint, i18n.domainEmpty, 'warning' );
		} else if ( /[?#]/.test( value ) ) {
			setHint( domainHint, i18n.domainBad, 'error' );
		} else if ( /^http:\/\//i.test( value ) && ! /^http:\/\/(localhost|127\.0\.0\.1|[^/]+\.(local|test))(:\d+)?(\/|$)/i.test( value ) ) {
			setHint( domainHint, i18n.domainHttp, 'warning' );
		} else {
			setHint( domainHint, '', null );
		}
	}

	if ( domain ) {
		domain.addEventListener( 'input', updateDomain );
		updateDomain();
	}

	/* ---------- Secret field ---------- */

	var secret = $( '[data-crt-secret]' );
	var secretHint = $( '[data-crt-secret-hint]' );
	var reveal = $( '[data-crt-reveal]' );
	var generate = $( '[data-crt-generate]' );

	function updateSecret() {
		var length = secret.value.length;
		if ( 0 === length ) {
			setHint( secretHint, i18n.secretEmpty, 'warning' );
		} else if ( length < 32 ) {
			setHint( secretHint, format( i18n.secretShort, length ), 'warning' );
		} else {
			setHint( secretHint, format( i18n.secretGood, length ), 'good' );
		}
	}

	function setRevealed( show ) {
		secret.type = show ? 'text' : 'password';
		reveal.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
		var label = $( '[data-crt-reveal-label]', reveal );
		if ( label ) {
			label.textContent = show ? i18n.hide || 'Hide' : i18n.show || 'Show';
		}
		var icon = $( '.dashicons', reveal );
		if ( icon ) {
			icon.className = 'dashicons ' + ( show ? 'dashicons-hidden' : 'dashicons-visibility' );
		}
	}

	if ( secret ) {
		secret.addEventListener( 'input', updateSecret );
		updateSecret();

		if ( reveal ) {
			reveal.addEventListener( 'click', function () {
				setRevealed( 'password' === secret.type );
			} );
		}

		if ( generate && window.crypto && window.crypto.getRandomValues ) {
			generate.addEventListener( 'click', function () {
				if ( secret.value && ! window.confirm( i18n.confirmRegen ) ) {
					return;
				}
				var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
				var bytes = new Uint8Array( 48 );
				window.crypto.getRandomValues( bytes );
				var out = '';
				for ( var i = 0; i < bytes.length; i++ ) {
					out += chars.charAt( bytes[ i ] & 63 );
				}
				secret.value = out;
				setRevealed( true );
				secret.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				setHint( secretHint, i18n.generated, 'good' );
				secret.focus();
				secret.select();
			} );
		} else if ( generate ) {
			generate.hidden = true;
		}
	}

	/* ---------- SSL toggle ---------- */

	var ssl = $( '[data-crt-ssl]' );
	var sslWarning = $( '[data-crt-ssl-warning]' );
	if ( ssl && sslWarning ) {
		ssl.addEventListener( 'change', function () {
			sslWarning.hidden = ssl.checked;
		} );
	}

	/* ---------- Prefix previews ---------- */

	$$( '[data-crt-prefix]' ).forEach( function ( input ) {
		var preview = $( '[data-crt-preview]', input.closest( 'td' ) );
		if ( ! preview ) {
			return;
		}
		var update = function () {
			var raw = input.value.trim();
			var value = raw.replace( /^\/+|\/+$/g, '' );
			var isRoot = '' === value && '' !== raw;
			var def = input.getAttribute( 'data-crt-default' ) || '';
			var custom = false;
			if ( isRoot ) {
				// Slash-only is a CPT root sentinel ("/[slug]/"). Author/taxonomy
				// defaults already start with "/" and keep their runtime paths.
				if ( '/' === def.charAt( 0 ) ) {
					preview.textContent = def;
				} else {
					preview.textContent = '/[slug]/';
					custom = true;
				}
			} else if ( value ) {
				preview.textContent = '/' + value + '/[slug]/';
				custom = true;
			} else {
				preview.textContent = def;
			}
			preview.classList.toggle( 'is-custom', custom );
		};
		input.addEventListener( 'input', update );
		update();
	} );

	/* ---------- Unsaved-changes tracking ---------- */

	var dirtyForms = [];

	$$( 'form[data-crt-dirty-check]' ).forEach( function ( form ) {
		var hint = $( '.crt-dirty-hint', form );
		var snapshot = function () {
			return $$( 'input, select, textarea', form )
				.filter( function ( el ) {
					return el.name && 'hidden' !== el.type;
				} )
				.map( function ( el ) {
					return el.name + '=' + ( 'checkbox' === el.type || 'radio' === el.type ? el.checked : el.value );
				} )
				.join( '&' );
		};
		var initialState = snapshot();
		var state = { form: form, dirty: false };
		dirtyForms.push( state );

		var check = function () {
			state.dirty = snapshot() !== initialState;
			if ( hint ) {
				hint.hidden = ! state.dirty;
			}
		};

		form.addEventListener( 'input', check );
		form.addEventListener( 'change', check );
		form.addEventListener( 'submit', function () {
			state.dirty = false;
		} );
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		var dirty = dirtyForms.some( function ( state ) {
			return state.dirty;
		} );
		if ( dirty ) {
			event.preventDefault();
			event.returnValue = i18n.unsaved || '';
			return event.returnValue;
		}
	} );

	/* ---------- Confirmations ---------- */

	$$( 'form[data-crt-confirm="clear"]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( ! window.confirm( i18n.confirmClear ) ) {
				event.preventDefault();
				event.stopImmediatePropagation();
			}
		} );
	} );

	/* ---------- Activity filters & search ---------- */

	var log = $( '[data-crt-log]' );
	if ( log ) {
		var rows = $$( 'tbody tr[data-crt-status]', log );
		var noMatch = $( '.crt-no-match', log );
		var search = $( '[data-crt-search]' );
		var chips = $$( '[data-crt-filter]' );
		var currentFilter = 'all';

		var apply = function () {
			var term = search ? search.value.trim().toLowerCase() : '';
			var visible = 0;
			rows.forEach( function ( row ) {
				var status = row.getAttribute( 'data-crt-status' );
				var matchFilter = 'all' === currentFilter || status === currentFilter;
				var matchSearch = ! term || row.getAttribute( 'data-crt-text' ).indexOf( term ) !== -1;
				row.hidden = ! ( matchFilter && matchSearch );
				if ( ! row.hidden ) {
					visible++;
				}
			} );
			if ( noMatch ) {
				noMatch.hidden = visible > 0;
			}
		};

		chips.forEach( function ( chip ) {
			chip.addEventListener( 'click', function () {
				currentFilter = chip.getAttribute( 'data-crt-filter' );
				chips.forEach( function ( other ) {
					var active = other === chip;
					other.classList.toggle( 'is-active', active );
					other.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
				} );
				apply();
			} );
		} );

		if ( search ) {
			search.addEventListener( 'input', apply );
		}
	}

	/* ---------- Actor avatars: fall back to an icon when there is no photo ---------- */

	var markBroken = function ( img ) {
		var actor = img.closest ? img.closest( '.crt-actor' ) : img.parentNode;
		if ( actor ) {
			actor.classList.add( 'is-broken' );
		}
	};

	$$( 'img[data-crt-avatar]' ).forEach( function ( img ) {
		if ( img.complete && 0 === img.naturalWidth ) {
			markBroken( img );
			return;
		}
		img.addEventListener( 'error', function () {
			markBroken( img );
		} );
	} );
} )();
