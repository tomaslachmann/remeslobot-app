import { expect, it } from 'vitest';
import { googleLabelFont } from './googleLabelFont';

it('načtené Google Sans dá popisku svou rodinu bez dalšího řezu (Medium je v souboru)', () => {
  expect(googleLabelFont(true)).toEqual({ fontFamily: 'GoogleSans-Medium' });
});

it('než se písmo načte, je popisek systémovým písmem v řezu Medium', () => {
  expect(googleLabelFont(false)).toEqual({ fontWeight: '500' });
});
