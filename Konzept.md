# Hausverwaltung
Die Software dient zur Verwaltung von Immobilien. Ziel soll es sein die Kosten und Einnahmen für die Immobilien zu erfassen und fehlende Einnahmen zu tracken.
Es soll eine Betriebskostenabrechnung erstellt werden können. Die soll über ein Template modifiziert werden können.
Außerdem soll eine Übersicht erstellt werden können um die Steuerliche Abrechnung zu vereinfachen.
In Übersichten soll die Auslastung und der Cashflow dargestellt werden. Zu allen Ein- und Ausgaben sollen Rechnungen hinterlegt werden können.
Außerdem sollen auch Wartungsverträge wie zum Beispiel für die Rauchwarnanlage (RWA) oder Belüftungen etc. hinterlegt werden.

## Berechtigungsverwaltung

### Benutzer
Es können Benutzer angelegt werden. Die Benutzer können unterschiedlichen Gruppen zugeordnet werden.
Den unterschiedlichen Benutzern können unterschiedliche Rollen zugeordnet werden (Administrator in der Gruppe: Rolle „admin“, sonst „user“).
Ein Administrator kann Benutzer der Gruppe hinzufügen, Benutzer aus der Gruppe entfernen und andere Benutzer zum Administrator machen.
Ein Nutzer kann sich über die Registrierung selbst anlegen. Er braucht eine gültige E-Mail-Adresse (Groß-/Kleinschreibung wird vereinheitlicht) und einen Namen.
Beim Anlegen eines Benutzers wird automatisch eine Benutzergruppe erstellt („Gruppe von [Name]“) und der Benutzer als Besitzer (admin) dieser Gruppe zugeordnet.
Ein Benutzer kann sich nicht selbst löschen. Ein Benutzer kann keine anderen Benutzer löschen.

### Benutzergruppen
Jede Gruppe hat einen Namen, eine optionale Beschreibung und einen Besitzer (owner_id). Nur der Besitzer kann die Gruppe löschen.
Wird der Besitzer gelöscht, werden die zugehörigen Gruppen durch cascade gelöscht (oder es könnte künftig ein anderer Besitzer zugewiesen werden).
Wenn ein Benutzer eingeloggt ist, kann er Gruppen anlegen und (als Besitzer) löschen.
Die Zuordnung Benutzer–Gruppe erfolgt über die Pivot-Tabelle group_user mit Rolle (admin/user/viewer).
Des weiteren gibt es eine Berechtigung "viewer" die einen reinen Lesezugriff hat. Auch wenn der Benutzer einen Api-Schlüssel mit den schreibberechtigungen hat, dann sind diese auf die Gruppen in denen er nur "viewer" Berechtigung hat unwirksam. Ein Export oder Dokumentenerstellung ist möglich.

#### Administration
Jeder Administrator einer Gruppe bekommt eine Adminstrationsseite, in der er die Gruppe aufräumen kann oder Einstellungen machen kann.
##### Leere Accounts
Es wird eine Liste angezeigt, mit dem Accounts eines Rechnungsstellers aufgelistet werden können, die nicht in Buchungen verwendet werden.
Es können dann alle leeren Accounts auf einmal gelöscht werden oder jeder Account einzeln.


##### Überprüfung auf fehlende Dokumente
Für jeden Mietvertrag kann man unterschiedliche Dokumente hinterlegen, die zwingend erforderlich sind. Zum Beispiel: Mietvertrag, DSGVP Erklärung, Übergabeprotokolle (Siehe Mietvertrag)
Diese Überprufung kann für die einzelnen Kategorien systemweit ein- und Ausgeschalten werden. Außerdem kann für jede Kategorie konfiguriert werden, ab wann die Warnung erfolgt.

Folgende Auswahl für den Beginn der Warnung gibt es:
- Erstellen
- Mietvertrag hinterlegt
- Begin Mietvertrag
- Ende Mietvertrag

## Verwaltungsstruktur

### Verwaltungsgruppe
Die oberste Ebene ist die Verwaltungsgruppe. Sie hat eine Beschreibung und optional ein Abrechnungsintervall-Beginn (billing_start), wenn dies nicht der 1. Januar ist.
Eine Verwaltungsgruppe ist genau einer Benutzergruppe zugeordnet (user_group_id).
Die Verwaltungsgruppe dient dazu, z. B. die Pflege einer gemeinsamen Grünfläche zuzuordnen.
Beim Erstellen einer Verwaltungsgruppe soll automatisch ein Abrechnungsintervall erzeugt werden. Diese ist entweder der 1. Januar eines Jahres oder der billing_start.
Eine Verwaltungsgruppe kann auch eine Beschreibung haben.

### Verwaltungseinheit
Jede Verwaltungseinheit ist einer Verwaltungsgruppe zugeordnet. Die Verwaltungseinheit kann einzeln postalisch adressiert werden (z. B. ein Gebäude) und hat eine Adresse sowie eine Beschreibung.
Die Adresse solle einzelnde Felder wie Straße, Postleitzahl und Ort haben.

### Mieteinheit
Eine Mieteinheit wird einer Verwaltungseinheit zugeordnet. Die Mieteinheit kann eine Größe haben. Außerdem hat sie einen Typ z. B. Wohnung, Garage, Stellplatz.
Es ist hinterlegt, ob die Mieteinheit für die Abrechnung relevant ist (is_relevant_for_billing). Garagen/Stellplätze sind in der Regel für die Nebenkostenabrechnung nicht relevant.
Einer Mieteinheit kann eine Etage zugeordnet werden.

### Mieter
Ein Mieter hat einen Namen, Vornamen und eine Anschrift bestehend aus Straße, PLZ und Ort. Optional kann eine IBAN und BIC hinterlegt werden.
Außerdem kann zu jedem Mieter eine Handynummer und eine Email-Adresse angegeben werden. Optional kann auch ein Firmenname gespeichert werden.
Zu jeden Mieter können mehrzeilige Notizen schrieben werden.
Zu einen Mieter können mehrere Dateien hinzugefügt werden.
Ein Mieter lässt sich über die Oberfläche (Detailseite) und die REST-API in eine andere Gruppe kopieren, auf Wunsch mit seinen Dokumenten; ein gleicher Mieter (Name und Anschrift) in der Zielgruppe wird dabei wiederverwendet. Verschieben (Detailseite bzw. `POST /api/tenants/{id}/move`) geht nur, solange er keinem Mietvertrag zugeordnet ist; mit Mietvertrag ist auch die Gruppe im Bearbeiten-Formular und bei `PUT /api/tenants/{id}` gesperrt.

### Mietvertrag
Ein Mietvertrag ist einem Mieter und einer Mieteinheit zugeordnet. Er hat zwingend ein Startdatum; bei Kündigung ein Enddatum.
Die Art der Mietanpassung ist vermerkt: Fix (fixed), Staffelmiete (stepped) oder Indexmiete (indexed).
Zu einem Mietvertrag können Dateien (z. B. der Mietvertrag) hochgeladen werden (lease_documents). Mit anlegen eines neuen Mietvertrages wird automatisch ein neuer Mietintervall angelegt.
Das Startdatum des Mietintervalls ist der Beginn des Mietvertrages. Wird im Mietvertrag ein Enddatum gesetzt wird auch das Enddatum des Mietintervalls gesetzt.
Im Mietvertrag wird die vereinbarte Kaltmiete eingespeichert.
Mietverträge die einer Mieteinheit zugeordnet sind dürfen nicht überlappend sein.
In dem Mietvertrag wird hinterlegt wie hoch die Kation ist und wie sie hinterlegt ist.
Die Mindestlaufzeit ist auch hinterlegt und beträgt normalerweise 0 Monate.
Zu jedem Mietvertrag können Notizen eingegeben werden.
Ein Mietvertrag kann die Option "Vorvertrag" haben. In diesen Fall wird dieser für die Abrechnung nicht seperat mit harangezogen. Der Nachfolgende Vertrag wird somit um den Gültigkeitzeitraum verlängert und die Betriebskostenvorauszahlung angerechnet. 

#### Dokumente
Es sollen Dokumentenplatzhalter für unterschiedliche Dokumente reserviert werden. Wenn diese ab einen bestimmten Zeitpunkt nicht verfügbar sind, sprich keine Datei hinterlegt sind, dann erscheint dieser Mietvertrag mit dem Namen diesen Dokumentenplatzhalters in einer Liste. Innerhalb der Liste kann dann zu dem Mietvertrag gesprungen werden.

Die Einstellung, ob ein Dokumentenplatzhalter überprüft werden soll wird in jeder Gruppe definiert. Zusatzlich kann für jeden Platzhalter in jeden Mietvertrag die Überprüfung durch eine Checkbox geaktiviert werden.

| Platzhalter               | Warnung ab              | Standardmäßig in der Gruppe aktiviert |
| ------------------------- | ----------------------- | ------------------------------------- |
| DSGVO                     | Erstellen               | Nein                                  |
| Mietvertrag               | Begin Mietvertrag       | Ja                                    |
| Übergabeprotokoll Einzug  | Begin Mietvertrag       | Ja                                    |
| Übergabeprotokoll Auszug  | Ende Mietvertrag        | Ja                                    |
| Kautionbestätigung        | Mietvertrag hinterlegt  | Ja                                    |
| Kautionauszahlung         | Ende Mietvertrag        | Nein                                  |


Gekoppelte Mietverträge werden nicht berücksichtigt.

### Mietintervall
Zu jedem Mietvertrag gehören Mietintervalle mit Start- und Enddatum. Bei Beginn eines Abrechnungsintervalls bei Staffel- oder Indexmietverträgen kann ein neues Mietintervall begonnen werden.
Im aktuellen Mietintervall ist die gültige Miete und die Anzahl der Personen in der Mieteinheit gespeichert.
Mietintervall müssen auch händisch angelegt werden können. Wenn kein vorheriger Mietintervall existiert wird das Startdatum des Mietvertrages genommen.
Wenn Mietintervalle bereits bestehen werden die Daten aus den letzten Mietintervall kopiert. Beim neuen Mietintervall muss ein Startdatum gesetzt werden. Beim Anlegen des Mietintervalls wird beim vorherigen Mietintervall das Enddatum auf einen Tag vor dem Startdatum des aktuellen Mietintervalls gesetzt. Jeder Mietintervall muss mindestens einen Tag lang sein.
Ein Mietintervall muss bearbeitbar sein.
In dem Mietintervall müssen auch die Betriebskostenvorrausszahlungen aufgelistet werden.
Für den Mietintervall kann eine Notiz eingegeben werden.
Mietzahlungen müssen mit einen Buchungsdatum versehen werden um zum einen die steuerlichen Anforderungen nachzukommen, als auch offene Buchungen zu erkennen.
Das letzte Mietintervall pro Mieteinheit kann gelöscht werden.

### Abrechnungsintervall
Ein Abrechnungsintervall ist einer Verwaltungsgruppe zugeordnet und hat ein Start- und ein Enddatum (billing_intervals).
Mit dem Anlegen einer neuen Verwaltungsgruppe wird ein Abrechnungsintervall automatisch angelegt. Man kann auch manuell Abrechnungsintervalle anlegen. Allerdings muss überprüft werden, dass zwischen den Abrechnungsintervallen keine Lücken entstehen.
Abrechnungsintervalle können eine Beschreibung haben. Ein Abrechnungsintervall kann maximal ein Jahr dauern. Das Enddatum des Abrechungsintervall wird mit dem 31.12. des Startjahres initialisiert.

### Rechnung
Rechnungen können abgelegt werden mit Rechnungsbetrag, Rechnungsdatum, Rechnungsnummer, Buchungsdatum und Zuordnung zu einem Rechnungssteller.
Optional: Beschreibung, Datei-Upload (file_path), wirksamer Rechnungsbetrag (effective_amount) – z. B. Skonto oder Mahnkosten. Für die Betriebskostenabrechnung ist nur der wirksame (ggf. niedrigere) Betrag maßgeblich.
Eine Rechnung, die einem Mietvertrag zugeordnet ist, hat den Schalter "Wird über die Betriebskostenabrechnung verrechnet" (settled_via_billing). Eine solche Rechnung wird nicht direkt beglichen, sondern mit der Betriebskostenabrechnung verrechnet. Sie gilt deshalb nie als offen (Übersicht aller Rechnungen, API), bleibt aber buchbar, falls doch einmal Geld fließt. Der Schalter ist beim Anlegen vorbelegt und kann jederzeit abgeschaltet werden – z. B. für eine Handwerkerrechnung, die der Vermieter selbst bezahlt. Für Rechnungen an einer Verwaltungsgruppe, Verwaltungseinheit oder Mieteinheit ist der Schalter nicht erlaubt: Das sind echte Ausgaben, die nicht unbemerkt aus den offenen Rechnungen verschwinden dürfen.
Die Rechnungen können auch Sammelrechnungen für regelmäßige Abbuchungen sein. Diese Abbuchungen können sowohl im Betrag gleich wie auch unterschiedlich sein. Die Periodizität kann angegeben werden: einmalig (Standard), monatlich, quartalsweise, jährlich oder händisch. Bei monatlich, quartalsweise und jährlich werden Start und Ende der Wiederholung erfasst. Bei händisch können beliebig viele Termine mit jeweils zugehörigem Betrag angegeben werden; der Rechnungsbetrag ergibt sich aus der Summe dieser Beträge.
Der Defaultwert ist „einmalig“. Die Felder für Periodizität (Start/Ende bzw. Termine und Beträge) werden abhängig von der gewählten Periodizität ein- oder ausgeblendet.
Für jede Abbuchung müssen die entsprechenden Kostenpunkte angelegt werden. Für die Zuordnung des Abrechnungsintervalls gilt: Wenn ein Enddatum gesetzt ist, dann werden alle Abbuchungen dieser Rechnung dem ursprünglichen Abrechnungsintervall zugeordnet (dem, das beim Start der Wiederholung aktuell war) – auch wenn eine einzelne Abbuchung rein rechnerisch in ein späteres Kalenderjahr fällt, wird dafür kein neues Abrechnungsintervall angelegt. Wenn kein Enddatum gesetzt ist, wird für das Abrechnungsintervall stattdessen das Datum der jeweils geplanten Abbuchung herangezogen; ragt eine unbefristete Rechnung (z. B. ein Kredit) so in ein neues Kalenderjahr hinein, für das noch kein Abrechnungsintervall existiert, wird eines automatisch angefügt.

Der Rechnungsbetrag kann unterschiedlichen Schlüsseln zugeteilt werden. So besteht zum Beispiel eine Abbuchung für einen Kredit aus Zins und Tilgung.
Jede Kategorie kommt in einer Aufteilung höchstens einmal vor (je Termin gibt es eine Kostenzeile je Kategorie). Nennt eine Aufteilung dieselbe Kategorie zweimal, lehnen REST-API und Seeder sie mit einem Fehler ab, statt den zweiten Anteil zu verwerfen; die Beträge sind dann zu einem Anteil zusammenzufassen. Ausnahme: Eine Abbuchung darf eine Kategorie auf verschiedene Abrechnungsintervalle aufteilen, wenn jeder Anteil sein Abrechnungsintervall ausdrücklich nennt. Gemeinsame Regel: `CostAllocation::assertDistinctCategories()`.
Bei regelmäßigen Abbuchungen müssen die Buchungsdaten trotzdem eingetragen werden, um eine Zahlung als geschehen zu markieren.
Bei den unterschiedlichen Buchungen muss es möglich sein einen anderen Verteilungsschlüssel mit anzugeben, da zum Beispiel bei einen Annuitätendarlehen sich das Verhältniss zwischen Zins und Tilgung ändert.
Es muss auch möglich sein, dass bei einer regelmäßigen Buchungen der Betrag modifiziert werden muss. Da zum Beispiel eine Tilgung eines Kredits die Zinslast senkt.

Es muss möglich sein eine Rechnung in zu splitten. Das Splitten muss auch auf unterschliedliche Abrechnungsintervalle sein.

#### Zahlungen
Zahlung und Zuordnung sind getrennt – zwei Betrachtungswinkel auf dieselbe Rechnung:
- Die **Zuordnung** (Kostenzeilen, "### Kosten") sagt, wofür der Betrag eines Termins anfällt: Kategorie, Betrag, Periode, Abrechnungsintervall und Zuordnungsebene. Eine Kostenzeile hat kein Buchungsdatum und kein Konto.
- Eine **Zahlung** (invoice_payments) sagt, wann und woher Geld geflossen ist: Zahlungsdatum, Betrag und – mit aktivem Kontensystem – das Konto. Eine Zahlung hat keine Kategorie.
Eine Rechnung kann beliebig viele Zahlungen haben, z. B. eine Teilzahlung von einem Gesellschafterkonto und den Rest vom Geschäftskonto.

Termine: Eine einmalige Rechnung hat genau einen Termin (alle ihre Kostenzeilen). Bei einer wiederkehrenden oder händischen Rechnung ist jeder Termin das Periodendatum seiner Kostenzeilen; jede Zahlung gehört zu genau einem Termin. Ohne ausdrückliche Angabe (Seeder, API) gehört eine Zahlung zum Termin, der ihrem Zahlungsdatum am nächsten liegt; in der Weboberfläche ist der älteste noch offene Termin vorbelegt und änderbar.
Fälliger Betrag eines Termins ist die Summe seiner Kostenzeilen. Ein Termin ist bezahlt, wenn die Summe seiner Zahlungen den fälligen Betrag erreicht (bei einer Gutschrift/Rückzahlung mit negativem Vorzeichen); sonst bleibt der Rest offen. Mehr als der fällige Betrag ist ein Fehler, außer die Betragsüberprüfung ist abgeschaltet. Dieselbe Zahlung (Termin, Datum, Betrag, Konto) erneut zu erfassen ändert nichts.
Das Buchungsdatum einer einmaligen Rechnung ist eine Abkürzung für "vollständig bezahlt an diesem Tag": Hat die Rechnung noch keine andere Zahlung, entsteht daraus eine Zahlung über den fälligen Betrag auf das Konto der Rechnung (ohne Angabe das Defaultkonto). Weitere Teilzahlungen ersetzen diese automatische Zahlung; das Buchungsdatum der Rechnung selbst bleibt unverändert.
Bei einer wiederkehrenden Rechnung kann eine Abbuchung zusätzlich die Aufteilung ihres Termins ändern (z. B. Zins und Tilgung eines Kredits): dann werden die Kostenzeilen des Termins auf die echten Beträge gesetzt und eine Zahlung über die Summe erfasst.
Auswertungen, die beides brauchen (Steuerübersicht, gebuchte Ausgaben je Kategorie und Monat, Buchungsübersicht der Betriebskostenabrechnung), legen jede Zahlung rechnerisch im Verhältnis der Kostenzeilen ihres Termins auf die Kategorien um; gespeichert wird diese Umlage nicht.
Wird die letzte Kostenzeile eines Termins gelöscht (oder ergeben seine Kostenzeilen zusammen 0), bleiben seine Zahlungen erhalten und warten auf eine neue Zuordnung: Sie sind "Zahlungen ohne Kategorie". Sie stehen weiter im Kontenbuch, fehlen aber in den Auswertungen nach Kategorie, bis der Termin wieder Kostenzeilen hat oder die Zahlung einem anderen Termin zugeordnet wird. Die Rechnungsseite weist darauf hin, und "Nicht zugeordnete Buchungen" listet alle solchen Zahlungen. Eine Zahlung ohne Kategorie lässt sich weiter ändern (ohne Angabe eines Termins bleibt sie bei ihrem) und blockiert keine Zahlungen an anderen Terminen.

Eine Rechnung lässt sich mit Schreibrecht löschen (Rechnungsseite "Rechnung löschen" mit Rückfrage, REST-API `DELETE /api/invoices/{id}`). Mit ihr verschwinden ihre Kostenzeilen, Zahlungen und Belege; ein Anlagegut mit der Rechnung als Beleg bleibt erhalten und verliert nur den Verweis.

#### Rechnungen finden
Es gibt einen Suchdialog in dem man nach Rechnungen suchen kann. Suchkritieren sind dabei:
a) Rechnungssteller (und deren Accounts)
b) Rechnungsdatum über Zeitraum
c) Betrag/ -sbereich
d) Kategorie
e) Beschreibung
f) Buchungsdatum / Buchungsbereich
g) Rechnung vorhanden / Nicht vorhanden
h) Rechnungsnummer

Alle Suchkriterien können "ODER" bzw. "UND" verknüpft werden.
Eine Suche umfasst immer auch erledigte Rechnungen (komplett gebucht oder über die Betriebskostenabrechnung verrechnet); ohne Suche blendet die Übersicht sie wie bisher aus.

#### Tags
Rechnungen können mit beliebig vielen Tags versehen werden. Diese Tags können auch gelöscht werden.
Wir an eine Rechnung mit einen Tag versehen, welches nicht existiert, dann wird das Tag neu erstellt.
Die Sichtbarkeit des Tag ist pro Gruppe.

#### Serie
Eine Serie beschreibt eine wiederkehrende Ausgabe, für die es zu jedem Termin eine eigene, echte Rechnung gibt – zum Beispiel ein Jahresabo, eine Kartengebühr oder eine Jahresabrechnung. Die Serie selbst ist keine Rechnung: Sie hat keinen Beleg, keine Rechnungsnummer, kein Rechnungs- und kein Buchungsdatum, kein Konto und wird nie gebucht. Sie dient nur dazu, die Ausgabe in die Zukunft zu projizieren (Prognose). Damit man sie nicht mit einer Rechnung verwechselt, wird sie getrennt von den Rechnungen geführt und erscheint weder in der Übersicht aller Rechnungen noch in der Rechnungssuche, bei den offenen Zahlungen, den nicht zugeordneten Buchungen oder der Überprüfung auf fehlende Dokumente.

Eine Serie hat einen Rechnungssteller, optional einen Kundenaccount dieses Rechnungsstellers, eine Zuordnung (Verwaltungsgruppe, Verwaltungseinheit, Mieteinheit oder Mietvertrag), eine Beschreibung, eine Periodizität (monatlich, quartalsweise oder jährlich), einen Beginn und optional ein Ende. Außerdem hat sie eine Aufteilung auf eine oder mehrere Kostenkategorien mit je einem Betrag. Die Summe dieser Beträge ist der Startwert der Prognose, solange noch keine Rechnung zur Serie gehört; die Beträge bestimmen außerdem, in welchem Verhältnis eine Prognose auf die Kategorien verteilt wird (ist ihre Summe 0, zu gleichen Teilen).

Eine einmalige Rechnung kann auf eine Serie verweisen („gehört zu Serie“). Die Rechnung definiert dabei alles selbst – Betrag, Datum, Beleg, Kategorien und Abrechnungsintervall werden wie bei jeder anderen Rechnung bestimmt; der Verweis ändert daran nichts. Rechnung und Serie müssen denselben Rechnungssteller haben und zur selben Verwaltungsgruppe gehören, der Kundenaccount darf abweichen (z. B. nach einem Wechsel der Kundennummer). Wiederkehrende und händische Rechnungen können nicht zu einer Serie gehören.

Termine: Die Serie hat ab ihrem Beginn je Periode einen Termin bis zu ihrem Ende bzw. – ohne Ende – bis zum Prognosehorizont (siehe unten). Jeder Termin gehört zum Abrechnungsintervall seines eigenen Datums; fehlt dieses, wird es angefügt.

Erfüllung: Jede zugehörige Rechnung erfüllt einen Termin, und zwar den frühesten noch nicht erfüllten Termin im Abrechnungsintervall ihrer ersten Kostenzeile. So erfüllt z. B. eine Jahresabrechnung für 2024, die erst im Februar 2025 kommt, aber auf das Abrechnungsintervall 2024 gebucht ist, den Termin 2024. Eine Rechnung ohne Kostenzeile erfüllt keinen Termin; gibt es in einem Abrechnungsintervall mehr Rechnungen als Termine, bleiben die übrigen ohne Termin.

Prognose: Für jeden nicht erfüllten Termin – auch für einen früheren, zu dem keine Rechnung erfasst ist – wird eine offene Kostenzeile (Prognose) je Kategorie der Aufteilung angelegt. Ihr Betrag folgt dem Prognosemodus der Verwaltungsgruppe, berechnet aus den wirksamen Beträgen der zugehörigen Rechnungen: „letzte Buchung“ nimmt den Betrag der zuletzt fälligen Rechnung, „Regression“ die am besten passende Ausgleichsfunktion (mit weniger als zwei Rechnungen den letzten Betrag), „keine“ legt keine Prognose an. Ohne zugehörige Rechnung gilt der Startwert; ist auch dieser 0, gibt es keine Prognose. Der Betrag wird im Verhältnis der Aufteilung auf die Kategorien verteilt. Die Prognose erscheint wie die offenen Termine einer wiederkehrenden Rechnung in den prognostizierten Ausgaben und in der Übersicht aller Buchungen.

Die Prognose wird neu berechnet, wenn sich die Serie, eine zugehörige Rechnung (auch ihre Kostenzeilen oder der Verweis) oder der Prognosemodus der Verwaltungsgruppe ändert oder eine zugehörige Rechnung gelöscht wird. Wird eine Serie gelöscht, entfällt ihre Prognose; die zugehörigen Rechnungen bleiben erhalten und verlieren nur den Verweis.

Im Detailbild der Serie werden ihre Termine mit der erfüllenden Rechnung bzw. dem Prognosebetrag angezeigt, im Detailbild einer Rechnung ihre Serie. Serien sind in der Weboberfläche und über die REST-API pflegbar, sichtbar ist eine Serie wie eine Rechnung über ihre Zuordnung. Sie wird mit der Verwaltungsgruppe gesichert, wiederhergestellt und beim Wechsel der Benutzergruppe mitgenommen.

Prognosehorizont: Unbefristete wiederkehrende Rechnungen und Serien werden bis zum Ende des Jahres prognostiziert, das die eingestellte Anzahl an Jahren nach dem aktuellen liegt. Die Anzahl ist konfigurierbar (Umgebungsvariable `INVOICE_FORECAST_HORIZON_YEARS`, Standard 1, erlaubt 0 bis 10).



### Rechnungssteller
Der Rechnungssteller wird mit Name oder Firmennamen erstellt, optional mit Anrede ("Herr", "Frau"), Vornamen, Adresse (Straße, PLZ und Ort), Firmennamen, E-Mail, Telefnummer, Mobilfunk und Kommentar hinterlegt.
Optional sind außerdem IBAN und BIC.
Die Felder für die Straße, PLZ und den Ort sind seperat zu speichern.

Für jeden Rechnungssteller wird automatisch ein Kundenaccount festgelegt. In dem kann eine Beschreibung und die Kundennummer hinterlegt werden.
So ist es zum Beispiel möglich bei einen Versorger unterschiedliche Accounts für Strom, Wasser, Fernwäre oder sonstiges zu haben.
Unter einen Rechnungssteller können mehrere Accounts angelegt werden.

### Vermieter
Zu jeder Gruppe muss ein Vermieter angegeben werden. Dieser wird u.a. für die Betriebskostenabrechnung verwendet.
Eine Verwaltungsgruppe kann diese Vermieterinformationen für diese Verwaltungsgruppe überschreibem.
Diese Informationen müssen im Template zur Verfügung stehen. Wenn dem Account ein Vermieter zugeordnet ist, dann werden diese Informationen der persönlichen Gruppe zugewiesen.

### Kosten
Zu jeder Verwaltungsgruppe, Verwaltungseinheit oder Mieteinheit können für ein Abrechnungsintervall Kosten gebucht werden. Die Kosten haben Kategorien.
Die Kategorien sind initial angelegt (CostCategorySeeder): „Öffentliche Lasten“, „Wasserversorgung“, „Entwässerung“, „Heizkosten“, „Warmwasser“, „Wärmekosten“, „Personen- oder Lastaufzug“, „Straßenreinigung & Müllbeseitigung“, „Gebäudereinigung & Ungezieferbekämpfung“, „Gartenpflege“, „Beleuchtung“, „Schornsteinreinigung“, „Sach- und Haftpflichtversicherung“, „Hauswart“, „Gemeinschaftsantenne, Breitbandnetz, Glasfaser“, „Wäschepflege“, „Sonstige Betriebskosten“. Den Kategorien ist zugewiesen, ob sie für die Betriebskostenabrechnung relevant sind (is_relevant_for_billing).

Ein Kostenpunkt (costs) wird optional einer Rechnung zugeordnet; der Betrag wird gespeichert. Die Summe der Kostenbeträge pro Rechnung soll den (wirksamen) Rechnungsbetrag nicht übersteigen. Ein Kostenpunkt ist reine Zuordnung – ob und wann er bezahlt ist, ergibt sich aus den Zahlungen seines Termins (siehe "#### Zahlungen").

Pro Verwaltungsgruppe und Kategorie kann ein Abrechnungsschlüssel (allocation_key) definiert werden: z. B. person_count, area, individual. Dies erfolgt in der Tabelle management_group_cost_category. Innerhalb einer Verwaltungsgruppe ist pro Kategorie der Abrechnungsschlüssel einheitlich; verschiedene Verwaltungsgruppen können pro Kategorie unterschiedliche Schlüssel haben. Kategorien, die nicht abrechnungsrelevant sind brauchen keinen Abrechnungsschlüssel.
Zusätzlich gibt es den Abrechnungsschlüssel Mieteinheit. Damit werden die Ausgaben entsprechend der abrechnungsrelevanten Mieteinheiten dieser Verwaltungsebene aufgeteilt. Die Anzahl der abrechnungsrelevanten Mieteinheiten für die Verwaltungsgruppe und die Verwaltungseinheit müssen im Template verfügbar sein.

Zu den genannten Kategorien ist es möglich auch Unterkategorien anzulegen. Diese Subkategorie wird dann durch ein "::" von der Überkategorie getrennt. Die Schachteltiefe ist prinzipiell unbegrenzt. Ob eine Unterkategorie abrechnungsrelevant bzw. steuerrelevant ist bestimmt die Hauptkategorie.

### Kostenzuweisung
Wenn eine Kategorie die Abrechnungsart "Individuell" hat, können auch einem Mietvertrag Kostenpunkte zugewiesen werden. Die Zuordnung zum Mietvertrag bestimmt nur, wem die Kosten in der Betriebskostenabrechnung angerechnet werden. Für die Zahlungen gilt dasselbe wie bei jeder anderen Zuordnung: Sie gehen auf das gewählte Konto, ohne Angabe auf das Defaultkonto. Kosten, die nur extern ermittelt wurden (z. B. der Anteil eines Mieters aus einer Heizkostenabrechnung, deren Rechnung schon auf anderer Ebene bezahlt ist), erfasst man ohne Zahlung, also ohne Buchungsdatum. Sie erscheinen dann in keinem Kontostand.

## Rechnungsstruktur
### Kontensystem
In den Accounteinstellungen kann die Option "Kontensystem" aktiviert werden. Standardmäßig ist diese deaktiviert.
Wenn dieses Kontensystem deaktiviert ist soll an keiner anderen Stelle Anzeichen dieses Kontosystems erkennbar sein.

### Aktives Kontensystem
Alle Aussagen in diesen Kapitel beziehen sich auf ein aktives Kontosystems
Wenn das Kontosystems aktiv ist sollen unterschiedliche Konten angelegt werden können. Beim Anlegen kann ein buchungsneutraler Initalwert angegeben werden.
Ein Konto soll als das Defaultkonto markiert werden können. Wenn das erste Konto dieser Verwaltung erstellt wird soll die Option "Defaultkonto" angewählt sein.
Zwischen den Konten kann buchungsneutral Geld verschoben werden. Dieser Buchung kann ein Kommentar angefügt werden.

Jedes Konto hat eine Kontoart: "Bankkonto" (Standard), "Kredit" oder "Einlage". Die Kontoart gruppiert die Konten in der Kontoübersicht und im Jahresabschluss (Zwischensummen je Art, sobald es mehr als eine Art gibt). Ein Kredit führt die Restschuld als negativen Kontostand. Es kann mehrere Kreditkonten geben. Ein Kredit, auf den eine Rechnung (Darlehenskonto) oder eine externe Sondertilgung verweist, behält seine Art.

Eine Rechnung kann ein Darlehenskonto haben (ein Kredit derselben Verwaltungsgruppe). Von jeder Zahlung der Rechnung wird der Anteil der Kategorien mit dem Merkmal "Tilgung" am Zahlungsdatum dem Darlehenskonto gutgeschrieben; die Zahlung selbst geht wie immer vom Zahlkonto ab. Keine Zahlung der Rechnung darf vom Darlehenskonto selbst abgehen oder vor seinem Startdatum liegen. Ein Kredit ohne Rechnungen mit Darlehenskonto bleibt ein gewöhnliches Konto, das z. B. über Saldenbuchungen gepflegt wird.

Eine Rechnung kann aus mehreren Konten bezahlt werden, wobei im allgemeinen nur ein Konto benutzt wird: Jede Zahlung (siehe "#### Zahlungen") hat ihr eigenes Konto, das bei der Zahlung ausgewählt wird (ohne Angabe das Konto der Rechnung bzw. das Defaultkonto).

Auch eine Forderung (Betriebskostennachzahlung bzw. -rückzahlung) hat ein Konto, ohne Angabe das Defaultkonto. Mit Buchungsdatum zählt sie an diesem Tag im Kontostand: eine Nachzahlung als Eingang, eine Rückzahlung als Ausgang. Ohne Buchungsdatum ist sie noch offen und zählt nicht. Ein angegebenes Konto gehört zur Verwaltungsgruppe, und gebucht wird nicht vor seinem Startdatum. Liegt das Buchungsdatum vor dem Startdatum des Defaultkontos, bleibt eine Forderung ohne angegebenes Konto ohne Konto (z. B. beim Import eines älteren Backups).

Eine Sondervorauszahlung hat wie eine Forderung ein Konto und zählt mit Buchungsdatum als Eingang; es gelten dieselben Regeln.

Alle Konten zwischen denen gebucht wird müssen sich in der selben Verwaltungsgruppe befinden.

#### Buchungen
Es gibt mehrere Arten von Buchungen, die keine Ausgabe/Einnahme sind.
##### Initialbuchung
Pro Konto kann es eine Initialbuchung geben. Diese definiert den Kontostand bei Beginn des Kontos. Der Beginn wird durch ein Datum definiert. Es darf keine Buchungen vor der Initialbuchung geben.
Initial ist der Kontostand 0,00€.
Diese Initialbuchung kann geändert werden, aber es kann keine zweite Buchung getätigt werden.
Eine Initialbuchung ist eine Sonderform der Saldenbuchung.

##### Saldenbuchung
Eine Saldenbuchung ist eine dynamische Buchung. Es wird ein Datum angegeben und zu welchen Zeitpunkt der Betrag gültig sein soll.
Der Zeitpunkt gibt an, ob es die erste oder letzte Buchung des Tages ist. Der Betrag gibt an, welchen Betrag das Konto zu diesen Zeitpunkt haben soll. Die Buchungshöhe ist damit dynamisch. 
Pro Konto kann es mehrere Saldenbuchungen geben. Eine Saldenbuchung kann gearbeitet werden.
Es gibt eine Übersicht über die Saldenbuchungen. Sie ist über die Spaltenköpfe sortierbar (Datum, Zeitpunkt, Konto, Kontostand, Buchungshöhe, Notiz); Standard ist das Datum aufsteigend.

##### Umbuchung
Mit einer Umbuchung kann von einem Konto auf ein anderes Konto gebucht werden. Dazu muss des Quell- und Zielkonto angegeben werden. Außerdem auch der Umbuchungsbetrag.
Der Umbuchungsbetrag kann nur positiv sein.

##### Kreditverlauf
Für jeden Kredit gibt es eine grafische, zeitliche Übersicht über die ganze Laufzeit: die Restschuld und die Schuld ohne Tilgungen (Restschuld plus alle bis dahin gutgeschriebenen Tilgungen und externen Sondertilgungen). Der Höchststand der Schuld ohne Tilgungen – also alles, was je aufgenommen wurde – ist als Linie markiert und mit Betrag und Datum genannt, dazu die Summe der Tilgungen (davon extern) und die aktuelle Restschuld. Die Übersicht steht in der Feinübersicht jedes Kredits und, über alle Kredite summiert, im Detailbild der Verwaltungsgruppe (beim Aufklappen nachgeladen). Die Farben kommen aus eigenen CSS-Klassen (`loan-chart-*`), die jedes Theme überschreiben kann.

##### Externe Sondertilgung
Eine externe Sondertilgung mindert die Restschuld eines Kredits, ohne dass ein anderes Konto belastet wird (z. B. ein Tilgungszuschuss eines Förderinstituts). Sie hat ein Datum, einen positiven Betrag, optional einen Kommentar und einen Beleg. Sie ist nur auf einem Konto der Art "Kredit" möglich und nicht vor dessen Startdatum. Sie ist keine Einnahme, im Jahresabschluss steht sie bei den Tilgungen und im Abgleich der Konten.


#### Kontoübersicht
##### Grobübersicht
Es soll eine Übersicht geben, in der die Bilanzen pro Monat angezeigt werden. Dies soll wie etwa so aussehen (mit einer Umschaltung zwischen Jahr − 1, Jahr und Jahr + 1):

|                              | Konto 1 | Konto 2 | ... | Konto n | Summe |
| ---------------------------- | ------- | ------- | --- | ------- | ----- |
| Saldo Jahresanfang           | xxx €   | xxx €   | ... | xxx €   | xxx € |
| Januar                       | + xxx € | − xxx € | ... | + xxx € | + xxx € |
| ...                          |         |         |     |         |       |
| Dezember                     | − xxx € | − xxx € | ... | − xxx € | − xxx € |
| Saldo Jahresende / Ist-Saldo | xxx €   | xxx €   | ... | xxx €   | xxx € |

##### Feinübersicht

|                     | Betrag  | Konto 1 |
| ------------------- | ------- | ------- |
| Saldo (Startdatum)  |         | xxx €   |
| Buchung 1           | + xxx € | yyy €   |
| Buchung 2           | − xyz € | zzz €   |
| ...                 |         |         |
| Buchung N           | + zyx € | vvv €   |
| Saldo (Enddatum)    |         | xvz €   |

## Bedienung
### Allgemeines
- IBANs sollen der Lesbarkeit in 4er Blöcken angezeigt werden

### Dialog Erstellen von Mietverträge
Es muss ein Dialog existieren in dem man einen Mietvertrag erstellen kann. Wenn der Dialog im Kontext eines Mietobjektes aufgerufen wird sollen die entsprechenden Felder bereits initialisiert und auch schreibgeschützt sein.
Je weiter weg der Dialog im Kontext des Mietobjektes geöffnet wird desto mehr Parameter sind auswählbar.
Dabei wird automatisch ein erster Mietintervall ab Beginn des Mietvertrages mit angelegt.

### Übersicht Mietverträge
In der Übersicht Mietverträge sollen beim Klicken auf die Mieteinheit die entsprechenden Mietintervalle angezeigt werden.
Abgelaufene Mietverträge sind ausgeblendet und können eingeblendet werden. Diese sollen aber ausgegraut werden.
In einen Mietvertrag können mehrere Mieter verbunden sein.

### Detailbild Mietvertrag
In der Übersicht soll ein Klick auf ein Mietintervall den entsprechenden Intervall zu editieren öffnen.

### Detailbild Verwaltungseinheit
#### Belegungsplan
Für die Verwaltungsgruppe und für die Verwaltungseinheit soll eine Belegungstabelle für alle darunter liegenden Mieteinheiten erstellt werden.
Die Belegungstabelle soll wie die Belegungsmatrix gruppiert nach Jahr sein und ein- und ausblendbar sein. Der Defaultzustand soll ausgeblendet sein.
Mieteinheiten, die als Jahressumme 0 ergeben sollen ausgeblendet sein.

|               | Januar | Februar | ... | November | Dezember | Summe |
| --------      | ------ | ------- | --- | -------- | -------- | ----- |
| Mieteinheit 1 |  0     | 0       | ... | 1        | 2        | 3     |
| Mieteinheit 2 |  4     | 4       | ... | 4        | 4        | 48    |
| ...           |  ...   | ...     | ... | ...      | ...      | ...   |
| Mieteinheit n |  1     | 2       | ... | 11       | 12       | 68    |
| --------      | ------ | ------- | --- | -------- | -------- | ----- |
|               | 5      | 6       | ... | 16       | 18       | xxx   |

#### Mieteinnahmen
In der Übersicht Verwaltungsheitheit soll eine Übersicht zugänglich sein in der Mann die monatlichen Mieteinnahmen sieht.
Der angezeigte Betrag ist die Summe der Kaltmiete und der Betriebskostenvorauszahlung für den Mieter und dem Mietintervall.
In der letzten Zeile stehen dann die Monatssummen.

|          |              | Januar | Februar | ... | November | Dezember | Summe |
| -------- | ------------ | ------ | ------- | --- | -------- | -------- | ----- |
| Mieter 1 | Wohnung 1    | 30 €   | 45 €    | ... | 45 €     | 45 €     | xx €  |
|          | Stellplatz 1 | 12 €   | 12 €    | ... | 12 €     | 12 €     | xx €  |
| Mieter 2 | Wohnung 3    | 100 €  | 120 €   | ... | 120 €    | 120 €    | xx €  |
| Mieter 4 | Garage       | 20 €   | 20 €    | ... | 20 €     | 20 €     | xx €  |
|          |              | 162 €  | 197 €   | ... | 197 €    | 197 €    | xx €  |

Es sollen nur Mieter/Mietverträge in dem Jahr anzeigt werden, die da aktiv sind.
Es soll die Ansicht umgeschaltet werden können zwischen:

a) Gruppiert nach Mieter und Mieteinheit
b) Gruppiert nach Mieter
c) Gruppiert nach Mieter und Miete + Nebenkosten

#### Ausgaben
In der Übersicht Verwaltungsheitheit soll eine Übersicht zugänglich sein in der Mann die monatlichen Ausgaben gruppiert nach Kategorie aufgeliestet sind.

Die Details der Einnahmen und Ausgaben sollen auf Jahresbasis geschehen. Die Umschaltung des Jahres soll für beides gelten.

### Detailbild Verwaltungsgruppe
Im Detailbild einer Verwaltungsgruppe soll es möglich sein neue Verwaltungseinheiten anzulegen.
#### Übersicht Einnahmen
Im Detailbild einer Verwaltungsgruppe sollen alle Einnahmen gruppiert nach Typ der Mieteinheit aufgeliestet werden.
#### Übersicht Ausgaben
Im Detailbild einer Verwaltungsgruppe sollen alle Ausgaben gruppiert nach Kategorie aufgeliestet werden. Dabei sollen auch die Ausgaben der darunter liegenden Verwaltungseinheit und Mieteinheit berücksichtigt werden.

Die Details der Einnahmen und Ausgaben sollen auf Jahresbasis geschehen. Die Umschaltung des Jahres soll für beides gelten.

Wenn ich auf eine Ausgabenkategorie klicke sollen Details ein- und ausgeblendet werden. Das heißt alle Buchungen zu dieser Kategorie sollen dann für die Monate aufgelistet sein.

Unausgeklappt
|          | Januar | Februar | ... | November | Dezember | Summe |
| -------- | ------ | ------- | --- | -------- | -------- | ----- |
| Zinsen   | 30 €   | 45 €    | ... | 45 €     | 45 €     | xx €  |
| Tilgung  | 100 €  | 120 €   | ... | 120 €    | 120 €    | xx €  |
| Sonstiges| 20 €   | 20 €    | ... | 20 €     | 20 €     | xx €  |
|          | 162 €  | 197 €   | ... | 197 €    | 197 €    | xx €  |

Ausgeklappt
|                             | Januar | Februar | ... | November | Dezember | Summe |
| --------                    | ------ | ------- | --- | -------- | -------- | ----- |
| Zinsen                      | 30 €   | 45 €    | ... | 45 €     | 45 €     | xx €  |
|                   Vertrag 1 | xxx €  | yyy€    | ... | .....    | .....    | 333€  |
|                   Vertrag 2 |        |         | ... | 23€      |          | 23€   |
| Tilgung                     | 100 €  | 120 €   | ... | 120 €    | 120 €    | xx €  |
|                   Vertrag 3 |        | 10€     | ... | 13€      |          | 23€   |
| Sonstiges                   | 20 €   | 20 €    | ... | 20 €     | 20 €     | xx €  |
|                             | 162 €  | 197 €   | ... | 197 €    | 197 €    | xx €  |




### Verwaltungsgruppe Bearbeiten
In den Benutzergruppen kann man alle Gruppen auswählen, in der sich der aktuelle Nutzer befindet.

### Detailbild Verwaltungseinheit
Im Detailbild einer Verwaltungseinheit soll es möglich sein neue Mieteinheiten anzulegen.

Außerdem soll eine Belegungsmatrix zu sehen sein. Diese kann man ein- und ausklappen. Im Normalzustand soll sie eingeklappt sein. Wenn das angezeigte Jahr geändert wird soll die Matrix aufgeklappt sein.
Wenn eine Mieteinheit belegt ist soll ein Tool-Tip möglich sein, die den Mieter anzeigt.

### Detailbild Mieteinheit
Im Detailbild Mieteinheit müssen Mietverträge angelegt werden können. Dazu sind entweder Mieter auswählbar oder ein zu referenzierender Mietvertrag. Ein referenzierter Mietvertrag muss abrechnungsrelevant sein, ein referenzierender Mietvertrag darf es nicht.
Der Dialog muss dazu fähig sein.
Der Referenzierende Mietvertrag endet spätestens mit dem referenzierten Mietvertrag.
Abgelaufene Mietverträge werden im Dialog nicht mehr zur Referenz angeboten (Seeder und API dürfen sie für Altdaten weiter referenzieren).
Ist eine Mieteinheit gewählt, zeigt der Dialog nur Mieter, die ihr zugewiesen werden können (Gruppe ihrer Verwaltungsgruppe); vor der Auswahl alle sichtbaren.


### Erstellung einer Rechnung
Beim Erstellen oder Bearbeiten einer Rechnung können die Kosten direkt zugeordnet werden. Wenn eine Rechnung bearbeitet wird, bleiben die bereits zugeweisenen Kosten editierbar.
Zuerst erfolgt die Zuordnung der Verwaltungsgruppe, -einheit oder Mieteinheit. Danach wird das Abrechnungsintervall ausgewählt. Die angebotenen Abrechnungsintervalle werden zur gewählten Zuordnung passend gefiltert (nur Intervalle der zugehörigen Verwaltungsgruppe).

#### Übersicht aller Rechnungen
Es gibt eine Übersichtsseite über alle Rechnungen. Vollständig erledigte Rechnungen werden standardmäßig ausgeblendet. Es kann umgeschalten werden zwischen alle einblenden und erledigte ausblenden. (Wie bei den Mietverträgen)
Als erledigt zählt eine Rechnung, wenn alle ihre Termine bezahlt sind (siehe "#### Zahlungen") oder sie über die Betriebskostenabrechnung verrechnet wird (Schalter "Wird über die Betriebskostenabrechnung verrechnet").

Folgende Spalten sollen enthalten sein:
- Rechnungsdatum
- Buchungsdatum oder Buchungsbeginn
- Buchungsende
- Rechnungssteller
- Beschreibung
- Betrag
- Periodizität
- Zugeordnet zu (Abrechnungsziel)

Die Tabelle ist über die Spaltenköpfe sortierbar, auf- und absteigend und über alle Seiten hinweg. Standard ist das Rechnungsdatum, neueste zuerst. Leere Buchungsdaten und Beschreibungen stehen hinten. Die Periodizität sortiert von einmalig bis händisch, „Zugeordnet zu“ nach der Zuordnungsebene (Verwaltungsgruppe, Verwaltungseinheit, Mieteinheit, Mietvertrag). Suche, Filter und das Einblenden erledigter Rechnungen behalten die Sortierung.


### Detailbild offene Zahlungen
Erstelle eine Übersichtsseite in dem alle offenen Buchungen bis zum jeweiligen Tag offen und somit ungebucht sind. Bei Rechnungen ist das jeder Termin bis heute, dessen fälliger Betrag noch nicht vollständig bezahlt ist, mit dem offenen Rest.
Buchungen von Rechnungen an einem Mietvertrag (die über die Betriebskostenabrechnung verrechnet werden) erscheinen hier nicht. Ebenso wenig die Prognose einer Serie – sie wird nie gebucht.

### Detailbild nicht zugeordnete Buchungen
Erstelle eine Übersichtsseite in der alle Buchungen bis zum jeweiligen Tag enthalten sind, bei der die Summe der Zuordnungen nicht der Rechnungssumme entspricht. (Es sei denn, dass die Option, dass die Buchungen nicht der Rechnungssumme entsprechen muss ist gesetzt.)
Verglichen wird je Termin: bei einer einmaligen Rechnung die Summe aller Kostenzeilen mit dem wirksamen Rechnungsbetrag, bei einer händischen der Betrag des Termins, bei einer wiederkehrenden der Betrag des Betragsintervalls, das den Termin abdeckt (sonst der wirksame Rechnungsbetrag). Dafür werden die Betragsintervalle an der Rechnung gespeichert.
Ein zweiter Abschnitt "Zahlungen ohne Kategorie" listet alle Zahlungen, deren Termin keine Kostenzeile (mehr) hat (siehe "#### Zahlungen"), mit Zahlungsdatum, Termin, Rechnung, Zuordnung, Konto und Betrag.

### Sichtbarkeit
Man sieht nur Verwaltungsgruppen, Verwaltungseinheiten und Mieteinheiten die einer Gruppe zugeordnet sind in der man sich befindet.
Beim Erstellen einer Verwaltungsgruppe kann man nur Benutzergruppen auswählen in den man auch mitglied ist.

Mieter, Rechnungssteller (samt Kundenaccounts) und eigene Kategorien gehören zur selben Benutzergruppe wie die Verwaltungsgruppe, in der sie verwendet werden. Sonst sähen die Mitglieder einer gemeinsamen Gruppe über Mietverträge und Rechnungen Daten einer anderen Gruppe (z. B. der persönlichen). Systemkategorien (ohne Gruppe) passen überall. Weboberfläche, API und Seeder lehnen eine Mischung ab; bereits vorhandene Zuordnungen bleiben bearbeitbar, und ein Backup stellt den gesicherten Stand unverändert wieder her.
Wechselt eine Verwaltungsgruppe die Benutzergruppe, ziehen ihre Stammdaten mit um: Gibt es in der neuen Gruppe einen gleichen Eintrag, wird er verwendet; was nur diese Verwaltungsgruppe verwendet, wird verschoben; was auch eine andere verwendet, wird in die neue Gruppe kopiert.
Ein Rechnungssteller kann samt Kundenaccounts in eine andere eigene Gruppe kopiert werden.
Die Detailseiten von Mietern und Rechnungsstellern zeigen nur Mietverträge und Rechnungen, die der Betrachter sehen darf.
Verweise innerhalb einer Verwaltungsgruppe bleiben dort: Abrechnungsintervall und Konto einer Kostenzeile bzw. Mietzahlung gehören zur Verwaltungsgruppe ihrer Zuordnung, ein Kundenaccount zum Rechnungssteller der Rechnung. Kosten lassen sich nur auf Zuordnungen buchen, die man sehen darf.
Die Standardvorlage einer Verwaltungsgruppe ist eine eingebaute Vorlage oder gehört zu ihrer Benutzergruppe. Wechselt die Verwaltungsgruppe die Gruppe, wird die Vorlage in die neue Gruppe kopiert (oder eine gleichnamige dort verwendet). Eine Vorlage, die Standardvorlage einer Verwaltungsgruppe ist, wechselt die Gruppe nicht.
Kategorienamen sind innerhalb einer Gruppe (samt Systemkategorien) eindeutig; eine Überkategorie gehört zur selben Gruppe oder ist eine Systemkategorie. Haupt- und Unterkategorien beziehen sich nur auf Kategorien derselben Gruppe.
Hochgeladene Dateien (Belege, Mietvertragsdokumente, Kopfbilder) liegen nicht öffentlich und werden nur an Benutzer ausgeliefert, die den zugehörigen Datensatz sehen dürfen.

### Betriebskostenabrechnung
#### Übersicht aller Buchungen
Es soll eine Übersicht aller Buchungen in einen Abrechnungsintervall geben. Diese Auflistung soll nach Kategorie gruppiert werden. Alle verfügbaren Abrechnungsintervalle sollen anwählbar sein.
Diese Übersicht soll es sowohl für die Verwaltungsgruppe als auch für die Verwaltungseinheit geben.
Die angezeigten Kategorien sollen nur die Abrechnungsrelevanten sein.

#### Erstellung einer Betriebskostenabrechnung
Betriebskostenabrechnungen werden nur für Mieter erstellt, die eine abrechnungsrelevante Meiteinheit im Abrechnungszeitpunkt gemietet haben.
Innerhalb der Verwaltungseinheit sollen aller verfügbaren Abrechnungszeitpunkte enthalten sein. Diese ist auf- und zuklappbar.
Wenn es zugeklappt ist habe ich die Möglichkeit:
a) Vorschau aller anzeigen
b) PDF mit der Abrechnung aller relevanten Mieter
c) Download einer Zip Datei mit den PDF Dateien jedes einzelnen Mieters.
Wenn es aufgeklappt ist sind alle relevanten Mieter angezeigt und folgende Optionen sind für jeden Mieter möglich.
a) Vorschau für den einzelnen Mieter
b) PDF mit der Abrechnung des jeweiligen Mieters.

Der PDF-Dateiname hat dann folgendes Schema "{Abrechnungsjahr}__Betriebskostenabrechnung__{Mietername}.pdf". Leerzeichen werden mit "_" ersetzt.

#### Berechnung
Die Berechnung der Betriebskosten ist sehr komplex. Sie ist mehrstufig und für jede Kategorie durch die Abrechnungsart parametrierbar. Die Kosten sind an der Stelle nur für das entsprechende Abrechnungsintervall relevant.
Bei der Abrechnungsart "Individuell" werden alle Buchungen, die auf die Kategorie gebucht sind und einer Verwaltungseinheit, einer Verwaltungsgruppe oder einer Mieteinheit zugewiesen sind ignoriert und nur die Buchungen, die auf einen Mietvertrag gebucht sind verwendet.
Bei der Abrechnungsart "Fläche" werden die Summe der Buchungen dieser Kategorie anteilsmäßig der gemieteten Fläche relativ zu der Gesammtfläche der jeweiligen Verrechnungsebene in Betracht gezogen.
Die Abrechnungsart "Personen" verhält sich ähnlich, nur dass die jeweiligen Personenmonate (PM) des Mietzeitraumes in diesen Abrechnungszeitraum relativ zu den gesammten Personenmonaten in der Verwaltungsebene bezogen sind

Die Tabelle zeigt den Abrechnungsanteil an den geweiligen Gesammtkosten der entsprechenden Kathegorie

|               |             | Verwaltungsgruppe             | Verwaltungseinheit            | Mieteinheit   | Mietvertrag |
|-------------- | ----------- | ----------------------------- | ---------------------         | ------------- | ----------- |
| Abrechnungsart| Individual  | -                             | -                             | -             | 1           |
|               | Personen    | PM (Mieter) / PM (VG)         | PM (Mieter) / PM (VE)         | 1             | -           |
|               | Fläche      | Fläche (Mieter) / Fläche (VG) | Fläche (Mieter) / Fläche (VE) | 1             | -           |

Alle Kosten müssen mit dier Mietdauer skaliert werden. Also mit den Zeitfaktor Tage(Mietdauer im Abrechnungsintervall) / Tage(Dauer es Abrechnungsintervall). Nur die Kosten mit individueller Abrechnung auf einen Mieter werden nicht mit der Mietdauer skaliert. Diese werden 1:1 übernommen. (Erzeuge dazu einen Test)

Stufe 1:
Für jede Kategorie der Verwaltungsgruppe wird die Summe der Kategorie und dem Anteil an den Kosten entsprechend der Tabelle berechnet.
Aus dem Anteilen wird eine Summe gebildet.
Stufe 2:
Wie Stufe 1 nur diesmal auf Ebene der Verwaltungseinheit.
Stufe 3:
Wie Stufe 1 nur diesmal auf Ebene der Mieteinheit
Stufe 4
Wie Stufe 1 nur diesmal auf Ebene des Mietvertrages. (Individuelle Kosten).

Diese 4 Stufen werden Summiert.

Dies wird mit den ensprechenden Betriebskostenvorrauszahlungen verrechnet.

##### Saldo
Das Ergebnis der Abrechnung ist die Summe der 4 Stufen abzüglich der Betriebskostenvorauszahlungen der Mietintervalle und der gebuchten Sondervorauszahlungen (siehe "##### Sondervorauszahlung") dieses Abrechnungsintervalls. Positiv ist es eine Nachzahlung, negativ eine Rückerstattung.

Bereits gebuchte Forderungen desselben Abrechnungsintervalls werden automatisch abgezogen: Noch offen ist das Ergebnis minus die gebuchten Forderungen. Wird eine Abrechnung nach einer schon bezahlten Forderung korrigiert (z. B. weil sich Ausgaben geändert haben), verlangt die neue Abrechnung nur noch die Differenz; diese wird als weitere Forderung desselben Abrechnungsintervalls erfasst. Offene Forderungen und offene Sondervorauszahlungen werden nicht abgezogen. Forderungen und Sondervorauszahlungen aufgenommener Vorverträge zählen mit.

Im Template stehen Ergebnis, bereits verrechnete Forderungen, Sondervorauszahlungen und der noch offene Betrag zur Verfügung.

##### Sondervorauszahlung
Ein Mieter kann neben den monatlichen Betriebskostenvorauszahlungen eine Sondervorauszahlung leisten. Sie steht auf derselben Ebene wie eine Forderung (am Mietvertrag) und hat ein Abrechnungsintervall, ein Datum, einen positiven Betrag, optional ein Buchungsdatum, ein Konto, eine Notiz und einen Beleg. Eine Rückzahlung an den Mieter ist keine Sondervorauszahlung, sondern eine Forderung mit negativem Betrag.

Mit Buchungsdatum mindert sie das Ergebnis der Betriebskostenabrechnung wie eine Vorauszahlung und zählt an diesem Tag als Eingang im Kontostand ihres Kontos (ohne Angabe das Defaultkonto, wie bei einer Forderung). In Statistik, Jahresabschluss und Steuerübersicht zählt sie zu den Betriebskostenvorauszahlungen (Steuerübersicht und Jahresabschluss im Jahr des Buchungsdatums). Ohne Buchungsdatum ist sie offen und zählt nirgends.

Die Variablen werden dann dem Template zur Verfügung gestellt.

Für abrechnungsrelevante, leerstehende Vermietungsobjekte müssen Leerstandsintervalle berechnet und angelegt werden, da auch Heizkosten und so weiter bei Leerstand anfallen. Zu diesen Leerstand müssen auch Forderungen, die z.B. von einer Abrechnungsgesellschaft kommen verbucht werden. Für diese Leerstände müssen dann auch PDFs erstellt werden.

##### Berechnung neue Vorauszahlung
Anhand der aktuellen Nebenkosten sollen die wirklichen Nebenkosten pro Monat pro Wohnfläche berechnet werden und im Template zur Verfügung gestellt werden.
Außerdem soll ein Vorschlag für eine neue Betriebskostenvorauszahlung ermittelt werden. Diese basiert auf folgenden Regeln.
a) Runde die neue Vorauszahlung auf volle zehntel pro qm auf
b) Wenn Mietdauer kleiner als 3 Monate: Behalte alte Vorauszahlung bei.
c) Reduziere nur, wenn die neue Vorrauszahlung weniger als 90% der alten Vorauszahlung beträgt.
d) Erhöhe wenn der neu Vorauszahlungsbetrag größer als 5% über den alten Betrag liegt.

Stelle den Vorschlag (Summe und pro qm) im Template zur Verfügung

##### Leerstände
Abrechnungsrelevante, aber leerstehende Mieteinheiten müssen berücksichtigt werden.
Berechnet werden diese mit einen 0 Personenhaushalt. Ansonsten werden sie wie ein Mieter gehandhabt.
Das heißt zum Beispiel:
a) Aufführung in der Betriebskostenabrechnung
b) Forderungen können zugefügt werden


#### Template
Für jede Verwaltungseinheit soll eine Betriebskostenabrechnung anhand eines Templates (z.B. Ninja-Script, Blade oder was am besten passt) angezeigt und als PDF exportiert werden können.
Diese Templates müssen verwaltet und bearbeitet werden können. Jeder Verwaltungsgruppe kann ein Defaulttemplate zugeordnet werden.
In diesen Template soll ein Anschreiben mit dem entsprechenden Informationen über den Mieter und der entsprechenden Verwaltungsgruppe, Verwaltungseinheit und Mieteinheit zur Verfügung stehen.
Ebenfalls muss in den Template die der Abrechnungsintervall und die Mietdauer in dem Abrechnungsintervall zur Verfügung stehen.
Als Vorlage soll ein Geschäftsbrief nach DIN 5008 dienen. Innerhalb des Templates soll auch gerechnet werden können und Daten formatiert.
In der Vorlage soll auch ein Kopf- und Fußzeile definiert werden können. Da hinein soll dann auch ein Bild eingefügt werden können.
Template müssen kopiert werden können.
In dem Standard Template muss eine Übersicht über die monatlichen getätigten Nebenkosten sein.
Außerdem muss es über das Template möglich sein, alle relevanten Buchungen mit (Buchungsdatum, Betrag, Empfänger und Beschreibung) gruppiert nach Zuordnungsebene und danach nach Kategorie. Eine Buchung ist dabei der bezahlte Anteil einer Kostenzeile je Zahlung ihres Termins (Zahlungsdatum, umgelegter Betrag); die Berechnung der Abrechnung selbst zählt wie bisher alle zugeordneten Kosten des Abrechnungsintervalls. Wenn eine Zuordnungsebene keine Einträge hat wird sie weggelassen. Ebenso, wenn eine Kategorie keine Einträge hat.
Diese Buchungen sollen als Anhang an die nächste Seite.
In jeden Template können jeweils eine Bilddatei für Header und Footer hochgeladen werden. Außerdem sollen auch andere Bild-Dateien hochgeladen werden können, die im Template eingefügt werden können.

z.B.
```
Verwaltungseinheit
Beleuchtung
Datum1  Stadtwerke  Strom Haus  123,45
Datum2  Stadtwerke  Strom Haus  123,45
Sach- und Haftpflichtversicherung
Datum3  Versicherungsgesellschaft    1234,56

Verwaltungseinheit
Datum4  Stadtwerke  Strom Haus  123,45
Datum5  Stadtwerke  Strom Haus  123,45
Sach- und Haftpflichtversicherung
Datum6  Versicherungsgesellschaft    1234,56
Gebäudereinigung & Ungezieferbekämpfung
Datum7  Reinigungsgesellschaft    1234,56
```


Templates müssen kopierbar sein, auch die internen. Selbsterstellte Templates sollen Gruppen zugewiesen sein. In der Templateübersicht soll die Gruppe erkenntlich sein.

Die Templates sollen in der HTML Vorschau als auch in der PDF funktionieren. Am wichtigsten ist die PDF-Funktionalität.
Daher müssen folgende Formatierungsḿöglichkeiten existieren.
a) Position eines Containers absolut auf einer PDF-Seite.
b) Header und Footer zum Beginn und Ende einer Seite. Der Content muss sich dann dazwischen befinden und sinnvoll umgebrochen sein.
c) Content der sich zwischen Header und Footer befindet. Für den Content kann man einen Absoluten Start für die erste Seite bezogen auf den Seitenanfang angeben.

Es gibt ein Link auf eine Infoseite, auf der ein bisschen Blade-Syntax erklärt ist (Wie iteriere ich über ein Array, Befehle mit führenden @). Außerdem sollen auf der Seite auch die Variablen, die das System anbietet aufgelistet und beschrieben sein. Der Aufbau aller Variablen und aller einzelnen Elemente muss sichtbar sein und erläutert. Sonst ist der Anwender nicht in der Lage ein Template zu erzeugen.
Auch soll erläutert werden, wie man z.B. im Template rechnen kann uns sich Werte merken. Es muss auch gezeigt werden, wie man die Größe eines Arrays ermitteln kann.
Außerdem soll auf der Seite ein Button zur Verfügung stehen um eine Vorschau mit Fake Daten zu generieren. Dabei soll das aktuelle Template der Vorlage dienen.

In den Template müssen unter anderen folgende Daten zur Verfügung stehen:
- Gesamtfläche Verwaltungseinheit
- Gesamtfläche Verwaltungsgruppe
- Summe der Personenmonate pro Verwaltungseinheit
- Summe der Personenmonate pro Verwaltungsgruppe
- Mietzahlungsinformationen
  - Aktuelle Kaltmiete
  - Aktuelle Betriebskosten
  - Mieten für andere nicht abrechnungsrelevante Mieteinheiten (z.B. Garage, Stellplatz)
- Länge des Abrechnungsintervalls in Tagen
- Länge des releavanten Abrechnungsintervall für diesen Mietvertrag
- monatlichte Betriebskostenvorrauszahlungen und deren Summe
- Summe aller Ausgaben die der Verwaltungsgruppe zugeordnet ist, gruppiert nach abrechnungsrelevater Kategorie
- Summe aller Ausgaben die der Verwaltungseinheit zugeordnet ist, gruppiert nach abrechnungsrelevater Kategorie
- Summe aller Ausgaben die der Mieteinheit zugeordnet ist, gruppiert nach abrechnungsrelevater Kategorie
- Summe aller Ausgaben die dem Mieter zugeordnet ist, gruppiert nach abrechnungsrelevater Kategorie


Es soll ein Button geben "Template überprüfen". Dabei soll die Syntax und die Verwendeten Variablen überprüft werden. Wenn ein Fehler enthalten ist soll dem Anwender ein Hinweis gegeben werden.

### Statistik
#### Betriebskostenabrechnung
Erzeuge für jede Seite der Betriebskostenabrechnung für jeden Abrechnungszeitraum folgende Übersicht

Alle Betriebskosten relevanten Ausgaben   Alle Betriebskosten relevanten Einnahmen
  Kategorie 1           Betrag 1            Gebuchte Forderungen
  Kategorie 2           Betrag 2              Forderung Mieter 1      Betrag 1
  ...                                         Forderung Mieter 2      Betrag 2
  Kategorie n           Betrag n              ...
                    Summe Beträge (=a)        Forderung Mieter n      Betrag n
                                                                  Summe Beträge (=b)

                                            Offene Forderungen
                                              Forderungen Mieter m    Betrag m
                                                                  Summe Beträge (=c)

                      Summe Beträge (=e =a)   Summe Beträge (=f =b + c)     

                                    Different (e - f)

Außerdem Berechne für diesen Abrechnungszeitraum die durchschnittlichen Betriebskosten pro m² Wohnfläche pro Monat

#### Jahresabschluss
Erstelle für jedes Jahr und jede Gruppe (Cashflow relevant) eine Übersicht mit 
a) Kontoständen Jahres Beginn (wenn Kontosystem aktiviert)

b) Übersicht Einnahmen und Ausgaben
Auch untergliedert in alle unter Kategorien

Alle Einnahmenkategorien                    Alle Ausgabenkategorien
  Mieteinnahmen                   Summe       Zinsen                                                  Summe (a)
  Betriebskostenvorauszahlungen   Summe       Betriebskosten                                          Summe (b)
  ...                                         Werbungskosten                                          Summe (c)
  ...                                         ...
                                              Hauptkategorie          (Summe nur Hauptkategorie)      (Kummulierte Summe bis dieser Ebene) (d)
                                                Subkategorie-1        (Summe nur Subkategorie-1)      (Kummulierte Summe bis dieser Ebene) 
                                                Subkategorie-2        (Summe nur Subkategorie-2)      (Kummulierte Summe bis dieser Ebene) 
                                                ...
                                                Subkategorie-n        (Summe nur Subkategorie-n)      (Kummulierte Summe bis dieser Ebene)
                                                  Sub-Subkategorie-1  (Summe nur Sub-Subkategorie-1)  (Kummulierte Summe bis dieser Ebene)
                                                  ...
                                              Hauptkategorie n        (Summe nur Hauptkategorie)      (Kummulierte Summe bis dieser Ebene) (e)

                          Summe aller Summen                                                           Summe aller Summen (a + b + ... + e)
                                      Differenz der Summen

c) Kontoständen Jahres Ende (wenn Kontosystem aktiviert)


### Steuerübersicht
Für jede Verwaltungsgruppe soll eine Übersicht für die Steuererklärung erstellt werden. Relevant sind an der Stelle die Buchungen des jeweiligen Jahres: bei Rechnungen die Zahlungen mit Zahlungsdatum in diesem Jahr, im Verhältnis der Kostenzeilen ihres Termins auf die Kategorien umgelegt (siehe "#### Zahlungen").
#### Mieteinnahmen
Es soll eine Pivottabelle für die Mieteinnahmen, Betriebskostenvorauszahlung und Betriebskostenrück-/-nachzahlungen gruppiert nach Etage (0, 1, 2, 3, >3).

|                                                       | Mieteinnahmen   | Betriebskostenvorrauszahlung  | Betriebskostennachzahlung /-rückzahlung |
| Summe                                                 | XXX €           | XXX €                         | XXX €                                   |
| Erdgeschoss                                           | 100€            | 1000 €                        | -100 €                                  |
|     Mietvertrag 1 <Beschreibung Mietobject> <Zeitraum>| 100€            | 1000 €                        | -100 €                                  |
| 1. OG                                                 | 500 €           | 300 €                         | 1800 €                                  |
|     Mietvertrag 2 <Beschreibung Mietobject> <Zeitraum>| 200€            | 100 €                         | 1000 €                                  |
|     Mietvertrag 3 <Beschreibung Mietobject> <Zeitraum>| 300€            | 200 €                         | 800 €                                   |
| ...                                                   | ...             | ...                           | ...                                     |

#### Werbungskosten
Zu jeder Kategorie kann ein die Information gesetzt werden, ob diese Steuerliche Relevanz hat. Im Standardfall ist dies der Fall. Die Zuweisung kann dann über die HMI geschehen.
Es gibt eine Tabelle mit allen Werbekosten (nicht Miete oder Betriebskostenvorauszahlungen) und die Summe der Kategorie. 

#### Abschreibungen (AfA)
Gegenstände, die über mehrere Jahre genutzt werden (z. B. eine Einbauküche) und das Gebäude selbst werden nicht im Jahr der Zahlung, sondern über ihre Nutzungsdauer abgeschrieben. Dafür gibt es je Verwaltungsgruppe ein Anlageverzeichnis mit Anlagegütern (fixed_assets).

Ein Anlagegut hat:
- eine Art: "beweglich" (Standard) oder "Gebäude",
- eine Bezeichnung, ein Anschaffungsdatum und die Anschaffungskosten (inkl. Nebenkosten; ohne Vorsteuerabzug brutto). Beim Gebäude nur der Gebäudeanteil, Grund und Boden wird nicht abgeschrieben,
- entweder eine Nutzungsdauer in ganzen Jahren oder einen jährlichen AfA-Satz in Prozent (z. B. 2 %, 2,5 % oder 3 % beim Gebäude). Genau eines von beiden ist anzugeben,
- optional eine Verwaltungseinheit der Verwaltungsgruppe, eine Rechnung (Beleg) der Verwaltungsgruppe und eine Notiz,
- optional einen Abgang mit Datum und Art: "Verkauf" oder "Verschrottung" (auch Zerstörung). Der Abgang liegt nicht vor dem Anschaffungsdatum.

Eine Rechnung kann mehrere Anlagegüter mit unterschiedlicher Nutzungsdauer haben. Wird ein Anlagegut aus einer Rechnung heraus angelegt, sind Anschaffungsdatum (Rechnungsdatum), Bezeichnung (Beschreibung der Rechnung), Verwaltungseinheit (aus der Zuordnung der Rechnung; bei einer Zuordnung zur Verwaltungsgruppe keine) und Anschaffungskosten vorbelegt; als Anschaffungskosten ist der Rechnungsbetrag abzüglich der Anlagegüter vorbelegt, die schon zu dieser Rechnung gehören (leer, wenn nichts übrig ist). Ein Anlagegut ohne Rechnung ist möglich (z. B. ein Gebäude oder eine Anschaffung, die vor der Nutzung der Anwendung liegt).

Berechnung (linear, monatsgenau):
- Jahresbetrag = Anschaffungskosten / Nutzungsdauer bzw. Anschaffungskosten × AfA-Satz.
- Im Anschaffungsjahr zählt der Anschaffungsmonat voll mit, für jeden vorangehenden Monat entfällt ein Zwölftel. Dadurch läuft die AfA ggf. in ein weiteres Jahr hinein.
- Der Jahresbetrag wird auf Cent gerundet; die AfA eines Jahres ergibt sich aus den bis zum Jahresende vergangenen Monaten. Im letzten Jahr wird der Rest abgeschrieben, sodass die Summe aller Jahre genau die Anschaffungskosten ergibt. Der Restbuchwert wird nie negativ.
- Beim Abgang läuft die AfA bis einschließlich des Abgangsmonats. Bei einer Verschrottung wird der verbleibende Restbuchwert im Abgangsjahr zusätzlich abgesetzt; bei einem Verkauf nicht. Danach ist das Anlagegut nicht mehr im Bestand.
- Der Abschreibungsplan wird nicht gespeichert, sondern bei jeder Anzeige berechnet.

Hinweise:
- Bewegliche Anlagegüter bis zur GWG-Grenze (Konfiguration `depreciation.low_value_threshold`, Standard 800 €) sind geringwertige Wirtschaftsgüter und dürfen sofort abgezogen werden. Die Anwendung weist darauf nur hin und schreibt trotzdem nach Plan ab.
- Die Anschaffung selbst wird als Rechnung mit einer nicht steuerrelevanten Kategorie erfasst, sonst zählt sie im Zahlungsjahr zusätzlich als Werbungskosten. Hat die Rechnung eines Anlageguts steuerrelevante Kostenzeilen, weist die Steuerübersicht darauf hin. Im Jahresabschluss (Cashflow) bleibt die Zahlung eine normale Ausgabe.

In der Steuerübersicht steht unter den Werbungskosten der Abschnitt "Absetzung für Abnutzung": je Anlagegut mit Restbuchwert am Jahresanfang oder AfA im Jahr Bezeichnung, Art, Anschaffung, Anschaffungskosten, Nutzungsdauer bzw. AfA-Satz, AfA des Jahres, abgesetzter Restbuchwert beim Abgang und Restbuchwert zum 31.12., dazu die Summe der AfA und die Werbungskosten einschließlich AfA. Die REST-API liefert dieselben Werte im Block "depreciation".

Nicht enthalten sind degressive AfA, Sonder-AfA, anschaffungsnahe Herstellungskosten und Sammelposten.


## Technische Umsetzung (aktueller Stand)

- **Framework:** Laravel (Blade), Datenbank: SQLite oder MariaDB.
- **Authentifizierung:** Laravel Breeze (Login, Registrierung, Logout, Passwort vergessen/zurücksetzen, Profil, E-Mail-Verifizierung optional). Alle App-Routen außer Startseite und Sprachumschaltung sind per auth-Middleware geschützt.
- **Startseite:** Gäste sehen eine Willkommensseite mit „Anmelden“ und „Registrieren“. Nach Login Redirect auf das Dashboard.
- **Mehrsprachigkeit:** Deutsch (Standard) und Englisch. Umschaltung über Route locale/{de|en} (Session), Middleware SetLocale. Übersetzungen in lang/de.json, lang/en.json sowie lang/de/auth.php, lang/de/validation.php. Da die App-Inhalte selbst überwiegend als deutsche Literal-Strings direkt in `__()` stehen, braucht `lang/de.json` dafür keinen eigenen Eintrag (der Literal-String ist bereits die deutsche Anzeige); `lang/en.json` muss dagegen für praktisch jeden dieser `__()`-Aufrufe eine Übersetzung enthalten, sonst zeigt die Oberfläche auch bei "Englisch" den deutschen Text. `tests/Feature/LocalizationTest.php` prüft das automatisiert: durchsucht app/resources/routes nach allen `__()`/`@lang()`-Aufrufen (Literal-Strings; dotted "group.item"-Referenzen wie "auth.password" ausgenommen, die laufen über die PHP-Array-Lang-Dateien statt über JSON) und schlägt mit Datei:Zeile fehl, sobald ein Aufruf keine Entsprechung in lang/en.json hat, sowie umgekehrt, sobald ein Eintrag in lang/de.json oder lang/en.json zu keinem tatsächlichen `__()`-Aufruf mehr passt (verwaister Eintrag – z. B. nach einer Umformulierung im Blade-Template).
- **E-Mail:** Speicherung und Abgleich von E-Mail-Adressen einheitlich in Kleinbuchstaben (User-Mutator + Normalisierung vor Validierung bei Login/Registrierung/Profil/Passwort-Reset).
- **Gruppen-Administration (Leere Accounts):** `/groups/{group}/administration`, verlinkt auf der Gruppenseite, nur für Admins der Gruppe und den Administrator (`GroupPolicy::update`). „Leer“ heißt: Weder eine Rechnung (auch keine wiederkehrende) noch eine Serie verweist auf den Kundenaccount – andere Verweise auf Kundenaccounts gibt es nicht. Löschen einzeln oder alle; die Leer-Bedingung steckt in derselben DELETE-Abfrage, damit eine inzwischen angelegte Rechnung ihren Account nicht verliert (der Fremdschlüssel würde sonst still auf NULL gesetzt). Gemeinsame Logik für Web und API: `App\Services\GroupAdministration\UnusedIssuerAccounts`; API `GET`/`DELETE /api/groups/{group}/unused-issuer-accounts[/{id}]`, Python-Client `unused_issuer_accounts()`/`delete_unused_issuer_accounts()`. Index auf `invoices.invoice_issuer_account_id`, weil SQLite Fremdschlüssel nicht indiziert.
- **Rolle "viewer" ("### Benutzergruppen"):** Enum `App\Enums\GroupRole` (`admin`, `user`, `viewer`; ein unbekannter Pivot-Wert gilt als Viewer). `User::roleIn()`, `writableGroupIds()`, `canWriteGroup()`, Scope `ManagementGroup::writableBy()`. Die Policies erlauben `view` jedem Mitglied, `update`/`delete` nur mit Schreibrolle; schreibende Aktionen prüfen `update` am Ziel bzw. Elternteil (vorher teils nur `view`), Zielgruppen (`user_group_id`, Kopieren, Verschieben, Mieter eines Mietvertrags) müssen schreibbar sein. Da die API dieselben Policies nutzt, wirkt `write` eines Tokens in Viewer-Gruppen nicht; Lesen, Berichte, Abrechnung (Vorschau/PDF/ZIP) und Backup-Export bleiben erlaubt. Mitgliederverwaltung (Web und API, `App\Services\GroupAdministration\GroupMembers`): Rolle beim Hinzufügen optional (Standard `user`), der Besitzer kann nicht Viewer werden. Oberfläche: Bearbeiten-/Löschen-/Neu-/Buchen-Aktionen ausgeblendet, Hinweis `<x-read-only-notice>`. Backup: Benutzer-Import überspringt Gruppen, in denen der Importierende (sonst der Exporteur) laut Backup Viewer war. Seeder: `Viewer` unter `Group-*`. Python-Client: Rolle `"viewer"`. `tests/Feature/Viewer/ViewerWriteRoutesTest` ruft jede schreibende Route als Viewer auf.
- **Gruppen löschen:** Eine Regel für Web und API (`GroupPolicy::delete`): die persönliche Gruppe nie (`Group::isPersonal()`, erste Gruppe ihres Besitzers), der Administrator jede andere, der Besitzer nur ohne weitere Mitglieder. Die Ablehnung trägt den Grund (`Response::deny`), die Gruppenseite und die 403-Antwort zeigen ihn.
- **API-Tokens:** `GET/POST /api/tokens`, `PUT /api/tokens/{id}` (Name und/oder Berechtigungen), `DELETE /api/tokens/{id}` (nicht der gerade benutzte → 422), `POST`/`PUT /api/users/{user}/tokens[/{id}]` nur für den Administrator. Gemeinsame Logik mit dem Profil: `App\Services\ApiTokens`; Python-Client `admin.token()`.
- **Verschlüsseltes Backup ("### Verschlüsseltes Backup"):** `App\Services\BackupEncryption` (AES-256 je ZIP-Eintrag über `ZipArchive::setEncryptionName`, nie ZipCrypto; Erkennen und Entsperren beim Import; Passwortregeln) und `App\Support\BackupPasswordInput` (liest das Passwort aus Header bzw. POST-Formular, lehnt es in der Adresse ab, prüft HTTPS bzw. Loopback und entfernt es danach aus der Anfrage). `BackupService::export()/exportFull()/import()` nehmen ein optionales Passwort; scheitert die Verschlüsselung, bleibt kein Teilarchiv liegen. Einstellungen in `config/backup.php` (`BACKUP_PASSWORD_MIN_LENGTH` mit Untergrenze 12, `BACKUP_ENCRYPTION_REQUIRE_HTTPS`, `BACKUP_IMPORT_ATTEMPTS_PER_MINUTE` – Rate-Limiter `backup-import` für Web und API). Web: Export per POST (`backup.export.submit`, `backup.export-full.submit`) mit Passwort und Bestätigung, Import mit Feld `backup_import_password`; die Felder stehen in `dontFlash`. API: `encryption=aes-256` plus Header `X-Backup-Password`, eines ohne das andere ist 422. Cron-Skript `docker/backup/hv-backup.sh` (curl `--config` mit Rechten 0600 oder systemd-Credential, `--resolve` auf 127.0.0.1, speichert nur verschlüsselte ZIPs, Aufbewahrung `HV_BACKUP_KEEP_DAYS`), Anleitung `docker/backup/README.md`. Python-Client: `backup_erstellen.py`/`backup_einspielen.py` (`hvapi.backup`, Passwort aus Datei, systemd-Credential, Befehl oder Terminal; Up- und Download gestreamt).
- **Große Backups ("### Große Backups und Wiederherstellen"):** Tabelle `backup_runs` (Modell `App\Models\BackupRun`, UUID; Typ export/import, Modus merge/replace, Status uploading → uploaded → queued → running → done/failed, Fortschritt in ganzen Prozent, Fingerabdruck). Dienste unter `app/Services/Backup/`: `BackupRuns` (Starten, Upload in Teilen mit SHA-256 je Teil – geprüft im Speicher, bevor etwas geschrieben wird –, Abschließen, Belegt- und Duplikatprüfung unter `Cache::lock`), `BackupRunner` (führt einen Lauf aus, Fehler enden als Meldung am Lauf), `BackupCleanup` (abgelaufene Uploads und Downloads, hängende Läufe, verwaiste Dateien), `BackupStorage` (Arbeitsverzeichnis `BACKUP_DIRECTORY`, Größen, freier Speicher), `BackupArchive` (Prüfen und streamendes Auspacken: Größen vor dem Lesen, Zip-Bombe, Endungen, Pfade), `BackupReplacement` (Ersetzen), `ConsistentSnapshot` (Lese-Transaktion für den Export), `ArchiveFingerprint`. Job `App\Jobs\RunBackup` (ShouldBeEncrypted, Queue-Verbindung `backup`, ein Versuch) bzw. ohne `BACKUP_QUEUE` sofort. Backup-Format 9: Gruppen tragen `uuid` (`groups.uuid`), jede Verwaltungsgruppe ist ein eigener Eintrag `data/management-groups/NNNNNN.json`. Web und API teilen `App\Http\Controllers\Concerns\HandlesBackupRuns`; Weboberfläche `resources/js/backup-runs.js` (eigene SHA-256 in `resources/js/sha256.js`, weil `crypto.subtle` nur unter HTTPS geht). Artisan: `backup:export`, `backup:import`, `backup:cleanup`, `backup:work`; im Docker-Image startet supervisord den Worker, nginx liefert fertige Exporte über eine interne location aus (`BACKUP_SENDFILE`).
- **Token-Berechtigungen ("### Berechtigungen"):** gespeichert in Sanctums Spalte `personal_access_tokens.abilities` je Token (`read`, `write`, `export`) – keine eigene Tabelle. Die Middleware `EnsureTokenAbility` verlangt `export` für `GET /backup[/full]`, `read` für andere GET-Anfragen, `write` für alles andere; `/logout` und `/version` sind frei. Neue Tokens: `[]`; Login-Token: alle drei; Tokens von vorher: `*`. Über die API kann ein Token nur Berechtigungen vergeben, die er selbst hat. Geprüft wird nur ein gespeicherter Token, keine Sitzung.
- **Hierarchisches Zurück (Brotkrumen):** `App\Services\Navigation\BreadcrumbTrail` bildet den Pfad aus Routenname und gebundenen Objekten; ein View-Composer gibt ihn an `layouts.app`, die Komponente `<x-breadcrumbs>` zeigt ihn über dem Seitentitel (Übersichten ohne Pfad). Der Pfad folgt der Verwaltungsstruktur (Verwaltungsgruppe › Verwaltungseinheit › Mieteinheit › Mietvertrag); Rechnungen und Serien stehen unter ihrer Zuordnung, Forderungen, Mietintervalle, Konten, Umbuchungen, Saldenbuchungen, Rückzahlungen und Wartungsverträge unter ihrem Objekt, Stammdaten unter ihrer Übersicht. Anlegen-Seiten nehmen das Elternobjekt aus der Adresse (z. B. `?lease_id=`), nur wenn der Benutzer es sehen darf (`Gate::allows('view')`); die Benutzerliste erscheint nur für den Administrator.
- **Unbekannte Kontakt-Einträge im Seeder:** `SeedsContacts::assertKnownKeys()` prüft die Schlüssel unter `Mieter-*` (Kontaktfelder ohne `Telefon`, plus `Dateien`), `Rechnungssteller-*` (Kontaktfelder plus `Kundenaccount-*`), `Kundenaccount-*` (`Kundenummer`, `Beschreibung`, `Lastschrift`, `Notizen`) und `Vermieter-*`; ein unbekannter Eintrag bricht mit dem ähnlichsten erlaubten Namen ab (Levenshtein ≤ 3).
- **Dokumentenplatzhalter ("#### Dokumente", "##### Überprüfung auf fehlende Dokumente"):** `lease_documents.slot` (Enum `App\Enums\LeaseDocumentSlot`, höchstens ein Dokument je Mietvertrag und Platzhalter, ein neuer Upload ersetzt die Datei) und `description` für weitere Dokumente (ohne Platzhalter, max. 255 Zeichen); Tabelle `lease_document_checks` (Checkbox „Prüfen“ je Mietvertrag, ohne Eintrag geprüft) und `group_document_warnings` (je Benutzergruppe `active` und `warning_start`, Enum `DocumentWarningStart`; ohne Eintrag gilt die Konzept-Tabelle). „Systemweit“ ist die Einstellung der Benutzergruppe (Administrationsseite, nur Admins der Gruppe und der Administrator). „Mietvertrag hinterlegt“ beginnt mit dem Hochladen der Datei im Platzhalter „Mietvertrag“; die Kautions-Platzhalter werden auch ohne Kautionsbetrag geprüft (abschalten per Checkbox). Ein Platzhalter fehlt, wenn die Gruppe ihn prüft, die Checkbox gesetzt ist, keine Datei da ist und der Zeitpunkt erreicht ist (ohne Vertragsende keine Warnung „Ende Mietvertrag“). Gekoppelte Mietverträge (`coupled_to_lease_id`) werden nie geprüft: alle Platzhalter „nicht geprüft“, nie in „Fehlende Dokumente“; die API meldet `coupled: true`. Eine Logik für Web, API, Seeder und Backup: `App\Services\LeaseDocuments\{LeaseDocumentSlots, DocumentWarningSettings, MissingDocuments}`. Web: Platzhaltertabelle auf der Mietvertragsseite, Seite „Fehlende Dokumente“, Hinweis auf dem Dashboard. API: Felder `slot`/`description` bei `POST /api/leases/{id}/documents`, `GET /api/leases/{id}/document-status`, `PUT /api/leases/{id}/document-checks`, `GET`/`PUT /api/groups/{id}/document-warnings`, `GET /api/missing-documents`. Seeder: `Dokumente` unter `Mietvertrag-*` (Platzhalter mit `Datei`/`Aktiv`, `Other` mit `Datei-*`), `Dokumenten-Warnung` unter `Group-*` (`Aktiv`, `WarnungAb`; auch „Begin Mietvertrag“ und „Mietvertrag exisitier“ werden verstanden). Python-Client: `slot_document()`, `lease_document(…, description=)`, `document_status()`, `document_checks()`, `document_warnings()`, `missing_documents()`.
- **Tags ("#### Tags"):** Tabelle `tags` je Benutzergruppe (`group_id`, `name`, `name_key` = kleingeschriebener Name, eindeutig je Gruppe) und die Verknüpfungen `invoice_tag`/`settlement_claim_tag` mit Fremdschlüsseln (verschwinden mit Tag oder Datensatz). Ein Tag liegt in der Benutzergruppe der Verwaltungsgruppe seines Datensatzes; ein unbekannter Name legt es an, Groß-/Kleinschreibung zählt nicht, die erste Schreibweise bleibt. Namen: getrimmt, max. 50 Zeichen, kein Komma (Trenner im Formular), höchstens 30 Tags je Datensatz. Ungenutzte Tags bleiben bis zum Löschen; löschen (gruppenweit) nur Admins der Gruppe und der Administrator (`TagPolicy`), auf der Administrationsseite der Gruppe. Eine Logik für Web, API, Seeder und Backup: `App\Services\Tags\RecordTags`; beim Verschieben einer Verwaltungsgruppe zieht `TagTransfer` die Tags mit (gleichnamige verwenden, geteilte kopieren, sonst verschieben). Web: Textfeld „Tags“ mit Vorschlägen, Suchkriterium „Tag“ in „Rechnungen finden“ (zeigt zusätzlich die Forderungen mit dem Tag). API: `GET /api/tags[?group_id&name]`, `GET`/`DELETE /api/tags/{id}`, `GET /api/tags/{id}/invoices` und `…/settlement-claims`, `PUT /api/invoices/{id}/tags`, `PUT /api/settlement-claims/{id}/tags`, Feld `tags` beim Anlegen/Bearbeiten, Filter `tag` bei `GET /api/invoices`. Seeder: `Tag` unter Rechnung-* und Forderung-* (setzt genau diese Tags). Python-Client: `tags=` bei `invoice()`/`settlement_claim()`, `tag()`, `tags()`, `delete_tag()`.
- **Softwareversion:** Datei `VERSION` im Projektverzeichnis (SemVer), `App\Support\AppVersion`, `GET /api/version`. Im Docker-Image schreibt der Build sie (`ARG APP_VERSION`, berechnet von `.github/scripts/image-version.sh`: `1.2.3+20261223T1030Z` bzw. `0.0.0-g<commit>+…`; lokal über `APP_VERSION` in `docker-compose.build.yml`). Angezeigt wird sie nur angemeldeten Benutzern: Fußzeile des App-Layouts (`<x-app-footer>`) und Profilabschnitt „Über“ mit Bauzeitpunkt, Commit, Lizenz und Quellcode (`App\Support\AboutInfo`, `config/about.php`, `HV_SOURCE_URL`). Metadaten der Exporte: `app_version` im Kopf von `backup.json` (das Datenformat `version` bleibt), Creator der PDFs (`Hausverwaltung <Version>`). Beim Import nennt die Meldung die Version des Backups und warnt, wenn sie neuer ist als die laufende (Stände ohne Tag werden nicht verglichen). Der Container meldet die Version beim Start im Log.
- **Weitere Berichte über die API:** Steuerübersicht (`/api/management-groups/{id}/tax-overview`), Kontoübersicht (`…/account-overview`), Feinübersicht (`/api/accounts/{id}/statement`) nicht zugeordnete Buchungen (`/api/unassigned-bookings`) und Zahlungen ohne Kategorie (`/api/unassigned-payments`). Die Berechnung teilen Web und API (`App\Services\Reports\TaxOverview`, `App\Services\Accounts\AccountStatement`, `FinancialOverviewService::accountBalances`, `UnassignedBookingFinder`, `UnassignedPaymentFinder`; die Regel "ohne Kategorie" steht einmal in `InvoiceTerms::hasAllocation()` und gilt auch für die Umlage in `PaymentShares`).
- **Benutzer:** CRUD unter /users (nur eingeloggt). Beim Anlegen eines Benutzers (Registrierung oder Benutzerverwaltung) erstellt ein User-Observer automatisch eine Benutzergruppe und ordnet den Benutzer als Besitzer (admin) zu.
- **Ressourcen (CRUD):** Benutzergruppen, Benutzer, Verwaltungsgruppen, Verwaltungseinheiten, Mieteinheiten, Mieter, Mietverträge, Rechnungssteller, Rechnungen, Kostenkategorien, Kosten – jeweils mit Index, Erstellen, Bearbeiten, Anzeigen, Löschen wo fachlich vorgesehen.
- **Kostenkategorien – Unterkategorien:** Eine Kategorie kann per Name-Suffix (`CostCategory::SEPARATOR`, `"::"`) beliebig tief verschachtelt werden, z. B. "Hauswart::Winterdienst". Beim Anlegen wählt man dazu im Formular eine bereits existierende Kategorie (Haupt- oder Unterkategorie) als Überkategorie; `is_relevant_for_billing`/`is_tax_relevant` werden dann unabhängig vom übermittelten Formularwert immer von der Hauptkategorie (dem obersten Segment) übernommen – erzwungen serverseitig durch `CostCategoryObserver`, nicht nur im Formular. Ändert sich die Relevanz der Hauptkategorie, wird sie auf alle Unterkategorien (jeder Tiefe) kaskadiert. In der Kostenkategorien-Übersicht sind die beiden Haken bei Unterkategorien deshalb nur les-, nicht bearbeitbar.
- **Rechnungen:** Beim Anlegen und Bearbeiten einer Rechnung können Kostenzeilen (Kosten) mit Zuordnung (Verwaltungsgruppe, Verwaltungseinheit oder Mieteinheit), Abrechnungsintervall, Kategorie und Betrag gepflegt werden. Die zur gewählten Zuordnung passenden Abrechnungsintervalle werden serverseitig pro Zuordnung bereitgestellt (billingIntervalsByCostable) und im Formular per JavaScript dynamisch gefiltert.
- **Serien** ("#### Serie"): Tabelle `invoice_series` mit Aufteilung `invoice_series_allocations`; eine Rechnung verweist über `invoices.invoice_series_id` (beim Löschen der Serie NULL), eine Prognosezeile über `costs.invoice_series_id` (ohne `invoice_id`, beim Löschen der Serie mitgelöscht). Gemeinsame Logik für Web, API, Seeder und Backup: `App\Services\InvoiceSeries\SeriesRecorder` (Anlegen/Ändern, fachliche Prüfungen), `SeriesMembership` (passt eine Rechnung zur Serie? – geprüft in `InvoiceObserver`), `SeriesForecast` (Termine, Erfüllung, Prognose; die Prognose wird bei jeder Neuberechnung ersetzt). Neu berechnet wird über `InvoiceObserver` (Verweis, Betrag, wirksamer Betrag, Löschen), `CostObserver` (Rechnung, Abrechnungsintervall oder Periode einer Kostenzeile) und `ForecastRefresher::refreshManagementGroup()` (Prognosemodus). Prognosezeilen erscheinen in "Prognostizierte Ausgaben" (gemeinsam mit den Rechnungen desselben Rechnungsstellers und Kundenaccounts) und in der Übersicht aller Buchungen als „(Prognose)“, nie bei den offenen Zahlungen. Web `/invoice-series` (Navigation „Serien“), API `/api/invoice-series` (Detail mit `terms`), Python-Client `series()` und `invoice(…, series=…)`, Seeder-Block `Serien`. Backup: `invoice_series` je Verwaltungsgruppe und `series_ref` je Rechnung; die Prognose wird beim Import neu berechnet. Beim Wechsel der Benutzergruppe ziehen Rechnungssteller und Kategorien der Serien mit um. Prognosehorizont unbefristeter Rechnungen und Serien: `config/invoices.php` (`INVOICE_FORECAST_HORIZON_YEARS`, Standard 1, auf 0–10 begrenzt).
- **Rechnungen – Intervall-\* (nur Testdaten-Seeder):** Eine wiederkehrende Rechnung (nicht "einmalig"/"händisch") kann in `seeddata.yaml` per "Intervall-\*" ihren Betrag und/oder ihre Zuordnung ab einem bestimmten Datum ändern, ohne die Wiederholung selbst zu unterbrechen (z. B. eine Lohnerhöhung innerhalb desselben Arbeitsvertrags) – `SeedsInvoicesAndCosts::resolveCostIntervals()`/`seedIntervalCostAllocations()`. Ein Betrag bzw. Anfang/Ende auf der Rechnung selbst ist dann nicht mehr erlaubt (ergibt sich aus dem ersten/letzten Intervall); die Intervalle müssen lückenlos aneinander anschließen; entweder hat jedes Intervall eine eigene Zuordnung oder keins (dann gilt die der Rechnung für alle) – alles serverseitig beim Seeden erzwungen. Eine optionale "Notiz" je Intervall landet auf `costs.note` der in diesem Zeitraum erzeugten Kostenzeilen (aktuell nicht in der Kosten-Tabelle/im Formular angezeigt).
- **Testdaten-Seeder – keine stillen Abbrüche:** Fehlt irgendwo im Seeder (Account, Sharegroup, Verwaltungsgruppe/Konto/Abrechnungsintervall, Verwaltungseinheit, Mieteinheit, Mietvertrag/Mietintervall, Mieter/Rechnungssteller/Kundenaccount/Vermieter, Template, Rechnung/Buchung/Forderung/Umbuchung) eine Pflichtangabe oder referenziert ein Eintrag etwas nicht Existierendes, bricht `TestDataSeeder` mit einer `\RuntimeException` ab, statt den betroffenen Eintrag (und alles darunter Verschachtelte) stillschweigend zu überspringen (Nutzerfeedback: "Niemals stillschweigend Daten überspringen" – zuvor verschwand z. B. eine Rechnung ganz ohne Meldung, wenn ihr "Rechnungsdatum" fehlte). Ausnahmen bleiben bewusste, gültige Konfigurationen bzw. Fälle, die nicht spurlos verschwinden: eine Rechnung ohne jede "Zuordnung" (weder rechnungsweit noch je Intervall – dann bewusst keine Kategorisierung); eine leere/fehlende `seeddata.yaml` selbst (Konzept.md "## Testdaten": "Wenn die Datei leer ist oder nicht existiert soll kein Fehler gebracht werden"); sowie eine "Zahlung", die in kein Mietintervall des Mietvertrags fällt (z. B. an einer Vorvertrag/Nachfolgevertrag-Grenze) – sie bleibt "offen" statt gebucht und ist über "Detailbild offene Zahlungen" auffindbar, statt den ganzen Seed-Lauf abzubrechen. Ein "Buchungen"-Wert, der kein YAML-Listenformat hat (z. B. "Buchungen: 3.1.2026" statt "Buchungen:\n  - 3.1.2026"), ist ebenfalls ein Fehler beim Seeden statt eines stillschweigend wie "kein Buchungen" behandelten Formatfehlers. Ebenso eine Rechnung ohne Intervall-\*, deren "Betrag" fehlt oder leer ist – das ergab bislang stillschweigend 0,00 € (samt jeder wiederkehrenden Periode, aber ohne jede Buchung).
- **Testdaten-Seeder – Rechnungs-Erkennung berücksichtigt die Beschreibung:** Der "schon vorhanden"-Abgleich beim Anlegen einer Rechnung (`seedInvoice()`) verglich bislang nur Rechnungssteller, Zuordnung (Verwaltungsgruppe/-einheit/Mieteinheit/Mietvertrag), Rechnungsdatum und Betrag – zwei rechnerisch identische, aber inhaltlich verschiedene Rechnungen (z. B. zwei gleich hohe Kontogebühren derselben Bank am selben Tag für unterschiedliche Personen) verschmolzen dadurch beim Seeden zu einer einzigen; die zweite Rechnung fand "sich selbst" (die erste) bereits vorhanden, ihre eigenen Kosten wurden nie erzeugt. Die Beschreibung ist jetzt Teil des Abgleichs.
- **Testdaten-Seeder – Account "From-File":** Ein `Account-*` kann statt seiner Felder direkt nur ein `From-File` mit dem Pfad einer eigenen YAML-Datei enthalten (analog zu Template und Buchungen) – `TestDataSeeder::resolveAccountFromFile()`, aufgelöst einmalig vor beiden Durchläufen über `$accountsByKey` (Account- und Sharegroup-Seeding), damit eine Sharegroup auch einen per `From-File` geladenen Account referenzieren kann. `From-File` muss der einzige Knoten unter `Account-*` sein (sonst Fehler beim Seeden); die referenzierte Datei kann die Account-Felder direkt enthalten oder in einem `Account`/`Account-*`-Wrapper.
- **Testdaten-Seeder – widersprüchliches "Abrechnungsintervall" über Jahresdateien hinweg:** "Abrechnungsintervall" auf einer Rechnung pinnt ALLE ihre Kostenzeilen auf ein einziges Abrechnungsintervall. Setzen zwei "Buchungen"-Jahresdateien für dieselbe Rechnung (per "Buchung-*"-Familie bereits schlüsselsicher zusammengeführt, siehe `mergeKeyFamily()`) je ein unterschiedliches "Abrechnungsintervall", bricht `mergeBuchungenData()` jetzt mit `\RuntimeException` ab, statt das der zuletzt gemergten Datei stillschweigend gewinnen zu lassen (was sonst auch die Buchungen der anderen Datei falsch mitgepinnt hätte).
- **Übersicht aller Rechnungen:** Analog zur "Übersicht Mietverträge" (`show_expired`) blendet `/invoices` erledigte Rechnungen standardmäßig aus, umschaltbar per `show_completed`-Query-Parameter. `Invoice::isFullyPaid()` definiert "erledigt": mindestens eine Kostenzeile UND jeder Termin vollständig bezahlt (`App\Services\Payments\InvoiceTerms`). Eine Rechnung ganz ohne Kostenzeilen gilt bewusst nicht als erledigt und bleibt sichtbar. Der Filter läuft in SQL (`Invoice::scopeUnsettled()`, Summen je Termin aus `costs` und `invoice_payments`), damit `paginate()` weiterhin über die tatsächliche Gesamtzahl arbeitet. `Invoice::bookingRangeStart()`/`bookingRangeEnd()` liefern bei einer einmaligen Rechnung ihr eigenes `booking_date` (Ende `null`), bei einer wiederkehrenden das früheste/späteste Zahlungsdatum.
- **Tests:** Feature-Tests (Dashboard, Auth, Registrierung, Profil, Passwort-Reset/-Update/-Confirm, E-Mail-Verifizierung) und Unit-Tests (u. a. CostCategory, Invoice). CostCategorySeeder legt die genannten Kostenkategorien an.
- **Templates (Betriebskostenabrechnung):** Vorlagen für die Betriebskostenabrechnung können angelegt und bearbeitet werden (CRUD). Jeder Verwaltungsgruppe kann ein Standard-Template zugeordnet werden. Die Abrechnung pro Verwaltungseinheit/Abrechnungsintervall mit PDF-Export ist vorgesehen (Blade-basiert).
- **Wartungsverträge:** Wartungsverträge (z. B. Rauchwarnanlage, Belüftung) können pro Verwaltungsgruppe mit Name, Typ, Anbieter und Laufzeit erfasst werden (CRUD).
- **Template-Variable `$bookingsByLevel`:** `BillingStatementController::bookingsByAssignmentLevel()` sammelt die bezahlten Anteile (je Zahlung des Termins, umgelegt; `App\Services\Payments\PaymentShares`) der abrechnungsrelevanten Kostenzeilen aller vier Stufen (Verwaltungsgruppe, Verwaltungseinheit, jede Mieteinheit, jeder in diesem Abrechnungsintervall relevante Mietvertrag) und gruppiert sie Ebene → Kategorie → Buchungen (Datum/Empfänger/Beschreibung/Betrag), in fester Stufen-Reihenfolge; eine Ebene bzw. Kategorie ohne Buchung fehlt als Schlüssel, statt als leere Liste zu erscheinen. `Cost::assignmentLevelLabel()` liefert dafür den reinen Ebenennamen (ohne Instanzdetail, anders als `costableLabel()`). Auf der Einzelabrechnung eines Mietvertrags enthält die Ebene „Mietvertrag" bewusst nur dessen eigene individuelle Buchungen (Datenschutz: kein anderer Mieter). Im Standard-Template unter „Anlage: Buchungsübersicht" gerendert, auf einer eigenen Seite (`page-break-before`), wie gefordert; ebenso neu im Standard-Template: „Monatliche Nebenkosten" über die bereits vorhandene, bisher ungenutzte Variable `$costsByMonth`. Für „Template überprüfen"/die Testdaten-Vorschau liefert `FakeBillingStatementData` passende Beispieldaten.
- **Leerstand als 0-Personenhaushalt (Redesign):** Konzept.md "##### Leerstände": "Berechnet werden diese mit einem 0 Personenhaushalt. Ansonsten werden sie wie ein Mieter gehandhabt." Löst die frühere separate Leerstand-Übersicht mit eigener Ergänzungsrechnung ab (siehe Changelog): `BillingCostAllocationService::vacancyLeaseEntries()` baut pro Leerstands-Lücke (siehe `vacancyGaps()`) einer abrechnungsrelevanten Mieteinheit einen nie persistierten "Phantom-Mietvertrag" und lässt ihn durch dieselbe `allocateForLease()`-Pipeline laufen wie einen echten – eine nicht gespeicherte `Lease` liefert für jede darauf angewiesene Relation (`leaseIntervals`, `tenants`, `costs`) automatisch eine leere Collection/Query (Fremdschlüssel-Wert `null` → Eloquent baut daraus ein nie treffendes `whereNull`), wodurch Personenmonate = 0 und individuelle Kosten = 0 von selbst herauskommen, ohne jeden Sonderfall in `allocateForLease()`. Fläche- und Mieteinheit-Schlüssel bleiben dagegen real. Diese Einträge werden `BillingStatementController::show()`/`pdf()` (der KOMBINIERTEN Abrechnung, nicht der Einzelabrechnung/dem ZIP) mit `isVacancy: true` beigemischt und erscheinen im Standard-Template als eigener Abschnitt ohne Anschreiben ("Leerstand" statt Mietername), mit eigenem Kostenanteil je Stufe/Kategorie und – Konzept.md: "Zu diesem Leerstand müssen auch Forderungen ... verbucht werden" – ihren verbuchten `SettlementClaim`s (Forderung mit `rental_unit_id` statt `lease_id`, erzwungen in `SettlementClaimController::resolveOwner()`, nie beides/nie keines, nicht per DB-Constraint). Die Verwaltungseinheiten-Seite zeigt unter "Leerstand" nur noch die Zeiträume plus Forderungsverwaltung (Anlegen/Löschen); die eigentliche Kostenberechnung findet direkt in der echten Betriebskostenabrechnung statt, reconciled dadurch per Konstruktion exakt (keine separate Ergänzungsrechnung mehr nötig).
- **Berechnung neue Vorauszahlung – Glättung:** `BillingCostAllocationService::suggestedMonthlyUtilityAdvance()` rundet den rohen Vorschlag weiterhin auf volle 10 Cent/m² auf, prüft ihn danach aber gegen die bisherige Vorauszahlung (Konzept.md "##### Berechnung neue Vorauszahlung"): läuft der Mietvertrag noch keine 3 Monate (gemessen vom Vertragsbeginn bis zum Ende des Abrechnungsintervalls), bleibt die bisherige Vorauszahlung unverändert; sonst ändert sie sich nur bei einer Reduzierung unter 90 % oder einer Erhöhung über 105 % der bisherigen – innerhalb dieser Bandbreite bleibt sie ebenfalls unverändert, um triviale Anpassungen zu vermeiden.
- **Rechnungen finden:** `/invoices` hat einen aufklappbaren Suchdialog (Konzept.md "#### Rechnungen findem") mit den spezifizierten Kriterien: Rechnungssteller (und dessen Accounts, `invoice_issuer_id`/`invoice_issuer_account_id`), Rechnungsdatum-Zeitraum, Betragsbereich, Kategorie (`whereHas('costs', ...)`, da eine Rechnung über ihre Kostenzeilen mehrere Kategorien haben kann), Beschreibung (Teilstring), Buchungsdatum-Zeitraum (sowohl die Rechnung selbst als auch jede ihrer Kostenzeilen), ob ein Beleg (Datei) vorhanden ist, sowie die Rechnungsnummer (ebenfalls Teilstring). Per `AskUserQuestion` geklärt: statt eines vollen, verschachtelten UND/ODER-Ausdrucksbaums verknüpft ein globaler Schalter (`match=all|any`) alle ausgefüllten Kriterien einheitlich; `InvoiceController::applySearch()` baut dafür eine Liste von Query-Closures und kombiniert sie je nach Schalter mit `where()` oder `orWhere()`. Ist mindestens ein Kriterium ausgefüllt (`InvoiceController::SEARCH_FIELDS`), entfällt das Ausblenden erledigter Rechnungen; statt „Erledigte Rechnungen einblenden“ steht dann ein Hinweis. Die API (`GET /api/invoices`) bleibt unverändert: dort entscheidet weiter `show_completed`.
- **Individuelle Kosten nicht mit der Mietdauer skaliert:** Konzept.md "#### Berechnung": "Nur die Kosten mit individueller Abrechnung auf einen Mieter werden nicht mit der Mietdauer skaliert. Diese werden 1:1 übernommen." `BillingCostAllocationService::allocateForLease()`s Stufe 4 (Mietvertrags-Ebene, Abrechnungsschlüssel "individual") übergibt `allocateLevelCosts()` deshalb keinen `$timeFactor` mehr (Default 1.0), anders als die drei anderen Stufen – eine individuell zugewiesene Kostenzeile (z. B. ein von diesem Mieter verursachter Schaden) gehört ihm in voller Höhe, unabhängig von seinem Zeitanteil am Abrechnungsintervall.
- **"Wohnfläche (Verwaltungsgruppe)"/"Wohneinheiten (Verwaltungsgruppe)" nur bei tatsächlichen Stufe-1-Kosten:** Im Standard-Template stehen diese beiden Info-Tabellen-Zeilen sowie die vier Stufen-Kostentabellen ("Verwaltungsgruppe", "Objekt", "Mieteinheit", "Individuell") hinter `@if (abs($entry['allocatedCosts']['byStage'][...]['total']) > 0.001)` – ohne abrechnungsrelevante Buchungen auf der jeweiligen Ebene ist der Wert für diesen Mietvertrag irrelevant und wird nicht angezeigt. Bewusst `abs(...) > 0.001` statt eines bloßen `> 0`: eine Gutschrift/Rückerstattung auf dieser Ebene ergibt einen negativen Stufen-Anteil, der bei einem reinen `> 0`-Vergleich fälschlich als "keine Kosten" gegolten und die Zeile/Tabelle trotz echter, ungleich-null Buchungen ausgeblendet hätte; `0.001` statt eines exakten `!= 0` fängt zusätzlich Rundungsrauschen ab. "Wohnfläche (Verwaltungseinheit)"/"(Mietvertrag)" bleiben unbedingt sichtbar.
- **DIN-5008-Fensterumschlag + höhenrobuste Kopf-/Fußzeile:** `BillingTemplateRenderer::renderPdf()` setzt mPDFs `setAutoTopMargin`/`setAutoBottomMargin` auf `stretch` – eine Kopf-/Fußzeile, die höher ist als der im Template deklarierte `@page`-margin, schiebt den Content-Bereich automatisch weiter, statt ihn zu überlappen. Das Standard-Template positioniert Absenderzeile + Anschrift zusätzlich als eigenes `.address-window` absolut auf den DIN-5008-Koordinaten (20mm/27mm, 85mm x 45mm), unabhängig von einer variabel hohen Kopfzeile.
- **`BillingTemplate.css_content` (Formatierung getrennt vom Content):** Konzept.md "### Template": "Der Content soll von der Formatierung getrennt sein. Damit lassen sich Templates besser kopieren, wenn Anpassungen gemacht werden müssen." Neue optionale Spalte `css_content` (in der bestehenden `billing_templates`-Basismigration ergänzt, keine neue Migration). `BillingTemplateRenderer::render()`/`renderPdf()` führen Content und `css_content` beim Rendern zusammen (Konzept.md: "Beim Erstellen der Betriebskostenabrechnung muss dann der Content und die Formatierung zusammen gebracht werden.") – bei `render()` (HTML-Vorschau) wird die (Blade-gerenderte) CSS in den `<head>` eingefügt, bei `renderPdf()` mit einer eventuell im Content selbst noch vorhandenen `<style>` (Altbestand) zusammengeführt, bevor beides an mPDF geht. `BillingTemplateController` (store/update/preview/check/duplicate) sowie `SeedsBillingTemplates` (`[CSS-Content]` in der Testdaten-YAML, analog zu Header/Content/Footer) unterstützen das neue Feld durchgängig; das Standard-Template selbst nutzt es bereits (`BillingTemplateSeeder::defaultCss()`).

- **Statistik ("### Statistik"):** Gemeinsame Logik für Web und API in `App\Services\Reports\BillingStatistics` und `App\Services\Reports\AnnualStatement`.
  - **Betriebskostenabrechnung:** `forManagementUnit()` und `forManagementGroup()`.
    - Ausgaben: abrechnungsrelevante Kostenzeilen des Abrechnungsintervalls, dieselbe Grundlage wie die Berechnung. Für eine VE zählen ihre eigenen Kosten, die ihrer Mieteinheiten und Mietverträge voll, die Kosten der VG mit dem Anteil der VE nach Abrechnungsschlüssel (Fläche, Personenmonate, relevante Mieteinheiten VE ÷ VG, aus `precomputeForStatement()`). „Individuell“ ist oberhalb des Mietvertrags nicht umlegbar. Für die VG zählen alle Ebenen voll. Kostenzeilen von Rechnungen mit `settled_via_billing` fehlen: Das sind „virtuelle“ Rechnungen an die Mieter, die tatsächlich bezahlte Kosten (z. B. Heizkosten mit Schlüssel „individuell“ an der VE) in die Abrechnung bringen; sie würden sonst doppelt zählen. Was die Mieter schulden, bleibt im berechneten Saldo. Kostenzeilen zählen erst ab ihrem Termin (`period_date` ≤ heute).
    - Einnahmen je abgerechnetem Mietvertrag (`BillingStatementLeaseResolver`, samt aufgenommener Vorverträge in `absorbedLeases`): gebucht sind die gebuchten Mietzahlungen der Monate des Zeitraums (`utility_amount` abzüglich der Vorauszahlung gekoppelter Mietverträge) samt den gebuchten Sondervorauszahlungen des Intervalls und die Forderungen mit Buchungsdatum. Offen sind die Forderungen ohne Buchungsdatum; ohne erfasste Forderung ist es das berechnete Ergebnis (`BillingBalance::result()`: `allocateForLease()['total']` − Soll-Vorauszahlungen − gebuchte Sondervorauszahlungen), aber erst ab dem letzten Tag des Abrechnungszeitraums. Leerstände (Forderungen an der Mieteinheit) zählen nur mit erfassten Forderungen.
    - Daneben die Differenz (Ausgaben − Einnahmen) und €/m²/Monat: Ausgaben ÷ Fläche der abrechnungsrelevanten Mieteinheiten ÷ Monate des Intervalls.
    - Ein Abrechnungsintervall einer anderen VG wird abgelehnt (Service: `InvalidArgumentException`, Web/API: 404).
    - Web: aufklappbarer Block „Statistik“ je Abrechnungsintervall auf den Seiten der VE und der VG. Er wird beim ersten Aufklappen geladen (`resources/js/lazy-details.js`, Routen `billing-statistics.management-unit`/`-group`), damit nicht jedes Intervall vorab gerechnet wird.
    - API: `GET /api/management-units/{id}/billing-intervals/{id}/statistics`, `GET /api/management-groups/{id}/billing-intervals/{id}/statistics`.
    - Bewusst nicht in der PDF: Die Statistik enthält Beträge aller Mieter.
  - **Jahresabschluss:** `for()` je Verwaltungsgruppe, `forGroup()` je Benutzergruppe, nur über die für den Betrachter sichtbaren Verwaltungsgruppen (`ManagementGroup::visibleTo`; der Administrator sieht Benutzergruppen, nicht aber deren Verwaltungsgruppen).
    - Grundlage ist der Geldfluss: Mietzahlungen und Forderungen (an Mietvertrag oder Mieteinheit) mit Buchungsdatum im Jahr; Rechnungszahlungen mit Zahlungsdatum im Jahr, über `PaymentShares` auf die Kategorien umgelegt, aller Ebenen.
    - Ausgaben als Baum nach `CostCategory::SEPARATOR`. Abrechnungsrelevante Kategorien hängen unter dem Sammelknoten „Betriebskosten“ (`AnnualStatement::OPERATING_COSTS_PATH`). Jeder Knoten hat `own` (nur diese Kategorie) und `total` (mit Unterkategorien); fehlende Überkategorien entstehen mit `own` = 0.
    - Mit Kontensystem: Stand zu Jahresbeginn und -ende je Konto (`FinancialOverviewService::accountBalances`) mit der Veränderung `change` = Jahresende − Jahresbeginn je Konto und in Summe; abgeglichen wird sie mit der Differenz `difference` (Einnahmen − Ausgaben der Verwaltungsgruppen mit Kontensystem), `deviation` = `change` − `difference` − `externalRepayments`. Bei einer Benutzergruppe zählen nur Verwaltungsgruppen mit Kontensystem. Die Konten stehen nach Kontoart sortiert, `types` enthält Stand und Veränderung je Art.
    - Kreditverlauf (`App\Services\Accounts\LoanHistory`, Geometrie `App\Support\StepChart`): je Tag mit Buchungen der Stand aller einbezogenen Kredite am Tagesende aus dem `AccountLedger`, bis heute fortgeschrieben; `gross` = Restschuld + kumulierte Buchungen der Arten `loan_repayment` und `external_repayment`. Das Diagramm ist ein auf dem Server gezeichnetes SVG (kein JavaScript, keine Bibliothek). Web: Feinübersicht des Kredits, `/management-groups/{id}/loan-history` (nachgeladener Block); API: `GET /api/accounts/{id}/loan-history`, `GET /api/management-groups/{id}/loan-history`.
    - Tilgungen: Der Anteil der Kategorien mit `is_loan_repayment` an Zahlungen von Rechnungen mit Darlehenskonto (`LoanRepayments`) fehlt bei den Ausgaben und steht unter `repayments` (`invoices`), zusammen mit den externen Sondertilgungen des Jahres (`external`). Er bleibt Teil der Differenz der Konten, weil er dem Kredit gutgeschrieben wird.
    - Web: `/management-groups/{id}/annual-statement`, `/groups/{id}/annual-statement`; API: `GET /api/management-groups/{id}/annual-statement`, `GET /api/groups/{id}/annual-statement`. Das Berichtsjahr prüft `App\Support\ReportYear` für Web und API gleich.

Geplant bzw. in Ausarbeitung: Auslastungsübersichten. Belege gibt es inzwischen für Rechnungen (beliebig viele je Rechnung), Forderungen und Umbuchungen (je einer); Mietzahlungen haben keinen eigenen Beleg.

Weitere Sprachen und erweiterte Berechtigungslogik (z. B. sichtbare Daten abhängig von Benutzergruppe) können auf dieser Basis ergänzt werden.

## UI
### Themes
Jeder Benutzer kann ein Theme auswählen. Der Default-Zustand soll ein ansprechendes, zeitgemäßes Design sein.
Themes sollen auch über eine Konfiguration (css) erstellbar sein.
Es soll ein optionales "Matrix"-Theme in NCurse-Design mit hell- und dunkelgrünen Vordergrund sowie schwarzen (hauptsächlich) und grauen(akzente) Hintergrund sein.
Außerdem soll ein Theme enthalten sein, der an Norton Commander erinnert.
Bau das Theme-Management so, dass jeder Nutzer sein eigenen Theme erstellen kann. In dem Dialog sollen die bereits vorhandenen CSS Elemente aufgeführt sein.
Außerdem soll ersichtlich sein, welche nicht berücksichtigt sind, weil z.B. nach der Theme Erstellung weiter CSS Elemente dazu gekommen sind.
Themes können auch kopiert werden. So kann man ein internes Theme adaptieren.

## Testdaten
Erstelle einen Seeder, der die Datei seeddata.yaml ausliest und die Datenbank mit den Daten füllt. Wenn die Datei leer ist oder nicht existiert soll kein Fehler gebracht werden.
Die yaml Datei hat folgenden Aufbau.
Attribute, die in eckigen Klammern sind sind optional. Attribute, die ein "*" im Namen haben können an der Stelle beliebig oft vorhanden sein. Beliebige Werte sind mit einen leeren String markiert.
Wenn nur bestimmte Werte möglich sind, werden diese durch einen senkrechten Strich "|" von einander getrennt. Beliebige Zahlenwerte werden durch eine 0 gekennzeichnet. Nicht vorhandene Werte durch "null".
Beträge und Größen dürfen als Text mit Dezimalkomma oder -punkt, Tausenderpunkten und "€" angegeben werden (z. B. "108,30", "108.30", "22.500,00 €"). Ein einzelner Punkt vor genau drei Ziffern ("1.500") ist mehrdeutig; er bricht den Seed ebenso ab wie ein unlesbarer Betrag.
Optional kann auch eine Rechnung angeben werden. Dies ist ein relativer Pfad zu einer Datei, die dann hochgeladen wird und der Rechnung zugeordnet wird. Eine Rechnung kann mehrere Belege haben (z. B. Rechnung und Korrektur bzw. Gutschrift); dann steht unter "Rechnung" eine Liste von Pfaden.

```yaml
lang: "de"

[Account-*]:
  Name: ""
  Passwort: ""

  Vermieter-*:
    [Firma]: null | ""
    [Name]: ""
    Straße: ""
    PLZ: 01234
    Ort: ""
    [IBAN]: ""
    [BIC]: ""


  [Verwaltungsgruppe-*]:
    [Beschreibung]: ""
    [Kontosystem]: false | true

    [Vermieter-*]: # Aufbau wie eine Ebene höher

    [Intervall-*]:
      Start: Datum
      Ende: Datum
      [Beschreibung]: ""

    [Konto-*]:
      Name: "Defaultkonto"
      [Beschreibung]: ""
      [Initial]: 0.00
      [Default]: false | true
      [Art]: Bankkonto | Kredit | Einlage  # Standard: Bankkonto
      Startdatum: Datum

    [Anlagegut-*]:  # Anlagegut ohne Rechnung (Konzept.md "#### Abschreibungen (AfA)"); auch unter einer Verwaltungseinheit
      Bezeichnung: ""
      [Art]: beweglich | Gebäude  # Standard: beweglich
      Anschaffung: Datum
      Betrag: 0,00€
      [Nutzungsdauer]: 0  # Jahre; genau eines von Nutzungsdauer und AfA-Satz
      [AfA-Satz]: 0,00  # Prozent je Jahr
      [Abgang]: Datum
      [Abgangsart]: Verkauf | Verschrottung  # Pflicht mit Abgang
      [Notiz]: ""

    [Verwaltungseinheit-*]:
      Straße: ""
      PLZ:  0
      Stadt: ""
      [Beschreibung]: ""

      [Mieteinheit-*]:
        Typ: "Wohnung" | "Garage" | "Stellplatz" | "Haus" | "Sonstiges"
        Größe: null | 0
        [Beschreibung]: ""
        Abrechnungsrelevant: true | false
        Etage: null | 0

        [Mietvertrag-*]:
          [MieterId]: ""
          [MieterId-*]: ""
          [Mietvertrag]: ""
          Beginn: Datum
          [Ende]: null | Datum
          Mietpreistyp: "Fix" | "Staffel" | "Index"
          Kaltmiete: Betrag
          Nebenkosten: Betrag
          [Kaution]: Betrag
          [MinLaufzeit]: 0
          [Notiz]: ""
          [Dateien]:   # oder ein einzelner Pfad: Dateien: LOCAL_PATH
            - Datei 1
            - Datei n
          Kundigungsfrist: ""
          [Vorvertrag]: false | true

          [Intervall-*]:
            [Beginn]: Datum
            Ende: null | Datum
            [Kaltmiete]: Betrag
            [Nebenkosten]: Betrag
            Personen: 0
            [Notiz]: ""

          [Dokumente]: 
            [DSGVO]:  # DSGVO
              [Datei]:  # Lokaler Pfand
              [Aktiv]: true | false
            [Mietvertrag]:  # Mietvertrag
              [Datei]:  # Lokaler Pfand
              [Aktiv]: true | false
            [Protokoll-Einzug]:  # Übergabeprotokoll Einzug
              [Datei]:  # Lokaler Pfand
              [Aktiv]: true | false
            [Protokoll-Auszug]:   # Übergabeprotokoll Auszug
              [Datei]:  # Lokaler Pfand
              [Aktiv]: true | false
            [Kaution-Einzug]:  # Kautionsbestätigung
              [Datei]:  # Lokaler Pfand
              [Aktiv]: true | false
            [Kaution-Auszug]:  # Kautionsauszahlung
              [Datei]:  # Lokaler Pfand
              [Aktiv]: true | false
            [Other]
              [Datei-1]:
                Datei: # Lokaler Pfad
                Beschreibung: ""
              [Datei-n]:
                Datei: # Lokaler Pfad
                Beschreibung: ""

  [Mieter]:
    [Mieter-*]:
      [Firma]: ""
      Anrede: "" | "Herr" | "Frau"
      [Vorname]: ""
      Name: ""
      Straße: ""
      PLZ: 0
      Ort: ""
      [Email]: ""
      [Mobilfunk]: ""
      [IBAN]: ""
      [BIC]: ""
      [Dateien]:
        - Datei 1
        - Datei n

  [Rechnungssteller]:
    [Rechnungssteller-*]:
      [Firma]: ""
      [Anrede]: "" | "Herr" | "Frau"
      [Vorname]: ""
      [Name]: ""
      [Straße]: ""
      [PLZ]: 0
      [Ort]: ""
      [Email]: ""
      [Mobilfunk]: ""
      [IBAN]: ""
      [BIC]: ""
      [Notiz]: ""

      [Kundenaccount-*]:
        Kundenummer: 0
        [Beschreibung]: ""
        Lastschrift: false | true
        [Notizen]: ""

  [Rechnungen]:
    [Verwaltungsgruppe-*]:
      [Verwaltungseinheit-*]:
        [Mieteinheit-*]:
          [Mietvertrag-*]:
            [Rechnung-*]:
              Rechnungssteller: Rechnungssteller-*
              Account: Kundenaccount
              [Abrechnungsintervall]: Intervall-*
              [Rechnung]: Pfad zur Datei | Liste von Pfaden 
              Rechnungsdatum: Datum
              Buchungsdatum: null | Datum
              Rechnungsnummer: ""
              Betrag: 0,00€
              [Betragsüberprüfung]: true | false
              [BKA]: true | false
              [Konto]: Konto-*  # nur mit Kontosystem; Standard: Defaultkonto
              [Darlehenskonto]: Konto-*  # nur mit Kontosystem; ein Konto mit Art "Kredit"
              Beschreibung: ""
              [Anfang]: Datum
              [Ende]: Datum
              Wiederholung: "einmalig" | "jährlich" | "quartal" | "monatlich" | "2-wöchentlich" | "wöchentlich"
              [Zuordnung]:
                Betrag-1: 0,00
                Kategorie-1: ""
                Betrag-n: 0,00
                Kategorie-n: ""
              [Intervall-*]:
                Anfang: Datum
                [Ende]: Datum
                Betrag: 0,00€
                [Notiz]: ""
                [Zuordnung]:
                  Betrag-1: 0,00
                  Kategorie-1: ""
                  Betrag-n: 0,00
                  Kategorie-n: ""
              [Tag]:
                - "Tag-1"
                - "Tag-n"
              [Anlagegut-*]:  # Aufbau wie Anlagegut der Verwaltungsgruppe; [Anschaffung] Standard: Rechnungsdatum
              [Buchungen]: # Einfache Buchungen
                - Datum 1 
                - Datum 2
                - Datum n
              [Buchung-*]:  # Buchung mit einer Kategorie, aber ändernden Betrag (bei einer einmaligen Rechnung: Teilzahlung)
                Datum: Datum
                Betrag: 0,00€
                [Konto]: Konto-*
              [Buchung-*]:  # Buchung, wenn sich die Aufteilung im zeitlichen Verlauf ändert.
                Datum: Datum
                Betrag-1: 0,00
                [Kategorie-1]: ""
                Betrag-n: 0,00
                [Kategorie-n]: ""
                [Konto]: Konto-*
                  


      [Rechnung-*]:
        ... # Rechnung für die Verwaltungseinheit
    [Rechnung-*]:
      ... # Rechnung für die Verwaltungsgruppe

  [Buchungen]:
    from-File: ""

  [Kategorien]:
    [Kategorie-*]:
      Name: ""
      Abrechnungsrelevant: true | false
      [Abrechnungsschlüssel]: null | "Personen" | "Fläche" | "Individuell" | "Mieteinheit"
      [Steuer]: true | false
      # Eine Unterkategorie ("Haupt::Unter") übernimmt Abrechnungsrelevant und Steuer immer
      # von ihrer Hauptkategorie; eine widersprechende Angabe an ihr bricht den Seed ab.


  [Group-*]:
    Name: ""
    [Admins]:
    [Users]:
      - Account-*
    [Viewer]:
      - Account-*
    Groups:
      - Verwaltungsgruppe-*

    [Mieter]:            # Aufbau wie auf Account-Ebene; gehören dieser Gruppe
    [Rechnungssteller]:  # Aufbau wie auf Account-Ebene; gehören dieser Gruppe
    [Kategorien]:        # Aufbau wie auf Account-Ebene; gelten für die Verwaltungsgruppen unter Groups

    [Templates]:
      [Template-*]:
        Name: ""
        [Standard]: false | true
        [Image]: LOCAL_PATH
        [Footer-Image]: LOCAL_PATH
        [Images]:            # weitere Bilder, im Template als $images['name']
          name: LOCAL_PATH   # name: Kleinbuchstaben, Ziffern, "-" und "_"
        [Header]: ""
        [CSS-Content]: ""
        [Content]: ""
        [Footer]: ""
      [Template-*]:
        [Name]: ""
        From-File: ""
        [Standard]: false | true

    [Dokumenten-Warnung]:
      [DSGVO]:  # Überwachung fehlende DSGVO
        [Aktiv]:  false | true
        [WarnungAb]:  "Erstellen" | "Mietvertrag exisitier" | "Beginn Mietvertrag" | "Ende Mietvertrag"  # Element der Liste mit dem möglichen Zeitpunkten
      [Mietvertrag]:  # Überwachung fehlender Mietvertrag
        [Aktiv]:  false | true
        [WarnungAb]:  # Element der Liste mit dem möglichen Zeitpunkten
      [Protokoll-Einzug]:  # Überwachung fehlendes Übergabeprotokoll Einzug
        [Aktiv]:  false | true
        [WarnungAb]:  # Element der Liste mit dem möglichen Zeitpunkten
      [Protokoll-Auszug]:  # Überwachung fehlendes Übergabeprotokoll Auszug
        [Aktiv]:  false | true
        [WarnungAb]:  # Element der Liste mit dem möglichen Zeitpunkten
      [Kaution-Einzug]:  # Überwachung fehlende Kautionsbestätigung
        [Aktiv]:  false | true
        [WarnungAb]:  # Element der Liste mit dem möglichen Zeitpunkten
      [Kaution-Auszug]:  # Überwachung fehlende Kautionsauszahlung
        [Aktiv]:  false | true
        [WarnungAb]:  # Element der Liste mit dem möglichen Zeitpunkten


[Account-*]:
  From-File: ""
```
### Allgmein
Das Attribut "lang" beschreibt die Sprache. Gültige werte sind "de". Dies definiert die Namen/Sprache der folgenden Attibute.
Dann kann eine Unterschiedliche Anzahl (>= 0) an Accounts kommen. Diese Accounts sind durch Name und Passwort definiert.

### Account
Innerhalb des Accounts können Gruppen (>=0) angelegt werden. Die Gruppen haben einen Namen.
Der Ersteller ist automatisch Admin und muss unter der Auflistung der Admins nicht genannt werden.
Es können beliebig viele Admins eingetragen werden. Benutzer mit der Berechtigung "User" werden unter Users eingetragen.
Admins können eigene Verwaltungsgruppen hinzufügen. Die eingefügten Verwaltungsgruppen werden unter Groups aufgelistet. Es muss mindestens eine Verwaltungsgruppe angegen werden.
Eine Verwaltungsgruppe steht unter "Groups" höchstens einer Gruppe; sie wird gleich in dieser Gruppe angelegt.
Mieter, Rechnungssteller und eigene Kategorien auf Account-Ebene gehören zur persönlichen Gruppe. Die einer Verwaltungsgruppe unter "Groups" stehen unter der Gruppe selbst (siehe "### Sichtbarkeit"). Die Nummern (z. B. Mieter-3) gelten im ganzen Account und dürfen nur einmal vorkommen. Ein Abrechnungsschlüssel einer Kategorie gilt nur für die Verwaltungsgruppen, in denen sie verwendet werden darf. Verwendet eine Verwaltungsgruppe Stammdaten einer anderen Gruppe, bricht der Seed mit einer Fehlermeldung ab.
Unter einer Gruppe sind nur die oben gezeigten Einträge erlaubt; Verwaltungsgruppen, Rechnungen und Buchungen stehen auf Account-Ebene. Ein anderer Eintrag bricht den Seed ab, statt still übergangen zu werden.
Die eingebenen Benutzer müssen einen Account haben.

Die Daten eines Accounts sollen auch über eine Datei-Referenz eingelesen werden können.
Dies soll es übersichtlicher machen unterschiedliche Accounts zu seeden. Dazu gibt es unter der Ebene "Account" noch eine Ebene "From-File". Diese hat als Eigenschaft den Dateinamen der importiert werden soll. (Vergleiche Template und Buchungen).
Es muss überprüft werden, dass, wenn "From-File" vorhanden ist, es der einzige Knoten unter "Account" ist.


### Verwaltungsgruppen
Innerhalb diesen Accounts kann es beliebig viele Verwaltungsgruppen (>=0) geben. Diese Verwaltungsgruppe kann eine Beschreibung haben.
Innerhalb dieser Verwaltungsgruppe können beliebig viele Konten abgebilet werden.
Die Eigenschaft "Kontosystem" schaltet das Kontosystem für diese Verwaltungsgruppe an bzw. aus (default).

### Abrechnungsintervalle
Innerhalb der Verwaltungsgruppe kann ein Abrechnungsintervall Intervall-* definiert werden. Dies hat ein Start- und Enddataum sowie eine optionale Beschreibung.

### Verwaltungseinheit
Diese Verwaltungseinheit hat eine Straße, PLZ und Stadt. Optional auch eine Beschreibung.
Innerhalb dieser Verwaltungseinheit kann es beliebig viele Mieteinheiten geben.

### Mieteinheit
Innerhalb einer Mieteinheit können beliebig viele Mietverträge (>= 0) angelegt werden.
Ein Mietvertrag verweist über MieterId (bzw. weitere MieterId-*) auf die Nummer(n) der zugehörigen Mieter-* Einträge dieses Accounts. Er hat zwingend ein Beginn-Datum, optional ein Ende-Datum.
Es gibt die Option "Vorvertrag". Diese kann nur Möglich sein, wenn es nicht der letzte Mietvertrag für diese Mieteinheit ist. Der Defaultwert beim seeden ist false.
Unterhalb eines Mietvertrages können unterschiedliche Intervalle angelegt werden.
Einer Mieteinheit kann eine Etage zugeordnet werden. Wenn sie nicht Null ist muss eine eine ganze Zahl sein.

### Mieter
Innerhalb dieses Accounts sind die Mieter (>= 0) gespeichert. Diese Mieter haben einen Vornamen, Namen, eine Adresse bestehend aus Straße, Ort, PLZ.
Optional haben sie eine IBAN und eine BIC.

### Mietvertrag
Ein Mietvertrag wird entweder durch eine (MieterId) oder mehrere MieterId (MieterId-*) oder durch eine Referenz auf einen Mietvertrag referenziert. Eine Mieteinheit, die abrechnungsrelevant ist darf nur durch MieterId referenziert werden. Wenn keines der beiden Sachen angegeben ist wird beim Seeden ein Fehler generiert.

Mit der unterlagerten Referenz auf auf einen anderen Mietvertrag darf nur eine nicht abrechnungsrelevante Mieteinheit auf eine Abrechnungsrelevante Mieteinheit gekoppelt werden.
Die Referenz des Mietvertrages ist eine Zeichenkette mit den Aufbau <Verwaltungsgruppe>.<Verwaltungseinheit>.<Mieteinheit>.<Mietvertrag>. Die durch Punkt getrennten Segmente können weg gelassen werden, so lange es eindeutig bleibt. Das heißt zum Beispiel: Wenn der zu referenzierende Mietvertrag in der selben Verwaltungseinheit ist, dann lautet die Referenzierung <Mieteinheit>.<Mietvertrag>.

Es gelten folgende Einschränkungen:
a) Es kann nicht auf eine andere Verwaltungseinheit referenziert werden.
b) Es kann nicht auf einen anderen Mietvertrag in der selben Mieteinheit referenziert werden.

Diese Bedingungen müssen beim Seeden überprüft werden.

"Dateien" sind Dokumente des Mietvertrags (z. B. Vertrag, Übergabeprotokoll) als lokale Pfade, relativ zur Seed-Datei. Ein einzelner Pfad ohne Liste gilt als Liste mit einem Eintrag. Ein Dokument, das der Mietvertrag mit demselben Dateinamen schon hat, wird bei einem erneuten Lauf nicht noch einmal hochgeladen. Eine leere Liste, ein leerer Pfad oder eine nicht gefundene Datei bricht den Seed ab.

Wenn ein Mietvertrag über eine Mietvertragsreferenz an einen anderen Mietvertrag gekoppelt ist, dann wird der gekoppelte Mietvertrag in den Referenzierten Mietvertrag mit eingerechnet. Das heißt zum Beipiel, dass ein Stellplatz in der Steuerübersicht nicht seperat aufgelistet wird, sondern die Mieteinnahmen und Nebenkosten werden dann summiert.
Eine Buchung ist dann für diesen Mietvertrag nicht nötig, sondern wird mit der Buchung im referenzierten Mietvertrag verbucht. 
Die Intension ist, dass der Mieter nur einmal Miete überweißt und so ist der Wiedererkennungswert der Buchungen besser.
Genierie bitte Fehlermeldungen, wenn Buchungen auf ein referenzierenden Mietvertrag gebucht werden.


### Rechnungssteller
Innerhalb dieses Accounts werden auch Rechnungssteller gespeichert. Auf diese werden in Rechnungen referenziwert.
Beim Rechnungsteller muss entweder Firma oder Name angegeben sein.

### Rechnungen
Außerdem werden alle Rechnungen aufgelistet. Unterhalb der Rechnungen existiert die Abrechnungsstruktur erneut. Je nach Ebene der Referenzierung erhält die Rechnung ihren Wirkungsrahmen. Also wird diese für die ganze Verwaltungsgruppe oder nur für die Verwaltungseinheit bzw. Mieteinheit oder Mietvertrag (nur für individuelle Abrechnungsschlüssel) angerechnet.
Unterhalb der Rechnungen kann eine Auflistung der Buchungen existieren, wenn es eine regelmäßige Buchung ist. Die einfache Form ist ein Array von Daten, an dem die Buchung statt fand. Gebucht wird dann der Rechnungsbetrag. Wenn eine Zuordnung existiert wird diese auch mit gebucht. Der Knoten "Buchungen" ist ungültig, wenn es eine einmalige Rechnung ist.
Ist nur eine Zuordnung vorgesehen können Buchungen über den Knoten "Buchung-*" eingegeben werden. Zwingend an dieser Stelle ist das Datum und der Betrag.
Optional hat eine "Buchung-*" ein "Konto" (Konto-* der Verwaltungsgruppe); es gilt für diese Buchung statt des "Konto" der Rechnung.
Bei einer einmaligen Rechnung sind "Buchung-*" Zahlungen (siehe "#### Zahlungen"), z. B. ein Teil von einem Gesellschafterkonto und der Rest vom Geschäftskonto: Jede hat "Datum", "Betrag" und optional "Konto" (ohne "Konto" das "Konto" der Rechnung bzw. das Defaultkonto) – aber keine Kategorie, auch wenn die Rechnung auf mehrere Kategorien aufgeteilt ist; "Betrag-n"/"Kategorie-n" sind hier ein Fehler. Ein nicht bezahlter Rest bleibt offen; mehr als der Rechnungsbetrag ist ein Fehler, außer mit "Betragsüberprüfung: false". Das "Buchungsdatum" der Rechnung wird übernommen, erzeugt aber keine eigene Zahlung, wenn es "Buchung-*" gibt. Über die API sind Abbuchungen einer einmaligen Rechnung ebenso Zahlungen (dieselbe Logik: `App\Services\Payments\InvoicePayments`).
Bei einer wiederkehrenden Rechnung mit mehreren Kategorien werden in den Knoten "Buchung-*" zusätzlich zum Datum auch jeweils der Betrag und die Kategorie mit angegeben: Sie setzen die Aufteilung dieses Termins, bezahlt wird die Summe. Betrag-n und Kategorie-n gehören zusammen. Sind im Knoten "Zuordnung" die Kategorien angegeben, dann bezieht sich Buchung-*.Betrag-1 auf Zuordnung.Kategorie-1.
Eine Rechnung kann die Eigenschaft Abrechnungsintervall habe. Ist dieses nicht angegeben, dann wird immer das letzte genommen. Ansonsten kann auf die Abrechnungsintervalle die in der Verwaltungsgruppe definiert sind verwiesen werdem.

Die referenzierten Ebenen müssen auch oben existieren.
Der Aufbau einer Rechnung ist unabhängig der Ebene.
[CSS-Content:]
Wenn bei der Zuordnung der Kosten kein Betrag genannt ist sollen trotzdem schon die Kategorien angelegt werden.

Der Eintrag "Betragsüberprüfung" handelt den die Eigenschaft "disable_amount_cap". Wenn die Eigenschaft nicht existiert ist der Defaultwert true und die Eigenschaft "disable_amount_cap" false. Es ist also negiert.
Wenn der Eintrag "Betragsüberprüfung" true ist, dann wird überprüft ob die Summe der Kategorien den wirksamen Rechnungsbetrag ergibt. Wenn nicht gibt es beim Seeden ein Fehler.

Der Eintrag "BKA" setzt den Schalter "Wird über die Betriebskostenabrechnung verrechnet" (settled_via_billing). Fehlt er, ist der Schalter bei einer Rechnung an einem Mietvertrag gesetzt, sonst nicht. Ist er angegeben, gilt er auch für eine bei einem früheren Lauf schon angelegte Rechnung. Ein anderer Wert als true oder false ist ein Fehler beim Seeden, ebenso "BKA: true" bei einer Rechnung, die nicht einem Mietvertrag zugeordnet ist.

Die Eigenschaft Anfang und Ende sind nur bei periodischen Intervallen notwendig. Diese bestimmen den Gültigkeitsbereich dieser Periodizität an.

Ähnlich wie bei einen Mietvertrag können auch Intervalle definiert werden. Als Beispiel wäre hier ein Arbeitsvertrag zu nennen. So kann bei dem selben Arbeitsvertrag eine Lohnerhöhung gezahlt werden.
Das Intervall ist optional. Wenn ein Intervall angegeben ist, darf kein Betrag innerhalb der Rechnung angegen sein.
Zwingend muss der Betrag und das Anfangsdatum angegeben werden. Die Intervalle dürfen nicht lückend sein. Mit einen neuen Intervall kann sich die Zuordnung ändern. Wenn in der Rechnung eine Zuordnung angegeben ist darf im Intervall keine Zuordnung erfolgen und umgekehrt.
Wenn Intervalle verwendet werden, dann entfallen auch die Elemente Anfang und Ende. Diese Ergeben sich aus den Intervallen.

Der Eintrag "Serie" verweist eine einmalige Rechnung auf eine Serie (siehe "### Serien").

### Serien
Serien (Konzept.md "#### Serie") stehen in einem eigenen Block "Serien" – bewusst getrennt vom Block "Rechnungen" und als "Serie-N" statt "Rechnung-N", damit man sie nicht mit echten Rechnungen verwechselt. Der Block steht nur in den Stammdaten (seeddata.yaml bzw. die von dort mit "from-File" eingebundene Datei), nicht in den Jahresdateien unter "Buchungen". Er ist wie der Block "Rechnungen" aufgebaut: Unterhalb von "Serien" existiert die Abrechnungsstruktur erneut (Verwaltungsgruppe, Verwaltungseinheit, Mieteinheit, Mietvertrag), die Ebene bestimmt die Zuordnung der Serie, und die Serien werden je Ebene nummeriert.

```yaml
Serien:
  Verwaltungsgruppe-1:
    Serie-0: # Sparkasse – Kartengebühr Matthias
      Rechnungssteller: Rechnungssteller-9
      Account: Kundenaccount-0
      Beschreibung: "Kartengebühr Matthias"
      Wiederholung: "jährlich"        # monatlich | quartalsweise | jährlich
      Anfang: 1.2.2021
      Ende: 31.12.2030                # optional
      Betrag: 6,00 €                  # optional: Startwert der Prognose
      Zuordnung:
        Kategorie: "Kontoführungsgebühr"
    Serie-1: # Sparkasse – Kartengebühr Mario
      ...
    Verwaltungseinheit-1:
      Serie-0: ...
```

Erlaubt sind Rechnungssteller (Pflicht), Account, Beschreibung, Wiederholung (Pflicht), Anfang (Pflicht), Ende, Betrag und Zuordnung (Pflicht; "Kategorie" oder "Kategorie-n" mit "Betrag-n" wie bei Rechnungen). Bei mehreren Kategorien ist "Betrag" nicht erlaubt, der Startwert ist dann die Summe der "Betrag-n". Jeder andere Eintrag – insbesondere Rechnung (Beleg), Rechnungsnummer, Rechnungsdatum, Buchungsdatum, Konto, Abrechnungsintervall, Buchungen, Buchung-* und Intervall-* – ist ein Fehler beim Seeden.

Eine Rechnung verweist mit "Serie: Serie-N" auf die Serie derselben Ebene (also mit derselben Zuordnung) im Block "Serien". Eine Serie, die es dort nicht gibt, ein abweichender Rechnungssteller oder eine nicht einmalige Rechnung sind ein Fehler beim Seeden.

```yaml
Verwaltungsgruppe-1:
  Rechnung-700: # Sparkasse – Kartengebühr 2026
    Rechnungssteller: Rechnungssteller-9
    Account: Kundenaccount-0
    Serie: Serie-0
    Rechnungsdatum: 6.2.2026
    Buchungsdatum: 6.2.2026
    Betrag: 6,00 €
    Wiederholung: "einmalig"
    Zuordnung:
      Kategorie: "Kontoführungsgebühr"
```


### Kategorie
Unterhalb des Elements gibt es Kategorien. Die haben einen Namen und sind entweder abrechnungsrelevant oder nicht.
Wenn sie Abrechnungsrelevant sind müssen sie einen Abrechnungsschlüssel zugewiesen haben.
Wenn der Name schon existiert wid der Abrechnungsschlüssel überschrieben.
Eine Kategorie kann das Merkmal "Tilgung" haben (systemweit: "Tilgung"). Unterkategorien übernehmen es von der Hauptkategorie. Der Anteil einer solchen Kategorie an einer Rechnung mit Darlehenskonto ist keine Ausgabe, sondern mindert die Restschuld des Kredits.
Unter "Kategorien" (Account und Group-*) stehen nur "Kategorie-*"-Einträge; ein anderer Eintrag (z. B. ein Konto-*) bricht den Seed mit einer Fehlermeldung ab, statt still übergangen zu werden.
Eine Fehlermeldung beim Seeden nennt am Ende, wo der Fehler steckt: Account und Datei (Seed-Datei oder From-File), Verwaltungsgruppe samt Beschreibung und bei Buchungen die Buchungen-Dateien.
Desweiteren hat eine Kategorie die Information, ob diese steuerliche Relevanz hat.

### Template
Templates werden innerhalb einer Gruppe definiert. Da Templates schnell sehr groß werden können, können diese auch in separate Dateien definiert werden.
Die Datei wird dann Definiert durch "From-File". Der Name in der Datei kann überschrieben werden, wenn die Option "Name" angegeben ist. Auch die Option "Standard" kann überschrieben werden.
Für die Fälle, dass das Template nicht in einer seperaten Datei abliegt können Header, Footer, Content und Bild angegebn werden. Der Content soll von der Formatierung getrennt sein. Damit lassen sich Templates besser kopieren, wenn anpassungen gemacht werden müssen. Beim Erstellen der Betriebskostenabrechnung muss dann der Content und die Formatierung zusammen gebracht werden.        
Die optionale Eigenschaft "CSS-Content" beinhaltet Formatierungsanweisungen.
"Image" ist das Kopfbild ($headerImage), "Footer-Image" das Fußbild ($footerImage). Unter "Images" stehen weitere Bilder als Name: Pfad; das Template bindet sie mit $images['name'] ein. Ein Bild mit einem schon vorhandenen Namen ersetzt das bisherige.

### Buchungen
Optional gibt es die Möglichkeit auch Buchungen in eine externe Datei auszulagern um die Seed Datei zu verringern. Die Syntax ist folgend aufgebaut.
Unterhalb des Elements "Buchungen" sind die unterschiedlichen Ebenen angesetzt zu der eine Buchung gehört. Es wird dann zwischen Rechnungen (Forderungen dritter == Ausgaben) und Zahlungen (Mietzahlungen oder Betriebskostenvorauszahlungen bzw. Betriebskostenrückzahlungen/-nachzahlungen) unterschieden.
Buchungen können sowohl in der Hauptdatei als auch in der importierten Datei notiert sein.

```yaml
Buchungen:
  [Verwaltungsgruppe-*]:
    [Verwaltungseinheit-*]:
      [Mieteinheit-*]:
        [Rechnung-*]:
            # Zuordnung zu einer Rechnung (einer Mieteinheit) gemäß dem standard Seeder
        [Mietvertrag-*]:
          [Rechnung-*]:
            # Zuordnung zu einer Rechnung (eines Mietvertrages) gemäß dem standard Seeder
          [Zahlungen]: # eingegangene Mieten
            - Datum                # oder mit Monat:
            - Datum: Datum
              [Monat]: Datum       # nur nötig, wenn der Monat nicht eindeutig ist; es zählt der Monat des Datums
          [Forderung-*]:
            Abrechnungsintervall: Intervall-* # Pflichtangabe, damit sich die Nebenkosten dieses Intervalls später nachvollziehen lassen
            Datum: Datum
            Betrag: 0,00€ # positiv = Nachzahlung, negativ = Rückzahlung
            [Forderung]: LOCAL_PATH
            [Buchungsdatum]: null | Datum
            [Konto]: Konto-*  # nur mit Kontosystem; Standard: Defaultkonto
            [Notiz]: ""
            [Tag]:  # Wie bei Buchungen
          [Sondervorauszahlung-*]:
            Abrechnungsintervall: Intervall-* # Pflichtangabe
            Datum: Datum
            Betrag: 0,00€ # immer positiv
            [Buchungsdatum]: null | Datum
            [Konto]: Konto-*  # nur mit Kontosystem; Standard: Defaultkonto
            [Notiz]: ""
            [Beleg]: LOCAL_PATH

    [Rechnung-*]:
      # Zuordnung zu einer Rechnung (einer Verwaltungsgruppe) gemäß dem standard Seeder

    [Umbuchungen]:
      [Umbuchung-*]:
        Von: Konto-n
        Nach: Konto-m
        Datum: Datum
        Betrag: x,xx €
        [Notiz]: ""

    [Salden]:
      [Saldo-*]:
        Konto: Konto-n
        Datum: Datum
        Betrag: x,xx €
        Time: Anfang | Ende
        [Notiz]: ""

    [Sondertilgungen]:
      [Sondertilgung-*]:
        Konto: Konto-n  # ein Konto mit Art "Kredit"
        Datum: Datum
        Betrag: x,xx €
        [Notiz]: ""
        [Beleg]: LOCAL_PATH

```

Eine "Forderung" bildet eine Betriebskostennachzahlung bzw. -rückzahlung eines Mietvertrages ab (positiver Betrag = Nachzahlung, negativer Betrag = Rückzahlung) und wird als eigener, buchbarer Vorgang gespeichert – nicht nur als Momentaufnahme des aktuell berechneten Abrechnungssaldos. Das Abrechnungsintervall ist dabei eine Pflichtangabe (Referenz auf ein in der Verwaltungsgruppe definiertes Intervall-*), damit sich die zugrunde liegenden Nebenkosten dieses konkreten Abrechnungszeitraums auch später noch nachvollziehen und überprüfen lassen. Ist kein Buchungsdatum angegeben, gilt die Forderung als noch offen. Mit Buchungsdatum zählt sie im Kontostand ihres "Konto" (ein Konto-* der Verwaltungsgruppe, ohne Angabe das Defaultkonto; ohne Kontosystem oder vor dem Startdatum des Kontos bricht ein "Konto" den Seed ab). "Forderung" ist der Beleg der Forderung (z. B. die Betriebskostenabrechnung als PDF); wie bei einer Rechnung bleibt derselbe Dateiname bei einem erneuten Lauf unverändert, ein anderer ersetzt den Beleg.

Eine "Sondervorauszahlung" steht auf derselben Ebene wie eine "Forderung" (siehe "##### Sondervorauszahlung"). Abrechnungsintervall, Datum und Betrag sind Pflichtangaben, der Betrag ist positiv. "Konto" gilt wie bei einer Forderung, "Beleg" ist ein lokaler Pfad (derselbe Dateiname bleibt bei einem erneuten Lauf unverändert, ein anderer ersetzt den Beleg). Wiedererkannt wird sie an Mietvertrag, Abrechnungsintervall und Datum; Betrag, Buchungsdatum, Konto und Notiz gelten auch für eine schon angelegte. Ein anderer Schlüssel bricht den Seed ab. Wie "Forderung-*" werden "Sondervorauszahlung-*" mehrerer Jahresdateien nicht über ihre Nummer zusammengeführt, sondern alle übernommen. Dieselbe Logik gilt in der API (`/api/special-advance-payments`) und im Python-Client (`special_advance_payment()`).

Ein Eintrag unter "Zahlungen" ist eine eingegangene Miete. Welche Miete sie bezahlt:
1. Mit "Monat" die Miete dieses Monats. "Monat" ist ein vollständiges Datum, es zählt sein Monat (1.7.2020, 5.07.2020 und 30.7.2020 meinen alle Juli 2020); eine Kurzform wie "7.2020" ist ein Fehler, weil YAML sie als Zahl liest. Gibt es in diesem Monat keine offene Miete, bricht der Seed ab.
2. Ohne "Monat" entscheidet die Halbmonatsregel: Eine Zahlung nach dem erwarteten Zahltag (Tag des Mietbeginns) und höchstens 15 Tage vor dem des Folgemonats gilt für den Folgemonat, sonst für ihren eigenen Monat.
3. Ist diese Miete schon von einer anderen Zahlung belegt (z. B. zwei Mieten am selben Tag) oder liegt der Monat nach dem Ende des Mietvertrags, bezahlt die Zahlung die älteste offene Miete des Mietvertrags bis zum Zahlungsdatum. Passt keine, bleibt die Zahlung unberücksichtigt.

"Monat" ist also nur nötig, wenn die Regeln 2 und 3 nicht das Richtige ergeben. Zahlungen mit "Monat" werden zuerst gebucht. Ein erneuter Lauf ändert nichts. Dieselbe Logik gilt in der API (`POST /api/leases/{id}/rent-payments/book`, `payments` mit `month`) und im Python-Client (`rent_payments(vertrag, [datum, (datum, "JJJJ-MM")])`).

Eine "Umbuchung" bildet eine buchungsneutrale Verschiebung von Geld zwischen zwei Konten derselben Verwaltungsgruppe ab (siehe "Kontosystem"). Umbuchungen stehen unter "Umbuchungen" der Verwaltungsgruppe. "Von" und "Nach" referenzieren je ein in der Verwaltungsgruppe definiertes Konto-*; beide müssen zu dieser Verwaltungsgruppe gehören und dürfen nicht dasselbe Konto sein. Datum und Betrag sind Pflichtangaben, der Betrag ist positiv. Ein "Umbuchung-*" direkt unter der Verwaltungsgruppe (frühere Form) bricht den Seed ab.

Ein "Saldo" ist eine Saldenbuchung (siehe "##### Saldenbuchung") und steht unter "Salden" der Verwaltungsgruppe. "Konto" referenziert ein Konto-* dieser Verwaltungsgruppe, "Betrag" ist der Kontostand zum Zeitpunkt "Time" ("Anfang" oder "Ende" des Tages). Konto, Datum, Betrag und Time sind Pflichtangaben. Wiedererkannt wird ein Saldo an Konto, Datum und Time; Betrag und Notiz gelten auch für einen bei einem früheren Lauf schon angelegten. Am Anfang des Startdatums gilt die Initialbuchung, dort ist kein Saldo möglich.

"Konto" einer Rechnung referenziert ein Konto-* ihrer Verwaltungsgruppe: Alle Zahlungen der Rechnung ohne eigenes Konto gehen auf dieses Konto, ohne Angabe auf das Defaultkonto (wie die Mietzahlungen). Ein erneuter Lauf mit einem anderen Konto bucht sie um. Ohne Kontosystem, bei einer Rechnung an einem Mietvertrag oder mit einem unbekannten Konto bricht der Seed ab; ebenso, wenn die Verwaltungsgruppe mit Kontosystem gar kein Konto hat. Dieselbe Regel gilt in der API ("account_id").

"Art" eines Kontos ist "Bankkonto" (Standard, auch "Bank"), "Kredit" oder "Einlage"; ein anderer Wert bricht den Seed ab. Ohne "Art" bleibt die Art eines vorhandenen Kontos unverändert.

"Darlehenskonto" einer Rechnung referenziert ein Konto-* ihrer Verwaltungsgruppe mit der Art "Kredit" (siehe "### Aktives Kontensystem"). Ein anderes Konto, ein Konto, von dem eine Zahlung der Rechnung abgeht, oder eine Zahlung vor dem Startdatum des Kredits bricht den Seed ab. Ein erneuter Lauf mit einem anderen Darlehenskonto übernimmt es. Dieselbe Regel gilt in der API ("loan_account_id").

Eine "Sondertilgung" ist eine externe Sondertilgung (siehe "##### Externe Sondertilgung") und steht unter "Sondertilgungen" der Verwaltungsgruppe. Konto, Datum und Betrag sind Pflichtangaben; wiedererkannt wird sie an Konto, Datum und Betrag. "Notiz" und "Beleg" gelten auch für eine schon angelegte; derselbe Dateiname bleibt bei einem erneuten Lauf unverändert, ein anderer ersetzt den Beleg.

Das "Startdatum" eines Kontos ist das Datum seiner Initialbuchung, "Initial" ihr Betrag (Standard 0,00 €). Fehlt das Startdatum, bricht der Seed ab. Beide gelten auch für ein bei einem früheren Lauf schon angelegtes Konto. Liegt eine Buchung (Ausgabe, Mietzahlung, Umbuchung oder Saldo) vor dem Startdatum ihres Kontos, bricht der Seed mit einer Fehlermeldung ab.


## Administation
### Admin-Account
Lege automatisch einen Admin Account mit einen leeren Passwort an. Nach dem ersten Einloggen muss das Passwort entsprechend den Passwort-Policies geändert werden.


## Backup-Konzept
Es soll möglich sein, dass jeder Benutzer seine Daten exportieren und importieren. Die kann zum Beispiel eine Zip-Datei sein.
Das beinhaltet
- Profileinstellungen
- Alle Gruppen-Einstellungen
- Alle von ihm verwaltete Verwaltungsgruppen (und die Struktur darunter). Das heißt, alle Gruppen von den der Benutzer Admin ist.
- Alle angehängten Dateien
  - Rechnungen
  - Mietverträge
  - ...

Der Administrator kann alle alle Einstellungen exportieren. Beim Importieren müssen die Berechtigungen wieder hergestellt werden.

### Verschlüsseltes Backup
Ein Backup kann mit einem Passwort verschlüsselt werden (AES-256, als ZIP auch mit 7-Zip lesbar), in der Weboberfläche und über die API (`GET /api/backup` und `GET /api/backup/full` mit dem Parameter `encryption=aes-256`). Ein verschlüsseltes Backup lässt sich nur mit dem Passwort wieder einspielen.
Ein Skript (z. B. ein Cronjob mit curl auf dem Server außerhalb des Docker-Containers) soll verschlüsselte Backups erstellen können, ohne das Passwort preiszugeben: nicht in der Prozessliste, der crontab, der Shell-History, der Adresse oder in Protokollen. Deshalb kommt das Passwort im Header `X-Backup-Password`, nie in der Adresse, und nur über HTTPS (oder vom selben Rechner); das Skript liest Token und Passwort aus einer Datei, die nur ihm zugänglich ist.

### Große Backups und Wiederherstellen
Backups sollen auch mehr als 1 GB groß sein können (Standardobergrenze 8 GB). Das gilt für jeden Benutzer, in der Weboberfläche und über die API, und auch auf schwacher Hardware (z. B. einem Raspberry Pi). Weder ein Timeout noch die Upload-Grenze des Webservers darf ein Backup verhindern.

#### Hintergrund-Läufe
- Export und Import laufen im Hintergrund (Queue). Der Benutzer sieht seine Läufe mit Status, Fortschritt und Fehlermeldung; über die API lassen sie sich abfragen.
- Ein fertiger Export lässt sich herunterladen: nur vom Benutzer, der ihn erstellt hat, nur angemeldet und nur bis zum Ablauf (Standard 24 Stunden). Danach wird die Datei gelöscht.
- Je Benutzer läuft höchstens ein Backup gleichzeitig, ein Gesamt-Backup nur einmal im ganzen System. Wird dasselbe Backup ein zweites Mal hinzugefügt, warnt die Anwendung.
- Das Passwort eines verschlüsselten Backups wird nie im Klartext gespeichert, auch nicht in der Queue oder bei einem fehlgeschlagenen Lauf. Ob es stimmt, erfährt der Benutzer schon beim Abschicken.
- Ohne Queue-Worker (abschaltbar per Umgebungsvariable) läuft ein Backup wie bisher sofort; dann gelten die Grenzen des Webservers.

#### Upload in Teilen
Ein Backup wird in Teilen hochgeladen; jeder Teil bleibt unter der Upload-Grenze des Webservers. Erst wenn alle Teile da sind und die Prüfsumme stimmt, startet der Import. Abgebrochene Uploads verfallen und werden gelöscht. Vor dem Start prüft die Anwendung, ob genug Speicherplatz frei ist, und lehnt Backups über der Obergrenze ab.

#### Ressourcen
- Große Dateien werden nie ganz in den Arbeitsspeicher gelesen und nicht im Arbeitsspeicher (tmpfs) zwischengelagert, sondern in einem Arbeitsverzeichnis auf dem Datenträger.
- Ein Export ist in sich stimmig, auch wenn währenddessen jemand arbeitet.
- Ein Import sperrt die Datenbank nur so kurz wie nötig: Die Dateien werden vorher ausgepackt, die Datenbank wird in einer Transaktion geschrieben.
- Ein Import prüft das Archiv (Größe der Einträge, erlaubte Dateitypen), bevor er auspackt.
- Reste abgebrochener Läufe werden automatisch aufgeräumt.
- Grenzen und Verzeichnisse sind über Umgebungsvariablen einstellbar (Obergrenze, Teilgröße, Arbeitsverzeichnis, Aufbewahrung der Downloads, Queue an/aus).
- Ältere Backups lassen sich weiterhin einspielen.

#### Hinzufügen oder Ersetzen
Ein Import fügt die Daten wie bisher hinzu. Wahlweise ersetzt er den vorhandenen Stand; die Oberfläche fragt vorher nach. Ersetzen geschieht ganz oder gar nicht: Scheitert es, bleibt der alte Stand vollständig erhalten.
- **Benutzer-Backup:** Ersetzt werden nur Gruppen, die dem Importierenden gehören und im Backup enthalten sind, einschließlich seiner persönlichen Gruppe. Eigene Gruppen, die im Backup fehlen, bleiben bestehen. Gruppen anderer Besitzer bleiben unberührt, auch wenn er dort Mitglied ist. Gruppen werden an einer dauerhaften Kennung erkannt, die mit ins Backup geht; ein älteres Backup ohne diese Kennung kann nur hinzugefügt werden.
- **Gesamt-Backup (nur Administrator):** Alle Gruppen und Daten werden durch das Backup ersetzt. Benutzerkonten werden an der E-Mail-Adresse erkannt und aktualisiert; ihre API-Tokens bleiben gültig. Konten, die nicht im Backup stehen, werden gelöscht – außer dem Administrator, der das Ersetzen ausführt.

#### Backup auf dem Server
Der Betreiber kann Backups auch auf dem Server mit Artisan erstellen und einspielen, ohne Weboberfläche und ohne Grenzen des Webservers. Im Docker-Container geht das Archiv über die Standardein- bzw. -ausgabe (`docker compose exec -T …`); alternativ über einen Dateipfad. Das Passwort kommt aus einer Datei (z. B. einem Docker-Secret), nie aus der Befehlszeile. Ein Benutzer-Backup nennt das Konto ausdrücklich; ohne Angabe ist es ein Gesamt-Backup. So lässt sich auch ein frisch aufgesetzter Server wiederherstellen.
Backups sollen per Cronjob möglich sein: Die Artisan-Befehle, das Backup-Skript und der Python-Client warten, bis das Backup fertig ist (oder eine einstellbare Höchstdauer erreicht ist), und melden Erfolg oder Fehler über den Exit-Code. Eine Zieldatei erscheint erst vollständig unter ihrem Namen; nach einem Fehler bleibt keine halbe Datei zurück. Läuft schon ein Backup, wird ein weiteres mit Fehlermeldung abgelehnt.

## Dokumentation
### Bedienungsanleitung
Es soll automatisch eine HTML Dokumentation für den Benutzer erzeugt werden. In dieser sollen auch Screenshots enthalten sein und Handhabung der Software in einzelnen Schritten beschrieben.
Die Screenshots erzeugt `php artisan docs:screenshots` aus frei erfundenen Beispieldaten (eigene Datenbank im Speicher, Chromium im Headless-Modus); sie liegen unter `resources/docs/screenshots`.
#### Erstellung der testdata.yaml
Es soll erläutert werden, wie der Anwender die Datei zum Seeden der Datenbank erstellen kann.
#### Erstellung eines Themes
Es soll erläutert werden, wie der Anwender ein Theme erstellen kann? Welche css Einträge bedeuten was? Woher weiß der Anwender an welcher Stelle welches CSS Element verwendet worden ist?s

### Quellcode Dokumentation
Der Quellcode soll automatisch für Doxygen kommentiert werden.

## Build-System
### Docker
Zum Bauen eines stabilen Systems soll auch eine Docker-Compose erstellt werden.

## Datenvalidierung
### IBAN
Bei der Validierung der IBAN soll überprüft werden ob die IBAN gültig ist. Das heißt es soll überprüft werden ob die Checksumme in der IBAN passt.

## Software-Test
Erzeuge Automatiktests mit einer Codeabdeckung von mindestens 95%. Beachte dabei die Grenzfälle.
### Testfälle
Es müssen für die folgenden Punkte Tests erstellt werden.
#### Rechnungen
- Innerhalb einer Rechnung dürfen nicht unterschiedliche Buchungsschemas gemixt werden können.

## API
Erstelle eine REST-API für die oben genannten Anforderungen, mindestens aber
- Ein- und Ausloggen
- Berichte erstellen
- Mieter erstellen, anzeigen, bearbeiten und löschen
- Mietverträge erstellen, anzeigen, bearbeiten und löschen
- Mieteinheiten erstellen, anzeigen, bearbeiten und löschen
- Verwaltungegruppen erstellen, anzeigen, bearbeiten und löschen
- Verwaltungseinheiten erstellen, anzeigen, bearbeiten und löschen
- Einnahmen und Ausgaben erstellen, anzeigen, bearbeiten und löschen
- Rechnungen an Einnahmen und Ausnahmen anhängen oder löschen (Datei)
- Nach Rechnungen suchen: Name, Datum bzw. Datumsbereich, Rechnungsnummer
- Anzeigen von offenen Buchungen
- Backup erstellen und einspielen
  - Für Administrator: Alle Daten sichern und einspielen
  - Für Benutzer: Alle sichtbaren Daten sichern und alle Schreibbaren Daten wieder einspielen
- Benutzer Eigenschaften auslesen
  - Name der persönlichen Gruppe
- API-Token
  - Für Adminstrator: Kann ein Token für jeden User erstellen
  - Für Benutzer: Token erstellen, Token löschen (nicht den aktiven)
- Gruppen
  - Benutzer kann Gruppen erstellen und wird Besitzer
  - Besitzer kann Gruppenmitglieder verwalten und Gruppen ohne Member löschen
  - Administrator kann Gruppen löschen
- Software Version auslesen.
- Tags
  - Löschen
  - An Buchungen anbringen
  - Buchungen/Forderungen mit Tags auflisten
  - Tags auflisten

Erstelle für die API außerdem eine Swagger Dokumentation.

### Berechtigungen
Es sollen für die API-Tokens Berechtigungen erstellt werden können. Dies wird für jeden einzelnen Token gesetzt. Beim erstellen sind keinerlei Berechtigungen gesetzt. Wenn der API-Befehl ohne die Berechtigung nicht ausführbar ist gibt es eine entsprechende Fehlermeldung.
Im ersten Schritt soll dem Token eine Berechtigung für das Lesen, eine Berechtigung für Schreibzugriffe und eine Berechtigung für Export zugewiesen werden können.
Schreibzugriff bedeutet: Daten löschen oder verändern oder importieren.
Lesezugriff bedeutet: Daten lesen
Export: Es sollen die Daten exportiert werden können.

Die Berechtigungen können nach dem Erstellen auch bearbeitet werden.


---

## Umsetzungsprotokoll

Das fortlaufende Umsetzungsprotokoll (was seit "Technische Umsetzung (aktueller Stand)"
zusätzlich umgesetzt wurde, gefundene Bugs/Datenfehler, wichtige Fallstricke für künftige
Änderungen) wird in einem separaten Entwicklungsprotokoll geführt, das nicht Teil des
Repositorys ist. Die Änderungen je Version stehen in [CHANGELOG.md](CHANGELOG.md).

---

## Verbesserungen

Ideen für künftige Weiterentwicklungen, die bisher nicht im Konzept angefragt wurden, sich
aber aus der bisherigen Umsetzung anbieten. Keine dieser Punkte ist umgesetzt – sie dienen
als Vorschlagsliste für eine spätere Priorisierung durch den Nutzer.

### Finanzen & Bankanbindung
- **Bankabgleich (MT940/CAMT.053-Import):** importierte Kontoauszugszeilen automatisch mit
  offenen `Cost`-/`RentPayment`-Zeilen abgleichen (Betrag + Datum + Verwendungszweck), damit
  das Buchungsdatum nicht mehr für jede Zeile einzeln von Hand gesetzt werden muss.
- **Mahnwesen:** überfällige, noch unbezahlte Rechnungen (Rechnungsdatum + X Tage ohne
  Buchungsdatum) automatisch markieren und bündeln – Ergänzung zur bereits vorhandenen
  Übersicht "offene Zahlungen".
- **DATEV-/CSV-Export** der Kosten- und Einnahmenbuchungen für die Übergabe an einen
  Steuerberater.

### Betriebskostenabrechnung
- **E-Mail-Versand** der fertigen PDF-Abrechnung direkt an die im Mietvertrag/Mieter
  hinterlegte E-Mail-Adresse (statt nur Download), inkl. Versandprotokoll (wann an wen
  verschickt).
- **Warnhinweis bei fehlendem Vermieter:** Konzept.md fordert ihn als Pflichtangabe ("Zu
  jeder Gruppe muss ein Vermieter angegeben werden"), technisch ist er aber aktuell rein
  optional und wird beim Fehlen still als `null` durchgereicht. Ein sichtbarer Hinweis beim
  Erzeugen einer Abrechnung ohne hinterlegten Vermieter würde diese Lücke auffangen, ohne
  das Anlegen einer Verwaltungsgruppe zwingend zu blockieren.
- **Mehrjahresvergleich:** Betriebskosten je Kategorie über mehrere Abrechnungsintervalle
  hinweg als Trend darstellen, damit Kostensteigerungen leichter einzuordnen sind.

### Datensicherheit & Nachvollziehbarkeit
- **Audit-Log** für finanzrelevante Änderungen (wer hat wann welchen Kosten-/Buchungsbetrag
  geändert) – bei geteilten Verwaltungsgruppen mit mehreren Admins aktuell nicht
  nachvollziehbar.
- **Soft-Delete** statt Hard-Delete für Mietverträge/Rechnungen/Kosten, damit ein
  versehentliches Löschen ohne vollständiges DB-Backup rückgängig gemacht werden kann.
- **Zwei-Faktor-Authentifizierung** fürs Login, da die Anwendung sensible Finanz- und
  Personendaten (IBAN, Mieterdaten) verwaltet.

### Bedienung
- **Volltextsuche** über Rechnungen/Belege (Rechnungsnummer, Rechnungssteller,
  Beschreibung) – die Anzahl an Rechnungen pro Verwaltungsgruppe wächst über die Jahre
  schnell an.
- **Duplikatserkennung** beim Anlegen einer Rechnung (gleiche Rechnungsnummer +
  Rechnungssteller bereits vorhanden) als Hinweis, nicht als Blockade.
- **Erinnerung an auslaufende Wartungsverträge** (z. B. RWA-Wartung) X Tage vor
  Vertragsende, analog zu den bereits vorhandenen "offene Buchungen"-Übersichten.

### Technisch
- Der mehrstufige Berechnungsalgorithmus (`BillingCostAllocationService`) lädt aktuell pro
  Mietvertrag die kompletten `managementUnits`/`rentalUnits`-Collections der
  Verwaltungsgruppe neu; bei sehr großen Verwaltungsgruppen (> 50 Verwaltungseinheiten)
  lohnt sich ein Caching dieser gruppen-/einheitenweiten Summen pro Abrechnungslauf statt
  pro Mietvertrag.
- **DSGVO-Löschkonzept:** Mieterdaten nach Vertragsende und Ablauf gesetzlicher
  Aufbewahrungsfristen automatisiert anonymisieren/löschen können – aktuell bleiben
  beendete Mietverträge dauerhaft mit vollständigen Personendaten erhalten.
