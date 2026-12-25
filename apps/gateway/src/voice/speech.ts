/** Jeden úsek řeči. Výstup je mono PCM16 little endian 24 kHz. Přerušení patří celé odpovědi. */
export type SpeechSynthesizer = (request: { text: string; voice: string; signal: AbortSignal }) => AsyncIterable<Buffer>;

export const bytesPerSecond = 24_000 * 2;

/** Průběžný WAV (varianta V1 #2446). Velikost dat při prvním rámci ještě není známá. */
export function waveHeader() {
  const header = Buffer.alloc(44);
  header.write('RIFF');
  header.writeUInt32LE(0xffffffff, 4);
  header.write('WAVEfmt ', 8);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(bytesPerSecond / 2, 24);
  header.writeUInt32LE(bytesPerSecond, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36);
  header.writeUInt32LE(0xffffffff, 40);
  return header;
}
