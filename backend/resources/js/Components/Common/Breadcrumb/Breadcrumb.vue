<script setup lang="ts">
/**
 * Migas de pan. Semántica de navegación (`nav` + `aria-current`), enlaces SPA con Inertia (sin recargar la página) y,
 * en pantallas pequeñas, las migas intermedias se colapsan en «…» para que una ruta larga no desborde el encabezado.
 * Arma la lista con `crumbs()` de `./breadcrumbs`.
 */
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import type { BreadcrumbItem } from './breadcrumbs'

const props = withDefaults(defineProps<{ items: BreadcrumbItem[]; label?: string }>(), { label: 'Migas de pan' })

/** Con más de 3 migas, las de en medio se ocultan en móvil (siguen en el DOM para lectores de pantalla). */
const collapsible = computed(() => props.items.length > 3)
const isCollapsed = (index: number): boolean => collapsible.value && index > 0 && index < props.items.length - 2
</script>

<template>
  <nav :aria-label="label">
    <ol class="breadcrumb float-sm-right">
      <li
        v-for="(item, index) in items"
        :key="index"
        :class="['breadcrumb-item', { active: index === items.length - 1, 'bc-collapsible': isCollapsed(index), 'bc-ellipsis': collapsible && index === 1 }]"
        :aria-current="index === items.length - 1 ? 'page' : undefined"
      >
        <Link v-if="item.route && index < items.length - 1" :href="item.route" :title="item.label">
          <i
            v-if="item.icon"
            :class="item.icon"
            class="mr-1"
            aria-hidden="true"
          />
          <span class="bc-label">{{ item.label }}</span>
        </Link>
        <span v-else class="bc-label" :title="item.label">
          <i
            v-if="item.icon"
            :class="item.icon"
            class="mr-1"
            aria-hidden="true"
          />{{ item.label }}
        </span>
      </li>
    </ol>
  </nav>
</template>

<style scoped>
/* Contiene el float del listado: sin esto se superpone con lo que va debajo. */
nav { display: flow-root; }

.breadcrumb {
  background-color: transparent;
  padding: 0.75rem 0;
  margin-bottom: 0;
  font-size: 0.875rem;
  flex-wrap: nowrap;
}

.breadcrumb-item { min-width: 0; }
.breadcrumb-item + .breadcrumb-item::before {
  content: ">";
  color: var(--ds-text-2);
  padding: 0 0.5rem;
}

/* Una miga larga se trunca con «…» en vez de romper la línea. */
.bc-label {
  display: inline-block;
  max-width: 22ch;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}
.breadcrumb-item.active .bc-label { max-width: 32ch; }

.breadcrumb-item a { color: #007bff; text-decoration: none; transition: color 0.2s; }
.breadcrumb-item a:hover { color: #0056b3; text-decoration: underline; }
.breadcrumb-item a:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; border-radius: 2px; }

.breadcrumb-item.active { color: var(--ds-text-2); font-weight: 500; }
.breadcrumb-item.active span { color: inherit; }

@media (max-width: 768px) {
  .breadcrumb { font-size: 0.8rem; }
  .breadcrumb-item + .breadcrumb-item::before { padding: 0 0.25rem; }
  .bc-label { max-width: 14ch; }

  /* Las intermedias se ocultan y la segunda miga pasa a mostrar «…». */
  .bc-collapsible { display: none; }
  .bc-collapsible.bc-ellipsis { display: list-item; }
  .bc-collapsible.bc-ellipsis > * { display: none; }
  .bc-collapsible.bc-ellipsis::after { content: "…"; color: var(--ds-text-2); }
}
</style>
