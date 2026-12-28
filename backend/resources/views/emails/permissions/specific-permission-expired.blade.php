@component('mail::message')
# Un permiso de tu cuenta ha expirado

Hola {{ \App\Support\SafeText::markdown($userName) }},

El permiso individual **{{ \App\Support\SafeText::markdown($permissionName) }}** que se te otorgó el {{ $grantedAt }} expiró el {{ $expiredAt }} y ya no está activo en tu cuenta.

Si todavía necesitas este acceso, contacta a un administrador para que lo renueve.

Saludos,<br>
{{ config('app.name') }}

<small>Recibes este aviso porque tienes activadas las notificaciones por correo. Puedes desactivarlas en [tu perfil]({{ $preferencesUrl }}).</small>
@endcomponent
