# Plan: Buchungs-E-Mails bearbeiten, Brevo-Vorlagen und Bedienung

Stand: 04.12.2026 · Status: Plan, nichts gebaut, alle Fragen entschieden, wartet auf Fines Freigabe (BP-56) · Basis: Branch `claude/eager-goldberg-d0907f` bis Commit f9f0da7 (1.9.0 mit geheimen Feldern und Einrichtung per Link) · Geschrieben auf Branch `claude/plan-mails-ux-190-d86f23`

## Fines Entscheidungen vom 04.12.2026

- Bearbeitet werden Textbausteine, nicht die ganze Mail. Je E-Mail: Betreff, Überschrift, Text oben, Text unten, mit Platzhaltern. Terminangaben, Meet-Button, Absage-Link und Kalenderdatei setzt das Plugin immer selbst. So kann keine Mail ohne Absage-Link rausgehen.
- Je E-Mail wählbar: Plugin-Mail oder Brevo-Vorlage. Auswahlliste der aktiven Vorlagen aus dem Brevo-Konto, dazu ein Knopf, der eine fertige Startvorlage in Brevo anlegt. Scheitert Brevo, geht die Plugin-Mail raus und die Betreiber*in bekommt einen Hinweis.
- Texte gelten global. Beim Termintyp lassen sich einzelne Mails überschreiben, auch mit einer anderen Brevo-Vorlage. Leer heißt: globaler Text.
- Kein vierter Einrichtungslink für Texte. Die Texte pflegt die Webdesigner*in im Backend.
- Sprache je Termintyp: „wie die Website“, Deutsch oder Englisch. Standardtexte, Datum und Uhrzeit kommen dann in dieser Sprache.
- Gestaltung: freie Fußzeile (Signatur, Impressum, Kontakt), Schriftwahl aus mailsicheren Schriften, Ecken rund oder eckig. Farben und Logo bleiben im Design-Reiter.
- Alles kommt zusammen in 1.9.0. Live bleibt bis dahin 1.8.1.
- Zusätzlich in 1.9.0: Kalender-Knöpfe in der Bestätigung, „Termin verschieben“ für Endkund*innen, Absage durch die Betreiber*in mit kurzer Nachricht.

Nachgefragt und entschieden (Fine, 04.12.2026, zweite Runde):
- Erinnerungszeitpunkt je Termintyp frei wählbar in Stunden und Minuten vor dem Termin, ohne vorgegebene Auswahl. Ab Werk 24 Std. 0 Min. wie heute. Ausschalten über den Haken „Diese E-Mail verschicken“.
- Beim Verschieben darf die Endkund*in auch den Termintyp wechseln.
- Startvorlagen in Brevo heißen „Fines Finest Booking: Bestätigung“, „Fines Finest Booking: Erinnerung“ usw. (Fine, dritte Runde: ihr Name soll auftauchen). Das widerspricht nicht der Entscheidung vom 04.12.2026, denn die Vorlagennamen sieht nur, wer das Brevo-Konto nutzt, keine Endkund*in.
- Erinnerung über Brevo (Fine, dritte Runde): Ist für die Erinnerung eine Brevo-Vorlage gewählt, plant das Plugin sie bei der Buchung direkt bei Brevo ein. Zusätzlich schreibt es Termin-Datum und Status an den Kontakt, damit eigene Brevo-Automationen möglich sind. Bleibt die Erinnerung eine Plugin-Mail, weist ein Hinweis auf WP-Cron und einen echten Cronjob beim Hosting hin.
- Getestet wird mit Fines eigenem Brevo-Konto (Fines Finest).

## Wer bekommt wann welche E-Mail

| E-Mail | An | Wann | Heute | Neu |
|---|---|---|---|---|
| Bestätigung | Endkund*in | sofort nach der Buchung | fester Text, Kalenderdatei | Textbausteine oder Brevo-Vorlage, Kalender-Knöpfe, Link „Verschieben“ |
| Erinnerung | Endkund*in | etwa 24 Std. vorher (nicht bei Buchung unter 25 Std.) | fester Text | Zeitpunkt je Termintyp in Std. und Min., Textbausteine oder Brevo-Vorlage, Link „Verschieben“ |
| Verschoben | Endkund*in | nach dem Verschieben | gibt es nicht | neue Mail mit neuer Kalenderdatei (alte wird abgesagt) |
| Absage | Endkund*in | nach Absage durch Endkund*in oder Betreiber*in | fester Text | Textbausteine oder Brevo-Vorlage, bei Absage durch die Betreiber*in mit deren Nachricht |
| Neue Buchung | Betreiber*in | sofort | fester Text, Reply-To auf die Endkund*in | Textbausteine oder Brevo-Vorlage |
| Verschoben | Betreiber*in | nach dem Verschieben | gibt es nicht | neue Mail, alter und neuer Termin |
| Absage | Betreiber*in | nach Absage durch Endkund*in | fester Text | Textbausteine oder Brevo-Vorlage |

Nicht bearbeitbar bleiben die Technik-Mails: Testmail, Störungsmeldung Google, die Mails der Einrichtung per Link. Ihr Grundtext ist absichtlich fest (Entscheidung vom 04.12.2026).

## Bearbeiten im Reiter E-Mails

Der Reiter E-Mails bekommt oben die bisherigen Felder (Benachrichtigung an, Absender, Buchungsseite) und darunter eine Liste der sieben Mails aus der Tabelle. Je Mail eine aufklappbare Karte:

1. Weg: „Plugin-Mail“ oder „Brevo-Vorlage“ (Auswahl erst sichtbar, wenn ein Brevo-Schlüssel gespeichert ist).
2. Bei Plugin-Mail: Betreff (einzeilig), Überschrift (einzeilig), Text oben, Text unten. Die beiden Textfelder sind einfache Editoren mit Fett, Kursiv, Link und Absatz (`wp_editor` im Modus `teeny`, ohne Medien-Knopf, ohne HTML-Reiter). Darüber eine Leiste mit Knöpfen für die Platzhalter, ein Klick setzt `{vorname}` an die Stelle des Cursors.
3. Rechts die Vorschau mit Beispieldaten (Sophie Beispiel, morgen 10 Uhr, Meet-Link, Absage-Link), die sich beim Tippen sofort ändert. Die Vorschau rendert genau dieselbe Funktion wie der Versand, nicht eine Nachbildung.
4. Knöpfe: „Test-E-Mail an mich“ (an die Adresse der angemeldeten Person, mit Beispieldaten und `[Test]` im Betreff) und „Auf Standard zurücksetzen“ (mit Rückfrage, löscht nur die Texte dieser Mail).
5. Ein Haken „Diese E-Mail verschicken“ für die Erinnerung und die beiden Mails an die Betreiber*in. Bestätigung, Absage und Verschoben an die Endkund*in lassen sich nicht abschalten, weil sonst der Absage-Link fehlt.

Standardtexte stehen als Platzhaltertext in den leeren Feldern. Leer gespeichert heißt: Standard. Der Standard ist übersetzt. Erst wer etwas einträgt, hat eigenen Text. So bleiben Mails nach einem Update mit verbesserten Standardtexten aktuell, solange niemand sie geändert hat.

Was das Plugin immer selbst setzt und was nicht im Editor steht: Logo, Farbbalken, der Block mit Termin, Wann, Dauer, Wo, der Button „Videocall beitreten“, die Zeile mit Absage- und Verschieben-Link, die Kalenderdatei, die Kalender-Knöpfe, die Fußzeile.

Speicher: Option `ffbooking_mail_texts` (Schlüssel je Mail, je Feld) und beim Termintyp eine Spalte `mail_texts` (JSON, nur Abweichungen). Das braucht eine neue `FFBOOKING_DB_VERSION`.

Sicherheit: Texte gehen beim Speichern durch `wp_kses()` mit derselben schmalen Liste wie heute im Mail-Rahmen (p, br, strong, em, a mit href). Platzhalter werden beim Versand eingesetzt, Werte aus der Buchung immer mit `esc_html()`, Links mit `esc_url()`. Betreff ohne HTML, ohne Zeilenumbrüche.

## Platzhalter

| Platzhalter | Inhalt | Plugin-Mail | Brevo-Vorlage (`params`) |
|---|---|---|---|
| `{vorname}` | erstes Wort des Namens | ja | `params.VORNAME` |
| `{name}` | ganzer Name | ja | `params.NAME` |
| `{termintyp}` | Titel des Termintyps | ja | `params.TERMINTYP` |
| `{datum}` | „Dienstag, 3. März 2026“ | ja | `params.DATUM` |
| `{uhrzeit}` | „10:00“ bzw. „10:00–10:30“ | ja | `params.UHRZEIT` |
| `{dauer}` | „30 Minuten“ | ja | `params.DAUER` |
| `{ort}` | Meet, Telefon oder Ortsangabe | ja | `params.ORT` |
| `{meet_link}` | Adresse des Videocalls | ja | `params.MEET_LINK` |
| `{absage_link}` | Absage-Seite | ja (steht auch immer im festen Teil) | `params.ABSAGE_LINK` |
| `{verschieben_link}` | Verschieben-Seite | ja | `params.VERSCHIEBEN_LINK` |
| `{buchungsseite}` | Seite zum neu Buchen | ja | `params.BUCHUNGSSEITE` |
| `{website}` | Name der Website | ja | `params.WEBSITE` |
| `{nachricht}` | Nachricht der Betreiber*in bei Absage | nur Absage | `params.NACHRICHT` |
| `{alter_termin}` | Datum und Uhrzeit vor dem Verschieben | nur Verschoben | `params.ALTER_TERMIN` |
| `{email}`, `{telefon}`, `{quelle}`, `{antworten}` | Angaben der Buchung | nur Mails an die Betreiber*in | `params.EMAIL` usw. |
| Kalenderdatei | `.ics` | Anhang wie heute | Anhang `attachment` mit `content` (base64) und `name` |
| Kalender-Knöpfe | Links zu Google und Outlook | im festen Teil | `params.GOOGLE_KALENDER_LINK`, `params.OUTLOOK_LINK` |

Unbekannte Platzhalter bleiben stehen und die Vorschau markiert sie rot, damit Tippfehler auffallen. `{antworten}` enthält Text der Endkund*in und geht deshalb nur an die Betreiber*in.

## Brevo-Vorlage statt Plugin-Mail

Fakten von Brevo (Quellen am Ende):

- Versand über `POST https://api.brevo.com/v3/smtp/email` mit `templateId` und `params`. In der Vorlage stehen die Werte als `{{params.VORNAME}}`. `params` wirken nur bei Vorlagen im neuen Vorlagenformat von Brevo.
- Mit `templateId` gelten Absender und Betreff der Vorlage, solange die Anfrage sie nicht überschreibt. `htmlContent` und `textContent` werden dann ignoriert.
- Anhänge: Feld `attachment` mit `content` (base64) und `name`. `.ics` steht auf der Liste erlaubter Endungen. Bei Vorlagen im alten Format ignoriert Brevo Anhänge still.
- Erfolg: HTTP 201 mit `messageId`. Fehler kommen als 400 mit `code` und `message` (`invalid_parameter`, `not_enough_credits`, `permission_denied`, `unauthorized` und andere).
- Aktive Vorlagen für die Auswahlliste: `GET /v3/smtp/templates?templateStatus=true` liefert `id`, `name`, `subject`, `isActive`, `sender` und mehr. Grenze: 300 Anfragen je Stunde für alle Endpunkte unter `/v3/smtp/` außer dem Versand. Die Liste wird darum 10 Minuten gespeichert und mit „Neu laden“ frisch geholt.
- Vorlage anlegen per Schnittstelle: `POST /v3/smtp/templates` (Endpunkt im Index der Brevo-Referenz gelistet, Felder beim Bau nachlesen).
- Tracking: Öffnungen und Klicks lassen sich nur im Enterprise-Tarif abschalten (`removeTrackingPixel` wird sonst still ignoriert). Daneben gibt es je Empfänger*in `contactPixelTrackingConsent`, das nur wirkt, wenn das Konto die Einwilligung zum Tracking pro Kontakt eingeschaltet hat.
- Brevo kann Mails zeitversetzt schicken (`scheduledAt` im Format `YYYY-MM-DDTHH:mm:ss.SSSZ`, Antwort 202, Versand bis zu 5 Minuten später). Löschen per `DELETE /v3/smtp/email/{identifier}` mit `messageId` oder `batchId`, Antwort 204. Nicht belegt: wie weit im Voraus Brevo eine Mail annimmt. Das Plugin nutzt das für die Erinnerung (siehe unten).

Nicht belegt bei Brevo (beim Bau mit einem echten Konto prüfen): Bedingungen und Ersatzwerte in Vorlagen (`{% if %}`, `default`), ob `params` HTML maskieren, die Größengrenze für Anhänge, die genaue Antwort bei einer IP, die nicht unter „Autorisierte IPs“ steht (Brevo schreibt nur, dass solche Anfragen sofort abgelehnt werden), das Tageslimit im kostenlosen Tarif und ob es Transaktionsmails einschließt.

Ablauf beim Versand über Brevo:

1. Plugin baut alle Werte und die Kalenderdatei wie für die Plugin-Mail.
2. Anfrage an Brevo mit `templateId`, `to` (Name und Adresse), `params`, `attachment`, bei Mails an die Betreiber*in `replyTo` auf die Endkund*in, `tags` „ffbooking“ und Art der Mail.
3. Antwort 201: fertig, `messageId` steht im Protokoll der Buchung.
4. Jede andere Antwort, Zeitüberschreitung (10 Sekunden) oder fehlender Schlüssel: Plugin schickt sofort seine eigene Mail mit den Texten aus dem Reiter. Der Fehler landet in der Liste „Letzte Fehler“, die Betreiber*in bekommt höchstens einmal am Tag eine Mail „Brevo-Vorlage konnte nicht verschickt werden, die Plugin-Mail ist rausgegangen“ und das Dashboard zeigt einen gelben Hinweis, bis der nächste Versand über Brevo klappt.
5. Ist die gewählte Vorlage in Brevo gelöscht oder deaktiviert, zeigt der Reiter das beim Laden der Liste rot an.

Startvorlage: Der Knopf „Startvorlage in Brevo anlegen“ legt je Mail eine Vorlage im neuen Format an, Name „Fines Finest Booking: Bestätigung“ usw., mit dem Aufbau der Plugin-Mail, den Farben aus dem Design-Reiter, dem Logo als Bildadresse und allen Platzhaltern. Danach steht sie in der Auswahl. Die Webdesigner*in kann sie im Brevo-Editor weiter gestalten.

Hinweis im Reiter, ehrlich formuliert: Bei Brevo zählt Brevo Öffnungen und Klicks, auch bei Buchungsmails. Abschalten geht nur im Enterprise-Tarif. Das gilt auch für Plugin-Mails, wenn Fluent SMTP oder ein anderes Plugin sie über Brevo schickt. Der Absage-Link bleibt sicher, weil die Absage erst nach einem Klick auf „Ja, Termin absagen“ passiert. Ein Link-Scanner, der die Adresse öffnet, sagt nichts ab.

## Erinnerungszeitpunkt je Termintyp

- Neues Feld beim Termintyp „Erinnerung … Std. … Min. vor dem Termin“, frei eintragbar, ab Werk 24 Std. 0 Min. Höchstens 30 Tage, mindestens 5 Minuten.
- Die Regel „keine Erinnerung, wenn kurz vorher gebucht“ rechnet mit dem eingestellten Wert plus einer Stunde statt fest mit 25 Stunden.
- Der Cron läuft heute stündlich. Bei kurzen Abständen (unter 2 Std.) läuft er alle 15 Minuten, sonst käme eine Erinnerung „10 Minuten vorher“ bis zu einer Stunde zu spät. Auf ruhigen Seiten ohne echten Cronjob kann WP-Cron trotzdem zu spät laufen, das sagt ein Hinweis beim Feld.
- Bestehende Buchungen behalten ihren Zeitpunkt nicht fest: Ändert man den Wert, gilt er für alle noch nicht erinnerten Termine dieses Typs. Bei Erinnerungen, die schon bei Brevo eingeplant sind, plant das Plugin sie dabei neu ein.
- Hinweis beim Feld, wenn die Erinnerung eine Plugin-Mail ist: „WordPress verschickt die Erinnerung nur, wenn jemand die Website aufruft. Für pünktliche Erinnerungen richte beim Hosting einen Cronjob ein oder wähle für die Erinnerung eine Brevo-Vorlage.“ Dazu der Zeitpunkt des letzten Laufs aus dem Einrichtungsstand.

### Erinnerung bei Brevo einplanen

- Ist für die Erinnerung eine Brevo-Vorlage gewählt, schickt das Plugin sie gleich nach der Buchung mit `scheduledAt` an Brevo. Brevo verschickt sie pünktlich, auch wenn niemand die Website aufruft. Die Antwort (202 mit `messageId` bzw. `batchId`) speichert das Plugin an der Buchung.
- Absage: Das Plugin löscht die eingeplante Mail bei Brevo (`DELETE`). Verschieben: löschen und neu einplanen. Ändert sich der Erinnerungszeitpunkt beim Termintyp, ebenso.
- Scheitert das Einplanen (Brevo lehnt ab, etwa weil der Termin zu weit in der Zukunft liegt, oder ist nicht erreichbar), merkt sich das Plugin die Erinnerung und der Cron verschickt sie wie heute, über Brevo sofort oder als Plugin-Mail im Rückfall.
- Scheitert das Löschen bei einer Absage, versucht der Cron es stündlich bis zum Versandzeitpunkt erneut. Klappt es bis dahin nicht, bekommt die Betreiber*in eine Mail, dass eine Erinnerung zu einem abgesagten Termin rausgehen könnte.
- Der Klicktest prüft mit Fines Brevo-Konto, wie weit im Voraus Brevo einplant und ob das Löschen sofort greift.

### Termin-Datum und Status für eigene Brevo-Automationen

- Neben dem Textfeld `FFB_TERMIN_AM` schreibt das Plugin zwei neue Kontaktattribute: `FFB_TERMIN_DATUM` (Typ Datum in Brevo, nur der Tag) und `FFB_STATUS` (Text: gebucht, abgesagt, verschoben). „Verbindung testen“ legt beide an, so wie heute die anderen FFB-Attribute.
- Bei Absage und Verschieben aktualisiert das Plugin beide Werte. Eine eigene Automation in Brevo kann so „1 Tag vor FFB_TERMIN_DATUM“ auslösen und Kontakte mit Status „abgesagt“ überspringen.
- Brevo-Attribute vom Typ Datum kennen keine Uhrzeit. Für Erinnerungen auf die Stunde genau bleibt das Einplanen über das Plugin der bessere Weg. Das steht in der Anleitung.
- Grenze: Ein Kontakt mit zwei offenen Terminen hat nur ein Datum, und zwar das des zuletzt gebuchten oder geänderten Termins. Steht auch in der Anleitung.
- Wer die Erinnerung ganz über eine eigene Automation schickt, nimmt beim Termintyp den Haken „Diese E-Mail verschicken“ raus.
- INSTALL bekommt einen Abschnitt „Erinnerung als Automation in Brevo“ mit Schritten.

## Sprache je Termintyp

- Neues Feld beim Termintyp „Sprache der E-Mails“: wie die Website (ab Werk), Deutsch, Englisch.
- Beim Versand schaltet das Plugin mit `switch_to_locale()` um und danach zurück. Standardtexte, Datumsformat und Monatsnamen kommen dann aus der Übersetzung. Für Deutsch braucht es das Sprachpaket von wordpress.org, das die Website beim Umschalten lädt. Fehlt es (zum Beispiel auf einer englischen Website ohne deutsches Paket), bleibt die Mail englisch und der Termintyp zeigt einen Hinweis.
- Eigene Texte gibt man beim Termintyp in der gewählten Sprache ein. Die globalen eigenen Texte gelten für alle Termintypen mit Sprache „wie die Website“.
- Die Mails an die Betreiber*in bleiben in der Sprache der Website.
- Auch die Absage- und Verschieben-Seite zeigt die Sprache des Termintyps.

## Gestaltung der Plugin-Mails

- Fußzeile: freies Feld mit Fett und Link, ab Werk der Name der Website wie heute. Gedacht für Signatur, Impressum, Kontakt. Hinweis: Geschäftliche Mails brauchen je nach Rechtsform Pflichtangaben, das Plugin prüft das nicht.
- Schrift: Auswahl aus Helvetica/Arial (ab Werk), Georgia, Verdana, Trebuchet MS, Tahoma. Andere Schriften zeigen viele Mailprogramme nicht.
- Ecken: rund (ab Werk) oder eckig, für Karte und Button.
- Farben und Logo kommen wie bisher aus dem Design-Reiter. Unter dem Design-Reiter steht ein Satz mit Link zum Reiter E-Mails.

## Zusätze für 1.9.0

### Kalender-Knöpfe in der Bestätigung

Unter dem Termin-Block zwei Textlinks „In Google Kalender eintragen“ und „In Outlook eintragen“. Google: `calendar.google.com/calendar/render?action=TEMPLATE` mit Titel, Zeit, Ort, Beschreibung. Outlook: `outlook.live.com/calendar/0/deeplink/compose` mit denselben Angaben. Die Kalenderdatei bleibt im Anhang. Keine Daten gehen an Google oder Microsoft, bevor die Endkund*in klickt. In der readme bei „External services“ ergänzen.

### Termin verschieben

- Neben „Absagen“ steht in Bestätigung und Erinnerung „Termin verschieben“. Der Link nutzt dasselbe Token wie die Absage, Parameter `ffbooking_reschedule`.
- Die Seite zeigt den gebuchten Termin und darunter den Kalender desselben Termintyps. Darüber steht „Anderen Termintyp wählen“ mit den Termintypen, die auf derselben Seite buchbar sind (Fines Entscheidung: Wechsel erlaubt). Name, E-Mail und Telefon sind schon ausgefüllt. Bleibt der Termintyp, werden auch die Antworten übernommen. Wechselt er, fragt die Seite die Fragen des neuen Termintyps neu ab, gleiche Fragen sind vorausgefüllt.
- Beim Wechsel des Termintyps: neuer Kalendertitel, neue Dauer, Puffer und Vor- und Nachbereitung des neuen Typs, Brevo-Attribut FFB_TERMINTYP wird aktualisiert, die Mails nennen alten und neuen Termintyp (`{alter_termin}` enthält dann beides). Ein Haken beim Termintyp „Wechsel zu diesem Termintyp beim Verschieben erlauben“ (ab Werk an), damit etwa ein bezahlter Termintyp nicht über Verschieben erreichbar ist.
- Beim Bestätigen: neuer Slot unter derselben Sperre wie eine Buchung (`GET_LOCK`), Google-Termin wird auf die neue Zeit verschoben (gleicher Termin, gleicher Meet-Link), Puffer-Einträge wandern mit, Erinnerung wird neu geplant, Brevo-Attribut FFB_TERMIN_AM wird aktualisiert.
- Mails: „Verschoben“ an die Endkund*in mit neuer Kalenderdatei (gleiche UID, höhere SEQUENCE, damit Kalenderprogramme den Termin ersetzen) und an die Betreiber*in.
- Grenzen: Verschieben nur bis zur Vorlaufzeit des Termintyps vor dem alten Termin. Danach zeigt die Seite „Zum Verschieben ist es zu kurzfristig, bitte melde dich direkt“ mit der Absenderadresse. Ein Haken beim Termintyp „Verschieben erlauben“ (ab Werk an).
- Im Backend zeigt die Buchung „verschoben am …, vorher …“.

### Absage durch die Betreiber*in mit Nachricht

Der Absagen-Knopf in der Buchungsliste öffnet statt des Browser-Dialogs ein kleines Feld „Nachricht an {name} (optional)“ und „Absagen und E-Mail schicken“. Die Nachricht steht in der Absage-Mail über dem Button „Neuen Termin buchen“ und ist als `{nachricht}` verfügbar. Ohne Nachricht bleibt alles wie heute. Die Betreiber*in bekommt bei eigener Absage keine Absage-Mail an sich selbst.

## Prüfung der Bedienung aus drei Sichten

Webdesigner*in (richtet ein, oft für mehrere Kund*innen):
- Gut: Einrichtungsstand mit Ampeln, Einrichtung per Link, Assistent für Google, alles in Reitern.
- Verbessern in 1.9.0: Mails mit Vorschau und Test, Startvorlage in Brevo, Rückfall bei Brevo-Fehler. Der Einrichtungsstand bekommt eine Zeile „E-Mails: Standardtexte“ bzw. „eigene Texte“ bzw. „Brevo-Vorlage für 3 von 7“, mit Link in den Reiter.
- Später: Einstellungen exportieren und importieren (Design, Texte, Termintypen, ohne Zugangsdaten), etwa 4 Std. Fine hat es für 1.9.0 nicht gewählt.

Betreiber*in der Website (bekommt die Buchungen, will nichts im WP-Admin tun):
- Gut: Benachrichtigung mit Reply-To, Störungsmail bei Google, alles Zuarbeiten über Links.
- Verbessern in 1.9.0: Absage mit Nachricht, Mail beim Verschieben, Hinweis per Mail, wenn Brevo nicht verschicken konnte.
- Später: Benachrichtigung an mehrere Adressen, tägliche Übersicht der Termine des Tages per Mail, Buchungen als Liste per Link ohne Login (bewusst später, weil Personendaten ohne Login heikel sind).

Endkund*in (bucht und bekommt Mails):
- Gut: klare Bestätigung, Kalenderdatei, Absage ohne Konto, Absage-Seite im Design der Website.
- Verbessern in 1.9.0: Kalender-Knöpfe, Verschieben statt Absagen und neu Buchen, Mails in der Sprache des Termintyps, Fußzeile mit Kontakt.
- Später: eine zweite Erinnerung (etwa zusätzlich 1 Std. vorher), Uhrzeit in der Zeitzone der Endkund*in, wenn sie von der Website abweicht.

## Regeln von wordpress.org und Datenschutz

- Brevo bleibt freiwillig. Ohne Schlüssel funktioniert alles mit Plugin-Mails, die Auswahl „Brevo-Vorlage“ ist dann nicht sichtbar. Kein Hinweis, der Brevo nahelegt, kein Partnerlink.
- readme, Abschnitt „External services“: Brevo um den Versand über Vorlagen ergänzen (welche Daten: Name, E-Mail, Termin, Meet-Link, Absage-Link, Kalenderdatei, bei Mails an die Betreiber*in auch Telefon, Quelle und Antworten; wann: nur bei gewählter Brevo-Vorlage; die Erinnerung liegt bis zum Versand eingeplant bei Brevo; neu an den Kontakt: Termin-Datum und Status). Google Kalender und Outlook als Ziel der Kalender-Knöpfe nennen (nur Link, nichts wird vorab gesendet).
- Datenschutz-Leitfaden im Plugin (Einstellungen, Datenschutz): Satz zum Versand über Brevo und zum Tracking dort ergänzen.
- Fines eigene Datenschutzerklärung nennt Brevo-Mails schon. Nach dem Update prüfen, ob der Satz zum Verschieben passt (BP-Folgeaufgabe, kein Bau).

## Aufwand

| Baustein | Stunden |
|---|---|
| Textbausteine, Platzhalter, Speicher, neuer Reiter E-Mails mit Editor | 9 |
| Vorschau, Test-E-Mail, Zurücksetzen, Haken „verschicken“ | 3 |
| Brevo-Vorlage je Mail: Auswahlliste, Versand, Rückfall, Hinweise | 7 |
| Startvorlage in Brevo anlegen | 2 |
| Abweichende Texte und Vorlage je Termintyp | 4 |
| Sprache je Termintyp | 3 |
| Fußzeile, Schrift, Ecken | 3 |
| Kalender-Knöpfe | 1,5 |
| Termin verschieben (Seite, Google, Mails, Grenzen) | 7 |
| Verschieben mit Wechsel des Termintyps | 3 |
| Erinnerungszeitpunkt je Termintyp in Std. und Min. | 1,5 |
| Absage durch Betreiber*in mit Nachricht | 2 |
| Erinnerung bei Brevo einplanen, löschen, neu einplanen, Rückfall | 2,5 |
| Termin-Datum und Status an den Kontakt, Anleitung für die Automation | 2 |
| Tests, Übersetzung (geschätzt 150 neue Texte), readme, INSTALL, Plugin Check, Klicktest | 6,5 |
| Summe | 57 |

Die Schätzung in der ersten Fragerunde (30 Std.) galt nur für die Mails ohne Verschieben und ohne die Extras. Die zweite Runde brachte 4,5 Std. dazu (Wechsel des Termintyps, Erinnerungszeitpunkt), die dritte 4,5 Std. (Erinnerung bei Brevo einplanen, Datum und Status für Automationen).

## Reihenfolge beim Bau

Gebaut wird auf dem Branch von 1.9.0, sobald der Unterchat einladungslinks-190 dort fertig ist, damit sich niemand gegenseitig die Dateien ändert. Reihenfolge:

1. Speicher und Platzhalter, Mailer liest Texte (alle Mails sehen danach aus wie heute).
2. Reiter E-Mails mit Editor, Vorschau, Test, Zurücksetzen.
3. Gestaltung (Fußzeile, Schrift, Ecken) und Kalender-Knöpfe.
4. Brevo-Vorlagen mit Rückfall, dann Startvorlage.
5. Termintyp: abweichende Texte und Sprache.
6. Absage mit Nachricht, dann Verschieben.
7. Übersetzung, readme, Klicktest auf der Testseite, danach Freigabe des ganzen Pakets 1.9.0 (BP-54).

## Offene Fragen

- Keine. Die vier Fragen der ersten Fassung sind entschieden (siehe oben). Offen ist nur Fines Freigabe des ganzen Plans (BP-56).

## Quellen (Brevo, gelesen am 04.12.2026)

- Versand einer Transaktionsmail, Felder `templateId`, `params`, `attachment`, `removeTrackingPixel`, `scheduledAt`, Antworten 201 und 202: https://developers.brevo.com/reference/sendtransacemail
- Anleitung Transaktionsmail, Syntax `{{params.…}}`, Tags: https://developers.brevo.com/docs/send-a-transactional-email
- Liste der Vorlagen, Parameter und Felder: https://developers.brevo.com/reference/getsmtptemplates
- Grenzen der Schnittstelle (Versand und `/v3/smtp/`-Endpunkte), für alle Tarife: https://developers.brevo.com/docs/api-limits
- Zeitversetzte Mails löschen: https://developers.brevo.com/reference/delete-scheduled-email-by-id
- Autorisierte IPs: https://developers.brevo.com/docs/ip-security
- Index aller Endpunkte (u. a. Vorlage anlegen): https://developers.brevo.com/reference/llms.txt
