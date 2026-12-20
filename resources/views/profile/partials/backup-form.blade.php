<section id="{{ \App\Support\PageSection::PROFILE_BACKUP }}">
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Backup') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('Exportiere deine Daten (Profileinstellungen, alle Gruppen, in denen du Mitglied bist, samt Verwaltungsstruktur und alle angehängten Dateien) als ZIP-Datei oder stelle sie aus einer solchen Datei wieder her.') }}
        </p>
    </header>

    @php
        $backupEncryption = app(\App\Services\BackupEncryption::class);
        $passwordMin = $backupEncryption->minimumPasswordLength();
        $passwordMax = $backupEncryption->maximumPasswordLength();
    @endphp

    <div class="mt-6 space-y-6">
        <form method="post" action="{{ route('backup.export.submit') }}" class="space-y-3">
            @csrf
            <x-return-section :name="\App\Support\PageSection::PROFILE_BACKUP" />

            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <x-input-label for="backup_password" :value="__('Passwort für die Verschlüsselung (optional)')" />
                    <x-text-input id="backup_password" name="{{ \App\Support\BackupPasswordInput::EXPORT_FIELD }}" type="password"
                                  autocomplete="new-password" minlength="{{ $passwordMin }}" maxlength="{{ $passwordMax }}"
                                  class="mt-1 block w-full" />
                </div>
                <div>
                    <x-input-label for="backup_password_confirmation" :value="__('Passwort wiederholen')" />
                    <x-text-input id="backup_password_confirmation" name="{{ \App\Support\BackupPasswordInput::EXPORT_CONFIRMATION_FIELD }}" type="password"
                                  autocomplete="new-password" maxlength="{{ $passwordMax }}"
                                  class="mt-1 block w-full" />
                </div>
            </div>
            <p class="text-xs text-gray-500">
                {{ __('Mit Passwort wird das ZIP mit AES-256 verschlüsselt (mindestens :min Zeichen, z. B. ein langer Satz). Ohne das Passwort lässt es sich nicht wiederherstellen – bewahre es sicher auf. Ohne Passwort bleibt das ZIP unverschlüsselt.', ['min' => $passwordMin]) }}
            </p>
            <x-input-error class="mt-2" :messages="$errors->get(\App\Support\BackupPasswordInput::EXPORT_FIELD)" />

            <div>
                <x-primary-button>{{ __('Daten exportieren') }}</x-primary-button>

                @if (auth()->user()->isAdministrator())
                    <x-primary-button class="ml-2" formaction="{{ route('backup.export-full.submit') }}">
                        {{ __('Alle Einstellungen exportieren') }}
                    </x-primary-button>
                @endif
            </div>
        </form>

        <form method="post" action="{{ route('backup.import') }}" enctype="multipart/form-data" class="space-y-3">
            @csrf
            <x-return-section :name="\App\Support\PageSection::PROFILE_BACKUP" />

            <div>
                <x-input-label for="backup" :value="__('Backup importieren (ZIP-Datei)')" />
                <input id="backup" name="backup" type="file" accept=".zip"
                       class="mt-1 block w-full text-sm text-gray-600 border border-gray-300 rounded-md shadow-sm" required>
                <p class="mt-1 text-xs text-gray-500">
                    {{ __('Der Import legt die Gruppen aus dem Backup neu an, mit dir als Besitzer. Mitglieder samt Rollen werden nur für Gruppen wiederhergestellt, in denen du Admin warst, und nur für Benutzer, die es hier schon gibt.') }}
                </p>
                <x-input-error class="mt-2" :messages="$errors->get('backup')" />
            </div>

            <div>
                <x-input-label for="backup_import_password" :value="__('Passwort (nur bei einem verschlüsselten Backup)')" />
                <x-text-input id="backup_import_password" name="{{ \App\Support\BackupPasswordInput::IMPORT_FIELD }}" type="password"
                              autocomplete="off" maxlength="{{ $passwordMax }}" class="mt-1 block w-full" />
                <x-input-error class="mt-2" :messages="$errors->get(\App\Support\BackupPasswordInput::IMPORT_FIELD)" />
            </div>

            <x-primary-button>{{ __('Importieren') }}</x-primary-button>

            @if (session('status') && str_contains(session('status'), __('Backup importiert')))
                <p class="text-sm text-gray-600">{{ session('status') }}</p>
            @endif
        </form>
    </div>
</section>
