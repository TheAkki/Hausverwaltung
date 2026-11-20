<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Models\Group;
use App\Models\User;
use App\Services\BillingTemplateImages;
use App\Services\GroupOwnership\MasterDataCopier;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Konzept.md "#### Template": je ein Bild für Kopf- und Fußzeile, dazu weitere Bilder,
 * die das Template unter ihrem Namen einbindet ($images['name']).
 */
class BillingTemplateImagesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Group $group;

    private BillingTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->owner = User::factory()->create();
        $this->group = $this->owner->groups()->first();
        $this->template = BillingTemplate::create(['user_group_id' => $this->group->id, 'name' => 'Brief', 'content' => '<p>Inhalt</p>']);
    }

    /**
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return ['user_group_id' => $this->group->id, 'name' => 'Brief', 'content' => '<p>Inhalt</p>', ...$overrides];
    }

    private function upload(string $name, ?string $imageName = null, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->post(route('billing-templates.images.store', $this->template), array_filter([
            'image' => UploadedFile::fake()->image($name),
            'name' => $imageName,
        ]));
    }

    public function test_a_footer_image_is_stored_replaced_and_removed_like_the_header_image(): void
    {
        $this->actingAs($this->owner)->post(route('billing-templates.store'), $this->form([
            'name' => 'Neu', 'footer_image' => UploadedFile::fake()->image('fuss.png'),
        ]))->assertRedirect();
        $created = BillingTemplate::where('name', 'Neu')->sole();
        $first = $created->footer_image_path;
        FileStorage::disk()->assertExists($first);
        $this->assertNull($created->header_image_path);

        $this->actingAs($this->owner)->put(route('billing-templates.update', $created), $this->form([
            'name' => 'Neu', 'footer_image' => UploadedFile::fake()->image('fuss2.png'),
        ]))->assertRedirect();
        $second = $created->fresh()->footer_image_path;
        $this->assertNotSame($first, $second);
        FileStorage::disk()->assertMissing($first);

        $this->actingAs($this->owner)->put(route('billing-templates.update', $created), $this->form(['name' => 'Neu', 'remove_footer_image' => '1']))->assertRedirect();
        $this->assertNull($created->fresh()->footer_image_path);
        FileStorage::disk()->assertMissing($second);
    }

    public function test_further_images_get_a_name_from_the_form_or_the_file_name(): void
    {
        $this->upload('Unterschrift Max.png')->assertRedirect(route('billing-templates.edit', $this->template))->assertSessionHas('image_status');
        $this->upload('stempel.png', 'firmen_stempel')->assertRedirect();

        $this->assertSame(['firmen_stempel', 'unterschrift-max'], $this->template->images()->pluck('name')->all());
        $this->assertSame('Unterschrift Max.png', $this->template->images()->where('name', 'unterschrift-max')->value('original_name'));
    }

    public function test_an_image_with_an_existing_name_replaces_the_previous_file(): void
    {
        $this->upload('alt.png', 'logo');
        $old = $this->template->images()->sole();

        $this->upload('neu.png', 'logo');

        $new = $this->template->images()->sole();
        $this->assertSame($old->id, $new->id);
        $this->assertSame('neu.png', $new->original_name);
        FileStorage::disk()->assertMissing($old->file_path);
        FileStorage::disk()->assertExists($new->file_path);
    }

    public function test_invalid_names_files_and_too_many_images_are_rejected(): void
    {
        $this->upload('a.png', 'Mit Leerzeichen')->assertSessionHasErrors('name');
        $this->actingAs($this->owner)->post(route('billing-templates.images.store', $this->template), [
            'image' => UploadedFile::fake()->create('text.pdf', 1, 'application/pdf'),
        ])->assertSessionHasErrors('image');

        config(['files.template_images.max_per_template' => 1]);
        $this->upload('eins.png', 'eins')->assertSessionHasNoErrors();
        $this->upload('zwei.png', 'zwei')->assertSessionHasErrors('image');
        $this->upload('ersatz.png', 'eins')->assertSessionHasNoErrors();

        $this->assertSame(['eins'], $this->template->images()->pluck('name')->all());
    }

    public function test_a_file_name_without_usable_characters_gets_a_fallback_name_and_too_long_names_fail(): void
    {
        $this->assertSame('bild', BillingTemplateImages::suggestName('___.png'));
        $this->assertSame('ubersicht-2026', BillingTemplateImages::suggestName('Übersicht 2026.jpg'));
        $this->assertSame(BillingTemplateImage::NAME_MAX_LENGTH, strlen(BillingTemplateImages::suggestName(str_repeat('a', 80).'.png')));

        $this->expectException(ValidationException::class);
        app(BillingTemplateImages::class)->put($this->template, UploadedFile::fake()->image('x.png'), str_repeat('a', BillingTemplateImage::NAME_MAX_LENGTH + 1));
    }

    public function test_only_members_of_the_templates_group_manage_and_see_its_images(): void
    {
        $stranger = User::factory()->create();
        $this->upload('a.png', 'logo', $stranger)->assertForbidden();
        $this->upload('a.png', 'logo');
        $image = $this->template->images()->sole();

        $this->actingAs($stranger)->get($image->url())->assertForbidden();
        $this->actingAs($this->owner)->get($image->url())->assertOk();
        $this->actingAs($stranger)->delete(route('billing-templates.images.destroy', [$this->template, $image]))->assertForbidden();

        $other = BillingTemplate::create(['user_group_id' => $this->group->id, 'name' => 'Andere', 'content' => 'x']);
        $this->actingAs($this->owner)->delete(route('billing-templates.images.destroy', [$other, $image]))->assertNotFound();

        $this->actingAs($this->owner)->delete(route('billing-templates.images.destroy', [$this->template, $image]))
            ->assertRedirect(route('billing-templates.edit', $this->template));
        $this->assertSame(0, $this->template->images()->count());
        FileStorage::disk()->assertMissing($image->file_path);
    }

    public function test_the_footer_image_is_delivered_only_to_members(): void
    {
        $this->actingAs($this->owner)->put(route('billing-templates.update', $this->template), $this->form([
            'footer_image' => UploadedFile::fake()->image('fuss.png'),
        ]));
        $url = $this->template->fresh()->footerImageUrl();

        $this->actingAs($this->owner)->get($url)->assertOk();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->assertNull(BillingTemplate::create(['name' => 'Ohne', 'content' => 'x'])->footerImageUrl());
    }

    public function test_edit_and_show_list_the_images_with_their_template_snippet(): void
    {
        $this->upload('logo.png', 'logo');

        $edit = $this->actingAs($this->owner)->get(route('billing-templates.edit', $this->template))->assertOk();
        $edit->assertSee('data-template-image="logo"', false);
        $edit->assertSee("\$images['logo']", false);
        $edit->assertSee(route('billing-templates.images.store', $this->template), false);
        $edit->assertSee('name="footer_image"', false);

        $show = $this->actingAs($this->owner)->get(route('billing-templates.show', $this->template))->assertOk();
        $show->assertSee('data-template-image="logo"', false);
        $show->assertDontSee(route('billing-templates.images.store', $this->template), false);

        $empty = BillingTemplate::create(['user_group_id' => $this->group->id, 'name' => 'Leer', 'content' => 'x']);
        $this->actingAs($this->owner)->get(route('billing-templates.show', $empty))->assertSee(__('Noch keine weiteren Bilder.'));
    }

    public function test_the_preview_embeds_footer_and_named_images_and_the_check_reports_unknown_names(): void
    {
        $this->upload('logo.png', 'logo');
        app(BillingTemplateImages::class)->putSlot($this->template, 'footer_image_path', UploadedFile::fake()->image('fuss.png'));

        $preview = $this->actingAs($this->owner)->post(route('billing-templates.preview', $this->template), [
            'content' => '<img id="logo" src="{{ $images[\'logo\'] }}">',
            'footer' => '<img id="fuss" src="{{ $footerImage }}">',
        ])->assertOk();
        $this->assertMatchesRegularExpression('/id="logo" src="data:image\/png;base64,/', $preview->getContent());
        $this->assertMatchesRegularExpression('/id="fuss" src="data:image\/png;base64,/', $preview->getContent());

        $this->actingAs($this->owner)->from(route('billing-templates.edit', $this->template))
            ->post(route('billing-templates.check', $this->template), ['content' => '<img src="{{ $images[\'fehlt\'] }}">'])
            ->assertSessionHasErrors(['template_check' => __('Unbekannter Schlüssel ":key" in einem Array-Zugriff. Bitte auf der Hilfeseite prüfen, welche Schlüssel zur Verfügung stehen.', ['key' => 'fehlt'])]);

        $this->actingAs($this->owner)->from(route('billing-templates.edit', $this->template))
            ->post(route('billing-templates.check', $this->template), ['content' => '@if ($footerImage)<img src="{{ $footerImage }}">@endif<img src="{{ $images[\'logo\'] }}">'])
            ->assertSessionHasNoErrors();
    }

    public function test_image_variables_skip_missing_files(): void
    {
        $this->upload('logo.png', 'logo');
        FileStorage::disk()->delete($this->template->images()->sole()->file_path);

        $this->assertSame(['headerImage' => null, 'footerImage' => null, 'images' => []], $this->template->imageVariables());
    }

    public function test_duplicating_copies_every_image_as_its_own_file(): void
    {
        $this->actingAs($this->owner)->put(route('billing-templates.update', $this->template), $this->form([
            'header_image' => UploadedFile::fake()->image('kopf.png'),
            'footer_image' => UploadedFile::fake()->image('fuss.png'),
        ]));
        $this->upload('logo.png', 'logo');
        $original = $this->template->fresh();

        $this->actingAs($this->owner)->post(route('billing-templates.duplicate', $original))->assertRedirect();
        $copy = BillingTemplate::where('name', __(':name (Kopie)', ['name' => 'Brief']))->sole();

        foreach (['header_image_path', 'footer_image_path'] as $column) {
            $this->assertNotSame($original->{$column}, $copy->{$column});
            $this->assertSame(FileStorage::disk()->get($original->{$column}), FileStorage::disk()->get($copy->{$column}));
        }
        $this->assertSame(['logo'], $copy->images()->pluck('name')->all());
        $this->assertNotSame($original->images()->sole()->file_path, $copy->images()->sole()->file_path);

        $original->delete();
        foreach ($copy->filePaths() as $path) {
            FileStorage::disk()->assertExists($path);
        }
        foreach ([$original->header_image_path, $original->footer_image_path] as $path) {
            FileStorage::disk()->assertMissing($path);
        }
    }

    public function test_copying_into_another_group_takes_the_images_along(): void
    {
        $this->upload('logo.png', 'logo');
        $shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->owner->id]);

        [$copy, $created] = app(MasterDataCopier::class)->copyTo($this->template, $shared->id);

        $this->assertTrue($created);
        $this->assertSame($shared->id, $copy->user_group_id);
        $this->assertFalse($copy->is_default);
        $this->assertSame(['logo'], $copy->images()->pluck('name')->all());
        $this->assertNotSame($this->template->images()->sole()->file_path, $copy->images()->sole()->file_path);
    }

    public function test_deleting_a_template_through_the_web_removes_all_its_files(): void
    {
        $this->upload('logo.png', 'logo');
        app(BillingTemplateImages::class)->putSlot($this->template, 'header_image_path', UploadedFile::fake()->image('kopf.png'));
        $paths = $this->template->fresh()->filePaths();
        $this->assertCount(2, $paths);

        $this->actingAs($this->owner)->delete(route('billing-templates.destroy', $this->template))->assertRedirect();

        foreach ($paths as $path) {
            FileStorage::disk()->assertMissing($path);
        }
        $this->assertSame(0, BillingTemplateImage::count());
    }

    public function test_an_unknown_slot_column_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(BillingTemplateImages::class)->putSlot($this->template, 'content', UploadedFile::fake()->image('x.png'));
    }
}
