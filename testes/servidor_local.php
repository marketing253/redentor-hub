<?php
/* ============================================================
   testes/servidor_local.php — SGI rodando no PC, com SQLite, para
   testar o app de avisos (sgi-avisos) e a tela sem o MySQL.

   1) Criar o banco de teste (apaga o anterior):
        php testes/servidor_local.php semente
      Usuários: admin / admin.local1  e  maria / maria.local1
   2) Subir o servidor (na pasta do projeto):
        php -S 127.0.0.1:8090 testes/servidor_local.php
      Tela: http://127.0.0.1:8090/apps/sgi.html
   3) Criar uma pendência nova para a maria (o app deve avisar):
        php testes/servidor_local.php nova

   O banco fica em %TEMP%\sgi_local.sqlite (ou na variável SGI_DEV_DB).
   Não vai para o servidor: a pasta testes/ fica fora da imagem.
   ============================================================ */

$arqDb = getenv('SGI_DEV_DB') ?: sys_get_temp_dir().'/sgi_local.sqlite';

if(PHP_SAPI === 'cli'){
  define('SGI_TESTE', 1);
  require __DIR__.'/../sgi.php';
  $cmd = $argv[1] ?? '';
  if($cmd === 'semente'){
    @unlink($arqDb);
    $pdo = new PDO('sqlite:'.$arqDb);
    $pdo->exec("CREATE TABLE portal_usuarios (id INTEGER PRIMARY KEY, username TEXT, name TEXT, role TEXT, telefone TEXT)");
    $pdo->exec("INSERT INTO portal_usuarios VALUES (1,'admin','Admin Local','admin',''), (2,'maria','Maria Teste','user','')");
    $db = new SgiDb($pdo);
    sgi_estrutura($db);
    foreach(array(1=>'admin.local1', 2=>'maria.local1') as $id => $s)
      $db->q("UPDATE sgi_usuarios SET ativo=1, trocar_senha=0, senha_em=?, senha_hash=? WHERE id=?", array(sgi_agora(), password_hash($s, PASSWORD_DEFAULT), $id));
    $A = sgi_executar($db, 1, 'empresa_salvar', array('nome'=>'Empresa Local', 'sigla'=>'EL'), array())['id'];
    sgi_executar($db, 1, 'acesso_salvar', array('usuario_id'=>2, 'papel'=>'membro', 'empresas'=>array($A)), array());
    sgi_executar($db, 1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião de análise crítica',
      'data_ref'=>date('Y-m-d', strtotime('+3 days')), 'responsavel_id'=>1,
      'dados'=>array('hora_ini'=>'09:00', 'hora_fim'=>'10:00', 'local'=>'Sala de reuniões', 'pessoas'=>array(2))), array());
    sgi_executar($db, 1, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Auditoria do almoxarifado',
      'data_ref'=>date('Y-m-d', strtotime('-1 day')), 'responsavel_id'=>2), array());
    echo "Banco criado em $arqDb\n";
    exit;
  }
  if($cmd === 'nova'){
    $db = new SgiDb(new PDO('sqlite:'.$arqDb));
    $A = (int)$db->valor("SELECT MIN(id) FROM sgi_empresas");
    $r = sgi_executar($db, 1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião nova '.date('H:i:s'),
      'data_ref'=>date('Y-m-d', strtotime('+5 days')), 'responsavel_id'=>1,
      'dados'=>array('hora_ini'=>'14:00', 'hora_fim'=>'15:00', 'pessoas'=>array(2))), array());
    echo "Reunião nova criada (id {$r['id']})\n";
    exit;
  }
  exit("Use: php testes/servidor_local.php semente | nova\n");
}

/* Servidor embutido do PHP: só o sgi.php passa por aqui; o resto é arquivo. */
$caminho = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if($caminho !== '/sgi.php') return false;
if(!is_file($arqDb)){ header('Content-Type: application/json'); exit('{"ok":false,"erro":"Rode antes: php testes/servidor_local.php semente"}'); }
$GLOBALS['sgi_dev_pdo'] = new PDO('sqlite:'.$arqDb);
chdir(dirname(__DIR__));
require dirname(__DIR__).'/sgi.php';
