# Relatório — auditoria e conclusão das entregas pendentes (10/12/2026)

Branch `fix/auditoria-conclusao`. Sem merge e sem deploy. Nenhuma credencial real, nenhuma nota fiscal
emitida, nenhum pagamento, cadastro externo ou contrato. Integração com simulador ou mocks **não**
é homologação.

Classificação:
- **IT**: implementado e testado.
- **MH**: implementado com mocks, aguardando homologação.
- **PI**: parcialmente implementado.
- **BE**: bloqueado por dependência externa.

## P0 — CI
| Item | Situação | Observação |
|---|---|---|
| Credenciais administrativas vazias no `.env` caem no usuário do banco | IT | commit `0d3a427` |
| XSD da NFS-e instalado no CI; `composer audit` sempre executado | IT | idem; instalador com agente próprio (`b7b5a64`) |

## P1 — Pacote do contador
| Item | Situação | Observação |
|---|---|---|
| Pacote gerado só dos dados congelados na versão encerrada | IT | `8628c9c`; CPF/CNPJ só com permissão e pedido expresso |

## P2 — Fiscal ([1.32b](1.32b-nfse-transmissao.md))
| Item | Situação | Observação |
|---|---|---|
| `FiscalProvider` + `NationalNfseProvider` (SEFIN, ADN, parametrização) | MH | endpoints oficiais de homologação e produção, lista fechada de hosts |
| Certificado A1 (regras do Anexo I, cifrado com chave própria) | IT | testado com certificado gerado localmente |
| XMLDSig da DPS e do evento | IT | conferido por verificador próprio e pelo JDK (adulteração detectada) |
| mTLS, transmissão, consulta, recuperação de tempo esgotado | MH | sem chamada real; POST sem resposta só repete após `GET /dps/{id}` |
| Cancelamento, substituição, distribuição por NSU, XML autorizado | MH | |
| DANFSe local (PDF + QR) | IT | layout próprio do BarberVix, não o oficial |
| Dependência da comanda paga revista | IT | DPS a partir da comanda fechada; comanda com nota viva não reabre nem cancela |
| IBS/CBS (a partir de 01/2027) | PI | campos e validação no XSD; códigos de CST/cClassTrib dependem do contador |
| Interface (certificado, eventos, distribuição) | IT | build e typecheck; manual cap. 19 |
| Homologação no Sistema Nacional | BE | precisa do emitente autorizado, certificado real e adesão do município |
| NF-e/NFC-e ([1.32e](1.32e-nfe-nfce-es.md)) | BE | cadeia TLS do portal não confiável aqui; IE, CSC e classificação tributária dos produtos dependem da barbearia e do contador |

## P3 — Mercado Pago ([1.33b](1.33b-mercadopago.md))
| Item | Situação | Observação |
|---|---|---|
| OAuth (state único, PKCE S256, troca no servidor) e renovação com rotação | MH | testado com mocks no formato oficial |
| Ligação da conta (uma conta por barbearia, `live_mode` × ambiente) | MH | |
| Lojas, caixas (POS) e maquininhas (lista, modo PDV, unidade) | MH | |
| Point Orders | MH | sem taxa/split (testado); 202 do cancelamento no terminal não conta como confirmação |
| QR dinâmico | MH | QR gerado no servidor a partir de `qr_data` |
| Pix copia e cola (Orders online) | MH | e-mail do pagador cifrado e apagado assim que a ordem existe |
| Webhook autenticado (x-signature) e consulta autenticada | MH | assinatura de QR e entrega de webhooks de contas OAuth não estão claras na documentação → conciliação periódica |
| Consultas, conciliação periódica, cancelamento de pendentes, recuperação de falha (`unknown` com a mesma chave e o mesmo corpo) | MH | |
| Fila FIFO e reserva exclusiva da maquininha | IT | regra interna (`SKIP LOCKED`, índice único), testada |
| PWA de autoatendimento do cliente (link, presença, fila) | IT/MH | fluxo testado; operadora só com mocks/simulador |
| Integração com caixa, a receber, razão e contabilidade | IT | mesmo caminho do caixa (`ManageCash::pay`, `request_id` fixo); forma efetiva vem da operadora |
| Relatórios de taxas e liquidação reais, estorno/chargeback da operadora | PI | hoje: ordem devolvida → `exception` e estorno pelo caixa |
| Tópico `mp-connect` (conta desvinculada pela operadora) | PI | detectado na primeira chamada recusada |
| Retorno do OAuth com subdomínio por barbearia | PI | endereço fixo; decidir entre um retorno por subdomínio e um retorno central |
| Homologação, piloto, contrato ISV e tarifas | BE | aplicação, credenciais de teste, conta comercial e maquininha compatível; nada foi contratado |

## P4 — Documentação e entrega
| Item | Situação | Observação |
|---|---|---|
| Roteiro (`plano.md`), ADR-0006/0012/0013, API, LGPD (T39–T43), checklist de segurança, `.env.example` | IT | |
| Manual (cap. 9 e 19) com fotos de `npm run manual:capturas` no banco local de demonstração | IT | |
| Testes e gates (Pest 350/350, Larastan, Pint, typecheck, lint, build, `composer audit`, `npm audit`) | IT | |
| PR para revisão com CI aprovado | IT | PR #3; sem merge e sem deploy |

## Correção de teste intermitente
`RestoreDemoTest` falhava às vezes na suíte completa e no CI: restaurar duas vezes dava contagens
diferentes de comandas pagas. A causa é que o cenário usava o gerador aleatório global do PHP
(`mt_srand`/`mt_rand`), e algo no caminho do pagamento também consome esse gerador em alguns
processos, o que desalinhava a sequência. Corrigido dando ao cenário um gerador próprio com semente
fixa (`Random\Randomizer` + `Mt19937`). Três execuções seguidas da suíte completa passaram.
