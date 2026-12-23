<?php

namespace App\Support;

/**
 * Abschnitte (Anker) einer Seite, zu denen ein Formular nach dem Absenden zurückkehrt –
 * nach dem Speichern wie nach einem Eingabefehler (Middleware KeepPageSection). Die
 * Seiten setzen dieselben Namen als id, damit die Ansicht beim Rahmen des Formulars
 * bleibt, statt an den Seitenanfang zu springen.
 */
final class PageSection
{
    /** Verstecktes Formularfeld mit dem Abschnitt. */
    public const FIELD = '_section';

    /** Erlaubte Abschnittsnamen: Kleinbuchstaben, Ziffern und Bindestrich. */
    public const PATTERN = '/^[a-z0-9-]{1,64}$/';

    // Verwaltungsgruppe
    public const MANAGEMENT_UNITS = 'verwaltungseinheiten';

    public const BILLING_INTERVALS = 'abrechnungsintervalle';

    public const MAINTENANCE_CONTRACTS = 'wartungsvertraege';

    public const ACCOUNTS = 'konten';

    public const ACCOUNT_TRANSFERS = 'umbuchungen';

    public const NEW_ACCOUNT_TRANSFER = 'umbuchung-anlegen';

    // Konto (Feinübersicht)
    public const EXTERNAL_REPAYMENTS = 'sondertilgungen';

    public const MANAGEMENT_GROUP_COST_CATEGORIES = 'kostenkategorien';

    // Rechnung
    public const INVOICE_COSTS = 'kosten';

    public const INVOICE_PAYMENTS = 'zahlungen';

    // Verwaltungseinheit: Betriebskostenabrechnung samt Leerstand
    public const UNIT_BILLING_STATEMENT = 'leerstand';

    // Mietvertrag
    public const LEASE_INTERVALS = 'mietintervalle';

    public const LEASE_RENT_PAYMENTS = 'mietzahlungen';

    public const LEASE_CLAIMS = 'forderungen';

    public const LEASE_SPECIAL_ADVANCES = 'sondervorauszahlungen';

    public const LEASE_INVOICES = 'rechnungen';

    public const LEASE_DOCUMENTS = 'documents';

    // Mieter
    public const TENANT_DOCUMENTS = 'dokumente';

    // Rechnungssteller
    public const ISSUER_ACCOUNTS = 'kundenaccounts';

    // Gruppe und ihre Administration
    public const GROUP_MEMBERS = 'mitglieder';

    public const UNUSED_ISSUER_ACCOUNTS = 'leere-kundenaccounts';

    public const GROUP_DOCUMENT_WARNINGS = 'document-warnings';

    // Steuerübersicht und Anlageverzeichnis
    public const TAX_DEPRECIATION = 'afa';

    public const FIXED_ASSET_PLAN = 'abschreibungsplan';

    public const FIXED_ASSETS = 'anlagegueter';

    // Saldenbuchungen
    public const BALANCE_BOOKINGS = 'saldenbuchungen';

    public const NEW_BALANCE_BOOKING = 'neue-saldenbuchung';

    // Abrechnungs-Template
    public const TEMPLATE_CHECK = 'template-pruefen';

    public const TEMPLATE_IMAGES = 'weitere-bilder';

    // Profil
    public const PROFILE_INFORMATION = 'profil';

    public const PROFILE_THEME = 'theme';

    public const PROFILE_PASSWORD = 'passwort';

    public const PROFILE_BACKUP = 'backup';

    public const PROFILE_API_ACCESS = 'api-access';

    /** Version, Lizenz und Quellcode; die Fußzeile verlinkt hierher. */
    public const PROFILE_ABOUT = 'ueber';

    // Nicht zugeordnete Buchungen
    public const UNASSIGNED_PAYMENTS = 'ohne-kategorie';

    /** Präfix der Zeile einer Kategorie in der Kategorienliste. */
    private const COST_CATEGORY_PREFIX = 'kategorie-';

    public static function costCategory(int $id): string
    {
        return self::COST_CATEGORY_PREFIX.$id;
    }

    /** Präfix eines Abrechnungsintervalls in der Betriebskostenabrechnung der Verwaltungseinheit. */
    private const UNIT_BILLING_INTERVAL_PREFIX = 'abrechnung-';

    /** Trenner zwischen Abrechnungsintervall und Mietvertrag in der Mieterliste darunter. */
    private const UNIT_BILLING_LEASE_SEPARATOR = '-mietvertrag-';

    /** Ein Abrechnungsintervall (zugeklappter Block) in der Betriebskostenabrechnung der Verwaltungseinheit. */
    public static function unitBillingInterval(int $billingIntervalId): string
    {
        return self::UNIT_BILLING_INTERVAL_PREFIX.$billingIntervalId;
    }

    /** Die Zeile eines Mieters in der Mieterliste eines Abrechnungsintervalls der Verwaltungseinheit. */
    public static function unitBillingLease(int $billingIntervalId, int $leaseId): string
    {
        return self::unitBillingInterval($billingIntervalId).self::UNIT_BILLING_LEASE_SEPARATOR.$leaseId;
    }

    /** Ob der Name als Abschnitt taugt (verhindert, dass beliebiger Text in die URL gelangt). */
    public static function isValid(mixed $name): bool
    {
        return is_string($name) && preg_match(self::PATTERN, $name) === 1;
    }
}
