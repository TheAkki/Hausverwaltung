<?php

namespace App\Services;

use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Support\FileStorage;
use Illuminate\Http\File;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Bilder einer Abrechnungsvorlage – eine Logik für Weboberfläche, API, Seeder und
 * Backup: Kopf- und Fußbild als feste Felder ($headerImage, $footerImage), dazu weitere
 * Bilder unter einem Namen ($images['name']). Ein Bild mit einem schon vorhandenen
 * Namen ersetzt das bisherige; so lässt sich ein Bild austauschen, ohne das Template
 * zu ändern.
 */
final class BillingTemplateImages
{
    public const FIELD_IMAGE = 'image';

    public const FIELD_NAME = 'name';

    /** Formularfeld => Spalte der festen Bilder. */
    public const SLOTS = ['header_image' => 'header_image_path', 'footer_image' => 'footer_image_path'];

    /** Präfix des Felds, das ein festes Bild entfernt (remove_header_image, remove_footer_image). */
    public const REMOVE_PREFIX = 'remove_';

    /** Name, wenn sich aus dem Dateinamen keiner bilden lässt. */
    private const FALLBACK_NAME = 'bild';

    /**
     * @return list<string>
     */
    public static function imageRules(): array
    {
        return ['image', 'max:'.(int) config('files.template_images.max_kilobytes')];
    }

    /**
     * Regeln für die festen Bilder (Kopf, Fuß) beim Anlegen/Bearbeiten einer Vorlage.
     *
     * @return array<string, list<string>>
     */
    public static function slotRules(): array
    {
        $rules = [];
        foreach (array_keys(self::SLOTS) as $field) {
            $rules[$field] = ['nullable', ...self::imageRules()];
            $rules[self::REMOVE_PREFIX.$field] = ['boolean'];
        }

        return $rules;
    }

    /**
     * Regeln für das Hochladen eines weiteren Bilds; ohne Namen wird er aus dem
     * Dateinamen gebildet.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::FIELD_IMAGE => ['required', ...self::imageRules()],
            self::FIELD_NAME => ['nullable', 'string', 'max:'.BillingTemplateImage::NAME_MAX_LENGTH, 'regex:'.BillingTemplateImage::NAME_PATTERN],
        ];
    }

    /**
     * Neue Werte der Spalten header_image_path/footer_image_path aus einer Anfrage: eine
     * hochgeladene Datei ersetzt das bisherige Bild, remove_* entfernt es.
     *
     * @return array<string, ?string>
     */
    public function slotValues(Request $request, ?BillingTemplate $template = null): array
    {
        $values = [];

        foreach (self::SLOTS as $field => $column) {
            $current = $template?->getAttribute($column);

            if ($request->hasFile($field)) {
                $values[$column] = FileStorage::store($request->file($field), FileStorage::BILLING_TEMPLATE_IMAGES);
                $this->deleteAfterCommit($current);
            } elseif ($request->boolean(self::REMOVE_PREFIX.$field) && $current !== null) {
                $values[$column] = null;
                $this->deleteAfterCommit($current);
            }
        }

        return $values;
    }

    /**
     * Setzt ein festes Bild (Spalte aus SLOTS) aus einer Datei und entfernt das bisherige.
     */
    public function putSlot(BillingTemplate $template, string $column, UploadedFile|File $file): void
    {
        if (! in_array($column, self::SLOTS, true)) {
            throw new \InvalidArgumentException("Unbekanntes Bildfeld \"{$column}\".");
        }

        $previous = $template->getAttribute($column);
        $template->update([$column => FileStorage::store($file, FileStorage::BILLING_TEMPLATE_IMAGES)]);
        $this->deleteAfterCommit($previous);
    }

    /**
     * Legt ein weiteres Bild an oder ersetzt das gleichnamige.
     *
     * @throws ValidationException wenn die Vorlage schon die Höchstzahl an Bildern hat
     *                             oder der Name ungültig ist
     */
    public function put(BillingTemplate $template, UploadedFile|File $file, ?string $name = null): BillingTemplateImage
    {
        $originalName = $file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename();
        $name = $this->validName(trim((string) $name) !== '' ? trim((string) $name) : self::suggestName($originalName));
        $existing = $template->images()->where('name', $name)->first();

        if ($existing === null) {
            $this->assertRoomFor($template);
        }

        $path = FileStorage::store($file, FileStorage::BILLING_TEMPLATE_IMAGES);

        if ($existing !== null) {
            $previous = $existing->file_path;
            $existing->update(['file_path' => $path, 'original_name' => $originalName]);
            $this->deleteAfterCommit($previous);

            return $existing;
        }

        return $template->images()->create(['name' => $name, 'file_path' => $path, 'original_name' => $originalName]);
    }

    public function remove(BillingTemplateImage $image): void
    {
        $path = $image->file_path;
        $image->delete();
        $this->deleteAfterCommit($path);
    }

    /**
     * Name aus einem Dateinamen: "Unterschrift Max.png" → "unterschrift-max".
     */
    public static function suggestName(string $fileName): string
    {
        $slug = Str::limit(Str::slug(pathinfo($fileName, PATHINFO_FILENAME)), BillingTemplateImage::NAME_MAX_LENGTH, '');

        return preg_match(BillingTemplateImage::NAME_PATTERN, $slug) === 1 ? $slug : self::FALLBACK_NAME;
    }

    private function validName(string $name): string
    {
        if (mb_strlen($name) > BillingTemplateImage::NAME_MAX_LENGTH || preg_match(BillingTemplateImage::NAME_PATTERN, $name) !== 1) {
            throw ValidationException::withMessages([self::FIELD_NAME => __(
                'Der Bildname darf nur Kleinbuchstaben, Ziffern, "-" und "_" enthalten (höchstens :max Zeichen).',
                ['max' => BillingTemplateImage::NAME_MAX_LENGTH]
            )]);
        }

        return $name;
    }

    private function assertRoomFor(BillingTemplate $template): void
    {
        $max = (int) config('files.template_images.max_per_template');

        if ($template->images()->count() >= $max) {
            throw ValidationException::withMessages([self::FIELD_IMAGE => __(
                'Eine Vorlage hat höchstens :max weitere Bilder.',
                ['max' => $max]
            )]);
        }
    }

    /**
     * Löscht eine ersetzte oder entfernte Datei erst nach dem Festschreiben – wird die
     * Änderung zurückgenommen (TransactionPerRequest), bleibt das Bild erhalten.
     */
    private function deleteAfterCommit(?string $path): void
    {
        if ($path !== null) {
            DB::afterCommit(fn () => FileStorage::delete($path));
        }
    }
}
