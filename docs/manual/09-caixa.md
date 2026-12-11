# 9. Caixa

[← Manual](README.md) · Entregas 1.7 e 1.22 · Perfis: recepção/caixa e gerência

> **O BarberVix não cobra.** O caixa **registra** a forma que o cliente informou e confere depois na
> maquininha ou no extrato. A cobrança pela conta Mercado Pago da própria barbearia (capítulo 19) é
> opcional, está desligada e ainda não foi homologada.

## Abrir o caixa

Conte o dinheiro que já está na gaveta para dar troco e toque em **Abrir caixa**. Para não errar a
soma, toque em **Contar notas e moedas** e digite quantas notas e moedas há de cada valor: o total sai
sozinho. Cada unidade tem um caixa aberto por vez. As comandas que esperam pagamento já aparecem abaixo.

> Atalho: em **Início → Rotina → Abrir ou fechar o caixa**.

![Caixa fechado](img/09-caixa-fechado.png)

![Caixa aberto](img/09-caixa-aberto.png)

Com o caixa aberto há **Colocar dinheiro** (reforço de troco) e **Tirar dinheiro** (sangria, por
exemplo para depositar), sempre com motivo.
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

Toque em **Fechar caixa**. São três passos:
1. **Dinheiro da gaveta:** tire todo o dinheiro, incluindo o troco do começo, e conte (dá para usar
   **Contar notas e moedas**).
2. **Cartão e Pix:** abra o relatório do dia na maquininha e o aplicativo do banco e digite o total de
   cada forma.
3. **Conferir e fechar:** confira os valores e toque em **Fechar o caixa**.

Quem fecha não vê o valor esperado (contagem às cegas). Se algum valor não bater, o sistema avisa em
qual forma e pede uma explicação; dá para voltar e contar de novo. No fim aparece o resultado de cada
forma: **Bateu**, **Sobrou** ou **Faltou**.

![Resultado do fechamento](img/09-fechamento-resultado.png)

![Fechar caixa](img/09-fechar-caixa.png)

O fechamento **libera a comissão** dos atendimentos pagos naquele caixa
([cap. 10](10-comissao-e-acerto.md)). Os fechamentos recentes aparecem na tela, com a diferença
encontrada.

![Caixa depois do fechamento](img/09-caixa-historico.png)

O caixa não fecha enquanto houver pendência da contingência sem internet para revisar
([cap. 11](11-contingencia-offline.md)).

## Resumo do caixa (1.36)

No alto do Caixa, uma faixa mostra se o caixa está aberto, desde quando e por quem. Logo abaixo ficam
quatro números: comandas para receber (com o total), em atendimento, comandas recebidas e pagamentos
registrados. O esperado por forma de pagamento aparece só para a gerência; para a recepção, a
contagem do fechamento continua às cegas.
