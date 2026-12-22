/* global FFBOOKING_ADMIN */
( function () {
	'use strict';

	var texte = window.FFBOOKING_ADMIN || {};

	document.addEventListener( 'click', function ( event ) {
		// Hilfetexte auf- und zuklappen.
		var toggle = event.target.closest( '.ffb-hint-toggle' );
		if ( toggle ) {
			var ziel = document.getElementById( toggle.getAttribute( 'aria-controls' ) );
			if ( ziel ) {
				var offen = toggle.getAttribute( 'aria-expanded' ) === 'true';
				toggle.setAttribute( 'aria-expanded', offen ? 'false' : 'true' );
				ziel.hidden = offen;
			}
			return;
		}

		// Text in die Zwischenablage kopieren.
		var copy = event.target.closest( '.ffb-copy' );
		if ( ! copy ) {
			return;
		}

		var quelle = document.querySelector( copy.getAttribute( 'data-ffb-copy' ) );
		if ( ! quelle ) {
			return;
		}

		var text = quelle.textContent.trim();
		var fertig = function () {
			var alt = copy.textContent;
			copy.textContent = texte.copied || 'Copied';
			window.setTimeout( function () {
				copy.textContent = alt;
			}, 1500 );
		};

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( fertig, function () {} );
			return;
		}

		// Rückfallweg für ältere Browser.
		var feld = document.createElement( 'textarea' );
		feld.value = text;
		feld.setAttribute( 'readonly', '' );
		feld.style.position = 'absolute';
		feld.style.left = '-9999px';
		document.body.appendChild( feld );
		feld.select();
		try {
			document.execCommand( 'copy' );
			fertig();
		} catch ( e ) {}
		document.body.removeChild( feld );
	} );

	// Client-ID und Client-Secret schon beim Tippen auf typische Fehler pruefen.
	var SUFFIX = '.apps.googleusercontent.com';

	function meldung( feld ) {
		var hinweis = feld.parentNode.querySelector( '.ffb-livecheck' );
		if ( ! hinweis ) {
			hinweis = document.createElement( 'p' );
			hinweis.className = 'description ffb-livecheck';
			hinweis.setAttribute( 'role', 'status' );
			feld.parentNode.appendChild( hinweis );
		}
		return hinweis;
	}

	function pruefen( feld, art ) {
		var wert = feld.value.trim();
		var text = '';

		if ( wert ) {
			var endetAufId = wert.slice( -SUFFIX.length ) === SUFFIX;
			var istSecret = wert.indexOf( 'GOCSPX-' ) === 0;

			if ( /\s/.test( wert ) ) {
				text = texte.spaces;
			} else if ( 'id' === art && istSecret ) {
				text = texte.idSwapped;
			} else if ( 'id' === art && ! endetAufId ) {
				text = texte.idSuffix;
			} else if ( 'secret' === art && endetAufId ) {
				text = texte.secretIsId;
			}
		}

		var hinweis = meldung( feld );
		hinweis.textContent = text;
		hinweis.hidden = ! text;
		feld.setAttribute( 'aria-invalid', text ? 'true' : 'false' );
	}

	[ [ 'ffb-cid', 'id' ], [ 'ffb-cs', 'secret' ] ].forEach( function ( paar ) {
		var feld = document.getElementById( paar[ 0 ] );
		if ( ! feld ) {
			return;
		}
		feld.addEventListener( 'input', function () {
			pruefen( feld, paar[ 1 ] );
		} );
		pruefen( feld, paar[ 1 ] );
	} );

	// Reiter auf der Einstellungsseite. Alle Felder bleiben in einem Formular, die Reiter blenden nur aus.
	( function () {
		var wrap = document.querySelector( '.ffb-admin' );
		var nav = wrap ? wrap.querySelector( '.ffb-tabs' ) : null;
		if ( ! nav ) {
			return;
		}

		var tabs = Array.prototype.slice.call( nav.querySelectorAll( '[data-ffb-tab]' ) );
		var panels = Array.prototype.slice.call( wrap.querySelectorAll( '[data-ffb-panel]' ) );
		var submit = wrap.querySelector( 'form p.submit' );
		var KEY = 'ffbookingSettingsTab';

		function exists( key ) {
			return tabs.some( function ( tab ) {
				return tab.getAttribute( 'data-ffb-tab' ) === key;
			} );
		}

		function remember( key ) {
			try {
				window.localStorage.setItem( KEY, key );
			} catch ( e ) {}
		}

		function remembered() {
			try {
				return window.localStorage.getItem( KEY ) || '';
			} catch ( e ) {
				return '';
			}
		}

		function show( key ) {
			if ( ! exists( key ) ) {
				key = tabs[ 0 ].getAttribute( 'data-ffb-tab' );
			}
			tabs.forEach( function ( tab ) {
				var aktiv = tab.getAttribute( 'data-ffb-tab' ) === key;
				tab.classList.toggle( 'nav-tab-active', aktiv );
				if ( aktiv ) {
					tab.setAttribute( 'aria-current', 'page' );
				} else {
					tab.removeAttribute( 'aria-current' );
				}
			} );
			panels.forEach( function ( panel ) {
				panel.classList.toggle( 'is-active', panel.getAttribute( 'data-ffb-panel' ) === key );
			} );
			// Im Fehlerprotokoll und in den Reitern mit eigenen Formularen gibt es hier nichts zu speichern.
			if ( submit ) {
				submit.hidden = 'log' === key || 'allday' === key || 'invite' === key || 'about' === key;
			}
			remember( key );
		}

		// Reiter zu einem Element, etwa einem Sprungziel aus dem Einrichtungsstand.
		function tabOf( node ) {
			var panel = node && node.closest ? node.closest( '[data-ffb-panel]' ) : null;
			return panel ? panel.getAttribute( 'data-ffb-panel' ) : '';
		}

		function fromHash() {
			var hash = window.location.hash.replace( /^#/, '' );
			if ( ! hash ) {
				return '';
			}
			if ( 0 === hash.indexOf( 'ffb-tab-' ) ) {
				return hash.substring( 8 );
			}
			var ziel = document.getElementById( hash );
			var key = tabOf( ziel );
			if ( key ) {
				show( key );
				ziel.scrollIntoView();
			}
			return key;
		}

		nav.hidden = false;
		wrap.classList.add( 'ffb-has-tabs' );
		show( fromHash() || remembered() );

		nav.addEventListener( 'click', function ( event ) {
			var tab = event.target.closest( '[data-ffb-tab]' );
			if ( ! tab ) {
				return;
			}
			event.preventDefault();
			show( tab.getAttribute( 'data-ffb-tab' ) );
			// Den Reiter in die Adresse schreiben. Ein altes Sprungziel dort wuerde sonst
			// nach dem Speichern wieder den alten Reiter oeffnen.
			if ( window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', '#ffb-tab-' + tab.getAttribute( 'data-ffb-tab' ) );
			}
		} );

		// Auch Links wie #ffb-tab-google auf derselben Seite wechseln den Reiter.
		window.addEventListener( 'hashchange', function () {
			var key = fromHash();
			if ( key ) {
				show( key );
				// Vom Einrichtungsstand oben zum Reiter springen, damit man sieht, dass sich etwas tut.
				if ( 0 === window.location.hash.indexOf( '#ffb-tab-' ) ) {
					nav.scrollIntoView();
				}
			}
		} );

		// Lehnt der Browser beim Speichern ein Feld in einem verborgenen Reiter ab, diesen Reiter zeigen.
		// Sonst passiert beim Klick auf Speichern scheinbar nichts.
		wrap.addEventListener( 'invalid', function ( event ) {
			var key = tabOf( event.target );
			if ( key ) {
				show( key );
			}
		}, true );
	}() );

	// Termintyp: Geschaeftszeiten uebernehmen und Vorschau der freien Zeiten.
	( function () {
		var preview = document.querySelector( '[data-ffb-preview]' );
		var form = preview ? preview.closest( 'form' ) : null;
		var copyButton = document.querySelector( '[data-ffb-copy-hours]' );
		var timer = null;
		var request = 0;

		function select( name ) {
			return form ? form.querySelector( 'select[name="ffb[' + name + ']"]' ) : null;
		}

		if ( copyButton && form ) {
			copyButton.addEventListener( 'click', function () {
				var hours;
				try {
					hours = JSON.parse( copyButton.getAttribute( 'data-ffb-copy-hours' ) || '{}' );
				} catch ( e ) {
					return;
				}
				for ( var day = 1; day <= 7; day++ ) {
					var windows = hours[ String( day ) ] || [];
					for ( var i = 0; i < 2; i++ ) {
						var von = select( 'day_' + day + '_von_' + i );
						var bis = select( 'day_' + day + '_bis_' + i );
						if ( von ) {
							von.value = windows[ i ] ? windows[ i ][ 0 ] : '';
						}
						if ( bis ) {
							bis.value = windows[ i ] ? windows[ i ][ 1 ] : '';
						}
					}
				}
				var status = document.querySelector( '[data-ffb-copy-hours-status]' );
				if ( status ) {
					status.textContent = texte.hoursCopied || '';
				}
				schedule( 0 );
			} );
		}

		if ( ! preview || ! form || ! window.fetch || ! window.FormData ) {
			return;
		}

		var list = preview.querySelector( '[data-ffb-preview-list]' );

		function message( text, isError ) {
			list.innerHTML = '';
			var p = document.createElement( 'p' );
			p.className = isError ? 'ffb-preview__error' : 'ffb-preview__empty';
			p.textContent = text;
			list.appendChild( p );
		}

		function render( data ) {
			list.innerHTML = '';
			( data.notes || [] ).forEach( function ( note ) {
				var p = document.createElement( 'p' );
				p.className = 'ffb-preview__note';
				p.textContent = note;
				list.appendChild( p );
			} );
			if ( ! data.days || ! data.days.length ) {
				var leer = document.createElement( 'p' );
				leer.className = 'ffb-preview__empty';
				leer.textContent = data.empty || '';
				list.appendChild( leer );
				return;
			}
			var dl = document.createElement( 'dl' );
			dl.className = 'ffb-preview__days';
			data.days.forEach( function ( day ) {
				var dt = document.createElement( 'dt' );
				dt.textContent = day.label;
				var dd = document.createElement( 'dd' );
				dd.textContent = day.slots.join( ', ' );
				dl.appendChild( dt );
				dl.appendChild( dd );
			} );
			list.appendChild( dl );
		}

		function load() {
			var body = new FormData( form );
			body.delete( 'ffbooking_action' );
			body.delete( '_wpnonce' );
			body.append( 'action', 'ffbooking_preview_slots' );
			body.append( 'nonce', texte.previewNonce || '' );

			var mine = ++request;
			list.setAttribute( 'aria-busy', 'true' );
			if ( ! list.firstChild ) {
				message( texte.previewLoading || '', false );
			}

			fetch( texte.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json().catch( function () {
						return null;
					} );
				} )
				.then( function ( result ) {
					// Eine aeltere Antwort darf eine neuere nicht ueberschreiben.
					if ( mine !== request ) {
						return;
					}
					list.removeAttribute( 'aria-busy' );
					if ( result && result.success ) {
						render( result.data );
					} else {
						message( ( result && result.data && result.data.message ) || texte.previewError || '', true );
					}
				} )
				.catch( function () {
					if ( mine === request ) {
						list.removeAttribute( 'aria-busy' );
						message( texte.previewError || '', true );
					}
				} );
		}

		function schedule( delay ) {
			window.clearTimeout( timer );
			timer = window.setTimeout( load, delay );
		}

		form.addEventListener( 'change', function ( event ) {
			// Der Abschnitt E-Mails aendert keine freien Zeiten.
			if ( event.target.closest( '[data-ffb-no-slots]' ) ) {
				return;
			}
			schedule( 400 );
		} );
		form.addEventListener( 'input', function ( event ) {
			if ( event.target.closest( '[data-ffb-no-slots]' ) ) {
				return;
			}
			if ( 'number' === event.target.type || 'ffb-blackouts' === event.target.id ) {
				schedule( 800 );
			}
		} );

		load();
	}() );

	// Termintyp: Startzeiten fuer ein Beispielfenster von 9 bis 12 Uhr ausrechnen.
	( function () {
		var out = document.querySelector( '[data-ffb-step-preview]' );
		var durationField = document.querySelector( '[data-ffb-duration]' );
		var stepField = document.querySelector( '[data-ffb-step]' );
		if ( ! out || ! durationField || ! stepField ) {
			return;
		}

		function pad( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		}

		function fill( template, args ) {
			var next = 0;
			return String( template ).replace( /%(\d+\$)?[sd]/g, function ( match, position ) {
				var index = position ? parseInt( position, 10 ) - 1 : next++;
				return undefined === args[ index ] ? '' : String( args[ index ] );
			} );
		}

		function update() {
			var duration = Math.max( 5, parseInt( durationField.value, 10 ) || 0 );
			var step = Math.max( 5, parseInt( stepField.value, 10 ) || 0 );
			var times = [];
			// Wie im Plugin: ein Start zaehlt, solange der Termin bis 12 Uhr endet.
			for ( var minute = 9 * 60; minute + duration <= 12 * 60; minute += step ) {
				times.push( pad( Math.floor( minute / 60 ) ) + ':' + pad( minute % 60 ) );
			}
			var text = times.length
				? fill( texte.stepPreview || 'Example for 9:00 to 12:00: %1$d start times, %2$s', [ times.length, times.join( ', ' ) ] )
				: ( texte.stepNone || '' );
			if ( step > duration && texte.stepGap ) {
				text += ' ' + texte.stepGap;
			}
			out.textContent = text;
		}

		durationField.addEventListener( 'input', update );
		stepField.addEventListener( 'input', update );
		update();
	}() );
}() );

/* Reiter Design: Logo aus der Mediathek, Schnellstart mit zwei Farben, Live-Vorschau. */
/* global wp */
( function () {
	'use strict';

	var texte = window.FFBOOKING_ADMIN || {};
	var vorschau = document.getElementById( 'ffb-design-preview' );
	var buehne = document.getElementById( 'ffb-design-stage' );

	if ( ! vorschau ) {
		return;
	}

	var istHex = function ( wert ) {
		return /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test( ( wert || '' ).trim() );
	};

	var rgb = function ( hex ) {
		hex = hex.trim().replace( '#', '' );
		if ( hex.length === 3 ) {
			hex = hex[ 0 ] + hex[ 0 ] + hex[ 1 ] + hex[ 1 ] + hex[ 2 ] + hex[ 2 ];
		}
		return [ 0, 2, 4 ].map( function ( i ) {
			return parseInt( hex.substr( i, 2 ), 16 );
		} );
	};

	var hex = function ( werte ) {
		return '#' + werte.map( function ( w ) {
			var s = Math.round( Math.max( 0, Math.min( 255, w ) ) ).toString( 16 );
			return s.length === 1 ? '0' + s : s;
		} ).join( '' );
	};

	// Mischt Farbe a mit Anteil t von Farbe b.
	var mische = function ( a, b, t ) {
		var x = rgb( a );
		var y = rgb( b );
		return hex( x.map( function ( w, i ) {
			return w + ( y[ i ] - w ) * t;
		} ) );
	};

	// Relative Leuchtdichte nach WCAG, wie FFBooking_Css::luminance().
	var leucht = function ( farbe ) {
		var k = rgb( farbe ).map( function ( w ) {
			w = w / 255;
			return w <= 0.03928 ? w / 12.92 : Math.pow( ( w + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * k[ 0 ] + 0.7152 * k[ 1 ] + 0.0722 * k[ 2 ];
	};

	// Schrift auf der Akzentfarbe, wie FFBooking_Css::on_color().
	var aufFarbe = function ( farbe ) {
		var l = leucht( farbe );
		return 1.05 / ( l + 0.05 ) >= ( l + 0.05 ) / ( leucht( '#111111' ) + 0.05 ) ? '#ffffff' : '#111111';
	};

	var feld = function ( name ) {
		return document.getElementById( 'ffb-color_' + name );
	};

	var setzeFeld = function ( eingabe, wert ) {
		if ( ! eingabe ) {
			return;
		}
		eingabe.value = wert;
		var muster = document.querySelector( '[data-ffb-swatch="' + eingabe.id + '"]' );
		if ( muster && istHex( wert ) ) {
			muster.value = hex( rgb( wert ) );
		}
	};

	// Kontrast der Buttonschrift zur Akzentfarbe, Warnung unter 4,5 : 1 wie in den Mails.
	var pruefeKontrast = function () {
		var warnung = document.querySelector( '[data-ffb-contrast-warn]' );
		var akzent = feld( 'accent' );
		if ( ! warnung || ! akzent || ! istHex( akzent.value ) ) {
			return;
		}
		var a = leucht( akzent.value );
		var b = leucht( aufFarbe( akzent.value ) );
		var verhaeltnis = ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
		warnung.hidden = verhaeltnis >= 4.5;
	};

	var aktualisiere = function () {
		pruefeKontrast();
		document.querySelectorAll( '[data-ffb-color]' ).forEach( function ( eingabe ) {
			if ( istHex( eingabe.value ) ) {
				vorschau.style.setProperty( '--ffb-' + eingabe.getAttribute( 'data-ffb-color' ), eingabe.value.trim() );
			}
		} );
		var akzent = feld( 'accent' );
		if ( akzent && istHex( akzent.value ) ) {
			vorschau.style.setProperty( '--ffb-on-accent', aufFarbe( akzent.value ) );
		}
		var tief = feld( 'bg_deep' );
		if ( buehne && tief && istHex( tief.value ) ) {
			buehne.style.background = tief.value.trim();
		}
		document.querySelectorAll( '[data-ffb-font]' ).forEach( function ( eingabe ) {
			var wert = eingabe.value.trim() || 'inherit';
			// Namen mit Leerzeichen brauchen Anfuehrungszeichen, wie beim Speichern.
			wert = wert.split( ',' ).map( function ( teil ) {
				teil = teil.trim().replace( /["']/g, '' );
				return /\s/.test( teil ) && teil.indexOf( 'var(' ) !== 0 ? '"' + teil + '"' : teil;
			} ).join( ', ' );
			vorschau.style.setProperty( '--ffb-font-' + eingabe.getAttribute( 'data-ffb-font' ), wert );
		} );
	};

	var panel = vorschau.closest( '.ffb-panel' ) || document;

	panel.addEventListener( 'input', function ( event ) {
		var ziel = event.target;
		// Farbwaehler schreibt in das Textfeld daneben.
		if ( ziel.hasAttribute( 'data-ffb-swatch' ) ) {
			var text = document.getElementById( ziel.getAttribute( 'data-ffb-swatch' ) );
			if ( text ) {
				text.value = ziel.value;
			}
		} else if ( ziel.id && istHex( ziel.value ) ) {
			var muster = document.querySelector( '[data-ffb-swatch="' + ziel.id + '"]' );
			if ( muster ) {
				muster.value = hex( rgb( ziel.value ) );
			}
		}
		aktualisiere();
	} );

	// Schnellstart: aus Hauptfarbe und Hintergrund alle neun Farben.
	var knopf = document.getElementById( 'ffb-quick-apply' );
	if ( knopf ) {
		knopf.addEventListener( 'click', function () {
			var haupt = document.getElementById( 'ffb-quick-main' ).value;
			var grund = document.getElementById( 'ffb-quick-bg' ).value;
			if ( ! istHex( haupt ) || ! istHex( grund ) ) {
				return;
			}
			haupt = hex( rgb( haupt ) );
			grund = hex( rgb( grund ) );

			var dunkel = leucht( grund ) < 0.35;
			var text = dunkel ? '#f4f4f5' : '#1a1d21';

			setzeFeld( feld( 'accent' ), haupt );
			setzeFeld( feld( 'accent_soft' ), mische( haupt, '#ffffff', 0.2 ) );
			setzeFeld( feld( 'secondary' ), mische( haupt, text, 0.3 ) );
			setzeFeld( feld( 'success' ), dunkel ? '#4ade80' : '#15803d' );
			setzeFeld( feld( 'bg' ), grund );
			setzeFeld( feld( 'bg_deep' ), mische( grund, text, 0.04 ) );
			setzeFeld( feld( 'surface' ), mische( grund, text, 0.08 ) );
			setzeFeld( feld( 'text' ), text );
			setzeFeld( feld( 'muted' ), mische( text, grund, 0.38 ) );

			aktualisiere();

			var alt = knopf.textContent;
			knopf.textContent = texte.colorsDone || alt;
			window.setTimeout( function () {
				knopf.textContent = alt;
			}, 3000 );
		} );
	}

	// Logo aus der Mediathek.
	var idFeld = document.getElementById( 'ffb-logo-id' );
	var bild = document.getElementById( 'ffb-logo-img' );
	var waehlen = document.getElementById( 'ffb-logo-choose' );
	var entfernen = document.getElementById( 'ffb-logo-remove' );
	var ueberKalender = document.getElementById( 'ffb-logo-widget' );
	var vorschauLogo = document.getElementById( 'ffb-preview-logo' );
	var rahmen = null;

	var zeigeLogo = function () {
		if ( ! vorschauLogo ) {
			return;
		}
		var hatLogo = idFeld && parseInt( idFeld.value, 10 ) > 0 && bild && bild.getAttribute( 'src' );
		vorschauLogo.hidden = ! ( hatLogo && ueberKalender && ueberKalender.checked );
		if ( hatLogo ) {
			vorschauLogo.querySelector( 'img' ).src = bild.getAttribute( 'src' );
		}
	};

	if ( waehlen && window.wp && wp.media ) {
		waehlen.addEventListener( 'click', function () {
			if ( ! rahmen ) {
				rahmen = wp.media( {
					title: texte.logoTitle || '',
					button: { text: texte.logoButton || '' },
					library: { type: 'image' },
					multiple: false,
				} );
				rahmen.on( 'select', function () {
					var datei = rahmen.state().get( 'selection' ).first().toJSON();
					var url = datei.sizes && datei.sizes.medium ? datei.sizes.medium.url : datei.url;
					idFeld.value = datei.id;
					bild.src = url;
					bild.hidden = false;
					entfernen.hidden = false;
					zeigeLogo();
				} );
			}
			rahmen.open();
		} );
	}

	if ( entfernen ) {
		entfernen.addEventListener( 'click', function () {
			idFeld.value = '0';
			bild.removeAttribute( 'src' );
			bild.hidden = true;
			entfernen.hidden = true;
			zeigeLogo();
		} );
	}

	if ( ueberKalender ) {
		ueberKalender.addEventListener( 'change', zeigeLogo );
	}
}() );

// Ganztaegige Eintraege: Grundeinstellung schaltet die Zeilen sofort um, einzeln Umgestelltes bleibt.
( function () {
	'use strict';

	var texte  = window.FFBOOKING_ADMIN || {};
	var regeln = document.querySelectorAll( '.ffb-allday-rule' );
	if ( ! regeln.length ) {
		return;
	}

	function regelWert( art ) {
		var feld = document.querySelector( '.ffb-allday-rule[data-ffb-type="' + art + '"]' );
		return feld && feld.checked ? 'block' : 'free';
	}

	function zeilenWert( zeile ) {
		var gewaehlt = zeile.querySelector( 'input[type="radio"]:checked' );
		return gewaehlt ? gewaehlt.value : '';
	}

	function setzeZeile( zeile, wert ) {
		var radio = zeile.querySelector( 'input[type="radio"][value="' + wert + '"]' );
		if ( radio ) {
			radio.checked = true;
		}
	}

	function markiere( zeile ) {
		var marker = zeile.querySelector( '.ffb-allday-marker' );
		if ( marker ) {
			marker.hidden = zeilenWert( zeile ) === regelWert( zeile.getAttribute( 'data-ffb-type' ) );
		}
	}

	// Ausnahmen einer Art: gespeicherte Entscheidungen plus Zeilen, die auf dieser Seite umgeklickt wurden.
	function ausnahmen( art ) {
		var box   = document.querySelector( '.ffb-allday-exceptions[data-ffb-type="' + art + '"]' );
		var liste = [];
		var titel = {};
		try {
			liste = JSON.parse( box.getAttribute( 'data-ffb-list' ) || '[]' );
		} catch ( e ) {
			liste = [];
		}
		liste.forEach( function ( a ) {
			titel[ a.k ] = { t: a.t, c: a.c };
		} );
		document.querySelectorAll( '.ffb-allday-row[data-ffb-type="' + art + '"]' ).forEach( function ( zeile ) {
			var key = zeile.getAttribute( 'data-ffb-key' );
			if ( zeile.getAttribute( 'data-ffb-touched' ) ) {
				titel[ key ] = { t: zeile.getAttribute( 'data-ffb-title' ), c: zeilenWert( zeile ) };
			}
		} );
		return titel;
	}

	function zeigeHinweis( art ) {
		var box    = document.querySelector( '.ffb-allday-exceptions[data-ffb-type="' + art + '"]' );
		var reset  = box.querySelector( '.ffb-allday-reset' );
		var wert   = regelWert( art );
		var alle   = ausnahmen( art );
		var namen  = [];
		Object.keys( alle ).forEach( function ( key ) {
			if ( alle[ key ].c && alle[ key ].c !== wert ) {
				namen.push( alle[ key ].t );
			}
		} );
		if ( ! namen.length ) {
			box.hidden = true;
			reset.checked = false;
			return;
		}
		var vorlage = 1 === namen.length ? texte.alldayKeepOne : texte.alldayKeepMore;
		box.querySelector( '.ffb-allday-exceptions-text' ).textContent = String( vorlage || '%1$d: %2$s' )
			.replace( '%1$d', String( namen.length ) )
			.replace( '%2$s', namen.join( ', ' ) );
		box.hidden = false;
	}

	function wendeRegelAn( art ) {
		var wert  = regelWert( art );
		var alle  = ausnahmen( art );
		var reset = document.querySelector( '.ffb-allday-exceptions[data-ffb-type="' + art + '"] .ffb-allday-reset' );
		var allesZurueck = reset && reset.checked;
		document.querySelectorAll( '.ffb-allday-row[data-ffb-type="' + art + '"]' ).forEach( function ( zeile ) {
			var key = zeile.getAttribute( 'data-ffb-key' );
			if ( allesZurueck ) {
				zeile.removeAttribute( 'data-ffb-touched' );
				setzeZeile( zeile, wert );
			} else if ( ! alle[ key ] ) {
				setzeZeile( zeile, wert );
			}
			markiere( zeile );
		} );
	}

	regeln.forEach( function ( feld ) {
		var art = feld.getAttribute( 'data-ffb-type' );
		feld.addEventListener( 'change', function () {
			wendeRegelAn( art );
			zeigeHinweis( art );
		} );
		zeigeHinweis( art );
	} );

	document.querySelectorAll( '.ffb-allday-reset' ).forEach( function ( feld ) {
		feld.addEventListener( 'change', function () {
			var art = feld.closest( '.ffb-allday-exceptions' ).getAttribute( 'data-ffb-type' );
			if ( feld.checked ) {
				wendeRegelAn( art );
				return;
			}
			// Haken wieder raus: gespeicherte Ausnahmen auf dieser Seite zuruecksetzen.
			var alle = ausnahmen( art );
			document.querySelectorAll( '.ffb-allday-row[data-ffb-type="' + art + '"]' ).forEach( function ( zeile ) {
				var a = alle[ zeile.getAttribute( 'data-ffb-key' ) ];
				if ( a && a.c ) {
					setzeZeile( zeile, a.c );
				}
				markiere( zeile );
			} );
		} );
	} );

	document.querySelectorAll( '.ffb-allday-row input[type="radio"]' ).forEach( function ( radio ) {
		radio.addEventListener( 'change', function () {
			var zeile = radio.closest( '.ffb-allday-row' );
			var art   = zeile.getAttribute( 'data-ffb-type' );
			zeile.setAttribute( 'data-ffb-touched', '1' );
			markiere( zeile );
			zeigeHinweis( art );
		} );
	} );
}() );

// Termintyp: Hinweis am Verschieben, solange "Buchungen erst bestaetigen" an ist, und der Sprung zur Mail-Karte.
( function () {
	'use strict';

	var haken = document.querySelector( '[data-ffb-approval]' );
	var hinweis = document.querySelector( '[data-ffb-approval-note]' );
	if ( haken && hinweis ) {
		haken.addEventListener( 'change', function () {
			hinweis.hidden = ! haken.checked;
		} );
	}

	document.querySelectorAll( '[data-ffb-open-card]' ).forEach( function ( link ) {
		link.addEventListener( 'click', function () {
			var karte = document.querySelector( link.getAttribute( 'href' ) );
			if ( karte ) {
				karte.open = true;
			}
		} );
	} );
}() );

// Mail-Karten im Reiter E-Mails und beim Termintyp: Editor, Live-Vorschau, Test-Mail, Zuruecksetzen.
( function () {
	'use strict';

	var alle = window.FFBOOKING_ADMIN || {};
	var texte = alle.mail || {};
	var karten = Array.prototype.slice.call( document.querySelectorAll( '.ffb-mail-card' ) );

	if ( ! karten.length || ! alle.ajaxUrl ) {
		return;
	}

	// Zuletzt benutztes Feld je Karte, dorthin setzt die Platzhalter-Leiste.
	var letztesFeld = new WeakMap();

	function felder( karte ) {
		return Array.prototype.slice.call( karte.querySelectorAll( '[data-ffb-mail-field]' ) );
	}

	function formular( karte ) {
		return karte.closest( 'form' );
	}

	function daten( karte, extra ) {
		var body = new FormData();
		body.append( 'action', extra || 'ffbooking_mail_preview' );
		body.append( 'nonce', texte.nonce || '' );
		body.append( 'mail_key', karte.getAttribute( 'data-ffb-mail' ) );
		body.append( 'event_id', karte.getAttribute( 'data-ffb-event' ) || '0' );
		felder( karte ).forEach( function ( feld ) {
			body.append( 'texts[' + feld.getAttribute( 'data-ffb-mail-field' ) + ']', feld.value );
		} );

		var form = formular( karte );
		if ( form ) {
			var sprache = form.querySelector( '[data-ffb-mail-language]' );
			if ( sprache ) {
				body.append( 'is_event', '1' );
				body.append( 'language', sprache.value );
			}
			// Gestaltung aus dem Reiter E-Mails, auch ungespeichert.
			[ 'mail_font', 'mail_footer' ].forEach( function ( name ) {
				var feld = form.querySelector( '[name="ffb[' + name + ']"]' );
				if ( feld ) {
					body.append( 'design[' + name + ']', feld.value );
				}
			} );
			[ 'mail_corners', 'mail_logo_position' ].forEach( function ( name ) {
				var wahl = form.querySelector( '[name="ffb[' + name + ']"]:checked' );
				if ( wahl ) {
					body.append( 'design[' + name + ']', wahl.value );
				}
			} );
		}
		return body;
	}

	function senden( body ) {
		return fetch( alle.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( antwort ) {
				return antwort.json().catch( function () {
					return null;
				} );
			} );
	}

	function status( karte, text, fehler ) {
		var ziel = karte.querySelector( '[data-ffb-mail-status]' );
		if ( ziel ) {
			ziel.textContent = text || '';
			ziel.classList.toggle( 'is-error', !! fehler );
		}
	}

	function vorschau( karte ) {
		var rahmen = karte.querySelector( '[data-ffb-mail-frame]' );
		var betreff = karte.querySelector( '[data-ffb-mail-subject]' );
		var unbekannt = karte.querySelector( '[data-ffb-mail-unknown]' );
		var nr = ( karte.ffbAnfrage || 0 ) + 1;
		karte.ffbAnfrage = nr;
		karte.setAttribute( 'aria-busy', 'true' );
		if ( betreff && ! betreff.textContent ) {
			betreff.textContent = texte.loading || '';
		}

		senden( daten( karte ) )
			.then( function ( ergebnis ) {
				// Eine aeltere Antwort darf eine neuere nicht ueberschreiben.
				if ( nr !== karte.ffbAnfrage ) {
					return;
				}
				karte.removeAttribute( 'aria-busy' );
				if ( ! ergebnis || ! ergebnis.success ) {
					if ( betreff ) {
						betreff.textContent = ( ergebnis && ergebnis.data && ergebnis.data.message ) || texte.error || '';
					}
					return;
				}
				if ( betreff ) {
					betreff.textContent = '';
					var b = document.createElement( 'span' );
					b.className = 'ffb-mail-preview__label';
					b.textContent = ( texte.subject || 'Subject:' ) + ' ';
					betreff.appendChild( b );
					betreff.appendChild( document.createTextNode( ergebnis.data.subject ) );
				}
				if ( rahmen ) {
					rahmen.srcdoc = ergebnis.data.html;
				}
				var liste = ergebnis.data.unknown || [];
				if ( unbekannt ) {
					unbekannt.hidden = ! liste.length;
					unbekannt.textContent = liste.length ? String( texte.unknown || '%s' ).replace( '%s', liste.join( ', ' ) ) : '';
				}
				felder( karte ).forEach( function ( feld ) {
					var drin = liste.some( function ( name ) {
						return feld.value.indexOf( name ) !== -1;
					} );
					feld.classList.toggle( 'ffb-is-unknown', drin );
				} );
			} )
			.catch( function () {
				if ( nr === karte.ffbAnfrage ) {
					karte.removeAttribute( 'aria-busy' );
					if ( betreff ) {
						betreff.textContent = texte.error || '';
					}
				}
			} );
	}

	function spaeter( karte, ms ) {
		window.clearTimeout( karte.ffbTimer );
		karte.ffbTimer = window.setTimeout( function () {
			vorschau( karte );
		}, ms );
	}

	// Text an der Cursorstelle einsetzen oder die Auswahl umschliessen.
	function einsetzen( feld, vorne, hinten, ersatz ) {
		var start = feld.selectionStart || 0;
		var ende = feld.selectionEnd || 0;
		var auswahl = feld.value.substring( start, ende );
		var mitte = undefined !== ersatz ? ersatz : auswahl;
		feld.value = feld.value.substring( 0, start ) + vorne + mitte + hinten + feld.value.substring( ende );
		var pos = start + vorne.length + mitte.length + ( auswahl || undefined !== ersatz ? hinten.length : 0 );
		feld.focus();
		feld.setSelectionRange( pos, pos );
		feld.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	}

	function format( feld, art ) {
		if ( 'a' === art ) {
			var adresse = window.prompt( texte.linkPrompt || 'URL', 'https://' );
			if ( ! adresse || 'https://' === adresse ) {
				return;
			}
			var auswahl = feld.value.substring( feld.selectionStart || 0, feld.selectionEnd || 0 );
			if ( ! auswahl ) {
				auswahl = window.prompt( texte.linkText || 'Text', '' ) || adresse;
			}
			var sicher = adresse.replace( /"/g, '%22' );
			einsetzen( feld, '<a href="' + sicher + '">', '</a>', auswahl );
			return;
		}
		einsetzen( feld, '<' + art + '>', '</' + art + '>' );
	}

	// Leisten fuer Fett, Kursiv, Link: wirken auf das Textfeld daneben (auch die Fusszeile).
	document.addEventListener( 'click', function ( event ) {
		var knopf = event.target.closest( '[data-ffb-format]' );
		if ( ! knopf ) {
			return;
		}
		var behaelter = knopf.closest( '.ffb-mail-toolbar' ).parentNode;
		var feld = behaelter.querySelector( 'textarea' );
		if ( feld ) {
			format( feld, knopf.getAttribute( 'data-ffb-format' ) );
		}
	} );

	karten.forEach( function ( karte ) {
		karte.addEventListener( 'toggle', function () {
			if ( karte.open && ! karte.ffbGeladen ) {
				karte.ffbGeladen = true;
				vorschau( karte );
			}
		} );

		karte.addEventListener( 'focusin', function ( event ) {
			if ( event.target.hasAttribute( 'data-ffb-mail-field' ) ) {
				letztesFeld.set( karte, event.target );
			}
		} );

		karte.addEventListener( 'input', function ( event ) {
			if ( event.target.hasAttribute( 'data-ffb-mail-field' ) ) {
				status( karte, '' );
				spaeter( karte, 450 );
			}
		} );

		karte.addEventListener( 'click', function ( event ) {
			var platz = event.target.closest( '[data-ffb-insert]' );
			if ( platz ) {
				var feld = letztesFeld.get( karte ) || karte.querySelector( '[data-ffb-mail-field="intro"]' );
				if ( feld ) {
					einsetzen( feld, platz.getAttribute( 'data-ffb-insert' ), '', '' );
				}
				return;
			}

			if ( event.target.closest( '[data-ffb-mail-reset]' ) ) {
				if ( window.confirm( texte.resetConfirm || '' ) ) {
					felder( karte ).forEach( function ( feld ) {
						feld.value = '';
					} );
					status( karte, texte.resetDone || '' );
					vorschau( karte );
				}
				return;
			}

			var test = event.target.closest( '[data-ffb-mail-test]' );
			if ( test ) {
				test.disabled = true;
				status( karte, texte.sending || '' );
				senden( daten( karte, 'ffbooking_mail_test' ) )
					.then( function ( ergebnis ) {
						var ok = ergebnis && ergebnis.success;
						status( karte, ( ergebnis && ergebnis.data && ergebnis.data.message ) || texte.error || '', ! ok );
					} )
					.catch( function () {
						status( karte, texte.error || '', true );
					} )
					.then( function () {
						test.disabled = false;
					} );
			}
		} );
	} );

	// Gestaltung aendert alle offenen Vorschauen.
	document.querySelectorAll( '[data-ffb-mail-design], [data-ffb-mail-language]' ).forEach( function ( bereich ) {
		var neu = function () {
			karten.forEach( function ( karte ) {
				if ( karte.open ) {
					spaeter( karte, 600 );
				}
			} );
		};
		bereich.addEventListener( 'input', neu );
		bereich.addEventListener( 'change', neu );
	} );
}() );
