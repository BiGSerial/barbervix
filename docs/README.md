# Documentação do BarberVix

- **[Manual de uso](manual/README.md)**: passo a passo com fotos de cada tela, para a equipe da barbearia

- [Arquitetura](arquitetura.md)
- Decisões (ADRs): [0001 Stack](adr/0001-stack.md) · [0002 Multiorganização](adr/0002-multiorganizacao.md) ·
  [0003 Regras só no backend](adr/0003-regras-no-backend.md) · [0004 Autenticação e segurança](adr/0004-autenticacao-e-seguranca.md) ·
  [0005 Dinheiro e tempo](adr/0005-dinheiro-e-tempo.md) · [0006 Pagamentos só registrados](adr/0006-pagamentos-somente-registro.md) ·
  [0007 Contingência offline](adr/0007-contingencia-offline.md) · [0008 Banco por barbearia e subdomínio](adr/0008-banco-por-barbearia-e-subdominio.md) ·
  [0009 Credenciais dos bancos e exportação](adr/0009-credenciais-dos-bancos-e-exportacao.md) · [0010 Registro financeiro](adr/0010-registro-financeiro.md) ·
  [0011 Encerramento mensal](adr/0011-encerramento-mensal.md) · [0012 NFS-e Nacional direta](adr/0012-nfse-nacional-direta.md) · [0013 Cobrança externa com simulador](adr/0013-cobranca-externa-simulador.md)
- Etapa 1: [Plano](etapa-1/plano.md) · [1.1 Fundação](etapa-1/1.1-fundacao.md)
- [API v1](api/v1.md)
- LGPD: [Inventário de tratamentos](lgpd/inventario.md) · [Retenção](lgpd/retencao.md)
- Segurança: [Checklist por entrega](seguranca/checklist.md)

- Financeiro e fiscal: [BarberVix Contábil](etapa-1/contabil.md) · [Levantamento de APIs fiscais](etapa-1/fiscal-apis.md)

- [NFS-e Nacional — especificação técnica e PoC](etapa-1/nfse-nacional.md)

- **[Handoff de desenvolvimento Contábil e Fiscal](etapa-1/handoff-contabil-fiscal.md)** — ponto de entrada para implementação e gates de homologação.

- [BarberVix Self-Checkout — Point, QR e Pix](etapa-1/self-checkout.md) — integração externa sem custódia, estados, segurança e homologação.

- Entregas do ERP: [1.24 A receber](etapa-1/1.24-contas-a-receber.md) · [1.25 Painel e DRE](etapa-1/1.25-painel-dre.md) · [1.26 Atendimento](etapa-1/1.26-atendimento.md) ·
  [1.27 Documentos](etapa-1/1.27-documentos.md) · [1.28 Conciliação](etapa-1/1.28-conciliacao.md) · [1.29 Encerramento](etapa-1/1.29-encerramento.md) ·
  [1.30 Portal do contador](etapa-1/1.30-portal-contador.md) · [1.31 Pacote do contador](etapa-1/1.31-pacote-contador.md) · [1.32a NFS-e rascunho](etapa-1/1.32-nfse-rascunho.md) ·
  [1.32e Estudo NF-e/NFC-e](etapa-1/1.32e-nfe-nfce-es.md) · [1.33a Cobrança externa](etapa-1/1.33-cobranca-externa.md) · [1.33b–e Mercado Pago](etapa-1/1.33b-mercadopago.md) · [Relatório da auditoria e conclusão](etapa-1/relatorio-auditoria-conclusao.md) · [1.34 Experiência simples e fluxos guiados](etapa-1/1.34-experiencia-simples.md) · [1.35 Painel da TV animado](etapa-1/1.35-painel-tv-animado.md) · [1.36 Telas por perfil](etapa-1/1.36-telas-por-perfil.md) · [1.37 E-mail, páginas e cadastros](etapa-1/1.37-email-sites-e-cadastros.md)
- [Implantação e backup do ERP](operacao/implantacao-erp.md)
- [Deploy automático em produção](operacao/deploy-producao.md)
- [Armazenamento privado e migração para S3](operacao/armazenamento-privado-s3.md)
- [Domínio e Caddy](operacao/dominio-caddy.md)
