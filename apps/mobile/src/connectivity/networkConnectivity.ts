import { addNetworkStateListener, getNetworkStateAsync, type NetworkState } from 'expo-network';

/** Šev stavu připojení: `subscribe` hlásí změny a vrací odhlášení. V testech ho nahradí falešný. */
export type Connectivity = {
  subscribe: (onChange: (online: boolean) => void) => () => void;
};

/**
 * Bez signálu je jen výslovné „internet nedostupný“. `isConnected` se nepoužívá: na Androidu je
 * `false` i u neznámého typu sítě, která funguje. Co systém neví, lištu nerozsvítí.
 */
const isOnline = ({ isInternetReachable }: NetworkState) => isInternetReachable !== false;

/** Stav sítě z telefonu (`expo-network`). Než se první stav přečte, platí, že je aplikace online. */
export const networkConnectivity: Connectivity = {
  subscribe(onChange) {
    // Čtení stavu je pomalejší než první událost a nesmí ji přepsat starší hodnotou.
    let settled = false;
    const subscription = addNetworkStateListener((state) => {
      settled = true;
      onChange(isOnline(state));
    });
    getNetworkStateAsync().then(
      (state) => {
        if (!settled) onChange(isOnline(state));
      },
      () => undefined,
    );

    return () => {
      settled = true;
      subscription.remove();
    };
  },
};
