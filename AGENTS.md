# BarberVix — regras do repositório

Vale para qualquer pessoa ou ferramenta que contribua com este código.

## Regras inegociáveis

1. **Autoria:** nenhum agente de IA se coloca como colaborador ou co-autor. Sem `Co-Authored-By`,
   "Generated with…" ou atribuição de IA em commits, PRs, documentos ou cabeçalhos de arquivo.
2. **Regra de negócio só no backend.** Web, PWA, futuro app Android e painel de TV apenas exibem
   e enviam dados. Disponibilidade, preços, totais, comissões, fila, raio de check-in e permissões
   são calculados no servidor. O servidor também informa as ações possíveis (`allowed_actions`).
   Validação no front é só conforto; a que vale é a do servidor.
3. **Segurança revisada em toda entrega** — ver `docs/seguranca/checklist.md`.
4. **LGPD desde o desenho** — ver `docs/lgpd/`. Nunca afirmar "100% compatível com a LGPD".
5. **Sem custódia ou intermediação financeira.** BarberVix não recebe, custodia, processa como operadora ou movimenta recursos de terceiros. Caixa manual preservado; comunicação opcional com provedores externos apenas nos limites da ADR-0006 revisada e da especificação Self-Checkout. Sem split, fee por venda, repasses ou transferências.
6. **Nada de funcionalidade financeira, de pagamento ou de dados pessoais sem regras e estados de erro definidos** em `docs/`.

## Estrutura

```
backend/   Laravel 13 (PHP 8.4) — API /api/v1, regras de negócio, PostgreSQL 17
web/       SPA React + TypeScript (Vite) — interface da equipe; PWA nas próximas entregas
docs/      ADRs, regras por etapa, LGPD, segurança, API
```

## Convenções do backend

- Regra de negócio em `app/Actions/*` (uma classe por caso de uso), chamada pelos controllers.
  Controllers só autorizam, validam (FormRequest) e serializam (Resources).
- Todo modelo de dados de cliente/operação usa `BelongsToOrganization` (isolamento por organização
  com falha fechada). Unidade é checada com `TenantContext::canAccessUnit()`.
- IDs UUID v7. Datas `timestamptz` em UTC; exibição no fuso da unidade. Dinheiro em centavos (`bigint`).
- Ação crítica => `AuditLogger::record()` **dentro da mesma transação**.
- Erros de regra: `BusinessRuleException(code, mensagem, status)`. Formato de erro da API:
  `{"error": {"code", "message", "fields?"}}`.
- Dado pessoal (e-mail, telefone) cifrado + índice cego (`BlindIndex`). Nunca em logs nem auditoria.

## Comandos

```bash
docker compose up -d                       # Postgres 17 + Redis
cd backend && composer install && php artisan migrate --seed && php artisan serve
cd backend && php artisan reverb:start       # tempo real (fila, agenda, painel da TV) em :8080
cd web && npm install && npm run dev       # http://localhost:5173
cd backend && ./vendor/bin/pest            # testes (banco barbervix_test)
cd backend && ./vendor/bin/phpstan analyse && ./vendor/bin/pint --test
cd web && npm run typecheck && npm run lint && npm run build
```

Definição de pronto de cada entrega: testes, Larastan, Pint, build do web, checklist de segurança e
LGPD revisados, `docs/` atualizado (incluindo limitações e decisões pendentes) e o **manual de uso**
(`docs/manual/`) com o capítulo e as fotos da entrega. As fotos saem de
`cd web && npm run manual:capturas`, **só** com o banco local de demonstração (dados fictícios).

Para entregas contábeis/fiscais, ler primeiro [handoff](docs/etapa-1/handoff-contabil-fiscal.md) e suas referências. Não emitir documentos em produção durante testes; confirmar contratos governamentais vigentes antes da homologação.

Para Self-Checkout, ler [especificação e gates](docs/etapa-1/self-checkout.md). Não usar credenciais de produção em testes nem realizar pagamentos reais.
