{{-- Vollständige Listen für nachgeladene Auswahllisten (resources/js/lazy-select.js):
     einmal je Seite statt in jeder Zeile. @json maskiert <, >, & und Anführungszeichen. --}}
@props(['lists'])
@if ($lists !== [])
<script type="application/json" data-lazy-option-lists>@json($lists)</script>
@endif
