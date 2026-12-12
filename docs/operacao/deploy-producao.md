# Deploy de produção — GitHub Actions

Este workflow substitui o build manual gradual por releases identificados pelo SHA do commit.
Ele **não foi executado em produção**. O arquivo fica inativo até existir a branch `main`;
hoje a base de desenvolvimento é `develop`. Deploy só dispara por `push` em `main`;
pull requests executam a CI existente, sem SSH nem alteração do servidor.

## Como a release funciona

1. Actions baixa exatamente o commit publicado em `main`, cria um arquivo sem metadados Git
   e o envia por SSH ao home do usuário de deploy.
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
   verifica `http://127.0.0.1:8081/up` e a porta Reverb `127.0.0.1:8082`. Se ativação ou health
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

## Como confirmar o acesso sem deploy

O workflow manual `Check production access` usa o Environment `production` e os mesmos segredos SSH,
com host key pinning, `BatchMode` e `StrictHostKeyChecking`. Ele só tenta SSH e executa
`sudo -n /usr/local/sbin/barbervix-deploy --check`. Não faz checkout de código, SCP, upload,
extração, build, backup, migration, restart ou troca de imagens. O wrapper `--check` faz apenas
leituras: verifica acesso não interativo ao sudo, ownership/permissões do wrapper, arquivos e
diretórios externos, Compose/Docker, imagens e serviços atuais, ferramentas de backup Postgres,
`/up` e a porta Reverb. A saída do SSH é suprimida para não registrar host, usuário, mensagens do
servidor ou segredos.

O teste confirma autenticação SSH Actions→host e pré-requisitos de leitura/execução; não prova que
o SCP conseguirá gravar o arquivo da release no home do usuário nem que os Dockerfiles conseguem
construir as imagens. Essa prova exigiria upload/build, que não fazem parte do modo somente leitura.
O teste não foi disparado nesta alteração. O workflow manual ficará disponível no GitHub Actions
depois de entrar na branch padrão; só o execute em uma ref confiável e após configurar revisores e
restrição de branches no Environment `production`. O teste falhará até o administrador instalar o
wrapper e conceder sua chamada por `sudo -n`, como descrito abaixo.

## Preparação do host

Antes de criar/publicar `main`, há um bloqueio operacional confirmado no host atual:

- `/srv/barbervix/shared/run` está `root:root 0755`; o SSH user não consegue enviar o arquivo ali.
- `/srv/barbervix/shared/env` está `root:root 0700`; o SSH user não pode ler o env_file do Compose.
- Os comandos `sudo docker ...` pedem senha interativa; Actions não pode responder a esse prompt.

Por isso o workflow envia o arquivo de release ao home do usuário SSH e chama
`sudo -n /usr/local/sbin/barbervix-deploy`. Sem o wrapper e uma regra sudo sem prompt, o job
falha antes de tocar no Compose. O arquivo `scripts/barbervix-deploy-root-wrapper.sh` é a proposta
para instalar como wrapper root-owned; ele valida SHA, caminho/owner do arquivo e entradas do tar,
extrai para `/srv/barbervix/releases/<SHA>` e chama o deploy.

Preparação mínima pelo administrador do host, substituindo `<deploy-user>` pelo usuário SSH real:

```bash
sudo install -o root -g root -m 0755 scripts/barbervix-deploy-root-wrapper.sh /usr/local/sbin/barbervix-deploy
sudo visudo -f /etc/sudoers.d/barbervix-deploy
```

Conteúdo da regra sudoers:

```sudoers
<deploy-user> ALL=(root) NOPASSWD: /usr/local/sbin/barbervix-deploy *
```

Valide a regra com `visudo -c`. A permissão do wrapper deve ficar restrita ao usuário dedicado.
Esse wrapper executa código da branch protegida como root e usa Docker; na prática, a chave de
deploy tem autoridade administrativa sobre o host. Configure proteção/revisão da branch `main`,
revisão do GitHub Environment `production`, proteja a chave Actions→host e não reutilize uma chave
do servidor→GitHub. Acesso SSH servidor→GitHub não habilita a conexão inversa do runner.

Também confirme:

- As imagens atuais `barbervix-app:dc98a4b` e `barbervix-web:dc98a4b` estão locais para o primeiro
  rollback.
- Existem `shared/run`, `shared/backups`, `shared/storage`, `shared/env`, a release `initial`,
  o Compose confiável, os dois Dockerfiles externos e `reverb.php`. O wrapper/script cria
  `shared/backups/deploy`.
- O env_file tem `APP_KEY` e `TENANT_CREDENTIALS_KEY` não vazias. Faça backup seguro dessas chaves
  separado dos dumps; sem elas, dados cifrados não podem ser recuperados.
- O host tem `curl`, `jq`, `flock`, `tar`, `sha256sum`, Docker Compose v2 e ferramentas Postgres
  (`pg_dumpall`, `pg_dump`, `psql`). O usuário Postgres do container consegue executar dumps.
- A porta local 8081 serve o health endpoint Laravel `/up`; Reverb escuta em `127.0.0.1:8082`.
  O script verifica ambos depois da troca.

Os Dockerfiles em `/opt/barbervix/trusted/build` não estão no repositório. Confirme que aceitam a
raiz de cada release como build context e que os `COPY` usam caminhos relativos a essa raiz. Se
puxarem imagens privadas, as credenciais de registry precisam existir no host. O workflow preserva
os caminhos Dockerfile do Compose e troca somente build context e tags; não reescreve nem inspeciona
esses arquivos externos.

O Compose confiável ainda declara as tags fixas atuais (`dc98a4b`). A pipeline usa um override por
release em `/srv/barbervix/shared/run/compose-<SHA>.yaml`. Depois do primeiro deploy, comandos
operacionais de Compose devem sempre usar o arquivo base **e** o override da release atual, por
exemplo:

```bash
docker compose -f /opt/barbervix/trusted/compose.prod.yaml \
  -f /srv/barbervix/shared/run/compose-<SHA-atual>.yaml ps
```

Usar só o Compose base pode recriar serviços com as tags fixas antigas.

## Rollback e limites

Rollback automático e manual restauram a imagem PHP e web anteriores. Para rollback manual, conecte
como o usuário SSH de deploy e use o wrapper:

```bash
sudo -n /usr/local/sbin/barbervix-deploy --rollback <SHA-atual>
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
