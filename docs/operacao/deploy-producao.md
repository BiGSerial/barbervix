# Deploy de produção — GitHub Actions

Este workflow substitui o build manual gradual por releases identificados pelo SHA do commit.
Ele **não foi executado em produção**. O arquivo fica inativo até existir a branch `main`;
hoje a base de desenvolvimento é `develop`. Deploy só dispara por `push` em `main`;
pull requests executam a CI existente, sem SSH nem alteração do servidor.

## Como a release funciona

1. Actions baixa exatamente o commit publicado em `main`, cria um arquivo sem metadados Git
   e o envia por SSH para `/srv/barbervix/shared/run`.
2. O host extrai o código em `/srv/barbervix/releases/<SHA>`. O script usa o Compose confiável
   `/opt/barbervix/trusted/compose.prod.yaml` e mantém os Dockerfiles externos em
   `/opt/barbervix/trusted/build/{backend,web}.Dockerfile`.
3. Um override Compose muda o build context para a release e dá tags imutáveis
   `barbervix-app:<SHA>` e `barbervix-web:<SHA>`. App, worker, scheduler e Reverb usam a mesma
   imagem PHP da release. O Compose e os arquivos de segredos externos não são substituídos.
4. Antes de qualquer migration, o script exige backup de globals do Postgres, de cada banco
   (formato custom `pg_dump -Fc`) e de `shared/storage`. Arquivos ficam com permissões restritas
   em `/srv/barbervix/shared/backups/deploy`; o script grava um manifesto SHA-256. Uma falha no
   backup interrompe o deploy.
5. A imagem nova executa `migrate --force`, `barbervix:tenants-migrate` e
   `barbervix:ledger-rebuild`. O esquema NFSe é opcional; habilite a variável do repositório
   `PROD_NFSE_SCHEMAS=true` somente se o recurso estiver em uso.
6. O Compose substitui os processos pela imagem nova, aquece `config:cache` e `route:cache`,
   verifica `http://127.0.0.1:8081/up` e a porta Reverb `127.0.0.1:8082). Se ativação ou health
   check falhar, tenta restaurar as imagens que estavam em execução antes da release.
7. Imagens e releases anteriores não são removidas. `shared/run/last-good.json` e
   `shared/run/rollback.json` registram a release atual e a anterior.

O proxy Caddy continua apontando para `127.0.0.1:8081`; o deploy não altera Caddy, DNS ou TLS.
As portas Postgres/Redis e os volumes compartilhados também não são publicados/modificados pelo
workflow.

## Preparação do GitHub

Crie o environment `production` no repositório. Configure revisão manual/regras de proteção
nesse environment se quiser exigir aprovação antes do job; sem isso, um push à `main` inicia o job
automaticamente. Cadastre estes **environment secrets**:

| Secret | Conteúdo |
|---|---|
| `PROD_SSH_HOST` | IP ou hostname real do servidor |
| `PROD_SSH_USER` | usuário dedicado para o deploy |
| `PROD_SSH_PRIVATE_KEY` | chave privada usada pelo runner GitHub Actions |
| `PROD_SSH_KNOWN_HOSTS` | linha(s) de host key obtida(s) e conferida(s) por canal seguro |

Opcionalmente, configure environment variables `PROD_SSH_PORT` (padrão 22) e
`PROD_NFSE_SCHEMAS` (`true` ou `false`, padrão `false`). Não coloque valores ou chaves neste
repositório. O host key pinning usa `PROD_SSH_KNOWN_HOSTS`; o workflow não confia em
`ssh-keyscan` feito durante o deploy.

Acesso SSH **servidor → GitHub** e **GitHub Actions → servidor** são conexões separadas. Este fluxo
empacota o checkout do runner e o envia ao servidor; ele não usa a chave GitHub que eventualmente
já exista no host. A chave Actions precisa autorizar o usuário remoto de deploy.

## Preparação do host

Antes de criar/publicar `main`, confira no servidor:

- O usuário SSH tem escrita nos diretórios `/srv/barbervix/releases` e
  `/srv/barbervix/shared/run`, leitura do Compose confiável, dos Dockerfiles, do
  `reverb.php` e do `shared/env/barbervix.env`, além de acesso ao Docker e ao Compose.
  Acesso ao socket Docker equivale a privilégio administrativo; restrinja a chave e o usuário.
- Existem `shared/run`, `shared/backups`, `shared/storage` e `shared/env`; o script cria
  `shared/backups/deploy`. A release `initial` e os serviços atuais continuam preservados.
- O arquivo de ambiente tem `APP_KEY` e `TENANT_CREDENTIALS_KEY` não vazias. Faça backup
  seguro dessas chaves separado dos dumps; sem elas, dados cifrados não podem ser recuperados.
- As imagens atuais `barbervix-app:dc98a4b` e `barbervix-web:dc98a4b` estão locais para formar o
  primeiro rollback.
- `curl`, `jq`, `flock`, `tar`, `sha256sum`, Docker Compose v2 e ferramentas Postgres
  (`pg_dumpall`, `pg_dump`, `psql`) estão disponíveis. O serviço Postgres aceita essas operações
  com o usuário `POSTGRES_USER` do container.
- O usuário de deploy consegue criar arquivos em `shared/run` e invocar `docker compose` com o
  Compose confiável e o env_file de produção.

Os Dockerfiles em `/opt/barbervix/trusted/build` não estão no repositório. Confirme que eles aceitam
a raiz de cada release como build context e que as instruções `COPY` usam caminhos relativos a essa
raiz. Se puxarem imagens privadas, credenciais de registry já precisam existir no host. O workflow
preserva os caminhos Dockerfile do Compose e troca somente o build context; não reescreve nem
inspeciona esses arquivos externos.

## Rollback e limites

Rollback automático e manual restauram a imagem PHP e web anteriores. Para rollback manual, conecte
ao host com o mesmo usuário autorizado e execute a cópia do script da release atual:

```bash
bash /srv/barbervix/releases/<SHA-atual>/scripts/rollback-production.sh
```

A restauração não executa migrations `down` nem restaura banco automaticamente. O manual de
implantação recomenda restaurar backup para dados financeiros/auditáveis. Portanto, migrations
precisam ser compatíveis com a imagem anterior durante a janela de rollback. Se uma migration
falhar, os containers ativos ainda ficam na versão antiga e o job para; porém uma migration pode ter
alterado parte do banco antes de falhar. O backup permanece para recuperação controlada. Se o health
check falhar após trocar as imagens, o script tenta voltar às imagens anteriores, mas mantém o
schema migrado. Revise compatibilidade e plano de restauração de cada migration antes de publicar.

Backups são sensíveis, ficam inicialmente no disco local e não são eliminados pelo deploy. Configure
cópia criptografada fora do host, teste restauração isolada e política de retenção antes de usar o
workflow em produção. O workflow não grava `.env`, chaves ou credenciais GitHub no código-fonte,
nas tags de imagem ou no arquivo de release.
