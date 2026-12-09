# ADR-0009 — Credenciais dos bancos das barbearias e exportação do banco

**Status:** aceita (2026-12-08)

## Contexto
Com um banco por barbearia (ADR-0008), cada banco tem usuário e senha próprios, e o servidor precisa
dessas senhas para abrir a conexão. A barbearia também pode pedir **o próprio banco** para levar a
outro sistema (portabilidade, LGPD art. 18, V, para os dados pessoais que ela controla).

## Decisão — credenciais

### Começar sem cofre
- As senhas ficam no banco central (`tenant_credentials`), **cifradas** (AES-256-GCM via `Encrypter`
  do Laravel) com uma chave **própria**, `TENANT_CREDENTIALS_KEY`, diferente da `APP_KEY`. Vazar a
  `APP_KEY` (sessões, cookies) não revela as senhas dos bancos, e vice-versa.
- O acesso passa só pela interface `TenantCredentials` (`for(Organization)`, `create(Organization)`,
  `rotate(Organization)`, `forget(Organization)`). A implementação inicial é
  `EncryptedTenantCredentials`. Trocar por OpenBao, AWS Secrets Manager ou KMS mais adiante é trocar a
  implementação, sem mudar quem usa.
- Sem `TENANT_CREDENTIALS_KEY`, o provisionamento falha fechado (`tenant_key_missing`). Ele nunca usa
  a `APP_KEY` como reserva.
- A senha nunca vai para log, auditoria, resposta de API ou mensagem de erro. Erro de conexão é
  registrado com o id da barbearia, não com a DSN.
- **Rotação:** `barbervix:tenants-rotate {org?}` gera uma senha nova (`ALTER ROLE … PASSWORD`) e
  grava a cifrada na mesma operação. Também há rotação da chave (`--rekey`): decifra com a antiga e
  cifra com a nova, com as duas chaves configuradas durante a troca.
- O usuário que cria bancos (`TENANT_ADMIN_*`, com `CREATEDB CREATEROLE`) é separado do usuário da
  aplicação e só é usado pelo job de provisionamento e pelo comando de encerramento.

## Decisão — exportação do banco (fase S6)
- Quem pode pedir: só o **proprietário** da barbearia, com a senha confirmada. O pedido vai para a
  auditoria.
- O job gera um **pacote**: dump SQL do schema e dos dados, mais um JSON por tabela e um `LEIA-ME`
  com a versão do schema.
- **Campos cifrados saem legíveis** (telefone, e-mail, observações): o job decifra com a chave da
  aplicação. Sem isso o pacote seria inútil fora do BarberVix.
- **Ficam de fora:**
  - hashes de senha e de PIN;
  - índices cegos (`*_hash`);
  - tokens (TV, contingência, convites, sessões);
  - assinaturas de link;
  - chaves de idempotência.
  O espelho de perfil (ADR-0008) sai só com o nome.
- **Fotos e logo** vão junto, como arquivos.
- O pacote é cifrado com uma senha mostrada **uma vez** ao proprietário. O download é por link
  assinado, vale 24 horas e só para o proprietário. O arquivo é apagado em 7 dias.
- Um pedido por vez. Os pedidos e downloads ficam na auditoria (sem a senha do pacote).

## Alternativas
- **OpenBao desde o início:** mais seguro, mas mais um serviço para operar antes de ter clientes.
  Fica para quando houver produção com várias barbearias.
- **Mesmo usuário Postgres para todos os bancos:** mais simples, mas uma credencial vazada abre
  todos. Descartado.

## Consequências
- `TENANT_CREDENTIALS_KEY` entra no checklist de implantação e precisa de backup **separado** do
  backup do banco central. Sem ela, os bancos ficam inacessíveis pela aplicação, embora o
  administrador do Postgres ainda consiga recuperá-los.
- Sem cofre, quem obtiver ao mesmo tempo o banco central **e** a chave lê as senhas. Mitigações:
  - a chave fica só em variável de ambiente do servidor da aplicação;
  - o central não é exposto;
  - as senhas são rotacionadas periodicamente.
