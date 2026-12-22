/**
 * Bidflex auction cards: live state, countdowns, the Dutch "buy it" button and the bid / offer form.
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

	/**
	 * Amount typed by the user to cents. Same rules as Money::parse() in PHP:
	 * with both "." and ",", the last one is the decimal separator; with only one,
	 * it separates thousands if it repeats or is followed by exactly 3 digits.
	 */
	function parseAmount( value ) {
		var v = String( value ).replace( /[^\d.,]/g, '' );
		var dot, comma, sep, decimal, after, parts;
		if ( ! v ) {
			return 0;
		}
		dot = v.lastIndexOf( '.' );
		comma = v.lastIndexOf( ',' );
		if ( dot > -1 && comma > -1 ) {
			decimal = dot > comma ? '.' : ',';
		} else if ( dot > -1 || comma > -1 ) {
			sep = dot > -1 ? '.' : ',';
			after = v.slice( v.lastIndexOf( sep ) + 1 );
			decimal = ( v.split( sep ).length > 2 || 3 === after.length ) ? '' : sep;
		} else {
			decimal = '';
		}
		v = v.replace( decimal === '.' ? /,/g : ( decimal === ',' ? /\./g : /[.,]/g ), '' ).replace( ',', '.' );
		if ( ! /^\d+(\.\d{1,2})?$/.test( v ) ) {
			return 0;
		}
		parts = v.split( '.' );
		if ( 0 === parseInt( ( cfg.currency || {} ).decimals, 10 ) && parseInt( parts[ 1 ] || '0', 10 ) > 0 ) {
			return 0;
		}
		return parseInt( parts[ 0 ], 10 ) * 100 + parseInt( ( ( parts[ 1 ] || '' ) + '00' ).slice( 0, 2 ), 10 );
	}

	// Cents to the shop's currency format (mirrors Money::format()).
	function formatAmount( cents ) {
		var c = cfg.currency || {};
		var none = 0 === parseInt( c.decimals, 10 );
		var whole = String( none ? Math.round( cents / 100 ) : Math.floor( cents / 100 ) ).replace( /\B(?=(\d{3})+(?!\d))/g, c.thousand || '' );
		var number = none ? whole : whole + ( c.decimal || '.' ) + ( '0' + ( cents % 100 ) ).slice( -2 );
		switch ( c.position ) {
			case 'left':
				return c.symbol + number;
			case 'left_space':
				return c.symbol + ' ' + number;
			case 'right':
				return number + c.symbol;
			default:
				return number + ' ' + ( c.symbol || '' );
		}
	}

	// Forward: amount below the minimum. Reverse: amount above the maximum (if any).
	function outOfRange( cents, rules ) {
		if ( undefined !== rules.min ) {
			return cents < rules.min;
		}
		return null !== rules.max && undefined !== rules.max && cents > rules.max;
	}

	// Value suggested in the amount field.
	function suggested( rules ) {
		return ( undefined !== rules.min ? rules.min_input : rules.max_input ) || '';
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
		this.form = el.querySelector( '[data-bidfx-bid-form]' );
		this.amount = el.querySelector( '[data-bidfx-amount]' );
		this.watchButton = el.querySelector( '[data-bidfx-watch]' );
		if ( this.watchButton ) {
			this.watchButton.addEventListener( 'click', this.watch.bind( this ) );
		}
		this.amountTouched = false;
		try {
			this.data = JSON.parse( el.getAttribute( 'data-bidfx-state' ) || '{}' );
		} catch ( e ) {
			this.data = {};
		}
		if ( this.button ) {
			this.button.addEventListener( 'click', this.accept.bind( this ) );
		}
		if ( this.form ) {
			this.form.addEventListener( 'submit', this.bid.bind( this ) );
		}
		if ( this.amount ) {
			this.amount.addEventListener( 'input', function () {
				this.amountTouched = true;
			}.bind( this ) );
		}
		// Add-ons can push fresh data (e.g. after their own request) or ask for a refresh.
		el.addEventListener( 'bidfx:apply', function ( event ) {
			if ( event.detail ) {
				this.apply( event.detail );
			}
		}.bind( this ) );
		el.addEventListener( 'bidfx:refresh', function () {
			this.lastFetch = 0;
			this.refresh();
		}.bind( this ) );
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
		this.showWatching();

		this.el.querySelectorAll( '[data-bidfx-section]' ).forEach( function ( node ) {
			node.hidden = -1 === node.getAttribute( 'data-bidfx-section' ).split( ' ' ).indexOf( phase );
		} );

		if ( data.price ) {
			this.setText( 'price', data.price.current_formatted );
			this.setText( 'initial', data.price.initial_formatted );
			if ( data.price.label ) {
				this.setText( 'price_label', data.price.label );
			}
		}
		if ( data.bid ) {
			this.applyBid( data );
		}
		if ( data.history ) {
			this.renderHistory( data.history );
		}
		if ( data.mine ) {
			this.renderMine( data.mine );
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
		this.el.dispatchEvent( new CustomEvent( 'bidfx:update', { detail: data } ) );
	};

	// Forward auction: minimum bid, reserve and the user's position.
	Card.prototype.applyBid = function ( data ) {
		var bid = data.bid;
		var status = data.user ? data.user.status : '';

		var limit = this.el.querySelector( '[data-bidfx-limit]' );
		var left = this.el.querySelector( '[data-bidfx-left]' );

		this.setText( 'min_bid', bid.min_formatted || '' );
		this.setText( 'max_offer', bid.max_formatted || '' );
		if ( limit ) {
			limit.hidden = null === bid.max || undefined === bid.max;
		}
		if ( left ) {
			left.hidden = null === bid.offers_left || undefined === bid.offers_left;
			this.setText( 'offers_left', String( bid.offers_left ) );
		}

		// Keep what the user is typing; otherwise suggest the new limit.
		if ( this.amount && ( ! this.amountTouched || outOfRange( parseAmount( this.amount.value ), bid ) ) && document.activeElement !== this.amount ) {
			this.amount.value = suggested( bid );
			this.amountTouched = false;
		}

		this.el.querySelectorAll( '[data-bidfx-reserve]' ).forEach( function ( node ) {
			node.hidden = node.getAttribute( 'data-bidfx-reserve' ) !== bid.reserve;
		} );
		this.el.querySelectorAll( '[data-bidfx-you]' ).forEach( function ( node ) {
			node.hidden = node.getAttribute( 'data-bidfx-you' ) !== status;
		} );
	};

	// Open offers: the user's own offers (sealed for everyone else).
	Card.prototype.renderMine = function ( rows ) {
		var box = this.el.querySelector( '[data-bidfx-mine-box]' );
		var list = this.el.querySelector( '[data-bidfx-mine]' );
		if ( ! box || ! list ) {
			return;
		}
		if ( ! rows.length ) {
			box.hidden = true;
		}
		list.textContent = '';
		rows.forEach( function ( row ) {
			var li = document.createElement( 'li' );
			[ [ 'bidder', row.time ], [ 'amount', row.amount ], [ 'time', row.note ] ].forEach( function ( part ) {
				var span = document.createElement( 'span' );
				span.className = 'bidfx-history__' + part[ 0 ];
				span.textContent = part[ 1 ];
				li.appendChild( span );
			} );
			list.appendChild( li );
		} );
	};

	Card.prototype.renderHistory = function ( rows ) {
		var list = this.el.querySelector( '[data-bidfx-history]' );
		var empty = this.el.querySelector( '[data-bidfx-history-empty]' );
		if ( ! list ) {
			return;
		}
		if ( empty ) {
			empty.hidden = rows.length > 0;
		}
		list.textContent = '';
		rows.forEach( function ( row ) {
			var li = document.createElement( 'li' );
			if ( row.is_you ) {
				li.className = 'is-you';
			}
			[ [ 'bidder', row.bidder ], [ 'amount', row.amount ], [ 'time', row.time ] ].forEach( function ( part ) {
				var span = document.createElement( 'span' );
				span.className = 'bidfx-history__' + part[ 0 ];
				span.textContent = part[ 1 ];
				li.appendChild( span );
			} );
			list.appendChild( li );
		} );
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

	Card.prototype.showWatching = function () {
		var on = !! ( this.data.user && this.data.user.watching );
		if ( this.watchButton ) {
			this.watchButton.textContent = this.watchButton.getAttribute( on ? 'data-label-on' : 'data-label-off' );
		}
	};

	Card.prototype.watch = function () {
		var self = this;
		var on = !! ( this.data.user && this.data.user.watching );
		if ( this.watching ) {
			return;
		}
		this.watching = true;
		this.watchButton.disabled = true;
		request( 'auctions/' + this.id + '/watch', { method: on ? 'DELETE' : 'POST' } ).then( function ( res ) {
			if ( res.ok && res.json.success ) {
				self.apply( res.json.auction );
				self.say( res.json.message );
			} else {
				self.say( res.json.message || cfg.i18n.error, true );
			}
		} ).catch( function () {
			self.say( cfg.i18n.error, true );
		} ).then( function () {
			self.watching = false;
			self.watchButton.disabled = false;
		} );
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

	Card.prototype.bid = function ( event ) {
		var self = this;
		var terms = this.el.querySelector( '[data-bidfx-terms]' );
		var submit = this.form.querySelector( '[type="submit"]' );
		var raw = this.amount.value;
		var cents = parseAmount( raw );
		var rules = this.data.bid || {};
		var note = this.el.querySelector( '[data-bidfx-note]' );
		var isOffer = 'reverse' === this.data.type || 'offers' === this.data.type;

		event.preventDefault();
		if ( this.busy ) {
			return;
		}
		if ( terms && ! terms.checked ) {
			this.say( cfg.i18n.terms, true );
			terms.focus();
			return;
		}
		if ( ! cents ) {
			this.say( cfg.i18n.invalid, true );
			this.amount.focus();
			return;
		}
		if ( outOfRange( cents, rules ) ) {
			this.say( isOffer ? cfg.i18n.tooHigh.replace( '%s', rules.max_formatted ) : cfg.i18n.tooLow.replace( '%s', rules.min_formatted ), true );
			this.amount.focus();
			return;
		}
		if ( ! window.confirm( ( isOffer ? cfg.i18n.confirmOffer : cfg.i18n.confirmBid ).replace( '%s', formatAmount( cents ) ) ) ) {
			return;
		}

		this.busy = true;
		submit.disabled = true;
		this.say( cfg.i18n.sending );

		request( 'auctions/' + this.id + '/bids', {
			method: 'POST',
			body: { amount: raw, terms: !! terms, note: note ? note.value : '' },
		} ).then( function ( res ) {
			var auction = res.ok ? res.json.auction : ( res.json.data && res.json.data.auction );
			self.amountTouched = false;
			if ( auction ) {
				self.apply( auction );
				if ( auction.bid ) {
					self.amount.value = suggested( auction.bid );
				}
			}
			if ( res.ok && res.json.success ) {
				if ( note ) {
					note.value = '';
				}
				self.say( res.json.message );
			} else {
				self.say( res.json.message || cfg.i18n.error, true );
				if ( ! auction ) {
					self.lastFetch = 0;
					self.refresh();
				}
			}
		} ).catch( function () {
			self.say( cfg.i18n.error, true );
		} ).then( function () {
			self.busy = false;
			submit.disabled = false;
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

	// Shared with add-ons (same nonce handling).
	window.bidfxRequest = request;

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
