<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;

/**
 * Erzeugt alle Links und Weiterleitungen der App relativ zur Wurzel ("/login" statt
 * "http://hostname:9090/login"), damit die App unter jeder Adresse funktioniert, mit der
 * man sie aufruft – ohne APP_URL. Betroffen sind route(), url(), asset() und @vite,
 * redirect(), back() und intended() sowie die Seitenlinks beim Blättern.
 *
 * Unverändert bleiben bereits absolute Adressen, die man selbst übergibt (externe Links
 * wie url('https://github.com/…')), und ASSET_URL, falls gesetzt. Rücksprungziele aus der
 * Anfrage (Referer, gespeicherte vorige Seite) werden ebenfalls relativ: back() bleibt
 * damit immer in der App.
 *
 * Signierte Links werden über den relativen Pfad signiert und geprüft: Host und Port
 * der Anfrage sind hinter nginx und einem Reverse Proxy nicht verlässlich.
 *
 * Links in E-Mails brauchen eine absolute Adresse; die bildet App\Support\MailUrl.
 */
class RelativeUrlGenerator extends UrlGenerator
{
    /**
     * Übernimmt den vom Framework eingerichteten Generator samt Resolvern.
     */
    public static function from(UrlGenerator $url): self
    {
        $relative = new self($url->routes, $url->request, $url->assetRoot);

        $relative->sessionResolver = $url->sessionResolver;
        $relative->keyResolver = $url->keyResolver;
        $relative->missingNamedRouteResolver = $url->missingNamedRouteResolver;
        $relative->rootNamespace = $url->rootNamespace;

        return $relative;
    }

    public function full()
    {
        return RelativeUrl::of($this->request->fullUrl());
    }

    public function previous($fallback = false)
    {
        $url = $this->request->headers->get('referer') ?: $this->getPreviousUrlFromSession();

        if (is_string($url) && $url !== '') {
            return RelativeUrl::of($url);
        }

        return $this->to($fallback ?: RelativeUrl::ROOT);
    }

    public function to($path, $extra = [], $secure = null)
    {
        if ($this->isValidUrl($path)) {
            return $path;
        }

        return RelativeUrl::of(parent::to($path, $extra, $secure));
    }

    public function asset($path, $secure = null)
    {
        if ($this->isValidUrl($path) || $this->assetRoot) {
            return parent::asset($path, $secure);
        }

        return RelativeUrl::of(parent::asset($path, $secure));
    }

    public function toRoute($route, $parameters, $absolute)
    {
        return RelativeUrl::of(parent::toRoute($route, $parameters, true));
    }

    public function hasCorrectSignature(Request $request, $absolute = true, $ignoreQuery = [])
    {
        return parent::hasCorrectSignature($request, false, $ignoreQuery);
    }
}
