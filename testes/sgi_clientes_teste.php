<?php
/* ============================================================
   testes/sgi_clientes_teste.php — SGI de vários clientes (8ON):
   a central (central.php) e o SGI rodando no banco de um cliente.

   Rodar (pdo_sqlite, mbstring, fileinfo e gd):
     php testes/sgi_clientes_teste.php
   ============================================================ */

if(PHP_SAPI !== 'cli') exit('Só pela linha de comando.');
$dados = sys_get_temp_dir().'/sgi_clientes_teste_'.getmypid();
putenv('SGI_CLIENTES_DADOS='.$dados);
putenv('SGI_ENDERECO=https://sgi.exemplo.com.br');
define('SGI_TESTE', 1);
define('SGI_CENTRAL_TESTE', 1);
define('SGI_PASTA', $dados.'/arquivos_teste');
require __DIR__.'/../central.php';

$ok = 0; $falhas = array();
function confere($nome, $cond){ global $ok, $falhas; if($cond) $ok++; else { $falhas[] = $nome; echo "  FALHOU: $nome\n"; } }
function central($r){
  try { central_executar($r); return array(0, null); }
  catch(CentralResposta $e){ return array($e->code, $e->v); }
}
function apagar($d){
  if(!is_dir($d)) return;
  foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f)
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
  @rmdir($d);
}
/* Logo PNG 120x60 de verdade (o e-mail embute PNG). */
$im = imagecreatetruecolor(120, 60); imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30));
ob_start(); imagepng($im); $png = ob_get_clean();
$logo = 'data:image/png;base64,'.base64_encode($png);

echo "Redentor sem cliente: nada muda\n";
confere('sem cliente a marca é SGI Redentor', sgi_cliente() === null && sgi_marca() === 'SGI Redentor');
confere('salas de fábrica da Redentor', sgi_salas_padrao() === array('Sala Angelo Gulin', 'Sala João Gulin'));
confere('texto sem cliente não é tocado', sgi_marca_texto('SGI Redentor #3B4192') === 'SGI Redentor #3B4192');
confere('lista de reclamação de passageiro na Redentor', sgi_listas()['tipos_ocorrencia']['reclamacao'] === 'Reclamação de passageiro');
confere('URL base da Redentor sem SGI_CLIENTE_URL', !defined('SGI_CLIENTE_URL'));

echo "Central: salvar cliente novo\n";
list($cod, $v) = central(array('acao'=>'salvar', 'slug'=>'Transvale!', 'nome'=>'X'));
confere('slug inválido recusado', $cod === 422);
list($cod, $v) = central(array('acao'=>'salvar', 'slug'=>'transvale', 'nome'=>''));
confere('nome obrigatório', $cod === 422);
list($cod, $v) = central(array('acao'=>'salvar', 'slug'=>'transvale', 'nome'=>'Trans Vale', 'logo'=>'data:text/html;base64,AAAA'));
confere('logo inválida recusada', $cod === 422 && !sgic_buscar('transvale'));
list($cod, $v) = central(array('acao'=>'salvar', 'slug'=>'transvale', 'nome'=>'Transportes Vale Verde', 'status'=>'ativo',
  'validade'=>date('Y-m-d', strtotime('+1 year')), 'cor'=>'#0E7A3B', 'cor2'=>'#F2B705', 'logo'=>$logo,
  'admin'=>array('nome'=>'Maria Qualidade', 'email'=>'maria@vale.com.br')));
confere('cliente novo criado', $cod === 200 && $v['cliente']['slug'] === 'transvale' && $v['cliente']['nome'] === 'Transportes Vale Verde');
confere('cliente novo devolve acesso do admin', !empty($v['acesso']['usuario']) && strlen($v['acesso']['senha']) === 10);
confere('endereço /c/<slug>', $v['cliente']['endereco'] === 'https://sgi.exemplo.com.br/c/transvale');
confere('logoUrl aponta para a logo do cliente', strpos($v['cliente']['logoUrl'], 'https://sgi.exemplo.com.br/c/transvale/logo-cliente?v=') === 0 && $v['cliente']['logo'] === true);
confere('cores gravadas em minúsculas', $v['cliente']['cor'] === '#0e7a3b' && $v['cliente']['cor2'] === '#f2b705');
confere('banco próprio do cliente', is_file($dados.'/clientes/transvale/sgi.sqlite'));
confere('pasta de dados nega acesso pela web', is_file($dados.'/.htaccess'));
$acesso = $v['acesso'];

$cli = sgic_buscar('transvale');
$GLOBALS['SGI_CLIENTE'] = $cli;
$db = new SgiDb(sgic_pdo('transvale'));
confere('primeira empresa é o próprio cliente', $db->valor("SELECT nome FROM sgi_empresas") === 'Transportes Vale Verde' && $db->valor("SELECT sigla FROM sgi_empresas") === 'TVV');
$adm = $db->linha("SELECT * FROM sgi_usuarios WHERE username=?", array($acesso['usuario']));
confere('admin é administrador do SGI', $adm && $adm['role'] === 'admin' && $adm['name'] === 'Maria Qualidade' && $adm['email'] === 'maria@vale.com.br');
confere('sem salas da Redentor no cliente', json_decode(sgi_cfg($db)['agd_salas'], true) === array('Sala de reuniões') && strpos(json_encode(sgi_agd_salas($db)), 'Gulin') === false);
confere('indicadores de partida genéricos (nada de ônibus)', !$db->valor("SELECT COUNT(*) FROM sgi_indicadores WHERE nome LIKE '%viage%' OR nome LIKE '%frota%' OR nome LIKE '%passageir%'")
  && (int)$db->valor("SELECT COUNT(*) FROM sgi_indicadores") === 5);
confere('sem as novidades da Redentor', !(int)$db->valor("SELECT COUNT(*) FROM sgi_novidades"));
confere('reclamação de cliente, sem URBS', sgi_listas()['tipos_ocorrencia']['reclamacao'] === 'Reclamação de cliente' && !in_array('URBS', sgi_listas()['canais'], true));
confere('marca do cliente', sgi_marca() === 'SGI Transportes Vale Verde');

echo "Login do admin com a senha gerada\n";
$r = sgi_login($db, array('login'=>$acesso['usuario'], 'senha'=>$acesso['senha']), '');
confere('senha gerada confere e pede a senha própria', !empty($r['criar_senha']));
$e = null; try { sgi_login($db, array('login'=>$acesso['usuario'], 'senha'=>'errada123'), ''); } catch(SgiErro $x){ $e = $x->getMessage(); }
confere('senha errada recusada', $e !== null);
$r = sgi_criar_senha($db, array('login'=>$acesso['usuario'], 'atual'=>$acesso['senha'], 'senha'=>'minha.senha1', 'senha2'=>'minha.senha1'), '');
confere('cria a senha própria e entra', !empty($r['uid']));
$uid = $r['uid'];
$eu = sgi_eu($db, $uid);
confere('admin entra como gestor com todas as empresas', $eu['admin_hub'] && $eu['papel'] === 'gestor' && count($eu['empresas']) === 1);
$p = sgi_executar($db, $uid, 'painel', array(), array());
confere('painel abre no banco do cliente', is_array($p));

echo "E-mail com a marca do cliente\n";
$GLOBALS['sgi_emails'] = array();
$r = sgi_executar($db, $uid, 'usuario_salvar', array('nome'=>'João Auditor', 'usuario'=>'joao', 'email'=>'joao@vale.com.br'), array());
$m = end($GLOBALS['sgi_emails']);
confere('boas-vindas enviado', $m && $m['para'] === 'joao@vale.com.br');
confere('assunto com o nome do cliente', $m && strpos($m['assunto'], 'SGI Transportes Vale Verde') !== false && strpos($m['assunto'], 'Redentor') === false);
confere('texto e HTML sem Redentor', $m && stripos($m['texto'].$m['html'], 'redentor') === false);
confere('HTML na cor do cliente', $m && stripos($m['html'], '#0e7a3b') !== false && stripos($m['html'], '#3B4192') === false && stripos($m['html'], '#D9A93F') === false);
confere('logo do cliente no e-mail (120x60 → 112x56)', $m && strpos($m['html'], 'width="112" height="56"') !== false);
$lg = sgi_cliente_logo_email();
confere('logo PNG embutível', $lg && $lg[1] === 'image/png' && $lg[2] === 112);

echo "Central: alterar, listar e números\n";
sgi_executar($db, $uid, 'oc_salvar', array('empresa_id'=>(int)$db->valor("SELECT id FROM sgi_empresas"), 'tipo'=>'nc', 'titulo'=>'Falha no processo',
  'descricao'=>'Descrição da falha', 'data_ocorrencia'=>date('Y-m-d'), 'gravidade'=>'media', 'origem'=>'Auditoria interna'), array());
list($cod, $v) = central(array('acao'=>'salvar', 'slug'=>'transvale', 'nome'=>'Vale Verde Transportes', 'status'=>'suspenso', 'admin'=>array('nome'=>'Maria Q.')));
confere('alterar não cria outro admin', $cod === 200 && $v['acesso'] === null && (int)$db->valor("SELECT COUNT(*) FROM sgi_usuarios WHERE role='admin'") === 1);
confere('alterar troca o nome do admin', $db->valor("SELECT name FROM sgi_usuarios WHERE id=?", array($uid)) === 'Maria Q.');
confere('empresa renomeada junto', $db->valor("SELECT nome FROM sgi_empresas") === 'Vale Verde Transportes');
confere('cores e logo mantidas quando não vêm', $v['cliente']['cor'] === '#0e7a3b' && $v['cliente']['logo'] === true);
central(array('acao'=>'salvar', 'slug'=>'alfa', 'nome'=>'Alfa Alimentos'));
list($cod, $v) = central(array('acao'=>'listar'));
$t = array_column($v['clientes'], null, 'slug');
confere('listar traz os dois clientes', $cod === 200 && count($v['clientes']) === 2 && isset($t['alfa'], $t['transvale']));
confere('listar traz status e validade', $t['transvale']['status'] === 'suspenso' && $t['transvale']['validade'] === date('Y-m-d', strtotime('+1 year')));
confere('números do cliente', $t['transvale']['numeros']['usuarios'] === 2 && $t['transvale']['numeros']['ocorrencias_abertas'] === 1);
confere('cliente sem logo', $t['alfa']['logo'] === false && $t['alfa']['logoUrl'] === '');
confere('clientes não se misturam', (int)$t['alfa']['numeros']['ocorrencias_abertas'] === 0 && (int)$t['alfa']['numeros']['usuarios'] === 1);

echo "Bloqueio\n";
confere('suspenso bloqueia', sgic_bloqueio(sgic_buscar('transvale')) !== null);
confere('ativo e no prazo libera', sgic_bloqueio(sgic_buscar('alfa')) === null);
central(array('acao'=>'salvar', 'slug'=>'alfa', 'validade'=>date('Y-m-d', strtotime('-1 day'))));
confere('validade vencida bloqueia', strpos((string)sgic_bloqueio(sgic_buscar('alfa')), 'terminou em') !== false);
central(array('acao'=>'salvar', 'slug'=>'alfa', 'validade'=>date('Y-m-d')));
confere('vence hoje ainda libera', sgic_bloqueio(sgic_buscar('alfa')) === null);
confere('inexistente bloqueia', sgic_bloqueio(sgic_buscar('ninguem')) !== null);

echo "Central: nova senha do admin\n";
list($cod, $v) = central(array('acao'=>'senha', 'slug'=>'transvale'));
confere('senha nova devolvida', $cod === 200 && strlen($v['acesso']['senha']) === 10 && $v['acesso']['usuario'] === $acesso['usuario']);
$r = sgi_login($db, array('login'=>$acesso['usuario'], 'senha'=>$v['acesso']['senha']), '');
confere('senha nova entra (e pede a própria)', !empty($r['criar_senha']));
$e = null; try { sgi_login($db, array('login'=>$acesso['usuario'], 'senha'=>'minha.senha1'), ''); } catch(SgiErro $x){ $e = $x->getMessage(); }
confere('senha antiga deixa de valer', $e !== null);
list($cod, $v) = central(array('acao'=>'senha', 'slug'=>'nada'));
confere('senha de cliente inexistente', $cod === 404);

echo "Tela do cliente\n";
require_once __DIR__.'/../sgi_central.php';
$GLOBALS['SGI_CLIENTE'] = null;
$src = file_get_contents(__DIR__.'/../apps/sgi.html');
eval('?>'.preg_replace('/^.*?(function sgic_tela\(.*?\n\}\n).*$/s', '<?php $1', file_get_contents(__DIR__.'/../sgi_cliente.php')));
$tela = sgic_tela($src, sgic_buscar('transvale'), '/c/transvale');
confere('tela sem logo da Redentor', strpos($tela, 'img/redentor') === false && strpos($tela, '/c/transvale/logo-cliente?v=') !== false);
confere('tela sem o nome Redentor', stripos($tela, 'SGI Redentor') === false && strpos($tela, 'SGI <span>Vale Verde Transportes</span>') !== false);
confere('tela sem o fundo de ônibus', strpos($tela, 'class="ent-fundo"') === false && strpos($src, 'class="ent-fundo"') !== false);
confere('tela na cor do cliente', stripos($tela, '#3B4192') === false && stripos($tela, '#0e7a3b') !== false);
confere('login do navegador separado por cliente', strpos($tela, '"c:transvale:"') !== false);
confere('API continua relativa (../sgi.php)', strpos($tela, "var API = '../sgi.php';") !== false);

echo "Central: excluir\n";
list($cod, $v) = central(array('acao'=>'excluir', 'slug'=>'transvale', 'confirma'=>'outro'));
confere('confirmação errada não exclui', $cod === 422 && sgic_buscar('transvale'));
$db = null; $x = null; $e = null; $r = null; $p = null; $GLOBALS['SGI_CLIENTE'] = null; gc_collect_cycles();
list($cod, $v) = central(array('acao'=>'excluir', 'slug'=>'transvale', 'confirma'=>'transvale'));
confere('excluir tira da lista', $cod === 200 && !sgic_buscar('transvale'));
confere('dados guardados em excluidos/, não apagados', $v['guardado'] !== '' && is_file($dados.'/excluidos/'.$v['guardado'].'/sgi.sqlite') && !is_dir($dados.'/clientes/transvale'));
list($cod, $v) = central(array('acao'=>'excluir', 'slug'=>'transvale', 'confirma'=>'transvale'));
confere('excluir de novo: não encontrado', $cod === 404);
list($cod, $v) = central(array('acao'=>'xyz'));
confere('ação desconhecida', $cod === 400);

apagar($dados);
echo "\n$ok ok, ".count($falhas)." falha(s)\n";
exit($falhas ? 1 : 0);
