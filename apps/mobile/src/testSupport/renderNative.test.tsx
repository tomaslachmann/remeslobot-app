import { Pressable, Text, View } from 'react-native';
import { afterEach, expect, it, vi } from 'vitest';
import { buttonNamed, byLabel, renderNative, tap, unmountAll } from './renderNative';

vi.mock('react-native', async () => (await import('./nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('čtečka se nedostane dovnitř prvku `accessible`: tlačítko v něm nenajde, prvek sám ano', async () => {
  const screen = await renderNative(
    <Pressable accessible accessibilityRole="link" accessibilityLabel="15:07, Odeslala nabídku" onPress={vi.fn()}>
      <Pressable accessibilityRole="button" accessibilityLabel="Vrátit" onPress={vi.fn()}>
        <Text>Vrátit</Text>
      </Pressable>
    </Pressable>,
  );

  expect(byLabel(screen, '15:07, Odeslala nabídku')).toBeDefined();
  expect(byLabel(screen, 'Vrátit')).toBeUndefined();
});

it('ťuknutí na prvek, na který prst nedosáhne (`pointerEvents="none"`), je chyba testu', async () => {
  const onPress = vi.fn();
  const screen = await renderNative(
    <View pointerEvents="none">
      <Pressable accessibilityRole="button" accessibilityLabel="Pod září" onPress={onPress} />
    </View>,
  );

  await expect(tap(byLabel(screen, 'Pod září'))).rejects.toThrow();
  expect(buttonNamed(screen, 'Pod září')).toBeUndefined();
  expect(onPress).not.toHaveBeenCalled();
});
