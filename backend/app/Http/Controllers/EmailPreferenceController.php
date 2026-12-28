<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Preferencia de avisos por correo del propio usuario (is_email_notifications_enabled). */
final class EmailPreferenceController extends Controller
{
    /** GET /email-notifications */
    public function show(Request $request) : JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'enabled' => (bool) $user->is_email_notifications_enabled,
            'verified' => $user->hasVerifiedEmail(),
        ]);
    }

    /** PUT /email-notifications — solo afecta a los avisos opcionales; verificación y recuperación siempre se envían. */
    public function update(Request $request) : JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        $request->user()->forceFill(['is_email_notifications_enabled' => $data['enabled']])->save();

        return $this->show($request);
    }
}
