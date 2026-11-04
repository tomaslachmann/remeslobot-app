import { expect, it } from 'vitest';
import { requestKey } from '../../api/idempotency/RequestKey';
import { fakeServer } from '../../testSupport/fakeServer';
import { codeCells } from '../../ui/controls/codeInput/codeCells';
import { phoneCodeParams, sentPhoneCode } from './phoneCodeParams';
import { requestPhoneCode } from './requestPhoneCode';

const sendCode = (codeLength: number) =>
  requestPhoneCode(
    fakeServer(() => ({ status: 202, body: { code_length: codeLength, expires_in: 600, resend_after: 60 } })).api,
    '603 118 427',
    requestKey(() => 'tap-1'),
  );

it.each([4, 6, 8])('obrazovka kódu vykreslí tolik políček, kolik číslic hlásí server (%i)', async (codeLength) => {
  const outcome = await sendCode(codeLength);
  if (outcome.status !== 'sent') throw new Error('Kód se neodeslal.');

  const sent = sentPhoneCode(phoneCodeParams(outcome));

  expect(sent).toEqual({ resendAfter: 60, codeLength });
  expect(codeCells('', sent?.codeLength ?? 0, true)).toHaveLength(codeLength);
});

it.each([
  ['bez parametrů', {}],
  ['bez délky kódu', { resendAfter: '60' }],
  ['s nulovou délkou', { resendAfter: '60', codeLength: '0' }],
  ['s neceločíselnou délkou', { resendAfter: '60', codeLength: '4.5' }],
  ['s délkou, která není číslo', { resendAfter: '60', codeLength: 'šest' }],
])('routa %s nemá podle čeho vykreslit políčka', (_name, params) => {
  expect(sentPhoneCode(params)).toBeUndefined();
});

it('neplatný odstup pro nové poslání znamená poslat hned', () => {
  expect(sentPhoneCode({ resendAfter: 'za chvíli', codeLength: '6' })).toEqual({ resendAfter: 0, codeLength: 6 });
});
