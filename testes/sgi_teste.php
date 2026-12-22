<?php
/* ============================================================
   testes/sgi_teste.php — testa a API do SGI inteira em SQLite.

   Rodar (precisa das extensões pdo_sqlite, mbstring e fileinfo):
     php testes/sgi_teste.php

   Não roda no servidor: a pasta testes/ fica fora da imagem
   (.dockerignore).
   ============================================================ */

if(PHP_SAPI !== 'cli') exit('Só pela linha de comando.');
define('SGI_TESTE', 1);
define('SGI_PASTA', sys_get_temp_dir().'/sgi_teste_'.getmypid());
require __DIR__.'/../sgi.php';

$pdo = new PDO('sqlite::memory:');
$db = new SgiDb($pdo);
$pdo->exec("CREATE TABLE portal_usuarios (id INTEGER PRIMARY KEY, username TEXT, name TEXT, role TEXT, telefone TEXT)");
$pdo->exec("INSERT INTO portal_usuarios VALUES
  (1,'admin','Admin do Hub','admin','41999990001'),
  (2,'ana','Ana Gestora','user','41999990002'),
  (3,'bruno','Bruno Membro A','user',''),
  (4,'carla','Carla Leitora A','user',''),
  (5,'davi','Davi Membro B','user',''),
  (6,'eva','Eva sem acesso','user','')");
sgi_estrutura($db);

$ok = 0; $falhas = array();
function confere($nome, $cond){ global $ok, $falhas; if($cond) $ok++; else { $falhas[] = $nome; echo "  FALHOU: $nome\n"; } }
function api($uid, $acao, $b = array(), $arq = array()){ global $db; return sgi_executar($db, $uid, $acao, $b, $arq); }
function erro($uid, $acao, $b = array(), $arq = array()){
  try { api($uid, $acao, $b, $arq); return null; } catch(SgiErro $e){ return $e->getMessage(); }
}
function arquivo($nome, $conteudo = "%PDF-1.4 teste"){
  $t = tempnam(sys_get_temp_dir(), 'sgi'); file_put_contents($t, $conteudo);
  return array('arquivo'=>array('name'=>$nome, 'tmp_name'=>$t, 'size'=>strlen($conteudo), 'error'=>0));
}

echo "Usuários próprios (migração)\n";
confere('usuários do Hub copiados com o mesmo id', (int)$db->valor("SELECT COUNT(*) FROM sgi_usuarios") === 6
  && $db->valor("SELECT name FROM sgi_usuarios WHERE id=4") === 'Carla Leitora A');
confere('só admin e quem tinha acesso ficam ativos', (int)$db->valor("SELECT COUNT(*) FROM sgi_usuarios WHERE ativo=1") === 1
  && (int)$db->valor("SELECT ativo FROM sgi_usuarios WHERE id=1") === 1);
/* No resto do teste todos começam ativos, como antes. */
$db->q("UPDATE sgi_usuarios SET ativo=1");

/* Convite pendente do esquema antigo vira usuário sem senha. */
$pdo2 = new PDO('sqlite::memory:');
$db2 = new SgiDb($pdo2);
$pdo2->exec("CREATE TABLE portal_usuarios (id INTEGER PRIMARY KEY, username TEXT, name TEXT, role TEXT, senha_hash TEXT)");
$pdo2->exec("INSERT INTO portal_usuarios VALUES (1,'Chefe','José da Silva','admin','".password_hash('segredo1', PASSWORD_DEFAULT)."')");
$pdo2->exec("CREATE TABLE portal_convites (id INTEGER PRIMARY KEY, token TEXT, nome_sugerido TEXT, role TEXT, criado_por TEXT, usado_por INT, expira TEXT, criado_em TEXT)");
$pdo2->exec("CREATE TABLE sgi_convites (token TEXT PRIMARY KEY, nome TEXT, nivel_id INT, empresas TEXT, superior_nome TEXT, criado_em TEXT)");
$pdo2->exec("INSERT INTO portal_convites (token, usado_por) VALUES ('t1', NULL), ('t2', NULL)");
$pdo2->exec("INSERT INTO sgi_convites VALUES ('t1','João da Silva',NULL,'[1]','José da Silva',NULL), ('t2','Maria Souza',NULL,'[1]','João da Silva',NULL)");
sgi_estrutura($db2);
$j = $db2->linha("SELECT * FROM sgi_usuarios WHERE name='João da Silva'");
confere('convite pendente vira usuário com senha provisória', $j && $j['username'] === 'joao.silva' && password_verify('12345678', $j['senha_hash']) && (int)$j['trocar_senha'] === 1 && (int)$j['ativo'] === 1);
confere('convite migrado leva o acesso e o superior', $db2->valor("SELECT papel FROM sgi_acessos WHERE usuario_id=?", array($j['id'])) === 'leitor'
  && (int)$db2->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=?", array($j['id'])) === 1
  && (int)$db2->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=(SELECT id FROM sgi_usuarios WHERE name='Maria Souza')") === (int)$j['id']);
confere('convites antigos apagados', !(int)$db2->valor("SELECT COUNT(*) FROM sgi_convites") && !(int)$db2->valor("SELECT COUNT(*) FROM portal_convites"));
confere('senha do Hub não é copiada', (function() use ($db2){ try { sgi_login($db2, array('login'=>'chefe', 'senha'=>'segredo1'), 'ip'); return false; } catch(SgiErro $e){ return true; } })());
confere('migrado entra com 12345678 e tem de trocar (usuário vira minúsculo)', !empty(sgi_login($db2, array('login'=>'CHEFE', 'senha'=>'12345678'), 'ip')['criar_senha']));
/* Banco que já tinha migrado no esquema 10 com a senha do Hub copiada. */
$db2->q("UPDATE sgi_usuarios SET senha_hash=? WHERE username='chefe'", array(password_hash('segredo1', PASSWORD_DEFAULT)));
$db2->q("INSERT INTO sgi_usuarios (username, name, senha_hash, senha_em, ativo) VALUES ('ja.criou', 'Já Criou', ?, ?, 1)", array(password_hash('minha123', PASSWORD_DEFAULT), date('Y-m-d H:i:s')));
$db2->q("UPDATE sgi_config SET valor='10' WHERE chave='schema'");
sgi_estrutura($db2);
confere('esquema 11 apaga a senha copiada do Hub e o 13 põe a provisória', !empty(sgi_login($db2, array('login'=>'chefe', 'senha'=>'12345678'), 'ip')['criar_senha']));
confere('esquema 11 mantém a senha criada no SGI', isset(sgi_login($db2, array('login'=>'ja.criou', 'senha'=>'minha123'), 'ip')['uid']));

echo "Estrutura\n";
confere('indicadores de partida', (int)$db->valor("SELECT COUNT(*) FROM sgi_indicadores") === 8);
sgi_estrutura($db);
confere('estrutura idempotente', (int)$db->valor("SELECT COUNT(*) FROM sgi_indicadores") === 8);

echo "Acesso\n";
$e = api(6, 'eu');
confere('sem acesso: eu responde, papel nulo', $e['eu']['papel'] === null);
confere('sem acesso: painel barrado', strpos((string)erro(6, 'painel'), 'acesso') !== false);
confere('admin do hub é gestor', api(1, 'eu')['eu']['papel'] === 'gestor');

$A = api(1, 'empresa_salvar', array('nome'=>'Empresa A', 'sigla'=>'EA'))['id'];
$B = api(1, 'empresa_salvar', array('nome'=>'Empresa B', 'sigla'=>'EB'))['id'];
confere('gestor via config', erro(1, 'acesso_salvar', array('usuario_id'=>2, 'papel'=>'gestor')) === null);
api(1, 'acesso_salvar', array('usuario_id'=>3, 'papel'=>'membro', 'empresas'=>array($A)));
api(1, 'acesso_salvar', array('usuario_id'=>4, 'papel'=>'leitor', 'empresas'=>array($A)));
api(2, 'acesso_salvar', array('usuario_id'=>5, 'papel'=>'membro', 'empresas'=>array($B)));
confere('membro precisa de empresa', erro(1, 'acesso_salvar', array('usuario_id'=>6, 'papel'=>'membro')) !== null);
confere('membro não configura', erro(3, 'empresa_salvar', array('nome'=>'X')) !== null);
confere('não rebaixa admin', erro(2, 'acesso_salvar', array('usuario_id'=>1, 'papel'=>'leitor')) !== null);
confere('gestor vê as duas', count(api(2, 'eu')['eu']['empresas']) === 2);
confere('membro vê só a dele', api(3, 'eu')['eu']['empresas'] === array($A));
confere('lista de usuários exclui quem não tem acesso',
  !in_array(6, array_column(api(3, 'eu')['usuarios'], 'id'), true));

echo "Ocorrências\n";
$nc = array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Ônibus saiu sem extintor',
  'descricao'=>'Inspeção de saída encontrou veículo 1234 sem extintor.', 'origem'=>'Inspeção / fiscalização',
  'norma'=>'45001', 'gravidade'=>'alta', 'data_fato'=>date('Y-m-d'));
$r = api(3, 'oc_salvar', $nc);
$idNc = $r['id'];
confere('numeração RNC', $r['numero'] === 'RNC-'.date('Y').'-0001');
$par = api(3, 'oc_salvar', $nc);
confere('mesma RNC de novo: avisa e não grava', isset($par['parecidos'][0]['numero']) && !isset($par['id'])
  && (int)$db->valor("SELECT COUNT(*) FROM sgi_ocorrencias") === 1);
confere('segunda RNC numera 0002', api(3, 'oc_salvar', $nc + array('ignorar_parecido'=>1))['numero'] === 'RNC-'.date('Y').'-0002');
confere('membro B não registra na A', erro(5, 'oc_salvar', $nc) !== null);
confere('membro B não vê a RNC da A', erro(5, 'oc_detalhe', array('id'=>$idNc)) !== null);
confere('lista do membro B vazia', count(api(5, 'oc_lista')['itens']) === 0);
confere('lista do gestor tem 2', count(api(2, 'oc_lista')['itens']) === 2);
confere('data futura barrada', erro(3, 'oc_salvar', array('data_fato'=>date('Y-m-d', strtotime('+2 days'))) + $nc) !== null);
confere('título obrigatório', erro(3, 'oc_salvar', array('titulo'=>'') + $nc) !== null);

$rl = api(4, 'oc_salvar', array('tipo'=>'melhoria', 'empresa_id'=>$A, 'titulo'=>'Sugestão', 'descricao'=>'Trocar o quadro de avisos',
  'responsavel_id'=>3, 'prazo'=>date('Y-m-d', strtotime('+5 days'))));
$oLeitor = api(4, 'oc_detalhe', array('id'=>$rl['id']))['ocorrencia'];
confere('leitor registra, mas sem definir responsável', $oLeitor['responsavel_id'] === null && $rl['numero'] === 'OM-'.date('Y').'-0001');
confere('leitor não muda fase', erro(4, 'oc_status', array('id'=>$rl['id'], 'para'=>'acao')) !== null);
confere('leitor não edita RNC alheia', erro(4, 'oc_salvar', array('id'=>$idNc) + $nc) !== null);

echo "Fluxo da RNC\n";
confere('não pula para verificação', erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao')) !== null);
$ab = api(3, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Análise feita com a RNC aberta', 'descricao'=>'x', 'ignorar_parecido'=>1));
$r = api(3, 'oc_analise', array('id'=>$ab['id'], 'causa_metodo'=>'5porques', 'causa_dados'=>array('porques'=>array('a', '', '', '', '')), 'causa_raiz'=>'a'));
confere('análise salva com a RNC aberta passa para Em análise', $r['status'] === 'analise' && api(3, 'oc_detalhe', array('id'=>$ab['id']))['ocorrencia']['status'] === 'analise');
$ab2 = api(3, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Só ação imediata', 'descricao'=>'x', 'ignorar_parecido'=>1));
confere('salvar sem causa não muda a fase', api(3, 'oc_analise', array('id'=>$ab2['id'], 'acao_imediata'=>'y'))['status'] === 'aberta');
api(2, 'oc_status', array('id'=>$ab['id'], 'para'=>'cancelada', 'obs'=>'teste'));
api(2, 'oc_status', array('id'=>$ab2['id'], 'para'=>'cancelada', 'obs'=>'teste'));
api(3, 'oc_status', array('id'=>$idNc, 'para'=>'analise'));
confere('plano exige causa raiz', strpos((string)erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'acao')), 'causa raiz') !== false);
api(3, 'oc_analise', array('id'=>$idNc, 'causa_metodo'=>'5porques',
  'causa_dados'=>array('porques'=>array('Faltou extintor', 'Checklist não cobre', 'POP desatualizado'), '<script>'=>'x'),
  'causa_raiz'=>'Checklist de saída não inclui extintor.', 'acao_imediata'=>'Veículo recolhido.'));
$d = api(3, 'oc_detalhe', array('id'=>$idNc));
confere('5 porquês gravado', count($d['ocorrencia']['causa_dados']['porques']) === 3);
confere('chave estranha descartada', !isset($d['ocorrencia']['causa_dados']['<script>']));
api(3, 'oc_analise', array('id'=>$idNc, 'resposta'=>'x'));
confere('gravação parcial não apaga causa', api(3, 'oc_detalhe', array('id'=>$idNc))['ocorrencia']['causa_raiz'] !== null);

api(3, 'oc_status', array('id'=>$idNc, 'para'=>'acao'));
confere('verificação exige ação', erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao')) !== null);
confere('ação com prazo no passado barrada', erro(3, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'descricao'=>'x',
  'responsavel_id'=>3, 'prazo'=>date('Y-m-d', strtotime('-1 day')))) !== null);
confere('ação exige responsável', erro(3, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'descricao'=>'x',
  'prazo'=>date('Y-m-d'))) !== null);
$a1 = api(3, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'tipo'=>'corretiva', 'descricao'=>'Incluir extintor no checklist',
  'responsavel_id'=>4, 'prazo'=>date('Y-m-d', strtotime('+10 days'))))['id'];
$a2 = api(3, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'tipo'=>'preventiva', 'descricao'=>'Treinar fiscais',
  'responsavel_id'=>3, 'prazo'=>date('Y-m-d')))['id'];
confere('leitor não cria ação', erro(4, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'descricao'=>'x', 'responsavel_id'=>4, 'prazo'=>date('Y-m-d'))) !== null);
confere('com ação pendente não verifica', strpos((string)erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao')), 'pendente') !== false);
confere('conclusão exige evidência', erro(4, 'acao_concluir', array('id'=>$a1)) !== null);
confere('responsável leitor conclui a própria', erro(4, 'acao_concluir', array('id'=>$a1, 'evidencia'=>'Checklist rev. 3')) === null);
confere('leitor não conclui a de outro', erro(4, 'acao_concluir', array('id'=>$a2, 'evidencia'=>'x')) !== null);
confere('leitor não cancela', erro(4, 'acao_concluir', array('id'=>$a2, 'evidencia'=>'x', 'cancelar'=>1)) !== null);
confere('ninguém responde a ação do colega', strpos((string)erro(2, 'acao_concluir', array('id'=>$a2, 'evidencia'=>'x')), 'responsável') !== false);
confere('nem o gestor responde a ação do colega', erro(2, 'acao_concluir', array('id'=>$a2, 'evidencia'=>'x')) !== null);
confere('membro não anexa evidência na ação do colega', erro(3, 'anexo_enviar', array('ref_tipo'=>'acao', 'ref_id'=>$a1), arquivo('x.pdf')) !== null);
confere('o próprio responsável não cancela a ação', strpos((string)erro(3, 'acao_concluir', array('id'=>$a2, 'evidencia'=>'x', 'cancelar'=>1)), 'gestor') !== false);
confere('membro que não cadastrou não edita a ação', erro(5, 'acao_salvar', array('id'=>$a2, 'descricao'=>'y', 'responsavel_id'=>5, 'prazo'=>date('Y-m-d'))) !== null);
confere('responsável anexa evidência', erro(4, 'anexo_enviar', array('ref_tipo'=>'acao', 'ref_id'=>$a1), arquivo('checklist.pdf')) === null);
confere('extensão perigosa barrada', strpos((string)erro(3, 'anexo_enviar', array('ref_tipo'=>'ocorrencia', 'ref_id'=>$idNc), arquivo('x.php', '<?php')), 'não aceito') !== false);
$p = api(3, 'painel');
confere('painel: minha ação aparece', in_array($a2, array_map('intval', array_column($p['minhas']['acoes'], 'id')), true));
api(3, 'acao_concluir', array('id'=>$a2, 'evidencia'=>'Lista de presença'));
confere('ação concluída não é editada', erro(3, 'acao_salvar', array('id'=>$a2, 'descricao'=>'y', 'responsavel_id'=>3, 'prazo'=>date('Y-m-d'))) !== null);
$db->q("UPDATE sgi_acoes SET evidencia='' WHERE id=?", array($a2));
confere('ação concluída sem evidência barra a verificação', strpos((string)erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao', 'eficacia_prazo'=>date('Y-m-d'))), 'sem evidência') !== false);
$db->q("UPDATE sgi_acoes SET evidencia='Lista de presença' WHERE id=?", array($a2));
confere('verificação exige data', strpos((string)erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao')), 'data da verificação') !== false);
confere('data da verificação no passado barrada', erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao', 'eficacia_prazo'=>date('Y-m-d', strtotime('-1 day')))) !== null);
$dv = date('Y-m-d', strtotime('+30 days'));
api(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao', 'eficacia_prazo'=>$dv));
confere('data da verificação gravada', api(3, 'oc_detalhe', array('id'=>$idNc))['ocorrencia']['eficacia_prazo'] === $dv);
$pg = api(3, 'painel')['minhas'];
$vv = array_values(array_filter($pg['verificar'], function($o) use ($idNc){ return (int)$o['id'] === $idNc; }));
confere('quem abriu a RNC fica com a verificação, com a data dela como prazo', $vv && $vv[0]['prazo'] === $dv
  && (int)api(3, 'oc_detalhe', array('id'=>$idNc))['ocorrencia']['eficacia_resp_id'] === 3);
confere('gestor que não abriu não recebe a pendência de verificar', !in_array($idNc, array_map('intval', array_column(api(2, 'painel')['minhas']['verificar'], 'id')), true));
confere('na verificação o responsável não fica com pendência atrasada', !in_array($idNc, array_map('intval', array_column(api(3, 'painel')['minhas']['ocorrencias'], 'id')), true));
$dv2 = date('Y-m-d', strtotime('+45 days'));
confere('quem não abriu nem verifica não adia a verificação', erro(4, 'oc_eficacia_data', array('id'=>$idNc, 'eficacia_prazo'=>$dv2, 'motivo'=>'x')) !== null);
confere('adiar exige motivo', strpos((string)erro(2, 'oc_eficacia_data', array('id'=>$idNc, 'eficacia_prazo'=>$dv2)), 'motivo') !== false);
api(2, 'oc_eficacia_data', array('id'=>$idNc, 'eficacia_prazo'=>$dv2, 'motivo'=>'Linha parada em janeiro'));
confere('data da verificação remarcada', api(3, 'oc_detalhe', array('id'=>$idNc))['ocorrencia']['eficacia_prazo'] === $dv2);
confere('adiamento fica no histórico com o motivo', (bool)$db->valor("SELECT 1 FROM sgi_historico WHERE ref_tipo='ocorrencia' AND ref_id=? AND texto LIKE '%adiada%Linha parada%'", array($idNc)));
confere('plano fecha na verificação', erro(3, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'descricao'=>'x', 'responsavel_id'=>3, 'prazo'=>date('Y-m-d'))) !== null);
confere('quem não abriu nem foi escolhido não encerra', erro(4, 'oc_status', array('id'=>$idNc, 'para'=>'encerrada', 'eficacia'=>'eficaz', 'obs'=>'ok')) !== null);
confere('gestor que não abriu a RNC não avalia a eficácia', erro(2, 'oc_status', array('id'=>$idNc, 'para'=>'encerrada', 'eficacia'=>'eficaz', 'obs'=>'ok')) !== null);
confere('encerrar exige evidência de eficácia', erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'encerrada', 'eficacia'=>'eficaz')) !== null);
$s = api(3, 'oc_status', array('id'=>$idNc, 'para'=>'encerrada', 'eficacia'=>'ineficaz', 'obs'=>'Voltou a acontecer no 1250'));
confere('ineficaz volta para análise', $s['status'] === 'analise');
$d = api(3, 'oc_detalhe', array('id'=>$idNc));
confere('ineficaz abre a 2ª tentativa e guarda a anterior', $d['ocorrencia']['ciclo'] === 2 && count($d['ocorrencia']['ciclos_ant']) === 1
  && $d['ocorrencia']['ciclos_ant'][0]['eficacia_obs'] === 'Voltou a acontecer no 1250' && $d['ocorrencia']['ciclos_ant'][0]['causa_raiz']
  && $d['ocorrencia']['ciclos_ant'][0]['verificado_por_nome']);
confere('nova tentativa: causa raiz precisa ser revista', !$d['ocorrencia']['causa_raiz'] && $d['ocorrencia']['eficacia'] === null
  && strpos((string)erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'acao')), 'causa raiz') !== false);
api(3, 'oc_analise', array('id'=>$idNc, 'causa_metodo'=>'ishikawa', 'causa_dados'=>array('cat'=>'material', 'material'=>'Suporte sem lacre', 'metodo'=>'Sem inspeção'), 'causa_raiz'=>'Suporte sem lacre'));
confere('Ishikawa grava as causas e a categoria da causa raiz', ($c6 = api(3, 'oc_detalhe', array('id'=>$idNc))['ocorrencia']) && $c6['causa_metodo'] === 'ishikawa' && $c6['causa_dados']['cat'] === 'material' && $c6['causa_dados']['material'] === 'Suporte sem lacre');
api(3, 'oc_status', array('id'=>$idNc, 'para'=>'acao'));
confere('plano antigo não vale para a nova verificação', strpos((string)erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao', 'eficacia_prazo'=>date('Y-m-d'))), 'novo plano') !== false);
$a3 = api(3, 'acao_salvar', array('ocorrencia_id'=>$idNc, 'descricao'=>'Lacre no suporte', 'responsavel_id'=>3, 'prazo'=>date('Y-m-d')))['id'];
api(3, 'acao_concluir', array('id'=>$a3, 'evidencia'=>'Fotos'));
confere('ação nova entra na 2ª tentativa', (int)$db->valor("SELECT ciclo FROM sgi_acoes WHERE id=?", array($a3)) === 2);
confere('ineficaz limpa a data da verificação', api(3, 'oc_detalhe', array('id'=>$idNc))['ocorrencia']['eficacia_prazo'] === null);
api(3, 'oc_status', array('id'=>$idNc, 'para'=>'verificacao', 'eficacia_prazo'=>date('Y-m-d')));
$s = api(3, 'oc_status', array('id'=>$idNc, 'para'=>'encerrada', 'eficacia'=>'eficaz', 'obs'=>'30 dias sem reincidência'));
$d = api(2, 'oc_detalhe', array('id'=>$idNc));
confere('encerrada com eficácia', $s['status'] === 'encerrada' && $d['ocorrencia']['eficacia'] === 'eficaz' && $d['ocorrencia']['encerrada_em']);
confere('editar encerrada barrado', erro(3, 'oc_salvar', array('id'=>$idNc) + $nc) !== null);
confere('reabrir exige gestor', erro(3, 'oc_status', array('id'=>$idNc, 'para'=>'analise', 'obs'=>'x')) !== null);
confere('reabrir exige motivo', erro(2, 'oc_status', array('id'=>$idNc, 'para'=>'analise')) !== null);
confere('histórico registrado', count($d['historico']) >= 10);
confere('anexo da ação no detalhe', count($d['acoes'][0]['anexos']) === 1);

echo "Reclamação\n";
$rec = api(5, 'oc_salvar', array('tipo'=>'reclamacao', 'empresa_id'=>$B, 'titulo'=>'Motorista não parou no ponto',
  'descricao'=>'Passageira esperou no ponto e o ônibus passou direto.', 'canal'=>'156 / Prefeitura',
  'linha'=>'203', 'veiculo'=>'BC-201', 'reclamante'=>'Maria', 'protocolo_externo'=>'156-99'));
confere('numeração REC', $rec['numero'] === 'REC-'.date('Y').'-0001');
$o = api(5, 'oc_detalhe', array('id'=>$rec['id']))['ocorrencia'];
confere('origem padrão da reclamação', $o['origem'] === 'Reclamação de cliente' && $o['linha'] === '203');
confere('encerrar sem resposta barrado', strpos((string)erro(5, 'oc_status', array('id'=>$rec['id'], 'para'=>'encerrada')), 'resposta') !== false);
$g = api(5, 'oc_gerar_nc', array('id'=>$rec['id']));
confere('reclamação gera RNC', strpos($g['numero'], 'RNC-') === 0);
confere('não gera duas vezes', erro(5, 'oc_gerar_nc', array('id'=>$rec['id'])) !== null);
confere('RNC gerada aponta a origem', count(api(5, 'oc_detalhe', array('id'=>$g['id']))['ligadas']) === 1);
api(5, 'oc_analise', array('id'=>$rec['id'], 'resposta'=>'Pedimos desculpas; motorista reorientado.'));
confere('reclamação encerra com resposta', api(5, 'oc_status', array('id'=>$rec['id'], 'para'=>'encerrada'))['status'] === 'encerrada');
confere('busca por linha', count(api(2, 'oc_lista', array('texto'=>'203', 'status'=>'todas'))['itens']) === 1);
confere('filtro tipo', count(api(2, 'oc_lista', array('tipo'=>'reclamacao', 'status'=>'todas'))['itens']) === 1);
confere('cancelar exige gestor', erro(5, 'oc_status', array('id'=>$g['id'], 'para'=>'cancelada', 'obs'=>'dup')) !== null);
confere('gestor cancela com motivo', api(2, 'oc_status', array('id'=>$g['id'], 'para'=>'cancelada', 'obs'=>'Duplicada'))['status'] === 'cancelada');

echo "Documentos\n";
$doc = array('codigo'=>'pop-man-001', 'titulo'=>'Inspeção de saída', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A,
  'normas'=>array('9001', '45001', 'xx'), 'exige_ciencia'=>1, 'revisao_meses'=>12);
$idDoc = api(3, 'doc_salvar', $doc)['id'];
$dd = api(3, 'doc_detalhe', array('id'=>$idDoc))['documento'];
confere('código em maiúsculas e normas filtradas', $dd['codigo'] === 'POP-MAN-001' && $dd['normas'] === '9001,45001');
confere('código duplicado barrado', erro(3, 'doc_salvar', $doc) !== null);
confere('código com espaço barrado', erro(3, 'doc_salvar', array('codigo'=>'POP 1') + $doc) !== null);
confere('membro não cria corporativo', erro(3, 'doc_salvar', array('codigo'=>'MAN-001', 'empresa_id'=>'') + $doc) !== null);
confere('leitor não cria documento', erro(4, 'doc_salvar', array('codigo'=>'X-1') + $doc) !== null);
confere('leitor não vê rascunho', erro(4, 'doc_detalhe', array('id'=>$idDoc)) !== null);
confere('versão exige descrição da mudança', erro(3, 'doc_versao_enviar', array('documento_id'=>$idDoc), arquivo('pop.pdf')) !== null);
api(3, 'doc_versao_enviar', array('documento_id'=>$idDoc, 'alteracao'=>'Emissão inicial'), arquivo('pop.pdf'));
confere('só uma versão pendente', erro(3, 'doc_versao_enviar', array('documento_id'=>$idDoc, 'alteracao'=>'x'), arquivo('pop.pdf')) !== null);
$v1 = api(2, 'doc_detalhe', array('id'=>$idDoc))['versoes'][0];
confere('membro não aprova', erro(3, 'doc_versao_decidir', array('id'=>$v1['id'], 'aprovar'=>1)) !== null);
confere('painel do gestor mostra aprovação', count(api(2, 'painel')['minhas']['aprovar']) === 1);
api(2, 'doc_versao_decidir', array('id'=>$v1['id'], 'aprovar'=>1));
$dd = api(4, 'doc_detalhe', array('id'=>$idDoc));
confere('vigente para o leitor', $dd['documento']['status'] === 'vigente' && (int)$dd['documento']['versao_vigente'] === 1);
confere('revisão agendada', $dd['documento']['revisar_em'] === date('Y-m-d', strtotime('+12 months')));
confere('leitor tem ciência pendente', count(api(4, 'painel')['minhas']['ciencia']) === 1);
api(4, 'doc_ciencia', array('id'=>$idDoc));
api(4, 'doc_ciencia', array('id'=>$idDoc));
confere('ciência sem duplicar', (int)$db->valor("SELECT COUNT(*) FROM sgi_doc_ciencias") === 1);
confere('ciência sai do painel', count(api(4, 'painel')['minhas']['ciencia']) === 0);
api(3, 'doc_versao_enviar', array('documento_id'=>$idDoc, 'alteracao'=>'Inclui extintor'), arquivo('pop2.pdf'));
$v2 = api(2, 'doc_detalhe', array('id'=>$idDoc))['versoes'][0];
confere('reprovar exige motivo', erro(2, 'doc_versao_decidir', array('id'=>$v2['id'])) !== null);
api(2, 'doc_versao_decidir', array('id'=>$v2['id'], 'aprovar'=>0, 'parecer'=>'Falta o item 4'));
api(3, 'doc_versao_enviar', array('documento_id'=>$idDoc, 'alteracao'=>'Inclui extintor e item 4'), arquivo('pop3.pdf'));
$v3 = api(2, 'doc_detalhe', array('id'=>$idDoc))['versoes'][0];
api(2, 'doc_versao_decidir', array('id'=>$v3['id'], 'aprovar'=>1));
$vs = api(2, 'doc_detalhe', array('id'=>$idDoc))['versoes'];
confere('v3 vigente, v1 substituída, v2 reprovada', $vs[0]['status'] === 'aprovada' && (int)$vs[0]['versao'] === 3
  && $vs[1]['status'] === 'reprovada' && $vs[2]['status'] === 'substituida');
confere('nova versão pede nova ciência', count(api(4, 'painel')['minhas']['ciencia']) === 1);
confere('leitor só vê a versão vigente', count(api(4, 'doc_detalhe', array('id'=>$idDoc))['versoes']) === 1);
confere('leitor não baixa versão antiga', strpos((string)(function() use ($db, $v1){ try { sgi_arquivo_permitido($db, 4, 'versao', $v1['id']); } catch(SgiErro $e){ return $e->getMessage(); } })(), 'revisões anteriores') !== false);
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
confere('leitor abre a vigente na tela', sgi_arquivo_permitido($db, 4, 'versao', $v3['id'])['nome_original'] === 'pop3.pdf');
unset($_SERVER['HTTP_SEC_FETCH_DEST']);
confere('leitor: pedido sem dizer de onde vem (script) é barrado', (function() use ($db, $v3){ try { sgi_arquivo_permitido($db, 4, 'versao', $v3['id']); return false; } catch(SgiErro $e){ return true; } })());
confere('membro B não baixa doc da A', (function() use ($db, $v3){ try { sgi_arquivo_permitido($db, 5, 'versao', $v3['id']); return false; } catch(SgiErro $e){ return true; } })());
confere('arquivo gravado fora da web e .htaccess criado', is_file(SGI_PASTA.'/.htaccess'));
confere('membro B não vê doc da A na lista', count(api(5, 'doc_lista')['itens']) === 0);
$corp = api(2, 'doc_salvar', array('codigo'=>'MAN-SGI-001', 'titulo'=>'Manual do SGI', 'tipo'=>'Manual', 'empresa_id'=>'') + $doc)['id'];
api(2, 'doc_versao_enviar', array('documento_id'=>$corp, 'alteracao'=>'Emissão'), arquivo('manual.pdf'));
api(2, 'doc_versao_decidir', array('id'=>api(2, 'doc_detalhe', array('id'=>$corp))['versoes'][0]['id'], 'aprovar'=>1));
confere('corporativo aparece para todas', count(api(5, 'doc_lista')['itens']) === 1);
confere('obsoletar exige motivo', erro(2, 'doc_obsoletar', array('id'=>$corp)) !== null);
api(2, 'doc_obsoletar', array('id'=>$corp, 'motivo'=>'Substituído'));
confere('obsoleto some da lista ativa', count(api(5, 'doc_lista')['itens']) === 0);
echo "QR Code da cópia impressa\n";
$qrDe = function($vid) use ($db){ return substr(strrchr(sgi_doc_qr_link($db, $vid), '='), 1); };
$sit = function($vid) use ($db, $qrDe){ return sgi_doc_qr_situacao($db, $qrDe($vid)); };
confere('QR: a tela recebe o link de cada revisão', strpos((string)$vs[0]['qr'], 'sgi.php?qr='.$v3['id'].'-') !== false);
$q3 = $sit($v3['id']);
confere('QR: revisão vigente vale', $q3['situacao'] === 'ok' && $q3['impressa'] === 3 && $q3['vigente'] === 3);
$q1 = $sit($v1['id']);
confere('QR: revisão antiga avisa qual vale', $q1['situacao'] === 'erro' && $q1['titulo'] === 'Cópia desatualizada' && strpos($q1['texto'], 'é a 3.') !== false);
confere('QR: revisão reprovada não vale', $sit($v2['id'])['situacao'] === 'erro');
confere('QR: documento obsoleto não vale', $sit($db->valor("SELECT id FROM sgi_doc_versoes WHERE documento_id=?", array($corp)))['titulo'] === 'Documento obsoleto');
$db->q("UPDATE sgi_doc_versoes SET status='pendente' WHERE id=?", array($v3['id']));
confere('QR: revisão em aprovação ainda não vale', $sit($v3['id'])['situacao'] === 'alerta');
$db->q("UPDATE sgi_doc_versoes SET status='aprovada' WHERE id=?", array($v3['id']));
$db->q("UPDATE sgi_documentos SET validade='2020-01-01' WHERE id=?", array($idDoc));
confere('QR: validade vencida alerta', $sit($v3['id'])['situacao'] === 'alerta');
$db->q("UPDATE sgi_documentos SET validade=NULL, restrito=1 WHERE id=?", array($idDoc));
confere('QR: documento restrito não mostra o título', $sit($v3['id'])['nome'] === null && $sit($v3['id'])['codigo'] === 'POP-MAN-001');
$db->q("UPDATE sgi_documentos SET restrito=0 WHERE id=?", array($idDoc));
confere('QR: trocar o número ou a assinatura não abre', sgi_doc_qr_situacao($db, $v1['id'].substr($qrDe($v3['id']), strpos($qrDe($v3['id']), '-')))['codigo'] === null
  && sgi_doc_qr_situacao($db, $v3['id'].'-'.str_repeat('0', 16))['codigo'] === null && sgi_doc_qr_situacao($db, array('x'))['codigo'] === null && sgi_doc_qr_situacao($db, '')['codigo'] === null);
confere('QR: página escapa o que vem do banco', strpos(sgi_doc_qr_pagina(array('nome'=>'<script>x') + $q3), '<script>') === false);
$db->q("UPDATE sgi_documentos SET revisar_em=? WHERE id=?", array(date('Y-m-d', strtotime('-1 day')), $idDoc));
confere('painel conta revisão vencida', api(2, 'painel')['docs']['revisao_vencida'] === 1);

echo "Indicadores\n";
$inds = api(3, 'ind_lista')['indicadores'];
$pont = (int)$inds[0]['id']; $recl = (int)$inds[2]['id'];
$mesAnt = date('Y-m', strtotime('first day of last month'));
confere('mês futuro barrado', erro(3, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>date('Y-m', strtotime('first day of +1 month')), 'valores'=>array($pont=>90))) !== null);
confere('leitor não lança', erro(4, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$mesAnt, 'valores'=>array($pont=>90))) !== null);
confere('membro não lança em outra empresa', erro(3, 'ind_lancar', array('empresa_id'=>$B, 'competencia'=>$mesAnt, 'valores'=>array($pont=>90))) !== null);
confere('valor não numérico barrado', erro(3, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$mesAnt, 'valores'=>array($pont=>'abc'))) !== null);
api(3, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$mesAnt, 'valores'=>array($pont=>'93,5', $recl=>'3')));
api(3, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$mesAnt, 'valores'=>array($pont=>'92')));
$vals = api(2, 'ind_lista', array('ano'=>substr($mesAnt, 0, 4)))['valores'];
confere('relançar sobrescreve', count($vals) === 2 && in_array(92.0, array_map('floatval', array_column($vals, 'valor')), true));
$pi = api(2, 'painel')['indicadores'];
confere('painel: 1 fora (pontualidade), 1 dentro (reclamação menor é melhor)', $pi['fora'] === 1 && $pi['dentro'] === 1);
api(3, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$mesAnt, 'valores'=>array($recl=>'')));
confere('valor vazio apaga', count(api(2, 'ind_lista', array('ano'=>substr($mesAnt, 0, 4)))['valores']) === 1);
confere('membro não edita meta', erro(3, 'ind_salvar', array('id'=>$pont, 'nome'=>'x')) !== null);
api(2, 'ind_salvar', array('id'=>$pont, 'nome'=>'Pontualidade', 'meta'=>'90', 'sentido'=>'maior', 'casas'=>1));
confere('meta nova vale no painel', api(2, 'painel')['indicadores']['fora'] === 0);
$novo = api(2, 'ind_salvar', array('nome'=>'Satisfação', 'unidade'=>'%', 'meta'=>'80'))['id'];
confere('indicador novo', $novo > 8);
api(2, 'ind_salvar', array('id'=>$novo, 'nome'=>'Satisfação', 'ativo'=>0));
confere('inativo some da lista', !in_array($novo, array_map('intval', array_column(api(2, 'ind_lista')['indicadores'], 'id')), true));

echo "Painel e alertas\n";
$db->q("UPDATE sgi_acoes SET status='pendente', prazo=? WHERE id=?", array(date('Y-m-d', strtotime('-3 days')), $a1));
$p = api(2, 'painel');
confere('ação vencida contada', $p['acoes_vencidas'] === 1);
confere('tabela por empresa para o gestor', count($p['por_empresa']) === 2);
confere('membro não tem tabela por empresa', count(api(3, 'painel')['por_empresa']) === 0);
confere('painel filtrado por empresa', api(2, 'painel', array('empresa'=>$B))['acoes_vencidas'] === 0);
confere('membro não filtra empresa alheia', erro(3, 'painel', array('empresa'=>$B)) !== null);
$al = sgi_alertas($db);
confere('alerta para a responsável com telefone', count($al['pessoas']) === 1 && $al['pessoas'][0]['nome'] === 'Carla Leitora A'
  && count($al['pessoas'][0]['vencidas']) === 1);
confere('ação desconhecida', erro(2, 'xpto') !== null);

echo "Importação\n";
confere('conversão de número BR', imp_num('1.234,56') === 1234.56 && imp_num('98,5%') === 98.5 && imp_num('2.41') === 2.41 && imp_num('') === null && imp_num('abc') === false);
confere('conversão de data', imp_data('31/12/2026') === '2026-12-31' && imp_data('2026-03-05') === '2026-03-05' && imp_data(46000) === '2025-12-09' && imp_data('31/02/2026') === false);
confere('conversão de mês', imp_competencia('03/2026') === '2026-03' && imp_competencia('mar/2026') === '2026-03'
  && imp_competencia('Março de 2026') === '2026-03' && imp_competencia('01/03/2026') === '2026-03' && imp_competencia('2026-03') === '2026-03');
confere('membro não importa', erro(3, 'importar', array('tipo'=>'indicadores', 'empresa_id'=>$A, 'linhas'=>array(array('nome'=>'X')))) !== null);
$r = api(2, 'importar', array('tipo'=>'indicadores', 'empresa_id'=>$A, 'simular'=>1, 'linhas'=>array(
  array('nome'=>'Km por litro', 'unidade'=>'km/L', 'meta'=>'2,5', 'sentido'=>'Quanto maior melhor', 'casas'=>'2'),
  array('nome'=>'Acidentes com afastamento', 'meta'=>'0', 'sentido'=>'Quanto menor melhor'))));
confere('simulação conta e não grava', $r['criados'] === 2 && !$db->valor("SELECT id FROM sgi_indicadores WHERE nome='Km por litro'"));
api(2, 'importar', array('tipo'=>'indicadores', 'empresa_id'=>$A, 'linhas'=>array(
  array('nome'=>'Km por litro', 'unidade'=>'km/L', 'meta'=>'2,5', 'sentido'=>'Quanto maior melhor', 'casas'=>'2'),
  array('nome'=>'Acidentes com afastamento', 'meta'=>'0', 'sentido'=>'Quanto menor melhor'))));
$km = $db->linha("SELECT * FROM sgi_indicadores WHERE nome='Km por litro'");
confere('indicador importado', $km && (float)$km['meta'] === 2.5 && $km['sentido'] === 'maior' && (int)$km['casas'] === 2);
confere('sentido menor reconhecido', $db->valor("SELECT sentido FROM sgi_indicadores WHERE nome='Acidentes com afastamento'") === 'menor');
$r = api(2, 'importar', array('tipo'=>'indicadores', 'empresa_id'=>$A, 'linhas'=>array(array('nome'=>'KM POR LITRO', 'meta'=>'2,6'))));
api(2, 'importar', array('tipo'=>'indicadores', 'empresa_id'=>$A, 'linhas'=>array(array('nome'=>'Índice SAU', 'meta'=>'0.00007', 'sentido'=>'menor', 'casas'=>'5'))));
api(2, 'importar', array('tipo'=>'valores', 'empresa_id'=>$A, 'linhas'=>array(array('indicador'=>'Índice SAU', 'competencia'=>'2026-01', 'valor'=>'0.00002'))));
confere('seis casas decimais', abs((float)$db->valor("SELECT v.valor FROM sgi_ind_valores v JOIN sgi_indicadores i ON i.id=v.indicador_id WHERE i.nome='Índice SAU'") - 0.00002) < 1e-9
  && (int)$db->valor("SELECT casas FROM sgi_indicadores WHERE nome='Índice SAU'") === 5);
confere('reimportar atualiza pelo nome', $r['atualizados'] === 1 && (float)$db->valor("SELECT meta FROM sgi_indicadores WHERE id=?", array($km['id'])) === 2.6);
$r = api(2, 'importar', array('tipo'=>'valores', 'empresa_id'=>$A, 'linhas'=>array(
  array('indicador'=>'Km por litro', 'competencia'=>'jan/2026', 'valor'=>'2,48'),
  array('indicador'=>'Km por litro', 'competencia'=>'02/2026', 'valor'=>'2,61'),
  array('indicador'=>'Km por litro', 'competencia'=>'03/2026', 'valor'=>''),
  array('indicador'=>'Inexistente', 'competencia'=>'03/2026', 'valor'=>'1'))));
confere('valores importados', $r['criados'] === 2 && $r['ignorados'] === 1 && count($r['erros']) === 1 && $r['erros'][0]['linha'] === 4);
$r = api(2, 'importar', array('tipo'=>'valores', 'empresa_id'=>$A, 'linhas'=>array(array('indicador'=>'Km por litro', 'competencia'=>'2026-01', 'valor'=>'2,50'))));
confere('valor reimportado atualiza', $r['atualizados'] === 1);
confere('valores exigem empresa', erro(2, 'importar', array('tipo'=>'valores', 'linhas'=>array(array('indicador'=>'Km por litro')))) !== null);
$r = api(2, 'importar', array('tipo'=>'documentos', 'linhas'=>array(
  array('codigo'=>'PO-MAN-001', 'titulo'=>'Manutenção preventiva', 'revisao'=>'3', 'revisar_em'=>'10/06/2027', 'status'=>'Publicado'),
  array('codigo'=>'NBR-15570', 'titulo'=>'Ônibus urbano', 'externo'=>1, 'status'=>'Inativo'),
  array('codigo'=>'', 'titulo'=>'Sem código'))));
confere('documentos importados', $r['criados'] === 2 && count($r['erros']) === 1);
$d = $db->linha("SELECT * FROM sgi_documentos WHERE codigo='PO-MAN-001'");
confere('documento com revisão e validade', (int)$d['versao_vigente'] === 3 && $d['revisar_em'] === '2027-06-10' && $d['status'] === 'vigente');
confere('externo inativo vira obsoleto', $db->valor("SELECT status FROM sgi_documentos WHERE codigo='NBR-15570'") === 'obsoleto'
  && $db->valor("SELECT tipo FROM sgi_documentos WHERE codigo='NBR-15570'") === 'Documento externo');
confere('documento importado abre', api(2, 'doc_detalhe', array('id'=>$d['id']))['documento']['codigo'] === 'PO-MAN-001');
$r = api(2, 'importar', array('tipo'=>'ocorrencias', 'empresa_id'=>$A, 'linhas'=>array(
  array('numero'=>'NC 0457', 'titulo'=>'Ônibus saiu sem extintor', 'status'=>'Concluída', 'data_fato'=>'12/03/2025', 'responsavel'=>'Fulano'),
  array('numero'=>'', 'titulo'=>'Falta de limpeza', 'status'=>'Em análise de causa', 'tipo'=>'Não conformidade'),
  array('numero'=>'REC 12', 'titulo'=>'Motorista não parou', 'tipo'=>'Reclamação de cliente'))));
confere('ocorrências importadas', $r['criados'] === 3);
$o = $db->linha("SELECT * FROM sgi_ocorrencias WHERE numero='NC 0457'");
confere('mantém número e situação', $o && $o['status'] === 'encerrada' && (int)$o['seq'] === 0 && (int)$o['ano'] === 2025 && strpos($o['descricao'], 'Fulano') !== false);
confere('sem número ganha numeração do SGI', $db->valor("SELECT status FROM sgi_ocorrencias WHERE titulo='Falta de limpeza'") === 'analise'
  && strpos($db->valor("SELECT numero FROM sgi_ocorrencias WHERE titulo='Falta de limpeza'"), 'RNC-') === 0);
confere('reclamação reconhecida', $db->valor("SELECT tipo FROM sgi_ocorrencias WHERE numero='REC 12'") === 'reclamacao');
$r = api(2, 'importar', array('tipo'=>'ocorrencias', 'empresa_id'=>$A, 'linhas'=>array(array('numero'=>'NC 0457', 'titulo'=>'Ônibus saiu sem extintor'))));
confere('ocorrência repetida é ignorada', $r['ignorados'] === 1 && $r['criados'] === 0);
$n = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Depois da importação', 'descricao'=>'Teste', 'gravidade'=>'media'));
confere('numeração segue depois da importação', strpos($n['numero'], 'RNC-'.date('Y').'-') === 0);

echo "Pacote do Qualyteam\n";
$r = api(2, 'importar', array('tipo'=>'documentos', 'linhas'=>array(
  array('codigo'=>'DI0001', 'titulo'=>'Manual da Qualidade', 'revisao'=>'21', 'status'=>'Publicado (Vencido)', 'tipo'=>'Manual',
        'elaborador'=>'Ana Gestora', 'aprovador'=>'Bruno Membro A', 'consensadores'=>'Ana Gestora,Fulano de Fora, carla leitora a'),
  array('codigo'=>'LGPD0001', 'titulo'=>'Política De Descarte', 'revisao'=>'0', 'status'=>'Publicado'),
  array('codigo'=>'EXT-0140', 'titulo'=>'Previsão fretamento', 'externo'=>1, 'tipo'=>'Documento externo', 'origem'=>'QUALYTEAM/DOC'))));
$d1 = $db->linha("SELECT * FROM sgi_documentos WHERE codigo='DI0001'");
confere('pacote: pessoas do fluxo casam pelo nome', $r['criados'] === 3 && (int)$d1['elaborador_id'] === 2 && (int)$d1['aprovador_id'] === 3
  && sgi_doc_ids($d1['consensadores']) === array(2, 4));
confere('pacote: quem não tem login fica no histórico', strpos((string)$db->valor("SELECT texto FROM sgi_historico WHERE ref_tipo='documento' AND ref_id=?", array($d1['id'])), 'Fulano de Fora') !== false);
confere('pacote: arquivo só para gestor', erro(3, 'importar_arquivo', array('codigo'=>'DI0001', 'revisao'=>'21', 'vigente'=>1), arquivo('m.doc')) !== null);
confere('pacote: documento precisa existir', strpos((string)erro(2, 'importar_arquivo', array('codigo'=>'XX9', 'revisao'=>'1'), arquivo('m.pdf')), 'não está no SGI') !== false);
$r = api(2, 'importar_arquivo', array('codigo'=>'DI0001', 'revisao'=>'21', 'vigente'=>1, 'data'=>'28/07/2023'), arquivo('DI0001R21 Manual.doc', "\xD0\xCF\x11\xE0 doc"));
$v1 = $db->linha("SELECT * FROM sgi_doc_versoes WHERE documento_id=? AND versao=21", array($d1['id']));
confere('pacote: arquivo entra aprovado e vigente', $r['res'] === 'criado' && $v1 && $v1['status'] === 'aprovada' && substr($v1['enviado_em'], 0, 10) === '2023-07-28'
  && $db->valor("SELECT status FROM sgi_documentos WHERE id=?", array($d1['id'])) === 'vigente');
confere('pacote: mesma revisão não entra duas vezes', api(2, 'importar_arquivo', array('codigo'=>'DI0001', 'revisao'=>'21', 'vigente'=>1), arquivo('outro.doc'))['res'] === 'ignorado'
  && (int)$db->valor("SELECT COUNT(*) FROM sgi_doc_versoes WHERE documento_id=?", array($d1['id'])) === 1);
api(2, 'importar_arquivo', array('codigo'=>'LGPD0001', 'revisao'=>'0', 'vigente'=>1), arquivo('descarte.pdf'));
$d2 = api(2, 'doc_detalhe', array('id'=>$db->valor("SELECT id FROM sgi_documentos WHERE codigo='LGPD0001'")));
confere('pacote: revisão 0 vale', (int)$d2['documento']['versao_vigente'] === 0 && $d2['documento']['status'] === 'vigente' && count($d2['versoes']) === 1
  && (int)$d2['documento']['proxima_revisao'] === 1);
api(2, 'importar_arquivo', array('codigo'=>'EXT-0140', 'revisao'=>'1', 'alteracao'=>'Previsão 06/01/2026'), arquivo('prev1.pdf'));
api(2, 'importar_arquivo', array('codigo'=>'EXT-0140', 'revisao'=>'2', 'vigente'=>1), arquivo('prev2.vsd', 'visio'));
$ve = $db->q("SELECT versao, status FROM sgi_doc_versoes WHERE documento_id=(SELECT id FROM sgi_documentos WHERE codigo='EXT-0140') ORDER BY versao");
confere('pacote: revisão importada fica marcada como do Qualyteam', $db->valor("SELECT origem FROM sgi_doc_versoes WHERE documento_id=? AND versao=21", array($d1['id'])) === 'qualyteam'
  && api(2, 'doc_detalhe', array('id'=>$d1['id']))['versoes'][0]['origem'] === 'qualyteam');
confere('pacote: arquivos antigos do externo ficam como histórico', count($ve) === 2 && $ve[0]['status'] === 'substituida' && $ve[1]['status'] === 'aprovada');
confere('pacote: tipo estranho continua barrado fora da importação', strpos((string)erro(2, 'anexo_enviar', array('ref_tipo'=>'ocorrencia', 'ref_id'=>$o['id']), arquivo('x.vsd')), 'não aceito') !== false);

$r = api(2, 'importar', array('tipo'=>'ocorrencias', 'empresa_id'=>$A, 'linhas'=>array(
  array('numero'=>'2019:001:0', 'titulo'=>'Prazos dos planos de ação', 'classificacao'=>'Real', 'tipo_sgi'=>'nc', 'status'=>'encerrada', 'eficacia'=>'Concluído (ineficaz)',
        'data_fato'=>'10/04/2019', 'encerrada_em'=>'15/10/2019', 'responsavel'=>'Ana Gestora', 'requisito'=>'6.1', 'norma'=>'ISO 9001', 'indicador_ccq'=>'-'),
  array('numero'=>'2026:018:0', 'titulo'=>'Competências do mecânico', 'classificacao'=>'Oportunidade de melhoria', 'tipo_sgi'=>'nc', 'status'=>'Implementação', 'responsavel'=>'Pessoa Sem Login'))));
$q1 = $db->linha("SELECT * FROM sgi_ocorrencias WHERE numero='2019:001:0'");
$q2 = $db->linha("SELECT * FROM sgi_ocorrencias WHERE numero='2026:018:0'");
confere('pacote: NC com classificação, eficácia e norma', $r['criados'] === 2 && $q1['tipo'] === 'nc' && $q1['classificacao'] === 'real' && $q1['eficacia'] === 'ineficaz'
  && $q1['norma'] === '9001' && $q1['requisito'] === '6.1' && $q1['indicador_ccq'] === null && (int)$q1['responsavel_id'] === 2
  && substr($q1['encerrada_em'], 0, 10) === '2019-10-15');
confere('pacote: implementação vira "em ação" e oportunidade fica como NC', $q2['status'] === 'acao' && $q2['tipo'] === 'nc' && $q2['classificacao'] === 'melhoria'
  && $q2['responsavel_id'] === null && strpos($q2['descricao'] ?? '', 'Pessoa Sem Login') !== false);
$r = api(2, 'importar', array('tipo'=>'acoes', 'linhas'=>array(
  array('ocorrencia'=>'2019:001:0', 'descricao'=>'Revisar prazos com os gestores', 'tipo'=>'Ação corretiva', 'status'=>'Finalizada', 'prazo'=>'30/05/2019',
        'responsavel'=>'Bruno Membro A', 'evidencia'=>'Ata de 28/05', 'concluida_em'=>'28/05/2019', 'criado_em'=>'18/04/2019', 'causa_raiz'=>'Falta de acompanhamento'),
  array('ocorrencia'=>'2019:001:0', 'descricao'=>'Conter atrasos', 'tipo'=>'Ação inicial', 'status'=>'Aberta'),
  array('ocorrencia'=>'2099:999:0', 'descricao'=>'Sem NC'))));
$ac = $db->q("SELECT * FROM sgi_acoes WHERE ocorrencia_id=? ORDER BY id", array($q1['id']));
confere('pacote: ações ligadas pela NC', $r['criados'] === 2 && count($r['erros']) === 1 && count($ac) === 2);
confere('pacote: ação concluída com evidência e responsável', $ac[0]['tipo'] === 'corretiva' && $ac[0]['status'] === 'concluida' && (int)$ac[0]['responsavel_id'] === 3
  && substr($ac[0]['concluida_em'], 0, 10) === '2019-05-28' && $ac[0]['evidencia'] === 'Ata de 28/05' && $ac[1]['tipo'] === 'contencao' && $ac[1]['status'] === 'pendente');
confere('pacote: causa raiz vai para a NC', $db->valor("SELECT causa_raiz FROM sgi_ocorrencias WHERE id=?", array($q1['id'])) === 'Falta de acompanhamento');
$r = api(2, 'importar', array('tipo'=>'acoes', 'linhas'=>array(array('ocorrencia'=>'2019:001:0', 'descricao'=>'Revisar prazos com os gestores', 'prazo'=>'30/05/2019',
  'responsavel'=>'Bruno Membro A', 'evidencia'=>'Ata de 28/05'))));
confere('pacote: ação repetida não duplica', $r['ignorados'] === 1 && $r['criados'] === 0);
$l = array('ocorrencia'=>'2019:001:0', 'descricao'=>'Treinar os gestores', 'responsavel'=>'Pessoa Sem Login', 'prazo'=>'01/06/2019');
api(2, 'importar', array('tipo'=>'acoes', 'linhas'=>array($l)));
$r = api(2, 'importar', array('tipo'=>'acoes', 'linhas'=>array($l)));
confere('pacote: ação de quem não tem login também não duplica', $r['ignorados'] === 1 && $r['criados'] === 0);
$r = api(2, 'importar', array('tipo'=>'acoes', 'linhas'=>array(array_merge($l, array('responsavel'=>'Ana Gestora', 'evidencia'=>'Lista de presença')))));
confere('pacote: mesma ação de outro responsável entra', $r['criados'] === 1);
echo "Campos extras da NC\n";
confere('campos extras: só gestor configura', erro(3, 'nc_campos_salvar', array('campos'=>array())) !== null);
confere('campos extras: lista precisa de opções', strpos((string)erro(2, 'nc_campos_salvar', array('campos'=>array(array('nome'=>'Turno', 'tipo'=>'lista', 'fase'=>'registro')))), 'opções') !== false);
confere('campos extras: nome repetido barrado', erro(2, 'nc_campos_salvar', array('campos'=>array(array('nome'=>'Turno', 'tipo'=>'texto'), array('nome'=>'turno', 'tipo'=>'texto')))) !== null);
$cp = api(2, 'nc_campos_salvar', array('campos'=>array(
  array('nome'=>'Turno', 'tipo'=>'lista', 'opcoes'=>array('Manhã', 'Tarde', 'Manhã', ''), 'fase'=>'registro', 'obrigatorio'=>1),
  array('nome'=>'Atualizar riscos?', 'tipo'=>'sim_nao', 'fase'=>'analise', 'obrigatorio'=>1),
  array('nome'=>'Custo estimado', 'tipo'=>'numero', 'fase'=>'analise'))))['campos'];
confere('campos extras: gravados com id e opções limpas', count($cp) === 3 && $cp[0]['id'] === 'c1' && $cp[2]['id'] === 'c3' && $cp[0]['opcoes'] === array('Manhã', 'Tarde')
  && json_decode(api(2, 'eu')['cfg']['nc_campos'], true)[1]['tipo'] === 'sim_nao');
$baseNc = array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Ônibus saiu sem vistoria', 'descricao'=>'Teste dos campos extras', 'gravidade'=>'media', 'ignorar_parecido'=>1);
confere('campos extras: obrigatório do registro cobrado', strpos((string)erro(2, 'oc_salvar', $baseNc), 'Turno') !== false);
confere('campos extras: valor fora da lista barrado', strpos((string)erro(2, 'oc_salvar', $baseNc + array('extras'=>array('c1'=>'Noite'))), 'opções') !== false);
$nx = api(2, 'oc_salvar', $baseNc + array('extras'=>array('c1'=>'Tarde', 'c2'=>'sim')));
$ox = api(2, 'oc_detalhe', array('id'=>$nx['id']))['ocorrencia'];
confere('campos extras: registro grava só os da fase', $ox['extras'] == array('c1'=>'Tarde'));
api(2, 'oc_analise', array('id'=>$nx['id'], 'causa_metodo'=>'livre', 'causa_raiz'=>'Checklist não exigido na saída', 'extras'=>array('c3'=>'1.500,50')));
confere('campos extras: número inválido barrado', strpos((string)erro(2, 'oc_analise', array('id'=>$nx['id'], 'extras'=>array('c3'=>'mil'))), 'número') !== false);
confere('campos extras: análise não passa ao plano sem o obrigatório', strpos((string)erro(2, 'oc_status', array('id'=>$nx['id'], 'para'=>'acao')), 'Atualizar riscos?') !== false);
api(2, 'oc_analise', array('id'=>$nx['id'], 'extras'=>array('c2'=>'Não', 'c3'=>'1500.5')));
api(2, 'oc_status', array('id'=>$nx['id'], 'para'=>'acao'));
$ox = api(2, 'oc_detalhe', array('id'=>$nx['id']))['ocorrencia'];
confere('campos extras: análise guarda e o plano abre', $ox['status'] === 'acao' && $ox['extras'] == array('c1'=>'Tarde', 'c2'=>'nao', 'c3'=>'1500.5'));
confere('campos extras: campo com resposta não pode ser excluído', strpos((string)erro(2, 'nc_campos_salvar', array('campos'=>array($cp[0], $cp[2]))), 'Desative') !== false);
$cp[1]['ativo'] = 0;
api(2, 'nc_campos_salvar', array('campos'=>$cp));
$q = api(2, 'oc_salvar', array('id'=>$nx['id'], 'titulo'=>'Ônibus saiu sem vistoria', 'descricao'=>'Editada', 'extras'=>array('c1'=>'Manhã')));
$ox = api(2, 'oc_detalhe', array('id'=>$nx['id']))['ocorrencia'];
confere('campos extras: inativo some da cobrança e a resposta fica', $ox['extras']['c1'] === 'Manhã' && $ox['extras']['c2'] === 'nao');
$r = api(2, 'importar', array('tipo'=>'ocorrencias', 'empresa_id'=>$A, 'linhas'=>array(
  array('numero'=>'2021:050:0', 'titulo'=>'NC importada com perguntas', 'tipo_sgi'=>'nc', 'status'=>'encerrada',
        'extras'=>array('Mudar documentação do SGQ?'=>'Não', 'Qual documento?'=>'DG0016 Diagrama Financeiro', 'Turno'=>'Noite', 'Vazio'=>'-'),
        'extras_def'=>array('Mudar documentação do SGQ?'=>array('tipo'=>'sim_nao', 'obrigatorio'=>1))))));
$camposDef = json_decode(api(2, 'eu')['cfg']['nc_campos'], true);
$porNome = array_column($camposDef, null, 'nome');
$oi = $db->linha("SELECT extras FROM sgi_ocorrencias WHERE numero='2021:050:0'");
$ei = json_decode($oi['extras'], true);
confere('campos extras: importação cria o campo pelo modelo', $r['criados'] === 1 && $porNome['Mudar documentação do SGQ?']['tipo'] === 'sim_nao'
  && (int)$porNome['Mudar documentação do SGQ?']['obrigatorio'] === 1 && $porNome['Qual documento?']['tipo'] === 'texto' && !isset($porNome['Vazio']));
confere('campos extras: importação usa campo existente e guarda o valor', $ei[$porNome['Mudar documentação do SGQ?']['id']] === 'nao'
  && $ei['c1'] === 'Noite' && count($camposDef) === 5);
$db->q("UPDATE sgi_ocorrencias SET extras=NULL WHERE numero='2021:050:0'");
$r = api(2, 'importar', array('tipo'=>'ocorrencias', 'empresa_id'=>$A, 'linhas'=>array(
  array('numero'=>'2021:050:0', 'titulo'=>'NC importada com perguntas', 'extras'=>array('Qual documento?'=>'DG0016')))));
confere('campos extras: reimportar completa quem não tinha', $r['atualizados'] === 1
  && json_decode($db->valor("SELECT extras FROM sgi_ocorrencias WHERE numero='2021:050:0'"), true) === array($porNome['Qual documento?']['id']=>'DG0016'));
/* Sem campos obrigatórios para os testes seguintes. */
sgi_cfg_gravar($db, 'nc_campos', '[]');

/* Os testes seguintes contam documentos externos e códigos EXT-: tira o que este bloco criou. */
$idsPac = array_column($db->q("SELECT id FROM sgi_documentos WHERE codigo IN ('DI0001','LGPD0001','EXT-0140')"), 'id');
foreach($idsPac as $i){ $db->q("DELETE FROM sgi_doc_versoes WHERE documento_id=?", array($i)); $db->q("DELETE FROM sgi_documentos WHERE id=?", array($i)); }

echo "Níveis de acesso\n";
/* Os 5 níveis da Redentor, com as marcações trazidas do sistema anterior. */
$NV = array(
  'Gestor Sistema' => sgi_todas_perms(),
  'Gestor de Área' => array('doc._modulo','doc.internos','doc.externos','doc.registros','doc.categorias','doc.revisoes','doc.imprimir_nao_controlada',
    'doc.substituir_arquivo','doc.categoria_registro','doc.so_minhas_pendencias','doc.pendencia_outros','ind._modulo','ind.objetivos','ind.indicadores',
    'ind.pendencia_outros','nc._modulo','nc.nova','nc.analise','nc.pendencia_outros','nc.acompanhar','nc.acoes_iniciais','nc.consulta','nc.planejamento'),
  'Diretoria' => array('geral._modulo','doc._modulo','doc.internos','doc.externos','doc.registros','doc.revisoes','doc.pendencia_outros','ind._modulo',
    'nc._modulo','nc.analise','nc.validar_planos','nc.pendencia_outros','nc.acompanhar','nc.acoes_iniciais','nc.consulta','nc.visao_geral','nc.planejamento','nc.alterar_plano'),
  'Usuário' => array('doc._modulo','doc.internos','doc.externos','doc.registros','doc.imprimir_nao_controlada','doc.so_minhas_pendencias','ind._modulo',
    'ind.objetivos','ind.indicadores','nc._modulo','nc.nova','nc.analise','nc.origem','nc.acompanhar','nc.acoes_iniciais','nc.consulta','nc.planejamento','nc.alterar_plano'),
  'Consulta' => array('doc._modulo','doc.internos','doc.externos','doc.categorias','ind._modulo'),
);
$nid = array();
foreach($NV as $nome => $pp) $nid[$nome] = api(2, 'nivel_salvar', array('nome'=>$nome, 'permissoes'=>array_merge($pp, array('lixo.qualquer'))))['id'];
confere('cinco níveis', count(api(2, 'niveis_lista')['niveis']) === 5);
confere('permissão desconhecida descartada', !in_array('lixo.qualquer', api(2, 'niveis_lista')['niveis'][0]['permissoes'], true));
confere('nome de nível repetido barrado', erro(2, 'nivel_salvar', array('nome'=>'diretoria')) !== null);
confere('membro antigo não cria nível', erro(3, 'nivel_salvar', array('nome'=>'X')) !== null);
$pdo->exec("INSERT INTO sgi_usuarios (id, username, name, role, ativo) VALUES (7,'dir','Diretor Teste','user',1),(8,'area','Gestor Área','user',1),(9,'usu','Usuário Teste','user',1),(10,'cons','Consulta Teste','user',1)");
api(2, 'acesso_salvar', array('usuario_id'=>7, 'nivel_id'=>$nid['Diretoria'], 'empresas'=>array($A)));
api(2, 'acesso_salvar', array('usuario_id'=>8, 'nivel_id'=>$nid['Gestor de Área'], 'empresas'=>array($A), 'superior_id'=>7));
api(2, 'acesso_salvar', array('usuario_id'=>9, 'nivel_id'=>$nid['Usuário'], 'empresas'=>array($A), 'superior_id'=>8));
api(2, 'acesso_salvar', array('usuario_id'=>10, 'nivel_id'=>$nid['Consulta'], 'empresas'=>array($A)));
$eu9 = api(9, 'eu');
confere('nível vem no eu', $eu9['eu']['nivel'] === 'Usuário' && $eu9['eu']['papel'] === 'membro' && in_array('nc.nova', $eu9['eu']['perms'], true));
confere('papel resumido da diretoria', api(7, 'eu')['eu']['papel'] === 'membro');
confere('superior gravado', (int)$db->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=8") === 7);
confere('ninguém é superior de si', erro(2, 'acesso_salvar', array('usuario_id'=>9, 'nivel_id'=>$nid['Usuário'], 'empresas'=>array($A), 'superior_id'=>9)) !== null);
$oc9 = api(9, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'NC do usuário', 'descricao'=>'x', 'gravidade'=>'media'))['id'];
confere('usuário registra ocorrência', $oc9 > 0);
confere('diretoria não registra ocorrência', strpos((string)erro(7, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'x', 'descricao'=>'x', 'gravidade'=>'media')), 'nível de acesso') !== false);
confere('consulta não vê não conformidades', strpos((string)erro(10, 'oc_lista'), 'Não conformidades') !== false);
confere('consulta vê documentos', erro(10, 'doc_lista') === null);
confere('usuário não cancela', erro(9, 'oc_status', array('id'=>$oc9, 'para'=>'cancelada', 'obs'=>'x')) !== null);
confere('gestor de área analisa', erro(8, 'oc_status', array('id'=>$oc9, 'para'=>'analise')) === null);
confere('gestor de área não cadastra empresa', erro(8, 'empresa_salvar', array('nome'=>'Z')) !== null);
confere('usuário lança indicador mas consulta não', erro(10, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>date('Y-m'), 'valores'=>array())) !== null);
api(2, 'nivel_salvar', array('id'=>$nid['Consulta'], 'nome'=>'Consulta', 'permissoes'=>array_merge($NV['Consulta'], array('nc._modulo','nc.consulta'))));
confere('mudar o nível vale na hora', erro(10, 'oc_lista') === null);
confere('nível com gente não é excluído', erro(2, 'nivel_excluir', array('id'=>$nid['Consulta'])) !== null);
api(2, 'processo_salvar', array('nome'=>'Manutenção'));
confere('processo repetido barrado', erro(2, 'processo_salvar', array('nome'=>'manutenção')) !== null);
confere('processos no eu', count(api(2, 'eu')['processos']) === 1);
$cf = api(2, 'config_salvar', array('cfg'=>array('nc_validar_plano'=>'1', 'nc_dias_etapas'=>'7', 'ishikawa'=>'Método|Máquina|Medida|Meio Ambiente|Mão de Obra|Material', 'xpto'=>'1')))['cfg'];
confere('configuração gravada', $cf['nc_validar_plano'] === '1' && strpos($cf['ishikawa'], 'Medida') !== false && !isset($cf['xpto']));
confere('ishikawa precisa de 6', erro(2, 'config_salvar', array('cfg'=>array('ishikawa'=>'A|B'))) !== null);

echo "Usuários e senhas\n";
$IP = '10.0.0.1';
function falha_login($f){ try { $f(); return null; } catch(SgiErro $e){ return $e->getMessage(); } }
confere('membro não cadastra usuário', erro(3, 'usuario_salvar', array('nome'=>'X Y', 'usuario'=>'xy', 'email'=>'xy@x.com')) !== null);
$GLOBALS['sgi_emails'] = array();
$chefe = api(2, 'usuario_salvar', array('nome'=>'Chefe Novo', 'usuario'=>'Chefe', 'email'=>'Chefe@Empresa.com'));
confere('usuário novo nasce sem senha e tendo de criar', $chefe['trocar'] === true
  && $db->valor("SELECT username FROM sgi_usuarios WHERE id=?", array($chefe['id'])) === 'Chefe'
  && $db->valor("SELECT email FROM sgi_usuarios WHERE id=?", array($chefe['id'])) === 'chefe@empresa.com');
$bv = $GLOBALS['sgi_emails'];
confere('conta nova com e-mail recebe as boas-vindas com o link de criar a senha', count($bv) === 1 && $bv[0]['para'] === 'chefe@empresa.com'
  && strpos($bv[0]['texto'], 'redefinir=') !== false && strpos($bv[0]['assunto'], 'Bem-vindo') !== false && strpos((string)$chefe['boas_vindas'], 'chefe@empresa.com') !== false);
confere('com boas-vindas o 12345678 não entra', strpos((string)falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'chefe', 'senha'=>'12345678'), $IP); }), 'boas-vindas') !== false);
preg_match('/redefinir=([a-f0-9]{48})/', $bv[0]['texto'], $mbv);
confere('link de boas-vindas vale 7 dias', strtotime($db->valor("SELECT senha_token_em FROM sgi_usuarios WHERE id=?", array($chefe['id']))) > time() + 6 * 86400
  && sgi_redefinir_info($db, array('t'=>$mbv[1]))['usuario'] === 'Chefe');
/* Daqui em diante, o caminho das contas antigas, ainda com 12345678. */
$db->q("UPDATE sgi_usuarios SET senha_hash=?, senha_token=NULL, senha_token_em=NULL WHERE id=?", array(password_hash('12345678', PASSWORD_DEFAULT), $chefe['id']));
$chefe = $chefe['id'];
confere('usuário repetido barrado', erro(2, 'usuario_salvar', array('nome'=>'Outro', 'usuario'=>'chefe', 'email'=>'o@x.com')) !== null);
confere('e-mail repetido barrado', erro(2, 'usuario_salvar', array('nome'=>'Outro', 'usuario'=>'outro', 'email'=>'chefe@empresa.com')) !== null);
confere('e-mail obrigatório', erro(2, 'usuario_salvar', array('nome'=>'Outro', 'usuario'=>'outro', 'email'=>'')) !== null);
confere('usuário só com símbolos barrado', erro(2, 'usuario_salvar', array('nome'=>'Outro', 'usuario'=>'!! ??', 'email'=>'o@x.com')) !== null);
confere('gestor não-admin não cria admin', erro(2, 'usuario_salvar', array('nome'=>'Outro', 'usuario'=>'outro', 'email'=>'o@x.com', 'admin'=>1)) !== null);
confere('aparece na lista com e-mail e senha provisória', (function() use ($chefe){
  foreach(api(2, 'acessos_lista')['usuarios'] as $u) if($u['id'] === $chefe) return $u['email'] === 'chefe@empresa.com' && $u['provisoria'] === true;
  return false; })());
confere('sem senha não entra', falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'chefe', 'senha'=>''), $IP); }) !== null);
$r = sgi_login($db, array('login'=>'chefe', 'senha'=>'12345678'), $IP);
confere('12345678 no primeiro acesso pede a senha nova e não entra', !empty($r['criar_senha']) && !empty($r['primeiro']) && !isset($r['uid']));
confere('criar senha exige a provisória', falha_login(function() use ($db, $IP){ sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'xx', 'senha'=>'abc12345', 'senha2'=>'abc12345'), $IP); }) !== null);
confere('senhas diferentes barradas', strpos((string)falha_login(function() use ($db, $IP){ sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'12345678', 'senha'=>'abc12345', 'senha2'=>'abc1234x'), $IP); }), 'iguais') !== false);
confere('senha curta barrada', falha_login(function() use ($db, $IP){ sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'12345678', 'senha'=>'abc', 'senha2'=>'abc'), $IP); }) !== null);
confere('não pode manter 12345678', falha_login(function() use ($db, $IP){ sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'12345678', 'senha'=>'12345678', 'senha2'=>'12345678'), $IP); }) !== null);
$r = sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'12345678', 'senha'=>'abc12345', 'senha2'=>'abc12345'), $IP);
confere('criar senha já entra', (int)$r['uid'] === $chefe && $r['user']['username'] === 'Chefe');
confere('12345678 não vale mais', falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'chefe', 'senha'=>'12345678'), $IP); }) !== null);
confere('não cria senha por cima da definitiva', falha_login(function() use ($db, $IP){ sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'abc12345', 'senha'=>'outra123', 'senha2'=>'outra123'), $IP); }) !== null);
confere('entra pelo usuário', (int)sgi_login($db, array('login'=>'Chefe', 'senha'=>'abc12345'), $IP)['uid'] === $chefe);
confere('entra pelo e-mail', (int)sgi_login($db, array('login'=>'chefe@empresa.com', 'senha'=>'abc12345'), $IP)['uid'] === $chefe);
confere('senha errada barrada', falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'chefe', 'senha'=>'errada'), $IP); }) !== null);
confere('nova senha só para outra pessoa', erro(2, 'usuario_nova_senha', array('id'=>2)) !== null);
confere('gestor não-admin não reseta admin', erro(2, 'usuario_nova_senha', array('id'=>1)) !== null);
api(2, 'usuario_nova_senha', array('id'=>$chefe, 'troca'=>1));
$r = sgi_login($db, array('login'=>'chefe', 'senha'=>'abc12345'), $IP);
confere('pedir troca: senha atual vale mas obriga a criar outra', !empty($r['criar_senha']) && empty($r['primeiro']));
confere('trocar para a mesma senha barrado', falha_login(function() use ($db, $IP){ sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'abc12345', 'senha'=>'abc12345', 'senha2'=>'abc12345'), $IP); }) !== null);
sgi_criar_senha($db, array('login'=>'chefe', 'atual'=>'abc12345', 'senha'=>'troca123', 'senha2'=>'troca123'), $IP);
$GLOBALS['sgi_emails'] = array();
$rz = api(2, 'usuario_nova_senha', array('id'=>$chefe));
confere('resetar com e-mail manda o link e a senha antiga para de valer', $rz['por_email'] === true && count($GLOBALS['sgi_emails']) === 1
  && falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'chefe', 'senha'=>'troca123'), $IP); }) !== null
  && falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'chefe', 'senha'=>'12345678'), $IP); }) !== null);
preg_match('/redefinir=([a-f0-9]{48})/', $GLOBALS['sgi_emails'][0]['texto'], $mrz);
sgi_redefinir_senha($db, array('t'=>$mrz[1], 'senha'=>'nova1234', 'senha2'=>'nova1234'));
$semEmail = $db->inserir('sgi_usuarios', array('name'=>'Sem Email', 'username'=>'sem.email', 'senha_hash'=>password_hash('x1234567', PASSWORD_DEFAULT), 'trocar_senha'=>0, 'ativo'=>1, 'telefone'=>'', 'criado_em'=>date('Y-m-d H:i:s')));
$rz = api(2, 'usuario_nova_senha', array('id'=>$semEmail));
confere('resetar sem e-mail volta para 12345678', $rz['por_email'] === false && !empty(sgi_login($db, array('login'=>'sem.email', 'senha'=>'12345678'), $IP)['criar_senha']));
confere('trocar a própria senha exige a atual', erro($chefe, 'minha_senha', array('atual'=>'xx', 'nova'=>'outra123', 'nova2'=>'outra123')) !== null);
api($chefe, 'minha_senha', array('atual'=>'nova1234', 'nova'=>'outra123', 'nova2'=>'outra123'));
confere('senha trocada vale', (int)sgi_login($db, array('login'=>'chefe', 'senha'=>'outra123'), $IP)['uid'] === $chefe);
$db->q("UPDATE sgi_usuarios SET ativo=0 WHERE id=6");
$db->q("UPDATE sgi_usuarios SET senha_hash=? WHERE id=6", array(password_hash('eva12345', PASSWORD_DEFAULT)));
confere('desativado não entra', falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'eva', 'senha'=>'eva12345'), $IP); }) !== null);
confere('desativado aparece na lista como inativo', (function(){ foreach(api(1, 'acessos_lista')['usuarios'] as $u) if($u['id'] === 6) return $u['ativo'] === false; return false; })());
$volta = api(1, 'usuario_salvar', array('nome'=>'Eva Voltou', 'usuario'=>'eva', 'email'=>'eva@x.com'));
confere('cadastrar de novo o login desativado reaproveita a conta e manda as boas-vindas', $volta['id'] === 6 && $volta['trocar'] === true && strpos((string)$volta['boas_vindas'], 'eva@x.com') !== false
  && falha_login(function() use ($db, $IP){ sgi_login($db, array('login'=>'eva', 'senha'=>'eva12345'), $IP); }) !== null);
for($i = 0; $i < 29; $i++) falha_login(function() use ($db){ sgi_login($db, array('login'=>'chefe', 'senha'=>'x'), '10.9.9.9'); });
confere('29 erros ainda deixam entrar', isset(sgi_login($db, array('login'=>'chefe', 'senha'=>'outra123'), '10.9.9.9')['uid']));
falha_login(function() use ($db){ sgi_login($db, array('login'=>'chefe', 'senha'=>'x'), '10.9.9.9'); });
confere('com 30 erros em 15 min aquele computador espera', strpos((string)falha_login(function() use ($db){ sgi_login($db, array('login'=>'chefe', 'senha'=>'outra123'), '10.9.9.9'); }), 'Aguarde') !== false);
confere('a conta não fica trancada: outro computador entra', (int)sgi_login($db, array('login'=>'chefe', 'senha'=>'outra123'), $IP)['uid'] === $chefe);
$db->q("UPDATE sgi_login_falhas SET quando=? WHERE ip='10.9.9.9'", array(date('Y-m-d H:i:s', time() - 1000)));
confere('depois de 15 minutos aquele computador volta a entrar', isset(sgi_login($db, array('login'=>'chefe', 'senha'=>'outra123'), '10.9.9.9')['uid']));

$sub = api(1, 'usuario_salvar', array('nome'=>'Subordinado Novo', 'usuario'=>'sub', 'email'=>'sub@x.com'))['id'];
api(2, 'acesso_salvar', array('usuario_id'=>$chefe, 'nivel_id'=>$nid['Diretoria'], 'empresas'=>array($A)));
api(2, 'acesso_salvar', array('usuario_id'=>$sub, 'nivel_id'=>$nid['Usuário'], 'empresas'=>array($A), 'superior_id'=>$chefe));
confere('usuário novo entra com o nível dado', api($sub, 'eu')['eu']['nivel'] === 'Usuário' && api($chefe, 'eu')['eu']['nivel'] === 'Diretoria');

echo "Pessoas\n";
api(2, 'pessoa_remover', array('usuario_id'=>$chefe));
confere('remover tira o acesso e desliga o superior', !$db->valor("SELECT usuario_id FROM sgi_acessos WHERE usuario_id=?", array($chefe))
  && $db->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=?", array($sub)) === null && $db->valor("SELECT id FROM sgi_usuarios WHERE id=?", array($chefe)));
confere('não remove admin', erro(2, 'pessoa_remover', array('usuario_id'=>1)) !== null);
confere('gestor não-admin não exclui conta', erro(2, 'pessoa_excluir', array('usuario_id'=>$sub, 'confirmar'=>'sub')) !== null);
confere('exclusão exige digitar o usuário', erro(1, 'pessoa_excluir', array('usuario_id'=>$sub, 'confirmar'=>'x')) !== null);
confere('admin não se exclui', erro(1, 'pessoa_excluir', array('usuario_id'=>1, 'confirmar'=>'admin')) !== null);
api(1, 'pessoa_excluir', array('usuario_id'=>$sub, 'confirmar'=>'sub'));
confere('conta excluída', !$db->valor("SELECT id FROM sgi_usuarios WHERE id=?", array($sub)) && !$db->valor("SELECT usuario_id FROM sgi_acessos WHERE usuario_id=?", array($sub)));

echo "Fluxo de documentos\n";
$base = array('tipo'=>'Procedimento (POP)', 'empresa_id'=>$A);
$fd = api(8, 'doc_salvar', array('codigo'=>'PO-FLX-001', 'titulo'=>'Fluxo completo', 'elaborador_id'=>9,
  'consensadores'=>array(7, 3), 'aprovador_id'=>8) + $base)['id'];
$x = api(9, 'doc_detalhe', array('id'=>$fd));
confere('elaboração começa com prazo de 30 dias', $x['documento']['etapa'] === 'elaboracao'
  && $x['documento']['etapa_prazo'] === date('Y-m-d', strtotime('+30 days')) && $x['fluxo']['minha_vez'] === 'Elaborar');
confere('elaborador vê o rascunho na lista', in_array('PO-FLX-001', array_column(api(9, 'doc_lista')['itens'], 'codigo'), true));
confere('pendência do elaborador no painel', in_array('Elaborar', array_column(api(9, 'painel')['minhas']['aprovar'], 'acao'), true));
confere('consulta não anexa no lugar do elaborador', erro(10, 'doc_versao_enviar', array('documento_id'=>$fd, 'alteracao'=>'x'), arquivo('z.pdf')) !== null);
$r = api(9, 'doc_versao_enviar', array('documento_id'=>$fd, 'alteracao'=>'Emissão inicial'), arquivo('flx.pdf'));
confere('elaborador sem permissão geral anexa e vai a consenso', $r['etapa'] === 'consenso');
$vid = api(8, 'doc_detalhe', array('id'=>$fd))['fluxo']['versao_pendente'];
confere('aprovador não aprova antes do consenso', erro(8, 'doc_versao_decidir', array('id'=>$vid, 'aprovar'=>1)) !== null);
confere('quem não é consensador não opina', erro(9, 'doc_consenso', array('id'=>$vid, 'aceitar'=>1)) !== null);
confere('devolver exige dizer o que muda', erro(7, 'doc_consenso', array('id'=>$vid)) !== null);
confere('consensador vê a pendência', in_array('Dar consenso', array_column(api(7, 'painel')['minhas']['aprovar'], 'acao'), true));
api(7, 'doc_consenso', array('id'=>$vid, 'aceitar'=>0, 'texto'=>'Falta o item 3'));
$x = api(9, 'doc_detalhe', array('id'=>$fd));
confere('devolvido volta para a elaboração', $x['documento']['etapa'] === 'elaboracao' && $x['versoes'][0]['status'] === 'reprovada');
api(9, 'doc_versao_enviar', array('documento_id'=>$fd, 'alteracao'=>'Inclui o item 3'), arquivo('flx2.pdf'));
$vid = api(8, 'doc_detalhe', array('id'=>$fd))['fluxo']['versao_pendente'];
api(7, 'doc_consenso', array('id'=>$vid, 'aceitar'=>1));
confere('parecer não se repete', erro(7, 'doc_consenso', array('id'=>$vid, 'aceitar'=>1)) !== null);
confere('espera todos os consensadores', api(8, 'doc_detalhe', array('id'=>$fd))['documento']['etapa'] === 'consenso');
api(3, 'doc_consenso', array('id'=>$vid, 'aceitar'=>1, 'texto'=>'De acordo'));
confere('consenso completo segue para aprovação', api(8, 'doc_detalhe', array('id'=>$fd))['documento']['etapa'] === 'aprovacao');
confere('gestor não aprova no lugar do aprovador', erro(2, 'doc_versao_decidir', array('id'=>$vid, 'aprovar'=>1)) !== null);
api(8, 'doc_versao_decidir', array('id'=>$vid, 'aprovar'=>1));
$x = api(10, 'doc_detalhe', array('id'=>$fd));
confere('aprovado fica vigente e sai do fluxo', $x['documento']['status'] === 'vigente' && $x['documento']['etapa'] === null && (int)$x['documento']['versao_vigente'] === 2);
$regCons = array_values(array_filter(api(8, 'doc_detalhe', array('id'=>$fd))['pareceres'], function($p) use ($vid){ return (int)$p['versao_id'] === (int)$vid && $p['etapa'] === 'consenso' && $p['decisao'] === 'aceito'; }));
$vAprov = array_values(array_filter(api(8, 'doc_detalhe', array('id'=>$fd))['versoes'], function($v) use ($vid){ return (int)$v['id'] === (int)$vid; }))[0];
confere('fica registrado quem consentiu e a hora, e quem aprovou e a hora', count($regCons) === 2 && $regCons[0]['nome'] && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d/', $regCons[1]['em'])
  && (int)$vAprov['decidido_por'] === 8 && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d/', $vAprov['decidido_em']));
confere('pareceres guardados', count(api(8, 'doc_detalhe', array('id'=>$fd))['pareceres']) === 4);

echo "Documento restrito\n";
$rest = array('codigo'=>'PO-RST-001', 'titulo'=>'Restrito', 'restrito'=>1) + $base;
confere('restrito exige quem consulta', erro(2, 'doc_salvar', $rest) !== null);
$rs = api(2, 'doc_salvar', $rest + array('acesso'=>array('ver'=>array('niveis'=>array($nid['Diretoria']), 'pessoas'=>array(4)),
  'baixar'=>array('pessoas'=>array(7)))))['id'];
api(2, 'doc_versao_enviar', array('documento_id'=>$rs, 'alteracao'=>'Emissão'), arquivo('rst.pdf'));
$vr = api(2, 'doc_detalhe', array('id'=>$rs))['fluxo']['versao_pendente'];
api(2, 'doc_versao_decidir', array('id'=>$vr, 'aprovar'=>1));
$baixa = function($uid, $modo) use ($db, $vr){ try { sgi_arquivo_permitido($db, $uid, 'versao', $vr, $modo); return true; } catch(SgiErro $e){ return false; } };
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty'; /* pedidos do leitor da tela do SGI */
confere('fora da lista não vê na lista', !in_array('PO-RST-001', array_column(api(9, 'doc_lista')['itens'], 'codigo'), true));
confere('fora da lista não abre', strpos((string)erro(9, 'doc_detalhe', array('id'=>$rs)), 'restrito') !== false);
confere('fora da lista não baixa', !$baixa(9, 'ver'));
confere('nível na lista vê', in_array('PO-RST-001', array_column(api(7, 'doc_lista')['itens'], 'codigo'), true));
confere('pessoa na lista consulta mas não baixa', $baixa(4, 'ver') && !$baixa(4, 'baixar'));
confere('na matriz do documento, mas o nível não tem "Baixar o arquivo": não baixa', !$baixa(7, 'baixar'));
api(2, 'nivel_salvar', array('id'=>$nid['Diretoria'], 'nome'=>'Diretoria', 'permissoes'=>array_merge($NV['Diretoria'], array('doc.baixar'))));
confere('nível com "Baixar o arquivo" e na matriz: baixa; impressão vazia = ninguém', $baixa(7, 'baixar') && !$baixa(7, 'imprimir'));
confere('gestor sempre vê', $baixa(2, 'imprimir'));
$x = api(4, 'doc_detalhe', array('id'=>$rs));
confere('tela sabe o que a pessoa pode', $x['pode']['baixar'] === false && $x['pode']['imprimir'] === false);
api(2, 'doc_salvar', array('id'=>$rs, 'codigo'=>'PO-RST-001', 'titulo'=>'Restrito', 'restrito'=>0) + $base);
confere('tirar a restrição libera a consulta', erro(9, 'doc_detalhe', array('id'=>$rs)) === null && $baixa(9, 'ver'));
confere('sem restrição, quem não tem "Baixar o arquivo" no nível continua sem baixar', !$baixa(9, 'baixar'));
confere('sem restrição, nível com "Imprimir cópia" imprime', $baixa(9, 'imprimir'));

echo "Nível de consulta: só olha na tela\n";
$x = api(10, 'doc_detalhe', array('id'=>$rs));
confere('consulta: tela sem baixar e sem imprimir', $x['pode']['baixar'] === false && $x['pode']['imprimir'] === false);
confere('consulta: não baixa nem imprime pelo link', !$baixa(10, 'baixar') && !$baixa(10, 'imprimir'));
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
confere('consulta: abrir o arquivo direto no navegador é barrado', !$baixa(10, 'ver') && !$baixa(10, 'pdf'));
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'iframe';
confere('consulta: nem dentro de um quadro', !$baixa(10, 'ver'));
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
confere('consulta: o leitor da tela do SGI abre', $baixa(10, 'ver'));
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
confere('quem pode baixar abre direto', $baixa(7, 'ver'));
unset($_SERVER['HTTP_SEC_FETCH_DEST']);
confere('consulta: sem o cabeçalho do navegador (curl) também é barrado', !$baixa(10, 'ver') && !$baixa(10, 'pdf') && !$baixa(10, 'previa'));
confere('consulta: sem "Ver revisões anteriores" só vê a vigente', count(api(10, 'doc_detalhe', array('id'=>$rs))['versoes']) <= 1);
api(2, 'nivel_salvar', array('id'=>$nid['Consulta'], 'nome'=>'Consulta', 'permissoes'=>array_values(array_diff($NV['Consulta'], array('doc.internos')))));
confere('nível sem "Documentos internos" não vê o documento interno', erro(10, 'doc_detalhe', array('id'=>$rs)) !== null
  && !in_array('PO-RST-001', array_column(api(10, 'doc_lista')['itens'], 'codigo'), true));
api(2, 'nivel_salvar', array('id'=>$nid['Consulta'], 'nome'=>'Consulta', 'permissoes'=>$NV['Consulta']));

echo "Casos-limite\n";
confere('título com 201 caracteres barrado', erro(2, 'doc_salvar', array('codigo'=>'PO-LIM-001', 'titulo'=>str_repeat('a', 201)) + $base) !== null);
$emo = api(2, 'doc_salvar', array('codigo'=>'PO-LIM-002', 'titulo'=>'Ação de manutenção 🚌 — revisão nº 2') + $base)['id'];
confere('acentos e emoji voltam iguais', api(2, 'doc_detalhe', array('id'=>$emo))['documento']['titulo'] === 'Ação de manutenção 🚌 — revisão nº 2');
confere('documento inexistente dá erro claro', strpos((string)erro(2, 'doc_detalhe', array('id'=>999999)), 'não encontrado') !== false);
confere('ocorrência inexistente dá erro claro', erro(2, 'oc_detalhe', array('id'=>999999)) !== null);
confere('consenso de versão inexistente barrado', erro(7, 'doc_consenso', array('id'=>999999, 'aceitar'=>1)) !== null);
confere('aprovar duas vezes a mesma versão barrado', erro(8, 'doc_versao_decidir', array('id'=>$vid, 'aprovar'=>1)) !== null);
confere('ação desconhecida barrada', strpos((string)erro(2, 'xpto'), 'desconhecida') !== false);
confere('consensador inexistente barrado', erro(2, 'doc_salvar', array('codigo'=>'PO-LIM-003', 'titulo'=>'x', 'consensadores'=>array(999)) + $base) !== null);
confere('código com aspas barrado', erro(2, 'doc_salvar', array('codigo'=>"PO'1", 'titulo'=>'x') + $base) !== null);

echo "Calibração\n";
$ins = api(2, 'reg_salvar', array('modulo'=>'cal', 'empresa_id'=>$A, 'titulo'=>'Manômetro de pneus', 'responsavel_id'=>3,
  'dados'=>array('tag'=>'MAN-01', 'periodicidade'=>'6', 'local'=>'Borracharia')));
confere('instrumento numerado', strpos($ins['numero'], 'INS-'.date('Y').'-001') === 0);
confere('periodicidade precisa ser número', erro(2, 'reg_salvar', array('modulo'=>'cal', 'empresa_id'=>$A, 'titulo'=>'X', 'dados'=>array('periodicidade'=>'seis'))) !== null);
confere('calibração no futuro barrada', erro(2, 'reg_item_salvar', array('reg_id'=>$ins['id'], 'data'=>date('Y-m-d', strtotime('+2 days')), 'dados'=>array('resultado'=>'aprovado'))) !== null);
api(3, 'reg_item_salvar', array('reg_id'=>$ins['id'], 'data'=>date('Y-m-d', strtotime('-7 months')), 'dados'=>array('resultado'=>'aprovado', 'certificado'=>'C-123')));
$ri = api(3, 'reg_detalhe', array('id'=>$ins['id']))['registro'];
confere('vencimento = calibração + periodicidade', $ri['data_ref'] === date('Y-m-d', strtotime(date('Y-m-d', strtotime('-7 months')).' +6 months')) && $ri['situacao'] === 'vencido');
confere('calibração vencida na pendência do responsável', in_array('Calibrar', array_column(api(3, 'painel')['minhas']['registros'], 'acao'), true));
api(3, 'reg_item_salvar', array('reg_id'=>$ins['id'], 'data'=>date('Y-m-d'), 'dados'=>array('resultado'=>'reprovado')));
confere('reprovado muda a situação', api(3, 'reg_detalhe', array('id'=>$ins['id']))['registro']['status'] === 'reprovado');
confere('outra empresa não vê o instrumento', count(api(5, 'reg_lista', array('modulo'=>'cal'))['itens']) === 0 && erro(5, 'reg_detalhe', array('id'=>$ins['id'])) !== null);

echo "Riscos e oportunidades\n";
$rs = api(2, 'reg_salvar', array('modulo'=>'risco', 'empresa_id'=>$A, 'titulo'=>'Falta de diesel', 'dados'=>array('probabilidade'=>'3', 'impacto'=>'5', 'origem'=>'Externo')));
$rr = api(2, 'reg_detalhe', array('id'=>$rs['id']))['registro'];
confere('nota = probabilidade × impacto', (float)$rr['nota'] === 15.0 && $rr['nivel'] === 'alto');
confere('escala fora de 1 a 5 barrada', erro(2, 'reg_salvar', array('modulo'=>'risco', 'empresa_id'=>$A, 'titulo'=>'X', 'dados'=>array('probabilidade'=>'7'))) !== null);
confere('opção inválida barrada', erro(2, 'reg_salvar', array('modulo'=>'risco', 'empresa_id'=>$A, 'titulo'=>'X', 'dados'=>array('origem'=>'Marte'))) !== null);
api(2, 'reg_item_salvar', array('reg_id'=>$rs['id'], 'dados'=>array('probabilidade'=>'2', 'impacto'=>'2'), 'texto'=>'Contrato com 2º fornecedor'));
$rr = api(2, 'reg_detalhe', array('id'=>$rs['id']))['registro'];
confere('reavaliação atualiza a nota e a próxima data', (float)$rr['nota'] === 4.0 && $rr['nivel'] === 'baixo' && $rr['data_ref'] === date('Y-m-d', strtotime('+12 months')));
confere('fluxo de situação respeitado', erro(2, 'reg_status', array('id'=>$rs['id'], 'para'=>'xpto')) !== null);
confere('encerrar exige motivo', erro(2, 'reg_status', array('id'=>$rs['id'], 'para'=>'encerrado')) !== null);
api(2, 'reg_status', array('id'=>$rs['id'], 'para'=>'tratamento'));
$op = api(2, 'reg_salvar', array('modulo'=>'oport', 'empresa_id'=>$A, 'titulo'=>'Telemetria em toda a frota', 'dados'=>array('probabilidade'=>'4', 'impacto'=>'4')))['id'];
$opi = api(2, 'reg_item_salvar', array('reg_id'=>$op, 'dados'=>array('probabilidade'=>'4', 'impacto'=>'5')))['id'];
$oco = api(2, 'reg_abrir_oc', array('item_id'=>$opi));
confere('oportunidade abre ocorrência de melhoria', $db->valor("SELECT tipo FROM sgi_ocorrencias WHERE id=?", array($oco['id'])) === 'melhoria');
confere('não abre duas ocorrências do mesmo item', erro(2, 'reg_abrir_oc', array('item_id'=>$opi)) !== null);

echo "Auditorias\n";
$au = api(2, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Auditoria interna da manutenção', 'responsavel_id'=>2,
  'data_ref'=>date('Y-m-d', strtotime('-1 day')), 'dados'=>array('tipo'=>'Interna', 'normas'=>'ISO 9001')))['id'];
confere('auditoria atrasada aparece', api(2, 'reg_detalhe', array('id'=>$au))['registro']['situacao'] === 'vencido');
confere('constatação só depois de iniciar', erro(2, 'reg_item_salvar', array('reg_id'=>$au, 'texto'=>'x', 'dados'=>array('classe'=>'nc_menor'))) !== null);
api(2, 'reg_status', array('id'=>$au, 'para'=>'execucao'));
confere('constatação exige descrição', erro(2, 'reg_item_salvar', array('reg_id'=>$au, 'dados'=>array('classe'=>'nc_menor'))) !== null);
$ci = api(2, 'reg_item_salvar', array('reg_id'=>$au, 'texto'=>'Torquímetro sem etiqueta de calibração',
  'dados'=>array('classe'=>'nc_maior', 'requisito'=>'7.1.5', 'evidencia'=>'Box 3')))['id'];
$nc = api(2, 'reg_abrir_oc', array('item_id'=>$ci));
$ocA = $db->linha("SELECT tipo, origem, gravidade FROM sgi_ocorrencias WHERE id=?", array($nc['id']));
confere('NC maior vira RNC grave com origem auditoria', $ocA['tipo'] === 'nc' && $ocA['origem'] === 'Auditoria interna' && $ocA['gravidade'] === 'alta');
confere('constatação mostra a NC ligada', api(2, 'reg_detalhe', array('id'=>$au))['itens'][0]['oc']['numero'] === $nc['numero']);
confere('membro antigo não exclui auditoria', erro(3, 'reg_excluir', array('id'=>$au, 'confirmar'=>'x')) !== null);

echo "Fornecedores\n";
$fo = api(2, 'reg_salvar', array('modulo'=>'forn', 'empresa_id'=>$A, 'titulo'=>'Pneus Sul Ltda', 'dados'=>array('criticidade'=>'Crítico')))['id'];
confere('nota acima de 10 barrada', erro(2, 'reg_item_salvar', array('reg_id'=>$fo, 'dados'=>array('qualidade'=>'11', 'prazo'=>'8', 'atendimento'=>'8', 'preco'=>'8', 'documentacao'=>'8'))) !== null);
confere('todas as notas obrigatórias', erro(2, 'reg_item_salvar', array('reg_id'=>$fo, 'dados'=>array('qualidade'=>'8'))) !== null);
$av = api(2, 'reg_item_salvar', array('reg_id'=>$fo, 'dados'=>array('qualidade'=>'9', 'prazo'=>'6', 'atendimento'=>'8', 'preco'=>'7', 'documentacao'=>'5')));
$rf = api(2, 'reg_detalhe', array('id'=>$fo))['registro'];
confere('nota do fornecedor é a média', (float)$av['nota'] === 7.0 && (float)$rf['nota'] === 7.0);
confere('crítico reavalia em 6 meses', $rf['data_ref'] === date('Y-m-d', strtotime('+6 months')));
api(2, 'reg_status', array('id'=>$fo, 'para'=>'homologado'));
confere('bloquear exige motivo', erro(2, 'reg_status', array('id'=>$fo, 'para'=>'bloqueado')) !== null);

echo "Liga/desliga e níveis\n";
confere('níveis listam os módulos novos', isset(api(2, 'niveis_lista')['catalogo']['aud']['itens']['abrir_oc']));
confere('consulta sem o módulo não vê auditorias', strpos((string)erro(10, 'reg_lista', array('modulo'=>'aud')), 'Auditorias') !== false);
confere('gestor não-admin não desliga módulo', erro(2, 'config_salvar', array('cfg'=>array('mod_aud'=>'0'))) !== null);
api(1, 'config_salvar', array('cfg'=>array('mod_aud'=>'0')));
confere('módulo desligado some para todos', strpos((string)erro(2, 'reg_lista', array('modulo'=>'aud')), 'desligado') !== false
  && in_array('aud', api(2, 'eu')['eu']['mods_off'], true));
api(1, 'config_salvar', array('cfg'=>array('mod_aud'=>'1')));
confere('religado volta', erro(2, 'reg_lista', array('modulo'=>'aud')) === null);
api(1, 'reg_excluir', array('id'=>$au, 'confirmar'=>api(1, 'reg_detalhe', array('id'=>$au))['registro']['numero']));
confere('excluir com confirmação', !$db->valor("SELECT id FROM sgi_reg WHERE id=?", array($au)));

echo "Melhorias das avaliações\n";
// 1. Código automático por tipo
confere('próximo código do tipo', api(2, 'doc_proximo_codigo', array('tipo'=>'Instrução de trabalho'))['codigo'] === 'IT-0001');
$it1 = api(2, 'doc_salvar', array('titulo'=>'Troca de pneu na garagem', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A));
confere('documento sem código recebe IT-0001', $it1['codigo'] === 'IT-0001');
$db->q("UPDATE sgi_documentos SET codigo='IT-0009' WHERE id=?", array($it1['id']));
confere('sequência segue o maior número', api(2, 'doc_salvar', array('titulo'=>'Abastecimento de diesel', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A))['codigo'] === 'IT-0010');
confere('código manual continua valendo', api(2, 'doc_salvar', array('codigo'=>'IT-ESP-1', 'titulo'=>'Lavagem externa', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A))['codigo'] === 'IT-ESP-1');
confere('membro não muda prefixo', erro(3, 'config_salvar', array('cfg'=>array('doc_prefixos'=>array('Manual'=>'MN')))) !== null);
confere('prefixo inválido barrado', erro(2, 'config_salvar', array('cfg'=>array('doc_prefixos'=>array('Manual'=>'M N')))) !== null);
confere('prefixo repetido barrado', erro(2, 'config_salvar', array('cfg'=>array('doc_prefixos'=>array('Manual'=>'POP')))) !== null);
api(2, 'config_salvar', array('cfg'=>array('doc_prefixos'=>array('Manual'=>'mn', 'Plano'=>''))));
confere('gestor troca o prefixo', api(2, 'doc_proximo_codigo', array('tipo'=>'Manual'))['codigo'] === 'MN-0001'
  && api(2, 'doc_proximo_codigo', array('tipo'=>'Procedimento (POP)'))['codigo'] === 'POP-0001');
confere('tipo sem prefixo exige código', strpos((string)erro(2, 'doc_salvar', array('titulo'=>'Plano de emergência', 'tipo'=>'Plano', 'empresa_id'=>$A)), 'código') !== false);
confere('editar sem código barrado', erro(2, 'doc_salvar', array('id'=>$it1['id'], 'titulo'=>'Troca de pneu', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A)) !== null);

// 5. Aviso de parecido
$p = api(2, 'doc_salvar', array('titulo'=>'TROCA de pneu na garagem.', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A));
confere('título igual (caixa e ponto) avisa e não grava', isset($p['parecidos'][0]) && $p['parecidos'][0]['codigo'] === 'IT-0009' && !isset($p['id']));
confere('título quase igual avisa', isset(api(2, 'doc_salvar', array('titulo'=>'Troca de pneus na garagem', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A))['parecidos']));
confere('título diferente não avisa', isset(api(2, 'doc_salvar', array('titulo'=>'Limpeza do salão', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A))['id']));
confere('confirmado grava', isset(api(2, 'doc_salvar', array('titulo'=>'Troca de pneu na garagem', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A, 'ignorar_parecido'=>1))['id']));
confere('edição não avisa', isset(api(2, 'doc_salvar', array('id'=>$it1['id'], 'codigo'=>'IT-0009', 'titulo'=>'Abastecimento de diesel', 'tipo'=>'Instrução de trabalho', 'empresa_id'=>$A))['id']));

// 4. Documentos externos
$ex1 = api(2, 'doc_salvar', array('titulo'=>'NBR 15570 Ônibus urbano', 'tipo'=>'Documento externo', 'empresa_id'=>'', 'origem'=>'ABNT', 'validade'=>date('Y-m-d', strtotime('-5 days'))));
$ex2 = api(2, 'doc_salvar', array('titulo'=>'Regulamento do transporte coletivo', 'tipo'=>'Documento externo', 'empresa_id'=>'', 'origem'=>'URBS', 'validade'=>date('Y-m-d', strtotime('+10 days'))));
$ex3 = api(2, 'doc_salvar', array('titulo'=>'NR-12 Máquinas', 'tipo'=>'Documento externo', 'empresa_id'=>'', 'origem'=>'Ministério do Trabalho'));
confere('externo recebe EXT-', $ex1['codigo'] === 'EXT-0001' && $ex3['codigo'] === 'EXT-0003');
$cods = function($f){ return array_column(api(2, 'doc_lista', $f + array('status'=>'todos'))['itens'], 'codigo'); };
$extTodos = api(2, 'doc_lista', array('tipo'=>'Documento externo', 'status'=>'todos'))['itens'];
confere('filtro por tipo', !array_diff(array('EXT-0001','EXT-0002','EXT-0003'), array_column($extTodos, 'codigo'))
  && array_unique(array_column($extTodos, 'tipo')) === array('Documento externo'));
confere('filtro por órgão', $cods(array('tipo'=>'Documento externo', 'origem'=>'URBS')) === array('EXT-0002'));
confere('filtro validade vencida', $cods(array('tipo'=>'Documento externo', 'validade'=>'vencida')) === array('EXT-0001'));
confere('filtro vence em 30 dias', $cods(array('tipo'=>'Documento externo', 'validade'=>'vencendo')) === array('EXT-0002'));
$emDia = $cods(array('tipo'=>'Documento externo', 'validade'=>'em_dia'));
confere('filtro em dia inclui sem validade', in_array('EXT-0003', $emDia, true) && !in_array('EXT-0001', $emDia, true) && !in_array('EXT-0002', $emDia, true));
confere('busca acha pelo órgão', $cods(array('texto'=>'ABNT')) === array('EXT-0001'));
confere('lista devolve os órgãos', api(2, 'doc_lista')['origens'] === array('ABNT', 'Ministério do Trabalho', 'URBS'));
confere('tipo inválido no filtro barrado', erro(2, 'doc_lista', array('tipo'=>'Qualquer')) !== null);

// 6. Excluir rascunho
$rasc = api(3, 'doc_salvar', array('titulo'=>'Rascunho para apagar', 'tipo'=>'Formulário', 'empresa_id'=>$A))['id'];
api(3, 'doc_versao_enviar', array('documento_id'=>$rasc, 'alteracao'=>'Primeira'), arquivo('form.pdf'));
$arqR = $db->valor("SELECT arquivo FROM sgi_doc_versoes WHERE documento_id=?", array($rasc));
$codR = api(2, 'doc_detalhe', array('id'=>$rasc))['documento']['codigo'];
confere('membro sem permissão não exclui', erro(3, 'doc_excluir', array('id'=>$rasc, 'confirmar'=>$codR)) !== null);
confere('exclusão pede o código', strpos((string)erro(2, 'doc_excluir', array('id'=>$rasc, 'confirmar'=>'x')), $codR) !== false);
api(2, 'doc_excluir', array('id'=>$rasc, 'confirmar'=>strtolower($codR)));
confere('rascunho some com versões e arquivo', !$db->valor("SELECT id FROM sgi_documentos WHERE id=?", array($rasc))
  && !$db->valor("SELECT id FROM sgi_doc_versoes WHERE documento_id=?", array($rasc)) && !is_file(SGI_PASTA.'/'.$arqR));
confere('vigente não é excluído', strpos((string)erro(2, 'doc_excluir', array('id'=>$idDoc, 'confirmar'=>'POP-MAN-001')), 'obsoleto') !== false);
$jaVig = api(2, 'doc_salvar', array('titulo'=>'Já foi vigente', 'tipo'=>'Formulário', 'empresa_id'=>$A))['id'];
api(2, 'doc_versao_enviar', array('documento_id'=>$jaVig, 'alteracao'=>'x'), arquivo('f.pdf'));
api(2, 'doc_versao_decidir', array('id'=>api(2, 'doc_detalhe', array('id'=>$jaVig))['versoes'][0]['id'], 'aprovar'=>1));
$db->q("UPDATE sgi_documentos SET status='rascunho', versao_vigente=NULL WHERE id=?", array($jaVig));
confere('rascunho que já teve versão aprovada não é excluído', erro(2, 'doc_excluir', array('id'=>$jaVig, 'confirmar'=>api(2, 'doc_detalhe', array('id'=>$jaVig))['documento']['codigo'])) !== null);

// 3. Corresponsáveis
$ocC = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Vazamento de óleo no box 2', 'descricao'=>'Óleo no piso do box 2.', 'data_fato'=>date('Y-m-d')))['id'];
$acC = api(2, 'acao_salvar', array('ocorrencia_id'=>$ocC, 'tipo'=>'corretiva', 'descricao'=>'Trocar a vedação', 'responsavel_id'=>3,
  'prazo'=>date('Y-m-d', strtotime('+3 days')), 'corresponsaveis'=>array(4, 3, 4)))['id'];
$acD = api(2, 'oc_detalhe', array('id'=>$ocC))['acoes'][0];
confere('corresponsável sem repetir e sem o principal', array_column($acD['corresponsaveis'], 'id') === array(4));
confere('ação aparece no painel do corresponsável', in_array($acC, array_map('intval', array_column(api(4, 'painel')['minhas']['acoes'], 'id')), true));
confere('só as minhas inclui corresponsável', in_array($acC, array_map('intval', array_column(api(4, 'acao_lista', array('meu'=>1))['itens'], 'id')), true)
  && !in_array($acC, array_map('intval', array_column(api(5, 'acao_lista', array('meu'=>1))['itens'], 'id')), true));
confere('lista de ações sem filtro traz as pendentes', count(api(2, 'acao_lista')['itens']) > 0);
confere('lista mostra os corresponsáveis', in_array(array('Carla Leitora A'), array_column(api(2, 'acao_lista')['itens'], 'corresponsaveis'), true));
confere('alerta vai para o corresponsável', in_array('Carla Leitora A', array_column(sgi_alertas($db)['pessoas'], 'nome'), true));
confere('corresponsável inexistente barrado', erro(2, 'acao_salvar', array('id'=>$acC, 'tipo'=>'corretiva', 'descricao'=>'x', 'responsavel_id'=>3,
  'prazo'=>date('Y-m-d', strtotime('+3 days')), 'corresponsaveis'=>array(999))) !== null);
confere('corresponsável anexa evidência', erro(4, 'anexo_enviar', array('ref_tipo'=>'acao', 'ref_id'=>$acC), arquivo('foto.jpg', 'jpg')) === null);
confere('quem não participa não conclui', erro(5, 'acao_concluir', array('id'=>$acC, 'evidencia'=>'feito')) !== null);
api(4, 'acao_concluir', array('id'=>$acC, 'evidencia'=>'Vedação trocada'));
confere('corresponsável conclui', $db->valor("SELECT status FROM sgi_acoes WHERE id=?", array($acC)) === 'concluida');
api(2, 'acao_salvar', array('ocorrencia_id'=>$ocC, 'tipo'=>'corretiva', 'descricao'=>'Sem apoio', 'responsavel_id'=>3, 'prazo'=>date('Y-m-d', strtotime('+3 days'))));
confere('ação sem corresponsável segue igual', api(2, 'oc_detalhe', array('id'=>$ocC))['acoes'][1]['corresponsaveis'] === array());

echo "Tela de revisão\n";
$dv = api(2, 'doc_salvar', array('titulo'=>'POP de abastecimento noturno', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>'',
  'elaborador_id'=>3, 'consensadores'=>array(4), 'aprovador_id'=>2, 'restrito'=>1,
  'acesso'=>array('ver'=>array('todos'=>0, 'niveis'=>array(), 'pessoas'=>array(5)))))['id'];
api(3, 'doc_versao_enviar', array('documento_id'=>$dv, 'alteracao'=>'Emissão'), arquivo('pop.docx', 'PK docx'));
$vd = api(3, 'doc_detalhe', array('id'=>$dv));
$vid = (int)$vd['versoes'][0]['id'];
confere('docx tem prévia', $vd['versoes'][0]['previa'] === true && $vd['documento']['etapa'] === 'consenso');
confere('quem enviou pode recolher', $vd['pode']['recolher'] === true);
confere('consensador não recolhe', api(4, 'doc_detalhe', array('id'=>$dv))['pode']['recolher'] === false);
confere('consensador abre a prévia do Word', sgi_arquivo_permitido($db, 4, 'versao', $vid, 'previa')['nome_original'] === 'pop.docx');
confere('sem prévia o Word cai em baixar', (function() use ($db, $vid){ try { sgi_arquivo_permitido($db, 5, 'versao', $vid, 'ver'); return 'ok'; } catch(SgiErro $e){ return $e->getMessage(); } })() !== 'ok');
confere('fora do documento restrito não vê a prévia', (function() use ($db, $vid){ try { sgi_arquivo_permitido($db, 6, 'versao', $vid, 'previa'); return false; } catch(SgiErro $e){ return true; } })());
$arqV = $db->valor("SELECT arquivo FROM sgi_doc_versoes WHERE id=?", array($vid));
confere('outra pessoa não recolhe', erro(4, 'doc_versao_recolher', array('id'=>$vid)) !== null);
api(3, 'doc_versao_recolher', array('id'=>$vid));
$dr = api(3, 'doc_detalhe', array('id'=>$dv));
confere('recolhida: volta para elaboração sem versão e sem arquivo', $dr['documento']['etapa'] === 'elaboracao' && !$dr['versoes']
  && !is_file(SGI_PASTA.'/'.$arqV) && $dr['fluxo']['minha_vez'] === 'Elaborar');
api(3, 'doc_versao_enviar', array('documento_id'=>$dv, 'alteracao'=>'Arquivo certo'), arquivo('pop.pdf'));
$vid2 = (int)api(3, 'doc_detalhe', array('id'=>$dv))['versoes'][0]['id'];
confere('versão nova volta a numerar 1', (int)api(3, 'doc_detalhe', array('id'=>$dv))['versoes'][0]['versao'] === 1);
api(4, 'doc_consenso', array('id'=>$vid2, 'aceitar'=>1));
confere('depois do parecer não recolhe mais', erro(3, 'doc_versao_recolher', array('id'=>$vid2)) !== null
  && api(3, 'doc_detalhe', array('id'=>$dv))['pode']['recolher'] === false);
confere('consenso completo vai para o aprovador', api(2, 'doc_detalhe', array('id'=>$dv))['fluxo']['minha_vez'] === 'Aprovar');
api(2, 'doc_versao_decidir', array('id'=>$vid2, 'aprovar'=>1));
confere('aprovada fica vigente', api(2, 'doc_detalhe', array('id'=>$dv))['documento']['status'] === 'vigente');
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
confere('pessoa liberada só consulta abre o PDF', sgi_arquivo_permitido($db, 5, 'versao', $vid2, 'ver')['nome_original'] === 'pop.pdf');
unset($_SERVER['HTTP_SEC_FETCH_DEST']);
confere('pessoa liberada só consulta não baixa', (function() use ($db, $vid2){ try { sgi_arquivo_permitido($db, 5, 'versao', $vid2, 'baixar'); return false; } catch(SgiErro $e){ return true; } })());

echo "Número da revisão\n";
$dr = api(1, 'doc_salvar', array('codigo'=>'PO-REV-015', 'titulo'=>'Documento que já existia', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A))['id'];
confere('documento novo sugere a rev. 1', (int)api(1, 'doc_detalhe', array('id'=>$dr))['documento']['proxima_revisao'] === 1);
confere('revisão inválida barrada', erro(1, 'doc_versao_enviar', array('documento_id'=>$dr, 'alteracao'=>'x', 'revisao'=>'1a'), arquivo('r.pdf')) !== null);
confere('primeiro envio já na rev. 15', (int)api(1, 'doc_versao_enviar', array('documento_id'=>$dr, 'alteracao'=>'Documento já existente', 'revisao'=>'15'), arquivo('r.pdf'))['versao'] === 15);
$vr = (int)$db->valor("SELECT id FROM sgi_doc_versoes WHERE documento_id=? AND versao=15", array($dr));
api(1, 'doc_versao_decidir', array('id'=>$vr, 'aprovar'=>1));
$x = api(1, 'doc_detalhe', array('id'=>$dr))['documento'];
confere('rev. 15 vigente e sugere a 16', (int)$x['versao_vigente'] === 15 && (int)$x['proxima_revisao'] === 16);
confere('revisão menor ou igual barrada', strpos((string)erro(1, 'doc_versao_enviar', array('documento_id'=>$dr, 'alteracao'=>'x', 'revisao'=>'15'), arquivo('r.pdf')), 'maior que 15') !== false);
$db->q("UPDATE sgi_documentos SET versao_vigente=22 WHERE id=?", array($dr));
confere('sem número segue da revisão vigente importada', (int)api(1, 'doc_versao_enviar', array('documento_id'=>$dr, 'alteracao'=>'x'), arquivo('r.pdf'))['versao'] === 23);

echo "Mapa de processos\n";
$pc = api(1, 'processo_salvar', array('nome'=>'Compras', 'tipo'=>'apoio', 'dono_id'=>2, 'objetivo'=>'Comprar bem', 'entradas'=>'Requisição', 'saidas'=>'Material entregue'))['id'];
$pd = api(1, 'processo_detalhe', array('id'=>$pc))['processo'];
confere('ficha do processo gravada', $pd['tipo'] === 'apoio' && $pd['dono'] === 'Ana Gestora' && $pd['saidas'] === 'Material entregue');
api(1, 'processo_salvar', array('id'=>$pc, 'nome'=>'Compras', 'ativo'=>1));
confere('salvar só o nome não apaga a ficha', api(1, 'processo_detalhe', array('id'=>$pc))['processo']['objetivo'] === 'Comprar bem');
confere('tipo inválido barrado', erro(1, 'processo_salvar', array('id'=>$pc, 'nome'=>'Compras', 'tipo'=>'xyz')) !== null
  && api(1, 'processo_detalhe', array('id'=>$pc))['processo']['tipo'] === 'apoio');
api(1, 'processo_salvar', array('id'=>$pc, 'nome'=>'Compras', 'tipo'=>'apoio'));
$dpc = api(1, 'doc_salvar', array('codigo'=>'PO-CMP-001', 'titulo'=>'Compras', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A, 'processo'=>'Compras'))['id'];
$db->q("UPDATE sgi_documentos SET status='vigente', versao_vigente=3 WHERE id=?", array($dpc));
api(3, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Compra sem cotação', 'descricao'=>'x', 'gravidade'=>'media', 'processo'=>'Compras', 'ignorar_parecido'=>1));
$mp = array_values(array_filter(api(1, 'processo_mapa')['processos'], function($p) use ($pc){ return $p['id'] === $pc; }))[0];
confere('mapa conta documento e NC do processo', $mp['docs'] === 1 && $mp['nc'] === 1 && $mp['tipo'] === 'apoio');
confere('membro B não vê a NC da empresa A no mapa', array_values(array_filter(api(5, 'processo_mapa')['processos'], function($p) use ($pc){ return $p['id'] === $pc; }))[0]['nc'] === 0);
confere('membro vê o mapa mas não edita', api(3, 'processo_mapa')['pode_editar'] === false && erro(3, 'processo_salvar', array('id'=>$pc, 'nome'=>'X')) !== null);
api(1, 'processo_salvar', array('id'=>$pc, 'nome'=>'Suprimentos', 'tipo'=>'apoio'));
$det = api(1, 'processo_detalhe', array('id'=>$pc));
confere('renomear leva documentos e NC junto', count($det['documentos']) === 1 && count($det['ocorrencias']) === 1);
confere('diagrama só PDF ou imagem', erro(1, 'processo_diagrama', array('id'=>$pc), arquivo('fluxo.docx')) !== null);
api(1, 'processo_diagrama', array('id'=>$pc), arquivo('fluxo.pdf'));
$f = sgi_arquivo_permitido($db, 4, 'processo', $pc);
confere('diagrama anexado e consultável por leitor', $f['nome_original'] === 'fluxo.pdf' && api(4, 'processo_detalhe', array('id'=>$pc))['processo']['diagrama']['nome'] === 'fluxo.pdf');
api(1, 'processo_diagrama', array('id'=>$pc, 'remover'=>1));
confere('diagrama removido', api(1, 'processo_detalhe', array('id'=>$pc))['processo']['diagrama'] === null);

echo "Administrador na mesma linha\n";
api(1, 'acesso_salvar', array('usuario_id'=>1, 'admin'=>1, 'superior_id'=>2));
confere('admin ganha superior imediato', (int)$db->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=1") === 2 && api(1, 'eu')['eu']['papel'] === 'gestor');
confere('admin não tira o próprio admin', erro(1, 'acesso_salvar', array('usuario_id'=>1, 'papel'=>'leitor', 'empresas'=>array($A))) !== null);
confere('gestor não-admin não promove a admin', erro(2, 'acesso_salvar', array('usuario_id'=>4, 'admin'=>1)) !== null);
api(1, 'acesso_salvar', array('usuario_id'=>4, 'admin'=>1));
confere('admin promove a administrador', $db->valor("SELECT role FROM sgi_usuarios WHERE id=4") === 'admin' && api(4, 'eu')['eu']['admin_hub'] === true);
api(1, 'acesso_salvar', array('usuario_id'=>4, 'nivel_id'=>$nid['Consulta'], 'empresas'=>array($A), 'superior_id'=>2));
$e4 = api(4, 'eu')['eu'];
confere('admin vira nível comum com superior', $db->valor("SELECT role FROM sgi_usuarios WHERE id=4") === 'user' && $e4['nivel'] === 'Consulta' && $e4['empresas'] === array($A)
  && (int)$db->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=4") === 2);

echo "Usuário digitado com espaço e acento\n";
$af = api(1, 'usuario_salvar', array('nome'=>'André Felipe', 'usuario'=>'André Felipe', 'email'=>'andre@x.com'));
confere('usuário fica como foi digitado, com espaço e acento', $db->valor("SELECT username FROM sgi_usuarios WHERE id=?", array($af['id'])) === 'André Felipe');
$db->q("UPDATE sgi_usuarios SET senha_hash=?, trocar_senha=0 WHERE id=?", array(password_hash('af123456', PASSWORD_DEFAULT), $af['id']));
confere('entra com maiúscula, sem acento ou com ponto', isset(sgi_login($db, array('login'=>'andre felipe', 'senha'=>'af123456'), 'ip')['uid'])
  && isset(sgi_login($db, array('login'=>'ANDRE.FELIPE', 'senha'=>'af123456'), 'ip')['uid']) && isset(sgi_login($db, array('login'=>'  André   Felipe ', 'senha'=>'af123456'), 'ip')['uid']));
confere('outro usuário que só muda acento ou ponto é barrado', erro(1, 'usuario_salvar', array('nome'=>'Outro André', 'usuario'=>'andre.felipe', 'email'=>'outro.af@x.com')) !== null);
$db->q("UPDATE sgi_usuarios SET username='luiz gustavo', email=NULL WHERE id=?", array($af['id']));
confere('usuário antigo com espaço pode ser editado sem e-mail', erro(1, 'usuario_salvar', array('id'=>$af['id'], 'nome'=>'Luiz Gustavo', 'usuario'=>'luiz gustavo', 'email'=>'')) === null
  && $db->valor("SELECT username FROM sgi_usuarios WHERE id=?", array($af['id'])) === 'luiz gustavo');
confere('quem já tem e-mail não pode apagar', (function() use ($db, $af){ $db->q("UPDATE sgi_usuarios SET email='lg@x.com' WHERE id=?", array($af['id'])); return erro(1, 'usuario_salvar', array('id'=>$af['id'], 'nome'=>'Luiz Gustavo', 'usuario'=>'luiz gustavo', 'email'=>'')) !== null; })());
confere('cadastro novo exige e-mail', erro(1, 'usuario_salvar', array('nome'=>'Sem Email', 'usuario'=>'sem.email', 'email'=>'')) !== null);
confere('usuário curto demais barrado', erro(1, 'usuario_salvar', array('nome'=>'X', 'usuario'=>'é', 'email'=>'x@x.com')) !== null);

echo "Categoria nova, código automático e revisão\n";
$cat = api(1, 'doc_categoria_salvar', array('sigla'=>'di', 'nome'=>'Documentos Internos'));
$rot = array_column($cat['categorias'], 'rotulo');
confere('categoria nova entra na lista com sigla - nome', in_array('DI - Documentos Internos', $rot, true) && in_array('DI - Documentos Internos', array_column(api(2, 'eu')['listas']['categorias'], 'rotulo'), true));
confere('sigla repetida é barrada', erro(1, 'doc_categoria_salvar', array('sigla'=>'DI', 'nome'=>'Outra')) !== null);
confere('sigla com espaço é barrada', erro(1, 'doc_categoria_salvar', array('sigla'=>'D I', 'nome'=>'Outra')) !== null);
confere('leitor não cria categoria', erro(4, 'doc_categoria_salvar', array('sigla'=>'XX', 'nome'=>'Leitor')) !== null);
confere('repetir a mesma categoria não duplica', api(1, 'doc_categoria_salvar', array('sigla'=>'DI', 'nome'=>'Documentos Internos'))['nome'] === 'Documentos Internos');
confere('código sugerido pela sigla da categoria', api(2, 'doc_proximo_codigo', array('tipo'=>'Documentos Internos'))['codigo'] === 'DI-0001');
$di = api(2, 'doc_salvar', array('tipo'=>'Documentos Internos', 'titulo'=>'Política de frota limpa', 'empresa_id'=>$A, 'processo'=>'Manutenção',
  'revisao'=>'3', 'indicadores'=>'Índice de limpeza da frota', 'elaborador_id'=>3, 'consensadores'=>array(5), 'aprovador_id'=>2,
  'prazo_elaboracao'=>date('Y-m-d', strtotime('+30 days'))));
confere('documento recebe DI-0001', $di['codigo'] === 'DI-0001' && api(2, 'doc_proximo_codigo', array('tipo'=>'Documentos Internos'))['codigo'] === 'DI-0002');
$dd = api(2, 'doc_detalhe', array('id'=>$di['id']))['documento'];
confere('revisão planejada e outras informações gravadas', (int)$dd['revisao_prevista'] === 3 && (int)$dd['proxima_revisao'] === 3 && $dd['indicadores'] === 'Índice de limpeza da frota');
$pt = function($m){ return api(2, 'pendencias_todos', array('modulo'=>$m))['itens']; };
confere('gestor vê a elaboração parada com o elaborador', (bool)array_filter($pt('doc'), function($x) use ($di){ return $x['id'] === $di['id'] && $x['acao'] === 'Elaborar' && $x['quem_id'] === 3; }));
confere('leitor não vê pendências de todos', erro(4, 'pendencias_todos', array('modulo'=>'doc')) !== null);
confere('pendências de todos em NC respondem', is_array($pt('nc')));
confere('categoria inexistente é barrada', erro(2, 'doc_salvar', array('tipo'=>'Não existe', 'titulo'=>'Teste qualquer coisa', 'empresa_id'=>$A)) !== null);
confere('sem categoria é barrado', erro(2, 'doc_salvar', array('tipo'=>'', 'titulo'=>'Teste qualquer coisa 2', 'empresa_id'=>$A)) !== null);
confere('revisão inválida é barrada', erro(2, 'doc_salvar', array('id'=>$di['id'], 'codigo'=>'DI-0001', 'tipo'=>'Documentos Internos', 'titulo'=>'Política de frota limpa', 'empresa_id'=>$A, 'revisao'=>'0')) !== null);
$v = api(3, 'doc_versao_enviar', array('documento_id'=>$di['id'], 'alteracao'=>'Primeira versão no SGI'), arquivo('pol.pdf'));
confere('primeira entrega usa a revisão do cadastro', $v['versao'] === 3 && $v['etapa'] === 'consenso');
$nm5 = sgi_nomes($db)[5];
confere('no consenso, a pendência fica com cada consensador que falta', (bool)array_filter($pt('doc'), function($x) use ($di, $nm5){ return $x['id'] === $di['id'] && $x['acao'] === 'Dar consenso' && $x['quem'] === $nm5; })
  && !array_filter($pt('doc'), function($x) use ($di){ return $x['id'] === $di['id'] && $x['acao'] === 'Elaborar'; }));
confere('revisão menor que a última é barrada no cadastro', erro(2, 'doc_salvar', array('id'=>$di['id'], 'codigo'=>'DI-0001', 'tipo'=>'Documentos Internos', 'titulo'=>'Política de frota limpa', 'empresa_id'=>$A, 'revisao'=>'2')) !== null);
confere('documento com categoria antiga continua editável', (function() use ($db, $di, $A){ $db->q("UPDATE sgi_documentos SET tipo='Tipo velho' WHERE id=?", array($di['id']));
  return erro(2, 'doc_salvar', array('id'=>$di['id'], 'codigo'=>'DI-0001', 'tipo'=>'Tipo velho', 'titulo'=>'Política de frota limpa', 'empresa_id'=>$A)) === null; })());

echo "Cadastro de usuário (janela)\n";
$nu = api(1, 'usuario_cadastro', array('nome'=>'Paula Souza Lima', 'email'=>'paula@x.com', 'nivel'=>'n:'.$nid['Usuário'], 'superior_id'=>2, 'empresas'=>array($A)));
$pl = $db->linha("SELECT * FROM sgi_usuarios WHERE id=?", array($nu['id']));
confere('novo usuário: login sugerido e boas-vindas por e-mail', $nu['usuario'] === 'paula' && $nu['provisoria'] === false && $pl['senha_hash'] === '' && (int)$pl['trocar_senha'] === 1
  && strpos((string)$nu['boas_vindas'], 'paula@x.com') !== false);
confere('novo usuário: nível e superior gravados', (int)$db->valor("SELECT nivel_id FROM sgi_acessos WHERE usuario_id=?", array($nu['id'])) === $nid['Usuário']
  && (int)$db->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=?", array($nu['id'])) === 2);
confere('nível é obrigatório', erro(1, 'usuario_cadastro', array('nome'=>'Sem Nível', 'email'=>'sn@x.com', 'empresas'=>array($A))) !== null);
confere('e-mail repetido é barrado', erro(1, 'usuario_cadastro', array('nome'=>'Outra Paula', 'email'=>'PAULA@x.com', 'nivel'=>'leitor', 'empresas'=>array($A))) !== null);
confere('senhas diferentes são barradas', erro(1, 'usuario_cadastro', array('id'=>$nu['id'], 'nome'=>'Paula Souza Lima', 'email'=>'paula@x.com', 'nivel'=>'leitor', 'empresas'=>array($A), 'senha'=>'abc12345', 'senha2'=>'abc12399')) !== null);
api(1, 'usuario_cadastro', array('id'=>$nu['id'], 'nome'=>'Paula S. Lima', 'email'=>'paula.lima@x.com', 'nivel'=>'n:'.$nid['Consulta'], 'superior_id'=>0, 'empresas'=>array($A), 'senha'=>'paula123', 'senha2'=>'paula123'));
$pl = $db->linha("SELECT * FROM sgi_usuarios WHERE id=?", array($nu['id']));
confere('edição troca nome, e-mail, nível e tira o superior', $pl['name'] === 'Paula S. Lima' && $pl['email'] === 'paula.lima@x.com'
  && (int)$db->valor("SELECT nivel_id FROM sgi_acessos WHERE usuario_id=?", array($nu['id'])) === $nid['Consulta'] && $db->valor("SELECT superior_id FROM sgi_acessos WHERE usuario_id=?", array($nu['id'])) === null);
confere('senha definida na janela já vale', isset(sgi_login($db, array('login'=>'paula.lima@x.com', 'senha'=>'paula123'), 'ip')['uid']));
api(1, 'usuario_cadastro', array('id'=>$nu['id'], 'nome'=>'Paula S. Lima', 'email'=>'paula.lima@x.com', 'nivel'=>'n:'.$nid['Consulta'], 'empresas'=>array($A)));
confere('senha em branco mantém a atual', isset(sgi_login($db, array('login'=>'paula', 'senha'=>'paula123'), 'ip')['uid']));
api(1, 'usuario_cadastro', array('id'=>$nu['id'], 'ativo'=>0, 'nome'=>'Paula S. Lima', 'email'=>'paula.lima@x.com', 'nivel'=>'n:'.$nid['Consulta'], 'empresas'=>array($A)));
confere('inativar bloqueia a entrada', falha_login(function() use ($db){ sgi_login($db, array('login'=>'paula', 'senha'=>'paula123'), 'ip'); }) !== null);
api(1, 'usuario_cadastro', array('id'=>$nu['id'], 'ativo'=>1, 'nome'=>'Paula S. Lima', 'email'=>'paula.lima@x.com', 'nivel'=>'n:'.$nid['Consulta'], 'empresas'=>array($A)));
confere('permitir acesso devolve a entrada com a mesma senha', isset(sgi_login($db, array('login'=>'paula', 'senha'=>'paula123'), 'ip')['uid']));
confere('ninguém se inativa', erro(1, 'usuario_cadastro', array('id'=>1, 'ativo'=>0, 'nome'=>'Admin do Hub', 'email'=>'adm@x.com', 'nivel'=>'adm')) !== null);
confere('gestor comum não cria administrador', erro(2, 'usuario_cadastro', array('nome'=>'Novo Adm', 'email'=>'na@x.com', 'nivel'=>'adm')) !== null);
confere('leitor não cadastra usuário', erro(4, 'usuario_cadastro', array('nome'=>'Qualquer', 'email'=>'q@x.com', 'nivel'=>'leitor', 'empresas'=>array($A))) !== null);
/* Usuário curto: primeiro nome; repetido, com o sobrenome. */
$p2 = api(1, 'usuario_cadastro', array('nome'=>'Paula de Andrade', 'email'=>'paula2@x.com', 'nivel'=>'leitor', 'empresas'=>array($A)));
confere('nome repetido: usuário com o sobrenome', $p2['usuario'] === 'paula.andrade');
confere('sugestão segue a mesma regra', api(1, 'usuario_sugerir', array('nome'=>'Paula Souza'))['usuario'] === 'paula.souza'
  && api(1, 'usuario_sugerir', array('nome'=>'Ângela Maria'))['usuario'] === 'angela');
$p3 = api(1, 'usuario_cadastro', array('nome'=>'Paula Andrade', 'email'=>'paula3@x.com', 'nivel'=>'leitor', 'empresas'=>array($A)));
confere('sem nome livre: usa o número', $p3['usuario'] === 'paula.andrade2');
$p4 = api(1, 'usuario_cadastro', array('nome'=>'Joana Dias', 'email'=>'joana@x.com', 'nivel'=>'leitor', 'empresas'=>array($A), 'usuario'=>'Jô Dias'));
confere('usuário digitado fica sem acento e com ponto', $p4['usuario'] === 'jo.dias');
confere('usuário de outra pessoa é barrado', erro(1, 'usuario_cadastro', array('nome'=>'Outra', 'email'=>'outra@x.com', 'nivel'=>'leitor', 'empresas'=>array($A), 'usuario'=>'PAULA')) !== null);
api(1, 'usuario_cadastro', array('id'=>$p2['id'], 'nome'=>'Paula de Andrade', 'email'=>'paula2@x.com', 'nivel'=>'leitor', 'empresas'=>array($A), 'usuario'=>'pandrade'));
confere('edição troca o usuário', $db->valor("SELECT username FROM sgi_usuarios WHERE id=?", array($p2['id'])) === 'pandrade');
confere('leitor não pede sugestão de usuário', erro(4, 'usuario_sugerir', array('nome'=>'X')) !== null);

echo "Espaço no servidor\n";
$esp = api(2, 'armazenamento');
confere('gestor vê o espaço do disco e dos arquivos', $esp['total'] > 0 && $esp['livre'] > 0 && $esp['arquivos'] >= 0 && $esp['n_arquivos'] > 0);
confere('leitor não vê o espaço do servidor', erro(4, 'armazenamento') !== null);

echo "Cadastro da RNC como no Qualyteam\n";
$rq = api(3, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Extintor vencido no carro 1020', 'descricao'=>'Validade de 10/2026.',
  'data_fato'=>date('Y-m-d'), 'processo'=>'Manutenção', 'origem'=>'Auditoria interna', 'classificacao'=>'potencial',
  'requisito'=>'ISO 9001 7.1.3', 'indicador_ccq'=>'Pontualidade das viagens', 'ignorar_parecido'=>1));
$lq = $db->linha("SELECT classificacao, requisito, indicador_ccq FROM sgi_ocorrencias WHERE id=?", array((int)$rq['id']));
confere('grava tipo, requisito e indicador CCQ', $lq['classificacao'] === 'potencial' && $lq['requisito'] === 'ISO 9001 7.1.3' && $lq['indicador_ccq'] === 'Pontualidade das viagens');
confere('tipo de RNC inválido barrado', erro(3, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'x', 'descricao'=>'x', 'classificacao'=>'outro', 'ignorar_parecido'=>1)) !== null);
api(3, 'oc_salvar', array('id'=>$rq['id'], 'tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Extintor vencido no carro 1020', 'descricao'=>'Validade de 10/2026.'));
confere('edição sem os campos novos não apaga', $db->valor("SELECT requisito FROM sgi_ocorrencias WHERE id=?", array((int)$rq['id'])) === 'ISO 9001 7.1.3');

echo "Indicador por período\n";
$ip = (int)$inds[0]['id'];
$ano0 = (int)date('Y') - 1;
api(2, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$ano0.'-11', 'valores'=>array($ip=>'91,5')));
api(2, 'ind_lancar', array('empresa_id'=>$A, 'competencia'=>$ano0.'-12', 'valores'=>array($ip=>'92')));
$vp = api(2, 'ind_lista', array('de'=>$ano0.'-12', 'ate'=>date('Y').'-12', 'empresa'=>$A, 'indicador'=>$ip))['valores'];
confere('período cruzando o ano traz só o que está dentro', in_array($ano0.'-12', array_column($vp, 'competencia'), true) && !in_array($ano0.'-11', array_column($vp, 'competencia'), true));
confere('período só do indicador pedido', count(array_filter($vp, function($v) use ($ip){ return (int)$v['indicador_id'] !== $ip; })) === 0);
confere('início depois do fim barrado', erro(2, 'ind_lista', array('de'=>'2026-05', 'ate'=>'2026-01')) !== null);
confere('período de mais de 5 anos barrado', erro(2, 'ind_lista', array('de'=>'2015-01', 'ate'=>'2026-01')) !== null);
confere('mês inválido barrado', erro(2, 'ind_lista', array('de'=>'2026-13', 'ate'=>'2026-12')) !== null);

echo "Agenda\n";
$anoA = (int)date('Y') + 1;
$ag = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Análise crítica', 'data_ref'=>$anoA.'-01-31', 'responsavel_id'=>3,
  'dados'=>array('tipo'=>'Reunião de análise crítica', 'hora_ini'=>'09:00', 'hora_fim'=>'11:00', 'local'=>'Sala 1'), 'repetir'=>'mensal'));
confere('reunião mensal gera o ano todo', $ag['repetidos'] === 11);
$cal = api(2, 'reg_agenda', array('ano'=>$anoA, 'empresa'=>$A))['itens'];
$datasAg = array_column(array_filter($cal, function($x){ return $x['modulo'] === 'agd'; }), 'data');
confere('dia 31 cai no último dia do mês curto', in_array($anoA.'-02-'.cal_dias($anoA, 2), $datasAg, true) && in_array($anoA.'-04-30', $datasAg, true));
confere('hora vem no calendário', $cal[0]['hora'] === '09:00');
$au = api(2, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Auditoria de certificação', 'data_ref'=>$anoA.'-06-10', 'dados'=>array('tipo'=>'Externa (certificação)')));
$cal = api(2, 'reg_agenda', array('ano'=>$anoA, 'empresa'=>$A))['itens'];
confere('auditoria aparece na agenda', count(array_filter($cal, function($x) use ($au){ return $x['id'] === $au['id'] && $x['tipo'] === 'Auditoria externa'; })) === 1);
confere('hora inválida barrada', erro(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'x', 'dados'=>array('hora_ini'=>'25:00'))) !== null);
confere('repetir sem data barrado', erro(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'x', 'repetir'=>'mensal')) !== null);
confere('repetir mais de 2 anos barrado', erro(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'x', 'data_ref'=>$anoA.'-01-01', 'repetir'=>'semanal', 'repetir_ate'=>($anoA + 3).'-01-01')) !== null);
$hoje0 = date('Y-m-d');
$rp = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião de hoje', 'data_ref'=>$hoje0, 'dados'=>array('tipo'=>'Reunião de equipe')));
api(2, 'reg_item_salvar', array('reg_id'=>$rp['id'], 'data'=>$hoje0, 'texto'=>'Decidido trocar o fornecedor.', 'dados'=>array('presentes'=>'Ana, Beto')));
confere('ata marca a reunião como realizada', $db->valor("SELECT status FROM sgi_reg WHERE id=?", array($rp['id'])) === 'realizada');
confere('leitor sem módulo não vê agenda de outra empresa', erro(5, 'reg_agenda', array('ano'=>$anoA, 'empresa'=>$A)) !== null);

echo "Conversas\n";
$m1 = api(2, 'chat_enviar', array('para'=>3, 'texto'=>"Bom dia!\nTudo certo?"))['msg'];
confere('mensagem enviada fica com um tique', $m1['minha'] && !$m1['entregue'] && !$m1['lida']);
$p3 = api(3, 'chat_pulso');
$de2 = array_values(array_filter($p3['contatos'], function($c){ return $c['id'] === 2; }))[0];
confere('quem recebe vê não lida e o remetente online', $p3['nao_lidas'] === 1 && $de2['nao_lidas'] === 1 && $de2['online'] === true);
$cv = api(2, 'chat_conversa', array('com'=>3))['msgs'];
confere('pulso de quem recebe marca entregue', $cv[0]['entregue'] !== null && $cv[0]['lida'] === null);
api(3, 'chat_conversa', array('com'=>2));
$cv = api(2, 'chat_conversa', array('com'=>3))['msgs'];
confere('abrir a conversa marca lida', $cv[0]['lida'] !== null);
confere('depois de lida zera as não lidas', api(3, 'chat_pulso')['nao_lidas'] === 0);
confere('mensagem vazia barrada', erro(2, 'chat_enviar', array('para'=>3, 'texto'=>'   ')) !== null);
confere('mensagem para si mesmo barrada', erro(2, 'chat_enviar', array('para'=>2, 'texto'=>'oi')) !== null);
confere('pessoa inexistente barrada', erro(2, 'chat_enviar', array('para'=>9999, 'texto'=>'oi')) !== null);
confere('quem não participa não lê a conversa dos outros', count(array_filter(api(4, 'chat_conversa', array('com'=>2))['msgs'], function($m){ return strpos($m['texto'], 'Bom dia') !== false; })) === 0);

echo "Agenda: participantes e salas\n";
$dReu = date('Y-m-d', strtotime('+3 days'));
$rq1 = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião com a manutenção', 'data_ref'=>$dReu,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'14:00', 'hora_fim'=>'15:00', 'local'=>'Sala Angelo Gulin', 'pessoas'=>array(3, 5))));
$cal5 = api(5, 'reg_agenda', array('ano'=>substr($dReu, 0, 4)))['itens'];
confere('participante de outra empresa vê a reunião na agenda dele', count(array_filter($cal5, function($x) use ($rq1){ return $x['id'] === $rq1['id'] && $x['minha']; })) === 1);
confere('participante abre a reunião', api(5, 'reg_detalhe', array('id'=>$rq1['id']))['registro']['numero'] === $rq1['numero']);
$pend5 = api(5, 'painel', array())['minhas']['registros'] ?? array();
confere('reunião aparece nas pendências do participante', count(array_filter($pend5, function($x) use ($rq1){ return $x['id'] === $rq1['id']; })) === 1);
confere('sala ocupada no mesmo horário é barrada', strpos((string)erro(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Outra', 'data_ref'=>$dReu,
  'dados'=>array('hora_ini'=>'14:30', 'local'=>'Sala Angelo Gulin'))), 'já está reservada') !== false);
confere('outra sala no mesmo horário pode', isset(api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Outra', 'data_ref'=>$dReu,
  'dados'=>array('hora_ini'=>'14:30', 'local'=>'Sala João Gulin')))['id']));
confere('mesma sala logo depois pode', isset(api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Depois', 'data_ref'=>$dReu,
  'dados'=>array('hora_ini'=>'15:00', 'hora_fim'=>'16:00', 'local'=>'Sala Angelo Gulin')))['id']));
confere('término antes do início barrado', erro(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'x', 'data_ref'=>$dReu, 'dados'=>array('hora_ini'=>'10:00', 'hora_fim'=>'09:00'))) !== null);
$sl = api(2, 'reg_agd_sala', array('nome'=>'Auditório'))['salas'];
confere('nova sala entra na lista com as duas de fábrica', $sl === array('Sala Angelo Gulin', 'Sala João Gulin', 'Auditório'));
confere('sala repetida barrada', erro(2, 'reg_agd_sala', array('nome'=>'auditório')) !== null);
api(2, 'reg_salvar', array('id'=>$rq1['id'], 'empresa_id'=>$A, 'titulo'=>'Reunião com a manutenção', 'data_ref'=>$dReu,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'14:00', 'hora_fim'=>'15:00', 'local'=>'Sala Angelo Gulin', 'pessoas'=>array(3))));
confere('tirar o participante tira da agenda dele', erro(5, 'reg_detalhe', array('id'=>$rq1['id'])) !== null);

echo "Agenda: aviso até dar ciente\n";
$avisosAgd = function($u, $tit){ return array_values(array_filter(api($u, 'painel', array())['minhas']['registros'] ?? array(), function($x) use ($tit){ return $x['modulo'] === 'agd' && strpos($x['titulo'], $tit) === 0; })); };
$dC = date('Y-m-d', strtotime('+40 days'));
$rc = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Comitê da qualidade', 'data_ref'=>$dC, 'responsavel_id'=>2,
  'repetir'=>'mensal', 'repetir_ate'=>date('Y-m-d', strtotime($dC.' +2 months')), 'ignorar_ocupados'=>1,
  'dados'=>array('hora_ini'=>'09:00', 'hora_fim'=>'10:00', 'local'=>'Sala João Gulin', 'pessoas'=>array(3))));
$av = $avisosAgd(3, 'Comitê da qualidade');
confere('convite aparece para o participante mesmo longe da data', count($av) === 1 && $av[0]['acao'] === 'Convite para reunião');
confere('repetições viram um aviso só', count($av) === 1 && strpos($av[0]['titulo'], '(+2 datas)') !== false);
confere('quem marcou não recebe aviso da própria reunião', count($avisosAgd(2, 'Comitê da qualidade')) === 0);
confere('detalhe pede o ciente', api(3, 'reg_detalhe', array('id'=>$rc['id']))['registro']['ciente_pendente'] === true);
confere('quem não está na reunião não dá ciente', erro(4, 'reg_agd_ciente', array('id'=>$rc['id'])) !== null);
$todosAgd = function($tit){ return array_values(array_filter(api(2, 'pendencias_todos', array('modulo'=>'agd'))['itens'], function($x) use ($tit){ return strpos($x['titulo'], $tit) === 0; })); };
$tg = $todosAgd('Comitê da qualidade');
confere('De todos: reunião aparece só esperando o ciente de quem falta', count($tg) === 1 && $tg[0]['acao'] === 'Aguardando ciente' && strpos($tg[0]['titulo'], '(+2 datas)') !== false && $tg[0]['quem'] !== '');
confere('ciente vale para as 3 datas', api(3, 'reg_agd_ciente', array('id'=>$rc['id']))['n'] === 3);
confere('depois do ciente o aviso some', count($avisosAgd(3, 'Comitê da qualidade')) === 0);
confere('De todos: depois do ciente a reunião some', count($todosAgd('Comitê da qualidade')) === 0);
confere('detalhe não pede mais o ciente', api(3, 'reg_detalhe', array('id'=>$rc['id']))['registro']['ciente_pendente'] === false);
api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião que já passou', 'data_ref'=>date('Y-m-d', strtotime('-2 days')),
  'dados'=>array('pessoas'=>array(3))));
confere('reunião passada não vira pendência', count($avisosAgd(3, 'Reunião que já passou')) === 0);
api(2, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Auditoria do almoxarifado', 'data_ref'=>date('Y-m-d', strtotime('-2 days')), 'responsavel_id'=>3));
confere('demais módulos continuam com pendência vencida', count(array_filter(api(3, 'painel', array())['minhas']['registros'], function($x){ return $x['titulo'] === 'Auditoria do almoxarifado'; })) === 1);

echo "Auditoria marcada pela Agenda e realizada pelo responsável\n";
$minhasAud = function($uid, $tit){ return array_values(array_filter(api($uid, 'painel', array())['minhas']['registros'], function($x) use ($tit){ return $x['titulo'] === $tit; })); };
$pa = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Auditoria da garagem', 'data_ref'=>$anoA.'-03-15', 'responsavel_id'=>3,
  'dados'=>array('tipo'=>'Auditoria interna', 'hora_ini'=>'08:00', 'local'=>'Garagem', 'pessoas'=>array(3), 'pauta'=>'ISO 9001 item 8.5')));
$ra = $db->linha("SELECT * FROM sgi_reg WHERE id=?", array($pa['id']));
$da = json_decode($ra['dados'], true);
confere('auditoria marcada na Agenda vai para Auditorias', $pa['modulo'] === 'aud' && $ra['modulo'] === 'aud' && strpos($ra['numero'], 'AUD-') === 0 && $ra['status'] === 'planejada');
confere('pauta, horário e equipe passam para a auditoria', $da['tipo'] === 'Interna' && strpos($da['escopo'], '8.5') !== false && strpos($da['escopo'], 'Garagem') !== false && $da['equipe'] && $da['avisar'] === 15);
confere('aparece na lista do módulo Auditorias', in_array($pa['id'], array_map('intval', array_column(api(3, 'reg_lista', array('modulo'=>'aud'))['itens'], 'id')), true));
confere('auditoria pela Agenda não repete', erro(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'x', 'data_ref'=>$anoA.'-01-01', 'repetir'=>'mensal', 'dados'=>array('tipo'=>'Auditoria externa'))) !== null);
$db->inserir('sgi_reg', array('modulo'=>'agd', 'numero'=>'AGD-1999-001', 'empresa_id'=>$A, 'titulo'=>'Auditoria antiga na agenda', 'responsavel_id'=>3, 'status'=>'agendada',
  'data_ref'=>$anoA.'-05-05', 'dados'=>json_encode(array('tipo'=>'Auditoria externa', 'pauta'=>'Certificação'), JSON_UNESCAPED_UNICODE), 'criado_por'=>2, 'criado_em'=>sgi_agora(), 'atualizado_em'=>sgi_agora()));
/* A arrumação das antigas roda uma vez só (no primeiro acesso depois da atualização). */
$db->q("DELETE FROM sgi_config WHERE chave='agd_aud_movidas'");
$lAud = array_values(array_filter(api(3, 'reg_lista', array('modulo'=>'aud'))['itens'], function($x){ return $x['titulo'] === 'Auditoria antiga na agenda'; }));
confere('auditoria que já estava na Agenda é movida', count($lAud) === 1 && $lAud[0]['dados']['tipo'] === 'Externa (certificação)' && $lAud[0]['status'] === 'planejada');
confere('a arrumação das antigas não roda de novo a cada lista', $db->valor("SELECT valor FROM sgi_config WHERE chave='agd_aud_movidas'") !== null);
/* Auditoria (banco): travas contra linha repetida */
$rgT = (int)$db->valor("SELECT id FROM sgi_reg WHERE modulo='agd' ORDER BY id LIMIT 1");
sgi_agd_dar_ciente($db, array($rgT), 9); sgi_agd_dar_ciente($db, array($rgT), 9);
$dupl = function($sql) use ($db){ try { $db->q($sql); return false; } catch(Throwable $e){ return true; } };
confere('banco recusa ciente repetido', (int)$db->valor("SELECT COUNT(*) FROM sgi_agd_ciente WHERE reg_id=? AND usuario_id=9", array($rgT)) === 1
  && $dupl("INSERT INTO sgi_agd_ciente (reg_id, usuario_id) VALUES ($rgT, 9)"));
confere('banco recusa participante repetido', $dupl("INSERT INTO sgi_agd_pessoas (reg_id, usuario_id) VALUES ($rgT, 9)") === false && $dupl("INSERT INTO sgi_agd_pessoas (reg_id, usuario_id) VALUES ($rgT, 9)") === true);
$db->q("DELETE FROM sgi_agd_pessoas WHERE reg_id=? AND usuario_id=9", array($rgT));
api(2, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Aud aviso 15', 'data_ref'=>date('Y-m-d', strtotime('+20 days')), 'responsavel_id'=>3));
$a30 = api(2, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Aud aviso 30', 'data_ref'=>date('Y-m-d', strtotime('+20 days')), 'responsavel_id'=>3, 'dados'=>array('avisar'=>'30')));
api(2, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Aud aviso perto', 'data_ref'=>date('Y-m-d', strtotime('+10 days')), 'responsavel_id'=>3));
confere('padrão de 15 dias: a 20 dias ainda não avisa', count($minhasAud(3, 'Aud aviso 15')) === 0);
confere('a 10 dias já avisa', count($minhasAud(3, 'Aud aviso perto')) === 1);
confere('avisar 30 dias muda o prazo do aviso', count($minhasAud(3, 'Aud aviso 30')) === 1);
confere('data no futuro barrada ao realizar', erro(3, 'reg_aud_realizar', array('id'=>$a30['id'], 'data'=>date('Y-m-d', strtotime('+1 day')), 'texto'=>'x')) !== null);
confere('evidência obrigatória ao realizar', erro(3, 'reg_aud_realizar', array('id'=>$a30['id'], 'data'=>date('Y-m-d'))) !== null);
api(3, 'reg_aud_realizar', array('id'=>$a30['id'], 'data'=>date('Y-m-d', strtotime('-1 day')), 'texto'=>'Checklist conferido, sem desvios.'));
$det = api(3, 'reg_detalhe', array('id'=>$a30['id']));
confere('responsável realiza: concluída com a data informada', $det['registro']['status'] === 'concluida' && $det['registro']['dados']['realizada_em'] === date('Y-m-d', strtotime('-1 day'))
  && $det['itens'][0]['tipo'] === 'realizacao' && $det['itens'][0]['data'] === date('Y-m-d', strtotime('-1 day')));
confere('realizada sai das pendências', count($minhasAud(3, 'Aud aviso 30')) === 0);
$permU = $db->valor("SELECT permissoes FROM sgi_niveis WHERE id=?", array($nid['Usuário']));
$permL = json_decode($permU ?: '[]', true) ?: array();
$db->q("UPDATE sgi_niveis SET permissoes=? WHERE id=?", array(json_encode(array_values(array_unique(array_merge($permL, array('aud._modulo', 'aud.pendencia_outros'))))), $nid['Usuário']));
confere('quem tem "ver pendências dos outros" vê as de todos em Auditorias', erro(9, 'pendencias_todos', array('modulo'=>'aud')) === null);
$db->q("UPDATE sgi_niveis SET permissoes=? WHERE id=?", array(json_encode(array_values(array_unique(array_merge(array_diff($permL, array('aud.pendencia_outros')), array('aud._modulo'))))), $nid['Usuário']));
confere('sem a permissão não vê as de todos', erro(9, 'pendencias_todos', array('modulo'=>'aud')) !== null);
confere('não realiza duas vezes',erro(3, 'reg_aud_realizar', array('id'=>$a30['id'], 'data'=>date('Y-m-d'), 'texto'=>'x')) !== null);

echo "Observações do indicador\n";
$cObs = date('Y-m', strtotime('first day of last month'));
$o1 = api(3, 'ind_obs_salvar', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa_id'=>$A, 'texto'=>'7 atendimentos, 1 condução inadequada.'));
api(2, 'ind_obs_salvar', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa_id'=>$A, 'texto'=>'Plano de ação aberto.'));
$lo = api(2, 'ind_obs_lista', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa'=>$A))['obs'];
confere('observações do mês com autor', count($lo) === 2 && in_array('Plano de ação aberto.', array_column($lo, 'texto'), true) && $lo[0]['autor'] !== '—');
$on = (array)api(2, 'ind_lista', array('ano'=>substr($cObs, 0, 4), 'empresa'=>$A))['obs_n'];
confere('lista traz a contagem de observações do mês', ($on[$ip.'|'.$cObs] ?? 0) === 2);
confere('observação vazia barrada', erro(3, 'ind_obs_salvar', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa_id'=>$A, 'texto'=>'')) !== null);
confere('mês futuro barrado', erro(3, 'ind_obs_salvar', array('indicador'=>$ip, 'competencia'=>date('Y-m', strtotime('+2 months')), 'empresa_id'=>$A, 'texto'=>'x')) !== null);
confere('leitor não inclui observação', erro(4, 'ind_obs_salvar', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa_id'=>$A, 'texto'=>'x')) !== null);
confere('membro de outra empresa não inclui', erro(5, 'ind_obs_salvar', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa_id'=>$A, 'texto'=>'x')) !== null);
confere('só o autor ou o gestor apaga', erro(4, 'ind_obs_excluir', array('id'=>$o1['id'])) !== null);
api(3, 'ind_obs_excluir', array('id'=>$o1['id']));
confere('autor apaga a própria', count(api(2, 'ind_obs_lista', array('indicador'=>$ip, 'competencia'=>$cObs, 'empresa'=>$A))['obs']) === 1);

echo "Confirmação do e-mail\n";
$GLOBALS['sgi_emails'] = array();
$ce = api(1, 'usuario_cadastro', array('nome'=>'Rita Confirma', 'email'=>'rita@x.com', 'nivel'=>'n:'.$nid['Usuário'], 'empresas'=>array($A)));
$em = $GLOBALS['sgi_emails'];
confere('cadastro com e-mail manda só as boas-vindas', count($em) === 1 && $em[0]['para'] === 'rita@x.com' && strpos($em[0]['texto'], 'redefinir=') !== false
  && $ce['email_conf'] === null && strpos((string)$ce['boas_vindas'], 'rita@x.com') !== false);
preg_match('/redefinir=([a-f0-9]{48})/', $em[0]['texto'], $mt);
$lu = function() use ($ce){ foreach(api(1, 'acessos_lista')['usuarios'] as $u) if($u['id'] === $ce['id']) return $u; return null; };
confere('começa como não confirmado', $lu()['email_ok'] === false);
$rr = sgi_redefinir_senha($db, array('t'=>$mt[1], 'senha'=>'rita1234', 'senha2'=>'rita1234'));
confere('criar a senha pelas boas-vindas entra e confirma o e-mail', $rr['uid'] === $ce['id'] && $lu()['email_ok'] === true);
$GLOBALS['sgi_emails'] = array();
api(1, 'usuario_cadastro', array('id'=>$ce['id'], 'nome'=>'Rita Confirma', 'email'=>'rita.conf@x.com', 'nivel'=>'n:'.$nid['Usuário'], 'empresas'=>array($A)));
preg_match('/t=([a-f0-9]{48})/', $GLOBALS['sgi_emails'][0]['texto'] ?? '', $mt); $tk = $mt[1] ?? '';
confere('trocar o e-mail de quem já tem senha manda a confirmação', count($GLOBALS['sgi_emails']) === 1 && strpos($GLOBALS['sgi_emails'][0]['texto'], 'action=email_confirmar&t=') !== false);
confere('link errado não confirma', sgi_email_confirmar($db, str_repeat('a', 48))[0] === false);
confere('link certo confirma', sgi_email_confirmar($db, $tk)[0] === true && $lu()['email_ok'] === true);
confere('link não vale duas vezes', sgi_email_confirmar($db, $tk)[0] === false);
$GLOBALS['sgi_emails'] = array();
api(1, 'usuario_cadastro', array('id'=>$ce['id'], 'nome'=>'Rita Confirma', 'email'=>'rita.conf@x.com', 'nivel'=>'n:'.$nid['Usuário'], 'empresas'=>array($A)));
confere('gravar sem mudar o e-mail não manda de novo', count($GLOBALS['sgi_emails']) === 0 && $lu()['email_ok'] === true);
api(1, 'usuario_cadastro', array('id'=>$ce['id'], 'nome'=>'Rita Confirma', 'email'=>'rita.nova@x.com', 'nivel'=>'n:'.$nid['Usuário'], 'empresas'=>array($A)));
confere('trocar o e-mail volta para não confirmado e manda link', $lu()['email_ok'] === false && count($GLOBALS['sgi_emails']) === 1 && $GLOBALS['sgi_emails'][0]['para'] === 'rita.nova@x.com');
confere('pedir de novo logo em seguida é barrado', strpos((string)erro($ce['id'], 'email_reenviar', array()), 'Espere') !== false);
$db->q("UPDATE sgi_usuarios SET email_token_em=? WHERE id=?", array(date('Y-m-d H:i:s', time() - 120), $ce['id']));
confere('a própria pessoa pede o link de novo', strpos(api($ce['id'], 'email_reenviar', array())['msg'], 'rita.nova@x.com') !== false);
confere('outro usuário comum não pede pelos outros', erro(4, 'email_reenviar', array('id'=>$ce['id'])) !== null);
$db->q("UPDATE sgi_usuarios SET email_token_em=? WHERE id=?", array(date('Y-m-d H:i:s', time() - 8*86400), $ce['id']));
preg_match('/t=([a-f0-9]{48})/', end($GLOBALS['sgi_emails'])['texto'], $mt);
confere('link com mais de 7 dias venceu', strpos(sgi_email_confirmar($db, $mt[1])[1], 'venceu') !== false);
$GLOBALS['sgi_emails'] = array();
$db->q("UPDATE sgi_usuarios SET email_token_em=NULL WHERE email_ok IS NULL");
$rp = api(1, 'email_reenviar_pendentes', array());
confere('enviar para todos manda só para quem falta confirmar', $rp['n'] === count($GLOBALS['sgi_emails']) && $rp['n'] >= 1
  && !in_array('rita@x.com', array_column($GLOBALS['sgi_emails'], 'para'), true));
confere('enviar de novo na mesma hora não repete', api(1, 'email_reenviar_pendentes', array())['n'] === 0);
$eu = api($ce['id'], 'eu');
confere('a tela sabe se o meu e-mail falta confirmar', $eu['eu']['email'] === 'rita.nova@x.com' && $eu['eu']['email_ok'] === false);

echo "Esqueci minha senha\n";
$GLOBALS['sgi_emails'] = array();
$rid = $ce['id']; $rus = $db->valor("SELECT username FROM sgi_usuarios WHERE id=?", array($rid));
$db->q("UPDATE sgi_usuarios SET email_ok=NULL WHERE id=?", array($rid));
$r1 = sgi_esqueci_senha($db, array('login'=>'rita.nova@x.com'));
confere('pedido pelo e-mail manda o link', count($GLOBALS['sgi_emails']) === 1 && $GLOBALS['sgi_emails'][0]['para'] === 'rita.nova@x.com'
  && strpos($GLOBALS['sgi_emails'][0]['texto'], '/apps/sgi.html?redefinir=') !== false);
$r2 = sgi_esqueci_senha($db, array('login'=>'ninguem.existe'));
confere('quem não existe recebe a mesma resposta', $r1['msg'] === $r2['msg'] && count($GLOBALS['sgi_emails']) === 1);
sgi_esqueci_senha($db, array('login'=>$rus));
confere('pedir de novo em menos de 1 minuto não manda outro', count($GLOBALS['sgi_emails']) === 1);
preg_match('/redefinir=([a-f0-9]{48})/', $GLOBALS['sgi_emails'][0]['texto'], $mt); $tr = $mt[1];
confere('no banco fica só o hash do link', $db->valor("SELECT senha_token FROM sgi_usuarios WHERE id=?", array($rid)) === hash('sha256', $tr));
confere('link mostra o usuário', sgi_redefinir_info($db, array('t'=>$tr))['usuario'] === $rus);
$er = function($f){ try { $f(); return null; } catch(SgiErro $e){ return $e->getMessage(); } };
confere('link errado é recusado', $er(function() use ($db){ sgi_redefinir_info($db, array('t'=>str_repeat('c', 48))); }) !== null);
confere('senha curta é recusada', $er(function() use ($db, $tr){ sgi_redefinir_senha($db, array('t'=>$tr, 'senha'=>'123', 'senha2'=>'123')); }) !== null);
$rs = sgi_redefinir_senha($db, array('t'=>$tr, 'senha'=>'nova.rita9', 'senha2'=>'nova.rita9'));
confere('senha nova gravada e já entra', $rs['uid'] === $rid && isset(sgi_login($db, array('login'=>$rus, 'senha'=>'nova.rita9'), '1')['uid']));
confere('usar o link confirma o e-mail', api(1, 'acessos_lista')['usuarios'][array_search($rid, array_column(api(1, 'acessos_lista')['usuarios'], 'id'))]['email_ok'] === true);
confere('link não vale duas vezes', $er(function() use ($db, $tr){ sgi_redefinir_senha($db, array('t'=>$tr, 'senha'=>'outra123', 'senha2'=>'outra123')); }) !== null);
$db->q("UPDATE sgi_usuarios SET senha_token_em=NULL WHERE id=?", array($rid));
sgi_esqueci_senha($db, array('login'=>$rus));
preg_match('/redefinir=([a-f0-9]{48})/', end($GLOBALS['sgi_emails'])['texto'], $mt);
$db->q("UPDATE sgi_usuarios SET senha_token_em=? WHERE id=?", array(date('Y-m-d H:i:s', time() - 3700), $rid));
confere('link com mais de 1 hora venceu', strpos((string)$er(function() use ($db, $mt){ sgi_redefinir_info($db, array('t'=>$mt[1])); }), 'venceu') !== false);
$db->q("UPDATE sgi_usuarios SET ativo=0 WHERE id=?", array($rid)); $n0 = count($GLOBALS['sgi_emails']);
$db->q("UPDATE sgi_usuarios SET senha_token_em=NULL WHERE id=?", array($rid));
sgi_esqueci_senha($db, array('login'=>$rus));
confere('conta inativa não recebe link', count($GLOBALS['sgi_emails']) === $n0);
$db->q("UPDATE sgi_usuarios SET ativo=1 WHERE id=?", array($rid));

echo "Segurança\n";
/* Agenda: participante de outra empresa vê e dá ciente, mas não altera. */
$Bx = (int)$db->valor("SELECT id FROM sgi_empresas WHERE id<>? ORDER BY id LIMIT 1", array($A));
$rb = api(1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$Bx, 'titulo'=>'Reunião da outra empresa', 'data_ref'=>date('Y-m-d', strtotime('+5 days')),
  'dados'=>array('tipo'=>'Reunião de equipe', 'pessoas'=>array(5))));
$eu8 = api(8, 'eu')['eu'];
confere('nível com acesso total fica nas empresas marcadas', array_map('intval', $eu8['empresas']) === array($A));
api(1, 'reg_salvar', array('id'=>$rb['id'], 'empresa_id'=>$Bx, 'titulo'=>'Reunião da outra empresa', 'data_ref'=>date('Y-m-d', strtotime('+5 days')),
  'dados'=>array('tipo'=>'Reunião de equipe', 'pessoas'=>array(8))));
$permGA = $db->valor("SELECT permissoes FROM sgi_niveis WHERE id=?", array($nid['Gestor de Área']));
$db->q("UPDATE sgi_niveis SET permissoes=? WHERE id=?", array(json_encode(array_values(array_unique(array_merge(json_decode($permGA, true) ?: array(), array('agd._modulo', 'agd.cadastrar', 'agd.status'))))), $nid['Gestor de Área']));
confere('participante de outra empresa vê a reunião', erro(8, 'reg_detalhe', array('id'=>$rb['id'])) === null);
confere('participante de outra empresa não altera a reunião', erro(8, 'reg_status', array('id'=>$rb['id'], 'para'=>'cancelada', 'obs'=>'x')) !== null
  && erro(8, 'reg_salvar', array('id'=>$rb['id'], 'empresa_id'=>$A, 'titulo'=>'Mudei')) !== null
  && $db->valor("SELECT titulo FROM sgi_reg WHERE id=?", array($rb['id'])) === 'Reunião da outra empresa');
$db->q("UPDATE sgi_niveis SET permissoes=? WHERE id=?", array($permGA, $nid['Gestor de Área']));
/* Avisos do Windows: só serviços de aviso conhecidos. */
$pushErro = function($b){ try { sgi_push_acao($GLOBALS['db'], 2, 'push_assinar', $b); return null; } catch(SgiErro $e){ return $e->getMessage(); } };
confere('aviso para endereço desconhecido é recusado', strpos((string)$pushErro(array('endpoint'=>'https://10.0.0.5/x'.str_repeat('a', 20),
  'keys'=>array('p256dh'=>str_repeat('B', 87), 'auth'=>str_repeat('C', 22)))), 'não conhece') !== false);
sgi_push_tabela($db);
confere('serviços conhecidos passam', sgi_push_host_ok('https://fcm.googleapis.com/fcm/send/abc') && sgi_push_host_ok('https://wns2-bl2p.notify.windows.com/w/?token=1')
  && sgi_push_host_ok('https://updates.push.services.mozilla.com/wpush/v2/x') && !sgi_push_host_ok('https://fcm.googleapis.com.mal.com/x') && !sgi_push_host_ok('https://fcm.googleapis.com:8443/x'));
for($i = 0; $i < 7; $i++) $db->q("INSERT INTO sgi_push_subs (usuario_id, endpoint, p256dh, auth, falhas, criado_em) VALUES (3, ?, 'p', 'a', 0, ?)", array('https://fcm.googleapis.com/fcm/send/v'.$i, date('Y-m-d H:i:s')));
sgi_push_acao($db, 3, 'push_assinar', array('endpoint'=>'https://fcm.googleapis.com/fcm/send/novo'.str_repeat('z', 20), 'keys'=>array('p256dh'=>str_repeat('B', 87), 'auth'=>str_repeat('C', 22))));
confere('no máximo 5 navegadores por pessoa', (int)$db->valor("SELECT COUNT(*) FROM sgi_push_subs WHERE usuario_id=3") === 5); $db->q("DELETE FROM sgi_push_subs");
/* IP atrás do proxy */
$_SERVER['REMOTE_ADDR'] = '10.0.1.7'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 200.10.20.30';
confere('atrás do proxy vale o IP que o proxy viu', sgi_ip_cliente() === '200.10.20.30');
$_SERVER['REMOTE_ADDR'] = '200.1.1.1';
confere('sem proxy o cabeçalho é ignorado', sgi_ip_cliente() === '200.1.1.1');
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);

echo "App de avisos do PC (chave)\n";
$db->q("UPDATE sgi_usuarios SET senha_hash=?, trocar_senha=0, ativo=1 WHERE id=2", array(password_hash('ana.app9', PASSWORD_DEFAULT)));
$er = function($f){ try { $f(); return null; } catch(SgiErro $e){ return $e->getMessage(); } };
confere('app com senha errada não ganha chave', $er(function() use ($db){ sgi_app_entrar($db, array('login'=>'ana', 'senha'=>'errada'), '1'); }) !== null);
$ap = sgi_app_entrar($db, array('login'=>'ana', 'senha'=>'ana.app9', 'aparelho'=>'PC-TESTE'), '1');
confere('app ganha chave de 64 letras', preg_match('/^[0-9a-f]{64}$/', $ap['chave']) && (int)$ap['user']['id'] === 2);
confere('no banco fica só o hash da chave', $db->valor("SELECT hash FROM sgi_app_chaves WHERE usuario_id=2") === hash('sha256', $ap['chave'])
  && $db->valor("SELECT aparelho FROM sgi_app_chaves WHERE usuario_id=2") === 'PC-TESTE');
confere('chave leva ao dono', sgi_app_usuario($db, $ap['chave']) === 2);
confere('chave errada não vale', sgi_app_usuario($db, str_repeat('a', 64)) === 0 && sgi_app_usuario($db, 'x') === 0);
confere('app só lê o painel', sgi_app_pode('painel') && !sgi_app_pode('doc_excluir') && !sgi_app_pode('usuario_salvar'));
$pa = api(sgi_app_usuario($db, $ap['chave']), 'painel');
confere('painel pela chave traz as pendências do sino', isset($pa['minhas']['aprovar'], $pa['minhas']['ciencia'], $pa['minhas']['registros']));
$db->q("UPDATE sgi_usuarios SET ativo=0 WHERE id=2");
confere('conta desativada perde a chave', sgi_app_usuario($db, $ap['chave']) === 0);
$db->q("UPDATE sgi_usuarios SET ativo=1 WHERE id=2");
$ap2 = sgi_app_entrar($db, array('login'=>'ana', 'senha'=>'ana.app9', 'aparelho'=>'PC-2'), '1');
api(2, 'minha_senha', array('atual'=>'ana.app9', 'nova'=>'ana.app10', 'nova2'=>'ana.app10'));
confere('trocar a senha derruba as chaves do app', sgi_app_usuario($db, $ap2['chave']) === 0);
$db->q("UPDATE sgi_usuarios SET senha_hash=? WHERE id=2", array(password_hash('ana.app9', PASSWORD_DEFAULT)));
$db->q("UPDATE sgi_app_chaves SET usado_em=? WHERE usuario_id=2", array(date('Y-m-d H:i:s', time() - 61 * 86400)));
confere('chave parada há mais de 60 dias venceu', sgi_app_usuario($db, $ap['chave']) === 0 && !(int)$db->valor("SELECT COUNT(*) FROM sgi_app_chaves WHERE usuario_id=2"));
$ap = sgi_app_entrar($db, array('login'=>'ana', 'senha'=>'ana.app9'), '1');
sgi_app_sair($db, $ap['chave']);
confere('sair apaga a chave', sgi_app_usuario($db, $ap['chave']) === 0);
$db->q("UPDATE sgi_usuarios SET trocar_senha=1 WHERE id=2");
confere('com senha provisória o app manda criar a senha no navegador', strpos((string)$er(function() use ($db){ sgi_app_entrar($db, array('login'=>'ana', 'senha'=>'ana.app9'), '1'); }), 'navegador') !== false);
$db->q("UPDATE sgi_usuarios SET trocar_senha=0 WHERE id=2");
$te = sgi_app_entrada_criar($db, 2);
confere('link de entrada do app leva ao dono', preg_match('/^[0-9a-f]{48}$/', $te) && sgi_app_entrada_usar($db, $te) === 2);
confere('link de entrada vale uma vez só', sgi_app_entrada_usar($db, $te) === 0 && sgi_app_entrada_usar($db, 'x') === 0);
$te = sgi_app_entrada_criar($db, 2);
$db->q("UPDATE sgi_app_entradas SET expira=?", array(date('Y-m-d H:i:s', time() - 5)));
confere('link de entrada vence em 1 minuto', sgi_app_entrada_usar($db, $te) === 0);
$te = sgi_app_entrada_criar($db, 2); $db->q("UPDATE sgi_usuarios SET ativo=0 WHERE id=2");
confere('conta desativada não entra pelo link', sgi_app_entrada_usar($db, $te) === 0);
$db->q("UPDATE sgi_usuarios SET ativo=1 WHERE id=2");
confere('app pode pedir o link', sgi_app_pode('app_abrir'));

echo "Avisos do Windows (push do navegador)\n";
$GLOBALS['sgi_push_teste'] = array();
$ep = 'https://fcm.googleapis.com/fcm/send/'.str_repeat('a', 40);
$sub = array('endpoint'=>$ep, 'keys'=>array('p256dh'=>str_repeat('B', 87), 'auth'=>str_repeat('C', 22)));
confere('assinatura inválida é recusada', $er(function() use ($db){ sgi_push_acao($db, 2, 'push_assinar', array('endpoint'=>'http://x', 'keys'=>array())); }) !== null);
sgi_push_acao($db, 2, 'push_assinar', $sub);
confere('assinatura gravada', (int)$db->valor("SELECT usuario_id FROM sgi_push_subs WHERE endpoint=?", array($ep)) === 2);
confere('sem pendência nova, nenhum aviso', sgi_push_rodada($db)['enviados'] === 0 && !$GLOBALS['sgi_push_teste']);
$rp = api(1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião do aviso push', 'data_ref'=>date('Y-m-d', strtotime('+6 days')),
  'responsavel_id'=>1, 'dados'=>array('hora_ini'=>'08:00', 'hora_fim'=>'09:00', 'pessoas'=>array(2))));
$rr = sgi_push_rodada($db);
$av = $GLOBALS['sgi_push_teste'];
confere('pendência nova vira um aviso', $rr['enviados'] === 1 && count($av) === 1 && $av[0][0] === $ep
  && strpos($av[0][1]['title'], 'Convite para reunião') === 0 && strpos($av[0][1]['body'], 'Reunião do aviso push') === 0
  && strpos($av[0][1]['body'], 'Data: ') !== false && $av[0][1]['url'] === '/apps/sgi.html');
$GLOBALS['sgi_push_teste'] = array();
confere('o mesmo aviso não sai duas vezes', sgi_push_rodada($db)['enviados'] === 0);
for($i = 1; $i <= 4; $i++) api(1, 'reg_salvar', array('modulo'=>'aud', 'empresa_id'=>$A, 'titulo'=>'Auditoria push '.$i, 'data_ref'=>date('Y-m-d', strtotime('+3 days')), 'responsavel_id'=>2));
sgi_push_rodada($db);
confere('mais de 3 novas viram um resumo', count($GLOBALS['sgi_push_teste']) === 1 && $GLOBALS['sgi_push_teste'][0][1]['title'] === '4 pendências novas no SGI');
confere('rodada pelo sino espera o intervalo', !sgi_push_vez($db, 'painel') && sgi_push_vez($db, 'reg_salvar') && !sgi_push_vez($db, 'doc_lista'));
sgi_push_acao($db, 3, 'push_assinar', $sub);
confere('navegador que troca de pessoa passa a avisar a nova', (int)$db->valor("SELECT COUNT(*) FROM sgi_push_subs WHERE endpoint=?", array($ep)) === 1
  && (int)$db->valor("SELECT usuario_id FROM sgi_push_subs WHERE endpoint=?", array($ep)) === 3);
sgi_push_acao($db, 3, 'push_sair', array('endpoint'=>$ep));
confere('desativar apaga a assinatura', !(int)$db->valor("SELECT COUNT(*) FROM sgi_push_subs"));
unset($GLOBALS['sgi_push_teste']);
if(extension_loaded('openssl')){
  $b64e = function($d){ return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); };
  $b64d = function($x){ return base64_decode(strtr($x, '-_', '+/')); };
  /* O navegador: par de chaves e segredo da assinatura. */
  $ua = openssl_pkey_new(array('curve_name'=>'prime256v1', 'private_key_type'=>OPENSSL_KEYTYPE_EC));
  $ud = openssl_pkey_get_details($ua); $uaPub = "\x04".str_pad($ud['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($ud['ec']['y'], 32, "\0", STR_PAD_LEFT);
  $auth = random_bytes(16); $msg = json_encode(array('title'=>'Aprovar · PQ-0001', 'body'=>'Teste de acentuação ç ã'), JSON_UNESCAPED_UNICODE);
  $body = sgi_push_cifrar($b64e($uaPub), $b64e($auth), $msg);
  /* Decifra como o navegador (RFC 8291). */
  $salt = substr($body, 0, 16); $idlen = ord($body[20]); $asPub = substr($body, 21, $idlen); $ct = substr($body, 21 + $idlen);
  $asKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$asPub), 64, "\n")."-----END PUBLIC KEY-----\n");
  $sh = openssl_pkey_derive($asKey, $ua);
  $hk = function($ikm, $info, $len){ $t = ''; $o = ''; for($i = 1; strlen($o) < $len; $i++){ $t = hash_hmac('sha256', $t.$info.chr($i), $ikm, true); $o .= $t; } return substr($o, 0, $len); };
  $ikm = $hk(hash_hmac('sha256', $sh, $auth, true), "WebPush: info\x00".$uaPub.$asPub, 32);
  $prk = hash_hmac('sha256', $ikm, $salt, true);
  $pt = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', $hk($prk, "Content-Encoding: aes128gcm\x00", 16), OPENSSL_RAW_DATA, $hk($prk, "Content-Encoding: nonce\x00", 12), substr($ct, -16));
  confere('aviso cifrado abre no navegador (RFC 8291)', $pt === $msg."\x02");
  /* Assinatura VAPID confere com a chave pública. */
  $vk = openssl_pkey_new(array('curve_name'=>'prime256v1', 'private_key_type'=>OPENSSL_KEYTYPE_EC));
  $vd = openssl_pkey_get_details($vk);
  $vv = array('public'=>$b64e("\x04".str_pad($vd['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($vd['ec']['y'], 32, "\0", STR_PAD_LEFT)),
    'private'=>$b64e(str_pad($vd['ec']['d'], 32, "\0", STR_PAD_LEFT)), 'subject'=>'mailto:teste@exemplo.com');
  $jwt = sgi_push_jwt('https://push.exemplo.com', $vv);
  list($h, $c, $sg) = explode('.', $jwt); $raw = $b64d($sg);
  $int = function($x){ $x = ltrim($x, "\x00"); if(ord($x[0]) > 127) $x = "\x00".$x; return "\x02".chr(strlen($x)).$x; };
  $der = $int(substr($raw, 0, 32)).$int(substr($raw, 32)); $der = "\x30".chr(strlen($der)).$der;
  confere('assinatura VAPID confere', strlen($raw) === 64 && openssl_verify($h.'.'.$c, $der, $vd['key'], OPENSSL_ALGO_SHA256) === 1
    && json_decode($b64d($c), true)['aud'] === 'https://push.exemplo.com');
} else echo "  (sem openssl: criptografia do push não testada)\n";

echo "Avisos por e-mail: Documentos\n";
$db->q("UPDATE sgi_usuarios SET email_ok=NULL");
$db->q("UPDATE sgi_usuarios SET email='nove@x.com', email_ok=? WHERE id=9", array(sgi_agora()));
$db->q("UPDATE sgi_usuarios SET email='sete@x.com' WHERE id=7");
$db->q("DELETE FROM sgi_avisos_env"); $db->q("DELETE FROM sgi_email_fila");
sgi_avisos_docs($db);
$GLOBALS['sgi_emails'] = array();
$para = function($e){ return array_values(array_filter($GLOBALS['sgi_emails'], function($x) use ($e){ return $x['para'] === $e; })); };
$fa = api(8, 'doc_salvar', array('codigo'=>'PO-AVI-001', 'titulo'=>'Aviso por e-mail', 'elaborador_id'=>9, 'consensadores'=>array(7), 'aprovador_id'=>8) + $base)['id'];
$r1 = sgi_avisos_docs($db); $e9 = $para('nove@x.com');
confere('pendência nova vai por e-mail', count($e9) === 1 && strpos($e9[0]['texto'], 'PO-AVI-001') !== false && strpos($e9[0]['assunto'], 'nova') !== false);
confere('assunto diz a tarefa e o documento (e-mails não se juntam numa conversa)', $e9[0]['assunto'] === 'SGI: nova pendência — Elaborar · PO-AVI-001');
confere('e-mail traz o botão para o SGI e a logo', strpos($e9[0]['html'], '/apps/sgi.html') !== false && strpos($e9[0]['html'], 'cid:logo') !== false);
confere('e-mail não confirmado não recebe', count($para('sete@x.com')) === 0);
sgi_avisos_docs($db);
confere('a mesma pendência não é avisada de novo', count($para('nove@x.com')) === 1);
$db->q("UPDATE sgi_documentos SET etapa_prazo=? WHERE id=?", array(date('Y-m-d', strtotime('+2 days')), $fa));
sgi_avisos_docs($db); $e9 = $para('nove@x.com');
confere('perto do prazo sai o aviso de vencendo', count($e9) === 2 && strpos($e9[1]['assunto'], 'vencendo') !== false && strpos($e9[1]['texto'], 'PO-AVI-001') !== false);
sgi_avisos_docs($db);
confere('aviso de vencendo sai uma vez só', count($para('nove@x.com')) === 2);
$db->q("UPDATE sgi_documentos SET etapa_prazo=? WHERE id=?", array(date('Y-m-d', strtotime('-1 day')), $fa));
sgi_avisos_docs($db); $e9 = $para('nove@x.com');
confere('passou do prazo sai o aviso de vencida', count($e9) === 3 && strpos($e9[2]['assunto'], 'vencida') !== false && strpos($e9[2]['texto'], 'venceu em') !== false);
sgi_avisos_docs($db);
confere('aviso de vencida sai uma vez só', count($para('nove@x.com')) === 3);
$fb = api(8, 'doc_salvar', array('codigo'=>'PO-AVI-002', 'titulo'=>'Já nasce vencendo', 'elaborador_id'=>9, 'aprovador_id'=>8) + $base)['id'];
$db->q("UPDATE sgi_documentos SET etapa_prazo=? WHERE id=?", array(date('Y-m-d', strtotime('+1 day')), $fb));
sgi_avisos_docs($db); $e9 = $para('nove@x.com');
confere('criada perto do prazo vai direto como vencendo', count($e9) === 4 && strpos($e9[3]['texto'], 'PO-AVI-002') !== false && strpos($e9[3]['assunto'], 'vencendo') !== false);
$db->q("UPDATE sgi_usuarios SET email_ok=? WHERE id=7", array(sgi_agora()));
sgi_avisos_docs($db);
confere('quem confirma o e-mail depois passa a receber', count($para('sete@x.com')) === 0 || strpos($para('sete@x.com')[0]['assunto'], 'SGI') === 0);
$db->q("UPDATE sgi_usuarios SET email_ok=NULL WHERE id=7");

echo "Fila de e-mails\n";
$GLOBALS['sgi_emails'] = array(); $GLOBALS['sgi_email_falhar'] = true;
api(8, 'doc_salvar', array('codigo'=>'PO-AVI-003', 'titulo'=>'Servidor fora do ar', 'elaborador_id'=>9, 'aprovador_id'=>8) + $base);
sgi_avisos_docs($db);
$fl = $db->linha("SELECT * FROM sgi_email_fila WHERE para='nove@x.com' ORDER BY id DESC");
confere('falhou: fica na fila para tentar de novo', $fl['status'] === 'pendente' && (int)$fl['tentativas'] === 1 && $fl['erro'] !== null && $fl['proximo_em'] > sgi_agora());
sgi_avisos_docs($db); sgi_email_fila_rodar($db);
confere('não duplica nem tenta antes da hora', (int)$db->valor("SELECT COUNT(*) FROM sgi_email_fila WHERE para='nove@x.com' AND status='pendente'") === 1
  && (int)$db->valor("SELECT tentativas FROM sgi_email_fila WHERE id=?", array($fl['id'])) === 1);
$GLOBALS['sgi_email_falhar'] = false;
$db->q("UPDATE sgi_email_fila SET proximo_em=? WHERE id=?", array(date('Y-m-d H:i:s', time() - 1), $fl['id']));
$rf = sgi_email_fila_rodar($db);
confere('na nova tentativa o e-mail sai', $rf['enviados'] === 1 && $db->valor("SELECT status FROM sgi_email_fila WHERE id=?", array($fl['id'])) === 'enviado'
  && strpos($para('nove@x.com')[0]['texto'], 'PO-AVI-003') !== false);
$GLOBALS['sgi_email_falhar'] = true;
$fid = sgi_email_fila_add($db, 'nove@x.com', 'teste', 'x', '<p>x</p>');
for($i = 0; $i < 20; $i++){ $db->q("UPDATE sgi_email_fila SET proximo_em=? WHERE id=?", array(date('Y-m-d H:i:s', time() - 1), $fid)); sgi_email_fila_rodar($db); }
confere('depois de muitas tentativas fica como falhou, com o motivo', $db->valor("SELECT status FROM sgi_email_fila WHERE id=?", array($fid)) === 'falhou'
  && (int)$db->valor("SELECT tentativas FROM sgi_email_fila WHERE id=?", array($fid)) === 15);
$GLOBALS['sgi_email_falhar'] = false;
$ef = api(1, 'email_fila');
confere('administrador vê o que falhou', ($ef['contagem']['falhou'] ?? 0) >= 1 && in_array($fid, array_map('intval', array_column($ef['problemas'], 'id')), true));
confere('só administrador vê a fila', erro(8, 'email_fila') !== null);

echo "Documento publicado: aviso aos envolvidos\n";
$db->q("UPDATE sgi_usuarios SET email_ok=? WHERE id IN (7, 8)", array(sgi_agora()));
$db->q("UPDATE sgi_usuarios SET email='oito@x.com' WHERE id=8");
$db->q("DELETE FROM sgi_email_fila"); $GLOBALS['sgi_emails'] = array();
$np = sgi_doc_aviso_publicado($db, $fa, array('versao'=>1, 'enviado_por'=>9), sgi_eu($db, 8));
$fp = $db->q("SELECT para, assunto, texto, status FROM sgi_email_fila ORDER BY para");
confere('publicado: avisa elaborador e consensador, não quem aprovou', $np === 2 && array_column($fp, 'para') === array('nove@x.com', 'sete@x.com'));
confere('publicado: assunto e texto dizem o documento e o papel', strpos($fp[0]['assunto'], 'documento publicado') !== false && strpos($fp[0]['assunto'], 'PO-AVI-001 rev. 1') !== false
  && strpos($fp[0]['texto'], 'elaborou') !== false && strpos($fp[1]['texto'], 'deu consenso') !== false);
confere('publicado: vai pela fila, sem segurar a tela', $fp[0]['status'] === 'pendente' && count($GLOBALS['sgi_emails']) === 0);
$db->q("UPDATE sgi_usuarios SET email_ok=NULL WHERE id IN (7, 8)"); $db->q("DELETE FROM sgi_email_fila");

echo "Documento: avisos a cada volta do fluxo\n";
$db->q("UPDATE sgi_usuarios SET email_ok=? WHERE id IN (7, 8)", array(sgi_agora()));
$db->q("UPDATE sgi_usuarios SET email='tres@x.com', email_ok=? WHERE id=3", array(sgi_agora()));
$db->q("DELETE FROM sgi_email_fila"); $GLOBALS['sgi_emails'] = array();
$fc = api(8, 'doc_salvar', array('codigo'=>'PO-AVI-010', 'titulo'=>'Manual de avisos por e-mail', 'elaborador_id'=>9, 'consensadores'=>array(7), 'aprovador_id'=>8, 'exige_ciencia'=>1) + $base)['id'];
$tem = function($e, $txt){ foreach($GLOBALS['sgi_emails'] as $x) if($x['para'] === $e && strpos($x['texto'], $txt) !== false) return true; return false; };
$qtos = function($e, $txt){ $n = 0; foreach($GLOBALS['sgi_emails'] as $x) if($x['para'] === $e && strpos($x['texto'], $txt) !== false) $n++; return $n; };
sgi_avisos_docs($db);
confere('fluxo: elaborador recebe a tarefa de elaborar', $tem('nove@x.com', 'PO-AVI-010'));
api(9, 'doc_versao_enviar', array('documento_id'=>$fc, 'alteracao'=>'Emissão'), arquivo('fc.pdf'));
sgi_avisos_docs($db);
confere('fluxo: consensador recebe o pedido de consenso', $tem('sete@x.com', 'Dar consenso · PO-AVI-010'));
$vc = api(8, 'doc_detalhe', array('id'=>$fc))['versoes'][0];
api(7, 'doc_consenso', array('id'=>$vc['id'], 'texto'=>'Falta o item 4.2 sobre treinamento'));
$GLOBALS['sgi_emails'] = array(); sgi_avisos_docs($db);
confere('fluxo: devolvida no consenso, o elaborador é avisado de novo', $tem('nove@x.com', 'Elaborar de novo (revisão devolvida) · PO-AVI-010'));
confere('fluxo: o aviso traz o motivo da devolução', $tem('nove@x.com', 'Motivo: Falta o item 4.2 sobre treinamento'));
sgi_avisos_docs($db);
confere('fluxo: a devolução é avisada uma vez só', $qtos('nove@x.com', 'PO-AVI-010') === 1);
api(9, 'doc_versao_enviar', array('documento_id'=>$fc, 'alteracao'=>'Item 4.2'), arquivo('fc2.pdf'));
$vc = api(8, 'doc_detalhe', array('id'=>$fc))['versoes'][0];
api(7, 'doc_consenso', array('id'=>$vc['id'], 'aceitar'=>1));
$GLOBALS['sgi_emails'] = array(); sgi_avisos_docs($db);
confere('fluxo: consenso completo, o aprovador é avisado', $tem('oito@x.com', 'Aprovar · PO-AVI-010'));
api(8, 'doc_versao_decidir', array('id'=>$vc['id'], 'parecer'=>'Ajustar a tabela de responsabilidades'));
$GLOBALS['sgi_emails'] = array(); sgi_avisos_docs($db);
confere('fluxo: reprovada pelo aprovador, o elaborador é avisado com o motivo', $tem('nove@x.com', 'Elaborar de novo')
  && $tem('nove@x.com', 'Motivo: Ajustar a tabela de responsabilidades'));
api(9, 'doc_versao_enviar', array('documento_id'=>$fc, 'alteracao'=>'Tabela'), arquivo('fc3.pdf'));
$vc = api(8, 'doc_detalhe', array('id'=>$fc))['versoes'][0];
api(7, 'doc_consenso', array('id'=>$vc['id'], 'aceitar'=>1));
$db->q("DELETE FROM sgi_email_fila"); $GLOBALS['sgi_emails'] = array();
api(8, 'doc_versao_decidir', array('id'=>$vc['id'], 'aprovar'=>1));
$fp = array_column($db->q("SELECT para FROM sgi_email_fila WHERE assunto LIKE '%PO-AVI-010%' ORDER BY para"), 'para');
confere('publicado: vai para todos que enxergam o documento, não só os envolvidos', in_array('tres@x.com', $fp, true)
  && in_array('nove@x.com', $fp, true) && in_array('sete@x.com', $fp, true) && !in_array('oito@x.com', $fp, true));
$t3 = $db->valor("SELECT texto FROM sgi_email_fila WHERE para='tres@x.com' AND assunto LIKE '%PO-AVI-010%'");
confere('publicado: quem não participou recebe o convite para ler e dar ciência', strpos($t3, 'Leia a nova revisão') !== false && strpos($t3, 'Dar ciência') !== false);
sgi_email_fila_rodar($db, 0, true); $GLOBALS['sgi_emails'] = array(); sgi_avisos_docs($db);
confere('publicado: não chega um segundo e-mail de ciência', !$tem('tres@x.com', 'PO-AVI-010') && !$tem('nove@x.com', 'PO-AVI-010'));
$db->q("UPDATE sgi_usuarios SET email_ok=NULL WHERE id IN (3, 7, 8)"); $db->q("DELETE FROM sgi_email_fila");

echo "Avisos por e-mail: Agenda\n";
$db->q("UPDATE sgi_usuarios SET email='tres@x.com', email_ok=? WHERE id=3", array(sgi_agora()));
$db->q("UPDATE sgi_usuarios SET email='dois@x.com', email_ok=? WHERE id=2", array(sgi_agora()));
sgi_avisos_agd($db); $GLOBALS['sgi_emails'] = array();
$dR = date('Y-m-d', strtotime('+60 days'));
$ra = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Análise crítica 2027', 'data_ref'=>$dR, 'responsavel_id'=>2,
  'dados'=>array('tipo'=>'Reunião de análise crítica', 'hora_ini'=>'14:00', 'hora_fim'=>'16:00', 'local'=>'Sala Angelo Gulin', 'pessoas'=>array(3), 'pauta'=>"Indicadores\nAuditorias")))['id'];
sgi_avisos_agd($db); $e3 = $para('tres@x.com');
confere('convite vai para o participante', count($e3) === 1 && strpos($e3[0]['assunto'], 'Convite: Análise crítica 2027') === 0);
confere('convite traz todos os dados', strpos($e3[0]['texto'], '14:00 às 16:00') !== false && strpos($e3[0]['texto'], 'Sala Angelo Gulin') !== false
  && strpos($e3[0]['texto'], 'Auditorias') !== false && strpos($e3[0]['texto'], 'Reunião de análise crítica') !== false);
$ics = $e3[0]['anexos'][0]['conteudo'] ?? '';
confere('vai o arquivo .ics para o Outlook', strpos($ics, 'BEGIN:VEVENT') !== false && strpos($ics, 'DTSTART;TZID=America/Sao_Paulo:'.str_replace('-', '', $dR).'T140000') !== false
  && strpos($ics, 'LOCATION:Sala Angelo Gulin') !== false && strpos($ics, 'METHOD:PUBLISH') !== false);
confere('linhas do .ics com até 75 caracteres', max(array_map('strlen', explode("\r\n", $ics))) <= 75);
confere('botão Adicionar ao Outlook', strpos($e3[0]['html'], 'Adicionar ao meu Outlook') !== false && strpos($e3[0]['html'], 'action=agd_ics') !== false);
preg_match('/action=agd_ics&amp;r=([0-9-]+)&amp;s=([a-f0-9]+)/', $e3[0]['html'], $mi);
$ab = sgi_agd_ics_link_abrir($db, array('r'=>$mi[1] ?? '', 's'=>$mi[2] ?? ''));
confere('link do botão baixa o .ics', $ab && strpos($ab[1], 'Análise crítica 2027') !== false);
confere('link com assinatura errada não abre', sgi_agd_ics_link_abrir($db, array('r'=>$mi[1] ?? '', 's'=>str_repeat('0', 32))) === null);
confere('responsável também recebe para pôr no calendário', count($para('dois@x.com')) === 1);
sgi_avisos_agd($db);
confere('convite não repete', count($para('tres@x.com')) === 1);
api(2, 'reg_salvar', array('id'=>$ra, 'modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Análise crítica 2027', 'data_ref'=>$dR, 'responsavel_id'=>2,
  'dados'=>array('tipo'=>'Reunião de análise crítica', 'hora_ini'=>'15:00', 'hora_fim'=>'17:00', 'local'=>'Sala Angelo Gulin', 'pessoas'=>array(3))));
sgi_avisos_agd($db); $e3 = $para('tres@x.com');
confere('mudou o horário: avisa de novo', count($e3) === 2 && strpos($e3[1]['assunto'], 'Reunião alterada') === 0 && strpos($e3[1]['anexos'][0]['conteudo'], 'T150000') !== false
  && strpos($e3[1]['anexos'][0]['conteudo'], 'SEQUENCE:1') !== false);
api(2, 'reg_status', array('id'=>$ra, 'para'=>'cancelada', 'obs'=>'Diretoria viajando'));
sgi_avisos_agd($db); $e3 = $para('tres@x.com');
confere('cancelada: avisa e manda o cancelamento para o Outlook', count($e3) === 3 && strpos($e3[2]['assunto'], 'Reunião cancelada') === 0
  && strpos($e3[2]['anexos'][0]['conteudo'], 'METHOD:CANCEL') !== false);
sgi_avisos_agd($db);
confere('cancelamento sai uma vez só', count($para('tres@x.com')) === 3);
api(2, 'reg_status', array('id'=>$ra, 'para'=>'agendada'));
sgi_avisos_agd($db); $e3 = $para('tres@x.com');
confere('remarcada: avisa de novo', count($e3) === 4 && strpos($e3[3]['assunto'], 'Reunião alterada') === 0);
sgi_avisos_agd($db);
confere('remarcada sai uma vez só', count($para('tres@x.com')) === 4);
$GLOBALS['sgi_emails'] = array();
api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião semanal', 'data_ref'=>$dR, 'responsavel_id'=>2,
  'repetir'=>'mensal', 'repetir_ate'=>date('Y-m-d', strtotime($dR.' +2 months')), 'dados'=>array('hora_ini'=>'08:00', 'local'=>'Sala João Gulin', 'pessoas'=>array(3))));
sgi_avisos_agd($db); $e3 = $para('tres@x.com');
confere('reunião repetida: um e-mail com as 3 datas', count($e3) === 1 && substr_count($e3[0]['anexos'][0]['conteudo'], 'BEGIN:VEVENT') === 3);
echo "Avisos por e-mail: ações de não conformidade\n";
$db->q("UPDATE sgi_usuarios SET email_ok=NULL WHERE id NOT IN (3)");
$db->q("UPDATE sgi_usuarios SET email='tres@x.com', email_ok=? WHERE id=3", array(sgi_agora()));
$db->q("UPDATE sgi_usuarios SET email='dois@x.com', email_ok=? WHERE id=2", array(sgi_agora()));
sgi_avisos_oc($db); $GLOBALS['sgi_emails'] = array();
$ncAv = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Reunião de análise crítica não feita', 'descricao'=>'Sem reunião desde junho.',
  'origem'=>'Processo interno', 'gravidade'=>'alta', 'data_fato'=>date('Y-m-d'), 'responsavel_id'=>2, 'ignorar_parecido'=>1));
$rOc = sgi_avisos_oc($db); $e2 = $para('dois@x.com');
confere('responsável pela RNC recebe e-mail', count($e2) === 1 && strpos($e2[0]['texto'], $ncAv['numero']) !== false && strpos($e2[0]['texto'], 'você é o responsável') !== false);
confere('e-mail diz que é de não conformidade', strpos($e2[0]['html'], 'Não conformidades e ações') !== false);
api(2, 'oc_status', array('id'=>$ncAv['id'], 'para'=>'analise'));
api(2, 'oc_analise', array('id'=>$ncAv['id'], 'causa_metodo'=>'5porques', 'causa_dados'=>array('porques'=>array('Diretor fora')), 'causa_raiz'=>'Diretor fora'));
api(2, 'oc_status', array('id'=>$ncAv['id'], 'para'=>'acao'));
$GLOBALS['sgi_emails'] = array();
$acAv = api(2, 'acao_salvar', array('ocorrencia_id'=>$ncAv['id'], 'tipo'=>'corretiva', 'descricao'=>'Definir substituto para a análise crítica',
  'responsavel_id'=>3, 'prazo'=>date('Y-m-d', strtotime('+20 days'))))['id'];
sgi_avisos_oc($db); $e3 = $para('tres@x.com');
confere('ação nova: o responsável recebe e-mail na hora da rodada', count($e3) === 1 && strpos($e3[0]['texto'], 'Definir substituto') !== false
  && strpos($e3[0]['assunto'], $ncAv['numero']) !== false);
confere('quem criou a ação (e não é responsável dela) não recebe aviso da ação', count(array_filter($para('dois@x.com'), function($x){ return strpos($x['texto'], 'Definir substituto') !== false; })) === 0);
sgi_avisos_oc($db);
confere('a mesma ação não é avisada de novo', count($para('tres@x.com')) === 1);
$db->q("UPDATE sgi_acoes SET prazo=? WHERE id=?", array(date('Y-m-d', strtotime('-1 day')), $acAv));
sgi_avisos_oc($db); $e3 = $para('tres@x.com');
confere('ação vencida: novo e-mail dizendo que venceu', count($e3) === 2 && strpos($e3[1]['assunto'], 'vencida') !== false);
$ac2 = api(2, 'acao_salvar', array('ocorrencia_id'=>$ncAv['id'], 'tipo'=>'preventiva', 'descricao'=>'Agenda fixa da análise crítica',
  'responsavel_id'=>2, 'corresponsaveis'=>array(3), 'prazo'=>date('Y-m-d', strtotime('+20 days'))))['id'];
sgi_avisos_oc($db);
confere('corresponsável também recebe', count(array_filter($para('tres@x.com'), function($x){ return strpos($x['texto'], 'Agenda fixa') !== false; })) === 1);
confere('quem não confirmou o e-mail não recebe', count($para('quatro@x.com')) === 0);
$db->q("DELETE FROM sgi_email_fila"); $GLOBALS['sgi_emails'] = array();
/* ── Novidades do sistema ── */
echo "\nNovidades do sistema\n";
$GLOBALS['sgi_emails'] = array();
confere('só o administrador publica novidade', erro(2, 'novidade_salvar', array('titulo'=>'Teste', 'texto'=>'x')) !== null);
confere('novidade sem título não grava', erro(1, 'novidade_salvar', array('titulo'=>'', 'texto'=>'x')) !== null);
confere('novidade sem texto não grava', erro(1, 'novidade_salvar', array('titulo'=>'Título', 'texto'=>'  ')) !== null);
$nv = api(1, 'novidade_salvar', array('titulo'=>'Auditoria pelo SGI', 'texto'=>"Agora dá para realizar.\nVeja <b>já</b>", 'email'=>1));
$filaNov = $db->q("SELECT * FROM sgi_email_fila WHERE canal='novidades'");
confere('e-mail da novidade vai para a fila, pelo canal de novidades', $nv['emails'] >= 2 && count($filaNov) === $nv['emails']
  && in_array('tres@x.com', array_column($filaNov, 'para'), true));
confere('envio em massa não sai na hora (vai aos poucos)', count(array_filter($filaNov, function($x){ return $x['status'] !== 'pendente'; })) === 0);
$fn3 = array_values(array_filter($filaNov, function($x){ return $x['para'] === 'tres@x.com'; }))[0];
confere('e-mail da novidade escapa o texto e tem o título', strpos($fn3['html'], '&lt;b&gt;já&lt;/b&gt;') !== false && strpos($fn3['assunto'], 'Auditoria pelo SGI') !== false);
sgi_email_fila_rodar($db);
confere('a fila manda a novidade', (int)$db->valor("SELECT COUNT(*) FROM sgi_email_fila WHERE canal='novidades' AND status='enviado'") === $nv['emails']);
$l3 = api(3, 'novidades_lista');
confere('quem ainda não viu tem novidade nova', $l3['novidades'][0]['id'] === $nv['id'] && $nv['id'] > $l3['vista'] && !$l3['pode']);
confere('novidade sem módulo fica em Geral', $l3['novidades'][0]['modulo'] === 'geral' && isset($l3['modulos']['aud']));
api(3, 'novidade_vista');
$l3 = api(3, 'novidades_lista');
confere('depois de ver, não conta mais como nova', $l3['vista'] >= $nv['id']);
/* Lista do que já foi feito, separada por módulo. */
$ini = $db->q("SELECT modulo, COUNT(*) n FROM sgi_novidades WHERE por IS NULL GROUP BY modulo");
$iniM = array_column($ini, 'n', 'modulo');
confere('aba já vem com o que foi feito, em cada módulo', array_sum($iniM) >= 25 && !empty($iniM['geral']) && !empty($iniM['doc']) && !empty($iniM['aud']) && !empty($iniM['agd']));
confere('lista inicial entra uma vez só', (function() use ($db){ $n = (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades"); sgi_estrutura($db); return (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades") === $n; })());
confere('módulo inválido é barrado', erro(1, 'novidade_salvar', array('titulo'=>'Xyz', 'texto'=>'x', 'modulo'=>'nada')) !== null);
$nvA = api(1, 'novidade_salvar', array('titulo'=>'Só de auditoria', 'texto'=>'x', 'modulo'=>'aud'));
$db->q("UPDATE sgi_novidades SET modulo='aud' WHERE id=?", array($nvA['id']));
$vemAud = function($uid) use ($nvA){ return (bool)array_filter(api($uid, 'novidades_lista')['novidades'], function($n) use ($nvA){ return $n['id'] === $nvA['id']; }); };
$semAud = null;
foreach(array(2, 3, 4, 5, 7, 8, 9, 10) as $u_) { try { $m_ = sgi_eu($db, $u_); } catch(Throwable $e){ continue; } if($m_['papel'] && !sgi_pode_modulo($m_, 'aud')){ $semAud = $u_; break; } }
if($semAud) confere('novidade de módulo que a pessoa não tem não aparece', !$vemAud($semAud));
confere('administrador vê a novidade do módulo', $vemAud(1));
api(1, 'novidade_excluir', array('id'=>$nvA['id']));
confere('quem publicou já viu', api(1, 'novidades_lista')['vista'] >= $nv['id']);
$emp3 = sgi_eu($db, 3)['empresas']; $fora = array_values(array_diff(array($A, $B), $emp3));
if($fora){
  $nvB = api(1, 'novidade_salvar', array('titulo'=>'Só da outra empresa', 'texto'=>'x', 'empresas'=>array($fora[0]), 'email'=>1));
  confere('novidade de outra empresa não aparece', count(array_filter(api(3, 'novidades_lista')['novidades'], function($n) use ($nvB){ return $n['id'] === $nvB['id']; })) === 0);
  confere('nem vai por e-mail para quem não é da empresa', !$db->valor("SELECT 1 FROM sgi_email_fila WHERE canal='novidades' AND para='tres@x.com' AND assunto LIKE '%outra empresa%'"));
}
$nvS = api(1, 'novidade_salvar', array('titulo'=>'Sem e-mail', 'texto'=>'Só na tela'));
confere('novidade sem e-mail não entra na fila', $nvS['emails'] === 0);
confere('só o administrador exclui', erro(2, 'novidade_excluir', array('id'=>$nvS['id'])) !== null);
api(1, 'novidade_excluir', array('id'=>$nvS['id']));
confere('novidade excluída some', !$db->valor("SELECT 1 FROM sgi_novidades WHERE id=?", array($nvS['id'])));
/* Novidade com imagens (prints) */
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$img = function($nome, $bin) use ($png){ $t = tempnam(sys_get_temp_dir(), 'sgi'); file_put_contents($t, $bin); return array('name'=>$nome, 'tmp_name'=>$t, 'size'=>strlen($bin), 'error'=>0); };
$varias = function($l){ $f = array('name'=>array(), 'tmp_name'=>array(), 'size'=>array(), 'error'=>array());
  foreach($l as $x) foreach($x as $k=>$v) $f[$k][] = $v; return array('imagens'=>$f); };
confere('imagem falsa é recusada', erro(1, 'novidade_salvar', array('titulo'=>'Com print', 'texto'=>'x'), $varias(array($img('print.png', 'não é imagem')))) !== null);
confere('tipo que não é imagem é recusado', erro(1, 'novidade_salvar', array('titulo'=>'Com print', 'texto'=>'x'), $varias(array($img('a.pdf', '%PDF-1.4')))) !== null);
confere('no máximo 4 imagens', erro(1, 'novidade_salvar', array('titulo'=>'Com print', 'texto'=>'x'),
  $varias(array($img('1.png', $png), $img('2.png', $png), $img('3.png', $png), $img('4.png', $png), $img('5.png', $png)))) !== null);
$db->q("UPDATE sgi_usuarios SET email_ok=? WHERE id=3", array(sgi_agora())); $db->q("DELETE FROM sgi_email_fila");
$nvI = api(1, 'novidade_salvar', array('titulo'=>'Etapas verdes', 'texto'=>'Veja o print', 'email'=>'1', 'empresas'=>'[]'),
  $varias(array($img('etapas.png', $png), $img('visor.png', $png))));
$lI = array_values(array_filter(api(3, 'novidades_lista')['novidades'], function($n) use ($nvI){ return $n['id'] === $nvI['id']; }))[0];
confere('novidade guarda as imagens e a lista diz quantas', $lI['imagens'] === 2);
$_GET['i'] = 1; $fI = sgi_arquivo_permitido($db, 3, 'novidade', $nvI['id']);
confere('quem vê a novidade abre a imagem', $fI['nome_original'] === 'visor.png' && $fI['mime'] === 'image/png' && is_file(SGI_PASTA.'/'.$fI['arquivo']));
/* Versões leves: um print real (2416 px, 411 KB) vira mini e grande em WebP/JPEG. */
$pngG = file_get_contents(__DIR__.'/../img/novidades/2026-12-21-nc-1-5w2h.png');
$nvL = api(1, 'novidade_salvar', array('titulo'=>'Print grande', 'texto'=>'x'), $varias(array($img('grande.png', $pngG))));
$imL = sgi_novidade_imagens($db->linha("SELECT imagens FROM sgi_novidades WHERE id=?", array($nvL['id'])))[0];
$_GET['i'] = 0; $_GET['m'] = 1; $fM = sgi_arquivo_permitido($db, 3, 'novidade', $nvL['id']); unset($_GET['m']);
$fG = sgi_arquivo_permitido($db, 3, 'novidade', $nvL['id']); unset($_GET['i']);
$tamM = filesize(SGI_PASTA.'/'.$fM['arquivo']); $tamO = filesize(SGI_PASTA.'/'.$imL['arquivo']);
confere('print vira versão pequena leve para a tela', in_array($fM['mime'], array('image/webp', 'image/jpeg'), true) && $tamM < $tamO / 2
  && getimagesize(SGI_PASTA.'/'.$fM['arquivo'])[0] === 1100);
confere('ao clicar vem a versão grande leve (até 1800 px)', $fG['arquivo'] === ($imL['grande'] ?? '') && getimagesize(SGI_PASTA.'/'.$fG['arquivo'])[0] === 1800);
confere('o original continua para o e-mail', $imL['mime'] === 'image/png' && is_file(SGI_PASTA.'/'.$imL['arquivo']));
api(1, 'novidade_excluir', array('id'=>$nvL['id']));
confere('excluir a novidade apaga também as versões leves', !is_file(SGI_PASTA.'/'.$imL['mini']) && !is_file(SGI_PASTA.'/'.$imL['arquivo']));

$_GET['i'] = 7;
confere('imagem que não existe dá erro', (function() use ($db, $nvI){ try { sgi_arquivo_permitido($db, 3, 'novidade', $nvI['id']); return false; } catch(SgiErro $e){ return true; } })());
unset($_GET['i']);
$fI3 = $db->linha("SELECT html, anexos FROM sgi_email_fila WHERE para='tres@x.com' AND canal='novidades'");
$anI = json_decode($fI3['anexos'], true);
confere('e-mail da novidade leva os prints embutidos', substr_count($fI3['html'], 'src="cid:nov'.$nvI['id'].'img') === 2 && count($anI) === 2
  && $anI[0]['cid'] === 'nov'.$nvI['id'].'img0' && $anI[1]['nome'] === 'visor.png');
$arqI = $fI['arquivo'];
api(1, 'novidade_excluir', array('id'=>$nvI['id']));
confere('excluir a novidade apaga as imagens', !is_file(SGI_PASTA.'/'.$arqI));
$db->q("DELETE FROM sgi_email_fila");
/* Rascunho: a novidade das melhorias de 16/12 já vem pronta, com os prints */
$rasc = $db->linha("SELECT * FROM sgi_novidades WHERE status='rascunho' AND titulo LIKE 'Documentos: avisos%'");
confere('só um rascunho de 16/12 (o da versão nova)', (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE titulo LIKE 'Documentos: avisos%'") === 1);
confere('novidade de 16/12 entra como rascunho com os 4 prints, citados no texto', $rasc && count(sgi_novidade_imagens($rasc)) === 4
  && strpos($rasc['texto'], '[imagem 4]') !== false
  && is_file(SGI_PASTA.'/'.sgi_novidade_imagens($rasc)[0]['arquivo']));
$rNc = $db->linha("SELECT * FROM sgi_novidades WHERE status='rascunho' AND modulo='nc'");
confere('um só rascunho de Não conformidades', (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE titulo LIKE 'Não conformidades: tela por fase%'") === 1);
confere('rascunho da novidade de Não conformidades, com os 8 prints', $rNc && count(sgi_novidade_imagens($rNc)) === 8
  && strpos($rNc['texto'], '[imagem 8]') !== false && strpos($rNc['titulo'], 'Não conformidades') === 0);
/* Produção: a primeira novidade de NC já tinha sido publicada. A migração 36
   cria só o rascunho das melhorias novas (uma vez). */
$db->q("UPDATE sgi_novidades SET status=NULL WHERE id=?", array((int)$rNc['id']));
$db->q("DELETE FROM sgi_config WHERE chave='novidade_rascunho_20261218nc'");
$db->q("UPDATE sgi_config SET valor='35' WHERE chave='schema'");
sgi_estrutura($db);
$rAt = $db->linha("SELECT * FROM sgi_novidades WHERE status='rascunho' AND modulo='nc' AND titulo LIKE 'Não conformidades: plano por cores%'");
confere('NC já publicada: entra o rascunho só com as melhorias novas, 6 prints', $rAt && count(sgi_novidade_imagens($rAt)) === 6
  && strpos($rAt['texto'], '[imagem 6]') !== false && strpos($rAt['texto'], 'AVISO DAS AÇÕES') === false);
$db->q("DELETE FROM sgi_config WHERE chave='novidade_rascunho_20261218nc'");
$db->q("UPDATE sgi_config SET valor='35' WHERE chave='schema'");
sgi_estrutura($db);
confere('rascunho de atualização não duplica', (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE titulo LIKE 'Não conformidades: plano por cores%'") === 1);
$db->q("DELETE FROM sgi_novidades WHERE id=?", array((int)$rAt['id']));
$db->q("UPDATE sgi_novidades SET status='rascunho' WHERE id=?", array((int)$rNc['id']));
$rNc2 = $db->linha("SELECT * FROM sgi_novidades WHERE status='rascunho' AND titulo LIKE 'Não conformidades: nova tentativa%'");
confere('rascunho da novidade de ineficaz/6M/reincidência/indicadores, com os 5 prints', $rNc2 && count(sgi_novidade_imagens($rNc2)) === 5
  && strpos($rNc2['texto'], '[imagem 5]') !== false && $rNc2['modulo'] === 'nc'
  && (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE titulo LIKE 'Não conformidades: nova tentativa%'") === 1);
$ve = function($uid, $id){ return (bool)array_filter(api($uid, 'novidades_lista')['novidades'], function($n) use ($id){ return $n['id'] === (int)$id; }); };
confere('rascunho: só o administrador vê', $ve(1, $rasc['id']) && !$ve(3, $rasc['id']));
$_GET['i'] = 0;
confere('rascunho: imagem não abre para quem não é administrador', (function() use ($db, $rasc){ try { sgi_arquivo_permitido($db, 3, 'novidade', $rasc['id']); return false; } catch(SgiErro $e){ return true; } })());
unset($_GET['i']);
api(3, 'novidade_vista');
confere('rascunho não conta como visto', (int)$db->valor("SELECT novidade_vista FROM sgi_usuarios WHERE id=3") < (int)$rasc['id']
  || (int)$db->valor("SELECT MAX(id) FROM sgi_novidades WHERE status IS NULL") > (int)$rasc['id']);
confere('só o administrador edita e publica', erro(2, 'novidade_editar', array('id'=>$rasc['id'], 'titulo'=>'abc', 'texto'=>'x')) !== null
  && erro(2, 'novidade_publicar', array('id'=>$rasc['id'])) !== null);
api(1, 'novidade_editar', array('id'=>$rasc['id'], 'titulo'=>'Documentos: melhorias de dezembro', 'texto'=>$rasc['texto']));
$db->q("UPDATE sgi_usuarios SET email_ok=? WHERE id=3", array(sgi_agora()));
$pub = api(1, 'novidade_publicar', array('id'=>$rasc['id'], 'email'=>1));
$nPub = $db->linha("SELECT * FROM sgi_novidades WHERE id=?", array($pub['id']));
confere('publicar: vira novidade nova, para todos, com o título editado', $nPub && $nPub['status'] === null && $pub['id'] > (int)$rasc['id']
  && $nPub['titulo'] === 'Documentos: melhorias de dezembro' && !$db->valor("SELECT 1 FROM sgi_novidades WHERE id=?", array($rasc['id'])) && $ve(3, $pub['id']));
$fP = $db->linha("SELECT html, anexos FROM sgi_email_fila WHERE para='tres@x.com' AND canal='novidades'");
confere('publicar e enviar: e-mail com os 4 prints embutidos', $pub['emails'] >= 1 && $fP && count(json_decode($fP['anexos'], true)) === 4);
$pI1 = strpos($fP['html'], 'cid:nov'.$pub['id'].'img0'); $pSec = strpos($fP['html'], 'LEITURA ATÉ O FIM'); $pI4 = strpos($fP['html'], 'cid:nov'.$pub['id'].'img3');
confere('e-mail: cada print na sua seção, sem o marcador no texto', $pI1 !== false && $pSec !== false && $pI1 < $pSec && $pI4 > $pSec
  && strpos($fP['html'], '[imagem') === false && strpos($fP['html'], 'font-weight:bold;color:#3B4192">IMPORTANTE') !== false);
$fT = $db->valor("SELECT texto FROM sgi_email_fila WHERE para='tres@x.com' AND canal='novidades'");
confere('e-mail em texto puro sem o marcador', $fT && strpos($fT, '[imagem') === false);
confere('não publica duas vezes nem edita depois', erro(1, 'novidade_publicar', array('id'=>$pub['id'])) !== null
  && erro(1, 'novidade_editar', array('id'=>$pub['id'], 'titulo'=>'abc', 'texto'=>'x')) !== null);
$rs = api(1, 'novidade_salvar', array('titulo'=>'Rascunho manual', 'texto'=>'x', 'email'=>1, 'rascunho'=>1));
confere('salvar rascunho não manda e-mail', $rs['rascunho'] === true && $rs['emails'] === 0 && !$ve(3, $rs['id']));
api(1, 'novidade_excluir', array('id'=>$rs['id'])); api(1, 'novidade_excluir', array('id'=>$pub['id']));
$db->q("DELETE FROM sgi_email_fila");
putenv('SGI_SMTP_SENHA=a'); putenv('SGI_SMTP2_USUARIO=novidades@x.com'); putenv('SGI_SMTP2_SENHA=b');
confere('novidades saem primeiro pela caixa de novidades', sgi_smtps('novidades')[0]['usuario'] === 'novidades@x.com' && sgi_smtps()[1]['usuario'] === 'novidades@x.com');
putenv('SGI_SMTP_SENHA'); putenv('SGI_SMTP2_USUARIO'); putenv('SGI_SMTP2_SENHA');
$db->q("UPDATE sgi_usuarios SET email_ok=NULL WHERE id IN (2, 3)");

echo "Agenda: só envolvidos, salas por pessoa, quem está livre e lembrete\n";
$dAg = date('Y-m-d', strtotime('+20 days'));
$rv = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião privada de teste', 'data_ref'=>$dAg,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'10:00', 'hora_fim'=>'11:00', 'pessoas'=>array(3))));
$naLista = function($u, $id){ foreach(api($u, 'reg_lista', array('modulo'=>'agd'))['itens'] as $x) if((int)$x['id'] === (int)$id) return true; return false; };
$noCal = function($u, $id) use ($dAg){ foreach(api($u, 'reg_agenda', array('ano'=>substr($dAg, 0, 4)))['itens'] as $x) if($x['modulo'] === 'agd' && (int)$x['id'] === (int)$id) return true; return false; };
confere('quem marcou e o participante veem a reunião', $naLista(2, $rv['id']) && $naLista(3, $rv['id']) && $noCal(2, $rv['id']) && $noCal(3, $rv['id']));
confere('quem não está na reunião não vê na lista nem no calendário', !$naLista(1, $rv['id']) && !$noCal(1, $rv['id']));
confere('quem não está na reunião não abre o detalhe', erro(1, 'reg_detalhe', array('id'=>$rv['id'])) !== null && erro(3, 'reg_detalhe', array('id'=>$rv['id'])) === null);
confere('tipo Compromisso pessoal existe', in_array('Compromisso pessoal', sgi_mods_def()['agd']['campos']['tipo'][2], true));

$oc = api(1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Outra reunião', 'data_ref'=>$dAg,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'10:30', 'hora_fim'=>'11:30', 'pessoas'=>array(3, 4))));
confere('pessoa ocupada no horário: avisa sem gravar', isset($oc['ocupados']) && !isset($oc['id']) && $oc['ocupados'][0]['nome'] === 'Bruno Membro A'
  && $oc['ocupados'][0]['ini'] === '10:00' && count($oc['ocupados']) === 1);
$oc2 = api(1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Outra reunião', 'data_ref'=>$dAg, 'ignorar_ocupados'=>1,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'10:30', 'hora_fim'=>'11:30', 'pessoas'=>array(3, 4))));
confere('agendar mesmo assim grava', !empty($oc2['id']));
$oc3 = api(1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Depois', 'data_ref'=>$dAg,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'11:30', 'hora_fim'=>'12:00', 'pessoas'=>array(3))));
confere('horário livre (encostado) grava direto', !empty($oc3['id']) && !isset($oc3['ocupados']));
confere('editar a própria reunião não acusa ela mesma', !isset(api(2, 'reg_salvar', array('id'=>$rv['id'], 'empresa_id'=>$A, 'titulo'=>'Reunião privada de teste', 'data_ref'=>$dAg,
  'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>'09:00', 'hora_fim'=>'09:30', 'pessoas'=>array(3))))['ocupados']));

$s2 = api(2, 'reg_agd_sala', array('nome'=>'Sala do Teste'))['salas'];
confere('sala nova fica na lista de quem criou, com as de fábrica', in_array('Sala do Teste', $s2, true) && in_array('Sala João Gulin', $s2, true) && in_array('Sala Angelo Gulin', $s2, true));
confere('sala nova não aparece para os outros', !in_array('Sala do Teste', api(3, 'eu')['salas_agd'], true) && in_array('Sala João Gulin', api(3, 'eu')['salas_agd'], true));
confere('sala repetida na própria lista é barrada', erro(2, 'reg_agd_sala', array('nome'=>'sala do teste')) !== null);
/* Esquema 27: sala extra da lista antiga vai para quem já usou. */
sgi_cfg_gravar($db, 'agd_salas', json_encode(array('Sala Angelo Gulin', 'Sala João Gulin', 'Sala Antiga Usada', 'Sala Antiga Nunca Usada'), JSON_UNESCAPED_UNICODE));
api(1, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Usou a sala antiga', 'data_ref'=>date('Y-m-d', strtotime('+40 days')),
  'dados'=>array('tipo'=>'Outro', 'local'=>'Sala Antiga Usada')));
$db->q("UPDATE sgi_config SET valor='26' WHERE chave='schema'");
sgi_estrutura($db);
confere('esquema 27: lista da empresa volta às duas de fábrica', sgi_agd_salas($db) === array('Sala Angelo Gulin', 'Sala João Gulin'));
confere('esquema 27: sala usada fica com quem usou, a nunca usada sai', in_array('Sala Antiga Usada', sgi_agd_salas($db, 1), true) && !in_array('Sala Antiga Usada', sgi_agd_salas($db, 3), true)
  && !in_array('Sala Antiga Nunca Usada', sgi_agd_salas($db, 1), true));

if(date('H:i') < '23:40' && date('H:i') > '00:05'){
  $em5 = date('H:i', time() + 300); $em30 = date('H:i', time() + 1800);
  $lm = api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião daqui a pouco', 'data_ref'=>date('Y-m-d'), 'ignorar_ocupados'=>1,
    'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>$em5, 'local'=>'Sala João Gulin', 'pessoas'=>array(3))));
  api(2, 'reg_salvar', array('modulo'=>'agd', 'empresa_id'=>$A, 'titulo'=>'Reunião mais tarde', 'data_ref'=>date('Y-m-d'), 'ignorar_ocupados'=>1,
    'dados'=>array('tipo'=>'Reunião de equipe', 'hora_ini'=>$em30, 'pessoas'=>array(3))));
  $l3 = sgi_agd_lembretes($db, 3);
  confere('lembrete: reunião em até 10 min aparece para o participante', count($l3) === 1 && $l3[0]['id'] === $lm['id'] && $l3[0]['min'] >= 4 && $l3[0]['min'] <= 5);
  confere('lembrete: não aparece para quem não está nem para reunião em 30 min', !sgi_agd_lembretes($db, 4) && count(sgi_agd_lembretes($db, 2)) === 1);
  confere('lembrete vem no painel', count(api(3, 'painel')['minhas']['lembretes']) === 1);
  $itP = sgi_push_itens(api(3, 'painel')['minhas']);
  confere('lembrete vira aviso do Windows', (bool)array_filter($itP, function($i){ return strpos($i['k'], 'lem') === 0 && strpos($i['t'], 'Reunião às') === 0; }));
}

echo "\nReincidência e indicadores das NCs\n";
{
  confere('reincidência: mesmo problema escrito de outro jeito', sgi_reincidente('Ônibus saiu da garagem sem extintor', 'Onibus sem extintor saiu da garagem 1250'));
  confere('reincidência: assuntos diferentes não contam', !sgi_reincidente('Ônibus saiu sem extintor', 'Atraso na entrega de uniformes'));
  $r1 = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Pneu careca no carro da linha Centro', 'descricao'=>'x', 'gravidade'=>'alta', 'processo'=>'Manutenção', 'ignorar_parecido'=>1))['id'];
  $db->q("UPDATE sgi_ocorrencias SET criado_em=? WHERE id=?", array(date('Y-m-d H:i:s', strtotime('-40 days')), $r1));
  $r2 = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Carro da linha Centro rodando com pneu careca', 'descricao'=>'y', 'gravidade'=>'alta', 'processo'=>'Manutenção', 'ignorar_parecido'=>1))['id'];
  $d2 = api(2, 'oc_detalhe', array('id'=>$r2));
  confere('detalhe da NC mostra a reincidência', count(array_filter($d2['reincidencias'], function($x) use ($r1){ return (int)$x['id'] === $r1; })) === 1);
  confere('a NC mais antiga não aponta para a nova', !array_filter(api(2, 'oc_detalhe', array('id'=>$r1))['reincidencias'], function($x) use ($r2){ return (int)$x['id'] === $r2; }));
  api(2, 'oc_analise', array('id'=>$r2, 'causa_metodo'=>'ishikawa', 'causa_dados'=>array('metodo'=>'Sem inspeção', 'cat'=>'metodo'), 'causa_raiz'=>'Sem inspeção'));
  $ind = api(2, 'oc_indicadores', array('meses'=>3));
  confere('indicadores: reincidência contada', $ind['n_reincidencias'] >= 1 && (bool)array_filter($ind['reincidencias'], function($x) use ($r2){ return $x['id'] === $r2; }));
  confere('indicadores: causa por 6M', array_values(array_filter($ind['por_6m'], function($x){ return $x['k'] === 'metodo'; }))[0]['n'] >= 1);
  confere('indicadores: meses, processo e eficácia', count($ind['por_mes']) === 3 && $ind['por_processo'] && isset($ind['eficacia']['eficaz'], $ind['eficacia']['ineficaz']) && $ind['eficacia']['ineficaz'] >= 1);
  confere('indicadores: só empresas liberadas', erro(3, 'oc_indicadores', array('empresa'=>999)) !== null);
}

echo "Quem verifica a eficácia e quem aprova documentos\n";
sgi_cfg_gravar($db, 'nc_campos', '[]');
$nv = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Catraca sem lacre no carro 1402', 'descricao'=>'Teste da lista de verificadores', 'gravidade'=>'media', 'ignorar_parecido'=>1))['id'];
api(2, 'oc_analise', array('id'=>$nv, 'causa_metodo'=>'livre', 'causa_raiz'=>'Lacre não conferido na vistoria'));
api(2, 'oc_status', array('id'=>$nv, 'para'=>'acao'));
$ac = api(2, 'acao_salvar', array('ocorrencia_id'=>$nv, 'descricao'=>'Incluir lacre no checklist', 'responsavel_id'=>2, 'prazo'=>date('Y-m-d'),
  'onde'=>'Garagem Centro', 'porque'=>'Sem conferência o lacre some', 'como'=>'Item novo no checklist da vistoria', 'custo'=>'1.250,40'))['id'];
$aa = array_values(array_filter(api(2, 'oc_detalhe', array('id'=>$nv))['acoes'], function($x) use ($ac){ return (int)$x['id'] === (int)$ac; }))[0];
confere('5W2H: onde, por quê, como e custo gravados', $aa['onde'] === 'Garagem Centro' && $aa['como'] === 'Item novo no checklist da vistoria' && abs((float)$aa['custo'] - 1250.40) < .001);
confere('5W2H: custo inválido barrado', strpos((string)erro(2, 'acao_salvar', array('ocorrencia_id'=>$nv, 'descricao'=>'x', 'responsavel_id'=>2, 'prazo'=>date('Y-m-d'), 'custo'=>'caro')), 'Custo') !== false);
api(2, 'acao_concluir', array('id'=>$ac, 'evidencia'=>'Checklist rev. 4 publicado'));
confere('config: só gestor define os verificadores', erro(3, 'config_salvar', array('cfg'=>array('nc_verificadores'=>'3'))) !== null);
api(2, 'config_salvar', array('cfg'=>array('nc_verificadores'=>array(7, 7, 8), 'doc_aprovadores'=>'8')));
confere('config: listas gravadas sem repetição', api(2, 'eu')['cfg']['nc_verificadores'] === '7,8' && api(2, 'eu')['cfg']['doc_aprovadores'] === '8');
confere('verificação: responsável fora da lista barrado', strpos((string)erro(2, 'oc_status', array('id'=>$nv, 'para'=>'verificacao', 'eficacia_prazo'=>date('Y-m-d', strtotime('+30 days')), 'eficacia_resp_id'=>3)), 'lista') !== false);
api(2, 'oc_status', array('id'=>$nv, 'para'=>'verificacao', 'eficacia_prazo'=>date('Y-m-d', strtotime('+30 days'))));
confere('verificação: sem escolher ninguém, fica com quem abriu a RNC (mesmo fora da lista)', (int)api(2, 'oc_detalhe', array('id'=>$nv))['ocorrencia']['eficacia_resp_id'] === 2
  && in_array($nv, array_map('intval', array_column(api(2, 'painel')['minhas']['verificar'], 'id')), true)
  && !in_array($nv, array_map('intval', array_column(api(7, 'painel')['minhas']['verificar'], 'id')), true));
confere('verificação: outro da lista não encerra no lugar de quem abriu', erro(7, 'oc_status', array('id'=>$nv, 'para'=>'encerrada', 'eficacia'=>'eficaz', 'obs'=>'ok')) !== null);
api(2, 'oc_eficacia_data', array('id'=>$nv, 'eficacia_prazo'=>date('Y-m-d', strtotime('+60 days')), 'eficacia_resp_id'=>8, 'motivo'=>'Carro em reforma'));
$ov = api(2, 'oc_detalhe', array('id'=>$nv))['ocorrencia'];
confere('adiar: nova data e outro responsável', $ov['eficacia_prazo'] === date('Y-m-d', strtotime('+60 days')) && (int)$ov['eficacia_resp_id'] === 8 && $ov['eficacia_resp']);
confere('adiar: só o escolhido vê a pendência', !in_array($nv, array_map('intval', array_column(api(7, 'painel')['minhas']['verificar'], 'id')), true)
  && in_array($nv, array_map('intval', array_column(api(8, 'painel')['minhas']['verificar'], 'id')), true));
confere('adiar: outro da lista não encerra no lugar do escolhido', erro(7, 'oc_status', array('id'=>$nv, 'para'=>'encerrada', 'eficacia'=>'eficaz', 'obs'=>'ok')) !== null);
$pt = api(2, 'pendencias_todos', array('modulo'=>'nc'));
$pt = isset($pt['itens']) ? $pt['itens'] : $pt;
confere('pendências de todos mostram quem verifica', (bool)array_filter((array)$pt, function($x) use ($nv){ return is_array($x) && ($x['tipo'] ?? '') === 'verificar' && (int)$x['id'] === (int)$nv && strpos((string)$x['quem'], 'Verificadores') === false && $x['quem'] !== 'Gestor do SGI'; }));
api(8, 'oc_status', array('id'=>$nv, 'para'=>'encerrada', 'eficacia'=>'eficaz', 'obs'=>'Lacres conferidos em 3 vistorias'));
confere('verificação: o escolhido encerra', api(2, 'oc_detalhe', array('id'=>$nv))['ocorrencia']['status'] === 'encerrada');

$da = api(2, 'doc_salvar', array('codigo'=>'PO-APR-001', 'titulo'=>'Lista de aprovadores', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A))['id'];
confere('aprovador do documento fora da lista barrado', strpos((string)erro(2, 'doc_salvar', array('id'=>$da, 'codigo'=>'PO-APR-001', 'titulo'=>'Lista de aprovadores', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A, 'aprovador_id'=>7)), 'lista') !== false);
api(2, 'doc_versao_enviar', array('documento_id'=>$da, 'alteracao'=>'Emissão'), arquivo('apr.pdf'));
$vpa = api(2, 'doc_detalhe', array('id'=>$da))['fluxo']['versao_pendente'];
confere('documento: gestor fora da lista não aprova', erro(2, 'doc_versao_decidir', array('id'=>$vpa, 'aprovar'=>1)) !== null);
confere('documento: aprovação aparece para quem está na lista', (bool)array_filter(api(8, 'painel')['minhas']['aprovar'], function($x) use ($da){ return (int)$x['id'] === (int)$da && $x['acao'] === 'Aprovar'; }));
api(8, 'doc_versao_decidir', array('id'=>$vpa, 'aprovar'=>1));
confere('documento: quem está na lista aprova', api(2, 'doc_detalhe', array('id'=>$da))['documento']['status'] === 'vigente');
api(2, 'config_salvar', array('cfg'=>array('nc_verificadores'=>'', 'doc_aprovadores'=>'')));
confere('listas vazias voltam à regra do gestor', api(2, 'eu')['cfg']['nc_verificadores'] === '');

echo "Revisão periódica, prazo de leitura e cópias controladas\n";
$db->q("UPDATE sgi_documentos SET revisar_em=?, elaborador_id=3 WHERE id=?", array(date('Y-m-d', strtotime('+10 days')), $da));
confere('revisão: perto da data vira pendência do responsável', (bool)array_filter(api(3, 'painel')['minhas']['aprovar'], function($x) use ($da){ return (int)$x['id'] === (int)$da && $x['acao'] === 'Revisar ou revalidar'; }));
confere('revisão: quem não responde não revalida', erro(9, 'doc_revalidar', array('id'=>$da, 'obs'=>'x')) !== null);
confere('revisão: revalidar exige o que foi conferido', erro(3, 'doc_revalidar', array('id'=>$da)) !== null);
$rv = api(3, 'doc_revalidar', array('id'=>$da, 'obs'=>'Conferido com o processo atual'));
confere('revisão: revalidar empurra a data e sai da pendência', $rv['revisar_em'] > date('Y-m-d', strtotime('+300 days'))
  && !array_filter(api(3, 'painel')['minhas']['aprovar'], function($x) use ($da){ return (int)$x['id'] === (int)$da; }));
api(3, 'doc_revisao_abrir', array('id'=>$da, 'motivo'=>'Incluir a vistoria de lacre', 'prazo'=>date('Y-m-d', strtotime('+15 days'))));
$dd = api(3, 'doc_detalhe', array('id'=>$da))['documento'];
confere('revisão: abrir revisão nova volta para a elaboração', $dd['etapa'] === 'elaboracao' && (int)$dd['elaborador_id'] === 3);
confere('revisão: não abre duas vezes', erro(3, 'doc_revisao_abrir', array('id'=>$da, 'motivo'=>'x')) !== null);
api(2, 'doc_salvar', array('id'=>$da, 'codigo'=>'PO-APR-001', 'titulo'=>'Lista de aprovadores', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A, 'elaborador_id'=>3, 'exige_ciencia'=>1, 'ciencia_dias'=>'10'));
confere('prazo de leitura: fora de 1 a 365 barrado', erro(2, 'doc_salvar', array('id'=>$da, 'codigo'=>'PO-APR-001', 'titulo'=>'Lista de aprovadores', 'tipo'=>'Procedimento (POP)', 'empresa_id'=>$A, 'exige_ciencia'=>1, 'ciencia_dias'=>'400')) !== null);
$dd = api(2, 'doc_detalhe', array('id'=>$da))['documento'];
confere('prazo de leitura: gravado e com data', (int)$dd['ciencia_dias'] === 10 && $dd['ciencia_prazo'] === date('Y-m-d', strtotime(date('Y-m-d').' +10 days')));
$cie = array_values(array_filter(api(3, 'painel')['minhas']['ciencia'], function($x) use ($da){ return (int)$x['id'] === (int)$da; }));
confere('prazo de leitura: a pendência de ler traz o prazo', $cie && $cie[0]['prazo'] === $dd['ciencia_prazo']);
confere('cópia: leitor não cadastra', erro(10, 'doc_copia_salvar', array('documento_id'=>$da, 'setor'=>'Oficina')) !== null);
$cpi = api(2, 'doc_copia_salvar', array('documento_id'=>$da, 'setor'=>'Oficina', 'quantidade'=>2, 'local'=>'Mural', 'responsavel_id'=>9))['id'];
$cps = api(2, 'doc_detalhe', array('id'=>$da))['copias'];
confere('cópia: gravada na revisão vigente', count($cps) === 1 && !$cps[0]['desatualizada'] && (int)$cps[0]['quantidade'] === 2);
$db->q("UPDATE sgi_documentos SET versao_vigente=versao_vigente+1 WHERE id=?", array($da));
confere('cópia: revisão nova vira pendência de troca', (bool)array_filter(api(9, 'painel')['minhas']['aprovar'], function($x) use ($da){ return (int)$x['id'] === (int)$da && strpos($x['acao'], 'Trocar cópia') === 0; }));
confere('cópia: quem não cuida não confirma a troca', erro(10, 'doc_copia_trocar', array('id'=>$cpi)) !== null);
api(9, 'doc_copia_trocar', array('id'=>$cpi));
confere('cópia: trocada sai da pendência', !api(2, 'doc_detalhe', array('id'=>$da))['copias'][0]['desatualizada']
  && !array_filter(api(9, 'painel')['minhas']['aprovar'], function($x) use ($da){ return (int)$x['id'] === (int)$da; }));
api(2, 'doc_copia_excluir', array('id'=>$cpi));
confere('cópia: retirada', !api(2, 'doc_detalhe', array('id'=>$da))['copias']);
$db->q("UPDATE sgi_documentos SET versao_vigente=versao_vigente-1, etapa=NULL WHERE id=?", array($da));

echo "Tipos de documento\n";
$db->q("UPDATE sgi_documentos SET tipo='Diagrama de processo' WHERE id=?", array($da));
confere('tipo que veio na importação aparece na lista de tipos', in_array('Diagrama de processo', api(2, 'eu')['listas']['tipos_documento'], true));
confere('e filtra', in_array('PO-APR-001', array_column(api(2, 'doc_lista', array('tipo'=>'Diagrama de processo'))['itens'], 'codigo'), true));

echo "Pasta de registros\n";
$ps = api(2, 'reg_salvar', array('modulo'=>'pasta', 'empresa_id'=>$A, 'titulo'=>'AOC - Abertura de ocorrência', 'responsavel_id'=>3,
  'dados'=>array('formulario'=>'FORTRÁ0008', 'guarda'=>'5', 'local'=>'Arquivo do Tráfego', 'descarte'=>'Fragmentar')));
$psId = is_array($ps) ? (int)($ps['id'] ?? 0) : (int)$ps;
confere('pasta criada com número PST', $psId && strpos((string)$db->valor("SELECT numero FROM sgi_reg WHERE id=?", array($psId)), 'PST') === 0);
confere('guarda precisa ser número', erro(2, 'reg_salvar', array('modulo'=>'pasta', 'empresa_id'=>$A, 'titulo'=>'X', 'dados'=>array('guarda'=>'cinco'))) !== null);
api(2, 'reg_item_salvar', array('reg_id'=>$psId, 'texto'=>'AOC do carro 1402', 'data'=>date('Y-m-d'), 'dados'=>array('ident'=>'AOC 3188')), arquivo('aoc3188.pdf'));
$pd = api(2, 'reg_detalhe', array('id'=>$psId));
$its = $pd['itens'] ?? array();
confere('registro entra na pasta com o arquivo', count($its) === 1 && !empty($its[0]['anexos']));
confere('nível sem o módulo Registros não abre a pasta', erro(10, 'reg_detalhe', array('id'=>$psId)) !== null);
api(2, 'reg_status', array('id'=>$psId, 'para'=>'encerrada'));
confere('pasta encerrada não recebe registro', erro(2, 'reg_item_salvar', array('reg_id'=>$psId, 'texto'=>'x', 'data'=>date('Y-m-d'))) !== null);

echo "Auditoria de acesso: nível de consulta\n";
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
$anx = $db->inserir('sgi_anexos', array('ref_tipo'=>'acao', 'ref_id'=>$ac, 'arquivo'=>'evid-teste.pdf', 'nome_original'=>'evid.pdf', 'mime'=>'application/pdf', 'enviado_por'=>2, 'enviado_em'=>sgi_agora()));
confere('gestor baixa a evidência da ação', (bool)sgi_arquivo_permitido($db, 2, 'anexo', $anx));
confere('consulta: não baixa evidência de NC', (function() use ($db, $anx){ try { sgi_arquivo_permitido($db, 10, 'anexo', $anx); return false; } catch(SgiErro $e){ return true; } })());
unset($_SERVER['HTTP_SEC_FETCH_DEST']);
$ncq = $db->valor("SELECT id FROM sgi_ocorrencias WHERE empresa_id=? LIMIT 1", array($A));
confere('consulta: não comenta em NC', erro(10, 'oc_comentar', array('id'=>$ncq, 'texto'=>'oi')) !== null);
confere('leitor antigo: não comenta em NC', erro(4, 'oc_comentar', array('id'=>$ncq, 'texto'=>'oi')) !== null);
$pg = api(2, 'painel');
confere('painel: cada fase com NC diz as atrasadas e a mais antiga', $pg['nc_por_status'] && array_keys($pg['nc_por_status']) == array_keys($pg['nc_fases'])
  && !array_filter($pg['nc_fases'], function($x){ return !$x['desde'] || $x['atrasadas'] < 0; }));
$fx = $db->linha("SELECT id, status, prazo, eficacia_prazo, empresa_id FROM sgi_ocorrencias WHERE tipo='nc' AND status IN ('aberta','analise','acao') LIMIT 1");
$conta = function() use ($fx){ return api(2, 'painel', array('empresa'=>$fx['empresa_id']))['nc_fases'][$fx['status']]['atrasadas']; };
$db->q("UPDATE sgi_ocorrencias SET prazo='2099-01-01' WHERE id=?", array($fx['id'])); $n0 = $conta();
$db->q("UPDATE sgi_ocorrencias SET prazo='2020-01-01' WHERE id=?", array($fx['id']));
confere('painel: NC com prazo passado conta como atrasada na fase', $conta() === $n0 + 1);
$db->q("UPDATE sgi_ocorrencias SET prazo=? WHERE id=?", array($fx['prazo'], $fx['id']));
$pc = api(10, 'painel');
confere('consulta: painel sem números de NC', array_sum($pc['abertas']) === 0 && !$pc['nc_por_status'] && !$pc['nc_fases'] && $pc['acoes_vencidas'] === 0);
confere('consulta: não lista os níveis de acesso', erro(10, 'niveis_lista') !== null);
confere('gestor lista os níveis', erro(2, 'niveis_lista') === null);
confere('consulta: não cadastra cópia controlada', erro(10, 'doc_copia_salvar', array('documento_id'=>$da, 'setor'=>'X')) !== null);

echo "Papéis: acesso total NC, cadastro de usuários e editar NC\n";
foreach(array(21=>'nc.total', 22=>'so.usuarios', 23=>'so.indicador') as $uX => $lg)
  $db->inserir('sgi_usuarios', array('id'=>$uX, 'name'=>'Teste '.$lg, 'username'=>$lg, 'role'=>'user', 'ativo'=>1, 'telefone'=>'', 'criado_em'=>date('Y-m-d H:i:s')));
$nTot = api(2, 'nivel_salvar', array('nome'=>'Só NC total', 'permissoes'=>array('nc._modulo','nc.total','doc._modulo','doc.internos')))['id'];
$nUsu = api(2, 'nivel_salvar', array('nome'=>'Cuida de usuários', 'permissoes'=>array_merge($NV['Consulta'], array('geral.usuarios'))))['id'];
$nInd = api(2, 'nivel_salvar', array('nome'=>'Só indicador', 'permissoes'=>array('ind._modulo','ind.indicadores','nc._modulo','nc.consulta')))['id'];
api(1, 'acesso_salvar', array('usuario_id'=>21, 'nivel_id'=>$nTot, 'empresas'=>array($A)));
api(1, 'acesso_salvar', array('usuario_id'=>22, 'nivel_id'=>$nUsu, 'empresas'=>array($A)));
api(1, 'acesso_salvar', array('usuario_id'=>23, 'nivel_id'=>$nInd, 'empresas'=>array($A)));
$ncAb = api(2, 'oc_salvar', array('tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Porta do carro 2210 sem trava', 'descricao'=>'Teste dos papéis', 'gravidade'=>'baixa', 'ignorar_parecido'=>1))['id'];
confere('acesso total NC não vira gestor do SGI', sgi_eu($db, 21)['papel'] === 'membro' && sgi_eu($db, 22)['papel'] !== 'gestor' && sgi_eu($db, 23)['papel'] === 'membro');
confere('acesso total NC sem empresa marcada continua vendo todas', count(sgi_eu($db, 21)['empresas']) >= 1);
confere('acesso total NC: não vê o espaço do servidor', erro(21, 'armazenamento') !== null);
confere('acesso total NC: não importa documentos', erro(21, 'importar_arquivo', array('codigo'=>'X')) !== null);
confere('acesso total NC: não vê pendências de documentos dos outros', erro(21, 'pendencias_todos', array('modulo'=>'doc')) !== null);
confere('acesso total NC: vê pendências de NC dos outros', erro(21, 'pendencias_todos', array('modulo'=>'nc')) === null);
confere('acesso total NC: edita a NC', erro(21, 'oc_salvar', array('id'=>$ncAb, 'tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Porta do carro 2210 sem trava', 'descricao'=>'Editada pelo NC total', 'gravidade'=>'baixa')) === null);
confere('só indicador: não edita NC de outra pessoa', strpos((string)erro(23, 'oc_salvar', array('id'=>$ncAb, 'tipo'=>'nc', 'empresa_id'=>$A, 'titulo'=>'Trocado', 'descricao'=>'x', 'gravidade'=>'baixa')), 'editar') !== false);
confere('cuida de usuários: não se dá nível maior', strpos((string)erro(22, 'acesso_salvar', array('usuario_id'=>22, 'nivel_id'=>$nid['Gestor Sistema'], 'empresas'=>array($A))), 'próprio') !== false);
confere('cuida de usuários: não dá gestor antigo a ninguém', erro(22, 'acesso_salvar', array('usuario_id'=>10, 'papel'=>'gestor', 'empresas'=>array($A))) !== null);
confere('cuida de usuários: não dá nível com permissão que não tem', strpos((string)erro(22, 'acesso_salvar', array('usuario_id'=>10, 'nivel_id'=>$nid['Usuário'], 'empresas'=>array($A))), 'também tem') !== false);
confere('cuida de usuários: não mexe em quem tem mais acesso', strpos((string)erro(22, 'acesso_salvar', array('usuario_id'=>7, 'nivel_id'=>$nid['Consulta'], 'empresas'=>array($A))), 'gestor do SGI') !== false);
confere('cuida de usuários: não define senha de conta existente', strpos((string)erro(22, 'usuario_cadastro', array('id'=>10, 'nome'=>'Consulta Teste', 'nivel'=>'n:'.$nid['Consulta'], 'empresas'=>array($A), 'senha'=>'Redentor#2027', 'senha2'=>'Redentor#2027')), 'senha') !== false);
confere('cuida de usuários: dá o nível que também tem', erro(22, 'acesso_salvar', array('usuario_id'=>10, 'nivel_id'=>$nid['Consulta'], 'empresas'=>array($A))) === null);
confere('gestor do SGI continua dando qualquer nível', erro(2, 'acesso_salvar', array('usuario_id'=>23, 'nivel_id'=>$nid['Usuário'], 'empresas'=>array($A))) === null);

echo "Banco próprio: cópia de todas as tabelas para um arquivo novo\n";
$db->q("CREATE TABLE sgi_modulo_antigo (id INTEGER, nome TEXT)");
$db->q("INSERT INTO sgi_modulo_antigo VALUES (1, 'guardado'), (2, 'também')");
$arqCp = sys_get_temp_dir().'/sgi_copia_teste_'.getmypid().'.sqlite';
@unlink($arqCp);
$resumo = sgi_banco_copiar($db, $arqCp);
$cp = new SgiDb(sgi_banco_pdo($arqCp));
$difer = array();
foreach(sgi_banco_tabelas($db) as $tb)
  if($tb !== 'sgi_config' && (int)$db->valor("SELECT COUNT(*) FROM $tb") !== (int)$cp->valor("SELECT COUNT(*) FROM $tb")) $difer[] = $tb;
confere('cópia leva todas as tabelas com as mesmas linhas', !$difer && count($resumo) === count(sgi_banco_tabelas($db)));
confere('tabela de módulo retirado vai junto', $cp->valor("SELECT nome FROM sgi_modulo_antigo WHERE id=2") === 'também');
$uCp = $db->linha("SELECT * FROM sgi_usuarios ORDER BY id DESC LIMIT 1");
confere('linha copiada igual (mesmo id, nome e senha)', $cp->linha("SELECT id, name, senha_hash FROM sgi_usuarios WHERE id=?", array((int)$uCp['id'])) == array('id'=>$uCp['id'], 'name'=>$uCp['name'], 'senha_hash'=>$uCp['senha_hash']));
confere('travas da versão atual valem no arquivo novo', (function() use ($cp){ try { $cp->q("INSERT INTO sgi_agd_ciente (reg_id, usuario_id) VALUES (999, 1)"); $cp->q("INSERT INTO sgi_agd_ciente (reg_id, usuario_id) VALUES (999, 1)"); return false; } catch(Throwable $e){ return true; } })());
$nOc = (int)$cp->valor("SELECT MAX(id) FROM sgi_ocorrencias");
$novoId = $cp->inserir('sgi_historico', array('ref_tipo'=>'oc', 'ref_id'=>1, 'usuario_id'=>1, 'tipo'=>'evento', 'texto'=>'x', 'em'=>sgi_agora()));
confere('números novos continuam depois dos copiados', $novoId > (int)$db->valor("SELECT MAX(id) FROM sgi_historico"));
$cp->q("INSERT INTO sgi_modulo_antigo (id, nome) VALUES (3, 'Manutenção Preventiva')");
confere('pesquisa no arquivo ignora acento e maiúscula', (int)$cp->valor("SELECT COUNT(*) FROM sgi_modulo_antigo WHERE nome LIKE ?", array('%MANUTENCAO prev%')) === 1
  && (int)$cp->valor("SELECT COUNT(*) FROM sgi_modulo_antigo WHERE nome LIKE ?", array('%corretiva%')) === 0
  && (int)$cp->valor("SELECT COUNT(*) FROM sgi_modulo_antigo WHERE nome LIKE ? ESCAPE '!'", array('%o!_%')) === 0);
confere('marca de onde veio', strpos((string)$cp->valor("SELECT valor FROM sgi_config WHERE chave='banco_origem'"), 'copiado') === 0);
$cp = null;
$falhaCopia = null;
try { sgi_banco_copiar(new SgiDb(new PDO('sqlite::memory:')), sys_get_temp_dir().'/nao/existe/x.sqlite'); } catch(Throwable $e){ $falhaCopia = $e->getMessage(); }
confere('cópia que falha não deixa arquivo pela metade', $falhaCopia !== null && !is_file(sys_get_temp_dir().'/nao/existe/x.sqlite'));
foreach(array('', '-wal', '-shm') as $x) @unlink($arqCp.$x);
$db->q("DROP TABLE sgi_modulo_antigo");

echo "\n$ok ok, ".count($falhas)." falha(s)\n";
array_map('unlink', glob(SGI_PASTA.'/*') ?: array()); @unlink(SGI_PASTA.'/.htaccess'); @rmdir(SGI_PASTA);
exit($falhas ? 1 : 0);
