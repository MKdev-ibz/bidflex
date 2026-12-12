/**
 * Bidflex auction cards: live state, countdowns and the Dutch "buy it" button.
 *
 * Relies on the data-bidfx-* attributes of templates/auction-card.php.
 *
 * @package Bidflex
 */
( function () {
	'use strict';

	var cfg = window.bidfxConfig;
	if ( ! cfg || ! window.fetch ) {
		return;
	}

	var FINAL_STRETCH = 120; // Seconds before the end with faster polling.
	var FAST_POLL = 5; // Seconds between polls in the final stretch.

	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	function duration( seconds ) {
		var s = Math.max( 0, Math.floor( seconds ) );
		var d = Math.floor( s / 86400 );
		var h = Math.floor( ( s % 86400 ) / 3600 );
		var m = Math.floor( ( s % 3600 ) / 60 );
		var time = pad( h ) + ':' + pad( m ) + ':' + pad( s % 60 );
		return d > 0 ? d + ' ' + ( 1 === d ? cfg.i18n.day : cfg.i18n.days ) + ' ' + time : time;
	}

	function request( path, options ) {
		options = options || {};
		var headers = { Accept: 'application/json' };
		if ( options.body ) {
			headers[ 'Content-Type' ] = 'application/json';
		}
		if ( cfg.nonce ) {
			headers[ 'X-WP-Nonce' ] = cfg.nonce;
		}
		return fetch( cfg.restUrl + path, {
			method: options.method || 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: headers,
			body: options.body ? JSON.stringify( options.body ) : undefined,
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( json ) {
				// Expired nonce on a cached page: retry as a visitor.
				if ( ! response.ok && json && 'rest_cookie_invalid_nonce' === json.code && cfg.nonce ) {
					cfg.nonce = '';
					return request( path, options );
				}
				return { ok: response.ok, json: json || {} };
			} );
		} );
	}

	function Card( el ) {
		this.el = el;
		this.id = el.getAttribute( 'data-bidfx-auction' );
		this.offset = 0;
		this.fetching = false;
		this.lastFetch = 0;
		this.busy = false;
		this.message = el.querySelector( '[data-bidfx-message]' );
		this.button = el.querySelector( '[data-bidfx-accept]' );
		try {
			this.data = JSON.parse( el.getAttribute( 'data-bidfx-state' ) || '{}' );
		} catch ( e ) {
			this.data = {};
		}
		if ( this.button ) {
			this.button.addEventListener( 'click', this.accept.bind( this ) );
		}
	}

	Card.prototype.now = function () {
		return Date.now() / 1000 + this.offset;
	};

	Card.prototype.setText = function ( field, text ) {
		this.el.querySelectorAll( '[data-bidfx-field="' + field + '"]' ).forEach( function ( node ) {
			node.textContent = text;
		} );
	};

	Card.prototype.apply = function ( data ) {
		var phase = data.phase;
		this.data = data;
		this.offset = data.server_time - Date.now() / 1000;
		this.el.setAttribute( 'data-bidfx-phase', phase );

		this.el.querySelectorAll( '[data-bidfx-section]' ).forEach( function ( node ) {
			node.hidden = -1 === node.getAttribute( 'data-bidfx-section' ).split( ' ' ).indexOf( phase );
		} );

		if ( data.price ) {
			this.setText( 'price', data.price.current_formatted );
			this.setText( 'initial', data.price.initial_formatted );
		}
		this.setText( 'bids_count', String( data.bids_count ) );
		this.setText( 'result', data.result || '' );

		var pay = this.el.querySelector( '[data-bidfx-pay]' );
		if ( pay ) {
			var payUrl = data.user && data.user.pay_url ? data.user.pay_url : '';
			pay.hidden = ! payUrl;
			pay.setAttribute( 'href', payUrl || '#' );
		}

		var next = this.el.querySelector( '[data-bidfx-next]' );
		if ( next ) {
			next.hidden = ! data.next_drop;
		}
		this.tick();
	};

	Card.prototype.tick = function () {
		var d = this.data;
		var now = this.now();
		var el = this.el;

		function set( name, value ) {
			var node = el.querySelector( '[data-bidfx-countdown="' + name + '"]' );
			if ( node ) {
				node.textContent = duration( value );
			}
		}

		set( 'start', d.start - now );
		set( 'end', d.end - now );
		set( 'next_drop', d.next_drop ? d.next_drop - now : 0 );

		// Boundaries known in advance (start, end, next Dutch drop): ask right then.
		var due = ( 'scheduled' === d.phase && now >= d.start ) ||
			( 'active' === d.phase && ( now >= d.end || ( d.next_drop && now >= d.next_drop ) ) );
		if ( due ) {
			this.refresh();
			return;
		}

		// Otherwise poll, faster in the last minutes, and only while the tab is visible.
		if ( 'ended' === d.phase || document.hidden ) {
			return;
		}
		var every = ( 'active' === d.phase && d.end - now < FINAL_STRETCH ) ? FAST_POLL : cfg.poll;
		if ( Date.now() - this.lastFetch >= every * 1000 ) {
			this.refresh();
		}
	};

	Card.prototype.refresh = function () {
		var self = this;
		if ( this.fetching || Date.now() - this.lastFetch < 2000 ) {
			return;
		}
		this.fetching = true;
		this.lastFetch = Date.now();
		request( 'auctions/' + this.id ).then( function ( res ) {
			if ( res.ok ) {
				self.apply( res.json );
			}
		} ).catch( function () {} ).then( function () {
			self.fetching = false;
		} );
	};

	Card.prototype.say = function ( text, isError ) {
		if ( this.message ) {
			this.message.textContent = text;
			this.message.classList.toggle( 'is-error', !! isError );
		}
	};

	Card.prototype.accept = function () {
		var self = this;
		var terms = this.el.querySelector( '[data-bidfx-terms]' );
		var price = this.data.price || {};

		if ( this.busy ) {
			return;
		}
		if ( terms && ! terms.checked ) {
			this.say( cfg.i18n.terms, true );
			terms.focus();
			return;
		}
		if ( ! window.confirm( cfg.i18n.confirm.replace( '%s', price.current_formatted ) ) ) {
			return;
		}

		this.busy = true;
		this.button.disabled = true;
		this.say( cfg.i18n.sending );

		request( 'auctions/' + this.id + '/accept', {
			method: 'POST',
			body: { seen_price: price.current, terms: !! terms },
		} ).then( function ( res ) {
			if ( res.ok && res.json.success ) {
				self.apply( res.json.auction );
				self.say( res.json.message );
			} else {
				self.say( res.json.message || cfg.i18n.error, true );
				self.lastFetch = 0;
				self.refresh();
			}
		} ).catch( function () {
			self.say( cfg.i18n.error, true );
		} ).then( function () {
			self.busy = false;
			self.button.disabled = false;
		} );
	};

	function init() {
		var cards = Array.prototype.map.call( document.querySelectorAll( '[data-bidfx-auction]' ), function ( el ) {
			return new Card( el );
		} );
		if ( ! cards.length ) {
			return;
		}

		function refreshAll() {
			cards.forEach( function ( card ) {
				if ( 'ended' !== card.data.phase ) {
					card.refresh();
				}
			} );
		}

		cards.forEach( function ( card ) {
			card.tick();
			card.refresh();
		} );

		setInterval( function () {
			cards.forEach( function ( card ) {
				card.tick();
			} );
		}, 1000 );

		document.addEventListener( 'visibilitychange', function () {
			if ( ! document.hidden ) {
				refreshAll();
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
