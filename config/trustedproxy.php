<?php

use App\Support\TrustedProxySetting;

return [

    /*
    |--------------------------------------------------------------------------
    | Vertrauenswürdige Reverse Proxys
    |--------------------------------------------------------------------------
    |
    | IP-Adressen oder Netze (CIDR) der Reverse Proxys, deren Angaben
    | X-Forwarded-For und X-Forwarded-Proto ausgewertet werden (TRUSTED_PROXIES,
    | durch Kommas getrennt). Leer: keinem Proxy vertrauen. Die Middleware
    | Illuminate\Http\Middleware\TrustProxies liest diesen Schlüssel; welche
    | Angaben gelten, legt bootstrap/app.php fest (siehe TrustedProxySetting).
    |
    */

    'proxies' => TrustedProxySetting::proxies(env(TrustedProxySetting::ENVIRONMENT_VARIABLE)),

];
