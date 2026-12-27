<?php

use App\Exceptions\AccountBookingException;
use App\Exceptions\GroupMismatchException;
use App\Exceptions\SettlementNotAllowedException;
use App\Http\Controllers\BackupRunController;
use App\Http\Middleware\ForcePasswordChange;
use App\Http\Middleware\KeepPageSection;
use App\Http\Middleware\NormalizeMoneyInput;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TransactionPerRequest;
use App\Support\BackupPasswordInput;
use App\Support\TrustedProxySetting;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Hinter einem Reverse Proxy nur X-Forwarded-For und -Proto glauben, und nur
        // von den Adressen aus TRUSTED_PROXIES (config/trustedproxy.php).
        $middleware->trustProxies(headers: TrustedProxySetting::TRUSTED_HEADERS);
        $middleware->web(append: [
            KeepPageSection::class,
            NormalizeMoneyInput::class,
            SetLocale::class,
            ForcePasswordChange::class,
            TransactionPerRequest::class,
        ]);
        $middleware->api(append: [
            TransactionPerRequest::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Die Backup-Läufe der Weboberfläche spricht resources/js/backup-runs.js per fetch an:
        // Fehler (Validierung, Anmeldung) dort als JSON statt als Weiterleitung.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || ($request->expectsJson() && $request->routeIs(...BackupRunController::JSON_ROUTES)),
        );
        // Backup-Passwörter nie als alte Formulareingabe in die Session schreiben.
        $exceptions->dontFlash(BackupPasswordInput::SECRET_FIELDS);
        // Stammdaten aus einer fremden Benutzergruppe: in Web und API ein
        // Validierungsfehler am betroffenen Feld (im Seeder bleibt es ein Abbruch).
        $exceptions->map(
            GroupMismatchException::class,
            fn (GroupMismatchException $e) => ValidationException::withMessages([$e->field => $e->getMessage()]),
        );
        // "Wird über die Betriebskostenabrechnung verrechnet" an einer anderen Zuordnung
        // als einem Mietvertrag: ebenso ein Validierungsfehler am Feld.
        $exceptions->map(
            SettlementNotAllowedException::class,
            fn (SettlementNotAllowedException $e) => ValidationException::withMessages([$e->field => $e->getMessage()]),
        );
        // Eine Buchung vor dem Startdatum eines Kontos oder eine kollidierende
        // Saldenbuchung: ebenso ein Validierungsfehler am Feld.
        $exceptions->map(
            AccountBookingException::class,
            fn (AccountBookingException $e) => ValidationException::withMessages([$e->field => $e->getMessage()]),
        );
    })->create();
