{{-- Versteckte Option mit der längsten Bezeichnung der Liste: Die Auswahl ist schon vor
     dem Nachladen so breit wie danach, die Tabelle springt nicht (lazy-select.js entfernt sie). --}}
@props(['label'])
@if ($label !== '')
<option value="" hidden disabled data-lazy-placeholder>{{ $label }}</option>
@endif
