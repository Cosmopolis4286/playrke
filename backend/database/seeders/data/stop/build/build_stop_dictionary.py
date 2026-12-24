#!/usr/bin/env python3
"""
Genera las listas del diccionario de Stop (database/seeders/data/stop/{en,es}/{categoria}.txt) a partir de fuentes
abiertas. NO se ejecuta en producción: se corre a mano y el resultado se revisa y se versiona.

Fuentes (ver NOTICE.md):
  - Princeton WordNet 3.0 (licencia WordNet) y Multilingual Central Repository 3.0, español (CC BY 3.0), vía nltk_data.
  - dariusk/corpora (CC0): nombres de pila y ocupaciones en inglés.
  - NLTK `names` (dominio público): nombres de pila en inglés.
  - wordfreq (Apache 2.0; datos CC BY-SA, solo se usan para filtrar por frecuencia, no se redistribuyen).

Uso:
  python3 -m venv /tmp/v && /tmp/v/bin/pip install nltk wordfreq
  /tmp/v/bin/python build_stop_dictionary.py --nltk-data /ruta/nltk_data --corpora /ruta/corpora --out ../
"""
import argparse
import json
import os
import re
import sys
import unicodedata

from nltk.corpus import wordnet as wn
from wordfreq import zipf_frequency

# Por categoría: raíces de WordNet (hipónimos) o instancias, y umbral de frecuencia (zipf) por idioma.
# Un umbral alto deja solo palabras que un jugador reconoce; el diccionario se amplía votando (consenso, votación).
CATEGORIES = {
    'animal': {'roots': ['mammal.n.01', 'bird.n.01', 'fish.n.01', 'reptile.n.01', 'amphibian.n.01', 'insect.n.01', 'arachnid.n.01', 'crustacean.n.01', 'mollusk.n.01', 'worm.n.01'], 'instances': [], 'min_zipf': {'en': 3.8, 'es': 3.5}, 'proper': False},
    'fruit': {'roots': ['edible_fruit.n.01', 'berry.n.01'], 'instances': [], 'min_zipf': {'en': 2.8, 'es': 2.8}, 'proper': False},
    'color': {'roots': ['chromatic_color.n.01', 'achromatic_color.n.01'], 'instances': [], 'min_zipf': {'en': 3.0, 'es': 3.0}, 'proper': False},
    'profession': {'roots': ['professional.n.01', 'skilled_worker.n.01', 'serviceman.n.01', 'tradesman.n.01', 'performer.n.01', 'athlete.n.01', 'scientist.n.01', 'teacher.n.01'], 'instances': [], 'min_zipf': {'en': 3.6, 'es': 3.5}, 'proper': False},
    'object': {'roots': ['furniture.n.01', 'tool.n.01', 'container.n.01', 'clothing.n.01', 'musical_instrument.n.01', 'kitchen_utensil.n.01', 'tableware.n.01', 'toy.n.01', 'home_appliance.n.01', 'vehicle.n.01'], 'instances': [], 'min_zipf': {'en': 4.0, 'es': 3.8}, 'proper': False},
    'city': {'roots': [], 'instances': ['city.n.01', 'national_capital.n.01', 'port.n.01', 'state_capital.n.01', 'provincial_capital.n.01'], 'min_zipf': {'en': 3.1, 'es': 3.1}, 'proper': True},
    'country': {'roots': [], 'instances': ['country.n.02'], 'min_zipf': {'en': 3.1, 'es': 3.1}, 'proper': True},
}
LANG = {'en': 'eng', 'es': 'spa'}
TOKEN = re.compile(r"^[a-zñáéíóúü]+$")
BAD_WORDS = {'honduran capital', 'windy city', 'mother country', 'balkans', 'catay', 'annam', 'siam', 'zaire', 'rpc', 'holland', 'man', 'atlas', 'worm', 'nerd', 'marco', 'centro', 'bajo', 'ama', 'candela', 'jorge'}
MAX_TOKENS = {'animal': 1, 'fruit': 1, 'color': 1, 'profession': 1, 'object': 1, 'city': 2, 'country': 2}
# Prefijos que WordNet usa para definir capitales y nombres oficiales, no como nombre que alguien escribiría.
BAD_SUFFIXES = (' capital', ' country', ' nation', ' state', ' station', ' city')
BAD_PREFIXES = ('capital of ', 'capital de ', 'republic of ', 'república de ', 'state of ', 'kingdom of ', 'reino de ', 'principado de ', 'islamic ', 'democratic ')
# Palabras de WordNet que cuelgan de la raíz «animal» pero no son un animal que alguien escribiría.
NOT_AN_ANIMAL = {'homo', 'man', 'person', 'human', 'mother', 'sire', 'female', 'male', 'beast', 'brute', 'creature', 'fauna', 'critter', 'dam', 'young', 'whiff', 'bubble', 'button', 'cob', 'fluke', 'sucker', 'mollie', 'kitty', 'bell'}


def norm(w):
    w = w.replace('_', ' ').strip().lower()
    return re.sub(r'\s+', ' ', w)


def ok_word(w, category, lang, cfg):
    tokens = w.split(' ')
    if w in BAD_WORDS or w.startswith(BAD_PREFIXES) or (cfg['proper'] and w.endswith(BAD_SUFFIXES)) or (category == 'animal' and w in NOT_AN_ANIMAL):
        return False
    if len(tokens) > MAX_TOKENS[category] or any(not TOKEN.match(t) for t in tokens) or len(w) < 3 or len(w) > 30:
        return False
    # Todas las palabras deben ser comunes en el idioma (descarta términos técnicos o científicos).
    return all(zipf_frequency(t, lang) >= cfg['min_zipf'][lang] for t in tokens)


def synsets_under(cfg):
    seen = set()
    for r in cfg['roots']:
        root = wn.synset(r)
        seen.add(root)
        seen.update(root.closure(lambda s: s.hyponyms()))
    for r in cfg['instances']:
        root = wn.synset(r)
        seen.update(root.closure(lambda s: s.hyponyms()))
        seen.update(root.instance_hyponyms())
        for h in root.closure(lambda s: s.hyponyms()):
            seen.update(h.instance_hyponyms())
    return seen


ES_LEMMAS = {}
EXCLUDED = set()


def load_exclusions(path):
    """exclude.txt: `idioma/categoria: palabra, palabra` (revisión humana de lo que la fuente automática dejó pasar)."""
    if not os.path.exists(path):
        return
    for line in open(path, encoding='utf-8').read().splitlines():
        if line.strip() and not line.startswith('#'):
            key, _, words = line.partition(':')
            lang, _, cat = key.strip().partition('/')
            EXCLUDED.update((lang, cat, norm(w)) for w in words.split(',') if w.strip())


def load_spanish(nltk_data):
    """MCR 3.0 (spa): '00001740-n<TAB>lemma<TAB>entidad' → {'00001740-n': ['entidad', ...]}. Mismos offsets que WordNet 3.0."""
    path = os.path.join(nltk_data, 'corpora', 'omw-1.4', 'mcr', 'wn-data-spa.tab')
    with open(path, encoding='utf-8') as fh:
        for line in fh:
            if line.startswith('#') or '\t' not in line:
                continue
            key, kind, word = (line.rstrip('\n').split('\t') + ['', '', ''])[:3]
            if kind == 'lemma' and word:
                ES_LEMMAS.setdefault(key, []).append(norm(word))


def lemmas(synset, lang):
    if lang == 'es':
        return ES_LEMMAS.get(f'{synset.offset():08d}-{synset.pos()}', [])
    return [norm(l.name()) for l in synset.lemmas()]


def write(out, lang, category, entries):
    entries = {w: t for w, t in entries.items() if (lang, category, w) not in EXCLUDED}
    os.makedirs(os.path.join(out, lang), exist_ok=True)
    path = os.path.join(out, lang, f'{category}.txt')
    with open(path, 'w', encoding='utf-8') as fh:
        for word in sorted(entries):
            tr = entries[word]
            fh.write(f'{word}={tr}\n' if tr else f'{word}\n')
    print(f'{lang}/{category}: {len(entries)}')


def build_wordnet(out):
    for category, cfg in CATEGORIES.items():
        synsets = synsets_under(cfg)
        for lang in ('en', 'es'):
            entries = {}
            for s in synsets:
                for w in lemmas(s, lang):
                    if ok_word(w, category, lang, cfg):
                        entries.setdefault(w, None)
            write(out, lang, category, entries)


def build_names(out, corpora):
    """Nombres de pila (solo inglés): deben aparecer en las DOS fuentes independientes (dariusk/corpora y NLTK names)
    y ser frecuentes. Para español no hay una fuente fiable: se queda lo curado a mano."""
    from nltk.corpus import names as nltk_names
    with open(os.path.join(corpora, 'humans', 'firstNames.json'), encoding='utf-8') as fh:
        a = {norm(n) for n in json.load(fh)['firstNames']}
    b = {norm(n) for n in nltk_names.words('male.txt') + nltk_names.words('female.txt')}
    entries = {n: None for n in a & b if TOKEN.match(n) and 3 <= len(n) <= 14 and zipf_frequency(n, 'en') >= 3.3}
    write(out, 'en', 'name', entries)


def build_occupations(out, corpora):
    """Ocupaciones curadas (CC0) en inglés; el español sale de WordNet/MCR si la palabra tiene sinónimo allí."""
    with open(os.path.join(corpora, 'humans', 'occupations.json'), encoding='utf-8') as fh:
        raw = json.load(fh)['occupations']
    cfg = CATEGORIES['profession']
    en, es = {}, {}
    for occ in raw:
        w = norm(occ)
        if not ok_word(w, 'profession', 'en', cfg):
            continue
        es_words = []
        for s in wn.synsets(w.replace(' ', '_'), pos='n'):
            es_words += [x for x in lemmas(s, 'es') if ok_word(x, 'profession', 'es', cfg)]
        best = max(es_words, key=lambda x: zipf_frequency(x, 'es')) if es_words else None
        en.setdefault(w, None)
        for x in es_words:
            es.setdefault(x, None)
    return en, es


def merge_into(path, extra):
    existing = {}
    if os.path.exists(path):
        for line in open(path, encoding='utf-8').read().splitlines():
            if line:
                w, _, tr = line.partition('=')
                existing[w] = tr or None
    for w, tr in extra.items():
        existing.setdefault(w, tr)
    with open(path, 'w', encoding='utf-8') as fh:
        for w in sorted(existing):
            fh.write(f'{w}={existing[w]}\n' if existing[w] else f'{w}\n')
    return len(existing)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--nltk-data', required=True)
    ap.add_argument('--corpora', required=True, help='carpeta data/ de dariusk/corpora')
    ap.add_argument('--out', required=True)
    args = ap.parse_args()
    import nltk
    nltk.data.path.insert(0, args.nltk_data)
    load_spanish(args.nltk_data)
    load_exclusions(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'exclude.txt'))
    build_wordnet(args.out)
    build_names(args.out, args.corpora)
    en, es = build_occupations(args.out, args.corpora)
    for lang, extra in (('en', en), ('es', es)):
        extra = {w: t for w, t in extra.items() if (lang, 'profession', w) not in EXCLUDED}
        print(f'{lang}/profession (+ocupaciones): {merge_into(os.path.join(args.out, lang, "profession.txt"), extra)}')


if __name__ == '__main__':
    sys.exit(main())
