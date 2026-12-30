# Eigene Daten über die REST-API importieren

Mit diesem Script trägst du deine Daten in die Hausverwaltung ein, ohne jede Rechnung
einzeln im Web zu erfassen: Mieter, Häuser und Wohnungen, Mietverträge, Rechnungen samt
Beleg (PDF), Abbuchungen vom Kontoauszug und Mieteingänge.

Du beschreibst deine Daten in einer kleinen Python-Datei. Das Script spricht damit die
REST-API an. Die Anwendung rechnet dabei alles selbst aus, genauso wie beim Seeder:
- welche Termine eine wiederkehrende Rechnung hat,
- in welches Abrechnungsjahr ein Betrag gehört,
- welcher Monat mit einer Mietzahlung bezahlt wurde.

Außerdem erstellst du damit verschlüsselte Backups und spielst sie wieder ein (siehe
[Backup](#backup)).

Benötigt wird nur Python ab 3.10, keine zusätzlichen Pakete.

## Zwei Rollen

| Wer | Script | Aufgabe |
|---|---|---|
| Administrator | `admin_einrichten.py` | Benutzerkonten und gemeinsame Gruppen anlegen, Mitglieder zuordnen |
| Anwender | `daten_importieren.py` | die eigenen Daten importieren |

Nur der Administrator der Anwendung (die E-Mail-Adresse aus `ADMIN_EMAIL`) darf Benutzer
anlegen und Gruppen für andere Benutzer einrichten. Jeder Anwender importiert danach
seine eigenen Daten mit seinem eigenen Zugang.

## Anmelden

1. Im Web unter **Profil → API-Zugang** einen Token erzeugen und kopieren. Er wird nur
   einmal angezeigt. Ein neuer Token darf noch nichts: Hake in der Liste **Lesen** und
   **Schreiben** an und speichere – das braucht ein Import. **Export** braucht nur, wer
   das Backup herunterlädt. Lege je Script oder Gerät einen eigenen Token mit
   passendem Namen an.
2. Den Token als Umgebungsvariable setzen, nie in eine Datei schreiben:

   ```bash
   export HV_API_URL=https://hausverwaltung.example.org/api   # Standard: http://127.0.0.1:8000/api
   export HV_API_TOKEN=1|abc…
   ```

Alternativ gehen `HV_API_EMAIL` und `HV_API_PASSWORD`. Das Script meldet sich dann an
(dieser Token hat alle Berechtigungen) und widerruft ihn am Ende wieder. Fehlt einem Token
eine Berechtigung, meldet der Lauf z. B. „Diesem API-Token fehlt die Berechtigung
„Schreiben““. Nicht mehr benötigte Tokens widerrufst du im Profil.

## Erst prüfen, dann importieren

```bash
cd scripts/api-client
python3 daten_importieren.py beispiel/meine_daten.py --dry-run   # nur anzeigen, nichts ändern
python3 daten_importieren.py beispiel/meine_daten.py
```

Das Script kann beliebig oft laufen. Jeder Datensatz wird zuerst gesucht, und nur was fehlt,
wird angelegt. So ergänzt du später einfach neue Rechnungen oder Kontoauszüge in derselben
Datei und startest das Script erneut. Zum Schluss steht eine Zusammenfassung da:

```
Ergebnis: 3 angelegt, 18 vorhanden, 9 aktualisiert.
```

Hinweise (z. B. eine mögliche Dublette) stehen darunter; sie ändern den Exit-Code nicht.

- Exit-Code `0`: alles in Ordnung.
- Exit-Code `1`: einzelne Datensätze hatten Probleme. Sie werden mit der Meldung der API
  aufgelistet, die davon abhängigen Datensätze übersprungen. Daten korrigieren und erneut
  starten.
- Exit-Code `2`: keine Verbindung, kein Zugang oder Datendatei nicht lesbar.

Im Trockenlauf zählen Buchungen und Einstellungen (Abrechnungsschlüssel, Vermieter) immer
als „geplant“, weil erst der Server entscheidet, ob sich dadurch etwas ändert.

## Die Datendatei

Eine Datendatei für Anwender enthält eine Funktion `importieren(hv)`. Ein vollständiges
Beispiel mit erfundenen Daten steht in [beispiel/meine_daten.py](beispiel/meine_daten.py).
Die Feldnamen sind dieselben wie in der API-Dokumentation (`/api-docs` im Web).

```python
def importieren(hv):
    gruppe = hv.personal_group()
    meier = hv.tenant(gruppe, first_name="Maria", last_name="Meier", street="Musterstraße 1",
                      postal_code="01234", city="Musterstadt")
    stadtwerke = hv.invoice_issuer(gruppe, name="Stadtwerke Musterstadt", postal_code="01234", city="Musterstadt")

    haus = hv.management_group(gruppe, "Musterstraße 1")
    hv.billing_interval(haus, "2026-01-01", "2026-12-31")
    gebaeude = hv.management_unit(haus, "Musterstraße 1", "01234", "Musterstadt")
    eg = hv.rental_unit(gebaeude, "Wohnung", "EG links", size=62.5, is_relevant_for_billing=True)
    vertrag = hv.lease(eg, "2025-01-01", tenants=[meier], rent_adjustment_type="fixed", cold_rent=500.0)

    abschlag = hv.invoice(stadtwerke, haus, "2026-01-05", "monthly", amount=45.0,
                          recurrence_start="2026-01-05", recurrence_end="2026-12-05",
                          allocations=[("Wasserversorgung", 30.0), ("Entwässerung", 15.0)],
                          file="belege/stadtwerke-wasser-2026-01.pdf")
    hv.bookings(abschlag, [("2026-02-04", [("Wasserversorgung", 32.0), ("Entwässerung", 16.0)])])
    hv.rent_payments(vertrag, ["2025-12-30", "2026-02-01"])
```

### Was es gibt

| Aufruf | Bedeutung | Wiedererkannt an |
|---|---|---|
| `personal_group()` | deine persönliche Gruppe („Gruppe von <Name>“); ihr Name wird von der API gelesen, nicht erraten | – |
| `group(name, create=False)` | Gruppe, in der du Mitglied bist; mit `create=True` legst du sie selbst an, falls es sie noch nicht gibt | Name |
| `group_landlord(gruppe, …)` | Vermieter der Gruppe | – |
| `tenant(gruppe, …, documents=[…])` | Mieter, optional mit Dokumenten (Pfade relativ zur Datendatei). Weitere Angaben wie `iban`, `email` oder `mobile_phone` gelten auch für einen vorhandenen Mieter; was die Datendatei nicht nennt, bleibt | Name und Anschrift |
| `copy_tenant(mieter, gruppe, documents=False)` | Mieter in eine andere Gruppe kopieren, mit `documents=True` samt Dokumenten; ein gleicher Mieter dort wird verwendet und um fehlende Dokumente ergänzt | Name und Anschrift |
| `move_tenant(mieter, gruppe)` | Mieter samt Dokumenten in eine andere Gruppe verschieben; nur ohne Mietvertrag, sonst ein Problem im Bericht (dann `copy_tenant`) | – |
| `tenant_document(mieter, pfad)` | weiteres Dokument eines Mieters, z. B. eine Selbstauskunft; ein Dokument mit demselben Dateinamen wird nicht noch einmal hochgeladen | Dateiname |
| `invoice_issuer(gruppe, …)` | Rechnungssteller | Name, PLZ, Ort |
| `issuer_account(rechnungssteller, kundennummer, …)` | Kundenaccount, z. B. Strom und Wasser getrennt; unter derselben Kundennummer sind mehrere Accounts mit verschiedener `description` möglich (z. B. Fernwärme und Betriebskostenabrechnung) | Kundennummer und Beschreibung |
| `unused_issuer_accounts(gruppe)` | leere Kundenaccounts der Gruppe (von keiner Rechnung verwendet) als Liste; nur für Admins der Gruppe, liest auch im Trockenlauf | – |
| `delete_unused_issuer_accounts(gruppe, accounts=None)` | leere Kundenaccounts löschen – alle oder nur die übergebenen Einträge aus `unused_issuer_accounts()`; ein inzwischen verwendeter Account bleibt und erscheint als Problem; im Trockenlauf nur „geplant“ | – |
| `category(gruppe, name, …, is_loan_repayment=False)` | eigene Kategorie, Unterkategorie als `"Haupt::Unter"`; `is_loan_repayment=True` macht sie zur Tilgungskategorie (gilt beim Anlegen; eine Unterkategorie übernimmt die Schalter ihrer Hauptkategorie) | Name |
| `billing_template(gruppe, name, header_image=…, footer_image=…, images={"unterschrift": "dateien/u.png"}, content=…)` | Vorlage der Betriebskostenabrechnung mit Kopf-, Fußbild und weiteren Bildern (`$images['unterschrift']`); geänderte Texte werden beim nächsten Lauf übernommen, ein vorhandenes Kopf-/Fußbild bleibt, ein fehlendes wird ergänzt; weitere Bilder werden ergänzt bzw. bei anderem Dateinamen ersetzt | Name |
| `management_group(gruppe, beschreibung, kontosystem_enabled=False, variable_cost_forecast_mode=None, billing_start=None)` | Verwaltungsgruppe; mit `kontosystem_enabled=True` wird das Kontensystem auch in einer vorhandenen Gruppe eingeschaltet (ausgeschaltet wird es nie). Prognosemodus (`"last_booking"`, `"regression"`, `"none"`) und Abrechnungsbeginn (`"JJJJ-MM-TT"`) gelten, wenn angegeben, auch für eine vorhandene | Beschreibung |
| `management_group_landlord(vg, …)` | abweichender Vermieter der Verwaltungsgruppe | – |
| `billing_interval(vg, beginn, ende)` | Abrechnungsjahr; schließt an die vorhandenen an | Beginn und Ende |
| `account(vg, name, startdatum, startsaldo=0.0, …)` | Konto (Kontensystem); Startdatum und Startsaldo bilden die Initialbuchung – davor kann nichts gebucht werden; beide gelten auch für ein vorhandenes Konto. `account_type=` ist `ACCOUNT_BANK`, `ACCOUNT_LOAN` oder `ACCOUNT_CONTRIBUTION` (ohne Angabe beim Anlegen Bankkonto, bei einem vorhandenen unverändert) | Name |
| `allocation_key(vg, kategorie, schlüssel)` | Abrechnungsschlüssel: `person_count`, `area`, `individual`, `rental_unit` | – |
| `maintenance_contract(vg, name, art, anbieter, beginn, end_date=None)` | Wartungsvertrag, z. B. Heizungswartung; das Ende gilt auch für einen vorhandenen | Name, Art, Anbieter, Beginn |
| `management_unit(vg, straße, plz, ort)` | Haus | Anschrift |
| `rental_unit(haus, typ, beschreibung, …)` | Wohnung, Garage, Stellplatz | Typ und Beschreibung |
| `lease(einheit, beginn, tenants=[…] oder coupled_to=…, intervals=[…], documents=[…])` | Mietvertrag mit Mietintervallen und Dokumenten (Pfade relativ zur Datendatei) | Mieteinheit und Beginn |
| `lease_document(vertrag, pfad, description=None)` | weiteres Dokument eines Mietvertrags mit optionaler Beschreibung; ein weiteres Dokument mit demselben Dateinamen wird nicht noch einmal hochgeladen | Dateiname |
| `slot_document(vertrag, platzhalter, pfad)` | Datei in einen Platzhalter legen: `"DSGVO"`, `"Mietvertrag"`, `"Protokoll-Einzug"`, `"Protokoll-Auszug"`, `"Kaution-Einzug"`, `"Kaution-Auszug"` (oder der API-Wert, z. B. `"privacy"`); eine andere Datei ersetzt die bisherige | Dateiname im Platzhalter |
| `document_checks(vertrag, {"DSGVO": False, …})` | Checkbox „Prüfen“ je Platzhalter setzen; unveränderte senden nichts | – |
| `document_status(vertrag)` | Zustand aller Platzhalter (`present`, `missing`, `pending`, `unchecked`; ein gekoppelter Mietvertrag hat `coupled: true` und wird nie geprüft); liest auch im Trockenlauf | – |
| `document_warnings(gruppe, {"DSGVO": {"active": True, "warning_start": "Beginn Mietvertrag"}, …})` | Dokumenten-Warnung der Gruppe (nur Admins); Zeitpunkte: Erstellen, Mietvertrag hinterlegt, Beginn Mietvertrag, Ende Mietvertrag | – |
| `missing_documents()` | fehlende Dokumente aller sichtbaren Mietverträge, die ältesten zuerst | – |
| `settlement_claim(vertrag oder mieteinheit, abrechnungsjahr, datum, betrag, file=…, tags=[…], account=…)` | Nachzahlung (+) oder Erstattung (−), optional mit Beleg, Tags und Konto (ohne Angabe das Defaultkonto; mit `booking_date` zählt sie im Kontostand, ein anderes Konto bucht eine vorhandene um). Betrag und – wenn angegeben – `booking_date` und `notes` gelten auch für eine vorhandene; an einer Mieteinheit für Kosten des Leerstands | Abrechnungsjahr und Datum |
| `special_advance_payment(vertrag, abrechnungsjahr, datum, betrag, booking_date=…, notes=…, account=…, file=…)` | Sondervorauszahlung des Mieters (Betrag positiv), auf derselben Ebene wie eine Forderung; gebucht mindert sie das Ergebnis der Abrechnung. Betrag, Buchungsdatum, Notiz und Konto gelten auch für eine vorhandene | Abrechnungsjahr und Datum |
| `external_repayment(vg, kredit, datum, betrag, comment=None, file=None)` | Externe Sondertilgung eines Kredits (positiver Betrag, keine Gegenbuchung), optional mit Beleg; Kommentar und Beleg gelten auch für eine vorhandene | Konto, Datum, Betrag |
| `fixed_asset(vg, bezeichnung, anschaffung, kosten, useful_life_years=… oder depreciation_rate=…, type="movable", management_unit=…, invoice=…, disposal_date=…, disposal_type=…, notes=…)` | Anlagegut für die Abschreibung (AfA): beweglich mit Nutzungsdauer in Jahren oder Gebäude (`type="building"`, nur der Gebäudeanteil) mit AfA-Satz in Prozent – genau eines von beiden; Abgang `"sale"` oder `"scrapping"`. Alle übrigen Werte gelten auch für ein vorhandenes | Verwaltungsgruppe, Bezeichnung, Anschaffung, Rechnung |
| `transfer(vg, von_konto, nach_konto, datum, betrag, file=…)` | Umbuchung (positiver Betrag), optional mit Beleg | Konten, Datum, Betrag |
| `balance(vg, konto, datum, zeitpunkt, kontostand, notiz=None)` | Saldenbuchung: Kontostand zu Beginn (`"start"`) oder am Ende (`"end"`) des Tages, die Buchungshöhe berechnet die Anwendung; ein geänderter Kontostand oder eine geänderte Notiz wird übernommen | Konto, Datum, Zeitpunkt |
| `invoice(rechnungssteller, zuordnung, datum, wiederholung, …)` | Rechnung, siehe unten | Rechnungssteller, Zuordnung, Datum, Betrag, Beschreibung; geändert: Rechnungsnummer oder Betrag mit Rechnungs- bzw. Buchungsdatum (siehe „Geänderte Rechnungen“) |
| `series(rechnungssteller, zuordnung, wiederholung, beginn, [(kategorie, betrag)], recurrence_end=None, issuer_account=None, description=None)` | Serie: wiederkehrende Ausgabe mit eigener Rechnung je Termin (z. B. Jahresabo), siehe unten | Rechnungssteller, Zuordnung, Wiederholung, Beginn, Beschreibung |
| `bookings(rechnung, [(datum, betrag oder [(kategorie, betrag)])])` | tatsächliche Abbuchungen | – (erneut senden ändert nichts) |
| `tag(rechnung oder forderung, ["Heizung", …])` | Tags genau auf diese Namen setzen (leere Liste entfernt alle); unveränderte Tags senden nichts | – |
| `tags(gruppe=None, name=None)` | Tags der eigenen Gruppen mit der Zahl ihrer Rechnungen und Forderungen; liest auch im Trockenlauf | – |
| `delete_tag(gruppe, name)` | Tag gruppenweit löschen (nur Admins der Gruppe); ein fehlendes Tag wird „übersprungen“ | Name (Groß/klein egal) |
| `rent_payments(vertrag, [datum oder (datum, monat), …])` | eingegangene Mieten | – (erneut senden ändert nichts) |
| `move_management_group(vg, gruppe, default_billing_template=…)` | Verwaltungsgruppe in eine gemeinsame Gruppe verschieben und ihre Standardvorlage setzen; liegt sie schon dort, wird nur die Vorlage gesetzt | – |

### Rechnungen

- **Serie** (`series=`): Eine einmalige Rechnung kann zu einer Serie gehören, z. B. die
  Jahresrechnung eines Abos. Die Serie selbst ist keine Rechnung; sie projiziert die
  Ausgabe in die Zukunft. Jede Rechnung erfüllt einen Termin der Serie, für die übrigen
  Termine rechnet die Anwendung eine Prognose. Wiederholung der Serie: `"monthly"`,
  `"quarterly"` oder `"yearly"`; die Beträge der Aufteilung sind der Startwert, solange
  noch keine Rechnung dazugehört. Rechnung und Serie brauchen denselben
  Rechnungssteller und dieselbe Verwaltungsgruppe, sonst lehnt der Server ab:

  ```python
  karte = hv.series(bank, haus, "yearly", "2021-02-01", [("Kontoführungsgebühr", 6.00)],
                    description="Kartengebühr")
  hv.invoice(bank, haus, "2026-02-06", amount=6.00, allocations=[("Kontoführungsgebühr", None)],
             description="Kartengebühr 2026", series=karte)
  ```
- **Zuordnung:** Eine Rechnung gehört zu einer Verwaltungsgruppe, einem Haus, einer
  Mieteinheit oder einem Mietvertrag. Du übergibst den passenden Datensatz.
- **Aufteilung** (`allocations`): Liste von (Kategorie, Betrag). Fehlt der Betrag (`None`),
  gilt bei einer einzigen Kategorie der ganze Rechnungsbetrag, sonst 0. Der Betrag kommt
  dann mit den Abbuchungen, etwa bei Zins und Tilgung eines Kredits.
  - Die Summe muss dem Rechnungsbetrag entsprechen, außer bei `disable_amount_cap=True`.
- **Über die Betriebskostenabrechnung verrechnet** (`settled_via_billing`): Eine solche
  Rechnung wird nicht direkt beglichen und gilt nie als offen, bleibt aber buchbar. Der
  Schalter ist nur bei einer Rechnung an einem Mietvertrag erlaubt und dort ohne Angabe
  an; an anderer Stelle lehnt der Server ihn ab. Eine Angabe gilt auch für eine schon
  vorhandene Rechnung, z. B. `settled_via_billing=False` für eine Handwerkerrechnung, die
  du selbst bezahlst.
- **Tags** (`tags`): Liste von Namen oder Text mit Kommas, z. B. `tags=["Heizung",
  "Wartung 2026"]`. Ein neuer Name legt das Tag in der Gruppe der Verwaltungsgruppe an;
  Groß- und Kleinschreibung zählt nicht. Eine Angabe gilt auch für eine schon vorhandene
  Rechnung (genau diese Tags), ohne Angabe bleiben ihre Tags unverändert. Forderungen
  nehmen `tags` ebenso an. Ein Name hat höchstens 50 Zeichen und kein Komma.
- **Konto** (`account`, nur mit Kontensystem): Die Zahlungen der Rechnung (auch die
  automatische aus dem Buchungsdatum) gehen auf dieses Konto, ohne Angabe auf das
  Defaultkonto. Es gilt auch für spätere
  `bookings`; dort kannst du mit `account=` für einzelne Abbuchungen ein anderes Konto
  angeben. Ohne Kontensystem und bei einer Rechnung an einem Mietvertrag lehnt der
  Server ein Konto ab.
- **Darlehenskonto** (`loan_account`, nur mit Kontensystem): ein Konto der Art
  `ACCOUNT_LOAN`. Der Tilgungsanteil jeder Zahlung wird ihm gutgeschrieben. Es darf
  nicht das Zahlkonto sein; eine Angabe gilt auch für eine vorhandene Rechnung.
- **Wiederholung:**
  - `"once"` (einmalig) oder `"weekly"`, `"biweekly"`, `"monthly"`, `"quarterly"`, `"yearly"`.
  - Die Termine laufen von `recurrence_start` bis `recurrence_end`. Ohne Ende laufen sie
    bis zum Ende des Folgejahres.
  - Mit Ende bleibt die Rechnung im Abrechnungsjahr ihres Beginns. Ohne Ende kommt jeder
    Termin in das Jahr seines Datums.
  - `billing_interval=` heftet alle Termine an ein bestimmtes Abrechnungsjahr.
- **Betragsintervalle** (`segments`): wenn sich der Betrag ab einem Datum ändert, z. B.
  `[{"start_date": "2026-01-01", "end_date": "2026-06-30", "amount": 100}, {"start_date":
  "2026-07-01", "amount": 110}]`.
- **Händische Termine** (`periodicity="manual"`, `occurrences=[(datum, betrag), …]`):
  Termine mit eigenem Betrag, z. B. Abschläge nach Plan des Versorgers.
- **Genaue Kostenzeilen und Zahlungen** (`costs=`, `payments=`): So schreibt ein Export mit
  `php artisan export:python` die Rechnungen (siehe „Daten eines Kontos übertragen“).
  - `costs=[(termin, kategorie, betrag, abrechnungsjahr), …]`, optional mit Notiz und
    abweichender Zuordnung als 5. und 6. Wert, z. B. `("2026-01-05", "Wasser", 30.0, bi,
    None, vertrag)`.
  - `payments=[(termin, zahlungsdatum, betrag), …]`, optional mit Konto als 4. Wert; ohne
    Konto passt eine vorhandene Zahlung auf jedem Konto.
  - Die Anwendung rechnet dann nichts nach: keine eigenen Kostenzeilen, keine Prognose,
    keine Betragsprüfung. Ein erneuter Lauf setzt die Rechnung genau auf diese Zeilen
    (fehlende werden angelegt, übrige gelöscht). Zwei gleiche Rechnungen bleiben zwei
    Rechnungen, weil jede vorhandene nur einmal je Lauf verwendet wird.
- **Erneute Angabe:** Gibst du eine vorhandene Rechnung erneut mit neuer Laufzeit an,
  etwa nach einer Vertragsverlängerung, ergänzt das Script die fehlenden Termine.
- **Geänderte Rechnungen:** Korrigierst du in der Datendatei Datum, Betrag, Nummer oder
  Beschreibung einer schon importierten Rechnung, findet das Script sie trotzdem wieder,
  statt eine zweite anzulegen. Infrage kommen nur Rechnungen desselben Rechnungsstellers,
  derselben Zuordnung und Wiederholung, die in diesem Lauf noch keinem Eintrag zugeordnet
  sind:
  1. gleiche Rechnungsnummer – der Betrag darf abweichen;
  2. sonst gleicher Betrag und gleiches Rechnungsdatum;
  3. sonst gleicher Betrag und gleiches Buchungsdatum.

  Die abweichenden Angaben (Rechnungs- und Buchungsdatum, Nummer, Beschreibung, Betrag)
  werden übernommen; im Bericht steht z. B. „Rechnung angepasst: … (erkannt an
  Buchungsdatum: invoice_date)“. Bei einer einmaligen Rechnung mit einer Kostenzeile und
  nur der automatischen Zahlung ziehen beide mit. Ist sie aufgeteilt oder in Raten bezahlt,
  meldet der Bericht ein Problem – dann Kostenzeilen und Zahlungen in der Anwendung prüfen.
  Passen mehrere Rechnungen gleich gut (auch nach der Beschreibung), legt das Script eine
  neue an und gibt einen Hinweis „mögliche Dublette“. Mit `--dry-run` siehst du vorher,
  welche Rechnung woran erkannt würde.
- **Nur noch auf dem Server:** Nach dem Lauf listet der Bericht als Hinweis die Rechnungen
  der verwendeten Rechnungssteller, die keinem Eintrag der Datendatei zugeordnet wurden –
  meist eine veraltete Fassung oder eine Dublette. Gelöscht wird nichts.
- **Belege** (`file`): Pfad zu einer PDF-, Word- oder Bilddatei (bis 32 MB), relativ zur
  Datendatei, oder eine Liste solcher Pfade – eine Rechnung kann mehrere Belege haben,
  z. B. `file=["belege/rechnung.pdf", "belege/gutschrift.pdf"]`. Das Script lädt die
  Belege direkt nach dem Anlegen hoch. Ein Beleg mit demselben Dateinamen bleibt, eine
  Datei mit anderem Namen kommt als weiterer Beleg hinzu. `attach_file(datensatz, pfad)`
  hängt einen Beleg auch nachträglich an – an eine Rechnung, Forderung, Sondervorauszahlung oder Umbuchung.
  Forderungen, Sondervorauszahlungen und Umbuchungen nehmen ebenfalls `file` an, haben aber genau einen Beleg:
  dort ersetzt eine Datei mit anderem Namen den vorhandenen.
- **Abbuchungen** (`bookings`):
  - Jede Abbuchung ist eine Zahlung (Datum, Betrag, Konto) und gehört zum
    nächstgelegenen noch offenen Termin. Ein paar Tage früher oder später ist kein
    Problem. Beträge je Kategorie setzen die Aufteilung dieses Termins.
  - Danach passt die Anwendung die künftigen offenen Termine an, aber nur bei
    schwankenden Beträgen: Betragsprüfung aus oder mindestens zwei verschiedene gebuchte
    Beträge. Es gilt der Prognosemodus der Verwaltungsgruppe (letzter Betrag, Regression
    oder keine Prognose). Mit `refresh_forecast=False` bleiben sie unverändert.
  - Ein dritter Wert je Anteil heftet ihn an ein Abrechnungsjahr.
  - Bei einer einmaligen Rechnung sind Abbuchungen Zahlungen ohne Kategorie – nur
    `(datum, betrag)`, auch bei mehreren Kategorien: Ein nicht bezahlter Rest bleibt
    offen, mehr als der Rechnungsbetrag lehnt die Anwendung ab. Zahlungen von
    verschiedenen Konten gehen über je einen `bookings(…, account=…)`-Aufruf.

### Mieten

`rent_payments` bucht Mieteingänge nach ihrem Zahlungsdatum. Eine Zahlung kurz vor dem
Monatswechsel zählt für den Folgemonat. Maßgeblich ist der Tag des Mietbeginns, höchstens
15 Tage vorher. Ist dieser Monat schon bezahlt (z. B. zwei Mieten am selben Tag) oder der
Mietvertrag beendet (z. B. die nachträglich überwiesene Miete eines Vorvertrags), bezahlt
die Zahlung die älteste offene Miete dieses Vertrags bis zum Zahlungsdatum. Passt das
nicht, gibst du den Monat mit an: `(datum, "JJJJ-MM")`.

```python
hv.rent_payments(vertrag, ["2023-10-02", ("2023-10-02", "2023-07")])
```

Gibt es für ein Datum keine offene Miete, steht ein Hinweis im Bericht. Ein angegebener
Monat ohne offene Miete ist ein Fehler, dann wird keine der Zahlungen gebucht.

### Gemeinsame Gruppen

- **Anlegen:** Eine gemeinsame Gruppe legst du selbst an, mit
  `hv.group("Muster GbR", create=True)`. Du bist dann Besitzer und Admin. Ohne
  `create=True` muss die Gruppe schon existieren, z. B. vom Administrator
  eingerichtet. So erzeugt ein Tippfehler im Namen keine neue Gruppe.
- **Mitglieder:** Weitere Mitglieder trägt der Administrator ein (`admin.group(...)`)
  oder du selbst im Web unter **Gruppen**.
- **Stammdaten gehören zur Gruppe:** Mieter, Rechnungssteller und eigene Kategorien
  gehören zur selben Gruppe wie die Verwaltungsgruppe, in der du sie verwendest. Sonst
  sähen die Mitglieder der gemeinsamen Gruppe Daten deiner persönlichen Gruppe. Die API
  lehnt eine Mischung ab (422). Lege deshalb für eine gemeinsame Verwaltungsgruppe
  auch ihre Mieter, Rechnungssteller und Kategorien gleich in der gemeinsamen Gruppe
  an. Brauchst du einen Rechnungssteller in beiden Gruppen, legst du ihn in jeder
  Gruppe an. [beispiel/meine_daten.py](beispiel/meine_daten.py) zeigt das: Es holt
  zuerst die gemeinsame Gruppe und legt alles dort an.
- **Verschieben:** `move_management_group` nimmt Mieter, Rechnungssteller und eigene
  Kategorien mit. Was auch eine andere Verwaltungsgruppe verwendet, wird in die neue
  Gruppe kopiert. Ein späterer Lauf sucht Mieter und Rechnungssteller in der Gruppe, die
  du ihnen übergibst. Übergib danach also die gemeinsame Gruppe, sonst legt der Lauf sie
  in der alten Gruppe neu an.

## Für den Administrator

Der Token des Administrators braucht **Lesen** und **Schreiben**.

```bash
export HV_API_TOKEN=<Token des Administrators>
export HV_START_PASSWORD=<Startpasswort für neue Benutzer>   # sonst je Benutzer zufällig und einmal angezeigt
python3 admin_einrichten.py beispiel/admin_daten.py --dry-run
python3 admin_einrichten.py beispiel/admin_daten.py
```

Die Datendatei enthält eine Funktion `einrichten(admin)`, siehe
[beispiel/admin_daten.py](beispiel/admin_daten.py):

```python
def einrichten(admin):
    anna = admin.user("Anna Beispiel", "anna.beispiel@example.com")
    bert = admin.user("Bert Beispiel", "bert.beispiel@example.com")
    admin.group("Erbengemeinschaft Beispiel", owner=anna, members=[(bert, "user")])
```

- **Benutzer:** Jeder neue Benutzer bekommt automatisch seine Gruppe „Gruppe von <Name>“.
  Er sollte sein Startpasswort nach der ersten Anmeldung ändern.
- **API-Token für einen Benutzer:** `admin.token(anna, "Import")` erzeugt einen Token mit
  den Berechtigungen Lesen und Schreiben, mit dem Anna ihren Import ohne Passwort startet
  (`HV_API_TOKEN`); andere mit `abilities=["read", "export"]`. Der Token des
  Administrators muss die vergebenen Berechtigungen selbst haben. Er wird einmal ausgegeben
  und nirgends gespeichert – gib ihn sicher weiter. Standardmäßig nur für Benutzer, die im
  selben Lauf angelegt werden, damit ein wiederholter Lauf keine weiteren Tokens erzeugt;
  `force=True` erzeugt auch für einen vorhandenen Benutzer einen neuen. Anna sieht und
  widerruft ihre Tokens im Profil.
- **Rollen:** `"admin"` darf die Gruppe verwalten, `"user"` darf in ihr arbeiten,
  `"viewer"` darf nur lesen: Er sieht alle Daten der Gruppe, kann exportieren und
  Abrechnungen erstellen, aber nichts ändern – auch nicht mit einem Token, der `write`
  hat. Beispiel: `members=[(bert, "user"), (carla, "viewer")]`.

## Backup

Mit `backup_erstellen.py` lädst du ein Backup herunter, verschlüsselt mit AES-256 (lesbar
auch mit 7-Zip). `backup_einspielen.py` spielt es wieder ein:

```bash
python3 backup_erstellen.py ~/backups              # eigenes Backup, Name mit Datum
python3 backup_erstellen.py ~/backups --gesamt     # Gesamt-Backup (nur Administrator)
python3 backup_einspielen.py ~/backups/hausverwaltung-backup-JJJJ-MM-TT.zip
```

Zum Herunterladen braucht der Token die Berechtigung **Export**, zum Einspielen
**Schreiben**. Eine vorhandene Datei bleibt erhalten, außer mit `--ueberschreiben`.
Unverschlüsselt speichert das Script nur mit `--ohne-verschluesselung`.

Der Server erstellt das Backup im Hintergrund; das Script wartet, bis es fertig ist
(höchstens `--max-zeit` Sekunden, Standard 21600), lädt es herunter und löscht es danach
auf dem Server. Beim Einspielen lädt es das ZIP in Teilen mit Prüfsumme hoch (ein Teil
wird nach einem Netzfehler noch einmal gesendet) und wartet auf das Ergebnis:

```bash
python3 backup_einspielen.py backup.zip --ersetzen   # eigene Gruppen aus dem Backup ersetzen (mit Rückfrage)
python3 backup_einspielen.py backup.zip --ersetzen --ja   # ohne Rückfrage, z. B. in einem Skript
python3 backup_einspielen.py backup.zip --erneut     # dasselbe Backup noch einmal hinzufügen
```

Ohne `--ersetzen` fügt der Import hinzu. Ein schon einmal hinzugefügtes Backup lehnt der
Server ab (alle Daten entstünden doppelt); am Terminal fragt das Script dann nach, sonst
braucht es `--erneut`. Ein älterer Server ohne diese Endpunkte bekommt das Backup wie
früher in einem Stück (dort nur Hinzufügen).

**Das Backup-Passwort** nimmt das Script nie von der Kommandozeile (dort stünde es in
`ps` und in der Shell-History). Es kommt aus der ersten dieser Quellen:

| Quelle | Beispiel |
|---|---|
| `HV_BACKUP_PASSWORD_FILE` – Datei, die nur dir gehört (`chmod 600`) | `HV_BACKUP_PASSWORD_FILE=~/.config/hausverwaltung/backup-passwort` |
| systemd-Credential `hv-backup-password` | `LoadCredential=hv-backup-password:/etc/hausverwaltung/backup-passwort` |
| `HV_BACKUP_PASSWORD_COMMAND` – Befehl, der es ausgibt (ohne Shell ausgeführt) | `HV_BACKUP_PASSWORD_COMMAND="pass show hausverwaltung/backup"` |
| Eingabe am Terminal (verdeckt, beim Erstellen zweimal) | – |

Ein Zeilenumbruch am Ende der Datei oder der Ausgabe wird entfernt. Das Passwort geht
im Header `X-Backup-Password` zur API, nur über HTTPS oder an diesen Rechner
(`localhost`). Ein Backup ohne Verschlüsselung spielt das Script ohne Passwortabfrage ein.

Für einen Cronjob auf dem Server ohne Python gibt es
[docker/backup/hv-backup.sh](../../docker/backup/README.md) mit curl.

## Daten eines Kontos übertragen

Der Administrator des Servers exportiert alle Daten eines Kontos als Datendatei samt
Belegen, Dokumenten und Vorlagenbildern:

```bash
php artisan export:python anna@example.org --output=anna.zip              # alle Gruppen des Kontos
php artisan export:python anna@example.org --scope=admin --output=anna.zip  # persönliche und Admin-Gruppen
php artisan export:python anna@example.org --scope=personal > anna.zip      # nur die persönliche Gruppe
docker compose exec -T app php artisan export:python anna@example.org > anna.zip   # im Docker-Container
```

Das ZIP enthält den Ordner `hausverwaltung-daten/` mit `daten.py` (eine Funktion
`importieren(hv)` wie in diesem Kapitel) und den Unterordnern `belege/`, `dokumente/` und
`dateien/`. Die Datei hängt nicht am exportierten Konto: Die persönliche Gruppe wird zur
persönlichen Gruppe dessen, der importiert, gemeinsame Gruppen werden über ihren Namen
gefunden oder angelegt. So kannst du die Daten auf einen anderen Server oder in ein
anderes Konto übertragen:

```bash
unzip anna.zip -d ~/uebertrag
python3 daten_importieren.py ~/uebertrag/hausverwaltung-daten/daten.py --dry-run
python3 daten_importieren.py ~/uebertrag/hausverwaltung-daten/daten.py
```

Ein erneuter Lauf ändert nichts mehr. Nicht übertragen werden Mitglieder und Rollen der
Gruppen (das richtet der Administrator ein), Tags ohne Rechnung oder Forderung und
API-Tokens. Was der Export nicht vollständig schreiben konnte (etwa eine fehlende Datei
im Speicher), meldet er als „Hinweis“ auf der Fehlerausgabe und als Kommentar in
`daten.py`. Die Datei enthält persönliche Daten: Das ZIP ist nur für seinen Besitzer
lesbar (`chmod 600`).

## Eigene Daten ablegen

Lege deine Datendateien und Belege im Ordner `meine_daten/` ab. Er ist per `.gitignore`
ausgeschlossen und wird nie veröffentlicht. Passwörter und Tokens gehören nie in die
Datendateien.

## Tests

```bash
cd scripts/api-client
python3 -m unittest discover -s tests -t .
flake8 .
```
