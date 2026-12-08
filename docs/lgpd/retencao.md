# Retenção e descarte

**Situação:** prazos **pendentes de definição** pelo controlador. Nenhum descarte automático está ativo.

| Dado | Proposta técnica para discussão | Observação |
|---|---|---|
| Conta de equipe desativada | Anonimizar nome/e-mail após prazo definido, mantendo o ID na auditoria | Preserva rastreabilidade sem identificar |
| Auditoria (`audit_logs`) | Manter enquanto houver obrigação de guarda dos registros financeiros relacionados | Descarte por rotina dedicada que desativa o gatilho de imutabilidade dentro de transação auditada |
| IP em auditoria | Prazo menor que o restante do registro (ex.: anonimizar IP após alguns meses) | A decidir |
| Sessões | Expiram em 8h (`SESSION_LIFETIME=480`) | Já ativo |
| Tokens de dispositivo | Expiram em 30 dias | Já ativo |
| Logs de aplicação | Rotação curta; não contêm dados pessoais por desenho | Definir no ambiente de produção |
