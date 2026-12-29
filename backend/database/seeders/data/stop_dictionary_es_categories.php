<?php

/*
 * Categorías adicionales de Stop, solo en español: apellido, comida, deporte, marca, verbo, parte del cuerpo, prenda,
 * bebida e instrumento. Formato: slug => [name (inglés), name_es, difficulty, words]; `words` va como en
 * stop_dictionary_es.php ("A: abrir, amar").
 *
 * Una sala en inglés NO usa estas categorías (no tienen palabras en inglés): StopRoundService las deja fuera de ese idioma.
 * Las carga StopDictionarySeeder tras el diccionario base. Idempotente; no pisa lo que la moderación ya decidió.
 *
 * PENDIENTE: revisión de un hablante nativo (ortografía, regionalismos que falten o sobren) antes de darlo por definitivo.
 * Lo que falte lo aprenden los jugadores por consenso y votación.
 */

return [
    'surname' => ['name' => 'Surname', 'name_es' => 'Apellido', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: Acosta, Aguilar, Alonso, Álvarez, Arias, Ávila, Araujo, Arroyo, Aponte
B: Barrios, Blanco, Bravo, Briceño, Bolívar, Bustamante, Benítez, Bermúdez
C: Castillo, Castro, Cabrera, Campos, Cardozo, Contreras, Cruz, Colmenares, Chávez, Carrillo
D: Díaz, Domínguez, Duarte, Durán, Delgado, Dávila
E: Escobar, Espinoza, Estrada, Escalona, Echeverría
F: Fernández, Flores, Fuentes, Figueroa, Ferrer
G: García, González, Gómez, Guerrero, Gutiérrez, Guzmán, Garrido
H: Herrera, Hernández, Henríquez, Hidalgo, Huerta
I: Ibarra, Iglesias, Infante, Istúriz
J: Jiménez, Juárez, Jaimes, Jaramillo
L: López, Lara, León, Linares, Lozano, Luna
M: Martínez, Medina, Mendoza, Morales, Moreno, Molina, Méndez, Montilla, Marín
N: Navarro, Núñez, Nieves, Naranjo, Noguera
O: Ortega, Ortiz, Ochoa, Osorio, Olivares, Ojeda
P: Pérez, Paredes, Pacheco, Palacios, Peña, Pineda, Pinto
Q: Quintero, Quiroz, Quijada, Quevedo
R: Rodríguez, Ramírez, Ramos, Rivas, Rojas, Romero, Ruiz, Reyes, Rangel
S: Sánchez, Silva, Salazar, Suárez, Sandoval, Soto, Sosa
T: Torres, Toro, Tovar, Terán, Trejo
U: Urbina, Ugarte, Uzcátegui, Urdaneta
V: Vargas, Vásquez, Vega, Velásquez, Villegas, Valdez, Villalobos, Vivas
Y: Yépez, Yáñez
Z: Zambrano, Zapata, Zamora, Zuloaga
WORDS],

    'food' => ['name' => 'Food or dish', 'name_es' => 'Comida', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: arepa, arroz, asado, albóndigas, avena, ajiaco, anticucho
B: bistec, burrito, bollo, bocadillo, buñuelo, bizcocho, bacalao
C: cachapa, caraotas, carne, chorizo, croqueta, canelones, cocido, ceviche, churrasco, cuajada, chicharrón, casabe, cachito, croissant
D: dulce, dona
E: empanada, ensalada, estofado, espagueti, escabeche, enchilada, embutido, empanadilla
F: flan, frijoles, fajitas, fideos, filete, fondue
G: galleta, gazpacho, guiso, garbanzos, gofre, gelatina, granola, guasacaca
H: hallaca, hamburguesa, helado, huevo, hojaldre, hummus, harina
J: jamón, jalea, judías
L: lasaña, lentejas, lomo, langosta, lechón, longaniza, lechuga
M: mondongo, milanesa, mandocas, mantequilla, mermelada, mayonesa, macarrones, mole, morcilla, mazorca
N: nachos, nata, nuggets, nueces
Ñ: ñoquis
O: omelette, ostras, olla
P: pabellón, pasta, pizza, pan, pollo, papas, pernil, paella, pasticho, panqueca, patacón, pescado, pastel, palomitas, pasapalos
Q: queso, quesadilla, quiche, quinoa
R: ravioles, rosquilla, rollo, risotto, roscón
S: sancocho, sándwich, salchicha, sopa, sushi, salmón, salami, sardinas, sofrito
T: tequeños, tortilla, tostada, tamal, taco, tarta, tocino, tallarines, torta, turrón, tortellini
V: vinagreta, viandas, verdura
Y: yuca, yogur, yemas
Z: zanahoria, zapallo, zarzuela
WORDS],

    'sport' => ['name' => 'Sport', 'name_es' => 'Deporte', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: atletismo, ajedrez, automovilismo, arquería, aeróbicos
B: baloncesto, béisbol, básquet, boxeo, balonmano, bádminton, billar, bolos, buceo, bicicross
C: ciclismo, carrera, críquet, curling, canotaje, canoa, charrería, clavados, caminata
D: dardos, decatlón
E: esgrima, esquí, equitación, escalada
F: fútbol, frisbee, fisicoculturismo
G: golf, gimnasia
H: hockey, halterofilia, handball, hípica
J: judo, jiu-jitsu, jabalina
K: karate, kárate, kickboxing, kayak, kitesurf
L: lucha, lacrosse
M: maratón, motociclismo, motocross
N: natación
P: patinaje, pádel, pentatlón, pelota, polo, parkour, pesca, paracaidismo, piragüismo
R: rugby, remo, raquetbol, rafting, rodeo
S: surf, softbol, snowboard, squash, salto, sóftbol
T: tenis, triatlón, taekwondo, tiro
V: voleibol, vóleibol, vela, vóley
W: waterpolo, windsurf
Y: yoga, yudo
WORDS],

    'brand' => ['name' => 'Brand', 'name_es' => 'Marca', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: Adidas, Apple, Amazon, Audi, Avianca, Adobe, Acer, Asus, Alpina
B: BMW, Bimbo, Bic, Barbie, Bosch, Benetton, Brahma, Burger King
C: Coca-Cola, Coca Cola, Chevrolet, Colgate, Canon, Casio, Cartier, Cheetos, Chanel, Cisco
D: Dell, Disney, Dior, Danone, Dodge
E: Electrolux, Epson, Esso, Evian, Emirates, Ebay
F: Ford, Ferrari, Fanta, Facebook, Fiat, FedEx, Fila
G: Google, Gucci, Gillette, Gap, Gatorade, Goodyear
H: Honda, HP, Hyundai, Heineken, Harley, Heinz, Hermès
I: IBM, Ikea, Intel, Instagram, iPhone, Iberia
J: Jeep, Jaguar, Jordan, JBL
K: Kia, Kellogg's, KFC, Kodak, Kleenex, Kraft, Kawasaki
L: Lego, LG, Lacoste, Levi's, Lamborghini, Lenovo, Louis Vuitton, Lexus
M: McDonald's, Microsoft, Mercedes, Mazda, Michelin, Mattel, Motorola, Movistar, Mango, Maggi
N: Nike, Nestlé, Nintendo, Nissan, Netflix, Nokia, Nivea, Nutella
O: Oreo, Oracle, Omega, Opel, Orange
P: Pepsi, Puma, Pfizer, Philips, Polar, Pizza Hut, Peugeot, Panasonic, Pringles, Porsche, Prada, Pampers, PlayStation
Q: Quaker, Qantas, Quiksilver
R: Rolex, Renault, Reebok, Ray-Ban, Red Bull, Rimmel
S: Samsung, Sony, Starbucks, Sprite, Suzuki, Subway, Siemens, Skype, Spotify, Seat, Shell, Snickers
T: Toyota, Tesla, Twitter, Toshiba, Tupperware, Telefónica, TikTok
U: Uber, Unilever, Umbro, Uniqlo
V: Volkswagen, Visa, Volvo, Vans, Versace, Vodafone, Vogue, Vaseline
W: Walmart, WhatsApp, Wrangler, Warner, Wilson, Windows
X: Xbox, Xerox, Xiaomi
Y: Yamaha, Yahoo, YouTube
Z: Zara, Zoom, Zippo
WORDS],

    'verb' => ['name' => 'Verb', 'name_es' => 'Verbo', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: abrir, abrazar, acabar, aceptar, andar, amar, ayudar, aprender, avanzar, apagar, atrapar, ahorrar, aplaudir
B: bailar, beber, besar, buscar, bajar, bañar, borrar, brincar, bordar
C: cantar, caminar, comer, correr, comprar, cocinar, cerrar, cortar, contar, cambiar, conducir, cavar, calentar, copiar, crecer, construir
D: dormir, dar, decir, dibujar, descansar, diseñar, doblar, dudar, disfrutar, durar
E: escribir, escuchar, esperar, entrar, enseñar, encender, estudiar, empujar, escalar, entender, enviar, escoger
F: fumar, firmar, filmar, fregar, freír, funcionar, forzar, fabricar
G: ganar, gastar, gritar, guardar, guiar, gustar, girar, grabar, golpear, gatear
H: hablar, hacer, hervir, huir, hornear, hundir, hallar, heredar, hojear
I: imprimir, imaginar, invitar, inventar, insistir, ir, intentar, ignorar, iluminar
J: jugar, jurar, juntar, juzgar, jalar, jubilar, jadear
L: leer, lavar, llamar, llegar, llorar, levantar, limpiar, lanzar, luchar, lograr, lamer, llenar
M: mirar, mover, mojar, mandar, medir, mentir, merendar, montar, morder, multiplicar, mezclar, marcar
N: nadar, navegar, necesitar, negar, nevar, nombrar, notar, nacer
O: oír, oler, olvidar, ordenar, obedecer, observar, ocupar, ofrecer, odiar, operar
P: pintar, pensar, pedir, pagar, patear, pescar, pelear, plantar, practicar, probar, pulir, perder, preguntar, pisar, peinar
Q: querer, quemar, quedar, quitar, quebrar
R: reír, rezar, recoger, regalar, recordar, romper, responder, rodar, rascar, resolver, repetir, rellenar
S: saltar, saber, salir, sentir, subir, sumar, soñar, secar, servir, sonreír, silbar, sembrar
T: trabajar, tomar, tocar, traer, tirar, terminar, tejer, temblar, torcer, tener, traducir, trepar
U: usar, unir, untar, ubicar, unificar, utilizar
V: viajar, vivir, ver, volar, vender, vestir, visitar, venir, voltear, vigilar, volver, votar
Y: yacer
Z: zarpar, zurcir, zumbar, zambullir, zanjar
WORDS],

    'body' => ['name' => 'Body part', 'name_es' => 'Parte del cuerpo', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: axila, antebrazo, abdomen, articulación, arteria, amígdalas
B: boca, brazo, barbilla, bíceps, bazo, bronquios
C: cabeza, cara, cuello, codo, cadera, corazón, cerebro, ceja, cabello, costilla, cráneo, columna, clavícula
D: dedo, diente, diafragma, dorso
E: espalda, estómago, espinilla, esternón, esófago, encía
F: frente, fémur, faringe, falange
G: garganta, glúteo, gemelo, ganglio, glándula
H: hombro, hueso, hígado, húmero
I: intestino, iris, ingle
L: labio, lengua, lunar, lóbulo, laringe
M: mano, muñeca, mejilla, músculo, muslo, mandíbula, médula, meñique, muela, menisco
N: nariz, nuca, nervio, nalga, nudillo, neurona
O: ojo, oreja, oído, ombligo, omóplato, ovario, órgano
P: pie, pierna, pecho, pulmón, piel, pestaña, pulgar, pantorrilla, párpado, páncreas, paladar, pelo, pupila, planta
Q: quijada
R: rodilla, riñón, retina, rótula, recto, rostro
S: sien, sangre, seno
T: tobillo, torso, talón, tórax, tendón, tráquea, tibia, tímpano, tiroides
U: uña, útero, uretra, úvula
V: vientre, vena, vértebra, vejiga, vello, vesícula
Y: yema, yugular
WORDS],

    'clothing' => ['name' => 'Clothing', 'name_es' => 'Prenda de ropa', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: abrigo, alpargatas, anorak, arete
B: blusa, bufanda, botas, bermudas, boina, bikini, bata, bóxer, braga
C: camisa, camiseta, chaqueta, corbata, calcetín, calzoncillo, cinturón, capa, chaleco, casaca, chancletas, chal, corsé, cachucha, capucha
D: delantal, disfraz, diadema
E: enagua, esmoquin, estola, escarpines
F: falda, franela, fular, foulard
G: gorra, guantes, gorro, gabardina, guayabera, gafas
H: hawaianas, hábito
I: impermeable
J: jersey, jeans, jean
K: kimono
L: leotardo, leggins, liguero, lencería, levita, liquiliqui
M: medias, mono, mallas, mantón, manga, minifalda, mandil, mitones
O: overol
P: pantalón, pijama, polera, poncho, pañuelo, pantuflas, pulóver, pashmina, peto, pamela
R: remera, rebeca, ruana
S: saco, sombrero, sandalias, sudadera, suéter, sostén, short, smoking
T: traje, tanga, tennis, tenis, toga, túnica, trusa, tutú, tirantes, top, turbante
U: uniforme
V: vestido, vaqueros, visera, velo, vincha
Z: zapatos, zapatillas, zuecos, zahones
WORDS],

    'drink' => ['name' => 'Drink', 'name_es' => 'Bebida', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: agua, aguardiente, aperol, ajenjo, amaretto, atole, aguapanela
B: batido, brandy, bourbon, birra
C: café, cerveza, chicha, cola, cóctel, champán, chocolate, coñac, caipirinha, capuchino, cubata, chinotto, cocuy, colada
D: daiquiri, digestivo
E: espresso, energizante
F: frappé, fernet
G: ginebra, granizado, gaseosa, guarapo
H: horchata, hidromiel
I: infusión, isotónica
J: jugo, jerez, jarabe
L: leche, limonada, licor, lager, latte, licuado
M: mojito, margarita, malta, malteada, martini, mate, manzanilla, merengada, mimosa, mosto
N: naranjada, néctar
O: oporto
P: papelón, pisco, ponche, polar, pulque
R: ron, refresco
S: sangría, soda, sidra, smoothie, sake, scotch
T: té, tequila, tisana, tinto, tónica, tereré
V: vino, vodka, vermut
W: whisky, whiskey
Z: zumo, zarzaparrilla
WORDS],

    'instrument' => ['name' => 'Musical instrument', 'name_es' => 'Instrumento musical', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: arpa, acordeón, armónica, alboka, atabaque
B: bajo, batería, bombo, bongó, banjo, bandurria, bandola, bandoneón, bajón
C: cuatro, clarinete, contrabajo, cello, charango, corneta, caja, castañuelas, campana, cajón, címbalos, clavecín, cítara, carrizo
D: didgeridoo, dulzaina, darbuka
E: espineta
F: flauta, fagot, flautín
G: guitarra, gaita, gong, guiro, guitarrón
H: harmónica
L: laúd, lira
M: maracas, mandolina, marimba, melódica, mbira
O: oboe, ocarina, órgano
P: piano, pandereta, pandero, pícolo, pífano
R: requinto, redoblante, rabel
S: saxofón, sintetizador, sitar, sonajas, sacabuche
T: trompeta, trombón, tambor, tuba, timbal, triángulo, tambora, tiple, theremin
U: ukelele, ukulele
V: violín, viola, vihuela, vibráfono, violonchelo
X: xilófono
Z: zampoña, zurna, zanfona
WORDS],
];
