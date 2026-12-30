# Changelog

Alle nutzersichtbaren Änderungen der Hausverwaltung. Das Format folgt
[Keep a Changelog](https://keepachangelog.com/de/1.1.0/), die Versionierung
[Semantic Versioning](https://semver.org/lang/de/).

## [Unveröffentlicht]

Erste öffentliche Version unter der GNU General Public License, Version 2 oder später.

### Enthalten

- **Daten eines Kontos übertragen:** `php artisan export:python <E-Mail>` schreibt alle
  Daten eines Kontos (`--scope=all`, `admin` oder `personal`) als ZIP mit einer
  Datendatei `daten.py` für den Python-Client und den Belegen, Dokumenten und
  Vorlagenbildern. Die Datei hängt nicht am exportierten Konto und lässt sich mit
  `daten_importieren.py` in ein anderes Konto oder auf einen anderen Server einspielen;
  ein erneuter Lauf ändert nichts. Rechnungen stehen mit ihren genauen Kostenzeilen und
  Zahlungen da (`costs=`, `payments=` im Client). Dafür neu im Client:
  `maintenance_contract`, Prognosemodus und Abrechnungsbeginn bei `management_group`,
  `is_loan_repayment` bei `category`, Forderungen an einer leerstehenden Mieteinheit und
  händische Termine (`occurrences=`). Die REST-API nimmt bei Kostenzeilen und Zahlungen
  `check_amount=false` an (keine Betragsprüfung) und `refresh_forecast=false` jetzt auch
  beim Löschen; der Abruf einer Mieteinheit enthält ihre Forderungen.
- **Große Backups und Wiederherstellen:** Backups entstehen im Hintergrund (Fortschritt
  und Download in der Liste „Letzte Backups“ im Profil; ein Worker im Docker-Image,
  `BACKUP_QUEUE=false` schaltet ihn auf schwachen Geräten ab). Der Import lädt das ZIP in
  Teilen mit Prüfsumme hoch, so gehen auch Backups von mehreren GB (Standard bis 8 GB,
  `BACKUP_MAX_MB`) durch. Neu ist **Ersetzen**: eigene Gruppen aus dem Backup auf dessen
  Stand zurücksetzen, beim Gesamt-Backup den ganzen Bestand (fehlende Konten werden
  gelöscht, außer dem Administrator). Ein zweites Hinzufügen desselben Backups fragt nach.
  Auf dem Server `php artisan backup:export` und `backup:import` (auch über die
  Standardein- und -ausgabe mit `docker compose exec -T`, cron-tauglich), dazu
  `backup:cleanup` und `backup:work`. REST-API: `/api/backup/exports`, `/api/backup/uploads`,
  `/api/backup/runs`; Cron-Skript und Python-Client nutzen sie (ältere Server weiter
  direkt). Backup-Format 9; ältere Backups lassen sich weiter einspielen (nur hinzufügen).
  Das Arbeitsverzeichnis kann auf eine eigene Platte (`BACKUP_DIRECTORY`, Vorlage
  `/backup-work` in `docker-compose.yml`, z. B. beim Raspberry Pi statt der SD-Karte).
- **Version der Anwendung sichtbar:** Nach dem Anmelden steht unten auf jeder Seite die
  Version mit Bauzeitpunkt; das Profil hat einen Abschnitt „Über“ mit Versionskennung,
  Commit, Lizenz und Link zum Quellcode (`HV_SOURCE_URL`). Backups tragen die Version als
  `app_version`, PDFs im Feld Creator. Der Import nennt die Version des Backups und warnt
  bei einem Backup aus einer neueren Version. Der Container schreibt die Version beim
  Start ins Log; beim eigenen Bauen setzt `APP_VERSION` sie.
- **Favicon für alle Programme:** Neben dem SVG-Icon liefert der Server jetzt eine echte
  `favicon.ico` (16, 32 und 48 Pixel) und ein `apple-touch-icon.png` für „Zum
  Home-Bildschirm“ auf iPhone und iPad aus. `php artisan branding:icons` erzeugt beide
  nach einem Wechsel des App-Icons neu.
- **Mieter kopieren und verschieben:** Die Detailseite eines Mieters bietet „In andere
  Gruppe kopieren“ (optional mit Dokumenten) und „In andere Gruppe verschieben“ – das
  Verschieben nur, solange der Mieter keinem Mietvertrag zugeordnet ist. Ebenso über die
  REST-API (`POST /api/tenants/{id}/copy`, `…/move`) und den Python-Client
  (`copy_tenant`, `move_tenant`). Mit Mietvertrag ist die Gruppe auch beim Bearbeiten
  gesperrt.
- **Mieter und Forderungen erneut importieren:** Der Python-Client gleicht schon
  vorhandene Datensätze an die Datendatei an – bei Mietern die angegebenen Felder wie IBAN,
  E-Mail und Telefon, bei Forderungen den Betrag sowie, wenn angegeben, Buchungsdatum und
  Notiz. Nachträglich ergänzte Angaben kamen bisher nicht an. Was die Datei nicht nennt,
  bleibt auf dem Server unverändert.
- **Neuer Mietvertrag:** Abgelaufene Mietverträge werden nicht mehr zur Referenz
  angeboten, und nach der Wahl der Mieteinheit stehen nur noch Mieter zur Wahl, die ihr
  zugewiesen werden können.
- **Sortierbare Tabellen:** Die Übersicht aller Rechnungen und die Übersicht der
  Saldenbuchungen lassen sich per Klick auf einen Spaltenkopf auf- und absteigend
  sortieren. Bei den Rechnungen gilt die Sortierung über alle Seiten und bleibt bei Suche
  und Filtern erhalten.
- **Rechnung löschen:** Die Rechnungsseite hat den Knopf „Rechnung löschen“ (mit
  Rückfrage, nur mit Schreibrecht). Er löscht die Rechnung samt Kostenzeilen, Zahlungen
  und Belegen; bisher ging das in der Weboberfläche nur bei Rechnungen eines Mietvertrags.
- **Anlageverzeichnis und Abschreibungen (AfA):** Gegenstände und Gebäude einer
  Verwaltungsgruppe werden als Anlagegüter mit Nutzungsdauer in Jahren oder AfA-Satz in
  Prozent erfasst, optional mit Verwaltungseinheit, Rechnung als Beleg und Abgang
  (Verkauf oder Verschrottung). Aus einer Rechnung angelegt, sind Datum, Bezeichnung,
  Verwaltungseinheit und der noch nicht zugeordnete Betrag vorbelegt. Abgeschrieben wird linear und monatsgenau; die
  Steuerübersicht zeigt die AfA des Jahres, abgesetzte Restbuchwerte und die
  Werbungskosten einschließlich AfA, dazu Hinweise auf geringwertige Wirtschaftsgüter
  und auf Rechnungen, die zusätzlich als Werbungskosten zählen. In Weboberfläche, API
  (`/api/fixed-assets`, Block `depreciation` der Steuerübersicht), Seeder
  (`Anlagegut-*`), Python-Client (`fixed_asset()`) und Backup (Version 8).
- **Steuerübersicht prüft das Jahr:** Ein Jahr außerhalb 1900–2200 wird wie in der API
  abgelehnt.
- **Sondervorauszahlungen:** Zahlt ein Mieter zusätzlich zu den monatlichen
  Betriebskostenvorauszahlungen einen Betrag voraus, wird er als Sondervorauszahlung am
  Mietvertrag erfasst – auf derselben Ebene wie Forderungen, mit Abrechnungsintervall,
  Konto und Beleg. Gebucht mindert sie das Ergebnis der Betriebskostenabrechnung und zählt
  in Statistik, Jahresabschluss und Steuerübersicht zu den Vorauszahlungen. In
  Weboberfläche, API (`/api/special-advance-payments`), Seeder
  (`Sondervorauszahlung-*` am Mietvertrag unter `Buchungen`), Python-Client
  (`special_advance_payment()`) und Backup (Version 7).
- **Korrigierte Betriebskostenabrechnung:** Bereits gebuchte Forderungen desselben
  Abrechnungsintervalls werden vom Saldo abgezogen. Eine nach einer bezahlten Nachzahlung
  korrigierte Abrechnung zeigt Ergebnis, bereits Gezahltes und nur die offene Differenz.
  Neue Template-Variablen: `result`, `specialAdvancePayments`, `totalSpecialAdvance`,
  `settledClaims`, `totalSettledClaims`; `balance` ist jetzt der noch offene Betrag.
- **Abrechnungsintervalle ein- und ausblendbar:** Auf der Seite einer Verwaltungsgruppe
  sind die Abrechnungsintervalle zugeklappt; ein Klick auf die Überschrift zeigt sie.
  Nach dem Anlegen eines Intervalls ist der Bereich geöffnet.
- **Hierarchisches Zurück:** Über dem Seitentitel steht ein Pfad (Brotkrumen), z. B.
  Verwaltungsgruppen › Haus › Wohnung › Mietvertrag; jedes Glied führt zur Seite darüber.
  Rechnungen, Forderungen, Konten und Wartungsverträge stehen unter dem Objekt, an dem
  sie hängen, Stammdaten unter ihrer Übersicht.
- **Struktur:** Verwaltungsgruppen, Häuser, Mieteinheiten und Abrechnungszeiträume.
- **Mieter und Mietverträge:** Mietintervalle, gekoppelte Verträge, Vertragsdokumente
  und Zuordnung der Mieteingänge. Auch ein Mieter hat Dokumente (z. B. Selbstauskunft) –
  in Weboberfläche, API (`POST /api/tenants/{id}/documents`, `GET`/`DELETE
  /api/tenant-documents/{id}`), Seeder (`Dateien` unter `Mieter-*`), Python-Client
  (`tenant(…, documents=[…])`, `tenant_document()`) und Backup.
- **Rechnungen:** einmalig und wiederkehrend, mit Kostenkategorien, Betragsintervallen,
  Belegen, Buchungen und Prognose künftiger Beträge. Die Betragsintervalle werden an der
  Rechnung gespeichert. Auch beim Bearbeiten steht der Beleg deutlich mit „Öffnen“ und
  „Herunterladen“; das Rechnungsdatum auf der Mietvertragsseite führt zur Detailseite.
- **Serien:** Eine wiederkehrende Ausgabe mit eigener Rechnung je Termin (z. B. ein
  Jahresabo oder eine Kartengebühr) wird als Serie geführt. Jede einmalige Rechnung kann
  zu einer Serie gehören und erfüllt einen ihrer Termine; für die übrigen Termine
  berechnet die Anwendung eine Prognose nach dem Prognosemodus der Verwaltungsgruppe. In
  Weboberfläche („Serien“), API (`/api/invoice-series`, `invoice_series_id` an
  Rechnungen), Seeder (Block `Serien`, `Serie: Serie-N`), Python-Client (`series()`)
  und Backup. Der Prognosehorizont ist über `INVOICE_FORECAST_HORIZON_YEARS`
  einstellbar.
- **Über die Betriebskostenabrechnung verrechnet:** Rechnungen an einem Mietvertrag haben
  den Schalter „Wird über die Betriebskostenabrechnung verrechnet“ (vorbelegt, vorhandene
  übernimmt die Migration; an anderen Zuordnungen abgelehnt). Solche Rechnungen gelten in
  der Rechnungsübersicht nie als offen, bleiben aber buchbar. In API
  (`settled_via_billing`), Seeder (`BKA`), Python-Client und Backup.
- **Rechnungen suchen:** Die Auswahl „Account“ gruppiert die Kundenaccounts nach
  Rechnungssteller und zeigt ihre Beschreibung, sodass gleiche Kundennummern
  unterscheidbar sind. Ein gewählter Rechnungssteller schränkt die Accounts ein; ein
  gewählter Account füllt den Rechnungssteller aus. Gleichnamige Kategorien verschiedener
  Gruppen erscheinen einmal; die Suche findet Rechnungen mit jeder sichtbaren Kategorie
  dieses Namens.
- **Rolle „Nur Lesen“ (Viewer) in Gruppen:** Ein Viewer sieht alle Daten der Gruppe,
  öffnet Belege, erstellt Betriebskostenabrechnungen und exportiert sein Backup, kann aber
  nichts ändern – auch nicht über die API mit einem Token, der „Schreiben“ hat.
  Bearbeiten-, Löschen-, Neu- und Buchen-Aktionen sind für ihn ausgeblendet, die Seiten
  zeigen „Nur Lesezugriff“. Admins wählen die Rolle beim Hinzufügen oder ändern sie
  danach; der Besitzer bleibt schreibberechtigt. Ein Benutzer-Import überspringt Gruppen,
  in denen der Importierende nur Viewer war. In API (`role` beim Hinzufügen und Ändern
  eines Mitglieds), Seeder (`Viewer` unter `Group-*`), Python-Client (`"viewer"`) und
  Backup. Dabei behoben: Beim Anlegen von Verwaltungseinheiten, Wartungsverträgen und
  Kundenaccounts prüfte die Anwendung nur, ob man die Verwaltungsgruppe bzw. den
  Rechnungssteller sehen durfte.
- **Schnellere Seiten auf schwachen Geräten:** „Offene Buchungen“ (Web und
  `GET /api/open-bookings`), die Rechnungsliste und „Nicht zugeordnete Buchungen“ prüfen
  offene Termine mit einer Summe je Rechnung und Termin statt je Kostenzeile; jede
  Fremdschlüssel-Spalte hat einen Index (Migration, unter MySQL/MariaDB ohne Wirkung).
  PDFs der Betriebskostenabrechnung reichen Bilder direkt an mPDF weiter – ein großes
  Kopfbild verlangsamt sie nicht mehr; nebenbei erscheinen Hintergrundbilder aus dem CSS
  der Vorlage jetzt auch im PDF. Verwaltungsgruppe, Verwaltungseinheit und
  Steuerübersicht verteilen nur noch die Zahlungen des gewählten Jahres auf die
  Kategorien; der Backup-Export lädt Tags, Termine und Konten der Mietzahlungen gesammelt.
  Belege kommen unkomprimiert ins Backup (deutlich schneller, das Archiv wird etwas
  größer). Auf der Rechnungsseite laden die Auswahllisten der Kosten- und Zahlungszeilen
  (Kategorie, Ziel-Intervall unter „Teilen“, Termin) ihre Optionen erst beim Anklicken –
  eine Rechnung mit 132 Zeilen hat statt 2,5 MB noch 1 MB HTML.
- **Tags** an Rechnungen und Forderungen, je Gruppe sichtbar: Textfeld mit Vorschlägen,
  Anzeige in den Listen, Suchkriterium „Tag“ in „Rechnungen finden“ (zeigt auch die
  Forderungen mit dem Tag), Löschen auf der Administrationsseite der Gruppe (nur Admins).
  Ein unbekannter Name legt das Tag an, Groß-/Kleinschreibung zählt nicht. In API
  (`/api/tags`, `PUT …/tags`, Feld `tags`, Filter `tag`), Seeder (`Tag`), Python-Client
  (`tags=`, `tag()`, `tags()`, `delete_tag()`) und Backup; beim Verschieben einer
  Verwaltungsgruppe ziehen die Tags mit.
- **Dokumentenplatzhalter und fehlende Dokumente:** Ein Mietvertrag hat Platzhalter für
  DSGVO-Erklärung, Mietvertrag, Übergabeprotokoll Einzug/Auszug, Kautionsbestätigung und
  Kautionsauszahlung (je eine Datei, ein neuer Upload ersetzt die alte) sowie weitere
  Dokumente mit Beschreibung. Admins legen auf der Administrationsseite der Gruppe fest,
  welche Platzhalter geprüft werden und ab wann („Erstellen“, „Mietvertrag hinterlegt“,
  „Beginn“ bzw. „Ende Mietvertrag“); im Mietvertrag lässt sich die Prüfung je Platzhalter
  abschalten; gekoppelte Mietverträge werden nicht geprüft. Fehlende Dateien listet die neue Seite „Fehlende Dokumente“, das Dashboard
  weist darauf hin. In API (`slot`/`description` beim Upload, `GET …/document-status`,
  `PUT …/document-checks`, `/api/groups/{id}/document-warnings`,
  `/api/missing-documents`), Seeder (`Dokumente` unter `Mietvertrag-*`,
  `Dokumenten-Warnung` unter `Group-*`), Python-Client und Backup.
- **Seed-Daten: Tippfehler bei Kontakten fallen auf:** Unbekannte Einträge unter
  `Mieter-*`, `Rechnungssteller-*`, `Kundenaccount-*` und `Vermieter-*` (z. B. `Datei`
  statt `Dateien`) brechen den Seed mit einem Vorschlag ab, statt still übergangen zu
  werden. Mieter haben keine Festnetznummer: `Telefon` gilt dort ebenfalls als unbekannt.
- **Die Seite bleibt beim Rahmen:** Nach dem Absenden eines Formulars – etwa „Token
  erzeugen“, Kostenzeilen, Mitglieder, Konten und Umbuchungen, Dokumente, Mietintervalle,
  Saldenbuchungen, Kategorien-Schalter, Template-Bilder und -Prüfung, Profil und Backup –
  springt die Seite nicht mehr an den Anfang, sondern zum Rahmen des Formulars, auch
  bei einem Eingabefehler. Bearbeiten-Seiten kehren zum passenden Rahmen der
  Übersichtsseite zurück.
- **Verschlüsseltes Backup (AES-256):** In der Weboberfläche mit einem Passwort im
  Export-Formular (zweimal einzugeben) und beim Import. Über die API mit
  `GET /api/backup[/full]?encryption=aes-256` und dem Passwort im Header
  `X-Backup-Password`; derselbe Header entschlüsselt beim `POST /api/backup`. Ein Passwort
  in der Adresse lehnt die API ab. Angenommen wird es nur über HTTPS oder von diesem
  Rechner aus (`BACKUP_ENCRYPTION_REQUIRE_HTTPS`), mit mindestens 20 Zeichen
  (`BACKUP_PASSWORD_MIN_LENGTH`). Importe sind je Benutzer begrenzt
  (`BACKUP_IMPORT_ATTEMPTS_PER_MINUTE`, Standard 10). Neu sind das Cron-Skript
  `docker/backup/hv-backup.sh` für den Docker-Host, bei dem Token und Passwort in einer
  curl-Konfigurationsdatei stehen statt in `ps`, crontab oder Protokollen, und im
  Python-Client `backup_erstellen.py` und `backup_einspielen.py`.
- **Kundenaccounts mit gleicher Kundennummer:** Führt ein Rechnungssteller unter einer
  Kundennummer mehrere Accounts (z. B. „Fernwärme“ und „Betriebskostenabrechnung“),
  bleiben sie getrennt. Seeder, Python-Client (`issuer_account()`) und das Kopieren
  eines Rechnungsstellers in eine andere Gruppe erkennen einen Account jetzt an
  Kundennummer und Beschreibung. Bisher landete der zweite still im ersten, samt seinen
  Rechnungen. Hinweis: Wer die Beschreibung eines Accounts in der Oberfläche ändert,
  bekommt beim nächsten Import mit der alten Beschreibung einen neuen Account.
- **Steuerübersicht:** In den Werbungskosten steht die Summenspalte vor dem Januar.
- **Umbuchungen zugeklappt:** Auf der Seite einer Verwaltungsgruppe ist die Liste der
  Umbuchungen standardmäßig zugeklappt (mit Anzahl). Kehrt ein Formular zu ihr zurück,
  etwa nach dem Hochladen eines Belegs, öffnet sie sich von selbst.
- **Abgelaufene Mietverträge** sind auf der Seite eines Mieters ausgegraut, wie in der
  Mietvertragsliste und auf der Seite der Mieteinheit.
- **Fläche mit zwei Nachkommastellen** auf der Seite einer Mieteinheit (z. B. „72,50 m²“).
- **Belege** auch für Forderungen (Nachzahlung/Rückzahlung) und Umbuchungen – in
  Weboberfläche, API, Python-Client und Backup.
- **Aktueller Saldo:** Die Kontenliste einer Verwaltungsgruppe zeigt je Konto den Stand
  am Ende des heutigen Tages; spätere Buchungen zählen noch nicht.
- **Hauptkategorie nach ihren Unterkategorien angelegt:** Auch dann übernehmen die
  Unterkategorien ihre Abrechnungs- und Steuerrelevanz (z. B. im Seeder, wenn
  „Werbungskosten::Garten“ vor „Werbungskosten“ steht). Bisher blieben sie
  abrechnungsrelevant.
- **Kostenkategorien nach Herkunft:** Die Liste der Kostenkategorien ist in Abschnitte
  gegliedert, zuerst die systemweiten, dann je Gruppe.
- **Konto gebuchter Kosten:** Mit Kontensystem gehen die gebuchten Kostenzeilen einer
  Rechnung auf das angegebene Konto (`Konto` im Seed, `account_id` in der API), sonst auf
  das Defaultkonto – wie die Mietzahlungen. Bisher blieben geseedete und über die API
  gebuchte Kosten ohne Konto und fehlten im Kontostand.
- **Konto bei Kosten am Mietvertrag:** Auch eine Rechnung, die einem Mietvertrag
  zugeordnet ist, wird von einem Konto bezahlt (Weboberfläche, API, Seed); angerechnet
  wird sie weiter nur dem Mieter. Ohne Angabe gilt das Defaultkonto. Nur extern
  ermittelte Kosten erfasst man ohne Zahlung. Bisher brach ein `Konto` am Mietvertrag ab.
- **Miete nach Vertragsende:** Eine Mietzahlung, die erst nach dem Ende des Mietvertrags
  eingeht (z. B. die Miete eines Vorvertrags), bezahlt beim Buchen nach Zahlungsdatum
  (Seed `Zahlungen`, API `POST /api/leases/{id}/rent-payments/book`) die älteste offene
  Miete dieses Vertrags. Bisher blieb sie ohne Meldung ungebucht.
- **Forderungen im Kontostand:** Eine Forderung (Nachzahlung oder Rückzahlung aus der
  Betriebskostenabrechnung) hat jetzt ein Konto, ohne Angabe das Defaultkonto. Mit
  Buchungsdatum zählt sie an diesem Tag im Kontostand, in der Kontoübersicht und der
  Feinübersicht. Das Konto wählt man im Formular der Forderung, im Seed mit `Konto`, in
  der API mit `account_id` und im Python-Client mit `account=`. Bisher fehlten
  Forderungen in jedem Kontostand. Backups enthalten das Konto (Version 5); ältere
  bekommen beim Import das Defaultkonto.
- **Mehrere Mieten im selben Monat:** Ist der Monat einer Mietzahlung schon bezahlt
  (z. B. zwei Mieten am selben Tag), bezahlt sie die älteste offene Miete bis zum
  Zahlungsdatum. Bisher blieb die zweite Zahlung ohne Meldung ungebucht. Wo das nicht
  passt, lässt sich der Monat angeben: im Seed `Datum` + `Monat: 1.7.2023` (ein vollständiges Datum, es zählt sein Monat), in der API
  `payments` mit `month`, im Python-Client `(datum, "2023-07")`. Ein angegebener Monat
  ohne offene Miete ist ein Fehler. Die API antwortet je Zahlung in Anfragereihenfolge,
  auch bei doppelten Daten.
- **Leere Knoten in Jahresdateien:** Ein leerer Eintrag (z. B. `Verwaltungseinheit-1:`
  ohne Inhalt) in einer späteren Buchungsdatei löscht beim Seeden nicht mehr still die
  Einträge der früheren Dateien unter diesem Knoten.
- **Dateien beim Seeden:** Dokumente eines Mietvertrags (`Dateien`, Liste oder ein
  einzelner Pfad) und der Beleg einer Forderung (`Forderung`) werden hochgeladen; ein
  erneuter Lauf legt keine Kopien an. Dieselbe Logik nutzen Weboberfläche und API; die
  API liefert Mietvertragsdokumente unter `GET /api/lease-documents/{id}` aus, der
  Python-Client lädt sie mit `lease(…, documents=[…])` bzw. `lease_document()` hoch.
- **API vervollständigt (Konzept.md „## API“):**
  - **API-Tokens:** eigene Tokens auflisten, erstellen und löschen (nicht den gerade
    benutzten); der Administrator erstellt Tokens für jeden Benutzer
    (`POST /api/users/{user}/tokens`, im Python-Client `admin.token()`).
  - **Berechtigungen je Token:** Lesen, Schreiben (ändern, löschen, importieren) und
    Export (Backup herunterladen), im Profil per Checkbox oder mit `PUT /api/tokens/{id}`;
    dort lässt sich auch der Name ändern. Jeder Benutzer kann beliebig viele Tokens mit
    eigenem Namen und eigenen Berechtigungen haben. **Ein neuer Token hat keine
    Berechtigung** – vorhandene Tokens behalten alle, der Token einer Anmeldung mit
    Passwort hat alle. Fehlt eine, antwortet die API mit 403 und nennt sie.
  - **Softwareversion:** `GET /api/version` liest die Datei `VERSION`.
  - **Berichte:** Steuerübersicht, Kontoübersicht, Feinübersicht eines Kontos und nicht
    zugeordnete Buchungen als JSON – mit derselben Berechnung wie die Webseiten.
  - **Gruppen löschen**, in Web und API gleich: der Besitzer nur, wenn außer ihm niemand
    mehr Mitglied ist; der Administrator jede Gruppe; die persönliche Gruppe niemand.
    Bisher konnte der Besitzer auch Gruppen mit Mitgliedern löschen und der
    Administrator gar keine. Die Gruppenseite nennt den Grund, wenn es nicht geht.
- **Gruppen-Administration:** Admins einer Gruppe (und der Administrator) finden auf der
  Gruppenseite den Link „Administration“. Dort stehen die **leeren Kundenaccounts** –
  Accounts der Rechnungssteller dieser Gruppe, die keine Rechnung verwendet. Sie lassen
  sich einzeln oder alle auf einmal löschen; ein inzwischen verwendeter Account bleibt.
  Dasselbe über die API (`GET`/`DELETE /api/groups/{group}/unused-issuer-accounts`) und
  den Python-Client (`unused_issuer_accounts()`, `delete_unused_issuer_accounts()`, neue
  Ausgabe „gelöscht“). Neuer Index auf `invoices.invoice_issuer_account_id`.
- **Kontensystem beim API-Import:** `management_group(…, kontosystem_enabled=True)`
  schaltet das Kontensystem auch in einer schon vorhandenen Verwaltungsgruppe ein (nie
  aus). Bisher scheiterten danach die Konten mit einer leeren Fehlermeldung. Die API nennt
  jetzt den Grund („Kontensystem nicht aktiviert“), und der Python-Client zeigt bei
  Fehlern ohne Text den HTTP-Status, z. B. „404 Not Found“. Kundenaccounts erscheinen
  in der Ausgabe mit ihrer Beschreibung.
- **Konten und Verträge:** Kontensystem mit Umbuchungen, Wartungsverträge.
- **Kontensystem nach Konzept:** Startsaldo und Startdatum eines Kontos bilden seine
  Initialbuchung. Davor steht das Konto auf 0,00 €, und nichts kann früher gebucht werden;
  vorhandene Konten beginnen laut Migration an ihrer frühesten Buchung. Neu sind
  **Saldenbuchungen**: der Kontostand zu Tagesanfang oder -ende, die Buchungshöhe ergibt
  sich daraus; dazu eine Übersicht mit Anlegen, Bearbeiten, Löschen. Umbuchungen lassen
  sich bearbeiten und löschen. Die **Feinübersicht** je Konto zeigt jede Buchung eines
  Zeitraums mit laufendem Kontostand. Ausgaben und Mietzahlungen zählen in allen
  Kontoübersichten am Buchungsdatum statt am Periodendatum. In API
  (`start_date`, `PUT`/`DELETE /api/account-transfers/{id}`,
  `/api/accounts/{id}/balance-bookings`, `/api/balance-bookings/{id}`), Seeder
  (`Startdatum` Pflicht, `Umbuchungen` und `Salden` unter `Buchungen →
  Verwaltungsgruppe-*`), Python-Client (`account(…, start_date, initial_balance)`,
  `balance(…)`) und Backup.
- **Seeder ohne stilles Überspringen unter `Kategorien`:** Ein anderer Eintrag als
  `Kategorie-*` (etwa ein dorthin geratenes `Konto-*`) bricht den Seed mit Fehlermeldung ab. Jede
  Fehlermeldung des Seeders nennt am Ende, wo der Fehler steckt: Account mit Datei
  (Seed-Datei oder `From-File`), Verwaltungsgruppe samt Beschreibung und bei Buchungen
  die Buchungen-Dateien.
- **Beträge mit Tausenderpunkt beim Seeden:** „22.500,00 €“ oder „1.234.567“ werden
  vollständig gelesen; bisher wurde daraus still 22,50 € bzw. 1,23 €. Ein einzelner Punkt
  vor genau drei Ziffern („1.500“) ist mehrdeutig, und ein unlesbarer Betrag (etwa
  „12,50 EUR“ oder „1,234.56“) bricht den Seed mit Fundstelle ab, statt einen falschen
  Wert zu buchen. Das gilt für alle Beträge und Größen im Seed-YAML.
- **Übersichten:** offene Zahlungen, nicht zugeordnete Buchungen (Termine, deren
  Kostenzeilen nicht den Rechnungsbetrag ergeben), Ausgaben je Abrechnungszeitraum,
  Konten- und Steuerübersicht.
- **Statistik der Betriebskostenabrechnung:** je Abrechnungszeitraum für jede
  Verwaltungseinheit und die ganze Verwaltungsgruppe (aufklappbar, beim Öffnen
  nachgeladen). Gezeigt werden die abrechnungsrelevanten Ausgaben je Kategorie (ohne
  Rechnungen, die über die Betriebskostenabrechnung verrechnet werden), die
  gebuchten (Vorauszahlungen, Nach-/Rückzahlungen) und die offenen Forderungen je Mieter
  und Leerstand, die Differenz sowie die durchschnittlichen Betriebskosten je m² und
  Monat. API: `GET /api/management-units/{id}/billing-intervals/{id}/statistics` und
  `GET /api/management-groups/{id}/billing-intervals/{id}/statistics`.
- **Jahresabschluss:** je Verwaltungsgruppe und zusammengefasst je Benutzergruppe. Er
  zeigt Einnahmen und Ausgaben eines Jahres nach Geldfluss, die Ausgaben als
  Kategorienbaum (abrechnungsrelevante Kategorien unter „Betriebskosten“), jeweils mit
  eigener und kumulierter Summe. Mit Kontensystem kommen die Kontostände zu Jahresbeginn
  und -ende und ihre Veränderung dazu, abgeglichen mit der Differenz der Summen. API: `GET /api/management-groups/{id}/annual-statement`
  und `GET /api/groups/{id}/annual-statement`.
- **Kontoarten und Kredite:** Ein Konto ist ein Bankkonto, ein Kredit oder eine Einlage;
  Kontoübersicht und Jahresabschluss zeigen Zwischensummen je Art. Eine Rechnung kann
  ein Darlehenskonto haben: Der Anteil der Kategorien mit dem Merkmal „Tilgung“ wird
  ihm bei jeder Zahlung gutgeschrieben und zählt im Jahresabschluss nicht als Ausgabe,
  sondern unter „Tilgungen“. Externe Sondertilgungen (z. B. Tilgungszuschüsse) mindern
  die Restschuld ohne Gegenbuchung, mit Beleg. In Weboberfläche, API (`type`,
  `loan_account_id`, `is_loan_repayment`, `/api/accounts/{id}/external-repayments`),
  Seeder (`Art`, `Darlehenskonto`, `Sondertilgungen`), Python-Client
  (`account(…, account_type=…)`, `invoice(…, loan_account=…)`,
  `external_repayment()`) und Backup.
- **Kreditverlauf:** grafische, zeitliche Übersicht je Kredit (Feinübersicht) und über
  alle Kredite einer Verwaltungsgruppe (Detailbild, beim Aufklappen nachgeladen):
  Restschuld, Schuld ohne Tilgungen und deren Höchststand als markierte Linie. Das
  Diagramm ist ein auf dem Server gezeichnetes SVG ohne zusätzliche Bibliothek; die
  Farben kommen aus den Klassen `loan-chart-*` und folgen den Themes. API:
  `GET /api/accounts/{id}/loan-history`, `GET /api/management-groups/{id}/loan-history`.
- **Betriebskostenabrechnung:** als PDF mit frei gestaltbaren Vorlagen, mit Leerständen,
  Nachzahlungen und Erstattungen. Vorschau, PDF und ZIP (Weboberfläche und API)
  akzeptieren nur Abrechnungszeiträume der eigenen Verwaltungsgruppe; ein fremder
  Zeitraum ergibt 404.
- **Benutzer und Gruppen:** Benutzergruppen mit Rollen. Mieter, Rechnungssteller und
  eigene Kategorien gehören zur Gruppe der Verwaltungsgruppe, in der sie verwendet
  werden; Weboberfläche, API und Seeder lehnen eine Mischung ab, damit eine gemeinsame
  Gruppe keine Daten der persönlichen Gruppe sieht. Wechselt eine Verwaltungsgruppe die
  Gruppe, ziehen ihre Stammdaten mit um (mehrfach verwendete werden kopiert).
  Rechnungssteller lassen sich samt Kundenaccounts in eine andere Gruppe kopieren. Im
  Seed stehen sie dafür unter `Group-*`. Die Detailseiten von Mietern und
  Rechnungsstellern zeigen nur Mietverträge und Rechnungen, die man sehen darf.
  Abrechnungsintervall, Konto, Kundenaccount und Standardvorlage müssen zur
  Verwaltungsgruppe passen; eine fremde Id wird abgelehnt. Kategorienamen sind je Gruppe
  eindeutig.
- **Dateien geschützt:** Belege, Mietvertragsdokumente und Kopfbilder liegen nicht mehr
  öffentlich unter `/storage`, sondern werden nur an Berechtigte ausgeliefert; vorhandene
  Dateien zieht die Migration um.
- **Keine verwaisten Dateien:** Wird eine Gruppe, Verwaltungsgruppe, Verwaltungs- oder
  Mieteinheit, ein Mietvertrag, Konto, Rechnungssteller oder Benutzer gelöscht,
  verschwinden auch die Dateien der mitgelöschten Dokumente, Belege und Vorlagenbilder –
  erst nach dem Festschreiben und nur Dateien, die zu diesen Zeilen gehörten.
- **Bedienungsanleitung** mit Screenshots aus Beispieldaten (`php artisan docs:screenshots`).
- **Bilder in Abrechnungsvorlagen:** neben dem Kopfbild ein Fußbild (`$footerImage`) und
  beliebig viele weitere, benannte Bilder (`$images['name']`) – in Weboberfläche, API,
  Python-Client, Seeder (`Footer-Image`, `Images`) und Backup; beim Duplizieren und beim
  Gruppenwechsel werden sie mitkopiert.
- **Matrix-Theme durchgehend grün:** Menülinie, Links, Häkchen, Fokusrahmen, Kontrollkästchen,
  Markierung und Trennlinien waren dort noch blau bzw. grau.
- **Sprachauswahl** als Auswahlfeld mit Flaggen in der Menüleiste (auch im mobilen Menü).
- **Beträge in Rechnungen** einheitlich mit zwei Nachkommastellen – auch in den
  Eingabefeldern, die eine Eingabe wie `45.5` beim Verlassen zu `45.50` ergänzen.
- **Mieterliste** nach der Gruppe gegliedert, in der die Mieter angelegt sind.
- **Schneller auf schwacher Hardware:** SQLite läuft im WAL-Modus mit
  `synchronous=normal` (einstellbar über `DB_JOURNAL_MODE`, `DB_SYNCHRONOUS`,
  `DB_BUSY_TIMEOUT`). Jede ändernde Anfrage wird in einer Transaktion gespeichert;
  scheitert sie, bleibt nichts halb gespeichert. Die Übersichten von Verwaltungsgruppe,
  Verwaltungseinheit, Steuer und nicht zugeordneten Buchungen brauchen nur noch einen
  Bruchteil der Datenbankabfragen und schreiben beim Anzeigen nichts mehr. Der
  Python-Client fragt bereits geladene Listen nicht erneut ab.
- **Backup (Web und API):** Der Export enthält alle sichtbaren Daten, also jede Gruppe, in
  der man Mitglied ist. Der Import spielt alle Daten wieder ein; Mitglieder und Rollen
  nur für Gruppen, in denen man Admin war, und nur für vorhandene Konten. Die persönliche
  Gruppe wird nicht doppelt angelegt; ihre Daten kommen in die vorhandene. Konten legt nur
  das Gesamt-Backup des Administrators an – mit dem gesicherten Passwort-Hash, nie mit
  leerem Passwort; ohne passenden Hash bleibt das Konto bis „Passwort vergessen“ gesperrt.
- **Administrator:** Konto für `ADMIN_EMAIL` per `php artisan hv:admin` mit zufälligem
  Startpasswort, `--reset-password` als Notfallzugang. `php artisan db:seed` legt es
  genauso an und bricht ab, wenn es schon existiert; es entstehen keine Konten mit leerem
  oder bekanntem Passwort mehr, und die Anmeldung lehnt ein leeres Passwort ab. Auch beim
  erzwungenen Passwortwechsel ist das bisherige Passwort anzugeben. `php artisan
  hv:password <E-Mail>` setzt ein neues Startpasswort für ein beliebiges Konto. Die Adresse ist für
  Registrierung, Profil und API gesperrt.
- **Selbstregistrierung abschaltbar:** Mit `HV_REGISTRATION_ENABLED=false` antwortet
  `/register` mit 404, und die Startseite zeigt keinen Link mehr dorthin. Neue Benutzer
  legt dann nur der Administrator an (Weboberfläche und `POST /api/users`). Ohne die
  Einstellung bleibt die Registrierung wie bisher offen; ein unbekannter Wert bricht den
  Start mit einer Meldung ab.
- **REST-API:** mit OpenAPI-Dokumentation (`/api-docs`) und Python-Client für den
  Datenimport. Gemeinsame Gruppen legt der Anwender dort selbst an
  (`hv.group(..., create=True)`).
  `GET /api/user` liefert die persönliche Gruppe mit (`personal_group`), der Client liest
  sie mit `hv.personal_group()` aus, statt ihren Namen zu erraten.
- **Oberfläche:** Deutsch und Englisch, Themes.
- **Docker:** Image mit wählbarer Datenbank (SQLite, MySQL/MariaDB, PostgreSQL),
  veröffentlicht als `ghcr.io/theakki/hausverwaltung` für amd64 und arm64.
- **Versionskennung im Image:** Der Build auf GitHub setzt die Version der App
  (`/api/version`) und das Label `org.opencontainers.image.version` selbst – aus Tag und
  Bauzeitpunkt (`1.2.3+20261223T1030Z`), ohne Tag aus der Commit-ID
  (`0.0.0-ga1b2c3d+20261223T1030Z`).
- **Docker ohne root und gehärtet:** nginx, PHP-FPM und alle Befehle im Container laufen
  als `www-data`. nginx lauscht auf `0.0.0.0:8080` (einstellbar mit `PORT`, ab 1024),
  PHP-FPM nur auf `127.0.0.1`. `docker-compose.yml` setzt `no-new-privileges`,
  `cap_drop: ALL` und ein schreibgeschütztes Dateisystem. **Geändert gegenüber v0.0.1:**
  Der Port ist nur noch auf `127.0.0.1` freigegeben. Für Geräte im Heimnetz
  `APP_BIND=0.0.0.0` setzen, und eigene Compose-Dateien müssen auf Port 8080 statt 80
  im Container zeigen.
- **Hinter einem Reverse Proxy:** Mit `TRUSTED_PROXIES` (IP-Adressen oder Netze, im
  Docker-Betrieb `docker-gateway`) wertet die Anwendung `X-Forwarded-For` und
  `X-Forwarded-Proto` aus, `X-Forwarded-Host` nie. Die Login-Sperre gilt dann je Browser
  statt für alle gemeinsam, und HTTPS wird erkannt. `*` und `/0` werden abgelehnt.
  Docker bricht den Start ab, wenn `TRUSTED_PROXIES` ohne `APP_BIND=127.0.0.1` gesetzt
  ist. `.env.docker.example` enthält fertige Blöcke für den Betrieb im Heimnetz und
  öffentlich hinter Apache mit HTTPS. Die Vorlage für Apache liegt in
  `docker/apache/hausverwaltung-proxy.conf`.
- **Nur relative Links:** Links, Formulare, Weiterleitungen, Stylesheets und Skripte,
  Seitenlinks beim Blättern (auch `next_page_url` & Co. der API) und signierte Links
  beginnen mit `/` statt mit Schema, Host und Port. Dieselbe Installation funktioniert
  so unter jeder Adresse – `localhost`, Name oder IP des Servers, hinter einem Reverse
  Proxy, auch gleichzeitig. `back()` und das Rücksprungziel nach dem Login führen nie aus
  der Anwendung hinaus. **Geändert:** `APP_URL` ist optional und dient nur noch den Links
  in E-Mails; ohne `APP_URL` gibt es kein „Passwort vergessen“ (`/forgot-password` und
  `/reset-password` antworten mit 404, Passwörter setzt `hv:password` zurück). Eine
  unbrauchbare `APP_URL` (ohne `http://`/`https://`, mit Pfad) bricht den Start mit
  einer Meldung ab. `APP_FORCE_URL` entfällt.
- **GitHub Actions:** Tests bei jedem Pull Request; Versions-Tags bauen und
  veröffentlichen das Image automatisch.
