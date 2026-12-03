# SGI Redentor no computador

**Forma normal (sem baixar nada):** no Edge ou no Chrome, o SGI mostra o aviso
"Leve o SGI para o seu computador" (ou menu do usuário > Instalar o app e ativar avisos):

1. **Instalar** — usa o instalador do próprio navegador (`apps/sgi.webmanifest` +
   `apps/sgi-sw.js`): atalho na área de trabalho, janela própria, mesmo login do navegador.
2. **Ativar avisos** — notificação push do navegador (`sgi_push.php`, chaves VAPID do Hub):
   cada pendência nova do sino vira aviso do Windows, mesmo com o SGI fechado. O servidor
   confere as pendências de quem ativou logo depois de cada gravação, a cada ~45 s quando
   alguém está com o SGI aberto, e pela ação `push_rodada` (chave do cron, para o n8n).

Sem .exe, não aparece o aviso "O Windows protegeu o computador".

---

## Opcional: app de bandeja em .exe (pasta sgi-avisos/)

# SGI Redentor para PC (app + avisos)

Instalador único: cria o atalho **SGI Redentor** (área de trabalho e menu Iniciar),
que abre o sistema inteiro numa janela própria **já logado**, e o app da bandeja
do Windows que avisa, com notificação do Windows, as pendências do
SGI Redentor: documentos para elaborar, dar consenso, aprovar ou dar ciência,
convites de reunião da Agenda, auditorias, calibrações e demais registros, ações
e RNCs. São as mesmas pendências do sino do painel.

## Como usar

1. Baixe pelo próprio SGI no navegador do PC (aviso "Instale o SGI no seu computador"
   ou menu do usuário > Instalar no computador) e rode `Instalar-SGI-Redentor.exe`. Não precisa de administrador nem de instalar
   mais nada: usa o .NET Framework 4, que já vem no Windows 10 e 11.
2. Entre com o mesmo usuário (ou e-mail) e senha do SGI.
3. O ícone do sino fica perto do relógio (às vezes dentro da setinha `^`). O número
   mostra quantas pendências você tem; fica vermelho quando alguma venceu.

- Consulta o SGI a cada minuto. Cada pendência nova vira uma notificação; clicar
  na notificação (ou dar dois cliques no ícone) abre o SGI na janela do app, já logado.
- Ao ligar o PC, mostra um resumo do que está com você.
- Botão direito no ícone: lista das pendências, Verificar agora, Iniciar com o
  Windows, Sair da conta, Fechar.
- Desinstalar: Configurações > Aplicativos > SGI Avisos.

## Como funciona

- O app não guarda a senha. Ao entrar, o `sgi.php` (ação `app_entrar`) devolve uma
  **chave do app**. Ela fica no PC protegida pelo Windows (só o mesmo usuário do
  Windows consegue abrir) e no banco fica só o hash (tabela `sgi_app_chaves`, criada
  sozinha). Código em `sgi_app.php`.
- Com a chave, o app só consegue ler o painel (`painel` e `eu`). Ela deixa de valer
  depois de 60 dias sem uso, se a conta for desativada ou em "Sair da conta".
- Login único: o app entra uma vez; para abrir a janela, pede `app_abrir` e recebe um
  link de uso único que vale 1 minuto (`sgi.php?action=app_sessao&t=...`, tabela
  `sgi_app_entradas`), que cria a sessão do navegador. A janela é o Edge (ou Chrome)
  em modo app (`--app=`), com `?pc=1` para a web não oferecer o instalador de novo.
- Na web (`apps/sgi.html`): manifesto `sgi.webmanifest` + `sgi-sw.js` (escopo só
  sgi.html) para instalar como app em outros aparelhos; ícones com a logo da Redentor.
- Arquivos no PC: programa em `%LOCALAPPDATA%\Programs\SGI Avisos`, configuração e
  registro dos avisos (`avisos.log`) em `%APPDATA%\SGI Avisos`.

## Gerar o instalador

```powershell
powershell -ExecutionPolicy Bypass -File sgi-avisos\build.ps1
```

Sai em `sgi-avisos\dist\` e é copiado para `apps\downloads\Instalar-SGI-Redentor.exe`
(o arquivo que a web oferece; vai no Git e sobe no deploy). Para mudar a versão, troque `Versao` em `SgiAvisos.cs` e
`AssemblyVersion` em `Setup.cs` (o build confere se são iguais).

Instalação sem perguntas: `Instalar-SGI-Redentor.exe /s`. Outro servidor (testes):
`--servidor=http://127.0.0.1:8090`.

## Testar no PC, sem o servidor

```powershell
php testes/servidor_local.php semente      # banco SQLite de teste
php -S 127.0.0.1:8090 testes/servidor_local.php
php testes/servidor_local.php nova         # cria uma reunião nova: o app avisa
```

Usuários de teste: `maria` / `maria.local1` e `admin` / `admin.local1`.
O PHP precisa das extensões `pdo_sqlite`, `mbstring` e `fileinfo`.
