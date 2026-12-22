/* global FFBOOKING_CONFIG */
( function () {
	'use strict';

	var config = window.FFBOOKING_CONFIG || {};
	var i18n = config.i18n || {};
	var session = null;
	var sessionPromise = null;

	// Monats- und Wochentagsnamen kommen uebersetzt aus WordPress. Die Listen hier sind nur der Rueckfall.
	var MONTHS = config.months || [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ];
	var MONTHS_SHORT = config.monthsShort || [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];
	var DAYS_SHORT = config.weekdaysShort || [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ];
	var DAYS_LONG = config.weekdays || [ 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ];

	/**
	 * Uebersetzten Text holen, mit englischem Rueckfall.
	 */
	function t( key, fallback ) {
		return i18n[ key ] || fallback;
	}

	/**
	 * Platzhalter wie %s, %d, %1$s oder %2$d ersetzen.
	 */
	function format( template, args ) {
		var next = 0;
		return String( template ).replace( /%(\d+\$)?[sd]/g, function ( match, position ) {
			var index = position ? parseInt( position, 10 ) - 1 : next++;
			return undefined === args[ index ] ? '' : String( args[ index ] );
		} );
	}

	/**
	 * Uhrzeit eines Slots fuer Knopf und Zusammenfassung.
	 * Mit der Einstellung "Uhrzeit mit Ende" steht dort etwa 11:00–11:45.
	 */
	function slotText( slot ) {
		if ( config.showEnd && slot.end_label ) {
			return format( t( 'timeRange', '%1$s–%2$s' ), [ slot.label, slot.end_label ] );
		}
		return slot.label;
	}

	// Schluessel aus den Mail-Links. Die Seite hat sie schon in data-Attributen, in der Adresse
	// koennten Analyse-Skripte des Themes sie mitlesen.
	var LINK_KEYS = [ 'ffbooking_cancel', 'ffb_cancel', 'ffbooking_reschedule', 'ffbooking_operator_cancel' ];

	/**
	 * Nimmt die Schluessel aus der Adresszeile, ohne die Seite neu zu laden. Andere Parameter bleiben.
	 */
	function hideLinkKeys() {
		if ( ! window.history || ! window.history.replaceState || 'function' !== typeof window.URL ) {
			return;
		}
		try {
			var url = new URL( window.location.href );
			var changed = false;
			LINK_KEYS.forEach( function ( key ) {
				if ( url.searchParams.has( key ) ) {
					url.searchParams.delete( key );
					changed = true;
				}
			} );
			if ( changed ) {
				window.history.replaceState( window.history.state, '', url.pathname + url.search + url.hash );
			}
		} catch ( e ) {
			// Ohne URL-Unterstuetzung bleibt die Adresse, wie sie ist.
		}
	}

	hideLinkKeys();

	/**
	 * Adresse eines Endpunkts. Bei einfachen Permalinks steht die Route schon als ?rest_route=… in
	 * config.root. Ein zweites ? wuerde WordPress als Teil der Route lesen, darum dann &.
	 */
	function apiUrl( path ) {
		var root = String( config.root || '' );
		if ( -1 !== root.indexOf( '?' ) ) {
			path = path.replace( '?', '&' );
		}
		return root + path;
	}

	function api( path, options ) {
		return fetch( apiUrl( path ), options ).then( function ( response ) {
			return response.json().catch( function () {
				// Keine JSON-Antwort, etwa eine Fehlerseite des Hostings oder einer Firewall.
				return null;
			} ).then( function ( body ) {
				if ( ! response.ok || ! body ) {
					var error = new Error( ( body && body.message ) || t( 'genericError', 'Something went wrong.' ) );
					error.code = body && body.code;
					throw error;
				}
				return body;
			} );
		}, function () {
			// Netzfehler: keine technische Meldung des Browsers zeigen.
			throw new Error( t( 'genericError', 'Something went wrong.' ) );
		} );
	}

	function getSession() {
		if ( session ) {
			return Promise.resolve( session );
		}
		if ( ! sessionPromise ) {
			sessionPromise = api( '/session', { credentials: 'same-origin' } ).then( function ( data ) {
				session = data;
				return session;
			}, function ( error ) {
				// Nach einem Fehler holt die naechste Aktion eine neue Sitzung, statt am alten Fehler haengen zu bleiben.
				sessionPromise = null;
				throw error;
			} );
		}
		return sessionPromise;
	}

	/**
	 * Schickt eine Anfrage mit dem Formular-Token. Ist das Token abgelaufen (die Seite stand lange offen),
	 * holt die Funktion still ein neues und wiederholt die Anfrage genau einmal. Die Eingaben bleiben stehen.
	 *
	 * @param {Function} send Bekommt die Sitzung und liefert das Promise der Anfrage.
	 * @param {number}   wait Millisekunden bis zur Wiederholung. Der Server nimmt ein ganz frisches Token beim Buchen nicht an.
	 */
	function withSession( send, wait ) {
		return getSession().then( send ).catch( function ( error ) {
			if ( 'ffbooking_expired' !== error.code && 'ffbooking_token' !== error.code ) {
				throw error;
			}
			session = null;
			sessionPromise = null;
			return getSession().then( function ( data ) {
				return new Promise( function ( resolve ) {
					window.setTimeout( function () {
						resolve( data );
					}, wait || 0 );
				} );
			} ).then( send );
		} );
	}

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text && null !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function parseDate( value ) {
		var parts = value.split( '-' );
		return new Date( Number( parts[ 0 ] ), Number( parts[ 1 ] ) - 1, Number( parts[ 2 ] ) );
	}

	function longDate( value ) {
		var date = parseDate( value );
		return format( t( 'longDate', '%1$s, %3$s %2$d' ), [ DAYS_LONG[ date.getDay() ], date.getDate(), MONTHS[ date.getMonth() ] ] );
	}

	// Kennung aus dem Anzeigenlink: erst die Adresse dieser Seite, sonst der Wert, den sich
	// der Tab auf einer frueheren Seite gemerkt hat. Bereinigt wird auf dem Server.
	function campaign() {
		var result = { source: '', content: '' };
		if ( ! config.utm ) {
			return result;
		}
		try {
			var params = new URLSearchParams( window.location.search );
			result.source = params.get( 'utm_source' ) || '';
			result.content = params.get( 'utm_content' ) || '';
			if ( ! result.source && ! result.content && config.utmKey ) {
				var stored = JSON.parse( window.sessionStorage.getItem( config.utmKey ) || '{}' );
				result.source = 'string' === typeof stored.source ? stored.source : '';
				result.content = 'string' === typeof stored.content ? stored.content : '';
			}
		} catch ( e ) {
			// Ohne URLSearchParams oder mit gesperrtem Speicher bleibt die Herkunft wie im Shortcode.
		}
		result.source = result.source.slice( 0, 100 );
		result.content = result.content.slice( 0, 100 );
		return result;
	}

	function Widget( root ) {
		this.root = root;
		this.slug = root.getAttribute( 'data-event' ) || '';
		this.days = parseInt( root.getAttribute( 'data-days' ), 10 ) || 45;
		this.quelle = root.getAttribute( 'data-quelle' ) || '';
		// Vorschau aus dem Backend: zeigt alles wie fuer Kund*innen, bucht aber nichts.
		this.preview = '1' === root.getAttribute( 'data-preview' );
		// Verschieben: Schluessel aus dem Mail-Link. Name, E-Mail und Antworten bleiben auf dem Server.
		this.reschedule = root.getAttribute( 'data-reschedule' ) || '';
		this.data = null;
		this.selectedDate = null;
		this.selectedSlot = null;
	}

	Widget.prototype.load = function ( slug ) {
		var self = this;

		if ( slug ) {
			this.slug = slug;
		}
		if ( ! this.slug ) {
			return;
		}

		this.root.hidden = false;
		this.root.innerHTML = '';
		this.root.appendChild( el( 'div', 'ffb-loading', t( 'loading', 'Loading appointments …' ) ) );

		var path = '/slots?event=' + encodeURIComponent( this.slug ) + '&days=' + this.days;
		var options = { headers: {} };

		if ( this.reschedule ) {
			// Der Schluessel geht als Header mit, nicht in der Adresse. Dort landet er sonst in Server-Logs.
			// move=1 haelt die Antwort in einem Zwischenspeicher getrennt von der normalen Terminliste.
			path += '&move=1';
			options.headers[ 'X-FFB-Reschedule' ] = this.reschedule;
		}

		if ( this.preview ) {
			path += '&preview=1';
			options.credentials = 'same-origin';
			options.headers[ 'X-WP-Nonce' ] = config.nonce || '';
		} else {
			getSession().catch( function () {} );
		}

		api( path, options )
			.then( function ( data ) {
				self.data = data;
				self.selectedDate = data.days.length ? data.days[ 0 ].date : null;
				self.selectedSlot = null;
				self.render();
			} )
			.catch( function ( error ) {
				self.root.innerHTML = '';
				var box = el( 'div', 'ffb-message ffb-message--error', error.message );
				box.setAttribute( 'role', 'alert' );
				self.root.appendChild( box );
			} );
	};

	/**
	 * Baut das Widget neu auf.
	 *
	 * @param {string} focus 'day' oder 'slot', wenn eine Wahl im Widget den Neuaufbau ausgeloest hat.
	 *                       Dann steht der Fokus danach wieder auf dem gewaehlten Knopf. Leer beim ersten Laden.
	 */
	Widget.prototype.render = function ( focus ) {
		var self = this;
		var data = this.data;
		var oldDays = this.root.querySelector( '.ffb-days' );
		var scrollLeft = oldDays ? oldDays.scrollLeft : 0;

		this.root.innerHTML = '';

		var head = el( 'div', 'ffb-head' );
		head.appendChild( el( 'h3', 'ffb-head__title', data.event.title ) );

		var meta = el( 'p', 'ffb-head__meta' );
		meta.appendChild( el( 'span', 'ffb-chip', format( t( 'minutes', '%d minutes' ), [ data.event.duration ] ) ) );
		if ( 'meet' === data.event.location ) {
			meta.appendChild( el( 'span', 'ffb-chip', t( 'meet', 'Google Meet' ) ) );
		} else if ( 'phone' === data.event.location ) {
			meta.appendChild( el( 'span', 'ffb-chip', t( 'phone', 'Phone' ) ) );
		}
		// Alle Unterstriche, etwa America/Argentina/Buenos_Aires oder America/Port_of_Spain.
		meta.appendChild( el( 'span', 'ffb-chip', data.timezone.replace( /_/g, ' ' ) ) );
		head.appendChild( meta );

		if ( data.event.description ) {
			var desc = el( 'div', 'ffb-head__desc' );
			desc.innerHTML = data.event.description;
			head.appendChild( desc );
		}

		this.root.appendChild( head );

		if ( ! data.days.length ) {
			var none = el( 'div', 'ffb-message', t( 'noSlots', 'No appointments are available right now. Send me an email and we will find one.' ) );
			none.setAttribute( 'role', 'status' );
			this.root.appendChild( none );
			return;
		}

		var picker = el( 'div', 'ffb-picker' );

		var dayList = el( 'div', 'ffb-days' );
		data.days.forEach( function ( day ) {
			var date = parseDate( day.date );
			var count = day.slots.length;
			var button = el( 'button', 'ffb-day' );
			button.type = 'button';
			button.setAttribute( 'data-date', day.date );
			button.setAttribute( 'aria-pressed', day.date === self.selectedDate ? 'true' : 'false' );
			if ( day.date === self.selectedDate ) {
				button.classList.add( 'is-active' );
			}
			button.appendChild( el( 'span', 'ffb-day__weekday', DAYS_SHORT[ date.getDay() ] ) );
			button.appendChild( el( 'span', 'ffb-day__num', String( date.getDate() ) ) );
			button.appendChild( el( 'span', 'ffb-day__month', MONTHS_SHORT[ date.getMonth() ] ) );
			button.appendChild( el( 'span', 'ffb-day__count', format( 1 === count ? t( 'slotOne', '%d slot' ) : t( 'slotMany', '%d slots' ), [ count ] ) ) );
			button.addEventListener( 'click', function () {
				self.selectedDate = day.date;
				self.selectedSlot = null;
				self.render( 'day' );
			} );
			dayList.appendChild( button );
		} );

		// Knoepfe links und rechts der Tagesleiste. Am PC hat nicht jede Maus seitliches Scrollen,
		// ohne Knoepfe saehe man dort nur die ersten Tage. Am Handy blendet das CSS sie aus, dort wird gewischt.
		var dayNav = el( 'div', 'ffb-days-nav' );
		var prevDays = this.dayNavButton( 'prev', t( 'earlierDays', 'Earlier days' ), '‹', dayList );
		var nextDays = this.dayNavButton( 'next', t( 'laterDays', 'Later days' ), '›', dayList );
		dayNav.appendChild( prevDays );
		dayNav.appendChild( dayList );
		dayNav.appendChild( nextDays );
		picker.appendChild( dayNav );

		var updateDayNav = function () {
			self.updateDayNav( dayList, prevDays, nextDays );
		};
		dayList.addEventListener( 'scroll', updateDayNav, { passive: true } );
		// Neu pruefen, wenn sich die Breite aendert: Fenster gedreht oder Widget erst spaeter sichtbar.
		if ( this.dayNavObserver ) {
			this.dayNavObserver.disconnect();
			this.dayNavObserver = null;
		}
		if ( 'function' === typeof window.ResizeObserver ) {
			this.dayNavObserver = new window.ResizeObserver( updateDayNav );
			this.dayNavObserver.observe( dayList );
		} else {
			this.onDayNavResize = updateDayNav;
			if ( ! this.dayNavResizeBound ) {
				// Nur einmal je Widget. Die Leiste wird bei jedem Klick neu gebaut, die Funktion zeigt immer auf die aktuelle.
				this.dayNavResizeBound = true;
				window.addEventListener( 'resize', function () {
					self.onDayNavResize();
				} );
			}
		}

		var current = data.days.filter( function ( day ) {
			return day.date === self.selectedDate;
		} )[ 0 ];

		if ( current ) {
			var slotBox = el( 'div', 'ffb-slots' );
			slotBox.appendChild( el( 'p', 'ffb-slots__label', longDate( current.date ) ) );

			var grid = el( 'div', config.showEnd ? 'ffb-slots__grid ffb-slots__grid--range' : 'ffb-slots__grid' );
			current.slots.forEach( function ( slot ) {
				var button = el( 'button', 'ffb-slot', slotText( slot ) );
				var chosen = !! ( self.selectedSlot && self.selectedSlot.start === slot.start );
				button.type = 'button';
				button.setAttribute( 'data-start', slot.start );
				button.setAttribute( 'aria-pressed', chosen ? 'true' : 'false' );
				if ( chosen ) {
					button.classList.add( 'is-active' );
				}
				button.addEventListener( 'click', function () {
					self.selectedSlot = slot;
					self.render( 'slot' );
					var form = self.root.querySelector( '.ffb-form' );
					if ( form ) {
						form.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
						// Weiter im ersten Feld. Gibt es keins (Verschieben ohne offene Fragen), bleibt der Fokus auf der Uhrzeit.
						var first = form.querySelector( '.ffb-field__input' );
						if ( first ) {
							first.focus( { preventScroll: true } );
						}
					}
				} );
				grid.appendChild( button );
			} );

			slotBox.appendChild( grid );
			picker.appendChild( slotBox );
		}

		this.root.appendChild( picker );

		if ( this.selectedSlot ) {
			this.root.appendChild( this.buildForm() );
		}

		// Die Tagesleiste bleibt an ihrer Stelle, statt nach jedem Klick an den Anfang zu springen.
		dayList.scrollLeft = scrollLeft;
		updateDayNav();

		// Der Knopf, der den Neuaufbau ausgeloest hat, ist ersetzt. Der Fokus geht auf den neuen.
		var target = null;
		if ( 'day' === focus ) {
			target = dayList.querySelector( '.ffb-day.is-active' );
		} else if ( 'slot' === focus ) {
			target = picker.querySelector( '.ffb-slot.is-active' );
		}
		if ( target ) {
			target.focus( { preventScroll: true } );
		}
	};

	/**
	 * Knopf, der die Tagesleiste um etwa eine sichtbare Breite weiterschiebt.
	 *
	 * @param {string}      direction 'prev' oder 'next'.
	 * @param {string}      label     Name fuer Screenreader.
	 * @param {string}      symbol    Sichtbares Zeichen.
	 * @param {HTMLElement} dayList   Die Tagesleiste.
	 */
	Widget.prototype.dayNavButton = function ( direction, label, symbol, dayList ) {
		var button = el( 'button', 'ffb-days-nav__btn ffb-days-nav__btn--' + direction );
		button.type = 'button';
		button.setAttribute( 'aria-label', label );
		var icon = el( 'span', 'ffb-days-nav__icon', symbol );
		icon.setAttribute( 'aria-hidden', 'true' );
		button.appendChild( icon );
		button.addEventListener( 'click', function () {
			// aria-disabled statt disabled: Ein gesperrter Knopf verliert den Fokus, dieser behaelt ihn.
			if ( 'true' === button.getAttribute( 'aria-disabled' ) ) {
				return;
			}
			var rtl = window.getComputedStyle && 'rtl' === window.getComputedStyle( dayList ).direction;
			var step = Math.max( dayList.clientWidth - 90, 90 ) * ( 'prev' === direction ? -1 : 1 ) * ( rtl ? -1 : 1 );
			var still = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
			if ( 'function' === typeof dayList.scrollBy ) {
				dayList.scrollBy( { left: step, behavior: still ? 'auto' : 'smooth' } );
			} else {
				dayList.scrollLeft += step;
			}
		} );
		return button;
	};

	/**
	 * Zeigt die Knoepfe nur, wenn nicht alle Tage hineinpassen, und sperrt den Knopf,
	 * in dessen Richtung es nichts mehr gibt.
	 */
	Widget.prototype.updateDayNav = function ( dayList, prevDays, nextDays ) {
		var overflow = dayList.scrollWidth - dayList.clientWidth;
		var nav = dayList.parentNode;
		if ( overflow <= 1 ) {
			nav.classList.remove( 'has-overflow' );
			prevDays.hidden = true;
			nextDays.hidden = true;
			return;
		}
		nav.classList.add( 'has-overflow' );
		prevDays.hidden = false;
		nextDays.hidden = false;
		// Bei Schrift von rechts nach links zaehlt scrollLeft ins Negative.
		var position = Math.abs( dayList.scrollLeft );
		// 6 px Spielraum: Die Leiste hat 4 px Innenabstand, damit der Fokusrahmen nicht abgeschnitten wird.
		prevDays.setAttribute( 'aria-disabled', position <= 6 ? 'true' : 'false' );
		nextDays.setAttribute( 'aria-disabled', position >= overflow - 6 ? 'true' : 'false' );
	};

	Widget.prototype.buildForm = function () {
		var self = this;
		var data = this.data;

		var form = el( 'form', 'ffb-form' );
		form.noValidate = true;

		// Terminart, die erst bestaetigt wird: Die Zeit ist ein Wunsch, noch kein Termin.
		var request = ! this.reschedule && data.event.requires_approval;

		var summary = el( 'div', 'ffb-summary' );
		summary.appendChild( el( 'span', 'ffb-summary__label', request ? t( 'yourRequest', 'Your preferred time' ) : t( 'yourAppointment', 'Your appointment' ) ) );
		summary.appendChild( el( 'strong', 'ffb-summary__value', format( t( 'summary', '%1$s, %2$s' ), [ longDate( this.selectedDate ), slotText( this.selectedSlot ) ] ) ) );
		form.appendChild( summary );

		if ( this.reschedule ) {
			// Nur Fragen, auf die es noch keine Antwort gibt. Bekannte Antworten uebernimmt der Server.
			var ask = ( data.reschedule && data.reschedule.ask ) || [];
			var open = data.event.questions.filter( function ( question ) {
				return -1 !== ask.indexOf( question.key );
			} );
			if ( open.length ) {
				form.appendChild( el( 'p', 'ffb-form__intro', t( 'moveIntro', 'Please answer these questions for the new appointment type.' ) ) );
			}
			open.forEach( function ( question ) {
				form.appendChild( field( question.type, 'answers[' + question.key + ']', question.label, !! question.required ) );
			} );
		} else {
			form.appendChild( field( 'text', 'name', t( 'name', 'Name' ), true ) );
			form.appendChild( field( 'email', 'email', t( 'email', 'Email' ), true ) );
			form.appendChild( field( 'tel', 'phone', t( 'phoneOptional', 'Phone (optional)' ), false ) );

			data.event.questions.forEach( function ( question ) {
				form.appendChild( field( question.type, 'answers[' + question.key + ']', question.label, !! question.required ) );
			} );
		}

		// Honeypot. Der Name bleibt, der Server prueft ihn. Die data-Attribute halten Passwortmanager
		// (LastPass, 1Password, Bitwarden) davon ab, das Feld auszufuellen und so die Buchung zu sperren.
		var trap = el( 'div', 'ffb-trap' );
		trap.setAttribute( 'aria-hidden', 'true' );
		var trapInput = el( 'input' );
		trapInput.type = 'text';
		trapInput.name = 'website_url';
		trapInput.tabIndex = -1;
		trapInput.setAttribute( 'autocomplete', 'off' );
		trapInput.setAttribute( 'aria-hidden', 'true' );
		trapInput.setAttribute( 'data-lpignore', 'true' );
		trapInput.setAttribute( 'data-1p-ignore', '' );
		trapInput.setAttribute( 'data-bwignore', '' );
		trap.appendChild( trapInput );
		form.appendChild( trap );

		if ( this.reschedule ) {
			return this.finishMoveForm( form, trap );
		}

		var consentRow = el( 'label', 'ffb-consent' );
		var consentBox = el( 'input' );
		consentBox.type = 'checkbox';
		consentBox.name = 'consent';
		consentBox.setAttribute( 'aria-required', 'true' );
		consentRow.appendChild( consentBox );

		var consentText = el( 'span' );
		consentText.textContent = config.consentText || t( 'consentFallback', 'I agree to the processing of my data.' );
		if ( config.privacyUrl ) {
			consentText.appendChild( document.createTextNode( ' ' ) );
			var link = el( 'a', null, t( 'privacyPolicy', 'Privacy policy' ) );
			link.href = config.privacyUrl;
			link.target = '_blank';
			link.rel = 'noopener';
			consentText.appendChild( link );
		}
		consentRow.appendChild( consentText );
		form.appendChild( consentRow );

		if ( request ) {
			form.appendChild( el( 'p', 'ffb-form__request', t( 'requestNote', 'This is a request. The appointment is only fixed once I confirm it. You will get an email about it.' ) ) );
		}

		// Terminarten mit Anfrage nennen den Knopf anders. Das Feld fehlt bei allen anderen.
		var submit = el( 'button', 'ffb-btn ffb-btn--primary', this.submitLabel() );
		submit.type = 'submit';
		if ( this.preview ) {
			submit.disabled = true;
			submit.textContent = t( 'previewSubmit', 'Preview: booking is switched off' );
		}
		form.appendChild( submit );

		var message = messageBox();
		form.appendChild( message );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( self.preview ) {
				return;
			}
			self.submit( form, submit, message );
		} );

		return form;
	};

	// Beschriftung des Knopfs im Buchungsformular.
	Widget.prototype.submitLabel = function () {
		return this.data.event.requires_approval ? t( 'requestSubmit', 'Request appointment' ) : t( 'submit', 'Book appointment' );
	};

	Widget.prototype.finishMoveForm = function ( form ) {
		var self = this;
		var submit = el( 'button', 'ffb-btn ffb-btn--primary', t( 'moveSubmit', 'Move appointment' ) );
		submit.type = 'submit';
		form.appendChild( submit );

		var message = messageBox();
		form.appendChild( message );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			self.submitMove( form, submit, message );
		} );

		return form;
	};

	Widget.prototype.submitMove = function ( form, submit, message ) {
		var self = this;
		var answers = {};
		var missing = null;

		Array.prototype.forEach.call( form.querySelectorAll( '.ffb-field__input' ), function ( input ) {
			var value = input.value.trim();
			var empty = !! input.getAttribute( 'data-required' ) && ! value;
			input.classList.toggle( 'has-error', empty );
			markInvalid( input, message, empty );
			if ( empty && ! missing ) {
				missing = input;
			}
			var match = input.name.match( /^answers\[(.+)\]$/ );
			if ( match ) {
				answers[ match[ 1 ] ] = value;
			}
		} );

		if ( missing ) {
			showMessage( message, t( 'fillRequired', 'Please fill in the required fields.' ), true );
			missing.focus();
			return;
		}

		submit.disabled = true;
		submit.textContent = t( 'moving', 'Moving …' );
		message.hidden = true;

		withSession( function ( data ) {
			return api( '/reschedule', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					reschedule_token: self.reschedule,
					event: self.slug,
					start: self.selectedSlot.start,
					answers: answers,
					website_url: form.querySelector( 'input[name="website_url"]' ).value,
					token: data.token,
					issued: data.issued
				} )
			} );
		} )
			.then( function ( result ) {
				self.renderMoved( result );
			} )
			.catch( function ( error ) {
				submit.disabled = false;
				submit.textContent = t( 'moveSubmit', 'Move appointment' );
				showMessage( message, error.message, true );

				if ( 'ffbooking_slot_gone' === error.code || 'ffbooking_taken' === error.code ) {
					window.setTimeout( function () {
						self.load();
					}, 2500 );
				}
			} );
	};

	Widget.prototype.renderMoved = function ( result ) {
		var page = this.root.closest( '.ffb-reschedule' );
		var switcher = page ? page.querySelector( '.ffb-switch' ) : null;
		if ( switcher ) {
			switcher.remove();
		}
		// Der Kasten oben nennt den alten Termin und bittet um eine neue Zeit. Beides gilt jetzt nicht mehr.
		removeAsk( page );

		this.root.innerHTML = '';
		var box = el( 'div', 'ffb-success' );
		box.setAttribute( 'role', 'status' );
		box.tabIndex = -1;
		box.appendChild( el( 'h3', 'ffb-success__title', t( 'moveTitle', 'Your appointment has been moved.' ) ) );
		box.appendChild( el( 'p', 'ffb-success__when', result.title + ', ' + result.when ) );
		// Die Meldung des Servers beginnt mit demselben Satz wie die Ueberschrift, darum hier nur der zweite Teil.
		box.appendChild( el( 'p', null, t( 'moveMail', 'You will get an email with the new time shortly.' ) ) );
		if ( result.meet_url ) {
			var link = el( 'a', 'ffb-btn ffb-btn--primary', t( 'toVideoCall', 'Join video call' ) );
			link.href = result.meet_url;
			link.target = '_blank';
			link.rel = 'noopener';
			box.appendChild( link );
		}
		this.root.appendChild( box );
		// Der Knopf, der eben den Fokus hatte, ist weg. Der Fokus geht auf die Meldung.
		box.focus( { preventScroll: true } );
		this.root.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	};

	function field( type, name, label, required ) {
		var row = el( 'div', 'ffb-field' );
		var id = 'ffb-' + name.replace( /[^a-z0-9]+/gi, '-' ) + '-' + Math.random().toString( 36 ).substring( 2, 7 );

		var labelNode = el( 'label', 'ffb-field__label', label + ( required ? ' *' : '' ) );
		labelNode.setAttribute( 'for', id );
		row.appendChild( labelNode );

		var input;
		if ( 'textarea' === type ) {
			input = el( 'textarea', 'ffb-field__input' );
			input.rows = 4;
		} else {
			input = el( 'input', 'ffb-field__input' );
			input.type = 'tel' === type || 'url' === type || 'email' === type ? type : 'text';
		}

		input.id = id;
		input.name = name;
		if ( required ) {
			// Kein natives required: Die Pruefung beim Absenden bleibt die eigene, mit eigener Meldung.
			input.setAttribute( 'data-required', '1' );
			input.setAttribute( 'aria-required', 'true' );
		}
		row.appendChild( input );

		return row;
	}

	/**
	 * Markiert ein Feld fuer Screenreader als fehlerhaft und verknuepft es mit der Meldung, oder nimmt beides weg.
	 */
	function markInvalid( input, message, invalid ) {
		if ( invalid ) {
			input.setAttribute( 'aria-invalid', 'true' );
			input.setAttribute( 'aria-describedby', message.id );
		} else {
			input.removeAttribute( 'aria-invalid' );
			input.removeAttribute( 'aria-describedby' );
		}
	}

	/**
	 * Leerer Meldungskasten unter einem Formular. Die id braucht aria-describedby der Fehlerfelder.
	 */
	function messageBox() {
		var message = el( 'div', 'ffb-message' );
		message.id = 'ffb-message-' + Math.random().toString( 36 ).substring( 2, 9 );
		message.setAttribute( 'role', 'status' );
		message.hidden = true;
		return message;
	}

	Widget.prototype.submit = function ( form, submit, message ) {
		var self = this;

		var answers = {};
		var utm = campaign();
		var payload = {
			event: this.slug,
			start: this.selectedSlot.start,
			name: '',
			email: '',
			phone: '',
			consent: form.querySelector( 'input[name="consent"]' ).checked ? 1 : 0,
			source: this.quelle,
			utm_source: utm.source,
			utm_content: utm.content,
			website_url: form.querySelector( 'input[name="website_url"]' ).value
		};

		var missing = null;
		Array.prototype.forEach.call( form.querySelectorAll( '.ffb-field__input' ), function ( input ) {
			var value = input.value.trim();
			var empty = !! input.getAttribute( 'data-required' ) && ! value;

			input.classList.toggle( 'has-error', empty );
			markInvalid( input, message, empty );
			if ( empty && ! missing ) {
				missing = input;
			}

			var match = input.name.match( /^answers\[(.+)\]$/ );
			if ( match ) {
				answers[ match[ 1 ] ] = value;
			} else {
				payload[ input.name ] = value;
			}
		} );

		payload.answers = answers;

		var consentBox = form.querySelector( 'input[name="consent"]' );
		markInvalid( consentBox, message, false );

		if ( missing ) {
			showMessage( message, t( 'fillRequired', 'Please fill in the required fields.' ), true );
			missing.focus();
			return;
		}

		if ( ! payload.consent ) {
			markInvalid( consentBox, message, true );
			showMessage( message, t( 'consentRequired', 'Without your consent to data processing I cannot set up the appointment.' ), true );
			consentBox.focus();
			return;
		}

		submit.disabled = true;
		submit.textContent = this.data.event.requires_approval ? t( 'requesting', 'Sending request …' ) : t( 'booking', 'Booking …' );
		message.hidden = true;

		// 3,5 Sekunden vor einer Wiederholung: Ein Token juenger als 3 Sekunden lehnt der Server beim Buchen ab.
		withSession( function ( data ) {
			payload.token = data.token;
			payload.issued = data.issued;

			return api( '/book', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( payload )
			} );
		}, 3500 )
			.then( function ( result ) {
				self.renderSuccess( result );
			} )
			.catch( function ( error ) {
				submit.disabled = false;
				submit.textContent = self.submitLabel();
				showMessage( message, error.message, true );

				if ( 'ffbooking_slot_gone' === error.code || 'ffbooking_taken' === error.code ) {
					window.setTimeout( function () {
						self.load();
					}, 2500 );
				}
			} );
	};

	Widget.prototype.renderSuccess = function ( result ) {
		this.root.innerHTML = '';

		var box = el( 'div', 'ffb-success' );
		box.setAttribute( 'role', 'status' );
		box.tabIndex = -1;

		if ( result.request ) {
			// Anfrage: noch kein Termin, also weder Video-Link noch der Satz zur Kalenderdatei.
			box.appendChild( el( 'h3', 'ffb-success__title', t( 'requestTitle', 'Your request has arrived.' ) ) );
			box.appendChild( el( 'p', 'ffb-success__when', result.when ) );
			box.appendChild( el( 'p', null, format( t( 'requestMail', 'The appointment is not confirmed yet. You get an answer by %1$s at the latest, sent to %2$s.' ), [ result.deadline, result.email ] ) ) );
			this.showSuccess( box );
			return;
		}

		box.appendChild( el( 'h3', 'ffb-success__title', t( 'successTitle', 'Your appointment is booked.' ) ) );
		// "when" kommt fertig formatiert vom Server, inklusive Uhrzeit.
		box.appendChild( el( 'p', 'ffb-success__when', result.when ) );
		box.appendChild( el( 'p', null, format( t( 'successMail', 'I have sent a confirmation to %s, with a calendar file to add the appointment.' ), [ result.email ] ) ) );

		if ( result.meet_url ) {
			var link = el( 'a', 'ffb-btn ffb-btn--primary', t( 'toVideoCall', 'Join video call' ) );
			link.href = result.meet_url;
			link.target = '_blank';
			link.rel = 'noopener';
			box.appendChild( link );
		} else if ( 'phone' === result.location ) {
			box.appendChild( el( 'p', null, t( 'willCall', 'I will call you at the agreed time.' ) ) );
		}

		this.showSuccess( box );
	};

	Widget.prototype.showSuccess = function ( box ) {
		this.root.appendChild( box );
		// Das Formular mit dem Fokus ist weg. Der Fokus geht auf die Bestaetigung, Screenreader lesen sie vor.
		box.focus( { preventScroll: true } );
		this.root.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	};

	// Fehler meldet der Kasten sofort (alert), Erfolg hoeflich (status).
	function showMessage( node, text, isError ) {
		node.setAttribute( 'role', isError ? 'alert' : 'status' );
		node.textContent = text;
		node.className = 'ffb-message' + ( isError ? ' ffb-message--error' : ' ffb-message--ok' );
		node.hidden = false;
	}

	// Nimmt Frage oder Hinweis weg, sobald die Sache erledigt ist. Sonst steht ueber "Der Termin ist abgesagt"
	// noch "Soll ich den Termin absagen?".
	function removeAsk( scope ) {
		if ( ! scope ) {
			return;
		}
		Array.prototype.forEach.call( scope.querySelectorAll( '[data-ffb-ask]' ), function ( node ) {
			node.remove();
		} );
	}

	function initCancel( box ) {
		var button = box.querySelector( '[data-ffb-cancel-confirm]' );
		var message = box.querySelector( '[data-ffb-cancel-message]' );
		var after = box.querySelector( '[data-ffb-after]' );

		if ( ! button ) {
			return;
		}

		var label = button.textContent;
		// "r-" vor dem Schluessel: Hier wird eine Anfrage zurueckgezogen, kein Termin abgesagt.
		var withdraw = 0 === String( box.getAttribute( 'data-token' ) ).indexOf( 'r-' );

		getSession().catch( function () {} );

		button.addEventListener( 'click', function () {
			button.disabled = true;
			button.textContent = withdraw ? t( 'withdrawing', 'Withdrawing …' ) : t( 'cancelling', 'Cancelling …' );

			withSession( function ( data ) {
				return api( '/cancel', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						cancel_token: box.getAttribute( 'data-token' ),
						token: data.token,
						issued: data.issued
					} )
				} );
			} )
				.then( function ( result ) {
					button.remove();
					removeAsk( box );
					showMessage( message, result.message, false );
					if ( after ) {
						after.hidden = false;
					}
				} )
				.catch( function ( error ) {
					button.disabled = false;
					button.textContent = label || t( 'cancelConfirm', 'Yes, cancel appointment' );
					showMessage( message, error.message, true );
				} );
		} );
	}

	function initOperatorCancel( box ) {
		var button = box.querySelector( '[data-ffb-operator-confirm]' );
		var text = box.querySelector( '[data-ffb-operator-message]' );
		var message = box.querySelector( '[data-ffb-cancel-message]' );

		if ( ! button ) {
			return;
		}

		var label = button.textContent;
		getSession().catch( function () {} );

		button.addEventListener( 'click', function () {
			button.disabled = true;
			button.textContent = t( 'opCancelling', 'Cancelling …' );

			withSession( function ( data ) {
				return api( '/operator-cancel', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						operator_token: box.getAttribute( 'data-token' ),
						message: text ? text.value : '',
						token: data.token,
						issued: data.issued
					} )
				} );
			} )
				.then( function ( result ) {
					button.remove();
					if ( text && text.closest( '.ffb-field' ) ) {
						text.closest( '.ffb-field' ).remove();
					}
					removeAsk( box );
					showMessage( message, result.message, false );
				} )
				.catch( function ( error ) {
					button.disabled = false;
					button.textContent = label;
					showMessage( message, error.message, true );
				} );
		} );
	}

	/**
	 * Holt den Kalender nach der Wahl einer Terminart ins Bild.
	 *
	 * Am Handy liegt er unter den Karten und oft ausserhalb des Bildschirms.
	 * Steht sein oberer Rand schon gut sichtbar im Fenster, bleibt die Seite stehen.
	 */
	function revealWidget( target ) {
		var top = target.getBoundingClientRect().top;
		if ( top >= 0 && top < window.innerHeight * 0.5 ) {
			return;
		}
		var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		target.scrollIntoView( { behavior: reduce ? 'auto' : 'smooth', block: 'start' } );
	}

	function boot() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-ffb-widget]' ), function ( node ) {
			var widget = new Widget( node );
			node.ffbWidget = widget;
			if ( node.getAttribute( 'data-event' ) ) {
				widget.load();
			}
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-ffb-pick]' ), function ( button ) {
			button.addEventListener( 'click', function () {
				var wrapper = button.closest( '.ffb-chooser' );
				var target = wrapper ? wrapper.querySelector( '[data-ffb-widget]' ) : null;
				if ( ! target || ! target.ffbWidget ) {
					return;
				}
				Array.prototype.forEach.call( wrapper.querySelectorAll( '[data-ffb-pick]' ), function ( other ) {
					other.classList.toggle( 'is-active', other === button );
					other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
				} );
				target.ffbWidget.load( button.getAttribute( 'data-ffb-pick' ) );
				revealWidget( target );
			} );
		} );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-ffb-cancel]' ), initCancel );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-ffb-operator-cancel]' ), initOperatorCancel );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
