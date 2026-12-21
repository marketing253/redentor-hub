<?php
/* ============================================================
   sgi_converter.php — converte em PDF, fora da tela, os arquivos que o
   SGI mostra convertidos (Excel, Word antigo, PowerPoint, Visio).

   Sem isto, a primeira pessoa que abre cada planilha espera o LibreOffice
   converter na hora. Com isto, quando alguém abre, o PDF já está pronto.

   Só roda pela linha de comando (pela web devolve 404):
     php sgi_converter.php [--pasta=/caminho] [arquivo ...]
   - com arquivos: converte só esses (é o que o envio de arquivo chama,
     em segundo plano, logo depois de gravar);
   - sem arquivos: passa pela pasta inteira e converte o que ainda não tem
     PDF (é o que o container roda ao subir, depois de cada deploy).
   O que já foi convertido é pulado na hora: rodar de novo não custa nada.
   ============================================================ */
if(PHP_SAPI !== 'cli'){ http_response_code(404); exit; }

$arquivos = array();
foreach(array_slice($argv, 1) as $a){
  if(strpos($a, '--pasta=') === 0){ if(!defined('SGI_PASTA')) define('SGI_PASTA', rtrim(substr($a, 8), '/')); }
  else $arquivos[] = $a;
}
define('SGI_BIBLIOTECA', 1);
require __DIR__.'/sgi.php';

if(!sgi_soffice()) exit(0);
$dir = sgi_pasta();

/* Varredura completa: uma de cada vez (o container pode subir de novo
   enquanto a anterior ainda roda). */
$trava = null;
if(!$arquivos){
  @mkdir($dir.'/pdf', 0755, true);
  $trava = fopen($dir.'/pdf/.varredura', 'c');
  if(!$trava || !flock($trava, LOCK_EX | LOCK_NB)) exit(0);
  $arquivos = glob($dir.'/*.*') ?: array();
}

$feitos = 0; $falhas = 0;
foreach($arquivos as $f){
  if(!is_file($f) || !sgi_pdf_ok(basename($f))) continue;
  try { sgi_pdf_convertido($f); $feitos++; }
  catch(Throwable $e){ $falhas++; error_log('[sgi] conversão em segundo plano: '.basename($f).': '.$e->getMessage()); }
}
if(PHP_SAPI === 'cli' && $trava) fwrite(STDERR, "[sgi] arquivos prontos para a tela: $feitos, falhas: $falhas\n");
