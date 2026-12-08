# Identidade visual BarberVix

Produto **BarberVix**, por **Vixforge Softwares**. A identidade abaixo é o visual padrão de toda
barbearia até ela personalizar a própria marca (logo, nome de exibição, cor principal).

## Cores da identidade (fixas)

| Nome | Hex | Uso |
|---|---|---|
| Preto | `#0E0B0A` | fundo do login, tema escuro |
| Creme | `#F5E9D3` | texto sobre preto, base dos neutros quentes |
| Bordô | `#8B1E2D` | **cor principal padrão** (`BrandPalette::DEFAULT_COLOR`) |
| Cobre | `#B87333` | acento do produto (crédito, detalhes) |

Faixa decorativa "poste de barbearia": listras diagonais bordô/creme (`.barber-stripes`).

## Neutros da interface

| Token | Claro | Escuro |
|---|---|---|
| `--bg` | `#F8F4EC` | `#0E0B0A` |
| `--surface` | `#FFFDF9` | `#1A1613` (= `BrandPalette::DARK_SURFACE`) |
| `--surface-2` | `#F1EBDF` | `#241E1A` |
| `--line` | `#E6DDCC` | `#342B25` |
| `--ink` | `#1A1512` | `#F3E9D8` |
| `--muted` | `#6B6156` | `#B3A795` |

## Cor da barbearia (personalizável)

A barbearia escolhe uma cor; o **servidor** calcula a paleta (`base`, `on_base`, `hover`,
`text_light`, `text_dark`, `soft_light`, `soft_dark`) garantindo contraste WCAG AA (4,5:1) para
texto em botões e para a cor usada como texto em fundo claro e escuro. Se a cor escolhida não
atinge o contraste, o tom do botão é ajustado o mínimo necessário e a tela de Marca avisa.
Web, PWA, painel de TV e o futuro Android recebem a mesma paleta.

## Tipografia

- Títulos: **Roboto Slab** (serifada, ecoando o logo).
- Texto: **Inter**.
- Ambas servidas pelo próprio app (sem Google Fonts: nenhum IP de usuário vai para terceiros).

## Arquivos de marca

- `web/public/favicon.svg`: ícone simplificado (V creme sobre preto, aro bordô, traços cobre).
- `web/public/brand/barbervix-logo.png`: **logo oficial: colocar o arquivo aqui.** Enquanto não
  existir, a interface mostra "BarberVix" em texto nas cores da identidade.

## Crédito

"BarberVix · por Vixforge Softwares": discreto, no login, no rodapé do menu e no `<meta name="author">`.
A marca da barbearia é sempre a principal.
