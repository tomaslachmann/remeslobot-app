// Čtení PCM WAV (16 bit) bez knihovny: formát z chunku `fmt `, vzorky z chunku `data`.
export type Wav = { sampleRate: number; channels: number; bitsPerSample: number; data: Buffer };

export function parseWav(file: Buffer): Wav {
  if (file.toString('ascii', 0, 4) !== 'RIFF' || file.toString('ascii', 8, 12) !== 'WAVE') {
    throw new Error('Soubor není WAV');
  }
  let offset = 12;
  let format: Omit<Wav, 'data'> | null = null;
  while (offset + 8 <= file.length) {
    const id = file.toString('ascii', offset, offset + 4);
    const size = file.readUInt32LE(offset + 4);
    const body = offset + 8;
    if (id === 'fmt ') {
      format = {
        channels: file.readUInt16LE(body + 2),
        sampleRate: file.readUInt32LE(body + 4),
        bitsPerSample: file.readUInt16LE(body + 14),
      };
    }
    if (id === 'data') {
      if (format === null) throw new Error('WAV nemá chunk fmt před data');
      // Streamované WAV mívá velikost 0 nebo 0xFFFFFFFF: vezme se zbytek souboru.
      const end = size === 0 || body + size > file.length ? file.length : body + size;
      return { ...format, data: file.subarray(body, end) };
    }
    offset = body + size + (size % 2);
  }
  throw new Error('WAV nemá chunk data');
}

/** Jeden kanál 16bitového WAV jako pole vzorků -1..1. */
export function channelSamples(wav: Wav, channel: number): Float32Array {
  if (wav.bitsPerSample !== 16) throw new Error(`Podporované jsou jen 16bitové WAV, ne ${wav.bitsPerSample}`);
  const frameBytes = wav.channels * 2;
  const count = Math.floor(wav.data.length / frameBytes);
  const out = new Float32Array(count);
  for (let i = 0; i < count; i++) out[i] = wav.data.readInt16LE(i * frameBytes + channel * 2) / 32_768;
  return out;
}
