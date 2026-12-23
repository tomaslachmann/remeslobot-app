// Nadpis (`HeadingBlock`): drží se s tím, co po něm následuje, nezůstane sám na konci strany.
#import "../parts/theme.typ": *

#let sizes = (17pt, 13.5pt, 11.5pt)

#let render(slots, images) = {
  v(gutter, weak: true)
  block(sticky: true, text(
    font: display-font,
    weight: 800,
    size: sizes.at(slots.level - 1),
    layout(region => as-written(slots.text, width: region.width)),
  ))
}
