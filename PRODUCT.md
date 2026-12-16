# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Pessoas comuns no Brasil que querem organizar o dinheiro pessoal sem planilha, no celular e no computador. O trabalho delas: registrar receitas e despesas, acompanhar a fatura de cada cartão (fechamento e vencimento), lançar parcelas e contas fixas, ver mês a mês para onde o dinheiro vai e, no Premium, acompanhar a carteira de investimentos.

O alvo é o público em geral. Por enquanto, o uso é só do Lucas (dono) e de pessoas próximas.

## Product Purpose

Juntar num lugar só o controle do dia a dia (contas, cartões, faturas, lançamentos e recorrentes) e a carteira de investimentos, com um plano grátis que já resolve o básico. Sucesso: a pessoa larga a planilha e entende para onde vai o dinheiro e como está o patrimônio.

## Positioning

Controle financeiro pessoal e carteira de investimentos de todas as classes (ações, FIIs, ETFs, ETFs internacionais, BDRs, Stocks em dólar, cripto e renda fixa, com proventos automáticos e metas por classe) no mesmo app, em português e em reais. As cotações foram pensadas para caber no plano grátis da fonte de dados (brapi.dev).

## Operating Context

- Uso rápido no celular, para lançar um gasto na hora, e no computador para conferir faturas, desempenho e a carteira.
- A pessoa costuma comparar com a fatura do banco, com o extrato e com a carteira de outros sites de investimento (o Lucas usa o Investidor10).
- Há um painel de admin para o dono: usuários, planos e suspensões, sem acesso aos dados financeiros.

## Capabilities and Constraints

- Planos **Gratuito** e **Premium**. O Gratuito tem limites (contas, cartões, recorrentes, parcelas, histórico). O Premium libera tudo e os Investimentos. Em aberto: o preço do Premium (o valor que aparece hoje no site é fictício) e as vantagens reais dele. A cobrança ainda não existe: o admin muda o plano.
- Funciona como site (web) e precisa funcionar bem no celular.
- Tudo em português do Brasil, valores em reais (Stocks mostrados em US$ e convertidos pelo dólar do dia).
- Tema claro e escuro. Movimento reduzido respeitado.
- Termos do produto: Contas, Cartões, Fatura, Lançamentos, Recorrentes, Desempenho, Investimentos, Carteira, Proventos, Assinatura.
- A **página inicial** é demonstrativa e informativa: os planos não têm botão e o Premium aparece com o selo **"Sem limites"**, sem preço. A única ação é criar conta ou entrar.
- Planejado: uma aba de **sugestões e reclamações** no site.
- Fora do escopo: conteúdos de educação financeira (eram a ideia inicial, mas são complexos demais para uma aba do site), cobrança pelo Mercado Pago, moedas, cupons e recompensas.
- Em aberto: logo novo e o jeito de falar (tom de voz) da marca.

## Brand Commitments

- Nome **EducaDin**. É a marca; não promete educação financeira.
- Cor da marca: o dourado atual.
- O Lucas quer um logo melhor que o atual e definir melhor o tom de voz. Até lá, manter o logo e os textos de hoje.

## Evidence on Hand

- Perfis de demonstração gerados pelos seeders (`RichTestProfileSeeder` e `InvestmentDemoSeeder`, conta `test@example.com`). Os números da carteira de demonstração e a prévia da página inicial são **ilustrativos**.
- Não há depoimentos, números de usuários, imprensa ou estudos de caso. Não inventar nenhum.

## Product Principles

1. Grátis de verdade: o plano Gratuito resolve o controle do dia a dia; o Premium soma, não tira.
2. Simples antes de completo: lançar um gasto no celular tem de ser rápido.
3. Números confiáveis: valores, faturas e cotações batem com a fonte (fatura, extrato, corretora), e o que for estimado é dito como estimado.
4. Um lugar só: dia a dia e investimentos juntos, sem a pessoa precisar de outra planilha ou outro app.
