# Histórico do projeto

Registro cronológico, honesto, de como esse módulo foi construído e implantado:
o que deu certo de primeira, o que quebrou em produção, por que quebrou, e
como foi corrigido. Serve de referência para quem for mexer nisso depois, e
de checklist antes de abrir o repositório pro público (ver seção final).

## 1. Construção do módulo

O módulo foi escrito inteiro a partir da especificação técnica
(`../Especificação técnica — module-zbx-captcha.md`), que descrevia as 4
restrições de core do Zabbix e o workaround esperado para cada uma (ver
tabela no topo do README). Antes de qualquer deploy, cada peça foi validada
localmente:

- `php -l` em todo arquivo PHP.
- Sintaxe de `deploy/patch-index.py` e `install.sh` conferida.
- `manifest.json` validado como JSON.
- `patch-index.py` testado num `index.php` fake: aplica, remove, e reaplicar
  por cima de um patch já aplicado não duplica nada (idempotência).
- `verify.py` testado contra uma árvore de diretórios fake simulando um
  Zabbix instalado.

**Bug encontrado nessa fase, antes de qualquer deploy**: o formulário da tela
de configuração usava um campo chamado `action`. Isso colide com o parâmetro
de roteamento `action` que o próprio Zabbix 7.0 espera no corpo do POST —
com os dois presentes, o roteamento do framework (não o nosso controller)
decide qual `action` vence, e o comportamento fica imprevisível. Corrigido
renomeando o campo para `captcha_action` em `actions/ConfigUpdate.php` e
`views/captcha.config.edit.php`, antes do primeiro deploy.

## 2. Incidente de produção #1 — view de login inventada

**O que aconteceu**: a primeira versão de
`deploy/local/general.login.php` foi escrita com base só na descrição da
especificação, sem ter em mãos o arquivo real `include/views/general.login.php`
do Zabbix instalado. Usava classes/constantes que simplesmente não existem
nessa versão (`ZBX_STYLE_LOGIN_CONTAINER` entre outras) e uma estrutura de
`CForm`/`CList` diferente da real.

**Efeito**: `install.sh` rodou sem erro (o patch do `index.php` e a cópia de
arquivos funcionam independente do conteúdo da view), mas a tela de login
parou de carregar nos dois frontends — `Uncaught Error: Undefined constant
"ZBX_STYLE_LOGIN_CONTAINER"`, HTTP 500, confirmado tanto por acesso direto
quanto por VPN.

**Causa raiz**: reconstruir uma view interna do Zabbix a partir de texto
descritivo, sem o arquivo fonte real, é adivinhação — a estrutura interna de
`CForm`/`CList`/`CDiv` muda entre versões e nunca está documentada fora do
próprio código.

**Correção**: pedir o `cat` do arquivo real `include/views/general.login.php`
direto do servidor, e reescrever o override como uma cópia fiel dele, com
só as 3 alterações necessárias inseridas nos pontos certos (ver comentários
`ALTERACAO N/3` no arquivo). Mitigação imediata: `cp` do arquivo nativo por
cima do override, restaurando o login enquanto a correção definitiva não
estava pronta.

**Lição**: nunca reconstruir uma view de framework por descrição. Sempre
pedir o conteúdo real antes de escrever um override que a substitui.

## 3. Incidente de produção #2 — profundidade de diretório errada

**O que aconteceu**: mesmo depois da reescrita fiel, a tela de login
continuou caindo com HTTP 500. O log do PHP-FPM mostrou
`Failed opening required '.../local/app/views/../page_header.php'` —
arquivo inexistente.

**Causa raiz**: `include/views/general.login.php` (onde mora a view nativa)
fica 2 níveis abaixo da raiz do Zabbix. O override fica em
`local/app/views/general.login.php`, 3 níveis abaixo. O
`require_once dirname(__FILE__).'/../page_header.php'` copiado direto da
view nativa resolve para um caminho relativo que funciona lá, mas que a
partir do diretório do override aponta para `local/app/page_header.php` —
que não existe.

**Correção**: trocar para caminho absoluto a partir da raiz:
`require_once dirname(__FILE__, 4).'/include/page_header.php'`.

**Lição**: qualquer `require_once` relativo copiado de um arquivo nativo
para um override que mora em profundidade de diretório diferente precisa
ser revisado manualmente — não é plug-and-play. Documentado no cabeçalho
do próprio arquivo e no README, para sobreviver a um futuro upgrade de
versão do Zabbix que exija refazer esse diff.

## 4. Incidente de produção #3 — OPcache servindo bytecode velho

**O que aconteceu**: depois da correção do caminho, o arquivo no disco já
estava correto (`php -l` passava, `md5sum` batia entre a cópia local
corrigida e a copiada para o servidor) e mesmo assim `curl` continuava
devolvendo HTTP 500 com o erro antigo.

**Causa raiz**: o PHP-FPM usa OPcache, que mantém em memória o bytecode já
compilado de cada arquivo. Uma cópia manual de arquivo por cima do antigo
não invalida esse cache automaticamente — o processo continua rodando a
versão compilada anterior até reiniciar.

**Correção**: `systemctl restart php-fpm` depois de qualquer cópia manual de
PHP. Depois do restart, `curl` passou a devolver HTTP 200 imediatamente.

**Lição**: `install.sh` já fazia esse restart como parte do deploy normal —
o problema só apareceu porque as correções emergenciais desse incidente
foram aplicadas via `cp` avulso, sem rodar o script completo. Documentado
como gotcha operacional permanente no README.

## 5. Problemas de tooling/processo (não bugs do módulo)

Nenhum destes é um bug do código do módulo — são atritos do processo de
implantar um módulo privado em servidores de produção sem acesso direto:

- **`git pull` na pasta errada**: `/usr/share/zabbix/modules/module-zbx-captcha`
  é populado por `install.sh` via `cp -a`, não é um clone git. Resolvido
  criando um clone de verdade em `/root/module-zbx-captcha-src` e
  sincronizando dali para a pasta de instalação.
- **Porta 22 bloqueada para saída**: `git clone git@github.com:...` falhava
  com "Connection refused". Resolvido com o workaround oficial do GitHub de
  SSH por cima da porta 443 (`ssh -p 443 ... git@ssh.github.com`).
- **Deploy key por servidor**: em vez de um token pessoal amplo, cada
  frontend recebeu sua própria chave SSH de deploy, somente leitura
  (`gh repo deploy-key add ... --allow-write=false`), revogável
  individualmente.
- **Paste quebrado no terminal dos servidores**: em um certo ponto, colar
  qualquer conteúdo no terminal dos frontends parou de funcionar. O fluxo
  foi redesenhado para nunca depender de colar nada grande neles — só
  digitar comandos curtos e colar a saída de volta aqui.

## 6. Módulo duplicado em Administration → Modules

**O que aconteceu**: depois de um dos incidentes acima, um comando de
backup rodou `mv module-zbx-captcha module-zbx-captcha.bak-<timestamp>` —
mas a pasta renomeada continuou dentro de `modules/`, não foi movida para
fora. O scanner de módulos do Zabbix (`ZBase::initModuleManager()`) registra
toda subpasta de `modules/` que tenha um `manifest.json` válido como um
módulo distinto — então a pasta de backup virou um segundo "Captcha no
login" na lista, os dois marcados como "Inativo".

**Correção**: mover (não só renomear) as pastas `.bak-*` para fora de
`modules/` (ex.: `/root/zbx-captcha-backups/`), depois clicar em
"Scan directory" na tela de administração para o scanner reconhecer que a
pasta duplicada sumiu.

**Lição**: qualquer backup feito dentro da própria árvore `modules/`
precisa sair de lá, nunca só ser renomeado no lugar.

## 7. Ajustes visuais — o que funcionou e o que não

- Ícone de cadeado (`zi-lock`) removido do item de menu "Captcha no login",
  por pedido direto, para ficar consistente com os outros itens do submenu
  de Administration, que não usam ícone.
- Primeira tentativa de centralizar o texto dos `<select>` nativos usando
  `text-align: center` / `text-align-last: center` **piorou** a tela: em
  navegadores Chromium, `<select>` nativo com texto centralizado corta o
  texto verticalmente — comportamento conhecido do motor de renderização,
  não um bug do CSS escrito. Revertido para alinhamento padrão (esquerda).
- O corte vertical do texto nos `<select>` (reportado separadamente,
  independente da centralização) veio do tema do Zabbix forçando uma
  altura/line-height menor que o necessário para o padding configurado.
  Corrigido fixando `height`, `line-height`, `box-sizing: border-box` e
  `appearance: menulist` com `!important`, para vencer a regra do tema.

## 8. Incidente de segurança — arquivo de credenciais commitado por engano

Durante a publicação do guia de configuração em PDF, um `git add -A` prévio
pegou um arquivo chamado `chaves cloudflare.txt` que estava solto na raiz do
repositório local — sem que o conteúdo fosse revisado antes do commit. O
arquivo chegou a ser pushado para o GitHub em dois commits antes de ser
percebido.

**Correção aplicada**:
- `git rm --cached` do arquivo (removido do controle de versão, o arquivo
  local permanece intacto).
- `.gitignore` reforçado com padrões para nomes de arquivo de credencial
  (`*secret*`, `*.key`, `*.pem`, e o nome exato do arquivo).
- Conteúdo do arquivo **nunca foi lido** pelo assistente — bloqueado
  corretamente pelo classificador de segurança do Claude Code antes mesmo
  de qualquer análise.

**Pendências dessa correção, por decisão do dono do repositório**:
- Rotacionar a site key/secret do Cloudflare Turnstile — prática padrão
  para qualquer segredo que tenha tocado um commit git, mesmo em repositório
  privado.
- Decidir se vale reescrever o histórico (`git push --force`) para apagar
  os commits onde o arquivo aparece, já que removê-lo do HEAD não o tira
  dos commits antigos.

**Lição**: `git add -A`/`git add .` esconde o que está sendo incluído.
Depois de um `add` amplo, revisar a lista do `git status` antes de
commitar — principalmente num repositório que mistura código de módulo com
arquivos soltos de anotação/credencial na mesma pasta de trabalho.

## Checklist antes de tornar o repositório público

Este repositório foi tratado como privado durante toda a implantação, e
tem nomes reais de servidor e de ambiente espalhados pelo README, pelas
mensagens de commit e pelo guia em PDF. Antes de abrir ao público:

- [ ] Rotacionar qualquer chave/secret que algum dia tenha existido num
      commit (ver seção 8) — não basta ter sido removida do HEAD.
- [ ] Decidir se os hostnames reais (`zbx-frontend01`/`02`,
      `monitoracao.exemplo.com.br`, `monitoracao.exemplo2.com.br`)
      devem ser trocados por exemplos genéricos no README, no guia em PDF
      e no histórico de commits, ou se a reescrita de histórico (squash)
      é aceitável para isso.
- [ ] Revisar `docs/guia-configuracao-telas.pdf` pelo mesmo motivo —
      ele cita os mesmos hostnames como "exemplo real".
- [ ] Confirmar que nenhum CIDR de rede interna real (proxies, F5, jump
      servers do NOC) foi commitado em algum momento — os exemplos atuais
      usam faixas genéricas (`10.0.0.0/8`, `172.16.0.0/12`) de propósito.
- [ ] Rodar `git log -p` (ou `git log --all --full-history -- "*secret*" "*.key" "*.pem"`)
      numa branch separada antes de publicar, procurando por qualquer
      outro arquivo sensível que tenha passado por um commit e saído
      depois — remoção do HEAD não remove do histórico.
