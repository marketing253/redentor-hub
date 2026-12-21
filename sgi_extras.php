<?php
/* ============================================================
   sgi_extras.php — Auditorias, Calibração, Riscos, Oportunidades
   e Fornecedores. Incluído por sgi.php.

   Os cinco módulos usam o mesmo motor: um registro principal
   (sgi_reg) com campos próprios em JSON, e os acontecimentos dele
   (sgi_reg_itens): constatações de auditoria, calibrações,
   reavaliações de risco/oportunidade e avaliações de fornecedor.
   A definição de cada módulo (campos, situações, cálculo) fica em
   sgi_mods_def() e vai para a tela, que monta formulário e lista
   a partir dela — uma fonte só para servidor e tela.
   ============================================================ */

function sgi_extras_estrutura(SgiDb $db){
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_reg (
    id INT AUTO_INCREMENT PRIMARY KEY,
    modulo VARCHAR(10) NOT NULL,
    empresa_id INT NOT NULL,
    numero VARCHAR(20) NOT NULL,
    titulo VARCHAR(200) NOT NULL,
    status VARCHAR(20) NOT NULL,
    responsavel_id INT NULL,
    processo VARCHAR(80) NULL,
    data_ref DATE NULL,
    nota DECIMAL(10,2) NULL,
    dados TEXT NULL,
    criado_por INT NULL,
    criado_em DATETIME NULL,
    atualizado_em DATETIME NULL,
    UNIQUE KEY uk_numero (numero),
    KEY idx_mod (modulo, empresa_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* Participantes da reunião: cada um vê o compromisso na sua agenda. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_agd_pessoas (
    reg_id INT NOT NULL,
    usuario_id INT NOT NULL,
    KEY idx_reg (reg_id),
    KEY idx_usu (usuario_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* Quem já deu "Ciente" no aviso da reunião: o aviso some depois disso. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_agd_ciente (
    reg_id INT NOT NULL,
    usuario_id INT NOT NULL,
    em DATETIME NULL,
    KEY idx_reg (reg_id),
    KEY idx_usu (usuario_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_reg_itens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reg_id INT NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    data DATE NULL,
    nota DECIMAL(10,2) NULL,
    texto TEXT NULL,
    dados TEXT NULL,
    oc_id INT NULL,
    usuario_id INT NULL,
    em DATETIME NULL,
    KEY idx_reg (reg_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* ── Definição dos módulos ──
   campo: [rótulo, tipo, opções/extra]. Tipos: texto, longo, data, numero,
   pessoa, escolha, escala (1 a 5), processo. "lista" = aparece na tabela. */
function sgi_mods_def(){
  $escala = array('1'=>'1 · muito baixa', '2'=>'2 · baixa', '3'=>'3 · média', '4'=>'4 · alta', '5'=>'5 · muito alta');
  return array(
    'aud' => array('titulo'=>'Auditorias', 'singular'=>'auditoria', 'prefixo'=>'AUD',
      'sub'=>'Programa de auditorias internas, constatações e NC abertas a partir delas',
      'status'=>array('planejada'=>'Planejada', 'execucao'=>'Em execução', 'concluida'=>'Concluída', 'cancelada'=>'Cancelada'),
      'fluxo'=>array('planejada'=>array('execucao','cancelada'), 'execucao'=>array('concluida','planejada'), 'concluida'=>array('execucao'), 'cancelada'=>array('planejada')),
      'data_ref'=>'Data prevista', 'resp'=>'Auditor líder',
      'campos'=>array(
        'tipo'=>array('Tipo', 'escolha', array('Interna', 'Externa (certificação)', 'De fornecedor', 'De processo')),
        'avisar'=>array('Avisar quantos dias antes', 'numero', 15),
        'normas'=>array('Normas', 'texto'),
        'equipe'=>array('Equipe de auditores', 'texto'),
        'auditados'=>array('Auditados', 'texto'),
        'escopo'=>array('Escopo e critérios', 'longo'),
        'conclusao'=>array('Conclusão e pontos fortes', 'longo')),
      'lista'=>array('tipo'),
      'item'=>array('tipo'=>'constatacao', 'titulo'=>'Constatações', 'botao'=>'Registrar constatação',
        'campos'=>array(
          'classe'=>array('Classificação', 'escolha', array('nc_maior'=>'Não conformidade maior', 'nc_menor'=>'Não conformidade menor',
            'observacao'=>'Observação', 'oportunidade'=>'Oportunidade de melhoria', 'conforme'=>'Conforme')),
          'requisito'=>array('Requisito / item da norma', 'texto'),
          'evidencia'=>array('Evidência', 'longo')),
        'texto'=>'Descrição', 'data'=>'Data da constatação', 'anexo'=>'Anexo (opcional)', 'abre_oc'=>true)),

    'cal' => array('titulo'=>'Calibração', 'singular'=>'instrumento', 'prefixo'=>'INS',
      'sub'=>'Instrumentos de medição, calibrações e vencimentos',
      'status'=>array('ativo'=>'Em uso', 'reprovado'=>'Reprovado', 'manutencao'=>'Em manutenção', 'inativo'=>'Fora de uso'),
      'fluxo'=>array('ativo'=>array('manutencao','inativo'), 'reprovado'=>array('manutencao','inativo','ativo'), 'manutencao'=>array('ativo','inativo'), 'inativo'=>array('ativo')),
      'data_ref'=>'Próxima calibração', 'resp'=>'Responsável',
      'campos'=>array(
        'tag'=>array('Identificação (tag)', 'texto'),
        'tipo'=>array('Tipo de instrumento', 'texto'),
        'fabricante'=>array('Fabricante / modelo / série', 'texto'),
        'local'=>array('Local de uso', 'texto'),
        'faixa'=>array('Faixa e resolução', 'texto'),
        'criterio'=>array('Critério de aceitação (erro máximo)', 'texto'),
        'periodicidade'=>array('Calibrar a cada (meses)', 'numero'),
        'laboratorio'=>array('Laboratório habitual', 'texto')),
      'lista'=>array('tag','local'),
      'item'=>array('tipo'=>'calibracao', 'titulo'=>'Calibrações', 'botao'=>'Registrar calibração',
        'campos'=>array(
          'resultado'=>array('Resultado', 'escolha', array('aprovado'=>'Aprovado', 'reprovado'=>'Reprovado')),
          'certificado'=>array('Nº do certificado', 'texto'),
          'laboratorio'=>array('Laboratório', 'texto'),
          'erro'=>array('Erro / incerteza encontrados', 'texto')),
        'texto'=>'Observações', 'data'=>'Data da calibração', 'anexo'=>true)),

    'risco' => array('titulo'=>'Riscos', 'singular'=>'risco', 'prefixo'=>'RSC',
      'sub'=>'Riscos por processo, matriz probabilidade × impacto e tratamento',
      'status'=>array('aberto'=>'Identificado', 'tratamento'=>'Em tratamento', 'monitorado'=>'Monitorado', 'encerrado'=>'Encerrado'),
      'fluxo'=>array('aberto'=>array('tratamento','monitorado','encerrado'), 'tratamento'=>array('monitorado','encerrado'), 'monitorado'=>array('tratamento','encerrado'), 'encerrado'=>array('aberto')),
      'data_ref'=>'Próxima reavaliação', 'resp'=>'Dono do risco', 'matriz'=>true,
      'campos'=>array(
        'origem'=>array('Contexto', 'escolha', array('Interno', 'Externo')),
        'parte'=>array('Parte interessada', 'texto'),
        'causa'=>array('Causa', 'longo'),
        'consequencia'=>array('Consequência', 'longo'),
        'controles'=>array('Controles existentes', 'longo'),
        'probabilidade'=>array('Probabilidade', 'escala', $escala),
        'impacto'=>array('Impacto', 'escala', $escala),
        'tratamento'=>array('Tratamento', 'escolha', array('Mitigar', 'Evitar', 'Transferir', 'Aceitar')),
        'plano'=>array('Plano de tratamento', 'longo')),
      'lista'=>array('origem'),
      'item'=>array('tipo'=>'avaliacao', 'titulo'=>'Reavaliações', 'botao'=>'Reavaliar',
        'campos'=>array('probabilidade'=>array('Probabilidade', 'escala', $escala), 'impacto'=>array('Impacto', 'escala', $escala)),
        'texto'=>'Comentário', 'abre_oc'=>true)),

    'oport' => array('titulo'=>'Oportunidades', 'singular'=>'oportunidade', 'prefixo'=>'OPT',
      'sub'=>'Oportunidades de melhoria, benefício × viabilidade e acompanhamento',
      'status'=>array('aberto'=>'Identificada', 'tratamento'=>'Em implantação', 'monitorado'=>'Implantada', 'encerrado'=>'Descartada'),
      'fluxo'=>array('aberto'=>array('tratamento','encerrado'), 'tratamento'=>array('monitorado','encerrado'), 'monitorado'=>array('tratamento'), 'encerrado'=>array('aberto')),
      'data_ref'=>'Próxima revisão', 'resp'=>'Responsável', 'matriz'=>true,
      'campos'=>array(
        'origem'=>array('Contexto', 'escolha', array('Interno', 'Externo')),
        'parte'=>array('Parte interessada', 'texto'),
        'beneficio'=>array('Benefício esperado', 'longo'),
        'probabilidade'=>array('Viabilidade', 'escala', $escala),
        'impacto'=>array('Benefício', 'escala', $escala),
        'tratamento'=>array('Decisão', 'escolha', array('Aproveitar', 'Estudar', 'Aguardar', 'Não aproveitar')),
        'plano'=>array('Plano de ação', 'longo')),
      'lista'=>array('origem'),
      'item'=>array('tipo'=>'avaliacao', 'titulo'=>'Revisões', 'botao'=>'Revisar',
        'campos'=>array('probabilidade'=>array('Viabilidade', 'escala', $escala), 'impacto'=>array('Benefício', 'escala', $escala)),
        'texto'=>'Comentário', 'abre_oc'=>true)),

    /* Agenda do SGI: reuniões do ano (análise crítica, CIPA, equipe…).
       As auditorias do módulo Auditorias aparecem junto no calendário. */
    'agd' => array('titulo'=>'Agenda', 'singular'=>'compromisso', 'prefixo'=>'AGD',
      'sub'=>'Reuniões e auditorias do ano',
      'status'=>array('agendada'=>'Agendada', 'realizada'=>'Realizada', 'adiada'=>'Adiada', 'cancelada'=>'Cancelada'),
      'fluxo'=>array('agendada'=>array('realizada','adiada','cancelada'), 'adiada'=>array('agendada','cancelada'),
                     'realizada'=>array('agendada'), 'cancelada'=>array('agendada')),
      'data_ref'=>'Data', 'resp'=>'Responsável',
      'campos'=>array(
        'tipo'=>array('Tipo', 'escolha', array('Reunião de análise crítica', 'Reunião do SGI', 'Reunião de equipe', 'Reunião da CIPA',
          'Treinamento', 'Auditoria interna', 'Auditoria externa', 'Visita / inspeção', 'Compromisso pessoal', 'Outro')),
        'hora_ini'=>array('Início', 'hora'),
        'hora_fim'=>array('Término', 'hora'),
        'local'=>array('Local', 'sala'),
        'pessoas'=>array('Participantes', 'pessoas'),
        'participantes'=>array('Convidados de fora (opcional)', 'texto'),
        'pauta'=>array('Pauta', 'longo')),
      'lista'=>array('tipo', 'hora_ini', 'local'),
      'item'=>array('tipo'=>'ata', 'titulo'=>'Atas', 'botao'=>'Registrar ata', 'data'=>'Data da reunião', 'anexo'=>true,
        'campos'=>array('presentes'=>array('Presentes', 'texto')),
        'texto'=>'Ata / decisões')),

    /* Pasta de registros: os registros do dia a dia (AOC, AFC, ordem de
       serviço…) entram por data, com o arquivo, e ficam guardados pelo
       prazo da pasta. */
    'pasta' => array('titulo'=>'Registros', 'singular'=>'pasta', 'prefixo'=>'PST',
      'sub'=>'Pastas de registros do dia a dia, com arquivo e prazo de guarda',
      'status'=>array('ativa'=>'Em uso', 'encerrada'=>'Encerrada'),
      'fluxo'=>array('ativa'=>array('encerrada'), 'encerrada'=>array('ativa')),
      'data_ref'=>'Conferir a pasta em', 'resp'=>'Responsável pela pasta',
      'campos'=>array(
        'formulario'=>array('Formulário de origem (código)', 'texto'),
        'guarda'=>array('Guardar cada registro por (anos)', 'numero'),
        'local'=>array('Onde fica o original', 'texto'),
        'descarte'=>array('Depois do prazo', 'escolha', array('Fragmentar', 'Reciclar', 'Mandar ao arquivo morto', 'Apagar o arquivo digital')),
        'obs'=>array('Observações', 'longo')),
      'lista'=>array('formulario', 'guarda'),
      'item'=>array('tipo'=>'registro', 'titulo'=>'Registros', 'botao'=>'Incluir registro', 'data'=>'Data do registro', 'anexo'=>'Arquivo do registro (opcional)',
        'campos'=>array('ident'=>array('Nº / identificação', 'texto')),
        'texto'=>'Descrição')),

    'forn' => array('titulo'=>'Fornecedores', 'singular'=>'fornecedor', 'prefixo'=>'FOR',
      'sub'=>'Qualificação, avaliação periódica e bloqueio de fornecedores',
      'status'=>array('avaliacao'=>'Em qualificação', 'homologado'=>'Homologado', 'restricao'=>'Homologado com restrição', 'bloqueado'=>'Bloqueado', 'inativo'=>'Inativo'),
      'fluxo'=>array('avaliacao'=>array('homologado','restricao','bloqueado'), 'homologado'=>array('restricao','bloqueado','inativo'),
                     'restricao'=>array('homologado','bloqueado','inativo'), 'bloqueado'=>array('avaliacao','homologado','inativo'), 'inativo'=>array('avaliacao')),
      'data_ref'=>'Próxima avaliação', 'resp'=>'Responsável', 'nota'=>true,
      'campos'=>array(
        'cnpj'=>array('CNPJ', 'texto'),
        'fornece'=>array('O que fornece', 'texto'),
        'criticidade'=>array('Criticidade', 'escolha', array('Crítico', 'Não crítico')),
        'contato'=>array('Contato', 'texto'),
        'telefone'=>array('Telefone', 'texto'),
        'email'=>array('E-mail', 'texto'),
        'certificacoes'=>array('Certificações / documentos e validade', 'longo')),
      'lista'=>array('fornece','criticidade'),
      'item'=>array('tipo'=>'avaliacao', 'titulo'=>'Avaliações', 'botao'=>'Avaliar',
        'campos'=>array(
          'qualidade'=>array('Qualidade', 'numero'), 'prazo'=>array('Prazo de entrega', 'numero'),
          'atendimento'=>array('Atendimento', 'numero'), 'preco'=>array('Preço', 'numero'),
          'documentacao'=>array('Documentação', 'numero')),
        'texto'=>'Comentário', 'notas'=>true, 'abre_oc'=>true)),

  );
}

/* Permissões de cada módulo novo (entram em sgi_permissoes). */
function sgi_mods_perms(){
  return array(
    'aud'=>array('titulo'=>'Auditorias', 'itens'=>array('cadastrar'=>'Planejar e editar auditorias', 'itens'=>'Registrar constatações',
      'abrir_oc'=>'Abrir NC a partir de constatação', 'status'=>'Mudar a situação', 'excluir'=>'Excluir auditoria', 'pendencia_outros'=>'Ver pendências dos outros')),
    'cal'=>array('titulo'=>'Calibração', 'itens'=>array('cadastrar'=>'Cadastrar instrumentos', 'itens'=>'Registrar calibração',
      'status'=>'Mudar a situação', 'excluir'=>'Excluir instrumento', 'pendencia_outros'=>'Ver pendências dos outros')),
    'risco'=>array('titulo'=>'Riscos', 'itens'=>array('cadastrar'=>'Cadastrar e editar riscos', 'itens'=>'Reavaliar',
      'abrir_oc'=>'Abrir ocorrência a partir do risco', 'status'=>'Mudar a situação', 'excluir'=>'Excluir risco', 'pendencia_outros'=>'Ver pendências dos outros')),
    'oport'=>array('titulo'=>'Oportunidades', 'itens'=>array('cadastrar'=>'Cadastrar e editar oportunidades', 'itens'=>'Revisar',
      'abrir_oc'=>'Abrir ocorrência a partir da oportunidade', 'status'=>'Mudar a situação', 'excluir'=>'Excluir oportunidade', 'pendencia_outros'=>'Ver pendências dos outros')),
    'agd'=>array('titulo'=>'Agenda', 'itens'=>array('cadastrar'=>'Cadastrar e editar compromissos', 'itens'=>'Registrar ata',
      'status'=>'Mudar a situação', 'excluir'=>'Excluir compromisso', 'pendencia_outros'=>'Ver pendências dos outros')),
    'pasta'=>array('titulo'=>'Registros', 'itens'=>array('cadastrar'=>'Criar e editar pastas', 'itens'=>'Incluir registro',
      'status'=>'Encerrar ou reabrir pasta', 'excluir'=>'Excluir pasta', 'pendencia_outros'=>'Ver pendências dos outros')),
    'forn'=>array('titulo'=>'Fornecedores', 'itens'=>array('cadastrar'=>'Cadastrar e editar fornecedores', 'itens'=>'Avaliar fornecedor',
      'abrir_oc'=>'Abrir NC de fornecedor', 'status'=>'Homologar ou bloquear', 'excluir'=>'Excluir fornecedor', 'pendencia_outros'=>'Ver pendências dos outros')),
  );
}

/* ── Cálculos ── */
function sgi_reg_nivel_matriz($nota){
  if($nota === null) return null;
  $n = (float)$nota;
  return $n >= 17 ? 'critico' : ($n >= 10 ? 'alto' : ($n >= 5 ? 'medio' : 'baixo'));
}
function sgi_reg_media($dados, $campos){
  $s = 0; $q = 0;
  foreach(array_keys($campos) as $k){ if(isset($dados[$k]) && $dados[$k] !== '' && $dados[$k] !== null){ $s += (float)$dados[$k]; $q++; } }
  return $q ? round($s / $q, 2) : null;
}
/* Situação calculada para a lista: em dia, vence em 30 dias, vencido. */
function sgi_reg_situacao($r, $def){
  $hoje = sgi_hoje();
  $parado = array('cancelada','concluida','inativo','encerrado','bloqueado');
  if(in_array($r['status'], $parado, true) || !$r['data_ref']) return null;
  if($r['modulo'] === 'aud' && $r['status'] !== 'planejada') return null;
  if($r['modulo'] === 'agd' && $r['status'] !== 'agendada') return null;
  if($r['data_ref'] < $hoje) return 'vencido';
  if($r['data_ref'] <= date('Y-m-d', strtotime('+'.sgi_reg_aviso_dias($r).' days'))) return 'vencendo';
  return 'em_dia';
}
/* Quantos dias antes da data o registro entra nas pendências (e no aviso
   diário). Auditoria: o campo "Avisar quantos dias antes" (padrão 15). */
function sgi_reg_aviso_dias($r){
  if(($r['modulo'] ?? '') !== 'aud') return 30;
  $d = is_array($r['dados'] ?? null) ? $r['dados'] : (json_decode((string)($r['dados'] ?? ''), true) ?: array());
  return isset($d['avisar']) && $d['avisar'] !== '' ? max(0, min(365, (int)$d['avisar'])) : 15;
}
/* Agenda → Auditorias: o que foi marcado na Agenda com o tipo "Auditoria"
   vira registro do módulo Auditorias (é lá que o responsável realiza). */
function sgi_agd_para_aud(SgiDb $db, $d){
  $n = sgi_nomes($db);
  $equipe = array();
  foreach((array)($d['pessoas'] ?? array()) as $u) if(isset($n[(int)$u])) $equipe[] = $n[(int)$u];
  if(!empty($d['participantes'])) $equipe[] = $d['participantes'];
  $hi = $d['hora_ini'] ?? ''; $hf = $d['hora_fim'] ?? ''; $lo = $d['local'] ?? '';
  $quando = trim(($hi ? 'Horário: '.$hi.($hf ? ' às '.$hf : '') : '').($lo ? ($hi ? ' · ' : '').'Local: '.$lo : ''));
  $escopo = trim((string)($d['pauta'] ?? '')."\n".$quando);
  return array('tipo'=>stripos((string)($d['tipo'] ?? ''), 'extern') !== false ? 'Externa (certificação)' : 'Interna', 'avisar'=>15,
    'normas'=>null, 'equipe'=>$equipe ? mb_substr(implode(', ', $equipe), 0, 300, 'UTF-8') : null, 'auditados'=>null,
    'escopo'=>$escopo !== '' ? mb_substr($escopo, 0, 4000, 'UTF-8') : null, 'conclusao'=>null);
}
/* Move as auditorias que já estavam na Agenda (sem ata registrada). */
function sgi_agd_mover_auditorias(SgiDb $db){
  /* As novas já nascem no módulo Auditorias: isto só arruma as antigas, uma vez. */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='agd_aud_movidas'") !== null) return;
  try { $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('agd_aud_movidas', ?)", array(sgi_agora())); } catch(Throwable $e){ return; }
  $st = array('agendada'=>'planejada', 'adiada'=>'planejada', 'realizada'=>'concluida', 'cancelada'=>'cancelada');
  $def = sgi_reg_def('aud');
  foreach($db->q("SELECT * FROM sgi_reg WHERE modulo='agd' AND dados LIKE ?", array('%"tipo":"Auditoria%')) as $r){
    if($db->valor("SELECT id FROM sgi_reg_itens WHERE reg_id=? LIMIT 1", array((int)$r['id']))) continue;
    $d = json_decode($r['dados'] ?: '{}', true) ?: array();
    if(stripos((string)($d['tipo'] ?? ''), 'Auditoria') !== 0) continue;
    $num = sgi_reg_numero($db, $def);
    $db->atualizar('sgi_reg', array('modulo'=>'aud', 'numero'=>$num, 'status'=>$st[$r['status']] ?? 'planejada',
      'dados'=>json_encode(sgi_agd_para_aud($db, $d), JSON_UNESCAPED_UNICODE), 'atualizado_em'=>sgi_agora()), $r['id']);
    sgi_hist($db, 'reg', $r['id'], null, 'Cadastrada na Agenda como '.$r['numero'].' e movida para Auditorias como '.$num.'.');
  }
}

function sgi_reg_def($mod){
  $d = sgi_mods_def();
  if(!isset($d[$mod])) sgi_erro('Módulo desconhecido.');
  return $d[$mod];
}
/* $escrita: para alterar, vale sempre a empresa do usuário. Participar de
   uma reunião de outra empresa dá para ver e dar ciente, não para mudar. */
function sgi_reg_carregar(SgiDb $db, $me, $id, $mod = null, $escrita = false){
  $r = $db->linha("SELECT * FROM sgi_reg WHERE id=?", array((int)$id));
  if(!$r || ($mod && $r['modulo'] !== $mod)) sgi_erro('Registro não encontrado.');
  sgi_exige_modulo($me, $r['modulo']);
  /* Agenda: cada um só vê as reuniões em que está envolvido (marcou, é o
     responsável ou participante). As outras nem aparecem. */
  if($r['modulo'] === 'agd'){
    if(!sgi_agd_envolvido($db, $r, $me['id'])) sgi_erro('Registro não encontrado.');
    if(!$escrita) return $r;
  }
  sgi_empresa_ok($me, $r['empresa_id']);
  return $r;
}
function sgi_agd_envolvido(SgiDb $db, $r, $uid){
  return (int)($r['criado_por'] ?? 0) === (int)$uid || sgi_agd_participa($db, $r, $uid);
}
/* Ids das reuniões em que a pessoa está envolvida. */
function sgi_agd_meus_ids(SgiDb $db, $uid){
  $ids = array_map('intval', array_column($db->q("SELECT id FROM sgi_reg WHERE modulo='agd' AND (criado_por=? OR responsavel_id=?)", array((int)$uid, (int)$uid)), 'id'));
  $ids = array_merge($ids, array_map('intval', array_column($db->q("SELECT reg_id FROM sgi_agd_pessoas WHERE usuario_id=?", array((int)$uid)), 'reg_id')));
  return array_values(array_unique($ids));
}
/* Quem está ocupado: para cada pessoa, outra reunião agendada no mesmo dia
   com horário que encosta (sem término conta 1 hora). Não mostra o
   assunto da outra reunião, que pode ser pessoal. */
function sgi_agd_ocupados(SgiDb $db, $pessoas, $datas, $ini, $fim, $ignorar = array()){
  if(!$ini || !$pessoas || !$datas) return array();
  $n = sgi_nomes($db); $out = array();
  list($inD, $pD) = sgi_in($datas);
  $regs = $db->q("SELECT id, data_ref, responsavel_id, criado_por, dados FROM sgi_reg WHERE modulo='agd' AND status='agendada' AND data_ref IN $inD", $pD);
  foreach($regs as $x){
    if(in_array((int)$x['id'], $ignorar, true)) continue;
    $d = json_decode($x['dados'] ?: '{}', true) ?: array();
    if(empty($d['hora_ini'])) continue;
    $f1 = $fim ?: date('H:i', strtotime($x['data_ref'].' '.$ini.' +1 hour'));
    $xf = !empty($d['hora_fim']) ? $d['hora_fim'] : date('H:i', strtotime($x['data_ref'].' '.$d['hora_ini'].' +1 hour'));
    if(!($ini < $xf && $d['hora_ini'] < $f1)) continue;
    $env = array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_agd_pessoas WHERE reg_id=?", array((int)$x['id'])), 'usuario_id'));
    $env[] = (int)$x['responsavel_id']; $env[] = (int)$x['criado_por'];
    foreach($pessoas as $u){
      if(!in_array((int)$u, $env, true)) continue;
      $out[] = array('id'=>(int)$u, 'nome'=>$n[(int)$u] ?? '?', 'data'=>$x['data_ref'], 'ini'=>$d['hora_ini'], 'fim'=>$xf);
    }
  }
  usort($out, function($a, $b){ return strcmp($a['nome'].$a['data'].$a['ini'], $b['nome'].$b['data'].$b['ini']); });
  return $out;
}
/* Lembrete: reuniões de hoje da pessoa que começam nos próximos 10 minutos. */
function sgi_agd_lembretes(SgiDb $db, $uid){
  $agora = time(); $out = array();
  foreach($db->q("SELECT * FROM sgi_reg WHERE modulo='agd' AND status='agendada' AND data_ref=?", array(date('Y-m-d', $agora))) as $r){
    $d = json_decode($r['dados'] ?: '{}', true) ?: array();
    if(empty($d['hora_ini'])) continue;
    $falta = strtotime($r['data_ref'].' '.$d['hora_ini']) - $agora;
    if($falta < -60 || $falta > 600) continue;
    if(!sgi_agd_envolvido($db, $r, $uid)) continue;
    $out[] = array('id'=>(int)$r['id'], 'numero'=>$r['numero'], 'titulo'=>$r['titulo'], 'hora'=>$d['hora_ini'], 'hora_fim'=>$d['hora_fim'] ?? '',
      'local'=>$d['local'] ?? '', 'min'=>max(0, (int)ceil($falta / 60)));
  }
  return $out;
}
function sgi_agd_participa(SgiDb $db, $r, $uid){
  return (int)$r['responsavel_id'] === (int)$uid || (bool)$db->valor("SELECT reg_id FROM sgi_agd_pessoas WHERE reg_id=? AND usuario_id=?", array((int)$r['id'], (int)$uid));
}
function sgi_agd_ligar(SgiDb $db, $regId, $ids){
  $db->q("DELETE FROM sgi_agd_pessoas WHERE reg_id=?", array((int)$regId));
  foreach($ids as $u) $db->q("INSERT INTO sgi_agd_pessoas (reg_id, usuario_id) VALUES (?, ?)", array((int)$regId, (int)$u));
}
/* Salas de reunião (Configurações → lista; "+ Nova sala" no cadastro). */
/* Salas: as da empresa (Configurações; de fábrica Sala Angelo Gulin e Sala
   João Gulin) para todos, mais as que a própria pessoa cadastrou. A sala
   que alguém cria fica só na lista dela, para a lista não crescer para todos. */
function sgi_agd_salas(SgiDb $db, $uid = 0){
  $l = json_decode(sgi_cfg($db)['agd_salas'] ?? '[]', true);
  $l = is_array($l) ? array_values(array_filter(array_map('strval', $l))) : array();
  return $uid ? array_values(array_unique(array_merge($l, sgi_agd_salas_minhas($db, $uid)))) : $l;
}
function sgi_agd_salas_minhas(SgiDb $db, $uid){
  $l = json_decode((string)$db->valor("SELECT valor FROM sgi_config WHERE chave=?", array('agdsalas_u_'.(int)$uid)) ?: '[]', true);
  return is_array($l) ? array_values(array_filter(array_map('strval', $l))) : array();
}
function sgi_agd_salas_gravar(SgiDb $db, $uid, $l){
  $k = 'agdsalas_u_'.(int)$uid;
  $db->q("DELETE FROM sgi_config WHERE chave=?", array($k));
  $db->q("INSERT INTO sgi_config (chave, valor) VALUES (?, ?)", array($k, json_encode(array_values($l), JSON_UNESCAPED_UNICODE)));
}
/* A mesma sala no mesmo dia com horário que encosta: devolve o conflito. */
function sgi_agd_conflito(SgiDb $db, $local, $data, $ini, $fim, $ignorar = 0){
  if(!$local || !$data || !$ini) return null;
  $fim = $fim ?: date('H:i', strtotime($data.' '.$ini.' +1 hour'));
  foreach($db->q("SELECT id, numero, titulo, dados FROM sgi_reg WHERE modulo='agd' AND status IN ('agendada','adiada') AND data_ref=? AND id<>?", array($data, (int)$ignorar)) as $x){
    $d = json_decode($x['dados'] ?: '{}', true) ?: array();
    if(mb_strtolower(trim($d['local'] ?? ''), 'UTF-8') !== mb_strtolower(trim($local), 'UTF-8') || empty($d['hora_ini'])) continue;
    $xf = !empty($d['hora_fim']) ? $d['hora_fim'] : date('H:i', strtotime($data.' '.$d['hora_ini'].' +1 hour'));
    if($ini < $xf && $d['hora_ini'] < $fim) return $x + array('ini'=>$d['hora_ini'], 'fim'=>$xf);
  }
  return null;
}
function sgi_reg_perm($me, $mod, $item){ sgi_exige_perm($me, $mod.'.'.$item, $item === 'pendencia_outros' ? 'leitor' : ($item === 'excluir' ? 'gestor' : 'membro')); }

/* Limpa os campos conforme a definição. */
function sgi_reg_limpar(SgiDb $db, $campos, $entrada){
  $out = array();
  foreach($campos as $k => $c){
    if($c[1] === 'pessoas'){
      $ids = array_values(array_unique(array_filter(array_map('intval', (array)($entrada[$k] ?? array())))));
      foreach($ids as $u) if(!$db->valor("SELECT id FROM sgi_usuarios WHERE id=? AND ativo=1", array($u))) sgi_erro($c[0].': pessoa não encontrada.');
      $out[$k] = $ids; continue;
    }
    $v = isset($entrada[$k]) && !is_array($entrada[$k]) ? trim((string)$entrada[$k]) : '';
    if($v === ''){ $out[$k] = null; continue; }
    switch($c[1]){
      case 'longo': $v = mb_substr($v, 0, 4000, 'UTF-8'); break;
      case 'numero':
        $v = str_replace(',', '.', $v);
        if(!is_numeric($v)) sgi_erro($c[0].': use um número.');
        $v = (float)$v; if($v < 0 || $v > 100000) sgi_erro($c[0].': valor fora do limite.'); break;
      case 'escala': if(!in_array($v, array('1','2','3','4','5'), true)) sgi_erro($c[0].': escolha de 1 a 5.'); $v = (int)$v; break;
      case 'escolha':
        $ops = $c[2]; $chaves = array_keys($ops) === range(0, count($ops) - 1) ? $ops : array_keys($ops);
        if(!in_array($v, array_map('strval', $chaves), true)) sgi_erro($c[0].': opção inválida.'); break;
      case 'hora':
        if(!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) sgi_erro($c[0].': hora inválida (use 09:30).'); break;
      case 'data':
        $d = DateTime::createFromFormat('Y-m-d', $v); if(!$d || $d->format('Y-m-d') !== $v) sgi_erro('Data inválida em '.$c[0].'.'); break;
      default: $v = mb_substr($v, 0, 300, 'UTF-8');
    }
    $out[$k] = $v;
  }
  return $out;
}

function sgi_reg_numero(SgiDb $db, $def){
  $ano = date('Y'); $pre = $def['prefixo'].'-'.$ano.'-';
  /* O maior número pela parte numérica: comparando texto, "…-999" ficava
     maior que "…-1000" e a numeração travava no milésimo do ano. */
  $ult = $db->valor("SELECT MAX(CAST(".($db->drv === 'sqlite' ? 'SUBSTR' : 'SUBSTRING')."(numero, ?) AS ".($db->drv === 'sqlite' ? 'INTEGER' : 'UNSIGNED').")) FROM sgi_reg WHERE numero LIKE ?",
    array(strlen($pre) + 1, $pre.'%'));
  $seq = (int)$ult + 1;
  return $pre.str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
}

/* Próxima data a partir de um acontecimento (calibração, avaliação). */
function sgi_reg_proxima($r, $def, $dados, $data){
  $base = $data ?: sgi_hoje();
  if($r['modulo'] === 'cal'){
    $m = (int)($dados['periodicidade'] ?? 0) ?: 12;
    return date('Y-m-d', strtotime($base.' +'.$m.' months'));
  }
  if($r['modulo'] === 'forn'){
    $crit = ($dados['criticidade'] ?? '') === 'Crítico';
    return date('Y-m-d', strtotime($base.' +'.($crit ? 6 : 12).' months'));
  }
  return date('Y-m-d', strtotime($base.' +12 months'));
}

/* Datas da repetição: a partir da primeira, a cada semana, quinzena ou
   N meses, até a data final (no máximo 60). No mês sem o dia (31 em
   abril, por exemplo) cai no último dia do mês. */
function sgi_agd_repeticoes($ini, $freq, $ate){
  $passo = array('semanal'=>array('d', 7), 'quinzenal'=>array('d', 14), 'mensal'=>array('m', 1), 'bimestral'=>array('m', 2),
                 'trimestral'=>array('m', 3), 'semestral'=>array('m', 6));
  if(!isset($passo[$freq])) sgi_erro('Repetição inválida.');
  list($tipo, $n) = $passo[$freq];
  $y = (int)substr($ini, 0, 4); $m = (int)substr($ini, 5, 2); $d = (int)substr($ini, 8, 2);
  $out = array();
  for($k = 1; count($out) < 60; $k++){
    if($tipo === 'd') $dt = date('Y-m-d', strtotime($ini.' +'.($k * $n).' days'));
    else {
      $mm = $m - 1 + $k * $n; $yy = $y + intdiv($mm, 12); $mm = $mm % 12 + 1;
      $dt = sprintf('%04d-%02d-%02d', $yy, $mm, min($d, cal_dias($yy, $mm)));
    }
    if($dt > $ate) break;
    $out[] = $dt;
  }
  return $out;
}
/* As repetições de uma reunião nascem juntas: mesmo título, autor e hora de cadastro. */
function sgi_agd_grupo(SgiDb $db, $r){
  return array_map('intval', array_column($db->q("SELECT id FROM sgi_reg WHERE modulo='agd' AND titulo=? AND criado_por=? AND criado_em=?",
    array($r['titulo'], $r['criado_por'], $r['criado_em'])), 'id')) ?: array((int)$r['id']);
}
function sgi_agd_dar_ciente(SgiDb $db, $ids, $uid){
  foreach($ids as $id)
    if(!$db->valor("SELECT reg_id FROM sgi_agd_ciente WHERE reg_id=? AND usuario_id=?", array((int)$id, (int)$uid)))
      try { $db->q("INSERT INTO sgi_agd_ciente (reg_id, usuario_id, em) VALUES (?, ?, ?)", array((int)$id, (int)$uid, date('Y-m-d H:i:s'))); }
      catch(Throwable $e){ /* clique duplo: o primeiro já gravou */ }
}
function sgi_agd_ciente_pendente(SgiDb $db, $r, $uid){
  return $r['modulo'] === 'agd' && $r['status'] === 'agendada' && (string)$r['data_ref'] >= sgi_hoje()
    && sgi_agd_participa($db, $r, $uid)
    && !$db->valor("SELECT reg_id FROM sgi_agd_ciente WHERE reg_id=? AND usuario_id=?", array((int)$r['id'], (int)$uid));
}
function cal_dias($y, $m){ return (int)date('t', mktime(0, 0, 0, $m, 1, $y)); }

/* ══════════ Ações ══════════ */
function sgi_reg_executar(SgiDb $db, $me, $acao, $b, $arquivos){
  $L = sgi_listas();
  switch($acao){

  case 'reg_lista': {
    $mod = (string)($b['modulo'] ?? ''); $def = sgi_reg_def($mod);
    sgi_exige_modulo($me, $mod);
    if(!empty($me['nivel_id']) && !sgi_pode($me, $mod.'._modulo')) sgi_erro('Sem acesso ao módulo.');
    if($mod === 'aud' || $mod === 'agd') sgi_agd_mover_auditorias($db);
    list($in, $p) = sgi_in($me['empresas']);
    $w = array("modulo=?", "empresa_id IN $in"); array_unshift($p, $mod);
    if($mod === 'agd'){ list($inM, $p) = sgi_in(sgi_agd_meus_ids($db, $me['id'])); $w = array("modulo=?", "id IN $inM"); array_unshift($p, $mod); }
    if(!empty($b['empresa'])){ $w[] = 'empresa_id=?'; $p[] = (int)$b['empresa']; }
    if(!empty($b['status']) && isset($def['status'][(string)$b['status']])){ $w[] = 'status=?'; $p[] = (string)$b['status']; }
    if(!empty($b['texto'])){ $t = '%'.mb_substr((string)$b['texto'], 0, 80, 'UTF-8').'%'; $w[] = '(numero LIKE ? OR titulo LIKE ? OR dados LIKE ?)'; array_push($p, $t, $t, $t); }
    $n = sgi_nomes($db); $itens = array();
    foreach($db->q("SELECT * FROM sgi_reg WHERE ".implode(' AND ', $w)." ORDER BY (data_ref IS NULL), data_ref, numero LIMIT 1000", $p) as $r){
      $r['dados'] = json_decode($r['dados'] ?: '{}', true) ?: array();
      $r['responsavel'] = $r['responsavel_id'] ? ($n[(int)$r['responsavel_id']] ?? '?') : null;
      $r['situacao'] = sgi_reg_situacao($r, $def);
      $r['nivel'] = !empty($def['matriz']) ? sgi_reg_nivel_matriz($r['nota']) : null;
      $itens[] = $r;
    }
    return array('itens'=>$itens);
  }

  case 'reg_detalhe': {
    $r = sgi_reg_carregar($db, $me, $b['id'] ?? 0); $def = sgi_reg_def($r['modulo']);
    $n = sgi_nomes($db);
    $r['dados'] = json_decode($r['dados'] ?: '{}', true) ?: array();
    $r['responsavel'] = $r['responsavel_id'] ? ($n[(int)$r['responsavel_id']] ?? '?') : null;
    $r['situacao'] = sgi_reg_situacao($r, $def);
    $r['nivel'] = !empty($def['matriz']) ? sgi_reg_nivel_matriz($r['nota']) : null;
    $itens = $db->q("SELECT * FROM sgi_reg_itens WHERE reg_id=? ORDER BY (data IS NULL), data DESC, id DESC", array((int)$r['id']));
    $ocs = array();
    foreach($itens as &$i){
      $i['dados'] = json_decode($i['dados'] ?: '{}', true) ?: array();
      $i['usuario'] = $n[(int)$i['usuario_id']] ?? '?';
      if($i['oc_id']) $ocs[] = (int)$i['oc_id'];
      $i['anexos'] = $db->q("SELECT id, nome_original, bytes FROM sgi_anexos WHERE ref_tipo='reg_item' AND ref_id=?", array((int)$i['id']));
    }
    unset($i);
    $num = array();
    if($ocs){ list($inO, $pO) = sgi_in($ocs); foreach($db->q("SELECT id, numero, status FROM sgi_ocorrencias WHERE id IN $inO", $pO) as $o) $num[(int)$o['id']] = $o; }
    foreach($itens as &$i) $i['oc'] = $i['oc_id'] ? ($num[(int)$i['oc_id']] ?? null) : null;
    unset($i);
    $hist = $db->q("SELECT usuario_id, texto, em FROM sgi_historico WHERE ref_tipo='reg' AND ref_id=? ORDER BY id DESC", array((int)$r['id']));
    foreach($hist as &$h) $h['usuario'] = $n[(int)$h['usuario_id']] ?? 'Sistema';
    unset($h);
    if($r['modulo'] === 'agd') $r['ciente_pendente'] = sgi_agd_ciente_pendente($db, $r, $me['id']);
    return array('registro'=>$r, 'itens'=>$itens, 'historico'=>$hist);
  }

  case 'reg_salvar': {
    $id = (int)($b['id'] ?? 0);
    if($id){ $r = sgi_reg_carregar($db, $me, $id, null, true); $mod = $r['modulo']; } else { $mod = (string)($b['modulo'] ?? ''); }
    $def = sgi_reg_def($mod);
    sgi_exige_modulo($me, $mod); sgi_reg_perm($me, $mod, 'cadastrar');
    $emp = (int)($b['empresa_id'] ?? ($id ? $r['empresa_id'] : 0));
    if(!$emp) sgi_erro('Escolha a empresa.');
    sgi_empresa_ok($me, $emp);
    $dados = sgi_reg_limpar($db, $def['campos'], (array)($b['dados'] ?? array()));
    if(!$id && $mod === 'agd' && stripos((string)$dados['tipo'], 'Auditoria') === 0){
      if(!empty($b['repetir'])) sgi_erro('Auditoria não se repete: cadastre uma data de cada vez.');
      $mod = 'aud'; $def = sgi_reg_def('aud');
      sgi_exige_modulo($me, 'aud'); sgi_reg_perm($me, 'aud', 'cadastrar');
      $dados = sgi_agd_para_aud($db, $dados);
    }
    if($mod === 'aud') $dados['avisar'] = $dados['avisar'] === null ? 15 : (int)min(365, $dados['avisar']);
    $c = array('empresa_id'=>$emp,
      'titulo'=>sgi_txt($b, 'titulo', 200, true, $mod === 'forn' ? 'razão social' : ($mod === 'cal' ? 'nome do instrumento' : 'título')),
      'responsavel_id'=>sgi_usuario_valido($db, $b['responsavel_id'] ?? null),
      'processo'=>sgi_txt($b, 'processo', 80),
      'data_ref'=>sgi_data($b, 'data_ref', false, $def['data_ref']),
      'dados'=>json_encode($dados, JSON_UNESCAPED_UNICODE), 'atualizado_em'=>sgi_agora());
    if(!empty($def['matriz'])) $c['nota'] = ($dados['probabilidade'] && $dados['impacto']) ? $dados['probabilidade'] * $dados['impacto'] : null;
    if($mod === 'cal' && !$c['data_ref'] && $id === 0) $c['data_ref'] = null;
    if($mod === 'agd'){
      if($dados['hora_ini'] && $dados['hora_fim'] && $dados['hora_fim'] <= $dados['hora_ini']) sgi_erro('O término precisa ser depois do início.');
      $cf = sgi_agd_conflito($db, $dados['local'], $c['data_ref'], $dados['hora_ini'], $dados['hora_fim'], $id);
      if($cf) sgi_erro($dados['local'].' já está reservada em '.date('d/m/Y', strtotime($c['data_ref'])).' das '.$cf['ini'].' às '.$cf['fim'].' ('.$cf['numero'].' · '.$cf['titulo'].').');
      /* Agenda das pessoas: quem já tem reunião no horário. Sem gravar,
         devolve a lista; a tela pergunta e manda de novo com ignorar_ocupados. */
      if(empty($b['ignorar_ocupados']) && $c['data_ref'] && $dados['hora_ini']){
        $quem = array_values(array_unique(array_filter(array_merge((array)$dados['pessoas'], array((int)$c['responsavel_id'])))));
        $dts = array($c['data_ref']);
        if(!$id && !empty($b['repetir'])) $dts = array_merge($dts, sgi_agd_repeticoes($c['data_ref'], (string)$b['repetir'],
          sgi_data($b, 'repetir_ate', false, 'repetir até') ?: substr($c['data_ref'], 0, 4).'-12-31'));
        $ign = $id ? array($id) : array();
        $oc = sgi_agd_ocupados($db, $quem, array_slice($dts, 0, 61), $dados['hora_ini'], $dados['hora_fim'], $ign);
        if($oc) return array('ocupados'=>$oc);
      }
    }
    if($id){
      /* Dados e participantes mudam juntos (a lista da tabela é cópia do campo). */
      $db->inicio();
      try {
        $db->atualizar('sgi_reg', $c, $id);
        if($mod === 'agd') sgi_agd_ligar($db, $id, $dados['pessoas']);
        $db->fim();
      } catch(Exception $e){ $db->desfaz(); throw $e; }
      sgi_hist($db, 'reg', $id, $me, 'Dados atualizados.');
      return array('id'=>$id);
    }
    $c['modulo'] = $mod;
    $c['numero'] = sgi_reg_numero($db, $def);
    $c['status'] = array_keys($def['status'])[0];
    $c['criado_por'] = $me['id']; $c['criado_em'] = sgi_agora();
    /* Agenda: repetir a reunião pelo ano (gera um compromisso por data). */
    $datas = array();
    if($mod === 'agd' && !empty($b['repetir'])){
      if(!$c['data_ref']) sgi_erro('Escolha a data da primeira reunião para repetir.');
      $ate = sgi_data($b, 'repetir_ate', false, 'repetir até') ?: substr($c['data_ref'], 0, 4).'-12-31';
      if($ate < $c['data_ref']) sgi_erro('A data final da repetição está antes da primeira reunião.');
      if($ate > date('Y-m-d', strtotime($c['data_ref'].' +2 years'))) sgi_erro('Repita por no máximo 2 anos.');
      $datas = sgi_agd_repeticoes($c['data_ref'], (string)$b['repetir'], $ate);
      foreach($datas as $dt){
        $cf = sgi_agd_conflito($db, $dados['local'], $dt, $dados['hora_ini'], $dados['hora_fim']);
        if($cf) sgi_erro($dados['local'].' já está reservada em '.date('d/m/Y', strtotime($dt)).' das '.$cf['ini'].' às '.$cf['fim'].' ('.$cf['numero'].'). Mude o horário ou a sala.');
      }
    }
    $db->inicio();
    try {
      $novo = $db->inserir('sgi_reg', $c);
      if($mod === 'agd'){ sgi_agd_ligar($db, $novo, $dados['pessoas']); sgi_agd_dar_ciente($db, array($novo), $me['id']); }
      sgi_hist($db, 'reg', $novo, $me, ucfirst($def['singular']).' cadastrado como '.$c['numero'].'.');
      $primeiro = $c['numero'];
      foreach($datas as $dt){
        $c['numero'] = sgi_reg_numero($db, $def); $c['data_ref'] = $dt;
        $x = $db->inserir('sgi_reg', $c);
        sgi_agd_ligar($db, $x, $dados['pessoas']); sgi_agd_dar_ciente($db, array($x), $me['id']);
        sgi_hist($db, 'reg', $x, $me, 'Cadastrado como '.$c['numero'].' (repetição de '.$primeiro.').');
      }
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    return array('id'=>$novo, 'numero'=>$primeiro, 'repetidos'=>count($datas), 'modulo'=>$mod);
  }

  case 'reg_status': {
    $r = sgi_reg_carregar($db, $me, $b['id'] ?? 0, null, true); $def = sgi_reg_def($r['modulo']);
    sgi_reg_perm($me, $r['modulo'], 'status');
    $para = (string)($b['para'] ?? '');
    if(!isset($def['status'][$para]) || !in_array($para, $def['fluxo'][$r['status']] ?? array(), true))
      sgi_erro('Não dá para passar de "'.$def['status'][$r['status']].'" para essa situação.');
    $obs = sgi_txt($b, 'obs', 1000, in_array($para, array('cancelada','bloqueado','reprovado','inativo','encerrado'), true), 'motivo');
    $db->atualizar('sgi_reg', array('status'=>$para, 'atualizado_em'=>sgi_agora()), $r['id']);
    sgi_hist($db, 'reg', $r['id'], $me, 'Situação: '.$def['status'][$r['status']].' → '.$def['status'][$para].($obs ? '. '.$obs : '.'));
    return array();
  }

  case 'reg_item_salvar': {
    $r = sgi_reg_carregar($db, $me, $b['reg_id'] ?? 0, null, true); $def = sgi_reg_def($r['modulo']); $it = $def['item'];
    sgi_reg_perm($me, $r['modulo'], 'itens');
    if(in_array($r['status'], array('cancelada','inativo','encerrado','encerrada'), true)) sgi_erro('Reabra o registro antes.');
    if($r['modulo'] === 'aud' && $r['status'] === 'planejada') sgi_erro('Inicie a auditoria (Em execução) antes de registrar constatações.');
    $dados = sgi_reg_limpar($db, $it['campos'], (array)($b['dados'] ?? array()));
    $texto = sgi_txt($b, 'texto', 4000, $r['modulo'] === 'aud', $it['texto']);
    $data = sgi_data($b, 'data', !empty($it['data']) && $r['modulo'] !== 'aud', $it['data'] ?? 'data') ?: sgi_hoje();
    if($data > sgi_hoje()) sgi_erro('A data não pode ser no futuro.');
    $nota = null;
    foreach($it['campos'] as $k => $c) if(($c[1] === 'escolha' || $c[1] === 'escala') && $dados[$k] === null && $k !== 'classe') sgi_erro('Preencha: '.$c[0].'.');
    if($r['modulo'] === 'aud' && !$dados['classe']) sgi_erro('Escolha a classificação da constatação.');
    if(!empty($def['matriz'])) $nota = $dados['probabilidade'] * $dados['impacto'];
    if(!empty($it['notas'])){
      foreach(array_keys($it['campos']) as $k){
        if($dados[$k] === null) sgi_erro('Dê nota para '.$it['campos'][$k][0].'.');
        if($dados[$k] > 10) sgi_erro('As notas vão de 0 a 10.');
      }
      $nota = sgi_reg_media($dados, $it['campos']);
    }
    /* O anexo é conferido e guardado antes: se for recusado, o item não fica gravado. */
    $fAnexo = (!empty($arquivos['arquivo']) && !empty($it['anexo']) && ($arquivos['arquivo']['error'] ?? 4) !== 4) ? sgi_guardar_arquivo($arquivos['arquivo']) : null;
    $db->inicio();
    try {
      $iid = $db->inserir('sgi_reg_itens', array('reg_id'=>(int)$r['id'], 'tipo'=>$it['tipo'], 'data'=>$data, 'nota'=>$nota,
        'texto'=>$texto, 'dados'=>json_encode($dados, JSON_UNESCAPED_UNICODE), 'usuario_id'=>$me['id'], 'em'=>sgi_agora()));
      $rd = json_decode($r['dados'] ?: '{}', true) ?: array();
      $upd = array('atualizado_em'=>sgi_agora());
      $txt = '';
      if($r['modulo'] === 'cal'){
        $upd['data_ref'] = sgi_reg_proxima($r, $def, $rd, $data);
        $upd['status'] = $dados['resultado'] === 'reprovado' ? 'reprovado' : ($r['status'] === 'reprovado' ? 'ativo' : $r['status']);
        $txt = 'Calibração em '.date('d/m/Y', strtotime($data)).': '.($dados['resultado'] === 'reprovado' ? 'reprovado' : 'aprovado').'. Próxima até '.date('d/m/Y', strtotime($upd['data_ref'])).'.';
      } elseif(!empty($def['matriz'])){
        $rd['probabilidade'] = $dados['probabilidade']; $rd['impacto'] = $dados['impacto'];
        $upd['dados'] = json_encode($rd, JSON_UNESCAPED_UNICODE); $upd['nota'] = $nota;
        $upd['data_ref'] = sgi_reg_proxima($r, $def, $rd, $data);
        $txt = 'Reavaliado: '.$dados['probabilidade'].' × '.$dados['impacto'].' = '.$nota.'.';
      } elseif($r['modulo'] === 'forn'){
        $upd['nota'] = $nota; $upd['data_ref'] = sgi_reg_proxima($r, $def, $rd, $data);
        $txt = 'Avaliação com nota '.number_format($nota, 1, ',', '').'. '.($nota >= 7 ? 'Sugestão: homologar.' : ($nota >= 5 ? 'Sugestão: homologar com restrição.' : 'Sugestão: bloquear.'));
      } elseif($r['modulo'] === 'agd'){
        if($r['status'] === 'agendada' || $r['status'] === 'adiada') $upd['status'] = 'realizada';
        $txt = 'Ata registrada (reunião de '.date('d/m/Y', strtotime($data)).').';
      } elseif($r['modulo'] === 'pasta'){
        $txt = 'Registro incluído: '.(($dados['ident'] ?? '') !== '' ? $dados['ident'].' · ' : '').date('d/m/Y', strtotime($data)).'.';
      } else {
        $txt = 'Constatação: '.$def['item']['campos']['classe'][2][$dados['classe']].'.';
      }
      $db->atualizar('sgi_reg', $upd, $r['id']);
      sgi_hist($db, 'reg', $r['id'], $me, $txt);
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    if($fAnexo) $db->inserir('sgi_anexos', $fAnexo + array('ref_tipo'=>'reg_item', 'ref_id'=>$iid, 'enviado_por'=>$me['id'], 'enviado_em'=>sgi_agora()));
    return array('id'=>$iid, 'nota'=>$nota);
  }

  /* Realizar a auditoria: o auditor líder (ou quem muda a situação) informa a
     data em que foi auditada, a evidência e o anexo; ela fica Concluída. */
  case 'reg_aud_realizar': {
    $r = sgi_reg_carregar($db, $me, $b['id'] ?? 0, 'aud', true);
    if((int)$r['responsavel_id'] !== (int)$me['id']) sgi_reg_perm($me, 'aud', 'status');
    if(!in_array($r['status'], array('planejada','execucao'), true)) sgi_erro('Esta auditoria não está planejada nem em execução.');
    $data = sgi_data($b, 'data', true, 'data em que foi auditada');
    if($data > sgi_hoje()) sgi_erro('A data não pode ser no futuro.');
    $texto = sgi_txt($b, 'texto', 4000, true, 'evidência');
    $tem = !empty($arquivos['arquivo']) && ($arquivos['arquivo']['error'] ?? 4) !== 4;
    $f = $tem ? sgi_guardar_arquivo($arquivos['arquivo']) : null;
    $db->inicio();
    try {
      $iid = $db->inserir('sgi_reg_itens', array('reg_id'=>(int)$r['id'], 'tipo'=>'realizacao', 'data'=>$data, 'nota'=>null,
        'texto'=>$texto, 'dados'=>'{}', 'usuario_id'=>$me['id'], 'em'=>sgi_agora()));
      if($f) $db->inserir('sgi_anexos', $f + array('ref_tipo'=>'reg_item', 'ref_id'=>$iid, 'enviado_por'=>$me['id'], 'enviado_em'=>sgi_agora()));
      $rd = json_decode($r['dados'] ?: '{}', true) ?: array(); $rd['realizada_em'] = $data;
      $db->atualizar('sgi_reg', array('status'=>'concluida', 'dados'=>json_encode($rd, JSON_UNESCAPED_UNICODE), 'atualizado_em'=>sgi_agora()), $r['id']);
      sgi_hist($db, 'reg', $r['id'], $me, 'Auditoria realizada em '.date('d/m/Y', strtotime($data)).($f ? ', com anexo' : '').'. Situação: Concluída.');
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    return array('id'=>$iid);
  }

  /* Abre uma ocorrência (NC ou melhoria) a partir de uma constatação,
     reavaliação ou avaliação, e liga as duas. */
  case 'reg_abrir_oc': {
    $i = $db->linha("SELECT * FROM sgi_reg_itens WHERE id=?", array((int)($b['item_id'] ?? 0)));
    if(!$i) sgi_erro('Item não encontrado.');
    $r = sgi_reg_carregar($db, $me, $i['reg_id']); $def = sgi_reg_def($r['modulo']);
    if(empty($def['item']['abre_oc'])) sgi_erro('Este módulo não abre ocorrência.');
    sgi_reg_perm($me, $r['modulo'], 'abrir_oc');
    sgi_exige_perm($me, 'nc.nova', 'leitor');
    if($i['oc_id']) sgi_erro('Já existe uma ocorrência ligada a este item.');
    $d = json_decode($i['dados'] ?: '{}', true) ?: array();
    $tipo = $r['modulo'] === 'oport' || in_array($d['classe'] ?? '', array('oportunidade','observacao'), true) ? 'melhoria' : 'nc';
    $origem = array('aud'=>'Auditoria interna', 'cal'=>'Processo interno', 'risco'=>'Processo interno', 'oport'=>'Sugestão de colaborador', 'forn'=>'Fornecedor')[$r['modulo']];
    $desc = $r['numero'].' · '.$r['titulo']."\n".($i['texto'] ?: '');
    if($r['modulo'] === 'aud') $desc .= ($d['requisito'] ? "\nRequisito: ".$d['requisito'] : '').($d['evidencia'] ? "\nEvidência: ".$d['evidencia'] : '');
    if($r['modulo'] === 'forn') $desc .= "\nNota da avaliação: ".number_format((float)$i['nota'], 1, ',', '');
    $grav = ($d['classe'] ?? '') === 'nc_maior' ? 'alta' : 'media';
    $titulo = sgi_txt($b, 'titulo', 200) ?: mb_substr(($r['modulo'] === 'aud' ? 'Auditoria '.$r['numero'].': ' : $r['numero'].': ').($i['texto'] ?: $r['titulo']), 0, 200, 'UTF-8');
    $c = sgi_oc_campos($db, array('titulo'=>$titulo, 'descricao'=>$desc, 'origem'=>$origem, 'gravidade'=>$grav, 'processo'=>$r['processo']), $tipo);
    list($novo, $numero) = sgi_oc_criar($db, $me, $r['empresa_id'], $tipo, $c);
    $db->atualizar('sgi_reg_itens', array('oc_id'=>$novo), $i['id']);
    sgi_hist($db, 'ocorrencia', $novo, $me, 'Aberta a partir de '.$r['numero'].'.');
    sgi_hist($db, 'reg', $r['id'], $me, 'Ocorrência '.$numero.' aberta.');
    return array('id'=>$novo, 'numero'=>$numero);
  }

  /* Calendário do ano: compromissos da Agenda e, para quem vê o módulo
     Auditorias, as auditorias com data prevista no ano. */
  case 'reg_agenda': {
    sgi_exige_modulo($me, 'agd');
    sgi_agd_mover_auditorias($db);
    $ano = (int)($b['ano'] ?? date('Y'));
    if($ano < 2000 || $ano > 2100) sgi_erro('Ano inválido.');
    $ids = $me['empresas'];
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $ids = array((int)$b['empresa']); }
    list($in, $p) = sgi_in($ids);
    $mods = array('agd');
    if(sgi_pode_modulo($me, 'aud')) $mods[] = 'aud';
    list($inM, $pM) = sgi_in($mods);
    $n = sgi_nomes($db); $def = sgi_mods_def(); $out = array();
    $part = array_map('intval', array_column($db->q("SELECT reg_id FROM sgi_agd_pessoas WHERE usuario_id=?", array($me['id'])), 'reg_id'));
    $part = array_values(array_unique(array_merge($part, sgi_agd_meus_ids($db, $me['id']))));
    $extra = '';
    if($part){ list($inP, $pP) = sgi_in($part); $extra = " OR id IN $inP"; } else $pP = array();
    foreach($db->q("SELECT * FROM sgi_reg WHERE modulo IN $inM AND (empresa_id IN $in$extra) AND data_ref >= ? AND data_ref <= ? ORDER BY data_ref, numero",
                   array_merge($pM, $p, $pP, array($ano.'-01-01', $ano.'-12-31'))) as $r){
      $d = json_decode($r['dados'] ?: '{}', true) ?: array();
      $pes = array_map('intval', (array)($d['pessoas'] ?? array()));
      $minha = (int)$r['responsavel_id'] === $me['id'] || in_array((int)$r['id'], $part, true) || ($r['modulo'] === 'agd' && (int)$r['criado_por'] === $me['id']);
      if($r['modulo'] === 'agd' && !$minha) continue;
      $out[] = array('id'=>(int)$r['id'], 'modulo'=>$r['modulo'], 'numero'=>$r['numero'], 'titulo'=>$r['titulo'], 'status'=>$r['status'],
        'data'=>$r['data_ref'], 'tipo'=>$r['modulo'] === 'aud' ? 'Auditoria '.mb_strtolower(preg_replace('/ \(.*$/', '', $d['tipo'] ?? 'interna'), 'UTF-8') : ($d['tipo'] ?? ''),
        'hora'=>$d['hora_ini'] ?? '', 'hora_fim'=>$d['hora_fim'] ?? '', 'local'=>$d['local'] ?? '', 'empresa_id'=>(int)$r['empresa_id'],
        'responsavel'=>$r['responsavel_id'] ? ($n[(int)$r['responsavel_id']] ?? '?') : null, 'situacao'=>sgi_reg_situacao($r, $def[$r['modulo']]),
        'minha'=>$minha, 'n_pessoas'=>count($pes));
    }
    return array('itens'=>$out, 'ano'=>$ano, 'com_auditorias'=>in_array('aud', $mods, true));
  }

  /* "Ciente" no aviso da reunião: vale para todas as datas da mesma repetição. */
  case 'reg_agd_ciente': {
    $r = sgi_reg_carregar($db, $me, $b['id'] ?? 0);
    if($r['modulo'] !== 'agd') sgi_erro('Só reuniões da agenda têm ciente.');
    if(!sgi_agd_participa($db, $r, $me['id'])) sgi_erro('Você não está nesta reunião.');
    $ids = array();
    foreach(sgi_agd_grupo($db, $r) as $id){
      $x = $db->linha("SELECT id, responsavel_id FROM sgi_reg WHERE id=?", array($id));
      if($x && sgi_agd_participa($db, $x, $me['id'])) $ids[] = $id;
    }
    sgi_agd_dar_ciente($db, $ids, $me['id']);
    return array('n'=>count($ids));
  }

  /* Nova sala de reunião (quem cadastra compromissos pode incluir). */
  case 'reg_agd_sala': {
    sgi_exige_modulo($me, 'agd'); sgi_reg_perm($me, 'agd', 'cadastrar');
    $nome = sgi_txt($b, 'nome', 80, true, 'nome da sala');
    foreach(sgi_agd_salas($db, $me['id']) as $x) if(mb_strtolower($x, 'UTF-8') === mb_strtolower($nome, 'UTF-8')) sgi_erro('Essa sala já está na sua lista.');
    $l = sgi_agd_salas_minhas($db, $me['id']); $l[] = $nome;
    sgi_agd_salas_gravar($db, $me['id'], $l);
    return array('salas'=>sgi_agd_salas($db, $me['id']));
  }

  case 'reg_excluir': {
    $r = sgi_reg_carregar($db, $me, $b['id'] ?? 0, null, true);
    sgi_reg_perm($me, $r['modulo'], 'excluir');
    if(trim((string)($b['confirmar'] ?? '')) !== $r['numero']) sgi_erro('Para excluir, digite o número '.$r['numero'].'.');
    $arqs = array();
    $db->inicio();
    try {
      foreach($db->q("SELECT id FROM sgi_reg_itens WHERE reg_id=?", array((int)$r['id'])) as $x){
        foreach($db->q("SELECT arquivo FROM sgi_anexos WHERE ref_tipo='reg_item' AND ref_id=?", array((int)$x['id'])) as $an) $arqs[] = $an['arquivo'];
        $db->q("DELETE FROM sgi_anexos WHERE ref_tipo='reg_item' AND ref_id=?", array((int)$x['id']));
      }
      $db->q("DELETE FROM sgi_reg_itens WHERE reg_id=?", array((int)$r['id']));
      $db->q("DELETE FROM sgi_reg WHERE id=?", array((int)$r['id']));
      $db->q("DELETE FROM sgi_agd_pessoas WHERE reg_id=?", array((int)$r['id']));
      $db->q("DELETE FROM sgi_agd_ciente WHERE reg_id=?", array((int)$r['id']));
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    foreach($arqs as $arq) @unlink(sgi_pasta().'/'.basename((string)$arq));
    sgi_hist($db, 'reg', $r['id'], $me, 'Excluído: '.$r['numero'].' · '.$r['titulo']);
    return array();
  }
  }
  sgi_erro('Ação desconhecida: '.$acao);
}

/* Pendências dos módulos novos para o painel ("Com você"). */
function sgi_reg_pendencias(SgiDb $db, $me){
  $out = array(); $def = sgi_mods_def();
  list($in, $p) = sgi_in($me['empresas']);
  $lim = date('Y-m-d', strtotime('+365 days'));
  foreach($db->q("SELECT id, modulo, numero, titulo, status, data_ref, dados FROM sgi_reg WHERE responsavel_id=? AND empresa_id IN $in
                  AND data_ref IS NOT NULL AND data_ref <= ? ORDER BY data_ref", array_merge(array($me['id']), $p, array($lim))) as $r){
    if(!isset($def[$r['modulo']]) || $r['modulo'] === 'agd') continue;
    if(!empty($me['mods_off']) && in_array($r['modulo'], $me['mods_off'], true)) continue;
    if(!sgi_pode_modulo($me, $r['modulo'])) continue;
    $r['situacao'] = sgi_reg_situacao($r, $def[$r['modulo']]);
    if(!$r['situacao'] || $r['situacao'] === 'em_dia') continue;
    $acao = array('aud'=>'Realizar auditoria', 'cal'=>'Calibrar', 'risco'=>'Reavaliar risco', 'oport'=>'Revisar oportunidade', 'forn'=>'Avaliar fornecedor', 'pasta'=>'Conferir a pasta', 'agd'=>'Reunião')[$r['modulo']];
    $out[] = array('id'=>(int)$r['id'], 'modulo'=>$r['modulo'], 'numero'=>$r['numero'], 'titulo'=>$r['titulo'], 'acao'=>$acao, 'prazo'=>$r['data_ref']);
  }
  /* Agenda: o aviso aparece uma vez, ao ser marcada, até a pessoa dar "Ciente".
     As datas de uma mesma repetição viram um aviso só. */
  if(sgi_pode_modulo($me, 'agd')){
    $grupos = array();
    foreach($db->q("SELECT DISTINCT r.id, r.numero, r.titulo, r.data_ref, r.responsavel_id, r.criado_por, r.criado_em FROM sgi_reg r
                    LEFT JOIN sgi_agd_pessoas p ON p.reg_id=r.id AND p.usuario_id=?
                    LEFT JOIN sgi_agd_ciente c ON c.reg_id=r.id AND c.usuario_id=?
                    WHERE r.modulo='agd' AND r.status='agendada' AND r.data_ref >= ? AND c.reg_id IS NULL
                      AND (r.responsavel_id=? OR p.usuario_id IS NOT NULL)
                    ORDER BY r.data_ref, r.id", array($me['id'], $me['id'], sgi_hoje(), $me['id'])) as $r){
      $k = $r['titulo'].'|'.$r['criado_por'].'|'.$r['criado_em'];
      if(isset($grupos[$k])){ $grupos[$k]['mais']++; continue; }
      $grupos[$k] = array('id'=>(int)$r['id'], 'modulo'=>'agd', 'numero'=>$r['numero'], 'titulo'=>$r['titulo'],
        'acao'=>(int)$r['responsavel_id'] === (int)$me['id'] ? 'Reunião marcada' : 'Convite para reunião', 'prazo'=>$r['data_ref'], 'mais'=>0, 'aviso'=>true);
    }
    foreach($grupos as $g){
      if($g['mais']) $g['titulo'] .= ' (+'.$g['mais'].' data'.($g['mais'] > 1 ? 's' : '').')';
      $out[] = $g;
    }
  }
  return $out;
}
function sgi_pode_modulo($me, $mod){
  if(!empty($me['mods_off']) && in_array($mod, $me['mods_off'], true)) return false;
  return empty($me['nivel_id']) || sgi_pode($me, $mod.'._modulo');
}
