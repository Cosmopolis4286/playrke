<?php

/*
 * Diccionario base de Stop en español (mismas categorías que el inglés, por slug).
 * Mismo formato que stop_dictionary_en.php, sin traducciones. Una palabra por
 * entrada (el normalizador compara sin espacios ni tildes; la Ñ se conserva).
 * Las categorías ya existen: las crea la siembra del inglés.
 */

return [
    'animal' => <<<'WORDS'
A: abeja, araña, ardilla, águila, avestruz, armadillo
B: ballena, búfalo, burro, buitre, búho
C: caballo, cabra, camello, cangrejo, cebra, cerdo, cocodrilo
D: delfín, dromedario, dinosaurio
E: elefante, erizo, escorpión, anguila
F: foca, flamenco, faisán
G: gato, gallina, gallo, ganso, gorila, gaviota, gusano
H: hormiga, hipopótamo, halcón, hámster, hiena
I: iguana, impala, insecto
J: jirafa, jabalí, jaguar
K: koala, kiwi, kudu
L: león, loro, lobo, lagarto, liebre, libélula, langosta
M: mono, mosca, mariposa, murciélago, mula, mapache, mosquito
N: nutria, narval, nandú
O: oso, oveja, orca, ocelote, orangután
P: perro, pato, pulpo, paloma, pingüino, pantera, pez
Q: quetzal, quirquincho
R: rata, ratón, rana, rinoceronte, reno, ruiseñor
S: serpiente, sapo, salmón, saltamontes, sardina
T: tigre, tortuga, tiburón, toro, tucán, tejón
U: urraca, uro
V: vaca, venado, víbora, vicuña
Z: zorro, zorrillo, zancudo, zopilote
Ñ: ñandú, ñu
WORDS,

    'country' => <<<'WORDS'
A: argentina, alemania, australia, austria, argelia, angola
B: brasil, bolivia, bélgica, bulgaria, bangladesh
C: chile, china, colombia, canadá, cuba, camerún
D: dinamarca, dominica
E: españa, ecuador, egipto, estonia, etiopía
F: francia, finlandia, filipinas, fiyi
G: grecia, guatemala, ghana, guinea
H: honduras, hungría, haití, holanda
I: italia, india, irlanda, irán, irak, islandia, israel
J: japón, jamaica, jordania
K: kenia, kuwait
L: libia, letonia, líbano, laos, liberia
M: méxico, marruecos, malasia, mongolia, mali
N: noruega, nicaragua, nigeria, nepal
O: omán
P: perú, panamá, paraguay, portugal, polonia, pakistán
R: rusia, rumania, ruanda
S: suecia, suiza, senegal, siria, somalia
T: turquía, tailandia, túnez, tanzania
U: uruguay, ucrania, uganda
V: venezuela, vietnam
Y: yemen
Z: zambia, zimbabue
WORDS,

    'city' => <<<'WORDS'
A: atenas, ámsterdam, amberes, asunción, ankara
B: berlín, bogotá, barcelona, bruselas, bilbao
C: caracas, cali, córdoba, copenhague, cusco
D: dublín, damasco, dallas
E: estambul, edimburgo
F: florencia, fráncfort
G: guadalajara, génova, ginebra, granada, guayaquil
H: habana, hamburgo, helsinki
I: iquitos
J: jerusalén, jaén
Y: yakarta
K: kioto, kiev
L: lima, londres, lisboa, león
M: madrid, méxico, moscú, montevideo, milán, medellín, maracaibo
N: nápoles, niza
O: oslo, ottawa, oviedo
P: parís, praga, panamá, pekín, pamplona
Q: quito
R: roma, riga
S: sevilla, santiago, seúl, sídney
T: tokio, toledo, toronto, teherán
U: úbeda, utrecht
V: venecia, viena, valencia, valparaíso
Z: zaragoza, zúrich
WORDS,

    'name' => <<<'WORDS'
A: ana, alberto, antonio, adriana, andrés
B: beatriz, bruno, blanca, benito
C: carlos, carmen, claudia, camila
D: diego, daniela, david, dolores
E: elena, eduardo, emilia, esteban
F: fernando, francisco, fabiola
G: gabriela, gustavo, gloria, guillermo
H: hugo, helena, héctor
I: isabel, ignacio, inés, iván
J: juan, julia, jorge, javier, josé
K: karla, katia
L: laura, luis, lucía, leonardo
M: maría, manuel, marta, miguel
N: natalia, nicolás, nuria
O: oscar, olga, omar, olivia
P: pablo, patricia, pedro, paula
R: rosa, ricardo, rafael, raquel
S: sofía, sergio, sara, santiago
T: teresa, tomás, tatiana
U: ulises, úrsula
V: víctor, valeria, vicente, verónica
X: ximena, xavier
Y: yolanda, yamila
Z: zoe, zacarías
Ñ: ñusta
WORDS,

    'fruit' => <<<'WORDS'
A: aguacate, albaricoque, ajo, apio, arándano, acelga
B: banana, berenjena, brócoli, batata
C: cereza, ciruela, coco, calabaza, cebolla, coliflor
D: durazno, dátil
E: espinaca, espárrago, endivia
F: fresa, frambuesa, frijol
G: guayaba, granada, guanábana
H: higo, haba, hinojo
J: jengibre, jícama
K: kiwi, kumquat
L: limón, lima, lechuga, lentejas
M: manzana, mango, melón, mandarina, maíz, mora
N: naranja, nabo, nectarina
O: oliva, orégano
P: pera, piña, papaya, papa, pepino, pimiento, plátano
R: rábano, remolacha, repollo
S: sandía, setas
T: tomate, toronja, tamarindo
U: uva
V: vainita
Z: zanahoria, zapote, zarzamora
Ñ: ñame
WORDS,

    'color' => <<<'WORDS'
A: azul, amarillo, ámbar, aguamarina, anaranjado
B: blanco, beige, bermellón
C: café, carmesí, celeste, cian, crema, coral, caqui
D: dorado
E: esmeralda, escarlata
F: fucsia
G: gris, granate, grana
I: índigo, iris
L: lila, lavanda, limón
M: marrón, morado, magenta, marfil, mostaza
N: negro, naranja, nácar
O: oro, ocre, oliva
P: plateado, púrpura, plata, pardo
R: rojo, rosa, rubí
S: salmón, sepia
T: turquesa, terracota
V: verde, violeta, vino
Z: zafiro
WORDS,

    'object' => <<<'WORDS'
A: almohada, anillo, armario, aguja, alfombra, abanico
B: botella, bolígrafo, bolso, balón, bicicleta
C: cama, cuchara, cuchillo, cuaderno, computadora, cepillo, cuerda
D: dado, disco, despertador
E: espejo, escalera, escritorio, escoba
F: foco, florero, frasco
G: guitarra, guante, gorra
H: hacha, hamaca, horno, hilo
I: imán
J: jarra, jabón, jaula
K: kimono
L: lápiz, lámpara, libro, llave, lupa
M: mesa, martillo, mochila, maleta, mapa
O: olla, ordenador
P: plato, paraguas, pelota, puerta, peine
R: reloj, radio, regla
S: silla, sombrero, sofá, sábana
T: taza, tenedor, tijeras, teléfono, toalla, tambor
U: urna
V: vaso, ventana, ventilador
Z: zapato, zapatilla
WORDS,

    'profession' => <<<'WORDS'
A: abogado, actor, arquitecto, albañil, agricultor, actriz
B: bombero, bailarín, bibliotecario
C: carpintero, cocinero, cirujano, cantante, camarero, chofer
D: doctor, dentista, diseñador
E: enfermero, electricista, ingeniero, escritor
F: fontanero, farmacéutico, fotógrafo
G: gerente, guardia, jardinero
H: herrero
J: juez, jardinero, jugador
L: locutor
M: maestro, médico, mecánico, músico, marinero, minero
N: notario
O: obrero, óptico
P: panadero, piloto, pintor, policía, plomero, profesor, periodista
R: reportero
S: soldado, sastre, secretario
T: taxista, técnico
U: urólogo, ujier
V: veterinario, vendedor
Z: zapatero, zoólogo
WORDS,
];
