/**
 * Co čtečka ohlásí, když začne nahrávání: slovo stavu z návrhu („1 · Poslouchám“). Zazní při
 * stisku mikrofonu, ještě než volající mikrofon pustí (`onMicrophonePress`); stavy nahrávání
 * už nic neohlašují, jinak by VoiceOver a TalkBack na reproduktoru mluvily do nahrávky.
 * TODO(#282): mikrofon otevřít až po ohlášení (konec ohlášení, nebo zvukový signál místo něj)
 * a ohlásit i začátek nahrávání podržením (Drž a mluv), které spouští gesto z #282.
 */
export const recordingAnnouncement = 'Poslouchám';
