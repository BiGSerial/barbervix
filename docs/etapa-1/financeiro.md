# Financeiro da barbearia — regras (entregas 1.23, 1.24 e 1.25)

Decidido com o dono do produto em 2026-12-09. Substitui a antiga entrega 1.17 (salário fixo e
relatório contábil).

> O BarberVix **não movimenta dinheiro**. As entregas existentes registram pagamentos manualmente. A futura comunicação com provedor externo é opcional e segue ADR-0006 revisada e [Self-Checkout](self-checkout.md).
> Contas a pagar e a receber são **registros** que a barbearia confere e marca à mão. O painel e o
> DRE são **gerenciais**: ajudam o dono a enxergar o negócio. Não substituem a contabilidade oficial.

## Princípios

- **F1. Unidade.** Todo lançamento pertence a uma unidade. A pessoa só vê e lança nas unidades a
  que tem acesso (falha fechada, como no restante do sistema).
- **F2. Permissões novas.**
  - `finance.view`: ver contas, painel e DRE.
  - `finance.manage`: lançar, dar baixa, cancelar e cadastrar gastos fixos.

  Proprietário e gerente recebem as duas. Recepção, profissional e consulta não recebem nenhuma.
  Receber um fiado no caixa usa `cash.operate`, como qualquer recebimento.
- **F3. Dinheiro em centavos.** Valor de 1 centavo a R$ 1.000.000,00 por lançamento. Datas são as
  datas locais da unidade.
- **F4. Competência e caixa.**
  - **Competência** é o mês a que a despesa ou receita pertence. O DRE usa a competência.
  - **Vencimento e baixa** são o fluxo de caixa. As contas a pagar e a receber usam esses.
- **F5. Nada se apaga.**
  - Lançamento errado é **cancelado** com motivo.
  - Baixa errada é **desfeita** com motivo.
  - Tudo vai para a auditoria, na mesma transação.
- **F6. Regras só no servidor.** Status, atraso, totais, descontos do salário, taxas, previsão de
  recebimento, DRE e as ações possíveis (`allowed_actions`) vêm da API.

## 1.23 — Contas a pagar, gastos fixos e salário

### Categorias de despesa

As categorias são fixas, para o DRE ser sempre comparável:

| Categoria | Grupo no DRE |
|---|---|
| Pessoal (salários e encargos) | Despesas com pessoal |
| Aluguel e condomínio | Despesas de ocupação |
| Água, luz, internet e telefone | Despesas de ocupação |
| Manutenção e equipamentos | Despesas operacionais |
| Marketing e divulgação | Despesas operacionais |
| Serviços contratados (contador, sistema, limpeza) | Despesas operacionais |
| Impostos e taxas | Impostos |
| Outras despesas | Despesas operacionais |
| **Compra de estoque** (produtos e material) | **Fora do DRE** (ver F9) |

- **F9. Compra de estoque não entra duas vezes.**
  - O DRE já desconta o **custo do que foi vendido**: o custo do produto e o material da ficha
    técnica, gravados no momento da venda.
  - Por isso a compra de estoque aparece nas contas a pagar e no fluxo de caixa, mas não no DRE.
  - A tela avisa isso.

### Gasto fixo (recorrente)

Campos:
- unidade e categoria;
- descrição (até 80 caracteres);
- valor previsto;
- dia do vencimento (1 a 28);
- mês de início;
- mês de fim (opcional);
- ativo ou não.

Regras:
- **F10. Geração das contas.** Cada mês, entre o início e o fim, gera **uma** conta a pagar com
  competência daquele mês e vencimento no dia escolhido.
  - A geração é idempotente: no máximo uma conta por gasto fixo e mês, garantido por índice único.
  - Ela acontece quando a tela financeira é aberta e todo dia, pelo comando
    `barbervix:finance-recurring`.
  - Gera até o mês corrente, nunca meses futuros.
  - O início pode ser no máximo 12 meses atrás.
- **F11. Mudanças no gasto fixo.**
  - Alterar o valor ou o dia vale a partir das contas **ainda não geradas**.
  - As contas já geradas e em aberto podem ser ajustadas uma a uma, porque a luz varia todo mês.
  - Desativar o gasto fixo para de gerar contas. As já geradas continuam.

### Conta a pagar

Campos:
- unidade e categoria;
- descrição;
- valor;
- competência (mês);
- vencimento;
- observação (opcional).

Estados:

| Estado | Quando | Ações |
|---|---|---|
| `open` (Em aberto) | criada | editar, pagar, cancelar |
| `open` vencida | vencimento < hoje | aparece como **Vencida** (calculado, não gravado) |
| `paid` (Paga) | baixa registrada | desfazer baixa |
| `cancelled` (Cancelada) | cancelada com motivo | nenhuma |

- **F12. Pagar (dar baixa).** O registro tem:
  - data do pagamento: até hoje e no máximo 60 dias antes;
  - valor pago: pode diferir do valor da conta, por juros ou desconto, e a diferença fica
    registrada;
  - forma: Dinheiro do caixa, Pix, Boleto, Transferência, Débito automático ou Cartão da empresa;
  - observação (opcional).
- **F13. Dinheiro do caixa.**
  - Pagar com "Dinheiro do caixa" registra uma **sangria** no caixa aberto da unidade, com o motivo
    "Conta: <descrição>".
  - Só funciona com o caixa aberto: sem ele, o erro é `cash_closed`.
  - O valor está limitado ao dinheiro da gaveta, como qualquer sangria: acima dele, o erro é
    `insufficient_cash`.
  - Desfazer a baixa **não** devolve a sangria: quem registra a volta do dinheiro é o caixa, com um
    reforço. A tela avisa.
- **F14. Desfazer baixa.** Precisa de motivo. A conta volta para Em aberto.

### Salário fixo (Pessoal)

- **F15.** Salário é um **gasto fixo da categoria Pessoal ligado a uma pessoa da equipe**.
  - Pode ser recepção, gerente ou profissional.
  - Pode haver salário e comissão para a mesma pessoa: são independentes.
- **F16. Descontos no pagamento do salário.** Se a pessoa é profissional, ao pagar a conta de
  salário a tela mostra o que está **em aberto** com competência até o fim daquele mês:
  - os **vales**;
  - o **consumo da equipe**.

  O servidor calcula o líquido: salário − vales − consumo selecionados.
  - O que for descontado fica marcado como acertado naquele salário e não aparece mais no acerto de
    comissão.
  - Se o desconto passar do salário, o erro é `deductions_exceed_salary`: desconte menos e deixe o
    resto para o próximo acerto.
  - Desfazer a baixa do salário devolve os descontos para Em aberto.
- **F17. No DRE**, a despesa de pessoal é o **salário bruto** da competência.
  - Vale não é despesa: é adiantamento.
  - Consumo da equipe não é receita de venda ao cliente: aparece em linha própria.

### Erros (1.23)

| Código | HTTP | Quando |
|---|---|---|
| `bill_not_open` | 409 | pagar, editar ou cancelar conta que não está em aberto |
| `bill_not_paid` | 409 | desfazer baixa de conta que não está paga |
| `paid_on_out_of_range` | 422 | data de pagamento no futuro ou há mais de 60 dias |
| `cash_closed` | 409 | dinheiro do caixa sem caixa aberto na unidade |
| `insufficient_cash` | 422 | sangria maior que o dinheiro da gaveta |
| `deductions_exceed_salary` | 422 | descontos maiores que o salário |
| `invalid_deduction` | 422 | vale ou consumo de outra pessoa, de outra unidade ou já acertado |
| `start_too_old` | 422 | gasto fixo começando há mais de 12 meses |
| `member_not_in_unit` | 422 | salário de pessoa sem acesso àquela unidade |

## 1.24 — Contas a receber

Três origens, todas na mesma lista, com estados Pendente, Recebido e Cancelado. As pendentes com
data passada aparecem como **Atrasada**.

### Cartão a cair

- **F20.** Cada forma de pagamento da unidade pode ter:
  - **prazo de recebimento:** 0 a 60 dias;
  - **taxa:** 0% a 20%, em centésimos de ponto percentual.

  Ficam na tela de formas de pagamento da unidade. Só valem para cartão de débito e de crédito.
- **F21.** Pagamento de comanda em cartão com prazo maior que 0 ou taxa maior que 0 cria um **a
  receber**:
  - valor bruto;
  - taxa: bruto × taxa, arredondada para o centavo mais próximo;
  - líquido: bruto − taxa;
  - previsão: data da venda + prazo.

  Os valores do momento ficam gravados. Mudar a taxa depois não muda o que já foi vendido.
- **F22.** O estorno do pagamento:
  - cancela o a receber se ele ainda está pendente;
  - se já foi recebido, cria um a receber **negativo** "Estorno a descontar", para a conferência
    bater.
- **F23. Confirmar recebimento.** Marca um ou vários como recebidos na data informada (até hoje), com
  `finance.manage`. Desfazer precisa de motivo.

### Fiado (pagar depois)

- **F24.** Forma de pagamento nova, tipo **Fiado**.
  - Toda unidade a ganha **desativada**.
  - Só vale para comanda com **cliente cadastrado**. Sem cliente, o erro é `account_needs_client`.
  - O vencimento é obrigatório: até 60 dias depois da venda.
  - Pode ser combinada com outras formas, por exemplo metade em Pix e metade fiado.
- **F25. O fiado é venda, mas não é dinheiro no caixa.**
  - Entra no faturamento da competência e na comissão do profissional. A comissão é liberada no
    fechamento do caixa, como hoje.
  - **Não** entra no esperado do caixa nem na conferência.
- **F26. Receber o fiado.**
  - No caixa aberto, a recepção escolhe o fiado e a forma em que o cliente pagou agora. Isso
    registra um recebimento no caixa, que entra no esperado daquela forma. Se for cartão, cria o
    seu a receber.
  - O recebimento é do valor total. Recebimento parcial fica para depois (pendência registrada).
  - O fiado vira Recebido.
- **F27.** O caixa e o cadastro do cliente mostram o total de fiado em aberto do cliente. A
  barbearia decide se vende fiado de novo: o sistema não bloqueia.

### Entradas avulsas

- **F28.** Receitas fora do atendimento:
  - categorias **Aluguel de cadeira**, **Venda de equipamento** e **Outras receitas**;
  - campos: descrição, valor, competência e previsão.

  Podem ser recorrentes, pelo mesmo mecanismo do gasto fixo (F10 e F11). Exemplo: aluguel de cadeira
  de um barbeiro parceiro.

### Erros (1.24)

| Código | HTTP | Quando |
|---|---|---|
| `account_needs_client` | 422 | fiado em comanda sem cliente cadastrado |
| `due_on_out_of_range` | 422 | vencimento do fiado fora de 0 a 60 dias |
| `receivable_not_pending` | 409 | receber ou cancelar o que não está pendente |
| `receivable_not_received` | 409 | desfazer recebimento do que não foi recebido |
| `invalid_fee` | 422 | taxa ou prazo fora dos limites, ou em forma que não é cartão |

## 1.25 — Painel do dono e DRE

### Painel (mês escolhido, uma unidade ou todas as que a pessoa acessa)

- **Faturamento:** receita de serviços e produtos dos pagamentos, menos os estornos, mais as
  entradas avulsas recebidas.
- **Atendimentos pagos** e **ticket médio**: faturamento de comandas ÷ comandas pagas.
- **Custos e despesas** do mês, por grupo.
- **Resultado** e **margem** (resultado ÷ faturamento).
- Comparação com o **mês anterior** (variação em %), sem projeção.
- **Próximos 7 dias:**
  - a pagar;
  - a receber;
  - o que está vencido, com atalho.
- **Faturamento por dia** do mês e **despesas por categoria**.

### DRE gerencial do mês (competência)

```
  Receita de serviços
+ Receita de produtos
+ Outras receitas (entradas avulsas)
= RECEITA BRUTA
− Custo dos produtos vendidos (custo gravado na venda)
− Material usado nos serviços (ficha técnica gravada na venda)
− Comissões (geradas no mês, já descontados os estornos)
= MARGEM DE CONTRIBUIÇÃO
− Despesas com pessoal (salários)
− Despesas de ocupação
− Despesas operacionais
− Impostos e taxas
− Taxas de cartão (a receber do mês)
= RESULTADO DO MÊS
```

- Também aparecem, **fora do resultado**:
  - consumo da equipe;
  - compras de estoque;
  - vales pagos.
- **F30. Item sem custo.** O produto vendido sem custo cadastrado, ou o serviço sem ficha técnica, entra
  com custo 0 e gera um **aviso** com a quantidade de itens sem custo. O DRE nunca inventa custo.
- **F31. Despesa do mês.** É a conta a pagar **não cancelada** com competência no mês, paga ou não.
  O DRE mostra quanto disso ainda está em aberto.
- **F32. Exportar.**
  - **PDF**, para imprimir ou enviar.
  - **Planilha CSV** para o contador: separador `;`, vírgula decimal e UTF-8 com BOM, para abrir no
    Excel em português. Uma linha por conta do DRE e uma aba de lançamentos (contas pagas e
    recebidas do mês).
  - Os dois saem com o aviso "Relatório gerencial. Não substitui a escrituração contábil".
- **F33. Isolamento.** O DRE de "todas as unidades" soma só as unidades que a pessoa acessa.

## LGPD

- **Dados de cliente:**
  - O fiado liga um valor a um cliente já cadastrado; nenhum dado novo é coletado.
  - A lista de fiado mostra o nome do cliente.
  - O telefone continua só no cadastro do cliente, para quem tem permissão.
- **Salário:**
  - O salário é dado pessoal financeiro do colaborador e só aparece para `finance.view`.
  - O próprio colaborador não vê os salários dos outros.
  - O valor não vai para logs.
  - A auditoria registra quem mudou o quê, sem o valor do salário.
- **Exportação para o contador:** sai com os nomes de clientes de fiado e de colaboradores. O
  contador é operador da barbearia, que é a controladora. Ver inventário T31.

## Limitações conhecidas

- **Recebimento parcial de fiado:** não existe. Só o valor inteiro.
- **Parcelamento no cartão:** um único a receber pelo total, com o prazo da forma de pagamento.
- **Conciliação com o extrato:** não existe. A conferência é manual.
- **Impostos sobre o faturamento:** não são calculados. Simples Nacional e MEI, por exemplo, entram
  como conta a pagar na categoria Impostos.

## Revisão contábil planejada (2026-12-09)

A [fundação contábil](contabil.md) e o [handoff](handoff-contabil-fiscal.md) complementam esta especificação. Antes de concluir 1.24/1.25, resolver em ADR as diferenças de cadastro fiscal, regime de competência, eventos financeiros, cotas-partes versus comissões, recebíveis e exportação. Preservar entregas concluídas; não reinterpretar históricos automaticamente. A conciliação futura será por importação e conferência, sem movimentação de recursos pela Vixforge; a futura integração externa respeita Self-Checkout. A identificação fiscal não será coletada indiscriminadamente. O DRE deverá separar receita própria do movimento bruto e não deduzir a mesma cota-parte duas vezes.
