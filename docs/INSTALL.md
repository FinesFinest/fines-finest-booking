# Fines Finest Booking – Einrichtung

Diese Anleitung führt dich einmal komplett durch die Einrichtung. Wo `deine-domain.de` steht, setzt du deine eigene Adresse ein.

Rechne mit 30 bis 45 Minuten. Der Google-Teil ist der einzige fummelige Schritt. Du machst ihn genau einmal, und der Assistent im Plugin führt dich Schritt für Schritt hindurch.

---

## 1. Plugin installieren

WordPress-Backend, **Plugins → Installieren → Plugin hochladen**, ZIP wählen, aktivieren.

Beim Aktivieren entstehen drei Datenbanktabellen und ein Beispiel-Termintyp „Erstgespräch", 30 Minuten, Mo–Do 9–12 und 14–17 Uhr, Fr 9–13 Uhr, zwölf Stunden Vorlauf. Alles änderbar.

Auf der Einstellungsseite steht oben ein Kasten mit dem Einrichtungsstand. Daran kannst du dich entlanghangeln, er zeigt dir jederzeit, was noch fehlt.

Im Menü links steht ab jetzt **Buchungen**.

---

## 2. Google-Cloud-Projekt anlegen

Das brauchst du, damit dein WordPress mit deinem Kalender reden darf. Es kostet nichts, du machst es einmal, und es dauert etwa zehn Minuten. Über die Server der Plugin-Autorin läuft dabei nichts. Das Projekt gehört dir.

Du musst dir die Schritte nicht merken. Unter **Buchungen → Einstellungen** steht im Abschnitt Google-Kalender der **Google-Einrichtungsassistent**. Er öffnet die richtigen Seiten der Google Cloud Console und hält die Werte zum Kopieren bereit. Hier dieselben Schritte zum Nachlesen:

**2.1 Projekt anlegen.** Auf [console.cloud.google.com/projectcreate](https://console.cloud.google.com/projectcreate) mit dem Google-Konto anmelden, in dessen Kalender die Termine landen sollen. Name zum Beispiel `Buchung`, **Erstellen**.

**2.2 Kalender-Schnittstelle einschalten.** Auf [Google Calendar API](https://console.cloud.google.com/apis/library/calendar-json.googleapis.com) prüfen, dass oben dein neues Projekt ausgewählt ist, dann **Aktivieren**.

**2.3 Zustimmungsseite einrichten.** Auf der [Google Auth Platform](https://console.cloud.google.com/auth/overview) auf **Erste Schritte** klicken. App-Name frei wählbar, zum Beispiel der Name deiner Website. Als E-Mail für Support und Kontakt deine Adresse. Als Zielgruppe **Extern**.

**2.4 Client erstellen.** Auf [Clients erstellen](https://console.cloud.google.com/auth/clients/create) den Typ **Webanwendung** wählen. Die **autorisierten JavaScript-Quellen** bleiben leer. Unter **Autorisierte Weiterleitungs-URIs** trägst du genau die Adresse ein, die im Plugin bei „Weiterleitungs-URI" steht. Kopier sie dort mit dem Knopf, tipp sie nicht ab. Seit Version 1.3.0 endet sie auf `admin.php?page=ffbooking-settings`. Hast du Google mit einer älteren Version verbunden, trag die neue Adresse zusätzlich ein, bevor du neu verbindest. Die bestehende Verbindung läuft auch ohne das weiter.

Nach **Erstellen** zeigt Google **Client-ID** und **Client-Secret**. Kopier beide.

**2.5 App veröffentlichen.** Auf [Zielgruppe](https://console.cloud.google.com/auth/audience) auf **App veröffentlichen** klicken und bestätigen. Sonst beendet Google die Verbindung nach sieben Tagen. Eine Überprüfung durch Google brauchst du nicht, solange nur dein eigenes Konto zugreift.

---

## 3. Eintragen, prüfen, verbinden

**Buchungen → Einstellungen**. Client-ID und Client-Secret eintragen, **Speichern**. Das Plugin schneidet Leerzeichen und Zeilenumbrüche am Rand weg, die beim Kopieren oft mitkommen. Schon beim Tippen warnt es, wenn die beiden Felder vertauscht sind oder die Client-ID nicht auf `.apps.googleusercontent.com` endet.

Danach im Assistenten auf **Bei Google prüfen** klicken. Dafür muss sich niemand anmelden. Das Plugin fragt bei Google nach und sagt dir, was nicht stimmt:

- **Google kennt diese Client-ID nicht.** Die ID ist falsch oder der Client wurde gelöscht. Kopier sie noch einmal aus der Cloud Console.
- **Google lehnt das Client-Secret ab.** Das Secret noch einmal kopieren.
- **Die Weiterleitungs-URI fehlt.** Im Google-Client die Adresse aus Schritt 2.4 eintragen und speichern. Google braucht manchmal ein paar Minuten, bis es gilt.
- **Unklar.** Die Prüfung konnte die Antwort von Google nicht lesen. Das ist kein Fehler. Du kannst trotzdem verbinden, dabei zeigt sich, ob alles passt.

Wenn die Prüfung grün ist, erscheint **Mit Google verbinden**. Klicken, Konto wählen. Google zeigt einmal eine Warnung, dass die App nicht überprüft ist: **Erweitert**, dann weiter. Lass auf der nächsten Seite **alle Haken für den Kalender gesetzt**. Fehlt einer, lehnt das Plugin die Verbindung mit einer klaren Meldung ab. Du landest zurück im Backend und siehst einen grünen Punkt.

Später prüft **Verbindung prüfen** im Assistenten, ob der Zugriff noch funktioniert: Token, Kalender-Schnittstelle und Zielkalender. Dabei ändert das Plugin nichts. Beendet Google die Verbindung von sich aus, zeigt die Einstellungsseite oben einen Hinweis mit der Ursache.

**Geheime Felder (ab 1.9.0).** Client-Secret und Brevo-Schlüssel zeigt die Seite nach dem Speichern nicht mehr an, auch nicht im Quelltext. Du siehst nur die letzten vier Zeichen. Feld leer lassen behält den Wert, ein neuer Wert ersetzt ihn, der Haken **Gespeicherten Wert löschen** entfernt ihn. Gespeichert wird alles verschlüsselt, auch die Google-Token. Wer mehr Schutz will, trägt in `wp-config.php` einen eigenen Schlüssel ein: `define( 'FFBOOKING_ENCRYPTION_KEY', 'langer zufälliger Wert' );`. Den Schlüssel danach nicht mehr ändern, sonst lassen sich die Werte nicht mehr lesen. Dann meldet das Plugin oben im Backend, welche Werte neu eingetragen werden müssen. Die Zugangsdaten selbst gehen auch als Konstante: `FFBOOKING_GOOGLE_CLIENT_SECRET` und `FFBOOKING_BREVO_API_KEY`. Dann stehen sie gar nicht in der Datenbank, und das Feld ist gesperrt.

**Zielkalender**: Hier landen die gebuchten Termine. Nach dem Verbinden ist das ein Auswahlfeld, angeboten werden nur Kalender, in die du schreiben darfst.

**Weitere Kalender prüfen**: Kalender, die nur blocken sollen. Zum Ankreuzen, siehe Abschnitt 3b.

---

## 3b. Weitere Kalender blocken lassen

Das Plugin prüft vor jeder Anzeige deinen Kalender. Du kannst zusätzliche Kalender eintragen, die ebenfalls blocken sollen – zum Beispiel einen privaten.

**Wichtig:** Das funktioniert nur mit Kalendern, die das verbundene Google-Konto auch sehen darf. Ein Kalender aus einem anderen Google-Konto muss vorher freigegeben werden. Ohne Freigabe antwortet Google mit einem Fehler für diesen Kalender, und er blockt schlicht nichts.

Das Plugin erkennt das: Unter *Buchungen → Einstellungen* werden nur Kalender zum Ankreuzen angeboten, die wirklich abgefragt werden können. Steht ein Kalender in den Einstellungen, der nicht erreichbar ist, erscheint eine rote Warnung.

### Einen Kalender aus einem anderen Konto freigeben

Im **anderen** Google-Konto, also dem, dem der Kalender gehört:

1. Google Kalender am Computer öffnen, links unter **Meine Kalender** den Kalender suchen.
2. Daneben auf das Dreipunkt-Menü, dann **Einstellungen und Freigabe**.
3. Links auf **Geteilt mit**, dann **Personen und Gruppen hinzufügen**.
4. Die Adresse des verbundenen Kontos eintragen, also das Konto, mit dem das Plugin verbunden ist.
5. Als Berechtigung **„Alle Termindetails anzeigen"** wählen. Dann kannst du ganztägige Einträge wie Geburtstage im Reiter **Ganztägige Einträge** einzeln festlegen (Abschnitt 3c). **„Nur Verfügbarkeit anzeigen (keine Details)"** reicht auch. Dann weiß das Plugin nur, wann du belegt bist, und jeder ganztägige Eintrag verhindert Buchungen am ganzen Tag.
6. Auf **Senden** klicken. Das verbundene Konto bekommt eine Mail und muss den Link darin einmal anklicken.

Danach erscheint der Kalender in den Plugin-Einstellungen in der Ankreuzliste. Die Liste ist zehn Minuten zwischengespeichert. Mit **Kalenderliste neu laden** unter „Privaten Kalender aus einem anderen Google-Konto dazunehmen“ holst du sie sofort.

Googles eigene Anleitung dazu: https://support.google.com/calendar/answer/37082?hl=de

Ob die niedrigste Berechtigungsstufe für den Abruf über die Kalender-Schnittstelle genügt, steht bei Google nicht ausdrücklich. Die Probe ist einfach: Taucht der Kalender in der Ankreuzliste auf, reicht sie.

## 3c. Ganztägige Einträge

Google markiert ganztägige Einträge als belegt. Ein Geburtstag verhindert dann Buchungen am ganzen Tag. Unter **Buchungen → Einstellungen → Ganztägige Einträge** legst du fest, welche ganztägigen Einträge Buchungen verhindern. Termine mit Uhrzeit verhindern Buchungen zu ihrer Zeit immer. In deinem Google Kalender ändert sich nichts.

**Grundeinstellung.** Gilt für alle ganztägigen Einträge, die du nicht einzeln umstellst.
- **Wiederkehrende ganztägige Einträge verhindern Buchungen.** Zum Beispiel Geburtstage, die du in Google jährlich wiederholst. Nimm den Haken raus, dann kann an diesen Tagen gebucht werden.
- **Einmalige ganztägige Einträge verhindern Buchungen.** Zum Beispiel Urlaub oder ein freier Tag, auch über mehrere Tage. Nimm den Haken raus, dann kann an diesen Tagen gebucht werden.

Ab Werk sind beide Haken gesetzt. Dann bleibt alles wie vor Version 1.8.0.

Setzt oder entfernst du einen Haken, springen die passenden Einträge in der Liste sofort mit um. Einträge, die du einzeln umgestellt hast, bleiben so, zum Beispiel der Geburtstag deiner Oma, den du auf „nein“ gestellt hast. Unter dem Haken steht dann, welche das sind. Setzt du dort den Haken „Auch einzeln umgestellte Einträge auf die Grundeinstellung setzen“, folgen auch sie der Grundeinstellung. Neue Einträge aus Google folgen immer der Grundeinstellung.

**Einzelne ganztägige Einträge.** Die Liste zeigt alle ganztägigen Einträge ab heute aus den geprüften Kalendern. In der Spalte **Buchung verhindern?** stellst du jeden Eintrag auf ja oder nein. Ein Geburtstag steht nur einmal da, deine Wahl gilt für alle Jahre. Suche nach Titel, Filter „alle“, „nur ja“, „nur nein“ und 10, 20 oder 50 Einträge pro Seite.

Gespeichert wird nur, was du einzeln umgestellt hast, und nur die Kennung des Eintrags, kein Titel. Was in Google als „verfügbar“ markiert ist, verhindert nie Buchungen.

Kalender, die nur mit „Nur Verfügbarkeit anzeigen“ freigegeben sind, kann das Plugin nicht einzeln lesen. Dort verhindert jeder ganztägige Eintrag weiter Buchungen. Der Reiter nennt diese Kalender.
---

## 4. Mails einrichten

Immer noch unter **Einstellungen**:

- **Benachrichtigung an**: deine Adresse, dorthin geht die Meldung über jede neue Buchung
- **Absendername** und **Absenderadresse**: die Adresse muss zu deiner Domain passen, sonst landen die Mails im Spam
- **Buchungsseite**: die URL der Seite mit dem Shortcode, wird für die Absage-Links gebraucht
- **Technische Hinweise an**: die Adresse für Störungen, etwa wenn Brevo eine Vorlage ablehnt. Meist die Person, die die Website betreut.
- **Absenderadresse für Benachrichtigungen** (freiwillig, ab 1.9.1): nur für die E-Mails an dich. Ab 1.10 tragen diese E-Mails mit einer eigenen Adresse den Knopf „Antworten“, der an die Person schreibt, die gebucht hat. Drückst du stattdessen im Mailprogramm auf „Antworten“, geht deine Antwort an diese Absenderadresse. Scheitert der Versand, geht die E-Mail mit der normalen Absenderadresse raus, dann mit der Person als Antwortadresse. „Neue Anfrage“ ist die Ausnahme: Sie enthält den Link zur Entscheidung, darum steht die Person dort nie als Antwortadresse. Den Knopf „Antworten“ hat sie immer. Die Test-E-Mail sieht aus wie „Neue Buchung“ und sagt dir, welchen Weg sie genommen hat.

**Reiter E-Mails (ab 1.9.0).** Das Plugin kennt dreizehn E-Mails. An die Person, die bucht: Bestätigung, Erinnerung, Verschoben, Absage, Nach dem Termin, Anfrage erhalten, Anfrage abgelehnt und Anfrage verfallen. An dich: Neue Buchung, Verschoben, Absage, Neue Anfrage und Anfrage zurückgezogen. Die Anfrage-Mails gehen nur bei Terminarten raus, deren Buchungen du erst bestätigst (6b). Die Mail nach dem Termin ist ab Werk aus (6d). Klick eine E-Mail an und ändere Betreff, Überschrift und die Texte über und unter den Termindaten. Platzhalter wie `{vorname}` oder `{datum}` fügst du per Klick ein, rechts siehst du die Vorschau, „Test-Mail an mich“ schickt sie dir. Leere Felder nutzen den Standardtext. Ein einzelner Bindestrich im Text über oder unter den Termindaten lässt diesen Text weg. Logo, Termindaten, die Links zum Absagen und Verschieben und die Fußzeile setzt das Plugin selbst. Schrift, Ecken und Fußzeile stellst du oben im Reiter ein. Abschalten lassen sich die Erinnerung, die Mail nach dem Termin und die E-Mails an dich außer „Neue Anfrage“. Ohne sie würden Anfragen ungesehen verfallen.

**Eigene Texte je Termintyp.** Beim Termintyp gibt es denselben Abschnitt „E-Mails“. Dort stehen auch die Sprache der E-Mails, der Zeitpunkt der Erinnerung (5 Minuten bis 30 Tage vorher) und die beiden Haken zum Verschieben.

**Verschieben und Absagen.** Bestätigung, Erinnerung und Verschoben enthalten einen Absage-Link und, wenn der Termintyp es erlaubt, einen Link „Verschieben“. Verschieben geht bis zur Vorlaufzeit des Termintyps, höchstens fünf Mal je Stunde. Der Google-Termin wandert mit. Du sagst in der Buchungsliste ab oder über den Link „Termin absagen“ in den E-Mails „Neue Buchung“ und „Verschoben“ an dich. Eine Nachricht kannst du mitgeben. Nach dem Update auf 1.9.0 ist Verschieben bei allen Termintypen an.

Wichtig: WordPress verschickt Mails über `wp_mail`, und das ist auf den meisten Hostings unzuverlässig. Nimm ein SMTP-Plugin und leg Brevo als Relay dahinter. Du hast den Account ohnehin. Ohne das kommen Bestätigungen sporadisch nicht an, und das merkst du erst, wenn jemand nicht zum Termin erscheint.

---

## 5. Brevo verbinden

Brevo ist freiwillig. Alle Buchungs-E-Mails verschickt das Plugin selbst, mit oder ohne Brevo. Wer mag, lässt die E-Mails an die Person, die bucht, als eigene Brevo-Vorlage rausgehen (5e). Ein Formular in Brevo brauchst du nicht: Das Buchungsformular überträgt jeden Kontakt direkt an Brevo und in deine Liste.

**Einstellungen → Brevo**. Den API-Key findest du in Brevo unter *Einstellungen → SMTP & API → API-Keys*. Speichern, Liste auswählen, noch einmal speichern, **Verbindung testen** klicken.

Jede Buchung legt einen Kontakt an oder aktualisiert ihn, mit den Attributen `VORNAME`, `NACHNAME`, `FFB_TERMINTYP`, `FFB_TERMIN_AM`, `FFB_QUELLE`, `FFB_TERMIN_DATUM` und `FFB_STATUS`. Fehlt eins davon in Brevo, ignoriert Brevo es stillschweigend. Hat die Person schon einen früheren offenen Termin, beziehen sich Termintyp, Tag, Datum und Status auf diesen nächsten Termin. Seit 1.8.0 prüft **Verbindung testen** die Attribute und legt fehlende an, `FFB_TERMIN_DATUM` als **Datum**, die anderen als **Text**. Ein englisches Brevo-Konto mit `FIRSTNAME` und `LASTNAME` erkennt das Plugin dabei und schreibt den Namen dorthin. Klappt das Anlegen nicht, nennt der Hinweis die fehlenden Felder. Dann legst du sie in Brevo unter *Kontakte → Einstellungen → Kontakt-Attribute* selbst an.

Die Liste wählst du im Plugin aus einer Liste aus, sobald der API-Key gespeichert ist. Ohne gewählte Liste legt das Plugin den Kontakt trotzdem an, er landet dann in keiner Liste. Das Plugin sagt das auch.

Eine Sache noch: Eine Terminbuchung ist keine Newsletter-Einwilligung. Nimm eine eigene Liste dafür und schick von dort keine Werbung raus.

---

## 5b. Einrichtung per Link

Seit 1.9.0. Für alle, die den Buchungskalender für jemand anderen einrichten. Statt dir Zugangsdaten per E-Mail oder Chat schicken zu lassen, schickst du einen Link. Wer ihn bekommt, erledigt die Aufgabe selbst. Du siehst nur den Stand.

**Einstellungen → Einrichtung per Link**. Den Stand siehst du auch oben im Kasten „Einrichtung“: Dort steht je Aufgabe, ob du sie selbst machst oder per Link verschickst, und wie weit der Link ist.

1. Trag unter **Wer bekommt die Links?** Name und E-Mail-Adresse ein.
2. Wähl unter **Wer macht was?** je Aufgabe „Mach ich selbst“ oder „Per Link verschicken“ und speichere. Mischen geht.
3. Für jede Aufgabe per Link gibt es einen eigenen Kasten mit eigenem Link:
   - **Link 1: Google-Kalender.** Das Google-Projekt entsteht in dem Google-Konto, dem der Kalender gehört. Auf der Seite werden Client-ID und Client-Secret eingetragen und verbunden. Das Plugin prüft die Werte gleich bei Google.
   - **Link 2: Brevo-Schlüssel.** Auf der Seite wird der API-Key eingetragen. Das Plugin speichert ihn erst, wenn Brevo ihn angenommen hat, und dann verschlüsselt.
   - **Link 3: Ganztägige Einträge.** Geht erst, wenn Google verbunden ist. Die Seite zeigt dieselbe Liste wie der Reiter „Ganztägige Einträge“. Dort wird entschieden, welche Einträge Buchungen verhindern. Die Fertig-Seite von Link 1 bietet diesen Schritt auch gleich an.
4. **Anleitung hinter dem Link ansehen** öffnet die Seite, die der Link öffnet, als Vorschau in einem neuen Tab. Felder und Buttons sind dort ausgeschaltet.
5. Unter **Ergänzung zur Anleitung** kannst du je Link etwas Eigenes dazuschreiben, zum Beispiel „Wie am Telefon besprochen …“. Freiwillig, nur Text, höchstens 1.000 Zeichen. Die Ergänzung steht in der E-Mail und auf der Seite über der Anleitung. Die Anleitung selbst ist immer dabei. **Nur Ergänzung speichern** speichert sie, ohne einen Link zu erstellen.
6. Wähl die Gültigkeit: 24 Stunden, 3 Tage oder 7 Tage, bei Link 3 auch 14 Tage. Ab Werk 7 Tage, bei Link 3 14 Tage.
7. **Link schicken** verschickt die E-Mail. Absender ist deine Website, Antworten gehen an dich. **Link kopieren** zeigt den Link genau einmal, zum Beispiel für einen Messenger. Unter **Vorschau der E-Mail** siehst du vorher, was ankommt.

**Wichtig bei Link 1:** Im Google-Client muss eine zweite Weiterleitungs-URI stehen: `https://deine-domain.de/?ffbooking_setup=google`. Die Einrichtungsseite zeigt sie mit einem Button zum Kopieren. Du bekommst sie in der E-Mail nach dem Verschicken noch einmal. Fehlt sie, meldet Google beim Verbinden `redirect_uri_mismatch`.

Der Stand steht in jedem Kasten: noch nicht verschickt, verschickt, geöffnet, erledigt, abgelaufen, gesperrt oder widerrufen. Für jeden erledigten Link bekommst du eine E-Mail. Nach Link 2 wählst du im Reiter Brevo noch die Liste aus, das geht mit dem gespeicherten Schlüssel.

So ist der Link geschützt:

- Gespeichert wird nur ein Hash des Links, der Link selbst steht nirgends in der Datenbank.
- Ein Link gilt für eine Aufgabe. Ist sie erledigt, funktioniert er nicht mehr. Ein neuer Link macht den alten ungültig.
- **Link widerrufen** beendet ihn sofort. Bereits gespeicherte Daten bleiben.
- Erledigst du die Aufgabe selbst im Backend oder stellst sie zurück auf „Mach ich selbst“, funktioniert der offene Link nicht mehr.
- Nach zehn falschen Links von derselben IP-Adresse macht die Seite eine Stunde Pause. Nach fünf abgelehnten Brevo-Schlüsseln ist Link 2 gesperrt und du bekommst eine E-Mail.
- Die Seite braucht https. Nur in einer lokalen Testumgebung (`WP_ENVIRONMENT_TYPE` = `local`) geht es auch ohne.

Grenze: Wer Admin-Zugang zur Website hat, kann gespeicherte Schlüssel technisch trotzdem auslesen. Der Link verhindert nur, dass sie per E-Mail oder Chat verschickt werden.

Blockiert Brevo Anfragen wegen der Einstellung *Sicherheit → Autorisierte IPs*, erkennt das Plugin das. Die Seite sagt dann, was in Brevo umzustellen ist.

---

## 5c. Erinnerung pünktlich: Cronjob beim Hosting

Wenn die Erinnerung eine Mail des Plugins ist, schickt WordPress sie über WP-Cron. Der läuft nur, wenn jemand die Website aufruft. Bei wenig Besuch kommt die Erinnerung dann zu spät.

1. Richte beim Hosting einen echten Cronjob ein, der alle 15 Minuten `wp-cron.php` aufruft, zum Beispiel `https://deine-website.de/wp-cron.php?doing_wp_cron`. Das geht bei den meisten Hostern im Kundenmenü unter „Cronjobs“.
2. Schalte in der `wp-config.php` den Aufruf bei jedem Seitenbesuch ab: `define( 'DISABLE_WP_CRON', true );`. Sonst läuft er doppelt.
3. Prüfe es im Einrichtungsstand oben auf der Einstellungsseite. Dort steht, wann die Erinnerungsaufgabe zuletzt lief. Der Abstand soll höchstens 15 Minuten betragen.

Ohne Cronjob hilft die Erinnerung über eine Brevo-Vorlage (5e). Brevo verschickt sie pünktlich, auch wenn niemand die Website aufruft.

---

## 5d. Erinnerung als Automation in Brevo

Wer die Erinnerung lieber ganz in Brevo baut, nutzt die Kontaktattribute, die das Plugin bei jeder Buchung schreibt.

- `FFB_TERMIN_DATUM`: der Tag des nächsten Termins dieses Kontakts (Typ Datum).
- `FFB_STATUS`: `gebucht`, `abgesagt` oder `verschoben`, immer in dieser Schreibweise, egal in welcher Sprache die Website läuft.

Bei Absage und Verschieben aktualisiert das Plugin beide Werte. Hat jemand zwei Termine und sagt einen ab, rechnet das Plugin beide Werte aus dem verbleibenden Termin neu.

So baust du die Automation:

1. In Brevo **Automation → Neuer Workflow → Eigener Workflow**.
2. Auslöser: **Kontaktattribut** `FFB_TERMIN_DATUM`, Zeitpunkt zum Beispiel „1 Tag vorher“.
3. Bedingung: `FFB_STATUS` ist **nicht** `abgesagt`. So bekommt niemand eine Erinnerung für einen abgesagten Termin.
4. Aktion: E-Mail senden mit einer Vorlage, in der der Absage-Link steht (siehe 5e).
5. Die Erinnerung des Plugins abschalten, sonst kommen zwei Erinnerungen an: im Reiter **E-Mails** in der Karte Erinnerung den Haken **Diese E-Mail verschicken** entfernen oder beim Termintyp „Aus“ wählen. Was das Plugin schon bei Brevo eingeplant hat, löscht es dabei.

„Verbindung testen“ im Brevo-Reiter legt beide Attribute an, falls sie fehlen.

---

## 5e. Eigene Brevo-Vorlage: Pflicht ist der Absage-Link

Du kannst für fünf E-Mails an die Person, die bucht, eine eigene Brevo-Vorlage wählen: Bestätigung, Erinnerung, Verschoben und Absage, dazu die Mail nach dem Termin. Die Anfrage-Mails verschickt immer das Plugin. Global im Reiter E-Mails oder je Termintyp. Das Plugin schickt sie dann über Brevo und füllt sie mit den Daten der Buchung. Ist Brevo nicht erreichbar, schickt das Plugin ersatzweise seine eigene Mail. Die E-Mails an dich verschickt immer das Plugin.

Pflicht ist der Absage-Link in Bestätigung, Erinnerung und Verschoben. Das Plugin prüft beim Speichern, ob in der Vorlage `{{ params.ABSAGE_LINK }}` steht, und speichert die Auswahl sonst nicht. Die Absage-Mail und die Mail nach dem Termin brauchen keinen.

1. Im Reiter **E-Mails** in der Karte der E-Mail auf **Startvorlage in Brevo anlegen** klicken und sie in Brevo anpassen. Oder in Brevo unter **Transaktional → E-Mail → Vorlagen** selbst eine anlegen.
2. Füge im Text einen Link ein, dessen Adresse `{{ params.ABSAGE_LINK }}` ist.
3. Wähle die Vorlage im Reiter **E-Mails** bei der passenden Mail. Das Plugin sagt dort sofort, ob etwas fehlt.

Eine Erinnerung mit Brevo-Vorlage plant das Plugin bis zu 72 Stunden vorher bei Brevo ein. Brevo verschickt sie dann pünktlich, auch ohne Besuch auf der Website. Bei Absage, Verschieben und beim Abschalten der Erinnerung löscht das Plugin sie dort wieder.

Die Werte setzt du als `{{ params.VORNAME }}`, `{{ params.DATUM }}` und so weiter ein. Brevo maskiert sie selbst, HTML aus einem Namen landet also nicht als Link in der Mail.

Das Klick- und Öffnungs-Tracking von Brevo gilt auch für diese Mails. Abschalten lässt es sich nur im Enterprise-Tarif (siehe „Was in die Datenschutzerklärung muss“).

---

## 6. Termintyp anpassen

**Buchungen → Termintypen → Kostenlose Erstanalyse**.

- **Zeitfenster**: pro Wochentag, Format `09:00-12:00, 14:00-17:00`. Leer heißt: nicht buchbar.
- **Raster**: in welchem Abstand Slots angeboten werden. 30 bedeutet halbstündlich.
- **Puffer davor und danach**: Zeit, die vor und nach jedem Termin freibleibt, wählbar im 5-Minuten-Takt. Zwischen zwei Buchungen zählen beide zusammen: Nach einem Termin 8:00 bis 8:30 Uhr mit 15 Minuten danach und 30 Minuten davor ist 9:15 Uhr der nächste Slot. 15 Minuten danach sind ein guter Wert, sonst hetzt du von Call zu Call.
- **Puffer als Sperrzeiten in den Google Kalender eintragen**: Mit Haken legt jede Buchung zwei weitere Einträge an, „Vorbereitung“ vor und „Nachbereitung“ nach dem Termin, als belegt. Sie verschwinden mit dem Termin. Ohne Haken rechnet das Plugin trotzdem mit den Puffern, im Kalender steht dann nur der Termin.
- **Vorlaufzeit**: in Minuten. 720 heißt, niemand kann für die nächsten zwölf Stunden buchen.
- **Zusatzfragen**: eine pro Zeile, Format `Label | typ | pflicht`. Typen sind `text`, `textarea`, `tel`, `url`.

Urlaub trägst du nicht hier ein, sondern als ganztägigen Termin im Google-Kalender. Das blockt automatisch.

---

## 6b. Buchungen erst bestätigen (ab 1.10)

Beim Termintyp den Haken **Buchungen erst bestätigen** setzen, darunter die **Frist zum Entscheiden** in Stunden (ab Werk 72, höchstens 720). Eine Buchung ist dann eine Anfrage:

1. Die Zeit ist sofort belegt. Im Google-Kalender steht noch nichts, auch ein Meet-Link und ein Brevo-Kontakt entstehen nicht.
2. Die Person bekommt „Anfrage erhalten“ mit einem Link zum Zurückziehen, du bekommst „Neue Anfrage“ mit einem Link zur Entscheidung.
3. Du entscheidest über den Link in der E-Mail oder in der Buchungsliste im Reiter **Anfragen**. Das Öffnen des Links allein ändert nichts.
4. Nach **Bestätigen** läuft alles wie bei jeder Buchung: Google-Eintrag, Meet-Link, Bestätigung, Erinnerung, Brevo-Kontakt. Liegt inzwischen etwas im Google-Kalender, warnt das Plugin und du kannst **Trotzdem bestätigen**.
5. Lehnst du ab oder läuft die Frist ab (spätestens 12 Stunden vor dem Termin), bekommt die Person eine E-Mail und die Zeit ist wieder frei.

Ist der Termin weniger als 24 Stunden entfernt, hast du für die Entscheidung die Hälfte der Zeit bis zum Beginn. Stell die **Vorlaufzeit** beim Termintyp auf einen Tag oder mehr, dann bleibt dir genug Zeit.

Der Link in „Neue Anfrage“ ist nur für dich. Wer ihn hat, kann entscheiden. Leite die E-Mail nicht weiter. Kommt sie bei dir nicht an, weil der Versand scheitert, steht im Backend ein Hinweis mit der Zahl der betroffenen Anfragen.

**Seitencache leeren:** Nach dem Update auf 1.10 und jedes Mal, wenn du **Buchungen erst bestätigen** ein- oder ausschaltest. Sonst zeigt die Website Besucher*innen noch die alte Buchungsseite.

Höchstens drei offene Anfragen je E-Mail-Adresse. Termine einer solchen Terminart kann die Person nicht selbst verschieben, nur absagen. Eine Umstellung gilt nur für neue Buchungen.

**Vor einer Rückkehr zu 1.9.x:** Entscheide alle offenen Anfragen. Die alte Version kennt sie nicht und vergibt ihre Zeit ein zweites Mal.

---

## 6c. Termin selbst eintragen (ab 1.10)

Über der Buchungsliste steht **Termin eintragen**, etwa nach einem Telefonat. Wähle Terminart und Datum, klick auf eine freie Zeit oder tippe eine andere ein. Außerhalb deiner Buchungszeiten, unter der Vorlaufzeit, über dem Tageslimit oder auf einem Eintrag im Google-Kalender warnt das Plugin, mit **Trotzdem eintragen** geht es weiter. Eine Überschneidung mit einer anderen Buchung im Plugin geht nie durch.

Die Bestätigung an die Person kannst du abwählen. Als Kontakt in Brevo landet sie nur, wenn du den Haken setzt. Dafür brauchst du ihre Zustimmung. Ohne Haken legt das Plugin zu diesem Termin keinen Kontakt an und ändert auch keinen, weder bei einer Absage noch beim Verschieben. Die **interne Notiz** steht in der Buchungsliste und in der Datenauskunft. Sie geht nicht an die Person und nicht in den Google-Eintrag.

---

## 6d. Mail nach dem Termin (ab 1.10)

Ab Werk aus. Einschalten unter **Einstellungen → E-Mails**, Karte **Nach dem Termin**, für alle Termintypen oder je Termintyp. Wann sie rausgeht, stellst du beim Termintyp ein (ab Werk einen Tag nach Terminende, 5 Minuten bis 30 Tage). Links zu Unterlagen schreibst du in den Text.

Für schon gebuchte künftige Termine plant das Plugin sie beim Einschalten mit, für vergangene nie. In der Buchungsliste stellst du sie je Termin ab, etwa wenn jemand nicht erschienen ist. War der Hintergrunddienst länger aus, holt er nur Mails nach, die höchstens drei Tage überfällig sind.

Dank und Unterlagen gehören zum Termin. Angebote oder die Bitte um eine Bewertung können als Werbung gelten und eine Einwilligung brauchen. Das ist keine Rechtsberatung.

---

## 6e. Verlauf je Buchung (ab 1.10)

In der Buchungsliste klappt **Verlauf** auf, was wann passiert ist und wer es ausgelöst hat. „Verschickt“ heißt: Der Mailserver hat die E-Mail angenommen. Ob sie im Postfach liegt, weiß das Plugin nicht. Zu Buchungen vor 1.10 ist nur ein Teil bekannt. Der Verlauf wird mit der Buchung gelöscht.

---

## 7. Auf der Website einbauen

Der Shortcode steht in der Termintypen-Liste, für den Standardtyp:

```
[ffbooking event="erstanalyse"]
```

Sind mehrere Termintypen aktiv, zeigt `[ffbooking]` ohne `event` Karten zur Auswahl, Überschrift „Wähle deine Terminart“. Nach dem Antippen springt die Seite zum Kalender. Die Reihenfolge der Karten bestimmt das Feld „Reihenfolge“ am Termintyp.

**Nur bestimmte Terminarten auf einer Seite (ab 1.8.0):**

```
[ffbooking events="impfung,nachsorge"]
```

Die Karten erscheinen in der Reihenfolge aus dem Shortcode. Unbekannte oder inaktive Slugs fallen still weg. Bleibt nur einer übrig, kommt gleich der Kalender. Eine andere Überschrift setzt `ueberschrift="Was darf es sein?"`, keine Überschrift `ueberschrift=""`.

**Startzeiten (ab 1.8.0):** Am Termintyp stehen „Dauer“ und „Startzeiten alle … Min.“. Für 45-Minuten-Termine, bei denen 11:00 und 11:15 frei sein sollen, trägst du Dauer 45 und Startzeiten alle 15 ein. Darunter zeigt das Formular beim Tippen die Startzeiten für 9 bis 12 Uhr. Neue Termintypen starten mit 30, wer nur die Dauer ändert, bekommt weiter halbstündliche Startzeiten.

**Uhrzeit mit Ende (ab 1.8.0):** Unter **Einstellungen → Design** zeigt der Haken „Uhrzeiten mit Ende zeigen“ auf den Zeitknöpfen „11:00–11:45“ statt „11:00“.

Bis Version 1.2.6 hieß der Shortcode `[ff_booking]`. Seiten mit dem alten Namen funktionieren weiter.

**In Oxygen**: Seite anlegen, zum Beispiel `/termin`. Ein **Code Block** oder ein **Shortcode**-Element in die Section, Shortcode einfügen. Fertig.

Logo, Farben und Schriften stellst du unter **Einstellungen → Design** ein. Ab Werk sind die Farben neutral gehalten, damit das Buchungsfeld auf jeder Website erträglich aussieht, bevor du es anpasst. Schriften stehen auf `inherit`, übernehmen also die der Seite. Seit 1.8.0:

- **Logo** aus der Mediathek. Es steht oben in jeder Mail, ab 1.10 auf Wunsch unten statt des Website-Namens (**Einstellungen → E-Mails → Logo in den E-Mails**). Nimm PNG oder JPG, viele Mailprogramme zeigen SVG und WebP nicht. Mit Haken auch über dem Buchungskalender. Das Logo in der Google Cloud (Branding) gehört nur zum Google-Anmeldefenster und taucht weder im Kalender noch in den Mails auf.
- **Schnellstart**: Hauptfarbe und Seitenhintergrund eintragen, **Alle Farben berechnen** klicken. Das Plugin füllt die neun Farbfelder, danach kannst du jedes einzeln anpassen.
- Unter jedem Farbfeld steht, wo die Farbe vorkommt.
- **Vorschau** ganz unten im Reiter: Jede Änderung siehst du sofort. Sie gilt erst nach dem Speichern.
- Linien und Rahmen folgen der Textfarbe. Die Schrift auf dem Buchungsknopf wird auf hellen Akzentfarben wie Türkis automatisch dunkel.

Die Absage-Links in den Mails zeigen auf dieselbe Seite mit dem Parameter `?ffbooking_cancel=…` (Mails bis Version 1.2.6: `?ffb_cancel=…`, diese Links gelten weiter). Das Plugin erkennt das und zeigt statt des Kalenders die Absage-Ansicht. Du brauchst dafür keine zweite Seite. Wird die Buchungsseite später umbenannt oder gelöscht, ist sie passwortgeschützt oder gar nicht eingetragen, zeigt das Plugin eine eigene schlanke Absage-Seite. Alte Links aus bereits verschickten Mails funktionieren also weiter.

**Anzeigen und Links mit Kennung (ab 1.6.0).** Unter **Einstellungen → Datenschutz** gibt es den Haken „Kennung aus dem Link an die Quelle hängen“. Ab Werk ist er aus. Mit Haken liest das Buchungsfeld `utm_source` und `utm_content` aus der Adresse und hängt beides an die Quelle der Buchung. Aus `quelle="Anzeige Meta"` und dem Link `…?utm_source=meta&utm_content=anzeige-03` wird „Anzeige Meta / anzeige-03“. Steht die Plattform schon als Wort in der Quelle, kommt sie nicht doppelt. Gespeichert werden nur Buchstaben, Ziffern und Bindestriche, höchstens 40 Zeichen je Wert. Der Browser merkt sich die Werte im offenen Tab, bis er geschlossen wird. So zählen sie auch, wenn jemand auf einer anderen Seite deiner Website bucht. Ein Cookie entsteht nicht. Die Seite darf im Cache liegen, gelesen wird im Browser. Nimm den Satz aus dem Textbaustein für die Datenschutzerklärung mit (unten).

---

## 8. Testen, bevor es live geht

Arbeite die Liste durch. Jeder Punkt hat schon mal jemandem den Launch versaut.

1. Seite im privaten Fenster öffnen, Slots erscheinen
2. Testmail über den Knopf in den Einstellungen verschicken und prüfen, ob sie ankommt
3. Termin buchen mit einer echten zweiten Mailadresse
4. Bestätigungsmail kommt an, Kalenderdatei im Anhang lässt sich öffnen
5. Termin steht im Google-Kalender, Meet-Link funktioniert
6. Benachrichtigung an dich ist da
7. Kontakt liegt in Brevo
8. Slot ist auf der Website weg, die Puffer blocken auch die Slots davor und danach; mit Haken stehen Vorbereitung und Nachbereitung im Google-Kalender
9. Trag im Google-Kalender einen Termin ein, lade die Seite neu, der Slot ist blockiert
10. Absage-Link aus der Mail klicken, Termin und Sperrzeiten verschwinden aus dem Kalender, Slot ist wieder frei
11. Auf dem Handy einmal komplett durchbuchen

---

## Wenn etwas klemmt

**Keine Slots, obwohl Zeiten gepflegt sind.** Prüf die Vorlaufzeit und ob im Google-Kalender ganztägige Termine liegen.

**Die Buchungsseite zeigt noch den alten Stand.** Leere den Seitencache deines Cache-Plugins oder Hosters, nach jedem Update und nach dem Umstellen auf **Buchungen erst bestätigen**.

**Google-Verbindung bricht nach sieben Tagen ab.** Die App steht im Testmodus. In der Cloud-Konsole auf **App veröffentlichen**, dann neu verbinden. Seit Version 1.4.0 zeigt die Einstellungsseite dafür einen Hinweis mit Link.

**Wie du von einer unterbrochenen Verbindung erfährst (ab 1.7.0).** Beendet Google die Verbindung oder kennt den Client nicht mehr, schickt das Plugin sofort eine E-Mail an die Benachrichtigungsadresse und zeigt im Dashboard, in der Pluginliste und auf den Seiten des Plugins einen roten Hinweis. Antwortet Google nur vorübergehend nicht, kommt die E-Mail erst, wenn das länger als sechs Stunden anhält. Ist die Verbindung nach drei Tagen noch kaputt, kommt eine Erinnerung, steht sie wieder, eine Entwarnung. Das Plugin prüft die Verbindung dafür stündlich, auch wenn niemand die Buchungsseite besucht. Landen diese E-Mails im Spam, die Absenderadresse des Plugins im Postfach als sicher eintragen.

**Fehler beim Verbinden.** Weiterleitungs-URI vergleichen, Zeichen für Zeichen. Ein fehlendes `www` reicht.

**Meldung „Die Google Calendar API ist abgeschaltet“.** In Schritt 2.2 wurde die Schnittstelle nicht aktiviert, oder in einem anderen Projekt. **Verbindung prüfen** zeigt den Link zum richtigen Projekt. Aktivieren, eine Minute warten, noch einmal prüfen.

**Meldung „Google hat dem Plugin keinen Zugriff auf den Kalender gegeben“.** Auf Googles Zustimmungsseite war ein Haken für den Kalender abgewählt. Verbindung trennen und neu verbinden, alle Haken gesetzt lassen.

**Termin gebucht, aber nicht im Kalender.** Unter **Einstellungen** ganz unten steht „Letzte Fehler" mit der Google-Antwort im Klartext.

**Mails kommen nicht an.** Erst den Testmail-Knopf benutzen, dann ein SMTP-Plugin einrichten. Siehe Schritt 4.

**Die Testmail landet im Spam.** Das entscheidet der Spamfilter des Empfangspostfachs. Prüf bei deinem Mailanbieter, zum Beispiel Brevo, ob deine Domain mit SPF, DKIM und DMARC eingetragen ist. Nimm eine Absenderadresse auf deiner eigenen Domain. Buch dann einmal mit der Adresse von mail-tester.com und sieh dir die Bewertung der echten Bestätigungsmail an. Das Plugin hängt an jede Mail eine Textfassung. Seit 1.3.1 kommt sie auch bei Fluent SMTP mit Brevo an.

**Zeiten verschieben sich um eine Stunde.** Dann steht die Zeitzone der Website auf einem festen Versatz statt auf einer Stadt. Unter Einstellungen, Allgemein eine Stadt wählen. Der Kasten oben auf der Plugin-Seite warnt davor.

**Erinnerungen kommen nicht.** Derselbe Dienst verschickt auch die Mail nach dem Termin und beendet verfallene Anfragen. WP-Cron läuft nur, wenn die Seite Besuch bekommt. Bei wenig Traffic richtest du beim Hoster einen echten Cronjob ein, der alle 15 Minuten `wp-cron.php` aufruft (5c), oder du wählst für die Erinnerung eine Brevo-Vorlage (5e). Der Einrichtungsstand oben auf der Einstellungsseite zeigt, wann die Erinnerungsaufgabe zuletzt lief und wann sie als Nächstes dran ist; „Jetzt ausführen“ stößt sie von Hand an.

---

## Was in die Datenschutzerklärung muss

Das Plugin liefert einen fertigen Textbaustein. **Einstellungen → Datenschutz** in WordPress, dort unter „Vorgeschlagener Text" steht der Abschnitt zur Terminbuchung. Ab 1.10 enthält er auch Verlauf und selbst eingetragene Termine, dazu Anfragen und die Mail nach dem Termin, wenn du sie nutzt. Schaltest du eines davon später ein, übernimm den Text neu. Übernimm ihn und lass ihn im Zweifel von jemandem gegenlesen, der das darf. Das hier ist keine Rechtsberatung.

Wenn du Brevo benutzt: Brevo zählt Öffnungen und Klicks, auch in Buchungsmails. Es schreibt dafür die Links auf eigene Trackingdomains um. Abschalten lässt sich das nur im Enterprise-Tarif. Das gehört in deine Datenschutzerklärung, der Textbaustein des Plugins nennt es. Wer das nicht will, lässt die Buchungsmails vom Plugin über ein eigenes Postfach verschicken statt über Brevo.
