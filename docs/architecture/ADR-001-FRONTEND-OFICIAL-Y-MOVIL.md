# ADR-001: frontend oficial y estrategia móvil

- **Estado:** Aceptada para orientar la evolución; la migración no implica borrar Nuxt.
- **Fecha:** 2026-12-30
- **Decisión:** mantener Laravel + Inertia.js 2 + Vue 3 + TypeScript como frontend oficial. Preparar primero una experiencia móvil web/PWA y evaluar Capacitor después de validar la PWA.

## Contexto

El repositorio contiene dos interfaces Vue:

- `backend/resources/js`: UI Inertia integrada con Laravel, compilada por el workspace y cubierta por el CI principal.
- `frontend/`: Nuxt 4 separado, fuera del workspace pnpm y del CI principal.

Mantener ambas como frontends productivos equivalentes aumenta el coste de cambios, duplica superficies de autenticación y navegación y exige probar/desplegar dos aplicaciones. El código/documentación actual identifica Inertia como UI principal y Nuxt como frontend aislado.

## Decisión y límites

1. **Inertia es la fuente de verdad de la experiencia de usuario.** Nuevas pantallas de jugador, Bingo, Trivia, lobby, wallet y perfil se implementan primero en `backend/resources/js`.
2. **Nuxt queda en modo legado/consulta durante la transición.** No se elimina ni se integra automáticamente al workspace. Antes de retirar código se inventariarán sus páginas y componentes para rescatar únicamente funcionalidades no equivalentes que sigan siendo necesarias.
3. **No se introduce una segunda API solo para móvil.** Se conserva el contrato Laravel existente y la autenticación web por sesión/cookie. No se añadirá almacenamiento persistente de tokens como atajo.
4. **PWA es el primer objetivo móvil.** Manifest, iconos, instalación, estrategia de actualización y caché de recursos estáticos se añadirán de forma incremental. Las operaciones de juego, pagos, wallet, premios y resultados siempre requerirán confirmación del servidor.
5. **Capacitor queda para una fase posterior.** Se evaluará cuando los flujos móviles estén estabilizados y existan requisitos nativos concretos (push, deep links o capacidades del dispositivo). Se reutilizará la UI Vue oficial, no se creará una tercera interfaz.
6. **Accesibilidad, responsive y rendimiento se validan por flujo**, no por la mera presencia de clases responsive.

## Consecuencias

### Positivas

- Una sola UI principal que mantener y probar.
- Menos divergencia entre web y móvil.
- Menor complejidad de autenticación, permisos y navegación.
- Reutilización de componentes Vue al incorporar Capacitor.

### Costes y riesgos

- Hay que auditar y cerrar brechas funcionales entre Nuxt e Inertia antes de retirar Nuxt.
- Inertia no se convierte automáticamente en PWA: requiere manifest, service worker y política de caché deliberada.
- La sesión/cookie debe validarse en los navegadores móviles y dominios de producción.
- Una PWA no garantiza capacidades nativas equivalentes a una app instalada.

## Plan de ejecución

### Fase 1 — Consolidación

- Inventariar páginas, layouts, rutas, componentes y funcionalidades de ambos frontends.
- Comparar autenticación, autorización, tiempo real, navegación y dependencias.
- Identificar funcionalidades que solo existan en Nuxt y decidir si se migran o descartan.
- Establecer una matriz de cobertura Inertia/Nuxt y una línea base de build, typecheck y tests.
- Mantener Nuxt sin nuevas funcionalidades equivalentes durante la evaluación.

### Fase 2 — UX móvil

- Auditar y corregir primero los flujos críticos: login, lobby, Bingo, Trivia, wallet y perfil.
- Validar viewport pequeño, orientación, teclado virtual, accesibilidad táctil, estados de carga/error y reconexión.
- Añadir pruebas E2E móviles para los flujos principales.

### Fase 3 — PWA

- Añadir manifest, iconos y metadatos de instalación.
- Definir caché únicamente para shell/recursos seguros; excluir datos privados, endpoints financieros y estado de partida.
- Gestionar versiones y actualizaciones sin dejar al usuario con bundles incompatibles.
- Probar instalación y recuperación de conectividad.

### Fase 4 — Capacitor (condicionada)

- Crear wrapper Android/iOS sobre la UI oficial.
- Añadir push y deep links solo con requisitos y permisos definidos.
- Probar ciclo de sesión, enlaces externos, teclado, safe areas y distribución en dispositivos reales.

## Criterios de salida de fase 1

- Mapa de rutas y funcionalidades de ambos frontends revisado.
- Diferencias funcionales clasificadas: migrar, reemplazar o retirar.
- Contrato de autenticación confirmado en código y pruebas.
- CI y scripts de validación de Inertia documentados.
- No se ha eliminado Nuxt ni se ha cambiado autenticación/despliegue sin evidencia de equivalencia y pruebas.

## Reversibilidad

La decisión es reversible antes de retirar Nuxt: si se demuestra que Nuxt satisface un requisito crítico que Inertia no puede cubrir con coste razonable, se reabre esta ADR con evidencia, coste de operación y plan de CI/despliegue.
