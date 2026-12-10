# ADR-0010 — Registro financeiro (ledger) com competência e caixa separados

**Status:** aceita (2026-12-10)

## Contexto
Até a 1.23 o financeiro era calculado a partir das operações (comandas, contas, acertos). Para o ERP
(DRE por competência, fluxo de caixa, conciliação, fechamento mensal e pacote do contador) é preciso
um registro único, rastreável e imutável dos fatos financeiros, que:

- separe **receita** de **entrada de dinheiro**, **competência** de **liquidação**, **aprovado** de
  **liquidado**, **compra de estoque** de **custo da mercadoria vendida**;
- nunca reconheça o mesmo fato duas vezes (comanda × recebível × caixa × conciliação);
- deixe claro que **nada aqui movimenta dinheiro** (ADR-0006): é registro de fatos externos.

## Decisão

### Uma tabela, dois efeitos
`ledger_entries` guarda cada fato com dois valores com sinal, em centavos:

| coluna | significado | data que manda |
|---|---|---|
| `result_cents` | efeito no resultado (+ receita, − custo/despesa) | `competence` (1º dia do mês) e `occurred_on` |
| `cash_cents` | efeito no caixa (+ entra, − sai) | `settled_on` |

Um fato pode ter só um dos efeitos (venda a prazo: só resultado; aporte: só caixa) ou os dois
(pró-labore pago no dia). DRE soma `result_cents` por competência; fluxo de caixa soma `cash_cents`
por liquidação. Sem partidas dobradas formais: o registro é **gerencial**; a escrituração contábil
oficial continua com o contador (pacote da 1.31).

### Natureza e plano de contas
- `nature` (enum `LedgerNature`) diz **o que** é o fato e restringe o sinal de cada efeito (ex.:
  `capital_contribution` só pode ter caixa positivo e resultado zero). Violação → `invalid_financial_nature`.
- `chart_account_id` aponta para o plano gerencial (`chart_accounts`): contas do sistema com chave
  fixa (`revenue.services`, `cost.commissions`, `nonresult.capital`…) e subcontas da barbearia, que
  herdam natureza e grupo do DRE. Contas do sistema não podem ser desativadas.

### Idempotência
`event_key` é único por organização e derivado do fato (`tab:{id}:{request}:services`,
`payment:{id}`, `commission:{id}`, `bill:{id}:payment:{n}`…). Repetir a operação, reprocessar um job
ou rodar `barbervix:ledger-rebuild` devolve o lançamento existente. O índice único é a garantia final
contra corrida entre transações.

### Imutável; correção por estorno
Gatilho no banco impede `UPDATE` e `DELETE` (este só é aceito na limpeza da organização, com a mesma
trava `barbervix.audit_purge_org` da auditoria). Corrigir é lançar o oposto com `reversal_of`
apontando para o original; estorno de estorno não existe. Lançamentos que nascem de operações só são
estornados pela própria operação (estorno da comanda, baixa desfeita, conta cancelada, acerto
cancelado); manuais e transferências, pela tela, com motivo.

### Único caminho de escrita
`FinancialRecorder::post()` — só dentro da transação da operação que originou o fato, com auditoria
na mesma transação. `LedgerPostings` traduz cada operação em lançamentos. Dois pontos de extensão
ficam explícitos para as próximas entregas:

- `PeriodGuard` (1.29, implementado — ver ADR-0011): recusa lançamento em competência/liquidação de mês encerrado;
- `CommissionClassifier` (1.24c): comissão de empregado é custo; cota-parte de profissional-parceiro
  (Lei 13.352/2016) é dedução da receita bruta, conforme o contrato vigente no dia;
- `CashDeferral` (1.24): cartão com prazo/taxa e fiado viram recebível e só entram no caixa quando a
  barbearia confirma o recebimento.

### Tradução das operações

| operação | resultado | caixa |
|---|---|---|
| comanda paga | receita de serviços e produtos (líquida de desconto, acréscimo rateado); CMV pelo custo da baixa de estoque; material da ficha técnica | um lançamento por forma recebida (salvo recebível) |
| estorno da comanda | opostos, no dia do estorno | oposto de cada recebimento |
| comissão | custo na competência do atendimento | — |
| conta a pagar lançada / alterada / cancelada | despesa na competência (compra de estoque: nada) / estorna e relança / estorna | — |
| conta paga | juros/multa (pago a mais) ou desconto obtido (a menos) | saída do valor pago |
| vale | — | saída (adiantamento) |
| bônus | custo | — |
| acerto | — (comissão e bônus já são custo) | saída do líquido |
| consumo da equipe acertado | receita própria (linha separada) | — |
| reforço/sangria avulsos | — | entra/sai da gaveta |
| sangria para pagar conta | — | lançada pela conta (sem duplicar) |
| aporte, empréstimo recebido | — | entra |
| pagamento de empréstimo, distribuição de lucros | — | sai |
| pró-labore | despesa | sai |
| transferência entre contas | — | sai de uma, entra na outra (par com `group_id`) |

### Contas financeiras
`financial_accounts` representam contas **da barbearia** em outras instituições (gaveta, banco,
adquirente, provedor). Guardamos só o final do número da conta. Cada unidade tem uma gaveta criada
pelo sistema; cada forma de pagamento pode apontar para a conta onde o valor cai.

## Consequências
- DRE e fluxo de caixa passam a ler um só lugar; conciliação (1.28) casa extrato com `cash_cents`.
- Operações anteriores à 1.24b são reconstruídas por `barbervix:ledger-rebuild` no **estado vigente**
  (estornos antigos aparecem como ausência do fato, não como par lançamento/estorno).
- Consumo da equipe descontado em salário ou acerto vira receita própria na competência do consumo.
- Sem saldo materializado: saldos são somas; se o volume crescer, uma visão materializada por mês é
  a evolução natural (decisão adiada, sem impacto no modelo).
