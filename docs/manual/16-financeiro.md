# 16. Financeiro

[← Manual](README.md) · Entrega 1.23 · Perfis: proprietário e gerente

> O BarberVix **não paga nem recebe nada**. Não há integração com banco, Pix ou boleto. Aqui o dono
> **registra** as contas da barbearia para saber o que vence, o que já foi pago e quanto custa manter
> a loja aberta. Regras completas em `docs/etapa-1/financeiro.md`.

Só o proprietário e o gerente veem o Financeiro.

## A pagar (Financeiro → Contas)

A tela mostra:
- quanto está **vencido**;
- o que vence nos **próximos 7 dias**;
- o total **em aberto**;
- o que foi **pago neste mês**.

Toque numa conta para ver os detalhes, pagar, editar ou cancelar.

![Contas a pagar](img/16-contas-a-pagar.png)

- **Nova conta:** para gastos que não se repetem, como um conserto ou uma compra de produtos.
  Escolha a categoria, o valor, o mês a que a conta pertence (competência) e o vencimento.
- **Pagar:** informe a data e a forma.
  - Se o valor pago foi diferente, por juros ou desconto, informe o valor.
  - Pagando com **Dinheiro do caixa**, o valor sai da gaveta como **sangria** no caixa aberto.
- **Desfazer baixa** e **Cancelar** pedem um motivo, que fica no histórico. Nada é apagado.

![Pagar uma conta](img/16-pagar-conta.png)

> **Compra de estoque** aparece aqui, mas não entra no resultado do mês. O custo de cada produto e
> do material já é descontado quando ele é vendido ou usado.

## Fixas todo mês (Financeiro → Contas)

Exemplos: aluguel, luz, internet, contador e salários. Cadastre **uma vez**:
- a categoria;
- o valor por mês;
- o dia do vencimento;
- o primeiro mês, que pode ser até 12 meses atrás.

A conta de cada mês aparece sozinha em **A pagar**. Na conta do mês dá para ajustar o valor, por
exemplo quando a conta de luz veio diferente.

![Gastos fixos](img/16-gastos-fixos.png)

Mudar o valor ou o dia do gasto fixo vale para os próximos meses. Desativar para de gerar contas;
as que já foram geradas continuam.

## Salário

O salário é um gasto fixo da categoria **Pessoal ligado a uma pessoa da equipe**. Se a pessoa é
profissional:
- ao pagar o salário, aparecem os **vales** e o **consumo** dela em aberto naquele mês;
- marque o que descontar, e o sistema calcula o líquido;
- o que foi descontado no salário não entra no acerto de comissão;
- desfazer a baixa devolve os descontos.

A mesma pessoa pode ter salário e comissão.

O valor do salário não aparece no histórico de alterações. Só quem tem acesso ao Financeiro vê.
