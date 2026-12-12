# ADR-0008 — Um banco por barbearia, banco central e endereço por subdomínio

**Status:** aceita (2026-12-08). Substitui a decisão de "banco único" da ADR-0002. As regras de
isolamento por organização da ADR-0002 continuam valendo **dentro** de cada banco, como segunda
barreira.

## Contexto
O BarberVix vai ser oferecido a várias barbearias. O dono do produto quer **isolamento forte**: os
dados de uma barbearia não ficam no mesmo banco que os de outra. Também quer poder entregar à
barbearia o banco dela (portabilidade, ADR-0009). Por enquanto não há cobrança nem planos.

## Decisão

### Dois tipos de banco
| Banco | Nome | Conteúdo |
|---|---|---|
| **Central** | `barbervix` (`DB_DATABASE`) | contas (`users`: e-mail cifrado + índice cego, senha, 2FA futuro), sessões e tokens, **registro das barbearias** (`organizations`: id, nome, endereço, situação, banco, chaves de recurso), **índice de vínculos** (`organization_user`: conta × barbearia × situação), credenciais cifradas dos bancos (ADR-0009), filas de jobs, administradores da Vixforge |
| **Da barbearia** | `bv_t_<uuid sem hífens>` | tudo o que é da operação: unidades, equipe (vínculos, papéis, convites), clientes, agenda, fila, comandas, caixa, comissões, produtos, auditoria da barbearia, configurações (marca, preços, tema) |

- O nome do banco vem **sempre do UUID** da barbearia, nunca do nome ou do endereço digitado.
- Cada banco da barbearia tem um **usuário próprio** do Postgres (`bv_t_<uuid>`), com permissão só
  no próprio banco. A senha é aleatória (32 bytes) e fica no central, cifrada (ADR-0009).
- O schema é o mesmo no central e em todos os bancos de barbearia (uma pasta de migrations só).
  Tabelas que não são do lado em questão ficam vazias: a operação vazia no central, contas e
  credenciais vazias na barbearia. Isso mantém um único caminho de migrations, e o banco entregue na
  exportação tem o mesmo formato do BarberVix.
- O banco da barbearia guarda uma **cópia** da linha dela em `organizations`, só para as chaves
  estrangeiras. Quem vale é o registro central (marca, tema, preços, situação).

### Contas e vínculos
- A conta (login) é **global**: uma pessoa pode trabalhar em mais de uma barbearia com o mesmo e-mail.
- O vínculo completo (papel, unidades) fica no banco da barbearia. O central guarda só o **índice**
  `organization_user`, para listar as barbearias da pessoa no login e em `/me` sem abrir todos os
  bancos. Esse índice é atualizado na mesma operação que cria, suspende ou encerra o vínculo
  (padrão *outbox*: se a gravação no central falhar, um job reconcilia).
- No banco da barbearia, a tabela `users` é um **espelho de perfil** (id, nome, foto, situação), **sem
  credenciais e sem e-mail**. Ele existe para as chaves estrangeiras (quem fez, quem atendeu) e para
  os nomes no histórico. O espelho é atualizado quando a conta muda de nome ou foto.

### Endereço
- Cada barbearia tem um endereço `<endereco>.barbervix.com.br` (DNS curinga e certificado curinga).
  O endereço é único, com 3 a 40 caracteres (`a-z`, `0-9` e hífen), sem palavras reservadas (`admin`,
  `api`, `www`, `app`, `demo`, `mail`, `vixforge`…).
- O endereço **só identifica** qual barbearia abrir: mostra a marca na tela de entrada e escolhe a
  barbearia depois do login. **Não autoriza nada**: o acesso continua exigindo vínculo ativo (ADR-0002).
  Endereço desconhecido → página genérica, sem revelar se existe.
- Trocar o endereço é permitido (pelo painel Vixforge). O anterior fica reservado por 90 dias e
  redireciona.
- A API continua em `/api/v1/organizations/{id}/…`. O subdomínio não muda o contrato da API.

### Conexão por requisição
- O middleware `ResolveOrganization` encontra a barbearia no central, confere o índice e abre a
  conexão `tenant` com as credenciais dela, que passa a ser a **conexão padrão** até o fim da
  requisição (`Tenancy::enter/leave`). Lá dentro, confere o vínculo de novo. Os modelos da operação
  não mudam; só `User` e `Organization` ficam fixos no central (`OnCentralConnection`).
- Rotas públicas sem barbearia na URL (TV, check-in, convite por link) acham o banco pelo endereço
  (`ResolveSiteOrganization`).
- Gravações no registro central durante uma requisição da barbearia (marca, logo, política de
  preços) usam uma transação do central que envolve a da barbearia. Duas bases não têm transação
  única: a do central confirma por último, e o índice é gravado depois da confirmação da barbearia.
- Jobs e comandos recebem o id da barbearia e abrem a conexão do mesmo jeito (`Tenancy::run($org, fn)`).
  Nenhum job atravessa duas barbearias.
- Tempo real (Reverb): os canais já levam o id da unidade e da barbearia, sem mudança.

### Ciclo de vida da barbearia
`provisioning` → `ready` → (`suspended` | `closing`) → `closed`.
- **Provisionar** (job `ProvisionTenant`): cria o usuário e o banco, roda as migrations de `tenant/`,
  cria os dados iniciais (papéis, categorias, unidade inicial) e marca `ready`. O endereço só passa a
  responder em `ready`. Se algo falhar, marca `failed` e pode ser repetido: cada passo verifica se já
  foi feito.
- **Migrations:** `barbervix:tenants-migrate` roda as migrations de `tenant/` em todas as barbearias
  `ready`, uma por vez, e registra falhas sem parar as demais. No deploy, roda depois das migrations
  do central.
- **Suspender:** o endereço mostra "indisponível", ninguém entra, e os dados ficam intactos.
- **Encerrar:** a exportação (ADR-0009) é oferecida antes. Depois de 30 dias, o banco é apagado.
  O registro central fica, anonimizado.

### Modo de implantação
`TENANCY_DATABASES=false` (padrão em desenvolvimento e na maior parte dos testes) mantém tudo num
banco só. Com `true`, cada barbearia usa o próprio banco. O código é o mesmo nos dois modos, e a
suíte tem testes nos dois.

**Pendente:** `barbervix:tenants-split`, para copiar barbearias de um banco único já em produção.
Hoje não há produção no modo de banco único, então a primeira implantação já sobe com `true`. O
comando só será feito se isso mudar.

## Fases de entrega
| Fase | Conteúdo |
|---|---|
| S1 ✓ | ADR-0008/0009, registro e endereço no central, `TenantCredentials`, job de provisionamento, `tenants-migrate`, resolução por subdomínio |
| S2 ✓ | conexão `tenant` por requisição, job e comando; espelho de perfil; índice `organization_user` e `invitation_index`; rotas públicas pelo endereço (`tenants-split` só se houver produção em banco único) |
| S3 | painel Vixforge (cadastrar barbearia, acompanhar provisionamento, suspender, trocar endereço, chaves de recurso) |
| S4 | barbearia de demonstração restaurável (dados sempre relativos a hoje) |
| S5 | serviço de e-mail transacional (convites, redefinição de senha, aviso de exportação pronta) |
| S6 | exportação do banco da barbearia (ADR-0009) |

## Alternativas
- **Schema por barbearia no mesmo banco:** menos isolamento (mesmo usuário e mesmo backup) e não
  atende a entrega do banco à barbearia.
- **Banco único com RLS:** isolamento lógico apenas. Descartado pelo pedido de isolamento forte.
- **Keycloak para identidade:** descartado por ora. A conta continua no central (ADR-0004).

## Consequências
- Mais operação: backup por banco, migrations por banco e limite de conexões (usar PgBouncer em modo
  transação quando passar de algumas dezenas de barbearias).
- Relatórios entre barbearias (painel Vixforge) só com dados agregados do central, nunca lendo os
  bancos das barbearias.
- Testes de isolamento continuam obrigatórios. Os testes de provisionamento criam e apagam bancos
  reais.
