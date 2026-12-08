# BarberVix

Gestão para barbearias e salões: agenda, presença e fila, atendimento, comanda, caixa, comissões
e painel de chamadas. Entrega por etapas — ver `docs/etapa-1/plano.md`.

**Estado atual:** Etapa 1 · entrega 1.16 (ficha técnica do serviço e margem). O andamento está em
`docs/etapa-1/plano.md`.

## Rodando localmente

Requisitos: PHP 8.4 (pdo_pgsql, redis, sodium), Composer, Node 22+, Docker.

```bash
docker compose up -d
cd backend
cp .env.example .env && composer install
php artisan key:generate
sed -i "s#^BLIND_INDEX_KEY=.*#BLIND_INDEX_KEY=$(php -r 'echo base64_encode(random_bytes(32));')#" .env
for k in REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; do sed -i "s#^$k=\$#$k=$(php -r 'echo bin2hex(random_bytes(10));')#" .env; done
php artisan migrate --seed          # cria "Barbearia Demo"
php artisan serve                   # http://localhost:8000
php artisan reverb:start            # tempo real em :8080 (opcional: sem ele as telas consultam a cada poucos segundos)

cd ../web && npm install && npm run dev   # http://localhost:5173
```

Login de demonstração: `dono@demo.barbervix.local` / `demo12345` (somente ambiente local).

PWA e contingência offline: o service worker só existe no build (`npm run build && npx vite preview`).
Em produção o app precisa de **HTTPS** (WebCrypto e service worker exigem conexão segura; `localhost`
também serve para testes). Veja `docs/etapa-1/1.9-offline-e-pwa.md`.
A leitura de código de barras pela câmera (Produtos, 1.10) também exige HTTPS, e o host da SPA deve
enviar `Permissions-Policy` com `camera=(self)`.

Nova organização (onboarding, sem cadastro público na Etapa 1):

```bash
php artisan barbervix:create-organization "Barbearia X" --owner-name="Fulano" --owner-email=fulano@exemplo.com
```

**Manual de uso** (com fotos de cada tela): [`docs/manual/`](docs/manual/README.md).

Documentação: [`docs/`](docs/README.md) · Regras do repositório: [`AGENTS.md`](AGENTS.md).

## Contribuir e segurança

- Como contribuir: [`CONTRIBUTING.md`](CONTRIBUTING.md) e [código de conduta](CODE_OF_CONDUCT.md).
- Vulnerabilidades: relato privado, conforme o [`SECURITY.md`](SECURITY.md).

## Licença

Copyright (C) 2026 Vixforge Softwares.

Distribuído sob a [GNU Affero General Public License v3.0 ou posterior](LICENSE). Quem modificar o
BarberVix e oferecer o sistema a outras pessoas pela rede precisa disponibilizar o código-fonte dessas
modificações sob a mesma licença. Para outro tipo de licenciamento, fale com a Vixforge Softwares.
