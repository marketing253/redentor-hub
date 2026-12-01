<?php
/* ============================================================
   sgi_trein.php — Treinamentos e competências (ISO 9001 7.2,
   14001 7.2, 45001 7.2). Incluído por sgi.php.

   Cursos (catálogo, com validade em meses), cargos e a matriz
   cargo × curso obrigatório, colaboradores (não precisam ter login
   no SGI: motoristas, mecânicos...), turmas realizadas com os
   participantes e a lista de presença, e a avaliação de eficácia.
   O quadro de vencimentos cruza tudo: para cada colaborador ativo,
   cada curso que o cargo dele exige — em dia, vencendo, vencido ou
   nunca feito.
   ============================================================ */

function sgi_trein_estrutura(SgiDb $db){
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_tr_cursos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(150) NOT NULL,
    tipo VARCHAR(40) NULL,
    carga_h DECIMAL(6,1) NULL,
    validade_meses INT NULL,
    descricao TEXT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_tr_cargos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_tr_req (
    cargo_id INT NOT NULL,
    curso_id INT NOT NULL,
    PRIMARY KEY (cargo_id, curso_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_tr_pessoas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    nome VARCHAR(150) NOT NULL,
    matricula VARCHAR(40) NULL,
    cargo_id INT NULL,
    setor VARCHAR(80) NULL,
    admissao DATE NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    KEY idx_emp (empresa_id, ativo)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_tr_turmas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    curso_id INT NOT NULL,
    data DATE NOT NULL,
    instrutor VARCHAR(150) NULL,
    carga_h DECIMAL(6,1) NULL,
    local VARCHAR(150) NULL,
    obs TEXT NULL,
    eficacia_prazo DATE NULL,
    eficacia VARCHAR(20) NULL,
    eficacia_obs TEXT NULL,
    eficacia_por INT NULL,
    eficacia_em DATETIME NULL,
    criado_por INT NULL,
    criado_em DATETIME NULL,
    KEY idx_emp (empresa_id, data)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_tr_part (
    turma_id INT NOT NULL,
    pessoa_id INT NOT NULL,
    PRIMARY KEY (turma_id, pessoa_id),
    KEY idx_pessoa (pessoa_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function sgi_trein_perms(){
  return array('trein'=>array('titulo'=>'Treinamentos', 'itens'=>array(
    'cadastrar'=>'Cadastrar cursos, cargos, matriz e colaboradores', 'turmas'=>'Registrar turmas e listas de presença',
    'eficacia'=>'Avaliar eficácia', 'excluir'=>'Excluir turma ou colaborador')));
}
function sgi_tr_perm($me, $item){
  sgi_exige_modulo($me, 'trein');
  sgi_exige_perm($me, 'trein.'.$item, in_array($item, array('cadastrar','excluir'), true) ? 'gestor' : 'membro');
}
function sgi_tr_tipos(){ return array('Norma regulamentadora (NR)', 'Obrigatório legal', 'Integração', 'Interno', 'Externo', 'Reciclagem'); }

/* Situação de um colaborador num curso, a partir da última turma feita. */
function sgi_tr_situacao($ultima, $meses){
  if(!$ultima) return array('nunca', null);
  if(!$meses) return array('em_dia', null);
  $vence = date('Y-m-d', strtotime($ultima.' +'.(int)$meses.' months'));
  if($vence < sgi_hoje()) return array('vencido', $vence);
  if($vence <= date('Y-m-d', strtotime('+60 days'))) return array('vencendo', $vence);
  return array('em_dia', $vence);
}

function sgi_tr_pessoa(SgiDb $db, $me, $id){
  $p = $db->linha("SELECT * FROM sgi_tr_pessoas WHERE id=?", array((int)$id));
  if(!$p) sgi_erro('Colaborador não encontrado.');
  sgi_empresa_ok($me, $p['empresa_id']);
  return $p;
}
function sgi_tr_turma(SgiDb $db, $me, $id){
  $t = $db->linha("SELECT * FROM sgi_tr_turmas WHERE id=?", array((int)$id));
  if(!$t) sgi_erro('Turma não encontrada.');
  sgi_empresa_ok($me, $t['empresa_id']);
  return $t;
}
function sgi_tr_num($b, $k, $rot, $max){
  $v = trim(str_replace(',', '.', (string)($b[$k] ?? '')));
  if($v === '') return null;
  if(!is_numeric($v) || (float)$v < 0 || (float)$v > $max) sgi_erro($rot.': use um número de 0 a '.$max.'.');
  return (float)$v;
}
function sgi_tr_cargo_por_nome(SgiDb $db, $nome, $criar){
  $nome = trim($nome);
  if($nome === '') return null;
  $id = (int)$db->valor("SELECT id FROM sgi_tr_cargos WHERE LOWER(nome)=LOWER(?)", array($nome));
  if(!$id && $criar) $id = $db->inserir('sgi_tr_cargos', array('nome'=>mb_substr($nome, 0, 120, 'UTF-8'), 'ativo'=>1));
  return $id ?: null;
}

/* Quadro de vencimentos: uma linha por colaborador × curso exigido. */
function sgi_tr_quadro(SgiDb $db, $me, $f = array()){
  list($in, $p) = sgi_in($me['empresas']);
  $w = array("p.ativo=1", "p.empresa_id IN $in");
  if(!empty($f['empresa'])){ $w[] = 'p.empresa_id=?'; $p[] = (int)$f['empresa']; }
  if(!empty($f['cargo_id'])){ $w[] = 'p.cargo_id=?'; $p[] = (int)$f['cargo_id']; }
  if(!empty($f['pessoa_id'])){ $w[] = 'p.id=?'; $p[] = (int)$f['pessoa_id']; }
  $pessoas = $db->q("SELECT p.*, c.nome cargo FROM sgi_tr_pessoas p LEFT JOIN sgi_tr_cargos c ON c.id=p.cargo_id WHERE ".implode(' AND ', $w)." ORDER BY p.nome", $p);
  if(!$pessoas) return array();
  $req = array();
  foreach($db->q("SELECT r.cargo_id, c.id, c.nome, c.validade_meses FROM sgi_tr_req r JOIN sgi_tr_cursos c ON c.id=r.curso_id WHERE c.ativo=1 ORDER BY c.nome") as $r)
    $req[(int)$r['cargo_id']][] = $r;
  $ult = array();
  list($inP, $pP) = sgi_in(array_map(function($x){ return (int)$x['id']; }, $pessoas));
  foreach($db->q("SELECT pt.pessoa_id, t.curso_id, MAX(t.data) d FROM sgi_tr_part pt JOIN sgi_tr_turmas t ON t.id=pt.turma_id
                  WHERE pt.pessoa_id IN $inP GROUP BY pt.pessoa_id, t.curso_id", $pP) as $u)
    $ult[(int)$u['pessoa_id']][(int)$u['curso_id']] = $u['d'];
  $out = array();
  $txt = isset($f['texto']) ? mb_strtolower(trim((string)$f['texto']), 'UTF-8') : '';
  foreach($pessoas as $pe){
    foreach($req[(int)$pe['cargo_id']] ?? array() as $c){
      $d = $ult[(int)$pe['id']][(int)$c['id']] ?? null;
      list($sit, $vence) = sgi_tr_situacao($d, $c['validade_meses']);
      if(!empty($f['situacao']) && $f['situacao'] !== $sit) continue;
      if($txt !== '' && mb_strpos(mb_strtolower($pe['nome'].' '.$pe['matricula'].' '.$c['nome'], 'UTF-8'), $txt) === false) continue;
      $out[] = array('pessoa_id'=>(int)$pe['id'], 'pessoa'=>$pe['nome'], 'matricula'=>$pe['matricula'], 'cargo'=>$pe['cargo'], 'empresa_id'=>(int)$pe['empresa_id'],
        'curso_id'=>(int)$c['id'], 'curso'=>$c['nome'], 'ultima'=>$d, 'vence'=>$vence, 'situacao'=>$sit);
    }
  }
  return $out;
}

/* ══════════ Ações ══════════ */
function sgi_trein_executar(SgiDb $db, $me, $acao, $b, $arquivos){
  sgi_exige_modulo($me, 'trein');
  switch($acao){

  case 'tr_base': {
    return array('cursos'=>$db->q("SELECT * FROM sgi_tr_cursos ORDER BY ativo DESC, nome"),
      'cargos'=>$db->q("SELECT * FROM sgi_tr_cargos ORDER BY ativo DESC, nome"),
      'matriz'=>$db->q("SELECT cargo_id, curso_id FROM sgi_tr_req"), 'tipos'=>sgi_tr_tipos());
  }

  case 'tr_curso_salvar': {
    sgi_tr_perm($me, 'cadastrar');
    $id = (int)($b['id'] ?? 0);
    $c = array('nome'=>sgi_txt($b, 'nome', 150, true, 'nome do curso'), 'tipo'=>sgi_txt($b, 'tipo', 40),
      'carga_h'=>sgi_tr_num($b, 'carga_h', 'Carga horária', 2000), 'validade_meses'=>sgi_tr_num($b, 'validade_meses', 'Validade (meses)', 240),
      'descricao'=>sgi_txt($b, 'descricao', 2000), 'ativo'=>!isset($b['ativo']) || !empty($b['ativo']) ? 1 : 0);
    if($c['validade_meses'] !== null) $c['validade_meses'] = (int)$c['validade_meses'] ?: null;
    if($db->valor("SELECT id FROM sgi_tr_cursos WHERE LOWER(nome)=LOWER(?) AND id<>?", array($c['nome'], $id))) sgi_erro('Esse curso já existe.');
    if($id){ if(!$db->valor("SELECT id FROM sgi_tr_cursos WHERE id=?", array($id))) sgi_erro('Curso não encontrado.'); $db->atualizar('sgi_tr_cursos', $c, $id); }
    else $id = $db->inserir('sgi_tr_cursos', $c);
    return array('id'=>$id);
  }

  case 'tr_cargo_salvar': {
    sgi_tr_perm($me, 'cadastrar');
    $id = (int)($b['id'] ?? 0);
    $c = array('nome'=>sgi_txt($b, 'nome', 120, true, 'nome do cargo'), 'ativo'=>!isset($b['ativo']) || !empty($b['ativo']) ? 1 : 0);
    if($db->valor("SELECT id FROM sgi_tr_cargos WHERE LOWER(nome)=LOWER(?) AND id<>?", array($c['nome'], $id))) sgi_erro('Esse cargo já existe.');
    if($id) $db->atualizar('sgi_tr_cargos', $c, $id); else $id = $db->inserir('sgi_tr_cargos', $c);
    return array('id'=>$id);
  }

  /* Matriz: os cursos que um cargo exige. */
  case 'tr_matriz_salvar': {
    sgi_tr_perm($me, 'cadastrar');
    $cargo = (int)($b['cargo_id'] ?? 0);
    if(!$db->valor("SELECT id FROM sgi_tr_cargos WHERE id=?", array($cargo))) sgi_erro('Cargo não encontrado.');
    $cursos = array_values(array_unique(array_map('intval', (array)($b['cursos'] ?? array()))));
    foreach($cursos as $c) if(!$db->valor("SELECT id FROM sgi_tr_cursos WHERE id=?", array($c))) sgi_erro('Curso não encontrado.');
    $db->q("DELETE FROM sgi_tr_req WHERE cargo_id=?", array($cargo));
    foreach($cursos as $c) $db->inserir('sgi_tr_req', array('cargo_id'=>$cargo, 'curso_id'=>$c));
    return array();
  }

  case 'tr_pessoas': {
    list($in, $p) = sgi_in($me['empresas']);
    $w = array("p.empresa_id IN $in");
    if(empty($b['inativos'])) $w[] = 'p.ativo=1';
    if(!empty($b['empresa'])){ $w[] = 'p.empresa_id=?'; $p[] = (int)$b['empresa']; }
    if(!empty($b['texto'])){ $t = '%'.mb_substr((string)$b['texto'], 0, 60, 'UTF-8').'%'; $w[] = '(p.nome LIKE ? OR p.matricula LIKE ? OR p.setor LIKE ?)'; array_push($p, $t, $t, $t); }
    return array('pessoas'=>$db->q("SELECT p.*, c.nome cargo FROM sgi_tr_pessoas p LEFT JOIN sgi_tr_cargos c ON c.id=p.cargo_id
      WHERE ".implode(' AND ', $w)." ORDER BY p.nome LIMIT 3000", $p));
  }

  case 'tr_pessoa_salvar': {
    sgi_tr_perm($me, 'cadastrar');
    $id = (int)($b['id'] ?? 0);
    if($id) sgi_tr_pessoa($db, $me, $id);
    $emp = (int)($b['empresa_id'] ?? 0);
    if(!$emp) sgi_erro('Escolha a empresa.');
    sgi_empresa_ok($me, $emp);
    $cargo = (int)($b['cargo_id'] ?? 0);
    if($cargo && !$db->valor("SELECT id FROM sgi_tr_cargos WHERE id=?", array($cargo))) sgi_erro('Cargo não encontrado.');
    $c = array('empresa_id'=>$emp, 'nome'=>sgi_txt($b, 'nome', 150, true, 'nome'), 'matricula'=>sgi_txt($b, 'matricula', 40),
      'cargo_id'=>$cargo ?: null, 'setor'=>sgi_txt($b, 'setor', 80), 'admissao'=>sgi_data($b, 'admissao', false, 'admissão'),
      'ativo'=>!isset($b['ativo']) || !empty($b['ativo']) ? 1 : 0);
    if($c['matricula'] && $db->valor("SELECT id FROM sgi_tr_pessoas WHERE empresa_id=? AND matricula=? AND id<>?", array($emp, $c['matricula'], $id)))
      sgi_erro('Já existe um colaborador com a matrícula '.$c['matricula'].' nesta empresa.');
    if($id) $db->atualizar('sgi_tr_pessoas', $c, $id); else $id = $db->inserir('sgi_tr_pessoas', $c);
    return array('id'=>$id);
  }

  /* Importar colaboradores colando a planilha: nome; matrícula; cargo; setor.
     Mesma matrícula atualiza; cargo que não existe é criado. */
  case 'tr_pessoas_importar': {
    sgi_tr_perm($me, 'cadastrar');
    $emp = (int)($b['empresa_id'] ?? 0);
    if(!$emp) sgi_erro('Escolha a empresa.');
    sgi_empresa_ok($me, $emp);
    $simular = !empty($b['simular']);
    $linhas = preg_split('/\r\n|\r|\n/', (string)($b['texto'] ?? ''));
    if(count($linhas) > 5000) sgi_erro('No máximo 5.000 linhas por vez.');
    $tot = array('criados'=>0, 'atualizados'=>0, 'ignorados'=>0, 'erros'=>array());
    $db->inicio();
    try {
      foreach($linhas as $n => $l){
        if(trim($l) === ''){ continue; }
        $c = array_map('trim', preg_split('/\t|;/', $l));
        $nome = mb_substr($c[0] ?? '', 0, 150, 'UTF-8'); $mat = mb_substr($c[1] ?? '', 0, 40, 'UTF-8');
        if($n === 0 && preg_match('/^nome$/iu', $nome)){ $tot['ignorados']++; continue; }
        if($nome === ''){ $tot['erros'][] = array('linha'=>$n + 1, 'erro'=>'Sem nome.'); continue; }
        $cargo = sgi_tr_cargo_por_nome($db, $c[2] ?? '', true);
        $dados = array('nome'=>$nome, 'matricula'=>$mat ?: null, 'cargo_id'=>$cargo, 'setor'=>mb_substr($c[3] ?? '', 0, 80, 'UTF-8') ?: null, 'ativo'=>1);
        $ex = $mat ? (int)$db->valor("SELECT id FROM sgi_tr_pessoas WHERE empresa_id=? AND matricula=?", array($emp, $mat))
                   : (int)$db->valor("SELECT id FROM sgi_tr_pessoas WHERE empresa_id=? AND LOWER(nome)=LOWER(?)", array($emp, $nome));
        if($ex){ $db->atualizar('sgi_tr_pessoas', $dados, $ex); $tot['atualizados']++; }
        else { $db->inserir('sgi_tr_pessoas', $dados + array('empresa_id'=>$emp)); $tot['criados']++; }
      }
      if($simular) $db->desfaz(); else $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    return $tot;
  }

  case 'tr_pessoa_detalhe': {
    $p = sgi_tr_pessoa($db, $me, $b['id'] ?? 0);
    $p['cargo'] = $p['cargo_id'] ? $db->valor("SELECT nome FROM sgi_tr_cargos WHERE id=?", array((int)$p['cargo_id'])) : null;
    $hist = $db->q("SELECT t.id, t.data, t.instrutor, t.carga_h, c.nome curso, c.validade_meses FROM sgi_tr_part pt JOIN sgi_tr_turmas t ON t.id=pt.turma_id
      JOIN sgi_tr_cursos c ON c.id=t.curso_id WHERE pt.pessoa_id=? ORDER BY t.data DESC", array((int)$p['id']));
    return array('pessoa'=>$p, 'historico'=>$hist, 'exigidos'=>sgi_tr_quadro($db, $me, array('pessoa_id'=>$p['id'])));
  }

  case 'tr_pessoa_excluir': {
    sgi_tr_perm($me, 'excluir');
    $p = sgi_tr_pessoa($db, $me, $b['id'] ?? 0);
    if($db->valor("SELECT 1 FROM sgi_tr_part WHERE pessoa_id=?", array((int)$p['id']))) sgi_erro('Este colaborador já tem treinamentos registrados. Desative em vez de excluir.');
    $db->q("DELETE FROM sgi_tr_pessoas WHERE id=?", array((int)$p['id']));
    return array();
  }

  case 'tr_turmas': {
    list($in, $p) = sgi_in($me['empresas']);
    $w = array("t.empresa_id IN $in");
    if(!empty($b['empresa'])){ $w[] = 't.empresa_id=?'; $p[] = (int)$b['empresa']; }
    if(!empty($b['curso_id'])){ $w[] = 't.curso_id=?'; $p[] = (int)$b['curso_id']; }
    if(!empty($b['eficacia']) && $b['eficacia'] === 'pendente'){ $w[] = "t.eficacia IS NULL"; }
    $r = $db->q("SELECT t.*, c.nome curso, (SELECT COUNT(*) FROM sgi_tr_part pt WHERE pt.turma_id=t.id) participantes
      FROM sgi_tr_turmas t JOIN sgi_tr_cursos c ON c.id=t.curso_id WHERE ".implode(' AND ', $w)." ORDER BY t.data DESC, t.id DESC LIMIT 1000", $p);
    return array('turmas'=>$r);
  }

  case 'tr_turma_salvar': {
    sgi_tr_perm($me, 'turmas');
    $id = (int)($b['id'] ?? 0);
    if($id) sgi_tr_turma($db, $me, $id);
    $emp = (int)($b['empresa_id'] ?? 0);
    if(!$emp) sgi_erro('Escolha a empresa.');
    sgi_empresa_ok($me, $emp);
    $curso = $db->linha("SELECT * FROM sgi_tr_cursos WHERE id=?", array((int)($b['curso_id'] ?? 0)));
    if(!$curso) sgi_erro('Escolha o curso.');
    $data = sgi_data($b, 'data', true, 'data do treinamento');
    if($data > sgi_hoje()) sgi_erro('Registre a turma depois que o treinamento acontecer.');
    $part = array_values(array_unique(array_map('intval', (array)($b['participantes'] ?? array()))));
    if(!$part) sgi_erro('Marque pelo menos um participante.');
    list($inP, $pP) = sgi_in($part);
    if((int)$db->valor("SELECT COUNT(*) FROM sgi_tr_pessoas WHERE empresa_id=? AND id IN $inP", array_merge(array($emp), $pP)) !== count($part))
      sgi_erro('Há participante que não é desta empresa.');
    $c = array('empresa_id'=>$emp, 'curso_id'=>(int)$curso['id'], 'data'=>$data, 'instrutor'=>sgi_txt($b, 'instrutor', 150),
      'carga_h'=>sgi_tr_num($b, 'carga_h', 'Carga horária', 2000) ?? ($curso['carga_h'] !== null ? (float)$curso['carga_h'] : null),
      'local'=>sgi_txt($b, 'local', 150), 'obs'=>sgi_txt($b, 'obs', 2000));
    $db->inicio();
    try {
      if($id) $db->atualizar('sgi_tr_turmas', $c, $id);
      else $id = $db->inserir('sgi_tr_turmas', $c + array('eficacia_prazo'=>date('Y-m-d', strtotime($data.' +30 days')), 'criado_por'=>$me['id'], 'criado_em'=>sgi_agora()));
      $db->q("DELETE FROM sgi_tr_part WHERE turma_id=?", array($id));
      foreach($part as $pid) $db->inserir('sgi_tr_part', array('turma_id'=>$id, 'pessoa_id'=>$pid));
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    return array('id'=>$id);
  }

  case 'tr_turma_detalhe': {
    $t = sgi_tr_turma($db, $me, $b['id'] ?? 0);
    $n = sgi_nomes($db);
    $t['curso'] = $db->linha("SELECT * FROM sgi_tr_cursos WHERE id=?", array((int)$t['curso_id']));
    $t['eficacia_por_nome'] = $t['eficacia_por'] ? ($n[(int)$t['eficacia_por']] ?? null) : null;
    $t['criado_por_nome'] = $t['criado_por'] ? ($n[(int)$t['criado_por']] ?? null) : null;
    return array('turma'=>$t,
      'participantes'=>$db->q("SELECT p.id, p.nome, p.matricula, c.nome cargo FROM sgi_tr_part pt JOIN sgi_tr_pessoas p ON p.id=pt.pessoa_id
        LEFT JOIN sgi_tr_cargos c ON c.id=p.cargo_id WHERE pt.turma_id=? ORDER BY p.nome", array((int)$t['id'])),
      'anexos'=>$db->q("SELECT id, nome_original, bytes FROM sgi_anexos WHERE ref_tipo='turma' AND ref_id=?", array((int)$t['id'])));
  }

  case 'tr_turma_anexo': {
    sgi_tr_perm($me, 'turmas');
    $t = sgi_tr_turma($db, $me, $b['turma_id'] ?? 0);
    $f = sgi_guardar_arquivo($arquivos['arquivo'] ?? null);
    $db->inserir('sgi_anexos', $f + array('ref_tipo'=>'turma', 'ref_id'=>(int)$t['id'], 'enviado_por'=>$me['id'], 'enviado_em'=>sgi_agora()));
    return array();
  }

  case 'tr_eficacia': {
    sgi_tr_perm($me, 'eficacia');
    $t = sgi_tr_turma($db, $me, $b['turma_id'] ?? 0);
    $res = sgi_escolha($b, 'resultado', array('eficaz','parcial','nao_eficaz'), '');
    if($res === '') sgi_erro('Escolha o resultado da avaliação.');
    $obs = sgi_txt($b, 'obs', 2000, $res !== 'eficaz', 'como foi avaliado e o que será feito');
    $db->atualizar('sgi_tr_turmas', array('eficacia'=>$res, 'eficacia_obs'=>$obs, 'eficacia_por'=>$me['id'], 'eficacia_em'=>sgi_agora()), $t['id']);
    return array();
  }

  case 'tr_turma_excluir': {
    sgi_tr_perm($me, 'excluir');
    $t = sgi_tr_turma($db, $me, $b['id'] ?? 0);
    foreach($db->q("SELECT arquivo FROM sgi_anexos WHERE ref_tipo='turma' AND ref_id=?", array((int)$t['id'])) as $a) @unlink(sgi_pasta().'/'.basename($a['arquivo']));
    $db->q("DELETE FROM sgi_anexos WHERE ref_tipo='turma' AND ref_id=?", array((int)$t['id']));
    $db->q("DELETE FROM sgi_tr_part WHERE turma_id=?", array((int)$t['id']));
    $db->q("DELETE FROM sgi_tr_turmas WHERE id=?", array((int)$t['id']));
    return array();
  }

  case 'tr_vencimentos': {
    $todas = sgi_tr_quadro($db, $me, array('empresa'=>$b['empresa'] ?? 0, 'cargo_id'=>$b['cargo_id'] ?? 0));
    $res = array('em_dia'=>0, 'vencendo'=>0, 'vencido'=>0, 'nunca'=>0);
    foreach($todas as $x) $res[$x['situacao']]++;
    $f = array('situacao'=>(string)($b['situacao'] ?? ''), 'texto'=>mb_strtolower(trim((string)($b['texto'] ?? '')), 'UTF-8'));
    $linhas = array_values(array_filter($todas, function($x) use ($f){
      if($f['situacao'] !== '' && $x['situacao'] !== $f['situacao']) return false;
      return $f['texto'] === '' || mb_strpos(mb_strtolower($x['pessoa'].' '.$x['matricula'].' '.$x['curso'], 'UTF-8'), $f['texto']) !== false;
    }));
    $ord = array('vencido'=>0, 'nunca'=>1, 'vencendo'=>2, 'em_dia'=>3);
    usort($linhas, function($a, $b) use ($ord){ return $ord[$a['situacao']] <=> $ord[$b['situacao']] ?: strcmp((string)$a['vence'], (string)$b['vence']) ?: strcmp($a['pessoa'], $b['pessoa']); });
    list($in, $p) = sgi_in($me['empresas']);
    $efic = (int)$db->valor("SELECT COUNT(*) FROM sgi_tr_turmas WHERE empresa_id IN $in AND eficacia IS NULL AND eficacia_prazo <= ?", array_merge($p, array(sgi_hoje())));
    return array('resumo'=>$res, 'linhas'=>array_slice($linhas, 0, 3000), 'eficacia_pendente'=>$efic,
      'colaboradores'=>(int)$db->valor("SELECT COUNT(*) FROM sgi_tr_pessoas WHERE ativo=1 AND empresa_id IN $in", $p));
  }
  }
  sgi_erro('Ação desconhecida: '.$acao);
}
