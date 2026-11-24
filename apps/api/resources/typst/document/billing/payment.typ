// Blok platby dole u částky (design sekce 19, rozhodnutí zakladatele k #272): vlevo QR Platba,
// vpravo součty (`sums`), částka k úhradě s popiskem typu dokladu (`payment.label`) a poznámky dokladu. QR je SVG z PHP (`QrImage`); doklad bez QR
// (hotovost, dobropis) má jen částku. Poznámky (neplátce, § 92e) se zalomí ve svém sloupci.
#import "../parts/theme.typ": *

#let qr-width = 264pt

#let qr-box(svg) = block(
  width: qr-width,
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

#let amount(data) = text(font: display-font, weight: 800, size: 34pt, tracking: -0.02em, data.payment.payable)

// Vpravo součty, popisek a částka k úhradě a poznámky. Když se částka vedle QR nevejde s mezerou (od zhruba
// milionu), jde celý blok pod rámeček QR na celou šířku: částka QR nikdy nepřekryje (review #1469).
#let payment(data, sums: none) = layout(region => {
  let total = {
    sums
    text(size: 11pt, fill: muted, data.payment.label)
    v(8pt, weak: true)
    amount(data)
    for notice in data.notices {
      v(6pt, weak: true)
      text(size: 10pt, fill: muted, as-written(notice))
    }
  }
  if data.qr == none {
    align(right, total)
  } else if measure(amount(data)).width <= region.width - qr-width - gutter {
    grid(
      columns: (auto, 1fr),
      column-gutter: gutter,
      align: (left + bottom, right + bottom),
      qr-box(data.qr),
      total,
    )
  } else {
    qr-box(data.qr)
    v(12pt)
    align(right, total)
  }
})
