# Release-Ablauf: Texte zuerst, Version danach (ab 1.9.1, BP-80)

Gilt für jedes Release bei wordpress.org. Grund: Websites mit automatischen Updates bekommen eine neue Version sonst, bevor translate.wordpress.org das Sprachpaket gebaut hat. Neue Texte sind dann englisch, auch die Betreffzeilen der Mails (bei 1.9.0 knapp ein Tag).

Idee: Die neuen Texte gehen zuerst nach trunk im SVN. `Stable tag` bleibt auf der alten Version, Websites bekommen also kein Update. translate.wordpress.org liest trunk in „Development“ ein, Fine importiert dort die deutsche .po. Erst danach kommen Stable tag und Tag.

Sprachdateien kommen nie in die Verzeichnis-Fassung (Beanstandung des Plugin-Teams vom 08.11.2026). Der Workflow nimmt `languages/` heraus, in beiden Arten.

Tag setzen, nach main mergen, ins SVN schreiben, Übersetzungen importieren oder freigeben: nur nach Fines ausdrücklichem Ja.

Nie einen weiteren Lauf von `wporg-deploy.yml` starten, solange einer läuft oder wartet. Der Workflow lässt wegen `concurrency` nur einen Lauf zu, ein zweiter wartender verdrängt den ersten wartenden, und GitHub verwirft ihn ohne Fehlermeldung. Erst starten, wenn der vorige Lauf fertig ist: https://github.com/FinesFinest/fines-finest-booking/actions/workflows/wporg-deploy.yml

## Schritte

1. Arbeitsstand fertig machen: Version im Plugin-Kopf und in `FFBOOKING_VERSION` erhöhen, Changelog in `readme.txt` ergänzen, bei Schemaänderung `FFBOOKING_DB_VERSION` erhöhen. `Stable tag` in `readme.txt` bleibt auf der veröffentlichten Version.
2. Sprachdateien neu bauen: `wp i18n make-pot . languages/fines-finest-booking.pot --domain=fines-finest-booking --exclude=tests,docs,bin,.github,.wordpress-org,build`, dann `.po` aktualisieren und übersetzen, `.mo` und `.l10n.php` bauen (Ablauf im Projektstand unter „Lokale Entwicklung und Tests“).
3. Neue Texte zählen: `php bin/pot-diff.php` (vergleicht mit dem letzten Tag, `--liste` zeigt die Texte). Zeigt es 0 neue Texte und 0 geänderte Mehrzahl, gibt es keine Sprachlücke: weiter mit Schritt 9, die Schritte 6 bis 8 entfallen. Die Zahl gehört in die Freigabe-Frage an Fine.
4. Prüfen: `php -l` über alle Dateien, PHPUnit, Plugin Check der Verzeichnis-Fassung. Die Fassung für den Plugin Check mit `git archive` bauen wie im Workflow (Schritt „Fassung ohne GitHub-Updater bauen“), nicht als Kopie per `git ls-files`: Die nimmt `bin/`, `tests/` und die anderen `export-ignore`-Ordner mit, der Plugin Check meldet dann Dateien, die nie ins Verzeichnis gehen.
5. Commit, dann `git push origin main` und `git push backup main`.
6. Nach Fines Ja den trunk-Lauf starten, zuerst als Trockenlauf: `gh workflow run wporg-deploy.yml -f mode=trunk-only -f dry_run=true`. In der Ausgabe prüfen: Stable tag bleibt, kein `languages`, Status und Unterschiede passen. Danach derselbe Befehl mit `-f dry_run=false`. Übersicht der Läufe: https://github.com/FinesFinest/fines-finest-booking/actions/workflows/wporg-deploy.yml
7. Warten, bis Development die neuen Texte hat: Unter https://translate.wordpress.org/api/projects/wp-plugins/fines-finest-booking/dev/ (Schrägstrich am Ende) steigt bei `de` die Zahl `all_count`. Liest Development trunk gar nicht ein, hier stoppen: Der Ablauf geht so nicht, zurück zur Entscheidungsvorlage.
8. Fine importiert `languages/fines-finest-booking-de_DE.po` in Development und gibt die wartenden Texte frei: https://translate.wordpress.org/projects/wp-plugins/fines-finest-booking/dev/de/default/import-translations/ (Texte mit der Warnung „missing the initial lowercase“ per Sammelaktion freigeben). Fertig, wenn bei `de` `current_count` gleich `all_count` ist.
9. Fine gibt das Release frei. Claude setzt `Stable tag` auf die neue Version, **ändert im selben Commit eine PHP-Datei des Plugins** (siehe „Stable liest nur bei geändertem Code ein“), committet, pusht nach origin und backup, setzt den annotierten Tag (`git tag -a vX.Y.Z -m "Version X.Y.Z"`) und pusht ihn nach origin und backup. `release.yml` baut die ZIPs und zeigt den Textvergleich zum vorigen Tag, `wporg-deploy.yml` schiebt trunk, Tag und Bilder ins SVN. Danach prüfen, ob der Deploy-Lauf zum Tag wirklich gelaufen und grün ist (Übersicht der Läufe wie in Schritt 6, `gh run list --workflow wporg-deploy.yml -L 3`) und ob https://plugins.svn.wordpress.org/fines-finest-booking/tags/X.Y.Z/readme.txt mit 200 antwortet. Fehlt der Lauf oder ist er verworfen, von Hand mit `gh workflow run wporg-deploy.yml -f mode=tag -f tag=vX.Y.Z` nachholen.
10. Warten, bis Stable die Texte hat: https://translate.wordpress.org/api/projects/wp-plugins/fines-finest-booking/stable/ zeigt bei `de` die neue `all_count`. Steht `current_count` darunter, sind die Freigaben aus Development nicht mitgekommen. Dann importiert Fine die .po zusätzlich in Stable: https://translate.wordpress.org/projects/wp-plugins/fines-finest-booking/stable/de/default/import-translations/
11. Paket abwarten: https://api.wordpress.org/translations/plugins/1.0/?slug=fines-finest-booking&version=X.Y.Z nennt bei `de` die neue Version (Feld `version`) und ein frisches `updated`.
12. fines-finest.com von Hand aktualisieren (automatische Updates für Booking sind dort seit 21.12.2026 aus): https://fines-finest.com/wp-admin/plugins.php, bei Fines Finest Booking „Jetzt aktualisieren“. Danach https://fines-finest.com/wp-admin/update-core.php?force-check=1 und „Übersetzungen aktualisieren“. Danach den Seitencache von WP Super Cache leeren.
13. Prüfen auf fines-finest.com: Buchungsseite und eine Testmail zeigen die neuen Texte auf Deutsch. ZIPs gegen den Tag prüfen und nach Drive legen (`_tools/fines-finest-booking`).

## Stable liest nur bei geändertem Code ein (gefunden am 23.12.2026)

Bei 1.9.1 blieb Stable auf den alten Texten stehen. Grund: Der Code lag durch den trunk-Lauf schon in trunk. Der SVN-Commit zum Tag (r3883385) änderte deshalb nur `trunk/readme.txt` und `tags/1.9.1/readme.txt`, der Rest des Tags war eine Ordnerkopie. Das Plugin-Verzeichnis liest die Texte der neuen Version nur ein, wenn im selben Commit eine `.php`- oder `.js`-Datei geändert ist (`code_touched` in `class-svn-watcher.php` und `class-plugin-i18n-import.php`, Quelltext im GitHub-Repository WordPress/wordpress.org). Eine Ordnerkopie zählt nicht.

Abhilfe: Der Release-Commit aus Schritt 9 ändert zusätzlich eine PHP-Datei, etwa die Zeile „Veroeffentlicht am“ als Kommentar unter dem Plugin-Kopf in `fines-finest-booking.php`. Der Tag-Lauf überträgt trunk und Tag in einem Commit, dann zählt die Änderung für beide. Prüfen: Rund 15 Minuten nach dem Lauf beginnt das Einlesen, gemessen waren es in Development 30 bis 41 Minuten. Noch nicht an einem echten Release erprobt, 1.10.0 ist der erste.

## Messpunkte für den ersten Durchlauf (1.9.1)

Beim ersten echten Release mit neuen Texten jede Uhrzeit in UTC notieren. Das Ergebnis kommt als Falle in den Projektstand.

1. T0 trunk geschrieben: Zeit der SVN-Revision, `svn log -l 1 https://plugins.svn.wordpress.org/fines-finest-booking/trunk` oder die Ausgabe des Laufs.
2. T1 Development hat die Texte: `all_count` bei `de` unter `.../dev/` steigt. Messwert: T1 minus T0.
3. T2 Import und Freigabe in Development fertig: `current_count` gleich `all_count`.
4. T3 Tag geschrieben: Zeit der SVN-Revision von `tags/X.Y.Z`. Sofort prüfbar über https://plugins.svn.wordpress.org/fines-finest-booking/tags/X.Y.Z/readme.txt (Antwort 200).
5. T4 Stable hat die Texte: `all_count` bei `de` unter `.../stable/` steigt. Messwert: T4 minus T3.
6. Freigaben mitgekommen? Direkt bei T4 `current_count` und `waiting_count` unter `.../stable/` lesen. Gleich `all_count` heißt: Development überträgt Freigaben nach Stable, Schritt 10 entfällt künftig.
7. T5 Sprachpaket da: `version` und `updated` in der Sprachpaket-API. Messwert: T5 minus T4.
8. Lücke für fremde Websites: T5 minus T3. Ziel ist eine Stunde oder weniger.

Abfrage in PowerShell:

```powershell
foreach ($p in 'dev', 'stable') {
  $s = (Invoke-RestMethod "https://translate.wordpress.org/api/projects/wp-plugins/fines-finest-booking/$p/").translation_sets | Where-Object locale -eq 'de'
  "$p  all=$($s.all_count) current=$($s.current_count) waiting=$($s.waiting_count) last=$($s.last_modified)"
}
(Invoke-RestMethod "https://api.wordpress.org/translations/plugins/1.0/?slug=fines-finest-booking&version=X.Y.Z").translations | Where-Object language -eq 'de_DE' | Select-Object version, updated
```

## Was der trunk-Lauf prüft

- `Stable tag` in `readme.txt` von main ist eine Versionsnummer. `tags/<Stable tag>` gibt es im SVN schon.
- `Stable tag` ist gleich dem `Stable tag` in `trunk/readme.txt` im SVN. Sonst wäre der Lauf ein Update für alle Websites.
- Die Version im Plugin-Kopf liegt nicht unter dem Stable tag.
- Die Verzeichnis-Fassung entsteht mit demselben Schritt wie beim Tag: ohne `languages/`, Updater, `Update URI`, `Domain Path`, `tests/`, `bin/` und alles andere mit `export-ignore` in `.gitattributes`.
- Nach dem Kopieren noch einmal: Stable tag in trunk unverändert, kein `languages` in trunk.
- Ein Trockenlauf (`dry_run=true`) macht alles bis auf den SVN-Commit und braucht keine Secrets.
