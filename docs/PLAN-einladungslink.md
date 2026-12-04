# Plan: Einrichtung per Einladungslink

Stand: 04.12.2026 · Status: Plan, nicht gebaut · Basis: Version 1.8.1 (Commit 087bc20) · To-do: BP-53

## Wozu

Viele Nutzer*innen des Plugins sind Webdesigner*innen. Sie richten die Buchung für ihre Kund*innen ein. Zwei Dinge können sie nicht selbst erledigen, weil sie am Konto der Kund*in hängen:

1. den Google-Kalender verbinden (Anmeldung im Google-Konto der Kund*in),
2. den Brevo-API-Schlüssel eintragen (aus dem Brevo-Konto der Kund*in).

Heute läuft das so: Die Kund*in schickt Passwort, Schlüssel oder Client-Secret per Mail oder WhatsApp, oder beide sitzen gemeinsam im Plugin-Menü. Beides ist unsicher oder umständlich.

Ziel: Die Webdesigner*in klickt „Einladungslink erstellen“. Die Kund*in öffnet den Link auf ihrer eigenen Website, ohne WordPress-Anmeldung, verbindet Google selbst und trägt den Brevo-Schlüssel selbst ein. Die Daten landen direkt in den Einstellungen. Die Webdesigner*in sieht nur den Status.

Ehrliche Grenze, die auch in der Oberfläche steht: Wer Admin-Rechte oder Zugang zur Datenbank der Website hat, kann gespeicherte Schlüssel technisch immer auslesen. Der Link sorgt dafür, dass die Daten nicht durch Mail, Chat oder Bildschirmfreigabe wandern und nicht im Klartext in der Oberfläche stehen. Er macht sie nicht unsichtbar für die Datenbank.

## Ablauf

### Bei der Webdesigner*in (Backend, braucht `manage_options`)

Neuer Kasten „Einrichtung per Link“ in den Einstellungen, oben im Einrichtungsstand, sobald Google oder Brevo fehlt.

1. Felder: Name der Kund*in, Mailadresse der Kund*in, Häkchen „Google-Kalender verbinden“ und „Brevo-Schlüssel eintragen“, Auswahl „Google-Projekt“:
   - „Client-ID und Secret sind schon eingetragen“ (die Kund*in klickt nur noch „Mit Google verbinden“),
   - „Die Kund*in legt das Google-Projekt selbst an“ (der Link führt durch den Assistenten, siehe Frage 2).
   Gültigkeit: 24 Stunden, 3 Tage oder 7 Tage (Vorschlag: 7 Tage ab Werk, siehe offene Fragen).
   Feld „Persönliche Nachricht“ (optional) und Haken „Hinweis auf Fines Finest Booking zeigen“ (siehe Abschnitt zu Fines Ergänzung). Daneben eine Vorschau der Mail mit dem festen Grundtext.
2. Knopf „Link erstellen“. Das Plugin zeigt den Link genau einmal zum Kopieren und bietet „Per Mail schicken“ an. Danach steht nur noch „Link erstellt am …, gültig bis …, für …“ da. Wer den Link verloren hat, erstellt einen neuen, der alte wird dabei ungültig.
3. Statuszeilen, solange der Link läuft: „Noch nicht geöffnet“, „Geöffnet am …“, „Google: verbunden als …“, „Brevo: Schlüssel gespeichert, endet auf …4f2a“, „Gesperrt nach zu vielen Fehlversuchen“. Knopf „Link widerrufen“.
4. Ist alles erledigt, bekommt die Webdesigner*in eine Mail „Einrichtung abgeschlossen“ (an die eigene Adresse des Kontos, das den Link erstellt hat). Darin der Hinweis, dass noch die Brevo-Liste zu wählen ist. Die Liste wählt die Webdesigner*in im Backend, das geht mit dem gespeicherten Schlüssel, ohne ihn zu sehen.

Es gibt immer nur einen aktiven Link je Website. Das hält Speicher und Oberfläche einfach.

### Bei der Kund*in (Website-Seite ohne Anmeldung)

Adresse: `https://website-der-kundin.de/?ffbooking_setup=<Schlüssel>`. Eine eigene schlichte Seite des Plugins im Design der Buchung (wie die eigene Absage-Seite seit 1.2), nicht in wp-admin. Grund: Viele Sicherheits-Plugins sperren wp-admin für Besucher*innen ohne Anmeldung.

1. Beim ersten Aufruf setzt das Plugin ein Sitzungs-Cookie mit dem Schlüssel und leitet auf `?ffbooking_setup=1` um. Der Schlüssel verschwindet damit aus Adressleiste, Verlauf und Server-Logs der folgenden Aufrufe.
2. Begrüßung mit dem Namen der Website und der Webdesigner*in, darunter die Schritte als Karten mit Zustand (offen, erledigt, Problem).
3. Schritt „Mit Google verbinden“: Knopf, Google-Anmeldung im Konto der Kund*in, Rückkehr auf dieselbe Seite. Klappt es, steht dort „Verbunden als …“. Klappt es nicht, steht dort sofort, was los ist, mit den Erklärungen, die `FFBooking_Google_Check` schon kennt (abgewählter Haken, falsche Weiterleitungs-URI, abgelaufene Anmeldung).
4. Nur im Modus „Kund*in legt das Google-Projekt selbst an“: davor die Schritte 1 bis 7 des Assistenten mit Links in die Cloud Console, Kopierzeilen und den zwei Feldern für Client-ID und Secret samt „Bei Google prüfen“.
5. Schritt „Brevo-Schlüssel eintragen“: Anleitung mit direktem Link zur Schlüsselseite in Brevo, ein Feld, Knopf „Prüfen und speichern“. Das Plugin fragt Brevo (`GET /v3/account`, wie der heutige Brevo-Test), bevor es speichert. Lehnt Brevo ab, steht der Grund sofort da, gespeichert wird nichts.
6. Sind alle gewählten Schritte grün: „Fertig“-Seite, Link verbraucht, Mail an die Webdesigner*in.

## Sicherheit

| Regel | Umsetzung |
|---|---|
| Nur HTTPS | „Link erstellen“ geht nur, wenn `home_url()` mit https beginnt. Ausnahme: Umgebung `local` (Testseite localhost). Die Einladungsseite leitet http auf https um oder bricht ab. Das Cookie hat `Secure`. |
| Zufälliger Schlüssel | 32 Byte aus `random_bytes()`, als Hex 64 Zeichen. Nicht erratbar. |
| Nur Hash gespeichert | Gespeichert wird `hash_hmac( 'sha256', Schlüssel, ffbooking_secret )`. Vergleich mit `hash_equals()`. Ein Datenbank-Auszug verrät den Link nicht. Kein `wp_salt()` (Vorgabe aus der zweiten Prüfmail von wordpress.org). |
| Zeitlich begrenzt | Ablaufzeit im Datensatz, Prüfung bei jedem Aufruf. Der tägliche Lauf `ffbooking_cleanup` löscht abgelaufene Links. |
| Einmalig | Sind alle gewählten Schritte erledigt, wird der Link verbraucht (Datensatz bleibt nur als Status ohne Hash). Ein neuer Link macht den alten ungültig. |
| Widerrufbar | Knopf „Link widerrufen“ im Backend (Nonce, `manage_options`). |
| Sperre nach Fehlversuchen | Falscher oder abgelaufener Schlüssel: Zähler je IP (HMAC der IP wie beim Buchungs-Rate-Limit), ab 10 Fehlversuchen in einer Stunde Sperre für eine Stunde. Brevo-Schlüssel: nach 5 abgelehnten Schlüsseln wird der Link gesperrt und die Webdesigner*in bekommt eine Mail. Google-Abbrüche zählen nicht, die sind meist harmlos. |
| Schutz der Formulare | Kein WordPress-Nonce (Besucher*innen ohne Anmeldung teilen sich Nonces). Stattdessen ein HMAC-Formular-Token aus Link und Cookie, wie beim Buchungsformular. Cookie mit `HttpOnly`, `SameSite=Lax` (Lax ist nötig, weil Google per Weiterleitung zurückkommt). |
| OAuth-State | Eigener State je Link, im Link-Datensatz gespeichert, 15 Minuten gültig, `hash_equals()`. Nicht der globale Transient `ffbooking_oauth_state`, damit Backend und Einladungsseite sich nicht stören. |
| Schreibrechte der Seite | Die Einladungsseite darf genau diese Werte schreiben: Google-Token, im Projekt-Modus Client-ID und Secret, Brevo-Schlüssel. Sonst nichts. Kein Benutzerkonto, keine Rolle, keine weitere Einstellung. |
| Nichts verraten | `noindex`, `nocache_headers()`, `Referrer-Policy: no-referrer` (der Link geht nicht als Referrer an Google oder Brevo), `X-Frame-Options: DENY`. Gespeicherte Schlüssel kommen nie zurück in die Seite. |
| Fehler sichtbar | Jeder Fehler steht sofort auf der Seite, in einfachen Worten, mit dem nächsten Schritt. Kein stilles Scheitern, auch nicht beim Mailversand: Scheitert die Mail an die Webdesigner*in, steht der Status trotzdem im Backend. |

Dazu im Backend, auch ohne Einladung sinnvoll: Die Felder für Client-Secret und Brevo-Schlüssel stehen heute als Klartext im `value` der Seite (Typ password, aber im Quelltext lesbar). Neu: gespeicherte Werte werden nicht mehr ausgegeben. Das Feld zeigt „Gespeichert, endet auf …4f2a“, leer lassen heißt „bleibt“, Knopf „Ersetzen“ öffnet das Feld. Sonst wäre „niemand sieht den Schlüssel“ nach einem Rechtsklick auf „Seitenquelltext“ erledigt.

## Frage 1: Muss jede Kund*in ein eigenes Google-Projekt anlegen?

Kurz: Ein gemeinsames Projekt der Webdesigner*in für viele Websites ist keine gute Idee. Ein Projekt je Website bleibt richtig. Neu ist, dass die Kund*in es mit dem „privaten Modus“ von Google deutlich leichter anlegen kann als bisher.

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
| A: Ein Projekt der Webdesigner*in für alle Kund*innen | Nicht empfohlen. Ab mehr als 100 Kund*innen Prüfung nötig, dann höchstens 10 Domains je Projekt, jede Domain in der Search Console bestätigen, neue Prüfung je neuer Website. Ohne Prüfung Warnseite und 100 Nutzer*innen für immer. Dazu müsste dasselbe Secret in jeder Kund*innen-Datenbank liegen, ein gehackter Shop gefährdet alle. Und Fine hatte am 27.11.2026 mit derselben Abwägung für ihre eigene zentrale App schon Nein gesagt. |
| B: Ein Projekt je Kund*in im Konto der Webdesigner*in | Möglich, Fall „weniger als 100 bekannte Nutzer*innen“. Die Kund*in sieht die Warnseite „nicht überprüft“ und muss über „Erweitert“ weiter. Der private Modus geht hier nicht, weil die Kund*in nicht die Person ist, die das Projekt angelegt hat. Abhängigkeit: Löscht die Webdesigner*in das Projekt oder bleibt es sechs Monate ungenutzt, endet die Verbindung. Empfehlung im Plugin-Text: die Kund*in als zweite Inhaberin des Projekts eintragen. Für die Kund*in am bequemsten, sie klickt nur „Mit Google verbinden“. |
| C: Die Kund*in legt das Projekt selbst an, geführt durch den Link | Empfohlen. Mit dem privaten Modus gibt es weder Warnseite noch Veröffentlichen noch Sieben-Tage-Falle. Alles liegt im Konto der Kund*in, die Webdesigner*in braucht keinen Zugang. Dauert etwa 10 Minuten. |

Folge für den bestehenden Assistenten, auch ohne Einladung: Schritt 3 („External“) und Schritt 7 („App veröffentlichen“) könnten mit dem privaten Modus entfallen, die Warnseite in Schritt 8 auch. Das gilt aber nur, wenn das Google-Konto, das das Projekt anlegt, auch das Konto mit dem Kalender ist. Vor dem Bau einmal mit einem Testkonto in der Konsole durchspielen (die Seite https://support.google.com/cloud/answer/15544987 ist die einzige Quelle, gesehen habe ich den Modus noch nicht). Das ist ein eigener Punkt neben dem Einladungslink, siehe offene Fragen.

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

Fines Wunsch: Die Kund*in braucht eine Beschreibung, was sie tun soll. Das Plugin bringt einen fertigen Text mit (Mail und Erklärung auf der Einladungsseite). Die Webdesigner*in kann ihn anpassen oder ergänzen, der Grundtext bleibt immer dabei. Fest und nicht entfernbar soll sein: Fines Logo in der Mail und auf der Einladungsseite, klar erkennbar als Plugin von Fines Finest.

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

### Logo und Hinweis auf Fines Finest: Regeln von wordpress.org

Quelle: Detailed Plugin Guidelines, https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/ (Stand der Seite 11.03.2026, gelesen am 04.12.2026).

- Guideline 10 verbietet Credits und Links auf der öffentlichen Website ohne ausdrückliche Zustimmung: „Powered By“-Hinweise müssen optional sein und ab Werk aus („default to not show on users' front-facing websites“). Die Nutzer*in muss sie selbst einschalten, über eine klare Auswahl in den Einstellungen. Ein Plugin darf nicht verlangen, dass ein Credit erscheint, damit es funktioniert.
- Guideline 11 erlaubt Links zur eigenen Website und mitgelieferte Bilder im Backend des Plugins, in Maßen und auf der eigenen Einstellungsseite.
- Ob Mails des Plugins unter Guideline 10 fallen, steht dort nicht. Ob eine Seite zählt, die nur eine Person mit Link sieht, steht dort auch nicht.

Einordnung: Die Einladungsseite liegt auf der öffentlichen Adresse der Website der Kund*in. Die Mail geht im Namen dieser Website raus. Beide sehen für die Prüfenden sehr wahrscheinlich wie „Ausgabe auf der Website der Nutzer*in“ aus. Ein fest eingebautes, nicht abschaltbares Logo mit Hinweis auf Fines Finest widerspricht damit Guideline 10. Das Plugin-Team prüft bei Updates nicht jede Version, ein Hinweis von außen reicht aber für eine Schließung. Dazu kommt die GPL: Jede*r darf den Code ändern und das Logo herausnehmen. „Nicht entfernbar“ lässt sich technisch nicht durchsetzen, nur über die Einstellung des Plugins.

Was regelkonform geht:
1. Im Backend fest: Im Kasten „Einrichtung per Link“ und in der Vorschau der Mail steht Fines Logo mit „Fines Finest Booking von Fines Finest“ und Link auf fines-finest.com. Das deckt Guideline 11.
2. In Mail und Einladungsseite: Haken „Hinweis auf Fines Finest Booking zeigen“ beim Erstellen des Links, ab Werk aus. Mit Haken erscheinen unten klein Fines Logo und „Eingerichtet mit Fines Finest Booking“. Ohne Haken steht dort nur der Name der Website. Der Haken kann gern freundlich darum bitten („Du hilfst mir damit, das Plugin bekannter zu machen.“), ohne Druck.
3. Der Name des Plugins darf als Sachinformation im Grundtext stehen, ohne Logo und ohne Link, etwa „Dein Buchungskalender läuft mit dem Plugin Fines Finest Booking.“ Auch das würde ich unter den Haken legen, sicher ist nur die Variante ab Werk aus.

Das Logo liegt im Plugin als Datei (`assets/ffb-fines-finest.svg` oder als PNG in zwei Größen), kein Abruf von fines-finest.com. In der Mail wird es über die Adresse der Website eingebunden (`FFBOOKING_URL`), wie heute das Logo der Website. Bildrechte: Das Logo wandert damit unter die GPL-Verteilung des Plugins. Die Marke Fines Finest bleibt geschützt, die Datei aber darf jede*r weitergeben.

Abweichung nur für die GitHub-Fassung (fines-finest.com und alle, die über GitHub aktualisieren) ist technisch möglich, sie unterliegt den Regeln des Verzeichnisses nicht. Das wäre aber eine zweite Verhaltensweise im selben Code und widerspricht dem Umstieg auf die Verzeichnis-Fassung (BP-52). Empfehlung: nicht machen.

Offene Frage an Fine dazu: Die Regeln von wordpress.org sprechen gegen ein festes Logo in Mail und Einladungsseite. Reicht dir „fest im Backend, in Mail und Seite per Haken ab Werk aus“?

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

Mail an die Kund*in
- Betreff: „Bitte richte deinen Buchungskalender auf %s ein“
- Text: „Hallo %1$s, ich habe den Buchungskalender auf deiner Website vorbereitet. Zwei Schritte kannst nur du machen: deinen Google-Kalender verbinden und deinen Brevo-Schlüssel eintragen. Das dauert etwa fünf Minuten. Der Link gilt bis %2$s und nur für dich. Leite ihn bitte nicht weiter.“ Knopf „Einrichtung starten“. Absender ist die Website, Antwort-an die Webdesigner*in.

Einladungsseite
- Titel: „Buchungskalender einrichten“
- Google: „Melde dich mit dem Google-Konto an, in dessen Kalender die Termine landen sollen. Google fragt, ob die Website deinen Kalender lesen und Termine eintragen darf. Lass beide Haken an.“
- Hinweis zur Warnseite: „Google zeigt vielleicht „Google hat diese App nicht überprüft“. Das ist hier normal, weil die App nur für deine Website da ist. Klick auf „Erweitert“ und dann auf „Weiter zu …“.“
- Brevo: „Den Schlüssel findest du in Brevo unter Einstellungen, SMTP & API, Reiter API-Schlüssel. Klick auf „API-Schlüssel generieren“, nenn ihn zum Beispiel „Website Buchung“ und kopier ihn hier hinein. Brevo zeigt den Schlüssel nur einmal.“
- Knopf: „Prüfen und speichern“
- Erfolg: „Passt. Brevo hat den Schlüssel angenommen.“
- Fehler: „Brevo hat den Schlüssel abgelehnt. Prüf, ob du ihn ganz kopiert hast, und versuch es noch mal.“
- Fertig: „Fertig. Dein Buchungskalender ist eingerichtet. Du kannst dieses Fenster schließen.“
- Abgelaufen: „Dieser Link ist abgelaufen oder schon benutzt. Bitte %s um einen neuen.“
- Gesperrt: „Zu viele Versuche. Probier es in einer Stunde noch mal.“

Mail an die Webdesigner*in
- Betreff: „%s: Einrichtung abgeschlossen“
- Text: „%1$s hat die Einrichtung abgeschlossen. Google-Kalender: verbunden als %2$s. Brevo: Schlüssel gespeichert. Wähl jetzt noch die Brevo-Liste aus.“ Link in die Einstellungen.

Rund 60 neue Texte. Vor dem Bau gegen das Glossar von translate.wordpress.org abgleichen („E-Mail“ statt „Mail“, „Button“ statt „Knopf“ in der Verzeichnis-Übersetzung), siehe Projektstand.

### Optionen und Speicher

- Neue Option `ffbooking_invite` (autoload aus): `hash`, `created`, `created_by` (Benutzer-ID), `expires`, `name`, `email`, `steps` (google, google_project, brevo), `state` je Schritt, `opened`, `done`, `oauth_state`, `oauth_state_expires`, `brevo_fails`, `locked`, `mailed`.
- Transients für die Sperre je IP: `ffbooking_rl_invite_<hmac>` (wie die bestehenden `ffbooking_rl_*`).
- Cookie `ffbooking_setup` (nur Einladungsseite).
- Keine neue Einstellung in `ffbooking_settings`. Die Gültigkeit wird beim Erstellen gewählt.
- `uninstall.php` löscht `ffbooking_invite` mit, Liste der Optionen im Projektstand ergänzen.

### Datenbank

Keine Erhöhung von `FFBOOKING_DB_VERSION` nötig. Es gibt keine neue Tabelle und keine neue Spalte, nur eine Option. Optionen braucht dbDelta nicht. Version des Plugins: 1.9.0 (neue Funktion).

## Aufwand

| Teil | Std. |
|---|---|
| Link-Datensatz, Hash, Ablauf, Sperre, Widerruf, Cleanup | 2,5 |
| Kasten im Backend mit Status, Mail an die Kund*in | 2 |
| Einladungsseite mit Cookie, Formular-Token, Google-Schritt, OAuth-Rückkehr | 4 |
| Brevo-Schritt mit Prüfung, Mail „Einrichtung abgeschlossen“ | 1,5 |
| Persönliche Nachricht, Logo-Datei, Haken für den Hinweis auf Fines Finest | 1,5 |
| Geheime Felder im Backend maskieren | 1 |
| Assistent für beide Zusammenhänge umbauen, zweite Weiterleitungs-URI prüfen | 3 |
| PHPUnit-Tests, Sicherheitsdurchgang | 2,5 |
| Übersetzung, readme (External services, FAQ), INSTALL.md, Changelog | 1,5 |
| Durchlauf auf der Testseite mit echtem Google-Testprojekt und echtem Brevo-Testschlüssel | 2 |
| Summe | etwa 21,5 |

Teilbar: Stufe 1 ohne den Projekt-Modus (Kund*in verbindet nur, Client-ID und Secret trägt die Webdesigner*in ein, Weg B) etwa 16,5 Stunden. Stufe 2 mit dem Assistenten auf der Einladungsseite (Weg C) etwa 5 Stunden mehr. Der private Modus im Assistenten ist darin nicht enthalten: Probelauf in der Konsole plus Umbau etwa 2 Stunden extra.

## Offene Fragen an Fine

1. Bauen, und wenn ja: gleich beide Stufen oder erst Stufe 1?
2. Gültigkeit ab Werk: 7 Tage (Vorschlag, Kund*innen brauchen oft ein paar Tage) oder kürzer?
3. Weg B (Projekt je Kund*in im Konto der Webdesigner*in) im Plugin unterstützen, mit Hinweis auf Warnseite und zweite Inhaberin? Oder nur Weg C anbieten?
3a. Den privaten Modus von Google im Assistenten erst mit einem Testkonto ausprobieren und dann einbauen (spart Warnseite und Veröffentlichen)? Vorschlag: ja, vor Stufe 2.
4. Maskieren der geheimen Felder im Backend auch ohne Einladung? Vorschlag: ja, gleich mit.
5. Name in der Oberfläche: „Einrichtung per Link“ oder „Kund*in einladen“?
6. Logo und Hinweis auf Fines Finest: Die Regeln von wordpress.org (Guideline 10) sprechen gegen ein festes Logo in Mail und Einladungsseite. Reicht „fest im Backend, in Mail und Seite per Haken, ab Werk aus“?

Vor dem Bau außerdem prüfen: Brevo kann API-Aufrufe von unbekannten IP-Adressen sperren (Einstellung „Autorisierte IPs“). Dann lehnt Brevo einen richtigen Schlüssel ab. Die Fehlermeldung auf der Einladungsseite muss diesen Fall erkennen und erklären. Belegt ist das hier noch nicht, die Antwort von Brevo im Testkonto ansehen.
