<?php
/* ============================================================
   sgi_app.php — chave do app de avisos para PC (SGI Avisos).

   O app da bandeja do Windows entra uma vez com usuário e senha e
   recebe uma chave própria. Com ela, só consegue LER o painel (as
   pendências do sino) e sair. A chave fica guardada no PC da pessoa;
   no banco vai só o hash. Chave sem uso por 60 dias deixa de valer.

   A tabela é criada na hora em que a primeira chave é pedida, sem mexer
   na versão do esquema.
   ============================================================ */

define('SGI_APP_ACOES', 'painel,eu');   /* o que a chave do app pode pedir */
define('SGI_APP_DIAS', 60);

function sgi_app_tabela(SgiDb $db){
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_app_chaves (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    hash CHAR(64) NOT NULL,
    aparelho VARCHAR(80) NULL,
    criado_em DATETIME NOT NULL,
    usado_em DATETIME NOT NULL,
    UNIQUE KEY uq_app_hash (hash),
    KEY ix_app_usuario (usuario_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* Entrar pelo app: confere a senha igual à tela e devolve a chave. */
function sgi_app_entrar(SgiDb $db, $b, $ip){
  $r = sgi_login($db, $b, $ip);
  if(!empty($r['criar_senha'])) sgi_erro('Você precisa criar sua senha nova. Entre uma vez pelo navegador e depois volte ao app.');
  sgi_app_tabela($db);
  $chave = bin2hex(random_bytes(32));
  $agora = sgi_agora();
  $ap = mb_substr(trim((string)($b['aparelho'] ?? '')), 0, 80, 'UTF-8');
  $db->q("INSERT INTO sgi_app_chaves (usuario_id, hash, aparelho, criado_em, usado_em) VALUES (?,?,?,?,?)",
    array((int)$r['uid'], hash('sha256', $chave), $ap === '' ? null : $ap, $agora, $agora));
  return array('chave'=>$chave, 'user'=>$r['user']);
}

/* Quem é o dono da chave (0 se não vale). Marca o uso a cada consulta. */
function sgi_app_usuario(SgiDb $db, $chave){
  $chave = (string)$chave;
  if(!preg_match('/^[0-9a-f]{64}$/', $chave)) return 0;
  try {
    $l = $db->linha("SELECT k.id, k.usuario_id, k.usado_em FROM sgi_app_chaves k JOIN sgi_usuarios u ON u.id=k.usuario_id
      WHERE k.hash=? AND u.ativo=1", array(hash('sha256', $chave)));
  } catch(Throwable $e){ return 0; }   /* tabela ainda não existe */
  if(!$l) return 0;
  if(strtotime($l['usado_em']) < time() - SGI_APP_DIAS * 86400){
    $db->q("DELETE FROM sgi_app_chaves WHERE id=?", array((int)$l['id']));
    return 0;
  }
  $db->q("UPDATE sgi_app_chaves SET usado_em=? WHERE id=?", array(sgi_agora(), (int)$l['id']));
  return (int)$l['usuario_id'];
}

function sgi_app_pode($acao){ return in_array($acao, explode(',', SGI_APP_ACOES), true); }

function sgi_app_sair(SgiDb $db, $chave){
  try { $db->q("DELETE FROM sgi_app_chaves WHERE hash=?", array(hash('sha256', (string)$chave))); } catch(Throwable $e){}
}
