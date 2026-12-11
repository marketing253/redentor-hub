<?php
/* ============================================================
   sgi_central.php — SGI de vários clientes (vendido pela 8ON)

   Cada empresa cliente abre em <endereço do SGI>/c/<slug>/ e tem tudo
   seu, separado das outras:
     <pasta de dados>/clientes/<slug>/sgi.sqlite   o banco (mesmas tabelas do SGI)
     <pasta de dados>/clientes/<slug>/arquivos/    documentos e evidências
     <pasta de dados>/clientes/<slug>/logo.txt     logo (data URL)
   A lista de clientes fica em <pasta de dados>/central.sqlite.
   Pasta de dados: variável SGI_CLIENTES_DADOS (padrão uploads/sgi_clientes,
   que nega acesso pela web).

   Quem cadastra, libera, suspende, renova e exclui é o painel da 8ON,
   pela rota POST /central.php (central.php), com a chave SGI_CENTRAL_CHAVE.

   O SGI da Redentor (sgi.redentorhub.com.br, MySQL) não passa por aqui:
   sem /c/<slug> no endereço, nada deste arquivo é usado.
   ============================================================ */

define('SGI_SLUG_CLIENTE', '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/');

function sgic_pasta_base(){
  $d = rtrim((string)(getenv('SGI_CLIENTES_DADOS') ?: __DIR__.'/uploads/sgi_clientes'), '/\\');
  if(!is_dir($d)) @mkdir($d, 0750, true);
  if(is_dir($d) && !file_exists($d.'/.htaccess'))
    @file_put_contents($d.'/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
  return $d;
}

function sgic_db(){
  static $pdo = null;
  if($pdo) return $pdo;
  $pdo = new PDO('sqlite:'.sgic_pasta_base().'/central.sqlite', null, null,
    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
  $pdo->exec('PRAGMA busy_timeout=10000');
  $pdo->exec("CREATE TABLE IF NOT EXISTS clientes (slug TEXT PRIMARY KEY, nome TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ativo', validade TEXT NOT NULL DEFAULT '', aviso TEXT NOT NULL DEFAULT '',
    cor TEXT NOT NULL DEFAULT '', cor2 TEXT NOT NULL DEFAULT '', criado_em TEXT NOT NULL, atualizado_em TEXT NOT NULL)");
  return $pdo;
}
function sgic_buscar($slug){
  if(!preg_match(SGI_SLUG_CLIENTE, (string)$slug)) return null;
  $st = sgic_db()->prepare('SELECT * FROM clientes WHERE slug=?'); $st->execute(array($slug));
  return $st->fetch() ?: null;
}

function sgic_pasta_cliente($slug, $criar = true){
  $d = sgic_pasta_base().'/clientes/'.$slug;
  if($criar && !is_dir($d)) @mkdir($d, 0750, true);
  return $d;
}

/* null = pode usar; senão, o texto que a pessoa vê. */
function sgic_bloqueio($c){
  if(!$c) return 'Este endereço não está ativo.';
  if($c['status'] !== 'ativo') return $c['aviso'] !== '' ? $c['aviso'] : 'O acesso a este sistema está suspenso. Fale com a 8ON para reativar.';
  if($c['validade'] !== '' && $c['validade'] < date('Y-m-d'))
    return 'O período contratado terminou em '.date('d/m/Y', strtotime($c['validade'])).'. Fale com a 8ON para renovar.';
  return null;
}

/* Banco do cliente: um SQLite por empresa, com as tabelas do SGI. */
function sgic_pdo($slug){
  $pdo = new PDO('sqlite:'.sgic_pasta_cliente($slug).'/sgi.sqlite');
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->exec('PRAGMA busy_timeout=10000');
  $pdo->exec('PRAGMA journal_mode=WAL');
  return $pdo;
}

function sgic_cor_mistura($hex, $t){
  $r = array(); foreach(array(1, 3, 5) as $i){ $v = hexdec(substr($hex, $i, 2)); $r[] = (int)round($t < 0 ? $v * (1 + $t) : $v + (255 - $v) * $t); }
  return sprintf('#%02x%02x%02x', $r[0], $r[1], $r[2]);
}
function sgic_cor($v, $padrao){ return preg_match('/^#[0-9a-f]{6}$/i', (string)$v) ? strtolower($v) : $padrao; }

/* Logo do cliente (data URL) ou ''. */
function sgic_logo($slug){
  $f = sgic_pasta_cliente($slug, false).'/logo.txt';
  return is_file($f) ? (string)file_get_contents($f) : '';
}

/* O cliente que está usando o SGI agora (o roteador sgi_cliente.php grava).
   Devolve null na instalação da Redentor. */
function sgic_atual(){ return $GLOBALS['SGI_CLIENTE'] ?? null; }

/* Troca as cores da Redentor (azul e dourado) pelas do cliente em qualquer
   texto: tela, CSS, SVG e e-mail. */
function sgic_trocar_cores($txt, $c){
  $cor = sgic_cor($c['cor'] ?? '', ''); $cor2 = sgic_cor($c['cor2'] ?? '', '');
  $troca = array();
  if($cor !== '') $troca += array(
    '#3B4192'=>$cor, '#2A2F6C'=>sgic_cor_mistura($cor, -.3), '#2A2F55'=>sgic_cor_mistura($cor, -.45),
    '#1B1F3B'=>sgic_cor_mistura($cor, -.62), '#1b1f4b'=>sgic_cor_mistura($cor, -.55), '#12152B'=>sgic_cor_mistura($cor, -.72),
    '#1E2342'=>sgic_cor_mistura($cor, -.6), '#3A4070'=>sgic_cor_mistura($cor, -.35), '#4A5190'=>sgic_cor_mistura($cor, -.15),
    '#8A90C2'=>sgic_cor_mistura($cor, .45), '#eceefa'=>sgic_cor_mistura($cor, .9));
  if($cor2 !== '') $troca += array(
    '#D9A93F'=>$cor2, '#D9A83F'=>$cor2, '#e0b34a'=>sgic_cor_mistura($cor2, .1), '#B07D22'=>sgic_cor_mistura($cor2, -.2),
    '#F3D58A'=>sgic_cor_mistura($cor2, .45), '#6B5A2E'=>sgic_cor_mistura($cor2, -.5));
  foreach($troca as $de => $para) $txt = str_ireplace(array($de, '%23'.substr($de, 1)), array($para, '%23'.substr($para, 1)), $txt);
  return $txt;
}
