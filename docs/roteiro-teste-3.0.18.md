# Roteiro de teste manual: iAssign 3.0.18 ("Colaboração com roteiro")

Este roteiro é para um Moodle de teste (não o de produção). Marque cada item conforme for testando.

## Preparação

- Um curso com:
  - um professor (P) e cinco estudantes: A, B, C, D, E;
  - o agrupamento "Turma 1" com três grupos:
    - "Dupla 1": A e B;
    - "Trio": C, D e E;
    - "Sozinho": só F (crie um sexto estudante F).
  - um estudante G matriculado e sem grupo.
- Em cada passo com mais de uma pessoa, use navegadores diferentes ou janelas anônimas, uma para cada pessoa.
- Para conferir os eventos: Relatórios > Logs do curso, filtrando pela atividade.
- O banco de dados pode ser consultado com o Adminer ou o `psql`/`mysql`.

## 1. Atualização do plugin

- [ ] Copie a 3.0.18 por cima da 3.0.17 e abra Administração > Notificações. A atualização termina sem erro.
- [ ] As colunas novas existem:
  - `{iassign}`: `collab_script`, `collab_messages`, `collab_require_message`;
  - `{iassign_submission}.contenttime`;
  - `{iassign_submission_state}.hascontent`.
- [ ] A tabela `{iassign_group_message}` existe.
- [ ] Os envios antigos com `status > 0` têm `contenttime = timecreated`.
- [ ] As atividades antigas têm `collab_script = 0` e funcionam como antes:
  - individual;
  - envio compartilhado: salvar, sincronizar, conflito, histórico e restaurar.

## 2. Configuração

- [ ] Ao criar um iAssign, "Modo de trabalho em grupo" mostra três opções.
- [ ] "Colaboração com roteiro" mostra "Canal de mensagens da dupla" e "Exigir mensagem antes do envio", ambas marcadas. Nos outros modos essas caixas não aparecem.
- [ ] Ao desmarcar o canal, a exigência fica desabilitada.
- [ ] Sem agrupamento em "Configurações comuns de módulo", o formulário recusa salvar no modo novo.
- [ ] Com o agrupamento "Turma 1", salva. Ao reabrir, as opções estão como foram gravadas.
- [ ] Crie um item com o iQuestion: uma sequência com múltipla escolha, lacunas e ordenar, com "Envios ilimitados".

## 3. Solução individual e desbloqueio (A e B)

- [ ] A abre a atividade. O painel mostra B e explica que as versões dos colegas e as mensagens aparecem depois da primeira tentativa. Nada da versão de B aparece.
- [ ] A clica em "Salvar" sem mexer na resposta:
  - o estado é gravado com `hascontent = 0`;
  - o evento "Tentativa sem conteúdo" é registrado;
  - continua bloqueado.
- [ ] A marca uma alternativa e salva:
  - `hascontent = 1`;
  - o evento "Versões dos colegas desbloqueadas" é registrado (trigger `save`);
  - o painel abre a seção de versões e as mensagens sem recarregar;
  - o leitor de tela anuncia a mudança.
- [ ] B ainda não tem versão. O painel de A diz que B ainda não salvou nem enviou.
- [ ] B envia sem mexer na resposta:
  - o envio é gravado e avaliado com `contenttime = 0`;
  - "Tentativa sem conteúdo" é registrada (kind `submit`);
  - B continua bloqueado.
- [ ] B muda a resposta e envia:
  - `contenttime` é preenchido;
  - o desbloqueio é registrado (trigger `submit`).
- [ ] Nada é copiado entre A e B:
  - cada um tem a sua nota;
  - o histórico de A só tem versões de A;
  - "Restaurar" só oferece versões próprias.
- [ ] A fecha e reabre a atividade, depois envia sem mexer. O envio conta como com conteúdo, porque A já tinha versão com conteúdo.

## 4. Versão do colega (só leitura)

- [ ] A, só pelo teclado, chega a "Ver versão" de B e abre com Enter. A versão de B aparece ao lado, com título e aviso de só leitura.
- [ ] Na versão de B:
  - os botões do iQuestion recebem foco, mas não mudam nada;
  - não há "Verificar";
  - não dá para arrastar linhas;
  - não há "Aceitar".
- [ ] Esc fecha a versão, e o foco volta ao botão.
- [ ] O evento "Versão do colega aberta" é registrado, com B como usuário relacionado e com a origem (estado ou envio).
- [ ] Quando B salva uma versão nova, o painel de A atualiza sozinho (sem recarregar) e anuncia.
- [ ] O histórico (em todos os modos) abre as versões no iQuestion em só leitura.

## 5. Mensagens da dupla

- [ ] Cada um dos cinco inícios de frase insere o texto no campo, com o cursor no lugar do "…".
- [ ] Ctrl+Enter (Cmd+Enter no Mac) envia. A mensagem aparece para B sem recarregar.
- [ ] Os campos de `{iassign_group_message}` estão certos:
  - `starter` com a chave do início usado;
  - `''` se o início foi apagado do texto.
- [ ] O evento "Mensagem enviada à dupla" registra o início de frase e o tamanho.
- [ ] O texto `<b>oi</b> & a<b` aparece literalmente, sem virar HTML.
- [ ] Uma mensagem vazia é recusada. O contador para em 1000 caracteres.
- [ ] Com o leitor de tela:
  - a lista é anunciada como registro;
  - o campo tem rótulo;
  - os botões de início de frase têm nome.
- [ ] Antes da primeira tentativa, a ação `message` é recusada pelo servidor (teste com B bloqueado, chamando `group_ajax.php?action=message` pelo console).

## 6. Mensagem antes do envio

- [ ] B já tem versão e A ainda não escreveu nada depois dela:
  - o botão Enviar de A fica marcado (`aria-disabled`);
  - a explicação cita B.
- [ ] A clica em Enviar:
  - nada é enviado;
  - o foco vai ao campo de mensagem;
  - "Envio barrado" é registrado com origem `client`.
- [ ] A envia uma mensagem. O botão é liberado na hora, e o envio passa.
- [ ] Teste no servidor: com A bloqueado, envie pelo console com `document.formEnvio.submit()`, pulando a interface.
  - aparece a página "Envio ainda não aceito";
  - a resposta é guardada como estado;
  - "Envio barrado" é registrado com origem `server` e com `stateid`;
  - "Voltar à atividade" reabre a atividade com essa resposta.
- [ ] Estudante ainda bloqueado e colega já com versão: a explicação oferece "Salvar uma versão agora". O botão salva e abre as mensagens.
- [ ] Sem nenhuma versão de colega, o envio passa e o evento "Envio sem versão de colega" é registrado.
- [ ] Com "Exigir mensagem" desmarcado, nada é barrado.

## 7. Trio, estudante sozinho e sem grupo

- [ ] No trio, C vê as versões de D e de E. A regra vale a partir da primeira versão de qualquer um dos dois.
- [ ] F (sozinho no grupo) e G (sem grupo) trabalham como individuais, sem seção de colegas nem mensagens. O evento "Atividade aberta" registra `groupstatus` = `alone` e `nogroup`.

## 8. Plano B (canal desligado)

- [ ] Desmarque "Canal de mensagens da dupla". Depois da primeira tentativa, o painel mostra o aviso.
- [ ] Se a conversa do grupo estiver ativada no Moodle (Grupo > Editar > "Mensagens do grupo"), o aviso traz o link para ela; senão, não traz.
- [ ] A ação `message` é recusada pelo servidor.

## 9. Professor

- [ ] P vê "Mensagens das duplas" no menu de relatórios, com filtro por atividade e por grupo.
- [ ] O link "Mensagens da dupla deste estudante" aparece em "ver envio".
- [ ] Um estudante não consegue abrir `group_messages.php`.

## 10. Backup, restauração e privacidade

- [ ] Faça backup do curso com dados de usuários e grupos e restaure num curso novo:
  - opções do modo, `hascontent`, `contenttime` e mensagens vêm junto;
  - as mensagens ficam nos grupos novos.
- [ ] Restaure sem grupos: as mensagens são descartadas, sem erro.
- [ ] Restaure um backup da 3.0.17: os envios recebem `contenttime`.
- [ ] Administração > Usuários > Privacidade e políticas > Solicitações de dados:
  - exporte os dados de A: o arquivo tem envios, estados, sessões, mensagens, comentários e logs, além da preferência de sincronização;
  - apague os dados de A: as linhas de A somem; nas linhas de B, `authorid`/`teacher` que apontavam para A viram 0.
- [ ] Se houver ambiente de PHPUnit, rode `vendor/bin/phpunit privacy/tests/provider_test.php` (confere metadados e strings de todos os plugins).

## 11. Limite de envios

- [ ] Com envios ilimitados (o planejado para o estudo), nada muda.
- Problema que já existia e não foi corrigido: com limite, o botão Enviar continua aparecendo para o iQuestion, e o servidor não confere o limite.
