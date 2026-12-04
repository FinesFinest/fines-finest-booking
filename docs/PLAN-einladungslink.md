# Plan: Einrichtung per Einladungslink

Stand: 04.12.2026 · Status: gebaut in Version 1.9.0, wartet auf Fines Freigabe (BP-54) · Basis: Version 1.8.1 (Commit 087bc20) · To-do: BP-53 erledigt

## Fines Entscheidungen vom 04.12.2026 (gelten vor allem, was weiter unten steht)

- Das ganze Kundenpaket kommt zusammen in 1.9.0: geheime Felder, Link 1 Google, Link 2 Brevo, Link 3 ganztägige Einträge.
- Das Google-Projekt liegt immer im Konto der Kund*in (Weg C). Weg B wird nicht angeboten.
- Drei getrennte Links und drei getrennte E-Mails. Link 3 geht erst, wenn Google verbunden ist.
- Je Aufgabe wählt die Webdesigner*in „Mach ich selbst“ (Backend wie heute) oder „Macht meine Kund*in“ (Link). Mischen ist erlaubt.
- Kein Logo und kein Hinweis auf Fines Finest, weder in der E-Mail noch auf der Seite.
- Gültigkeit ab Werk 7 Tage für Link 1 und 2, 14 Tage für Link 3. Beim Verschicken wählbar: 24 Stunden, 3 Tage, 7 Tage (Link 3 zusätzlich 14 Tage).
- Name des Reiters: „Einrichtung per Link“, englische Quelle „Setup by link“.
- Der echte Google-Durchlauf kommt später mit fine@fines-finest.com, Fine klickt ihn selbst.

Was beim Bau anders wurde als unten geplant:
- Statt eines Buttons „Link erstellen“ gibt es je Link „Link schicken“ (E-Mail) und „Link kopieren“ (einmal sichtbar).
- Die Seite nutzt statt eines Nonce ein HMAC-Token aus Link-Hash und Zeitpunkt (2 Stunden gültig), weil Besucher*innen ohne Anmeldung kein Nonce schützt.
- Ein gesperrter Brevo-Link behält seinen Hash, damit die Seite „gesperrt“ zeigt und nicht „abgelaufen“. Benutzen lässt er sich nicht mehr.
- Die Webdesigner*in bekommt nach dem Verschicken von Link 1 eine eigene E-Mail mit der zweiten Weiterleitungs-URI.

## Wozu

Viele Nutzer*innen des Plugins sind Webdesigner*innen. Sie richten die Buchung für ihre Kund*innen ein. Zwei Dinge können sie nicht selbst erledigen, weil sie am Konto der Kund*in hängen:

1. den Google-Kalender verbinden (Anmeldung im Google-Konto der Kund*in),
2. den Brevo-API-Schlüssel eintragen (aus dem Brevo-Konto der Kund*in).

Heute läuft das so: Die Kund*in schickt Passwort, Schlüssel oder Client-Secret per Mail oder WhatsApp, oder beide sitzen gemeinsam im Plugin-Menü. Beides ist unsicher oder umständlich.

Ziel: Die Webdesigner*in klickt „Einladungslink erstellen“. Die Kund*in öffnet den Link auf ihrer eigenen Website, ohne WordPress-Anmeldung, verbindet Google selbst und trägt den Brevo-Schlüssel selbst ein. Die Daten landen direkt in den Einstellungen. Die Webdesigner*in sieht nur den Status.

Ehrliche Grenze, die auch in der Oberfläche steht: Wer Admin-Rechte oder Zugang zur Datenbank der Website hat, kann gespeicherte Schlüssel technisch immer auslesen. Der Link sorgt dafür, dass die Daten nicht durch Mail, Chat oder Bildschirmfreigabe wandern und nicht im Klartext in der Oberfläche stehen. Er macht sie nicht unsichtbar für die Datenbank.

## Ablauf

Fines Entscheidung vom 04.12.2026: Das Google-Projekt gehört der Kund*in (Weg C, siehe Frage 1). Jede Aufgabe bekommt eine eigene Mail mit eigenem Link. So kann die Kund*in Brevo heute erledigen und Google morgen, oder Brevo an jemand anderen weitergeben, der das Konto betreut.

| Link | Wofür | Voraussetzung |
|---|---|---|
| 1 Google | Google-Projekt anlegen, Client-ID und Secret eintragen, Kalender verbinden | keine |
| 2 Brevo | Brevo-Schlüssel eintragen | keine |
| 3 Ganztägige Einträge | entscheiden, welche ganztägigen Einträge Buchungen verhindern | Google ist verbunden |

### Wahl je Aufgabe: selbst eintragen oder per Mail (Fine 04.12.2026)

Der Link ist ein zusätzlicher Weg, kein Ersatz. Wer die Einrichtung anlegt, entscheidet je Aufgabe:

| Aufgabe | Selbst im Backend | Per Mail an die Kund*in |
|---|---|---|
| Google | Assistent und Felder wie heute im Reiter Google | Link 1 |
| Brevo | Feld wie heute im Reiter Brevo | Link 2 |
| Ganztägige Einträge | Reiter wie heute | Link 3 |

So sieht das im Backend aus: Im Reiter „Einrichtung per Link“ steht je Aufgabe ein Umschalter „Mach ich selbst“ oder „Schickt die Kund*in“. „Mach ich selbst“ führt direkt zum bisherigen Reiter. Der Einrichtungsstand zeigt je Aufgabe, welcher Weg gewählt ist und ob er erledigt ist („Google: wartet auf die Kund*in, Link geöffnet am …“ oder „Google: verbunden“). Gemischt geht auch, etwa Brevo selbst eintragen, weil der Schlüssel schon vorliegt, und Google per Mail.

Kund*innen, die technikaffin sind und einen eigenen Admin-Zugang haben, nutzen einfach das Backend wie heute. Für sie braucht es keinen Link.

Ist eine Aufgabe über das Backend erledigt, während noch ein Link dafür offen ist, wird der Link ungültig und die Kund*in sieht beim Öffnen „Das ist schon erledigt, du musst nichts mehr tun.“

### Bei der Webdesigner*in (Backend, braucht `manage_options`)

Neuer Reiter „Einrichtung per Link“ in den Einstellungen. Der Einrichtungsstand verweist darauf, sobald Google oder Brevo fehlt.

1. Einmal eintragen: Name und Mailadresse der Kund*in, optional eine persönliche Nachricht (siehe Abschnitt „Was fest ist und was anpassbar“).
2. Je Link eine Zeile mit Knopf „Link schicken“ und „Link kopieren“, Gültigkeit 24 Stunden, 3 Tage oder 7 Tage (Vorschlag ab Werk: 7 Tage). Link 3 ist erst aktiv, wenn Google verbunden ist. Daneben je Zeile eine Vorschau der Mail mit dem festen Grundtext.
3. Der Link steht genau einmal zum Kopieren da. Wer ihn verloren hat, schickt einen neuen, der alte wird dabei ungültig.
4. Statuszeilen je Link: „Noch nicht geöffnet“, „Geöffnet am …“, „Erledigt am …“, „Abgelaufen“, „Gesperrt“. Bei Google zusätzlich „Verbunden als …“, bei Brevo „Schlüssel gespeichert, endet auf …4f2a“, bei Link 3 „12 Einträge entschieden“. Knopf „Link widerrufen“ je Zeile.
5. Ist ein Link erledigt, bekommt die Webdesigner*in eine Mail („Google ist verbunden“, „Brevo-Schlüssel ist gespeichert, wähl jetzt die Liste“, „Ganztägige Einträge sind entschieden“). Die Brevo-Liste wählt die Webdesigner*in im Backend, das geht mit dem gespeicherten Schlüssel, ohne ihn zu sehen.

Je Link gibt es höchstens einen aktiven Link je Website.

### Bei der Kund*in (Website-Seite ohne Anmeldung)

Adresse: `https://website-der-kundin.de/?ffbooking_setup=<Schlüssel>`. Eine eigene schlichte Seite des Plugins im Design der Buchung (wie die eigene Absage-Seite), nicht in wp-admin. Grund: Viele Sicherheits-Plugins sperren wp-admin für Besucher*innen ohne Anmeldung.

Für alle drei Links gleich: Beim ersten Aufruf setzt das Plugin ein Sitzungs-Cookie mit dem Schlüssel und leitet auf `?ffbooking_setup=1` um. Der Schlüssel verschwindet damit aus Adressleiste, Verlauf und Server-Logs. Oben steht die persönliche Nachricht der Webdesigner*in, falls es eine gibt, darunter die Schritte als Karten mit Zustand (offen, erledigt, Problem). Jeder Fehler steht sofort auf der Seite.

Link 1 Google, so läuft es für die Kund*in (etwa 10 bis 15 Minuten, am Computer, nicht am Handy):

1. In Google anmelden, mit dem Konto, in dessen Kalender die Termine landen sollen. Knopf „Projekt anlegen“ öffnet die Cloud Console, Name eintragen, „Erstellen“.
2. Knopf „Kalender-Schnittstelle einschalten“, dort „Aktivieren“.
3. Knopf „Anmeldung einrichten“: im privaten Modus („Personal“), falls er sich im Probelauf bewährt. Sonst wie heute „External“ plus Veröffentlichen (Schritt 3 und 7 des Assistenten).
4. Knopf „Zugang erstellen“: Typ Webanwendung, Weiterleitungs-URI per Kopierknopf einfügen, „Erstellen“.
5. Client-ID und Secret in die zwei Felder der Seite kopieren. Das Plugin prüft sie sofort bei Google.
6. „Mit Google verbinden“, Haken anlassen, fertig.

Das ist der Assistent aus `class-ffb-google-wizard.php` mit denselben Texten, nur auf der Einladungsseite statt im Backend (siehe Frage 2). Client-ID und Secret gehen direkt von der Kund*in in die Einstellungen, niemand muss sie weitergeben.

Link 2 Brevo: Anleitung mit direktem Link zur Schlüsselseite in Brevo, ein Feld, „Prüfen und speichern“. Das Plugin fragt Brevo (`GET /v3/account`, wie der heutige Brevo-Test), bevor es speichert. Lehnt Brevo ab, steht der Grund sofort da, gespeichert wird nichts.

Link 3 Ganztägige Einträge: siehe eigener Abschnitt weiter unten.

Wenn die Kund*in nicht allein klarkommt: Die Webdesigner*in begleitet sie per Bildschirmfreigabe, die Kund*in klickt selbst. Das Projekt liegt trotzdem in ihrem Konto. Diesen Satz sagt auch der Grundtext der Mail („Wenn du hängst, melde dich bei %s, ihr macht es zusammen am Bildschirm.“).

## Sicherheit

| Regel | Umsetzung |
|---|---|
| Nur HTTPS | „Link erstellen“ geht nur, wenn `home_url()` mit https beginnt. Ausnahme: Umgebung `local` (Testseite localhost). Die Einladungsseite leitet http auf https um oder bricht ab. Das Cookie hat `Secure`. |
| Zufälliger Schlüssel | 32 Byte aus `random_bytes()`, als Hex 64 Zeichen. Nicht erratbar. |
| Nur Hash gespeichert | Gespeichert wird `hash_hmac( 'sha256', Schlüssel, ffbooking_secret )`. Vergleich mit `hash_equals()`. Ein Datenbank-Auszug verrät den Link nicht. Kein `wp_salt()` (Vorgabe aus der zweiten Prüfmail von wordpress.org). |
| Zeitlich begrenzt | Ablaufzeit im Datensatz, Prüfung bei jedem Aufruf. Der tägliche Lauf `ffbooking_cleanup` löscht abgelaufene Links. |
| Einmalig | Ist die Aufgabe eines Links erledigt, wird er verbraucht (Datensatz bleibt nur als Status ohne Hash). Link 3 erst mit „Fertig“ oder Ablauf. Ein neuer Link derselben Art macht den alten ungültig. Jeder Link kann nur seine eigene Aufgabe. |
| Widerrufbar | Knopf „Link widerrufen“ im Backend (Nonce, `manage_options`). |
| Sperre nach Fehlversuchen | Falscher oder abgelaufener Schlüssel: Zähler je IP (HMAC der IP wie beim Buchungs-Rate-Limit), ab 10 Fehlversuchen in einer Stunde Sperre für eine Stunde. Brevo-Schlüssel: nach 5 abgelehnten Schlüsseln wird der Link gesperrt und die Webdesigner*in bekommt eine Mail. Google-Abbrüche zählen nicht, die sind meist harmlos. |
| Schutz der Formulare | Kein WordPress-Nonce (Besucher*innen ohne Anmeldung teilen sich Nonces). Stattdessen ein HMAC-Formular-Token aus Link und Cookie, wie beim Buchungsformular. Cookie mit `HttpOnly`, `SameSite=Lax` (Lax ist nötig, weil Google per Weiterleitung zurückkommt). |
| OAuth-State | Eigener State je Link, im Link-Datensatz gespeichert, 15 Minuten gültig, `hash_equals()`. Nicht der globale Transient `ffbooking_oauth_state`, damit Backend und Einladungsseite sich nicht stören. |
| Schreibrechte der Seite | Die Einladungsseite darf genau diese Werte schreiben: Google-Token, im Projekt-Modus Client-ID und Secret, Brevo-Schlüssel. Sonst nichts. Kein Benutzerkonto, keine Rolle, keine weitere Einstellung. |
| Nichts verraten | `noindex`, `nocache_headers()`, `Referrer-Policy: no-referrer` (der Link geht nicht als Referrer an Google oder Brevo), `X-Frame-Options: DENY`. Gespeicherte Schlüssel kommen nie zurück in die Seite. |
| Fehler sichtbar | Jeder Fehler steht sofort auf der Seite, in einfachen Worten, mit dem nächsten Schritt. Kein stilles Scheitern, auch nicht beim Mailversand: Scheitert die Mail an die Webdesigner*in, steht der Status trotzdem im Backend. |

### Geheime Felder im Backend (auch ohne Einladung, Fine 04.12.2026: ja)

Heute: Client-Secret und Brevo-Schlüssel stehen im `value` der Einstellungsseite (Feld vom Typ password, im Quelltext lesbar). Sichtbar ist das nur für angemeldete Personen mit Admin-Rechten (`manage_options`) auf genau dieser Website. Besucher*innen sehen es nicht, andere Websites mit dem Plugin auch nicht, jede Installation hat ihre eigene Datenbank.

Neu, in drei Schichten:
1. Maskieren (fest): Gespeicherte Werte kommen nie mehr in die Seite. Das Feld zeigt „Gespeichert, endet auf …4f2a“, leer lassen heißt „bleibt“, Knopf „Ersetzen“ öffnet ein leeres Feld. Die Prüfknöpfe arbeiten weiter mit dem gespeicherten Wert auf dem Server. So machen es übliche Plugins mit API-Schlüsseln.
2. Verschlüsselt speichern: Secret, Brevo-Schlüssel und Google-Refresh-Token liegen verschlüsselt in der Datenbank (`sodium_crypto_secretbox`, in PHP ab 7.2 eingebaut, WordPress bringt seit 5.2 einen Ersatz mit). Der Schlüssel dafür steht in `wp-config.php`, wenn dort `FFBOOKING_ENCRYPTION_KEY` gesetzt ist, sonst in `ffbooking_secret`. Hilft gegen einen gestohlenen Datenbank-Auszug oder ein Backup in falschen Händen, aber nur mit Schlüssel in `wp-config.php` wirklich. Wer volle Admin-Rechte hat, kann Code ausführen und kommt immer an alles, das kann kein Plugin verhindern.
3. Optional Konstanten in `wp-config.php`: `FFBOOKING_BREVO_API_KEY`, `FFBOOKING_GOOGLE_CLIENT_SECRET`. Sind sie gesetzt, nimmt das Plugin diese Werte, das Feld zeigt „Steht in wp-config.php“. Für Agenturen, die Schlüssel nicht in der Datenbank haben wollen.

Migration beim Update: vorhandene Klartextwerte beim ersten Laden verschlüsseln, ohne Erhöhung von `FFBOOKING_DB_VERSION` (eigene Merk-Option `ffbooking_secrets_encrypted`). Fällt die Entschlüsselung aus (Schlüssel in `wp-config.php` geändert), meldet das Plugin das wie eine gestörte Google-Verbindung, statt still zu scheitern.

## Frage 1: Muss jede Kund*in ein eigenes Google-Projekt anlegen?

Kurz: Ein gemeinsames Projekt der Webdesigner*in für viele Websites ist keine gute Idee. Sauber ist ein Projekt im eigenen Google-Konto der Kund*in, das bleibt auch bei einem Wechsel der Webdesigner*in ihres. Neu ist, dass sie es mit dem „privaten Modus“ von Google wohl deutlich leichter anlegen kann als bisher.

Recherchiert am 04.12.2026 auf den Seiten von Google. Was dort nicht steht, steht hier als „nicht belegt“.

### Was Google sagt

- Kalender-Bereiche gelten als „sensitive“. Google nennt „reading events stored in Google Calendar“ als Beispiel für einen sensiblen Bereich. Eine Liste mit der Einstufung je Bereich (`calendar.events`, `calendar.readonly`) gibt es öffentlich nicht, die Konsole zeigt sie an. Als „restricted“ führt Google die Kalender-Bereiche nirgends. Quellen: https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification, https://developers.google.com/identity/protocols/oauth2/scopes, https://developers.google.com/workspace/calendar/api/auth
- Prüfung bei sensiblen Bereichen: Datenschutzerklärung auf derselben Domain wie die Startseite, öffentliche Startseite, Demovideo (Zustimmungsseite auf Englisch), Begründung je Bereich, bis zu 10 Tage. Jede Domain in Weiterleitungs-URIs muss der Entwickler*in gehören oder für sie freigegeben sein (auch als Dienstleisterin einer Firma) und in der Search Console bestätigt werden. Höchstens 10 bestätigte Domains je Projekt, Google empfiehlt darüber hinaus getrennte Projekte. Neue Weiterleitungs-URIs nach der Prüfung heißen neu prüfen (diesen Punkt kenne ich nur aus Suchergebnissen von https://developers.google.com/identity/protocols/oauth2/production-readiness/brand-verification, die Seite selbst ist nicht gelesen). Quellen: https://developers.google.com/identity/protocols/oauth2/policies (Abschnitt „Only use domains you own“), https://support.google.com/cloud/answer/13464321, https://support.google.com/cloud/answer/7650096, https://support.google.com/cloud/answer/13804266
- Testmodus: höchstens 100 Testnutzer*innen, Zustimmung und Refresh-Token laufen nach sieben Tagen ab. Quelle: https://support.google.com/cloud/answer/15549945, dazu https://developers.google.com/identity/protocols/oauth2 („expiring in 7 days“, außerdem höchstens 100 Refresh-Token je Google-Konto und Client, Token verfällt nach sechs Monaten ohne Nutzung).
- Veröffentlicht, aber nicht geprüft: Warnseite „Google hat diese App nicht überprüft“, höchstens 100 neue Nutzer*innen über die ganze Lebenszeit des Projekts, nicht zurücksetzbar. Quellen: https://support.google.com/cloud/answer/7454865, https://support.google.com/cloud/answer/15549945
- Ausnahmen: Apps für weniger als 100 bekannte Nutzer*innen brauchen keine Prüfung. Google nennt ausdrücklich OAuth-Plugins für WordPress (Beispiel SMTP) als Fall ohne Prüfung. Quelle: https://support.google.com/cloud/answer/7454865 (Abschnitt „When to go through verification“), https://support.google.com/cloud/answer/13464323
- Privater Modus („Personal“): Die App gilt nur für das Google-Konto, das das Projekt angelegt hat. Laut Google ohne Prüfung, ohne Warnseite, ohne Nutzergrenze und ohne Sieben-Tage-Ablauf. Clients vom Typ Webanwendung sind erlaubt. Die Wahl lässt sich später nicht ändern. Einstieg: https://console.cloud.google.com/auth/overview/personal. Quelle: https://support.google.com/cloud/answer/15544987
- Weiterleitungs-URIs: nur HTTPS (localhost ausgenommen), keine IP-Adressen, keine Platzhalter, exakter Vergleich samt Schreibweise und Schrägstrich. Eine Höchstzahl je Client ist nicht dokumentiert. Belegt ist nur: höchstens zwei Client-Secrets je Client. Quellen: https://developers.google.com/identity/protocols/oauth2/web-server, https://support.google.com/cloud/answer/15549257
- Client-Secret teilen: Die Google APIs Terms (Abschnitt 4b) verlangen, Zugangsdaten vertraulich zu halten, und andere API-Clients an ihrer Nutzung zu hindern. Zugangsdaten identifizieren „your API Client“. Ein ausdrückliches Verbot, ein Secret auf mehreren Websites zu speichern, steht dort nicht. Das Secret in die Datenbanken vieler fremder Websites zu kopieren passt aber nicht zu „confidential“. Quellen: https://developers.google.com/terms, https://developers.google.com/terms/api-services-user-data-policy
- Kosten: Die Calendar API läuft im „Standard Tier“, laut Google ohne Kosten und für neue Projekte ab Werk an. Für mehr Kontingent braucht es seit 24.11.2026 ein Rechnungskonto, ab 01.04.2027 gilt das Modell für alle Projekte. Ob ein Projekt ganz ohne Rechnungskonto dauerhaft im Standard Tier bleiben kann, steht dort nicht ausdrücklich. Grenze je Projekt: 10.000 Anfragen pro Minute, die sich bei einem gemeinsamen Projekt alle Websites teilen würden. Quelle: https://developers.google.com/workspace/calendar/api/guides/quota, https://developers.google.com/workspace/guides/create-project

### Was das für die drei Wege heißt

| Weg | Ergebnis |
|---|---|
| A: Ein Projekt der Webdesigner*in für alle Kund*innen | Nein. Ab mehr als 100 Kund*innen Prüfung nötig, dann höchstens 10 Domains je Projekt, jede Domain in der Search Console bestätigen, neue Prüfung je neuer Website. Ohne Prüfung Warnseite und 100 Nutzer*innen für immer. Dazu müsste dasselbe Secret in jeder Kund*innen-Datenbank liegen, ein gehackter Shop gefährdet alle. Fine hatte am 27.11.2026 mit derselben Abwägung für ihre eigene zentrale App schon Nein gesagt. |
| B: Ein Projekt je Kund*in im Konto der Webdesigner*in | Geht technisch, ist aber nicht sauber. Wechselt die Kund*in die Webdesigner*in, hängt ihr Kalender weiter am Konto der alten. Löscht diese das Projekt oder bleibt es sechs Monate ungenutzt, endet die Verbindung. Die Kund*in sieht die Warnseite „nicht überprüft“, der private Modus geht nicht. Fines Entscheidung vom 04.12.2026: nicht anbieten. |
| C: Die Kund*in legt das Projekt in ihrem eigenen Google-Konto an, geführt durch Link 1 | Gewählt. Das Projekt gehört ihr, ein Wechsel der Webdesigner*in ändert nichts. Mit dem privaten Modus gibt es weder Warnseite noch Veröffentlichen noch Sieben-Tage-Falle. Die Webdesigner*in braucht keinen Zugang zum Google-Konto. Dauert etwa 10 bis 15 Minuten. |

Offen bei Weg C, vor dem Bau im Probelauf mit einem frischen Google-Konto klären (BP-17 hat dieselbe Frage):
- Verlangt Google beim ersten Projekt ein Rechnungskonto mit Zahlungsmittel? Fines eigenes Projekt hängt an einem, Google hat es damals verlangt. Wenn ja, muss die Kund*in eine Karte hinterlegen, auch wenn die Calendar API nichts kostet. Das gehört dann ehrlich in den Grundtext.
- Geht der private Modus auch mit einem Google-Workspace-Konto der Kund*in, oder nur mit einem privaten Gmail-Konto? Die Quelle sagt dazu nichts.

Folge für den bestehenden Assistenten, auch ohne Einladung: Schritt 3 („External“) und Schritt 7 („App veröffentlichen“) könnten mit dem privaten Modus entfallen, die Warnseite in Schritt 8 auch. Das gilt nur, wenn das Google-Konto, das das Projekt anlegt, auch das Konto mit dem Kalender ist. Quelle ist allein https://support.google.com/cloud/answer/15544987, gesehen habe ich den Modus noch nicht.

Deep-Links der Konsole laut Google: `/auth/overview`, `/auth/clients`, `/auth/branding`, `/auth/audience`, `/auth/scopes`, `/auth/overview/personal`. `/auth/clients/create`, den der Assistent heute nutzt, ist nicht dokumentiert. Er funktioniert, kann aber ohne Ankündigung wegfallen.

## Frage 2: Kann der Link das Anlegen von Client-ID und Secret führen?

Ja. `FFBooking_Google_Wizard::render()` gibt heute die acht Schritte direkt aus und baut Links mit `admin_url()` und Nonces. Umbau:

- Die Schritte bekommen einen Zusammenhang als Parameter: „Backend“ oder „Einladung“. Davon hängen ab: Adresse für „Bei Google prüfen“, Adresse für „Mit Google verbinden“, Ziel der Felder, Formular-Schutz (Nonce oder HMAC-Token).
- Die Texte der Schritte bleiben gleich, damit Übersetzung und spätere Bildanleitung (BP-17) für beide gelten. Neu sind ein, zwei Sätze für die Kund*in („Melde dich mit dem Google-Konto an, in dessen Kalender die Termine landen sollen.“).
- Schritt 4 nennt künftig zwei Weiterleitungs-URIs: die bisherige Backend-Adresse und die neue Adresse der Einladungsseite. Beide trägt man im selben Client ein. Google erlaubt mehrere Weiterleitungs-URIs je Client (Belege im Abschnitt Frage 1).
- „Bei Google prüfen“ (`FFBooking_Google_Check`) prüft beide URIs. Fehlt die neue, sagt der Kasten im Backend vor dem Erstellen des Links: „Trag diese zweite Weiterleitungs-URI bei deinem Google-Client ein, sonst kann deine Kund*in sich nicht verbinden.“

Warum eine zweite Weiterleitungs-URI nötig ist: Die heutige lautet `…/wp-admin/admin.php?page=ffbooking-settings`. Ohne Anmeldung schickt WordPress jeden Aufruf von wp-admin auf die Login-Seite, der Code von Google ginge verloren. Die neue lautet `https://website/?ffbooking_setup=google` und läuft über `template_redirect` wie die Absage-Seite.

Folge für bestehende Installationen: Wer die Einladung mit Google-Schritt nutzen will, muss die zweite URI einmal bei Google eintragen. Das Plugin prüft das vorher, statt die Kund*in in einen Fehler laufen zu lassen.

## Frage 3: Passt das zu den Regeln von wordpress.org?

Geprüft gegen die Detailed Plugin Guidelines und die drei Prüfmails vom November 2026 (Projektstand, Abschnitt wordpress.org).

- Externe Dienste: Es kommt kein neuer Dienst dazu. Google und Brevo stehen schon im Abschnitt „External services“ der readme. Ergänzt wird, dass die Einladungsseite dieselben Dienste aufruft, wenn die Kund*in dort verbindet oder einen Schlüssel prüft. Die Einladungsmail geht über `wp_mail()` der Website, nicht über einen Dienst von Fine. Kein Kontakt nach außen beim Erstellen des Links.
- Nonces und Rechte: Erstellen, Mail schicken und Widerrufen prüfen `manage_options` und `check_admin_referer()` mit eigenem Namen je Aktion (`ffbooking_invite_create`, `ffbooking_invite_revoke`), wie alle Aktionen seit 1.3.0. Die Einladungsseite ist bewusst ohne Anmeldung. Ihr Schutz ist der Link-Schlüssel plus HMAC-Token, dasselbe Muster wie Buchung und Absage, das das Team in drei Runden nicht beanstandet hat. In readme und Code-Kommentar steht, warum dort kein Nonce sitzt.
- Eingaben und Ausgaben: alles mit `sanitize_text_field()`, `sanitize_email()`, spätes Escaping mit `esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses()` beim Mail-Rahmen. Kein `phpcs:ignore` ohne Begründung.
- Kein `wp_salt()`: Hash und Token nutzen `ffbooking_secret`.
- Keine Ausgabe bei der Aktivierung, keine neuen Tabellen.
- Cookie: technisch nötig, nur auf der Einladungsseite, nur für die Dauer der Einrichtung. Ein Satz dazu kommt in den Datenschutz-Baustein des Plugins (Reiter Datenschutz, Leitfaden). Besucher*innen der Website bekommen das Cookie nie.
- Risiko: Die Prüfenden schauen bei Updates nicht jede Version an, Sicherheitsmeldungen von außen aber schon. Eine Seite ohne Anmeldung, die Einstellungen schreibt, ist genau das, was Sicherheitsforscher*innen testen. Deshalb vor dem Tag: eigener Sicherheitsdurchgang (`/security-review`) und PHPUnit-Tests für Ablauf, Hash, Sperre und die Liste erlaubter Schreibvorgänge.

## Fines Ergänzung vom 04.12.2026: Beschreibung für die Kund*in und Hinweis auf Fines Finest

Fines Wunsch: Die Kund*in braucht eine Beschreibung, was sie tun soll. Das Plugin bringt einen fertigen Text mit (Mail und Erklärung auf der Einladungsseite). Die Webdesigner*in kann ihn anpassen oder ergänzen, der Grundtext bleibt immer dabei. Den Wunsch nach einem festen Logo von Fines Finest hat Fine am 04.12.2026 fallen lassen (siehe unten).

### Was fest ist und was anpassbar

| Teil | Fest oder anpassbar |
|---|---|
| Grundtext der Mail (was zu tun ist, Dauer, Gültigkeit, „nicht weiterleiten“) | fest, kommt immer mit |
| Grundtext auf der Einladungsseite (Schritte, Anleitungen, Fehlermeldungen) | fest |
| Anrede mit Namen | anpassbar über das Feld „Name“ |
| Persönliche Nachricht oben in Mail und Seite (zum Beispiel „Wie am Telefon besprochen …“ oder eine Erklärung in einfacher Sprache) | frei, Textfeld beim Erstellen des Links, nur Text ohne HTML (`sanitize_textarea_field()`), höchstens 1.000 Zeichen |
| Betreff | fest, mit dem Namen der Website |
| Absender | die Website (`from_email`), Antwort-an die Webdesigner*in |

Die persönliche Nachricht steht im Link-Datensatz und erscheint auf der Seite als reiner Text. Sie kann keine Links verstecken, weil sie nicht als HTML ausgegeben wird. Das schützt die Kund*in auch dann, wenn jemand Fremdes an den Backend-Zugang kommt.

### Logo und Hinweis auf Fines Finest: entfällt

Guideline 10 von wordpress.org erlaubt Hinweise auf den Entwickler in Mails und auf der Website nur, wenn die Nutzer*in sie selbst einschaltet, ab Werk aus („must be optional and default to not show on users' front-facing websites“, https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/, Stand der Seite 11.03.2026). Ein festes Logo ginge also nicht. Fines Entscheidung vom 04.12.2026: Einen Haken setzt niemand freiwillig, deshalb entfällt der Hinweis ganz. Mail und Einladungsseite tragen nur den Namen und das Logo der Website der Kund*in (`ffbooking_logo_url()`, wie heute in den Buchungsmails).

## Ganztägige Einträge per Link (Link 3)

Anlass: Seit 1.8.0 entscheidet der Reiter „Ganztägige Einträge“, ob ein Geburtstag oder Urlaub im Kalender Buchungen verhindert. Richtet die Webdesigner*in die Buchung ein, kennt sie die Einträge der Kund*in nicht und soll sie oft auch nicht sehen. Entscheiden kann nur die Kund*in.

So läuft es:
- Link 3 lässt sich erst schicken, wenn Google verbunden ist. Gern direkt nach Link 1, die Fertig-Seite von Link 1 bietet ihn auch selbst an („Willst du gleich festlegen, welche ganztägigen Einträge Buchungen verhindern?“), dann braucht es keine zweite Mail.
- Die Seite zeigt dasselbe wie der Reiter im Backend: die zwei Haken der Grundeinstellung und die Liste mit „Buchung verhindern?“ ja oder nein, Suche und Seiten. Technisch derselbe Code (`FFBooking_Allday`, `render_allday_panel()`), aufgerufen mit dem Zusammenhang „Einladung“ statt „Backend“.
- Gespeichert wird wie im Backend: die zwei Haken in `ffbooking_settings` und die Abweichungen in `ffbooking_allday_choices`, nur Kennungen, keine Titel.
- Gültigkeit ab Werk 14 Tage statt 7, weil neue Einträge dazukommen. Der Link wird nicht nach dem ersten Speichern verbraucht, sondern erst, wenn die Kund*in „Fertig“ klickt oder die Zeit abläuft. Die Webdesigner*in kann ihn jederzeit neu schicken, etwa vor der Urlaubszeit.

Datenschutz: Die Seite zeigt Titel und Daten aus dem Kalender der Kund*in. Darum gilt für Link 3 dasselbe wie für die anderen (Hash, Cookie, Ablauf, Sperre), und die Liste kommt nie in die Mail. Die Webdesigner*in sieht im Backend die Liste weiter wie heute, weil sie Admin ist. Wer das nicht will, bräuchte eine eigene Rolle für die Kund*in, das ist nicht Teil dieses Plans.

Grenze, die die Seite erklärt (wie BP-50 bei Fine): Kalender, die nur mit „Nur Verfügbarkeit anzeigen“ freigegeben sind, liefern keine Einträge. Dort verhindert jeder ganztägige Eintrag weiter Buchungen. Die Seite sagt, welcher Kalender das ist und was die Kund*in in Google umstellen müsste.

## Frage 4: Texte, Optionen, Datenbank

### Texte (Deutsch, Du-Form)

Quelltexte bleiben Englisch, die deutsche Fassung kommt über die .po, wie bisher. Entwürfe:

Backend
- Überschrift: „Einrichtung per Link“
- Erklärung: „Schick deiner Kund*in einen Link. Sie verbindet dort selbst ihren Google-Kalender und trägt ihren Brevo-Schlüssel ein. Du bekommst keine Zugangsdaten zu sehen, nur den Stand.“
- Grenze: „Wer Admin-Zugang zu dieser Website hat, kann gespeicherte Schlüssel technisch trotzdem auslesen. Der Link verhindert, dass sie per Mail oder Chat verschickt werden.“
- Knopf: „Link erstellen“
- Nach dem Erstellen: „Kopier den Link jetzt. Er steht hier nur dieses eine Mal.“
- Ohne https: „Einladungslinks gehen nur, wenn deine Website über https erreichbar ist.“
- Fehlende Weiterleitungs-URI: „Trag zuerst diese zweite Weiterleitungs-URI bei deinem Google-Client ein. Sonst kann sich deine Kund*in nicht verbinden.“
- Status: „Noch nicht geöffnet“, „Geöffnet am %s“, „Erledigt am %s“, „Abgelaufen“, „Gesperrt nach zu vielen Fehlversuchen“
- Knopf: „Link widerrufen“, Rückfrage: „Der Link funktioniert danach nicht mehr. Bereits gespeicherte Daten bleiben.“

Mails an die Kund*in (Absender ist die Website, Antwort-an die Webdesigner*in, oben das Logo der Website, falls eingestellt)
- Link 1, Betreff: „Verbinde deinen Google-Kalender mit %s“. Text: „Hallo %1$s, ich habe den Buchungskalender auf deiner Website vorbereitet. Damit Buchungen in deinem Google-Kalender landen, legst du in deinem Google-Konto einmal einen Zugang an. Die Seite hinter dem Link führt dich Schritt für Schritt durch. Das dauert etwa 15 Minuten, am besten am Computer. Der Zugang gehört dir, nicht mir. Wenn du hängst, melde dich, dann machen wir es zusammen am Bildschirm. Der Link gilt bis %2$s und nur für dich. Leite ihn bitte nicht weiter.“ Knopf „Google verbinden“.
- Link 2, Betreff: „Trag deinen Brevo-Schlüssel für %s ein“. Text: „Hallo %1$s, damit Buchungen als Kontakte in deinem Brevo-Konto landen, braucht die Website einen Schlüssel aus Brevo. Die Seite hinter dem Link zeigt dir, wo du ihn findest. Das dauert etwa fünf Minuten. Den Schlüssel bekommt niemand zu sehen, auch ich nicht. Der Link gilt bis %2$s und nur für dich.“ Knopf „Brevo-Schlüssel eintragen“.
- Link 3, Betreff: „Welche ganztägigen Einträge sollen Buchungen verhindern?“. Text: „Hallo %1$s, in deinem Kalender stehen ganztägige Einträge, zum Beispiel Geburtstage oder Urlaub. Du entscheidest, an welchen Tagen trotzdem gebucht werden darf. Der Link gilt bis %2$s.“ Knopf „Einträge ansehen“.

Einladungsseite
- Titel: „Buchungskalender einrichten“
- Google: „Melde dich mit dem Google-Konto an, in dessen Kalender die Termine landen sollen. Google fragt, ob die Website deinen Kalender lesen und Termine eintragen darf. Lass beide Haken an.“
- Hinweis zur Warnseite (nur, falls der private Modus nicht geht): „Google zeigt vielleicht „Google hat diese App nicht überprüft“. Das ist hier normal, weil die App nur für deine Website da ist. Klick auf „Erweitert“ und dann auf „Weiter zu …“.“
- Brevo: „Den Schlüssel findest du in Brevo unter Einstellungen, SMTP & API, Reiter API-Schlüssel. Klick auf „API-Schlüssel generieren“, nenn ihn zum Beispiel „Website Buchung“ und kopier ihn hier hinein. Brevo zeigt den Schlüssel nur einmal.“
- Knopf: „Prüfen und speichern“
- Erfolg: „Passt. Brevo hat den Schlüssel angenommen.“
- Fehler: „Brevo hat den Schlüssel abgelehnt. Prüf, ob du ihn ganz kopiert hast, und versuch es noch mal.“
- Fertig: „Fertig. Dein Buchungskalender ist eingerichtet. Du kannst dieses Fenster schließen.“
- Abgelaufen: „Dieser Link ist abgelaufen oder schon benutzt. Bitte %s um einen neuen.“
- Gesperrt: „Zu viele Versuche. Probier es in einer Stunde noch mal.“

Mails an die Webdesigner*in, je erledigtem Link eine
- „%s: Google-Kalender ist verbunden“, Text „%1$s hat Google verbunden, Konto %2$s.“
- „%s: Brevo-Schlüssel ist gespeichert“, Text „%s hat den Brevo-Schlüssel eingetragen. Wähl jetzt noch die Liste aus.“ Link in die Einstellungen.
- „%s: Ganztägige Einträge sind entschieden“.

Rund 90 neue Texte. Vor dem Bau gegen das Glossar von translate.wordpress.org abgleichen („E-Mail“ statt „Mail“, „Button“ statt „Knopf“ in der Verzeichnis-Übersetzung), siehe Projektstand.

### Optionen und Speicher

- Neue Option `ffbooking_invites` (autoload aus), ein Eintrag je Art `google`, `brevo`, `allday` mit: `hash`, `created`, `created_by` (Benutzer-ID), `expires`, `state`, `opened`, `done`, `fails`, `locked`, `mailed`, bei Google zusätzlich `oauth_state` und `oauth_state_expires`. Dazu einmal `name`, `email`, `message` der Kund*in.
- `ffbooking_secrets_encrypted` (Merker der Verschlüsselung, siehe „Geheime Felder“).
- Transients für die Sperre je IP: `ffbooking_rl_invite_<hmac>` (wie die bestehenden `ffbooking_rl_*`).
- Cookie `ffbooking_setup` (nur Einladungsseite).
- Keine neue Einstellung in `ffbooking_settings`. Die Gültigkeit wird beim Erstellen gewählt.
- `uninstall.php` löscht `ffbooking_invites` und `ffbooking_secrets_encrypted` mit, Liste der Optionen im Projektstand ergänzen.

### Datenbank

Keine Erhöhung von `FFBOOKING_DB_VERSION` nötig. Es gibt keine neue Tabelle und keine neue Spalte, nur Optionen. Optionen braucht dbDelta nicht. Version des Plugins: 1.9.0 (neue Funktion).

## Aufwand

| Teil | Std. |
|---|---|
| Link-Datensätze je Art, Hash, Ablauf, Sperre, Widerruf, Cleanup | 3 |
| Reiter im Backend mit drei Zeilen, Umschalter selbst oder per Mail, Status, drei Mails an die Kund*in, persönliche Nachricht | 3,5 |
| Einladungsseite mit Cookie, Formular-Token, OAuth-Rückkehr | 3,5 |
| Link 1: Assistent für Backend und Einladung umbauen, zweite Weiterleitungs-URI prüfen | 3 |
| Probelauf privater Modus und Rechnungskonto mit frischem Google-Konto, Assistent anpassen | 2 |
| Link 2: Brevo-Schritt mit Prüfung | 1 |
| Link 3: Ganztägige Einträge auf der Einladungsseite, Grenze „Nur Verfügbarkeit“ | 3 |
| Mails an die Webdesigner*in je erledigtem Link | 1 |
| Geheime Felder: maskieren, verschlüsseln, Konstanten, Migration | 3 |
| PHPUnit-Tests, Sicherheitsdurchgang | 3 |
| Übersetzung, readme (External services, FAQ), INSTALL.md, Changelog | 2 |
| Durchlauf auf der Testseite mit echtem Google-Testprojekt und echtem Brevo-Testschlüssel | 2,5 |
| Summe | etwa 31,5 |

Vorschlag zur Reihenfolge, jede Stufe ist eine eigene Version:
1. 1.9.0: geheime Felder maskieren und verschlüsseln (etwa 4 Std. mit Tests). Klein, unabhängig, sofort nützlich.
2. 1.10.0: Link 1 und Link 2 (etwa 21 Std.). Vorher der Probelauf mit einem frischen Google-Konto.
3. 1.11.0: Link 3 (etwa 6 Std.).

## Offene Fragen an Fine

Entschieden am 04.12.2026: Das Google-Projekt gehört der Kund*in (Weg C, Weg B wird nicht angeboten). Eine Mail je Aufgabe. Kein Logo und kein Hinweis auf Fines Finest in Mail und Einladungsseite. Ganztägige Einträge kann die Kund*in per Link selbst entscheiden. Geheime Felder werden gesichert.

1. Reihenfolge wie oben in drei Versionen, und darf gebaut werden?
2. Gültigkeit ab Werk: 7 Tage für Link 1 und 2, 14 Tage für Link 3?
3. Name in der Oberfläche: „Einrichtung per Link“ oder „Kund*in einladen“?
4. Probelauf mit einem frischen Google-Konto (privater Modus, Rechnungskonto): Gibt es ein Konto, das noch nie in der Cloud Console war? fine@fines-finest.com hat laut Projektstand noch kein Projekt (BP-17), passt also.

Vor dem Bau außerdem prüfen: Brevo kann API-Aufrufe von unbekannten IP-Adressen sperren (Einstellung „Autorisierte IPs“). Dann lehnt Brevo einen richtigen Schlüssel ab. Die Fehlermeldung auf der Einladungsseite muss diesen Fall erkennen und erklären. Belegt ist das hier noch nicht, die Antwort von Brevo im Testkonto ansehen.
