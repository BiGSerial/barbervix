# 17. Financeiro completo: painel, DRE, a receber, lançamentos, conciliação e documentos

[← Manual](README.md) · Entregas 1.24–1.28 · Perfis: proprietário e gerente (contador só consulta)

> Continua valendo: o BarberVix **não move dinheiro**. Ele organiza o que a barbearia registra.
> Os números são **gerenciais**; a contabilidade oficial é do contador.

## Painel
Faturamento, atendimentos pagos, ticket médio, custos, resultado e margem do mês, com a comparação
com o mês anterior. Logo abaixo: o que vence e o que cai nos próximos 7 dias, o que está atrasado,
o faturamento por dia, os gastos por conta e a rentabilidade por serviço. Os avisos amarelos dizem o
que pode distorcer os números (por exemplo, produto vendido sem custo cadastrado).

![Painel do financeiro](img/17-painel.png)

## DRE e caixa
- **DRE por competência:** o mês a que a receita ou o gasto pertence, mesmo que o dinheiro entre ou
  saia em outro mês.
- **Fluxo de caixa:** o que de fato entrou e saiu.
- **Exportação:** PDF ou CSV. Valores fora do resultado, como aporte e empréstimo, aparecem separados.

![DRE e caixa](img/17-dre.png)

## Contas a receber
- Vendas no cartão com prazo, fiado e valores avulsos ficam aqui até serem recebidos.
- Aceita **recebimento parcial**, com taxa e juros informados por quem registra.

![Contas a receber](img/17-contas-a-receber.png)

## Lançamentos
O registro financeiro completo:
- **Lançamentos manuais:** aporte, empréstimo, transferência entre contas, taxa e outros.
- **Correção por estorno:** nada é apagado. O estorno fica ligado ao lançamento original.

![Lançamentos](img/17-lancamentos.png)

## Conciliação
1. Importe o extrato do banco em **OFX, CSV ou XLSX**.
2. Confira a prévia e confirme.
3. Para cada linha, o sistema **sugere** lançamentos com valor e data parecidos. Você decide se
   combina, ignora (com motivo) ou desfaz.
4. Diferença de centavos pode virar lançamento de tarifa ou juros.

Nada é conciliado automaticamente.

![Conciliação](img/17-conciliacao.png)

## Documentos
Anexe comprovantes, notas e contratos (PDF, imagem, XML, planilha) às contas e aos lançamentos.
- Os arquivos são **privados** e conferidos ao enviar: tipo real e conteúdo ativo.
- Cada download fica no histórico.
- Descartar um documento tem 30 dias de carência.

![Documentos](img/17-documentos.png)

## Contas e plano
Contas financeiras (caixa, banco, maquininha), plano de contas, centros de custo e a empresa (CNPJ)
de cada unidade.

![Contas e plano](img/17-contas-e-plano.png)
