<?php

/*
 * Paquete de español de Venezuela y Latinoamérica para Stop: regionalismos, ciudades, nombres y palabras comunes que
 * el diccionario base no traía (p. ej. lechosa, cambur, rosado, Barquisimeto). Mismo formato que stop_dictionary_es.php.
 * Lo carga StopDictionarySeeder después del base. Es idempotente y no pisa lo que la moderación ya decidió.
 *
 * PENDIENTE: revisión de un hablante nativo (ortografía y si alguna palabra sobra) antes de darlo por definitivo.
 * Las palabras que falten se añaden solas por votación de los jugadores.
 */

return [
    'animal' => <<<'WORDS'
A: araguato, armadillo, anaconda, arrendajo, arácnido, avestruz, abejorro, alacrán, atún
B: báquiro, babilla, ballena, burro, búho, buitre, bagre, bachaco
C: chigüire, cachicamo, cunaguaro, caimán, capibara, cardenal, cascabel, culebra, cangrejo, camarón, cucaracha, chivo, cuspa, cachorro
D: danta, delfín, dorado
G: garza, guacamaya, gallo, gavilán, guacharaca, guácharo
I: iguana, impala
J: jaguar, jirafa, jabalí, jilguero
L: lapa, lagarto, lora, lagartija, langosta, libélula
M: mapanare, morrocoy, manatí, murciélago, mosquito, mariposa, mono, mapurite
O: oso frontino, oso palmero, ocelote, orca
P: paují, perico, picure, pelícano, pavo, pavo real, paloma, pez, piraña, puma
R: rabipelado, rana, rata, ratón, rinoceronte, rayo
S: sapo, sardina, serpiente, saltamontes
T: turpial, tucán, tonina, tapir, tortuga, tigre, tiburón, toro, tigrito
V: venado, vaca, vicuña
Z: zamuro, zorro, zorrillo, zancudo
WORDS,

    'fruit' => <<<'WORDS'
A: aguacate, albaricoque, arándano, anón, ananá
B: banana, banano, breva
C: cambur, caimito, cereza, ciruela, coco, chirimoya, carambola, cítrico
D: durazno, dátil
F: fresa, frambuesa
G: guanábana, guayaba, granada, grosella, guama
H: higo
J: jobo
K: kiwi
L: lechosa, lima, limón
M: mamón, mandarina, mango, manzana, maracuyá, melocotón, melón, membrillo, mora, merey
N: naranja, níspero, nectarina
P: patilla, parchita, papaya, pera, piña, pomelo
S: sandía
T: tamarindo, toronja, tuna
U: uva, uchuva
Z: zapote, zarzamora
WORDS,

    'color' => <<<'WORDS'
A: amarillo, anaranjado, azul, añil, aguamarina, azabache
B: beige, blanco, bronce
C: celeste, crema, café, carmesí, caqui, cian, coral
D: dorado
E: esmeralda
F: fucsia
G: gris, granate
I: índigo
L: lila, lavanda
M: marrón, morado, magenta, mostaza
N: negro, naranja
O: ocre, oro
P: plateado, plata, púrpura
R: rojo, rosado, rosa
S: salmón
T: turquesa, terracota
V: verde, violeta, vinotinto
WORDS,

    'city' => <<<'WORDS'
A: Acarigua, Asunción, Arequipa, Aragua, Amsterdam, Atenas
B: Barquisimeto, Barinas, Barcelona, Bogotá, Berlín, Bilbao, Brasilia, Buenos Aires, Bruselas
C: Caracas, Cabimas, Coro, Cumaná, Carúpano, Ciudad Bolívar, Ciudad Guayana, Cagua, Charallave, Cali, Cartagena, Cusco, Córdoba, Cancún, Chicago, Copenhague
D: Dubái, Dallas
G: Guanare, Guarenas, Guatire, Guayaquil, Guadalajara, Granada, Ginebra
H: Houston, La Habana, Helsinki
L: Los Teques, La Guaira, La Victoria, Lima, Londres, Lisboa, Los Ángeles, La Paz, León
M: Maracaibo, Maracay, Maturín, Mérida, Margarita, Madrid, Medellín, Miami, Montevideo, Monterrey, Mendoza, Moscú, Milán, Málaga, Managua
N: Nueva York, Nueva Esparta
O: Orlando, Oporto, Oslo
P: Porlamar, Puerto Ordaz, Puerto La Cruz, Puerto Ayacucho, Punto Fijo, París, Panamá, Praga, Puerto Príncipe
Q: Quito, Quebec
R: Roma, Rosario, Río de Janeiro, Rotterdam
S: San Cristóbal, San Felipe, San Carlos, San Fernando de Apure, San Juan, San José, San Salvador, Santiago, Santo Domingo, Sevilla, Sucre, Santa Cruz, Sídney, Seúl, Salamanca
T: Tucupita, Trujillo, Tinaquillo, Turmero, Tokio, Toledo, Toronto, Tegucigalpa, Trujillo, Tijuana
U: Upata
V: Valencia, Valera, Valparaíso, Viena, Varsovia, Venecia
W: Washington
Z: Zaragoza, Zúrich
WORDS,

    'country' => <<<'WORDS'
A: Afganistán, Albania, Alemania, Angola, Arabia Saudita, Argelia, Argentina, Armenia, Australia, Austria, Azerbaiyán
B: Bahamas, Barbados, Bélgica, Belice, Bolivia, Brasil, Bulgaria
C: Camboya, Camerún, Canadá, Chile, China, Chipre, Colombia, Corea, Corea del Sur, Costa Rica, Croacia, Cuba
D: Dinamarca
E: Ecuador, Egipto, El Salvador, Escocia, España, Estados Unidos, Estonia, Etiopía
F: Filipinas, Finlandia, Francia
G: Gales, Ghana, Grecia, Guatemala, Guyana
H: Haití, Holanda, Honduras, Hungría
I: India, Indonesia, Inglaterra, Irak, Irán, Irlanda, Islandia, Israel, Italia
J: Jamaica, Japón, Jordania
K: Kenia
L: Letonia, Líbano, Libia, Lituania
M: Marruecos, México, Mónaco, Mongolia
N: Nicaragua, Nigeria, Noruega, Nueva Zelanda
P: Países Bajos, Pakistán, Panamá, Paraguay, Perú, Polonia, Portugal, Puerto Rico
Q: Qatar
R: Reino Unido, República Dominicana, Rumanía, Rusia
S: Senegal, Serbia, Singapur, Siria, Sudáfrica, Suecia, Suiza, Surinam
T: Tailandia, Trinidad y Tobago, Túnez, Turquía
U: Ucrania, Uruguay
V: Venezuela, Vietnam
Z: Zambia, Zimbabue
WORDS,

    'name' => <<<'WORDS'
A: Adriana, Alberto, Alejandro, Alexander, Alicia, Ana, Andrea, Andrés, Ángel, Antonio, Arturo, Alba
B: Beatriz, Benjamín, Bruno, Brayan, Bárbara
C: Camila, Carla, Carlos, Carmen, Carolina, Cecilia, César, Claudia, Cristian, Cristina
D: Dayana, Daniela, Daniel, David, Diego, Diana
E: Eduardo, Elena, Emilio, Ernesto, Eva, Edwin, Elías
F: Fabiola, Felipe, Fernando, Francisco, Franklin
G: Gabriel, Gabriela, Génesis, Gloria, Gustavo, Guillermo
H: Héctor, Hugo, Helena
I: Ignacio, Irene, Isabella, Isabel, Isaac, Ivana
J: Javier, Jesús, Johan, Jonathan, Jorge, José, Juan, Julia, Julián, Josefina
K: Karla, Karina, Kevin
L: Laura, Leonardo, Lucía, Luisa, Luisana, Luis, Lorena, Lucas
M: Manuel, Marcos, María, Mariana, Marta, Mateo, Miguel, Mónica, Mariangel, Mercedes
N: Natalia, Nicolás, Nelson, Nancy, Norma
O: Oriana, Oscar, Olga, Omar
P: Pablo, Paola, Patricia, Pedro, Pilar
R: Rafael, Ramón, Raúl, Ricardo, Roberto, Rosa, Rubén, Ronald, Rosario
S: Samuel, Sandra, Sara, Sebastián, Santiago, Sergio, Sofía, Sonia
T: Teresa, Tomás, Thais
V: Valentina, Vanessa, Verónica, Víctor, Vicente
W: Wilmer, Wendy
Y: Yolanda, Yulimar, Yohana, Yaritza, Yorman
Z: Zoe, Zulay
WORDS,

    'object' => <<<'WORDS'
A: aire acondicionado, almohada, anteojos, arepera, aspiradora, audífonos, abrigo, alfombra, auto
B: bolso, bombillo, botella, bolsa, billetera, budare, bicicleta, balde, balón
C: cama, cargador, cartera, celular, chinchorro, cobija, cocina, colchón, computadora, coleto, cuaderno, cuchara, cuchillo, cinturón, calculadora, cable, caja, carpeta, camisa, cortina, cepillo
E: enchufe, escoba, espejo, estufa
F: falda, foco
G: gorra, grapadora, guante, guitarra
H: hamaca
J: jarra, juguete
L: lapicero, lápiz, lentes, licuadora, linterna, llave, lámpara, libro
M: mesa, mochila, medias, moto, maleta, martillo
N: nevera
O: olla
P: pantalón, paraguas, pegamento, pila, plato, puerta, peine, pelota, pantalla
R: regla, reloj, radio
S: sábana, sartén, sacapuntas, sombrilla, silla, sofá, sombrero
T: taza, tenedor, teléfono, televisor, televisión, tijera, toalla, tabla
V: vaso, vestido, ventana, ventilador
Z: zapato, zapatilla
WORDS,

    'profession' => <<<'WORDS'
A: abogado, actor, administrador, agricultor, albañil, alcalde, arquitecto, astronauta, árbitro
B: bailarín, barbero, bioanalista, bombero, biólogo, bodeguero
C: cajero, camarero, cantante, carnicero, carpintero, chef, chofer, cocinero, conductor, contador, costurera, cartero
D: dentista, diputado, diseñador, docente, doctor
E: economista, electricista, enfermero, escritor, estilista, electrónico
F: farmacéutico, fiscal, físico, fisioterapeuta, fontanero, fotógrafo
G: gobernador, geólogo, guía, gerente
H: herrero, higienista
I: ingeniero, instructor
J: jardinero, juez, jugador
L: locutor, limpiador
M: maestro, matemático, mecánico, médico, mesero, mesonero, militar, motorizado, músico, modelo
N: notario, nutricionista
O: obrero, odontólogo, oficinista
P: panadero, pastelero, periodista, peluquero, pescador, pintor, piloto, plomero, policía, presidente, profesor, programador, psicólogo, portero, pediatra
Q: químico
R: recepcionista, reportero
S: sastre, secretaria, senador, soldado, soldador, sacerdote
T: taxista, topógrafo, traductor, técnico
V: vendedor, veterinario, vigilante
Z: zapatero, zoólogo
WORDS,
];
