<?php

namespace App\Http\Middleware;

use App\Support\PageSection;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bleibt nach dem Absenden eines Formulars beim Rahmen, aus dem es kam: Schickt das
 * Formular einen Abschnitt mit (Feld PageSection::FIELD, Blade-Komponente
 * <x-return-section>), bekommt die Weiterleitung diesen Anker – nach dem Speichern wie
 * nach einem Eingabefehler, der ebenfalls als Weiterleitung hier ankommt. Eine
 * Weiterleitung, die schon einen Anker hat, bleibt unverändert. Das Feld selbst
 * erreicht den Controller nicht.
 */
class KeepPageSection
{
    public function handle(Request $request, Closure $next): Response
    {
        $section = $request->input(PageSection::FIELD);
        $request->request->remove(PageSection::FIELD);
        $request->query->remove(PageSection::FIELD);

        $response = $next($request);

        if ($response instanceof RedirectResponse && PageSection::isValid($section) && ! str_contains($response->getTargetUrl(), '#')) {
            $response->setTargetUrl($response->getTargetUrl().'#'.$section);
        }

        return $response;
    }
}
