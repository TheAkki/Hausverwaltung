<?php

/*
 * Hochgeladene Dateien (Belege, Dokumente von Mietverträgen und Mietern, Bilder der Vorlagen).
 *
 * Sie liegen auf einer nicht öffentlichen Disk und werden nur über Routen mit
 * Berechtigungsprüfung ausgeliefert (FileDownloadController). Die öffentliche Disk
 * ("public", per /storage ohne Anmeldung erreichbar) darf hier nicht eingetragen werden.
 */
return [
    'disk' => env('HV_FILES_DISK', 'local'),

    // Disk, auf der hochgeladene Dateien früher lagen; nur für den Umzug (Migration).
    'legacy_disk' => 'public',

    // Weitere Bilder je Abrechnungsvorlage ($images['name'] im Template): Höchstzahl und
    // Größe je Bild in KB (gilt auch für Kopf- und Fußbild).
    'template_images' => [
        'max_per_template' => (int) env('HV_TEMPLATE_IMAGES_MAX', 20),
        'max_kilobytes' => 2048,
    ],

    'directories' => [
        'invoices' => 'invoices',
        'lease_documents' => 'lease-documents',
        'tenant_documents' => 'tenant-documents',
        'billing_template_images' => 'billing-template-images',
        'settlement_claims' => 'settlement-claims',
        'special_advance_payments' => 'special-advance-payments',
        'account_transfers' => 'account-transfers',
        'account_external_repayments' => 'external-repayments',
    ],
];
