# 13. Ficha técnica e margem dos serviços

[← Manual](README.md) · Entrega 1.16 · Perfis: proprietário e gerente

## Ficha técnica do serviço

Cada serviço tem um **kit de insumos**: o que se gasta em cada atendimento. A quantidade pode ser
quebrada. Abra **Serviços › ⋯ › Ficha técnica e margem**.

Há dois jeitos de medir cada insumo:
- **Por atendimento:** quanto da unidade do produto se gasta. Ex.: **0,5** lâmina. Aceita até 3 casas
  decimais.
- **Rendimento:** quantos atendimentos uma unidade rende. Ex.: um pote de creme **rende 40** barbas.

![Ficha técnica da Barba](img/13-ficha.png)

No exemplo:
- meia lâmina de R$ 0,25 custa R$ 0,13;
- um creme de R$ 18,00 que rende 40 barbas custa R$ 0,45 por barba;
- o **material** da Barba fica em **R$ 0,58** por atendimento;
- a **margem** é de R$ 34,42 (98,3%) sobre o preço de R$ 35,00, antes da comissão.

Como o sistema faz as contas:
- calcula com precisão de milésimo de centavo e arredonda **uma vez** para centavos;
- os itens exibidos sempre somam o total;
- produto sem custo cadastrado conta como zero, e a tela avisa;
- custo e margem só aparecem para quem vê o custo dos produtos. Os outros veem só a composição do
  kit.

Ao lançar o serviço na comanda, o custo do material daquele momento é **congelado** no item. Mudar o
kit ou o custo depois não altera o que já foi lançado.

## Margem dos serviços

Em **Margem dos serviços**, escolha a unidade e o período (até 92 dias). Para cada serviço vendido em
comandas **pagas** aparecem:
- quantidade e receita líquida;
- material e comissão;
- margem, em valor e em percentual.

Também aparecem os produtos vendidos no período.

![Margem dos serviços](img/13-margens.png)

- Comanda estornada sai do relatório. Comanda cancelada não entra.
- Serviço sem ficha técnica aparece com o aviso "sem ficha técnica", com o material como não
  informado.
- A margem não desconta impostos, taxas de cartão, aluguel nem salários.
- O estoque não baixa pelo kit: a quantidade quebrada serve para o **custo**. Os insumos baixam por
  perda ou uso interno, e pela contagem ([cap. 12](12-produtos-e-estoque.md)).
