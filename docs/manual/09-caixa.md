# 9. Caixa

[← Manual](README.md) · Entregas 1.7 e 1.22 · Perfis: recepção/caixa e gerência

> **O BarberVix não cobra.** O caixa **registra** a forma que o cliente informou e confere depois na
> maquininha ou no extrato. A cobrança pela conta Mercado Pago da própria barbearia (capítulo 19) é
> opcional, está desligada e ainda não foi homologada.

## Abrir o caixa

Conte o dinheiro da gaveta (o **fundo de troco**) e toque em **Abrir caixa**. Cada unidade tem um
caixa aberto por vez. As comandas que esperam pagamento já aparecem abaixo.

![Caixa fechado](img/09-caixa-fechado.png)

![Caixa aberto](img/09-caixa-aberto.png)

Com o caixa aberto há **Reforço** (entra dinheiro) e **Sangria** (sai dinheiro), sempre com motivo.
A gerência vê o **esperado por forma**. A recepção não vê, para a conferência do fechamento ser às
cegas.

## Receber uma comanda

1. Toque em **Receber** na comanda.
2. Escolha a forma informada pelo cliente. O valor da comanda já vem preenchido.
3. Em dinheiro, informe o **valor recebido**. O sistema calcula o troco.
4. Para pagar com mais de uma forma, toque em **Dividir em outra forma** (até 5 partes). A soma tem de
   fechar exatamente o total.
5. Se quiser, anote a **referência** (NSU da maquininha ou final do Pix). **Nunca** anote o número do
   cartão: o sistema recusa.
6. Toque em **Confirmar recebimento**.

![Receber comanda](img/09-receber.png)

Depois de paga, a comanda não muda mais. Só a gerência pode estornar, com motivo. O botão **Recibo**
abre um recibo não fiscal para imprimir.

<img src="img/09-recibo.png" alt="Recibo não fiscal" width="560">

## Ver o que foi pago

No **Movimento do caixa**, toque em qualquer pagamento. Abre a comanda daquele cliente com:
- os serviços e produtos comprados e quem atendeu;
- descontos e o total;
- as formas de pagamento informadas;
- o botão **Recibo**.

Funciona também nos fechamentos anteriores: abra o fechamento e toque no pagamento.

![Detalhe do pagamento](img/09-pagamento-detalhe.png)

## Fechar o caixa

Toque em **Fechar caixa** e informe o que foi **contado**: o dinheiro da gaveta e o total de cada
forma nos relatórios da maquininha e do Pix. O sistema compara com o esperado. Se houver diferença,
pede uma justificativa.

![Fechar caixa](img/09-fechar-caixa.png)

O fechamento **libera a comissão** dos atendimentos pagos naquele caixa
([cap. 10](10-comissao-e-acerto.md)). Os fechamentos recentes aparecem na tela, com a diferença
encontrada.

![Caixa depois do fechamento](img/09-caixa-historico.png)

O caixa não fecha enquanto houver pendência da contingência sem internet para revisar
([cap. 11](11-contingencia-offline.md)).
