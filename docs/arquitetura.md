# Arquitetura

```
[SPA web / PWA]  [TV (painel)]  [Android — futuro]
        \             |              /
         \            |             /
          HTTPS  /api/v1  (+ websocket Reverb: avisos "mudou" sem dados pessoais)
                      |
              Laravel 13 (backend/)
   Controllers → FormRequests → Actions (regras) → Models
          |               |                |
   AuditLogger      TenantContext     BusinessRuleException
                      |
          PostgreSQL 17        Redis (sessão, cache, filas)
```

## Módulos (evolução por entrega)
| Módulo | Entrega | Situação |
|---|---|---|
| Acesso, organizações, unidades, auditoria | 1.1 | **implementado** |
| Catálogo (profissionais, serviços, estações, expedientes) | 1.2 | **implementado** |
| Agenda | 1.3 | **implementado** |
| Presença e fila | 1.4 | **implementado** |
| Painel de chamadas | 1.5 | **implementado** |
| Atendimento e comanda | 1.6 | **implementado** |
| Caixa | 1.7 | **implementado** |
| Comissão básica | 1.8 | **implementado** |
| Contingência offline / PWA | 1.9 | **implementado** (ADR-0007) |
| Produtos, estoque e venda na comanda | 1.10 | **implementado** (`StockLedger` é o único caminho que muda saldo) |

## Organização do código (backend)
- `app/Domain` — enums e conceitos do domínio (ex.: `Permission`, `SystemRole`).
- `app/Actions` — casos de uso (únicos lugares com regra de negócio), transacionais e auditados.
- `app/Http` — controllers finos, FormRequests (validação + autorização inicial), Resources (saída + `allowed_actions`).
- `app/Support` — infraestrutura transversal (`TenantContext`, `BlindIndex`).
- `app/Audit`, `app/Logging` — auditoria e redação de dados pessoais em logs.

## Modelo de dados (1.1)
- `users` (identidade global da equipe; e-mail cifrado + `email_hash`)
- `organizations` → `units` (fuso, endereço, coordenadas da unidade, raio de check-in)
- `roles` (por organização; permissões em `jsonb`) ← `memberships` (usuário × organização × papel, `all_units`)
  ← `membership_units`
- `audit_logs` (somente inserção, garantido por gatilho)
- `personal_access_tokens`, `sessions`, `cache`, `jobs` (infraestrutura)
