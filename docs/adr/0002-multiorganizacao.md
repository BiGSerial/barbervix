# ADR-0002 — Multiorganização e isolamento de dados

**Status:** aceita (2026-12-07). O "banco único" foi substituído pela [ADR-0008](0008-banco-por-barbearia-e-subdominio.md) (um banco por barbearia); as regras de isolamento abaixo continuam valendo dentro de cada banco.

## Decisão
- Banco único; tabelas operacionais têm `organization_id` (e `unit_id` quando o dado é da unidade).
- `TenantContext` (escopo por requisição) é preenchido pelo middleware `ResolveOrganization` a partir de
  `/organizations/{id}/…`, **somente** se o usuário tem vínculo ativo; caso contrário **404** (não revela
  que a organização existe).
- Trait `BelongsToOrganization`: filtro global por organização; **falha fechada** (consulta sem contexto
  lança exceção); `organization_id` é preenchido pelo contexto, não aceita outra organização e não pode
  ser alterado.
- Acesso por unidade: vínculo com `all_units` ou lista explícita (`membership_units`).
- Coerência também no banco: chave estrangeira composta garante que o papel do vínculo é da mesma organização.
- Código de sistema (comandos/seeders) usa `withoutTenancy()` explicitamente.

## Alternativas
Banco/esquema por organização (isolamento mais forte, operação bem mais cara) — reavaliar na Etapa 4.
Row Level Security do Postgres como segunda barreira — planejado como reforço futuro.

## Consequências
Testes de isolamento são obrigatórios para todo endpoint novo (ver `tests/Feature/Tenancy`).
