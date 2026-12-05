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

	function api( path, options ) {
		return fetch( config.root + path, options ).then( function ( response ) {
			return response.json().then( function ( body ) {
				if ( ! response.ok ) {
					var error = new Error( ( body && body.message ) || t( 'genericError', 'Something went wrong.' ) );
					error.code = body && body.code;
					throw error;
				}
				return body;
			} );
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
			} );
		}
		return sessionPromise;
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
		var options;

		if ( this.reschedule ) {
			path += '&reschedule=' + encodeURIComponent( this.reschedule );
		}

		if ( this.preview ) {
			path += '&preview=1';
			options = { credentials: 'same-origin', headers: { 'X-WP-Nonce': config.nonce || '' } };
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
				self.root.appendChild( el( 'div', 'ffb-message ffb-message--error', error.message ) );
			} );
	};

	Widget.prototype.render = function () {
		var self = this;
		var data = this.data;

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
		meta.appendChild( el( 'span', 'ffb-chip', data.timezone.replace( '_', ' ' ) ) );
		head.appendChild( meta );

		if ( data.event.description ) {
			var desc = el( 'div', 'ffb-head__desc' );
			desc.innerHTML = data.event.description;
			head.appendChild( desc );
		}

		this.root.appendChild( head );

		if ( ! data.days.length ) {
			this.root.appendChild( el( 'div', 'ffb-message', t( 'noSlots', 'No appointments are available right now. Send me an email and we will find one.' ) ) );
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
				self.render();
			} );
			dayList.appendChild( button );
		} );
		picker.appendChild( dayList );

		var current = data.days.filter( function ( day ) {
			return day.date === self.selectedDate;
		} )[ 0 ];

		if ( current ) {
			var slotBox = el( 'div', 'ffb-slots' );
			slotBox.appendChild( el( 'p', 'ffb-slots__label', longDate( current.date ) ) );

			var grid = el( 'div', config.showEnd ? 'ffb-slots__grid ffb-slots__grid--range' : 'ffb-slots__grid' );
			current.slots.forEach( function ( slot ) {
				var button = el( 'button', 'ffb-slot', slotText( slot ) );
				button.type = 'button';
				if ( self.selectedSlot && self.selectedSlot.start === slot.start ) {
					button.classList.add( 'is-active' );
				}
				button.addEventListener( 'click', function () {
					self.selectedSlot = slot;
					self.render();
					var form = self.root.querySelector( '.ffb-form' );
					if ( form ) {
						form.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
						var first = form.querySelector( 'input, textarea' );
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
	};

	Widget.prototype.buildForm = function () {
		var self = this;
		var data = this.data;

		var form = el( 'form', 'ffb-form' );
		form.noValidate = true;

		var summary = el( 'div', 'ffb-summary' );
		summary.appendChild( el( 'span', 'ffb-summary__label', t( 'yourAppointment', 'Your appointment' ) ) );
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

		// Honeypot.
		var trap = el( 'div', 'ffb-trap' );
		trap.setAttribute( 'aria-hidden', 'true' );
		var trapInput = el( 'input' );
		trapInput.type = 'text';
		trapInput.name = 'website_url';
		trapInput.tabIndex = -1;
		trapInput.autocomplete = 'off';
		trap.appendChild( trapInput );
		form.appendChild( trap );

		if ( this.reschedule ) {
			return this.finishMoveForm( form, trap );
		}

		var consentRow = el( 'label', 'ffb-consent' );
		var consentBox = el( 'input' );
		consentBox.type = 'checkbox';
		consentBox.name = 'consent';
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

		var submit = el( 'button', 'ffb-btn ffb-btn--primary', t( 'submit', 'Book appointment' ) );
		submit.type = 'submit';
		if ( this.preview ) {
			submit.disabled = true;
			submit.textContent = t( 'previewSubmit', 'Preview: booking is switched off' );
		}
		form.appendChild( submit );

		var message = el( 'div', 'ffb-message' );
		message.hidden = true;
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

	Widget.prototype.finishMoveForm = function ( form ) {
		var self = this;
		var submit = el( 'button', 'ffb-btn ffb-btn--primary', t( 'moveSubmit', 'Move appointment' ) );
		submit.type = 'submit';
		form.appendChild( submit );

		var message = el( 'div', 'ffb-message' );
		message.hidden = true;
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
			input.classList.remove( 'has-error' );
			if ( input.getAttribute( 'data-required' ) && ! value && ! missing ) {
				missing = input;
			}
			if ( input.getAttribute( 'data-required' ) && ! value ) {
				input.classList.add( 'has-error' );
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

		getSession()
			.then( function ( data ) {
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
			input.setAttribute( 'data-required', '1' );
		}
		row.appendChild( input );

		return row;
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
			input.classList.remove( 'has-error' );

			if ( input.getAttribute( 'data-required' ) && ! value ) {
				input.classList.add( 'has-error' );
				if ( ! missing ) {
					missing = input;
				}
			}

			var match = input.name.match( /^answers\[(.+)\]$/ );
			if ( match ) {
				answers[ match[ 1 ] ] = value;
			} else {
				payload[ input.name ] = value;
			}
		} );

		payload.answers = answers;

		if ( missing ) {
			showMessage( message, t( 'fillRequired', 'Please fill in the required fields.' ), true );
			missing.focus();
			return;
		}

		if ( ! payload.consent ) {
			showMessage( message, t( 'consentRequired', 'Without your consent to data processing I cannot set up the appointment.' ), true );
			return;
		}

		submit.disabled = true;
		submit.textContent = t( 'booking', 'Booking …' );
		message.hidden = true;

		getSession()
			.then( function ( data ) {
				payload.token = data.token;
				payload.issued = data.issued;

				return api( '/book', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( payload )
				} );
			} )
			.then( function ( result ) {
				self.renderSuccess( result );
			} )
			.catch( function ( error ) {
				submit.disabled = false;
				submit.textContent = t( 'submit', 'Book appointment' );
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

		this.root.appendChild( box );
		this.root.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	};

	function showMessage( node, text, isError ) {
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

		if ( ! button ) {
			return;
		}

		var label = button.textContent;

		getSession().catch( function () {} );

		button.addEventListener( 'click', function () {
			button.disabled = true;
			button.textContent = t( 'cancelling', 'Cancelling …' );

			getSession()
				.then( function ( data ) {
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

			getSession()
				.then( function ( data ) {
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
