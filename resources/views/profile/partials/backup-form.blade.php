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
        $backupLabels = [
            'export' => __('Backup erstellen'),
            'fullExport' => __('Gesamt-Backup erstellen'),
            'import' => __('Backup hinzufügen'),
            'replace' => __('Backup ersetzen'),
            'download' => __('Herunterladen'),
            'remove' => __('Entfernen'),
            'empty' => __('Noch keine Backups.'),
            'status' => [
                \App\Models\BackupRun::STATUS_UPLOADING => __('wird hochgeladen'),
                \App\Models\BackupRun::STATUS_UPLOADED => __('hochgeladen'),
                \App\Models\BackupRun::STATUS_QUEUED => __('wartet'),
                \App\Models\BackupRun::STATUS_RUNNING => __('läuft'),
                \App\Models\BackupRun::STATUS_DONE => __('fertig'),
                \App\Models\BackupRun::STATUS_FAILED => __('fehlgeschlagen'),
            ],
        ];
        $backupRuns = app(\App\Services\Backup\BackupRunPresenter::class)->latest(auth()->user(), 'backup.');
        $backupMaxMegabytes = (int) config('backup.max_megabytes');
        $runPlaceholder = \App\Models\BackupRun::URL_PLACEHOLDER;
    @endphp

    <div class="mt-6 space-y-6">
        <form method="post" action="{{ route('backup.exports.store') }}" class="space-y-3">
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

            <p class="text-xs text-gray-500">
                {{ __('Das Backup entsteht im Hintergrund. Sobald es fertig ist, kannst du es unten herunterladen; nach :hours Stunden wird es wieder gelöscht.', ['hours' => (int) config('backup.download_ttl_hours')]) }}
            </p>

            <div>
                <x-primary-button>{{ __('Daten exportieren') }}</x-primary-button>

                @if (auth()->user()->isAdministrator())
                    <x-primary-button class="ml-2" name="full" value="1">
                        {{ __('Alle Einstellungen exportieren') }}
                    </x-primary-button>
                @endif
            </div>

            @if (session('status') && str_contains(session('status'), __('Backup gestartet')))
                <p class="text-sm text-gray-600">{{ session('status') }}</p>
            @endif
        </form>

        <div>
            <h3 class="text-sm font-medium text-gray-900">{{ __('Letzte Backups') }}</h3>
            <ul class="mt-2 divide-y divide-gray-200"
                data-backup-runs
                data-runs-url="{{ route('backup.runs.index') }}"
                data-delete-export-url="{{ route('backup.exports.destroy', $runPlaceholder) }}"
                data-delete-upload-url="{{ route('backup.uploads.destroy', $runPlaceholder) }}"
                data-poll-seconds="{{ (int) config('backup.status_poll_seconds') }}"
                data-csrf="{{ csrf_token() }}"
                data-labels='@json($backupLabels)'
                data-runs='@json($backupRuns)'>
                @forelse ($backupRuns as $run)
                    <li class="py-2 text-sm text-gray-900">
                        {{ $run['message'] ?? $backupLabels['status'][$run['status']] ?? $run['status'] }}
                        @if ($run['download_url'])
                            <a class="underline" href="{{ $run['download_url'] }}">{{ $backupLabels['download'] }}</a>
                        @endif
                    </li>
                @empty
                    <li class="text-sm text-gray-600">{{ $backupLabels['empty'] }}</li>
                @endforelse
            </ul>
        </div>

        <form method="post" action="{{ route('backup.import') }}" enctype="multipart/form-data" class="space-y-3"
              data-backup-upload
              data-upload-url="{{ route('backup.uploads.store') }}"
              data-chunk-url="{{ route('backup.uploads.chunk', [$runPlaceholder, \App\Models\BackupRun::INDEX_PLACEHOLDER]) }}"
              data-complete-url="{{ route('backup.uploads.complete', $runPlaceholder) }}"
              data-csrf="{{ csrf_token() }}"
              data-replace-question="{{ __('Beim Ersetzen werden deine Gruppen aus dem Backup auf dessen Stand zurückgesetzt; Änderungen seitdem gehen verloren. Fortfahren?') }}"
              data-uploading-text="{{ __('Backup wird hochgeladen …') }}"
              data-started-text="{{ __('Import gestartet.') }}">
            @csrf
            <x-return-section :name="\App\Support\PageSection::PROFILE_BACKUP" />

            <div>
                <x-input-label for="backup" :value="__('Backup importieren (ZIP-Datei)')" />
                <input id="backup" name="backup" type="file" accept=".zip"
                       class="mt-1 block w-full text-sm text-gray-600 border border-gray-300 rounded-md shadow-sm" required>
                <p class="mt-1 text-xs text-gray-500">
                    {{ __('Der Import legt die Gruppen aus dem Backup neu an, mit dir als Besitzer. Mitglieder samt Rollen werden nur für Gruppen wiederhergestellt, in denen du Admin warst, und nur für Benutzer, die es hier schon gibt.') }}
                    {{ __('Große Backups (bis :size MB) werden in Teilen hochgeladen.', ['size' => $backupMaxMegabytes]) }}
                </p>
                <progress class="mt-2 w-full" max="100" value="0" data-backup-progress hidden></progress>
                <x-input-error class="mt-2" :messages="$errors->get('backup')" />
            </div>

            <div>
                <x-input-label for="backup_import_password" :value="__('Passwort (nur bei einem verschlüsselten Backup)')" />
                <x-text-input id="backup_import_password" name="{{ \App\Support\BackupPasswordInput::IMPORT_FIELD }}" type="password"
                              autocomplete="off" maxlength="{{ $passwordMax }}" class="mt-1 block w-full" />
                <x-input-error class="mt-2" :messages="$errors->get(\App\Support\BackupPasswordInput::IMPORT_FIELD)" />
            </div>

            <fieldset class="space-y-1" data-backup-js-only hidden>
                <legend class="text-sm font-medium text-gray-700">{{ __('Art des Imports') }}</legend>
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input type="radio" name="mode" value="{{ \App\Models\BackupRun::MODE_MERGE }}" checked>
                    {{ __('Hinzufügen: Gruppen aus dem Backup zusätzlich anlegen') }}
                </label>
                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input type="radio" name="mode" value="{{ \App\Models\BackupRun::MODE_REPLACE }}">
                    {{ __('Ersetzen: eigene Gruppen auf den Stand des Backups zurücksetzen') }}
                </label>
            </fieldset>

            <x-primary-button>{{ __('Importieren') }}</x-primary-button>
            <p class="text-sm text-gray-600" data-backup-status aria-live="polite"></p>

            @if (session('status') && str_contains(session('status'), __('Backup importiert')))
                <p class="text-sm text-gray-600">{{ session('status') }}</p>
            @endif
        </form>
    </div>
</section>
