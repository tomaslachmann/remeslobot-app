import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { MemoryNote } from './MemoryNote';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('paměť ukáže větu a pod ní vždy původ; čtečka je přečte spolu', async () => {
  const note = await renderNative(<MemoryNote text="Zvonit dvakrát, mají psa." origin="řekl jsi 12. 3. 2024" />);

  expect(textsOf(note)).toEqual(['Zvonit dvakrát, mají psa.', 'řekl jsi 12. 3. 2024']);
  expect(readableOf(note).map((node) => node.props.accessibilityLabel)).toEqual(['Zvonit dvakrát, mají psa. řekl jsi 12. 3. 2024']);
});
