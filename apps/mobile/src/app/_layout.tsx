import { SplashScreen, Stack } from 'expo-router';
import { useEffect } from 'react';
import { StyleSheet, View } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { OfflineBar } from '@/connectivity/offlineBar/OfflineBar';
import { AppQueryProvider } from '@/query/AppQueryProvider';
import { ServicesProvider, useServices } from '@/services/ServicesContext';
import { navigationGuards } from '@/session/navigationGuards';
import { useSessionState } from '@/session/useSession';

void SplashScreen.preventAutoHideAsync();

export default function RootLayout() {
  return (
    <ServicesProvider>
      <AppQueryProvider>
        <View style={styles.root}>
          <OfflineBar />
          {/* Vlastní měření výřezů: pod lištou už obrazovky pod stavový řádek nezasahují a horní okraj nezdvojí. */}
          <SafeAreaProvider>
            <RootNavigator />
          </SafeAreaProvider>
        </View>
      </AppQueryProvider>
    </ServicesProvider>
  );
}

/**
 * Které části aplikace jsou dostupné, určuje stav přihlášení; přechody řeší chráněné trasy.
 * Každá skupina má vlastní `index`: nedostupná trasa přesměruje na první dostupnou skupinu
 * (`/(auth)`…), tedy na její index. Bez něj by start aplikace na `/` skončil „Unmatched Route“.
 */
function RootNavigator() {
  const { session } = useServices();
  const state = useSessionState();
  const guards = navigationGuards(state);

  useEffect(() => {
    void session.restore();
  }, [session]);

  useEffect(() => {
    if (state.status !== 'restoring') SplashScreen.hide();
  }, [state.status]);

  return (
    <Stack screenOptions={{ headerShown: false }}>
      <Stack.Protected guard={guards.signedOut}>
        <Stack.Screen name="(auth)" />
      </Stack.Protected>
      <Stack.Protected guard={guards.unreachable}>
        <Stack.Screen name="unreachable" />
      </Stack.Protected>
      <Stack.Protected guard={guards.missingPhone}>
        <Stack.Screen name="(completion)" />
      </Stack.Protected>
      <Stack.Protected guard={guards.ready}>
        <Stack.Screen name="(app)" />
      </Stack.Protected>
      {/* Storybook komponent jen ve vývojovém buildu; v produkci ho Metro z balíčku vyřadí. */}
      <Stack.Protected guard={__DEV__}>
        <Stack.Screen name="storybook" />
      </Stack.Protected>
    </Stack>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1 },
});
