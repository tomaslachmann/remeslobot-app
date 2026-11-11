// Musí se importovat jako první: sdílené moduly ze spikes/voice-latency (deník, nahrávky) čtou
// složku dat z VOICE_DATA_DIR při načtení, takže ji nastavíme dřív, než se načtou.
import { fileURLToPath } from 'node:url';

export const dataDir = fileURLToPath(new URL('../../data/', import.meta.url));
process.env.VOICE_DATA_DIR ??= dataDir;
