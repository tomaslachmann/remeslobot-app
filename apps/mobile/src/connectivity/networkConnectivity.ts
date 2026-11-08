import { addNetworkStateListener, getNetworkStateAsync, type NetworkState } from 'expo-network';
import { AppState } from 'react-native';

/** Šev stavu připojení: `subscribe` hlásí změny a vrací odhlášení. V testech ho nahradí falešný. */
export type Connectivity = {
  subscribe: (onChange: (online: boolean) => void) => () => void;
};

/**
 * Bez signálu je jen výslovné „internet nedostupný“. `isConnected` se nepoužívá: na Androidu je
 * `false` i u neznámého typu sítě, která funguje. Co systém neví, lištu nerozsvítí.
 */
const isOnline = ({ isInternetReachable }: NetworkState) => isInternetReachable !== false;

/**
 * Stav sítě z telefonu (`expo-network`). Než se první stav přečte, platí, že je aplikace online.
 * V pozadí události nechodí, po návratu do aplikace se proto stav přečte znovu.
 */
export const networkConnectivity: Connectivity = {
  subscribe(onChange) {
    // Každé čtení i událost dostane pořadí; čtení, které mezitím předběhlo něco novějšího, se zahodí.
    let latest = 0;
    const read = () => {
      const order = ++latest;
      getNetworkStateAsync().then(
        (state) => {
          if (order === latest) onChange(isOnline(state));
        },
        () => undefined,
      );
    };
    const network = addNetworkStateListener((state) => {
      latest++;
      onChange(isOnline(state));
    });
    const app = AppState.addEventListener('change', (status) => {
      if (status === 'active') read();
    });
    read();

    return () => {
      latest++;
      network.remove();
      app.remove();
    };
  },
};
