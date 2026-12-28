# Deploy do Meu Acervo no Laravel Cloud

Dois aplicativos no mesmo repositório (monorepo), um banco MySQL e um bucket.
Nenhum segredo neste arquivo: valores reais só nas variáveis do Laravel Cloud.

## 1. Aplicativo backend (Laravel)

- Repositório: `escritor2/my-collection-digital`, branch `main` (após merge dos PRs)
- Root directory: `my-collection-digital/backend`
- PHP: 8.3 ou mais novo
- Build command: `composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader`
- Deploy command: `php artisan migrate --force`
- Ligar: **Scheduler** (roda `scriptorium:sync` de hora em hora) e **Managed Queue**
- Anexar: banco **Laravel MySQL** (injeta DB_HOST/DB_DATABASE/DB_USERNAME/DB_PASSWORD) e **bucket** de objetos (injeta as chaves AWS_*)

### Variáveis do backend

```
APP_NAME="Meu Acervo"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...        # gerar uma vez e guardar; trocar desloga todo mundo
APP_URL=https://URL-DO-BACKEND
FRONTEND_URL=https://URL-DO-FRONTEND
APP_LOCALE=pt_BR
APP_FALLBACK_LOCALE=pt_BR

DB_CONNECTION=mysql       # resto do DB_* vem do banco anexado
CACHE_STORE=database
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
QUEUE_CONNECTION=database

FILESYSTEM_DISK=s3        # uploads PDF/EPUB/capas: disco local some a cada deploy
AWS_BUCKET=...            # vem do bucket anexado

SANCTUM_STATEFUL_DOMAINS=DOMINIO-DO-FRONTEND
CORS_ALLOWED_ORIGINS=https://URL-DO-FRONTEND

MAIL_MAILER=log           # trocar por SMTP real quando for enviar e-mail de verdade
MAIL_FROM_ADDRESS=contato@SEU-DOMINIO
MAIL_FROM_NAME="Meu Acervo"

GROQ_API_KEY=             # opcional; sem ela a IA anti-spoiler fica desligada
GOOGLE_BOOKS_API_KEY=     # opcional

# Mescla Scriptorium: mesma chave dos dois lados, gerada fora do Git
SCRIPTORIUM_BASE_URL=https://URL-DO-SCRIPTORIUM
SCRIPTORIUM_API_KEY=
```

## 2. Aplicativo frontend (Nuxt)

- Mesmo repositório, root directory: `my-collection-digital/frontend`
- Build command: `npm ci && npm run build`
- Start command: `node .output/server/index.mjs`

### Variáveis do frontend

```
NUXT_PUBLIC_APP_ENV=production
NUXT_PUBLIC_API_BASE_URL=https://URL-DO-BACKEND
```

## 3. Ordem de subida

1. Criar o backend, anexar MySQL e bucket, preencher variáveis, deploy.
2. Conferir `https://URL-DO-BACKEND/up` respondendo.
3. Criar o frontend apontando para o backend, deploy.
4. Voltar no backend e ajustar `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` e
   `CORS_ALLOWED_ORIGINS` com a URL real do frontend; redeploy.
5. Criar a primeira conta pela tela de cadastro e testar login.
6. Ligar a mescla: `SCRIPTORIUM_BASE_URL` + `SCRIPTORIUM_API_KEY` aqui e
   `ACERVO_API_KEY` (mesma chave) no Scriptorium; rodar a primeira
   sincronização completa e conferir um livro publicado aparecendo.

## Avisos

- SQLite não serve em produção no Laravel Cloud: é MySQL mesmo.
- Sem bucket, arquivo enviado pelo usuário some no próximo deploy.
- Antes de ligar `FILESYSTEM_DISK=s3`, instalar o adaptador no backend:
  `composer require league/flysystem-aws-s3-v3` (ainda não está no projeto;
  sem ele o Laravel não fala com o bucket).
- Trocar `APP_KEY` depois invalida sessões e dados criptografados.
- Limite de gasto: ligar o spending limit do Starter antes do primeiro deploy.
