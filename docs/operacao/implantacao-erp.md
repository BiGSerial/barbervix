# Implantação e backup — entregas do ERP (1.24–1.33)

Roteiro para **preparar** a implantação. Nenhum deploy em produção foi feito nesta branch.

## Antes de subir
1. Backup do banco central e de cada banco de barbearia (`pg_dump -Fc`), mais a chave
   `TENANT_CREDENTIALS_KEY` e a `APP_KEY` guardadas **separadas** dos dumps (ADR-0009). A `APP_KEY`
   cifra CPF/CNPJ, e-mails, telefones e o XML dos rascunhos de DPS: sem ela esses dados não voltam.
2. Backup de `storage/app/private` (documentos 1.27 e pacotes do contador 1.31). Os pacotes podem ser
   gerados de novo a partir da versão encerrada; os documentos, não.

## Subir
```bash
cd backend && composer install --no-dev -o
php artisan migrate --force                 # banco central
php artisan barbervix:tenants-migrate       # bancos das barbearias
php artisan barbervix:ledger-rebuild        # idempotente: registro financeiro das operações antigas
php artisan barbervix:nfse-schemas          # XSD oficiais da NFS-e (confere SHA-256); opcional enquanto a NFS-e não for usada
php artisan config:cache && php artisan route:cache
cd ../web && npm ci && npm run build
```

## Processos e agenda
- **Fila** (`php artisan queue:work`): obrigatória para o pacote do contador (1.31) e os avisos por
  e-mail ao contador (1.30).
- **Agendador** (`php artisan schedule:run` a cada minuto):
  - `barbervix:documents-purge` às 04:10;
  - `barbervix:exports-purge` às 04:20;
  - `barbervix:finance-recurring`;
  - as rotinas anteriores.

## Variáveis novas
| Variável | Produção | Observação |
|---|---|---|
| `NFSE_SCHEMA_PATH` | opcional | pasta dos XSD (padrão `storage/app/fiscal/nfse/1.02`) |
| `CHECKOUT_SIMULATOR` | `false` | ignorado em `APP_ENV=production` de qualquer forma |

Nenhuma credencial de governo, certificado ICP-Brasil, CSC ou token de operadora é usada nesta versão.

## Restauração (teste periódico)
1. Restaure os dumps num ambiente isolado.
2. Recoloque `APP_KEY`, `TENANT_CREDENTIALS_KEY` e `storage/app/private`.
3. Rode `php artisan barbervix:tenants-migrate`.
4. Confira:
   - um DRE;
   - um encerramento (o SHA-256 da versão deve bater com `period_closing_versions.sha256`);
   - o download de um documento.

## Recuperar uma barbearia cujo provisionamento falhou

O provisionamento padrão cria a role `bv_t_<UUID sem hífens>` como proprietária do banco. Se a
role do provisionador não puder fazer `SET ROLE` para ela, conecte ao Postgres como superuser ou
outro administrador autorizado e conceda somente a opção necessária, substituindo pelo nome real
da role do tenant e pelo valor atual de `TENANT_ADMIN_USERNAME`:

```sql
GRANT "bv_t_<uuid-sem-hifens>" TO "barbervix_provisioner"
    WITH ADMIN FALSE, INHERIT FALSE, SET TRUE;
```

O nome do banco e da role é o UUID da organização em minúsculas, sem hífens. Depois do grant, tente
novamente o provisionamento pelo painel. A correção automática no fluxo comum fará o grant mínimo
para novas roles; esta instrução é para recuperar uma role criada antes da correção. Não reutilize
o grant manual mais amplo `ADMIN TRUE, INHERIT TRUE` quando o objetivo for apenas `SET ROLE`.

## Volta atrás
- As migrações novas têm `down`. Prefira restaurar o backup: o registro financeiro e as versões de
  encerramento são somente inclusão.
- Desligar uma função: tire as permissões do perfil (`nfse.*`, `accounting.*`) ou deixe
  `CHECKOUT_SIMULATOR=false`.
