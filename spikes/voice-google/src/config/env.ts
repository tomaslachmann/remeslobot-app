// Musí se importovat jako první: sdílené moduly ze spikes/voice-s2s a spikes/voice-latency (nastavení,
// deník, nahrávky, testovací klient) čtou složku dat, port a název deníku z proměnných prostředí při
// načtení. Tady je nastavíme na tento spike (data/, port 8790, deník google-*.jsonl, režim gemini).
import { fileURLToPath } from 'node:url';

export const dataDir = fileURLToPath(new URL('../../data/', import.meta.url));
process.env.VOICE_DATA_DIR ??= dataDir;
process.env.VOICE_PORT ??= '8790';
process.env.VOICE_JOURNAL ??= `google-${new Date().toISOString().slice(0, 10)}.jsonl`;
process.env.VOICE_MODE ??= 'gemini';
