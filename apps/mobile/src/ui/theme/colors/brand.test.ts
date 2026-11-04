import { expect, it } from 'vitest';
import { brandColors } from './brand';
import { contrastRatio, minimumTextContrast } from './contrast';

it('Google má barvy světlého tématu přesně podle pravidel značky', () => {
  expect(brandColors.google).toEqual({ fill: '#ffffff', line: '#747775', text: '#1f1f1f' });
  expect(contrastRatio(brandColors.google.text, brandColors.google.fill)).toBeGreaterThanOrEqual(minimumTextContrast);
});
