<?php

namespace App\Http\Middleware;

use App\Support\MoneyInput;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wandelt Beträge aus Formularen ("1.234,56 €") vor der Validierung in Zahlen
 * ("1234.56") um – für die in config/money.php genannten Felder, in Formulardaten und
 * Query-Parametern (z. B. Filter der Rechnungsliste). Nicht lesbare Eingaben bleiben
 * unverändert und scheitern an der Validierung.
 */
class NormalizeMoneyInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $patterns = (array) config('money.input_fields', []);

        if ($patterns !== []) {
            $this->normalize($request->query, $patterns);
            $this->normalize($request->request, $patterns);
        }

        return $next($request);
    }

    /**
     * @param  list<string>  $patterns
     */
    private function normalize(InputBag $bag, array $patterns): void
    {
        $input = $bag->all();
        $changed = false;

        foreach (Arr::dot($input) as $key => $value) {
            if (! is_string($value) || ! Str::is($patterns, (string) $key)) {
                continue;
            }

            $parsed = MoneyInput::parse($value);
            if ($parsed !== $value) {
                Arr::set($input, (string) $key, $parsed);
                $changed = true;
            }
        }

        if ($changed) {
            $bag->replace($input);
        }
    }
}
