# 17. Financeiro completo: painel, DRE, a receber, lançamentos, conciliação e documentos

[← Manual](README.md) · Entregas 1.24–1.28 · Perfis: proprietário e gerente (contador só consulta)

> Continua valendo: o BarberVix **não move dinheiro**. Ele organiza o que a barbearia registra.
> Os números são **gerenciais**; a contabilidade oficial é do contador.

## Como o Financeiro está organizado
| Área | Para quê |
|---|---|
| **Resumo** | Quanto entrou, quanto saiu e quanto sobrou (ou faltou) no mês, e o que precisa da sua atenção |
| **Contas** | **A pagar**, **A receber** e **Fixas todo mês** |
| **Notas fiscais** | NFS-e ([cap. 19](19-nfse-e-cobranca.md)) |
| **Contador** | **Fechar o mês** ([cap. 18](18-fechamento-e-contador.md)) e **Notas e comprovantes** |
| **Relatórios e ajustes** | Resultado e fluxo de caixa (DRE), lançamentos avulsos, conferir com o banco, contas bancárias e categorias |

Troque o mês pelas setas ao lado do nome do mês.

## Resumo
- No topo, três números: **Entrou**, **Saiu** e **Sobrou** (ou **Faltou**, em vermelho), com a
  comparação com o mês anterior.
- **Precisa da sua atenção** lista contas vencidas, contas e recebimentos dos próximos 7 dias e o que
  pode distorcer os números, como um produto vendido sem preço de compra. Cada item tem um botão que
  leva direto à tela onde se resolve.
- **Quanto entrou por dia:** um gráfico com uma barra por dia. Passe o mouse ou toque para ver o valor.
- **Para onde foi o dinheiro:** os gastos do mês por tipo.
- Os números em tabela (por dia, por serviço, por profissional e os últimos 12 meses) ficam em
  **Ver os números em detalhe**.

![Resumo do financeiro](img/17-painel.png)

## Resultado e fluxo de caixa (Relatórios e ajustes)
- **DRE por competência:** o mês a que a receita ou o gasto pertence, mesmo que o dinheiro entre ou
  saia em outro mês.
- **Fluxo de caixa:** o que de fato entrou e saiu.
- **Exportação:** PDF ou CSV. Valores fora do resultado, como aporte e empréstimo, aparecem separados.

![DRE e caixa](img/17-dre.png)

## A receber (Contas)
- Vendas no cartão com prazo, fiado e valores avulsos ficam aqui até serem recebidos.
- Aceita **recebimento parcial**, com taxa e juros informados por quem registra.

![Contas a receber](img/17-contas-a-receber.png)

## Lançamentos avulsos (Relatórios e ajustes)
O registro financeiro completo:
- **Lançamentos manuais:** aporte, empréstimo, transferência entre contas, taxa e outros.
- **Correção por estorno:** nada é apagado. O estorno fica ligado ao lançamento original.

![Lançamentos](img/17-lancamentos.png)

## Conferir com o banco (Relatórios e ajustes)
1. Importe o extrato do banco em **OFX, CSV ou XLSX**.
2. Confira a prévia e confirme.
3. Para cada linha, o sistema **sugere** lançamentos com valor e data parecidos. Você decide se
   combina, ignora (com motivo) ou desfaz.
4. Diferença de centavos pode virar lançamento de tarifa ou juros.

Nada é conciliado automaticamente.

![Conciliação](img/17-conciliacao.png)

## Notas e comprovantes (Contador)
Anexe comprovantes, notas e contratos (PDF, imagem, XML, planilha) às contas e aos lançamentos.
- Os arquivos são **privados** e conferidos ao enviar: tipo real e conteúdo ativo.
- Cada download fica no histórico.
- Descartar um documento tem 30 dias de carência.

![Documentos](img/17-documentos.png)

## Contas bancárias e categorias (Relatórios e ajustes)
Contas financeiras (caixa, banco, maquininha), plano de contas, centros de custo e a empresa (CNPJ)
de cada unidade.

![Contas e plano](img/17-contas-e-plano.png)
