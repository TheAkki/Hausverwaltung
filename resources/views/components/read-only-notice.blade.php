{{-- Hinweis für Viewer (Konzept.md "### Benutzergruppen"): Die Daten sind nur lesbar;
     Export und Abrechnungen bleiben möglich. --}}
<div {{ $attributes->merge(['class' => 'bg-yellow-50 border border-yellow-200 text-yellow-900 rounded-lg p-4 text-sm']) }} data-read-only-notice>
    {{ __('Nur Lesezugriff: Du bist in dieser Gruppe „Nur Lesen“. Du kannst alles ansehen, exportieren und Abrechnungen erstellen, aber nichts ändern.') }}
</div>
