// Stereo WAV (PCM16) ze dvou mono stop stejné délky: levý kanál volající, pravý Bára.
export function stereoWav(left: Buffer, right: Buffer, sampleRate: number): Buffer {
  const samples = Math.min(left.length, right.length) / 2;
  const data = Buffer.alloc(samples * 4);
  for (let i = 0; i < samples; i++) {
    data.writeInt16LE(left.readInt16LE(i * 2), i * 4);
    data.writeInt16LE(right.readInt16LE(i * 2), i * 4 + 2);
  }
  const header = Buffer.alloc(44);
  header.write('RIFF', 0, 'ascii');
  header.writeUInt32LE(36 + data.length, 4);
  header.write('WAVEfmt ', 8, 'ascii');
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(2, 22);
  header.writeUInt32LE(sampleRate, 24);
  header.writeUInt32LE(sampleRate * 4, 28);
  header.writeUInt16LE(4, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36, 'ascii');
  header.writeUInt32LE(data.length, 40);
  return Buffer.concat([header, data]);
}
