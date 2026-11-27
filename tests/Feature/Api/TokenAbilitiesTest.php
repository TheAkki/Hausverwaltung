<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Http\Middleware\EnsureTokenAbility;
use App\Models\User;
use App\Services\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;
use Tests\TestCase;

/**
 * Berechtigungen der API-Tokens (Konzept.md "### Berechtigungen"): Lesen, Schreiben,
 * Export; ein neuer Token hat keine, der Login-Token und alte Tokens ("*") alle. Gesetzt
 * werden sie im Profil oder über die API – dort nie mehr, als der Aufrufer selbst hat.
 * Angemeldet wird mit echten Bearer-Tokens, deren Berechtigungen in der Datenbank stehen.
 */
class TokenAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->user = User::factory()->create();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function bearer(array $abilities, ?User $user = null): string
    {
        return ($user ?? $this->user)->createToken('Test', $abilities)->plainTextToken;
    }

    private function as(string $bearer): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($bearer);
    }

    private function idOf(string $bearer): int
    {
        return PersonalAccessToken::findToken($bearer)->getKey();
    }

    public function test_reading_needs_read_and_the_answer_names_the_missing_permission(): void
    {
        $this->as($this->bearer([ApiTokens::ABILITY_WRITE]))->getJson(route('api.groups.index'))
            ->assertForbidden()
            ->assertJsonPath(EnsureTokenAbility::REQUIRED_FIELD, ApiTokens::ABILITY_READ)
            ->assertJsonPath('message', __('Diesem API-Token fehlt die Berechtigung „:ability“. Du kannst sie im Profil unter „API-Zugang“ vergeben.', [
                'ability' => __('Lesen'),
            ]));

        $this->as($this->bearer([ApiTokens::ABILITY_READ]))->getJson(route('api.groups.index'))->assertOk();
    }

    public function test_changing_needs_write(): void
    {
        $this->as($this->bearer([ApiTokens::ABILITY_READ, ApiTokens::ABILITY_EXPORT]))->postJson(route('api.groups.store'), ['name' => 'Neu'])
            ->assertForbidden()->assertJsonPath(EnsureTokenAbility::REQUIRED_FIELD, ApiTokens::ABILITY_WRITE);

        $this->as($this->bearer([ApiTokens::ABILITY_WRITE]))->postJson(route('api.groups.store'), ['name' => 'Neu'])->assertCreated();
    }

    public function test_the_backup_download_needs_export_and_the_import_needs_write(): void
    {
        $this->as($this->bearer([ApiTokens::ABILITY_READ, ApiTokens::ABILITY_WRITE]))->get(route('api.backup.export'))
            ->assertForbidden()->assertJsonPath(EnsureTokenAbility::REQUIRED_FIELD, ApiTokens::ABILITY_EXPORT);
        $this->as($this->bearer([ApiTokens::ABILITY_EXPORT]))->get(route('api.backup.export'))->assertOk();

        $administrator = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $this->as($this->bearer([ApiTokens::ABILITY_READ], $administrator))->get(route('api.backup.export-full'))->assertForbidden();
        $this->as($this->bearer([ApiTokens::ABILITY_EXPORT], $administrator))->get(route('api.backup.export-full'))->assertOk();

        $this->as($this->bearer([ApiTokens::ABILITY_READ, ApiTokens::ABILITY_EXPORT]))->postJson(route('api.backup.import'), [])
            ->assertForbidden()->assertJsonPath(EnsureTokenAbility::REQUIRED_FIELD, ApiTokens::ABILITY_WRITE);
    }

    public function test_logout_and_version_work_without_any_permission(): void
    {
        $bearer = $this->bearer([]);

        $this->as($bearer)->getJson(route('api.version'))->assertOk();
        $this->as($bearer)->postJson(route('api.logout'))->assertNoContent();
        $this->assertNull(PersonalAccessToken::findToken($bearer));
    }

    public function test_old_tokens_with_the_wildcard_keep_every_permission(): void
    {
        $bearer = $this->user->createToken('Alt')->plainTextToken;

        $this->as($bearer)->getJson(route('api.groups.index'))->assertOk();
        $this->as($bearer)->postJson(route('api.groups.store'), ['name' => 'Neu'])->assertCreated();
        $this->as($bearer)->get(route('api.backup.export'))->assertOk();
        $this->as($bearer)->getJson(route('api.tokens.index'))
            ->assertJsonPath('0.abilities', ApiTokens::ABILITIES);
    }

    public function test_the_login_token_has_every_permission(): void
    {
        $user = User::factory()->create(['password' => 'Geheim-Passwort-1']);

        $plain = $this->postJson(route('api.login'), ['email' => $user->email, 'password' => 'Geheim-Passwort-1'])
            ->assertCreated()->json('token');

        $this->assertSame(ApiTokens::ABILITIES, PersonalAccessToken::findToken($plain)->abilities);
    }

    public function test_a_token_can_reduce_and_reassign_but_not_exceed_its_own_permissions(): void
    {
        $acting = $this->bearer([ApiTokens::ABILITY_READ, ApiTokens::ABILITY_WRITE]);
        $other = $this->idOf($this->bearer([]));

        $this->as($acting)->putJson(route('api.tokens.update', $other), ['abilities' => [ApiTokens::ABILITY_READ, ApiTokens::ABILITY_EXPORT]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(ApiTokens::ABILITIES_FIELD);
        $this->assertSame([], PersonalAccessToken::find($other)->abilities);

        $this->as($acting)->putJson(route('api.tokens.update', $other), ['abilities' => [ApiTokens::ABILITY_WRITE, ApiTokens::ABILITY_READ]])
            ->assertOk()
            ->assertExactJson(['id' => $other, 'name' => 'Test', 'abilities' => [ApiTokens::ABILITY_READ, ApiTokens::ABILITY_WRITE]]);

        $this->as($acting)->putJson(route('api.tokens.update', $this->idOf($acting)), ['abilities' => [ApiTokens::ABILITY_READ]])->assertOk();
        $this->as($acting)->postJson(route('api.groups.store'), ['name' => 'Neu'])->assertForbidden();
    }

    public function test_changing_permissions_needs_write_and_valid_values(): void
    {
        $other = $this->idOf($this->bearer([]));

        $this->as($this->bearer([ApiTokens::ABILITY_READ]))->putJson(route('api.tokens.update', $other), ['abilities' => []])
            ->assertForbidden();

        $full = $this->bearer(ApiTokens::ABILITIES);
        foreach ([[], ['abilities' => 'read'], ['abilities' => ['admin']], ['abilities' => ['read', 'read']]] as $body) {
            $this->as($full)->putJson(route('api.tokens.update', $other), $body)->assertUnprocessable();
        }
        $this->as($full)->putJson(route('api.tokens.update', $other), ['abilities' => []])->assertOk()->assertJsonPath('abilities', []);
        $this->as($full)->putJson(route('api.tokens.update', $this->idOf($this->bearer([], User::factory()->create()))), ['abilities' => []])
            ->assertNotFound();
    }

    public function test_only_the_administrator_sets_permissions_of_other_users_tokens(): void
    {
        $tokenId = $this->idOf($this->bearer([]));
        $administrator = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $this->as($this->bearer(ApiTokens::ABILITIES, User::factory()->create()))
            ->putJson(route('api.users.tokens.update', [$this->user, $tokenId]), ['abilities' => [ApiTokens::ABILITY_READ]])
            ->assertForbidden();
        $this->as($this->bearer(ApiTokens::ABILITIES, $administrator))
            ->putJson(route('api.users.tokens.update', [$administrator, $tokenId]), ['abilities' => [ApiTokens::ABILITY_READ]])
            ->assertNotFound();
        $this->as($this->bearer(ApiTokens::ABILITIES, $administrator))
            ->putJson(route('api.users.tokens.update', [$this->user, $tokenId]), ['abilities' => [ApiTokens::ABILITY_READ]])
            ->assertOk();

        $this->assertSame([ApiTokens::ABILITY_READ], PersonalAccessToken::find($tokenId)->abilities);
    }

    public function test_the_profile_sets_permissions_with_checkboxes(): void
    {
        $tokenId = $this->idOf($this->bearer([]));

        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $tokenId), ['name' => 'Test', 'abilities' => [ApiTokens::ABILITY_EXPORT]])
            ->assertRedirect(route('profile.edit').'#api-access');
        $this->assertSame([ApiTokens::ABILITY_EXPORT], PersonalAccessToken::find($tokenId)->abilities);

        // Keine Checkbox angehakt: alle Berechtigungen entzogen.
        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $tokenId), ['name' => 'Test']);
        $this->assertSame([], PersonalAccessToken::find($tokenId)->abilities);

        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $tokenId), ['name' => 'Test', 'abilities' => ['root']])
            ->assertSessionHasErrorsIn('apiToken', ApiTokens::ABILITIES_FIELD.'.0');
        $foreign = $this->idOf($this->bearer([], User::factory()->create()));
        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $foreign), ['name' => 'X', 'abilities' => []])->assertNotFound();
    }

    public function test_the_profile_shows_the_permissions_of_each_token(): void
    {
        $this->bearer([ApiTokens::ABILITY_READ]);

        $this->actingAs($this->user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee(__('Ein neuer Token hat keine Berechtigung.'), false)
            ->assertSee('value="read" class="rounded border-gray-300" checked', false)
            ->assertDontSee('value="write" class="rounded border-gray-300" checked', false);

        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $this->user->tokens()->value('id')), ['name' => 'Test', 'abilities' => ['read']]);
        $this->actingAs($this->user)->get(route('profile.edit'))->assertSee(__('Berechtigungen gespeichert.'));
    }

    public function test_several_tokens_have_their_own_names_and_permissions(): void
    {
        $laptop = $this->bearer([ApiTokens::ABILITY_READ]);
        $backup = $this->bearer([ApiTokens::ABILITY_EXPORT]);
        $full = $this->bearer(ApiTokens::ABILITIES);
        $this->as($full)->putJson(route('api.tokens.update', $this->idOf($laptop)), ['name' => '  Laptop Küche  '])
            ->assertOk()->assertJsonPath('name', 'Laptop Küche')->assertJsonPath('abilities', [ApiTokens::ABILITY_READ]);
        $this->as($full)->putJson(route('api.tokens.update', $this->idOf($backup)), ['name' => 'Nächtliches Backup'])->assertOk();

        $this->as($laptop)->getJson(route('api.groups.index'))->assertOk();
        $this->as($laptop)->get(route('api.backup.export'))->assertForbidden();
        $this->as($backup)->get(route('api.backup.export'))->assertOk();
        $this->as($backup)->getJson(route('api.groups.index'))->assertForbidden();

        $listed = collect($this->as($full)->getJson(route('api.tokens.index'))->json())->pluck('abilities', 'name');
        $this->assertSame([ApiTokens::ABILITY_READ], $listed['Laptop Küche']);
        $this->assertSame([ApiTokens::ABILITY_EXPORT], $listed['Nächtliches Backup']);
    }

    public function test_renaming_validates_the_name_and_keeps_the_permissions(): void
    {
        $full = $this->bearer(ApiTokens::ABILITIES);
        $tokenId = $this->idOf($this->bearer([ApiTokens::ABILITY_READ]));

        foreach (['', str_repeat('x', ApiTokens::NAME_MAX_LENGTH + 1), ['kein', 'Text']] as $name) {
            $this->as($full)->putJson(route('api.tokens.update', $tokenId), ['name' => $name])->assertJsonValidationErrors('name');
        }
        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $tokenId), ['abilities' => ['read']])
            ->assertSessionHasErrorsIn('apiToken', ApiTokens::NAME_FIELD);
        $this->actingAs($this->user)->put(route('profile.api-tokens.update', $tokenId), ['name' => 'Umbenannt', 'abilities' => ['read']]);

        $this->assertSame('Umbenannt', PersonalAccessToken::find($tokenId)->name);
        $this->assertSame([ApiTokens::ABILITY_READ], PersonalAccessToken::find($tokenId)->abilities);
        $this->actingAs($this->user)->get(route('profile.edit'))->assertSee('value="Umbenannt"', false);
    }

    public function test_a_token_without_stored_abilities_is_not_checked(): void
    {
        $user = $this->user->withAccessToken(new TransientToken);
        $request = Request::create('/api/groups', 'POST');
        $request->setUserResolver(fn () => $user);

        $response = (new EnsureTokenAbility)->handle($request, fn () => response('weiter'));

        $this->assertSame('weiter', $response->getContent());
    }
}
