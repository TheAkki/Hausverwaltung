<section id="{{ \App\Http\Controllers\ApiTokenController::FRAGMENT }}">
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('API-Zugang') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('Mit einem persönlichen Token kann ein Script deine Daten über die REST-API lesen und schreiben, ohne dein Passwort zu kennen. Widerrufe Tokens, die du nicht mehr brauchst.') }}
            <a href="{{ route('api-docs') }}" class="underline hover:text-gray-900">{{ __('API-Dokumentation') }}</a>
        </p>
    </header>

    @if (session('status') === \App\Http\Controllers\ApiTokenController::STATUS_CREATED)
        <div class="mt-4 p-4 bg-yellow-50 border border-yellow-300 rounded-md text-sm">
            <p class="font-medium text-gray-900">{{ __('Neuer Token – jetzt kopieren, er wird nur einmal angezeigt:') }}</p>
            <code class="mt-2 block break-all select-all text-gray-800" id="api-token-plain">{{ session(\App\Http\Controllers\ApiTokenController::SESSION_PLAIN_TOKEN) }}</code>
        </div>
    @elseif (session('status') === \App\Http\Controllers\ApiTokenController::STATUS_REVOKED)
        <p class="mt-4 text-sm text-gray-600">{{ __('Token widerrufen.') }}</p>
    @elseif (session('status') === \App\Http\Controllers\ApiTokenController::STATUS_UPDATED)
        <p class="mt-4 text-sm text-gray-600" data-api-token-updated>{{ __('Berechtigungen gespeichert.') }}</p>
    @endif
    <x-input-error class="mt-2" :messages="$errors->apiToken->get(\App\Services\ApiTokens::ABILITIES_FIELD)" />
    <x-input-error class="mt-2" :messages="$errors->apiToken->get(\App\Services\ApiTokens::NAME_FIELD)" />

    <p class="mt-4 text-sm text-gray-600">
        {{ __('Ein neuer Token hat keine Berechtigung. Vergib danach je Token: Lesen (Daten abrufen), Schreiben (ändern, löschen, importieren) und Export (Backup herunterladen). Ein Import-Script braucht Lesen und Schreiben.') }}
        {{ __('Lege für jedes Script oder Gerät einen eigenen Token an; der Name beschreibt ihn und lässt sich später ändern.') }}
    </p>

    <form method="post" action="{{ route('profile.api-tokens.store') }}" class="mt-6 flex items-end gap-4">
        @csrf
        <x-return-section :name="\App\Support\PageSection::PROFILE_API_ACCESS" />
        <div class="flex-1">
            <x-input-label for="token_name" :value="__('Name des Tokens')" />
            <x-text-input id="token_name" name="token_name" type="text" class="mt-1 block w-full" :placeholder="__('z. B. Import-Script Laptop')" required />
            <x-input-error class="mt-2" :messages="$errors->apiToken->get('token_name')" />
        </div>
        <x-primary-button>{{ __('Token erzeugen') }}</x-primary-button>
    </form>

    @if ($user->tokens->isNotEmpty())
        <table class="mt-6 w-full text-sm">
            <thead>
                <tr class="text-left text-gray-500">
                    <th class="py-1">{{ __('Name') }}</th>
                    <th class="py-1">{{ __('Erstellt') }}</th>
                    <th class="py-1">{{ __('Zuletzt benutzt') }}</th>
                    <th class="py-1">{{ __('Berechtigungen') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @foreach ($user->tokens->sortByDesc('created_at') as $token)
                    <tr>
                        <td class="py-2">
                            <label for="token-name-{{ $token->id }}" class="sr-only">{{ __('Name des Tokens') }}</label>
                            <input id="token-name-{{ $token->id }}" form="token-form-{{ $token->id }}" type="text" name="{{ \App\Services\ApiTokens::NAME_FIELD }}"
                                   value="{{ $token->name }}" maxlength="{{ \App\Services\ApiTokens::NAME_MAX_LENGTH }}" required
                                   class="w-full rounded-md border-gray-300 text-sm shadow-sm">
                        </td>
                        <td class="py-2">{{ $token->created_at?->format('d.m.Y H:i') }}</td>
                        <td class="py-2">{{ $token->last_used_at?->format('d.m.Y H:i') ?? __('nie') }}</td>
                        <td class="py-2">
                            <form method="post" action="{{ route('profile.api-tokens.update', $token->id) }}" id="token-form-{{ $token->id }}" class="flex flex-wrap items-center gap-3" data-api-token-abilities="{{ $token->id }}">
                                @csrf
                                <x-return-section :name="\App\Support\PageSection::PROFILE_API_ACCESS" />
                                @method('put')
                                @foreach (\App\Services\ApiTokens::ABILITIES as $ability)
                                    <label class="inline-flex items-center gap-1">
                                        <input type="checkbox" name="{{ \App\Services\ApiTokens::ABILITIES_FIELD }}[]" value="{{ $ability }}" class="rounded border-gray-300" @checked($token->can($ability))>
                                        {{ \App\Services\ApiTokens::label($ability) }}
                                    </label>
                                @endforeach
                                <button type="submit" class="text-gray-600 hover:underline">{{ __('Speichern') }}</button>
                            </form>
                        </td>
                        <td class="py-2 text-right">
                            <form method="post" action="{{ route('profile.api-tokens.destroy', $token->id) }}">
                                @csrf
                                <x-return-section :name="\App\Support\PageSection::PROFILE_API_ACCESS" />
                                @method('delete')
                                <button type="submit" class="text-red-600 hover:underline">{{ __('Widerrufen') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</section>
