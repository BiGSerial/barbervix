# Etapa 1 — Operação essencial: plano de entregas

Cada entrega é pequena, demonstrável, integrada e testada. Nenhuma avança sem a anterior validada.

| # | Entrega | Demonstração ao final |
|---|---|---|
| 1.1 | **Fundação** — login, organizações, unidades, perfis/permissões, auditoria, segurança/LGPD base | Dono entra, cadastra unidade e equipe; auditoria mostra quem fez o quê |
| 1.1b | **Experiência e marca**: identidade BarberVix padrão; marca da barbearia (logo, nome, cor com paleta AA calculada no servidor); preferências por pessoa (tema, texto, densidade, tela inicial); Início com passo a passo; menu e telas decididos pelo servidor; busca rápida Ctrl/⌘+K; painéis laterais, confirmação e desfazer; histórico legível | Dono personaliza a marca e vê o app inteiro mudar; cada pessoa ajusta a própria tela |
| 1.1c ✓ | **Convite de equipe** — a pessoa aceita ou recusa; quem não tem conta cria a senha pelo link; sem enumeração de e-mail entre barbearias; fim da senha provisória entregue pelo gestor | Dono convida a Carla; ela abre o link no celular, cria a senha e já entra na Barbearia Demo |
| 1.2 ✓ | Cadastros operacionais — profissionais, serviços (preço, duração), estações/cadeiras, expedientes, pausas, folgas, bloqueios | Unidade com equipe, serviços e horários configurados |
| 1.3 ✓ | Agenda — disponibilidade real calculada no servidor; agendamento pela recepção; dupla reserva barrada no banco | Recepção agenda; tentativa concorrente no mesmo horário falha |
| 1.4 ✓ | Presença e fila — situação do agendamento × presença; check-in recepção e por link assinado (raio validado no servidor, sem guardar coordenadas); encaixe; chamar próximo **apenas presentes** com trava; rechamar; ausente; regras de tolerância por unidade; idempotência | Cliente agendado sem check-in não bloqueia a fila; dois profissionais não chamam a mesma pessoa |
| 1.5 ✓ | Painel de chamadas — TV em tempo real (Reverb), identificação configurável (padrão "João S."), som, ocultar após tempo, contingência, várias telas/setores | Chamada aparece na TV com cadeira e profissional |
| 1.6 ✓ | Atendimento e comanda — tempos registrados pelas mudanças de estado; itens; desconto/acréscimo/cortesia com permissão e motivo | Comanda gerada do atendimento com totais do servidor |
| 1.7 ✓ | Caixa — abertura, pagamento dividido, troco, registro da forma informada (ADR-0006), fechamento idempotente, recibo, fechamento por forma | Comanda paga, caixa fechado com conferência por forma |
| 1.8 ✓ | Comissão básica — regras com vigência, snapshot da regra no item, base = valor líquido com rateio proporcional do desconto geral, previsto → liberado, demonstrativo | Profissional vê previsto × liberado |
| 1.9 ✓ | Contingência offline + PWA instalável (ADR-0007) | Operação durante queda e sincronização com revisão de divergências |
| 1.10 ✓ | Produtos e estoque — cadastro com código de barras/QR, estoque por unidade com histórico, venda na comanda com baixa, leitura pela câmera ou leitor USB/Bluetooth | Recepção bipa a pomada, lança na comanda e o estoque baixa |
| 1.11 ✓ | Painel da TV com cards dos profissionais — situação em cores, fila de cada um, card que se expande ao chamar | Pedro chama e o card dele ocupa a TV com o nome do cliente |
| 1.12 ✓ | Chamada no painel — nome de exibição, cadeira com setor, 2ª chamada, TV com indicadores e lista de chamados | Bruno escolhe "Brunão"; não aparece, volta como próximo; na 2ª chamada sai da fila |
| 1.13 ✓ | Cadeira do dia — o profissional confirma a cadeira ao abrir a agenda ou a fila, com a última já marcada | João abre a agenda, confirma a Cadeira 2 e a TV mostra "Cadeira 2" em toda chamada |
| 1.14 ✓ | Acerto da comissão com recibo assinado pelo profissional no app, PDF para os dois e "Meus ganhos" | Gerência paga R$ 26,00 (R$ 36,00 − vale de R$ 10,00); João assina no celular e os dois baixam o PDF |
| 1.15 ✓ | Conta do profissional: consumo de produtos com preço para a equipe, vales e bônus registrados com data e recibo discriminado | Recepção lança 2 refrigerantes (preço da equipe R$ 4,00) para o João; ele lança uma água; gerência registra vale de R$ 10,00; recibo mostra serviços, produtos e vale |
| 1.16 ✓ | Ficha técnica do serviço (kit de insumos com quantidade quebrada ou rendimento), custo do material congelado na comanda e relatório Margem dos serviços | Barba com meia lâmina (R$ 0,25), creme que rende 40 (R$ 18,00) e 0,05 de gel (R$ 32,00): material R$ 2,18, margem R$ 32,82 antes da comissão |
| 1.18 ✓ | **Fila inteligente** — encerrar a fila (unidade ou barbeiro; quem já está continua), cliente sem preferência na melhor fila com previsão, recalculada até ser chamado | Recepção encaixa Rafael sem preferência: "Vai com Pedro, ~10:25"; João termina antes e chama Rafael; Pedro encerra a fila dele às 17h |
| 1.18b ✓ | **Prioridade do agendamento** — check-in no prazo do salão (padrão 15 min antes) garante a prioridade, não o horário; fora do prazo vai para o fim; salão escolhe se vale desde o check-in ou a partir do horário; remanejar barbeiro e prioridade | Cliente das 10:00 chega 09:40 e passa à frente do encaixe; o das 10:30 chega 10:20 e vai para o fim; a recepção devolve a prioridade de quem sincronizou tarde |
| 1.19 ✓ | **Meus horários** — o barbeiro (inclusive o dono que atende) bloqueia horários, encerra o dia, abre horário extra e pede folga/férias pelo celular; gerência aprova (quem pode aprovar tem na hora) | João bloqueia 10–11h para o dentista, encerra o dia às 17h e pede folga no dia 18; o dono aprova |
| 1.19b ✓ | **Foto de perfil** pela própria conta: onde aparece (só equipe ou também na TV), remover a qualquer momento, regravada sem metadados (EXIF/GPS), link assinado com validade | João tira a foto pelo celular e escolhe "Equipe e TV"; aparece no cartão dele na fila e na TV |
| 1.20 ✓ | **Custo por reposição e preço pela margem** — reposição pelo valor total das unidades ou por caixa/pack (custo unitário calculado); custo atualizado a cada reposição, com histórico de variação; preço fixo com sugestão ou "pela margem" (atualiza com o custo); preço para a equipe por regra (venda, custo ou custo + margem mínima); reajuste em lote com prévia conferida | Bipa a pomada, 12 un. por R$ 199,90 → custo R$ 16,66 e variação −7,4%; reajuste de +10% com prévia |
| 1.20b ✓ | **Categorias, retirada pelo profissional e previsão de reposição** — categorias da barbearia (Bar, Loja, Insumo…); no produto, "quando o profissional retira": cobrar dele (consumo) ou material da barbearia (sem valor, fora do acerto); quanto o estoque dura no ritmo de 30 dias, filtro "Repor" e conferência retirado × previsto pelo kit por profissional | João retira 10 lâminas (material da barbearia) e um refrigerante (cobrado); a ficha da lâmina mostra quanto dura e retirado × previsto |
| 1.21 ✓ | **Temas e cores por barbearia** — temas de fundo prontos (Clássico, Grafite, Azul noite, Madeira) com contraste AA testado nos dois modos, tema claro ou escuro da TV, chave `customization` por barbearia (preparada para o plano "personalização") | Dono escolhe Azul noite e TV clara; o app e o painel mudam sem recarregar |
| S1 ✓ | **Base SaaS — banco por barbearia (infraestrutura)** — ADR-0008/0009; registro do banco e endereço no central; senhas dos bancos cifradas com chave própria (`TenantCredentials`); job que cria usuário e banco pelo UUID e roda as migrations; `tenants-migrate` e `tenants-rotate`; endereço `<nome>.vixforge.com.br` que só identifica (`/api/v1/site`) | Banco criado e migrado em segundos; o usuário de uma barbearia não abre o banco de outra |
| S2 ✓ | **Base SaaS — dados no banco da barbearia** — conexão da barbearia por requisição, job e comando; só contas e registro no central; índice central de vínculos e convites (`tenants-reindex`); espelho de perfil sem e-mail e senha; rotas públicas pelo endereço; criação da barbearia já provisiona o banco | Com `TENANCY_DATABASES=true`, a agenda, a TV e os convites funcionam e nada da operação aparece no central |
| S3 ✓ | **[Painel Vixforge](s3-painel-vixforge.md)** — cadastrar barbearia com endereço validado e senha provisória mostrada uma vez, acompanhar a criação do banco e tentar de novo, suspender e reativar, trocar endereço (antigo redireciona 90 dias), recursos por barbearia, limite de unidades valendo no servidor, auditoria da plataforma; acesso só por comando | A Vixforge cadastra uma barbearia em um minuto e o dono já entra |
| S4 ✓ | **[Barbearia de demonstração restaurável](s4-demonstracao-restauravel.md)** — marcada só no cadastro; cenário relativo a agora gerado pelas regras do sistema (13 dias pagos e fechados, hoje com caixa aberto, fila e alguém na cadeira, agenda de amanhã); "Restaurar demonstração" pelo proprietário (com senha), pelo painel ou por `barbervix:demo-restore`; descarte da auditoria só para a barbearia declarada na transação | A Vixforge apresenta, restaura em segundos e a próxima apresentação começa igual |
| 1.22 ✓ | **Detalhe do pagamento no caixa** — cada pagamento do movimento (caixa aberto e fechamentos anteriores) abre a comanda com itens, quem atendeu, descontos, formas e recibo; o servidor informa se a pessoa pode abrir (`tab.can_open`) | Recepção e dono conferem o que o cliente comprou a partir do caixa |
| S5 | **E-mail transacional** — convites, redefinição de senha, avisos | — |
| S6 | **Exportação do banco da barbearia** (ADR-0009) | — |
| 1.23 ✓ | **[Contas a pagar, gastos fixos e salário](financeiro.md#123--contas-a-pagar-gastos-fixos-e-salário)** — categorias fixas ligadas ao DRE; gasto fixo gera a conta de cada mês; baixa com forma (dinheiro do caixa vira sangria); salário como gasto fixo de Pessoal com desconto de vales e consumo (substitui a 1.17) | O dono lança os gastos fixos e sabe o que vence |
| 1.24a | **[Cadastro fiscal e contrapartes](contabil.md)** — CPF/CNPJ protegido, pagador/tomador/cliente distintos | Identificar a origem quando necessária |
| 1.24b | **Registro financeiro e plano de contas** — origem, destino, natureza, competência, contas externas e centros de custo | Aporte e recebimento de fiado não duplicam receita |
| 1.24c | **Vínculos e contratos** — empregado, parceiro, locação, sócio e prestador | Separar comissão de cota-parte |
| 1.24 | **[Contas a receber](financeiro.md#124--contas-a-receber)** — cartão a cair com prazo e taxa por forma; fiado com cliente e vencimento, recebido depois no caixa; entradas avulsas e recorrentes | O dono sabe o que vai entrar e quem deve |
| 1.25 | **[Painel do dono e DRE](financeiro.md#125--painel-do-dono-e-dre)** — faturamento, ticket médio, despesas, resultado e margem com comparação ao mês anterior; DRE gerencial do mês em PDF e planilha para o contador; separar movimento bruto, receita própria e repasse conforme [Contábil](contabil.md) | O dono enxerga o empreendimento |
| 1.26 | **Relatório de atendimento** — espera do cliente (chegada → chamada na TV/app → início), duração por serviço e por profissional, metas de espera (SLA) e evolução por período, para melhoria contínua | O dono sabe quanto o cliente espera e quanto dura cada corte |
| 1.27 | **Documentos e comprovantes** — anexos privados e auditados | Despesa ligada ao comprovante |
| 1.28 | **Conciliação** — importação de extratos OFX/CSV e conferência | Liquidação externa conferida sem movimentar dinheiro |
| 1.29 | **Fechamento mensal** — competência, checklist, bloqueio e versões | Proprietário encerra o mês |
| 1.30 | **Portal do contador** — acesso revogável e granular | Contador consulta e solicita correção |
| 1.31 | **Pacote contábil** — exportação versionada por CNPJ | Contador baixa ZIP com relatórios e documentos |
| 1.32 | **Fiscal** — emissão/importação conforme legislação e homologação | Documento fiscal vinculado à operação |

| 1.33a | **[Self-Checkout: fundação](self-checkout.md)** — OAuth, contas, terminais, contrato e PoC | Vincular terminal em teste |
| 1.33b | Point Orders e caixa | Recepção envia comanda para terminal externo |
| 1.33c | Self-Checkout PWA e fila de terminais | Cliente solicita pagamento presencial no celular |
| 1.33d | QR dinâmico e Pix copia e cola | Cliente paga no app bancário, quando canal homologado |
| 1.33e | Conciliação da operadora | Aprovação, taxas e liquidação diferenciadas |
| 1.33f | Homologação e piloto | Integração opcional liberada após validações |

Fundação e critérios: [BarberVix Contábil](contabil.md). As entregas 1.24a/b/c antecedem a finalização de 1.24 e 1.25; numeração proposta, sem alterar o status das entregas concluídas.

## Decisões confirmadas (2026-12-09)
- BarberVix Contábil e cadastro fiscal integram o escopo.
- O BarberVix não recebe, custodia, movimenta nem intermedeia dinheiro de clientes, barbearias ou profissionais. Registra fatos externos; sem split financeiro ou custódia. Comunicação de ordens de cobrança comercial com provedores externos autorizada conforme ADR-0006 revisada e Self-Checkout; liquidação direta ao estabelecimento.

## Decisões confirmadas (2026-12-07)
- Produto: **BarberVix**. Etapa 1 em PWA; Android nativo (Kotlin/Compose) avaliado depois.
- Check-in do cliente na Etapa 1 por **link assinado do agendamento**, sem conta.
- Comissão sobre **valor líquido do item**, desconto geral rateado proporcionalmente; cortesia = 0 salvo regra.
- Painel: identificação configurável por unidade; padrão **primeiro nome + inicial** ("João S.").
- Pagamentos apenas registrados nas entregas originais; evolução opcional de integração externa conforme decisão de 09/12. Offline conforme ADR-0007.
