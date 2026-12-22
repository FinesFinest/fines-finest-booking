# Mails: Schnittstellen aus Paket 1

Stand 04.12.2026, Branch `claude/mails-1-fundament-2e2a83`. Pakete 2 bis 4 bauen darauf auf und ändern diese Schnittstellen nicht. Braucht ein Paket mehr, ergänzt es eine neue Funktion oder einen neuen Filter und schreibt ihn hier dazu.

## Mail-Schlüssel

| Schlüssel | An | Abschaltbar | Kalenderdatei |
|---|---|---|---|
| `confirmation` | Endkund*in | nein | REQUEST |
| `reminder` | Endkund*in | ja | keine |
| `rescheduled` | Endkund*in | nein | REQUEST, SEQUENCE erhöht |
| `cancellation` | Endkund*in | nein | CANCEL |
| `operator_new` | Betreiber*in | ja | REQUEST |
| `operator_rescheduled` | Betreiber*in | ja | REQUEST |
| `operator_cancellation` | Betreiber*in | ja | CANCEL |
| `followup` | Endkund*in | ja, ab Werk aus | keine |
| `request_received` | Endkund*in | nein | keine |
| `request_declined` | Endkund*in | nein | keine |
| `request_expired` | Endkund*in | nein | keine |
| `operator_request` | Betreiber*in | nein | keine |
| `operator_withdrawn` | Betreiber*in | ja | keine |

`REQUEST_KEYS` (die fünf Anfrage-Mails) gehen nie über Brevo-Vorlagen und zählen nicht in den Einrichtungsstand. `DEFAULT_OFF_KEYS` enthält `followup`. Brevo-Vorlagen gibt es für `FFBooking_Brevo_Mails::KEYS`: `confirmation`, `reminder`, `rescheduled`, `cancellation`, `followup`.

`FFBooking_Mail_Texts::keys()`, `CUSTOMER_KEYS`, `OPERATOR_KEYS`, `SWITCHABLE_KEYS`, `is_operator( $key )`, `is_switchable( $key )`, `label( $key )` (übersetzter Name für die Karte).

## Datenbank (DB-Version 6)

Neue Spalten Termintyp (`ffbooking_event_types`), `FFBooking_Event_Types::get()` liefert sie schon:

| Spalte | Typ, Standard | Bedeutung |
|---|---|---|
| `mail_texts` | longtext, NULL | JSON mit Abweichungen je Mail. `get()` liefert ein Array. |
| `mail_language` | varchar(10), `''` | Sprache der Mails, `''` heißt wie die Website. |
| `reminder_minutes` | int, 1440 | Erinnerung so viele Minuten vor dem Termin (5 bis 43200). |
| `allow_reschedule` | tinyint, 1 | Endkund*in darf verschieben. |
| `allow_switch_to` | tinyint, 1 | Darf beim Verschieben Ziel eines Termintyp-Wechsels sein. |

Neue Spalten Buchung (`ffbooking_bookings`):

| Spalte | Typ | Bedeutung |
|---|---|---|
| `reminder_at` | datetime UTC, NULL | Wann die Erinnerung fällig ist. |
| `reminder_state` | varchar(20) | `open`, `scheduled`, `sent`, `off` (Konstanten `FFBooking_Cron::STATE_*`). |
| `brevo_reminder_id` | varchar(190) | ID der bei Brevo eingeplanten Erinnerung (Paket 3). |
| `ics_sequence` | int, 0 | SEQUENCE der Kalenderdatei. |
| `rescheduled_from` | varchar(255) | Alter Termin, z. B. JSON mit `start_utc` und `event_type_id` (Paket 4 legt das Format fest). |
| `rescheduled_at` | datetime UTC | Wann verschoben wurde. |
| `cancel_message` | text | Nachricht der Betreiber*in zur Absage. |
| `cancelled_by` | varchar(20) | `client` oder `operator`. |
| `operator_token` | varchar(64) | Schlüssel für den Absage-Link der Betreiber*in. Buchungen vor 1.9.0 haben `''`. |

`reminder_sent` bleibt und wird weiter gepflegt (`sent` setzt es auf 1). Umstellung beim Update: `reminder_sent = 1` wird `sent`, sonst `open` mit berechnetem `reminder_at`. Vergangene Termine bleiben `open`, der Cron fasst sie nicht an (er verlangt einen Termin in der Zukunft). Schlägt sie fehl, bleibt die DB-Version auf 5 und das Backend zeigt den Fehler.

## Optionen und Einstellungen

- Option `ffbooking_mail_texts`: globale Abweichungen, Form wie unten. Löscht `uninstall.php` nur mit Haken.
- In `ffbooking_settings` (über `ffbooking_get_setting()`), noch ohne Oberfläche:
  - `mail_footer` (Text, `''` heißt Name der Website mit Link)
  - `mail_font`: `helvetica`, `georgia`, `verdana`, `trebuchet`, `tahoma` (Liste: `FFBooking_Mailer::fonts()`)
  - `mail_corners`: `round` oder `square`
  - `tech_email`: Adresse für technische Hinweise, Standard Admin-Adresse (`FFBooking_Mailer::tech_email()` fällt bei ungültiger Adresse darauf zurück)

Form der Texte, global und in `mail_texts` gleich:

```php
array(
	'confirmation' => array( 'subject' => '…', 'heading' => '…', 'intro' => '…', 'outro' => '…' ),
	'reminder'     => array( 'send' => false ),   // global: bool. Termintyp: 'on', 'off' oder '' (wie global)
)
```

Gespeichert werden nur Abweichungen. Leeres Feld heißt Standardtext.

## FFBooking_Mail_Texts

- `defaults( $key )`: Standardtexte (englisch, übersetzbar), Felder `subject`, `heading`, `intro`, `outro`.
- `get( $key, $event = 0 )`: wirksame Texte. Reihenfolge Termintyp, global, Standard, je Feld. Globale Texte gelten nur, wenn `mail_language` leer ist oder der Website-Sprache entspricht. `$event` ist ID oder Array.
- `enabled( $key, $event = 0 )`: ob die Mail rausgeht. Nicht abschaltbare Mails immer `true`.
- `save_global( $input )`: säubert und speichert die Option, gibt das Gespeicherte zurück.
- `encode_event( $input )`: säubert und gibt JSON für die Spalte `mail_texts` zurück (`'{}'` wenn leer).
- `sanitize( $input, $for_event )`: Betreff und Überschrift eine Zeile ohne HTML, Texte mit `allowed_user_html()` (p, br, strong, em, a[href]).
- `paragraphs( $text, $pstyle = '' )`: Leerzeile wird Absatz, Umbruch wird br.
- `has_custom_global()`: ob es globale Abweichungen gibt (für den Einrichtungsstand).

## FFBooking_Placeholders

Namen ohne Klammern: `vorname`, `name`, `termintyp`, `datum`, `uhrzeit`, `dauer`, `wann`, `ort`, `meet_link`, `absage_link`, `verschieben_link`, `buchungsseite`, `website`. Dazu `google_link`, `apple_link`, `outlook_link`, `microsoft365_link` (nur confirmation, außer `outlook_link` neu seit 1.10), `nachricht` (beide Absagen), `alter_termin` (beide Verschoben), `email`, `telefon`, `quelle`, `antworten` (nur Mails an die Betreiber*in).

- `names( $key )`: Platzhalter einer Mail, in der Reihenfolge für die Leiste. `labels()`: Name => Beschriftung.
- `values( $booking, $key, $extra )`: rohe Werte. `$extra`: `event`, `message`, `old_booking`, `old_event`, `now`. Filter `ffbooking_placeholder_values`.
- `replace( $text, $values )`: für HTML, escapt selbst. `replace_plain()` für Betreff. Unbekannte Platzhalter bleiben stehen.
- `unknown( $text, $key )`: Liste unbekannter Platzhalter, für die Warnung im Editor.
- `brevo_params( $values )`: Werte als Brevo-`params` in Großbuchstaben (`VORNAME`, `ABSAGE_LINK` …).
- `when( $start, $now )`: „today at 10:00 am“, „tomorrow at …“, sonst „on Tuesday, March 3, at …“.

## FFBooking_Mailer

- `render( $key, $booking, $extra = array() )`: baut eine Mail, verschickt nichts. Gibt `mail_key`, `subject`, `heading`, `html`, `text`, `to`, `headers`, `ics`, `ics_method`, `values`, `locale` zurück. `$extra` wie bei `values()`, dazu `texts` (Felder, die die gespeicherten Texte ersetzen, für die Live-Vorschau) und `to` (anderer Empfänger, für die Test-Mail). Schaltet für die Dauer auf die Sprache des Termintyps.
- `send( $key, $booking, $extra = array() )`: prüft `enabled()`, rendert, verschickt. Rückgabe bool.
- Wrapper: `send_confirmation( $booking, $event )`, `send_notification( $booking, $event )` (operator_new), `send_reminder( $booking, $event )`, `send_cancellation( $booking, $extra )` mit `by` und `message`, `send_rescheduled( $booking, $old_booking, $extra )`. Beide Absage- und Verschoben-Wrapper schicken auch die Mail an die Betreiber*in, bei `by = operator` keine Absage an sie selbst.
- `notify_tech( $subject, $message )`: technische Hinweise an `tech_email`, höchstens einmal am Tag je Betreff.
- Links: `cancel_url()`, `reschedule_url()` (Parameter `ffbooking_reschedule`), `operator_cancel_url()` (Parameter `ffbooking_operator_cancel`, `''` ohne Schlüssel), `outlook_url()`, seit 1.10 `google_url()` und `microsoft365_url()`. Apple: `FFBooking_Calendar_File::url()` (Parameter `ffbooking_ics`).
- Logo (seit 1.10): `logo_html()` für Plugin-Mail und Startvorlage, `logo_position()` liest `mail_logo_position` (`top` oder `bottom`).
- `ics_content( $booking, $event, $method )`: Kalenderdatei mit SEQUENCE aus `ics_sequence`. PUBLISH nur beim Abruf über den Link.
- Gestaltung: `fonts()`, `font_stack()`, `radius( 'card' | 'button' )`, `timezone_label()`.

### Filter und Aktionen

| Name | Art | Argumente | Wer |
|---|---|---|---|
| `ffbooking_mail_transport` | Filter, Standard `false` | `$handled, $key, $booking, $mail, $extra` | Paket 3: `true` heißt „Brevo hat verschickt“, dann geht keine Plugin-Mail raus. |
| `ffbooking_placeholder_values` | Filter | `$values, $booking, $key, $extra` | frei |
| `ffbooking_mail_fixed_parts` | Filter | `$parts` (`block`, `actions`), `$key, $booking, $event, $values` | frei, Ausgabe läuft durch wp_kses |
| `ffbooking_reschedule_available` | Filter, Standard `false` | `$available, $booking, $event` | Paket 4 gibt `true`, sobald die Verschieben-Seite steht. Erst dann zeigen die Mails den Verschieben-Knopf. |
| `ffbooking_booking_ready` (bis zur Prüfung 1.9.0 `ffbooking_booking_created`, das feuerte dann zweimal) | Aktion | `$booking` (DB-Zeile), `$event` | ausgelöst in `FFBooking_Bookings::announce_created()` nach dem Brevo-Abgleich in der REST-Buchung |
| `ffbooking_reminder_changed` | Aktion | `$booking, $event, $enabled` | ausgelöst von `FFBooking_Cron::recalculate()` für Buchungen im Zustand `scheduled`. Paket 3 plant bei Brevo neu oder löscht. |
| `ffbooking_booking_rescheduled` | Aktion | `$booking, $old_booking` | Paket 4 löst aus, Paket 3 hört |
| `ffbooking_booking_cancelled` | Aktion | `$booking, $by` | Paket 4 löst aus, Paket 3 hört |
| `ffbooking_mail_card_after_mode` | Aktion | `$key, $event_type_id` (0 global) | Paket 2 ruft in jeder Karte auf, Paket 3 zeigt dort die Brevo-Auswahl |

Beispiel Paket 3:

```php
add_filter( 'ffbooking_mail_transport', function ( $handled, $key, $booking, $mail, $extra ) {
	if ( $handled || FFBooking_Mail_Texts::is_operator( $key ) ) {
		return $handled;
	}
	$params = FFBooking_Placeholders::brevo_params( $mail['values'] );
	return FFBooking_Brevo_Mails::send_template( $key, $mail['to'], $params ); // false heißt Rückfall auf die Plugin-Mail
}, 10, 5 );
```

## Erinnerung (FFBooking_Cron)

- Hook `FFBooking_Cron::HOOK_REMINDERS` (`ffbooking_send_reminders`) läuft alle 15 Minuten (Intervall `ffbooking_15min`).
- Verschickt Buchungen mit Status `confirmed`, `reminder_state = open`, `reminder_at <= jetzt`, Termin in der Zukunft. Vor dem Versand wird die Zeile auf `sent` gesetzt, so gibt es keine doppelte Mail.
- `scheduled` heißt: Brevo verschickt, der Cron fasst die Buchung nicht an.
- `reminder_minutes( $event )`, `reminder_at( $start, $event_or_minutes )`, `initial_fields( $event, $start )` (für neue Buchungen).
- `set_state( $id, $state, $only_if = null )`: setzt den Zustand, mit `$only_if` nur aus diesem Zustand heraus. Rückgabe ob eine Zeile geändert wurde.
- `recalculate( $event_type_id, $event = null )`: nach jeder Änderung an Erinnerung oder „verschicken“ des Termintyps aufrufen (Paket 2). Rechnet `reminder_at` offener Buchungen neu, schaltet ab oder wieder an.

## FFBooking_Bookings

- `create()` setzt `operator_token`, `reminder_at` und `reminder_state`.
- `announce_created( $id, $event )` löst `ffbooking_booking_ready` aus. `ffbooking_booking_created` bleibt die ältere Aktion aus dem REST-Weg mit `$payload`.
- `get_by_operator_token( $token )`: Buchung zum Absage-Link der Betreiber*in.
- `set_reminder( $id, $state, $brevo_reminder_id = null )`: Zustand und Brevo-ID zusammen setzen (Paket 3).
- `bump_ics_sequence( $id )`: SEQUENCE erhöhen. Paket 4 ruft das vor jeder Verschoben- und Absage-Mail auf und liest die Buchung danach neu.
- `cancel( $id, $notify_client )` ist noch der alte Stand. Paket 4 erweitert um `cancelled_by`, `cancel_message`, `bump_ics_sequence()` und `ffbooking_booking_cancelled`.

## Hinweise je Paket

Paket 2:
- `FFBooking_Event_Types::save()` speichert die neuen Spalten noch nicht. Bis dahin verliert auch „Duplizieren“ sie. Speichern mit `FFBooking_Mail_Texts::encode_event()` und danach `FFBooking_Cron::recalculate( $id )`.
- Live-Vorschau und Test-Mail über `render()` mit `texts` und `to`, Vorschau-Buchung selbst bauen (keine echte Buchung nötig, `event` mitgeben).
- Oberfläche für `mail_footer`, `mail_font`, `mail_corners`, `tech_email` fehlt noch.

Paket 3:
- Transport-Filter, `brevo_params()`, `set_reminder()`, Zustand `scheduled`, `ffbooking_reminder_changed`. Fehler an Fine über `notify_tech()`.

Paket 4:
- `ffbooking_reschedule_available` auf `true`, Parameter `ffbooking_reschedule` und `ffbooking_operator_cancel` auswerten.
- Vor den Mails `bump_ics_sequence()`, dann `send_rescheduled()` oder `send_cancellation( $booking, array( 'by' => …, 'message' => … ) )`.
- Buchungen vor 1.9.0 haben keinen `operator_token`, ihre Mail an die Betreiber*in zeigt keinen Absage-Link.
- Export und Löschen von `cancel_message` und `rescheduled_from` im Datenschutz-Werkzeug macht Paket 5.

## Ergänzungen aus Paket 2 (Reiter E-Mails, 05.12.2026)

Branch `claude/mails-2-reiter-c479ba`. Neue Klasse `FFBooking_Mails_Admin` in `includes/class-ffb-mails-admin.php`, damit `class-ffb-admin.php` nur Einhängepunkte bekommt.

Karte je Mail (global im Reiter E-Mails, beim Termintyp im Abschnitt E-Mails):

```html
<details class="ffb-mail-card" data-ffb-mail="{key}" data-ffb-event="{event_type_id}">
  <summary>…</summary>
  <div class="ffb-mail-card__body">
    <!-- do_action( 'ffbooking_mail_card_after_mode', $key, $event_type_id ) -->
    <div class="ffb-mail-card__grid">
      <div class="ffb-mail-plugin-fields">… Haken/Auswahl verschicken, Betreff, Überschrift, Platzhalter, Texte, Knöpfe …</div>
      <div class="ffb-mail-preview">… Vorschau …</div>
    </div>
  </div>
</details>
```

- Die Karten stehen im selben Formular wie die übrigen Felder: global im Einstellungsformular (`save_settings`), beim Termintyp im Termintyp-Formular (`save_event_type`). Nonce und `manage_options` sind beim Speichern geprüft.
- Feldnamen: global `ffb_mail[{key}][subject|heading|intro|outro|send]`, Termintyp `ffb[mail_texts][{key}][…]`. Global kommt `send` als `0` (verstecktes Feld) oder `1`, beim Termintyp `''`, `on`, `off`.
- Ist Brevo gewählt, blendet die Klasse `ffb-mail-card--brevo` an der Karte die Felder der Plugin-Mail aus (CSS ist da). Paket 3 setzt die Klasse per JS.

Neue Filter und Aktionen:

| Name | Art | Argumente | Wer |
|---|---|---|---|
| `ffbooking_mail_texts_saved` | Aktion | `$event_type_id` (0 global) | Paket 2 löst aus, nachdem die Texte gespeichert sind, im selben Aufruf vor der Weiterleitung. Paket 3 liest dort seine eigenen `$_POST`-Felder aus den Karten und speichert sie. |
| `ffbooking_reminder_via_brevo` | Filter, Standard `false` | `$via_brevo, $event_type_id` | Paket 3 gibt `true`, wenn die Erinnerung des Termintyps als Brevo-Vorlage rausgeht. Dann fehlt beim Erinnerungsfeld der Hinweis zu WP-Cron. |
| `ffbooking_mail_brevo_count` | Filter, Standard `0` | `$count` | Paket 3 liefert, wie viele Mails global als Brevo-Vorlage rausgehen. Der Einrichtungsstand zeigt dann „Brevo-Vorlage für 3 von 8“ (ohne Anfrage-Mails, mit `followup`). |

Neue Funktionen außerhalb der neuen Klasse:

- `FFBooking_Mailer::deliver( $mail, $booking )`: verschickt ein Ergebnis von `render()` als Plugin-Mail mit Kalenderdatei, ohne `enabled()` und ohne `ffbooking_mail_transport`. Für die Test-Mail.
- `FFBooking_Event_Types::mail_fields( $data )` und `clean_language( $value )`. `save()` speichert die Spalten ab Schema 6 jetzt, aber nur wenn die Schlüssel in `$data` stehen. Duplizieren übernimmt sie damit.
- Nach dem Speichern eines Termintyps ruft `FFBooking_Mails_Admin::after_event_saved()` `FFBooking_Cron::recalculate()` auf. Ändert sich global „Erinnerung verschicken“, rechnet `save_global()` alle Termintypen neu.

AJAX (Nonce `ffbooking_mail`, Feld `nonce`): `ffbooking_mail_preview` und `ffbooking_mail_test` mit `mail_key`, `event_id`, `is_event`, `texts[…]`, `language`, `design[mail_font|mail_corners|mail_footer]`. Ungespeicherte globale Texte und Gestaltung kommen über Filter auf `option_ffbooking_mail_texts` und `option_ffbooking_settings` in `render()`.

## Ergänzungen aus Paket 3 (Brevo-Vorlagen)

Neue Klasse `FFBooking_Brevo_Mails` (`includes/class-ffb-brevo-mails.php`), gestartet in `ffbooking_init()` nach `FFBooking_Privacy::init()`.

- Speicher: Option `ffbooking_brevo_templates` mit `global => [ Mail => ID ]` und `events => [ Termintyp-ID => [ Mail => ID ] ]`. Beim Termintyp heißt ein fehlender Eintrag „wie global“, `0` heißt Plugin-Mail. Weitere Optionen: `ffbooking_brevo_mail_status` (letzter Fehler, gelber Hinweis), `ffbooking_brevo_pending_deletes` (Löschen bei Brevo wiederholen). Transients: `ffbooking_brevo_pause`, `ffbooking_brevo_retry_deletes`, `ffbooking_brevo_tpl_*`.
- `template_for( $key, $event )`: wirksame Vorlage, 0 heißt Plugin-Mail. `choice()`, `save_choice( $key, $event_type_id, $id | 'inherit' )` mit Prüfung auf `params.ABSAGE_LINK`.
- `selector_html( $key, $event_type_id )`: die Auswahl samt Knöpfen „Neu laden“ und „Startvorlage in Brevo anlegen“. Sie hängt an `ffbooking_mail_card_after_mode` und speichert auf zwei Wegen: sofort beim Ändern per AJAX (`wp_ajax_ffbooking_brevo_template`, rote Meldung direkt in der Karte) und mit dem Formular über `ffbooking_mail_texts_saved( $event_type_id )` aus Paket 2 (Feld `ffb_brevo_mail[Mail]`, nur Geändertes geht zu Brevo, Fehler beim nächsten Seitenaufruf rot). Ist Brevo wirksam, setzt das Skript an `.ffb-mail-card` die Klasse `ffb-mail-card--brevo`, das CSS von Paket 2 blendet dann `.ffb-mail-plugin-fields` aus. Die Auswahl enthält „Plugin-Mail“, Paket 2 braucht also keinen eigenen Schalter für den Weg.
- `forget_reminder( $booking )`: löscht eine eingeplante Erinnerung bei Brevo, sonst Wiederholung stündlich. Für Paket 5: beim Löschen einer Buchung im Datenschutz-Werkzeug aufrufen.
- `brevo_reminder_id = 'rejected'`: Brevo wollte die Erinnerung nicht im Voraus annehmen, der Cron verschickt sie zum Zeitpunkt (über Brevo sofort oder als Plugin-Mail).
- Auf `ffbooking_booking_rescheduled` rechnet Paket 3 `reminder_at` und `reminder_state` der Buchung neu (`FFBooking_Cron::initial_fields()`), aber nur, wenn es eine eingeplante Brevo-Erinnerung gab oder die Erinnerung eine Brevo-Vorlage hat. Paket 4 sollte das beim Verschieben ohnehin selbst tun, das Ergebnis ist dasselbe.
- `FFBooking_Brevo::status_attributes()`, `next_open()`, `refresh_status( $email, $booking )` (PUT, legt keinen Kontakt an). `STATUS_ATTRIBUTES` (`FFB_TERMIN_DATUM` Typ date, `FFB_STATUS` Typ text) legt „Verbindung testen“ mit an. Werte von `FFB_STATUS`: `gebucht`, `verschoben`, `abgesagt`, fest deutsch.

## Ergänzt von Paket 4 (Verschieben und Absage)

- `rescheduled_from` ist JSON: `{"start_utc":"…","end_utc":"…","event_type_id":1}`. Schreiben mit `FFBooking_Bookings::encode_previous( $booking )`, lesen mit `decode_previous( $booking )` (leer bei Unlesbarem). `FFBooking_Placeholders::values()` liest das JSON für `{alter_termin}`, wenn kein `old_booking` mitkommt (kleine Ergänzung in Paket 1).
- `FFBooking_Bookings::cancel( $id, $notify_client = true, $by = 'client', $message = '' )`: setzt `cancelled_by` und (nur bei `operator`) `cancel_message`, sagt nur `confirmed` ab, erhöht `ics_sequence`, schickt die Mails, löst `ffbooking_booking_cancelled( $booking, $by )` aus. `$booking` ist die Zeile nach der Absage.
- `FFBooking_Bookings::reschedule( $booking, $event, $start, $answers )`: Prüfung unter `GET_LOCK` ohne die eigene Buchung, schreibt Zeit, Termintyp, Antworten, `rescheduled_from`, `rescheduled_at`, `reminder_at`, `reminder_state` (über `FFBooking_Cron::initial_fields()`; `brevo_reminder_id` bleibt stehen, Paket 3 löscht die alte Erinnerung über `$old_booking`). Danach Google, `bump_ics_sequence()`, `send_rescheduled()`, `FFBooking_Brevo::upsert_contact()` wie bei der Buchung, dann `ffbooking_booking_rescheduled( $moved, $old )`.
- Weitere: `reschedule_state( $booking, $event, $now )` (`ok`, `cancelled`, `past`, `not_allowed`, `too_late`), `questions_to_ask()`, `merge_answers()`, `payload( $row )` (Daten wie bei der Buchung für Google und Brevo), `clean_message()`.
- Verfügbarkeit: `get_slots( …, $now, $ignore )`, `validate_slot( $event, $start, $ignore )`, `booked_spans( $from, $to, $ignore_id )`, `conflicts_with_bookings( …, $ignore_id )`, `own_google_spans()`, `subtract_spans()`.
- Google: `FFBooking_Google::move_event( $booking, $event, $old, $old_event )`, `build_description()`.
- REST: `GET slots?reschedule=<token>` (ohne Selbstblockade, Antwort mit `reschedule.ask`), `POST reschedule`, `POST operator-cancel`.
- Filter `ffbooking_reschedule_available` hängt `FFBooking_Shortcode::reschedule_available()` an: true, wenn `allow_reschedule` des Termintyps an ist.

## Ergänzungen aus Version 1.10

Datenbank Version 7. Neue Spalten Termintyp: `requires_approval` (0), `hold_hours` (72, höchstens 720), `followup_minutes` (1440). Neue Spalten Buchung: `hold_until`, `confirmed_at`, `created_by` (Benutzerkonto, 0 = online), `followup_at`, `followup_state` (`''`, `open`, `sent`, `off`), `brevo_off` (1 = eigener Eintrag ohne Haken für Brevo, dann geht zum Kontakt nichts an Brevo, siehe `FFBooking_Brevo::wants_contact()`). Neue Tabelle `ffbooking_history`. Zustände in `status`: `confirmed`, `cancelled`, `pending`, `declined`, `expired`, `withdrawn`.

Platzhalter: `{frist}` in `request_received` und `operator_request`, `{nachricht}` auch in `request_declined`. Anfrage-Mails und `followup` kennen keinen Meet-Link und keinen Verschieben-Link.

- `FFBooking_Mailer::send_request_mail( $mail_key, $booking, $event )`, `decision_url( $booking )` (enthält den Schlüssel der Betreiber*in, nie an die Person geben).
- `FFBooking_Mailer::send_followup( $booking, $event )`, `FFBooking_Followup::enabled( $event )`, `sync()`, `set_off()`.
- `FFBooking_Requests::confirm()`, `decline()`, `withdraw()`, `expire_due()`. Filter `ffbooking_request_rate_limit` und `ffbooking_ics_rate_limit` (falsche Schlüssel in zehn Minuten, richtige zählen nicht).
- `FFBooking_Bookings::hold_until( $event, $start )`: Ende der Frist, spätestens 12 Stunden vor Beginn (Filter `ffbooking_hold_margin_hours`), unter 24 Stunden Vorlauf die Hälfte der Zeit.
- `FFBooking_History::record()`, `record_mail()`, `for_bookings()`, `delete_for()`.
- Haken in der Buchungsliste: `ffbooking_bookings_above_list` (`$scope`), `ffbooking_bookings_row_actions` (`$row`, `$event`, `$scope`). `$scope` kann auch `requests` sein.
- Meldungen an die Betreiber*in mit eigener Absenderadresse (`notify_from_email`): keine Antwortadresse der Person im Kopf, dafür Knopf „Antworten“. Auf dem Ersatzweg steht die Antwortadresse wieder im Kopf.
