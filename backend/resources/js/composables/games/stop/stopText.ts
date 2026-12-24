/**
 * Textos de la interfaz de Stop en español e inglés. El idioma de la interfaz es el de la
 * aplicación (`uiLocale`, que envía el servidor); no confundir con el idioma de la sala,
 * que decide el diccionario del juego. Los mensajes de error del servidor ya vienen
 * traducidos (lang/{locale}/errors.php); aquí solo hay textos de respaldo.
 */
type Dict = Record<string, string>

const es: Dict = {
  'home': 'Stop, inicio',
  'lang.en': 'Inglés', 'lang.es': 'Español',
  'lobby.intro': 'Escribe una palabra por categoría con la letra de la ronda. ¡El primero en terminar grita STOP!',
  'lobby.openRooms': 'Salas abiertas',
  'lobby.noRooms': 'No hay salas abiertas ahora. Entra con un código o crea una.',
  'lobby.enter': 'Entrar', 'lobby.return': 'Volver',
  'lobby.meta': '{host} · {players}/{max} jugadores · {rounds} rondas · {seconds} s',
  'lobby.haveCode': 'Tengo un código',
  'lobby.create': 'Crear sala (gratis)',
  'lobby.title': 'Título',
  'lobby.language': 'Idioma de la sala',
  'lobby.visibility': 'Visibilidad',
  'lobby.public': 'Pública (aparece en las salas abiertas)',
  'lobby.private': 'Privada (solo con código)',
  'lobby.rounds': 'Rondas',
  'lobby.seconds': 'Segundos por ronda',
  'lobby.createAndEnter': 'Crear y entrar',
  'lobby.joinFailed': 'No se pudo entrar a la sala.',
  'lobby.createFailed': 'No se pudo crear la sala.',
  'play.loading': 'Cargando…',
  'play.waitingRoom': 'Sala de espera',
  'play.inviteCode': 'Código para invitar:',
  'play.minPlayers': 'Se necesitan al menos 2 jugadores para empezar.',
  'play.start': 'Empezar partida',
  'play.waitingHost': 'Esperando a que el anfitrión empiece la partida…',
  'play.finalResults': 'Resultados finales',
  'play.playAgain': 'Jugar de nuevo',
  'play.pts': '{n} pts',
  'play.round': 'Ronda {n}',
  'play.letter': 'Letra',
  'play.letterOfRound': 'Letra de la ronda',
  'play.getReady': '¡Prepárate! {n}…',
  'play.stopped': '¡STOP! Terminad de escribir…',
  'play.stopBtn': '¡STOP!',
  'play.fillAll': 'Llena todas las categorías para poder pulsar STOP.',
  'play.pressedBy': 'Pulsó ¡STOP!:',
  'play.yourRound': 'Tu ronda:',
  'play.scoreboard': 'Marcador',
  'play.nextRound': 'La siguiente ronda empieza sola.',
  'play.status.valid': 'Válida', 'play.status.invalid': 'Inválida', 'play.status.pending_review': 'En revisión', 'play.status.pending': 'En revisión',
  'play.voteGroup': '¿Es una palabra válida?',
  'play.voteYes': '👍 Válida', 'play.voteNo': '👎 No',
  'timer.label': '{n} segundos restantes',
  'admin.title': 'Palabras por revisar',
  'admin.empty': 'No hay palabras pendientes.',
  'admin.letter': 'letra {l}',
  'admin.approve': 'Aprobar', 'admin.reject': 'Rechazar',
  'admin.decideFailed': 'No se pudo guardar la decisión.',
  'err.load': 'No se pudo cargar la partida.',
  'err.save': 'No se pudo guardar la respuesta.',
  'err.stop': 'No se pudo pulsar ¡STOP!.',
  'err.vote': 'No se pudo registrar tu voto.',
  'err.start': 'No se pudo empezar la partida.'
}

const en: Dict = {
  'home': 'Stop, home',
  'lang.en': 'English', 'lang.es': 'Spanish',
  'lobby.intro': 'Write one word per category starting with the round letter. The first to finish shouts STOP!',
  'lobby.openRooms': 'Open rooms',
  'lobby.noRooms': 'There are no open rooms right now. Join with a code or create one.',
  'lobby.enter': 'Join', 'lobby.return': 'Back',
  'lobby.meta': '{host} · {players}/{max} players · {rounds} rounds · {seconds} s',
  'lobby.haveCode': 'I have a code',
  'lobby.create': 'Create room (free)',
  'lobby.title': 'Title',
  'lobby.language': 'Room language',
  'lobby.visibility': 'Visibility',
  'lobby.public': 'Public (listed in open rooms)',
  'lobby.private': 'Private (code only)',
  'lobby.rounds': 'Rounds',
  'lobby.seconds': 'Seconds per round',
  'lobby.createAndEnter': 'Create and join',
  'lobby.joinFailed': 'Could not join the room.',
  'lobby.createFailed': 'Could not create the room.',
  'play.loading': 'Loading…',
  'play.waitingRoom': 'Waiting room',
  'play.inviteCode': 'Invite code:',
  'play.minPlayers': 'At least 2 players are needed to start.',
  'play.start': 'Start game',
  'play.waitingHost': 'Waiting for the host to start the game…',
  'play.finalResults': 'Final results',
  'play.playAgain': 'Play again',
  'play.pts': '{n} pts',
  'play.round': 'Round {n}',
  'play.letter': 'Letter',
  'play.letterOfRound': 'Round letter',
  'play.getReady': 'Get ready! {n}…',
  'play.stopped': 'STOP! Finish writing…',
  'play.stopBtn': 'STOP!',
  'play.fillAll': 'Fill in every category to press STOP.',
  'play.pressedBy': 'Pressed STOP!:',
  'play.yourRound': 'Your round:',
  'play.scoreboard': 'Scoreboard',
  'play.nextRound': 'The next round starts automatically.',
  'play.status.valid': 'Valid', 'play.status.invalid': 'Invalid', 'play.status.pending_review': 'Under review', 'play.status.pending': 'Under review',
  'play.voteGroup': 'Is it a valid word?',
  'play.voteYes': '👍 Valid', 'play.voteNo': '👎 No',
  'timer.label': '{n} seconds left',
  'admin.title': 'Words to review',
  'admin.empty': 'There are no pending words.',
  'admin.letter': 'letter {l}',
  'admin.approve': 'Approve', 'admin.reject': 'Reject',
  'admin.decideFailed': 'Could not save the decision.',
  'err.load': 'Could not load the game.',
  'err.save': 'Could not save the answer.',
  'err.stop': 'Could not press STOP!.',
  'err.vote': 'Could not register your vote.',
  'err.start': 'Could not start the game.'
}

const DICTS: Record<string, Dict> = { es, en }

export type StopT = (key: string, params?: Record<string, string | number>) => string

/** Traductor de Stop para un idioma de interfaz; si falta una clave devuelve la del español y, al final, la clave. */
export function stopText(locale?: string): StopT {
  const dict = DICTS[locale ?? 'es'] ?? es
  return (key, params) => {
    const text = dict[key] ?? es[key] ?? key
    return params ? text.replace(/\{(\w+)\}/g, (_, name: string) => String(params[name] ?? `{${name}}`)) : text
  }
}
