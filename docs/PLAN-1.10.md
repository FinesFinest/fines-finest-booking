# Plan für Version 1.10

Stand 22.12.2026 · Status: Plan mit Fines Entscheidungen vom 22.12.2026 (Abschnitt 6), gebaut sind BP-92 und BP-93 · Basis: Commit 73d2f1b, Version 1.9.1

Zeilenangaben gelten für diesen Commit und verschieben sich beim Bauen. „Vorgabe“ heißt: Das habe ich entschieden, damit gebaut werden kann. „Ungeprüft“ heißt: Das steht nicht im Code und muss noch getestet oder geklärt werden.

## 1. Kurzfassung für Fine

**Termine auf Anfrage (BP-86).** Du legst je Terminart fest, ob eine Buchung sofort gilt oder erst eine Anfrage ist. Bei einer Anfrage ist die Zeit im Kalender auf deiner Website schon belegt. Du bekommst eine Mail und bestätigst oder lehnst ab, per Link oder im Backend. Erst nach deiner Bestätigung gehen Terminbestätigung, Meet-Link und Kalendereintrag raus. Antwortest du nicht rechtzeitig, verfällt die Anfrage. Die Person bekommt dann eine Mail, die Zeit ist wieder frei.

**Termine selbst eintragen (BP-75).** Ruft jemand an, trägst du den Termin im Backend ein. Das geht auch außerhalb deiner Buchungszeiten. Die Person bekommt auf Wunsch dieselbe Bestätigung wie nach einer Online-Buchung.

**Mail nach dem Termin (BP-74).** Je Terminart kannst du eine Mail einschalten, die nach dem Termin rausgeht: Dank, Links zu Unterlagen, Knopf für den nächsten Termin. Ab Werk ist sie aus.

**Verlauf je Buchung (BP-85).** Zu jeder Buchung siehst du, was wann passiert ist: gebucht, bestätigt, verschoben, Mail verschickt, Mail gescheitert, abgesagt.

**Meldungen über deine eigene Adresse (BP-90).** „Neue Buchung“ und „Absage“ werden so umgebaut, dass manitu sie voraussichtlich annimmt. Du antwortest dann über einen Knopf in der Mail. Ob manitu mitspielt, zeigt erst ein Test auf deiner Website. Bis dahin läuft alles weiter über Brevo. Die Testmail sieht künftig aus wie eine echte Meldung und sagt dir, auf welchem Weg sie angekommen ist.

**Schon fertig:** Kalender-Links für Google, Apple und Microsoft 365 (BP-92, Commits a369d9b und 73d2f1b), dein Logo unten in den Mails mit Link zur Website (BP-93, Commit a369d9b).

**Für deine Kund*innen** ändert sich nach dem Update erst etwas, wenn du es einschaltest. Ausnahme sind die Kalender-Links in der Bestätigung. Alle Buchungen bleiben, wie sie sind.

## 2. Die Punkte im Einzelnen

### 2.0 Gemeinsame Grundlage

**Was es heute gibt.** Eine Buchung ist `confirmed` (bestätigt) oder `cancelled` (abgesagt). Alles, was nach dem Speichern passiert, steht in einer einzigen Funktion der Schnittstelle: `book()` in `includes/class-ffb-rest.php` 788–964 (Google-Eintrag, Mails, Brevo-Kontakt, Antwort an den Browser).

**Was neu kommt.**

1. Neue Zustände in der vorhandenen Spalte `status`: `pending` (offene Anfrage), `declined` (abgelehnt), `expired` (verfallen), `withdrawn` (von der Person zurückgezogen). Abgelehnte Anfragen sind damit nie mit abgesagten Terminen zu verwechseln.
2. Zwei zentrale Fragen in `FFBooking_Bookings`: „Blockiert die Buchung die Zeit?“ und „Ist sie bestätigt?“. Blockierend ist `confirmed` sowie `pending`, solange `hold_until` in der Zukunft liegt. Die Zeit wird dadurch pünktlich frei, auch wenn der Hintergrunddienst von WordPress spät läuft.
3. Eine gemeinsame Funktion für alles nach der Bestätigung. Online-Buchung, bestätigte Anfrage und eigener Eintrag nutzen sie.
4. `FFBooking_Bookings::confirm_pending( $id )` macht aus einer Anfrage einen Termin. Sie läuft unter der vorhandenen Buchungssperre und ändert nur Zeilen, die noch `pending` sind. Zwei Klicks bestätigen also nie doppelt.

Das spätere Bezahl-Plugin (BP-77, Booking Pay) braucht dieselbe Grundlage mit einem Zustand `pending_payment`. 1.10 baut nur die Grundlage, keine Bezahlfunktion. Die Liste der blockierenden Zustände steht deshalb an einer Stelle.

**Datenbank, Version 7 statt 6** (`FFBOOKING_DB_VERSION`, `fines-finest-booking.php` 25):

| Tabelle | Neu | Wert für vorhandene Zeilen |
|---|---|---|
| Terminarten | `requires_approval` (0 oder 1) | 0, gilt sofort wie bisher |
| Terminarten | `hold_hours` | 72 |
| Terminarten | `followup_minutes` | 1440 (ein Tag), wirkt erst bei eingeschalteter Mail |
| Buchungen | `hold_until`, `confirmed_at` | leer |
| Buchungen | `created_by` (Benutzer*in im Backend, 0 = online) | 0 |
| Buchungen | `followup_at`, `followup_state` | beide leer, das heißt: keine Mail geplant |
| Neue Tabelle `ffbooking_history` | `id`, `booking_id`, `created_at`, `event`, `actor`, `detail` | leer |

Dazu Indizes auf `status` mit `hold_until`, `followup_state` mit `followup_at` sowie `booking_id`.

**Umstellung vorhandener Daten.** Keine Buchung wird umgeschrieben. Das Update ergänzt Spalten über den vorhandenen Weg in `includes/class-ffb-install.php` (`create_tables()` ab 771, Prüfung fehlender Spalten bei 604). Für vorhandene Buchungen ist keine Mail nach dem Termin geplant. Nach dem Update bekommt also niemand eine Mail zu einem alten Termin.

### 2.1 BP-86: Buchung als Anfrage

**Oberfläche.**

- Terminart bearbeiten: Kästchen „Buchungen erst bestätigen“, darunter die Frist in Stunden.
- Buchungsseite: Der Knopf heißt „Termin anfragen“. Danach steht dort „Deine Anfrage ist da“, ohne Meet-Link und ohne den Satz zur Kalenderdatei (`assets/ffb-frontend.js` 816–826, Texte in `includes/class-ffb-shortcode.php` 590–596).
- Buchungsliste: neuer Reiter „Anfragen“, die Zahl offener Anfragen am Menüpunkt, je Zeile „Bestätigen“ und „Ablehnen“ mit freiem Textfeld. Abgelehnte, verfallene und zurückgezogene Anfragen stehen im Reiter „Abgesagt“ mit eigener Kennzeichnung.

**Ablauf.**

1. Die Person wählt eine Zeit und schickt das Formular ab.
2. Das Plugin speichert die Anfrage und blockiert die Zeit. Google, Brevo-Kontakt, Erinnerung und Meet-Link bleiben unberührt.
3. Die Person bekommt „Anfrage erhalten“ mit einem Link zum Zurückziehen. Du bekommst „Neue Anfrage“ mit einem Link zur Entscheidung.
4. Der Link öffnet eine Seite mit den Angaben und zwei Knöpfen. Das Öffnen allein löst nichts aus, denn Virenscanner öffnen Links in Mails von selbst.
5. Du bestätigst. Das Plugin fragt den Google-Kalender frisch ab. Liegt dort inzwischen etwas, zeigt es eine Warnung, du kannst trotzdem bestätigen.
6. Jetzt läuft alles wie bei einer normalen Buchung: Kalendereintrag, Meet-Link, Bestätigung mit Kalenderdatei, Erinnerung, Brevo-Kontakt.
7. Lehnst du ab oder läuft die Frist ab, bekommt die Person eine Mail mit Link zur Buchungsseite.

**Vorgaben.**

| Frage | Vorgabe |
|---|---|
| Ist die Zeit blockiert? | Ja, auch für andere Terminarten und fürs Tageslimit |
| Wann verfällt die Anfrage? | Nach der Frist (Startwert 72 Stunden, Entscheidung 2), spätestens zum Terminbeginn |
| Meet-Link, Google-Eintrag | Erst nach der Bestätigung |
| Erinnerung | Wird bei der Bestätigung berechnet. Ist ihre Zeit dann vorbei, entfällt sie wie heute bei kurzfristigen Buchungen |
| Brevo-Kontakt | Erst nach der Bestätigung. Abgelehnte Anfragen landen nie in Brevo |
| Anfrage verschieben | Geht nicht. Zurückziehen und neu anfragen |
| Bestätigten Termin dieser Terminart verschieben | Kein Selbstverschieben durch die Person, sonst wäre deine Zustimmung umgangen. Absagen geht |
| Wechsel beim Verschieben | Terminarten mit Anfrage stehen nicht zur Auswahl |
| Absagen einer Anfrage | Die Person zieht zurück, du bekommst eine kurze Meldung. Es gibt keine Absage-Kalenderdatei, denn es gab keinen Eintrag |
| Schalter wird umgestellt | Gilt nur für neue Buchungen, offene Anfragen bleiben Anfragen |
| Meldung „Neue Anfrage“ | Nicht abschaltbar, sonst verfallen Anfragen ungesehen |
| Schutz vor Missbrauch | Vorhandenes Limit je Anschluss, dazu höchstens drei offene Anfragen je Mailadresse |

**Sonderfälle.** Bestätigst du nach Ablauf der Frist, zeigt die Seite „verfallen“. Bestätigen und Zurückziehen zur selben Zeit: Wer zuerst kommt, gewinnt, die andere Seite sieht den aktuellen Stand. Antwortet Google bei der Bestätigung nicht, gilt der Termin trotzdem, wie heute bei Online-Buchungen. Eine Terminart mit offenen Anfragen lässt sich nicht löschen.

**Folgen.**

- Datenschutz: neuer Satz im Textvorschlag (`includes/class-ffb-privacy.php` ab 211). Anfragen stehen in Auskunft und Löschung.
- Mails: neu sind „Anfrage erhalten“, „Anfrage abgelehnt oder verfallen“, „Neue Anfrage“ und „Anfrage zurückgezogen“. Texte sind änderbar wie bei den anderen Mails.
- Brevo-Vorlagen: Vorgabe für 1.10 ist der Versand der Anfrage-Mails als Plugin-Mail. Die vorhandenen vier Vorlagen bleiben unverändert.
- Google: kein Eintrag vor der Bestätigung. Folge: Im Google-Kalender siehst du eine offene Anfrage nicht.
- Übersetzung: der größte Block neuer Texte in dieser Version.
- Deinstallation: nichts Eigenes, die Spalten gehen mit der Tabelle.

### 2.2 BP-75: Termin selbst eintragen

**Oberfläche.** Knopf „Termin eintragen“ über der Buchungsliste. Formular mit Terminart, Datum, Uhrzeit, Name, Mailadresse, Telefon, den Fragen der Terminart, einer Notiz und dem Kästchen „Bestätigung schicken“ (an).

**Ablauf.**

1. Du füllst das Formular aus. Freie Zeiten werden vorgeschlagen, eine andere Zeit kannst du eintippen.
2. Liegt die Zeit außerhalb deiner Buchungszeiten, unter der Vorlaufzeit, über dem Tageslimit oder auf einem Eintrag im Google-Kalender, warnt das Plugin. Mit „Trotzdem eintragen“ geht es weiter.
3. Überschneidet sich die Zeit mit einer anderen Buchung im Plugin, geht es nicht weiter.
4. Danach läuft die gemeinsame Funktion aus 2.0. Der Termin gilt sofort, auch bei Terminarten mit Anfrage.

**Was der Code heute kann.** `FFBooking_Bookings::create()` (`includes/class-ffb-bookings.php` 90 ff.) prüft Überschneidung, Puffer und Tageslimit fest. Dafür kommt ein Schalter dazu, der Puffer und Tageslimit überspringen darf, nie die Überschneidung. Zeile 142 setzt die Einwilligung immer. Bei eigenen Einträgen bleibt sie leer, denn niemand hat das Kästchen angeklickt.

**Vorgaben.** Mailadresse ist Pflicht, weil Bestätigung, Absage-Link und Datenauskunft daran hängen. Pflichtfragen darfst du leer lassen. Du bekommst keine Meldung über deinen eigenen Eintrag. Zeiten in der Vergangenheit gehen nicht. Zugriff haben nur Administrator*innen, wie überall im Plugin.

**Folgen.**

- Datenschutz: Der Verlauf nennt „im Backend eingetragen“. Textvorschlag bekommt einen Satz zu telefonisch vereinbarten Terminen.
- Mails und Brevo-Vorlagen: dieselbe Bestätigung wie online, also auch deine Brevo-Vorlage. Zum Brevo-Kontakt siehe Entscheidung 4.
- Google: Eintrag samt Meet-Link wie bei jeder Buchung.
- Übersetzung: ein Formular voll neuer Texte. Deinstallation: nichts Eigenes.

### 2.3 BP-74: Mail nach dem Termin

**Oberfläche.** Neue Karte „Nach dem Termin“ bei den Mails, allgemein und je Terminart, mit Betreff, Text, Vorschau und Testmail. Dazu die Zeit nach Terminende. In der Buchungsliste je Termin „Keine Mail nach dem Termin“, etwa wenn jemand nicht erschienen ist.

**Ablauf.**

1. Beim Bestätigen einer Buchung berechnet das Plugin die Sendezeit aus Terminende plus eingestellter Zeit.
2. Beim Verschieben rechnet es neu, beim Absagen schaltet es die Mail ab.
3. Der vorhandene Hintergrunddienst prüft alle 15 Minuten, was fällig ist. Er markiert die Buchung vor dem Senden, damit nichts doppelt rausgeht.

**Was der Code heute kann.** Die Erinnerung arbeitet genauso (`includes/class-ffb-cron.php` 270 und 406) und dient als Muster. Abschaltbare Mails sind ab Werk an (`FFBooking_Mail_Texts::enabled()`, `includes/class-ffb-mail-texts.php` 244). Für diese Mail braucht es die Ausnahme „ab Werk aus“.

**Vorgaben.** Unterlagen kommen als Links in den Text, nicht als Anhang. Anhänge machen Mails schwer und erhöhen das Spam-Risiko. Schaltest du die Mail ein, plant das Plugin sie auch für schon gebuchte Termine in der Zukunft, nie für vergangene. Hast du sie für einen einzelnen Termin abgeschaltet (`off`), bleibt sie dort aus. War der Hintergrunddienst länger aus, sendet er nur Mails, die höchstens drei Tage überfällig sind.

**Sonderfälle.** Anfragen, abgesagte und verfallene Buchungen bekommen nie eine. Hat die Person schon den nächsten Termin gebucht, geht die Mail trotzdem raus, der Knopf bleibt.

**Folgen.**

- Datenschutz und Recht, ungeprüft: Eine reine Dankes-Mail mit Unterlagen gehört vermutlich zum Termin. Mit Angeboten oder Bitte um Bewertung kann sie Werbung sein, dann gilt § 7 UWG. Der Standardtext bleibt deshalb bei Dank, Unterlagen und Buchungslink.
- Brevo-Vorlagen: Die Mail wird die fünfte mit eigener Vorlage (`FFBooking_Brevo_Mails::KEYS`, `includes/class-ffb-brevo-mails.php` 85). Ein Absage-Link ist hier keine Pflicht. Das Plugin verschickt sie zur fälligen Zeit, es plant sie nicht vorab bei Brevo ein.
- Google: keine. Übersetzung: Betreff, Text und Karte. Deinstallation: nichts Eigenes.

### 2.4 BP-85: Verlauf je Buchung

**Oberfläche.** In jeder Zeile der Buchungsliste „Verlauf“ zum Aufklappen, mit Zeit, Ereignis und wer es ausgelöst hat (du, die Person, das Plugin).

**Was festgehalten wird.** Gebucht, angefragt, eingetragen, bestätigt, abgelehnt, verfallen, zurückgezogen, verschoben mit alter und neuer Zeit, abgesagt, jede Mail mit Ergebnis und Weg (Website, Ersatzweg, Brevo) sowie Fehler beim Google-Eintrag. Ein Eintrag scheitert still: Der Verlauf darf nie eine Buchung aufhalten.

**Was der Code heute kann.** Die Liste zeigt nur die letzte Verschiebung (`booking_history()`, `includes/class-ffb-admin.php` 1781), denn nur sie wird gespeichert (`encode_previous()`, `includes/class-ffb-bookings.php` 641). Für alte Buchungen zeigt der Verlauf, was bekannt ist: gebucht, letzte Verschiebung, abgesagt. Dazu der Satz, dass ab Version 1.10 alles festgehalten wird.

**Vorgaben.** Gespeichert werden kurze Codes, keine Mailtexte, Namen oder Adressen. Der Text entsteht beim Anzeigen, ist also immer in deiner Sprache. „Verschickt“ heißt: der Mailserver hat angenommen. Ob die Mail im Postfach liegt, weiß das Plugin nicht. Das steht auch so dabei.

**Folgen.**

- Datenschutz: Der Verlauf gehört zur Person. Auskunft, Löschung auf Anfrage und die tägliche Löschung nach 730 Tagen (`cleanup()`, `includes/class-ffb-cron.php` 527) nehmen ihn mit.
- Deinstallation: `uninstall.php` muss die neue Tabelle löschen, wenn „Daten löschen“ an ist.
- Mails, Brevo-Vorlagen, Google: unverändert, sie werden nur mitgeschrieben.
- Übersetzung: ein Satz je Ereignis.

### 2.5 BP-90: Meldungen, die manitu annimmt

**Was bekannt ist.** Im Live-Test vom 22.12.2026 kam die Testmail über booking@ an. „Neue Buchung“ und „Absage“ lehnte manitu mit „554 5.7.1 Spam message rejected“ ab, der Ersatzweg über Brevo stellte beide zu.

**Was der Code zeigt.** Echte Meldungen tragen die Adresse der buchenden Person als Antwortadresse (`headers_reply_to()`, `includes/class-ffb-mailer.php` 102). Die Testmail hat keine Antwortadresse und keine Buchungsdaten (`send_test()`, 298). Sie sagt also nichts über echte Meldungen aus. `dispatch()` (227) meldet auch dann Erfolg, wenn nur der Ersatzweg geklappt hat.

**Vermutung, ungeprüft.** Absender und Empfänger mit derselben Domain plus fremde Antwortadresse sieht für den Filter nach Fälschung aus. Über Brevo hatten beide Mails trotzdem 5,79 und 4,73 Punkte, es zählen also noch andere Merkmale. Der Umbau kann helfen, sicher ist es nicht.

**Umbau.**

1. Ist eine eigene Absenderadresse eingetragen, fehlt die fremde Antwortadresse. Stattdessen steht in allen Meldungen der Knopf „Antworten“, der eine Mail an die Person mit fertigem Betreff öffnet. In „Absage“ fehlt heute jeder Block dafür (`fixed_parts()`, 1368).
2. Auf dem Ersatzweg und ohne eigene Absenderadresse kommt die Antwortadresse wieder hinein.
3. Die Testmail wird aus der Vorlage „Neue Buchung“ mit Beispieldaten gebaut und läuft über denselben Weg. Der Betreff beginnt mit „[Test]“.
4. Das Backend nennt den Weg: „über deine eigene Adresse angekommen“ oder „eigene Adresse abgelehnt, über den Ersatzweg verschickt“, mit der Fehlermeldung.

**Sonderfall.** Drückst du in der Mail auf „Antworten“ des Mailprogramms statt auf den Knopf, geht die Antwort an booking@. Der Hinweis steht neben dem Knopf.

**Folgen.** Keine neuen Spalten, keine Umstellung. Datenschutz, Google, Brevo-Vorlagen und Deinstallation sind nicht betroffen. Dazu kommen wenige neue Texte.

### 2.6 Schon gebaut

BP-92 und BP-93 sind im Commit a369d9b, die Ausnahme für Gmail-Adressen in 73d2f1b. Offen ist nur, dass sie in Prüfrunde, Übersetzung und Live-Test mitlaufen.

## 3. BP-86: Alle Stellen, die den Status fest prüfen

Gesucht wurde nach `confirmed` und `cancelled` in allen PHP- und JS-Dateien ohne Tests. Stellen ohne Statusprüfung, die trotzdem betroffen sind, stehen in der dritten Tabelle.

### Muss sich ändern

| Datei und Zeile | Heute | Änderung |
|---|---|---|
| `class-ffb-bookings.php` 31, 41 `in_range()` | nur `confirmed` | blockierende Zustände. Davon hängen freie Zeiten, Puffer und Tageslimit ab |
| 103 `create()` Überschneidung | nur `confirmed` | blockierende Zustände |
| 139 `create()` | speichert immer `confirmed` | Zustand als Parameter, bei Anfragen mit `hold_until` und Erinnerung `off` |
| 443, 454, 460 `cancel()` | nur `confirmed` wird `cancelled` | bleibt für Termine. Eigene Funktion für ablehnen, verfallen und zurückziehen |
| 527 `reschedule_state()` | alles andere ist „abgesagt“ | eigene Antworten für offen, abgelehnt, verfallen, zurückgezogen |
| 725 `reschedule()` Überschneidung | nur `confirmed` | blockierende Zustände |
| 851 `count_upcoming()` | nur `confirmed` | blockierende Zustände, schützt die Terminart vor dem Löschen |
| 874–881 `query()` | anstehend, vergangen, abgesagt | neue Auswahl „Anfragen“, der Reiter „Abgesagt“ zeigt alle beendeten Zustände |
| `class-ffb-admin.php` 1825, 1887, 1906 | alles außer `confirmed` heißt „abgesagt“ | eigene Kennzeichnung und Knöpfe je Zustand |
| `class-ffb-rest.php` 998 Absage durch die Person | prüft nur `cancelled` | Anfrage zurückziehen, beendete Zustände mit eigenem Text |
| 1180 Absage durch dich | prüft nur `cancelled` | offene Anfrage führt zur Entscheidungsseite, beendete mit eigenem Text |
| `class-ffb-shortcode.php` 997 | Text „abgesagt“ | Texte für die neuen Zustände |
| 1175, 1226 Absage-Seiten | `cancelled`, vergangen oder absagbar | eigene Ansicht für Anfragen und beendete Zustände |
| `class-ffb-calendar-file.php` 121, 198 | alles andere ist „abgesagt“ | bei offener Anfrage „noch nicht bestätigt“ |
| `class-ffb-brevo.php` 209 `status_attributes()` | alles außer `cancelled` gilt als gebucht | nur `confirmed` gilt als gebucht, andere Zustände schreiben nichts |
| `class-ffb-brevo-mails.php` 1387 | wartet zwei Minuten ab `created_at` | ab `confirmed_at`, falls gesetzt. Sonst plant der Dienst die Erinnerung, während die Bestätigung noch läuft |

### Bleibt richtig, bekommt nur einen Test

| Datei und Zeile | Warum |
|---|---|
| `class-ffb-bookings.php` 293 `confirm_scheduled()` | Erinnerung nur für bestätigte Termine |
| 716, 762 `reschedule()` | Verschieben nur für bestätigte Termine, nur der Fehlertext wird genauer |
| `class-ffb-cron.php` 270, 357, 406, 455 | Erinnerungen nur für bestätigte Termine |
| `class-ffb-brevo-mails.php` 342, 913 | Erinnerung bei Brevo nur für bestätigte Termine |
| `class-ffb-brevo.php` 238 | nächster Termin im Kontakt nur bestätigt |
| `class-ffb-google.php` 1504 | verspäteter Google-Eintrag nur für bestätigte Termine |
| `class-ffb-admin.php` 336 | Bestätigung erneut senden nur für bestätigte Termine |
| `class-ffb-install.php` 823, `class-ffb-mails-admin.php` 781 | Standardwert und Beispieldaten |
| `class-ffb-google.php` 1497, `class-ffb-allday.php` 185, 272 | Das ist der Status von Google, nicht der eigene |

`class-ffb-admin.php` 1707 ist nur der Schlüssel für einen Hinweistext.

### Ohne Statusprüfung, trotzdem betroffen

| Datei und Zeile | Änderung |
|---|---|
| `class-ffb-rest.php` 788–964 `book()` | aufteilen: speichern, dann je Terminart Anfrage-Mails oder gemeinsame Funktion |
| `class-ffb-cron.php` 367–370 | schließt eingeplante Erinnerungen ohne Statusfilter. Anfragen stehen auf `off` und fallen nicht hinein, Test ergänzen |
| 527 `cleanup()` | löscht nach Terminzeit, Verlauf mitlöschen |
| 15-Minuten-Dienst | abgelaufene Anfragen auf `expired` setzen und Mail senden, je Lauf höchstens 50 |
| `class-ffb-brevo-mails.php` 1425 `on_cancelled()` | wird für Anfragen nicht aufgerufen, weil sie einen eigenen Weg haben |
| `class-ffb-shortcode.php` 50 `reschedule_available()` | aus bei Terminarten mit Anfrage |
| `class-ffb-rest.php` 1054 | Wechsel zu einer Terminart mit Anfrage ablehnen, auch wenn jemand die Seite umgeht |
| `class-ffb-privacy.php` 96 | gibt den Status als rohen Code aus, künftig als Wort |
| `assets/ffb-frontend.js` 816–826 | Erfolgsmeldung je nach Antwort |

## 4. Baupakete

Modelle: Opus für Datenmodell, Sicherheit und schwierige Stellen, Sonnet für Routine. Jedes Paket endet mit grünen Tests (`vendor/bin/phpunit`), eigenen neuen Tests sowie einem Commit durch den Hauptchat.

| Nr. | Paket | Modell | Braucht | Parallel zu |
|---|---|---|---|---|
| 03 | Grundlage | Opus | nichts | 04 |
| 04 | Meldungen für manitu (BP-90) | Sonnet | nichts | 03 |
| 05 | Verlauf (BP-85) | Sonnet | 03, 04 | keinem |
| 06 | Anfrage, Ablauf und Mails (BP-86) | Opus | 05 | keinem |
| 07 | Anfrage, Oberfläche (BP-86) | Sonnet | 06 | 08, 09 |
| 08 | Selbst eintragen (BP-75) | Sonnet | 06 | 07, 09 |
| 09 | Mail nach dem Termin (BP-74) | Sonnet | 06 | 07, 08 |
| 10 | Datenschutz, Texte, Anleitung | Sonnet | 07, 08, 09 | keinem |
| 11 | Prüfrunde und Release | Opus für Sicherheit, sonst Sonnet | 10 | keinem |

Parallele Pakete laufen in eigenen Worktrees. Paket 03 legt die neuen Klassendateien leer an und bindet sie in `fines-finest-booking.php` ein. So muss später niemand mehr an diese Datei.

**03 · Grundlage**
- Ziel: neue Zustände, Datenbank Version 7, `confirm_pending()`, gemeinsame Funktion nach der Bestätigung. Nach außen ändert sich nichts.
- Dateien: `fines-finest-booking.php`, `class-ffb-install.php`, `class-ffb-bookings.php`, `class-ffb-event-types.php`, `class-ffb-rest.php`, `class-ffb-brevo.php`, `class-ffb-brevo-mails.php` (nur 1387), `uninstall.php`, `tests/support/FakeWpdb.php`, leere Dateien `class-ffb-history.php`, `class-ffb-requests.php`, `class-ffb-manual-admin.php`, `class-ffb-followup.php`.
- Fertig, wenn: alle bisherigen Tests ohne Änderung an ihren Erwartungen grün sind, ein Update von Version 6 auf 7 mit Bestandsdaten geprüft ist, eine Anfrage die Zeit blockiert, nach `hold_until` freigibt und zwei Bestätigungen nur einen Termin ergeben.

**04 · Meldungen für manitu**
- Ziel: Umbau aus 2.5.
- Dateien: `class-ffb-mailer.php`, `class-ffb-admin.php` (nur Testmail 381–395 und deren Hinweise), Mail-Tests.
- Fertig, wenn: Tests zeigen, dass bei eigener Absenderadresse keine fremde Antwortadresse im Kopf steht, sie auf dem Ersatzweg da ist, der Knopf in allen drei Meldungen steht und die Testmail den Weg nennt.

**05 · Verlauf**
- Ziel: Verlauf schreiben und anzeigen, dazu zwei Einhängepunkte in der Buchungsliste (über der Liste und je Zeile) für die Pakete 08 und 09.
- Dateien: `class-ffb-history.php`, `class-ffb-mailer.php` (`send()`), `class-ffb-bookings.php`, `class-ffb-admin.php`, `class-ffb-cron.php` (`cleanup()`), `class-ffb-privacy.php`.
- Fertig, wenn: jedes Ereignis genau einen Eintrag ergibt, eine fehlende Tabelle keine Buchung verhindert und Löschung wie Auskunft den Verlauf erfassen.

**06 · Anfrage, Ablauf und Mails**
- Ziel: Anfrage von der Buchung bis zu Bestätigung, Ablehnung, Verfall und Rückzug.
- Dateien: `class-ffb-requests.php`, `class-ffb-rest.php`, `class-ffb-cron.php`, `class-ffb-shortcode.php`, `class-ffb-calendar-file.php`, `class-ffb-mail-texts.php`, `class-ffb-mailer.php`, `class-ffb-placeholders.php`, `class-ffb-mails-admin.php`.
- Fertig, wenn: jede Zeile aus Abschnitt 3 einen Test hat, das bloße Öffnen eines Links nichts ändert, fremde oder vertauschte Schlüssel abgewiesen werden und vor der Bestätigung kein Aufruf an Google oder den Brevo-Kontakt geht.

**07 · Anfrage, Oberfläche**
- Ziel: Schalter und Frist in der Terminart, Reiter „Anfragen“, Knöpfe, Zahl am Menü, Texte auf der Buchungsseite.
- Dateien: `class-ffb-admin.php`, `class-ffb-shortcode.php` (nur Texte), `assets/ffb-frontend.js`, Admin-CSS.
- Fertig, wenn: der ganze Weg in einer lokalen Testinstallation klappt, auch am Handy und nur mit der Tastatur.

**08 · Selbst eintragen**
- Ziel: Formular aus 2.2.
- Dateien: `class-ffb-manual-admin.php` und eigene Tests. Den Schalter in `create()` legt schon Paket 03 an.
- Fertig, wenn: Überschneidungen nie durchgehen, Warnungen bestätigt werden müssen, die Einwilligung leer bleibt sowie Rechte und Sicherheitsschlüssel des Formulars geprüft sind.

**09 · Mail nach dem Termin**
- Ziel: Mail aus 2.3.
- Dateien: `class-ffb-followup.php`, `class-ffb-cron.php`, `class-ffb-mail-texts.php`, `class-ffb-mailer.php`, `class-ffb-mails-admin.php`, `class-ffb-brevo-mails.php`.
- Fertig, wenn: nach dem Update niemand ungefragt eine Mail bekommt, zwei gleichzeitige Läufe nur eine Mail senden, Verschieben neu rechnet und Absagen abschaltet.

**10 · Datenschutz, Texte, Anleitung**
- Ziel: Textvorschlag für die Datenschutzerklärung, Auskunft und Löschung für alle neuen Spalten, `uninstall.php` gegenprüfen, deutsche Übersetzung, `readme.txt`, Changelog, Anleitung, Versionsnummer.
- Dateien: `class-ffb-privacy.php`, `uninstall.php`, `languages/`, `readme.txt`, `changelog.txt`, `fines-finest-booking.php`.
- Fertig, wenn: kein deutscher Text fehlt, `tests/UninstallTest.php` grün ist und Plugin Check keine Fehler meldet.

**11 · Prüfrunde und Release**
- Ziel: Skill pruefrunde (Sicherheit, Funktion, Anwenderfreundlichkeit, Ideen), Reparaturen, dann `docs/RELEASE-ablauf.md`.
- Fertig, wenn: Sicherheit nicht rot ist, die Live-Tests aus Abschnitt 5 bestanden sind und Fine das Release freigibt.

## 5. Risiken und Tests

| Risiko | Gegenmittel |
|---|---|
| Doppelbuchung, weil eine Stelle Anfragen übersieht | Liste in Abschnitt 3, ein Test je Zeile, eine gemeinsame Funktion statt einzelner Abfragen |
| Aufteilen von `book()` ändert die normale Buchung | Paket 03 für sich, bisherige Tests bleiben unverändert |
| Fremde bestätigen Anfragen | eigener Schlüssel nur in deiner Mail, Knopf statt Link, begrenzte Versuche |
| Anfragen blockieren deinen Kalender | Frist, Limit je Anschluss, höchstens drei offene je Mailadresse |
| Hintergrunddienst läuft selten, weil kaum jemand die Website besucht | Zeit wird auch ohne ihn frei, nur die Mail kommt später |
| Mails nach alten Terminen | nichts geplant für vorhandene Buchungen, beim Einschalten zählen nur künftige Termine |
| Viele neue Texte bleiben auf translate.wordpress.org hängen (BP-89, bei 1.9.1 fehlten 12 in Stable) | alle Texte in einem Schwung nach Development, Zahlen vor und nach dem Tag vergleichen, Import in Stable einplanen |
| Rückkehr zu 1.9.1 | Die alte Version kennt Anfragen nicht. Offene Anfragen vorher entscheiden, sonst gilt ihre Zeit als frei |

**Automatisch prüfbar:** Zustände, Sperre, Fristen, Mailköpfe, Rechte, Update der Datenbank, Löschung, Deinstallation. Die Tests nutzen eine nachgebaute Datenbank. Das echte Update braucht deshalb einmal eine lokale WordPress-Installation mit MySQL.

**Nur live prüfbar:**

1. Nimmt manitu „Neue Buchung“, „Neue Anfrage“ und „Absage“ über booking@ an? Test mit einer Gmail-Adresse als buchende Person. Lehnt manitu weiter ab, bleibt Brevo der Weg.
2. Anfrage mit echtem Google-Kalender: kein Eintrag vorher, Eintrag mit Meet-Link nach der Bestätigung.
3. Bestätigung und Mail nach dem Termin über eine echte Brevo-Vorlage.
4. Kalender-Links und Logo in Gmail, Outlook und Apple Mail.
5. Buchungsseite mit dem Seitencache von WP Super Cache.
6. Deutsches Sprachpaket nach dem Release.

## 6. Entscheidungen für Fine

**1. Kommt alles zusammen?** Entschieden am 22.12.2026: alles in 1.10.
- Alles in 1.10 (empfohlen): ein Update, eine Übersetzung, die Meldungen über booking@ warten so lange mit.
- Erst 1.10 mit BP-90, Verlauf, Kalender-Links und Logo, danach 1.11 mit dem Rest: Du hast die Kalender-Links früher, dafür gibt es zwei Releases mit zwei Übersetzungsrunden.

**2. Wie lange gilt eine Anfrage, wenn du nicht antwortest?** Entschieden am 22.12.2026: 72 Stunden.
- 48 Stunden (empfohlen): Du hast auch übers Wochenende meist Zeit, die Person wartet höchstens zwei Tage.
- 24 Stunden: Zeiten werden schneller frei, dafür verfällt eine Anfrage von Freitagabend am Samstag.
- 72 Stunden: Du hast mehr Luft, eine Zeit bleibt aber bis zu drei Tage blockiert.

Das ist der Startwert, je Terminart lässt er sich ändern.

**3. Wann geht die Mail nach dem Termin raus?** Entschieden am 22.12.2026: einen Tag nach Terminende.
- Einen Tag nach Terminende (empfohlen): Du kannst vorher noch Unterlagen verlinken oder die Mail für jemanden abschalten.
- Zwei Stunden nach Terminende: Das Gespräch ist frisch, dir bleibt aber kaum Zeit zum Eingreifen.

Auch das ist der Startwert, je Terminart lässt er sich ändern. Die Mail selbst ist ab Werk aus.

**4. Kommen Personen, die du selbst einträgst, als Kontakt nach Brevo?** Entschieden am 22.12.2026: Kästchen im Formular, ab Werk aus.
- Kästchen im Formular, ab Werk aus (empfohlen): Du entscheidest je Termin, ob du die Zustimmung hast.
- Nie: Am einfachsten für den Datenschutz, dafür fehlen diese Personen in Brevo.
- Immer: Brevo ist vollständig, aber es fehlt der Nachweis einer Einwilligung.

## 7. Empfehlung zum Release

**Ein Release, 1.10 mit allen Punkten.** Gründe:

- Vier der fünf Punkte brauchen neue Spalten oder die neue Tabelle. Zusammen ist es ein Umbau der Datenbank statt mehrerer.
- Eigene Einträge und Anfragen nutzen dieselbe gemeinsame Funktion.
- Jedes Release kostet eine Übersetzungsrunde mit Wartezeit.
- Anfrage und Mail nach dem Termin sind ab Werk aus. Wer sie nicht nutzt, merkt vom Update wenig.

**Sollbruchstelle.** Wird die Prüfrunde bei der Anfrage rot und die Reparatur dauert, kommt 1.10 ohne BP-86. Dafür muss nur der Schalter in der Terminart ausgeblendet werden, die Grundlage stört nicht. Fällt der Live-Test bei manitu durch, hält das 1.10 nicht auf, denn Brevo stellt die Meldungen weiter zu.

**Nicht in 1.10:** alles zum Bezahlen (BP-77), Brevo-Vorlagen für Anfrage-Mails, Verschieben von Terminen auf Anfrage sowie eine zweite Erinnerung an dich, bevor eine Anfrage verfällt.
