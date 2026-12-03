<?php
/* ============================================================
   sgi_chat.php — Conversas entre os colaboradores do SGI.
   Incluído por sgi.php.

   Mensagem de uma pessoa para outra, com os três estados do
   WhatsApp: enviada (gravou no servidor), entregue (o SGI da outra
   pessoa buscou a mensagem) e lida (ela abriu a conversa).
   "Online" = o SGI aberto deu sinal no último minuto. Sem servidor
   de tempo real: a tela pergunta a cada poucos segundos.
   ============================================================ */

define('SGI_CHAT_ONLINE_SEG', 60);

function sgi_chat_estrutura(SgiDb $db){
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_chat_msgs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    de INT NOT NULL,
    para INT NOT NULL,
    texto TEXT NOT NULL,
    enviada_em DATETIME NOT NULL,
    entregue_em DATETIME NULL,
    lida_em DATETIME NULL,
    KEY idx_para (para, lida_em),
    KEY idx_par (de, para)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_chat_online (
    usuario_id INT NOT NULL PRIMARY KEY,
    visto_em DATETIME NOT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* Quem pode receber mensagem: conta ativa com acesso ao SGI. */
function sgi_chat_pessoas(SgiDb $db){
  $out = array();
  foreach($db->q("SELECT u.id, u.name, u.username, u.role, a.papel FROM sgi_usuarios u LEFT JOIN sgi_acessos a ON a.usuario_id=u.id
                  WHERE u.ativo=1 ORDER BY u.name") as $u){
    if($u['role'] !== 'admin' && !$u['papel']) continue;
    $out[(int)$u['id']] = $u['name'] ?: $u['username'];
  }
  return $out;
}
function sgi_chat_msg($m, $eu){
  return array('id'=>(int)$m['id'], 'minha'=>(int)$m['de'] === $eu, 'texto'=>$m['texto'], 'em'=>$m['enviada_em'],
    'entregue'=>$m['entregue_em'], 'lida'=>$m['lida_em']);
}

function sgi_chat_executar(SgiDb $db, $me, $acao, $b){
  $eu = (int)$me['id']; $agora = sgi_agora();
  /* Qualquer ação do chat vale como sinal de vida (online). */
  if($db->valor("SELECT usuario_id FROM sgi_chat_online WHERE usuario_id=?", array($eu)))
    $db->q("UPDATE sgi_chat_online SET visto_em=? WHERE usuario_id=?", array($agora, $eu));
  else $db->q("INSERT INTO sgi_chat_online (usuario_id, visto_em) VALUES (?, ?)", array($eu, $agora));
  switch($acao){

  /* Sinal de vida + resumo: quem está online, quantas não lidas de cada
     um e a última mensagem de cada conversa. Marca como entregue o que
     chegou para mim. */
  case 'chat_pulso': {
    $db->q("UPDATE sgi_chat_msgs SET entregue_em=? WHERE para=? AND entregue_em IS NULL", array($agora, $eu));
    $limite = date('Y-m-d H:i:s', time() - SGI_CHAT_ONLINE_SEG);
    $visto = array();
    foreach($db->q("SELECT usuario_id, visto_em FROM sgi_chat_online") as $o) $visto[(int)$o['usuario_id']] = $o['visto_em'];
    $nl = array();
    foreach($db->q("SELECT de, COUNT(*) n FROM sgi_chat_msgs WHERE para=? AND lida_em IS NULL GROUP BY de", array($eu)) as $x) $nl[(int)$x['de']] = (int)$x['n'];
    $ult = array();
    foreach($db->q("SELECT * FROM sgi_chat_msgs WHERE id IN (SELECT MAX(id) FROM sgi_chat_msgs WHERE de=? OR para=?
                    GROUP BY CASE WHEN de=? THEN para ELSE de END)", array($eu, $eu, $eu)) as $m){
      $outro = (int)$m['de'] === $eu ? (int)$m['para'] : (int)$m['de'];
      $ult[$outro] = sgi_chat_msg($m, $eu);
    }
    $contatos = array();
    foreach(sgi_chat_pessoas($db) as $id => $nome){
      if($id === $eu) continue;
      $v = $visto[$id] ?? null;
      $contatos[] = array('id'=>$id, 'nome'=>$nome, 'online'=>$v !== null && $v >= $limite, 'visto_em'=>$v,
        'nao_lidas'=>$nl[$id] ?? 0, 'ultima'=>$ult[$id] ?? null);
    }
    $ultimaRecebida = (int)$db->valor("SELECT MAX(id) FROM sgi_chat_msgs WHERE para=?", array($eu));
    return array('contatos'=>$contatos, 'nao_lidas'=>array_sum($nl), 'ultima_recebida'=>$ultimaRecebida, 'agora'=>$agora);
  }

  /* Abre a conversa: devolve as últimas mensagens e marca como lidas as
     que a outra pessoa mandou. */
  case 'chat_conversa': {
    $com = (int)($b['com'] ?? 0);
    $pess = sgi_chat_pessoas($db);
    if(!isset($pess[$com]) || $com === $eu) sgi_erro('Pessoa não encontrada.');
    $db->q("UPDATE sgi_chat_msgs SET lida_em=?, entregue_em=COALESCE(entregue_em, ?) WHERE de=? AND para=? AND lida_em IS NULL", array($agora, $agora, $com, $eu));
    $msgs = $db->q("SELECT * FROM sgi_chat_msgs WHERE (de=? AND para=?) OR (de=? AND para=?) ORDER BY id DESC LIMIT 200", array($eu, $com, $com, $eu));
    $msgs = array_reverse(array_map(function($m) use ($eu){ return sgi_chat_msg($m, $eu); }, $msgs));
    $v = $db->valor("SELECT visto_em FROM sgi_chat_online WHERE usuario_id=?", array($com));
    return array('msgs'=>$msgs, 'com'=>array('id'=>$com, 'nome'=>$pess[$com], 'visto_em'=>$v,
      'online'=>$v && $v >= date('Y-m-d H:i:s', time() - SGI_CHAT_ONLINE_SEG)));
  }

  case 'chat_enviar': {
    $para = (int)($b['para'] ?? 0);
    $pess = sgi_chat_pessoas($db);
    if(!isset($pess[$para]) || $para === $eu) sgi_erro('Pessoa não encontrada.');
    $texto = trim(str_replace("\r", '', (string)($b['texto'] ?? '')));
    if($texto === '') sgi_erro('Escreva a mensagem.');
    if(mb_strlen($texto, 'UTF-8') > 2000) sgi_erro('Mensagem longa demais (até 2.000 letras).');
    $id = $db->inserir('sgi_chat_msgs', array('de'=>$eu, 'para'=>$para, 'texto'=>$texto, 'enviada_em'=>$agora));
    return array('msg'=>sgi_chat_msg(array('id'=>$id, 'de'=>$eu, 'texto'=>$texto, 'enviada_em'=>$agora, 'entregue_em'=>null, 'lida_em'=>null), $eu));
  }
  }
  sgi_erro('Ação desconhecida: '.$acao);
}
