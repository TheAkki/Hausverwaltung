<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * Updates the authenticated user's password, including clearing the
 * must_change_password flag after a forced change of a start password.
 */
class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        // Auch beim erzwungenen Wechsel (Startpasswort) ist das bisherige Passwort
        // anzugeben – eine fremde, offene Sitzung kann das Konto so nicht übernehmen.
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        if ($request->user()->must_change_password) {
            $request->user()->must_change_password = false;
            $request->user()->save();
        }

        return back()->with('status', 'password-updated');
    }
}
