# Retenção e descarte

**Situação:** prazos **pendentes de definição** pelo controlador. Descarte automático ativo só onde a tabela indica "Ativo" ou "Já ativo".

| Dado | Proposta técnica para discussão | Observação |
|---|---|---|
| Conta de equipe desativada | Anonimizar nome/e-mail após prazo definido, mantendo o ID na auditoria | Preserva rastreabilidade sem identificar |
| Auditoria (`audit_logs`) | Manter enquanto houver obrigação de guarda dos registros financeiros relacionados | Descarte por rotina dedicada que desativa o gatilho de imutabilidade dentro de transação auditada |
| Recibo de comissão assinado (`commission_payouts`) | Guardar com os registros financeiros (sugestão: 5 anos após o pagamento); o banco impede alterar ou apagar | IP e navegador da assinatura: avaliar anonimizar depois do prazo de contestação |
| Consumo, vales e bônus do profissional (`professional_consumptions`, `professional_adjustments`) | Junto com o recibo em que entraram (mesmo prazo); em aberto ou cancelados, com os registros financeiros | Cancelados ficam como histórico (motivo e quem cancelou) |
| Pedidos de folga/férias (`time_off_requests`, observação cifrada) | Decididos ou cancelados: 1 ano após o fim do período (`barbervix:prune-time-off`, diário às 03:40); a folga aprovada fica na agenda | Já ativo |
| IP em auditoria | Prazo menor que o restante do registro (ex.: anonimizar IP após alguns meses) | A decidir |
| Sessões | Expiram em 8h (`SESSION_LIFETIME=480`) | Já ativo |
| Tokens de dispositivo | Expiram em 30 dias | Já ativo |
| Logs de aplicação | Rotação curta; não contêm dados pessoais por desenho | Definir no ambiente de produção |
| Comprovantes e documentos (`documents`, 1.27) | 5 anos após o fim do ano da competência; descartado: 30 dias de carência e remoção do arquivo | **Ativo** (`barbervix:documents-purge`, diário 04:10); o registro fica com `purged_at` para a trilha de auditoria. Prazo a confirmar com o contador |

## 1.37 — Cadastros e área do cliente
- Fichas de e-mail (confirmação, nova senha, entrada do cliente): o conteúdo digitado é apagado no uso ou ao vencer; a ficha é apagada em até 7 dias (`barbervix:prune-email-tokens`, de hora em hora).
- Sessões da área do cliente: 30 dias; apagadas em até 7 dias após vencer ou o cliente sair.
- Pedido de exclusão do cliente: registrado para a barbearia tratar. A anonimização automática depende da guarda dos dados fiscais (a confirmar com o contador). Até lá, a barbearia apaga ou mantém conforme a obrigação legal, e o consentimento de avisos é retirado na hora.
- O cadastro pela página **não coleta CPF**. O CPF do cliente continua só na contraparte (T32), informado pela recepção quando a nota fiscal precisar: cifrado, com índice cego e exibido mascarado.
