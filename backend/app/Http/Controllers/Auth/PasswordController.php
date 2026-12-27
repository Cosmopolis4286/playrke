<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request) : RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        // Una credencial nueva invalida las demás sesiones abiertas (la actual sigue) y queda registrada.
        app(\App\Services\Security\SessionRevoker::class)->revoke($request->user()->id, $request->session()->getId());
        app(\App\Services\Security\SecurityEventRecorder::class)->record($request->user(), \App\Models\UserSecurityEvent::PASSWORD_CHANGED, $request);

        return back()->with('status', 'password-updated');
    }
}
