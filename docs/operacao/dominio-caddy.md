# Domínio BarberVix e Caddy

Domínio da plataforma: `barbervix.com.br`. Endereços das barbearias:
`<subdominio>.barbervix.com.br`.

## Aplicação

Configure no arquivo de ambiente do backend:

```dotenv
TENANT_DOMAIN=barbervix.com.br
PLATFORM_HOST=barbervix.com.br
TENANCY_HOSTS=true
```

O exemplo de produção para `SANCTUM_STATEFUL_DOMAINS` deve incluir
`barbervix.com.br,*.barbervix.com.br`. Preserve `SESSION_DOMAIN=null` para que
os cookies sejam limitados ao host que os criou.

A SPA consulta `/api/v1/public/site-host`. Se o servidor classificar o host como
`unknown`, o navegador é levado a `https://barbervix.com.br/`, qualquer que
seja a rota da SPA. O código dessa decisão fica na aplicação web. Chamadas a
`/api/*` continuam sendo encaminhadas ao backend e recebem as respostas JSON
da API; o redirecionamento não é uma regra HTTP do Caddy nem do backend.

## Caddy — exemplo para revisão

O Caddy da produção roda como serviço do host, atrás do proxy Cloudflare, e faz proxy para
`127.0.0.1:8081`. A premissa operacional informada é o Caddy encerrar TLS na origem.
O bloco abaixo é um esboço de host para revisão, não está pronto para colar/carregar:
ao migrá-lo para o Caddyfile real, preserve a allowlist Cloudflare e a resposta 403
do site atual. Não foi aplicado ao servidor.

```caddyfile
barbervix.com.br, *.barbervix.com.br {
    import /etc/caddy/bulai/cloudflare-ips.caddy

    handle @cloudflare {
        reverse_proxy 127.0.0.1:8081 {
            header_up X-Real-IP {http.request.header.CF-Connecting-IP}
            header_up X-Forwarded-Proto https
            header_up Host {host}
        }
    }

    handle {
        respond "Acesso direto não permitido." 403
    }
}

ws.barbervix.com.br {
    import /etc/caddy/bulai/cloudflare-ips.caddy

    handle @cloudflare {
        reverse_proxy 127.0.0.1:8082 {
            header_up X-Real-IP {http.request.header.CF-Connecting-IP}
            header_up X-Forwarded-Proto https
            header_up Host {host}
        }
    }

    handle {
        respond "Acesso direto não permitido." 403
    }
}
```

O import referencia a allowlist de IPs da Cloudflare já usada no host; ela não é
credencial DNS nem configura desafio DNS-01. O matcher e o fallback 403 existentes
precisam continuar ativos para bloquear acesso direto à origem. O conteúdo do arquivo
importado e o bloco completo atual não estão registrados neste repositório, então este
esboço não os reproduz. Confira a configuração resultante com `caddy adapt` antes de
carregar qualquer alteração.

### TLS wildcard é um pré-requisito separado

Um certificado para `*.barbervix.com.br` não é obtido por HTTP-01. O módulo
`dns.providers.cloudflare` ainda precisa ser confirmado no binário instalado. Antes de
carregar o bloco de produção, escolha e valide uma das opções:

1. **DNS-01:** confirmar que o binário Caddy tem um módulo DNS para o provedor e
   configurar credencial de API somente no servidor (por exemplo, variável de
   ambiente protegida). O import de IPs da Cloudflare não habilita DNS-01.
2. **Cloudflare Origin CA:** confirmar que o tráfego Cloudflare → origem está
   configurado para confiar no certificado e instalar certificado e chave
   privados com permissões restritas.

O certificado e as credenciais não devem ser gravados no repositório. A
configuração de DNS precisa apontar o apex e o curinga para a origem; isso
também não foi alterado nesta branch.

## Reverb para todos os subdomínios

O painel não precisa de um Reverb por barbearia. Todos os navegadores abrem um único endpoint
WebSocket, `ws.barbervix.com.br`; a autenticação dos canais privados continua passando pela API
do BarberVix, que valida usuário, organização e unidade. O host do WebSocket é separado da origem
da página.

No ambiente do Compose de produção, configure:

```dotenv
REVERB_HOST=ws.barbervix.com.br
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=0.0.0.0
REVERB_SERVER_PORT=8080
REVERB_BROADCAST_HOST=reverb
REVERB_BROADCAST_PORT=8080
REVERB_BROADCAST_SCHEME=http
REVERB_ALLOWED_ORIGINS=barbervix.com.br,*.barbervix.com.br
```

O serviço `reverb` deve publicar a porta do container somente no loopback do host, por exemplo
`127.0.0.1:8082:8080`. No Caddy, crie o host `ws.barbervix.com.br`, preserve a mesma allowlist
Cloudflare e o bloqueio 403 de acesso direto, e encaminhe as conexões para `127.0.0.1:8082`.
Caddy faz o proxy do upgrade WebSocket. O DNS `ws` precisa apontar para a origem e ficar com o
proxy Cloudflare ativo.

O `app` publica os eventos direto para `reverb:8080` pela rede privada do Compose; ele não precisa
retornar pela Cloudflare. A API entrega ao navegador o host público do WebSocket.

O código lê `REVERB_ALLOWED_ORIGINS` como lista separada por vírgulas. Em produção, não deixe `*`:
o domínio apex cobre a página da plataforma e `*.barbervix.com.br` cobre os sites das barbearias.
Os canais privados continuam exigindo assinatura da API; o Reverb só transporta os eventos.
