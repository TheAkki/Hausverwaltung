{{-- Abschnitt, zu dem das Formular nach dem Absenden zurückkehrt (Middleware KeepPageSection). --}}
@props(['name'])
<input type="hidden" name="{{ \App\Support\PageSection::FIELD }}" value="{{ $name }}">
