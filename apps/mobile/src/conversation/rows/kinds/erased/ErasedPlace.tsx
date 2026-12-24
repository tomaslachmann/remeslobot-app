import { View } from 'react-native';
import { conversationTexts } from '@/conversation/conversationTexts';
import { Widget } from '@/ui/conversation/widget/Widget';

/** Smazané místo: tichá věta, na kterou nejde ťuknout; čtečka ji přečte jako jeden celek. */
export function ErasedPlace() {
  return (
    <View accessible accessibilityLabel={conversationTexts.erased}>
      <Widget kind="quiet" content={{ text: conversationTexts.erased }} />
    </View>
  );
}
