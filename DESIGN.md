---
name: EducaDin
description: Controle financeiro pessoal e carteira de investimentos, em português e em reais.
colors:
  dourado-educadin: "#f2a900"
  dourado-claro: "#fabd1f"
  dourado-tinta: "#8a5a00"
  grafite-fundo: "#111111"
  grafite-cartao: "#1b1b1b"
  grafite-cartao-2: "#242424"
  grafite-linha: "#2a2a2a"
  grafite-texto: "#ededed"
  grafite-texto-2: "#a1a1aa"
  cinza-fundo-claro: "#f4f4f5"
  cinza-linha-claro: "#e4e4e7"
  cinza-texto-claro: "#18181b"
  papel: "#f6f4ef"
  papel-linha: "#e3ded2"
  tinta: "#17150f"
  tinta-2: "#625d52"
  ganho: "#34d399"
  ganho-claro: "#0b7a52"
  perda: "#f87171"
  perda-claro: "#b42318"
typography:
  display:
    fontFamily: "Manrope, ui-sans-serif, system-ui, sans-serif"
    fontSize: "3.75rem"
    fontWeight: 800
    lineHeight: 1.05
    letterSpacing: "-0.025em"
  headline:
    fontFamily: "Manrope, ui-sans-serif, system-ui, sans-serif"
    fontSize: "28px"
    fontWeight: 800
    lineHeight: 1.2
    letterSpacing: "-0.025em"
  title:
    fontFamily: "Manrope, ui-sans-serif, system-ui, sans-serif"
    fontSize: "15px"
    fontWeight: 700
    lineHeight: 1.4
  body:
    fontFamily: "Manrope, ui-sans-serif, system-ui, sans-serif"
    fontSize: "14px"
    fontWeight: 400
    lineHeight: 1.5
  label:
    fontFamily: "Manrope, ui-sans-serif, system-ui, sans-serif"
    fontSize: "11px"
    fontWeight: 500
    lineHeight: 1.4
rounded:
  sm: "6px"
  md: "8px"
  lg: "12px"
  xl: "16px"
  full: "9999px"
spacing:
  xs: "8px"
  sm: "12px"
  md: "16px"
  lg: "20px"
components:
  card:
    backgroundColor: "{colors.grafite-cartao}"
    textColor: "{colors.grafite-texto}"
    rounded: "{rounded.xl}"
    padding: "16px"
  button-primary:
    backgroundColor: "{colors.dourado-educadin}"
    textColor: "{colors.tinta}"
    rounded: "{rounded.lg}"
    padding: "10px 20px"
  button-primary-hover:
    backgroundColor: "{colors.dourado-claro}"
  button-ghost:
    backgroundColor: "transparent"
    textColor: "{colors.grafite-texto}"
    rounded: "{rounded.lg}"
    padding: "10px 20px"
  button-ghost-hover:
    backgroundColor: "{colors.grafite-cartao-2}"
  nav-item:
    textColor: "{colors.grafite-texto}"
    rounded: "{rounded.lg}"
    padding: "8px 12px"
  nav-item-active:
    backgroundColor: "{colors.grafite-cartao}"
    textColor: "{colors.dourado-educadin}"
  chip:
    textColor: "{colors.grafite-texto}"
    rounded: "{rounded.full}"
    padding: "6px 12px"
  tooltip:
    backgroundColor: "{colors.grafite-cartao-2}"
    textColor: "{colors.grafite-texto}"
    rounded: "{rounded.md}"
    padding: "8px 12px"
---

# Design System: EducaDin

## Overview

**Creative North Star: "O caderno de contas organizado"**

O EducaDin é o caderno de contas de quem resolveu largar a planilha: sóbrio, preciso e sem nada sobrando. Cada tela mostra números que a pessoa vai comparar com a fatura do banco, o extrato ou a corretora, então a clareza dos valores vem antes de qualquer enfeite. A interface fica quieta e deixa os números falarem; o dourado aparece como um marcador de caneta, não como pintura de parede.

São dois ambientes com a mesma gramática. O **sistema** (painel, contas, cartões, desempenho, investimentos, admin) usa a paleta grafite neutra, sem tom amarelado, para o dourado só aparecer no que importa. O **site público** e as telas de acesso usam papel e tinta quentes, mais acolhedores para quem ainda está conhecendo. Os dois têm tema claro e escuro, e o escuro é o padrão.

**Key Characteristics:**
- Grafite neutro no sistema, papel quente no site; o dourado é o único acento.
- Números em fonte tabular, com verde para ganho e vermelho para perda.
- Cartões com cantos de 16px, borda fina e elevação leve.
- Títulos em Manrope extrabold, compactos; o resto em Manrope normal, pequeno e legível.
- Movimento curto (150 a 240 ms) e desligado para quem pede menos movimento.

## Colors

Uma paleta quase monocromática, em que o dourado marca o que é da marca ou o que está ativo, e o verde e o vermelho só dizem se o dinheiro subiu ou caiu.

### Primary
- **Dourado EducaDin** (#f2a900): logo, botão principal, item ativo do menu (bolinha e texto), barras e fatias de destaque nos gráficos, mês atual nos gráficos. Texto escuro em cima (#17150f), nunca branco.
- **Dourado claro** (#fabd1f): hover do botão principal e texto dourado no tema escuro.
- **Dourado tinta** (#8a5a00): texto dourado no tema claro, onde o #f2a900 não tem contraste.

### Neutral
- **Grafite** (sistema, escuro): fundo #111111, cartão #1b1b1b, cartão de segundo nível e hover #242424, linha #2a2a2a, texto #ededed, texto secundário #a1a1aa.
- **Cinza** (sistema, claro): fundo #f4f4f5, cartão #ffffff, linha #e4e4e7, texto #18181b.
- **Papel e tinta** (site público): papel #f6f4ef, linha #e3ded2, tinta #17150f, tinta secundária #625d52 (no escuro, papel #0e0e0c e cartão #171714).

### Estados
- **Ganho** (#34d399 no escuro, #0b7a52 no claro) e **Perda** (#f87171 no escuro, #b42318 no claro): só para valores e variações, nunca para decorar.
- Gráficos de categorias e de classes de ativo usam uma paleta categórica própria (`Performance::PALETTE`, `AssetType::color()`), sempre começando pelo dourado.

### Named Rules
**The Dourado Raro Rule.** O dourado marca a marca, o principal e o ativo. Se mais de um ou dois elementos dourados disputam a mesma área, um deles está sobrando.

**The Sem Cor Fixa Rule.** Toda cor vem das variáveis do tema (`bg-surface`, `text-ink`, `text-muted`, `border-line`, `bg-brand`, `text-pos`, `text-neg`). Uma cor escrita direto no código quebra o tema claro, o escuro ou os dois.

## Typography

**Display, Body e Label:** Manrope (`--font-brand`), com reserva em ui-sans-serif e system-ui. Geométrica e firme nos títulos em peso 800 e com letras apertadas; neutra e legível no corpo. A Instrument Sans (`--font-sans`) é só a fonte padrão herdada do Flux.

### Hierarchy
- **Display** (800, 2.5rem no celular a 3.75rem, altura 1.05, letras -0.025em): só o título principal da página inicial.
- **Headline** (800, 24px no celular e 28px a partir de 640px, letras -0.025em): título de cada página do sistema.
- **Title** (700, 15px): título dos cartões ("Evolução do patrimônio", "Proventos por mês").
- **Body** (400 a 600, 13 a 14px): textos, linhas de tabela, listas.
- **Label** (500, 10 a 12px, cor secundária): eixos dos gráficos, legendas, rótulos de campos e dicas.

**The Número Tabular Rule.** Todo valor em dinheiro, percentual ou quantidade usa números tabulares (`tabular-nums`), para as colunas alinharem.

## Layout

- O sistema tem menu lateral fixo no computador e menu recolhido no celular. O conteúdo ocupa a largura disponível, em coluna com 16px entre os blocos.
- Grades de cartões em 1 coluna no celular e 2 ou 3 colunas a partir de 1024px. Ex.: a rosca e os proventos ficam na proporção 1:2.
- Pontos de quebra do Tailwind: 640px (sm), 768px (md) e 1024px (lg). Tudo precisa funcionar a partir de 360px de largura.
- Ritmo de espaçamento: 8, 12, 16 e 20px. Os cartões usam 16px por dentro (20px nos maiores).
- Gráficos em HTML ocupam a largura do cartão; os rótulos ficam presos na coluna da barra e nunca empurram o layout.

## Elevation & Depth

Decisão do Lucas (15/12/2026): **cartões levemente elevados**. Hoje o sistema é plano, com camadas de tom (fundo → cartão → cartão de segundo nível) e borda fina de 1px. Ao redesenhar, os cartões ganham uma sombra ambiente bem baixa, sem perder a borda. O que flutua (balões, menus, listas de autocompletar, modais) tem sombra maior.

**Pendente no código:** na página inicial, os cartões de Segurança e Planos já usam a variável `--site-shadow-card` (e a prévia usa `--site-shadow-float`); os cartões do sistema ainda estão planos (só borda). Falta aplicar a sombra `card-rest` (por exemplo, numa variável `--site-shadow-card` em `:root` e `.dark` e numa classe usada por todos os cartões).

### Shadow Vocabulary
- **card-rest, tema claro** (`0 1px 2px rgb(23 21 15 / 0.05), 0 4px 12px -2px rgb(23 21 15 / 0.06)`): cartões em repouso. A cor é a tinta do tema, não preto puro, para a sombra não ficar suja no papel e no cinza.
- **card-rest, tema escuro** (`inset 0 1px 0 rgb(255 255 255 / 0.03), 0 1px 2px rgb(0 0 0 / 0.30), 0 4px 14px -4px rgb(0 0 0 / 0.45)`): cartões em repouso. No escuro a sombra quase não aparece, então um fio de luz de 3% na borda de cima ajuda a separar o cartão do fundo.
- **float** (sombra `shadow-lg` do Tailwind): balões dos gráficos, autocompletar e menus que abrem.
- **modal** (sombra `shadow-xl` do Tailwind): modais do Flux.

**The Sombra Sussurro Rule.** A sombra de um cartão nunca deve ser notada antes do conteúdo. Se ela aparece de longe, está forte demais.

## Shapes

- Cartões e painéis com cantos generosos (16px).
- Botões, itens do menu, linhas da tabela e campos com 12px. Balões e campos menores com 8px.
- Pílulas totalmente redondas para filtros (chips), marcadores de rentabilidade e bolinhas de legenda.
- Bordas de 1px na cor da linha. A linha do zero nos gráficos é tracejada quando há valores negativos.
- Barras dos gráficos com topo arredondado.

## Components

### Cartão
O bloco de tudo: fundo do cartão, borda de 1px na cor da linha, cantos de 16px e 16px por dentro. O título vem em 15px negrito, com as ações (seletores, "Editar metas") à direita. Entra com a animação `t-fade`.

### Botões
- **Principal** (Flux `variant="primary"` ou `.site-btn-primary`): fundo dourado e texto escuro; hover no dourado claro; ao clicar, desce 1px.
- **Fantasma** (`variant="ghost"` ou `.site-btn-ghost`): sem fundo, com borda da linha no site; hover no cartão de segundo nível.
- **Pequenos** (`size="xs"` ou `size="sm"`): ações dentro dos cartões.
- Todos com transição de 180 ms nas cores, e foco pelo teclado imediato.

### Menu lateral (`.app-nav`)
Itens com cantos de 12px, 8×12px por dentro e texto em 14px semibold. Hover no cartão de segundo nível. O item ativo tem fundo de cartão, texto em dourado e uma bolinha dourada à esquerda.

### Chips e alternadores (`x-switcher`)
Pílulas com borda, para trocar de conta ou de filtro. A ativa tem fundo de cartão, texto dourado e sombra pequena.

### Tabelas e linhas clicáveis (`.app-row`)
Linhas com divisória fina. A linha inteira é clicável e fica no tom do cartão de segundo nível no hover, com os cantos arredondados.

### Campos
Inputs e selects do Flux no tom do tema. Dinheiro sempre pelo `<x-money-input>` (prefixo R$ ou US$, vírgula decimal). Erros em vermelho logo abaixo do campo.

### Gráficos (componente de assinatura)
- Barras em HTML com o mesmo grid: eixo à esquerda em 11px secundário, linhas de referência na cor da linha e balão ao passar o mouse.
- Roscas em SVG com a animação `t-donut`.
- **Evolução do patrimônio:** valor aplicado em dourado cheio e ganho em dourado a 35%.
- **Proventos:** mês atual cheio, meses passados a 60%, e "a receber" com dourado a 25% e borda tracejada.
- **Rosca dupla da meta:** o atual por fora e a meta por dentro, mais fina e a 60%.

### Esqueletos (`x-skeleton-overlay`, `.t-skel`)
Blocos no tom do cartão com brilho passando, no lugar do conteúdo enquanto a página carrega (`wire:init="load"`).

## Do's and Don'ts

### Do:
- **Do** usar as variáveis do tema para toda cor e conferir no tema claro e no escuro.
- **Do** escrever valores em centavos no código e mostrá-los com `Money::format` ou `Money::compact`, sempre com números tabulares.
- **Do** usar verde e vermelho só para ganho e perda, e "na meta" ou "sem meta" em cinza.
- **Do** manter cantos de 16px nos cartões e 12px em botões e itens do menu.
- **Do** dar a todo gráfico eixo legível, balão com o valor exato e versão para celular.
- **Do** respeitar `prefers-reduced-motion` (as animações `t-*` e as transições já fazem isso).

### Don't:
- **Don't** usar dourado em grandes áreas de fundo ou em mais de um ou dois destaques por bloco.
- **Don't** pôr texto branco em cima do dourado.
- **Don't** misturar os tons quentes do site público (papel e tinta) dentro do sistema grafite.
- **Don't** usar componentes do Flux Pro.
- **Don't** deixar a sombra de um cartão aparecer mais que o conteúdo.
- **Don't** inventar números, depoimentos ou selos: o que é demonstração é marcado como ilustrativo.
