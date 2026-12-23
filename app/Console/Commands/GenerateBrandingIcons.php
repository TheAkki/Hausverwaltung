<?php

namespace App\Console\Commands;

use App\Support\Branding;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Erzeugt public/favicon.ico und public/apple-touch-icon.png aus dem App-Icon
 * (config/branding.php) für Programme, die kein SVG lesen.
 *
 * Inkscape rendert das SVG für jede Größe einzeln (schärfer als Verkleinern),
 * ImageMagick fasst die Favicon-Größen zu einer ICO-Datei zusammen und füllt beim
 * Apple-Icon die transparenten Ecken mit der Randfarbe des Icons – iOS rundet die
 * Ecken selbst und würde Transparenz schwarz füllen. Beide Dateien entstehen erst im
 * Arbeitsverzeichnis und ersetzen die alten nur, wenn alle Schritte gelungen sind.
 */
#[Signature('branding:icons')]
#[Description('Erzeugt favicon.ico und apple-touch-icon.png aus dem App-Icon (braucht Inkscape und ImageMagick)')]
class GenerateBrandingIcons extends Command
{
    /** Größte Kantenlänge, die das ICO-Format speichern kann. */
    private const MAX_ICO_SIZE = 256;

    /** Abstand vom linken Rand (in Pixeln), an dem die Hintergrundfarbe gelesen wird. */
    private const SAMPLE_EDGE_OFFSET = 4;

    /** Farbangaben, wie ImageMagick sie für "%[pixel:…]" ausgibt. */
    private const COLOR_PATTERN = '/^(s?rgba?\([0-9.,%\s]+\)|#[0-9a-f]{6}([0-9a-f]{2})?)$/i';

    public function handle(): int
    {
        $source = public_path(Branding::path(Branding::APP_ICON));

        if (! is_file($source)) {
            $this->error("App-Icon nicht gefunden: {$source}");

            return self::FAILURE;
        }

        $work = (string) config('branding.work_directory');
        File::ensureDirectoryExists($work);

        try {
            $favicon = $this->favicon($source, $work);
            $touchIcon = $this->touchIcon($source, $work);
            $this->publish([Branding::FAVICON_ICO => $favicon, Branding::TOUCH_ICON => $touchIcon]);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }

        $this->info('Icons erzeugt aus '.Branding::path(Branding::APP_ICON).': '.Branding::FAVICON_ICO.', '.Branding::TOUCH_ICON);

        return self::SUCCESS;
    }

    private function favicon(string $source, string $work): string
    {
        $sizes = $this->faviconSizes();
        $pngs = array_map(fn (int $size): string => $this->render($source, $work, $size), $sizes);
        $target = $work.'/'.Branding::FAVICON_ICO;

        $this->runTool([$this->imagemagick(), ...$pngs, $target], 'ImageMagick (favicon.ico)');

        return $target;
    }

    private function touchIcon(string $source, string $work): string
    {
        $size = $this->size(config('branding.touch_icon_size'), PHP_INT_MAX, 'touch_icon_size');
        $png = $this->render($source, $work, $size);
        $background = $this->edgeColor($png, $size);
        $target = $work.'/'.Branding::TOUCH_ICON;

        // -strip und ohne Textblöcke (Zeitstempel, Software): gleiche Datei bei jedem Lauf.
        $this->runTool([
            $this->imagemagick(), $png, '-background', $background, '-flatten',
            '-strip', '-define', 'png:exclude-chunk=date,time,tEXt,zTXt,iTXt', $target,
        ], 'ImageMagick (apple-touch-icon.png)');

        return $target;
    }

    /** Rendert das SVG als quadratisches PNG der Kantenlänge $size. */
    private function render(string $source, string $work, int $size): string
    {
        $png = "{$work}/icon-{$size}.png";

        $this->runTool([
            (string) config('branding.inkscape'), $source, '--export-type=png',
            '--export-filename='.$png, '-w', (string) $size, '-h', (string) $size,
        ], "Inkscape ({$size} px)");

        return $png;
    }

    /** Farbe am linken Rand auf halber Höhe – dort liegt der Hintergrund des Icons. */
    private function edgeColor(string $png, int $size): string
    {
        $x = min(self::SAMPLE_EDGE_OFFSET, $size - 1);
        $y = intdiv($size, 2);
        $color = $this->runTool([$this->imagemagick(), $png, '-format', "%[pixel:p{{$x},{$y}}]", 'info:'], 'ImageMagick (Randfarbe)');

        if (preg_match(self::COLOR_PATTERN, $color) !== 1) {
            throw new RuntimeException("ImageMagick lieferte keine gültige Randfarbe: {$color}");
        }

        return $color;
    }

    /**
     * @return list<int>
     */
    private function faviconSizes(): array
    {
        $sizes = config('branding.favicon_sizes');

        if (! is_array($sizes) || $sizes === []) {
            throw new RuntimeException('branding.favicon_sizes muss mindestens eine Größe enthalten.');
        }

        return array_values(array_unique(array_map(
            fn (mixed $size): int => $this->size($size, self::MAX_ICO_SIZE, 'favicon_sizes'),
            $sizes,
        )));
    }

    private function size(mixed $value, int $max, string $key): int
    {
        $size = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

        if ($size === false) {
            throw new RuntimeException("Ungültige Größe in branding.{$key}: ".var_export($value, true));
        }

        return $size;
    }

    /**
     * Ersetzt die Dateien unter public/ erst, wenn alle erzeugt wurden.
     *
     * @param  array<string, string>  $files  Name unter public/ => erzeugte Datei
     */
    private function publish(array $files): void
    {
        foreach ($files as $name => $file) {
            if (! is_file($file) || filesize($file) === 0) {
                throw new RuntimeException("{$name} wurde nicht erzeugt.");
            }
        }

        foreach ($files as $name => $file) {
            File::copy($file, public_path($name));
        }
    }

    /**
     * Führt ein Werkzeug ohne Shell aus (Argumente als Liste) und gibt seine Ausgabe zurück.
     *
     * @param  list<string>  $command
     */
    private function runTool(array $command, string $step): string
    {
        $result = Process::timeout((int) config('branding.timeout_seconds'))->run($command);

        if (! $result->successful()) {
            throw new RuntimeException("{$step} fehlgeschlagen: ".trim($result->errorOutput()));
        }

        return trim($result->output());
    }

    private function imagemagick(): string
    {
        return (string) config('branding.imagemagick');
    }
}
