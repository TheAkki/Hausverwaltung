<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Theme;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Die Farben des Kreditverlaufs kommen aus eigenen CSS-Klassen (loan-chart-*): Jede in
 * den Views verwendete hat eine Standardfarbe in app.css, jedes eingebaute Theme mit
 * eigener Farbgebung färbt sie passend um, und der Theme-Editor kennt sie (über das
 * Matrix-Theme als Referenz der bekannten Elemente).
 */
class LoanChartThemeColorsTest extends TestCase
{
    use RefreshDatabase;

    private const CHART_CLASS = '/(?<![\w-])loan-chart-[a-z-]+(?![\w-])/';

    /** Eingebaute Themes mit eigenen Farben (Standard hat kein CSS). */
    private const COLORED_THEMES = ['matrix', 'matrix-blue', 'norton-commander'];

    /**
     * @return list<string>
     */
    private function chartClassesInViews(): array
    {
        $classes = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all(self::CHART_CLASS, $file->getContents(), $matches);
            $classes = [...$classes, ...$matches[0]];
        }

        return array_values(array_unique($classes));
    }

    public function test_every_chart_class_has_a_default_color(): void
    {
        $css = File::get(resource_path('css/app.css'));
        $classes = $this->chartClassesInViews();

        $this->assertNotEmpty($classes);
        foreach ($classes as $class) {
            $this->assertStringContainsString('.'.$class.' {', $css, "app.css hat keine Standardfarbe für {$class}.");
        }
    }

    public function test_every_colored_built_in_theme_sets_every_chart_class(): void
    {
        $this->seed(ThemeSeeder::class);

        foreach (self::COLORED_THEMES as $slug) {
            $css = Theme::where('slug', $slug)->sole()->css;
            foreach ($this->chartClassesInViews() as $class) {
                $this->assertMatchesRegularExpression('/\.'.preg_quote($class, '/').'(?![\w-])/', $css, "Theme {$slug} setzt {$class} nicht.");
            }
        }
    }

    public function test_the_theme_editor_knows_the_chart_classes(): void
    {
        $this->seed(ThemeSeeder::class);

        $this->assertContains('.loan-chart-debt', Theme::knownSelectors());
        $this->assertContains('.loan-chart-peak', Theme::knownSelectors());
    }
}
