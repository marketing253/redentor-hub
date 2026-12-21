<?php
/* ============================================================
   sgi_push.php — avisos do Windows (notificação push) para o SGI
   instalado pelo navegador (sgi.webmanifest + apps/sgi-sw.js).

   A pessoa clica em "Ativar avisos" e o navegador entrega uma
   assinatura push (sgi_push_subs). De tempos em tempos o servidor
   calcula as pendências de cada assinante — as mesmas do sino — e
   manda uma notificação para cada pendência nova (sgi_push_vistas
   guarda o que já foi avisado). A rodada roda:
     - logo depois de qualquer gravação (alguém passou algo para alguém);
     - quando o sino de qualquer tela aberta consulta o painel (1 min);
     - pela ação push_rodada com a chave do cron (n8n), para garantir.

   Criptografia e VAPID: mesmo esquema do push.php do Hub, com as
   mesmas chaves (push_secrets.php / env VAPID_*).
   ============================================================ */

define('SGI_PUSH_INTERVALO', 45);   /* segundos entre rodadas puxadas pelo sino */

function sgi_push_tabela(SgiDb $db){
  static $feito = false;
  if($feito) return;
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_push_subs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    endpoint VARCHAR(700) NOT NULL,
    p256dh VARCHAR(200) NOT NULL,
    auth VARCHAR(100) NOT NULL,
    falhas INT NOT NULL DEFAULT 0,
    criado_em DATETIME NOT NULL,
    UNIQUE KEY uq_push_ep (endpoint),
    KEY ix_push_usu (usuario_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_push_vistas (
    usuario_id INT NOT NULL PRIMARY KEY,
    chaves MEDIUMTEXT NOT NULL,
    em DATETIME NOT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $feito = true;
}

function sgi_push_vapid(){
  static $v = null;
  if($v !== null) return $v;
  $s = @include __DIR__.'/push_secrets.php';
  $pub = getenv('VAPID_PUBLIC') ?: (is_array($s) ? ($s['public'] ?? '') : '');
  $pri = getenv('VAPID_PRIVATE') ?: (is_array($s) ? ($s['private'] ?? '') : '');
  $sub = getenv('VAPID_SUBJECT') ?: (is_array($s) ? ($s['subject'] ?? '') : '');
  $v = ($pub && $pri) ? array('public'=>$pub, 'private'=>$pri, 'subject'=>$sub ?: 'mailto:sgi@redentorhub.com.br') : array();
  return $v;
}

/* Ações da tela (com sessão): push_chave, push_assinar, push_sair. */
function sgi_push_acao(SgiDb $db, $uid, $acao, $b){
  if($acao === 'push_chave'){
    $v = sgi_push_vapid();
    if(!$v) sgi_erro('Os avisos do Windows ainda não foram configurados no servidor.');
    return array('chave'=>$v['public']);
  }
  sgi_push_tabela($db);
  $ep = (string)($b['endpoint'] ?? '');
  if($acao === 'push_sair'){
    $db->q("DELETE FROM sgi_push_subs WHERE endpoint=? AND usuario_id=?", array($ep, (int)$uid));
    return array();
  }
  if($acao !== 'push_assinar') sgi_erro('Ação desconhecida.');
  $k = is_array($b['keys'] ?? null) ? $b['keys'] : array();
  $p = (string)($k['p256dh'] ?? ''); $a = (string)($k['auth'] ?? '');
  if(!preg_match('#^https://[^\s]{10,690}$#', $ep) || !preg_match('/^[A-Za-z0-9_-]{20,200}$/', $p) || !preg_match('/^[A-Za-z0-9_-]{8,100}$/', $a))
    sgi_erro('Assinatura de aviso inválida.');
  if(!sgi_push_host_ok($ep)) sgi_erro('Este navegador usa um serviço de avisos que o SGI não conhece. Use o Edge, o Chrome ou o Firefox.');
  /* O mesmo navegador pode trocar de pessoa: a assinatura fica com quem entrou por último. */
  $db->q("DELETE FROM sgi_push_subs WHERE endpoint=?", array($ep));
  $db->q("INSERT INTO sgi_push_subs (usuario_id, endpoint, p256dh, auth, falhas, criado_em) VALUES (?,?,?,?,0,?)",
    array((int)$uid, $ep, $p, $a, sgi_agora()));
  /* No máximo 5 navegadores por pessoa: o mais antigo sai. */
  $ids = array_map('intval', array_column($db->q("SELECT id FROM sgi_push_subs WHERE usuario_id=? ORDER BY id DESC", array((int)$uid)), 'id'));
  foreach(array_slice($ids, 5) as $velho) $db->q("DELETE FROM sgi_push_subs WHERE id=?", array($velho));
  /* Quem acabou de ativar não recebe de uma vez tudo o que já estava pendente. */
  sgi_push_marcar_vistas($db, (int)$uid);
  return array('ativo'=>true);
}

/* Pendências do sino em forma de lista (mesma regra do apps/sgi.html: itensMinhas). */
function sgi_push_itens($m){
  $out = array();
  $add = function($tipo, $id, $t, $d, $prazo, $agenda = false) use (&$out){
    $out[] = array('k'=>$tipo.$id.'|'.$t, 't'=>$t, 'd'=>(string)$d, 'prazo'=>(string)$prazo, 'agenda'=>$agenda);
  };
  foreach($m['aprovar'] ?? array() as $d) $add('doc', $d['id'], $d['acao'].' · '.$d['codigo'].(!empty($d['versao']) ? ' rev. '.$d['versao'] : ''), $d['titulo'], $d['prazo'] ?? '');
  foreach($m['verificar'] ?? array() as $o) $add('oc', $o['id'], 'Verificar eficácia · '.$o['numero'], $o['titulo'], '');
  foreach($m['acoes'] ?? array() as $a) $add('acao', $a['id'], $a['descricao'], 'Ação da '.$a['numero'].' · '.$a['titulo'], $a['prazo'] ?? '');
  foreach($m['ocorrencias'] ?? array() as $o) $add('oc', $o['id'], $o['numero'].' · '.$o['titulo'], 'Você é o responsável', $o['prazo'] ?? '');
  foreach($m['ciencia'] ?? array() as $d) $add('cie', $d['id'], 'Ler e dar ciência · '.$d['codigo'], $d['titulo'].' · rev. '.$d['versao_vigente'], '');
  foreach($m['registros'] ?? array() as $x) $add('reg', $x['id'], $x['acao'].' · '.$x['numero'], $x['titulo'], $x['prazo'] ?? '', !empty($x['aviso']));
  /* Lembrete 10 minutos antes da reunião (sai uma vez: a chave muda por reunião). */
  foreach($m['lembretes'] ?? array() as $x) $add('lem', $x['id'], 'Reunião às '.$x['hora'].' · '.$x['titulo'],
    trim(($x['min'] ? 'Começa em '.$x['min'].' min' : 'Começando agora').($x['local'] ? ' · '.$x['local'] : '')), '');
  return $out;
}

function sgi_push_pendencias(SgiDb $db, $uid){
  $p = sgi_executar($db, (int)$uid, 'painel', array(), array());
  return sgi_push_itens($p['minhas'] ?? array());
}

function sgi_push_marcar_vistas(SgiDb $db, $uid){
  try { $itens = sgi_push_pendencias($db, $uid); } catch(Throwable $e){ $itens = array(); }
  $db->q("DELETE FROM sgi_push_vistas WHERE usuario_id=?", array((int)$uid));
  $db->q("INSERT INTO sgi_push_vistas (usuario_id, chaves, em) VALUES (?,?,?)",
    array((int)$uid, json_encode(array_column($itens, 'k'), JSON_UNESCAPED_UNICODE), sgi_agora()));
}

/* Texto de cada notificação: até 3 pendências novas, uma por aviso; mais que isso, um resumo. */
function sgi_push_mensagens($novas){
  $data = function($i){
    if(!$i['prazo'] || !preg_match('/^(\d{4})-(\d\d)-(\d\d)/', $i['prazo'], $m)) return '';
    $venc = !$i['agenda'] && substr($i['prazo'], 0, 10) < sgi_hoje();
    return ($i['agenda'] ? 'Data: ' : ($venc ? 'Venceu em ' : 'Prazo: ')).$m[3].'/'.$m[2].'/'.$m[1];
  };
  if(count($novas) > 3){
    $l = array_map(function($i){ return '• '.$i['t']; }, array_slice($novas, 0, 3));
    return array(array('title'=>count($novas).' pendências novas no SGI', 'body'=>implode("\n", $l)."\n…", 'tag'=>'sgi-resumo'));
  }
  $out = array();
  foreach($novas as $i){
    $dt = $data($i);
    $out[] = array('title'=>$i['t'], 'body'=>trim($i['d'].($dt ? "\n".$dt : '')), 'tag'=>'sgi-'.md5($i['k']));
  }
  return $out;
}

/* A rodada: para cada assinante, o que é novo desde a última vez. */
function sgi_push_rodada(SgiDb $db){
  sgi_push_tabela($db);
  /* Trava: duas rodadas ao mesmo tempo mandariam o mesmo aviso duas vezes. */
  $db->q("DELETE FROM sgi_config WHERE chave='push_trava' AND valor < ?", array((string)(time() - 120)));
  try { $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('push_trava', ?)", array((string)time())); }
  catch(Throwable $e){ return array('pessoas'=>0, 'enviados'=>0, 'ocupado'=>true); }
  try { return sgi_push_rodada_corpo($db); }
  finally { $db->q("DELETE FROM sgi_config WHERE chave='push_trava'"); }
}
function sgi_push_rodada_corpo(SgiDb $db){
  $db->q("DELETE FROM sgi_config WHERE chave='push_rodada'");
  $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('push_rodada', ?)", array((string)time()));
  $enviados = 0; $pessoas = 0;
  foreach($db->q("SELECT DISTINCT usuario_id FROM sgi_push_subs") as $r){
    $uid = (int)$r['usuario_id'];
    try { $itens = sgi_push_pendencias($db, $uid); } catch(Throwable $e){ continue; }
    $pessoas++;
    $antes = $db->valor("SELECT chaves FROM sgi_push_vistas WHERE usuario_id=?", array($uid));
    $vistas = $antes === null ? null : (json_decode($antes, true) ?: array());
    $db->q("DELETE FROM sgi_push_vistas WHERE usuario_id=?", array($uid));
    $db->q("INSERT INTO sgi_push_vistas (usuario_id, chaves, em) VALUES (?,?,?)",
      array($uid, json_encode(array_column($itens, 'k'), JSON_UNESCAPED_UNICODE), sgi_agora()));
    if($vistas === null) continue;
    $novas = array_values(array_filter($itens, function($i) use ($vistas){ return !in_array($i['k'], $vistas, true); }));
    if(!$novas) continue;
    $subs = $db->q("SELECT id, endpoint, p256dh, auth, falhas FROM sgi_push_subs WHERE usuario_id=?", array($uid));
    foreach(sgi_push_mensagens($novas) as $msg){
      $msg['url'] = '/apps/sgi.html'; $msg['icon'] = '/apps/sgi-icon-192.png';
      $payload = json_encode($msg, JSON_UNESCAPED_UNICODE);
      foreach($subs as $s){
        $http = sgi_push_enviar($s['endpoint'], $s['p256dh'], $s['auth'], $payload);
        if($http >= 200 && $http < 300){ $enviados++; if($s['falhas']) $db->q("UPDATE sgi_push_subs SET falhas=0 WHERE id=?", array((int)$s['id'])); }
        elseif($http === 404 || $http === 410 || (int)$s['falhas'] >= 20) $db->q("DELETE FROM sgi_push_subs WHERE id=?", array((int)$s['id']));
        else $db->q("UPDATE sgi_push_subs SET falhas=falhas+1 WHERE id=?", array((int)$s['id']));
      }
    }
  }
  return array('pessoas'=>$pessoas, 'enviados'=>$enviados);
}

/* Vale rodar agora? Depois de gravar: sempre. Pelo sino: no máximo a cada SGI_PUSH_INTERVALO s. */
function sgi_push_vez(SgiDb $db, $acao){
  if($acao === 'eu' || substr($acao, 0, 5) === 'push_' || substr($acao, -6) === '_lista' || substr($acao, -8) === '_detalhe') return false;
  try {
    if(!(int)$db->valor("SELECT COUNT(*) FROM sgi_push_subs")) return false;
  } catch(Throwable $e){ return false; }   /* ninguém ativou ainda: tabela nem existe */
  /* Gravou algo (alguém passou algo para alguém): roda já. Consultas (chat a
     cada poucos segundos, agenda, indicadores, painel) só a cada SGI_PUSH_INTERVALO s. */
  $grava = preg_match('/^(doc|reg|oc|acao|ind|usuario|acesso|novidade)_/', $acao) && !preg_match('/_(lista|detalhe|agenda|info|indicadores|dados)$/', $acao);
  if($grava) return true;
  return (int)$db->valor("SELECT valor FROM sgi_config WHERE chave='push_rodada'") < time() - SGI_PUSH_INTERVALO;
}

/* ── Envio (Web Push, aes128gcm + VAPID), igual ao push.php do Hub. Devolve o HTTP. ── */
function sgi_push_enviar($endpoint, $userPubB64, $authB64, $payload){
  if(isset($GLOBALS['sgi_push_teste'])){ $GLOBALS['sgi_push_teste'][] = array($endpoint, json_decode($payload, true)); return 201; }
  if(!sgi_push_host_ok($endpoint)) return 410;
  $v = sgi_push_vapid();
  if(!$v || !function_exists('curl_init')) return 0;
  $jwt = sgi_push_jwt(parse_url($endpoint, PHP_URL_SCHEME).'://'.parse_url($endpoint, PHP_URL_HOST), $v);
  if($jwt === false) return 0;
  $body = sgi_push_cifrar($userPubB64, $authB64, $payload);
  if($body === false) return 0;
  $ch = curl_init($endpoint);
  curl_setopt_array($ch, array(CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>8, CURLOPT_CONNECTTIMEOUT=>3,
    CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
    CURLOPT_HTTPHEADER=>array('Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high',
      'Authorization: vapid t='.$jwt.', k='.$v['public'])));
  curl_exec($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return $http;
}

/* Só os serviços de aviso dos navegadores (Chrome/Edge/Firefox/Safari):
   o endereço vem do navegador, e sem esta lista o servidor poderia ser
   usado para mandar pedidos a qualquer lugar. */
function sgi_push_host_ok($ep){
  $h = strtolower((string)parse_url($ep, PHP_URL_HOST));
  if($h === '' || parse_url($ep, PHP_URL_SCHEME) !== 'https' || parse_url($ep, PHP_URL_PORT)) return false;
  foreach(array('fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com') as $ok) if($h === $ok) return true;
  return (bool)preg_match('/(^|\.)notify\.windows\.com$|(^|\.)push\.apple\.com$|(^|\.)push\.services\.mozilla\.com$/', $h);
}

/* Corpo cifrado (RFC 8291/8188, aes128gcm, um registro só). */
function sgi_push_cifrar($userPubB64, $authB64, $payload){
  $b64d = function($s){ return base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4)); };
  $hkdf = function($ikm, $info, $len){
    $t = ''; $okm = '';
    for($i = 1; strlen($okm) < $len; $i++){ $t = hash_hmac('sha256', $t.$info.chr($i), $ikm, true); $okm .= $t; }
    return substr($okm, 0, $len);
  };
  $userPub = $b64d($userPubB64); $authSecret = $b64d($authB64);
  $local = openssl_pkey_new(array('curve_name'=>'prime256v1', 'private_key_type'=>OPENSSL_KEYTYPE_EC));
  $ld = openssl_pkey_get_details($local);
  $localPub = "\x04".str_pad($ld['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($ld['ec']['y'], 32, "\0", STR_PAD_LEFT);
  $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(
    hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$userPub), 64, "\n")."-----END PUBLIC KEY-----\n");
  $shared = $peer ? openssl_pkey_derive($peer, $local) : false;
  if($shared === false) return false;
  $ikm = $hkdf(hash_hmac('sha256', $shared, $authSecret, true), "WebPush: info\x00".$userPub.$localPub, 32);
  $salt = random_bytes(16);
  $prk = hash_hmac('sha256', $ikm, $salt, true);
  $cek = $hkdf($prk, "Content-Encoding: aes128gcm\x00", 16);
  $nonce = $hkdf($prk, "Content-Encoding: nonce\x00", 12);
  $tag = '';
  $enc = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
  if($enc === false) return false;
  return $salt.pack('N', 4096).chr(strlen($localPub)).$localPub.$enc.$tag;
}

/* Assinatura VAPID (JWT ES256) para o serviço de push do navegador. */
function sgi_push_jwt($aud, $v){
  $b64d = function($s){ return base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4)); };
  $b64e = function($d){ return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); };
  /* A chave pública VAPID já vem com o 0x04 na frente (65 bytes); sem ele, põe. */
  $pub = $b64d($v['public']); if(strlen($pub) === 64) $pub = "\x04".$pub;
  $unsig = $b64e(json_encode(array('typ'=>'JWT', 'alg'=>'ES256'))).'.'.$b64e(json_encode(array('aud'=>$aud, 'exp'=>time() + 43200, 'sub'=>$v['subject'])));
  $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode(
      hex2bin('30770201010420').str_pad($b64d($v['private']), 32, "\0", STR_PAD_LEFT).
      hex2bin('a00a06082a8648ce3d030107a144034200').$pub), 64, "\n")."-----END EC PRIVATE KEY-----\n";
  $key = openssl_pkey_get_private($pem);
  $sig = '';
  if(!$key || !openssl_sign($unsig, $sig, $key, OPENSSL_ALGO_SHA256)) return false;
  /* DER → r||s */
  $pos = 2; $rl = ord($sig[$pos + 1]); $r = substr($sig, $pos + 2, $rl); $pos += 2 + $rl;
  $sl = ord($sig[$pos + 1]); $s = substr($sig, $pos + 2, $sl);
  $raw = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT).str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
  return $unsig.'.'.$b64e($raw);
}
