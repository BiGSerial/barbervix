# 6. Painel da TV

[← Manual](README.md) · Entregas 1.5, 1.11, 1.12 e 1.35 · Configuração: proprietário e gerente

A TV da recepção mostra:
- quem foi chamado, com a foto do profissional, o profissional e a cadeira;
- um card por profissional no alto (situação e quantas pessoas esperam por ele);
- as promoções da barbearia, enquanto ninguém está sendo chamado;
- a lista dos últimos chamados.

Ela atualiza em tempo real.

## Conectar uma TV

1. Em **Configurações › Painel da TV**, toque em **Nova tela** e dê um nome ("TV da recepção").
2. Na TV (ou num computador ligado a ela), abra o endereço mostrado na tela. Ele termina em `/tv`.
3. Toque em **Conectar TV** no sistema. Aparece um **código de 6 dígitos**, que vale 10 minutos.
4. Digite o código na TV.

![Configuração do painel](img/06-painel-config.png)

![TV esperando o código](img/06-tv-codigo.png)

A TV conectada só enxerga o painel da sua unidade. Para trocar de TV ou desconectar, use o menu
**⋯** da tela.

## O que aparece na TV

No alto ficam os cards dos profissionais que trabalham hoje. Se forem mais do que cabem na largura da
TV, os cards passam devagar, como um carrossel.

Sem chamada em andamento, o espaço grande mostra as **promoções**, uma de cada vez, com animação
(veja abaixo). Sem promoção cadastrada, aparece o "Aguarde, você será chamado". Ao lado fica a lista
de **Chamados**: em cada linha, o círculo do profissional e o do cliente aparecem sobrepostos.

![TV aguardando](img/06-tv-cards.png)

Na chamada, o destaque ocupa todo o espaço abaixo dos cards: **foto grande do profissional** (ou as
iniciais dele, se não houver foto liberada), **nome do cliente** com a foto ou as iniciais, o
**profissional** e a **cadeira**, com som. Depois do tempo de destaque, a tela volta ao normal e a
chamada vai para a lista de **Chamados**.

![TV chamando](img/06-tv-chamada.png)

## Promoções na TV

Em **Configurações › Painel da TV › Promoções na TV**, toque em **Nova promoção**:
- **Título** curto (até 60 letras), **destaque** opcional (preço ou desconto) e **texto** opcional;
- **imagem** opcional, deitada (paisagem). Sem imagem, a TV usa as cores da barbearia;
- **onde aparece**: todas as unidades ou uma só;
- **começa** e **termina** (opcional): fora do período a promoção não passa;
- **Ativa**: desligue para tirar do ar sem apagar.

A tela mostra como a promoção vai ficar na TV. Cada promoção fica 10 segundos e a TV passa para a
próxima. Podem ficar até 12 ativas ao mesmo tempo. A TV atualiza sozinha.

![Promoções cadastradas](img/06-promocoes.png)

![Nova promoção](img/06-promocao-nova.png)

Evite imagem com o rosto de clientes: a TV fica num lugar público.

## Privacidade na TV

- O cliente aparece pelo **nome de exibição** que escolheu ou, sem ele, pelo primeiro nome com a
  inicial ("Ana C.").
- A unidade pode trocar o formato para só o primeiro nome ou só as iniciais.
- Nome completo, telefone e serviços **nunca** vão para a TV.
- A **foto do cliente** só aparece se ele autorizou e a autorização foi marcada no cadastro
  ([cap. 3](03-cadastros.md#foto-do-cliente-no-painel)). Sem isso, aparecem as iniciais.
- A **foto do profissional** só aparece se ele liberou a foto para a TV no próprio perfil.

Se a conexão em tempo real cair, a TV continua consultando o servidor a cada poucos segundos.
