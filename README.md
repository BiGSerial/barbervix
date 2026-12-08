# BarberVix

Gestão para barbearias e salões: agenda, presença e fila, atendimento, comanda, caixa, comissões
e painel de chamadas. Entrega por etapas — ver `docs/etapa-1/plano.md`.

**Estado atual:** Etapa 1 · entrega 1.1 (Fundação) — login da equipe, organizações, unidades,
perfis e permissões, auditoria imutável, base de segurança e LGPD.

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

Documentação: [`docs/`](docs/README.md) · Regras para contribuir: [`AGENTS.md`](AGENTS.md).
