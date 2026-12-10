# Inventário de tratamentos de dados pessoais

> Documento de apoio ao **controlador** (cada barbearia/organização). Bases legais aqui são **sugestões
> técnicas** e precisam ser validadas pelo encarregado (DPO) ou assessoria jurídica da organização.
> O BarberVix atua como **operador** para os dados que as organizações inserem. Funcionalidades do sistema,
> sozinhas, não tornam ninguém "compatível com a LGPD": conformidade depende também de contratos,
> processos, treinamento e configuração.

| # | Dado | Titular | Finalidade | Base legal sugerida (art. 7º) | Onde/como | Quem acessa | Retenção |
|---|---|---|---|---|---|---|---|
| T1 | Nome | Equipe | Identificar o usuário no sistema e na auditoria | Execução de contrato (V) / legítimo interesse (IX) | `users.name` | Gestores da organização | Enquanto houver vínculo + prazo de auditoria |
| T2 | E-mail | Equipe | Login e comunicação operacional | Execução de contrato (V) | `users.email` **cifrado**, `email_hash` (HMAC) | Próprio usuário; quem tem `members.manage` | Idem T1 |
| T3 | Senha (hash) | Equipe | Autenticação | Execução de contrato (V) | Argon2id | Ninguém (não reversível) | Até exclusão da conta |
| T4 | IP e identificador de requisição | Equipe | Segurança, prevenção a fraude, investigação de incidentes | Legítimo interesse (IX) / art. 37 (registro das operações) | `audit_logs.ip_address`, `sessions` | Não exposto na API; suporte em incidente | A definir (`retencao.md`) |
| T5 | Ações realizadas (auditoria) | Equipe | Rastreabilidade e controle (financeiro, acessos) | Legítimo interesse (IX); cumprimento de obrigação legal (II) para registros financeiros | `audit_logs` (sem e-mail/telefone/senha) | `audit.view` | A definir (`retencao.md`) |
| T6 | Coordenadas da **unidade** | — (não é dado pessoal) | Check-in por proximidade | — | `units.latitude/longitude` | `units.view` | — |
| T7 | Preferências de exibição (tema, tamanho do texto, densidade, tela inicial, reduzir animações) | Equipe | Acessibilidade e conforto de uso | Execução de contrato (V) | `users.preferences` (jsonb, lista fechada de valores) | Só a própria pessoa | Até exclusão da conta |
| T8 | Logo da barbearia | — (dado da empresa) | Identidade visual | — | Disco privado, regravado como PNG ≤512 px **sem metadados** (EXIF/GPS descartados) | Membros ativos da organização | Até troca/remoção (arquivo antigo é apagado) |
| T9 | Nome de exibição do profissional | Equipe | Agenda, painel e app do cliente | Execução de contrato (V) | `professionals.display_name` (o profissional escolhe como aparece, ex.: "João S.") | Membros da organização; futuramente clientes e painel | Enquanto ativo + histórico de atendimentos |
| T10 | Expediente, folgas e férias | Equipe | Organizar a agenda | Execução de contrato (V) | `work_schedules`, `time_blocks` | `professionals.view`; observação só para quem gerencia | A definir (`retencao.md`) |
| T11 | Cliente: nome, celular, e-mail | Clientes | Agendar e avisar sobre o horário | Execução de contrato / procedimentos preliminares (V) | `clients.name`; `phone`/`email` **cifrados** + índice cego (HMAC) | Nome: quem vê a agenda; contato: `clients.view` (recepção, gerência) | A definir (`retencao.md`) |
| T12 | Agendamentos do cliente | Clientes | Organizar o atendimento; histórico para a recepção | Execução de contrato (V) | `appointments`, `appointment_services` (observação ≤200, sem dado sensível) | Quem vê a agenda (profissional: só os próprios) | A definir (`retencao.md`) |
| T13 | Presença na unidade (horário de chegada, chamada, atendimento) | Clientes | Organizar a fila e o atendimento | Execução de contrato (V) | `visits` (sem localização) | Equipe da unidade com `queue.view` | A definir (`retencao.md`) |
| T14 | Localização do cliente no "Cheguei" | Clientes | Conferir se está na unidade | Execução de contrato (V); minimização (art. 6º, III) | **Não armazenada**: usada na requisição e descartada; não vai para auditoria nem log. Guarda-se só "check-in pelo link" | Ninguém | — |
| T15 | Nome reduzido no painel da TV ("João S.", "João" ou "J. S.") | Clientes | Chamar o cliente para o atendimento | Execução de contrato (V); minimização | Não armazenado à parte: calculado a cada consulta; aparece só no dia, enquanto há chamada | Qualquer pessoa no salão (tela pública) | Some ao fim do dia |
| T16 | Aparelho da TV (hash do token, último acesso) | — (aparelho da barbearia) | Segurança do painel | Legítimo interesse (IX) | `displays` | Gerência | Enquanto a tela existir |
| T17 | Comanda: serviços consumidos, valores, descontos e motivos, tempos do atendimento | Clientes | Cobrança e prestação de contas | Execução de contrato (V); obrigação legal/regulatória para registros financeiros (II) | `tabs`, `tab_items` | Recepção/gerência; profissional só as próprias | A definir com a contabilidade (`retencao.md`) |
| T18 | Pagamento registrado: forma informada, valores, troco, referência opcional (NSU/final do Pix), quem registrou; caixa: contagens e justificativas | Clientes (via comanda); equipe (operador do caixa) | Prestação de contas e conferência do caixa | Execução de contrato (V); obrigação legal/regulatória para registros financeiros (II); legítimo interesse na prevenção de fraude (IX) | `payments`, `cash_sessions`, `cash_movements`, `cash_session_counts`, `tabs.paid_*` | Recepção/gerência; esperado e histórico só gerência | A definir com a contabilidade (`retencao.md`) |
| T19 | Comissão do profissional: serviços realizados, base, regra aplicada, valores previsto/liberado | Equipe (profissionais) | Cálculo e prestação de contas da remuneração | Execução de contrato (V); obrigação legal (II) | `commission_rules`, `commission_entries` | O próprio profissional; gerência | A definir com a contabilidade (`retencao.md`) |
| T20 | Contingência offline: fotografia do dia no aparelho (nomes de clientes da fila/agenda, sem contato), diário de eventos (operador, horários, valores), PIN offline (hash) | Clientes; equipe | Continuidade do atendimento sem internet e prevenção de fraude | Execução de contrato (V); legítimo interesse (IX) | IndexedDB do aparelho cadastrado; `offline_events`, `offline_pins`, `offline_grants` | Recepção no aparelho; gerência na revisão | Aparelho: apagado na virada do dia/nova autorização; servidor: com os registros financeiros (`retencao.md`) |
| T21 | Produtos e estoque: movimentações (quem fez, quando, motivo), venda ligada à comanda; leitura de código pela câmera | Equipe; clientes (só pela comanda já inventariada em T17) | Controle de estoque e prevenção de desvio | Execução de contrato (V); legítimo interesse (IX) | `products`, `product_stocks`, `stock_movements` | Gerência (custo e movimentações); recepção (saldo) | Com os registros operacionais (`retencao.md`) |
| T22 | Nome de exibição escolhido pelo cliente (apelido para a chamada no painel) | Clientes | Chamar o cliente na TV do jeito que ele prefere, sem expor o nome completo | Execução de contrato (V); escolha do próprio titular | `clients.display_name`, `visits.display_name` | Equipe da unidade; TV da recepção (só durante a chamada e na lista de chamados) | Cadastro: enquanto o cadastro existir (o cliente pode pedir para apagar ou trocar); passagem: com a fila (`retencao.md`) |
| T23 | Acerto de comissão e recibo assinado: valores pagos, vales/bônus, forma de pagamento informada; assinatura desenhada (imagem), data/hora, IP e navegador de quem assinou, hash de evidência; motivo de contestação | Equipe (profissionais) | Comprovar o pagamento da comissão ao profissional | Execução de contrato (V); exercício regular de direitos (VI) | `commission_payouts`, `commission_payout_lines` | Gerência (sem IP/navegador na tela); o próprio profissional; IP e navegador só no banco, como prova | Com os registros financeiros; sugestão 5 anos, a confirmar com a contabilidade (`retencao.md`) |
| T24 | Conta do profissional: consumo de produtos (o quê, quanto, data e hora, quem lançou), vales/adiantamentos e bônus (valor, data, forma informada, descrição) | Equipe (profissionais) | Descontar ou somar no acerto e comprovar o que foi pago | Execução de contrato (V); exercício regular de direitos (VI) | `professional_consumptions`, `professional_adjustments` | Gerência; recepção (consumo); o próprio profissional | Com os registros financeiros (`retencao.md`) Desde a 1.20b, inclui retiradas de material da barbearia (sem valor) e a conferência retirado × previsto, visível só para a gerência. |
| T25 | Convite de equipe: nome sugerido, e-mail, perfil e unidades oferecidos, quem convidou, situação | Equipe (pessoa convidada) | Convidar e permitir que a pessoa aceite ou recuse | Procedimentos preliminares a contrato (V); a entrada na equipe depende do aceite da pessoa | `member_invitations` (e-mail **cifrado** + índice cego; do link só o hash) | `members.manage` da barbearia; a própria pessoa pelo link ou em /me | Apagado 30 dias após aceito, recusado, cancelado ou vencido |
| T26 | Meus horários: bloqueios e horários extras do próprio barbeiro (com anotação curta opcional), pedidos de folga/férias com observação opcional, quem pediu, quem decidiu e o motivo da decisão | Equipe (profissionais) | Organizar a agenda e as ausências do profissional | Execução de contrato (V); a observação pode revelar dado de saúde (art. 11): é opcional, a tela orienta a não dizer o motivo | `time_blocks`, `extra_hours`, `time_off_requests` (observação **cifrada**) | O próprio barbeiro; quem tem `schedules.manage` na unidade dele. Nunca na TV nem na auditoria | Pedidos decididos ou cancelados: 1 ano após o fim do período; bloqueios e extras seguem a agenda |
| T28 | Índice central (ADR-0008): em que barbearias cada conta trabalha (situação do vínculo) e, para convites pendentes, o índice cego do e-mail convidado. No banco de cada barbearia, espelho de perfil só com id, nome e situação | Equipe | Mostrar na entrada as barbearias e convites da pessoa sem abrir o banco de cada barbearia | Execução de contrato (V) | `organization_user`, `invitation_index` (sem e-mail em claro), `users` com `mirror` no banco da barbearia (sem e-mail e senha, garantido por CHECK) | Só o servidor; a própria pessoa vê o resultado em /me | Segue o vínculo e o convite (apagado com eles; `tenants-reindex` remove sobras) |
| T29 | Painel Vixforge: quem administra a plataforma (conta) e auditoria das ações do painel (quem, quando, barbearia, o que mudou; sem e-mail nem senha) | Equipe Vixforge; proprietário (nome e e-mail só no cadastro da conta, como em T1) | Operar a plataforma e responder por cada ação | Legítimo interesse (IX) e execução de contrato (V) | `platform_admins`, `platform_audit_logs` (central) | Só administradores da plataforma, no banco; a barbearia não vê | Auditoria da plataforma: sugestão 5 anos (a confirmar); acesso: até ser retirado |
| T31 | Salário do colaborador (1.23): valor, pessoa, descontos de vales e consumo | Colaboradores | Controle de custos e pagamento do salário | Execução de contrato de trabalho (V) e obrigação legal (II) | `recurring_entries`, `bills` (+ `bill_id` em vales e consumo) | Só `finance.view` (proprietário e gerente); **o valor não vai para a auditoria nem para logs** | Enquanto houver obrigação legal/contábil (definir prazo com o contador) |
| T30 | Barbearia de demonstração (S4): só dados **fictícios** (nomes inventados, telefones de exemplo) e as contas de demonstração; a conta do proprietário cadastrado | — (nenhum titular real além do proprietário) | Apresentar o produto | Legítimo interesse (IX) para a conta do proprietário | Mesmas tabelas da operação, na barbearia marcada como demonstração | Quem acessa a demonstração | Apagado a cada restauração |
| T27 | Foto de perfil da conta (JPEG 512 px, sem metadados) e onde aparece (só equipe ou também na TV), com a data da escolha | Equipe | Identificar quem atende na equipe e, se a pessoa quiser, no painel da TV | Consentimento (I) da própria pessoa: envio voluntário e exibição na TV por escolha explícita; pode remover a qualquer momento | `users.photo_path` (disco privado), `photo_visibility`, `photo_visibility_at` | Quem trabalha na mesma barbearia (link assinado, 24 h); clientes só pela TV com `team_and_tv` | Até a pessoa remover; apagada junto com a conta |
| T32 | Contrapartes e empresas (1.24a): nome, CPF/CNPJ (inclusive alfanumérico), papéis (cliente, fornecedor, profissional, pagador, tomador fiscal); pagador e tomador fiscal da comanda | Clientes; equipe; fornecedores pessoa física | Registrar quem pagou e quem é o tomador fiscal; cadastro de fornecedores e prestadores | Execução de contrato (V); obrigação legal (II) quando houver documento fiscal | `counterparties`, `fiscal_entities`, `tabs.payer_id`/`fiscal_taker_id` (CPF/CNPJ **cifrado** + índice cego por organização; exibido mascarado) | `counterparties.view` (mascarado); leitura integral só com `fiscal.document.view_full`, auditada **sem o valor** | Com os registros financeiros/fiscais; prazo a confirmar com o contador (`retencao.md`) |
| T33 | Vínculo do profissional (1.24c): tipo (empregado, parceiro, locatário, prestador, sócio), vigência, homologação da parceria, salário ou aluguel de cadeira informados, motivo do encerramento | Equipe (profissionais) | Classificar corretamente comissão, cota-parte e custos | Execução de contrato (V); obrigação legal (II) | `professional_contracts`, `commission_entries.contract_kind` | `contracts.manage` (proprietário e gerente); valores não vão para logs | Com os registros financeiros (`retencao.md`) |
| T34 | Contas a receber e fiado (1.24): cliente devedor, valor, vencimento, recebimentos parciais, baixa por perda | Clientes | Controlar o que a barbearia tem a receber | Execução de contrato (V); exercício regular de direitos (VI) | `receivables`, `payments` (kind `receipt`) | `finance.view`; recebimento no caixa por quem opera o caixa | Com os registros financeiros (`retencao.md`) |
| T35 | Comprovantes e documentos (1.27): arquivos anexados (comprovantes, notas, contratos, extratos) que podem conter dados pessoais de terceiros; título sem CPF/CNPJ; hash; quem enviou, baixou e descartou | Clientes; equipe; fornecedores | Comprovar despesas, receitas e contratos para a gestão e a contabilidade | Obrigação legal (II); exercício regular de direitos (VI); execução de contrato (V) | `documents` + disco **privado** (`storage/app/private/documents/{org}/…`, nome gerado) | `documents.view` com unidade acessível; contrato exige `contracts.manage`, contraparte `counterparties.view`; download sempre auditado; nunca em cache do navegador, service worker ou contingência | 5 anos após o fim do ano da competência (proposta, a confirmar com o contador); descartado: removido em 30 dias (`barbervix:documents-purge`) |
| T36 | Acesso do contador (1.30): nome e e-mail do contador (conta), vínculo, escopo de unidades, validações e devoluções com observação; aviso por e-mail do mês disponível | Terceiro contratado pela barbearia (contador) | Escrituração e obrigações acessórias da barbearia | Obrigação legal (II) e execução de contrato (V) | `memberships` (perfil Contador), `period_closing_events`, e-mail no cadastro central (cifrado) | O próprio contador e o proprietário; documentos de clientes **mascarados** para o contador | Enquanto o vínculo estiver ativo; histórico com os registros financeiros |
| T37 | Rascunho de DPS da NFS-e (1.32a): CNPJ da barbearia e, se informado na comanda, CPF/CNPJ e nome do tomador | Cliente/tomador do serviço | Preparação do documento fiscal de serviço | Obrigação legal (II) | `nfse_documents.xml` **cifrado**; auditoria só com `has_taker` | Quem tem `nfse.view` nas unidades da empresa | Como os registros fiscais (5 anos após o exercício); descartados ficam como histórico |
| T38 | Dados congelados do encerramento (auditoria do 1.31): o que o pacote do contador mostra no momento de encerrar, inclusive nomes e CPF/CNPJ das contrapartes citadas | Fornecedores, credores, devedores e profissionais (nomes) | Pacote do contador fiel à versão encerrada | Obrigação legal (II) | `period_closing_datasets.data` **cifrado**, somente inclusão; CPF/CNPJ só saem no ZIP com a permissão `accounting.export_documents` (padrão: proprietário) e pedido expresso, auditado | Quem gera o pacote; CPF/CNPJ só no pacote autorizado | Como os registros contábeis (com a versão do encerramento); apagados só no descarte declarado da barbearia |

> 1.16 (ficha técnica e margem): não cria tratamento novo de dado pessoal. O relatório de margem é
> agregado por serviço e produto; a comissão aparece somada por serviço, sem nome de profissional.

> Manual de uso (`docs/manual/`): as fotos são públicas e usam **só** a barbearia de demonstração.
> Pessoas, telefones e valores são fictícios. Não há tratamento de dado pessoal real. Nunca tirar
> fotos do manual de um ambiente com dados de clientes ou da equipe.

> T21: a câmera só é ligada quando a pessoa toca em "Ler código"; a imagem é processada no aparelho
> e **não é enviada nem guardada** (só o texto do código vai ao servidor). Motivo de perda/contagem é
> texto livre: a tela pede para não registrar dado pessoal.

> T20: o aparelho guarda o **mínimo do dia**, sem telefone nem e-mail, e apaga na virada do dia.
> Eventos não sincronizados ficam até sincronizar (aviso ao sair). Revogar o aparelho no servidor não
> apaga o navegador: ao trocar de aparelho, limpe os dados do site.

> T19: um profissional não vê a comissão de outro. O demonstrativo mostra o número da comanda e o
> serviço, sem nome do cliente (minimização).

> T18: **nenhum dado de cartão** é coletado; a referência recusa números longos. O recibo leva só o
> nome do cliente, itens e formas. Justificativas e motivos são texto livre com aviso para não
> registrar dado sensível.

> T17: o motivo de desconto/cortesia é texto livre: a tela pede para não registrar dado sensível
> (saúde etc.). Profissional não vê comandas de outros. Valores não vão para log, só para a auditoria.

> T15: o painel é uma exibição pública, por isso a barbearia escolhe o formato do nome por unidade
> (o mais reduzido é "J. S."). Telefone, nome completo e serviço nunca vão para a TV. Os eventos em
> tempo real não levam dado pessoal, só o id da unidade.

> T14: o pedido de localização é feito pelo navegador, só ao tocar em "Cheguei", com texto explicando
> o uso. Sem rastreamento contínuo. Recusar a permissão não impede o atendimento (check-in na recepção).

> T11/T12: telefone e e-mail não vão para auditoria nem logs; busca por telefone só exata (sem
> texto claro no banco). Exclusão/anonimização a pedido do titular ainda é feita pelo suporte
> (ferramenta prevista na Etapa 2). Sem consentimento de marketing nesta entrega: o contato é usado
> só para o próprio agendamento.

> T10: o tipo "Ausência" **não** registra motivo. A observação (≤200 caracteres) traz o aviso para não
> registrar saúde ou outro dado sensível (art. 11). Atestados ficam fora do sistema.

## Tratamentos previstos nas próximas entregas (registrar antes de implementar)
- Cliente: preferências, histórico de atendimentos, recibos (nome e contato já em T11).
- Consentimento de marketing: separado do operacional, com data, versão do texto e canal.
- Foto do profissional no painel: somente com autorização registrada.

## Medidas técnicas já adotadas (1.1)
Cifragem de e-mail em repouso; índice cego com chave separada; Argon2id; sessão cifrada; CSRF;
isolamento por organização com falha fechada; minimização na API (e-mail da equipe só para gestores;
IP não exposto); auditoria imutável sem dados pessoais desnecessários; redação de dados pessoais em logs;
`Cache-Control: no-store`.

**1.1b (experiência):** fontes servidas pelo próprio app (sem Google Fonts, nenhum IP enviado a
terceiros); logo regravado no servidor removendo metadados de foto (localização, aparelho, autor);
cópia local só de preferências visuais (`localStorage`: tema e paleta, nenhum dado pessoal) para
evitar piscar de tela; "Usar minha localização atual" no cadastro de unidade só preenche o formulário
(coordenada da unidade, não da pessoa) e nada é guardado sem salvar.

## Pendências do controlador
- Nomear encarregado e canal de atendimento ao titular.
- Validar bases legais e prazos de retenção.
- Contratos com operadores/suboperadores (hospedagem, e-mail, SMS/WhatsApp quando houver).
- Plano de resposta a incidentes e comunicação à ANPD/titulares conforme regulamentação vigente.
