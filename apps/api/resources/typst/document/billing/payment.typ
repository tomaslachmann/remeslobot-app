// Blok platby dole u částky (design sekce 19, rozhodnutí zakladatele k #272): vlevo QR Platba,
// vpravo součty (`sums`), „Celkem k úhradě“ a poznámky dokladu. QR je SVG z PHP (`QrImage`); doklad bez QR
// (hotovost, dobropis) má jen částku. Poznámky (neplátce, § 92e) se zalomí ve svém sloupci.
#import "../parts/theme.typ": *

#let qr-box(svg) = block(
  width: 264pt,
  inset: 12pt,
  radius: 12pt,
  stroke: 0.75pt + border,
  grid(
    columns: (104pt, 1fr),
    column-gutter: 12pt,
    align: horizon,
    image(bytes(svg), format: "svg", width: 104pt),
    {
      text(size: 12pt, weight: 700)[QR Platba]
      linebreak()
      text(size: 10pt, fill: muted)[Naskenujte v aplikaci banky, údaje se vyplní samy.]
    },
  ),
)

#let payment(data, sums: none) = grid(
  columns: (auto, 1fr),
  column-gutter: gutter,
  align: (left + bottom, right + bottom),
  if data.qr != none { qr-box(data.qr) },
  {
    sums
    text(size: 11pt, fill: muted)[Celkem k úhradě]
    v(8pt, weak: true)
    text(font: display-font, weight: 800, size: 34pt, tracking: -0.02em, data.payment.payable)
    for notice in data.notices {
      v(6pt, weak: true)
      text(size: 10pt, fill: muted, notice)
    }
  },
)
