# Checklist de segurança e LGPD — por entrega

Marque cada item ao concluir uma entrega. Item não aplicável: escreva o porquê.

## Acesso e isolamento
- [ ] Todo endpoint novo está sob `auth:sanctum` + `ResolveOrganization` (ou justificativa por escrito).
- [ ] Permissão checada no servidor (FormRequest `authorize()` e/ou controller).
- [ ] Acesso à **unidade** checado (`canAccessUnit`) quando o recurso é da unidade.
- [ ] Teste de isolamento: recurso de outra organização/unidade → 404 e inalterado.
- [ ] Sem mass assignment: apenas campos explícitos; `organization_id`/`unit_id` nunca vêm do cliente.
- [ ] Rotas com `whereUuid` em parâmetros de ID.

## Regras e dados
- [ ] Regra de negócio somente em Actions; resposta traz valores calculados e `allowed_actions`.
- [ ] Operações que mexem em vários registros usam transação; concorrência tratada (trava/constraint).
- [ ] Operações repetíveis (fila, pagamento, fechamento) são idempotentes.
- [ ] Erros de regra com código estável (`BusinessRuleException`).

## Abuso e segredos
- [ ] Limite de requisições em endpoints públicos/sensíveis.
- [ ] Nenhum segredo no repositório; novas variáveis documentadas em `.env.example`.
- [ ] `composer audit` e `npm audit` sem vulnerabilidades conhecidas (ou justificadas).

## Auditoria e logs
- [ ] Ações críticas auditadas na mesma transação, com antes/depois.
- [ ] Nenhum dado pessoal em logs, auditoria, notificações públicas ou painel.

## LGPD
- [ ] Novo dado pessoal registrado em `docs/lgpd/inventario.md` (finalidade, base sugerida, retenção, acesso).
- [ ] Coleta mínima; dado sensível cifrado quando cabível.
- [ ] Exposição mínima na API por perfil.
- [ ] Comunicação operacional separada de marketing (quando aplicável).

## Entrega 1.1 — revisão
Todos os itens acima revisados. Pendências registradas em `docs/etapa-1/1.1-fundacao.md` §9.
