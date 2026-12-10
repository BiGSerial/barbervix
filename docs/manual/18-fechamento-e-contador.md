# 18. Fechamento do mês, portal e pacote do contador

[← Manual](README.md) · Entregas 1.29–1.31 · Perfis: proprietário e gerente; contador

## Fechamento mensal
Em **Financeiro → Fechamento**, escolha o mês e a empresa (CNPJ).

O **checklist** mostra o que falta:
- **Bloqueio** impede encerrar.
- **Aviso** só alerta.

**Encerrar o mês** grava uma **versão** com a fotografia dos números e o código SHA-256 dela. Depois
disso:
- nenhum lançamento novo entra naquele mês; correções vão para o mês aberto seguinte;
- **Reabrir** pede um motivo, e o próximo encerramento gera a versão 2;
- as versões anteriores nunca mudam.

![Fechamento do mês](img/18-fechamento.png)

## Pacote do contador (ZIP)
Com o mês encerrado, clique em **Gerar pacote**. O arquivo é montado no servidor e contém:
- o DRE em PDF;
- planilhas CSV e XLSX (lançamentos, caixa, contas a pagar e a receber, acertos, estoque,
  conciliação);
- os comprovantes do mês;
- a fotografia do encerramento;
- um **manifesto** com o SHA-256 de cada arquivo.

O link de download vale **15 minutos** (peça outro quando precisar). O pacote fica disponível por
**30 dias**. Cada download fica no histórico.

![Pacote do contador](img/18-pacote.png)

## Portal do contador
Convide o contador pela Equipe com o perfil **Contador**. Ele:
- vê a situação de cada mês, com destaque para os que aguardam a validação dele;
- baixa o pacote;
- **valida** o mês ou **devolve** com uma observação.

Ele não opera caixa nem altera registros. Os documentos de clientes aparecem mascarados.

![Portal do contador](img/18-portal-contador.png)
