<?php

namespace App\Models;

use App\Observers\BillingTemplateObserver;
use App\Support\FileStorage;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Represents a Blade-based Betriebskostenabrechnung template with optional Kopf- und
 * Fußbild plus weiteren, benannten Bildern (images), used as the default template by
 * many ManagementGroups. `user_group_id` is
 * null for the built-in/"internal" templates (visible to everyone); self-created
 * templates are assigned to one of the creating user's Benutzergruppen.
 */
#[Fillable(['user_group_id', 'name', 'content', 'css_content', 'header', 'footer', 'header_image_path', 'footer_image_path', 'is_default'])]
#[ObservedBy(BillingTemplateObserver::class)]
class BillingTemplate extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ManagementGroup, $this>
     */
    public function managementGroups(): HasMany
    {
        return $this->hasMany(ManagementGroup::class, 'default_billing_template_id');
    }

    /**
     * @return BelongsTo<Group, $this>
     */
    public function userGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * Scopes to the built-in/"internal" templates (no group, visible to everyone) plus
     * those owned by a group the given user belongs to.
     *
     * @param  Builder<BillingTemplate>  $query
     * @return Builder<BillingTemplate>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(
            fn (Builder $q) => $q->whereNull('user_group_id')->orWhereIn('user_group_id', $user->groups->pluck('id'))
        );
    }

    /**
     * Weitere Bilder, im Template als $images['name'] verfügbar.
     *
     * @return HasMany<BillingTemplateImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(BillingTemplateImage::class)->orderBy('name');
    }

    public function headerImageUrl(): ?string
    {
        return $this->header_image_path ? route('files.billing-template-image', $this) : null;
    }

    public function footerImageUrl(): ?string
    {
        return $this->footer_image_path ? route('files.billing-template-footer-image', $this) : null;
    }

    /**
     * The header image embedded as a base64 data URI, for use in the Betriebskosten-
     * abrechnung's rendered HTML/PDF (see FileStorage::dataUri() for why not a URL).
     */
    public function headerImageDataUri(): ?string
    {
        return FileStorage::dataUri($this->header_image_path);
    }

    /**
     * Die Bild-Variablen des Templates: $headerImage, $footerImage (data:-URI oder null)
     * und $images (Name => data:-URI) – dieselben in Abrechnung, Vorschau und Prüfung.
     *
     * @return array{headerImage: ?string, footerImage: ?string, images: array<string, string>}
     */
    public function imageVariables(): array
    {
        return [
            'headerImage' => $this->headerImageDataUri(),
            'footerImage' => FileStorage::dataUri($this->footer_image_path),
            'images' => $this->images()->get()
                ->mapWithKeys(fn (BillingTemplateImage $image) => [$image->name => $image->dataUri()])
                ->filter()
                ->all(),
        ];
    }

    /**
     * Speichert eine Kopie mit eigenen Dateien (Kopf-, Fußbild, weitere Bilder) – das
     * Löschen der einen Vorlage darf die Bilder der anderen nicht entfernen.
     *
     * @param  callable(self): void  $adjust  setzt z. B. Name und Gruppe der Kopie
     */
    public function copyWithFiles(callable $adjust): self
    {
        $copy = $this->replicate();
        $copy->setRelations([]);
        $copy->is_default = false;
        $adjust($copy);
        $copy->header_image_path = FileStorage::duplicate($this->header_image_path);
        $copy->footer_image_path = FileStorage::duplicate($this->footer_image_path);
        $copy->save();

        foreach ($this->images()->get() as $image) {
            $path = FileStorage::duplicate($image->file_path);
            if ($path !== null) {
                $copy->images()->create(['name' => $image->name, 'file_path' => $path, 'original_name' => $image->original_name]);
            }
        }

        return $copy;
    }

    /**
     * Alle Dateien der Vorlage; beim Löschen entfernt (BillingTemplateObserver).
     *
     * @return list<string>
     */
    public function filePaths(): array
    {
        return array_values(array_filter([
            $this->header_image_path,
            $this->footer_image_path,
            ...$this->images()->pluck('file_path')->all(),
        ]));
    }
}
