<?php

/*
 * Diccionario base de Stop en inglés con traducción al español.
 *
 * Formato: slug => [name, name_es, difficulty, words]. `words` es un texto por
 * letra ("A: ant=hormiga, ape=mono") y se separa en StopDictionarySeeder.
 * Una palabra sin "=traducción" se considera igual en español (nombres propios).
 * Solo palabras de una sola palabra: el normalizador compara texto sin espacios.
 */

return [
    'animal' => ['name' => 'Animal', 'name_es' => 'Animal', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: ant=hormiga, ape=simio, alligator=caimán, antelope=antílope
B: bear=oso, bee=abeja, bat=murciélago, buffalo=búfalo
C: cat=gato, cow=vaca, camel=camello, crab=cangrejo
D: dog=perro, duck=pato, deer=ciervo, dolphin=delfín
E: elephant=elefante, eagle=águila, eel=anguila, elk=alce
F: fox=zorro, frog=rana, fish=pez, flamingo=flamenco
G: goat=cabra, goose=ganso, giraffe=jirafa, gorilla=gorila
H: horse=caballo, hen=gallina, hippo=hipopótamo, hamster=hámster
I: iguana=iguana, impala=impala, insect=insecto, ibis=ibis
J: jaguar=jaguar, jellyfish=medusa, jackal=chacal, jay=arrendajo
K: kangaroo=canguro, koala=koala, kiwi=kiwi, kitten=gatito
L: lion=león, lamb=cordero, lizard=lagarto, llama=llama
M: monkey=mono, mouse=ratón, mule=mula, moose=alce
N: newt=tritón, narwhal=narval, nightingale=ruiseñor, nutria=nutria
O: owl=búho, ox=buey, otter=nutria, octopus=pulpo
P: pig=cerdo, parrot=loro, panda=panda, penguin=pingüino
Q: quail=codorniz, quokka=quokka, quetzal=quetzal
R: rabbit=conejo, rat=rata, raccoon=mapache, rhino=rinoceronte
S: snake=serpiente, sheep=oveja, shark=tiburón, spider=araña
T: tiger=tigre, turtle=tortuga, turkey=pavo, toad=sapo
U: urchin=erizo, unicorn=unicornio, uakari=uacarí
V: vulture=buitre, viper=víbora, vole=topillo
W: wolf=lobo, whale=ballena, worm=gusano, walrus=morsa
X: xerus=ardilla, xenops=xenops
Y: yak=yak, yellowjacket=avispa
Z: zebra=cebra, zebu=cebú
WORDS],

    'country' => ['name' => 'Country', 'name_es' => 'País', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: argentina=Argentina, australia=Australia, austria=Austria, algeria=Argelia
B: brazil=Brasil, belgium=Bélgica, bolivia=Bolivia, bulgaria=Bulgaria
C: canada=Canadá, chile=Chile, china=China, colombia=Colombia
D: denmark=Dinamarca, dominica=Dominica, djibouti=Yibuti
E: ecuador=Ecuador, egypt=Egipto, estonia=Estonia, ethiopia=Etiopía
F: france=Francia, finland=Finlandia, fiji=Fiyi
G: germany=Alemania, greece=Grecia, guatemala=Guatemala, ghana=Ghana
H: honduras=Honduras, hungary=Hungría, haiti=Haití
I: india=India, indonesia=Indonesia, iran=Irán, ireland=Irlanda, italy=Italia
J: japan=Japón, jamaica=Jamaica, jordan=Jordania
K: kenya=Kenia, kuwait=Kuwait, kazakhstan=Kazajistán
L: laos=Laos, latvia=Letonia, lebanon=Líbano, libya=Libia
M: mexico=México, morocco=Marruecos, malaysia=Malasia, mongolia=Mongolia
N: nigeria=Nigeria, norway=Noruega, nepal=Nepal, nicaragua=Nicaragua
O: oman=Omán
P: peru=Perú, portugal=Portugal, panama=Panamá, paraguay=Paraguay, poland=Polonia
Q: qatar=Catar
R: romania=Rumania, russia=Rusia, rwanda=Ruanda
S: spain=España, sweden=Suecia, switzerland=Suiza, senegal=Senegal
T: turkey=Turquía, thailand=Tailandia, tunisia=Túnez, tanzania=Tanzania
U: uruguay=Uruguay, ukraine=Ucrania, uganda=Uganda
V: venezuela=Venezuela, vietnam=Vietnam, vanuatu=Vanuatu
W: wales=Gales
Y: yemen=Yemen
Z: zambia=Zambia, zimbabwe=Zimbabue
WORDS],

    'city' => ['name' => 'City', 'name_es' => 'Ciudad', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: amsterdam=Ámsterdam, athens=Atenas, atlanta=Atlanta, ankara=Ankara
B: berlin=Berlín, boston=Boston, bogota=Bogotá, barcelona=Barcelona
C: caracas=Caracas, chicago=Chicago, cairo=El Cairo, copenhagen=Copenhague
D: dallas=Dallas, dublin=Dublín, delhi=Delhi, denver=Denver
E: edinburgh=Edimburgo, essen=Essen
F: florence=Florencia, frankfurt=Fráncfort
G: geneva=Ginebra, glasgow=Glasgow, guadalajara=Guadalajara
H: havana=La Habana, hamburg=Hamburgo, helsinki=Helsinki, houston=Houston
I: istanbul=Estambul, innsbruck=Innsbruck
J: jakarta=Yakarta, jerusalem=Jerusalén
K: kyoto=Kioto, kiev=Kiev, karachi=Karachi
L: london=Londres, lima=Lima, lisbon=Lisboa, madrid=Madrid
M: milan=Milán, miami=Miami, moscow=Moscú, montevideo=Montevideo
N: naples=Nápoles, nairobi=Nairobi, nice=Niza
O: oslo=Oslo, ottawa=Ottawa, osaka=Osaka
P: paris=París, prague=Praga, panama=Panamá, pekin=Pekín
Q: quito=Quito
R: rome=Roma, rio=Río, riga=Riga
S: seville=Sevilla, seoul=Seúl, sydney=Sídney, santiago=Santiago
T: tokyo=Tokio, toronto=Toronto, tehran=Teherán
U: utrecht=Utrecht
V: venice=Venecia, vienna=Viena, valencia=Valencia
W: warsaw=Varsovia, washington=Washington
Z: zurich=Zúrich, zaragoza=Zaragoza
WORDS],

    'name' => ['name' => 'Name', 'name_es' => 'Nombre', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: alice, adam, anna, andrew
B: ben, bella, brian, betty
C: carl, clara, charles, carol
D: david, diana, daniel, donna
E: emma, eric, elena, edward
F: frank, fiona, felix, flora
G: george, grace, gary, gina
H: henry, helen, hugo, hannah
I: ian, irene, isaac, ivy
J: john, julia, james, jane
K: kevin, kate, karl, kim
L: laura, luke, linda, leo
M: mary, mark, maria, michael
N: nancy, nick, nora, noah
O: oliver, olivia, oscar, olga
P: paul, peter, paula, penny
Q: quentin, quinn
R: robert, rose, ryan, rachel
S: sarah, sam, susan, steven
T: tom, tina, thomas, theresa
U: ulises, ursula, uma
V: victor, vera, vincent, violet
W: william, wendy, walter
X: xavier, ximena
Y: yara, yolanda, yusuf
Z: zoe, zack, zelda
WORDS],

    'fruit' => ['name' => 'Fruit or vegetable', 'name_es' => 'Fruta o verdura', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: apple=manzana, apricot=albaricoque, avocado=aguacate, asparagus=espárrago
B: banana=plátano, blueberry=arándano, broccoli=brócoli, beet=remolacha
C: cherry=cereza, carrot=zanahoria, cucumber=pepino, coconut=coco
D: date=dátil, dragonfruit=pitaya
E: eggplant=berenjena, endive=endivia, elderberry=saúco
F: fig=higo, fennel=hinojo
G: grape=uva, garlic=ajo, guava=guayaba, grapefruit=toronja
H: honeydew=melón, horseradish=rábano
I: iceberg=lechuga
J: jackfruit=yaca, jalapeno=jalapeño
K: kiwi=kiwi, kale=col, kumquat=kumquat
L: lemon=limón, lime=lima, lettuce=lechuga, lychee=lichi
M: mango=mango, melon=melón, mushroom=champiñón
N: nectarine=nectarina, nut=nuez
O: orange=naranja, onion=cebolla, olive=aceituna
P: pear=pera, peach=melocotón, pineapple=piña, potato=papa
Q: quince=membrillo
R: raspberry=frambuesa, radish=rábano, rhubarb=ruibarbo
S: strawberry=fresa, spinach=espinaca, squash=calabaza
T: tomato=tomate, tangerine=mandarina, turnip=nabo
U: ugli=ugli
W: watermelon=sandía, walnut=nuez
Y: yam=ñame
Z: zucchini=calabacín
WORDS],

    'color' => ['name' => 'Color', 'name_es' => 'Color', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: amber=ámbar, aqua=aguamarina, azure=azul, apricot=albaricoque
B: blue=azul, black=negro, brown=marrón, beige=beige
C: cyan=cian, crimson=carmesí, coral=coral, cream=crema
D: denim=vaquero, dark=oscuro
E: emerald=esmeralda, ebony=ébano
F: fuchsia=fucsia, forest=bosque
G: green=verde, gray=gris, gold=dorado, grey=gris
H: hazel=avellana, honey=miel
I: indigo=índigo, ivory=marfil
J: jade=jade, jet=azabache
K: khaki=caqui
L: lime=lima, lilac=lila, lavender=lavanda, lemon=limón
M: magenta=magenta, maroon=granate, mint=menta
N: navy=marino, neon=neón
O: orange=naranja, olive=oliva, ochre=ocre
P: pink=rosa, purple=morado, peach=melocotón
R: red=rojo, rose=rosa, ruby=rubí
S: silver=plateado, scarlet=escarlata, sky=cielo
T: teal=verde, tan=bronceado, turquoise=turquesa
V: violet=violeta
W: white=blanco, wine=vino
Y: yellow=amarillo
WORDS],

    'object' => ['name' => 'Object', 'name_es' => 'Objeto', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: axe=hacha, anchor=ancla, armchair=sillón, album=álbum
B: book=libro, bottle=botella, ball=pelota, bed=cama
C: chair=silla, clock=reloj, cup=taza, camera=cámara
D: door=puerta, desk=escritorio, drum=tambor, doll=muñeca
E: egg=huevo, envelope=sobre, eraser=borrador
F: fork=tenedor, fan=ventilador, flag=bandera
G: glass=vaso, guitar=guitarra, glove=guante
H: hat=sombrero, hammer=martillo, hammock=hamaca
I: iron=plancha, ink=tinta
J: jar=frasco, jacket=chaqueta, jug=jarra
K: key=llave, kettle=hervidor, kite=cometa, knife=cuchillo
L: lamp=lámpara, ladder=escalera, lock=candado
M: mirror=espejo, mug=taza, map=mapa
N: needle=aguja, notebook=cuaderno, net=red
O: oven=horno, oar=remo
P: pen=bolígrafo, pencil=lápiz, plate=plato, pillow=almohada
Q: quilt=edredón
R: ring=anillo, radio=radio, rope=cuerda
S: spoon=cuchara, shoe=zapato, scissors=tijeras, sofa=sofá
T: table=mesa, telephone=teléfono, towel=toalla
U: umbrella=paraguas
V: vase=florero, violin=violín
W: watch=reloj, wallet=cartera, window=ventana
Y: yoyo=yoyó
Z: zipper=cremallera
WORDS],

    'profession' => ['name' => 'Profession', 'name_es' => 'Profesión', 'difficulty' => 'normal', 'words' => <<<'WORDS'
A: actor=actor, architect=arquitecto, artist=artista, accountant=contador
B: baker=panadero, butcher=carnicero, barber=barbero
C: chef=cocinero, carpenter=carpintero, cashier=cajero
D: doctor=doctor, dentist=dentista, driver=conductor
E: engineer=ingeniero, electrician=electricista
F: farmer=agricultor, firefighter=bombero, fisherman=pescador
G: guard=guardia, gardener=jardinero
H: hairdresser=peluquero, host=anfitrión
J: judge=juez, journalist=periodista, janitor=conserje
K: kindergartener=párvulo
L: lawyer=abogado, librarian=bibliotecario
M: mechanic=mecánico, miner=minero, musician=músico
N: nurse=enfermero, notary=notario
O: optician=óptico
P: pilot=piloto, painter=pintor, plumber=plomero, policeman=policía
R: reporter=reportero
S: singer=cantante, soldier=soldado, sailor=marinero, surgeon=cirujano
T: teacher=maestro, tailor=sastre
V: vet=veterinario
W: waiter=mesero, writer=escritor, welder=soldador
Z: zoologist=zoólogo
WORDS],
];
