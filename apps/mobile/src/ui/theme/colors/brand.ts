import { fillColor, lineColor, textColor } from './roles';

/**
 * Barvy cizích značek, jen tam, kde je jejich pravidla předepisují. Nejsou to naše role:
 * bere je jen tlačítko té značky, nikde jinde se nepoužijí.
 */
export const brandColors = {
  /**
   * „Sign in with Google“, světlé téma (Google Identity, Sign in with Google branding
   * guidelines): výplň #FFFFFF, okraj #747775 1 px uvnitř, text #1F1F1F.
   */
  google: { fill: fillColor('#ffffff'), line: lineColor('#747775'), text: textColor('#1f1f1f') },
} as const;
