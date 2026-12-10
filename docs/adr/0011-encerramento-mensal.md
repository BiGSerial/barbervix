# ADR-0011 — Encerramento mensal por empresa, com versões imutáveis

**Status:** aceita (2026-12-10) · relaciona ADR-0010 (registro financeiro) e a entrega 1.29

## Contexto
O contador precisa de um mês que não mude depois de entregue. Ao mesmo tempo, a barbearia continua
operando: paga hoje contas antigas, estorna vendas, recebe fiado. Corrigir apagando ou alterando o
passado quebra a confiança no que foi entregue.

## Decisão
1. **Escopo**: empresa (CNPJ, `fiscal_entity_id`; "sem CNPJ" para unidades sem empresa) × competência.
   Encerrar exige acesso a todas as unidades da empresa.
2. **Estados**: aberto ⇄ em conferência → encerrado → disponibilizado → validado; devolução do
   contador volta para encerrado; reabertura (só proprietário, com motivo) volta para conferência.
3. **Trava** (`PeriodGuard`): mês encerrado/disponibilizado/validado não recebe lançamento com
   competência ou liquidação nele — vale para API, rotinas e sincronização offline, porque tudo passa
   pelo `FinancialRecorder`. Estornos de lançamentos de mês travado caem na primeira data aberta
   (hoje). Liquidar hoje uma obrigação antiga continua permitido.
4. **Concorrência**: cada lançamento toma `pg_advisory_xact_lock_shared` do mês; o encerramento,
   `pg_advisory_xact_lock` exclusivo. A fotografia não perde lançamento em corrida.
5. **Versão**: cada encerramento grava `period_closing_versions` (somente inclusão, por gatilho) com a
   fotografia (DRE, fora do resultado, caixa, contagens, resumo SHA-256 da lista de lançamentos,
   checklist) e o SHA-256 do JSON canônico. Reabrir não apaga: o próximo encerramento é a versão n+1.
6. **Checklist**: bloqueios (caixa aberto, comandas não pagas, contingência com divergência, extrato
   importado não conferido) impedem; avisos (classificação, comprovantes, acertos, vencidas, sem
   extrato) ficam na versão; contas a vencer só informam.
7. **Validação** é do contador (`accounting.review`); o proprietário não recebe essa permissão.

## Consequências
- Lançamentos atrasados de um mês encerrado viram ajuste do mês corrente ou exigem reabertura.
- Evento offline que chegar para um mês travado é rejeitado e vai para a revisão da contingência.
- O pacote do contador (1.31) parte da versão encerrada, não do estado atual.
