# 19. NFS-e e cobrança externa

[← Manual](README.md) · Entregas 1.32a–d e 1.33a · Perfis: proprietário e gerente

> **Atenção:**
> - A **NFS-e** prepara a DPS validada no esquema oficial. A **transmissão** ao Sistema Nacional
>   existe, mas vem **desligada**: só funciona quando o servidor for configurado para isso, depois da
>   homologação com o certificado da barbearia. Até lá, o rascunho **não é nota fiscal**.
> - A **cobrança externa** usa um **SIMULADOR**: não cobra nada e não funciona em produção.

## NFS-e: configuração
Em **Financeiro → Notas fiscais → Configurar**, preencha os dados **com o contador**:
- série;
- situação no Simples Nacional;
- regimes;
- código de tributação nacional (060101 é a referência para barbearia);
- tributação e retenção do ISS;
- **IBS/CBS**: CST e classificação tributária. Obrigatórios a partir da competência 01/2027.
  O BarberVix não sugere códigos: quem define é o contador.

A empresa precisa ter o código IBGE do município no cadastro.

![Configuração da NFS-e](img/19-nfse-configuracao.png)

## NFS-e: certificado digital
No cartão **Certificado digital (A1)**, envie o arquivo `.pfx` ou `.p12` com a senha. Diga se o
certificado é **da própria empresa** ou **de terceiro com procuração eletrônica** (por exemplo, do
contador). O servidor confere o certificado e guarda cifrado; nada fica no navegador. A tela mostra
titular, emissor e validade. **Desativar** apaga o certificado guardado.

## NFS-e: DPS e notas
- A lista mostra as **comandas concluídas** (fechadas ou pagas) que têm serviço. O imposto nasce
  com o serviço prestado, então não é preciso esperar o pagamento. Produtos não entram: venda de
  produto usa NFC-e, que é outro documento.
- **Preparar DPS** numera a DPS e confere o XML no esquema oficial 1.02.
- **Descartar** pede um motivo. O número não volta a ser usado.
- Comanda com produto **e** desconto geral fica bloqueada até o contador dizer como dividir.
- Enquanto a comanda tem DPS ou nota em andamento, ela **não pode ser reaberta nem cancelada**.

Com a transmissão ligada no servidor:
- **Transmitir** assina a DPS com o certificado e envia. A situação muda para *Autorizada* ou
  *Recusada* (com o código e o motivo do governo).
- Se o governo não responder, a nota fica **Sem resposta** e o sistema consulta sozinho, sem reenviar
  às cegas. **Consultar** faz isso na hora.
- Nota autorizada: **DANFSe** (PDF), **XML da NFS-e**, **Substituir** (gera uma nova DPS que, ao ser
  autorizada, substitui a anterior) e **Cancelar nota** (código e descrição do motivo, com pelo menos
  15 caracteres). O governo pode recusar o cancelamento; aí a nota continua autorizada.
- **Distribuição (ADN) → Sincronizar** traz as notas e eventos em que a empresa aparece, inclusive
  cancelamentos feitos direto no portal do governo.

![Rascunhos de DPS](img/19-nfse.png)

## Cobrança externa (simulador)
Aparece só em ambientes de teste. Ao receber uma comanda:
1. Escolha o canal (Pix ou maquininha) e a forma de pagamento que será registrada.
2. Clique em **Cobrar no simulador**.
3. **Simular: cliente pagou** faz o papel do cliente. Quem confirma o pagamento é o **servidor**,
   ao consultar a cobrança; aí a comanda fica paga.

Enquanto a cobrança está aguardando, não é possível receber manualmente nem reabrir a comanda.
**Cancelar cobrança** libera.

![Cobrança no simulador](img/19-cobranca-simulador.png)

## Cliente paga pelo celular
No mesmo quadro de cobrança, **Cliente paga pelo celular** mostra um QR Code na tela do balcão. O cliente
aponta a câmera, vê a barbearia, o número da comanda e o total, e escolhe como pagar. O link vale 15
minutos e só serve para aquela comanda; se a comanda mudar, ele deixa de valer.

![QR do link na tela do balcão](img/19-link-cliente.png)

No celular do cliente (aqui, com o simulador):

![Página de pagamento no celular](img/19-pagar-celular.png) ![Pix no celular](img/19-pagar-celular-pix.png)

Na **maquininha**, ela fica reservada para o cliente por 2 minutos e a cobrança só aparece nela quando ele
toca **Estou na maquininha**. Se outra pessoa estiver pagando, ele entra na fila e vê quantas pessoas estão
na frente. Quem não chega a tempo perde a vez.

A página do cliente nunca mostra nome, telefone ou e-mail. O e-mail pedido no Pix é exigência do Mercado
Pago: vai só para a operadora e não fica salvo.

## Maquininhas e Pix (Mercado Pago)
Em **Configurações › Maquininhas e Pix** (dono e gerente) a barbearia conecta a **própria** conta Mercado Pago.
O dinheiro vai direto para essa conta: o BarberVix não recebe, não guarda e não repassa valores, e não cobra
taxa por venda.

![Maquininhas e Pix](img/19-maquininhas-e-pix.png)

> **Situação:** a integração está pronta no sistema, mas **desligada** e **ainda não homologada** com o
> Mercado Pago. Foi testada só com respostas simuladas. Enquanto isso a tela mostra o aviso acima e o
> caixa manual continua sendo o caminho normal.

Quando liberada pela instalação:
1. **Conectar conta Mercado Pago** abre a autorização do Mercado Pago; depois de autorizar, você volta para esta tela.
2. **Atualizar maquininhas** traz as maquininhas da conta. Dê um nome e escolha a unidade de cada uma.
3. Para o **QR Code no balcão**, crie a loja e o caixa da unidade (endereço da unidade).
4. Na comanda, o quadro **Cobrança externa** passa a oferecer **Maquininha**, **QR Code no balcão** e **Pix
   (copia e cola)**. A comanda só fica paga quando o Mercado Pago confirma — nunca por um print ou aviso do cliente.
5. Se a confirmação não chegar, o sistema consulta sozinho a cada minuto. Pagamento com valor diferente ou de outra
   conta fica em **Precisa de revisão** e não baixa a comanda.

**Desconectar** pede um motivo e só funciona sem cobranças em andamento.
