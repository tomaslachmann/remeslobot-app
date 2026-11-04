import type { ComponentType } from 'react';

/** Vlastnosti komponenty s podobami: `state` vybere podobu a s ní i údaje, které podoba chce. */
export type StateProps<KindProps> = { [Kind in keyof KindProps]: { readonly state: Kind } & KindProps[Kind] }[keyof KindProps];

/** Registr podob: ke každé podobě komponenta, která ji vykreslí. */
export type StateKinds<KindProps> = { readonly [Kind in keyof KindProps]: ComponentType<KindProps[Kind]> };

/**
 * Komponenta, která podobu podle `state` vezme z registru (kapitola, řádek deníku, položka
 * ceníku). Sama se podle podoby nevětví; nová podoba = nový modul a záznam v registru.
 */
export function stateSwitch<KindProps>(kinds: StateKinds<KindProps>) {
  return function StateSwitch(props: StateProps<KindProps>) {
    const Kind = kinds[props.state] as ComponentType<StateProps<KindProps>>;

    return <Kind {...props} />;
  };
}
