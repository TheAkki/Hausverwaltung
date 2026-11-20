<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Theme;
use App\Models\User;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Das Matrix-Theme ist durchgehend grün: Jede Indigo-/Blau-Klasse, die die Oberfläche
 * verwendet, muss es auf Grün umstellen – auch künftig hinzukommende (sonst bleiben
 * Linien und Symbole blau).
 */
class MatrixThemeColorsTest extends TestCase
{
    use RefreshDatabase;

    /** Tailwind-Klassen mit blauer Akzentfarbe, samt Zustandspräfix (hover:, focus:). */
    private const BLUE_CLASS = '/(?<![\w:-])((?:hover|focus):)?(text|bg|border|ring)-(indigo|blue)-\d+(?![\w-])/';

    private function matrixCss(): string
    {
        $this->seed(ThemeSeeder::class);

        return Theme::where('slug', 'matrix')->sole()->css;
    }

    /**
     * @return list<string>
     */
    private function blueClassesInViews(): array
    {
        $classes = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all(self::BLUE_CLASS, $file->getContents(), $matches);
            $classes = [...$classes, ...$matches[0]];
        }

        return array_values(array_unique($classes));
    }

    public function test_every_blue_class_of_the_views_is_overridden(): void
    {
        $css = $this->matrixCss();
        $classes = $this->blueClassesInViews();

        $this->assertNotEmpty($classes);
        foreach ($classes as $class) {
            $selector = '.'.str_replace(':', '\\:', $class);
            $this->assertStringContainsString($selector, $css, "Matrix-Theme stellt {$class} nicht auf Grün um.");
        }
    }

    public function test_form_controls_spin_buttons_selection_and_plain_lines_are_green(): void
    {
        $css = $this->matrixCss();

        foreach ([
            'input:focus', 'input[type="checkbox"]:checked', '::selection', ':focus-visible', 'accent-color', '*, ::before, ::after',
            'color-scheme: dark', '::-webkit-inner-spin-button', '::-webkit-calendar-picker-indicator',
        ] as $rule) {
            $this->assertStringContainsString($rule, $css);
        }
        $this->assertDoesNotMatchRegularExpression('/#(2563eb|6366f1|4f46e5|818cf8)/i', $css);
    }

    public function test_a_user_with_the_matrix_theme_gets_the_rules_on_every_page(): void
    {
        $this->matrixCss();
        $user = User::factory()->create(['theme_id' => Theme::where('slug', 'matrix')->value('id')]);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('.focus\:ring-indigo-500:focus', false);
    }
}
