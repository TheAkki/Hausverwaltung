<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingTemplate;
use App\Models\User;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Das Backup nimmt Fußbild und weitere Bilder einer Vorlage mit und stellt sie wieder her.
 */
class BackupTemplateImagesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->user = User::factory()->create();
    }

    private function templateWithImages(?int $groupId, string $name): BillingTemplate
    {
        FileStorage::disk()->put("billing-template-images/{$name}-fuss.png", 'FUSS');
        FileStorage::disk()->put("billing-template-images/{$name}-logo.png", 'LOGO');
        $template = BillingTemplate::create([
            'user_group_id' => $groupId, 'name' => $name, 'content' => 'x',
            'footer_image_path' => "billing-template-images/{$name}-fuss.png",
        ]);
        $template->images()->create(['name' => 'logo', 'file_path' => "billing-template-images/{$name}-logo.png", 'original_name' => 'Logo.png']);

        return $template;
    }

    private function assertRestored(BillingTemplate $template): void
    {
        $this->assertSame('FUSS', FileStorage::disk()->get($template->footer_image_path));
        $image = $template->images()->sole();
        $this->assertSame(['logo', 'Logo.png', 'LOGO'], [$image->name, $image->original_name, FileStorage::disk()->get($image->file_path)]);
    }

    public function test_a_groups_template_comes_back_with_footer_and_named_images(): void
    {
        $this->templateWithImages($this->user->groups()->first()->id, 'Eigene');
        $path = app(BackupService::class)->export($this->user);

        $zip = new ZipArchive;
        $zip->open($path);
        $exported = json_decode((string) $zip->getFromName('backup.json'), true)['groups'][0]['billing_templates'][0];
        $zip->close();
        $this->assertSame('logo', $exported['images'][0]['name']);
        $this->assertNotNull($exported['footer_image']);

        app(BackupService::class)->import($this->user->fresh(), $path);
        unlink($path);

        $copies = BillingTemplate::where('name', 'Eigene')->orderBy('id')->get();
        $this->assertCount(2, $copies);
        $this->assertRestored($copies->last());
        $this->assertNotSame($copies->first()->footer_image_path, $copies->last()->footer_image_path);
    }

    public function test_the_full_backup_restores_images_of_built_in_templates(): void
    {
        $this->templateWithImages(null, 'System');
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $path = app(BackupService::class)->exportFull($admin);
        BillingTemplate::where('name', 'System')->sole()->delete();

        app(BackupService::class)->import($admin->fresh(), $path);
        unlink($path);

        $this->assertRestored(BillingTemplate::where('name', 'System')->sole());
    }

    public function test_images_with_names_the_interface_would_reject_are_skipped(): void
    {
        $template = $this->templateWithImages($this->user->groups()->first()->id, 'Eigene');
        $template->images()->create(['name' => 'Böse Name', 'file_path' => 'billing-template-images/Eigene-logo.png']);
        $path = app(BackupService::class)->export($this->user);

        app(BackupService::class)->import($this->user->fresh(), $path);
        unlink($path);

        $this->assertSame(['logo'], BillingTemplate::where('name', 'Eigene')->orderByDesc('id')->first()->images()->pluck('name')->all());
    }
}
