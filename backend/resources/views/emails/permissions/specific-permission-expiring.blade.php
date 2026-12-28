@component('mail::message')
# Un permiso de tu cuenta está por expirar

Hola {{ \App\Support\SafeText::markdown($userName) }},

El permiso individual **{{ \App\Support\SafeText::markdown($permissionName) }}** de tu cuenta expira el {{ $expiresAt }}.

Si todavía necesitas este acceso, pide a un administrador que lo renueve antes de esa fecha.

Saludos,<br>
{{ config('app.name') }}

<small>Recibes este aviso porque tienes activadas las notificaciones por correo. Puedes desactivarlas en [tu perfil]({{ $preferencesUrl }}).</small>
@endcomponent
