<?php

namespace Database\Seeders\Concerns;

use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\Landlord;
use App\Models\Tenant;
use App\Rules\ValidIban;

/**
 * Seeds the app's three near-identical Kontaktdaten entities (Mieter, Rechnungssteller,
 * Vermieter) plus a Rechnungssteller's Kundenaccounts, sharing a common field-extraction
 * helper since the underlying YAML blocks all carry the same
 * Firma/Vorname/Name/Straße/PLZ/Ort/Anrede/Email/Telefon/Mobilfunk/IBAN/BIC/Notiz shape.
 * Unbekannte Einträge (z. B. ein Tippfehler wie "Datei" statt "Dateien") brechen den Seed
 * mit einem Hinweis auf den ähnlichsten erlaubten Namen ab, statt still übergangen zu werden.
 * Eine angegebene IBAN wird wie im Web und in der REST-API mit ValidIban geprüft (Format
 * und Prüfsumme); eine ungültige bricht den Seed ab.
 */
trait SeedsContacts
{
    /** Gemeinsame Felder von Mieter, Rechnungssteller und Vermieter. */
    private const CONTACT_KEYS = ['Firma', 'Anrede', 'Vorname', 'Name', 'Straße', 'PLZ', 'Ort', 'Email', 'Telefon', 'Mobilfunk', 'IBAN', 'BIC', 'Notiz'];

    /** Ein Mieter hat keine Festnetznummer (nur Mobilfunk), dafür Dokumente. */
    private const TENANT_EXCLUDED_KEYS = ['Telefon'];

    /** Felder eines Kundenaccounts. */
    private const ISSUER_ACCOUNT_KEYS = ['Kundenummer', 'Beschreibung', 'Lastschrift', 'Notizen'];

    /** Präfix der Kundenaccounts unter einem Rechnungssteller. */
    private const ISSUER_ACCOUNT_PREFIX = 'Kundenaccount';

    /** Höchster Abstand (Levenshtein), bis zu dem ein erlaubter Name vorgeschlagen wird. */
    private const KEY_SUGGESTION_DISTANCE = 3;

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedTenant(array $data, int $userGroupId): Tenant
    {
        $fields = $this->extractContactFields($data);
        $tenantKeys = [...array_values(array_diff(self::CONTACT_KEYS, self::TENANT_EXCLUDED_KEYS)), self::DOCUMENTS_KEY];
        $this->assertKnownContactKeys($data, $tenantKeys, [], 'Mieter', $fields);
        $this->assertValidIban($fields, 'Mieter');

        if ($fields['name'] === '' || $fields['street'] === '' || $fields['city'] === '') {
            throw new \RuntimeException(
                'Ein Mieter-Eintrag hat keinen Namen, keine Straße oder keinen Ort (alle drei sind Pflichtangaben).'
            );
        }

        return Tenant::firstOrCreate([
            'user_group_id' => $userGroupId,
            'first_name' => $fields['firstName'] !== '' ? $fields['firstName'] : null,
            'last_name' => $fields['name'],
            'street' => $fields['street'],
            'postal_code' => $fields['postalCode'],
            'city' => $fields['city'],
        ], [
            'salutation' => $fields['salutation'],
            'company_name' => $fields['firma'] !== '' ? $fields['firma'] : null,
            'email' => $fields['email'],
            'mobile_phone' => $fields['mobilePhone'],
            'iban' => $fields['iban'],
            'bic' => $fields['bic'],
            'notes' => $fields['notes'],
        ]);
    }

    /**
     * Seeds a Rechnungssteller. Unlike Tenant/Mieter, either a personal Name or a
     * Firma alone is enough to identify one (the real seeddata.yaml only ever
     * supplies Firma), so the display "name" falls back to Firma when no personal
     * name is given. Straße may legitimately be an empty string.
     *
     * @param  array<string, mixed>  $data
     */
    private function seedInvoiceIssuer(array $data, int $userGroupId): InvoiceIssuer
    {
        $fields = $this->extractContactFields($data);
        $this->assertKnownContactKeys($data, self::CONTACT_KEYS, [self::ISSUER_ACCOUNT_PREFIX], 'Rechnungssteller', $fields);
        $this->assertValidIban($fields, 'Rechnungssteller');
        $name = $fields['name'] !== '' ? $fields['name'] : $fields['firma'];

        if ($name === '') {
            throw new \RuntimeException('Beim Rechnungssteller muss entweder Firma oder Name angegeben sein.');
        }

        return InvoiceIssuer::firstOrCreate([
            'user_group_id' => $userGroupId,
            'name' => $name,
            'postal_code' => $fields['postalCode'],
            'city' => $fields['city'],
        ], [
            'first_name' => $fields['firstName'] !== '' ? $fields['firstName'] : null,
            'salutation' => $fields['salutation'],
            'company_name' => $fields['firma'] !== '' ? $fields['firma'] : null,
            'street' => $fields['street'],
            'email' => $fields['email'],
            'phone' => $fields['phone'],
            'mobile_phone' => $fields['mobilePhone'],
            'iban' => $fields['iban'],
            'bic' => $fields['bic'],
            'comment' => $fields['notes'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, InvoiceIssuerAccount> the created Kundenaccounts, keyed by their YAML suffix
     */
    private function seedInvoiceIssuerAccounts(array $data, InvoiceIssuer $issuer): array
    {
        $accountsByKey = [];

        foreach ($this->entriesMatchingWithKeys($data, self::ISSUER_ACCOUNT_PREFIX) as $key => $accountData) {
            $this->assertKnownKeys($accountData, self::ISSUER_ACCOUNT_KEYS, [], self::ISSUER_ACCOUNT_PREFIX."-{$key} des Rechnungsstellers \"{$issuer->name}\"");
            $customerNumber = trim((string) ($accountData['Kundenummer'] ?? ''));

            if ($customerNumber === '') {
                throw new \RuntimeException("Kundenaccount-{$key} des Rechnungsstellers \"{$issuer->name}\" hat keine Kundenummer.");
            }

            // Wiedererkannt an Kundennummer und Beschreibung (InvoiceIssuerAccount::findSame()):
            // zwei Kundenaccounts mit derselben Nummer, aber verschiedener Beschreibung
            // bleiben getrennt.
            $description = isset($accountData['Beschreibung']) ? (string) $accountData['Beschreibung'] : null;
            $accountsByKey[$key] = InvoiceIssuerAccount::findSame($issuer, $customerNumber, $description)
                ?? InvoiceIssuerAccount::create([
                    'invoice_issuer_id' => $issuer->id,
                    'customer_number' => $customerNumber,
                    'description' => $description,
                    'direct_debit' => (bool) ($accountData['Lastschrift'] ?? false),
                    'notes' => $accountData['Notizen'] ?? null,
                ]);
        }

        return $accountsByKey;
    }

    /**
     * Seeds a Vermieter (landlord) either at account level (userGroupId set) or as a
     * Verwaltungsgruppen-override (managementGroupId set). Idempotent per owner:
     * updateOrCreate keyed on the owning group so re-seeding updates in place. Needs at
     * least a Name (or Firma) – the caller only calls this once a "Vermieter-*" block
     * was actually found, so one without either is an incomplete entry, not an absent
     * (optional) one.
     *
     * @param  array<string, mixed>  $data
     */
    private function seedLandlord(array $data, ?int $userGroupId, ?int $managementGroupId): void
    {
        $fields = $this->extractContactFields($data);
        $this->assertKnownContactKeys($data, self::CONTACT_KEYS, [], 'Vermieter', $fields);
        $this->assertValidIban($fields, 'Vermieter');
        $displayName = $fields['name'] !== '' ? $fields['name'] : $fields['firma'];

        if ($displayName === '') {
            throw new \RuntimeException('Beim Vermieter muss entweder Firma oder Name angegeben sein.');
        }

        Landlord::updateOrCreate(
            ['user_group_id' => $userGroupId, 'management_group_id' => $managementGroupId],
            [
                'salutation' => $fields['salutation'],
                'first_name' => $fields['firstName'] !== '' ? $fields['firstName'] : null,
                'name' => $displayName,
                'company_name' => $fields['firma'] !== '' ? $fields['firma'] : null,
                'street' => $fields['street'] !== '' ? $fields['street'] : null,
                'postal_code' => $fields['postalCode'] !== '' ? $fields['postalCode'] : null,
                'city' => $fields['city'] !== '' ? $fields['city'] : null,
                'email' => $fields['email'],
                'phone' => $fields['phone'],
                'mobile_phone' => $fields['mobilePhone'],
                'iban' => $fields['iban'],
                'bic' => $fields['bic'],
                'notes' => $fields['notes'],
            ]
        );
    }

    /**
     * Extracts the common Kontaktdaten fields (Firma/Vorname/Name/Straße/PLZ/Ort/Anrede/
     * Email/Telefon/Mobilfunk/IBAN/BIC/Notiz) shared by the Mieter-, Rechnungssteller-
     * and Vermieter-YAML-Blöcke. Each caller still applies its own required-ness rules
     * and target column names (e.g. Tenant.last_name vs. InvoiceIssuer/Landlord.name,
     * InvoiceIssuer.comment vs. notes elsewhere).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extractContactFields(array $data): array
    {
        return [
            'firma' => trim((string) ($data['Firma'] ?? '')),
            'firstName' => trim((string) ($data['Vorname'] ?? '')),
            'name' => trim((string) ($data['Name'] ?? '')),
            'street' => trim((string) ($data['Straße'] ?? '')),
            'postalCode' => (string) ($data['PLZ'] ?? ''),
            'city' => trim((string) ($data['Ort'] ?? '')),
            'salutation' => $data['Anrede'] ?? null,
            'email' => $data['Email'] ?? null,
            'phone' => $data['Telefon'] ?? null,
            'mobilePhone' => $data['Mobilfunk'] ?? null,
            'iban' => $data['IBAN'] ?? null,
            'bic' => $data['BIC'] ?? null,
            'notes' => $data['Notiz'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $allowed
     * @param  list<string>  $prefixes  erlaubte Präfixe mit "-*", z. B. "Kundenaccount"
     * @param  array<string, mixed>  $fields  bereits gelesene Kontaktfelder (für die Bezeichnung)
     */
    private function assertKnownContactKeys(array $data, array $allowed, array $prefixes, string $kind, array $fields): void
    {
        $this->assertKnownKeys($data, $allowed, $prefixes, $this->contactLabel($kind, $fields));
    }

    /**
     * Prüft eine angegebene IBAN mit derselben Regel wie Web und REST-API (ValidIban:
     * Format und ISO-7064-Prüfsumme). Fehlt sie oder ist sie leer, gibt es nichts zu prüfen.
     *
     * @param  array<string, mixed>  $fields  bereits gelesene Kontaktfelder
     */
    private function assertValidIban(array $fields, string $kind): void
    {
        $iban = trim((string) ($fields['iban'] ?? ''));

        if ($iban === '') {
            return;
        }

        $problem = ValidIban::problem($iban);

        if ($problem !== null) {
            throw new \RuntimeException("{$this->contactLabel($kind, $fields)}: {$problem} (IBAN \"{$iban}\")");
        }
    }

    /**
     * Bezeichnung eines Kontakts für Fehlermeldungen, z. B. 'Mieter "Erika Musterfrau"'.
     *
     * @param  array<string, mixed>  $fields  bereits gelesene Kontaktfelder
     */
    private function contactLabel(string $kind, array $fields): string
    {
        $label = trim("{$fields['firstName']} {$fields['name']}") ?: $fields['firma'];

        return $label === '' ? $kind : "{$kind} \"{$label}\"";
    }

    /**
     * Bricht bei Einträgen ab, die der Seeder nicht kennt, und schlägt den ähnlichsten
     * erlaubten Namen vor.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $allowed
     * @param  list<string>  $prefixes
     */
    private function assertKnownKeys(array $data, array $allowed, array $prefixes, string $context): void
    {
        $unknown = array_values(array_filter(array_map('strval', array_keys($data)), fn (string $key) => ! in_array($key, $allowed, true)
            && ! array_filter($prefixes, fn (string $prefix) => $key === $prefix || str_starts_with($key, "{$prefix}-"))));

        if ($unknown === []) {
            return;
        }

        $hints = array_map(function (string $key) use ($allowed) {
            $suggestion = $this->closestKey($key, $allowed);

            return $suggestion === null ? "\"{$key}\"" : "\"{$key}\" (meintest du \"{$suggestion}\"?)";
        }, $unknown);
        $allowedList = implode(', ', [...$allowed, ...array_map(fn (string $prefix) => "{$prefix}-*", $prefixes)]);

        throw new \RuntimeException("{$context}: unbekannte Einträge ".implode(', ', $hints).". Erlaubt sind: {$allowedList}.");
    }

    /**
     * @param  list<string>  $allowed
     */
    private function closestKey(string $key, array $allowed): ?string
    {
        $best = null;
        $bestDistance = self::KEY_SUGGESTION_DISTANCE + 1;

        foreach ($allowed as $candidate) {
            $distance = levenshtein(mb_strtolower($key), mb_strtolower($candidate));

            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$candidate, $distance];
            }
        }

        return $best;
    }
}
