// Text dat jen ze znaků, které písma z repa mají (#2286). PDF/A-3b znak bez tvaru v písmu nepovolí, takže by jediná fajfka
// nebo emotikona zastavila celý dokument. Technická úprava znaků (Unicode), ne práce s jazykem.

// Znaky písma Plus Jakarta Sans; druhé písmo si je od něj půjčí. Po výměně písma je nutné rozsahy přepsat, hlídá je
// `PaperTemplateTest`.
#let covered = (
  "\u{20}-\u{7E}\u{A0}-\u{AC}\u{AE}-\u{148}\u{14A}-\u{17E}\u{18F}\u{192}\u{1A0}-\u{1A1}"
  + "\u{1AF}-\u{1B0}\u{1C4}-\u{1CC}\u{1E6}-\u{1E7}\u{1EA}-\u{1EB}\u{1FA}-\u{21B}\u{22A}-\u{22D}"
  + "\u{230}-\u{233}\u{237}\u{259}\u{2C6}-\u{2C7}\u{2D8}-\u{2DD}\u{394}\u{3A9}\u{3C0}\u{E3F}"
  + "\u{1E08}-\u{1E09}\u{1E0C}-\u{1E0F}\u{1E14}-\u{1E17}\u{1E1C}-\u{1E1D}\u{1E20}-\u{1E21}"
  + "\u{1E24}-\u{1E25}\u{1E2A}-\u{1E2B}\u{1E2E}-\u{1E2F}\u{1E36}-\u{1E37}\u{1E3A}-\u{1E3B}"
  + "\u{1E42}-\u{1E49}\u{1E4C}-\u{1E53}\u{1E5A}-\u{1E5B}\u{1E5E}-\u{1E69}\u{1E6C}-\u{1E6F}"
  + "\u{1E78}-\u{1E7B}\u{1E80}-\u{1E85}\u{1E8E}-\u{1E8F}\u{1E92}-\u{1E93}\u{1E97}\u{1E9E}"
  + "\u{1EA0}-\u{1EF9}\u{2010}\u{2012}-\u{2015}\u{2018}-\u{201A}\u{201C}-\u{201E}\u{2020}-\u{2022}"
  + "\u{2026}\u{2030}\u{2032}-\u{2033}\u{2039}-\u{203A}\u{2044}\u{2070}\u{2074}-\u{207E}"
  + "\u{2080}-\u{208E}\u{20A1}\u{20A3}-\u{20A4}\u{20A6}-\u{20AE}\u{20B1}-\u{20B5}\u{20B8}-\u{20BA}"
  + "\u{20BC}-\u{20BF}\u{2113}\u{2116}\u{2122}\u{2126}\u{212E}\u{2153}-\u{2154}\u{215B}-\u{215E}"
  + "\u{2190}-\u{2199}\u{21A9}-\u{21AA}\u{21B0}-\u{21B3}\u{2202}\u{2205}-\u{2206}\u{220F}"
  + "\u{2211}-\u{2212}\u{2215}\u{2219}-\u{221A}\u{221E}\u{222B}\u{2248}\u{2260}\u{2264}-\u{2265}"
  + "\u{25A0}-\u{25A1}\u{25B2}-\u{25B3}\u{25B6}-\u{25B7}\u{25BC}-\u{25BD}\u{25C0}-\u{25C1}"
  + "\u{25C6}-\u{25C7}\u{25CA}-\u{25CB}\u{25CF}\u{2605}-\u{2606}\u{2B0E}\u{2B10}\u{FB01}-\u{FB02}"
)

// Zaškrtávátka, která písmo nemá, mají v něm podobný znak se stejným významem.
#let lookalikes = (
  (regex("[\u{2610}\u{25FB}\u{25FD}\u{2B1C}]"), "\u{25A1}"),
  (regex("[\u{2611}\u{2705}\u{2713}\u{2714}]"), "\u{221A}"),
  (regex("[\u{2612}\u{274C}\u{2715}-\u{2718}]"), "\u{D7}"),
  ("\u{2011}", "-"),
  ("\u{202F}", "\u{A0}"),
  (regex("[\t\u{1680}\u{2000}-\u{200A}\u{205F}\u{3000}]"), " "),
  (regex("[\u{2028}\u{2029}]"), "\n"),
)

// Neviditelné znaky, samostatná diakritika (po složení do NFC) a odstíny emotikon.
#let invisible = regex("[\\p{Cf}\\p{M}\u{1F3FB}-\u{1F3FF}]|[\\p{Cc}&&[^\n]]")
#let uncovered = regex("[^\n" + covered + "]")

// Hodnota z `data.json` i s vnořenými poli; znak, který vytisknout nejde, nahradí viditelný otazník.
#let printable(value) = if type(value) == str {
  let text = lookalikes.fold(value.normalize(), (text, pair) => text.replace(..pair))
  text.replace(invisible, "").replace(uncovered, "?")
} else if type(value) == array {
  value.map(printable)
} else if type(value) == dictionary {
  value.pairs().map(((key, inner)) => (key, printable(inner))).to-dict()
} else { value }
