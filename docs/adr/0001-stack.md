# ADR-0001 — Stack e formato do produto

**Status:** aceita (2026-12-07)

## Contexto
Repositório vazio. Público da equipe e dos clientes usa majoritariamente iPhone. Haverá, mais adiante,
avaliação de app Android nativo. É necessário funcionar sem internet em contingência (ADR-0007).

## Decisão
- **Backend:** Laravel 13 (PHP 8.4), monólito modular, API REST versionada `/api/v1`.
- **Banco:** PostgreSQL 17 — restrições de exclusão (`btree_gist`) contra dupla reserva, travas de linha
  (`FOR UPDATE SKIP LOCKED`) para a fila, `jsonb`, `timestamptz`, gatilhos (auditoria imutável).
- **Cache/filas/sessão:** Redis. **Tempo real:** Laravel Reverb (a partir da entrega 1.5).
- **Interface:** SPA React + TypeScript (Vite, Tailwind) consumindo **só** a API. PWA a partir das
  entregas do cliente/offline. Inertia foi descartado: a tela precisa funcionar sem o servidor em
  contingência e a mesma API servirá o futuro app Android (Kotlin + Jetpack Compose).
- **Testes:** Pest no Postgres real (as regras dependem de recursos do Postgres). Larastan nível 7. Pint.

## Consequências
- Um contrato de API é a fronteira única entre interface e regras; mudanças nele precisam ser compatíveis.
- Dev local: Docker só para Postgres/Redis; PHP e Node no host.
