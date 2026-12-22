<?php

namespace Database\Seeders;

use App\Models\Theme;
use Illuminate\Database\Seeder;

/**
 * Seeds the built-in UI themes (Standard, Matrix, Matrix Blue, Norton Commander) with their CSS overrides.
 */
class ThemeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Theme::updateOrCreate(
            ['slug' => 'standard'],
            ['name' => 'Standard', 'css' => null, 'is_builtin' => true]
        );

        // Renamed from "NCurses"; update any pre-existing row in place so it keeps
        // its id (and thus stays attached to users who already selected it) instead
        // of leaving a stale duplicate behind under the old slug. Falls back to the
        // already-renamed "matrix" row (or creates a fresh one) so re-running the
        // seeder after the rename has already happened doesn't collide on the
        // unique slug constraint.
        $matrix = Theme::where('slug', 'ncurses')->first()
            ?? Theme::where('slug', 'matrix')->first()
            ?? new Theme(['slug' => 'matrix']);
        $matrix->fill(['slug' => 'matrix', 'name' => 'Matrix', 'css' => $this->matrixCss(), 'is_builtin' => true]);
        $matrix->save();

        Theme::updateOrCreate(
            ['slug' => 'matrix-blue'],
            ['name' => 'Matrix Blue', 'css' => $this->matrixBlueCss(), 'is_builtin' => true]
        );

        Theme::updateOrCreate(
            ['slug' => 'norton-commander'],
            ['name' => 'Norton Commander', 'css' => $this->nortonCommanderCss(), 'is_builtin' => true]
        );
    }

    private function matrixCss(): string
    {
        return <<<'CSS'
body {
    background-color: #000 !important;
    color: #33ff66 !important;
    font-family: "Courier New", Courier, monospace !important;
}
.bg-gray-100, .bg-gray-50, .bg-gray-900 { background-color: #000 !important; }
.bg-white, .bg-gray-800, .bg-gray-700 { background-color: #111 !important; }
.text-gray-900, .text-gray-800, .text-gray-700 { color: #33ff66 !important; }
.text-gray-600, .text-gray-500, .text-gray-400 { color: #1f8a3d !important; }
.text-white { color: #33ff66 !important; }
.border-gray-100, .border-gray-200, .border-gray-300, .border, .border-t, .border-b {
    border-color: #1f8a3d !important;
}
.shadow, .shadow-sm { box-shadow: none !important; }
a, .hover\:underline:hover { color: #33ff66 !important; }
button, .rounded-md, .rounded-lg {
    border-radius: 0 !important;
}
input, select, textarea {
    background-color: #000 !important;
    color: #33ff66 !important;
    border-color: #1f8a3d !important;
}
.text-red-600, .text-red-700 { color: #ff5555 !important; }
.bg-red-600, .bg-red-500, .bg-red-700 { background-color: #330000 !important; color: #ff5555 !important; }
/* Akzentfarben der Standardoberfläche (Indigo/Blau) in Grün: aktive Menülinie, Links wie
   "Teilen", Häkchen, Fokusrahmen, Kontrollkästchen, Markierung. */
.text-indigo-500, .text-indigo-600, .text-indigo-700, .text-blue-600,
.focus\:text-indigo-800:focus, .hover\:text-indigo-800:hover { color: #33ff66 !important; }
.bg-indigo-50, .bg-indigo-100, .focus\:bg-indigo-100:focus { background-color: #0b2b14 !important; }
.bg-blue-600 { background-color: #1f8a3d !important; }
.border-indigo-200, .border-indigo-400, .focus\:border-indigo-500:focus, .focus\:border-indigo-700:focus {
    border-color: #33ff66 !important;
}
.focus\:ring-indigo-500:focus { --tw-ring-color: #33ff66 !important; }
input:focus, select:focus, textarea:focus {
    border-color: #33ff66 !important;
    --tw-ring-color: #33ff66 !important;
}
input[type="checkbox"], input[type="radio"] {
    color: #33ff66 !important;
    --tw-ring-color: #33ff66 !important;
    --tw-ring-offset-color: #000 !important;
}
input[type="checkbox"]:checked, input[type="radio"]:checked {
    background-color: #1f8a3d !important;
    border-color: #33ff66 !important;
}
:focus-visible { outline-color: #33ff66 !important; }
::selection { background-color: #1f8a3d; color: #000; }
html { accent-color: #33ff66; color-scheme: dark; }
/* Native Bedienelemente (Chrome/Edge/Safari) grün tönen: Pfeile der Zahlenfelder und
   Kalendersymbol der Datumsfelder. Firefox zeigt sie über color-scheme dunkel. */
input[type="number"]::-webkit-inner-spin-button, input[type="number"]::-webkit-outer-spin-button {
    filter: sepia(1) saturate(5) hue-rotate(65deg);
}
input::-webkit-calendar-picker-indicator {
    filter: invert(48%) sepia(90%) saturate(900%) hue-rotate(80deg) brightness(110%);
}
/* Linien ohne eigene Farbklasse (z. B. Trennlinien von divide-y) erben die Grundfarbe. */
*, ::before, ::after { border-color: #1f8a3d; }
/* Kreditverlauf: Restschuld grün, Schuld ohne Tilgungen breit gelbgrün, Höchststand gelbgrün. */
.loan-chart-grid { stroke: #0b2b14 !important; }
.loan-chart-label { fill: #1f8a3d !important; }
.loan-chart-debt { stroke: #33ff66 !important; }
.loan-chart-gross { stroke: #ccff33 !important; stroke-opacity: 0.45 !important; }
.loan-chart-peak { stroke: #ccff33 !important; }
.loan-chart-peak-point, .loan-chart-peak-label { fill: #ccff33 !important; }
CSS;
    }

    private function matrixBlueCss(): string
    {
        return <<<'CSS'
body {
    background-color: #000 !important;
    color: #00d2ff !important;
    text-shadow: 0 0 6px rgba(0, 210, 255, 0.85) !important;
    font-family: "Courier New", Courier, monospace !important;
}
.bg-gray-100, .bg-gray-50, .bg-gray-900 { background-color: #000 !important; }
.bg-white, .bg-gray-800, .bg-gray-700 { background-color: #111 !important; }
.text-gray-900, .text-gray-800, .text-gray-700 {
    color: #00d2ff !important;
    text-shadow: 0 0 6px rgba(0, 210, 255, 0.85) !important;
}
.text-gray-600, .text-gray-500, .text-gray-400 { color: #3ab6e8 !important; }
.text-white { color: #00d2ff !important; }
.border-gray-100, .border-gray-200, .border-gray-300, .border, .border-t, .border-b {
    border-color: #3ab6e8 !important;
}
.shadow, .shadow-sm { box-shadow: none !important; }
a, .hover\:underline:hover {
    color: #00d2ff !important;
    text-shadow: 0 0 6px rgba(0, 210, 255, 0.85) !important;
}
button, .rounded-md, .rounded-lg {
    border-radius: 0 !important;
}
input, select, textarea {
    background-color: #000 !important;
    color: #00d2ff !important;
    text-shadow: 0 0 6px rgba(0, 210, 255, 0.85) !important;
    border-color: #3ab6e8 !important;
}
.text-red-600, .text-red-700 { color: #ff5555 !important; }
.bg-red-600, .bg-red-500, .bg-red-700 { background-color: #330000 !important; color: #ff5555 !important; }
.loan-chart-grid { stroke: #0a2a35 !important; }
.loan-chart-label { fill: #3ab6e8 !important; }
.loan-chart-debt { stroke: #00d2ff !important; }
.loan-chart-gross { stroke: #ffffff !important; stroke-opacity: 0.45 !important; }
.loan-chart-peak { stroke: #ffffff !important; }
.loan-chart-peak-point, .loan-chart-peak-label { fill: #ffffff !important; }
CSS;
    }

    private function nortonCommanderCss(): string
    {
        return <<<'CSS'
body {
    background-color: #0000aa !important;
    color: #ffffff !important;
    font-family: "Courier New", Courier, monospace !important;
}
.bg-gray-100, .bg-gray-50, .bg-gray-900 { background-color: #0000aa !important; }
.bg-white, .bg-gray-700 { background-color: #0000cc !important; }
.bg-gray-800 { background-color: #00aaaa !important; }
.text-gray-900, .text-gray-800, .text-gray-700 { color: #ffffff !important; }
.text-gray-600, .text-gray-500, .text-gray-400 { color: #55ffff !important; }
.text-white { color: #000000 !important; }
.border-gray-100, .border-gray-200, .border-gray-300, .border, .border-t, .border-b {
    border-color: #ffffff !important;
}
.shadow, .shadow-sm { box-shadow: none !important; }
a, .hover\:underline:hover { color: #ffff55 !important; }
button, .rounded-md, .rounded-lg {
    border-radius: 0 !important;
}
input, select, textarea {
    background-color: #ffffff !important;
    color: #000000 !important;
    border-color: #0000aa !important;
}
.text-red-600, .text-red-700 { color: #ffff55 !important; }
.bg-red-600, .bg-red-500, .bg-red-700 { background-color: #aa0000 !important; color: #ffffff !important; }
.bg-green-500 { background-color: #0000aa !important; }
.loan-chart-grid { stroke: #5555ff !important; }
.loan-chart-label { fill: #55ffff !important; }
.loan-chart-debt { stroke: #ffff55 !important; }
.loan-chart-gross { stroke: #55ffff !important; stroke-opacity: 0.6 !important; }
.loan-chart-peak { stroke: #ff55ff !important; }
.loan-chart-peak-point, .loan-chart-peak-label { fill: #ff55ff !important; }
CSS;
    }
}
