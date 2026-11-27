<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * API-Tokens über die REST-API (Konzept.md "## API" → API-Token): eigene Tokens
 * auflisten, erstellen und löschen (nicht den aktiven), der Administrator erstellt
 * Tokens für jeden Benutzer. Angemeldet wird mit echten Bearer-Tokens, damit der
 * "aktive" Token feststeht.
 */
class ApiTokenApiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    private User $user;

    private string $bearer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->user = User::factory()->create();
        $this->bearer = $this->user->createToken('Laptop')->plainTextToken;
    }

    private function api(?string $bearer = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($bearer ?? $this->bearer);
    }

    private function idOf(string $plainToken): int
    {
        return PersonalAccessToken::findToken($plainToken)->getKey();
    }

    public function test_the_list_marks_the_current_token_and_hides_secrets(): void
    {
        $this->user->createToken('Script');
        User::factory()->create()->createToken('Fremd');

        $response = $this->api()->getJson(route('api.tokens.index'))->assertOk()->assertJsonCount(2);

        $this->assertSame(['Script', 'Laptop'], array_column($response->json(), 'name'));
        $this->assertSame([false, true], array_column($response->json(), 'current'));
        $this->assertArrayNotHasKey('token', $response->json(0));
    }

    public function test_a_created_token_is_returned_once_and_works(): void
    {
        $created = $this->api()->postJson(route('api.tokens.store'), ['name' => 'Backup-Script'])
            ->assertCreated()
            ->assertJsonPath('name', 'Backup-Script')
            ->assertJsonPath('user_id', $this->user->id)
            ->json();

        $this->assertSame([], $created['abilities']);
        $this->api($created['token'])->getJson(route('api.user'))->assertForbidden();
        $this->api()->putJson(route('api.tokens.update', $created['id']), ['abilities' => ['read']])->assertOk();
        $this->api($created['token'])->getJson(route('api.user'))->assertOk()->assertJsonPath('id', $this->user->id);
        $this->assertSame($created['id'], $this->idOf($created['token']));
    }

    public function test_the_name_is_validated(): void
    {
        $this->api()->postJson(route('api.tokens.store'), [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->api()->postJson(route('api.tokens.store'), ['name' => str_repeat('x', ApiTokens::NAME_MAX_LENGTH + 1)])
            ->assertJsonValidationErrors('name');
    }

    public function test_another_own_token_can_be_deleted_but_not_the_current_one(): void
    {
        $other = $this->user->createToken('Alt')->plainTextToken;

        $this->api()->deleteJson(route('api.tokens.destroy', $this->idOf($other)))->assertNoContent();
        $this->assertNull(PersonalAccessToken::findToken($other));

        $this->api()->deleteJson(route('api.tokens.destroy', $this->idOf($this->bearer)))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(ApiTokens::FIELD);
        $this->assertNotNull(PersonalAccessToken::findToken($this->bearer));
    }

    public function test_tokens_of_other_users_cannot_be_deleted(): void
    {
        $foreign = User::factory()->create()->createToken('Fremd')->plainTextToken;

        $this->api()->deleteJson(route('api.tokens.destroy', $this->idOf($foreign)))->assertNotFound();
        $this->api()->deleteJson('/api/tokens/abc')->assertNotFound();
        $this->assertNotNull(PersonalAccessToken::findToken($foreign));
    }

    public function test_the_administrator_creates_a_token_for_another_user(): void
    {
        $administrator = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $adminBearer = $administrator->createToken('Admin')->plainTextToken;

        $created = $this->api($adminBearer)->postJson(route('api.users.tokens.store', $this->user), ['name' => 'Import'])
            ->assertCreated()
            ->assertJsonPath('user_id', $this->user->id)
            ->json();

        $this->api($adminBearer)->putJson(route('api.users.tokens.update', [$this->user, $created['id']]), ['abilities' => ['read', 'write']])
            ->assertOk()->assertJsonPath('abilities', ['read', 'write']);
        $this->api($created['token'])->getJson(route('api.user'))->assertJsonPath('id', $this->user->id);
        $this->api($adminBearer)->postJson(route('api.users.tokens.store', 9999), ['name' => 'X'])->assertNotFound();
        $this->api($adminBearer)->postJson(route('api.users.tokens.store', $this->user), [])->assertJsonValidationErrors('name');
    }

    public function test_regular_users_cannot_create_tokens_for_others(): void
    {
        $other = User::factory()->create();

        $this->api()->postJson(route('api.users.tokens.store', $other), ['name' => 'Übernahme'])->assertForbidden();
        $this->assertSame(0, $other->tokens()->count());
    }

    public function test_all_token_endpoints_require_authentication(): void
    {
        $this->getJson(route('api.tokens.index'))->assertUnauthorized();
        $this->postJson(route('api.tokens.store'), ['name' => 'x'])->assertUnauthorized();
        $this->deleteJson(route('api.tokens.destroy', 1))->assertUnauthorized();
        $this->postJson(route('api.users.tokens.store', $this->user), ['name' => 'x'])->assertUnauthorized();
    }

    public function test_the_profile_page_still_creates_and_revokes_tokens(): void
    {
        $this->actingAs($this->user)->post(route('profile.api-tokens.store'), ['token_name' => 'Web'])
            ->assertRedirect(route('profile.edit').'#api-access');
        $id = $this->user->tokens()->where('name', 'Web')->value('id');

        $this->actingAs($this->user)->delete(route('profile.api-tokens.destroy', $id))->assertRedirect(route('profile.edit').'#api-access');
        $this->assertSame(0, $this->user->tokens()->where('name', 'Web')->count());
    }
}
