# ADR-0003 — Regras de negócio somente no backend

**Status:** aceita (2026-12-07) — exigência do produto.

## Decisão
- Toda regra vive em `app/Actions` (e serviços de domínio) no backend. Clientes (web, PWA, Android, TV)
  só exibem dados e enviam intenções.
- O servidor devolve dados **já calculados** e as **ações permitidas** (`allowed_actions` por item,
  `meta.allowed_actions` por coleção, `assignable` em perfis, `can_grant_all_units`…). A interface não
  deduz permissão a partir de papéis.
- A lista `permissions` de `/me` serve só para montar navegação.
- Validação no cliente é opcional e apenas de conforto; erros exibidos vêm do servidor (`error.fields`).

## Consequências
- No modo offline (ADR-0007) o dispositivo **registra fatos**, não decide; o servidor revalida ao sincronizar.
