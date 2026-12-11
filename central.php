<?php
/* ============================================================
   central.php — ligação com o painel da 8ON (Sistemas → SGI)

   POST JSON {acao, ...} com o cabeçalho X-Central-Chave = SGI_CENTRAL_CHAVE
   (variável do servidor, 24+ caracteres). Sem a variável, a rota fica
   desligada — é o caso do Hub e do SGI da Redentor.

     listar                         clientes com os números de cada um
     salvar {slug, nome, status, validade, cor, cor2, logo, aviso,
             admin:{nome, email}}   cria ou altera; cliente novo devolve
                                    acesso {usuario, senha} do administrador
     senha  {slug}                  nova senha do administrador do cliente
     excluir {slug, confirma}       tira o cliente do ar; a pasta de dados vai
                                    para <dados>/excluidos/<slug>-<data> (não apaga)

   Cada cliente usa o mesmo SGI, em /c/<slug>/, com banco, arquivos, nome,
   logo e cores dele (sgi_central.php e sgi_cliente.php).
   ============================================================ */

define('SGI_BIBLIOTECA', 1);
require_once __DIR__.'/sgi.php';

if(!function_exists('central_sair')){
  function central_sair($v, $code = 200){
    if(defined('SGI_CENTRAL_TESTE')) throw new CentralResposta($v, $code);
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    echo json_encode($v, JSON_UNESCAPED_UNICODE); exit;
  }
}
class CentralResposta extends Exception { public $v; public $code; function __construct($v, $code){ parent::__construct('resposta'); $this->v = $v; $this->code = $code; } }

function central_t($v, $max){ return mb_substr(trim((string)($v ?? '')), 0, $max, 'UTF-8'); }
function central_senha_nova(){
  $a = 'abcdefghjkmnpqrstuvwxyz23456789'; $s = '';
  for($i = 0; $i < 10; $i++) $s .= $a[random_int(0, strlen($a) - 1)];
  return $s;
}
function central_endereco($slug){
  $base = rtrim((string)getenv('SGI_ENDERECO'), '/');
  if($base === ''){
    $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $base = 'https://'.$host;
  }
  return $base.'/c/'.$slug;
}
/* Números lidos direto do banco do cliente, sem criar nada. */
function central_numeros($slug){
  $zero = array('documentos'=>0, 'ocorrencias_abertas'=>0, 'acoes_pendentes'=>0, 'usuarios'=>0);
  $f = sgic_pasta_cliente($slug, false).'/sgi.sqlite';
  if(!is_file($f)) return $zero;
  try {
    $p = new PDO('sqlite:'.$f, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $n = function($sql) use ($p){ try { return (int)$p->query($sql)->fetchColumn(); } catch(Throwable $e){ return 0; } };
    return array('documentos'=>$n("SELECT COUNT(*) FROM sgi_documentos WHERE status='vigente'"),
      'ocorrencias_abertas'=>$n("SELECT COUNT(*) FROM sgi_ocorrencias WHERE status NOT IN ('encerrada','cancelada')"),
      'acoes_pendentes'=>$n("SELECT COUNT(*) FROM sgi_acoes WHERE status='pendente'"),
      'usuarios'=>$n("SELECT COUNT(*) FROM sgi_usuarios WHERE ativo=1"));
  } catch(Throwable $e){ return $zero; }
}
function central_saida($c){
  $lf = sgic_pasta_cliente($c['slug'], false).'/logo.txt';
  $end = central_endereco($c['slug']);
  return array('slug'=>$c['slug'], 'nome'=>$c['nome'], 'status'=>$c['status'], 'validade'=>$c['validade'], 'aviso'=>$c['aviso'],
    'cor'=>$c['cor'], 'cor2'=>$c['cor2'], 'endereco'=>$end, 'logo'=>is_file($lf),
    'logoUrl'=>is_file($lf) ? $end.'/logo-cliente?v='.substr(md5_file($lf), 0, 8) : '',
    'criadoEm'=>$c['criado_em'], 'numeros'=>central_numeros($c['slug']));
}
/* Abre o SGI do cliente (cria as tabelas na primeira vez). */
function central_sgi($c){
  $GLOBALS['SGI_CLIENTE'] = $c;
  $db = new SgiDb(sgic_pdo($c['slug']));
  sgi_estrutura($db);
  return $db;
}
function central_sigla($nome){
  $p = array_values(array_filter(preg_split('/\s+/u', trim($nome)), function($x){ return mb_strlen($x, 'UTF-8') > 2; }));
  $s = ''; foreach(array_slice($p, 0, 4) as $x) $s .= mb_strtoupper(mb_substr($x, 0, 1, 'UTF-8'), 'UTF-8');
  return $s !== '' ? $s : mb_strtoupper(mb_substr($nome, 0, 3, 'UTF-8'), 'UTF-8');
}

function central_executar($r){
  $db = sgic_db();
  $acao = (string)($r['acao'] ?? '');

  if($acao === 'listar'){
    $l = $db->query('SELECT * FROM clientes ORDER BY nome')->fetchAll();
    central_sair(array('clientes'=>array_map('central_saida', $l)));
  }

  if($acao === 'salvar'){
    $slug = strtolower(central_t($r['slug'] ?? '', 40));
    if(!preg_match(SGI_SLUG_CLIENTE, $slug)) central_sair(array('erro'=>'Endereço inválido: use letras minúsculas, números e hífen.'), 422);
    $atual = sgic_buscar($slug);
    $nome = central_t($r['nome'] ?? ($atual['nome'] ?? ''), 120);
    if($nome === '') central_sair(array('erro'=>'Informe o nome da empresa.'), 422);
    $status = in_array($r['status'] ?? '', array('ativo', 'suspenso'), true) ? $r['status'] : ($atual['status'] ?? 'ativo');
    $val = (string)($r['validade'] ?? ($atual['validade'] ?? ''));
    if($val !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) central_sair(array('erro'=>'Validade inválida.'), 422);
    $cor = array_key_exists('cor', $r) ? sgic_cor($r['cor'], '') : ($atual['cor'] ?? '');
    $cor2 = array_key_exists('cor2', $r) ? sgic_cor($r['cor2'], '') : ($atual['cor2'] ?? '');
    $aviso = array_key_exists('aviso', $r) ? central_t($r['aviso'], 300) : ($atual['aviso'] ?? '');
    $adm = is_array($r['admin'] ?? null) ? $r['admin'] : array();
    $admEmail = mb_strtolower(central_t($adm['email'] ?? '', 160), 'UTF-8');
    if($admEmail !== '' && !filter_var($admEmail, FILTER_VALIDATE_EMAIL)) central_sair(array('erro'=>'E-mail do administrador inválido.'), 422);
    $logo = null;
    if(array_key_exists('logo', $r)){
      $logo = (string)$r['logo'];
      if($logo !== '' && !(strlen($logo) <= 700000 && preg_match('#^data:image/(png|jpeg|webp|svg\+xml);base64,[A-Za-z0-9+/=]+$#', $logo)))
        central_sair(array('erro'=>'Logo inválida: envie PNG, JPG, WebP ou SVG de até 500 KB.'), 422);
    }
    $agora = date('c');
    $db->prepare('INSERT INTO clientes(slug,nome,status,validade,aviso,cor,cor2,criado_em,atualizado_em) VALUES(?,?,?,?,?,?,?,?,?)
      ON CONFLICT(slug) DO UPDATE SET nome=excluded.nome, status=excluded.status, validade=excluded.validade,
      aviso=excluded.aviso, cor=excluded.cor, cor2=excluded.cor2, atualizado_em=excluded.atualizado_em')
      ->execute(array($slug, $nome, $status, $val, $aviso, $cor, $cor2, $agora, $agora));
    $pasta = sgic_pasta_cliente($slug);
    if($logo !== null){
      if($logo === '') @unlink($pasta.'/logo.txt');
      else file_put_contents($pasta.'/logo.txt', $logo);
    }
    $c = sgic_buscar($slug);
    $sgi = central_sgi($c);
    /* A primeira empresa do SGI é o próprio cliente; renomeia junto enquanto o nome for o do cadastro. */
    $emp = $sgi->linha("SELECT * FROM sgi_empresas ORDER BY id LIMIT 1");
    if(!$emp) $sgi->inserir('sgi_empresas', array('nome'=>$nome, 'sigla'=>central_sigla($nome), 'ativo'=>1, 'ordem'=>1));
    elseif($atual && $emp['nome'] === $atual['nome'] && $nome !== $atual['nome']) $sgi->atualizar('sgi_empresas', array('nome'=>$nome), $emp['id']);
    $acesso = null;
    $admId = (int)$sgi->valor("SELECT valor FROM sgi_config WHERE chave='central_admin'");
    if(!$admId || !$sgi->valor("SELECT id FROM sgi_usuarios WHERE id=?", array($admId))){
      /* Cliente novo: administrador do SGI com senha provisória (troca no 1º acesso). */
      $senha = central_senha_nova();
      $login = $sgi->valor("SELECT id FROM sgi_usuarios WHERE LOWER(username)='admin'") ? sgi_usuario_curto($sgi, 'admin '.$slug) : 'admin';
      $admId = $sgi->inserir('sgi_usuarios', array('username'=>$login, 'name'=>central_t($adm['nome'] ?? '', 120) ?: 'Administrador',
        'email'=>$admEmail !== '' ? $admEmail : null, 'senha_hash'=>password_hash($senha, PASSWORD_DEFAULT), 'role'=>'admin',
        'telefone'=>'', 'ativo'=>1, 'trocar_senha'=>1, 'criado_em'=>sgi_agora()));
      $sgi->q("DELETE FROM sgi_config WHERE chave='central_admin'");
      $sgi->q("INSERT INTO sgi_config (chave, valor) VALUES ('central_admin', ?)", array((string)$admId));
      $acesso = array('usuario'=>$login, 'senha'=>$senha);
    } elseif($adm){
      $d = array();
      if(central_t($adm['nome'] ?? '', 120) !== '') $d['name'] = central_t($adm['nome'], 120);
      if($admEmail !== '' && !$sgi->valor("SELECT id FROM sgi_usuarios WHERE LOWER(email)=? AND id<>?", array($admEmail, $admId))) $d['email'] = $admEmail;
      if($d) $sgi->atualizar('sgi_usuarios', $d, $admId);
    }
    central_sair(array('cliente'=>central_saida($c), 'acesso'=>$acesso));
  }

  if($acao === 'senha'){
    $slug = strtolower(central_t($r['slug'] ?? '', 40));
    $c = sgic_buscar($slug);
    if(!$c) central_sair(array('erro'=>'Cliente não encontrado.'), 404);
    $sgi = central_sgi($c);
    $admId = (int)$sgi->valor("SELECT valor FROM sgi_config WHERE chave='central_admin'");
    $u = $admId ? $sgi->linha("SELECT id, username FROM sgi_usuarios WHERE id=?", array($admId)) : null;
    if(!$u) central_sair(array('erro'=>'O administrador deste cliente não existe mais. Salve o cliente de novo para criar outro.'), 404);
    $senha = central_senha_nova();
    $sgi->q("UPDATE sgi_usuarios SET senha_hash=?, trocar_senha=1, ativo=1, senha_token=NULL, senha_token_em=NULL WHERE id=?",
      array(password_hash($senha, PASSWORD_DEFAULT), (int)$u['id']));
    sgi_app_revogar($sgi, (int)$u['id']);
    central_sair(array('acesso'=>array('usuario'=>$u['username'], 'senha'=>$senha)));
  }

  if($acao === 'excluir'){
    $slug = strtolower(central_t($r['slug'] ?? '', 40));
    if(!sgic_buscar($slug)) central_sair(array('erro'=>'Cliente não encontrado.'), 404);
    if(strtolower(central_t($r['confirma'] ?? '', 40)) !== $slug) central_sair(array('erro'=>'Confirmação inválida.'), 422);
    $pasta = sgic_pasta_cliente($slug, false);
    $guardado = '';
    if(is_dir($pasta)){   /* guarda os dados à parte (LGPD: a 8ON apaga depois do prazo) */
      $lixo = sgic_pasta_base().'/excluidos';
      if(!is_dir($lixo)) @mkdir($lixo, 0750, true);
      $guardado = $lixo.'/'.$slug.'-'.date('Ymd-His');
      if(!@rename($pasta, $guardado)) central_sair(array('erro'=>'Não consegui mover os dados do cliente. Nada foi excluído.'), 500);
    }
    $db->prepare('DELETE FROM clientes WHERE slug=?')->execute(array($slug));
    central_sair(array('ok'=>true, 'guardado'=>$guardado !== '' ? basename($guardado) : ''));
  }

  central_sair(array('erro'=>'Ação desconhecida.'), 400);
}

if(!defined('SGI_CENTRAL_TESTE')){
  error_reporting(E_ALL); ini_set('display_errors', '0');
  $chave = (string)getenv('SGI_CENTRAL_CHAVE');
  if(strlen($chave) < 24) central_sair(array('erro'=>'Ligação com a 8ON desligada: defina SGI_CENTRAL_CHAVE (24+ caracteres) no servidor.'), 503);
  if($_SERVER['REQUEST_METHOD'] !== 'POST') central_sair(array('erro'=>'Método não permitido.'), 405);
  if(!hash_equals($chave, (string)($_SERVER['HTTP_X_CENTRAL_CHAVE'] ?? ''))){ usleep(400000); central_sair(array('erro'=>'Chave inválida.'), 401); }
  $r = json_decode((string)file_get_contents('php://input'), true);
  if(!is_array($r)) central_sair(array('erro'=>'Pedido inválido.'), 400);
  try { central_executar($r); }
  catch(Throwable $e){
    error_log('[sgi central] '.$e->getMessage().' em '.$e->getFile().':'.$e->getLine());
    central_sair(array('erro'=>'Erro no servidor do SGI.'), 500);
  }
}
