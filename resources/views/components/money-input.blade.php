{{--
    Betragsfeld im deutschen Format ("1.234,56") mit "€" dahinter. Ein Textfeld statt
    type="number", damit jeder Browser zwei Nachkommastellen zeigt; eingelesen wird die
    Eingabe von NormalizeMoneyInput, beim Verlassen formatiert sie money-input.js.
    "wrapper" sind die Layout-Klassen der Hülle (Breite, Abstand; ein <span>, damit das
    Feld auch in einem <label> stehen darf), alle anderen Attribute
    gehen an das Eingabefeld.
--}}
@props(['value' => null, 'disabled' => false, 'wrapper' => 'mt-1 block w-full'])

<span class="relative block {{ $wrapper }}">
    <input type="text" inputmode="decimal" autocomplete="off" data-money
        value="{{ money_input($value) }}"
        @disabled($disabled)
        {{ $attributes->merge(['class' => 'block w-full pr-7 text-right border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm']) }}>
    <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-2 text-sm text-gray-500" aria-hidden="true">{{ \App\Support\MoneyInput::CURRENCY_SYMBOL }}</span>
</span>
