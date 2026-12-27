# Bedienungsanleitung Hausverwaltung

Diese Anleitung beschreibt die Bedienung der Hausverwaltungs-Software. Sie richtet sich an Nutzer, die Immobilien, Mietverhältnisse, Kosten und Betriebskostenabrechnungen verwalten.

## Erster Start

Administrator ist das Konto mit der E-Mail-Adresse aus der Einstellung `ADMIN_EMAIL`. Es wird mit dem Befehl `php artisan hv:admin` angelegt, im Docker-Betrieb mit `docker compose exec -u www-data app php artisan hv:admin`. Der Befehl zeigt einmalig ein zufälliges Startpasswort. Nach dem ersten Login wirst du auf die Profilseite geleitet und vergibst dort ein eigenes Passwort. Hast du es vergessen, erzeugt `php artisan hv:admin --reset-password` ein neues Startpasswort und meldet alle bisherigen Sitzungen und API-Tokens des Kontos ab.

Die Adresse des Administrators ist reserviert: Über **Registrieren**, das Profil oder die Benutzerverwaltung kann sie kein anderes Konto bekommen.

In einer Entwicklungsumgebung legt `php artisan db:seed` das Konto für `ADMIN_EMAIL` genauso an und zeigt das Startpasswort an. Gibt es den Administrator schon, bricht `db:seed` ab, ohne etwas zu ändern; Testdaten ziehst du dann mit `php artisan db:seed --class=TestDataSeeder` nach. Ein leeres Passwort nimmt die Anmeldung nie an.

Hat ein anderes Konto sein Passwort vergessen und ist kein Mailversand eingerichtet, setzt `php artisan hv:password <E-Mail-Adresse>` ein neues Startpasswort; auch hier enden alle bisherigen Sitzungen und API-Tokens des Kontos.

Alternativ kannst du dich über **Registrieren** einen eigenen Account anlegen. Dafür werden ein Name, eine gültige E-Mail-Adresse und ein Passwort benötigt. Beim Anlegen wird automatisch eine eigene Benutzergruppe („Gruppe von [Name]“) erzeugt, in der du als Administrator eingetragen bist.

Ist die Einstellung `HV_REGISTRATION_ENABLED=false` gesetzt, fehlt **Registrieren** auf der Startseite, und `/register` ist nicht erreichbar. Neue Konten legt dann nur der Administrator unter **Benutzer** an (oder per API mit `POST /api/users`). Das empfiehlt sich, wenn die Anwendung öffentlich erreichbar ist.

Die Bilder in dieser Anleitung zeigen frei erfundene Beispieldaten.

![Übersicht nach dem Anmelden](screenshots/dashboard.png)

## API-Zugang

Unter **Profil → API-Zugang** legst du Tokens für Scripts an, z. B. für den Import (siehe `scripts/api-client`). Lege für jedes Script oder Gerät einen eigenen Token an; der Name beschreibt ihn und lässt sich später ändern. Jeder Token hat eigene Berechtigungen:

- **Lesen:** Daten abrufen.
- **Schreiben:** Daten anlegen, ändern, löschen oder importieren.
- **Export:** das Backup herunterladen.

Ein neuer Token hat keine Berechtigung – hake sie in der Liste an und speichere. Ein Import-Script braucht Lesen und Schreiben. Fehlt eine Berechtigung, antwortet die API mit einer Meldung, welche. Tokens, die du nicht mehr brauchst, widerrufst du dort ebenfalls. Die Softwareversion liefert `GET /api/version`.

## Benutzer und Gruppen

- Unter **Benutzer** siehst du alle Nutzer, mit denen du gemeinsam in einer Gruppe bist.
- Unter **Gruppen** kannst du neue Benutzergruppen anlegen und – als Besitzer – wieder löschen, sobald außer dir niemand mehr Mitglied ist. Deine persönliche Gruppe („Gruppe von …“) lässt sich nicht löschen. Der Administrator kann jede andere Gruppe löschen. Mit einer Gruppe werden auch ihre Verwaltungsgruppen und Stammdaten gelöscht; die Gruppenseite zeigt, warum eine Gruppe gerade nicht gelöscht werden kann.
- Innerhalb einer Gruppe kannst du als Administrator weitere Mitglieder hinzufügen, entfernen und ihre Rolle festlegen: **Admin** verwaltet die Gruppe, **Benutzer** arbeitet mit ihren Daten, **Nur Lesen** (Viewer) sieht alles, kann aber nichts ändern. Die Rolle wählst du schon beim Hinzufügen oder später mit „Rolle ändern“. Der Besitzer der Gruppe kann nicht auf „Nur Lesen“ gesetzt werden.
- **Nur Lesen:** Ein Viewer sieht alle Verwaltungsgruppen, Mietverträge, Rechnungen und Berichte der Gruppe, öffnet Belege, erstellt die Betriebskostenabrechnung (Vorschau, PDF, ZIP) und exportiert sein Backup. Bearbeiten-, Löschen-, Neu- und Buchen-Aktionen fehlen für ihn; die Seiten zeigen den Hinweis „Nur Lesezugriff“. Auch über die API kann er nichts ändern – selbst nicht mit einem API-Token, der die Berechtigung „Schreiben“ hat. Als Ziel (z. B. beim Anlegen eines Mieters oder beim Kopieren eines Rechnungsstellers) wird ihm die Gruppe nicht angeboten. Spielt er ein Backup ein, werden Gruppen, in denen er laut Backup nur Viewer war, übersprungen. In der `seeddata.yaml` stehen Viewer unter `Viewer:` an der Group, neben `Admins:` und `Users:`; ein Account darf nicht zugleich Viewer und Admin, User oder Ersteller der Gruppe sein.
- **Gruppe aufräumen:** Als Administrator der Gruppe findest du auf der Gruppenseite den Link **Administration**. Unter **Leere Kundenaccounts** stehen die Kundenaccounts der Rechnungssteller dieser Gruppe, die in keiner Rechnung verwendet werden – etwa nach einem Import oder wenn ein Vertrag nie zustande kam. Du kannst sie einzeln oder mit **Alle löschen** auf einmal entfernen. Ein Account, den inzwischen eine Rechnung verwendet, wird dabei nie gelöscht.
- Ein Benutzer kann sich selbst nicht löschen und auch keine anderen Benutzer löschen.

### Gemeinsame Gruppen und ihre Daten

Vermietest du ein Haus gemeinsam mit anderen, legst du dafür eine eigene Gruppe an und ordnest ihr die Verwaltungsgruppe zu. Damit die Mitglieder nur sehen, was zu diesem Haus gehört, gilt:

- **Mieter, Rechnungssteller und eigene Kategorien gehören zur Gruppe ihrer Verwaltungsgruppe.** Lege sie gleich in der gemeinsamen Gruppe an. Mieter oder Rechnungssteller aus deiner persönlichen Gruppe lassen sich dort nicht verwenden – die Anwendung meldet das am betroffenen Feld.
- **Rechnungssteller kopieren:** Brauchst du denselben Rechnungssteller in zwei Gruppen, kopiere ihn auf seiner Detailseite mit „In andere Gruppe kopieren“ – samt Kundenaccounts.
- **Mieter kopieren oder verschieben:** Auf der Detailseite eines Mieters legst du mit „In andere Gruppe kopieren“ eine Kopie in einer anderen Gruppe an; mit „Dokumente mitkopieren“ bekommt sie eigene Kopien seiner Dokumente. Gibt es dort schon einen Mieter mit gleichem Namen und gleicher Anschrift, wird dieser verwendet (fehlende Dokumente werden ergänzt). „In andere Gruppe verschieben“ nimmt den Mieter samt Dokumenten ganz in die andere Gruppe mit – aber nur, solange er keinem Mietvertrag zugeordnet ist. Danach ist auch im Bearbeiten-Formular die Gruppe gesperrt.
- **Gruppe wechseln:** Ordnest du eine Verwaltungsgruppe einer anderen Gruppe zu, ziehen ihre Mieter, Rechnungssteller und Kategorien mit um. Was auch eine andere Verwaltungsgruppe verwendet, wird kopiert. Die Standardvorlage der Abrechnung wird in die neue Gruppe kopiert. Nach dem Speichern zeigt die Seite, was verschoben und was kopiert wurde.
- **Kategorienamen** sind je Gruppe eindeutig; „Lohnkosten“ darf es also in deiner persönlichen und in der gemeinsamen Gruppe geben.

## Verwaltungsstruktur

Die Verwaltung ist dreistufig aufgebaut:

1. **Verwaltungsgruppe** – die oberste Ebene, z. B. für eine Liegenschaft mit mehreren Gebäuden oder eine gemeinsam gepflegte Grünfläche. Beim Anlegen wird automatisch das erste **Abrechnungsintervall** erzeugt. Auf der Seite der Verwaltungsgruppe sind die Abrechnungsintervalle zugeklappt; ein Klick auf „Abrechnungsintervalle“ zeigt sie mit ihren Buchungen und Statistiken.
2. **Verwaltungseinheit** – ein postalisch adressierbares Gebäude innerhalb einer Verwaltungsgruppe (Straße, PLZ, Ort).
3. **Mieteinheit** – eine einzelne vermietbare Einheit (Wohnung, Garage, Stellplatz) innerhalb einer Verwaltungseinheit, mit Größe und Angabe, ob sie für die Betriebskostenabrechnung relevant ist.

Über dem Seitentitel zeigt ein Pfad, wo du dich in dieser Struktur befindest, z. B. „Verwaltungsgruppen › Musterstraße 1 › Musterstraße 1 › Wohnung (EG links) › Mietvertrag“. Jedes Glied führt zur Seite darüber. Rechnungen, Forderungen, Konten und Wartungsverträge stehen dort unter dem Objekt, zu dem sie gehören.

Du siehst dabei immer nur die Verwaltungsgruppen, -einheiten und Mieteinheiten, die einer deiner Benutzergruppen zugeordnet sind.

![Detailbild einer Verwaltungsgruppe](screenshots/verwaltungsgruppe.png)

Im Detailbild einer Verwaltungseinheit findest du unterhalb der Mieteinheiten-Tabelle eine ein- und ausklappbare **Belegungsmatrix** (standardmäßig eingeklappt, klappt sich beim Wechsel des Jahres automatisch auf), die pro Mieteinheit und Monat anzeigt, ob und von wem (per Tooltip) sie im gewählten Jahr belegt war.

Die **Mieteinnahmen**-Tabelle lässt sich zwischen drei Gruppierungen umschalten: nach Mieter und Mieteinheit (Standard), nur nach Mieter (mit zusammengefassten Beträgen über alle Mieteinheiten), oder nach Mieter mit getrennter Ausweisung von Kaltmiete und Nebenkosten.

## Mieter und Mietverträge

- Unter **Mieter** verwaltest du Namen, Anschrift sowie optional Firma, E-Mail, Handynummer und IBAN/BIC der Mietparteien. Die Liste ist nach der Gruppe gegliedert, in der die Mieter angelegt sind; jede Gruppe zeigt ihre Anzahl.
- Beim **Neuen Mietvertrag** stehen nur Mieter zur Wahl, die der gewählten Mieteinheit zugewiesen werden können (die Gruppe ihrer Verwaltungsgruppe). Wählst du die Mieteinheit erst im Dialog, passt sich die Liste an, sobald sie gewählt ist; ein unpassender, schon markierter Mieter wird dabei abgewählt. Zum Referenzieren werden abgelaufene Mietverträge nicht mehr angeboten.
- Auf der Detailseite eines Mieters hinterlegst du unter **Dokumente** beliebig viele Dateien (z. B. Selbstauskunft oder Ausweiskopie; PDF, Word oder Bild bis 32 MB). Nur Mitglieder der Gruppe des Mieters können sie öffnen; wird der Mieter gelöscht, verschwinden auch seine Dokumente.
- Ein **Mietvertrag** verbindet eine Mieteinheit mit einem oder mehreren Mietern. Er hat ein Startdatum, optional ein Enddatum, sowie eine Mietanpassungsart (Fix, Staffel oder Index). Zusätzlich können Kaution, Mindestlaufzeit, Kündigungsfrist und freie Notizen hinterlegt werden.
- Beim Anlegen eines Mietvertrags über den Dialog **Mietvertrag erstellen** sind die Felder umso stärker vorbelegt und schreibgeschützt, je konkreter der Ausgangspunkt ist (z. B. direkt aus einer Mieteinheit heraus).
- Mit dem Anlegen eines Mietvertrags wird automatisch das erste **Mietintervall** erzeugt. Ein Mietintervall enthält die aktuell gültige Kaltmiete, die Betriebskostenvorauszahlung, die Personenzahl sowie optional eine Notiz.
- Weitere Mietintervalle (z. B. bei Staffel- oder Indexmieten oder bei einer Änderung der Personenzahl) legst du manuell an; das vorherige Intervall wird dabei automatisch zum Vortag des neuen Startdatums geschlossen.
- **Forderungen und Sondervorauszahlungen:** Auf der Seite eines Mietvertrags erfasst du unter „Forderungen“ die Nachzahlung (positiver Betrag) oder Rückzahlung (negativer Betrag) aus einer Betriebskostenabrechnung. Zahlt ein Mieter zusätzlich zu den monatlichen Vorauszahlungen einen Betrag für ein Abrechnungsintervall voraus, erfasst du ihn unter „Sondervorauszahlungen“ – mit Abrechnungsintervall, Datum, positivem Betrag und optional Buchungsdatum, Konto, Notiz und Beleg. „Offen – Buchen“ bucht einen offenen Eintrag. In der `seeddata.yaml` steht eine Sondervorauszahlung als `Sondervorauszahlung-*` neben `Forderung-*` am Mietvertrag.
- In der Übersicht **Mietverträge** werden abgelaufene Verträge ausgegraut dargestellt. Ein Klick auf die Mieteinheit zeigt die zugehörigen Mietintervalle; ein Klick auf ein Intervall öffnet dessen Bearbeitung.

![Übersicht der Mietverträge](screenshots/mietvertraege.png)

![Detailbild eines Mietvertrags mit Mietintervallen und Forderungen](screenshots/mietvertrag.png)

## Rechnungen, Rechnungssteller und Kosten

- **Rechnungssteller** (z. B. Versorger, Handwerker) werden mit Name, Adresse, optional Anrede, Firma, E-Mail, Telefon, Mobilfunk, IBAN, BIC und Kommentar angelegt. Ein Rechnungssteller kann mehrere **Kundenaccounts** haben (z. B. getrennte Accounts für Strom, Wasser oder Fernwärme bei einem Versorger), jeweils mit Kundennummer, optionaler Beschreibung und Lastschrift-Kennzeichen.
- **Beträge eingeben:** Alle Betragsfelder zeigen Beträge im deutschen Format mit zwei Nachkommastellen und „€“, z. B. „1.234,56 €“. Du kannst mit oder ohne Tausenderpunkt und „€“ tippen; beim Verlassen des Feldes wird der Betrag einheitlich formatiert. Ohne Komma gilt ein Punkt vor genau drei Ziffern als Tausendertrennzeichen („1.500“ = 1500 €), sonst als Dezimalzeichen („3.40“ = 3,40 €).
- Beim Anlegen einer **Rechnung** gibst du Rechnungsbetrag, Rechnungsnummer, Rechnungs- und Buchungsdatum, den Rechnungssteller sowie optional dessen Kundenaccount an. Optional sind Beschreibung, Datei-Upload und ein abweichender wirksamer Betrag (z. B. bei Skonto).
- **Rechnungen finden:** Die Rechnungsübersicht zeigt zunächst nur offene Rechnungen; erledigte (komplett bezahlt oder über die Betriebskostenabrechnung verrechnet) blendest du über „Erledigte Rechnungen einblenden“ ein. Sobald du in „Rechnungen finden“ ein Kriterium ausfüllst, durchsucht die Suche immer auch die erledigten Rechnungen. Ein Klick auf einen Spaltenkopf sortiert die Übersicht nach dieser Spalte, ein zweiter Klick kehrt die Richtung um (▲ aufsteigend, ▼ absteigend); die Sortierung gilt über alle Seiten und bleibt beim Suchen erhalten.
- **Über die Betriebskostenabrechnung verrechnet:** Eine Rechnung an einem Mietvertrag bezahlst du meist nicht direkt, sondern verrechnest sie mit der Betriebskostenabrechnung. Dafür gibt es bei solchen Rechnungen den Schalter „Wird über die Betriebskostenabrechnung verrechnet“; er ist vorbelegt. Die Rechnung gilt dann nie als offen: Die Rechnungsübersicht blendet sie wie eine erledigte aus und zeigt sie mit „(verrechnet)“. Buchen kannst du sie trotzdem. Schalte ihn ab, wenn du die Rechnung selbst bezahlst (z. B. eine Handwerkerrechnung, die du anschließend über die Abrechnung weitergibst). Bei Rechnungen an einer Verwaltungsgruppe, Verwaltungseinheit oder Mieteinheit gibt es den Schalter nicht. In der `seeddata.yaml` heißt er `BKA: true | false`.
- Rechnungen können auch für wiederkehrende Abbuchungen stehen: einmalig (Standard), wöchentlich, 2-wöchentlich, monatlich, quartalsweise, jährlich oder mit händisch erfassten Einzelterminen samt Beträgen.
- **Serien:** Bekommst du für eine wiederkehrende Ausgabe jedes Mal eine eigene Rechnung (z. B. ein Jahresabo oder eine Kartengebühr), legst du unter „Serien“ eine Serie an: Rechnungssteller, Zuordnung, Periodizität (monatlich, quartalsweise, jährlich), Beginn, optional Ende und die Aufteilung auf Kategorien (die Beträge sind der Startwert). Jede echte Rechnung erfasst du wie gewohnt als einmalige Rechnung und wählst „Gehört zu Serie“. Sie erfüllt den Termin der Serie in ihrem Abrechnungsintervall; für die übrigen Termine zeigt die Ausgabenübersicht eine Prognose – nach dem letzten Rechnungsbetrag oder einer Ausgleichsfunktion, je nach Prognosemodus der Verwaltungsgruppe. Eine Serie ist keine Rechnung: Sie hat keinen Beleg, wird nie gebucht und erscheint nicht bei den offenen Zahlungen. In der `seeddata.yaml` stehen Serien im eigenen Block `Serien`, eine Rechnung verweist mit `Serie: Serie-N` darauf.
- Innerhalb einer Rechnung ordnest du die Kosten zu: zuerst wählst du die Verwaltungsgruppe, -einheit oder Mieteinheit, danach das passende Abrechnungsintervall sowie die Kostenkategorie. Die Summe der Kosten darf den (wirksamen) Rechnungsbetrag nicht übersteigen. Diese Zuordnung ist der Wirkungsrahmen der Rechnung und wird in der Rechnungsübersicht als „Zugeordnet zu" angezeigt. Eine Kostenzeile hat kein Buchungsdatum und kein Konto – die Spalte „Termin“ zeigt, ob ihr Termin bezahlt, teilweise bezahlt oder offen ist.
- **Zahlungen:** Zahlung und Zuordnung sind getrennt. Im Abschnitt „Zahlungen“ der Rechnung erfasst du, wann wie viel und – mit Kontensystem – von welchem Konto bezahlt wurde; eine Zahlung hat keine Kategorie. So kannst du z. B. eine Rechnung über 12 € Versicherung und 24 € Spende mit zwei Zahlungen zu je 18 € von zwei Konten begleichen. Bei einer wiederkehrenden Rechnung gehört jede Zahlung zu einem Termin; vorgewählt ist der älteste noch offene. Der Abschnitt zeigt den offenen Rest; mehr als den fälligen Betrag nimmt er nicht an (außer bei deaktiviertem Betragsdeckel). Das Buchungsdatum einer einmaligen Rechnung erzeugt beim Anlegen eine Zahlung über den vollen Betrag am Buchungsdatum. Die Zahlung zählt im Jahr ihres Zahlungsdatums: Eine Dezember-Rechnung, die im Januar bezahlt wird, bleibt in der Zuordnung (Abrechnungsintervall, Prognose) im Dezember, erscheint aber in Steuerübersicht, gebuchten Ausgaben und Kontenbuch im Januar – je Kategorie im Verhältnis der Kostenzeilen ihres Termins umgelegt.
- Pro Verwaltungsgruppe kann je Kostenkategorie ein **Abrechnungsschlüssel** festgelegt werden (z. B. nach Fläche, Personenzahl oder individuell).
- **Dokumente eines Mietvertrags:** Auf der Seite eines Mietvertrags gibt es Platzhalter für DSGVO-Erklärung, Mietvertrag, Übergabeprotokoll Einzug und Auszug, Kautionsbestätigung und Kautionsauszahlung. In jeden Platzhalter passt eine Datei; ein neuer Upload ersetzt die alte. Alles andere lädst du unter „Weitere Dokumente“ mit einer Beschreibung hoch. Fehlt eine geprüfte Datei ab ihrem Zeitpunkt, erscheint der Mietvertrag unter „Fehlende Dokumente“ (Navigation), und das Dashboard weist darauf hin. Was geprüft wird, legen Admins der Gruppe auf deren Administrationsseite unter „Dokumenten-Warnung“ fest – je Platzhalter ein/aus und „Warnung ab“: Erstellen (sofort), Mietvertrag hinterlegt (sobald die Datei im Platzhalter „Mietvertrag“ liegt), Beginn oder Ende des Mietvertrags. Ohne eigene Einstellung prüft die Gruppe Mietvertrag und Übergabeprotokoll Einzug ab Beginn, Übergabeprotokoll Auszug ab Ende und die Kautionsbestätigung, sobald der Mietvertrag hinterlegt ist. Mit der Checkbox „Prüfen“ schaltest du die Prüfung für einen einzelnen Mietvertrag ab, z. B. wenn es keine Kaution gibt. Gekoppelte Mietverträge (z. B. ein Stellplatz am Mietvertrag der Wohnung) werden nie geprüft; Dateien kannst du trotzdem hochladen. In der `seeddata.yaml` stehen die Dateien unter `Dokumente` am Mietvertrag und die Einstellungen unter `Dokumenten-Warnung` an der Group.
- **Tags:** Rechnungen und Forderungen kannst du mit beliebig vielen Tags versehen, z. B. „Heizung, Wartung 2026“ (mehrere mit Komma getrennt). Ein neuer Name legt das Tag an; vorhandene Tags schlägt das Feld beim Tippen vor. Groß- und Kleinschreibung zählt nicht: „heizung“ ist dasselbe Tag wie „Heizung“. Tags gehören zur Gruppe der Verwaltungsgruppe und sind nur für deren Mitglieder sichtbar. In „Rechnungen finden“ suchst du nach einem Tag; dann erscheinen unter den Rechnungen auch die Forderungen mit diesem Tag. Admins der Gruppe sehen auf der Administrationsseite der Gruppe alle Tags mit der Zahl ihrer Rechnungen und Forderungen und können ein Tag löschen – es verschwindet dann von allen Rechnungen und Forderungen. In der `seeddata.yaml` stehen die Tags unter `Tag` als Liste.
- **Rechnung löschen:** Auf der Seite einer Rechnung löscht **Rechnung löschen** sie nach einer Rückfrage samt Kostenzeilen, Zahlungen und Belegen; die Kontostände ändern sich entsprechend. Ein Anlagegut mit dieser Rechnung als Beleg bleibt erhalten, nur ohne Beleg. Den Knopf sehen nur Mitglieder mit Schreibrecht. Eine einzelne Zahlung entfernst du stattdessen im Abschnitt **Zahlungen** über „Entfernen“.
- **Belege:** An Rechnungen hängst du die Rechnung als Datei (PDF, Word oder Bild bis 32 MB) – auch mehrere, etwa Rechnung und Korrektur oder Gutschrift. Im Formular wählst du mehrere Dateien auf einmal aus; weitere kommen beim Bearbeiten dazu, einzelne entfernst du über „Entfernen“. Auch **Forderungen** (Nachzahlung oder Rückzahlung aus der Abrechnung), **Sondervorauszahlungen** und **Umbuchungen** zwischen Konten können einen Beleg haben – beim Anlegen oder später. Belege sind nur für Mitglieder der Gruppe abrufbar, nie über einen öffentlichen Link.
- **Kostenzuweisung:** Hat eine Kategorie den Abrechnungsschlüssel **„Individuell"**, kann eine Kostenzeile bei der Zuordnung zusätzlich direkt einem **Mietvertrag** zugewiesen werden (in der Auswahlliste als „––– Mietername (Mieteinheit)" erkennbar). Die Zuordnung bestimmt nur, wem die Kosten angerechnet werden: Bei aktivem Kontensystem gehen ihre Zahlungen wie überall auf das gewählte Konto (ohne Angabe auf das Defaultkonto). Kosten, die nur extern ermittelt wurden (z. B. der Anteil aus einer Heizkostenabrechnung, deren Rechnung schon auf anderer Ebene bezahlt ist), erfasst man ohne Zahlung – sie erscheinen dann in keinem Kontostand.

![Übersicht der Rechnungen](screenshots/rechnungen.png)

![Eine Rechnung anlegen](screenshots/rechnung-anlegen.png)

## Kontensystem

Das Kontensystem schaltest du je Verwaltungsgruppe ein (**Kontensystem** in den Einstellungen der Verwaltungsgruppe). Ist es aus, ist nirgends etwas davon zu sehen. Ist es an, legst du im Detailbild der Verwaltungsgruppe unter **Konten** beliebig viele Konten an, z. B. Girokonto und Rücklage; eines davon ist das **Defaultkonto**, auf das neue Mietzahlungen gebucht werden.

- **Initialbuchung:** Jedes Konto hat ein **Startdatum** und einen **Startsaldo**. Davor steht das Konto auf 0,00 €, und es kann nichts früher gebucht werden – weder Ausgaben, Mietzahlungen, Umbuchungen noch Saldenbuchungen. Startsaldo und Startdatum änderst du über **Bearbeiten** am Konto; ein Startdatum nach einer vorhandenen Buchung wird abgelehnt.
- **Buchungen:** Zahlungen von Rechnungen zählen an ihrem **Zahlungsdatum** auf ihrem Konto, Mietzahlungen, Forderungen (Nachzahlungen und Rückzahlungen aus der Betriebskostenabrechnung) und Sondervorauszahlungen an ihrem **Buchungsdatum**; eine noch nicht gebuchte Zahlung verändert den Kontostand nicht. Wird ein Konto gelöscht, bleiben seine Zahlungen ohne Konto erhalten.
- **Umbuchung:** verschiebt einen positiven Betrag zwischen zwei Konten derselben Verwaltungsgruppe, optional mit Kommentar und Beleg. Die Liste der Umbuchungen ist zugeklappt; ein Klick auf „Umbuchungen“ öffnet sie. Über das Datum in der Liste bearbeitest oder löschst du eine Umbuchung.
- **Kontoart:** Jedes Konto ist ein **Bankkonto** (Standard), ein **Kredit** oder eine **Einlage**. Die Art wählst du beim Anlegen oder Bearbeiten. Kontoübersicht und Jahresabschluss gruppieren die Konten danach und zeigen Zwischensummen je Art. Ein Kredit führt die Restschuld als negativen Kontostand; es kann mehrere Kredite geben.
- **Tilgung:** Gib einer Kreditrate (z. B. aufgeteilt auf „Zinsen“ und „Tilgung“) das **Darlehenskonto** an. Dann wird bei jeder Zahlung der Tilgungsanteil dem Kredit gutgeschrieben, die Restschuld sinkt. Welche Kategorien als Tilgung zählen, legst du unter **Kategorien** in der Spalte „Tilgung“ fest; die systemweite Kategorie „Tilgung“ ist schon markiert. Die Rate darf nicht vom Kredit selbst bezahlt werden und keine Zahlung vor dem Startdatum des Kredits haben.
- **Kreditverlauf:** Im Detailbild eines Kredits zeigt ein Diagramm die Restschuld über die ganze Laufzeit und, als breite Linie darunter, die Schuld ohne Tilgungen: Sie steigt mit jeder Auszahlung bis zum Höchststand und bleibt danach waagerecht, während die Restschuld mit den Tilgungen sinkt. Eine gestrichelte Linie markiert den Höchststand ohne Tilgungen, also alles, was je aufgenommen wurde; darunter stehen dieser Höchststand mit Datum, die Summe der Tilgungen (davon extern) und die aktuelle Restschuld. Im Detailbild der Verwaltungsgruppe klappst du unter **Konten** den **Kreditverlauf (alle Kredite)** auf – dort sind alle Kredite zusammengezählt. Die Farben richten sich nach deinem Theme; ein eigenes Theme färbt sie über die Klassen `loan-chart-*` ein (der Theme-Editor listet sie).
- **Externe Sondertilgung:** Im Detailbild eines Kredits erfasst du unter **Externe Sondertilgungen** Tilgungen, die von keinem eigenen Konto kommen, z. B. einen Tilgungszuschuss. Sie mindern die Restschuld, optional mit Kommentar und Beleg, und sind keine Einnahme.
- **Saldenbuchung:** legt fest, welchen Stand ein Konto zu **Tagesanfang** (vor allen Buchungen des Tages) oder **Tagesende** (nach allen) hat – etwa den Stand laut Kontoauszug. Die Buchungshöhe ergibt sich aus der Differenz zum berechneten Stand und passt sich an, wenn sich davor etwas ändert. Je Konto, Tag und Zeitpunkt gibt es eine Saldenbuchung. Unter **Saldenbuchungen** siehst du alle samt Initialbuchungen und ihrer Buchungshöhe und legst neue an; die Tabelle sortierst du per Klick auf einen Spaltenkopf.
- **Kontoübersicht (Grobübersicht):** Saldo zum Jahresanfang, Veränderung je Monat und Saldo zum Jahresende für jedes Konto und in Summe, umschaltbar nach Jahr.
- **Feinübersicht:** Ein Klick auf ein Konto zeigt jede Buchung eines frei wählbaren Zeitraums mit dem Kontostand danach, dazu den Stand zu Beginn und am Ende.

## Anlageverzeichnis und Abschreibungen (AfA)

Gegenstände, die über mehrere Jahre genutzt werden (z. B. eine Einbauküche), und das Gebäude selbst schreibst du über ihre Nutzungsdauer ab. Den Link **Anlageverzeichnis** findest du im Detailbild der Verwaltungsgruppe; auf der Seite einer Rechnung legt **Anlagegut anlegen** ein Anlagegut mit dieser Rechnung als Beleg an. Vorbelegt sind dann Anschaffungsdatum (Rechnungsdatum), Bezeichnung (Beschreibung der Rechnung), Verwaltungseinheit (aus der Zuordnung der Rechnung) und Anschaffungskosten: der Rechnungsbetrag abzüglich der Anlagegüter, die du schon zu dieser Rechnung angelegt hast. So teilst du eine Rechnung leicht auf mehrere Anlagegüter mit unterschiedlicher Nutzungsdauer auf.

- Ein Anlagegut hat eine Art (beweglich oder Gebäude), eine Bezeichnung, das Anschaffungsdatum und die Anschaffungskosten. Beim Gebäude erfasst du nur den Gebäudeanteil, Grund und Boden wird nicht abgeschrieben.
- Gib **entweder** eine Nutzungsdauer in Jahren **oder** einen AfA-Satz in Prozent an (z. B. 2 % für ein Wohngebäude). So kann jede Anschaffung ihre eigene Dauer haben – auch mehrere Anlagegüter derselben Rechnung.
- Abgeschrieben wird linear und monatsgenau: Im Anschaffungsjahr zählt der Anschaffungsmonat voll mit, der Rest läuft ins Jahr nach dem Ende der Nutzungsdauer. Die Seite eines Anlageguts zeigt den ganzen Abschreibungsplan.
- Ein **Abgang** (Verkauf oder Verschrottung) beendet die AfA nach dem Abgangsmonat. Bei einer Verschrottung wird der Restbuchwert im Abgangsjahr zusätzlich abgesetzt.
- Die **Steuerübersicht** zeigt unter „Absetzung für Abnutzung“ die AfA des Jahres je Anlagegut und die Werbungskosten einschließlich AfA. Ein bewegliches Anlagegut bis zur GWG-Grenze (Standard 800 €, einstellbar mit `DEPRECIATION_LOW_VALUE_THRESHOLD`) ist als geringwertiges Wirtschaftsgut markiert – du dürftest es sofort abziehen.
- Erfasse die Anschaffung selbst als Rechnung mit einer **nicht steuerrelevanten** Kategorie, sonst zählt sie im Zahlungsjahr zusätzlich als Werbungskosten; die Steuerübersicht weist darauf hin. Im Jahresabschluss bleibt die Zahlung eine normale Ausgabe.
- In der `seeddata.yaml` steht ein Anlagegut als `Anlagegut-*` unter der Verwaltungsgruppe, einer Verwaltungseinheit oder einer Rechnung.

Die Anwendung ersetzt keine Steuerberatung; prüfe Nutzungsdauern und Sonderfälle mit deiner Steuerberatung.

## Wartungsverträge

Unter **Wartungsverträge** hinterlegst du wiederkehrende Verträge wie Rauchwarnanlagen- oder Lüftungswartung mit Name, Typ, Anbieter und Laufzeit je Verwaltungsgruppe.

## Übersichten

- Im Detailbild einer **Verwaltungseinheit** findest du die monatlichen Mieteinnahmen (Kaltmiete + Betriebskostenvorauszahlung je Mieter und Monat) sowie die Ausgaben gruppiert nach Kategorie – umschaltbar nach Jahr.
- Im Detailbild einer **Verwaltungsgruppe** stehen die Einnahmen gruppiert nach Mieteinheitstyp sowie die Ausgaben gruppiert nach Kategorie (inklusive der Kosten untergeordneter Verwaltungseinheiten und Mieteinheiten) zur Verfügung.
- Der **Jahresabschluss** (Link im Detailbild der Verwaltungsgruppe, zusammengefasst auch im Detailbild der Benutzergruppe) zeigt, was in einem Jahr tatsächlich geflossen ist. Einnahmen sind die gebuchten Mietzahlungen (Kaltmiete und Betriebskostenvorauszahlungen) sowie die gebuchten Nach- und Rückzahlungen. Ausgaben sind die Zahlungen des Jahres, im Verhältnis der Kostenzeilen auf die Kategorien umgelegt. Die Ausgaben stehen als Baum der Kategorien; alle abrechnungsrelevanten Kategorien sind unter „Betriebskosten“ zusammengefasst. Jede Zeile zeigt die Summe nur dieser Kategorie und die Summe samt Unterkategorien, darunter stehen beide Gesamtsummen und ihre Differenz. Mit Kontensystem stehen oben die Kontostände zu Jahresbeginn und -ende. Je Konto und in Summe steht außerdem die Veränderung (Jahresende − Jahresbeginn). Der Abgleich prüft, ob diese Veränderung der Differenz aus Einnahmen und Ausgaben entspricht – das ist auch dann aussagekräftig, wenn Kredit- oder Einlagenkonten die absoluten Stände prägen; eine Abweichung entsteht z. B. durch Saldenbuchungen, Zahlungen ohne Kategorie oder Buchungen ohne Konto. Tilgungsanteile von Rechnungen mit Darlehenskonto sind keine Ausgaben, sie stehen unter **Tilgungen** zusammen mit den externen Sondertilgungen; diese zieht der Abgleich ab, weil sie den Kredit ohne Gegenbuchung verändern. Der Jahresabschluss einer Benutzergruppe umfasst nur die Verwaltungsgruppen, die du sehen darfst.
- **Offene Zahlungen** listet alle Ausgaben und Mieteinnahmen, deren Termin erreicht, die aber noch nicht (vollständig) bezahlt bzw. gebucht sind – bei Rechnungen mit dem offenen Rest.
- **Nicht zugeordnet** listet jeden Termin einer Rechnung bis heute, bei dem die Summe der Kostenzeilen nicht dem Rechnungsbetrag entspricht – etwa wenn ein Teil der Rechnung noch keiner Kategorie zugeordnet ist. Bei Rechnungen mit Betragsintervallen (z. B. einer Lohnerhöhung) gilt der Betrag des jeweiligen Intervalls. Rechnungen mit deaktiviertem Betragsdeckel fehlen hier. Darunter stehen die **Zahlungen ohne Kategorie**: Zahlungen, deren Termin keine Kostenzeile mehr hat, etwa weil du die letzte Kostenzeile gelöscht hast. Sie bleiben erhalten und stehen im Kontenbuch, fehlen aber in Steuerübersicht und Auswertungen nach Kategorie, bis du für den Termin wieder Kostenzeilen anlegst oder die Zahlung einem anderen Termin zuordnest. Die Rechnungsseite zeigt dafür einen Hinweis.

![Offene Zahlungen](screenshots/offene-zahlungen.png)

![Nicht zugeordnete Buchungen](screenshots/nicht-zugeordnet.png)

## Betriebskostenabrechnung

- Unter **Abrechnungs-Templates** verwaltest du die Vorlagen für die Betriebskostenabrechnung. Jeder Verwaltungsgruppe kann ein Standard-Template zugeordnet werden. Templates lassen sich duplizieren – auch das eingebaute Standard-Template.
- Ein Template enthält ein Anschreiben nach DIN 5008 mit Angaben zu Mieter, Verwaltungsgruppe, -einheit und Mieteinheit sowie zum Abrechnungsintervall und zur Mietdauer darin. Kopf- und Fußzeile inklusive Bild lassen sich frei gestalten.
- Das Standard-Template enthält zusätzlich eine Übersicht der monatlich angefallenen Nebenkosten innerhalb des Abrechnungsintervalls.
- Für jede Verwaltungseinheit und jedes Abrechnungsintervall kann die Abrechnung angezeigt und als PDF exportiert werden – Kopf-Bild und alle anderen Inhalte funktionieren dabei identisch in der HTML-Vorschau wie im PDF-Export.
- **Ergebnis und offener Betrag:** Das Ergebnis der Abrechnung sind die Betriebskosten minus die monatlichen Vorauszahlungen minus die gebuchten Sondervorauszahlungen. Bereits gebuchte Forderungen desselben Abrechnungsintervalls werden davon abgezogen. Korrigierst du eine Abrechnung, nachdem der Mieter die erste Nachzahlung schon bezahlt hat (z. B. weil du Ausgaben geändert hast), zeigt die neue Abrechnung deshalb das Ergebnis, die bereits gezahlte Nachzahlung und nur noch die Differenz als offenen Betrag. Diese Differenz erfasst du als weitere Forderung desselben Abrechnungsintervalls. Offene (nicht gebuchte) Forderungen und Sondervorauszahlungen werden nicht abgezogen. Ein eigenes Template erhält dafür `$entry['result']`, `$entry['balance']` (noch offen), `$entry['specialAdvancePayments']`, `$entry['settledClaims']` und ihre Summen; ein vor dieser Version kopiertes Template zeigt als `balance` bereits den offenen Betrag, aber noch nicht die neuen Zeilen.

![Betriebskostenabrechnung einer Verwaltungseinheit](screenshots/betriebskostenabrechnung.png)
- Unter **Statistik** steht je Abrechnungszeitraum eine Übersicht: im Detailbild der Verwaltungseinheit für diese Einheit, im Detailbild der Verwaltungsgruppe (unter „Abrechnungsintervalle“) für die ganze Gruppe. Sie wird erst beim Aufklappen berechnet.
  - **Ausgaben:** alle abrechnungsrelevanten Kosten des Abrechnungszeitraums je Kategorie. Eine Verwaltungseinheit zählt ihre eigenen Kosten, die ihrer Mieteinheiten und Mietverträge, dazu ihren Anteil an den Kosten der Verwaltungsgruppe nach dem Abrechnungsschlüssel der Kategorie (Fläche, Personenmonate oder Anzahl der Mieteinheiten). Kosten mit dem Schlüssel „Individuell“ auf der Verwaltungsgruppe lassen sich nicht umlegen und zählen nur in der Übersicht der Verwaltungsgruppe. Rechnungen mit dem Schalter „Wird über die Betriebskostenabrechnung verrechnet“ zählen nicht als Ausgabe: Mit ihnen gibst du z. B. die bezahlten Heizkosten nur rechnerisch an die Mieter weiter. Ausgabe sind die Rechnungen, die du selbst bezahlst; was die Mieter schulden, steht bei den offenen Forderungen. Geplante Termine (z. B. einer Wiederholung ohne Ende) zählen erst ab ihrem Termin.
  - **Gebuchte Forderungen:** je Mieter die gebuchten Betriebskostenvorauszahlungen der abgerechneten Monate samt gebuchter Sondervorauszahlungen und die gebuchten Nach- oder Rückzahlungen. Die Vorauszahlung eines gekoppelten Mietvertrags (z. B. einer Garage) zählt nicht mit.
  - **Offene Forderungen:** Nach- oder Rückzahlungen ohne Buchungsdatum. Ist für einen Mieter noch keine Forderung erfasst, steht hier das berechnete Ergebnis seiner Abrechnung – sobald der Abrechnungszeitraum zu Ende ist; vorher gibt es noch keine Abrechnung. Leerstände erscheinen nur mit ihren erfassten Forderungen.
  - **Differenz:** Summe der Ausgaben minus Summe der Einnahmen (gebuchte und offene Forderungen). Sie bleibt beim Vermieter, z. B. durch Leerstand, nicht umgelegte Kosten oder fehlende Vorauszahlungen.
  - **Durchschnittliche Betriebskosten:** a geteilt durch die Fläche der abrechnungsrelevanten Mieteinheiten und durch die Monate des Abrechnungszeitraums.
- Der auf einen Mietvertrag entfallende Kostenanteil wird mehrstufig berechnet: Kosten, die auf Ebene der Verwaltungsgruppe, der Verwaltungseinheit oder direkt auf einem Mietvertrag (bei „Individuell"-Kategorien) gebucht wurden, werden je nach Abrechnungsschlüssel der Kategorie (Fläche, Personen oder individuell) anteilig zugerechnet und zu einer Gesamtsumme je Mietvertrag addiert. Details zur genauen Berechnung stehen auf der Seite „Hilfe: Templates schreiben".

### Templates und Benutzergruppen

Jedes selbst erstellte Template wird beim Anlegen einer deiner Benutzergruppen zugeordnet (Auswahlfeld „Gruppe"). In der Templateübersicht wird diese Gruppe hinter dem Namen angezeigt. Du siehst dort nur Templates deiner eigenen Gruppen sowie das eingebaute Template „Standard (DIN 5008)" (als „Intern" gekennzeichnet) – Templates anderer Gruppen sind nicht sichtbar.

Das eingebaute „Intern"-Template kann von jedem dupliziert, aber nicht direkt bearbeitet oder gelöscht werden – für eigene Anpassungen legst du dir am besten eine Kopie an.

Die Checkbox **„Als Standard-Template der ausgewählten Gruppe verwenden"** setzt dieses Template als Standard-Template für **alle** Verwaltungsgruppen, die deiner ausgewählten Benutzergruppe gehören (nicht für die gesamte Anwendung).

### Bilder hochladen und anzeigen

Jedes Template kann ein **Kopf-Bild**, ein **Fuß-Bild** und beliebig viele **weitere Bilder** haben (je Bild maximal 2 MB, JPG/PNG/GIF).

- **Kopf- und Fuß-Bild** lädst du beim Erstellen oder Bearbeiten über die Felder „Kopf-Bild (optional)“ und „Fuß-Bild (optional)“ hoch. Nach dem Speichern siehst du eine Vorschau und kannst das Bild wieder entfernen.
- **Weitere Bilder**, etwa eine Unterschrift oder einen Stempel, lädst du auf der Seite „Template bearbeiten“ im Abschnitt **„Weitere Bilder“** hoch. Jedes Bild bekommt einen Namen (Kleinbuchstaben, Ziffern, „-“ und „_“). Lässt du ihn leer, wird er aus dem Dateinamen gebildet: „Unterschrift Max.png“ wird zu `unterschrift-max`. Lädst du ein Bild unter einem vorhandenen Namen hoch, ersetzt es das bisherige – das Template musst du dafür nicht ändern.

Das Hochladen allein zeigt die Bilder noch nirgends an. In Kopfzeile, Fußzeile und Inhalt stehen dafür Variablen zur Verfügung:

- `$headerImage` und `$footerImage` – das Kopf- bzw. Fuß-Bild, `null`, wenn keins hochgeladen wurde.
- `$images['name']` – ein weiteres Bild unter seinem Namen.

```blade
@if ($footerImage)
    <img src="{{ $footerImage }}" style="height: 15mm;">
@endif

<p>Mit freundlichen Grüßen</p>
<img src="{{ $images['unterschrift'] }}" style="height: 12mm;">
```

Verwendet das Template einen Namen, den es nicht gibt, meldet **„Template überprüfen“** das als Fehler. Soll ein Bild nur erscheinen, wenn es vorhanden ist, frage es mit `@if (isset($images['unterschrift']))` ab.

Das mitgelieferte Standard-Template nutzt aktuell keine Kopf-/Fußzeile und zeigt daher auch kein Bild an – dafür legst du am besten ein eigenes Template an (oder ergänzt eine Kopie des Standard-Templates).

Die Bilder kommen als eingebettete Daten-URI, nicht als Speicher-Link – so erscheinen sie zuverlässig sowohl in der HTML-Vorschau als auch im PDF-Export. Beim Duplizieren eines Templates und beim Wechsel einer Verwaltungsgruppe in eine andere Gruppe werden alle Bilder mitkopiert; das Backup sichert sie ebenfalls.

### Template schreiben, prüfen und ausprobieren

Über den Link **„Hilfe: Templates schreiben"** (auf der Templateübersicht sowie im Bearbeiten-Formular) erreichst du eine Seite, die die wichtigsten Blade-Befehle erklärt (Werte ausgeben, Bedingungen, Schleifen über Listen, eigene Zwischenwerte per `@php` berechnen und "merken") und alle verfügbaren Variablen mit ihrem genauen Aufbau auflistet. Ein Button dort rendert ein Beispiel-Template mit erfundenen Testdaten.

Im Bearbeiten-Formular eines Templates stehen zusätzlich zwei Buttons zur Verfügung, die den aktuellen (auch noch ungespeicherten) Inhalt von Kopfzeile, Inhalt und Fußzeile verwenden:

- **„Vorschau mit Testdaten generieren"** öffnet die gerenderte Ansicht in einem neuen Tab.
- **„Template überprüfen"** prüft Blade-Syntax und verwendete Variablen, ohne die Seite zu verlassen. Bei einem Fehler (z. B. einer falsch geschriebenen Variable oder einem fehlenden `@endforeach`) erscheint ein Hinweis mit einer möglichst konkreten Fehlermeldung; ist alles in Ordnung, erscheint eine Erfolgsmeldung.

## Themes

Unter **Themes** kannst du dein persönliches Erscheinungsbild wählen: das moderne Standard-Theme, ein an den Film "Matrix" angelehntes Theme (grün auf schwarz) oder ein an Norton Commander erinnerndes Theme (weiß/gelb auf Blau). Themes werden über CSS definiert und können erweitert werden.

### Ein eigenes Theme erstellen

1. Gehe zu **Themes → Neues Theme**.
2. Vergib einen **Namen** und einen eindeutigen **Slug** (kurze technische Kennung, z. B. `mein-theme`).
3. Trage im Feld **CSS** deine eigenen Regeln ein. Jede Regel besteht aus einem Selektor (z. B. `.bg-white`) und den gewünschten Eigenschaften in geschweiften Klammern, z. B.:
   ```css
   .bg-white { background-color: #1a1a1a; }
   .text-gray-900 { color: #e5e5e5; }
   ```
4. Unterhalb des CSS-Feldes zeigt die Liste **Bekannte CSS-Elemente** alle Selektoren, die die Standard-Oberfläche verwendet. Grün markierte Einträge deckt dein CSS bereits ab, grau markierte fehlen noch – die Liste aktualisiert sich live beim Tippen.
5. Ein bestehendes Theme (auch ein eingebautes) lässt sich über **Kopieren** als Ausgangspunkt für ein eigenes, angepasstes Theme verwenden.

**Was die einzelnen CSS-Selektoren steuern:**

| Selektor-Muster | Bedeutung |
| --- | --- |
| `.bg-*` (z. B. `.bg-white`, `.bg-gray-100`) | Hintergrundfarben von Karten, Seiten und Kopfzeile |
| `.text-*` (z. B. `.text-gray-900`, `.text-red-600`) | Textfarben, u. a. für Überschriften, normalen Text und Fehlermeldungen |
| `.border-*`, `.border`, `.border-t`, `.border-b` | Rahmenfarben und -linien zwischen Bereichen und Tabellenzeilen |
| `.shadow`, `.shadow-sm` | Schlagschatten von Karten und Dialogen |
| `.rounded-md`, `.rounded-lg` | Rundung der Ecken von Karten, Buttons und Eingabefeldern |
| `body` | Grundschrift und -hintergrund der gesamten Seite |
| `a`, `.hover\:underline:hover` | Linkfarbe bzw. Unterstreichung beim Überfahren mit der Maus |
| `button` | Aussehen von Schaltflächen |
| `input`, `select`, `textarea` | Aussehen von Formularfeldern |

Die Farbfamilien `.bg-red-*`/`.text-red-*` werden speziell für Fehler- und Lösch-Aktionen verwendet (z. B. der "Entfernen"-Link).

## Testdaten (`seeddata.yaml`)

Beim Start der Anwendung (bzw. bei `php artisan db:seed`) liest ein Seeder optional die Datei `seeddata.yaml` im Ordner `private-assets/` ein und füllt damit die Datenbank. Fehlt die Datei oder ist sie leer, passiert nichts – die Anwendung startet trotzdem normal.

### Aufbau der Datei

Die Datei beginnt mit der Sprachangabe `lang: "de"`. Darunter folgen beliebig viele **Accounts** (Benutzerkonten), jeweils mit `Name` und `Passwort`. Innerhalb eines Accounts können unter anderem angegeben werden:

- **Verwaltungsgruppen** (`Verwaltungsgruppe-1`, `Verwaltungsgruppe-2`, …) mit Beschreibung, optionalem Kontensystem-Schalter und darin verschachtelt **Verwaltungseinheiten** und wiederum darin **Mieteinheiten** samt **Mietverträgen** und **Mietintervallen**.
- **Mieter** (`Mieter-1`, `Mieter-2`, …) mit Name, Anschrift und optionalen Kontaktdaten.
- **Rechnungssteller** (`Rechnungssteller-1`, …) mit optionalen **Kundenaccounts**. Ein Kundenaccount wird an Kundennummer und Beschreibung erkannt: Zwei Accounts mit derselben `Kundenummer`, aber verschiedener `Beschreibung` (z. B. „Fernwärme“ und „Betriebskostenabrechnung“) bleiben getrennt.
- **Rechnungen**, gruppiert nach Verwaltungsgruppe/-einheit/Mieteinheit, mit Kostenzuordnung.
- **Kategorien**, um eigene Kostenkategorien anzulegen (z. B. "Zinsen" oder "Tilgung" für Kreditkosten), optional mit einem Abrechnungsschlüssel, der als Vorbelegung für alle Verwaltungsgruppen dieses Accounts übernommen wird.

Ein minimales Beispiel:

```yaml
lang: "de"

Account-1:
  Name: "Vermieter"
  Passwort: "geheim"

  Verwaltungsgruppe-1:
    Beschreibung: "Musterstraße 1"

    Verwaltungseinheit-1:
      Straße: "Musterstraße 1"
      PLZ: 12345
      Stadt: "Musterstadt"

      Mieteinheit-1:
        Typ: "Wohnung"
        Größe: 65,00
        Abrechnungsrelevant: true

        Mietvertrag-1:
          MieterId: Mieter-1
          Beginn: 2024-01-01
          Mietpreistyp: "Fix"
          Kaltmiete: 500
          Nebenkosten: 150

  Mieter-1:
    Vorname: "Max"
    Name: "Mustermann"
    Straße: "Musterweg 2"
    PLZ: 12345
    Ort: "Musterstadt"
```

**Dateien** gibst du als Pfad relativ zur `seeddata.yaml` an; erlaubt sind PDF, Word und Bilder bis 32 MB. Ein Mietvertrag und ein Mieter nehmen unter `Dateien` eine Liste von Dokumenten (oder einen einzelnen Pfad), eine Rechnung unter `Rechnung` ihren Beleg (oder eine Liste von Belegen), eine Forderung unter `Forderung` ihren Beleg. Ein erneuter Lauf lädt eine Datei mit demselben Namen nicht noch einmal hoch:

```yaml
        Mietvertrag-1:
          # … wie oben
          Dateien:
            - dokumente/mietvertrag.pdf
            - dokumente/uebergabeprotokoll.jpg

  Mieter-1:
    # … wie oben
    Dateien: dokumente/selbstauskunft.pdf
```

**Mieteingänge:** Unter `Zahlungen` eines Mietvertrags steht je eingegangener Miete das Zahlungsdatum. Welchen Monat sie bezahlt, ergibt sich von selbst: Eine Zahlung kurz vor dem Zahltag (höchstens 15 Tage) gilt für den Folgemonat, sonst für ihren Monat. Ist dieser Monat schon bezahlt, etwa weil zwei Mieten am selben Tag kamen, oder ist der Mietvertrag schon beendet, bezahlt sie die älteste offene Miete bis zum Zahlungsdatum. Nur wenn das nicht passt, gibst du den Monat an:

```yaml
          Zahlungen:
            - 2.10.2023
            - Datum: 2.10.2023
              Monat: 1.7.2023   # verspätete Juli-Miete
```

`Monat` ist ein vollständiges Datum; es zählt sein Monat (`1.7.2023`, `5.07.2023` und `30.7.2023` meinen alle Juli 2023). Ein angegebener Monat ohne offene Miete bricht den Seed ab.

**Teilzahlungen:** Wird eine einmalige Rechnung in mehreren Teilen bezahlt, stehen die Zahlungen als `Buchung-0`, `Buchung-1`, … unter der Rechnung, jeweils mit `Datum`, `Betrag` und optional `Konto` (sonst das `Konto` der Rechnung bzw. das Defaultkonto) – ohne Kategorie, auch wenn die Rechnung auf mehrere Kategorien aufgeteilt ist (`Betrag-n`/`Kategorie-n` sind hier ein Fehler). Ein nicht bezahlter Rest bleibt offen; mehr als der Rechnungsbetrag ist ein Fehler, außer mit `Betragsüberprüfung: false`. Bei wiederkehrenden Rechnungen setzt eine `Buchung-*` mit `Betrag-n` die Aufteilung ihres Termins und bezahlt die Summe; auch sie darf ein eigenes `Konto` haben. Eine Abbuchung gehört zum nächstgelegenen noch offenen Termin.

Unter `Zuordnung` darf jede Kategorie nur einmal vorkommen: Zwei `Kategorie-n` mit derselben Kategorie brechen den Seed ab – fasse ihre Beträge zu einem `Betrag-n` zusammen. Nur eine `Buchung-*` darf eine Kategorie auf mehrere Abrechnungsintervalle aufteilen; dann braucht jeder Anteil sein eigenes `Abrechnungsintervall-n`.

```yaml
    Rechnung-7:
      Rechnungssteller: Rechnungssteller-3
      Rechnungsdatum: 6.5.2021
      Betrag: 3329,99€
      Zuordnung:
        Kategorie: "Sanierungskosten::Firmen"
      Buchung-0:
        Datum: 18.5.2021
        Betrag: 1000,00
        Konto: Konto-2
      Buchung-1:
        Datum: 17.6.2021
        Betrag: 2329,99
```

Bei aktivem **Kontensystem** braucht jedes Konto ein `Startdatum`; zusammen mit `Initial` (Startsaldo) bildet es die Initialbuchung und gilt auch für ein schon vorhandenes Konto. `Art` ist `Bankkonto` (Standard), `Kredit` oder `Einlage`. Umbuchungen, Saldenbuchungen und externe Sondertilgungen stehen unter `Buchungen` bei der Verwaltungsgruppe; `Time` ist `Anfang` oder `Ende` des Tages. Eine Kreditrate verweist mit `Darlehenskonto: Konto-n` auf ihren Kredit:

```yaml
  Verwaltungsgruppe-1:
    Kontosystem: true
    Konto-1:
      Name: "Girokonto"
      Initial: 1000,00€
      Startdatum: 2024-01-01
      Default: true
    Konto-2:
      Name: "Rücklage"
      Startdatum: 2024-01-01
    Konto-3:
      Name: "Darlehen"
      Art: Kredit
      Initial: -50000,00€
      Startdatum: 2024-01-01

  Buchungen:
    Verwaltungsgruppe-1:
      Umbuchungen:
        Umbuchung-1:
          Von: Konto-1
          Nach: Konto-2
          Datum: 2024-03-01
          Betrag: 200,00€
      Salden:
        Saldo-1:
          Konto: Konto-1
          Datum: 2024-03-31
          Betrag: 1234,56€
          Time: Ende
          Notiz: "Kontoauszug März"
      Sondertilgungen:
        Sondertilgung-1:
          Konto: Konto-3
          Datum: 2024-06-30
          Betrag: 2500,00€
          Notiz: "Tilgungszuschuss"
```

Attribute in eckigen Klammern (z. B. `[Beschreibung]`) sind optional; ein Sternchen im Namen (z. B. `Mieteinheit-*`) bedeutet, dass beliebig viele nummerierte Einträge dieser Art vorkommen können (`Mieteinheit-1`, `Mieteinheit-2`, …). Die vollständige, ausführlich kommentierte Schemabeschreibung findest du im Abschnitt "Testdaten" der `Konzept.md` im Projektverzeichnis.

**Hinweis:** Wird die Datenbank komplett neu aufgebaut (z. B. `php artisan migrate:fresh --seed`), gehen alle Daten verloren, die nicht aus `seeddata.yaml` rekonstruierbar sind (z. B. Buchungsdaten, die du zuvor nur über die Oberfläche bestätigt hast). Für ein reines Nachziehen von Änderungen an `seeddata.yaml` reicht in der Regel `php artisan db:seed --class=TestDataSeeder` – das ergänzt bzw. aktualisiert Daten, ohne Bestehendes zu löschen. Die Kopien der hochgeladenen Dateien aus dem vorigen Stand bleiben nach einem Neuaufbau liegen; `php artisan files:prune` löscht alle Dateien, auf die kein Datensatz mehr verweist (vorher eine Rückfrage, `--pretend` zeigt nur an, `--force` löscht ohne Rückfrage). Dateien, die jünger als 60 Minuten sind, bleiben – ein Upload könnte gerade laufen; `--min-age=<Minuten>` ändert die Grenze.

## Backup (Export und Import)

Auf der **Profilseite** findest du den Abschnitt **Backup**. Dort kannst du deine Daten als ZIP-Datei exportieren und später (auch auf einer anderen Installation) wieder importieren.

Der Export enthält alles, was du sehen kannst:

- deine Profileinstellungen (Name, gewähltes Theme),
- alle Benutzergruppen, in denen du **Mitglied** bist (gleich mit welcher Rolle) – samt Mitgliederliste und Rollen,
- die komplette Verwaltungsstruktur dieser Gruppen (Verwaltungsgruppen, Verwaltungseinheiten, Mieteinheiten, Mietverträge mit Mietern und Mietzahlungen, Rechnungssteller, Rechnungen, Kostenzeilen, Konten, Wartungsverträge, Abrechnungsintervalle),
- alle angehängten Dateien (Rechnungs-PDFs, Dokumente der Mietverträge und Mieter) im Ordner `files/` des Archivs.

Außerdem steht in der Datei `backup.json` unter `app_version`, mit welcher Version der Anwendung das Backup erstellt wurde. Die Meldung nach dem Import nennt diese Version. Stammt das Backup von einer neueren Version als der installierten, warnt sie: Angaben, die die installierte Version nicht kennt, werden nicht übernommen – aktualisiere in dem Fall zuerst die Anwendung.

**Passwörter sind bewusst nicht enthalten.** Beim Import werden die Gruppen aus dem Backup mit allen Daten neu angelegt; du bist Besitzer und Administrator der neuen Gruppen. Nur deine **persönliche Gruppe** („Gruppe von …“) wird nicht doppelt angelegt: Ihre Daten kommen in deine vorhandene persönliche Gruppe, deren Name bleibt. Die Mitglieder samt Rollen werden nur für Gruppen wieder eingetragen, in denen du **Administrator** warst – und nur für Benutzer, die es auf dem Zielsystem schon gibt. Fehlende Benutzer werden übersprungen und in der Meldung nach dem Import gezählt; Konten legt nur das Gesamt-Backup des Admin-Accounts an.

Der **Admin-Account** kann zusätzlich über **„Alle Einstellungen exportieren“** ein Gesamt-Backup aller Benutzer, Gruppen, Themes, Abrechnungsvorlagen und Kostenkategorien erstellen. Ein solches Gesamt-Backup kann auch nur vom Admin-Account importiert werden; dabei werden die Berechtigungen (Gruppenmitgliedschaften und Rollen) aller Benutzer wiederhergestellt. Das Gesamt-Backup enthält deshalb – anders als ein Benutzer-Backup – die **Passwort-Hashes** (gesalzen, nie die Passwörter selbst): Fehlende Benutzer werden mit ihrem bisherigen Passwort wiederhergestellt, ihre persönliche Gruppe entsteht neu und nimmt die Daten aus dem Backup auf. Bewahre die Datei so sicher auf wie die Datenbank. Ein Konto ohne passenden Hash (z. B. aus einem älteren Backup oder nach einer Änderung des Hash-Verfahrens) bleibt gesperrt, bis über **„Passwort vergessen“** oder `php artisan hv:password <E-Mail-Adresse>` ein neues gesetzt wird.

### Große Backups, Hinzufügen und Ersetzen

Ein Backup entsteht **im Hintergrund**: Nach einem Klick auf **„Daten exportieren“** erscheint es in der Liste **„Letzte Backups“** mit seinem Fortschritt, und sobald es fertig ist, mit einem Link **„Herunterladen“**. Du kannst die Seite währenddessen verlassen. Nach 24 Stunden löscht die Anwendung die Datei wieder (der Betreiber kann die Frist ändern); mit **„Entfernen“** geht es sofort.

Beim **Import** lädt die Seite das ZIP in Teilen hoch, mit einer Prüfsumme je Teil – so gehen auch Backups von mehreren Gigabyte durch, ohne an eine Upload-Grenze des Webservers zu stoßen. Danach wird es im Hintergrund eingespielt, das Ergebnis steht in der Liste. Wähle dabei, was mit deinen Daten geschehen soll:

- **Hinzufügen** (Standard): Die Gruppen aus dem Backup werden zusätzlich angelegt, nichts Vorhandenes wird gelöscht. Hast du dasselbe Backup schon einmal hinzugefügt, fragt die Seite nach, denn sonst entstünden alle Daten doppelt.
- **Ersetzen**: Deine eigenen Gruppen aus dem Backup werden auf dessen Stand zurückgesetzt; alles, was du seitdem in ihnen geändert hast, ist danach weg (vorher eine Rückfrage). Gruppen, die nicht im Backup stehen, und Gruppen anderer Besitzer bleiben unverändert. Ersetzen geht nur mit Backups aus dieser Version oder neuer; ältere Backups lassen sich nur hinzufügen.

Spielt der **Admin-Account** ein **Gesamt-Backup** mit „Ersetzen“ ein, wird der ganze Bestand auf den Stand des Backups gesetzt: Konten aus dem Backup bekommen ihr damaliges Passwort zurück (das eigene behält der Admin-Account), Konten, die nicht im Backup stehen, werden gelöscht – nur der Admin-Account bleibt immer.

Auf dem Server selbst geht es auch ohne Browser und ohne Größengrenze: `php artisan backup:export` und `php artisan backup:import` (Anleitung für Docker in `docker/backup/` des Quellcodes).

### Verschlüsseltes Backup

Gibst du beim Export ein **Passwort** ein (zweimal, mindestens 20 Zeichen), wird das ZIP mit **AES-256** verschlüsselt. Ohne Passwort bleibt es wie bisher unverschlüsselt. Ein verschlüsseltes Backup lässt sich nur mit demselben Passwort wieder einspielen: Gib es beim Import im Feld **Passwort** an. Außerhalb der Anwendung öffnet z. B. 7-Zip die Datei mit dem Passwort.

Bewahre das Passwort sicher auf, etwa in einem Passwortmanager. **Ohne das Passwort ist das Backup verloren.** Das Gesamt-Backup enthält die Passwort-Hashes aller Benutzer – gerade dieses solltest du verschlüsselt ablegen.

Die Anwendung nimmt das Passwort nur über eine HTTPS-Verbindung an oder, wenn du sie direkt auf demselben Rechner aufrufst (`localhost`). Ohne HTTPS im Heimnetz schaltet der Betreiber das mit `BACKUP_ENCRYPTION_REQUIRE_HTTPS=false` frei.

Automatisch, etwa jede Nacht per Cronjob, erstellt der Betreiber verschlüsselte Backups über die REST-API: `POST /api/backup/exports?encryption=aes-256` startet es, das Passwort steht im Header `X-Backup-Password`; ist es fertig, liefert `GET /api/backup/exports/{id}/download` die Datei. Ein fertiges Skript mit Anleitung liegt in `docker/backup/` des Quellcodes; Token und Passwort erscheinen dabei weder in der Prozessliste noch in Protokollen.

## Version der Anwendung

Unten auf jeder Seite steht nach dem Anmelden die Version der Anwendung mit dem Zeitpunkt, zu dem sie gebaut wurde. Ein Klick darauf führt zum Abschnitt **Über** der Profilseite. Dort stehen die vollständige Versionskennung, bei Testversionen die Commit-ID, die Lizenz und ein Link zum Quellcode. Nenne die Version bitte bei Fehlerberichten. Auch die PDFs der Betriebskostenabrechnung tragen die Version in ihren Dokumenteigenschaften (Feld „Anwendung“ bzw. „Creator“).

## Mehrsprachigkeit

Die Sprache wählst du in der Menüleiste über das Auswahlfeld mit der Flagge (auf dem Smartphone im aufgeklappten Menü). Zur Auswahl stehen Deutsch und Englisch.
