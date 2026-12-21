<?php
/**
 * Vergleicht die Texte der .pot zweier Staende (BP-80).
 *
 * Gehoert nicht ins Plugin: bin/ ist in .gitattributes von git archive ausgenommen und
 * landet weder im GitHub-ZIP noch in der Verzeichnis-Fassung.
 *
 * Aufruf im Plugin-Ordner:
 *   php bin/pot-diff.php                 letzter Tag gegen die .pot im Arbeitsstand
 *   php bin/pot-diff.php v1.9.0          v1.9.0 gegen die .pot im Arbeitsstand
 *   php bin/pot-diff.php v1.8.1 v1.9.0   zwei Staende aus git gegeneinander
 *   --liste                              zusaetzlich die neuen und entfallenen Texte ausgeben
 *   --datei=pfad                         andere .pot als Arbeitsstand lesen
 *
 * Schluessel eines Textes ist msgctxt + msgid. Ein geaenderter Text zaehlt als ein neuer und
 * ein entfallener. Geaenderte Mehrzahl (msgid_plural) wird extra gezaehlt.
 * Bei 0 neuen und 0 geaenderten Texten gibt es nach einem Release keine Sprachluecke: Die
 * Sprachpaket-API liefert fuer die neue Version das vorhandene Paket weiter.
 *
 * Die .pot im Arbeitsstand muss frisch sein (wp i18n make-pot, siehe docs/RELEASE-ablauf.md).
 * translate.wordpress.org liest die Texte aus dem Code, nicht aus dieser Datei.
 *
 * Laeuft mit PHP 7.4 (der Lauf "Pruefen" prueft die Syntax auch mit 7.4).
 * Exit-Code 0 bei Erfolg, 2 bei Fehlern im Aufruf oder beim Lesen.
 */

const FFB_POT_PFAD = 'languages/fines-finest-booking.pot';

/**
 * Fehler ausgeben und abbrechen.
 *
 * @param string $text Meldung.
 */
function ffb_pot_abbruch( $text ) {
	fwrite( STDERR, 'Fehler: ' . $text . PHP_EOL );
	exit( 2 );
}

/**
 * Befehl ausfuehren und Ausgabe liefern, ohne Fehlerausgabe in der Konsole.
 *
 * @param string $befehl Befehl.
 * @param int    $code   Exit-Code.
 * @return string
 */
function ffb_pot_befehl( $befehl, &$code ) {
	$ausgabe = array();
	exec( $befehl . ' 2>' . ( '\\' === DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null' ), $ausgabe, $code );
	return implode( "\n", $ausgabe );
}

/**
 * Inhalt der .pot an einem git-Stand.
 *
 * @param string $ref Tag, Branch oder Commit.
 * @return string
 */
function ffb_pot_aus_git( $ref ) {
	$code = 0;
	ffb_pot_befehl( 'git rev-parse --verify --quiet ' . escapeshellarg( $ref . '^{commit}' ), $code );
	if ( 0 !== $code ) {
		ffb_pot_abbruch( 'Stand "' . $ref . '" gibt es in git nicht. Tags holen: git fetch --tags' );
	}
	$inhalt = ffb_pot_befehl( 'git show ' . escapeshellarg( $ref . ':' . FFB_POT_PFAD ), $code );
	if ( 0 !== $code || '' === $inhalt ) {
		ffb_pot_abbruch( 'In "' . $ref . '" gibt es keine ' . FFB_POT_PFAD . '.' );
	}
	return $inhalt;
}

/**
 * Text in Anfuehrungszeichen aus der .pot entschluesseln.
 *
 * @param string $roh Inhalt ohne die aeusseren Anfuehrungszeichen.
 * @return string
 */
function ffb_pot_text( $roh ) {
	return stripcslashes( $roh );
}

/**
 * Eintraege der .pot lesen. Kopfeintrag (leere msgid) und veraltete Eintraege (#~) fallen weg.
 *
 * @param string $inhalt Inhalt der Datei.
 * @return array<string, string> Schluessel msgctxt\x04msgid (ohne Kontext nur msgid) => msgid_plural.
 */
function ffb_pot_lesen( $inhalt ) {
	$eintraege = array();
	$aktuell   = array();
	$feld      = '';
	$zeilen    = preg_split( '/\r\n|\r|\n/', $inhalt );
	$zeilen[]  = '';

	foreach ( $zeilen as $zeile ) {
		$zeile = trim( $zeile );
		if ( '' === $zeile || ( '#' === $zeile[0] && 0 !== strpos( $zeile, '#~' ) ) ) {
			// Leerzeile oder Kommentar beendet ein Feld. Leerzeile beendet den Eintrag.
			if ( '' === $zeile && isset( $aktuell['msgid'] ) ) {
				if ( '' !== $aktuell['msgid'] ) {
					$schluessel               = isset( $aktuell['msgctxt'] ) ? $aktuell['msgctxt'] . "\x04" . $aktuell['msgid'] : $aktuell['msgid'];
					$eintraege[ $schluessel ] = isset( $aktuell['msgid_plural'] ) ? $aktuell['msgid_plural'] : '';
				}
				$aktuell = array();
			}
			$feld = '';
			continue;
		}
		if ( 0 === strpos( $zeile, '#~' ) ) {
			$feld = '';
			continue;
		}
		if ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+"(.*)"$/', $zeile, $treffer ) ) {
			$feld = $treffer[1];
			if ( 0 === strpos( $feld, 'msgstr' ) ) {
				continue;
			}
			$aktuell[ $feld ] = ffb_pot_text( $treffer[2] );
			continue;
		}
		if ( preg_match( '/^"(.*)"$/', $zeile, $treffer ) ) {
			if ( '' !== $feld && 0 !== strpos( $feld, 'msgstr' ) ) {
				$aktuell[ $feld ] .= ffb_pot_text( $treffer[1] );
			}
			continue;
		}
	}

	return $eintraege;
}

/**
 * Schluessel lesbar machen.
 *
 * @param string $schluessel Schluessel.
 * @return string
 */
function ffb_pot_zeige( $schluessel ) {
	$teile = explode( "\x04", $schluessel, 2 );
	$text  = 2 === count( $teile ) ? '[' . $teile[0] . '] ' . $teile[1] : $teile[0];
	$text  = str_replace( array( "\r", "\n", "\t" ), array( '\\r', '\\n', '\\t' ), $text );
	return '  ' . $text;
}

// Aufruf auswerten.
$argumente = array_slice( $argv, 1 );
$liste     = false;
$datei     = '';
$staende   = array();
foreach ( $argumente as $argument ) {
	if ( '--liste' === $argument ) {
		$liste = true;
	} elseif ( 0 === strpos( $argument, '--datei=' ) ) {
		$datei = substr( $argument, 8 );
	} elseif ( '--help' === $argument || '-h' === $argument ) {
		echo "Aufruf: php bin/pot-diff.php [alter Stand] [neuer Stand] [--liste] [--datei=pfad]\n";
		exit( 0 );
	} elseif ( '' !== $argument && '-' === $argument[0] ) {
		ffb_pot_abbruch( 'Unbekannte Option ' . $argument );
	} else {
		$staende[] = $argument;
	}
}
if ( count( $staende ) > 2 ) {
	ffb_pot_abbruch( 'Hoechstens zwei Staende angeben.' );
}

// Im Plugin-Ordner arbeiten, egal von wo aus aufgerufen.
chdir( dirname( __DIR__ ) );

$code = 0;
if ( empty( $staende ) ) {
	$letzter = trim( ffb_pot_befehl( 'git describe --tags --abbrev=0 --match "v*"', $code ) );
	if ( 0 !== $code || '' === $letzter ) {
		ffb_pot_abbruch( 'Kein Tag gefunden. Stand angeben, etwa: php bin/pot-diff.php v1.9.0' );
	}
	$staende[] = $letzter;
}

$alt_name = $staende[0];
$alt      = ffb_pot_lesen( ffb_pot_aus_git( $alt_name ) );

if ( isset( $staende[1] ) ) {
	$neu_name = $staende[1];
	$neu      = ffb_pot_lesen( ffb_pot_aus_git( $neu_name ) );
} else {
	$pfad     = '' !== $datei ? $datei : FFB_POT_PFAD;
	$neu_name = 'Arbeitsstand (' . $pfad . ')';
	if ( ! is_readable( $pfad ) ) {
		ffb_pot_abbruch( $pfad . ' laesst sich nicht lesen.' );
	}
	$neu = ffb_pot_lesen( (string) file_get_contents( $pfad ) );
}

if ( empty( $alt ) || empty( $neu ) ) {
	ffb_pot_abbruch( 'Eine der beiden .pot enthaelt keine Texte.' );
}

$neue      = array_keys( array_diff_key( $neu, $alt ) );
$entfallen = array_keys( array_diff_key( $alt, $neu ) );
$mehrzahl  = array();
foreach ( array_intersect_key( $neu, $alt ) as $schluessel => $plural ) {
	if ( $plural !== $alt[ $schluessel ] ) {
		$mehrzahl[] = $schluessel;
	}
}

echo 'Vergleich der Texte: ' . $alt_name . ' gegen ' . $neu_name . PHP_EOL;
echo 'Texte vorher: ' . count( $alt ) . ', nachher: ' . count( $neu ) . PHP_EOL;
echo 'Neue Texte: ' . count( $neue ) . PHP_EOL;
echo 'Entfallene Texte: ' . count( $entfallen ) . PHP_EOL;
echo 'Geaenderte Mehrzahl: ' . count( $mehrzahl ) . PHP_EOL;

if ( $liste ) {
	foreach ( array( 'Neu' => $neue, 'Entfallen' => $entfallen, 'Mehrzahl geaendert' => $mehrzahl ) as $titel => $schluessel_liste ) {
		if ( ! empty( $schluessel_liste ) ) {
			echo PHP_EOL . $titel . ':' . PHP_EOL;
			foreach ( $schluessel_liste as $schluessel ) {
				echo ffb_pot_zeige( $schluessel ) . PHP_EOL;
			}
		}
	}
	echo PHP_EOL;
}

$luecke = count( $neue ) + count( $mehrzahl ) > 0;
if ( $luecke ) {
	echo 'Ergebnis: Sprachluecke. Erst trunk-Lauf und Import in Development, dann Tag (docs/RELEASE-ablauf.md).' . PHP_EOL;
} else {
	echo 'Ergebnis: keine Sprachluecke. Das vorhandene Sprachpaket deckt alle Texte ab.' . PHP_EOL;
}

// In GitHub Actions die Zahlen als Ausgabe des Schritts bereitstellen.
$ausgabe_datei = getenv( 'GITHUB_OUTPUT' );
if ( is_string( $ausgabe_datei ) && '' !== $ausgabe_datei ) {
	file_put_contents(
		$ausgabe_datei,
		'neu=' . count( $neue ) . "\n" . 'entfallen=' . count( $entfallen ) . "\n" . 'mehrzahl=' . count( $mehrzahl ) . "\n" . 'luecke=' . ( $luecke ? 'ja' : 'nein' ) . "\n",
		FILE_APPEND
	);
}

exit( 0 );
