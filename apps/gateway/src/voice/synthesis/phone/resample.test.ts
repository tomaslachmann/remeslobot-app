import { expect, it } from 'vitest';
import { phoneResampler } from './resample.ts';

/** Hlasitost tónu po převodu proti vstupu v decibelech, převáděno po rámcích 20 ms jako v hovoru. */
function gain(hertz: number) {
  const convert = phoneResampler();
  const amplitude = 10_000;
  let power = 0;
  let count = 0;
  for (let frame = 0; frame < 50; frame++) {
    const input = Buffer.alloc(960);
    for (let i = 0; i < 480; i++) {
      input.writeInt16LE(Math.round(amplitude * Math.sin((2 * Math.PI * hertz * (frame * 480 + i)) / 24_000)), i * 2);
    }
    const output = convert(input);
    expect(output).toHaveLength(640);
    // Náběh filtru v prvním rámci do měření nepatří.
    for (let i = 0; frame && i < 640; i += 2) {
      power += output.readInt16LE(i) ** 2;
      count++;
    }
  }
  return 10 * Math.log10(power / count / (amplitude ** 2 / 2));
}

it.each([300, 1_000, 3_400, 6_000])('řeč na %i Hz projde beze změny hlasitosti', (hertz) => {
  expect(Math.abs(gain(hertz))).toBeLessThan(1);
});

// PoC ze spiku #18 mělo 19 dB a 26 dB.
it.each([9_000, 10_000, 11_500])('tón %i Hz nad pásmem hovoru se nepřeloží do řeči', (hertz) => {
  expect(gain(hertz)).toBeLessThan(-40);
});

it('hrana rámce se v převedeném tónu nepozná', () => {
  const tone = Buffer.alloc(1920);
  for (let i = 0; i < 960; i++) tone.writeInt16LE(Math.round(10_000 * Math.sin((2 * Math.PI * 1_000 * i) / 24_000)), i * 2);
  const convert = phoneResampler();

  expect(Buffer.concat([convert(tone.subarray(0, 960)), convert(tone.subarray(960))])).toEqual(phoneResampler()(tone));
});

it('překmit filtru u hlasité řeči se ořízne, nepřeteče', () => {
  const input = Buffer.alloc(960);
  for (let i = 0; i < 480; i++) input.writeInt16LE(i % 48 < 24 ? 32_767 : -32_768, i * 2);
  const output = phoneResampler()(input);

  const samples = Array.from({ length: 320 }, (_, i) => output.readInt16LE(i * 2));
  expect(Math.max(...samples)).toBe(32_767);
  expect(Math.min(...samples)).toBe(-32_768);
});
