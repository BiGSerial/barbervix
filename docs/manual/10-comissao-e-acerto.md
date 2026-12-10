# 10. Comissão, conta do profissional e acerto

[← Manual](README.md) · Entregas 1.8, 1.14 e 1.15

## Regras de comissão (gerência)

Em **Configurações › Regras de comissão**, crie regras por percentual ou por valor fixo. A regra pode
valer para a barbearia toda, uma unidade, um profissional ou um serviço, com data de início.

![Regras de comissão](img/10-regras.png)

- Vale a **regra mais específica**, nesta ordem:
  1. profissional + serviço;
  2. profissional;
  3. serviço;
  4. unidade;
  5. barbearia toda.
- Regras não se editam. Para mudar o percentual, crie uma regra nova com nova data. A anterior é
  encerrada sozinha.
- A base é o **valor líquido** do serviço: com desconto e com a parte do desconto geral, sem o
  acréscimo. Cortesia gera comissão zero.

## Previsto e liberado

- **Previsto:** a comanda foi paga, mas o caixa ainda está aberto.
- **Liberado:** o caixa foi fechado e conferido. Só a comissão liberada entra no acerto.

A tela **Comissões** mostra os totais do período, os acertos, a conta da equipe e cada serviço com a
regra aplicada.

![Comissões](img/10-comissoes.png)

## Conta do profissional: vales, bônus e consumo

O que muda o rendimento do profissional é **registrado no dia em que acontece**, e não na hora do
acerto:

- **Vale/adiantamento** ou **bônus:** botão **Registrar vale ou bônus**, com valor, como foi pago
  (só registro), descrição e data.
- **Consumo de produtos:** refrigerante, água, pomada que o profissional pegou da loja. Pode ser
  lançado pela recepção ou pelo próprio profissional, com o **preço para a equipe**
  ([cap. 12](12-produtos-e-estoque.md)).

![Registrar vale](img/10-vale.png)

Tudo fica **em aberto** na conta e entra no próximo acerto.

## Acerto e recibo (gerência)

Toque em **Pagar profissional** (no topo de Comissões, ao lado do nome de cada profissional ou em
**Início → Rotina**). São três passos:
1. **Quem vai receber:** escolha o profissional e até que dia pagar.
2. **Confira o valor:** o valor a pagar aparece em destaque, com a conta feita: comissão dos
   atendimentos, bônus, vales já adiantados e produtos que ele pegou da loja.
3. **Como você pagou:** Pix, dinheiro, transferência ou outra (só registro) e a data.

Toque em **Gerar recibo**. No fim, **Baixar PDF para imprimir** traz o recibo pronto; o profissional
também pode assinar pelo próprio celular.

![Pagar profissional: confira o valor](img/10-acerto.png)

![Recibo gerado](img/10-recibo-gerado.png)

O recibo é numerado (R-000001…). O conteúdo fica congelado e recebe uma impressão digital (código de
verificação).

## Meus ganhos e assinatura (profissional)

No celular, o profissional abre **Meus ganhos**. Lá estão:
- o resumo do mês: produção, comissão prevista e liberada, recebido;
- os recibos para conferir;
- a conta dele, com consumo, vales e bônus.

<img src="img/10-meus-ganhos.png" alt="Meus ganhos no celular" width="320">

**Assinar o recibo**
1. Abra o recibo e confira os valores.
2. Marque a declaração.
3. Desenhe a assinatura na tela.
4. Digite a própria senha e toque em **Assinar recibo**.

Se algo estiver errado, ele pode **contestar** em vez de assinar.

<img src="img/10-assinar.png" alt="Assinatura do recibo" width="320">

Assinado, o recibo mostra quem assinou, quando e o código de verificação. Ele discrimina serviços,
produtos consumidos e vales. A gerência e o profissional baixam o **mesmo PDF**.

<img src="img/10-assinado.png" alt="Recibo assinado" width="320">

O recibo **não substitui** folha de pagamento, holerite ou o contrato de parceria (Lei 13.352/2016).
