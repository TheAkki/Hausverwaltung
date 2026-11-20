<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\BillingTemplate;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Fußbild und weitere Bilder einer Vorlage über die REST-API.
 */
class BillingTemplateImageApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = $this->apiUser();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return ['user_group_id' => $this->groupOf($this->user)->id, 'name' => 'Brief', 'content' => '<p>x</p>', ...$overrides];
    }

    private function template(): BillingTemplate
    {
        return BillingTemplate::create($this->payload());
    }

    public function test_header_and_footer_image_can_be_sent_when_creating_and_removed_when_updating(): void
    {
        $created = $this->post(route('api.billing-templates.store'), $this->payload([
            'header_image' => UploadedFile::fake()->image('kopf.png'),
            'footer_image' => UploadedFile::fake()->image('fuss.png'),
        ]), self::JSON)->assertCreated()->assertJsonPath('images', [])->json();
        FileStorage::disk()->assertExists($created['footer_image_path']);

        $this->putJson(route('api.billing-templates.update', $created['id']), $this->payload(['remove_footer_image' => true]))
            ->assertOk()->assertJsonPath('footer_image_path', null);
        FileStorage::disk()->assertMissing($created['footer_image_path']);
        $this->assertNotNull(BillingTemplate::find($created['id'])->header_image_path);
    }

    public function test_the_footer_image_has_its_own_upload_endpoint(): void
    {
        $template = $this->template();

        $first = $this->post(route('api.billing-templates.footer-image.store', $template), ['footer_image' => UploadedFile::fake()->image('a.png')], self::JSON)
            ->assertOk()->json('footer_image_path');
        $second = $this->post(route('api.billing-templates.footer-image.store', $template), ['footer_image' => UploadedFile::fake()->image('b.png')], self::JSON)
            ->assertOk()->json('footer_image_path');

        $this->assertNotSame($first, $second);
        FileStorage::disk()->assertMissing($first);
        $this->post(route('api.billing-templates.footer-image.store', $template), [], self::JSON)->assertUnprocessable();
    }

    public function test_further_images_are_created_replaced_listed_fetched_and_removed(): void
    {
        $template = $this->template();
        $store = route('api.billing-templates.images.store', $template);

        $image = $this->post($store, ['image' => UploadedFile::fake()->image('Logo Neu.png')], self::JSON)
            ->assertCreated()->assertJsonPath('name', 'logo-neu')->assertJsonMissingPath('file_path')->json();
        $this->post($store, ['image' => UploadedFile::fake()->image('anders.png'), 'name' => 'logo-neu'], self::JSON)
            ->assertOk()->assertJsonPath('id', $image['id'])->assertJsonPath('original_name', 'anders.png');

        $this->getJson(route('api.billing-templates.show', $template))->assertJsonPath('images.0.name', 'logo-neu');
        $this->getJson(route('api.billing-templates.index'))->assertJsonPath('0.images.0.name', 'logo-neu');
        $this->get(route('api.billing-templates.images.show', [$template, $image['id']]))->assertOk();

        $this->deleteJson(route('api.billing-templates.images.destroy', [$template, $image['id']]))->assertNoContent();
        $this->assertSame(0, $template->images()->count());
    }

    public function test_invalid_names_and_foreign_templates_are_rejected(): void
    {
        $template = $this->template();
        $this->post(route('api.billing-templates.images.store', $template), [
            'image' => UploadedFile::fake()->image('x.png'), 'name' => '../geheim',
        ], self::JSON)->assertUnprocessable()->assertJsonValidationErrors('name');

        $image = $template->images()->create(['name' => 'logo', 'file_path' => 'billing-template-images/logo.png']);
        $other = BillingTemplate::create($this->payload(['name' => 'Andere']));
        $this->getJson(route('api.billing-templates.images.show', [$other, $image]))->assertNotFound();
        $this->deleteJson(route('api.billing-templates.images.destroy', [$other, $image]))->assertNotFound();

        $this->apiUser();
        $this->post(route('api.billing-templates.images.store', $template), ['image' => UploadedFile::fake()->image('x.png')], self::JSON)->assertForbidden();
        $this->getJson(route('api.billing-templates.images.show', [$template, $image]))->assertForbidden();
        $this->post(route('api.billing-templates.footer-image.store', $template), ['footer_image' => UploadedFile::fake()->image('x.png')], self::JSON)->assertForbidden();
    }

    public function test_deleting_a_template_removes_all_its_files(): void
    {
        $template = $this->template();
        $this->post(route('api.billing-templates.images.store', $template), ['image' => UploadedFile::fake()->image('logo.png')], self::JSON);
        $this->post(route('api.billing-templates.footer-image.store', $template), ['footer_image' => UploadedFile::fake()->image('fuss.png')], self::JSON);
        $paths = $template->fresh()->filePaths();

        $this->deleteJson(route('api.billing-templates.destroy', $template))->assertNoContent();

        $this->assertCount(2, $paths);
        foreach ($paths as $path) {
            FileStorage::disk()->assertMissing($path);
        }
    }
}
