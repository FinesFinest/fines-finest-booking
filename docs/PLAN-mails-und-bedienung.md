# Plan: Buchungs-E-Mails bearbeiten, Brevo-Vorlagen und Bedienung

Stand: 04.12.2026 · Status: Plan, nichts gebaut, Gegenprüfung eingearbeitet, alle Fragen entschieden, wartet auf Fines Freigabe (BP-56) · Basis: Branch `claude/eager-goldberg-d0907f` bis Commit f9f0da7 (1.9.0 mit geheimen Feldern und Einrichtung per Link) · Geschrieben auf Branch `claude/plan-mails-ux-190-d86f23`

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

Vierte Runde (Fine, 04.12.2026, nach der Gegenprüfung):
- Neuer Reiter über Fines Finest mit Feedback. Das Formular liegt auf fines-finest.com (Fluent Forms mit Upload für Screenshots), das Plugin verlinkt nur dorthin und schickt selbst keine Daten.
- Reihenfolge der Links: Bewertung auf wordpress.org zuerst, dann Google-Bewertung für Fines Finest.
- Haftung: Hinweis in der readme und im neuen Reiter.

Fünfte Runde (Fine, 04.12.2026):
- Alles kommt zusammen in 1.9.0, keine Aufteilung in 1.10.0 und 1.11.0. Begründung: Das Plugin hat derzeit zwei Nutzer*innen, ein großes Update ist für sie kein Risiko.
- Absage durch die Betreiber*in auch per Link aus der Mail „Neue Buchung“, ohne WP-Admin.
- Brevo-Vorlagen nur für die Mails an die Endkund*in. Die drei Mails an die Betreiber*in bleiben Plugin-Mails mit bearbeitbaren Texten.
- Link zur Google-Bewertung: https://share.google/FSGKjoGcEkldpiQUQ (im Klicktest prüfen, ob er direkt zum Bewertungsfenster führt).
- Das Feedback-Formular baut Fine (BP-57).
- Kein Knopf „In Google Kalender eintragen“. In der Bestätigung stehen der Outlook-Link und die Kalenderdatei. (Stand 1.9. Überholt am 22.12.2026, siehe „Nachtrag 22.12.2026“ beim Kalender-Link.)

## Wer bekommt wann welche E-Mail

| E-Mail | An | Wann | Heute | Neu |
|---|---|---|---|---|
| Bestätigung | Endkund*in | sofort nach der Buchung | fester Text, Kalenderdatei | Textbausteine oder Brevo-Vorlage, Kalender-Knöpfe, Link „Verschieben“ |
| Erinnerung | Endkund*in | etwa 24 Std. vorher (nicht bei Buchung unter 25 Std.) | fester Text | Zeitpunkt je Termintyp in Std. und Min., Textbausteine oder Brevo-Vorlage, Link „Verschieben“ |
| Verschoben | Endkund*in | nach dem Verschieben | gibt es nicht | neue Mail mit neuer Kalenderdatei (alte wird abgesagt) |
| Absage | Endkund*in | nach Absage durch Endkund*in oder Betreiber*in | fester Text | Textbausteine oder Brevo-Vorlage, bei Absage durch die Betreiber*in mit deren Nachricht |
| Neue Buchung | Betreiber*in | sofort | fester Text, Reply-To auf die Endkund*in | Textbausteine, Link „Termin absagen“ |
| Verschoben | Betreiber*in | nach dem Verschieben | gibt es nicht | neue Mail, alter und neuer Termin |
| Absage | Betreiber*in | nach Absage durch Endkund*in | fester Text | Textbausteine |

Nicht bearbeitbar bleiben die Technik-Mails: Testmail, Störungsmeldung Google, die Mails der Einrichtung per Link. Ihr Grundtext ist absichtlich fest (Entscheidung vom 04.12.2026).

## Bearbeiten im Reiter E-Mails

Der Reiter E-Mails bekommt oben die bisherigen Felder (Benachrichtigung an, Absender, Buchungsseite) und darunter eine Liste der sieben Mails aus der Tabelle. Je Mail eine aufklappbare Karte:

1. Weg: „Plugin-Mail“ oder „Brevo-Vorlage“ (Auswahl erst sichtbar, wenn ein Brevo-Schlüssel gespeichert ist).
2. Die Auswahl „Brevo-Vorlage“ gibt es nur bei den vier Mails an die Endkund*in (Fines Entscheidung, fünfte Runde).
3. Bei Plugin-Mail: Betreff (einzeilig), Überschrift (einzeilig), Text oben, Text unten. Die beiden Textfelder sind einfache Textfelder mit einer kleinen Leiste für Fett, Kursiv und Link (kein TinyMCE: es lädt schwer, verträgt sich schlecht mit der Live-Vorschau in aufklappbaren Karten und erzeugt HTML, das die Filterliste wieder entfernt). Leerzeile heißt neuer Absatz. Darüber eine Leiste mit Knöpfen für die Platzhalter, ein Klick setzt `{vorname}` an die Stelle des Cursors.
4. Rechts die Vorschau mit Beispieldaten (Sophie Beispiel, morgen 10 Uhr, Meet-Link, Absage-Link), die sich beim Tippen sofort ändert. Die Vorschau rendert genau dieselbe Funktion wie der Versand, nicht eine Nachbildung.
5. Knöpfe: „Test-E-Mail an mich“ (an die Adresse der angemeldeten Person, mit Beispieldaten und `[Test]` im Betreff) und „Auf Standard zurücksetzen“ (mit Rückfrage, löscht nur die Texte dieser Mail).
6. Ein Haken „Diese E-Mail verschicken“ für die Erinnerung und die beiden Mails an die Betreiber*in. Beim Termintyp ist das eine Auswahl mit drei Stufen: „wie global“ (ab Werk), „an“, „aus“. Ein einfacher Haken könnte nicht ausdrücken, dass der Termintyp der globalen Einstellung folgen soll. Bestätigung, Absage und Verschoben an die Endkund*in lassen sich nicht abschalten, weil sonst der Absage-Link fehlt.

Standardtexte stehen als Platzhaltertext in den leeren Feldern. Leer gespeichert heißt: Standard. Der Standard ist übersetzt. Erst wer etwas einträgt, hat eigenen Text. So bleiben Mails nach einem Update mit verbesserten Standardtexten aktuell, solange niemand sie geändert hat.

Was das Plugin immer selbst setzt und was nicht im Editor steht: Logo, Farbbalken, der Block mit Termin, Wann, Dauer, Wo, der Button „Videocall beitreten“, die Zeile mit Absage- und Verschieben-Link, die Kalenderdatei, die Kalender-Knöpfe, die Fußzeile.

Speicher: Option `ffbooking_mail_texts` (Schlüssel je Mail, je Feld) und beim Termintyp eine Spalte `mail_texts` (JSON, nur Abweichungen). Das braucht eine neue `FFBOOKING_DB_VERSION`.

Sicherheit: Texte gehen beim Speichern durch `wp_kses()` mit einer eigenen, noch schmaleren Liste für Nutzertexte (p, br, strong, em, a mit href, nur `http`, `https` und `mailto`, kein style, keine class). Die Liste des Mail-Rahmens bleibt davon getrennt. Platzhalter werden beim Versand eingesetzt, Werte aus der Buchung immer mit `esc_html()`, Links mit `esc_url()`. Betreff ohne HTML, ohne Zeilenumbrüche.

## Platzhalter

| Platzhalter | Inhalt | Plugin-Mail | Brevo-Vorlage (`params`) |
|---|---|---|---|
| `{vorname}` | erstes Wort des Namens | ja | `params.VORNAME` |
| `{name}` | ganzer Name | ja | `params.NAME` |
| `{termintyp}` | Titel des Termintyps | ja | `params.TERMINTYP` |
| `{datum}` | „Dienstag, 3. März 2026“ | ja | `params.DATUM` |
| `{uhrzeit}` | „10:00“ bzw. „10:00–10:30“ | ja | `params.UHRZEIT` |
| `{dauer}` | „30 Minuten“ | ja | `params.DAUER` |
| `{wann}` | „heute um 10:00“, „morgen um 10:00“ oder „am Dienstag, 3. März, um 10:00“ | ja, gedacht für die Erinnerung | `params.WANN` |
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
| Kalender-Knopf | Textlinks zu Google, Apple, Outlook, Microsoft 365 (seit 22.12.2026, vorher nur Outlook) | im festen Teil | `params.GOOGLE_LINK`, `params.APPLE_LINK`, `params.OUTLOOK_LINK`, `params.MICROSOFT365_LINK` |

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
4. Jede andere Antwort, Zeitüberschreitung (5 Sekunden, damit das Buchungsformular nicht hängt) oder fehlender Schlüssel: Plugin schickt sofort seine eigene Mail mit den Texten aus dem Reiter. Der Fehler landet in der Liste „Letzte Fehler“, nach einem Fehler versucht das Plugin 15 Minuten lang gar nicht erst Brevo, sondern schickt gleich die Plugin-Mail. Die Adresse für technische Hinweise (siehe Gegenprüfung) bekommt höchstens einmal am Tag eine Mail „Brevo-Vorlage konnte nicht verschickt werden, die Plugin-Mail ist rausgegangen“ und das Dashboard zeigt einen gelben Hinweis, bis der nächste Versand über Brevo klappt.
5. Ist die gewählte Vorlage in Brevo gelöscht oder deaktiviert, zeigt der Reiter das beim Laden der Liste rot an.
6. Prüfung beim Speichern: Für Bestätigung, Erinnerung und Verschoben holt das Plugin den Inhalt der Vorlage (`GET /v3/smtp/templates/{id}`) und prüft, ob `params.ABSAGE_LINK` darin steht. Fehlt er, speichert der Reiter die Auswahl nicht und sagt rot, warum. So bleibt Fines Regel „keine Mail ohne Absage-Link“ auch bei Brevo-Vorlagen erhalten.

Startvorlage: Der Knopf „Startvorlage in Brevo anlegen“ legt je Mail eine Vorlage im neuen Format an, Name „Fines Finest Booking: Bestätigung“ usw., mit dem Aufbau der Plugin-Mail, den Farben aus dem Design-Reiter, dem Logo als Bildadresse und allen Platzhaltern. Danach steht sie in der Auswahl. Die Webdesigner*in kann sie im Brevo-Editor weiter gestalten.

Hinweis im Reiter, ehrlich formuliert: Bei Brevo zählt Brevo Öffnungen und Klicks, auch bei Buchungsmails. Abschalten geht nur im Enterprise-Tarif. Das gilt auch für Plugin-Mails, wenn Fluent SMTP oder ein anderes Plugin sie über Brevo schickt. Der Absage-Link bleibt sicher, weil die Absage erst nach einem Klick auf „Ja, Termin absagen“ passiert. Ein Link-Scanner, der die Adresse öffnet, sagt nichts ab.

## Erinnerungszeitpunkt je Termintyp

- Neues Feld beim Termintyp „Erinnerung … Std. … Min. vor dem Termin“, frei eintragbar, ab Werk 24 Std. 0 Min. Höchstens 30 Tage, mindestens 5 Minuten.
- Die Regel „keine Erinnerung, wenn kurz vorher gebucht“ rechnet mit dem eingestellten Wert plus einer Stunde statt fest mit 25 Stunden.
- Der Cron läuft heute stündlich. Bei kurzen Abständen (unter 2 Std.) läuft er alle 15 Minuten, sonst käme eine Erinnerung „10 Minuten vorher“ bis zu einer Stunde zu spät. Auf ruhigen Seiten ohne echten Cronjob kann WP-Cron trotzdem zu spät laufen, das sagt ein Hinweis beim Feld.
- Bestehende Buchungen behalten ihren Zeitpunkt nicht fest: Ändert man den Wert, gilt er für alle noch nicht erinnerten Termine dieses Typs. Bei Erinnerungen, die schon bei Brevo eingeplant sind, plant das Plugin sie dabei neu ein.
- Hinweis beim Feld, wenn die Erinnerung eine Plugin-Mail ist: „WordPress verschickt die Erinnerung nur, wenn jemand die Website aufruft. Für pünktliche Erinnerungen richte beim Hosting einen Cronjob ein oder wähle für die Erinnerung eine Brevo-Vorlage.“ Dazu der Zeitpunkt des letzten Laufs aus dem Einrichtungsstand.

### Erinnerung bei Brevo einplanen

- Ist für die Erinnerung eine Brevo-Vorlage gewählt, schickt das Plugin sie mit `scheduledAt` an Brevo, sobald der Versandzeitpunkt höchstens 72 Stunden entfernt ist (bei kurzfristigen Buchungen also sofort, sonst plant der Cron sie ein, wenn der Zeitpunkt ins Fenster rückt). Brevo nimmt Mails vermutlich nur etwa drei Tage im Voraus an, belegt ist das nicht. Der Cron muss dafür nur einmal in diesen drei Tagen laufen, nicht pünktlich zur Minute. Brevo verschickt sie pünktlich, auch wenn niemand die Website aufruft. Die Antwort (202 mit `messageId` bzw. `batchId`) speichert das Plugin an der Buchung.
- Absage: Das Plugin löscht die eingeplante Mail bei Brevo (`DELETE`). Verschieben: löschen und neu einplanen. Ändert sich der Erinnerungszeitpunkt beim Termintyp, ebenso.
- Scheitert das Einplanen (Brevo lehnt ab, etwa weil der Termin zu weit in der Zukunft liegt, oder ist nicht erreichbar), merkt sich das Plugin die Erinnerung und der Cron verschickt sie wie heute, über Brevo sofort oder als Plugin-Mail im Rückfall.
- Scheitert das Löschen bei einer Absage, versucht der Cron es stündlich bis zum Versandzeitpunkt erneut. Klappt es bis dahin nicht, bekommt die Betreiber*in eine Mail, dass eine Erinnerung zu einem abgesagten Termin rausgehen könnte.
- Der Klicktest prüft mit Fines Brevo-Konto, wie weit im Voraus Brevo einplant und ob das Löschen sofort greift.

### Termin-Datum und Status für eigene Brevo-Automationen

- Neben dem Textfeld `FFB_TERMIN_AM` schreibt das Plugin zwei neue Kontaktattribute: `FFB_TERMIN_DATUM` (Typ Datum in Brevo, nur der Tag) und `FFB_STATUS` (Text: gebucht, abgesagt, verschoben). „Verbindung testen“ legt beide an, so wie heute die anderen FFB-Attribute.
- Bei Absage und Verschieben aktualisiert das Plugin beide Werte. Eine eigene Automation in Brevo kann so „1 Tag vor FFB_TERMIN_DATUM“ auslösen und Kontakte mit Status „abgesagt“ überspringen.
- Brevo-Attribute vom Typ Datum kennen keine Uhrzeit. Für Erinnerungen auf die Stunde genau bleibt das Einplanen über das Plugin der bessere Weg. Das steht in der Anleitung.
- Grenze: Ein Kontakt mit zwei offenen Terminen hat nur ein Datum: das des zuletzt gebuchten oder geänderten Termins. Steht auch in der Anleitung.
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

Unter dem Termin-Block ein Textlink „In Outlook eintragen“ (`outlook.live.com/calendar/0/deeplink/compose` mit Titel, Zeit, Ort, Beschreibung). Kein Google-Knopf (Vorschlag der Gegenprüfung, Fine hat zugestimmt). Die Endkund*in steht schon als Gast im Google-Termin (`attendees` in `class-ffb-google.php`), Google trägt den Termin bei vielen Gmail-Nutzer*innen selbst ein. Ein Knopf würde einen zweiten Eintrag erzeugen, der beim Verschieben und Absagen stehen bleibt. Die Kalenderdatei bleibt im Anhang. Keine Daten gehen an Google oder Microsoft, bevor die Endkund*in klickt. In der readme bei „External services“ ergänzen.

Nachtrag 22.12.2026 (Version 1.10): Fine will den Termin in allen gängigen Kalendern eintragen können, also auch mit Google-Link.
- In der Bestätigung steht „In Kalender eintragen:“ mit Google, Apple, Outlook und Microsoft 365. In „Verschoben“ steht weiter keiner der Links.
- Apple hat keine Webadresse zum Eintragen. Der Link ruft die Kalenderdatei auf der eigenen Website ab: `?ffbooking_ics=<Schlüssel>`, Klasse `FFBooking_Calendar_File`, METHOD:PUBLISH, gleiche UID wie im Anhang.
- Bekannte Folge: Wer Gmail nutzt und schon als Gast im Google-Termin steht, kann nach dem Klick zwei Einträge haben. Der selbst eingetragene bleibt beim Verschieben und Absagen stehen.
- Deshalb fehlt der Google-Link, wenn der Termin im verbundenen Google Kalender liegt und die Adresse auf gmail.com oder googlemail.com endet (Fines Wahl, 22.12.2026, `FFBooking_Mailer::is_gmail_guest()`). `{google_link}` und `GOOGLE_LINK` sind dann leer. Google-Konten mit eigener Domain erkennt das Plugin nicht.
- Offen: mit einem fremden Gmail-Konto prüfen, ob der Termin wirklich von selbst erscheint. Das Plugin legt ihn mit `sendUpdates=none` an.

### Termin verschieben

- Neben „Absagen“ steht in Bestätigung und Erinnerung „Termin verschieben“. Der Link nutzt dasselbe Token wie die Absage, Parameter `ffbooking_reschedule`.
- Die Seite zeigt den gebuchten Termin und darunter den Kalender desselben Termintyps. Darüber steht „Anderen Termintyp wählen“ mit den Termintypen, die auf derselben Seite buchbar sind (Fines Entscheidung: Wechsel erlaubt). Name, E-Mail und Telefon sind schon ausgefüllt. Bleibt der Termintyp, werden auch die Antworten übernommen. Wechselt er, fragt die Seite die Fragen des neuen Termintyps neu ab, gleiche Fragen sind vorausgefüllt.
- Beim Wechsel des Termintyps: neuer Kalendertitel, neue Dauer, Puffer und Vor- und Nachbereitung des neuen Typs, Brevo-Attribut FFB_TERMINTYP wird aktualisiert, die Mails nennen alten und neuen Termintyp (`{alter_termin}` enthält dann beides). Ein Haken beim Termintyp „Wechsel zu diesem Termintyp beim Verschieben erlauben“ (ab Werk an), damit etwa ein bezahlter Termintyp nicht über Verschieben erreichbar ist.
- Freie Zeiten: Bei der Prüfung zählen die eigene Buchung und der eigene Google-Termin samt Puffer nicht als belegt. Sonst wäre eine Verschiebung um 15 Minuten unmöglich, weil der alte Termin die neue Zeit blockiert.
- Datenschutz auf der Seite: Sie zeigt nur Vorname, Termintyp, Datum und Uhrzeit. E-Mail, Telefon und Antworten bleiben auf dem Server und erscheinen nicht im Formular, denn der Link kann weitergeleitet werden. Geänderte Antworten beim Wechsel des Termintyps werden neu abgefragt, ohne die alten anzuzeigen.
- Beim Bestätigen: neuer Slot unter derselben Sperre wie eine Buchung (`GET_LOCK`), Google-Termin wird auf die neue Zeit verschoben (gleicher Termin, gleicher Meet-Link), Puffer-Einträge wandern mit, Erinnerung wird neu geplant, Brevo-Attribut FFB_TERMIN_AM wird aktualisiert.
- Mails: „Verschoben“ an die Endkund*in mit neuer Kalenderdatei (gleiche UID, SEQUENCE aus einem Zähler an der Buchung, der bei jedem Verschieben und bei der Absage steigt; heute ist sie fest 0 oder 1, beim zweiten Verschieben würden Kalenderprogramme die Änderung sonst verwerfen) und an die Betreiber*in.
- Grenzen: Verschieben nur bis zur Vorlaufzeit des Termintyps vor dem alten Termin. Danach zeigt die Seite „Zum Verschieben ist es zu kurzfristig, bitte melde dich direkt“ mit der Absenderadresse. Ein Haken beim Termintyp „Verschieben erlauben“ (ab Werk an).
- Im Backend zeigt die Buchung „verschoben am …, vorher …“.

### Absage durch die Betreiber*in mit Nachricht

Zwei Wege, beide mit demselben Ablauf (Fines Entscheidung, fünfte Runde: auch ohne WP-Admin):
- Per Link: Die Mail „Neue Buchung“ an die Betreiber*in enthält den Link „Termin absagen“. Er trägt einen eigenen Schlüssel, nicht den der Endkund*in (neue Spalte `operator_token` an der Buchung). Die Seite zeigt den Termin, das Feld „Nachricht an {vorname} (optional)“ und den Knopf „Absagen und E-Mail schicken“. Ein Link-Scanner, der die Adresse öffnet, sagt nichts ab, erst der Klick.
- Im Backend: Der Absagen-Knopf in der Buchungsliste öffnet statt des Browser-Dialogs ein kleines Feld „Nachricht an {name} (optional)“ und „Absagen und E-Mail schicken“. Die Nachricht steht in der Absage-Mail über dem Button „Neuen Termin buchen“ und ist als `{nachricht}` verfügbar. Ohne Nachricht bleibt alles wie heute. Die Betreiber*in bekommt bei eigener Absage keine Absage-Mail an sich selbst.

## Gegenprüfung durch ein zweites Modell (04.12.2026)

Fine hat den Plan von einem zweiten Modell (Fable) auf Ungereimtheiten, Schwachstellen und Bedienung aus drei Sichten prüfen lassen. Drei Befunde sind im Code nachgeprüft und stimmen: `reminder_sent` ist nur 0 oder 1 und wird bei der Buchung gesetzt (`class-ffb-bookings.php`), das Erinnerungsfenster ist fest 25 Std. (`class-ffb-cron.php`), die Endkund*in ist Gast im Google-Termin (`class-ffb-google.php`). Übernommen, ohne dass Fine entscheiden muss (stehen schon in den Abschnitten oben oder hier):

Erinnerung
- Statt `reminder_sent` drei Felder an der Buchung: `reminder_at` (Versandzeit in UTC, wird bei Buchung, Verschieben und Änderung am Termintyp neu berechnet), `reminder_state` (offen, bei Brevo eingeplant, verschickt, aus) und `brevo_reminder_id`. Bestehende Buchungen: `reminder_sent = 1` wird „verschickt“, sonst „offen“. Der Cron fragt nur noch `reminder_at <= jetzt` und Zustand „offen“ ab, statt eines festen Fensters.
- Der Cron bekommt ein eigenes 15-Minuten-Intervall, immer, nicht abhängig vom kürzesten Erinnerungszeitpunkt. Das ist einfacher und fällt auf der Seite nicht ins Gewicht, weil der Lauf nur eine kleine Abfrage macht.

Brevo-Attribute
- `FFB_TERMIN_DATUM` und `FFB_STATUS` beziehen sich auf den nächsten offenen Termin des Kontakts. Sagt jemand einen von zwei Terminen ab, rechnet das Plugin beide Werte aus dem verbleibenden Termin neu, statt „abgesagt“ zu schreiben. Steht so in der Anleitung.

Wer welche Hinweise bekommt
- Neues Feld im Reiter E-Mails: „Technische Hinweise an“, ab Werk die Adresse der WordPress-Verwaltung (meist die Webdesigner*in). Dahin gehen Brevo-Fehler, Google-Störungen und fehlgeschlagenes Löschen eingeplanter Erinnerungen. Die Betreiber*in bekommt nur Mails zu Buchungen. Bisher landete beides bei der Benachrichtigungsadresse.

Mails auf dem Handy und im dunklen Modus
- Buttons mindestens 44 px hoch und als Tabelle gebaut, damit Outlook sie richtig zeigt.
- `<meta name="color-scheme" content="light">` und helle Flächen mit fester Textfarbe, damit der dunkle Modus von Apple Mail und Gmail keine weiße Schrift auf hellem Logo-Hintergrund erzeugt.
- Der Design-Reiter prüft den Kontrast von Buttonfarbe zu Schriftfarbe und warnt unter 4,5 : 1.
- Zeitzone in Worten („Uhrzeit Berlin“), nicht „Europe/Berlin“.

Hinweise und Anleitungen ohne Textwände (Fines Wunsch)
- Jede Einstellung hat höchstens einen Satz darunter. Alles Weitere steht hinter einem kleinen Fragezeichen, das einen Text aufklappt (`<details>`, geht ohne JavaScript und mit Tastatur).
- Längere Anleitungen (Cronjob beim Hosting, Brevo-Automation, eigene Brevo-Vorlage) stehen als aufklappbarer Abschnitt „So geht's“ im passenden Reiter und ausführlich in INSTALL.
- Für die Endkund*in: Die Absage- und Verschieben-Seite sagt in einem Satz, was passiert („Du bekommst gleich eine E-Mail mit dem neuen Termin.“), ohne Fachbegriffe.

Speicher, vollständig
- Buchung: `reminder_at`, `reminder_state`, `brevo_reminder_id`, `ics_sequence`, `rescheduled_from` (alter Termin als Text), `rescheduled_at`, `cancel_message`, `cancelled_by` (Endkund*in oder Betreiber*in).
- Termintyp: `mail_texts` (JSON), `mail_language`, `reminder_minutes`, `allow_reschedule`, `allow_switch_to`.
- Option: `ffbooking_mail_texts`, dazu Fußzeile, Schrift, Ecken, Adresse für technische Hinweise.
- Der vorhandene Datenschutz-Export und die Löschung (`class-ffb-privacy.php`) bekommen `cancel_message` und `rescheduled_from` dazu. Beim Löschen der Buchung bittet das Plugin Brevo, die eingeplante Erinnerung zu löschen. „Beim Deinstallieren alles löschen“ entfernt auch die neuen Optionen.

## Reiter „Über & Feedback“

Name im Menü: „Über & Feedback“ (englisch „About & feedback“), letzter Reiter.

Inhalt, von oben nach unten:
1. Zwei Sätze über Fines Finest: wer das Plugin gebaut hat, dass es kostenlos ist und bleibt.
2. „Wie gefällt dir das Plugin?“ mit zwei Links: „Auf wordpress.org bewerten“ (zuerst) und „Fines Finest bei Google bewerten“ (https://share.google/FSGKjoGcEkldpiQUQ). Keine Gegenleistung für Bewertungen, keine Sterne zum Anklicken im Plugin, kein Zwang.
3. „Wünsche, Ideen, Fehler“: Link „Zum Feedback-Formular“ auf fines-finest.com. Darunter: „Ich lese alles und prüfe jeden Vorschlag. Antworten kann ich nicht auf jede Nachricht, gute Ideen landen aber in einem der nächsten Updates.“ Für dringende Fehler steht daneben der Link zum Support-Forum auf wordpress.org.
4. Links: Website fines-finest.com, Kaffeekasse (wie heute bei den Plugin-Links).
5. Aufklappbar „Haftung“ (siehe nächster Abschnitt).

Regeln von wordpress.org, die das erfüllt:
- Keine Werbung im Dashboard, keine Hinweisleisten, die zur Bewertung drängen (Richtlinie 11). Der Reiter erscheint nur, wenn man ihn anklickt.
- Bewertungen dürfen nicht belohnt werden. Darum kein „Bewerte uns und bekomme …“.
- Ein Link schickt keine Daten. Ein Eintrag bei „External services“ ist nur nötig, wenn das Plugin selbst etwas an fines-finest.com sendet. Das tut es nicht, das Formular öffnet sich im Browser.
- Auf der Website der Kund*innen (Frontend) bleibt alles ohne Hinweis auf Fines Finest (Entscheidung vom 04.12.2026, Richtlinie 10).

Für Fine zu tun, bevor 1.9.0 rausgeht:
- Formular auf fines-finest.com bauen (Fluent Forms): Name, E-Mail, Art (Lob, Wunsch, Fehler), Text, Bewertung 1 bis 5, Upload für Screenshots, Einwilligung. Adresse der Seite an Claude geben.

## Haftung

Kein Rechtsrat, sondern was die Texte leisten und was nicht:
- Die GPL, unter der das Plugin steht, schließt Gewährleistung und Haftung schon aus („without any warranty“). In Deutschland gilt bei einer Schenkung dazu ohnehin eine milde Haftung (nur Vorsatz und grobe Fahrlässigkeit, § 521 BGB). Ganz ausschließen lässt sich Haftung für Vorsatz und grobe Fahrlässigkeit nicht, auch mit keinem Satz im Plugin.
- Neu sind zwei EU-Regeln: die Produkthaftungsrichtlinie 2024/2853 (bis 9.12.2026 in deutsches Recht umzusetzen) zählt Software als Produkt. Der Cyber Resilience Act 2024/2847 bringt Pflichten für Software „im Rahmen einer Geschäftstätigkeit“. Beide nehmen freie Open-Source-Software außerhalb einer Geschäftstätigkeit aus. Offen ist, ob ein kostenloses Plugin, das auch für Fines Finest wirbt (Reiter, Spendenlink), noch als „außerhalb einer Geschäftstätigkeit“ gilt. Das sollte eine Anwält*in oder die IHK kurz einschätzen (neues To-do, kein Bau).

Texte:
- readme, neuer Abschnitt `== Disclaimer ==` auf Englisch: Das Plugin ist kostenlos und ohne Gewähr. Es verschickt Mails und trägt Termine ein, kann aber Ausfälle bei WordPress, beim Hosting, bei Google oder Brevo nicht verhindern. Wer es einsetzt, prüft Buchungen und Erinnerungen selbst und hat eine eigene Datensicherung.
- Im Reiter „Über & Feedback“ aufklappbar, auf Deutsch übersetzt: „Kostenlos und ohne Gewähr. Ich teste jede Version gründlich, für Ausfälle oder verpasste Termine kann ich aber nicht haften. Bitte prüfe wichtige Termine selbst.“

## Prüfung der Bedienung aus drei Sichten

Webdesigner*in (richtet ein, oft für mehrere Kund*innen):
- Gut: Einrichtungsstand mit Ampeln, Einrichtung per Link, Assistent für Google, alles in Reitern.
- Verbessern in 1.9.0: Mails mit Vorschau und Test, Startvorlage in Brevo, Rückfall bei Brevo-Fehler. Der Einrichtungsstand bekommt eine Zeile „E-Mails: Standardtexte“ bzw. „eigene Texte“ bzw. „Brevo-Vorlage für 3 von 7“, mit Link in den Reiter.
- Später: Einstellungen exportieren und importieren (Design, Texte, Termintypen, ohne Zugangsdaten), etwa 4 Std. Fine hat es für 1.9.0 nicht gewählt.

Betreiber*in der Website (bekommt die Buchungen, will nichts im WP-Admin tun):
- Gut: Benachrichtigung mit Reply-To, Störungsmail bei Google, alles Zuarbeiten über Links.
- Verbessern in 1.9.0: Absage mit Nachricht, Mail beim Verschieben. Technische Fehlermeldungen gehen nicht mehr an sie, sondern an die Adresse für technische Hinweise.
- Absagen mit Nachricht geht auch per Link aus der Mail „Neue Buchung“, ohne WP-Admin (die Gegenprüfung hatte die Lücke gefunden, Fine hat zugestimmt).
- Später: Benachrichtigung an mehrere Adressen, tägliche Übersicht der Termine des Tages per Mail, Buchungen als Liste per Link ohne Login (bewusst später, weil Personendaten ohne Login heikel sind).

Endkund*in (bucht und bekommt Mails):
- Gut: klare Bestätigung, Kalenderdatei, Absage ohne Konto, Absage-Seite im Design der Website.
- Verbessern in 1.9.0: Outlook-Knopf, Verschieben statt Absagen und neu Buchen, Mails in der Sprache des Termintyps, Fußzeile mit Kontakt, `{wann}` in der Erinnerung („morgen um 10:00“), Mails, die auf dem Handy und im dunklen Modus gut aussehen.
- Später: eine zweite Erinnerung (etwa zusätzlich 1 Std. vorher), Uhrzeit in der Zeitzone der Endkund*in, wenn sie von der Website abweicht.

## Regeln von wordpress.org und Datenschutz

- Brevo bleibt freiwillig. Ohne Schlüssel funktioniert alles mit Plugin-Mails, die Auswahl „Brevo-Vorlage“ ist dann nicht sichtbar. Kein Hinweis, der Brevo nahelegt, kein Partnerlink.
- readme, Abschnitt „External services“: Brevo um den Versand über Vorlagen ergänzen (welche Daten: Name, E-Mail, Termin, Meet-Link, Absage-Link, Kalenderdatei, bei Mails an die Betreiber*in auch Telefon, Quelle und Antworten; wann: nur bei gewählter Brevo-Vorlage; die Erinnerung liegt bis zum Versand eingeplant bei Brevo; neu an den Kontakt: Termin-Datum und Status). Outlook als Ziel des Kalender-Links nennen (nur Link, nichts wird vorab gesendet).
- Datenschutz-Leitfaden im Plugin (Einstellungen, Datenschutz): Satz zum Versand über Brevo und zum Tracking dort ergänzen.
- readme: neuer Abschnitt `== Disclaimer ==` (siehe Haftung). Der Reiter „Über & Feedback“ braucht keinen Eintrag bei „External services“, weil er nur verlinkt.
- Fines eigene Datenschutzerklärung nennt Brevo-Mails schon. Nach dem Update prüfen, ob der Satz zum Verschieben passt (BP-Folgeaufgabe, kein Bau).

## Aufwand

| Baustein | Stunden |
|---|---|
| Textbausteine, Platzhalter, Speicher, neuer Reiter E-Mails mit Editor | 9 |
| Vorschau, Test-E-Mail, Zurücksetzen, Haken „verschicken“ | 3 |
| Brevo-Vorlage je Mail an die Endkund*in: Auswahlliste, Versand, Rückfall, Hinweise | 5,5 |
| Startvorlage in Brevo anlegen | 2 |
| Abweichende Texte und Vorlage je Termintyp | 4 |
| Sprache je Termintyp | 3 |
| Fußzeile, Schrift, Ecken | 3 |
| Kalender-Knopf Outlook | 1 |
| Termin verschieben (Seite, Google, Mails, Grenzen) | 7 |
| Verschieben mit Wechsel des Termintyps | 3 |
| Erinnerungszeitpunkt je Termintyp in Std. und Min. | 1,5 |
| Absage durch Betreiber*in mit Nachricht | 2 |
| Absage durch Betreiber*in per Link aus der Mail | 2,5 |
| Erinnerung bei Brevo einplanen, löschen, neu einplanen, Rückfall | 2,5 |
| Termin-Datum und Status an den Kontakt, Anleitung für die Automation | 2 |
| Gegenprüfung: Erinnerung mit drei Feldern, 15-Minuten-Cron, Brevo-Fenster 72 Std. | 3,5 |
| Gegenprüfung: Brevo-Vorlage auf Absage-Link prüfen, 5 Sek. und Pause | 2 |
| Gegenprüfung: Verschieben ohne Selbstblockade, Seite ohne Personendaten, SEQUENCE-Zähler | 2,5 |
| Gegenprüfung: drei Stufen „verschicken“, `{wann}`, eigene Filterliste, einfacher Editor | 2 |
| Gegenprüfung: Brevo-Attribute bei zwei Terminen, Adresse für technische Hinweise | 2 |
| Mails für Handy, dunklen Modus und Outlook, Kontrastwarnung | 2,5 |
| Fragezeichen-Hinweise und „So geht's“ in allen neuen Feldern | 2 |
| Speicher vollständig, Datenschutz-Export, Deinstallation | 2 |
| Reiter „Über & Feedback“, Haftungstexte | 2,5 |
| Tests, Übersetzung (geschätzt 220 neue Texte), readme, INSTALL, Plugin Check, Klicktest | 8 |
| Summe | 78,5 |

Die Schätzung in der ersten Fragerunde (30 Std.) galt nur für die Mails ohne Verschieben und ohne die Extras. Die zweite Runde brachte 4,5 Std. dazu (Wechsel des Termintyps, Erinnerungszeitpunkt), die dritte 4,5 Std. (Erinnerung bei Brevo einplanen, Datum und Status für Automationen). Die Gegenprüfung und der neue Reiter bringen 20,5 Std. dazu. Die Gegenprüfung hält 85 bis 100 Std. für realistisch, weil Verschieben und Brevo-Einplanen viele Sonderfälle haben. Mit Puffer für Fehlersuche: 85 bis 95 Std. Die fünfte Runde gleicht sich fast aus: Absage per Link plus 2,5 Std., Brevo-Vorlagen nur für Endkund*innen minus 1,5 Std.

## Reihenfolge beim Bau

Gebaut wird auf dem Branch von 1.9.0, sobald der Unterchat einladungslinks-190 dort fertig ist, damit sich niemand gegenseitig die Dateien ändert. Reihenfolge:

1. Speicher und Platzhalter, Mailer liest Texte (alle Mails sehen danach aus wie heute).
2. Reiter E-Mails mit Editor, Vorschau, Test, Zurücksetzen.
3. Gestaltung (Fußzeile, Schrift, Ecken) und Kalender-Knöpfe.
4. Brevo-Vorlagen mit Rückfall, dann Startvorlage.
5. Termintyp: abweichende Texte und Sprache.
6. Absage mit Nachricht, dann Verschieben.
7. Reiter „Über & Feedback“, Haftungstexte, Fragezeichen-Hinweise.
8. Übersetzung, readme, Klicktest auf der Testseite, danach Freigabe des ganzen Pakets 1.9.0 (BP-54).

## Offene Fragen

Keine. Alle Fragen aus fünf Runden sind entschieden. Offen sind nur Fines Freigabe des Plans (BP-56) und die Adresse des Feedback-Formulars (BP-57, wird erst beim Bau des Reiters gebraucht).

## Quellen (Brevo, gelesen am 04.12.2026)

- Versand einer Transaktionsmail, Felder `templateId`, `params`, `attachment`, `removeTrackingPixel`, `scheduledAt`, Antworten 201 und 202: https://developers.brevo.com/reference/sendtransacemail
- Anleitung Transaktionsmail, Syntax `{{params.…}}`, Tags: https://developers.brevo.com/docs/send-a-transactional-email
- Liste der Vorlagen, Parameter und Felder: https://developers.brevo.com/reference/getsmtptemplates
- Grenzen der Schnittstelle (Versand und `/v3/smtp/`-Endpunkte), für alle Tarife: https://developers.brevo.com/docs/api-limits
- Zeitversetzte Mails löschen: https://developers.brevo.com/reference/delete-scheduled-email-by-id
- Autorisierte IPs: https://developers.brevo.com/docs/ip-security
- Index aller Endpunkte (u. a. Vorlage anlegen): https://developers.brevo.com/reference/llms.txt

## Quellen (Recht, gelesen am 04.12.2026)

- Produkthaftungsrichtlinie (EU) 2024/2853, Erwägungsgrund 14 zu Open-Source-Software: https://eur-lex.europa.eu/eli/dir/2024/2853/oj
- Cyber Resilience Act (EU) 2024/2847, Erwägungsgründe 18 und 19 zu Open-Source-Software: https://eur-lex.europa.eu/eli/reg/2024/2847/oj
- Richtlinien für Plugins auf wordpress.org (10: keine Links ohne Zustimmung im Frontend, 11: kein Drängen im Dashboard): https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/

## Bau in Paketen (Freigabe Fine, 04.12.2026)

Fine hat den Plan am 04.12.2026 freigegeben und will, dass Unterchats einzelne Pakete parallel bauen (Fable darf genutzt werden). Alles landet am Ende zusammen in 1.9.0. Ausgangspunkt für alle: Branch `claude/plan-mails-ux-190-d86f23` ab Commit c7ce875 (1.9.0-Stand a256409 plus dieser Plan). Jedes Paket baut auf einem eigenen Branch, das Zusammenführen macht der Unterchat Mails (Paket 6). Nichts wird gepusht, kein Tag, nichts live.

Reihenfolge:
- Paket 1 zuerst, allein. Paket 5 läuft gleichzeitig, weil es kaum Dateien mit 1 teilt.
- Pakete 2, 3 und 4 starten, wenn Paket 1 fertig ist, jeweils vom Branch von Paket 1 aus, und laufen parallel.
- Paket 6 zum Schluss.

| Paket | Inhalt | Dateien (Schwerpunkt) |
|---|---|---|
| 1 · Fundament | Speicher (DB-Version 6, alle neuen Felder, Umstellung `reminder_sent`), Textbausteine mit Standardtexten, Platzhalter inkl. `{wann}`, Mailer rendert aus Textbausteinen, Sprache je Termintyp, Gestaltung (Fußzeile, Schrift, Ecken, Handy, dunkler Modus, Tabellen-Buttons), Outlook-Link, SEQUENCE-Zähler, Adresse für technische Hinweise, Erinnerung mit `reminder_at` und 15-Minuten-Cron, Schnittstellen für 2 bis 4 | `class-ffb-install.php`, `class-ffb-mailer.php`, neu `class-ffb-mail-texts.php`, neu `class-ffb-placeholders.php`, `class-ffb-cron.php`, `class-ffb-bookings.php` (nur Felder), Tests |
| 2 · Reiter E-Mails | Karten je Mail mit Editor, Platzhalter-Leiste, Live-Vorschau, Test-E-Mail, Zurücksetzen, „verschicken“ (drei Stufen beim Termintyp), Felder beim Termintyp (Texte, Sprache, Erinnerung Std./Min., Verschieben erlauben, Wechsel erlauben), Fragezeichen-Hinweise, Zeile im Einrichtungsstand, Kontrastwarnung im Design-Reiter | `class-ffb-admin.php`, `class-ffb-event-types.php`, `assets/ffb-admin.*` |
| 3 · Brevo-Vorlagen | Auswahl je Mail an die Endkund*in, Versand mit Rückfall, Prüfung auf `params.ABSAGE_LINK`, 5 Sek. und 15 Min. Pause, Startvorlagen, Erinnerung per `scheduledAt` im 72-Std.-Fenster, Löschen und neu Einplanen, `FFB_TERMIN_DATUM` und `FFB_STATUS` | `class-ffb-brevo.php`, neu `class-ffb-brevo-mails.php`, Tests |
| 4 · Verschieben und Absage | Verschieben-Seite (auch Termintyp-Wechsel, ohne Personendaten, ohne Selbstblockade), Google-Termin verschieben, Absage durch Betreiber*in per Link (`operator_token`) und in der Buchungsliste mit Nachricht | `class-ffb-shortcode.php`, `class-ffb-bookings.php`, `class-ffb-google.php`, `class-ffb-availability.php`, `class-ffb-rest.php`, Buchungsliste in `class-ffb-admin.php` (nur deren Methoden), `assets/ffb-frontend.*` |
| 5 · Über & Feedback | Neuer Reiter, Haftungstexte, readme (`== Disclaimer ==`, External services), Datenschutz-Leitfaden, INSTALL-Abschnitte | `class-ffb-admin.php` (nur neuer Reiter), `readme.txt`, `docs/INSTALL.md`, `class-ffb-privacy.php` |
| 6 · Zusammenführen | Branches 1 bis 5 zusammenführen, Übersetzung, Plugin Check, alle Tests, Klicktest auf der Testseite, Projektstand | alle |

Schnittstellen, die Paket 1 anlegt und in `docs/BAU-mails-schnittstellen.md` beschreibt (2 bis 4 halten sich daran):
- Mail-Schlüssel: `confirmation`, `reminder`, `rescheduled`, `cancellation` (an die Endkund*in), `operator_new`, `operator_rescheduled`, `operator_cancellation` (an die Betreiber*in).
- `FFBooking_Mail_Texts::get( $mail_key, $event_type_id = 0 )` liefert die wirksamen Texte (global plus Abweichung des Termintyps), `::defaults( $mail_key )`, `::save_global()`, `::sanitize()`, `::allowed_user_html()`. Speicher: Option `ffbooking_mail_texts`, Spalte `mail_texts` am Termintyp.
- `FFBooking_Placeholders::values( $booking, $mail_key, $extra = array() )` und `::replace( $text, $values )`, `::brevo_params( $values )`.
- `FFBooking_Mailer::render( $mail_key, $booking, $extra = array() )` gibt Betreff, HTML und Text zurück. Versand und Vorschau nutzen genau diese Funktion.
- Filter `ffbooking_mail_transport` vor dem Versand: Gibt ein Paket `true` zurück, hat es die Mail selbst verschickt (Brevo), sonst geht die Plugin-Mail raus.
- Aktion `ffbooking_mail_card_after_mode` in der Karte jeder Mail (Paket 2 ruft sie auf, Paket 3 zeigt dort die Brevo-Auswahl).
- Aktionen `ffbooking_booking_created`, `ffbooking_booking_rescheduled( $booking, $old_booking )`, `ffbooking_booking_cancelled( $booking, $by )` (Paket 4 löst die beiden letzten aus, Paket 3 hört darauf).
- `FFBooking_Mailer::notify_tech( $subject, $message )` für technische Hinweise, höchstens einmal am Tag je Betreff.
