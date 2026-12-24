# Diccionario de Stop: orígenes y licencias

Los archivos `en/*.txt` y `es/*.txt` son una **selección generada** (y revisada a mano, ver `build/exclude.txt`) a partir de fuentes
abiertas. Se cargan con `php artisan stop:import-dictionary`. Cada línea es una palabra; el nombre del archivo es el `slug` de la categoría.

| Fuente | Qué aporta | Licencia |
| --- | --- | --- |
| [Princeton WordNet 3.0](https://wordnet.princeton.edu/) | Inglés: animales, frutas, colores, profesiones, objetos, ciudades y países (jerarquía de hipónimos/instancias) | Licencia de WordNet (permite uso y redistribución con el aviso de copyright) |
| [Multilingual Central Repository 3.0](https://adimen.si.ehu.es/web/MCR/) (vía Open Multilingual WordNet) | Español: los mismos conceptos | CC BY 3.0 (atribución: González-Agirre, Laparra y Rigau, 2012) |
| [dariusk/corpora](https://github.com/dariusk/corpora) | Nombres de pila y ocupaciones (inglés) | CC0 |
| [NLTK `names`](https://www.nltk.org/nltk_data/) | Nombres de pila (inglés, cruzados con la fuente anterior) | Dominio público |
| [wordfreq](https://github.com/rspeer/wordfreq) | Solo para **filtrar por frecuencia** al generar; sus datos no se redistribuyen | Apache 2.0 (código), CC BY-SA (datos) |

**WordNet 3.0:** © 2006 Princeton University. WordNet is a registered trademark of Princeton University. Se usa «as is» sin garantía.
**MCR 3.0:** Aitor Gonzalez-Agirre, Egoitz Laparra y German Rigau. *Multilingual Central Repository version 3.0: upgrading a very large lexical knowledge base.* GWC 2012.

## Qué NO hay aquí
- Sin traducciones: las automáticas eran poco fiables; las del diccionario base curado (`stop_dictionary_en.php`) siguen intactas.
- Sin nombres de pila en español: no hay una fuente fiable; solo los curados a mano.
- Ninguna palabra se marca como definitiva: el diccionario sigue creciendo y corrigiéndose por consenso de jugadores y votación.

## Regenerar
Ver el encabezado de `build/build_stop_dictionary.py`. Para quitar una palabra mala, añádela a `build/exclude.txt` y regenera; no edites los `.txt` a mano.
