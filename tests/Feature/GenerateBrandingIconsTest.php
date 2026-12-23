<?php

// KI-generiert

namespace Tests\Feature;

use App\Support\Branding;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * php artisan branding:icons: erzeugt favicon.ico und apple-touch-icon.png aus dem
 * App-Icon. Läuft auf einem eigenen public-Verzeichnis mit gefälschten Werkzeugen –
 * die echten Dateien unter public/ bleiben unberührt.
 */
class GenerateBrandingIconsTest extends TestCase
{
    private const EDGE_COLOR = 'srgba(43,108,184,1)';

    private string $public;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->public = storage_path('framework/testing/branding-'.uniqid());
        $this->work = $this->public.'-arbeit';
        $source = $this->public.'/'.Branding::path(Branding::APP_ICON);
        File::ensureDirectoryExists(dirname($source));
        File::copy(public_path(Branding::path(Branding::APP_ICON)), $source);
        $this->app->usePublicPath($this->public);
        config([
            'branding.work_directory' => $this->work,
            'branding.inkscape' => 'inkscape-test',
            'branding.imagemagick' => 'magick-test',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->public);
        File::deleteDirectory($this->work);
        parent::tearDown();
    }

    /** Werkzeuge, die ihre Zieldatei (letztes Argument) wirklich anlegen. */
    private function fakeTools(string $color = self::EDGE_COLOR, ?string $skip = null): void
    {
        Process::fake(function (PendingProcess $process) use ($color, $skip) {
            $command = $process->command;
            $last = end($command);

            if ($last === 'info:') {
                return Process::result(output: $color."\n");
            }

            $target = $last;
            foreach ($command as $argument) {
                if (str_starts_with($argument, '--export-filename=')) {
                    $target = substr($argument, strlen('--export-filename='));
                }
            }

            if (basename($target) !== $skip) {
                File::put($target, 'BILD '.basename($target));
            }

            return Process::result();
        });
    }

    public function test_the_command_renders_every_size_and_replaces_both_icons(): void
    {
        $this->fakeTools();
        $source = $this->public.'/'.Branding::path(Branding::APP_ICON);

        $this->artisan('branding:icons')
            ->expectsOutputToContain(Branding::FAVICON_ICO)
            ->assertSuccessful();

        foreach ([16, 32, 48, 180] as $size) {
            Process::assertRan(fn (PendingProcess $process) => $process->command === [
                'inkscape-test', $source, '--export-type=png', '--export-filename='.$this->work."/icon-{$size}.png", '-w', (string) $size, '-h', (string) $size,
            ]);
        }
        Process::assertRan(fn (PendingProcess $process) => $process->command === [
            'magick-test', $this->work.'/icon-16.png', $this->work.'/icon-32.png', $this->work.'/icon-48.png', $this->work.'/favicon.ico',
        ]);
        Process::assertRan(fn (PendingProcess $process) => $process->command === [
            'magick-test', $this->work.'/icon-180.png', '-format', '%[pixel:p{4,90}]', 'info:',
        ]);
        Process::assertRan(fn (PendingProcess $process) => $process->command === [
            'magick-test', $this->work.'/icon-180.png', '-background', self::EDGE_COLOR, '-flatten',
            '-strip', '-define', 'png:exclude-chunk=date,time,tEXt,zTXt,iTXt', $this->work.'/apple-touch-icon.png',
        ]);

        $this->assertSame('BILD favicon.ico', File::get($this->public.'/'.Branding::FAVICON_ICO));
        $this->assertSame('BILD apple-touch-icon.png', File::get($this->public.'/'.Branding::TOUCH_ICON));
        $this->assertDirectoryDoesNotExist($this->work);
    }

    public function test_duplicate_sizes_are_rendered_once_and_tiny_icons_sample_inside_the_image(): void
    {
        $this->fakeTools();
        config(['branding.favicon_sizes' => [2, '2', 256], 'branding.touch_icon_size' => 2]);

        $this->artisan('branding:icons')->assertSuccessful();

        Process::assertRanTimes(fn (PendingProcess $process) => in_array('--export-filename='.$this->work.'/icon-2.png', $process->command, true), 2);
        Process::assertRan(fn (PendingProcess $process) => $process->command === [
            'magick-test', $this->work.'/icon-2.png', $this->work.'/icon-256.png', $this->work.'/favicon.ico',
        ]);
        Process::assertRan(fn (PendingProcess $process) => in_array('%[pixel:p{1,1}]', $process->command, true));
    }

    public function test_a_missing_app_icon_stops_before_any_tool_runs(): void
    {
        Process::fake();
        config(['branding.app_icon' => 'fehlt.svg']);

        $this->artisan('branding:icons')
            ->expectsOutputToContain('App-Icon nicht gefunden')
            ->assertFailed();

        Process::assertNothingRan();
    }

    public function test_a_failing_tool_keeps_the_old_icons(): void
    {
        Process::fake(['*' => Process::result(errorOutput: "kein Display\n", exitCode: 1)]);
        File::put($this->public.'/'.Branding::FAVICON_ICO, 'ALT');

        $this->artisan('branding:icons')
            ->expectsOutputToContain('Inkscape (16 px) fehlgeschlagen: kein Display')
            ->assertFailed();

        $this->assertSame('ALT', File::get($this->public.'/'.Branding::FAVICON_ICO));
        $this->assertFileDoesNotExist($this->public.'/'.Branding::TOUCH_ICON);
        $this->assertDirectoryDoesNotExist($this->work);
    }

    public function test_an_invalid_edge_color_is_not_passed_on(): void
    {
        $this->fakeTools('rot; rm -rf /');

        $this->artisan('branding:icons')
            ->expectsOutputToContain('keine gültige Randfarbe')
            ->assertFailed();

        Process::assertDidntRun(fn (PendingProcess $process) => in_array('-flatten', $process->command, true));
    }

    public function test_hex_colors_are_accepted(): void
    {
        $this->fakeTools('#2B6CB8FF');

        $this->artisan('branding:icons')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process) => in_array('#2B6CB8FF', $process->command, true));
    }

    public function test_a_missing_output_replaces_neither_icon(): void
    {
        $this->fakeTools(skip: Branding::TOUCH_ICON);
        File::put($this->public.'/'.Branding::FAVICON_ICO, 'ALT');

        $this->artisan('branding:icons')
            ->expectsOutputToContain(Branding::TOUCH_ICON.' wurde nicht erzeugt.')
            ->assertFailed();

        $this->assertSame('ALT', File::get($this->public.'/'.Branding::FAVICON_ICO));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidSizes(): array
    {
        return [
            'keine Liste' => ['branding.favicon_sizes', '16'],
            'leere Liste' => ['branding.favicon_sizes', []],
            'null' => ['branding.favicon_sizes', [0]],
            'zu groß für ICO' => ['branding.favicon_sizes', [257]],
            'kein Integer' => ['branding.favicon_sizes', ['16px']],
            'Apple-Icon negativ' => ['branding.touch_icon_size', -180],
            'Apple-Icon Text' => ['branding.touch_icon_size', 'groß'],
        ];
    }

    #[DataProvider('invalidSizes')]
    public function test_invalid_sizes_are_rejected(string $key, mixed $value): void
    {
        $this->fakeTools();
        config([$key => $value]);

        $this->artisan('branding:icons')->assertFailed();

        $this->assertFileDoesNotExist($this->public.'/'.Branding::FAVICON_ICO);
        $this->assertDirectoryDoesNotExist($this->work);
    }
}
