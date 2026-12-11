<?php
/* ============================================================
   sgi_cliente.php — roteador do SGI de clientes da 8ON

   O .htaccess da raiz manda para cá tudo que começa com /c/<slug>/:
     /c/<slug>/                 → abre a tela (apps/sgi.html)
     /c/<slug>/apps/sgi.html    → a mesma tela do SGI, com o nome, a logo
                                  e as cores do cliente
     /c/<slug>/sgi.php          → a API do SGI, no banco SQLite do cliente
     /c/<slug>/logo-cliente     → a logo do cliente (ou a inicial na cor dele)
     /c/<slug>/apps/<arquivo>   → ícones, service worker e bibliotecas da tela
   Cliente suspenso, vencido ou inexistente não abre nada.

   A tela e a API são as mesmas do SGI da Redentor: os endereços da tela
   são relativos (../sgi.php), então funcionam dentro de /c/<slug>/ sem
   mudar uma linha. O que é da Redentor (logo, ônibus da entrada, nome)
   é trocado aqui, na saída.
   ============================================================ */

require_once __DIR__.'/sgi_central.php';

$sgic_caminho = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if(!preg_match('#^/c/([a-z0-9-]{1,40})(/.*)?$#', $sgic_caminho, $m)){ http_response_code(404); exit('Endereço inválido.'); }
$sgic_slug = $m[1];
$sgic_resto = ltrim((string)($m[2] ?? ''), '/');
$sgic_pre = '/c/'.$sgic_slug;

function sgic_pagina_bloqueio($msg){
  http_response_code(403);
  header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
  $m = htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
  echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sistema indisponível</title>'
     .'<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f4f5f7;font-family:"Segoe UI",Arial,sans-serif;color:#141a2b}'
     .'main{max-width:440px;margin:24px;background:#fff;border:1px solid #dfe3ea;border-radius:10px;padding:28px}h1{font-size:20px;margin:0 0 10px}p{margin:0;color:#4b5368;line-height:1.5}</style></head>'
     .'<body><main><h1>Sistema indisponível</h1><p>'.$m.'</p></main></body></html>';
  exit;
}

try { $sgic_cli = is_file(sgic_pasta_base().'/central.sqlite') ? sgic_buscar($sgic_slug) : null; }
catch(Throwable $e){ error_log('[sgi central] '.$e->getMessage()); $sgic_cli = null; }

if($msg = sgic_bloqueio($sgic_cli)){
  if($sgic_resto === 'sgi.php'){
    http_response_code(403); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode(array('ok'=>false, 'erro'=>$msg, 'sessao'=>false, 'bloqueado'=>true), JSON_UNESCAPED_UNICODE); exit;
  }
  sgic_pagina_bloqueio($msg);
}

/* ── Logo do cliente (sem logo: a inicial da empresa na cor dela) ── */
if($sgic_resto === 'logo-cliente'){
  $f = sgic_logo($sgic_slug);
  header('X-Content-Type-Options: nosniff'); header('Cache-Control: public, max-age=300');
  if(preg_match('#^data:(image/(?:jpeg|png|webp|svg\+xml));base64,(.+)$#s', $f, $mm)){
    header('Content-Type: '.$mm[1]);
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
    echo base64_decode($mm[2]); exit;
  }
  $cor = sgic_cor($sgic_cli['cor'], '#2f3a8f');
  $ini = htmlspecialchars(mb_strtoupper(mb_substr(trim((string)$sgic_cli['nome']), 0, 1, 'UTF-8'), 'UTF-8'), ENT_QUOTES | ENT_XML1, 'UTF-8');
  header('Content-Type: image/svg+xml');
  echo '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 96 96"><rect width="96" height="96" rx="20" fill="'.$cor.'"/>'
     .'<text x="48" y="64" text-anchor="middle" font-family="Segoe UI,Arial,sans-serif" font-size="52" font-weight="700" fill="#fff">'.$ini.'</text></svg>';
  exit;
}

/* ── API do SGI no banco do cliente ── */
if($sgic_resto === 'sgi.php'){
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
  $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
  $GLOBALS['SGI_CLIENTE'] = $sgic_cli;
  $GLOBALS['sgi_cliente_pdo'] = sgic_pdo($sgic_slug);
  define('SGI_PASTA', sgic_pasta_cliente($sgic_slug).'/arquivos');
  define('SGI_CLIENTE_URL', ($https ? 'https' : 'http').'://'.$host.$sgic_pre);
  /* Cada empresa com o seu cookie de sessão: todas dividem o mesmo endereço. */
  session_name('SGIC_'.strtoupper(str_replace('-', '_', $sgic_slug)));
  chdir(__DIR__);
  require __DIR__.'/sgi.php';
  exit;
}

if($sgic_resto === '' || $sgic_resto === 'apps' || $sgic_resto === 'apps/'){
  header('Location: '.$sgic_pre.'/apps/sgi.html', true, 302); exit;
}

/* ── A tela do SGI com a marca do cliente ── */
function sgic_tela($html, $c, $pre){
  $nome = htmlspecialchars($c['nome'], ENT_QUOTES, 'UTF-8');
  $logo = $pre.'/logo-cliente?v='.substr(md5(sgic_logo($c['slug']).$c['cor']), 0, 8);
  /* Login, "lembrar senha" e preferências guardados no navegador ficam
     separados por empresa (todas dividem o mesmo endereço). */
  $iso = '<script>(function(){var P='.json_encode('c:'.$c['slug'].':').',S=Storage.prototype,g=S.getItem,s=S.setItem,r=S.removeItem;'
       .'S.getItem=function(k){return g.call(this,P+k)};S.setItem=function(k,v){return s.call(this,P+k,v)};S.removeItem=function(k){return r.call(this,P+k)}})();</script>';
  $html = preg_replace('/<head>/', '<head>'.$iso, $html, 1);
  /* Fundo da entrada sem as linhas e os ônibus da Redentor. */
  $html = preg_replace('#<svg class="ent-fundo".*?</svg>#s', '', $html);
  $html = str_replace(
    array('../img/redentor.png', 'SGI <span>Redentor</span>', 'SGI Redentor', 'alt="Redentor"', 'Resposta ao passageiro',
          'Sistema de Gestão Integrada das empresas do grupo: qualidade, segurança e meio ambiente no mesmo lugar.'),
    array($logo, 'SGI <span>'.$nome.'</span>', 'SGI '.$nome, 'alt="'.$nome.'"', 'Resposta ao cliente',
          'Sistema de Gestão Integrada: qualidade, segurança e meio ambiente no mesmo lugar.'),
    $html);
  return sgic_trocar_cores($html, $c);
}

if(strpos($sgic_resto, 'apps/') === 0){
  $arq = substr($sgic_resto, 5);
  $tipos = array('html'=>'text/html; charset=utf-8', 'js'=>'application/javascript; charset=utf-8', 'mjs'=>'application/javascript; charset=utf-8',
    'css'=>'text/css; charset=utf-8', 'png'=>'image/png', 'svg'=>'image/svg+xml', 'webmanifest'=>'application/manifest+json',
    'json'=>'application/json', 'woff2'=>'font/woff2', 'wasm'=>'application/wasm');
  $ext = strtolower(pathinfo($arq, PATHINFO_EXTENSION));
  $real = realpath(__DIR__.'/apps/'.$arq);
  $raiz = realpath(__DIR__.'/apps');
  $ok = preg_match('#^[A-Za-z0-9._/-]+$#', $arq) && strpos($arq, '..') === false && isset($tipos[$ext])
     && $real && $raiz && strpos($real, $raiz.DIRECTORY_SEPARATOR) === 0 && is_file($real)
     && ($ext !== 'html' || $arq === 'sgi.html')
     && (strpos($arq, '/') === false ? (strpos($arq, 'sgi') === 0 || $arq === 'pdf.worker.min.js' || $arq === 'pptx-preview.bundle.js') : strpos($arq, 'vendor/') === 0);
  if(!$ok){ header('Location: '.$sgic_pre.'/apps/sgi.html', true, 302); exit; }
  $txt = file_get_contents($real);
  if($arq === 'sgi.html') $txt = sgic_tela($txt, $sgic_cli, $sgic_pre);
  if($arq === 'sgi.webmanifest'){
    $j = json_decode($txt, true) ?: array();
    $j['name'] = 'SGI '.$sgic_cli['nome'];
    $j['description'] = 'Sistema de Gestão Integrada · '.$sgic_cli['nome'];
    $j['theme_color'] = sgic_cor_mistura(sgic_cor($sgic_cli['cor'], '#3b4192'), -.62);
    $txt = json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
  }
  header('Content-Type: '.$tipos[$ext]);
  header('X-Content-Type-Options: nosniff');
  if($ext === 'html'){
    header('X-Frame-Options: SAMEORIGIN'); header('Referrer-Policy: no-referrer');
    $et = md5($txt); header('ETag: "'.$et.'"'); header('Cache-Control: no-cache');
    if(strpos((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $et) !== false){ http_response_code(304); exit; }
  } elseif($ext === 'js' && strpos($arq, 'sgi-sw') === 0) header('Cache-Control: no-cache');
  else header('Cache-Control: public, max-age=86400');
  echo $txt;
  exit;
}

header('Location: '.$sgic_pre.'/apps/sgi.html', true, 302);
exit;
