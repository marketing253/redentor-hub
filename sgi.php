<?php
date_default_timezone_set('America/Sao_Paulo');
/* ============================================================
   sgi.php — API do SGI (Sistema de Gestão Integrada)
   Coloque na MESMA PASTA do index.html. As tabelas nascem sozinhas.

   O QUE O MÓDULO COBRE (fase 1)
   -----------------------------
     · Documentos   — POPs, instruções, formulários, com versão,
                      aprovação e ciência de leitura
     · Ocorrências  — não conformidade (RNC), reclamação de passageiro
                      e oportunidade de melhoria, com análise de causa
                      e verificação de eficácia
     · Ações        — plano de ação de cada ocorrência, com responsável,
                      prazo e evidência
     · Indicadores  — meta e lançamento mensal por empresa
     · Painel       — o que está vencido, o que está pendente, e comigo

   QUEM PODE O QUÊ
   ---------------
   Três papéis, gravados em sgi_acessos (um por usuário do Hub):
     · gestor  — a Qualidade central: vê as empresas todas, aprova
                 documento, verifica eficácia, encerra RNC, configura.
                 Administrador do Hub é sempre gestor.
     · membro  — trabalha nas empresas dele: registra, analisa, monta
                 plano de ação, lança indicador, envia documento.
     · leitor  — lê documento vigente, acompanha e registra ocorrência.
                 Qualquer pessoa precisa poder apontar um problema.
   Usuário do Hub sem linha em sgi_acessos não entra no módulo.

   POR QUE O BANCO PASSA POR UMA CLASSE
   ------------------------------------
   O resto do Hub escapa texto na mão com real_escape_string. Aqui tudo
   vai por consulta preparada — e a mesma classe fala com SQLite, o que
   permite testar o módulo inteiro sem um MySQL rodando
   (testes/sgi_teste.php).
   ============================================================ */

define('SGI_SCHEMA', 45);
/* Senha de primeiro acesso (e de quando o gestor reseta). Quem entra com
   ela é obrigado a criar a própria senha antes de continuar. */
define('SGI_SENHA_INICIAL', '12345678');
define('SGI_MAX_BYTES', 25 * 1024 * 1024);

class SgiErro extends Exception {}
function sgi_erro($m){ throw new SgiErro($m); }
require_once __DIR__.'/sgi_extras.php';
require_once __DIR__.'/sgi_chat.php';
require_once __DIR__.'/sgi_app.php';
require_once __DIR__.'/sgi_push.php';
require_once __DIR__.'/sgi_central.php';

/* ══════════════ CLIENTE DA 8ON ══════════════
   Em /c/<slug>/ (sgi_cliente.php) o SGI roda para uma empresa cliente,
   com banco e marca dela. Sem cliente (o SGI da Redentor), estas funções
   devolvem exatamente o que sempre foi usado. */
function sgi_cliente(){ return function_exists('sgic_atual') ? sgic_atual() : null; }
function sgi_marca(){ $c = sgi_cliente(); return $c ? 'SGI '.$c['nome'] : 'SGI Redentor'; }
function sgi_salas_padrao(){ return sgi_cliente() ? array('Sala de reuniões') : array('Sala Angelo Gulin', 'Sala João Gulin'); }
/* Logo do cliente para o e-mail: só PNG ou JPG (o Outlook não mostra SVG). [bytes, tipo, largura, altura] */
function sgi_cliente_logo_email(){
  $c = sgi_cliente();
  if(!$c || !preg_match('#^data:image/(png|jpeg);base64,(.+)$#s', sgic_logo($c['slug']), $m)) return null;
  $b = base64_decode($m[2]); $d = @getimagesizefromstring($b);
  if(!$d || !$d[0] || !$d[1]) return null;
  return array($b, 'image/'.$m[1], min(200, max(24, (int)round(56 * $d[0] / $d[1]))), 56);
}
/* Texto, assunto ou HTML de e-mail com a marca do cliente no lugar da Redentor. */
function sgi_marca_texto($t){
  $c = sgi_cliente();
  if(!$c) return $t;
  $nome = htmlspecialchars($c['nome'], ENT_QUOTES, 'UTF-8');
  $lg = sgi_cliente_logo_email();
  if($lg) $t = str_replace(array('width="94" height="56" alt="Redentor"', 'width:94px;height:56px'),
    array('width="'.$lg[2].'" height="56" alt="'.$nome.'"', 'width:'.$lg[2].'px;height:56px'), $t);
  else $t = preg_replace('#<img src="cid:logo"[^>]*>#', '<span style="font-family:Segoe UI,Arial,sans-serif;font-size:18px;font-weight:bold;color:#3B4192">'.$nome.'</span>', $t);
  $t = str_replace(array('SGI Redentor', 'alt="Redentor"'), array(sgi_marca(), 'alt="'.$nome.'"'), $t);
  return sgic_trocar_cores($t, $c);
}

/* ══════════════ BANCO ══════════════ */

class SgiDb {
  public $drv;
  private $c;

  function __construct($c){
    $this->c = $c;
    $this->drv = ($c instanceof PDO) ? 'sqlite' : 'mysql';
    if($this->drv === 'sqlite') $c->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  }

  /* Executa e devolve as linhas (SELECT) ou [] (demais). */
  function q($sql, $p = array()){
    $p = array_values($p);
    if($this->drv === 'sqlite'){
      $st = $this->c->prepare($sql);
      $st->execute($p);
      $this->afetadas = $st->rowCount();
      return $st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : array();
    }
    $st = $this->c->prepare($sql);
    if(!$st) throw new Exception('SQL: '.$this->c->error);
    if($p){
      $tipos = '';
      foreach($p as $i => $v){
        if(is_bool($v)) $p[$i] = $v ? 1 : 0;
        $tipos .= is_int($v) || is_bool($v) ? 'i' : (is_float($v) ? 'd' : 's');
      }
      $st->bind_param($tipos, ...$p);
    }
    if(!$st->execute()) throw new Exception('SQL: '.$st->error);
    $this->afetadas = $st->affected_rows;
    $r = $st->get_result();
    $linhas = $r ? $r->fetch_all(MYSQLI_ASSOC) : array();
    $st->close();
    return $linhas;
  }
  public $afetadas = 0;

  function linha($sql, $p = array()){ $r = $this->q($sql, $p); return $r ? $r[0] : null; }
  function valor($sql, $p = array()){ $r = $this->linha($sql, $p); return $r ? reset($r) : null; }
  function id(){ return (int)($this->drv === 'sqlite' ? $this->c->lastInsertId() : $this->c->insert_id); }

  function inserir($tabela, $dados){
    $cols = array_keys($dados);
    $this->q("INSERT INTO $tabela (".implode(',', $cols).") VALUES (".implode(',', array_fill(0, count($cols), '?')).")",
             array_values($dados));
    return $this->id();
  }
  function atualizar($tabela, $dados, $id){
    $sets = array();
    foreach(array_keys($dados) as $c) $sets[] = "$c=?";
    $v = array_values($dados); $v[] = (int)$id;
    $this->q("UPDATE $tabela SET ".implode(',', $sets)." WHERE id=?", $v);
  }

  function inicio(){ $this->drv === 'sqlite' ? $this->c->beginTransaction() : $this->c->begin_transaction(); }
  function fim(){ $this->c->commit(); }
  function pdo(){ return $this->drv === 'sqlite' ? $this->c : null; }
  function desfaz(){ $this->drv === 'sqlite' ? $this->c->rollBack() : $this->c->rollback(); }

  /* DDL escrito em MySQL; no SQLite dos testes, traduz o pouco que muda. */
  function ddl($sql){
    if($this->drv === 'sqlite'){
      $sql = str_replace('INT AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
      $sql = preg_replace('/,\s*KEY \w+ \([^)]*\)/', '', $sql);
      $sql = preg_replace('/UNIQUE KEY \w+ \(/', 'UNIQUE (', $sql);
      $sql = preg_replace('/\)\s*ENGINE=.*$/s', ')', $sql);
      $this->c->exec($sql);
      return;
    }
    if(!$this->c->query($sql)) throw new Exception('Criação de tabela: '.$this->c->error);
  }
}

function sgi_hoje(){ return date('Y-m-d'); }
function sgi_agora(){ return date('Y-m-d H:i:s'); }

/* ══════════════ ESTRUTURA ══════════════ */

function sgi_estrutura(SgiDb $db){
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_config (
    chave VARCHAR(60) NOT NULL PRIMARY KEY,
    valor TEXT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  /* As tabelas só são conferidas quando a versão do esquema muda — não a
     cada chamada, como faz o TV Indoor: são treze CREATE por pedido. */
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") >= SGI_SCHEMA) return;

  $t = array();
  $t[] = "CREATE TABLE IF NOT EXISTS sgi_empresas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    sigla VARCHAR(20) NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    ordem INT NOT NULL DEFAULT 0
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_acessos (
    usuario_id INT NOT NULL PRIMARY KEY,
    papel VARCHAR(20) NOT NULL,
    empresas TEXT NULL,
    atualizado_em DATETIME NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_documentos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NULL,
    codigo VARCHAR(40) NOT NULL,
    titulo VARCHAR(200) NOT NULL,
    tipo VARCHAR(40) NOT NULL,
    processo VARCHAR(80) NULL,
    normas VARCHAR(60) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'rascunho',
    versao_vigente INT NULL,
    revisao_meses INT NOT NULL DEFAULT 12,
    revisar_em DATE NULL,
    exige_ciencia TINYINT(1) NOT NULL DEFAULT 0,
    criado_por INT NULL,
    criado_em DATETIME NULL,
    atualizado_em DATETIME NULL,
    UNIQUE KEY uk_codigo (codigo),
    KEY idx_revisar (revisar_em)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_doc_versoes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    documento_id INT NOT NULL,
    versao INT NOT NULL,
    arquivo VARCHAR(120) NOT NULL,
    nome_original VARCHAR(200) NOT NULL,
    mime VARCHAR(100) NULL,
    bytes INT NOT NULL DEFAULT 0,
    alteracao TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pendente',
    enviado_por INT NULL,
    enviado_em DATETIME NULL,
    decidido_por INT NULL,
    decidido_em DATETIME NULL,
    parecer TEXT NULL,
    UNIQUE KEY uk_versao (documento_id, versao)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_doc_ciencias (
    id INT AUTO_INCREMENT PRIMARY KEY,
    documento_id INT NOT NULL,
    versao INT NOT NULL,
    usuario_id INT NOT NULL,
    em DATETIME NULL,
    UNIQUE KEY uk_ciencia (documento_id, versao, usuario_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_ocorrencias (
    id INT AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    numero VARCHAR(20) NOT NULL,
    ano INT NOT NULL,
    seq INT NOT NULL,
    titulo VARCHAR(200) NOT NULL,
    descricao TEXT NULL,
    origem VARCHAR(60) NULL,
    origem_id INT NULL,
    norma VARCHAR(10) NULL,
    processo VARCHAR(80) NULL,
    local VARCHAR(120) NULL,
    data_fato DATE NULL,
    gravidade VARCHAR(10) NOT NULL DEFAULT 'media',
    status VARCHAR(20) NOT NULL DEFAULT 'aberta',
    responsavel_id INT NULL,
    prazo DATE NULL,
    acao_imediata TEXT NULL,
    classificacao VARCHAR(20) NULL,
    requisito VARCHAR(200) NULL,
    indicador_ccq VARCHAR(120) NULL,
    causa_metodo VARCHAR(20) NULL,
    causa_dados TEXT NULL,
    causa_raiz TEXT NULL,
    eficacia VARCHAR(10) NULL,
    eficacia_obs TEXT NULL,
    verificado_por INT NULL,
    verificado_em DATETIME NULL,
    encerrada_em DATETIME NULL,
    canal VARCHAR(40) NULL,
    linha VARCHAR(40) NULL,
    veiculo VARCHAR(20) NULL,
    reclamante VARCHAR(120) NULL,
    contato VARCHAR(120) NULL,
    protocolo_externo VARCHAR(40) NULL,
    resposta TEXT NULL,
    respondida_em DATETIME NULL,
    aberta_por INT NULL,
    criado_em DATETIME NULL,
    atualizado_em DATETIME NULL,
    UNIQUE KEY uk_numero (numero),
    KEY idx_empresa (empresa_id, status)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_acoes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ocorrencia_id INT NOT NULL,
    tipo VARCHAR(20) NOT NULL DEFAULT 'corretiva',
    descricao TEXT NOT NULL,
    responsavel_id INT NULL,
    prazo DATE NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pendente',
    evidencia TEXT NULL,
    concluida_em DATETIME NULL,
    criado_por INT NULL,
    criado_em DATETIME NULL,
    KEY idx_oc (ocorrencia_id),
    KEY idx_resp (responsavel_id, status)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_anexos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_tipo VARCHAR(20) NOT NULL,
    ref_id INT NOT NULL,
    arquivo VARCHAR(120) NOT NULL,
    nome_original VARCHAR(200) NOT NULL,
    mime VARCHAR(100) NULL,
    bytes INT NOT NULL DEFAULT 0,
    enviado_por INT NULL,
    enviado_em DATETIME NULL,
    KEY idx_ref (ref_tipo, ref_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_historico (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_tipo VARCHAR(20) NOT NULL,
    ref_id INT NOT NULL,
    usuario_id INT NULL,
    tipo VARCHAR(20) NOT NULL DEFAULT 'evento',
    texto TEXT NOT NULL,
    em DATETIME NULL,
    KEY idx_ref (ref_tipo, ref_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_indicadores (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(150) NOT NULL,
    descricao TEXT NULL,
    unidade VARCHAR(20) NULL,
    sentido VARCHAR(10) NOT NULL DEFAULT 'maior',
    meta DECIMAL(18,6) NULL,
    casas INT NOT NULL DEFAULT 1,
    norma VARCHAR(10) NULL,
    processo VARCHAR(80) NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    ordem INT NOT NULL DEFAULT 0
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  $t[] = "CREATE TABLE IF NOT EXISTS sgi_ind_valores (
    id INT AUTO_INCREMENT PRIMARY KEY,
    indicador_id INT NOT NULL,
    empresa_id INT NOT NULL,
    competencia CHAR(7) NOT NULL,
    valor DECIMAL(18,6) NOT NULL,
    obs TEXT NULL,
    lancado_por INT NULL,
    lancado_em DATETIME NULL,
    UNIQUE KEY uk_valor (indicador_id, empresa_id, competencia)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

  foreach($t as $sql) $db->ddl($sql);

  /* Esquema 2: indicadores com 6 casas decimais. O Índice SAU do Qualyteam
     vem na casa de 0,00002 e com 4 casas virava zero. CREATE IF NOT EXISTS
     não muda tabela que já existe, então o MySQL precisa do ALTER. */
  if($db->drv !== 'sqlite'){
    $db->ddl("ALTER TABLE sgi_indicadores MODIFY meta DECIMAL(18,6) NULL");
    $db->ddl("ALTER TABLE sgi_ind_valores MODIFY valor DECIMAL(18,6) NOT NULL");
  }

  /* Esquema 3: níveis de acesso por módulo, processos e superior imediato. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_niveis (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(60) NOT NULL,
    permissoes TEXT NULL,
    ordem INT NOT NULL DEFAULT 0
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_processos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(80) NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    ordem INT NOT NULL DEFAULT 0
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* Esquema 4: convite do Hub que já leva o acesso ao SGI. Quando a pessoa
     aceita o convite e cria a conta, o primeiro pedido dela ao SGI aplica
     nível, empresas e superior guardados aqui. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_convites (
    token VARCHAR(64) NOT NULL PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    nivel_id INT NULL,
    empresas TEXT NULL,
    superior_nome VARCHAR(120) NULL,
    criado_em DATETIME NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* A tabela de convites é do Hub (auth.php); aqui só garante que existe. */
  $db->ddl("CREATE TABLE IF NOT EXISTS portal_convites (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token VARCHAR(64) UNIQUE NOT NULL,
    nome_sugerido VARCHAR(120) DEFAULT '',
    role VARCHAR(20) NOT NULL DEFAULT 'user',
    criado_por VARCHAR(60), usado_por INT DEFAULT NULL,
    expira DATETIME, criado_em DATETIME
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* Esquema 5: sgi_convites nasceu com a collation padrão do MySQL 8
     (utf8mb4_0900_ai_ci) e portal_convites é utf8mb4_unicode_ci; o JOIN
     entre as duas pelo token dava "Illegal mix of collations". */
  if($db->drv !== 'sqlite'){
    $coll = $db->valor("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_convites' AND COLUMN_NAME='token'");
    if($coll && preg_match('/^[a-z0-9_]+$/', $coll))
      $db->ddl("ALTER TABLE sgi_convites CONVERT TO CHARACTER SET utf8mb4 COLLATE $coll");
  }
  /* Esquema 6: fluxo do documento (elaboração → consenso → aprovação) e
     restrição de quem consulta, imprime e baixa. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_doc_pareceres (
    id INT AUTO_INCREMENT PRIMARY KEY,
    documento_id INT NOT NULL,
    versao_id INT NOT NULL,
    etapa VARCHAR(20) NOT NULL,
    usuario_id INT NOT NULL,
    decisao VARCHAR(20) NOT NULL,
    texto TEXT NULL,
    em DATETIME NULL,
    KEY idx_versao (versao_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  foreach(array('elaborador_id INT NULL', 'consensadores TEXT NULL', 'aprovador_id INT NULL', 'etapa VARCHAR(20) NULL',
                'etapa_prazo DATE NULL', 'restrito TINYINT(1) NOT NULL DEFAULT 0', 'acesso TEXT NULL') as $col){
    try { $db->ddl("ALTER TABLE sgi_documentos ADD COLUMN $col"); } catch(Throwable $e){}
  }
  /* Esquema 7: Auditorias, Calibração, Riscos, Oportunidades, Fornecedores. */
  sgi_extras_estrutura($db);
  sgi_chat_estrutura($db); /* esquema 18: conversas */
  /* Esquema 19: observações do mês no indicador (justificativa do
     resultado), várias por mês, cada uma com autor e anexo opcional. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_ind_obs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    indicador_id INT NOT NULL,
    empresa_id INT NOT NULL,
    competencia CHAR(7) NOT NULL,
    texto TEXT NOT NULL,
    usuario_id INT NULL,
    em DATETIME NULL,
    KEY idx_ind (indicador_id, competencia)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* Esquema 8: corresponsáveis da ação; órgão emissor e validade do
     documento externo. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_acao_pessoas (
    acao_id INT NOT NULL,
    usuario_id INT NOT NULL,
    PRIMARY KEY (acao_id, usuario_id),
    KEY idx_usuario (usuario_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  foreach(array('origem VARCHAR(120) NULL', 'validade DATE NULL') as $col){
    try { $db->ddl("ALTER TABLE sgi_documentos ADD COLUMN $col"); } catch(Throwable $e){}
  }
  foreach(array('nivel_id INT NULL', 'superior_id INT NULL', 'superior_nome VARCHAR(120) NULL') as $col){
    /* ADD COLUMN não tem IF NOT EXISTS no MySQL 5.7: se já existe, segue. */
    try { $db->ddl("ALTER TABLE sgi_acessos ADD COLUMN $col"); } catch(Throwable $e){}
  }

  /* Indicadores de partida, comuns a quem opera ônibus urbano. As metas
     são ponto de partida: o gestor ajusta em Configurações. */
  if(!(int)$db->valor("SELECT COUNT(*) FROM sgi_indicadores")){
    $base = sgi_cliente() ? array(
      array('Satisfação dos clientes', '%', 'maior', 90, 1, '9001', 'Atendimento',
            'Clientes satisfeitos ou muito satisfeitos ÷ clientes pesquisados × 100'),
      array('Reclamações de clientes', 'qtd', 'menor', 5, 0, '9001', 'Atendimento',
            'Reclamações recebidas no mês'),
      array('Ações corretivas no prazo', '%', 'maior', 90, 1, '9001', 'Qualidade',
            'Ações concluídas até o prazo ÷ ações com prazo no mês × 100'),
      array('Taxa de frequência de acidentes de trabalho', 'índice', 'menor', 10, 2, '45001', 'SST',
            'Acidentes com afastamento × 1.000.000 ÷ horas-homem trabalhadas'),
      array('Horas de treinamento por colaborador', 'h', 'maior', 2, 1, '9001', 'RH',
            'Horas de treinamento no mês ÷ colaboradores ativos'),
    ) : array(
      array('Pontualidade das viagens', '%', 'maior', 95, 1, '9001', 'Operação',
            'Viagens iniciadas no horário ÷ viagens programadas × 100'),
      array('Cumprimento de viagens', '%', 'maior', 98, 1, '9001', 'Operação',
            'Viagens realizadas ÷ viagens programadas × 100'),
      array('Reclamações por 100 mil passageiros', 'índice', 'menor', 5, 2, '9001', 'Atendimento',
            'Reclamações recebidas ÷ passageiros transportados × 100.000'),
      array('Disponibilidade da frota', '%', 'maior', 95, 1, '9001', 'Manutenção',
            'Veículos disponíveis no pico ÷ frota necessária × 100'),
      array('Média de consumo (km/L)', 'km/L', 'maior', 2.15, 2, '14001', 'Manutenção',
            'Quilômetros rodados ÷ litros de diesel consumidos'),
      array('Acidentes de trânsito por 100 mil km', 'índice', 'menor', 1, 2, '39001', 'Operação',
            'Acidentes com o veículo em serviço ÷ km rodados × 100.000'),
      array('Taxa de frequência de acidentes de trabalho', 'índice', 'menor', 10, 2, '45001', 'SST',
            'Acidentes com afastamento × 1.000.000 ÷ horas-homem trabalhadas'),
      array('Horas de treinamento por colaborador', 'h', 'maior', 2, 1, '9001', 'RH',
            'Horas de treinamento no mês ÷ colaboradores ativos'),
    );
    foreach($base as $i => $b){
      $db->inserir('sgi_indicadores', array(
        'nome'=>$b[0], 'unidade'=>$b[1], 'sentido'=>$b[2], 'meta'=>$b[3], 'casas'=>$b[4],
        'norma'=>$b[5], 'processo'=>$b[6], 'descricao'=>$b[7], 'ativo'=>1, 'ordem'=>$i + 1));
    }
  }

  /* Esquema 9: o SGI passa a ter usuários próprios, separados do Hub.
     Entrada por usuário ou e-mail + senha, sem autenticador. Quem já usava
     o SGI é copiado do Hub com o mesmo id (assim os nomes nos registros
     continuam), e quem tinha convite pendente vira usuário sem senha:
     cria a senha no primeiro acesso. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_usuarios (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(60) NOT NULL,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(160) NULL,
    senha_hash VARCHAR(255) NOT NULL DEFAULT '',
    role VARCHAR(20) NOT NULL DEFAULT 'user',
    telefone VARCHAR(30) NOT NULL DEFAULT '',
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    senha_em DATETIME NULL,
    criado_em DATETIME NULL,
    UNIQUE KEY uk_sgi_usuario (username)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_login_falhas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    quando DATETIME NOT NULL,
    KEY ix_sgi_falha (ip, quando)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  if(!(int)$db->valor("SELECT COUNT(*) FROM sgi_usuarios")) sgi_migrar_usuarios($db);
  /* Esquema 11: a senha do Hub não vale no SGI (muita gente nem sabia a
     dela). Quem nunca criou senha no próprio SGI cria no próximo acesso. */
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 11)
    $db->q("UPDATE sgi_usuarios SET senha_hash='' WHERE senha_em IS NULL");
  /* Esquema 13: conta sem senha deixa de ficar aberta. Quem ainda não tem
     senha recebe a de primeiro acesso (12345678) e troca ao entrar. */
  try { $db->ddl("ALTER TABLE sgi_usuarios ADD COLUMN trocar_senha TINYINT(1) NOT NULL DEFAULT 0"); } catch(Throwable $e){}
  /* Esquema 22: confirmação do e-mail por link. */
  foreach(array('email_ok DATETIME NULL', 'email_token VARCHAR(64) NULL', 'email_token_em DATETIME NULL',
                 /* Esquema 23: "Esqueci minha senha" (guarda só o hash do link). */
                 'senha_token VARCHAR(64) NULL', 'senha_token_em DATETIME NULL') as $col)
    try { $db->ddl("ALTER TABLE sgi_usuarios ADD COLUMN $col"); } catch(Throwable $e){}
  /* Esquema 24: avisos por e-mail. sgi_avisos_env guarda o que já foi
     avisado (cada fase sai uma vez só); sgi_email_fila guarda cada e-mail
     até o servidor aceitar, tentando de novo se falhar. */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_avisos_env (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    chave VARCHAR(80) NOT NULL,
    tipo VARCHAR(12) NOT NULL,
    em DATETIME NULL,
    KEY idx_av (usuario_id, chave)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_email_fila (
    id INT AUTO_INCREMENT PRIMARY KEY,
    para VARCHAR(190) NOT NULL,
    assunto VARCHAR(255) NOT NULL,
    texto MEDIUMTEXT NULL,
    html MEDIUMTEXT NULL,
    anexos MEDIUMTEXT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pendente',
    tentativas INT NOT NULL DEFAULT 0,
    erro TEXT NULL,
    via VARCHAR(190) NULL,
    trava VARCHAR(32) NULL,
    criado_em DATETIME NULL,
    proximo_em DATETIME NULL,
    enviado_em DATETIME NULL,
    KEY idx_fila (status, proximo_em)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  /* Esquema 25: novidades do sistema. O administrador publica; aparece
     para todos (ou só para as empresas marcadas) e pode ir por e-mail
     pela caixa de novidades (canal 'novidades' na fila). */
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_novidades (
    id INT AUTO_INCREMENT PRIMARY KEY,
    titulo VARCHAR(150) NOT NULL,
    texto TEXT NULL,
    empresas TEXT NULL,
    por INT NULL,
    em DATETIME NULL,
    emails INT NOT NULL DEFAULT 0
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  try { $db->ddl("ALTER TABLE sgi_email_fila ADD COLUMN canal VARCHAR(20) NULL"); } catch(Throwable $e){}
  try { $db->ddl("ALTER TABLE sgi_usuarios ADD COLUMN novidade_vista INT NULL"); } catch(Throwable $e){}
  /* Esquema 26: novidade por módulo e a lista do que já foi feito. */
  try { $db->ddl("ALTER TABLE sgi_novidades ADD COLUMN modulo VARCHAR(20) NULL"); } catch(Throwable $e){}
  /* Esquema 28: imagens (prints) da novidade: lista JSON [{arquivo, nome, mime}]. */
  try { $db->ddl("ALTER TABLE sgi_novidades ADD COLUMN imagens TEXT NULL"); } catch(Throwable $e){}
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidades_iniciais'") === null){
    if(!sgi_cliente() && !(int)$db->valor("SELECT COUNT(*) FROM sgi_novidades")) sgi_novidades_iniciais($db);
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidades_iniciais', '1')");
  }
  /* Esquema 29: novidade em rascunho (só o administrador vê, até publicar)
     e a novidade das melhorias de 16/12/2026, já pronta como rascunho. */
  try { $db->ddl("ALTER TABLE sgi_novidades ADD COLUMN status VARCHAR(12) NULL"); } catch(Throwable $e){}
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261216'") === null){
    if(!sgi_cliente()) sgi_novidade_rascunho_20261216($db);
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261216', '1')");
  }
  /* Esquema 30: troca o rascunho de 16/12 pela versão com prints nítidos,
     um em cada seção do texto (só se ainda não foi publicado). */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261216b'") === null){
    if(!sgi_cliente()){
      $velho = $db->q("SELECT * FROM sgi_novidades WHERE status='rascunho' AND titulo='Documentos: avisos por e-mail, leitura completa e etapas mais claras'");
      $publicada = (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE (status IS NULL OR status<>'rascunho') AND titulo='Documentos: avisos por e-mail, leitura completa e etapas mais claras'");
      foreach($velho as $v){
        foreach(sgi_novidade_imagens($v) as $im) sgi_novidade_apagar_img($im);
        $db->q("DELETE FROM sgi_novidades WHERE id=?", array((int)$v['id']));
      }
      if(!$publicada) sgi_novidade_rascunho_20261216($db);
    }
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261216b', '1')");
  }
  /* Esquema 31: rascunho da novidade de Não conformidades (fase atual,
     5 porquês e e-mail das ações), com os prints. */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261216nc'") === null){
    if(!sgi_cliente()) sgi_novidade_rascunho_nc_20261216($db);
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261216nc', '1')");
  }
  /* Esquema 32: refaz o rascunho de Não conformidades (causa raiz marcada
     na própria linha do por quê), se ainda não foi publicado. */
  /* Esquemas 32, 34 e 35: refazem o rascunho (34: data da verificação;
     35: plano por cores, evidência na ação e regra do dono da ação). */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261216nc4'") === null){
    if(!sgi_cliente()){
      $publicada = (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE modulo='nc' AND (status IS NULL OR status<>'rascunho') AND titulo LIKE 'Não conformidades: tela por fase%'");
      foreach($db->q("SELECT * FROM sgi_novidades WHERE status='rascunho' AND modulo='nc' AND titulo LIKE 'Não conformidades: tela por fase%'") as $v){
        foreach(sgi_novidade_imagens($v) as $im) sgi_novidade_apagar_img($im);
        $db->q("DELETE FROM sgi_novidades WHERE id=?", array((int)$v['id']));
      }
      if(!$publicada) sgi_novidade_rascunho_nc_20261216($db);
    }
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261216nc4', '1')");
  }
  /* Esquema 36: se a primeira novidade de Não conformidades já foi
     publicada, o rascunho completo não é refeito (repetiria o que já saiu).
     Entra então um rascunho só com as melhorias novas. */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261218nc'") === null){
    if(!sgi_cliente()){
      $publicada = (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE modulo='nc' AND (status IS NULL OR status<>'rascunho') AND titulo LIKE 'Não conformidades: tela por fase%'");
      $tem = (int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE modulo='nc' AND (titulo LIKE 'Não conformidades: plano por cores%' OR (status='rascunho' AND titulo LIKE 'Não conformidades: tela por fase%'))");
      if($publicada && !$tem) sgi_novidade_rascunho_nc_20261218($db);
      elseif(!$publicada && !$tem) sgi_novidade_rascunho_nc_20261216($db);
    }
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261218nc', '1')");
  }
  /* Esquema 38: rascunho da novidade de Não conformidades com a nova
     tentativa (ineficaz), 6M + 5 porquês, reincidência e indicadores. */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261218nc2'") === null){
    if(!sgi_cliente() && !(int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE modulo='nc' AND titulo LIKE 'Não conformidades: nova tentativa%'"))
      sgi_novidade_rascunho_nc_20261218b($db);
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261218nc2', '1')");
  }
  /* Convites da Agenda só para reuniões marcadas daqui para frente
     (não sai e-mail das reuniões que já existiam). */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='avisos_agd_desde'") === null)
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('avisos_agd_desde', ?)", array(sgi_agora()));
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 13)
    $db->q("UPDATE sgi_usuarios SET senha_hash=?, trocar_senha=1 WHERE senha_hash=''", array(password_hash(SGI_SENHA_INICIAL, PASSWORD_DEFAULT)));
  /* Esquema 15: cadastro de documento enxuto. Revisão que está sendo
     elaborada (a primeira pode não ser a 1) e "outras informações". */
  foreach(array('revisao_prevista INT NULL', 'indicadores TEXT NULL') as $col){
    try { $db->ddl("ALTER TABLE sgi_documentos ADD COLUMN $col"); } catch(Throwable $e){}
  }
  /* Esquema 10: mapa de processos. Cada processo tem tipo (gestão,
     principal, apoio), dono, objetivo, entradas, saídas, recursos e o
     fluxograma anexado (PDF ou imagem). */
  foreach(array("tipo VARCHAR(20) NOT NULL DEFAULT 'principal'", 'dono_id INT NULL', 'objetivo TEXT NULL', 'entradas TEXT NULL',
                'saidas TEXT NULL', 'recursos TEXT NULL', 'diagrama VARCHAR(80) NULL', 'diagrama_nome VARCHAR(200) NULL',
                'diagrama_mime VARCHAR(100) NULL') as $col){
    try { $db->ddl("ALTER TABLE sgi_processos ADD COLUMN $col"); } catch(Throwable $e){}
  }

  /* Esquema 16: cadastro da RNC igual ao do Qualyteam (tipo real,
     potencial, oportunidade de melhoria ou planejamento; requisito e
     indicador CCQ). */
  foreach(array('classificacao VARCHAR(20) NULL', 'requisito VARCHAR(200) NULL', 'indicador_ccq VARCHAR(120) NULL') as $col){
    try { $db->ddl("ALTER TABLE sgi_ocorrencias ADD COLUMN $col"); } catch(Throwable $e){}
  }
  /* Esquema 33: data prevista para verificar a eficácia. Na fase de
     verificação, o atraso conta por ela, e não pelo prazo de tratar. */
  try { $db->ddl("ALTER TABLE sgi_ocorrencias ADD COLUMN eficacia_prazo DATE NULL"); } catch(Throwable $e){}
  /* Esquema 37: tentativas. Verificação ineficaz abre uma nova tentativa
     (ciclo): a análise e o plano anteriores ficam guardados em ciclos_ant e
     o plano novo começa vazio. */
  try { $db->ddl("ALTER TABLE sgi_ocorrencias ADD COLUMN ciclo INT NOT NULL DEFAULT 1"); } catch(Throwable $e){}
  try { $db->ddl("ALTER TABLE sgi_ocorrencias ADD COLUMN ciclos_ant TEXT NULL"); } catch(Throwable $e){}
  try { $db->ddl("ALTER TABLE sgi_acoes ADD COLUMN ciclo INT NOT NULL DEFAULT 1"); } catch(Throwable $e){}
  /* Esquema 39: campos extras da NC. O gestor define os campos em
     Configurações (cfg_nc_campos); o valor de cada um fica aqui, em JSON
     {id do campo: valor}. */
  try { $db->ddl("ALTER TABLE sgi_ocorrencias ADD COLUMN extras TEXT NULL"); } catch(Throwable $e){}
  /* Esquema 40: revisão importada do Qualyteam (origem='qualyteam').
     O fluxo dela aconteceu lá; a tela não mostra quem importou como se
     tivesse elaborado e aprovado. As já importadas são achadas pelo texto. */
  try { $db->ddl("ALTER TABLE sgi_doc_versoes ADD COLUMN origem VARCHAR(20) NULL"); } catch(Throwable $e){}
  /* Esquema 41: quem verifica a eficácia (escolhido na ida para a
     verificação, pode ser trocado ao adiar), plano de ação 5W2H, prazo para
     a ciência de leitura e cópias controladas de documentos. */
  try { $db->ddl("ALTER TABLE sgi_ocorrencias ADD COLUMN eficacia_resp_id INT NULL"); } catch(Throwable $e){}
  foreach(array('onde VARCHAR(200) NULL', 'porque TEXT NULL', 'como TEXT NULL', 'custo DECIMAL(12,2) NULL') as $col){
    try { $db->ddl("ALTER TABLE sgi_acoes ADD COLUMN $col"); } catch(Throwable $e){}
  }
  try { $db->ddl("ALTER TABLE sgi_documentos ADD COLUMN ciencia_dias INT NULL"); } catch(Throwable $e){}
  $db->ddl("CREATE TABLE IF NOT EXISTS sgi_doc_copias (
    id INT AUTO_INCREMENT PRIMARY KEY,
    documento_id INT NOT NULL,
    setor VARCHAR(120) NOT NULL,
    quantidade INT NOT NULL DEFAULT 1,
    local VARCHAR(200) NULL,
    responsavel_id INT NULL,
    versao INT NULL,
    trocada_em DATETIME NULL,
    trocada_por INT NULL,
    KEY idx_doc (documento_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 40)
    $db->q("UPDATE sgi_doc_versoes SET origem='qualyteam' WHERE origem IS NULL AND (alteracao LIKE ? OR alteracao LIKE ?
      OR (enviado_por=decidido_por AND enviado_em=decidido_em AND documento_id IN (SELECT id FROM sgi_documentos WHERE codigo LIKE 'EXT-%')))",
      array('%importada do Qualyteam%', 'Importado do Qualyteam%'));

  /* Esquema 17: módulo Agenda. Quem já usa Auditorias ganha na Agenda as
     mesmas permissões (cadastrar, ata, situação, excluir), para o módulo
     aparecer sem o gestor ter de marcar nível por nível. */
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 17){
    foreach($db->q("SELECT id, permissoes FROM sgi_niveis") as $nv){
      $pp = json_decode($nv['permissoes'] ?: '[]', true) ?: array();
      $novas = $pp;
      foreach($pp as $x) if(strpos((string)$x, 'aud.') === 0){
        $k = substr($x, 4);
        if($k === 'itens') $novas[] = 'agd.itens';
        elseif(in_array($k, array('_modulo','cadastrar','status','excluir','pendencia_outros'), true)) $novas[] = 'agd.'.$k;
      }
      if(count($novas) !== count($pp)) $db->q("UPDATE sgi_niveis SET permissoes=? WHERE id=?", array(json_encode(array_values(array_unique($novas))), (int)$nv['id']));
    }
  }

  /* Esquema 27: salas por pessoa. A lista da empresa volta a ter só as duas
     de fábrica; cada sala extra vai para a lista de quem já marcou reunião
     nela (as nunca usadas saem). */
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 27){
    $padrao = sgi_salas_padrao();
    $todas = sgi_agd_salas($db);
    $extras = array_values(array_filter($todas, function($x) use ($padrao){ return !in_array($x, $padrao, true); }));
    if($extras){
      foreach($extras as $sala){
        foreach($db->q("SELECT DISTINCT criado_por FROM sgi_reg WHERE modulo='agd' AND dados LIKE ?", array('%'.json_encode($sala, JSON_UNESCAPED_UNICODE).'%')) as $u){
          if(!(int)$u['criado_por']) continue;
          $l = sgi_agd_salas_minhas($db, (int)$u['criado_por']);
          if(!in_array($sala, $l, true)){ $l[] = $sala; sgi_agd_salas_gravar($db, (int)$u['criado_por'], $l); }
        }
      }
      sgi_cfg_gravar($db, 'agd_salas', json_encode(array_values(array_filter($todas, function($x) use ($padrao){ return in_array($x, $padrao, true); })) ?: $padrao, JSON_UNESCAPED_UNICODE));
    }
  }
  /* Esquema 42: rascunhos das novidades de 21/12/2026 (documentos,
     registros, NC e níveis de acesso). O administrador revisa e publica. */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261221'") === null){
    if(!sgi_cliente()) sgi_novidade_rascunho_20261221($db);
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261221', '1')");
  }
  /* Esquema 43: refaz os rascunhos de 21/12 com os prints (só os que
     ainda não foram publicados). */
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='novidade_rascunho_20261221b'") === null){
    if(!sgi_cliente()){
      $tits = array_column(sgi_novidades_20261221(), 1);
      $publ = array();
      foreach($tits as $t){
        foreach($db->q("SELECT * FROM sgi_novidades WHERE status='rascunho' AND titulo=?", array($t)) as $v){
          foreach(sgi_novidade_imagens($v) as $im) sgi_novidade_apagar_img($im);
          $db->q("DELETE FROM sgi_novidades WHERE id=?", array((int)$v['id']));
        }
        if((int)$db->valor("SELECT COUNT(*) FROM sgi_novidades WHERE titulo=?", array($t))) $publ[] = $t;
      }
      sgi_novidade_rascunho_20261221($db, $publ);
    }
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('novidade_rascunho_20261221b', '1')");
  }
  /* Esquema 44: versões leves (WebP) dos prints das novidades que já estão no servidor. */
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 44){
    try {
      foreach($db->q("SELECT id, imagens FROM sgi_novidades WHERE imagens IS NOT NULL AND imagens<>''") as $nv){
        $antes = sgi_novidade_imagens($nv);
        if(!$antes) continue;
        $depois = sgi_novidade_imgs_leves($antes);
        if($depois !== $antes) $db->q("UPDATE sgi_novidades SET imagens=? WHERE id=?", array(json_encode($depois, JSON_UNESCAPED_UNICODE), (int)$nv['id']));
      }
    } catch(Throwable $e){ error_log('[sgi] imagens leves: '.$e->getMessage()); }
  }
  /* Esquema 45 (auditoria de 21/12/2026): travas contra linha repetida e
     índices das consultas que rodam a cada minuto. Antes de cada trava, as
     repetições que já existirem são juntadas. */
  if((int)$db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") < 45){
    foreach(array('sgi_agd_pessoas'=>false, 'sgi_agd_ciente'=>true) as $tb => $comEm){
      try {
        $rep = (int)$db->valor("SELECT COUNT(*) FROM (SELECT reg_id, usuario_id FROM $tb GROUP BY reg_id, usuario_id HAVING COUNT(*) > 1) x");
        if($rep){
          $linhas = $db->q("SELECT reg_id, usuario_id".($comEm ? ", MIN(em) em" : "")." FROM $tb GROUP BY reg_id, usuario_id");
          $db->inicio();
          try {
            $db->q("DELETE FROM $tb");
            foreach($linhas as $l) $db->inserir($tb, $l);
            $db->fim();
          } catch(Throwable $e){ $db->desfaz(); throw $e; }
        }
      } catch(Throwable $e){ error_log('[sgi] juntar repetidos '.$tb.': '.$e->getMessage()); }
    }
    try { $db->q("DELETE FROM sgi_avisos_env WHERE id NOT IN (SELECT m FROM (SELECT MIN(id) m FROM sgi_avisos_env GROUP BY usuario_id, chave, tipo) x)"); }
    catch(Throwable $e){ error_log('[sgi] juntar avisos repetidos: '.$e->getMessage()); }
    foreach(array(
      "CREATE UNIQUE INDEX uk_agd_pessoa ON sgi_agd_pessoas (reg_id, usuario_id)",
      "CREATE UNIQUE INDEX uk_agd_ciente ON sgi_agd_ciente (reg_id, usuario_id)",
      "CREATE UNIQUE INDEX uk_aviso ON sgi_avisos_env (usuario_id, chave, tipo)",
      "CREATE INDEX idx_reg_data ON sgi_reg (modulo, data_ref)",
      "CREATE INDEX idx_reg_resp ON sgi_reg (responsavel_id)",
      "CREATE INDEX idx_oc_origem ON sgi_ocorrencias (origem_id)",
      "CREATE INDEX idx_oc_resp ON sgi_ocorrencias (responsavel_id)") as $sql){
      try { $db->q($sql); } catch(Throwable $e){ if(stripos($e->getMessage(), 'exist') === false && stripos($e->getMessage(), 'Duplicate key name') === false) error_log('[sgi] índice: '.$e->getMessage()); }
    }
  }
  if($db->valor("SELECT valor FROM sgi_config WHERE chave='schema'") === null)
    $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('schema', ?)", array((string)SGI_SCHEMA));
  else
    $db->q("UPDATE sgi_config SET valor=? WHERE chave='schema'", array((string)SGI_SCHEMA));
}

/* ══════════════ LISTAS FIXAS ══════════════ */

function sgi_listas(){
  $l = sgi_listas_base();
  /* Cliente da 8ON não é, por padrão, empresa de ônibus. */
  if(sgi_cliente()){
    $l['tipos_ocorrencia']['reclamacao'] = 'Reclamação de cliente';
    $l['canais'] = array_values(array_diff($l['canais'], array('156 / Prefeitura', 'URBS')));
  }
  return $l;
}
function sgi_listas_base(){
  return array(
    'normas' => array(
      '9001'  => 'ISO 9001 · Qualidade',
      '14001' => 'ISO 14001 · Meio ambiente',
      '45001' => 'ISO 45001 · Saúde e segurança',
      '39001' => 'ISO 39001 · Segurança viária',
    ),
    'tipos_ocorrencia' => array(
      'nc'         => 'Não conformidade',
      'reclamacao' => 'Reclamação de passageiro',
      'melhoria'   => 'Oportunidade de melhoria',
    ),
    'classificacoes_nc' => array('real'=>'Real (já ocorrida)', 'potencial'=>'Potencial (pode ocorrer)',
      'melhoria'=>'Oportunidade de melhoria', 'planejamento'=>'Planejamento anual'),
    'origens' => array('Auditoria interna', 'Auditoria externa', 'Reclamação de cliente',
      'Inspeção / fiscalização', 'Indicador fora da meta', 'Processo interno', 'Fornecedor',
      'Acidente / incidente', 'Sugestão de colaborador', 'Requisito legal'),
    'canais' => array('SAC / telefone', '156 / Prefeitura', 'URBS', 'E-mail', 'Redes sociais',
      'WhatsApp', 'Presencial', 'Outro'),
    'gravidades' => array('baixa'=>'Baixa', 'media'=>'Média', 'alta'=>'Alta', 'critica'=>'Crítica'),
    'status' => array('aberta'=>'Aberta', 'analise'=>'Em análise', 'acao'=>'Em ação',
      'verificacao'=>'Verificação de eficácia', 'encerrada'=>'Encerrada', 'cancelada'=>'Cancelada'),
    'tipos_acao' => array('contencao'=>'Contenção', 'corretiva'=>'Corretiva',
      'preventiva'=>'Preventiva', 'melhoria'=>'Melhoria'),
    'tipos_documento' => array('Manual', 'Política', 'Procedimento (POP)', 'Instrução de trabalho',
      'Formulário', 'Plano', 'Registro', 'Documento externo'),
    'metodos_causa' => array('5porques'=>'5 Porquês', 'ishikawa'=>'Ishikawa (6M)', 'livre'=>'Descrição livre'),
    'papeis' => array('gestor'=>'Gestor do SGI', 'membro'=>'Membro', 'leitor'=>'Leitor'),
  );
}

/* ══════════════ USUÁRIOS DO SGI ══════════════ */

function sgi_colunas(SgiDb $db, $tabela){
  try {
    return array_column($db->drv === 'sqlite' ? $db->q("PRAGMA table_info($tabela)") : $db->q("SHOW COLUMNS FROM $tabela"),
                        $db->drv === 'sqlite' ? 'name' : 'Field');
  } catch(Throwable $e){ return array(); }
}

/* "João da Silva" → "joao.silva", sem repetir um usuário que já existe. */
function sgi_usuario_sugerido(SgiDb $db, $nome){
  $t = mb_strtolower(trim($nome), 'UTF-8');
  $t = strtr($t, array('á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','ë'=>'e','í'=>'i','î'=>'i','ï'=>'i',
    'ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n'));
  $p = array_values(array_filter(preg_split('/[^a-z0-9]+/', $t), function($x){ return $x !== '' && !in_array($x, array('da','de','do','das','dos','e'), true); }));
  $base = $p ? ($p[0].(count($p) > 1 ? '.'.$p[count($p) - 1] : '')) : 'usuario';
  $u = $base; $i = 2;
  while($db->valor("SELECT id FROM sgi_usuarios WHERE LOWER(username)=?", array($u))) $u = $base.$i++;
  return $u;
}

/* Usuário curto para entrar: só o primeiro nome ("andre"). Se já existir,
   primeiro nome + último sobrenome ("andre.silva"), depois + segundo nome
   ("andre.felipe") e, por fim, com número ("andre.silva2"). */
function sgi_usuario_curto(SgiDb $db, $nome, $menos_id = 0){
  $p = array_values(array_filter(explode('.', sgi_login_normalizar(preg_replace('/[^\p{L}0-9]+/u', ' ', (string)$nome))),
    function($x){ return $x !== '' && !in_array($x, array('da','de','do','das','dos','e'), true); }));
  if(!$p) $p = array('usuario');
  $cand = array($p[0]);
  if(count($p) > 1) $cand[] = $p[0].'.'.$p[count($p) - 1];
  if(count($p) > 2) $cand[] = $p[0].'.'.$p[1];
  foreach($cand as $c) if(strlen($c) >= 3 && !sgi_usuario_igual($db, $c, $menos_id)) return $c;
  $base = end($cand); if(strlen($base) < 3) $base = str_pad($base, 3, 'x'); $i = 2;
  while(sgi_usuario_igual($db, $base.$i, $menos_id)) $i++;
  return $base.$i;
}
/* Usuário digitado no cadastro: fica sem acento, minúsculo, com ponto no lugar de espaço. */
function sgi_usuario_digitado(SgiDb $db, $txt, $menos_id){
  $login = sgi_login_normalizar($txt);
  if(strlen($login) < 3 || strlen($login) > 40) sgi_erro('Usuário: de 3 a 40 letras ou números (ex.: andre).');
  $outro = sgi_usuario_igual($db, $login, $menos_id);
  if($outro) sgi_erro('O usuário "'.$login.'" já é de outra pessoa'.((int)$outro['ativo'] ? '' : ' (conta desativada)').'. Escolha outro, por exemplo com o sobrenome.');
  return $login;
}

function sgi_migrar_usuarios(SgiDb $db){
  $cols = sgi_colunas($db, 'portal_usuarios');
  if($cols){
    $acesso = array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_acessos"), 'usuario_id'));
    $sel = "SELECT id, username, name, role".(in_array('senha_hash', $cols, true) ? ', senha_hash' : '').
           (in_array('telefone', $cols, true) ? ', telefone' : '')." FROM portal_usuarios";
    foreach($db->q($sel) as $u){
      $admin = ($u['role'] ?? '') === 'admin';
      $db->inserir('sgi_usuarios', array('id'=>(int)$u['id'], 'username'=>mb_strtolower(trim($u['username']), 'UTF-8'),
        'name'=>$u['name'] ?: $u['username'], 'email'=>null, 'senha_hash'=>'',
        'role'=>$admin ? 'admin' : 'user', 'telefone'=>(string)($u['telefone'] ?? ''),
        'ativo'=>$admin || in_array((int)$u['id'], $acesso, true) ? 1 : 0, 'criado_em'=>sgi_agora()));
    }
  }
  /* Convites que ninguém aceitou viram usuários que criam a senha no 1º acesso. */
  try {
    $pend = $db->q("SELECT s.* FROM sgi_convites s JOIN portal_convites p ON p.token=s.token WHERE p.usado_por IS NULL");
  } catch(Throwable $e){ $pend = array(); }
  foreach($pend as $c){
    $id = $db->inserir('sgi_usuarios', array('username'=>sgi_usuario_sugerido($db, $c['nome']), 'name'=>$c['nome'], 'email'=>null,
      'senha_hash'=>'', 'role'=>'user', 'telefone'=>'', 'ativo'=>1, 'criado_em'=>sgi_agora()));
    $papel = 'leitor';
    if($c['nivel_id']){
      $nv = $db->linha("SELECT permissoes FROM sgi_niveis WHERE id=?", array((int)$c['nivel_id']));
      if($nv) $papel = sgi_papel_de_perms(sgi_limpar_perms(json_decode($nv['permissoes'] ?: '[]', true))) ?: 'leitor';
    }
    $db->inserir('sgi_acessos', array('usuario_id'=>$id, 'papel'=>$papel, 'empresas'=>$c['empresas'] ?: '[]',
      'nivel_id'=>$c['nivel_id'] ?: null, 'superior_id'=>null, 'superior_nome'=>$c['superior_nome'], 'atualizado_em'=>sgi_agora()));
    $db->q("DELETE FROM sgi_convites WHERE token=?", array($c['token']));
    $db->q("DELETE FROM portal_convites WHERE token=? AND usado_por IS NULL", array($c['token']));
  }
  /* Superior guardado só pelo nome passa a apontar para a pessoa. */
  foreach($db->q("SELECT usuario_id, superior_nome FROM sgi_acessos WHERE superior_id IS NULL AND superior_nome IS NOT NULL AND superior_nome<>''") as $a){
    $sup = (int)$db->valor("SELECT id FROM sgi_usuarios WHERE LOWER(name)=LOWER(?) AND id<>? AND ativo=1 LIMIT 1", array($a['superior_nome'], (int)$a['usuario_id']));
    if($sup) $db->q("UPDATE sgi_acessos SET superior_id=? WHERE usuario_id=?", array($sup, (int)$a['usuario_id']));
  }
}

/* Última revisão do documento: a maior entre os arquivos enviados e a
   revisão vigente (que pode ter vindo da planilha, sem arquivo). */
function sgi_doc_ultima_rev(SgiDb $db, $d){
  return max((int)$db->valor("SELECT MAX(versao) FROM sgi_doc_versoes WHERE documento_id=?", array((int)$d['id'])), (int)$d['versao_vigente']);
}

/* Texto qualquer → login: minúsculo, sem acento, espaço vira ponto. */
function sgi_login_normalizar($t){
  $t = mb_strtolower(trim((string)$t), 'UTF-8');
  $t = strtr($t, array('á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','ë'=>'e','í'=>'i','î'=>'i','ï'=>'i',
    'ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n'));
  $t = preg_replace('/\s+/', '.', $t);
  $t = preg_replace('/[^a-z0-9._-]/', '', $t);
  return trim(preg_replace('/\.{2,}/', '.', $t), '.');
}

function sgi_usuario_publico($u){
  return array('id'=>(int)$u['id'], 'name'=>$u['name'], 'username'=>$u['username'], 'email'=>$u['email']);
}

/* Nenhuma conta é trancada por senha errada (pedido do usuário em
   01/12/2026). O limite é por computador: 30 erros em 15 minutos e aquele
   endereço espera, o que barra robô chutando senha sem atrapalhar quem
   errou a própria. Um acerto não zera a conta (senão o robô entraria na
   conta dele para zerar). */
define('SGI_LOGIN_LIMITE', 30);
function sgi_login_travado(SgiDb $db, $ip){
  if($ip === '') return;
  $n = (int)$db->valor("SELECT COUNT(*) FROM sgi_login_falhas WHERE ip=? AND quando>?", array($ip, date('Y-m-d H:i:s', time() - 900)));
  if($n >= SGI_LOGIN_LIMITE) sgi_erro('Muitas tentativas erradas deste computador. Aguarde 15 minutos e tente de novo.');
}
function sgi_login_ok(SgiDb $db, $ip){ }
function sgi_login_falhou(SgiDb $db, $ip, $msg){
  if($ip !== ''){
    $db->q("INSERT INTO sgi_login_falhas (ip, quando) VALUES (?, ?)", array($ip, sgi_agora()));
    if(mt_rand(1, 50) === 1) $db->q("DELETE FROM sgi_login_falhas WHERE quando<?", array(date('Y-m-d H:i:s', time() - 86400)));
  }
  if(!defined('SGI_TESTE')) usleep(500000);
  sgi_erro($msg);
}
/* IP de quem está pedindo. Atrás do proxy do EasyPanel o REMOTE_ADDR é o
   do proxy; aí vale o último endereço do X-Forwarded-For (o que o proxy viu). */
function sgi_ip_cliente(){
  $r = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
  if($xff !== '' && filter_var($r, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false){
    $l = array_map('trim', explode(',', $xff)); $u = end($l);
    if(filter_var($u, FILTER_VALIDATE_IP)) $r = $u;
  }
  return substr($r, 0, 45);
}
/* Acha a conta pelo e-mail ou pelo usuário. No usuário não importam
   maiúsculas, acentos nem espaço × ponto: "Andre Felipe", "andre felipe"
   e "andre.felipe" são a mesma conta. */
function sgi_achar_login(SgiDb $db, $login){
  $login = trim((string)$login);
  if($login === '') return null;
  $u = $db->linha("SELECT * FROM sgi_usuarios WHERE ativo=1 AND LOWER(email)=? ORDER BY id LIMIT 1", array(mb_strtolower($login, 'UTF-8')));
  if($u) return $u;
  $alvo = sgi_login_normalizar($login);
  if($alvo === '') return null;
  foreach($db->q("SELECT * FROM sgi_usuarios WHERE ativo=1 ORDER BY id") as $x)
    if(sgi_login_normalizar($x['username']) === $alvo) return $x;
  return null;
}
/* Outra conta (ativa ou não) com o mesmo usuário, comparado do mesmo jeito. */
function sgi_usuario_igual(SgiDb $db, $login, $menos_id){
  $alvo = sgi_login_normalizar($login);
  foreach($db->q("SELECT id, ativo, username FROM sgi_usuarios WHERE id<>? ORDER BY ativo DESC, id", array((int)$menos_id)) as $x)
    if(sgi_login_normalizar($x['username']) === $alvo) return $x;
  return null;
}

/* Entrar: usuário ou e-mail + senha. Com a senha de primeiro acesso, ou
   quando o gestor pediu a troca, a senha confere mas a pessoa ainda não
   entra: devolve criar_senha e ela cria a nova (sgi_criar_senha). */
function sgi_login(SgiDb $db, $b, $ip){
  sgi_login_travado($db, $ip);
  $u = sgi_achar_login($db, $b['login'] ?? '');
  if($u && $u['senha_hash'] === '' && !empty($u['senha_token']))
    sgi_login_falhou($db, $ip, 'Usuário, e-mail ou senha incorretos. Primeiro acesso? Use o link do e-mail de boas-vindas do SGI ou "Esqueci minha senha".');
  if(!$u || $u['senha_hash'] === '' || !password_verify((string)($b['senha'] ?? ''), $u['senha_hash']))
    sgi_login_falhou($db, $ip, 'Usuário, e-mail ou senha incorretos.');
  sgi_login_ok($db, $ip);
  if((int)($u['trocar_senha'] ?? 0)) return array('criar_senha'=>true, 'nome'=>$u['name'], 'primeiro'=>$u['senha_em'] === null);
  if(password_needs_rehash($u['senha_hash'], PASSWORD_DEFAULT))
    $db->q("UPDATE sgi_usuarios SET senha_hash=? WHERE id=?", array(password_hash((string)$b['senha'], PASSWORD_DEFAULT), (int)$u['id']));
  return array('uid'=>(int)$u['id'], 'user'=>sgi_usuario_publico($u));
}
function sgi_senha_valida($s1, $s2){
  if(mb_strlen($s1, 'UTF-8') < 6) sgi_erro('A senha precisa ter pelo menos 6 caracteres.');
  if(mb_strlen($s1, 'UTF-8') > 200) sgi_erro('Senha longa demais.');
  if($s1 !== $s2) sgi_erro('As duas senhas não são iguais.');
}
function sgi_criar_senha(SgiDb $db, $b, $ip){
  sgi_login_travado($db, $ip);
  $u = sgi_achar_login($db, $b['login'] ?? '');
  $atual = (string)($b['atual'] ?? '');
  if(!$u || $u['senha_hash'] === '' || !password_verify($atual, $u['senha_hash']))
    sgi_login_falhou($db, $ip, 'Usuário, e-mail ou senha incorretos.');
  if(!(int)($u['trocar_senha'] ?? 0)) sgi_erro('Esta senha já é a definitiva. Para trocar, entre e use "Trocar minha senha".');
  $s = (string)($b['senha'] ?? '');
  sgi_senha_valida($s, (string)($b['senha2'] ?? ''));
  if($s === SGI_SENHA_INICIAL) sgi_erro('Escolha uma senha diferente da senha de primeiro acesso.');
  if($s === $atual) sgi_erro('A senha nova precisa ser diferente da atual.');
  $db->q("UPDATE sgi_usuarios SET senha_hash=?, senha_em=?, trocar_senha=0 WHERE id=?", array(password_hash($s, PASSWORD_DEFAULT), sgi_agora(), (int)$u['id']));
  return array('uid'=>(int)$u['id'], 'user'=>sgi_usuario_publico($u));
}
function sgi_sessao_usuario(SgiDb $db, $uid){
  $u = $uid ? $db->linha("SELECT * FROM sgi_usuarios WHERE id=? AND ativo=1", array((int)$uid)) : null;
  return $u ? sgi_usuario_publico($u) : null;
}

/* ══════════════ CONFIRMAÇÃO DO E-MAIL ══════════════
   Quem tem e-mail cadastrado recebe um link; ao clicar, o e-mail fica
   confirmado. O envio usa o SMTP da Hostinger (variáveis SGI_SMTP_* no
   EasyPanel), pelo mesmo PHPMailer do Auxílio. */
function sgi_smtp(){
  return array('host'=>getenv('SGI_SMTP_HOST') ?: 'smtp.hostinger.com', 'porta'=>(int)(getenv('SGI_SMTP_PORTA') ?: 465),
    'usuario'=>getenv('SGI_SMTP_USUARIO') ?: 'naoresponder@redentorhub.com.br', 'senha'=>(string)getenv('SGI_SMTP_SENHA'), 'nome'=>sgi_marca());
}
/* Servidores de envio, na ordem: o principal (SGI_SMTP_*) e o reserva
   (SGI_SMTP2_*), que entra sozinho quando o principal falha. */
function sgi_smtps($canal = ''){
  $l = array(sgi_smtp());
  if(getenv('SGI_SMTP2_USUARIO') && getenv('SGI_SMTP2_SENHA'))
    $l[] = array('host'=>getenv('SGI_SMTP2_HOST') ?: 'smtp.hostinger.com', 'porta'=>(int)(getenv('SGI_SMTP2_PORTA') ?: 465),
      'usuario'=>getenv('SGI_SMTP2_USUARIO'), 'senha'=>(string)getenv('SGI_SMTP2_SENHA'), 'nome'=>sgi_marca());
  $l = array_values(array_filter($l, function($s){ return $s['senha'] !== ''; }));
  /* Novidades saem primeiro pela caixa reserva (novidades@); a principal
     fica livre para senha e pendências e só entra se a reserva falhar. */
  if($canal === 'novidades' && count($l) > 1) $l = array_reverse($l);
  return $l;
}
/* Manda pelo primeiro servidor que aceitar. Devolve [ok, erro/trilha, via].
   $anexos: [['nome'=>, 'tipo'=>, 'conteudo'=>], ...] */
function sgi_mandar_email($para, $assunto, $texto, $html, $diag = false, $anexos = array(), $canal = ''){
  if(sgi_cliente()){ $assunto = sgi_marca_texto($assunto); $texto = sgi_marca_texto($texto); $html = sgi_marca_texto($html); }
  if(defined('SGI_TESTE')){
    if(!empty($GLOBALS['sgi_email_falhar'])) return array(false, 'falha simulada', '');
    $GLOBALS['sgi_emails'][] = array('para'=>$para, 'assunto'=>$assunto, 'texto'=>$texto, 'html'=>$html, 'anexos'=>$anexos); @file_put_contents(sys_get_temp_dir().'/sgi_ultimo_email.txt', $para."
".$texto); return array(true, $diag ? 'teste' : ''); }
  $lista = sgi_smtps($canal);
  if(!$lista) return array(false, 'O envio de e-mail ainda não foi configurado (falta a senha SGI_SMTP_SENHA no servidor).', '');
  $erros = array();
  foreach($lista as $s){
    $r = sgi_smtp_enviar($s, $para, $assunto, $texto, $html, $diag, $anexos);
    if($r[0]) return array(true, $r[1], $s['usuario']);
    $erros[] = $s['usuario'].': '.$r[1];
  }
  return array(false, implode("\n\n", $erros), '');
}
function sgi_smtp_enviar($s, $para, $assunto, $texto, $html, $diag, $anexos){
  /* PHPMailer do Auxílio, chamado direto para poder embutir a logo
     (cid:logo): imagem embutida aparece sem o "baixar imagens" do Outlook. */
  require_once __DIR__.'/auxilio/lib/Exception.php';
  require_once __DIR__.'/auxilio/lib/PHPMailer.php';
  require_once __DIR__.'/auxilio/lib/SMTP.php';
  $m = new \PHPMailer\PHPMailer\PHPMailer(true); $trilha = '';
  try {
    $m->isSMTP();
    if($diag){ $m->SMTPDebug = 2; $m->Debugoutput = function($x) use (&$trilha){ $trilha .= trim($x)."\n"; }; }
    $m->Host = $s['host']; $m->Port = $s['porta']; $m->SMTPAuth = true;
    $m->Username = $s['usuario']; $m->Password = $s['senha'];
    $m->SMTPSecure = $s['porta'] === 587 ? 'tls' : 'ssl';
    $m->CharSet = 'UTF-8'; $m->Timeout = 20;
    $dom = substr(strrchr($s['usuario'], '@'), 1);
    if($dom) $m->Hostname = $dom;
    $m->setFrom($s['usuario'], $s['nome']);
    $m->addAddress($para);
    $m->Subject = $assunto;
    $m->isHTML(true); $m->Body = $html; $m->AltBody = $texto;
    $logo = __DIR__.'/img/redentor@2x.png';
    if(sgi_cliente()){ $lg = sgi_cliente_logo_email(); if($lg && strpos($html, 'cid:logo') !== false) $m->addStringEmbeddedImage($lg[0], 'logo', 'logo.'.($lg[1] === 'image/png' ? 'png' : 'jpg'), 'base64', $lg[1]); }
    elseif(strpos($html, 'cid:logo') !== false && is_file($logo)) $m->addEmbeddedImage($logo, 'logo', 'redentor.png', 'base64', 'image/png');
    foreach((array)$anexos as $a){
      /* Imagem embutida no corpo (cid): guardada na pasta do SGI. */
      if(!empty($a['cid'])){
        $bin = isset($a['arquivo']) ? @file_get_contents(sgi_pasta().'/'.basename($a['arquivo'])) : ($a['conteudo'] ?? '');
        if($bin !== false && $bin !== '') $m->addStringEmbeddedImage($bin, $a['cid'], $a['nome'], 'base64', $a['tipo']);
        continue;
      }
      $m->addStringAttachment($a['conteudo'], $a['nome'], 'base64', $a['tipo']);
    }
    $m->send();
    return array(true, $diag ? $trilha : '');
  } catch(\Throwable $e){
    $msg = $m->ErrorInfo ?: $e->getMessage();
    error_log('[sgi] e-mail para '.$para.' falhou: '.$msg);
    return array(false, $diag ? $msg."\n\n--- conversa com o servidor ---\n".$trilha : $msg);
  }
}
/* Conversa com o servidor de e-mail sem nada que revele a senha:
   depois do AUTH, o que o sistema manda vira [oculto]. */
function sgi_trilha_segura($t){
  $out = array(); $auth = false;
  foreach(preg_split('/\r?\n/', (string)$t) as $l){
    if(stripos($l, 'AUTH ') !== false){ $auth = true; $l = preg_replace('/(AUTH\s+[A-Z0-9-]+)\s+\S.*$/i', '$1 [oculto]', $l); }
    if($auth && strpos($l, 'CLIENT -> SERVER') !== false && stripos($l, 'AUTH ') === false){ $out[] = 'CLIENT -> SERVER: [oculto]'; continue; }
    if($auth && preg_match('/^SERVER -> CLIENT: 235/', $l)) $auth = false;
    if($auth && preg_match('/^SERVER -> CLIENT: 5\d\d/', $l)) $auth = false;
    $out[] = $l;
  }
  return implode("\n", $out);
}
function sgi_url_base(){
  if(defined('SGI_CLIENTE_URL')) return SGI_CLIENTE_URL;
  if(getenv('SGI_URL')) return rtrim(getenv('SGI_URL'), '/');
  /* No servidor, sem SGI_URL, vale o endereço oficial: o link do e-mail
     (senha, boas-vindas) nunca sai com um endereço vindo do pedido. */
  if(!defined('SGI_TESTE') && PHP_SAPI !== 'cli-server') return 'https://sgi.redentorhub.com.br';
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
  $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
  return ($https ? 'https' : 'http').'://'.$host.rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/sgi.php'))), '/');
}
/* Gera um link novo e manda. Devolve [enviado, mensagem]. */
function sgi_email_conf_enviar(SgiDb $db, $uid){
  $u = $db->linha("SELECT id, name, username, email, email_ok FROM sgi_usuarios WHERE id=?", array((int)$uid));
  if(!$u || !$u['email']) return array(false, 'Usuário sem e-mail cadastrado.');
  if($u['email_ok']) return array(false, 'Este e-mail já está confirmado.');
  $tk = bin2hex(random_bytes(24));
  $db->q("UPDATE sgi_usuarios SET email_token=?, email_token_em=? WHERE id=?", array($tk, sgi_agora(), (int)$u['id']));
  $link = sgi_url_base().'/sgi.php?action=email_confirmar&t='.$tk;
  $nome = $u['name'] ?: $u['username'];
  $texto = "Olá, $nome.\n\nConfirme o seu e-mail no SGI Redentor abrindo o link abaixo:\n$link\n\nO link vale por 7 dias. Se não foi você, ignore esta mensagem.";
  $html = sgi_email_molde($nome, 'Clique no botão para confirmar que este e-mail é seu.', 'Confirmar meu e-mail', $link,
    'O link vale por 7 dias. Se não foi você, ignore esta mensagem.');
  list($ok, $erro) = sgi_mandar_email($u['email'], 'Confirme seu e-mail no SGI Redentor', $texto, $html);
  return array($ok, $ok ? 'Enviamos o link de confirmação para '.$u['email'].'.' : 'Não foi possível enviar o e-mail: '.$erro);
}
/* Boas-vindas: quem tem e-mail não recebe a senha 12345678. Recebe um
   e-mail individual com o link para criar a própria senha (vale 7 dias);
   até lá a conta não entra com senha nenhuma. Sem e-mail, ou se o envio
   falhar, continua a senha de primeiro acesso. Devolve [enviou, mensagem]. */
define('SGI_BOAS_VINDAS_DIAS', 7);
function sgi_boas_vindas(SgiDb $db, $uid){
  $u = $db->linha("SELECT * FROM sgi_usuarios WHERE id=?", array((int)$uid));
  if(!$u || !$u['email'] || !(int)$u['ativo']) return array(false, null);
  $tk = bin2hex(random_bytes(24));
  /* sgi_redefinir_conta aceita o link por 1 hora a partir de senha_token_em:
     guardar a data no futuro estende para 7 dias. */
  $venc = date('Y-m-d H:i:s', time() + SGI_BOAS_VINDAS_DIAS * 86400 - 3600);
  $db->q("UPDATE sgi_usuarios SET senha_hash='', trocar_senha=1, senha_em=NULL, senha_token=?, senha_token_em=? WHERE id=?",
    array(hash('sha256', $tk), $venc, (int)$u['id']));
  if(function_exists('sgi_app_revogar')) sgi_app_revogar($db, (int)$u['id']);
  $link = sgi_url_base().'/apps/sgi.html?redefinir='.$tk;
  $nome = $u['name'] ?: $u['username'];
  $site = sgi_url_base().'/apps/sgi.html';
  $texto = "Olá, $nome. Seja bem-vindo(a) ao SGI Redentor!\n\n"
    ."Seu login: {$u['username']} (ou o seu e-mail)\n"
    ."Sua senha: crie no link aqui abaixo\n$link\n\n"
    ."No link, escolha uma senha com pelo menos 6 caracteres, digite de novo e clique em Salvar senha.\n"
    ."Nas próximas vezes, entre em $site com o seu login e a senha que você criou.\n"
    ."Esqueceu a senha? Na tela de entrada, clique em \"Esqueci minha senha\".\n\n"
    ."O link vale por ".SGI_BOAS_VINDAS_DIAS." dias e só pode ser usado uma vez.";
  $h = function($x){ return htmlspecialchars($x, ENT_QUOTES, 'UTF-8'); };
  $f = 'font-family:Segoe UI,Arial,sans-serif;';
  $lista = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
    .'<td bgcolor="#f4f6f9" style="background:#f4f6f9;border-left:4px solid #D9A93F;padding:14px 16px;'.$f.'font-size:15px;line-height:24px;color:#1f2937">'
    .'Seu login: <b style="font-size:17px;color:#3B4192">'.$h($u['username']).'</b><br>'
    .'<span style="font-size:13px;color:#6b7280">(você também pode entrar com o seu e-mail)</span><br>'
    .'Sua senha: <b>crie no botão aqui abaixo</b> &#8595;</td></tr></table>';
  $extra = '<p style="margin:18px 0 0;'.$f.'font-size:14px;line-height:21px;color:#1f2937">'
    .'No botão, escolha uma senha com pelo menos 6 caracteres, digite de novo e clique em <b>Salvar senha</b>. Pronto, você já entra.<br><br>'
    .'Nas próximas vezes, entre em <a href="'.$h($site).'" style="color:#3B4192">'.$h(preg_replace('#^https?://#', '', $site)).'</a> com o seu login e a senha que você criou. '
    .'Esqueceu a senha? Na tela de entrada, clique em <b>Esqueci minha senha</b>.</p>';
  $html = sgi_email_molde($nome, 'Seja bem-vindo(a) ao SGI Redentor! Estes são os seus dados de acesso:',
    'Criar minha senha', $link, 'O link vale por '.SGI_BOAS_VINDAS_DIAS.' dias e só pode ser usado uma vez. Se você não esperava este e-mail, ignore.', $lista, $extra);
  list($ok, $erro) = sgi_mandar_email($u['email'], 'Bem-vindo(a) ao SGI Redentor: crie sua senha', $texto, $html);
  if(!$ok){
    $db->q("UPDATE sgi_usuarios SET senha_hash=?, senha_token=NULL, senha_token_em=NULL WHERE id=?", array(password_hash(SGI_SENHA_INICIAL, PASSWORD_DEFAULT), (int)$u['id']));
    return array(false, 'Não foi possível enviar o e-mail de boas-vindas ('.$erro.'). Por enquanto a pessoa entra com 12345678.');
  }
  return array(true, 'E-mail de boas-vindas enviado para '.$u['email'].': a pessoa cria a senha pelo link.');
}
/* Ainda não criou a própria senha (nunca entrou ou foi resetada). */
function sgi_conta_pendente($u){ return $u && (int)$u['trocar_senha'] === 1 && $u['senha_em'] === null; }

/* Molde dos e-mails do SGI: logo, saudação, um botão e o link por extenso. */
function sgi_email_molde($nome, $intro, $botao, $link, $rodape, $lista = '', $extra = ''){
  $h = function($x){ return htmlspecialchars($x, ENT_QUOTES, 'UTF-8'); };
  /* Feito em tabelas: o Outlook do computador ignora padding e fundo em <div> e <a>. */
  $f = 'font-family:Segoe UI,Arial,sans-serif;';
  return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f4f6f9" style="background:#f4f6f9"><tr><td align="center" style="padding:24px 12px">'.
    '<table role="presentation" width="520" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:520px;max-width:100%;background:#ffffff;border:1px solid #dde3ea">'.
    '<tr><td bgcolor="#ffffff" style="background:#ffffff;padding:18px 24px 14px">'.
      '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'.
      '<td valign="middle"><img src="cid:logo" width="94" height="56" alt="Redentor" style="display:block;border:0;width:94px;height:56px"></td>'.
      '<td valign="middle" align="right" style="'.$f.'font-size:13px;font-weight:bold;color:#3B4192;letter-spacing:.5px">SGI Redentor</td></tr></table></td></tr>'.
    '<tr><td height="4" bgcolor="#3B4192" style="background:#3B4192;height:4px;line-height:4px;font-size:0;border-bottom:3px solid #D9A93F">&nbsp;</td></tr>'.
    '<tr><td style="padding:24px;'.$f.'font-size:15px;line-height:22px;color:#1f2937">'.
      '<p style="margin:0 0 12px">Olá, '.$h($nome).'.</p>'.
      '<p style="margin:0 0 22px">'.$h($intro).'</p>'.($lista ? $lista.'<div style="height:14px;line-height:14px;font-size:0">&nbsp;</div>' : '').
      '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#3B4192" style="background:#3B4192;border-radius:6px;padding:12px 24px">'.
        '<a href="'.$h($link).'" style="'.$f.'font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;display:inline-block">'.$h($botao).'</a></td></tr></table>'.$extra.
      '<p style="margin:22px 0 6px;font-size:13px;line-height:19px;color:#6b7280">Se o botão não abrir, copie este endereço no navegador:<br><a href="'.$h($link).'" style="color:#3B4192;word-break:break-all">'.$h($link).'</a></p>'.
      '<p style="margin:0;font-size:13px;line-height:19px;color:#6b7280">'.$h($rodape).'</p>'.
    '</td></tr></table></td></tr></table>';
}

/* ══════════════ ESQUECI MINHA SENHA ══════════════
   A pessoa digita o usuário ou e-mail; se a conta tem e-mail, recebe um
   link que vale 1 hora para criar uma senha nova. A resposta é sempre a
   mesma, para ninguém descobrir quem tem conta. No banco fica só o hash
   do link. Usar o link também confirma o e-mail. */
define('SGI_ESQUECI_MSG', 'Se o usuário tiver e-mail cadastrado, enviamos um link para criar uma senha nova. Confira a caixa de entrada e o spam. Sem e-mail cadastrado, peça ao gestor do SGI para resetar a senha.');
function sgi_esqueci_senha(SgiDb $db, $b){
  $u = sgi_achar_login($db, $b['login'] ?? '');
  if(!$u || !$u['email']) return array('msg'=>SGI_ESQUECI_MSG);
  $tkEm = $u['senha_token_em'] ? strtotime($u['senha_token_em']) : 0;
  if($tkEm > time() - 60 && $tkEm <= time() + 60) return array('msg'=>SGI_ESQUECI_MSG);
  $tk = bin2hex(random_bytes(24));
  $db->q("UPDATE sgi_usuarios SET senha_token=?, senha_token_em=? WHERE id=?", array(hash('sha256', $tk), sgi_agora(), (int)$u['id']));
  $link = sgi_url_base().'/apps/sgi.html?redefinir='.$tk;
  $nome = $u['name'] ?: $u['username'];
  $texto = "Olá, $nome.\n\nRecebemos um pedido para criar uma senha nova no SGI Redentor (usuário: {$u['username']}). Abra o link abaixo:\n$link\n\nO link vale por 1 hora. Se não foi você, ignore esta mensagem: a sua senha continua a mesma.";
  $html = sgi_email_molde($nome, 'Recebemos um pedido para criar uma senha nova no SGI (usuário: '.$u['username'].'). Clique no botão para escolher a nova senha.',
    'Criar nova senha', $link, 'O link vale por 1 hora. Se não foi você, ignore esta mensagem: a sua senha continua a mesma.');
  list($ok, $erro) = sgi_mandar_email($u['email'], 'Criar nova senha no SGI Redentor', $texto, $html);
  if(!$ok) sgi_erro('Não foi possível enviar o e-mail agora. Tente mais tarde ou peça ao gestor do SGI para resetar a senha.');
  return array('msg'=>SGI_ESQUECI_MSG);
}
function sgi_redefinir_conta(SgiDb $db, $tk){
  $tk = preg_replace('/[^a-f0-9]/', '', (string)$tk);
  $u = strlen($tk) === 48 ? $db->linha("SELECT * FROM sgi_usuarios WHERE senha_token=? AND ativo=1", array(hash('sha256', $tk))) : null;
  if(!$u) sgi_erro('Este link não vale mais: já foi usado ou foi trocado por um mais novo. Peça outro em "Esqueci minha senha".');
  if(strtotime((string)$u['senha_token_em']) < time() - 3600) sgi_erro('Este link venceu. Peça outro em "Esqueci minha senha".');
  return $u;
}
function sgi_redefinir_info(SgiDb $db, $b){
  $u = sgi_redefinir_conta($db, $b['t'] ?? '');
  return array('nome'=>$u['name'] ?: $u['username'], 'usuario'=>$u['username']);
}
function sgi_redefinir_senha(SgiDb $db, $b){
  $u = sgi_redefinir_conta($db, $b['t'] ?? '');
  $s = (string)($b['senha'] ?? '');
  sgi_senha_valida($s, (string)($b['senha2'] ?? ''));
  if($s === SGI_SENHA_INICIAL) sgi_erro('Escolha uma senha diferente da senha de primeiro acesso.');
  $db->q("UPDATE sgi_usuarios SET senha_hash=?, senha_em=?, trocar_senha=0, senha_token=NULL, senha_token_em=NULL".($u['email_ok'] ? '' : ', email_ok=?')." WHERE id=?",
    $u['email_ok'] ? array(password_hash($s, PASSWORD_DEFAULT), sgi_agora(), (int)$u['id']) : array(password_hash($s, PASSWORD_DEFAULT), sgi_agora(), sgi_agora(), (int)$u['id']));
  if(function_exists('sgi_app_revogar')) sgi_app_revogar($db, (int)$u['id']);
  return array('uid'=>(int)$u['id'], 'user'=>sgi_usuario_publico($u));
}

/* Link clicado: confirma e devolve [ok, mensagem]. */
function sgi_email_confirmar(SgiDb $db, $tk){
  $tk = preg_replace('/[^a-f0-9]/', '', (string)$tk);
  if(strlen($tk) !== 48) return array(false, 'Link inválido.');
  $u = $db->linha("SELECT id, email, email_token_em FROM sgi_usuarios WHERE email_token=?", array($tk));
  if(!$u) return array(false, 'Este link já foi usado ou foi trocado por um mais novo.');
  if(strtotime((string)$u['email_token_em']) < time() - 7*86400) return array(false, 'Este link venceu. Peça um novo dentro do sistema.');
  $db->q("UPDATE sgi_usuarios SET email_ok=?, email_token=NULL, email_token_em=NULL WHERE id=?", array(sgi_agora(), (int)$u['id']));
  return array(true, 'E-mail '.$u['email'].' confirmado. Obrigado!');
}

/* Página que abre ao clicar no link do e-mail. */
function sgi_email_pagina($ok, $msg){
  return sgi_marca_texto('<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Confirmação de e-mail · SGI Redentor</title></head>'.
        '<body style="margin:0;font-family:Segoe UI,Arial,sans-serif;background:#f4f6f9;color:#1f2937;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px;box-sizing:border-box">'.
        '<div style="max-width:440px;width:100%;background:#fff;border:1px solid #dde3ea;border-radius:12px;overflow:hidden;text-align:center">'.
        '<div style="background:#3B4192;border-bottom:3px solid #D9A93F;padding:14px;color:#fff;font-weight:600">SGI Redentor</div>'.
        '<div style="padding:28px 22px"><div style="font-size:40px;line-height:1;color:'.($ok ? '#15803d' : '#b91c1c').'">'.($ok ? '&#10003;' : '!').'</div>'.
        '<p style="font-size:16px;margin:14px 0 22px">'.htmlspecialchars($msg, ENT_QUOTES, 'UTF-8').'</p>'.
        '<a href="apps/sgi.html" style="background:#3B4192;color:#fff;text-decoration:none;padding:11px 20px;border-radius:8px;display:inline-block;font-weight:600">Abrir o SGI</a></div></div></body></html>');
}

/* ══════════════ QR CODE DA CÓPIA IMPRESSA ══════════════
   Cada impressão sai com um QR Code da revisão impressa. Quem aponta a
   câmera vê, sem entrar no SGI, se aquela revisão ainda vale. A página
   nunca mostra o arquivo, e o título de documento restrito fica de fora.
   A assinatura impede trocar o número do link para ver outros documentos. */
function sgi_doc_qr_assina(SgiDb $db, $vid){
  return substr(hash_hmac('sha256', 'docqr|'.(int)$vid, sgi_segredo($db)), 0, 16);
}
function sgi_doc_qr_link(SgiDb $db, $vid){
  return sgi_url_base().'/sgi.php?qr='.(int)$vid.'-'.sgi_doc_qr_assina($db, $vid);
}
/* Devolve [situacao => ok|alerta|erro, titulo, texto, codigo, nome, impressa, vigente, desde]. */
function sgi_doc_qr_situacao(SgiDb $db, $qr){
  $nada = array('situacao'=>'erro', 'titulo'=>'Código não reconhecido', 'texto'=>'Este QR Code não corresponde a nenhum documento do SGI. Procure a área da Qualidade.',
    'codigo'=>null, 'nome'=>null, 'impressa'=>null, 'vigente'=>null, 'desde'=>null);
  if(!is_string($qr) || !preg_match('/^(\d{1,9})-([a-f0-9]{16})$/', $qr, $m) || !hash_equals(sgi_doc_qr_assina($db, $m[1]), $m[2])) return $nada;
  $v = $db->linha("SELECT id, documento_id, versao, status, decidido_em FROM sgi_doc_versoes WHERE id=?", array((int)$m[1]));
  $d = $v ? $db->linha("SELECT codigo, titulo, status, restrito, versao_vigente, validade FROM sgi_documentos WHERE id=?", array((int)$v['documento_id'])) : null;
  if(!$d) return $nada;
  $r = array('codigo'=>$d['codigo'], 'nome'=>(int)$d['restrito'] ? null : $d['titulo'], 'impressa'=>(int)$v['versao'],
    'vigente'=>$d['status'] === 'obsoleto' || $d['versao_vigente'] === null ? null : (int)$d['versao_vigente'],
    'desde'=>$v['status'] === 'aprovada' ? $v['decidido_em'] : null);
  if($d['status'] === 'obsoleto')
    return $r + array('situacao'=>'erro', 'titulo'=>'Documento obsoleto', 'texto'=>'Este documento foi retirado de uso. Não use esta cópia.');
  if($v['status'] === 'pendente')
    return $r + array('situacao'=>'alerta', 'titulo'=>'Revisão ainda não aprovada', 'texto'=>'Esta cópia é de uma revisão em análise. Ela ainda não vale para uso.');
  if($v['status'] !== 'aprovada')
    return $r + array('situacao'=>'erro', 'titulo'=>$v['status'] === 'reprovada' ? 'Revisão não aprovada' : 'Cópia desatualizada',
      'texto'=>$r['vigente'] !== null ? 'Não use esta cópia. A revisão que vale agora é a '.$r['vigente'].'.' : 'Não use esta cópia.');
  if($d['validade'] && $d['validade'] < sgi_hoje())
    return $r + array('situacao'=>'alerta', 'titulo'=>'Documento com validade vencida',
      'texto'=>'Esta é a última revisão, mas a validade terminou em '.date('d/m/Y', strtotime($d['validade'])).'. Consulte a área da Qualidade.');
  return $r + array('situacao'=>'ok', 'titulo'=>'Cópia válida', 'texto'=>'Esta é a revisão vigente do documento.');
}
function sgi_doc_qr_pagina($s){
  $h = function($x){ return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
  $cor = array('ok'=>'#15803d', 'alerta'=>'#b45309', 'erro'=>'#b91c1c')[$s['situacao']];
  $li = function($a, $b) use ($h){ return '<div style="display:flex;justify-content:space-between;gap:16px;padding:10px 0;border-top:1px solid #e5e9ef"><span style="color:#5b6472">'.$a.'</span><b style="text-align:right">'.$h($b).'</b></div>'; };
  $dados = '';
  if($s['codigo'] !== null){
    $dados = $li('Documento', $s['codigo']).($s['nome'] !== null ? $li('Título', $s['nome']) : '').$li('Revisão desta cópia', $s['impressa']).
      ($s['vigente'] !== null ? $li('Revisão vigente', $s['vigente']) : '').($s['desde'] ? $li('Aprovada em', date('d/m/Y', strtotime($s['desde']))) : '').
      $li('Consultado em', date('d/m/Y H:i', strtotime(sgi_agora())));
  }
  return sgi_marca_texto('<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Conferir documento · SGI Redentor</title></head>'.
    '<body style="margin:0;font-family:Segoe UI,Roboto,Arial,sans-serif;background:#f4f6f9;color:#1f2937;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px;box-sizing:border-box">'.
    '<main style="max-width:440px;width:100%;background:#fff;border:1px solid #dde3ea;border-radius:12px;overflow:hidden">'.
    '<div style="background:#3B4192;border-bottom:3px solid #D9A93F;padding:14px;color:#fff;font-weight:600;text-align:center">SGI Redentor</div>'.
    '<div style="background:'.$cor.';color:#fff;padding:24px 22px;text-align:center"><div style="font-size:44px;line-height:1" aria-hidden="true">'.($s['situacao'] === 'ok' ? '&#10003;' : ($s['situacao'] === 'alerta' ? '!' : '&#10005;')).'</div>'.
    '<h1 style="font-size:24px;line-height:1.2;margin:12px 0 6px">'.$h($s['titulo']).'</h1><p style="font-size:16px;line-height:1.4;margin:0">'.$h($s['texto']).'</p></div>'.
    '<div style="padding:12px 22px 22px;font-size:15px;line-height:1.4">'.$dados.
    '<a href="apps/sgi.html" style="display:block;margin-top:16px;text-align:center;background:#3B4192;color:#fff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:600">Abrir o SGI</a></div></main></body></html>');
}

/* ══════════════ QUEM ESTÁ PEDINDO ══════════════ */

function sgi_eu(SgiDb $db, $uid){
  $u = $db->linha("SELECT id, name, username, role FROM sgi_usuarios WHERE id=? AND ativo=1", array((int)$uid));
  if(!$u) sgi_erro('Usuário não encontrado ou desativado. Entre novamente.');
  $a = $db->linha("SELECT papel, empresas, nivel_id FROM sgi_acessos WHERE usuario_id=?", array((int)$uid));

  $papel = $a ? $a['papel'] : null;
  $nivel = null; $perms = null;
  if($a && $a['nivel_id']){
    $nivel = $db->linha("SELECT id, nome, permissoes FROM sgi_niveis WHERE id=?", array((int)$a['nivel_id']));
    if($nivel){ $perms = sgi_limpar_perms(json_decode($nivel['permissoes'] ?: '[]', true)); $papel = sgi_papel_de_perms($perms); }
  }
  if($u['role'] === 'admin'){ $papel = 'gestor'; $perms = sgi_todas_perms(); }
  if($perms === null) $perms = sgi_perms_legado($papel);

  $todas = array_map('intval', array_column(
    $db->q("SELECT id FROM sgi_empresas WHERE ativo=1 ORDER BY ordem, nome"), 'id'));
  /* Todas as empresas: administrador, gestor antigo (sem nível) e quem
     cuida de usuários/níveis. Um nível com "acesso total" num módulo
     (ex.: nc.total) vira gestor, mas fica nas empresas marcadas para ele;
     sem nenhuma marcada, continua vendo todas, como antes. */
  $lista = $a && $a['empresas'] ? array_map('intval', (array)json_decode($a['empresas'], true)) : array();
  $geral = $u['role'] === 'admin' || !$nivel || in_array('geral.niveis', $perms, true) || in_array('geral.usuarios', $perms, true);
  if(($papel === 'gestor' || in_array('nc.total', $perms, true) || in_array('geral.usuarios', $perms, true)) && ($geral || !$lista)) $emp = $todas;
  else $emp = array_values(array_intersect($todas, $lista));
  $cfg = sgi_cfg($db); $off = array();
  foreach(array_keys(sgi_modulos_lista()) as $m) if(($cfg['mod_'.$m] ?? '1') === '0') $off[] = $m;
  return array('id'=>(int)$u['id'], 'nome'=>$u['name'] ?: $u['username'], 'mods_off'=>$off,
               'papel'=>$papel, 'empresas'=>$emp, 'admin_hub'=>$u['role'] === 'admin',
               'nivel_id'=>$nivel && $u['role'] !== 'admin' ? (int)$nivel['id'] : null,
               'nivel'=>$u['role'] === 'admin' ? 'Administrador do SGI' : ($nivel ? $nivel['nome'] : null), 'perms'=>$perms);
}

/* ══════════════ NÍVEIS DE ACESSO ══════════════
   Cada nível diz, módulo por módulo, o que quem está nele pode fazer.
   "_modulo" liga o módulo inteiro; sem ele a pessoa nem vê o módulo.
   Os níveis e as marcações são dados (tabela sgi_niveis): a Redentor
   trouxe os seus do sistema anterior e o gestor ajusta em Configurações.

   Quem ainda não tem nível segue no esquema antigo de papel (gestor,
   membro, leitor): sgi_perms_legado() traduz o papel em permissões e as
   checagens antigas continuam valendo para essas pessoas. */
function sgi_permissoes(){
  return array(
    'geral' => array('titulo'=>'Geral', 'itens'=>array(
      'empresa'=>'Dados da empresa', 'unidades'=>'Unidades da empresa', 'processos'=>'Processos',
      'niveis'=>'Níveis de acesso', 'usuarios'=>'Acessos dos usuários')),
    'doc' => array('titulo'=>'Documentos', 'itens'=>array(
      'internos'=>'Documentos internos', 'externos'=>'Documentos externos', 'registros'=>'Registros',
      'categorias'=>'Categorias de documentos', 'revisoes'=>'Ver revisões anteriores',
      'excluir'=>'Excluir ou tornar obsoleto', 'baixar'=>'Baixar o arquivo', 'imprimir_controlada'=>'Imprimir cópia controlada',
      'imprimir_nao_controlada'=>'Imprimir cópia não controlada', 'copias_controladas'=>'Excluir ou alterar cópias controladas impressas',
      'substituir_arquivo'=>'Substituir arquivo', 'categoria_registro'=>'Categoria de registro',
      'so_minhas_pendencias'=>'Ver só as pendências em que está envolvido', 'pendencia_outros'=>'Ver pendências dos outros')),
    'ind' => array('titulo'=>'Indicadores', 'itens'=>array(
      'objetivos'=>'Objetivos', 'indicadores'=>'Cadastrar e lançar indicadores', 'excluir'=>'Excluir indicador',
      'pendencia_outros'=>'Ver pendências dos outros')),
    'nc' => array('titulo'=>'Não conformidades', 'itens'=>array(
      'nova'=>'Registrar ocorrência', 'aprovar'=>'Aprovar ocorrências', 'analise'=>'Análise e plano de ação',
      'validar_planos'=>'Validar planos', 'eficacia'=>'Avaliar eficácia', 'origem'=>'Cadastrar origem',
      'pendencia_outros'=>'Ver pendências dos outros', 'reabrir'=>'Reabrir', 'acompanhar'=>'Acompanhar implementação',
      'excluir'=>'Excluir ocorrência', 'acoes_iniciais'=>'Responsável por ações iniciais', 'consulta'=>'Acesso à consulta',
      'visao_geral'=>'Acesso à visão geral', 'planejamento'=>'Planejamento anual', 'cancelar'=>'Cancelar',
      'alterar_plano'=>'Sempre alterar o plano de ação', 'total'=>'Acesso total ao módulo')),
  ) + sgi_mods_perms();
}
/* Módulos que o administrador pode ligar e desligar em Configurações. */
function sgi_modulos_lista(){
  return array('doc'=>'Documentos', 'ind'=>'Indicadores', 'nc'=>'Não conformidades', 'aud'=>'Auditorias',
               'cal'=>'Calibração', 'risco'=>'Riscos', 'oport'=>'Oportunidades', 'forn'=>'Fornecedores', 'pasta'=>'Registros', 'agd'=>'Agenda');
}
function sgi_todas_perms(){
  $r = array();
  foreach(sgi_permissoes() as $m => $def){ $r[] = $m.'._modulo'; foreach($def['itens'] as $k => $t) $r[] = $m.'.'.$k; }
  return $r;
}
function sgi_perms_legado($papel){
  if($papel === 'gestor') return sgi_todas_perms();
  $leitor = array('doc._modulo','doc.internos','doc.externos','doc.registros','ind._modulo','nc._modulo','nc.nova','nc.consulta','nc.acompanhar');
  if($papel === 'leitor') return $leitor;
  if($papel === 'membro') return array_merge($leitor, array('doc.revisoes','doc.baixar','doc.imprimir_nao_controlada','ind.indicadores','nc.analise','nc.acoes_iniciais','nc.planejamento','nc.alterar_plano'));
  return array();
}
/* Papel resumido de um nível — usado pelas telas e pelas listas de
   responsáveis, que ainda falam em gestor/membro/leitor. */
/* Permissões que um acesso (papel antigo ou nível) dá. */
function sgi_perms_acesso(SgiDb $db, $papel, $nivel_id){
  if($nivel_id){
    $nv = $db->valor("SELECT permissoes FROM sgi_niveis WHERE id=?", array((int)$nivel_id));
    return sgi_limpar_perms(json_decode($nv ?: '[]', true));
  }
  return sgi_perms_legado($papel);
}
/* Quem cuida de usuários sem ser gestor do SGI só dá acesso que ele mesmo
   tem, não mexe no próprio acesso nem em quem tem mais acesso que ele, e
   não define senha de conta que já existe (a pessoa recebe o link). */
function sgi_cadastro_limite(SgiDb $db, $me, $alvoId, $papel, $nivel_id, $senha){
  if(!empty($me['admin_hub']) || $me['papel'] === 'gestor') return;
  $minhas = $me['perms'] ?? array();
  $acima = function($perms) use ($minhas){ return (bool)array_diff($perms, $minhas); };
  if($alvoId){
    $at = $db->linha("SELECT papel, nivel_id FROM sgi_acessos WHERE usuario_id=?", array((int)$alvoId));
    if((int)$alvoId === (int)$me['id']){
      if(!$at || (string)$at['papel'] !== (string)$papel || (int)$at['nivel_id'] !== (int)$nivel_id)
        sgi_erro('Você não pode mudar o seu próprio nível de acesso. Peça ao gestor do SGI.');
    } elseif($at && $acima(sgi_perms_acesso($db, $at['papel'], $at['nivel_id'])))
      sgi_erro('Esta pessoa tem acesso que você não tem. Só o gestor do SGI altera o cadastro dela.');
    if($senha && (int)$alvoId !== (int)$me['id'])
      sgi_erro('Só o gestor do SGI define a senha de quem já tem conta. Deixe a senha em branco: a pessoa troca pelo "Esqueci minha senha".');
  }
  if($papel === 'gestor' || $acima(sgi_perms_acesso($db, $papel, $nivel_id)))
    sgi_erro('Você só pode dar um nível com permissões que você também tem.');
}
function sgi_papel_de_perms($p){
  /* Gestor do SGI só com "Níveis de acesso" (quem edita os níveis já pode
     se dar qualquer permissão). "Acesso total NC" e "Usuários" ficam no
     que dizem: o módulo NC inteiro e o cadastro de pessoas. */
  if(in_array('geral.niveis', $p, true)) return 'gestor';
  foreach(array('nc.total','nc.nova','nc.analise','ind.indicadores','doc.substituir_arquivo') as $k) if(in_array($k, $p, true)) return 'membro';
  return $p ? 'leitor' : null;
}
function sgi_limpar_perms($lista){
  $validas = sgi_todas_perms();
  return array_values(array_intersect($validas, array_map('strval', (array)$lista)));
}
function sgi_pode($me, $chave){
  if(!empty($me['admin_hub'])) return true;
  $p = $me['perms'] ?? array();
  if(in_array($chave, $p, true)) return true;
  /* "Acesso total ao módulo" de NC libera qualquer item do módulo. */
  return strpos($chave, 'nc.') === 0 && in_array('nc.total', $p, true);
}
/* Com nível: confere a permissão. Sem nível: o papel antigo decide. */
function sgi_exige_perm($me, $chave, $papel_antigo){
  if(empty($me['nivel_id'])){ sgi_exige($me, $papel_antigo); return; }
  if(!sgi_pode($me, $chave)){
    $p = explode('.', $chave); $def = sgi_permissoes()[$p[0]] ?? null;
    $rot = $def ? ($p[1] === '_modulo' ? $def['titulo'] : ($def['itens'][$p[1]] ?? $chave)) : $chave;
    sgi_erro('Seu nível de acesso não permite: '.$rot.'.');
  }
}
function sgi_exige_modulo($me, $mod){
  if(!empty($me['mods_off']) && in_array($mod, $me['mods_off'], true))
    sgi_erro('O módulo '.(sgi_modulos_lista()[$mod] ?? $mod).' está desligado. O administrador liga em Configurações.');
  if(empty($me['nivel_id']) || sgi_pode($me, $mod.'._modulo')) return;
  sgi_erro('Seu nível de acesso não inclui o módulo '.sgi_permissoes()[$mod]['titulo'].'.');
}
/* Código automático do documento: prefixo por tipo + sequência de 4
   dígitos (POP-0001). O gestor troca os prefixos em Configurações; tipo sem
   prefixo continua com o código digitado. */
function sgi_prefixos_padrao(){
  return array('Manual'=>'MAN', 'Política'=>'POL', 'Procedimento (POP)'=>'POP', 'Instrução de trabalho'=>'IT',
    'Formulário'=>'FOR', 'Plano'=>'PLA', 'Registro'=>'REG', 'Documento externo'=>'EXT');
}
function sgi_doc_prefixos(SgiDb $db){
  $p = json_decode(sgi_cfg($db)['doc_prefixos'] ?? '', true);
  return is_array($p) ? $p + sgi_prefixos_padrao() : sgi_prefixos_padrao();
}
/* Categorias de documento: as do padrão mais as criadas pelo "+ Novo".
   Cada uma tem nome e sigla; a sigla puxa o código automático. */
/* Tipos da configuração e também os que já existem nos documentos (ex.:
   "Diagrama de processo", que veio na importação): todos aparecem no
   filtro e no cadastro. */
function sgi_doc_tipos(SgiDb $db){
  $t = array_map('strval', array_keys(sgi_doc_prefixos($db)));
  foreach($db->q("SELECT DISTINCT tipo FROM sgi_documentos WHERE tipo IS NOT NULL AND tipo<>'' ORDER BY tipo") as $r)
    if(!in_array((string)$r['tipo'], $t, true)) $t[] = (string)$r['tipo'];
  return $t;
}
function sgi_doc_categorias(SgiDb $db){
  $r = array();
  foreach(sgi_doc_prefixos($db) as $nome => $sig){
    $nome = (string)$nome;
    $r[] = array('nome'=>$nome, 'sigla'=>(string)$sig, 'rotulo'=>$sig !== '' ? $sig.' - '.$nome : $nome);
  }
  usort($r, function($a, $b){ return strcmp($a['rotulo'], $b['rotulo']); });
  return $r;
}
function sgi_cfg_gravar(SgiDb $db, $k, $v){
  $chave = 'cfg_'.$k;
  if($db->valor("SELECT chave FROM sgi_config WHERE chave=?", array($chave)) !== null)
    $db->q("UPDATE sgi_config SET valor=? WHERE chave=?", array($v, $chave));
  else $db->q("INSERT INTO sgi_config (chave, valor) VALUES (?, ?)", array($chave, $v));
}
/* Próxima revisão: a planejada no cadastro, se for maior que a última. */
function sgi_doc_proxima_rev(SgiDb $db, $d){
  return max(sgi_doc_ultima_rev($db, $d) + 1, (int)($d['revisao_prevista'] ?? 0));
}
function sgi_doc_proximo_codigo(SgiDb $db, $tipo){
  $pre = sgi_doc_prefixos($db)[(string)$tipo] ?? '';
  if($pre === '') return null;
  $max = 0;
  foreach($db->q("SELECT codigo FROM sgi_documentos WHERE codigo LIKE ?", array($pre.'-%')) as $r)
    if(preg_match('/^'.preg_quote($pre, '/').'-(\d+)$/', $r['codigo'], $m)) $max = max($max, (int)$m[1]);
  return $pre.'-'.str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

/* Aviso de cadastro parecido: mesmo título, ignorando acento, caixa e
   pontuação, ou títulos quase iguais (90% ou mais). */
function sgi_titulo_chave($t){
  $t = mb_strtolower(trim((string)$t), 'UTF-8');
  $t = strtr($t, array('á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
    'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n'));
  return trim(preg_replace('/[^a-z0-9]+/', ' ', $t));
}
function sgi_parecido($a, $b){
  $a = sgi_titulo_chave($a); $b = sgi_titulo_chave($b);
  if($a === '' || $b === '') return false;
  if($a === $b) return true;
  if(min(strlen($a), strlen($b)) < 8) return false;
  similar_text($a, $b, $pct);
  return $pct >= 90;
}
/* Reincidência: o mesmo problema de novo, mesmo escrito de outro jeito.
   Compara as palavras que importam do título (sem acento, sem as curtas). */
function sgi_palavras($t){
  $t = mb_strtolower((string)$t, 'UTF-8');
  $t = strtr($t, array('á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ü'=>'u','ç'=>'c'));
  $fora = array('para','pela','pelo','como','sobre','entre','sem','com','dos','das','que','nao','uma','foi','esta','estao');
  $l = array();
  /* Número (carro, linha) não conta: o mesmo problema em outro carro é reincidência. */
  foreach(preg_split('/[^a-z0-9]+/', $t) as $w) if(strlen($w) >= 4 && !ctype_digit($w) && !in_array($w, $fora, true)) $l[$w] = 1;
  return array_keys($l);
}
/* Peso de cada palavra: as que aparecem em muitos títulos da empresa
   ("ônibus", "garagem") pesam pouco; as que dizem o problema pesam mais. */
function sgi_peso_palavras($titulos){
  $df = array(); $n = 0;
  foreach($titulos as $t){ $n++; foreach(sgi_palavras($t) as $w) $df[$w] = ($df[$w] ?? 0) + 1; }
  $p = array(); foreach($df as $w => $q) $p[$w] = log(($n + 1) / ($q + 1)) + 1;
  return $p;
}
function sgi_reincidente($a, $b, $peso = null){
  if(sgi_parecido($a, $b)) return true;
  $x = sgi_palavras($a); $y = sgi_palavras($b);
  if(count($x) < 2 || count($y) < 2) return false;
  $comum = array_intersect($x, $y);
  if(count($comum) < 2) return false;
  $w = function($l) use ($peso){ $s = 0; foreach($l as $k) $s += $peso ? ($peso[$k] ?? max($peso ?: array(1))) : 1; return $s; };
  return $w($comum) / $w(array_unique(array_merge($x, $y))) >= 0.6;
}
/* NCs parecidas com esta na mesma empresa, de até 12 meses antes. */
function sgi_oc_reincidencias(SgiDb $db, $o){
  $ini = date('Y-m-d', strtotime(substr((string)$o['criado_em'], 0, 10).' -365 days'));
  $r = array();
  $peso = sgi_peso_palavras(array_column($db->q("SELECT titulo FROM sgi_ocorrencias WHERE empresa_id=? AND tipo=? ORDER BY id DESC LIMIT 2000",
    array((int)$o['empresa_id'], $o['tipo'])), 'titulo'));
  foreach($db->q("SELECT id, numero, titulo, status, criado_em, causa_raiz, eficacia FROM sgi_ocorrencias
      WHERE empresa_id=? AND tipo=? AND id<>? AND status<>'cancelada' AND criado_em >= ? AND (criado_em < ? OR (criado_em=? AND id<?))
      ORDER BY criado_em DESC, id DESC LIMIT 500",
      array((int)$o['empresa_id'], $o['tipo'], (int)$o['id'], $ini, $o['criado_em'], $o['criado_em'], (int)$o['id'])) as $x)
    if(sgi_reincidente($x['titulo'], $o['titulo'], $peso)) $r[] = $x;
  return array_slice($r, 0, 5);
}

function sgi_cfg(SgiDb $db){
  $r = array();
  foreach($db->q("SELECT chave, valor FROM sgi_config WHERE chave LIKE 'cfg_%'") as $c) $r[substr($c['chave'], 4)] = $c['valor'];
  return $r + array('nc_validar_plano'=>'0', 'nc_validador'=>'', 'nc_dias_etapas'=>'7', 'nc_obrigar_acoes_iniciais'=>'0',
    'ishikawa'=>'Método|Máquina|Mão de obra|Material|Meio ambiente|Medição', 'doc_revisao'=>'numero',
    'doc_restricao_obrigatoria'=>'0', 'ind_dias_pendencia'=>'0', 'ind_bsc'=>'0', 'nc_verificadores'=>'', 'doc_aprovadores'=>'',
    'doc_prefixos'=>json_encode(sgi_prefixos_padrao(), JSON_UNESCAPED_UNICODE),
    'agd_salas'=>json_encode(sgi_salas_padrao(), JSON_UNESCAPED_UNICODE),
    'mod_doc'=>'1', 'mod_ind'=>'1', 'mod_nc'=>'1', 'mod_aud'=>'1', 'mod_cal'=>'1', 'mod_risco'=>'1', 'mod_oport'=>'1', 'mod_forn'=>'1', 'mod_pasta'=>'1');
}

function sgi_nivel($papel){ return array('leitor'=>1, 'membro'=>2, 'gestor'=>3)[$papel] ?? 0; }
function sgi_exige($me, $papel){
  if(sgi_nivel($me['papel']) < sgi_nivel($papel)){
    sgi_erro($papel === 'gestor' ? 'Só o gestor do SGI pode fazer isso.'
                                 : 'Seu acesso ao SGI é só de leitura para isso.');
  }
}
function sgi_empresa_ok($me, $empresa_id){
  if(!in_array((int)$empresa_id, $me['empresas'], true))
    sgi_erro('Você não tem acesso a essa empresa no SGI.');
}
/* "IN (?,?,?)" com as empresas do usuário. Sem empresa, nada casa. */
function sgi_in($ids){
  if(!$ids) return array('(0)', array());
  return array('('.implode(',', array_fill(0, count($ids), '?')).')', array_values($ids));
}

/* ══════════════ VALIDAÇÃO ══════════════ */

function sgi_txt($b, $k, $max, $obrig = false, $rotulo = null){
  $v = isset($b[$k]) ? trim((string)$b[$k]) : '';
  if($obrig && $v === '') sgi_erro('Preencha: '.($rotulo ?: $k).'.');
  if(mb_strlen($v, 'UTF-8') > $max) sgi_erro(($rotulo ?: $k).': no máximo '.$max.' caracteres.');
  return $v === '' ? null : $v;
}
function sgi_data($b, $k, $obrig = false, $rotulo = null){
  $v = isset($b[$k]) ? trim((string)$b[$k]) : '';
  if($v === ''){ if($obrig) sgi_erro('Informe a data: '.($rotulo ?: $k).'.'); return null; }
  $d = DateTime::createFromFormat('Y-m-d', $v);
  if(!$d || $d->format('Y-m-d') !== $v) sgi_erro('Data inválida em '.($rotulo ?: $k).'.');
  return $v;
}
function sgi_escolha($b, $k, $opcoes, $padrao = null){
  $v = isset($b[$k]) ? (string)$b[$k] : '';
  if($v === '') return $padrao;
  if(!in_array($v, $opcoes, true)) sgi_erro('Valor inválido em '.$k.'.');
  return $v;
}
function sgi_usuario_valido(SgiDb $db, $id){
  if($id === null || $id === '' || (int)$id === 0) return null;
  if(!$db->valor("SELECT id FROM sgi_usuarios WHERE id=?", array((int)$id))) sgi_erro('Responsável não encontrado.');
  return (int)$id;
}

function sgi_hist(SgiDb $db, $ref, $id, $me, $texto, $tipo = 'evento'){
  $db->inserir('sgi_historico', array('ref_tipo'=>$ref, 'ref_id'=>(int)$id,
    'usuario_id'=>$me ? $me['id'] : null, 'tipo'=>$tipo, 'texto'=>$texto, 'em'=>sgi_agora()));
}

/* Corresponsáveis da ação: apoiam o responsável principal, veem a ação nas
   pendências e podem concluir e anexar evidência. */
function sgi_acao_pessoas(SgiDb $db, $acao_id){
  return array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_acao_pessoas WHERE acao_id=? ORDER BY usuario_id", array((int)$acao_id)), 'usuario_id'));
}
function sgi_acao_envolvido(SgiDb $db, $a, $uid){
  return (int)$a['responsavel_id'] === (int)$uid || in_array((int)$uid, sgi_acao_pessoas($db, $a['id']), true);
}
/* Trecho de SQL: a ação "a" é minha (responsável ou corresponsável). */
/* O que é comigo nas ocorrências: [ações, ocorrências em que sou o
   responsável, verificações de eficácia (gestor)]. Usado no Início, no
   sino e nos avisos por e-mail. */
function sgi_oc_pendencias_minhas(SgiDb $db, $me){
  if(empty($me['empresas'])) return array(array(), array(), array());
  list($in, $pin) = sgi_in($me['empresas']);
  $acoes = $db->q("SELECT a.id, a.descricao, a.prazo, a.tipo, o.id ocorrencia_id, o.numero, o.titulo
    FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
    WHERE ".sgi_sql_acao_minha()." AND a.status='pendente' AND o.empresa_id IN $in
    ORDER BY (a.prazo IS NULL), a.prazo LIMIT 50", array_merge(array($me['id'], $me['id']), $pin));
  /* Na verificação de eficácia o responsável já fez a parte dele: a
     tarefa passa a ser do gestor, com a data prevista da verificação. */
  $ocs = $db->q("SELECT id, numero, titulo, status, prazo, tipo, ciclo FROM sgi_ocorrencias
    WHERE responsavel_id=? AND status NOT IN ('encerrada','cancelada','verificacao') AND empresa_id IN $in ORDER BY (prazo IS NULL), prazo LIMIT 50",
    array_merge(array($me['id']), $pin));
  $verif = array();
  foreach($db->q("SELECT id, numero, titulo, eficacia_prazo prazo, eficacia_resp_id, aberta_por, ciclo FROM sgi_ocorrencias
    WHERE status='verificacao' AND empresa_id IN $in ORDER BY (eficacia_prazo IS NULL), eficacia_prazo, atualizado_em", $pin) as $o){
    $mm = $me; unset($mm['admin_hub']);
    if(sgi_oc_verificador_ok($db, $mm, $o)){ unset($o['eficacia_resp_id'], $o['aberta_por']); $o['ciclo'] = (int)$o['ciclo'] ?: 1; $verif[] = $o; }
  }
  return array($acoes, $ocs, $verif);
}
/* Data prevista da verificação de eficácia: obrigatória, de hoje em diante. */
function sgi_oc_data_eficacia($b){
  $dv = (string)($b['eficacia_prazo'] ?? '');
  if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dv) || !strtotime($dv)) sgi_erro('Informe a data da verificação de eficácia.');
  if($dv < sgi_hoje()) sgi_erro('A data da verificação de eficácia não pode ficar no passado.');
  return $dv;
}
function sgi_sql_acao_minha(){
  return "(a.responsavel_id=? OR EXISTS (SELECT 1 FROM sgi_acao_pessoas ap WHERE ap.acao_id=a.id AND ap.usuario_id=?))";
}

function sgi_nomes(SgiDb $db){
  $m = array();
  foreach($db->q("SELECT id, name, username FROM sgi_usuarios") as $u)
    $m[(int)$u['id']] = $u['name'] ?: $u['username'];
  return $m;
}

/* ══════════════ ARQUIVOS ══════════════ */

function sgi_pasta(){
  $d = defined('SGI_PASTA') ? SGI_PASTA : __DIR__.'/uploads/sgi';
  if(!is_dir($d)) @mkdir($d, 0755, true);
  /* Documento interno e evidência de RNC não são públicos: a pasta nega
     tudo, e o download passa por baixar(), que confere o acesso. */
  if(!file_exists($d.'/.htaccess'))
    @file_put_contents($d.'/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
  if(!is_dir($d) || !is_writable($d)) sgi_erro('A pasta uploads/sgi não existe ou não aceita gravação.');
  return $d;
}

function sgi_guardar_arquivo($f, $extras = array(), $max = SGI_MAX_BYTES){
  if(!$f || !isset($f['error'])) sgi_erro('Nenhum arquivo recebido.');
  if($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE)
    sgi_erro('Arquivo maior que o servidor aceita.');
  if($f['error'] !== UPLOAD_ERR_OK) sgi_erro('O envio do arquivo falhou (código '.$f['error'].').');
  if($f['size'] > $max) sgi_erro('Arquivo acima de '.round($max / 1048576).' MB.');

  $nome = basename((string)$f['name']);
  $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
  $ok = array('pdf','doc','docx','xls','xlsx','ppt','pptx','odt','ods','odp','txt','csv',
              'jpg','jpeg','png','webp','gif','heic','mp4','mov','zip');
  $ok = array_merge($ok, $extras);
  if(!in_array($ext, $ok, true)) sgi_erro('Tipo de arquivo não aceito (.'.$ext.').');

  $guardado = bin2hex(random_bytes(16)).'.'.$ext;
  $destino = sgi_pasta().'/'.$guardado;
  $movido = defined('SGI_TESTE') ? @copy($f['tmp_name'], $destino) : @move_uploaded_file($f['tmp_name'], $destino);
  if(!$movido) sgi_erro('Não foi possível gravar o arquivo no servidor.');
  sgi_converter_fundo($destino);

  $mime = 'application/octet-stream';
  if(function_exists('finfo_open')){ $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, $destino) ?: $mime; finfo_close($fi); }
  return array('arquivo'=>$guardado, 'nome_original'=>mb_substr($nome, 0, 200, 'UTF-8'),
               'mime'=>$mime, 'bytes'=>(int)$f['size']);
}

/* ══════════════ REGRAS DAS OCORRÊNCIAS ══════════════ */

function sgi_prefixo($tipo){ return array('nc'=>'RNC', 'reclamacao'=>'REC', 'melhoria'=>'OM')[$tipo]; }

/* Para onde cada tipo pode ir a partir de cada fase. A reclamação não
   passa por análise de causa nem eficácia: se o problema for sistêmico,
   ela gera uma RNC, que passa. */
function sgi_transicoes($tipo){
  if($tipo === 'nc') return array(
    'aberta'=>array('analise','cancelada'),
    'analise'=>array('acao','aberta','cancelada'),
    'acao'=>array('verificacao','analise','cancelada'),
    'verificacao'=>array('encerrada','acao'),
    'encerrada'=>array('analise'),
    'cancelada'=>array('aberta'));
  return array(
    'aberta'=>array('acao','encerrada','cancelada'),
    'acao'=>array('encerrada','aberta','cancelada'),
    'encerrada'=>array('acao'),
    'cancelada'=>array('aberta'));
}

function sgi_oc_carregar(SgiDb $db, $me, $id){
  $o = $db->linha("SELECT * FROM sgi_ocorrencias WHERE id=?", array((int)$id));
  if(!$o) sgi_erro('Ocorrência não encontrada.');
  sgi_empresa_ok($me, $o['empresa_id']);
  return $o;
}

/* ── Campos extras da NC ──
   Definidos pelo gestor: [{id, nome, tipo, opcoes, fase, obrigatorio, ativo}].
   tipo: texto, longo, sim_nao, lista, data, numero. fase: registro (cadastro
   da ocorrência) ou analise (análise de causa). Obrigatório vale ao
   registrar (fase registro) e ao sair da análise para o plano (fase analise). */
/* Quem verifica a eficácia e quem aprova documentos (Configurações).
   Lista vazia: vale a regra antiga, o gestor do SGI. */
/* "1.500,50", "1500.5" ou "R$ 300" → número; vazio → null. */
function sgi_valor_reais($v){
  $v = trim(str_replace(array('R$', ' '), '', (string)$v));
  if($v === '') return null;
  if(strpos($v, ',') !== false) $v = str_replace(',', '.', str_replace('.', '', $v));
  if(!is_numeric($v) || (float)$v < 0 || (float)$v > 9999999999) sgi_erro('Custo: informe um valor em reais (ex.: 1.500,00).');
  return round((float)$v, 2);
}
function sgi_cfg_ids(SgiDb $db, $k){
  $v = $db->valor("SELECT valor FROM sgi_config WHERE chave=?", array('cfg_'.$k));
  return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$v)))));
}
/* Regra: quem abriu a RNC avalia a eficácia. Ao enviar para a verificação
   ela já vem escolhida (dá para trocar, por exemplo se a pessoa saiu). Sem
   ninguém escolhido, valem quem abriu, a lista de Configurações ou os gestores. */
function sgi_oc_verificador_ok(SgiDb $db, $me, $o){
  if(!empty($me['admin_hub'])) return true;
  if(!empty($o['eficacia_resp_id'])) return (int)$o['eficacia_resp_id'] === (int)$me['id'];
  if(!empty($o['aberta_por']) && (int)$o['aberta_por'] === (int)$me['id']) return true;
  $l = sgi_cfg_ids($db, 'nc_verificadores');
  if($l) return in_array((int)$me['id'], $l, true);
  return empty($me['nivel_id']) ? $me['papel'] === 'gestor' : sgi_pode($me, 'nc.eficacia');
}
function sgi_oc_exige_verificador(SgiDb $db, $me, $o){
  if(sgi_oc_verificador_ok($db, $me, $o)) return;
  if(!empty($o['eficacia_resp_id'])){
    $nm = sgi_nomes($db);
    sgi_erro('Só '.($nm[(int)$o['eficacia_resp_id']] ?? 'o responsável escolhido').' verifica a eficácia desta ocorrência.');
  }
  sgi_erro(sgi_cfg_ids($db, 'nc_verificadores') ? 'Só quem está na lista de verificadores da eficácia (Configurações) verifica.' : 'Só o gestor do SGI verifica a eficácia.');
}
/* Responsável pela verificação: precisa estar na lista, se houver lista. */
function sgi_oc_resp_eficacia(SgiDb $db, $b, $o = null){
  $r = sgi_usuario_valido($db, $b['eficacia_resp_id'] ?? null);
  $abriu = $o && !empty($o['aberta_por']) && $db->valor("SELECT id FROM sgi_usuarios WHERE id=? AND ativo=1", array((int)$o['aberta_por'])) ? (int)$o['aberta_por'] : 0;
  /* Ninguém escolhido: fica com quem abriu a RNC. */
  if(!$r) return $abriu ?: null;
  $l = sgi_cfg_ids($db, 'nc_verificadores');
  if($l && !in_array((int)$r, $l, true) && (int)$r !== $abriu) sgi_erro('Essa pessoa não está na lista de verificadores da eficácia (Configurações). Quem abriu a RNC também pode verificar.');
  return $r;
}
function sgi_doc_aprovador_ok(SgiDb $db, $me, $d){
  if(!empty($me['admin_hub'])) return true;
  $l = sgi_cfg_ids($db, 'doc_aprovadores');
  if($d['aprovador_id']) return (int)$d['aprovador_id'] === (int)$me['id'] && (!$l || in_array((int)$me['id'], $l, true));
  return $l ? in_array((int)$me['id'], $l, true) : $me['papel'] === 'gestor';
}
/* Ponto final, a não ser que a frase já termine em ? ou ! */
function sgi_frase($t){ return preg_match('/[?!.]$/u', $t) ? $t : $t.'.'; }
function sgi_nc_campos(SgiDb $db){
  $l = json_decode((string)$db->valor("SELECT valor FROM sgi_config WHERE chave='cfg_nc_campos'"), true);
  return is_array($l) ? array_values(array_filter($l, 'is_array')) : array();
}
function sgi_nc_tipos_campo(){
  return array('texto'=>'Texto curto', 'longo'=>'Texto longo', 'sim_nao'=>'Sim ou não', 'lista'=>'Lista de opções', 'data'=>'Data', 'numero'=>'Número');
}
/* Confere e limpa um valor conforme o tipo do campo. */
function sgi_nc_extra_valor($c, $v){
  $v = trim((string)$v);
  if($v === '') return '';
  switch($c['tipo']){
    case 'sim_nao':
      $n = imp_sem_acento($v);
      if($n === 'sim' || $n === 's') return 'sim';
      if($n === 'nao' || $n === 'n') return 'nao';
      sgi_erro('"'.$c['nome'].'": responda sim ou não.');
    case 'lista':
      if(!in_array($v, (array)($c['opcoes'] ?? array()), true)) sgi_erro('"'.$c['nome'].'": escolha uma das opções.');
      return $v;
    case 'data':
      if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) sgi_erro('"'.$c['nome'].'": data inválida.');
      return $v;
    case 'numero':
      $x = strpos($v, ',') !== false ? str_replace(array('.', ','), array('', '.'), $v) : $v; /* 1.500,50 → 1500.50 */
      if(!is_numeric($x)) sgi_erro('"'.$c['nome'].'": informe um número.');
      return $x;
    case 'longo': return mb_substr($v, 0, 4000, 'UTF-8');
    default: return mb_substr($v, 0, 500, 'UTF-8');
  }
}
/* Junta aos valores atuais o que a tela mandou para os campos da fase.
   Devolve null quando a tela não mandou campos extras (não mexe em nada). */
function sgi_nc_extras_ler(SgiDb $db, $b, $fase, $atual){
  if(!isset($b['extras']) || !is_array($b['extras'])) return null;
  $out = is_array($atual) ? $atual : (json_decode((string)$atual, true) ?: array());
  foreach(sgi_nc_campos($db) as $c){
    if(($c['fase'] ?? '') !== $fase || empty($c['ativo']) || !array_key_exists($c['id'], $b['extras'])) continue;
    $v = sgi_nc_extra_valor($c, $b['extras'][$c['id']]);
    if($v === '') unset($out[$c['id']]); else $out[$c['id']] = $v;
  }
  return $out;
}
/* Nomes dos campos obrigatórios (ativos) da fase que estão vazios. */
function sgi_nc_extras_faltando(SgiDb $db, $vals, $fase){
  $vals = is_array($vals) ? $vals : (json_decode((string)$vals, true) ?: array());
  $f = array();
  foreach(sgi_nc_campos($db) as $c)
    if(($c['fase'] ?? '') === $fase && !empty($c['ativo']) && !empty($c['obrigatorio']) && trim((string)($vals[$c['id']] ?? '')) === '') $f[] = $c['nome'];
  return $f;
}
/* Importação: acha o campo pelo nome (sem acento/maiúscula) ou cria um,
   ativo, na fase de análise e não obrigatório (o gestor ajusta depois). */
function sgi_nc_campo_por_nome(SgiDb $db, $nome, $exemplo = '', $modelo = array()){
  $nome = trim(preg_replace('/\s+/u', ' ', (string)$nome));
  $def = sgi_nc_campos($db);
  foreach($def as $c) if(imp_sem_acento($c['nome']) === imp_sem_acento($nome)) return $c;
  $n = 0; foreach($def as $c) $n = max($n, (int)substr($c['id'], 1));
  /* $modelo (opcional, do pacote): tipo, fase e obrigatório do campo novo. */
  $tipo = isset(sgi_nc_tipos_campo()[$modelo['tipo'] ?? '']) && ($modelo['tipo'] ?? '') !== 'lista' ? $modelo['tipo']
    : (mb_strlen((string)$exemplo, 'UTF-8') > 120 ? 'longo' : 'texto');
  $c = array('id'=>'c'.($n + 1), 'nome'=>mb_substr($nome, 0, 120, 'UTF-8'), 'tipo'=>$tipo,
             'opcoes'=>array(), 'fase'=>($modelo['fase'] ?? '') === 'registro' ? 'registro' : 'analise',
             'obrigatorio'=>!empty($modelo['obrigatorio']) ? 1 : 0, 'ativo'=>1);
  $def[] = $c;
  sgi_cfg_gravar($db, 'nc_campos', json_encode($def, JSON_UNESCAPED_UNICODE));
  return $c;
}

function sgi_oc_campos(SgiDb $db, $b, $tipo){
  $L = sgi_listas();
  $c = array(
    'titulo'        => sgi_txt($b, 'titulo', 200, true, 'título'),
    'descricao'     => sgi_txt($b, 'descricao', 8000, true, 'descrição'),
    'origem'        => sgi_txt($b, 'origem', 60),
    'norma'         => sgi_escolha($b, 'norma', array_map('strval', array_keys($L['normas']))),
    'processo'      => sgi_txt($b, 'processo', 80),
    'local'         => sgi_txt($b, 'local', 120),
    'data_fato'     => sgi_data($b, 'data_fato', false, 'data do fato'),
    'gravidade'     => sgi_escolha($b, 'gravidade', array_keys($L['gravidades']), 'media'),
    'responsavel_id'=> sgi_usuario_valido($db, $b['responsavel_id'] ?? null),
    'prazo'         => sgi_data($b, 'prazo', false, 'prazo'),
    'acao_imediata' => sgi_txt($b, 'acao_imediata', 8000),
  );
  if($c['data_fato'] && $c['data_fato'] > sgi_hoje()) sgi_erro('A data do fato não pode ser no futuro.');
  if($tipo === 'nc'){
    /* Só grava o que a tela mandou: quem edita por outro caminho não apaga. */
    if(array_key_exists('classificacao', $b)) $c['classificacao'] = sgi_escolha($b, 'classificacao', array_keys($L['classificacoes_nc']));
    if(array_key_exists('requisito', $b)) $c['requisito'] = sgi_txt($b, 'requisito', 200);
    if(array_key_exists('indicador_ccq', $b)) $c['indicador_ccq'] = sgi_txt($b, 'indicador_ccq', 120);
  }
  if($tipo === 'reclamacao'){
    $c += array(
      'canal'             => sgi_txt($b, 'canal', 40),
      'linha'             => sgi_txt($b, 'linha', 40),
      'veiculo'           => sgi_txt($b, 'veiculo', 20),
      'reclamante'        => sgi_txt($b, 'reclamante', 120),
      'contato'           => sgi_txt($b, 'contato', 120),
      'protocolo_externo' => sgi_txt($b, 'protocolo_externo', 40),
    );
    if(!$c['origem']) $c['origem'] = 'Reclamação de cliente';
  }
  return $c;
}

function sgi_oc_criar(SgiDb $db, $me, $empresa_id, $tipo, $campos){
  $ano = (int)date('Y');
  for($tentativa = 0; $tentativa < 5; $tentativa++){
    $seq = 1 + (int)$db->valor("SELECT MAX(seq) FROM sgi_ocorrencias WHERE tipo=? AND ano=?", array($tipo, $ano));
    $numero = sgi_prefixo($tipo).'-'.$ano.'-'.str_pad($seq, 4, '0', STR_PAD_LEFT);
    try {
      $id = $db->inserir('sgi_ocorrencias', $campos + array(
        'empresa_id'=>(int)$empresa_id, 'tipo'=>$tipo, 'numero'=>$numero, 'ano'=>$ano, 'seq'=>$seq,
        'status'=>'aberta', 'aberta_por'=>$me['id'], 'criado_em'=>sgi_agora(), 'atualizado_em'=>sgi_agora()));
      return array($id, $numero);
    } catch(Exception $e){
      /* Dois registros ao mesmo tempo disputam o mesmo número: o índice
         único barra o segundo, que tenta o seguinte. */
      if(stripos($e->getMessage(), 'uniq') === false && stripos($e->getMessage(), 'Duplicate') === false) throw $e;
    }
  }
  sgi_erro('Não consegui numerar a ocorrência. Tente de novo.');
}

/* Membro edita o que é da empresa dele; leitor só o que ele mesmo abriu
   e ainda não andou. */
function sgi_nc_gestor($me){
  if(!empty($me['admin_hub']) || $me['papel'] === 'gestor') return true;
  return !empty($me['nivel_id']) && in_array('nc.total', $me['perms'] ?? array(), true);
}
/* Editar a ocorrência: com nível, só quem analisa NC (ter permissão de
   indicador ou de documento não dá mais acesso às NC). */
function sgi_nc_editor($me){
  if(!empty($me['nivel_id'])) return sgi_pode($me, 'nc._modulo') && sgi_pode($me, 'nc.analise');
  return sgi_nivel($me['papel']) >= 2;
}
function sgi_pode_editar_oc($me, $o){
  if(sgi_nc_editor($me)) return true;
  return (int)$o['aberta_por'] === $me['id'] && $o['status'] === 'aberta';
}

/* ══════════════ AÇÕES DA API ══════════════ */

/* ══════════════ IMPORTAÇÃO ══════════════
   Conversões tolerantes: a planilha vem do Excel, do CSV do Qualyteam
   ou digitada à mão, e cada uma escreve data e número de um jeito. */

function imp_txt($l, $k, $max){
  $v = isset($l[$k]) ? trim(preg_replace('/\s+/u', ' ', (string)$l[$k])) : '';
  return $v === '' ? null : mb_substr($v, 0, $max, 'UTF-8');
}
function imp_txt_longo($l, $k){
  $v = isset($l[$k]) ? trim((string)$l[$k]) : '';
  return $v === '' ? null : mb_substr($v, 0, 20000, 'UTF-8');
}
/* "1.234,56", "1234.56", "98,5%", 0.985 → número; vazio → null */
function imp_num($v){
  if($v === null) return null;
  if(is_int($v) || is_float($v)) return (float)$v;
  $s = trim(str_replace(array('%', ' ', "\xc2\xa0", 'R$'), '', (string)$v));
  if($s === '' || $s === '-' || $s === '—') return null;
  if(strpos($s, ',') !== false){ $s = str_replace('.', '', $s); $s = str_replace(',', '.', $s); }
  elseif(substr_count($s, '.') > 1){ $s = str_replace('.', '', $s); }
  return is_numeric($s) ? (float)$s : false;
}
/* 31/12/2026, 2026-12-31, 31-12-26, número de série do Excel → AAAA-MM-DD */
function imp_data($v){
  if($v === null || $v === '') return null;
  if(is_numeric($v) && (float)$v > 20000 && (float)$v < 80000){
    return gmdate('Y-m-d', (int)round(((float)$v - 25569) * 86400));
  }
  $s = trim((string)$v);
  if(preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)){ $a = (int)$m[1]; $mm = (int)$m[2]; $d = (int)$m[3]; }
  elseif(preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})#', $s, $m)){ $d = (int)$m[1]; $mm = (int)$m[2]; $a = (int)$m[3]; if($a < 100) $a += 2000; }
  else return false;
  if(!checkdate($mm, $d, $a)) return false;
  return sprintf('%04d-%02d-%02d', $a, $mm, $d);
}
/* "2026-03", "03/2026", "mar/2026", "março de 2026", "01/03/2026", série do Excel → AAAA-MM */
function imp_competencia($v){
  if($v === null || $v === '') return null;
  if(is_numeric($v) && (float)$v > 20000) return substr(imp_data($v), 0, 7);
  $s = mb_strtolower(trim((string)$v), 'UTF-8');
  if(preg_match('/^(\d{4})-(\d{1,2})(?:-\d{1,2})?/', $s, $m)) return sprintf('%04d-%02d', $m[1], $m[2]);
  if(preg_match('#^\d{1,2}[/.-](\d{1,2})[/.-](\d{4})#', $s, $m)) return sprintf('%04d-%02d', $m[2], $m[1]);
  if(preg_match('#^(\d{1,2})[/.-](\d{4})$#', $s, $m)) return sprintf('%04d-%02d', $m[2], $m[1]);
  $meses = array('jan'=>1,'fev'=>2,'mar'=>3,'abr'=>4,'mai'=>5,'jun'=>6,'jul'=>7,'ago'=>8,'set'=>9,'out'=>10,'nov'=>11,'dez'=>12);
  if(preg_match('/^([a-zç]{3})[a-zç]*\.?\s*(?:de\s*)?[\/ -]?\s*(\d{2,4})$/u', $s, $m) && isset($meses[$m[1]])){
    $a = (int)$m[2]; if($a < 100) $a += 2000;
    return sprintf('%04d-%02d', $a, $meses[$m[1]]);
  }
  return false;
}
function imp_sem_acento($s){
  $s = mb_strtolower(trim((string)$s), 'UTF-8');
  return strtr($s, array('á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c'));
}
/* Situação escrita de qualquer jeito → status do SGI */
function imp_status_oc($v){
  $s = imp_sem_acento($v);
  if($s === '') return 'aberta';
  foreach(array('cancel'=>'cancelada', 'encerr'=>'encerrada', 'conclu'=>'encerrada', 'fechad'=>'encerrada', 'finaliz'=>'encerrada',
                'eficac'=>'verificacao', 'verific'=>'verificacao', 'execu'=>'acao', 'implement'=>'acao', 'plano'=>'acao', 'acao'=>'acao', 'tratament'=>'acao',
                'analis'=>'analise', 'causa'=>'analise') as $chave => $st){
    if(strpos($s, $chave) !== false) return $st;
  }
  return 'aberta';
}
function imp_tipo_oc($v){
  $s = imp_sem_acento($v);
  if(strpos($s, 'reclama') !== false) return 'reclamacao';
  if(strpos($s, 'melhori') !== false || strpos($s, 'oportunidade') !== false || strpos($s, 'sugest') !== false) return 'melhoria';
  return 'nc';
}
function imp_gravidade($v){
  $s = imp_sem_acento($v);
  if($s === '') return 'media';
  if(strpos($s, 'crit') !== false || strpos($s, 'gravis') !== false) return 'critica';
  if(strpos($s, 'alt') !== false || strpos($s, 'grave') !== false || strpos($s, 'maior') !== false) return 'alta';
  if(strpos($s, 'baix') !== false || strpos($s, 'leve') !== false || strpos($s, 'menor') !== false) return 'baixa';
  return 'media';
}

/* Nome de pessoa vindo do Qualyteam → id do usuário do SGI com o mesmo
   nome (sem acento, maiúscula ou espaço extra). Sem par, fica sem id. */
function imp_usuario_id(SgiDb $db, $nome){
  static $mapa = null;
  $n = imp_sem_acento(preg_replace('/\s+/u', ' ', (string)$nome));
  if($n === '' || $n === '-') return null;
  if($mapa === null || defined('SGI_TESTE')){
    $mapa = array();
    foreach($db->q("SELECT id, name, username FROM sgi_usuarios") as $u){
      foreach(array($u['name'], $u['username']) as $k){
        $k = imp_sem_acento(preg_replace('/\s+/u', ' ', (string)$k));
        if($k !== '' && !isset($mapa[$k])) $mapa[$k] = (int)$u['id'];
      }
    }
  }
  return $mapa[$n] ?? null;
}
/* "Fulano,Beltrano" → ids conhecidos e nomes sem par no SGI */
function imp_usuarios_ids(SgiDb $db, $lista){
  $ids = array(); $sem = array();
  foreach(preg_split('/\s*[,;]\s*/u', (string)$lista) as $nm){
    $nm = trim($nm); if($nm === '' || $nm === '-') continue;
    $id = imp_usuario_id($db, $nm);
    if($id) $ids[] = $id; else $sem[] = $nm;
  }
  return array(array_values(array_unique($ids)), $sem);
}

/* Grava uma linha e diz o que aconteceu: criados, atualizados ou ignorados. */
function sgi_importar_linha(SgiDb $db, $me, $tipo, $emp, $l){
  $agora = sgi_agora();

  if($tipo === 'documentos'){
    $cod = imp_txt($l, 'codigo', 40); $tit = imp_txt($l, 'titulo', 200);
    if(!$cod && !$tit) return 'ignorados';
    if(!$cod) sgi_erro('Sem código.');
    if(!$tit) sgi_erro('Sem título ('.$cod.').');
    $val = imp_data($l['revisar_em'] ?? null);
    if($val === false) sgi_erro('Data de validade inválida em '.$cod.'.');
    $rev = imp_num($l['revisao'] ?? null);
    $sit = imp_sem_acento($l['status'] ?? '');
    $status = (strpos($sit, 'obsol') !== false || strpos($sit, 'inativ') !== false || strpos($sit, 'cancel') !== false) ? 'obsoleto' : 'vigente';
    $tipoDoc = imp_txt($l, 'tipo', 40) ?: (!empty($l['externo']) ? 'Documento externo' : 'Procedimento (POP)');
    $c = array('titulo'=>$tit, 'tipo'=>$tipoDoc, 'processo'=>imp_txt($l, 'processo', 80), 'status'=>$status,
               'versao_vigente'=>$rev !== null && $rev !== false ? (int)$rev : null, 'revisar_em'=>$val, 'atualizado_em'=>$agora);
    /* Externo: a data da planilha é a validade, e o órgão vem se houver coluna. */
    if($tipoDoc === 'Documento externo'){ $c['validade'] = $val; if(imp_txt($l, 'origem', 120)) $c['origem'] = imp_txt($l, 'origem', 120); }
    /* Pessoas do fluxo (pacote do Qualyteam): casam pelo nome com quem já
       tem acesso ao SGI. Quem não tem fica anotado no histórico. */
    $semPar = array();
    if(isset($l['elaborador'])){ list($i, $s) = imp_usuarios_ids($db, $l['elaborador']); $c['elaborador_id'] = $i ? $i[0] : null; $semPar = array_merge($semPar, $s); }
    if(isset($l['aprovador'])){ list($i, $s) = imp_usuarios_ids($db, $l['aprovador']); $c['aprovador_id'] = $i ? $i[0] : null; $semPar = array_merge($semPar, $s); }
    if(isset($l['consensadores'])){ list($i, $s) = imp_usuarios_ids($db, $l['consensadores']); $c['consensadores'] = $i ? json_encode($i) : null; $semPar = array_merge($semPar, $s); }
    $id = (int)$db->valor("SELECT id FROM sgi_documentos WHERE UPPER(codigo)=UPPER(?)", array($cod));
    if($id){ $db->atualizar('sgi_documentos', $c, $id); return 'atualizados'; }
    $novo = $db->inserir('sgi_documentos', $c + array('codigo'=>$cod, 'empresa_id'=>$emp ?: null,
      'revisao_meses'=>12, 'exige_ciencia'=>0, 'criado_por'=>$me['id'], 'criado_em'=>$agora));
    sgi_hist($db, 'documento', $novo, $me, 'Importado da planilha do Qualyteam.'
      .($semPar ? ' Pessoas do fluxo sem login no SGI: '.implode(', ', array_unique($semPar)).'.' : ''));
    return 'criados';
  }

  if($tipo === 'indicadores'){
    $nome = imp_txt($l, 'nome', 150);
    if(!$nome) return 'ignorados';
    $meta = imp_num($l['meta'] ?? null);
    if($meta === false) sgi_erro('Meta inválida em "'.$nome.'".');
    $casas = imp_num($l['casas'] ?? null);
    $sent = imp_sem_acento($l['sentido'] ?? '');
    $c = array('nome'=>$nome, 'descricao'=>imp_txt_longo($l, 'descricao'), 'unidade'=>imp_txt($l, 'unidade', 20),
               'sentido'=>(strpos($sent, 'menor') !== false || strpos($sent, 'diminu') !== false || strpos($sent, 'reduz') !== false || strpos($sent, 'baixo') !== false) ? 'menor' : 'maior',
               'meta'=>$meta, 'processo'=>imp_txt($l, 'processo', 80), 'ativo'=>1);
    if($casas !== null && $casas !== false) $c['casas'] = max(0, min(6, (int)$casas));
    $id = (int)$db->valor("SELECT id FROM sgi_indicadores WHERE LOWER(nome)=LOWER(?)", array($nome));
    if($id){ $db->atualizar('sgi_indicadores', $c, $id); return 'atualizados'; }
    $db->inserir('sgi_indicadores', $c + array('casas'=>1, 'ordem'=>0));
    return 'criados';
  }

  if($tipo === 'valores'){
    $nome = imp_txt($l, 'indicador', 150);
    $comp = imp_competencia($l['competencia'] ?? null);
    $val = imp_num($l['valor'] ?? null);
    if(!$nome && $comp === null && $val === null) return 'ignorados';
    if(!$nome) sgi_erro('Sem o nome do indicador.');
    if(!$comp) sgi_erro('Mês inválido em "'.$nome.'".');
    if($val === null) return 'ignorados';
    if($val === false) sgi_erro('Valor inválido em "'.$nome.'" ('.$comp.').');
    $iid = (int)$db->valor("SELECT id FROM sgi_indicadores WHERE LOWER(nome)=LOWER(?)", array($nome));
    if(!$iid) sgi_erro('Indicador "'.$nome.'" não está cadastrado. Importe os indicadores antes.');
    $atual = $db->linha("SELECT id FROM sgi_ind_valores WHERE indicador_id=? AND empresa_id=? AND competencia=?", array($iid, $emp, $comp));
    $c = array('valor'=>$val, 'obs'=>imp_txt($l, 'obs', 2000), 'lancado_por'=>$me['id'], 'lancado_em'=>$agora);
    if($atual){ $db->atualizar('sgi_ind_valores', $c, $atual['id']); return 'atualizados'; }
    $db->inserir('sgi_ind_valores', $c + array('indicador_id'=>$iid, 'empresa_id'=>$emp, 'competencia'=>$comp));
    return 'criados';
  }

  /* Ações do plano de ação (pacote do Qualyteam): ligam pela RNC já
     importada, pelo número original. A causa raiz da ação vai para a
     ocorrência quando ela ainda não tem. Repetir não duplica. */
  if($tipo === 'acoes'){
    $num = imp_txt($l, 'ocorrencia', 20);
    $desc = imp_txt_longo($l, 'descricao');
    if(!$num && !$desc) return 'ignorados';
    if(!$num) sgi_erro('Ação sem o número da ocorrência.');
    if(!$desc) sgi_erro('Ação sem descrição ('.$num.').');
    $o = $db->linha("SELECT id, causa_raiz FROM sgi_ocorrencias WHERE numero=?", array($num));
    if(!$o) sgi_erro('Ocorrência '.$num.' não está no SGI. Importe as não conformidades antes.');
    $prazo = imp_data($l['prazo'] ?? null); if($prazo === false) $prazo = null;
    $ts = imp_sem_acento($l['tipo'] ?? '');
    $tipoA = strpos($ts, 'inicial') !== false || strpos($ts, 'imediat') !== false || strpos($ts, 'conten') !== false ? 'contencao'
      : (strpos($ts, 'prevent') !== false ? 'preventiva' : (strpos($ts, 'melhori') !== false ? 'melhoria' : 'corretiva'));
    $ss = imp_sem_acento($l['status'] ?? '');
    $stA = strpos($ss, 'cancel') !== false ? 'cancelada' : (strpos($ss, 'finaliz') !== false || strpos($ss, 'conclu') !== false ? 'concluida' : 'pendente');
    $resp = imp_txt($l, 'responsavel', 120);
    $respId = $resp ? imp_usuario_id($db, $resp) : null;
    $descGuardada = $desc.($resp && !$respId ? "\n\nResponsável no Qualyteam: ".$resp : '');
    $ev = imp_txt_longo($l, 'evidencia');
    /* Repetida: mesma NC, texto (como foi guardado), prazo, responsável e evidência.
       No Qualyteam a mesma ação aparece uma vez por responsável, cada um com a sua evidência. */
    $sql = "SELECT id FROM sgi_acoes WHERE ocorrencia_id=? AND descricao IN (?, ?)"; $par = array((int)$o['id'], $desc, $descGuardada);
    if($respId){ $sql .= " AND responsavel_id=?"; $par[] = (int)$respId; } else $sql .= " AND responsavel_id IS NULL";
    if($ev){ $sql .= " AND evidencia=?"; $par[] = $ev; } else $sql .= " AND (evidencia IS NULL OR evidencia='')";
    if($prazo){ $sql .= " AND prazo=?"; $par[] = $prazo; } else $sql .= " AND prazo IS NULL";
    if($db->valor($sql, $par)) return 'ignorados';
    $fim = imp_data($l['concluida_em'] ?? null); if($fim === false) $fim = null;
    $cri = imp_data($l['criado_em'] ?? null); if($cri === false) $cri = null;
    $db->inserir('sgi_acoes', array('ocorrencia_id'=>(int)$o['id'], 'tipo'=>$tipoA,
      'descricao'=>$descGuardada,
      'responsavel_id'=>$respId, 'prazo'=>$prazo, 'status'=>$stA, 'evidencia'=>$ev,
      'concluida_em'=>$stA === 'pendente' ? null : (($fim ?: ($prazo ?: substr($agora, 0, 10))).' 00:00:00'),
      'criado_por'=>$me['id'], 'criado_em'=>$cri ? $cri.' 00:00:00' : $agora));
    $causa = imp_txt_longo($l, 'causa_raiz');
    if($causa && !trim((string)$o['causa_raiz'])) $db->atualizar('sgi_ocorrencias', array('causa_raiz'=>$causa), $o['id']);
    return 'criados';
  }

  /* ocorrências */
  $tit = imp_txt($l, 'titulo', 200);
  $desc = imp_txt_longo($l, 'descricao');
  if(!$tit && $desc) $tit = mb_substr($desc, 0, 120, 'UTF-8');
  if(!$tit) return 'ignorados';
  $orig = imp_txt($l, 'numero', 20);
  /* Campos extras ({nome: valor}): acha ou cria o campo pelo nome. */
  $extras = array();
  foreach((is_array($l['extras'] ?? null) ? $l['extras'] : array()) as $nomeCampo => $valor){
    $valor = trim((string)$valor);
    if($valor === '' || $valor === '-' || trim((string)$nomeCampo) === '') continue;
    $cp = sgi_nc_campo_por_nome($db, $nomeCampo, $valor, (array)($l['extras_def'][$nomeCampo] ?? array()));
    try { $v = sgi_nc_extra_valor($cp, $valor); } catch(SgiErro $e){ $v = mb_substr($valor, 0, 4000, 'UTF-8'); }
    if($v !== '') $extras[$cp['id']] = $v;
  }
  if($orig && ($ja = $db->linha("SELECT id, extras FROM sgi_ocorrencias WHERE numero=?", array($orig)))){
    /* Já importada: só completa os campos extras, se ainda não tinha. */
    if($extras && !trim((string)$ja['extras'])){
      $db->atualizar('sgi_ocorrencias', array('extras'=>json_encode($extras, JSON_UNESCAPED_UNICODE)), $ja['id']);
      return 'atualizados';
    }
    return 'ignorados';
  }
  $fato = imp_data($l['data_fato'] ?? null); if($fato === false) $fato = null;
  $prazo = imp_data($l['prazo'] ?? null); if($prazo === false) $prazo = null;
  $tipoOc = imp_tipo_oc($l['tipo'] ?? '');
  $status = imp_status_oc($l['status'] ?? '');
  $resp = imp_txt($l, 'responsavel', 120);
  $respId = $resp ? imp_usuario_id($db, $resp) : null;
  $c = array('titulo'=>$tit, 'descricao'=>trim(($desc ?: '').($resp && !$respId ? "\n\nResponsável no Qualyteam: ".$resp : '')) ?: null,
             'origem'=>imp_txt($l, 'origem', 60), 'processo'=>imp_txt($l, 'processo', 80), 'local'=>imp_txt($l, 'local', 120),
             'data_fato'=>$fato, 'prazo'=>$prazo, 'gravidade'=>imp_gravidade($l['gravidade'] ?? ''),
             'acao_imediata'=>imp_txt_longo($l, 'acao_imediata'), 'causa_raiz'=>imp_txt_longo($l, 'causa_raiz'));
  if($respId) $c['responsavel_id'] = $respId;
  if($extras) $c['extras'] = json_encode($extras, JSON_UNESCAPED_UNICODE);
  /* Campos que só o pacote do Qualyteam traz (cadastro da RNC no formato deles). */
  $cl = imp_sem_acento($l['classificacao'] ?? '');
  if($cl !== ''){
    $c['classificacao'] = strpos($cl, 'potenc') !== false ? 'potencial' : (strpos($cl, 'melhori') !== false ? 'melhoria'
      : (strpos($cl, 'planej') !== false ? 'planejamento' : 'real'));
  }
  $ef = imp_sem_acento($l['eficacia'] ?? '');
  if($ef !== '') $c['eficacia'] = strpos($ef, 'ineficaz') !== false ? 'ineficaz' : (strpos($ef, 'eficaz') !== false ? 'eficaz' : null);
  foreach(array('requisito'=>200, 'indicador_ccq'=>120) as $k => $max){ $v = imp_txt($l, $k, $max); if($v !== null && $v !== '-') $c[$k] = $v; }
  $nr = imp_sem_acento($l['norma'] ?? '');
  if(preg_match('/(9001|14001|45001|39001)/', $nr, $m)) $c['norma'] = $m[1];
  $fim = imp_data($l['encerrada_em'] ?? null); if($fim === false) $fim = null;
  if(!empty($l['tipo_sgi']) && in_array($l['tipo_sgi'], array('nc','reclamacao','melhoria'), true)) $tipoOc = $l['tipo_sgi'];
  if($orig){
    $ano = $fato ? (int)substr($fato, 0, 4) : (int)date('Y');
    /* Mantém o número que a equipe já conhece. seq=0 tira o registro da
       sequência automática, que continua de onde estava. */
    $id = $db->inserir('sgi_ocorrencias', $c + array('empresa_id'=>$emp, 'tipo'=>$tipoOc, 'numero'=>$orig, 'ano'=>$ano, 'seq'=>0,
      'status'=>$status, 'aberta_por'=>$me['id'], 'criado_em'=>($fato ? $fato.' 00:00:00' : $agora), 'atualizado_em'=>$agora));
  } else {
    list($id, ) = sgi_oc_criar($db, $me, $emp, $tipoOc, $c);
    if($status !== 'aberta') $db->atualizar('sgi_ocorrencias', array('status'=>$status), $id);
  }
  if($status === 'encerrada' || $status === 'cancelada')
    $db->atualizar('sgi_ocorrencias', array('encerrada_em'=>$fim ? $fim.' 00:00:00' : $agora), $id);
  sgi_hist($db, 'ocorrencia', $id, $me, 'Importada da planilha do Qualyteam'.($orig ? ' (número '.$orig.')' : '').'.');
  return 'criados';
}

function sgi_executar(SgiDb $db, $uid, $acao, $b, $arquivos = array()){
  $me = sgi_eu($db, $uid);
  $L = sgi_listas();
  $hoje = sgi_hoje();

  $L['tipos_documento'] = sgi_doc_tipos($db);
  if($acao === 'eu'){
    $L['categorias'] = sgi_doc_categorias($db);
    $emp = $db->q("SELECT id, nome, sigla, ativo, ordem FROM sgi_empresas ORDER BY ordem, nome");
    $usuarios = array();
    if($me['papel']){
      foreach($db->q("SELECT u.id, u.name, u.username, u.role, a.papel, a.empresas, a.nivel_id
                      FROM sgi_usuarios u LEFT JOIN sgi_acessos a ON a.usuario_id=u.id
                      WHERE u.ativo=1 ORDER BY u.name") as $u){
        $p = $u['role'] === 'admin' ? 'gestor' : $u['papel'];
        if(!$p) continue;
        $usuarios[] = array('id'=>(int)$u['id'], 'nome'=>$u['name'] ?: $u['username'], 'papel'=>$p, 'nivel_id'=>$u['nivel_id'] ? (int)$u['nivel_id'] : null,
          'empresas'=>$p === 'gestor' ? 'todas' : array_map('intval', (array)json_decode($u['empresas'] ?: '[]', true)));
      }
    }
    $proc = $db->q("SELECT id, nome, ativo, tipo FROM sgi_processos ORDER BY ordem, nome");
    $meuEmail = $db->linha("SELECT email, email_ok FROM sgi_usuarios WHERE id=?", array((int)$me['id']));
    $me['email'] = $meuEmail['email'] ?? null; $me['email_ok'] = !empty($meuEmail['email_ok']);
    return array('eu'=>$me, 'empresas'=>$emp, 'usuarios'=>$usuarios, 'listas'=>$L, 'hoje'=>$hoje, 'salas_agd'=>sgi_agd_salas($db, $me['id']),
                 'processos'=>$proc, 'cfg'=>sgi_cfg($db),
                 'niveis'=>$db->q("SELECT id, nome FROM sgi_niveis ORDER BY ordem, nome"),
                 'mods'=>sgi_mods_def(), 'modulos'=>sgi_modulos_lista());
  }

  /* Trocar a própria senha vale até para quem ainda não tem acesso liberado. */
  if($acao === 'minha_senha'){
    $u = $db->linha("SELECT senha_hash FROM sgi_usuarios WHERE id=?", array((int)$me['id']));
    if(!password_verify((string)($b['atual'] ?? ''), (string)$u['senha_hash'])) sgi_erro('A senha atual não confere.');
    $s = (string)($b['nova'] ?? '');
    sgi_senha_valida($s, (string)($b['nova2'] ?? ''));
    if($s === SGI_SENHA_INICIAL) sgi_erro('Escolha uma senha diferente da senha de primeiro acesso.');
    $db->q("UPDATE sgi_usuarios SET senha_hash=?, senha_em=? WHERE id=?", array(password_hash($s, PASSWORD_DEFAULT), sgi_agora(), (int)$me['id']));
    sgi_app_revogar($db, (int)$me['id']);
    return array();
  }

  if(!$me['papel']) sgi_erro('Você ainda não tem acesso ao SGI. Peça ao gestor do SGI para liberar.');

  switch($acao){

  /* ─────────────── PAINEL ─────────────── */
  case 'painel': {
    $ids = $me['empresas'];
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $ids = array((int)$b['empresa']); }
    list($in, $pin) = sgi_in($ids);
    $ativas = "status NOT IN ('encerrada','cancelada')";

    $porTipo = array('nc'=>0, 'reclamacao'=>0, 'melhoria'=>0);
    foreach($db->q("SELECT tipo, COUNT(*) n FROM sgi_ocorrencias WHERE empresa_id IN $in AND $ativas GROUP BY tipo", $pin) as $r)
      $porTipo[$r['tipo']] = (int)$r['n'];

    $porStatus = array();
    foreach($db->q("SELECT status, COUNT(*) n FROM sgi_ocorrencias WHERE empresa_id IN $in AND tipo='nc' AND $ativas GROUP BY status", $pin) as $r)
      $porStatus[$r['status']] = (int)$r['n'];
    /* Por fase: quantas passaram do prazo e desde quando está a mais antiga.
       Na verificação de eficácia o prazo que conta é o da verificação. */
    $ncFases = array();
    foreach($db->q("SELECT status, SUM(CASE WHEN (CASE WHEN status='verificacao' THEN eficacia_prazo ELSE prazo END) < ? THEN 1 ELSE 0 END) atrasadas,
        MIN(COALESCE(data_fato, criado_em)) desde FROM sgi_ocorrencias WHERE empresa_id IN $in AND tipo='nc' AND $ativas GROUP BY status", array_merge(array($hoje), $pin)) as $r)
      $ncFases[$r['status']] = array('atrasadas'=>(int)$r['atrasadas'], 'desde'=>$r['desde'] ? substr($r['desde'], 0, 10) : null);

    $acoesVencidas = (int)$db->valor("SELECT COUNT(*) FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
      WHERE o.empresa_id IN $in AND a.status='pendente' AND a.prazo < ?", array_merge($pin, array($hoje)));
    $acoesSemana = (int)$db->valor("SELECT COUNT(*) FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
      WHERE o.empresa_id IN $in AND a.status='pendente' AND a.prazo BETWEEN ? AND ?",
      array_merge($pin, array($hoje, date('Y-m-d', strtotime('+7 days')))));

    $mes = date('Y-m'); $mesAnt = date('Y-m', strtotime('first day of last month'));
    $rec = function($m) use ($db, $in, $pin){
      return (int)$db->valor("SELECT COUNT(*) FROM sgi_ocorrencias WHERE empresa_id IN $in AND tipo='reclamacao'
        AND criado_em >= ? AND criado_em < ?", array_merge($pin, array($m.'-01', date('Y-m-01', strtotime($m.'-01 +1 month')))));
    };

    $docsVis = "(empresa_id IS NULL OR empresa_id IN $in)";
    $docRevVencida = (int)$db->valor("SELECT COUNT(*) FROM sgi_documentos WHERE $docsVis AND status='vigente' AND revisar_em < ?", array_merge($pin, array($hoje)));
    $docRev30 = (int)$db->valor("SELECT COUNT(*) FROM sgi_documentos WHERE $docsVis AND status='vigente' AND revisar_em BETWEEN ? AND ?",
      array_merge($pin, array($hoje, date('Y-m-d', strtotime('+30 days')))));
    $docPend = (int)$db->valor("SELECT COUNT(DISTINCT d.id) FROM sgi_documentos d JOIN sgi_doc_versoes v ON v.documento_id=d.id
      WHERE (d.empresa_id IS NULL OR d.empresa_id IN $in) AND v.status='pendente'", $pin);

    /* Indicadores: o último mês fechado com algum lançamento. */
    $ultimo = $db->valor("SELECT MAX(competencia) FROM sgi_ind_valores WHERE empresa_id IN $in", $pin);
    $ind = array('competencia'=>$ultimo, 'dentro'=>0, 'fora'=>0, 'fora_lista'=>array());
    if($ultimo){
      foreach($db->q("SELECT i.nome, i.sentido, i.meta, i.unidade, i.casas, v.valor, v.empresa_id FROM sgi_ind_valores v
                      JOIN sgi_indicadores i ON i.id=v.indicador_id
                      WHERE v.competencia=? AND v.empresa_id IN $in AND i.ativo=1", array_merge(array($ultimo), $pin)) as $r){
        if($r['meta'] === null) continue;
        $ok = $r['sentido'] === 'menor' ? (float)$r['valor'] <= (float)$r['meta'] : (float)$r['valor'] >= (float)$r['meta'];
        if($ok) $ind['dentro']++; else { $ind['fora']++; $ind['fora_lista'][] = $r; }
      }
    }

    /* Tabela por empresa — só faz sentido para quem vê mais de uma. */
    $porEmpresa = array();
    if(count($ids) > 1){
      $vencPorEmp = array();
      foreach($db->q("SELECT o.empresa_id, COUNT(*) n FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
                      WHERE o.empresa_id IN $in AND a.status='pendente' AND a.prazo < ? GROUP BY o.empresa_id",
                      array_merge($pin, array($hoje))) as $r) $vencPorEmp[(int)$r['empresa_id']] = (int)$r['n'];
      foreach($db->q("SELECT e.id, e.nome, e.sigla,
          (SELECT COUNT(*) FROM sgi_ocorrencias o WHERE o.empresa_id=e.id AND o.tipo='nc' AND o.status NOT IN ('encerrada','cancelada')) nc,
          (SELECT COUNT(*) FROM sgi_ocorrencias o WHERE o.empresa_id=e.id AND o.tipo='reclamacao' AND o.criado_em >= ?) rec_mes
          FROM sgi_empresas e WHERE e.id IN $in ORDER BY e.ordem, e.nome", array_merge(array($mes.'-01'), $pin)) as $r){
        $r['acoes_vencidas'] = $vencPorEmp[(int)$r['id']] ?? 0;
        $porEmpresa[] = $r;
      }
    }

    /* O que é comigo, em qualquer empresa que eu veja. */
    list($minhasAcoes, $minhasOc, $verificar) = sgi_oc_pendencias_minhas($db, $me);
    list($aprovar, $ciencia) = sgi_doc_pendencias_minhas($db, $me);

    /* Números de NC e de documentos só para quem tem o módulo. */
    if(!sgi_pode_modulo($me, 'nc')){
      $porTipo = array('nc'=>0, 'reclamacao'=>0, 'melhoria'=>0); $porStatus = $ncFases = array(); $acoesVencidas = $acoesSemana = 0;
      $rec = function($m){ return 0; };
      foreach($porEmpresa as &$pe){ $pe['nc'] = 0; $pe['rec_mes'] = 0; $pe['acoes_vencidas'] = 0; } unset($pe);
    }
    if(!sgi_pode_modulo($me, 'doc')){ $docRevVencida = $docRev30 = $docPend = 0; }
    if(!sgi_pode_modulo($me, 'ind')) $ind = array('competencia'=>null, 'dentro'=>0, 'fora'=>0, 'fora_lista'=>array());
    return array(
      'abertas'=>$porTipo, 'nc_por_status'=>$porStatus, 'nc_fases'=>$ncFases,
      'acoes_vencidas'=>$acoesVencidas, 'acoes_semana'=>$acoesSemana,
      'reclamacoes_mes'=>$rec($mes), 'reclamacoes_mes_anterior'=>$rec($mesAnt),
      'docs'=>array('revisao_vencida'=>$docRevVencida, 'revisao_30'=>$docRev30, 'pendentes'=>$docPend),
      'indicadores'=>$ind, 'por_empresa'=>$porEmpresa,
      'minhas'=>array('acoes'=>$minhasAcoes, 'ocorrencias'=>$minhasOc, 'ciencia'=>$ciencia,
                      'aprovar'=>$aprovar, 'verificar'=>$verificar, 'registros'=>sgi_reg_pendencias($db, $me),
                      'lembretes'=>sgi_pode_modulo($me, 'agd') ? sgi_agd_lembretes($db, $me['id']) : array()));
  }

  /* Pendências de todos (só gestor): a mesma lista do Início, com quem
     está segurando cada uma. Calculada na hora, como as minhas. */
  case 'pendencias_todos': {
    $mod = sgi_escolha($b, 'modulo', array('nc','doc','aud','cal','risco','oport','forn','pasta','agd'));
    /* Gestor, ou quem tem "Ver pendências dos outros" no módulo. */
    if(!(!empty($me['nivel_id']) && sgi_pode($me, $mod.'.pendencia_outros'))) sgi_exige($me, 'gestor');
    sgi_exige_modulo($me, $mod);
    list($in, $pin) = sgi_in($me['empresas']);
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); list($in, $pin) = sgi_in(array((int)$b['empresa'])); }
    $nm = sgi_nomes($db); $nome = function($id) use ($nm){ return $id && isset($nm[(int)$id]) ? $nm[(int)$id] : 'Sem responsável'; };
    $out = array();
    if($mod === 'nc'){
      $verQuem = sgi_cfg_ids($db, 'nc_verificadores') ? 'Verificadores da eficácia' : 'Gestor do SGI';
      foreach($db->q("SELECT id, numero, titulo, eficacia_prazo, eficacia_resp_id FROM sgi_ocorrencias WHERE status='verificacao' AND empresa_id IN $in ORDER BY (eficacia_prazo IS NULL), eficacia_prazo, atualizado_em", $pin) as $o)
        $out[] = array('tipo'=>'verificar', 'id'=>(int)$o['id'], 'numero'=>$o['numero'], 'titulo'=>$o['titulo'], 'prazo'=>$o['eficacia_prazo'],
          'quem'=>$o['eficacia_resp_id'] ? $nome($o['eficacia_resp_id']) : $verQuem);
      foreach($db->q("SELECT id, numero, titulo, status, prazo, tipo, responsavel_id FROM sgi_ocorrencias
          WHERE status NOT IN ('encerrada','cancelada','verificacao') AND empresa_id IN $in ORDER BY (prazo IS NULL), prazo LIMIT 300", $pin) as $o)
        $out[] = array('tipo'=>'ocorrencia', 'id'=>(int)$o['id'], 'numero'=>$o['numero'], 'titulo'=>$o['titulo'], 'status'=>$o['status'],
          'oc_tipo'=>$o['tipo'], 'prazo'=>$o['prazo'], 'quem'=>$nome($o['responsavel_id']));
      foreach($db->q("SELECT a.id, a.descricao, a.prazo, a.responsavel_id, o.id ocorrencia_id, o.numero, o.titulo
          FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
          WHERE a.status='pendente' AND o.empresa_id IN $in ORDER BY (a.prazo IS NULL), a.prazo LIMIT 300", $pin) as $a)
        $out[] = array('tipo'=>'acao', 'id'=>(int)$a['ocorrencia_id'], 'numero'=>$a['numero'], 'titulo'=>$a['titulo'], 'descricao'=>$a['descricao'],
          'prazo'=>$a['prazo'], 'quem'=>$nome($a['responsavel_id']));
    } elseif($mod === 'doc'){
      foreach($db->q("SELECT d.*, v.id vid, v.versao vnum FROM sgi_documentos d
          LEFT JOIN sgi_doc_versoes v ON v.documento_id=d.id AND v.status='pendente'
          WHERE (d.empresa_id IS NULL OR d.empresa_id IN $in) AND d.status<>'obsoleto' AND (d.etapa IS NOT NULL OR v.id IS NOT NULL)
          ORDER BY (d.etapa_prazo IS NULL), d.etapa_prazo, d.codigo", $pin) as $d){
        $vid = $d['vid'] ? (int)$d['vid'] : 0;
        $et = $d['etapa'] ?: ($vid ? 'aprovacao' : null);
        $base = array('id'=>(int)$d['id'], 'codigo'=>$d['codigo'], 'titulo'=>$d['titulo'], 'versao'=>$d['vnum'], 'prazo'=>$d['etapa_prazo']);
        if($et === 'elaboracao' && !$vid) $out[] = $base + array('acao'=>'Elaborar', 'quem'=>$nome($d['elaborador_id']), 'quem_id'=>(int)$d['elaborador_id']);
        elseif($et === 'consenso' && $vid){
          $ja = array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_doc_pareceres WHERE versao_id=? AND etapa='consenso'", array($vid)), 'usuario_id'));
          foreach(sgi_doc_ids($d['consensadores']) as $c) if(!in_array($c, $ja, true)) $out[] = $base + array('acao'=>'Dar consenso', 'quem'=>$nome($c));
        } elseif($et === 'aprovacao' && $vid)
          $out[] = $base + array('acao'=>'Aprovar', 'quem'=>$d['aprovador_id'] ? $nome($d['aprovador_id'])
            : (sgi_cfg_ids($db, 'doc_aprovadores') ? 'Aprovadores de documentos' : 'Gestor do SGI'));
      }
      foreach(sgi_doc_revisar_lista($db, $in, $pin) as $d)
        $out[] = array('id'=>(int)$d['id'], 'codigo'=>$d['codigo'], 'titulo'=>$d['titulo'], 'versao'=>$d['versao_vigente'], 'prazo'=>$d['revisar_em'],
          'acao'=>'Revisar ou revalidar', 'quem'=>sgi_doc_resp_revisao($d) ? $nome(sgi_doc_resp_revisao($d)) : 'Gestor do SGI');
      foreach(sgi_doc_copias_velhas($db, $in, $pin) as $x)
        $out[] = array('id'=>(int)$x['documento_id'], 'codigo'=>$x['codigo'], 'titulo'=>$x['titulo'], 'versao'=>$x['versao_vigente'], 'prazo'=>null,
          'acao'=>'Trocar cópia: '.$x['setor'], 'quem'=>$x['resp'] ? $nome($x['resp']) : 'Gestor do SGI');
    } elseif($mod === 'agd'){
      /* Agenda: não é pendência diária. A reunião só aparece enquanto
         alguém convidado ainda não deu "Ciente"; repetições viram uma linha. */
      $grupos = array();
      foreach($db->q("SELECT id, numero, titulo, data_ref, responsavel_id, criado_por, criado_em FROM sgi_reg
          WHERE modulo='agd' AND status='agendada' AND data_ref >= ? AND empresa_id IN $in ORDER BY data_ref, id",
          array_merge(array(sgi_hoje()), $pin)) as $r){
        $pessoas = array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_agd_pessoas WHERE reg_id=?", array((int)$r['id'])), 'usuario_id'));
        if($r['responsavel_id']) $pessoas[] = (int)$r['responsavel_id'];
        $cientes = array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_agd_ciente WHERE reg_id=?", array((int)$r['id'])), 'usuario_id'));
        $faltam = array_values(array_diff(array_unique($pessoas), $cientes));
        if(!$faltam) continue;
        $k = $r['titulo'].'|'.$r['criado_por'].'|'.$r['criado_em'];
        if(isset($grupos[$k])){ $grupos[$k]['mais']++; continue; }
        $grupos[$k] = array('id'=>(int)$r['id'], 'numero'=>$r['numero'], 'titulo'=>$r['titulo'], 'acao'=>'Aguardando ciente',
          'prazo'=>$r['data_ref'], 'quem'=>implode(', ', array_map($nome, $faltam)), 'mais'=>0);
      }
      foreach($grupos as $g){
        if($g['mais']) $g['titulo'] .= ' (+'.$g['mais'].' data'.($g['mais'] > 1 ? 's' : '').')';
        unset($g['mais']); $out[] = $g;
      }
    } else {
      $def = sgi_mods_def(); $lim = date('Y-m-d', strtotime('+365 days'));
      $acao = array('aud'=>'Realizar auditoria', 'cal'=>'Calibrar', 'risco'=>'Reavaliar risco', 'oport'=>'Revisar oportunidade', 'forn'=>'Avaliar fornecedor', 'pasta'=>'Conferir a pasta', 'agd'=>'Reunião')[$mod];
      foreach($db->q("SELECT id, modulo, numero, titulo, status, data_ref, responsavel_id, dados FROM sgi_reg WHERE modulo=? AND empresa_id IN $in
          AND data_ref IS NOT NULL AND data_ref <= ? ORDER BY data_ref", array_merge(array($mod), $pin, array($lim))) as $r){
        $sit = sgi_reg_situacao($r, $def[$mod]);
        if(!$sit || $sit === 'em_dia') continue;
        $out[] = array('id'=>(int)$r['id'], 'numero'=>$r['numero'], 'titulo'=>$r['titulo'], 'acao'=>$acao, 'prazo'=>$r['data_ref'], 'quem'=>$nome($r['responsavel_id']));
      }
    }
    return array('itens'=>$out);
  }

  /* Espaço no servidor: o disco inteiro, quanto o SGI ocupa em arquivos
     (originais e cópias em PDF) e o tamanho das tabelas do SGI. */
  case 'armazenamento': {
    sgi_exige($me, 'gestor');
    $pasta = sgi_pasta();
    $total = @disk_total_space($pasta); $livre = @disk_free_space($pasta);
    $arq = 0; $n = 0; $pdf = 0;
    if(is_dir($pasta)){
      $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pasta, FilesystemIterator::SKIP_DOTS));
      foreach($it as $f){
        if(!$f->isFile() || $f->getFilename()[0] === '.') continue;
        if(basename($f->getPath()) === 'pdf') $pdf += $f->getSize(); else { $arq += $f->getSize(); $n++; }
      }
    }
    $banco = null;
    if($db->drv === 'mysql'){
      $banco = (int)$db->valor("SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name LIKE 'sgi\\_%'");
    } elseif(defined('SGI_DB_ARQUIVO') && is_file(SGI_DB_ARQUIVO)) $banco = filesize(SGI_DB_ARQUIVO);
    return array('total'=>$total === false ? null : (float)$total, 'livre'=>$livre === false ? null : (float)$livre,
      'arquivos'=>$arq, 'n_arquivos'=>$n, 'pdf'=>$pdf, 'banco'=>$banco);
  }

  /* ─────────────── OCORRÊNCIAS ─────────────── */
  case 'oc_lista': {
    sgi_exige_modulo($me, 'nc');
    $ids = $me['empresas'];
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $ids = array((int)$b['empresa']); }
    list($in, $p) = sgi_in($ids);
    $w = array("o.empresa_id IN $in");
    if(!empty($b['tipo'])){ $w[] = 'o.tipo=?'; $p[] = sgi_escolha($b, 'tipo', array_keys($L['tipos_ocorrencia'])); }
    $st = $b['status'] ?? 'ativas';
    if($st === 'ativas') $w[] = "o.status NOT IN ('encerrada','cancelada')";
    elseif($st !== 'todas'){ $w[] = 'o.status=?'; $p[] = sgi_escolha($b, 'status', array_keys($L['status'])); }
    if(!empty($b['meu'])){ $w[] = '(o.responsavel_id=? OR o.aberta_por=?)'; $p[] = $me['id']; $p[] = $me['id']; }
    if(!empty($b['texto'])){
      $w[] = '(o.numero LIKE ? OR o.titulo LIKE ? OR o.descricao LIKE ? OR o.linha LIKE ? OR o.veiculo LIKE ?)';
      $t = '%'.mb_substr((string)$b['texto'], 0, 80, 'UTF-8').'%';
      array_push($p, $t, $t, $t, $t, $t);
    }
    $linhas = $db->q("SELECT o.id, o.numero, o.tipo, o.titulo, o.status, o.gravidade, o.empresa_id, o.norma, o.origem,
        o.responsavel_id, o.prazo, o.eficacia_prazo, o.criado_em, o.linha, o.veiculo, o.canal,
        (SELECT COUNT(*) FROM sgi_acoes a WHERE a.ocorrencia_id=o.id AND a.status='pendente') acoes_pendentes,
        (SELECT COUNT(*) FROM sgi_acoes a WHERE a.ocorrencia_id=o.id AND a.status='pendente' AND a.prazo < ?) acoes_vencidas
      FROM sgi_ocorrencias o WHERE ".implode(' AND ', $w)." ORDER BY o.criado_em DESC, o.id DESC LIMIT 500",
      array_merge(array($hoje), $p));
    $n = sgi_nomes($db);
    foreach($linhas as &$l) $l['responsavel'] = $n[(int)$l['responsavel_id']] ?? null;
    return array('itens'=>$linhas);
  }

  /* Painel de indicadores das ocorrências (padrão: não conformidades). */
  case 'oc_indicadores': {
    sgi_exige_modulo($me, 'nc');
    $ids = $me['empresas'];
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $ids = array((int)$b['empresa']); }
    if(!$ids) sgi_erro('Sem empresa liberada.');
    list($in, $p) = sgi_in($ids);
    $tipo = sgi_escolha($b, 'tipo', array_keys($L['tipos_ocorrencia']), 'nc');
    $meses = (int)($b['meses'] ?? 12); if(!in_array($meses, array(3, 6, 12, 24), true)) $meses = 12;
    $mes0 = date('Y-m-01', strtotime(date('Y-m-01').' -'.($meses - 1).' months'));
    $todas = $db->q("SELECT id, numero, titulo, status, gravidade, processo, origem, prazo, criado_em, encerrada_em, eficacia, verificado_em,
        causa_dados, ciclos_ant, empresa_id FROM sgi_ocorrencias WHERE tipo=? AND status<>'cancelada' AND empresa_id IN $in ORDER BY criado_em, id",
      array_merge(array($tipo), $p));
    $porMes = array();
    for($i = 0; $i < $meses; $i++) $porMes[date('Y-m', strtotime($mes0.' +'.$i.' months'))] = array('novas'=>0, 'encerradas'=>0);
    $fase = array('aberta'=>0, 'analise'=>0, 'acao'=>0, 'verificacao'=>0);
    $proc = array(); $orig = array(); $grav = array('alta'=>0, 'media'=>0, 'baixa'=>0); $cat = array();
    $abertas = 0; $vencidas = 0; $novas = 0; $enc = 0; $dias = array(); $efOk = 0; $efNao = 0; $reinc = array();
    $conta = function(&$l, $k){ $l[$k] = ($l[$k] ?? 0) + 1; };
    $peso = sgi_peso_palavras(array_column($todas, 'titulo'));
    foreach($todas as $i => $o){
      $ab = $o['status'] !== 'encerrada';
      if($ab){ $abertas++; if(isset($fase[$o['status']])) $fase[$o['status']]++;
        if($o['prazo'] && $o['prazo'] < $hoje && in_array($o['status'], array('aberta','analise','acao'), true)) $vencidas++; }
      $mc = substr((string)$o['criado_em'], 0, 7);
      if(isset($porMes[$mc])){
        $novas++; $porMes[$mc]['novas']++;
        $conta($proc, trim((string)$o['processo']) ?: 'Sem processo'); $conta($orig, trim((string)$o['origem']) ?: 'Sem origem');
        if(isset($grav[$o['gravidade']])) $grav[$o['gravidade']]++;
        $cd = $o['causa_dados'] ? json_decode($o['causa_dados'], true) : null;
        if(is_array($cd) && !empty($cd['cat']) && is_string($cd['cat'])) $conta($cat, $cd['cat']);
        /* Reincidência: houve outra parecida até 12 meses antes. */
        $lim = date('Y-m-d', strtotime(substr($o['criado_em'], 0, 10).' -365 days'));
        for($j = $i - 1; $j >= 0; $j--){
          $x = $todas[$j];
          if($x['criado_em'] < $lim) break;
          if((int)$x['empresa_id'] === (int)$o['empresa_id'] && sgi_reincidente($x['titulo'], $o['titulo'], $peso)){
            $reinc[] = array('id'=>(int)$o['id'], 'numero'=>$o['numero'], 'titulo'=>$o['titulo'], 'status'=>$o['status'],
              'antes_id'=>(int)$x['id'], 'antes'=>$x['numero']);
            break;
          }
        }
      }
      $me2 = substr((string)$o['encerrada_em'], 0, 7);
      if($o['status'] === 'encerrada' && isset($porMes[$me2])){
        $enc++; $porMes[$me2]['encerradas']++;
        $dias[] = max(0, (int)round((strtotime(substr($o['encerrada_em'], 0, 10)) - strtotime(substr($o['criado_em'], 0, 10))) / 86400));
      }
      if($o['eficacia'] && $o['verificado_em'] && substr($o['verificado_em'], 0, 10) >= $mes0){ if($o['eficacia'] === 'eficaz') $efOk++; else $efNao++; }
      foreach((array)(json_decode((string)$o['ciclos_ant'], true) ?: array()) as $c)
        if(!empty($c['verificado_em']) && substr($c['verificado_em'], 0, 10) >= $mes0) $efNao++;
    }
    arsort($proc); arsort($orig); arsort($cat);
    $top = function($l){ $r = array(); foreach(array_slice($l, 0, 8, true) as $k => $v) $r[] = array('nome'=>(string)$k, 'n'=>$v); return $r; };
    $nomes6 = explode('|', sgi_cfg($db)['ishikawa']);
    $chaves6 = array('metodo','maquina','mao','material','meio','medicao');
    $cats = array(); foreach($chaves6 as $k => $c) $cats[] = array('k'=>$c, 'nome'=>$nomes6[$k] ?? $c, 'n'=>$cat[$c] ?? 0);
    /* Ações vencidas por pessoa (responsável), das ocorrências deste tipo. */
    $n = sgi_nomes($db);
    $porPessoa = array();
    foreach($db->q("SELECT a.responsavel_id, COUNT(*) q FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
        WHERE o.tipo=? AND o.empresa_id IN $in AND a.status='pendente' AND a.prazo < ? GROUP BY a.responsavel_id ORDER BY q DESC",
        array_merge(array($tipo), $p, array($hoje))) as $x)
      $porPessoa[] = array('id'=>(int)$x['responsavel_id'], 'nome'=>$n[(int)$x['responsavel_id']] ?? 'Sem responsável', 'n'=>(int)$x['q']);
    $meses_l = array(); foreach($porMes as $k => $v) $meses_l[] = array('mes'=>$k) + $v;
    return array('tipo'=>$tipo, 'meses'=>$meses, 'desde'=>$mes0,
      'abertas'=>$abertas, 'vencidas'=>$vencidas, 'novas'=>$novas, 'encerradas'=>$enc,
      'tempo_medio'=>$dias ? (int)round(array_sum($dias) / count($dias)) : null,
      'eficacia'=>array('eficaz'=>$efOk, 'ineficaz'=>$efNao),
      'por_fase'=>$fase, 'por_mes'=>$meses_l, 'por_processo'=>$top($proc), 'por_origem'=>$top($orig), 'por_gravidade'=>$grav,
      'por_6m'=>$cats, 'reincidencias'=>array_slice(array_reverse($reinc), 0, 20), 'n_reincidencias'=>count($reinc),
      'acoes_vencidas_pessoa'=>array_slice($porPessoa, 0, 10));
  }

  case 'oc_detalhe': {
    sgi_exige_modulo($me, 'nc');
    $o = sgi_oc_carregar($db, $me, $b['id'] ?? 0);
    $n = sgi_nomes($db);
    $o['responsavel'] = $n[(int)$o['responsavel_id']] ?? null;
    $o['aberta_por_nome'] = $n[(int)$o['aberta_por']] ?? null;
    $o['verificado_por_nome'] = $n[(int)$o['verificado_por']] ?? null;
    $o['eficacia_resp'] = !empty($o['eficacia_resp_id']) ? ($n[(int)$o['eficacia_resp_id']] ?? null) : null;
    $o['posso_verificar'] = sgi_oc_verificador_ok($db, $me, $o);
    $o['causa_dados'] = $o['causa_dados'] ? json_decode($o['causa_dados'], true) : null;
    $o['extras'] = json_decode((string)($o['extras'] ?? ''), true) ?: new stdClass();
    $o['ciclo'] = (int)$o['ciclo'] ?: 1;
    $o['ciclos_ant'] = array_map(function($c) use ($n){ $c['verificado_por_nome'] = $n[(int)($c['verificado_por'] ?? 0)] ?? null; return $c; },
      (array)(json_decode((string)$o['ciclos_ant'], true) ?: array()));
    $acoes = $db->q("SELECT * FROM sgi_acoes WHERE ocorrencia_id=? ORDER BY id", array((int)$o['id']));
    $idsAcao = array_map('intval', array_column($acoes, 'id'));
    foreach($acoes as &$a){
      $a['responsavel'] = $n[(int)$a['responsavel_id']] ?? null; $a['anexos'] = array();
      $a['corresponsaveis'] = array_map(function($i) use ($n){ return array('id'=>$i, 'nome'=>$n[$i] ?? '?'); }, sgi_acao_pessoas($db, $a['id']));
    }
    unset($a);
    $anexos = $db->q("SELECT id, ref_tipo, ref_id, nome_original, bytes, enviado_por, enviado_em FROM sgi_anexos
      WHERE ref_tipo='ocorrencia' AND ref_id=? ORDER BY id", array((int)$o['id']));
    if($idsAcao){
      list($inA, $pa) = sgi_in($idsAcao);
      foreach($db->q("SELECT id, ref_id, nome_original, bytes, enviado_em FROM sgi_anexos WHERE ref_tipo='acao' AND ref_id IN $inA", $pa) as $x)
        foreach($acoes as &$a) if((int)$a['id'] === (int)$x['ref_id']) $a['anexos'][] = $x;
      unset($a);
    }
    $hist = $db->q("SELECT usuario_id, tipo, texto, em FROM sgi_historico WHERE ref_tipo='ocorrencia' AND ref_id=? ORDER BY id DESC",
      array((int)$o['id']));
    foreach($hist as &$h) $h['usuario'] = $n[(int)$h['usuario_id']] ?? 'Sistema';
    unset($h);
    $ligadas = $db->q("SELECT id, numero, titulo, status FROM sgi_ocorrencias WHERE origem_id=? OR id=?",
      array((int)$o['id'], (int)$o['origem_id']));
    $ligadas = array_values(array_filter($ligadas, function($x) use ($o){ return (int)$x['id'] !== (int)$o['id']; }));
    $idsLig = array_map('intval', array_column($ligadas, 'id'));
    $reinc = $o['tipo'] === 'nc' ? array_values(array_filter(sgi_oc_reincidencias($db, $o), function($x) use ($idsLig){ return !in_array((int)$x['id'], $idsLig, true); })) : array();
    return array('ocorrencia'=>$o, 'acoes'=>$acoes, 'anexos'=>$anexos, 'historico'=>$hist,
      'ligadas'=>$ligadas, 'reincidencias'=>$reinc, 'pode_editar'=>sgi_pode_editar_oc($me, $o),
      'transicoes'=>sgi_transicoes($o['tipo'])[$o['status']] ?? array());
  }

  case 'oc_salvar': {
    $id = (int)($b['id'] ?? 0);
    if($id){
      $o = sgi_oc_carregar($db, $me, $id);
      if(!sgi_pode_editar_oc($me, $o)) sgi_erro('Você não pode editar esta ocorrência.');
      if(in_array($o['status'], array('encerrada','cancelada'), true)) sgi_erro('Ocorrência encerrada. Reabra antes de editar.');
      $c = sgi_oc_campos($db, $b, $o['tipo']);
      if(!empty($b['empresa_id']) && (int)$b['empresa_id'] !== (int)$o['empresa_id']){
        if(!sgi_nc_gestor($me)) sgi_erro('Só o gestor do SGI pode fazer isso.');
        sgi_empresa_ok($me, $b['empresa_id']);
        $c['empresa_id'] = (int)$b['empresa_id'];
      }
      if($o['tipo'] === 'nc'){
        $ex = sgi_nc_extras_ler($db, $b, 'registro', $o['extras'] ?? null);
        if($ex !== null){
          if($f = sgi_nc_extras_faltando($db, $ex, 'registro')) sgi_erro(sgi_frase('Preencha: '.implode(', ', $f)));
          $c['extras'] = $ex ? json_encode($ex, JSON_UNESCAPED_UNICODE) : null;
        }
      }
      $c['atualizado_em'] = sgi_agora();
      $db->atualizar('sgi_ocorrencias', $c, $id);
      sgi_hist($db, 'ocorrencia', $id, $me, 'Dados da ocorrência atualizados.');
      return array('id'=>$id);
    }
    sgi_exige_perm($me, 'nc.nova', 'leitor');
    $tipo = sgi_escolha($b, 'tipo', array_keys($L['tipos_ocorrencia']));
    if(!$tipo) sgi_erro('Escolha o tipo da ocorrência.');
    if(empty($b['empresa_id'])) sgi_erro('Escolha a empresa.');
    sgi_empresa_ok($me, $b['empresa_id']);
    $c = sgi_oc_campos($db, $b, $tipo);
    if($tipo === 'nc'){
      $ex = sgi_nc_extras_ler($db, $b, 'registro', array()) ?: array();
      if($f = sgi_nc_extras_faltando($db, $ex, 'registro')) sgi_erro(sgi_frase('Preencha: '.implode(', ', $f)));
      if($ex) $c['extras'] = json_encode($ex, JSON_UNESCAPED_UNICODE);
    }
    if(!sgi_nc_editor($me)){ $c['responsavel_id'] = null; $c['prazo'] = null; }
    /* Mesma ocorrência registrada de novo nos últimos 30 dias: avisa antes. */
    if(empty($b['ignorar_parecido'])){
      $par = array();
      foreach($db->q("SELECT id, numero, titulo, status FROM sgi_ocorrencias WHERE empresa_id=? AND tipo=? AND criado_em >= ? ORDER BY id DESC LIMIT 300",
                     array((int)$b['empresa_id'], $tipo, date('Y-m-d', strtotime('-30 days')))) as $x)
        if(sgi_parecido($x['titulo'], $c['titulo'])) $par[] = $x;
      if($par) return array('parecidos'=>array_slice($par, 0, 5));
    }
    list($novo, $numero) = sgi_oc_criar($db, $me, $b['empresa_id'], $tipo, $c);
    sgi_hist($db, 'ocorrencia', $novo, $me, 'Registrada como '.$numero.'.');
    return array('id'=>$novo, 'numero'=>$numero);
  }

  case 'oc_analise': {
    sgi_exige_perm($me, 'nc.analise', 'membro');
    $o = sgi_oc_carregar($db, $me, $b['id'] ?? 0);
    if(in_array($o['status'], array('encerrada','cancelada'), true)) sgi_erro('Ocorrência encerrada.');
    $metodo = sgi_escolha($b, 'causa_metodo', array_keys($L['metodos_causa']), 'livre');
    $dados = isset($b['causa_dados']) && is_array($b['causa_dados']) ? $b['causa_dados'] : null;
    $limpo = array();
    if($dados !== null){
      /* Guarda só texto curto, com as chaves conhecidas: isto volta para a tela. */
      $limpo = array();
      foreach($dados as $k => $v){
        if(!preg_match('/^[a-z0-9_]{1,20}$/', (string)$k)) continue;
        $limpo[$k] = is_array($v) ? array_slice(array_map(function($x){ return mb_substr((string)$x, 0, 500, 'UTF-8'); }, $v), 0, 10)
                                  : mb_substr((string)$v, 0, 500, 'UTF-8');
      }
      $dados = json_encode($limpo, JSON_UNESCAPED_UNICODE);
    }
    /* Só grava o que veio: a tela da reclamação não manda causa, e a da
       RNC não manda resposta — e nenhuma das duas pode apagar a outra. */
    $mud = array('atualizado_em'=>sgi_agora());
    if(array_key_exists('causa_metodo', $b)){ $mud['causa_metodo'] = $metodo; $mud['causa_dados'] = $dados; }
    foreach(array('causa_raiz', 'acao_imediata', 'resposta') as $k)
      if(array_key_exists($k, $b)) $mud[$k] = sgi_txt($b, $k, 8000);
    if($o['tipo'] === 'nc'){
      $ex = sgi_nc_extras_ler($db, $b, 'analise', $o['extras'] ?? null);
      if($ex !== null) $mud['extras'] = $ex ? json_encode($ex, JSON_UNESCAPED_UNICODE) : null;
    }
    /* Quem preenche a análise numa RNC ainda "Aberta" já começou a
       análise: a fase anda sozinha, para a tela mostrar o passo certo. */
    $andou = $o['tipo'] === 'nc' && $o['status'] === 'aberta'
      && (trim((string)($mud['causa_raiz'] ?? '')) !== '' || !empty($limpo) && array_filter($limpo, function($v){ return is_array($v) ? array_filter($v, 'strlen') : (string)$v !== ''; }));
    if($andou) $mud['status'] = 'analise';
    $db->atualizar('sgi_ocorrencias', $mud, $o['id']);
    if($andou) sgi_hist($db, 'ocorrencia', $o['id'], $me, 'Fase: '.$L['status']['aberta'].' → '.$L['status']['analise'].' (análise de causa iniciada).');
    sgi_hist($db, 'ocorrencia', $o['id'], $me, $o['tipo'] === 'reclamacao' ? 'Tratamento/resposta atualizado.' : 'Análise de causa atualizada.');
    return array('id'=>(int)$o['id'], 'status'=>$mud['status'] ?? $o['status']);
  }

  case 'oc_status': {
    $o = sgi_oc_carregar($db, $me, $b['id'] ?? 0);
    $para = (string)($b['para'] ?? '');
    $de = $o['status'];
    $pode = sgi_transicoes($o['tipo'])[$de] ?? array();
    if(!in_array($para, $pode, true)) sgi_erro('Não é possível passar de "'.$L['status'][$de].'" para essa fase.');
    /* Quem foi escolhido para verificar a eficácia (por padrão quem abriu a
       RNC, que pode ter acesso só de leitura) conclui a verificação. */
    if(!($de === 'verificacao' && $para === 'encerrada' && sgi_oc_verificador_ok($db, $me, $o)))
      sgi_exige_perm($me, 'nc.analise', 'membro');

    $obs = sgi_txt($b, 'obs', 4000);
    /* Só conta o plano da tentativa atual: o das anteriores já foi verificado. */
    $ciclo = (int)$o['ciclo'] ?: 1;
    $pend = (int)$db->valor("SELECT COUNT(*) FROM sgi_acoes WHERE ocorrencia_id=? AND status='pendente'", array((int)$o['id']));
    $total = (int)$db->valor("SELECT COUNT(*) FROM sgi_acoes WHERE ocorrencia_id=? AND ciclo=? AND status<>'cancelada'", array((int)$o['id'], $ciclo));
    $mud = array('status'=>$para, 'atualizado_em'=>sgi_agora());
    $texto = 'Fase: '.$L['status'][$de].' → '.$L['status'][$para].'.';

    if($para === 'cancelada'){
      sgi_exige_perm($me, 'nc.cancelar', 'gestor');
      if(!$obs) sgi_erro('Informe o motivo do cancelamento.');
      /* As ações em aberto da ocorrência cancelada não ficam mais como pendência de ninguém. */
      $db->q("UPDATE sgi_acoes SET status='cancelada' WHERE ocorrencia_id=? AND status='pendente'", array((int)$o['id']));
    }
    if(in_array($de, array('encerrada','cancelada'), true)){
      sgi_exige_perm($me, 'nc.reabrir', 'gestor');
      if(!$obs) sgi_erro('Informe o motivo da reabertura.');
      $mud['encerrada_em'] = null; $mud['eficacia'] = null; $mud['eficacia_obs'] = null;
      $mud['verificado_por'] = null; $mud['verificado_em'] = null; $mud['eficacia_prazo'] = null; $mud['eficacia_resp_id'] = null;
    }
    if($o['tipo'] === 'nc'){
      if($para === 'acao' && $de === 'analise' && !trim((string)$o['causa_raiz']))
        sgi_erro('Registre a causa raiz antes de montar o plano de ação.');
      if($para === 'acao' && $de === 'analise' && ($f = sgi_nc_extras_faltando($db, $o['extras'] ?? null, 'analise')))
        sgi_erro(sgi_frase('Preencha na análise de causa: '.implode(', ', $f)));
      if($para === 'verificacao'){
        if(!$total) sgi_erro($ciclo > 1 ? 'Cadastre pelo menos uma ação no novo plano (o anterior não foi eficaz).' : 'Cadastre pelo menos uma ação no plano.');
        if($pend) sgi_erro('Ainda há '.$pend.' ação(ões) pendente(s), sem evidência, no plano. Cada responsável registra a evidência ao concluir a sua.');
        $semEv = (int)$db->valor("SELECT COUNT(*) FROM sgi_acoes WHERE ocorrencia_id=? AND ciclo=? AND status='concluida' AND (evidencia IS NULL OR TRIM(evidencia)='')", array((int)$o['id'], $ciclo));
        if($semEv) sgi_erro($semEv.' ação(ões) concluída(s) sem evidência. Registre a evidência antes de enviar para a verificação.');
        $dv = sgi_oc_data_eficacia($b);
        $mud['eficacia_prazo'] = $dv;
        $mud['eficacia_resp_id'] = sgi_oc_resp_eficacia($db, $b, $o);
        $texto .= ' Verificação de eficácia prevista para '.date('d/m/Y', strtotime($dv))
          .($mud['eficacia_resp_id'] ? ', com '.(sgi_nomes($db)[$mud['eficacia_resp_id']] ?? '?') : '').'.';
      }
      if($de === 'verificacao' && $para !== 'encerrada'){ $mud['eficacia_prazo'] = null; $mud['eficacia_resp_id'] = null; }
      if($para === 'encerrada'){
        sgi_oc_exige_verificador($db, $me, $o);
        $ef = sgi_escolha($b, 'eficacia', array('eficaz','ineficaz'));
        if(!$ef) sgi_erro('Diga se as ações foram eficazes.');
        if(!$obs) sgi_erro('Descreva a evidência de eficácia (o que foi verificado).');
        if($ef === 'ineficaz'){
          /* Ação ineficaz não encerra: abre uma nova tentativa. A análise e o
             plano desta ficam guardados para consulta; a causa raiz precisa
             ser revista e o plano novo começa vazio. */
          $ant = (array)(json_decode((string)$o['ciclos_ant'], true) ?: array());
          $ant[] = array('ciclo'=>$ciclo, 'causa_metodo'=>$o['causa_metodo'], 'causa_dados'=>$o['causa_dados'] ? json_decode($o['causa_dados'], true) : null,
            'causa_raiz'=>$o['causa_raiz'], 'eficacia_obs'=>$obs, 'verificado_por'=>(int)$me['id'], 'verificado_em'=>sgi_agora());
          $mud['status'] = 'analise'; $mud['eficacia_prazo'] = null; $mud['eficacia_resp_id'] = null; $mud['causa_raiz'] = null;
          $mud['ciclo'] = $ciclo + 1; $mud['ciclos_ant'] = json_encode($ant, JSON_UNESCAPED_UNICODE);
          $mud['eficacia'] = null; $mud['eficacia_obs'] = null; $mud['verificado_por'] = null; $mud['verificado_em'] = null;
          $texto = 'Verificação: ações INEFICAZES ('.$ciclo.'ª tentativa). Volta para a análise de causa, com um novo plano de ação; a análise e o plano anteriores ficam guardados.';
        } else {
          $mud['encerrada_em'] = sgi_agora();
          $texto = 'Verificação: ações eficazes. Ocorrência encerrada.';
          $mud['eficacia'] = $ef; $mud['eficacia_obs'] = $obs;
          $mud['verificado_por'] = $me['id']; $mud['verificado_em'] = sgi_agora();
        }
      }
    } else if($para === 'encerrada'){
      if($pend) sgi_erro('Ainda há '.$pend.' ação(ões) pendente(s).');
      if($o['tipo'] === 'reclamacao'){
        if(!trim((string)$o['resposta'])) sgi_erro('Registre a resposta dada ao '.(sgi_cliente() ? 'cliente' : 'passageiro').' antes de encerrar.');
        $mud['respondida_em'] = $o['respondida_em'] ?: sgi_agora();
      }
      $mud['encerrada_em'] = sgi_agora();
    }
    $db->atualizar('sgi_ocorrencias', $mud, $o['id']);
    sgi_hist($db, 'ocorrencia', $o['id'], $me, $texto.($obs ? ' '.$obs : ''));
    return array('status'=>$mud['status']);
  }

  case 'oc_eficacia_data': {
    sgi_exige_perm($me, 'nc.analise', 'membro');
    $o = sgi_oc_carregar($db, $me, $b['id'] ?? 0);
    if($o['status'] !== 'verificacao') sgi_erro('A data só pode ser mudada na fase de verificação de eficácia.');
    /* Adiar: quem verifica (ou o gestor) remarca, com motivo, e pode passar
       a verificação para outra pessoa da lista. */
    if(!sgi_oc_verificador_ok($db, $me, $o) && !sgi_nc_gestor($me))
      sgi_erro('Só quem verifica a eficácia desta ocorrência, ou o gestor do SGI, remarca a verificação.');
    $dv = sgi_oc_data_eficacia($b);
    $mud = array('eficacia_prazo'=>$dv, 'atualizado_em'=>sgi_agora());
    if(array_key_exists('eficacia_resp_id', $b)) $mud['eficacia_resp_id'] = sgi_oc_resp_eficacia($db, $b, $o);
    $motivo = sgi_txt($b, 'motivo', 1000, (bool)$o['eficacia_prazo'], 'motivo do adiamento');
    $db->atualizar('sgi_ocorrencias', $mud, $o['id']);
    $nm = sgi_nomes($db);
    $troca = array_key_exists('eficacia_resp_id', $mud) && (int)$mud['eficacia_resp_id'] !== (int)$o['eficacia_resp_id'];
    sgi_hist($db, 'ocorrencia', $o['id'], $me, 'Verificação de eficácia '.($o['eficacia_prazo']
        ? 'adiada de '.date('d/m/Y', strtotime($o['eficacia_prazo'])).' para '.date('d/m/Y', strtotime($dv))
        : 'marcada para '.date('d/m/Y', strtotime($dv)))
      .($troca ? '; agora com '.($mud['eficacia_resp_id'] ? ($nm[$mud['eficacia_resp_id']] ?? '?') : 'os verificadores da lista') : '').'.'
      .($motivo ? ' Motivo: '.$motivo : ''));
    return array('eficacia_prazo'=>$dv);
  }

  case 'oc_gerar_nc': {
    sgi_exige_perm($me, 'nc.nova', 'membro');
    $o = sgi_oc_carregar($db, $me, $b['id'] ?? 0);
    if($o['tipo'] === 'nc') sgi_erro('Esta ocorrência já é uma não conformidade.');
    $ja = $db->linha("SELECT numero FROM sgi_ocorrencias WHERE origem_id=? AND tipo='nc'", array((int)$o['id']));
    if($ja) sgi_erro('Esta ocorrência já gerou a '.$ja['numero'].'.');
    list($id, $numero) = sgi_oc_criar($db, $me, $o['empresa_id'], 'nc', array(
      'titulo'=>$o['titulo'], 'descricao'=>$o['descricao'],
      'origem'=>$o['tipo'] === 'reclamacao' ? 'Reclamação de cliente' : 'Processo interno',
      'origem_id'=>(int)$o['id'], 'norma'=>$o['norma'] ?: '9001', 'processo'=>$o['processo'],
      'local'=>$o['local'], 'data_fato'=>$o['data_fato'], 'gravidade'=>$o['gravidade']));
    sgi_hist($db, 'ocorrencia', $id, $me, 'Gerada a partir de '.$o['numero'].'.');
    sgi_hist($db, 'ocorrencia', $o['id'], $me, 'Gerou a não conformidade '.$numero.'.');
    return array('id'=>$id, 'numero'=>$numero);
  }

  case 'oc_comentar': {
    sgi_exige_modulo($me, 'nc');
    if(!empty($me['nivel_id']) && !sgi_pode($me, 'nc.acompanhar') && !sgi_pode($me, 'nc.analise') && !sgi_pode($me, 'nc.nova'))
      sgi_erro('Seu nível de acesso não permite comentar em não conformidades.');
    if(empty($me['nivel_id']) && $me['papel'] === 'leitor') sgi_erro('Seu acesso é só de consulta.');
    $o = sgi_oc_carregar($db, $me, $b['id'] ?? 0);
    $t = sgi_txt($b, 'texto', 4000, true, 'comentário');
    sgi_hist($db, 'ocorrencia', $o['id'], $me, $t, 'comentario');
    return array();
  }

  /* ─────────────── AÇÕES DO PLANO ─────────────── */
  case 'acao_salvar': {
    sgi_exige_perm($me, 'nc.analise', 'membro');
    $id = (int)($b['id'] ?? 0);
    if($id){
      $a = $db->linha("SELECT * FROM sgi_acoes WHERE id=?", array($id));
      if(!$a) sgi_erro('Ação não encontrada.');
      $o = sgi_oc_carregar($db, $me, $a['ocorrencia_id']);
    } else {
      $o = sgi_oc_carregar($db, $me, $b['ocorrencia_id'] ?? 0);
    }
    if(in_array($o['status'], array('encerrada','cancelada','verificacao'), true))
      sgi_erro('O plano desta ocorrência está fechado nesta fase.');
    $c = array(
      'tipo'=>sgi_escolha($b, 'tipo', array_keys($L['tipos_acao']), 'corretiva'),
      'descricao'=>sgi_txt($b, 'descricao', 4000, true, 'o que será feito'),
      'responsavel_id'=>sgi_usuario_valido($db, $b['responsavel_id'] ?? null),
      'prazo'=>sgi_data($b, 'prazo', true, 'prazo'),
      /* 5W2H: o quê, quem e quando já estão acima; aqui onde, por quê,
         como e quanto custa (todos opcionais). */
      'onde'=>sgi_txt($b, 'onde', 200), 'porque'=>sgi_txt($b, 'porque', 2000), 'como'=>sgi_txt($b, 'como', 2000),
      'custo'=>sgi_valor_reais($b['custo'] ?? ''),
    );
    if(!$c['responsavel_id']) sgi_erro('Escolha o responsável pela ação.');
    $cor = array();
    foreach((array)($b['corresponsaveis'] ?? array()) as $x){
      $x = sgi_usuario_valido($db, $x);
      if($x && $x !== (int)$c['responsavel_id'] && !in_array($x, $cor, true)) $cor[] = $x;
    }
    if(count($cor) > 10) sgi_erro('No máximo 10 corresponsáveis por ação.');
    if($id){
      if($a['status'] !== 'pendente') sgi_erro('Só dá para editar ação pendente.');
      /* Editar ação já lançada: só o gestor ou quem a cadastrou (assim
         ninguém troca o responsável para responder no lugar do colega). */
      if(!sgi_nc_gestor($me) && (int)$a['criado_por'] !== (int)$me['id'])
        sgi_erro('Só o gestor do SGI ou quem cadastrou a ação pode editá-la.');
      $db->atualizar('sgi_acoes', $c, $id);
      sgi_hist($db, 'ocorrencia', $o['id'], $me, 'Ação editada: '.$c['descricao']);
    } else {
      if($c['prazo'] < $hoje) sgi_erro('O prazo não pode ser no passado.');
      $id = $db->inserir('sgi_acoes', $c + array('ocorrencia_id'=>(int)$o['id'], 'status'=>'pendente', 'ciclo'=>(int)$o['ciclo'] ?: 1,
        'criado_por'=>$me['id'], 'criado_em'=>sgi_agora()));
      sgi_hist($db, 'ocorrencia', $o['id'], $me, 'Nova ação ('.$L['tipos_acao'][$c['tipo']].'): '.$c['descricao']);
    }
    $db->q("DELETE FROM sgi_acao_pessoas WHERE acao_id=?", array((int)$id));
    foreach($cor as $x) $db->inserir('sgi_acao_pessoas', array('acao_id'=>(int)$id, 'usuario_id'=>$x));
    return array('id'=>$id);
  }

  case 'acao_concluir': {
    $a = $db->linha("SELECT * FROM sgi_acoes WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$a) sgi_erro('Ação não encontrada.');
    $o = sgi_oc_carregar($db, $me, $a['ocorrencia_id']);
    if(in_array($o['status'], array('encerrada', 'cancelada'), true)) sgi_erro('Esta ocorrência já está '.($o['status'] === 'cancelada' ? 'cancelada' : 'encerrada').': a ação não é mais concluída por aqui.');
    if($a['status'] === 'cancelada') sgi_erro('Esta ação foi cancelada.');
    /* Regra rígida: só quem está na ação (responsável ou corresponsável)
       registra a evidência e conclui; ninguém responde pelo colega, nem o
       gestor. Cancelar é só do gestor, com motivo. */
    $souDono = sgi_acao_envolvido($db, $a, $me['id']);
    if($a['status'] !== 'pendente') sgi_erro('A ação não está pendente.');
    $cancelar = !empty($b['cancelar']);
    if($cancelar){
      if(!sgi_nc_gestor($me)) sgi_erro('Só o gestor do SGI pode cancelar uma ação.');
    } else if(!$souDono){
      sgi_erro('Só o responsável ou um corresponsável desta ação pode registrar a evidência e concluir.');
    }
    $ev = sgi_txt($b, 'evidencia', 4000, true, $cancelar ? 'motivo' : 'evidência do que foi feito');
    $db->atualizar('sgi_acoes', array('status'=>$cancelar ? 'cancelada' : 'concluida', 'evidencia'=>$ev,
      'concluida_em'=>sgi_agora()), $a['id']);
    sgi_hist($db, 'ocorrencia', $o['id'], $me, ($cancelar ? 'Ação cancelada: ' : 'Ação concluída: ').$a['descricao'].' — '.$ev);
    return array();
  }

  case 'acao_lista': {
    sgi_exige_modulo($me, 'nc');
    list($in, $p) = sgi_in($me['empresas']);
    $w = array("o.empresa_id IN $in");
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $w[] = 'o.empresa_id=?'; $p[] = (int)$b['empresa']; }
    $st = $b['status'] ?? 'pendente';
    if($st === 'vencidas'){ $w[] = "a.status='pendente' AND a.prazo < ?"; $p[] = $hoje; }
    elseif($st !== 'todas'){ $w[] = 'a.status=?'; $p[] = sgi_escolha(array('status'=>$st), 'status', array('pendente','concluida','cancelada')); }
    if(!empty($b['meu'])){ $w[] = sgi_sql_acao_minha(); $p[] = $me['id']; $p[] = $me['id']; }
    $linhas = $db->q("SELECT a.*, o.numero, o.titulo, o.empresa_id, o.tipo tipo_ocorrencia
      FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
      WHERE ".implode(' AND ', $w)." ORDER BY (a.prazo IS NULL), a.prazo LIMIT 500", $p);
    $n = sgi_nomes($db);
    $cor = array();
    if($linhas){
      list($inA, $pa) = sgi_in(array_map('intval', array_column($linhas, 'id')));
      foreach($db->q("SELECT acao_id, usuario_id FROM sgi_acao_pessoas WHERE acao_id IN $inA", $pa) as $x)
        $cor[(int)$x['acao_id']][] = $n[(int)$x['usuario_id']] ?? '?';
    }
    foreach($linhas as &$l){ $l['responsavel'] = $n[(int)$l['responsavel_id']] ?? null; $l['corresponsaveis'] = $cor[(int)$l['id']] ?? array(); }
    return array('itens'=>$linhas);
  }

  /* ─────────────── ANEXOS ─────────────── */
  case 'anexo_enviar': {
    $ref = sgi_escolha($b, 'ref_tipo', array('ocorrencia','acao'));
    $refId = (int)($b['ref_id'] ?? 0);
    if($ref === 'acao'){
      $a = $db->linha("SELECT * FROM sgi_acoes WHERE id=?", array($refId));
      if(!$a) sgi_erro('Ação não encontrada.');
      $o = sgi_oc_carregar($db, $me, $a['ocorrencia_id']);
      /* A evidência anexada é da própria ação: só quem está nela anexa. */
      if(!sgi_acao_envolvido($db, $a, $me['id'])) sgi_erro('Só o responsável ou um corresponsável desta ação pode anexar a evidência.');
      if($a['status'] === 'cancelada' || in_array($o['status'], array('verificacao','encerrada','cancelada'), true))
        sgi_erro('O plano desta ocorrência já está fechado para anexos.');
    } else {
      $o = sgi_oc_carregar($db, $me, $refId);
      if(!sgi_pode_editar_oc($me, $o) && (int)$o['responsavel_id'] !== $me['id']) sgi_erro('Sem permissão para anexar aqui.');
    }
    $f = sgi_guardar_arquivo($arquivos['arquivo'] ?? null);
    $id = $db->inserir('sgi_anexos', $f + array('ref_tipo'=>$ref, 'ref_id'=>$refId,
      'enviado_por'=>$me['id'], 'enviado_em'=>sgi_agora()));
    sgi_hist($db, 'ocorrencia', $o['id'], $me, 'Anexo enviado: '.$f['nome_original']);
    return array('id'=>$id);
  }

  /* ─────────────── DOCUMENTOS ─────────────── */
  case 'doc_lista': {
    sgi_exige_modulo($me, 'doc');
    list($in, $p) = sgi_in($me['empresas']);
    $w = array("(d.empresa_id IS NULL OR d.empresa_id IN $in)");
    if(!empty($b['empresa'])){ $w[] = '(d.empresa_id IS NULL OR d.empresa_id=?)'; $p[] = (int)$b['empresa']; }
    $st = $b['status'] ?? 'ativos';
    if($st === 'ativos') $w[] = "d.status<>'obsoleto'";
    elseif($st !== 'todos'){ $w[] = 'd.status=?'; $p[] = sgi_escolha($b, 'status', array('rascunho','vigente','obsoleto')); }
    if(!empty($b['texto'])){
      $t = '%'.mb_substr((string)$b['texto'], 0, 80, 'UTF-8').'%';
      $w[] = '(d.codigo LIKE ? OR d.titulo LIKE ? OR d.processo LIKE ? OR d.origem LIKE ?)'; array_push($p, $t, $t, $t, $t);
    }
    /* Documentos externos: filtro por tipo, órgão emissor e validade. */
    if(!empty($b['tipo'])){ $w[] = 'd.tipo=?'; $p[] = sgi_escolha($b, 'tipo', $L['tipos_documento']); }
    if(!empty($b['origem'])){ $w[] = 'd.origem=?'; $p[] = mb_substr((string)$b['origem'], 0, 120, 'UTF-8'); }
    $vd = $b['validade'] ?? '';
    if($vd === 'vencida'){ $w[] = 'd.validade < ?'; $p[] = $hoje; }
    elseif($vd === 'vencendo'){ $w[] = 'd.validade >= ? AND d.validade <= ?'; array_push($p, $hoje, date('Y-m-d', strtotime('+30 days'))); }
    elseif($vd === 'em_dia'){ $w[] = '(d.validade IS NULL OR d.validade > ?)'; $p[] = date('Y-m-d', strtotime('+30 days')); }
    $linhas = $db->q("SELECT d.*,
        (SELECT COUNT(*) FROM sgi_doc_versoes v WHERE v.documento_id=d.id AND v.status='pendente') pendente,
        (SELECT COUNT(*) FROM sgi_doc_ciencias c WHERE c.documento_id=d.id AND c.versao=d.versao_vigente AND c.usuario_id=?) li
      FROM sgi_documentos d WHERE ".implode(' AND ', $w)." ORDER BY d.codigo LIMIT 5000",
      array_merge(array($me['id']), $p));
    /* Leitor vê o vigente e o que está no fluxo com ele; documento restrito
       só aparece para quem pode consultar. */
    $itens = array();
    foreach($linhas as $d){
      if(!sgi_pode_perm_doc($me) && $d['status'] !== 'vigente' && !sgi_doc_envolvido($me, $d)) continue;
      if(!sgi_doc_pode($me, $d, 'ver')) continue;
      unset($d['acesso']);
      $itens[] = $d;
    }
    $origens = array_values(array_filter(array_column($db->q("SELECT DISTINCT origem FROM sgi_documentos WHERE origem IS NOT NULL ORDER BY origem"), 'origem')));
    return array('itens'=>$itens, 'origens'=>$origens);
  }

  case 'doc_proximo_codigo': {
    sgi_exige_modulo($me, 'doc');
    return array('codigo'=>sgi_doc_proximo_codigo($db, (string)($b['tipo'] ?? '')));
  }

  /* "+ Novo" na lista de categorias: sigla + nome. A sigla vira o
     começo do código automático (DI-0001). */
  case 'doc_categoria_salvar': {
    sgi_exige_modulo($me, 'doc'); sgi_exige_perm($me, 'doc.substituir_arquivo', 'membro');
    $nome = sgi_txt($b, 'nome', 40, true, 'nome da categoria');
    $sig = strtoupper(trim((string)($b['sigla'] ?? '')));
    if(!preg_match('/^[A-Z0-9][A-Z0-9._\-]{0,11}$/', $sig)) sgi_erro('Sigla: até 12 letras ou números, sem espaço (ex.: DI, FORALM).');
    $pre = sgi_doc_prefixos($db);
    foreach($pre as $n => $s){
      if(sgi_titulo_chave($n) === sgi_titulo_chave($nome) && (string)$s === $sig) return array('nome'=>(string)$n, 'categorias'=>sgi_doc_categorias($db));
      if((string)$s === $sig) sgi_erro('A sigla '.$sig.' já é da categoria '.$n.'.');
    }
    if(isset($pre[$nome])) sgi_erro('Já existe a categoria '.$nome.' (sigla '.($pre[$nome] ?: 'sem sigla').').');
    $pre[$nome] = $sig;
    sgi_cfg_gravar($db, 'doc_prefixos', json_encode($pre, JSON_UNESCAPED_UNICODE));
    return array('nome'=>$nome, 'categorias'=>sgi_doc_categorias($db));
  }

  /* Rascunho que nunca foi vigente sai de vez; o que já valeu vai para
     obsoleto, para não perder o rastro que a ISO pede. */
  case 'doc_excluir': {
    sgi_exige_modulo($me, 'doc'); sgi_exige_perm($me, 'doc.excluir', 'gestor');
    $d = sgi_doc_carregar($db, $me, $b['id'] ?? 0);
    if($d['empresa_id'] === null) sgi_exige($me, 'gestor');
    if($d['status'] !== 'rascunho' || $d['versao_vigente'] || $db->valor("SELECT 1 FROM sgi_doc_versoes WHERE documento_id=? AND status IN ('aprovada','substituida')", array((int)$d['id'])))
      sgi_erro('Só rascunho que nunca foi vigente é excluído. Este vai para obsoleto.');
    if(strtoupper(trim((string)($b['confirmar'] ?? ''))) !== $d['codigo']) sgi_erro('Digite o código '.$d['codigo'].' para confirmar.');
    $arqs = array_column($db->q("SELECT arquivo FROM sgi_doc_versoes WHERE documento_id=?", array((int)$d['id'])), 'arquivo');
    $db->inicio();
    try {
      foreach(array('sgi_doc_versoes', 'sgi_doc_pareceres', 'sgi_doc_ciencias') as $tb)
        $db->q("DELETE FROM $tb WHERE documento_id=?", array((int)$d['id']));
      $db->q("DELETE FROM sgi_historico WHERE ref_tipo='documento' AND ref_id=?", array((int)$d['id']));
      $db->q("DELETE FROM sgi_documentos WHERE id=?", array((int)$d['id']));
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    foreach($arqs as $a) if($a && preg_match('/^[a-f0-9]{32}\.[a-z0-9]+$/', $a)) @unlink(sgi_pasta().'/'.$a);
    return array();
  }

  case 'doc_detalhe': {
    sgi_exige_modulo($me, 'doc');
    $d = sgi_doc_carregar($db, $me, $b['id'] ?? 0);
    $n = sgi_nomes($db);
    $vers = $db->q("SELECT id, versao, nome_original, bytes, alteracao, status, enviado_por, enviado_em,
      decidido_por, decidido_em, parecer, origem FROM sgi_doc_versoes WHERE documento_id=? ORDER BY versao DESC", array((int)$d['id']));
    $envolvido = sgi_doc_envolvido($me, $d);
    if(!sgi_doc_ve_revisoes($me, $d))
      $vers = array_values(array_filter($vers, function($v) use ($d){ return (int)$v['versao'] === (int)$d['versao_vigente']; }));
    foreach($vers as &$v){
      $v['enviado_por_nome'] = $n[(int)$v['enviado_por']] ?? null; $v['decidido_por_nome'] = $n[(int)$v['decidido_por']] ?? null;
      $v['previa'] = sgi_previa_ok($v['nome_original']);
      $v['pdf'] = sgi_pdf_ok($v['nome_original']);
      $v['qr'] = sgi_doc_qr_link($db, $v['id']);
    }
    unset($v);
    $ciencias = array();
    if(sgi_nivel($me['papel']) >= 2 && $d['versao_vigente'] !== null){
      foreach($db->q("SELECT usuario_id, em FROM sgi_doc_ciencias WHERE documento_id=? AND versao=? ORDER BY em",
                     array((int)$d['id'], (int)$d['versao_vigente'])) as $c)
        $ciencias[] = array('nome'=>$n[(int)$c['usuario_id']] ?? '?', 'em'=>$c['em']);
    }
    $li = (bool)$db->valor("SELECT 1 FROM sgi_doc_ciencias WHERE documento_id=? AND versao=? AND usuario_id=?",
      array((int)$d['id'], (int)$d['versao_vigente'], $me['id']));
    $hist = $db->q("SELECT usuario_id, texto, em FROM sgi_historico WHERE ref_tipo='documento' AND ref_id=? ORDER BY id DESC", array((int)$d['id']));
    foreach($hist as &$h) $h['usuario'] = $n[(int)$h['usuario_id']] ?? 'Sistema';
    unset($h);
    $par = array();
    foreach($db->q("SELECT versao_id, etapa, usuario_id, decisao, texto, em FROM sgi_doc_pareceres WHERE documento_id=? ORDER BY id",
                   array((int)$d['id'])) as $x){ $x['nome'] = $n[(int)$x['usuario_id']] ?? '?'; $par[] = $x; }
    $vp = 0; foreach($vers as $v) if($v['status'] === 'pendente') $vp = (int)$v['id'];
    $cons = sgi_doc_ids($d['consensadores']);
    $fluxo = array('elaborador'=>$d['elaborador_id'] ? ($n[(int)$d['elaborador_id']] ?? '?') : null,
      'consensadores'=>array_map(function($i) use ($n){ return array('id'=>$i, 'nome'=>$n[$i] ?? '?'); }, $cons),
      'aprovador'=>$d['aprovador_id'] ? ($n[(int)$d['aprovador_id']] ?? '?') : null,
      'minha_vez'=>sgi_doc_minha_vez($db, $me, $d, $vp), 'versao_pendente'=>$vp);
    $d['consensadores'] = $cons;
    $d['acesso'] = sgi_doc_acesso_ler($d);
    $pode = array('ver'=>true, 'imprimir'=>sgi_doc_pode($me, $d, 'imprimir'), 'baixar'=>sgi_doc_pode($me, $d, 'baixar'),
      'enviar'=>$d['status'] !== 'obsoleto' && !$vp && ((int)$d['elaborador_id'] === $me['id'] || sgi_pode_perm_doc($me)),
      'recolher'=>$vp && !array_filter($par, function($x) use ($vp){ return (int)$x['versao_id'] === $vp; })
        && ((int)$db->valor("SELECT enviado_por FROM sgi_doc_versoes WHERE id=?", array($vp)) === $me['id'] || $me['papel'] === 'gestor'));
    $copias = $db->q("SELECT * FROM sgi_doc_copias WHERE documento_id=? ORDER BY setor", array((int)$d['id']));
    foreach($copias as &$cp){
      $cp['responsavel'] = $cp['responsavel_id'] ? ($n[(int)$cp['responsavel_id']] ?? '?') : null;
      $cp['desatualizada'] = $d['versao_vigente'] !== null && ($cp['versao'] === null || (int)$cp['versao'] < (int)$d['versao_vigente']);
      $cp['posso_trocar'] = $cp['desatualizada'] && ((int)($cp['responsavel_id'] ?: $d['elaborador_id']) === (int)$me['id'] || sgi_nivel($me['papel']) >= 3);
    }
    unset($cp);
    $pode['revalidar'] = $d['status'] === 'vigente' && !$d['etapa'] && !$vp && sgi_doc_resp_revisao_ok($me, $d);
    $pode['copias'] = sgi_pode_perm_doc($me) && $d['status'] !== 'obsoleto';
    $d['resp_revisao'] = sgi_doc_resp_revisao($d) ? ($n[sgi_doc_resp_revisao($d)] ?? '?') : 'Gestor do SGI';
    /* Quem ainda não leu, com o prazo (só para quem acompanha). */
    $d['ciencia_prazo'] = null;
    if($d['ciencia_dias'] && $d['versao_vigente'] !== null){
      $pub = $db->valor("SELECT MAX(decidido_em) FROM sgi_doc_versoes WHERE documento_id=? AND versao=?", array((int)$d['id'], (int)$d['versao_vigente']));
      if($pub) $d['ciencia_prazo'] = date('Y-m-d', strtotime(substr($pub, 0, 10).' +'.(int)$d['ciencia_dias'].' days'));
    }
    $d['proxima_revisao'] = sgi_doc_proxima_rev($db, $d);
    $d['ultima_revisao'] = sgi_doc_ultima_rev($db, $d);
    return array('documento'=>$d, 'versoes'=>$vers, 'ciencias'=>$ciencias, 'li'=>$li, 'historico'=>$hist,
                 'pareceres'=>$par, 'fluxo'=>$fluxo, 'pode'=>$pode, 'copias'=>$copias);
  }

  case 'doc_salvar': {
    sgi_exige_modulo($me, 'doc'); sgi_exige_perm($me, 'doc.substituir_arquivo', 'membro');
    $id = (int)($b['id'] ?? 0);
    $emp = !empty($b['empresa_id']) ? (int)$b['empresa_id'] : null;
    if($emp === null) sgi_exige($me, 'gestor'); else sgi_empresa_ok($me, $emp);
    $normas = array();
    foreach((array)($b['normas'] ?? array()) as $nr) if(isset($L['normas'][(string)$nr])) $normas[] = (string)$nr;
    $c = array(
      'empresa_id'=>$emp,
      'codigo'=>strtoupper((string)sgi_txt($b, 'codigo', 40)),
      'titulo'=>sgi_txt($b, 'titulo', 200, true, 'título'),
      'tipo'=>sgi_escolha($b, 'tipo', array_merge(sgi_doc_tipos($db), array_filter(array((string)$db->valor("SELECT tipo FROM sgi_documentos WHERE id=?", array($id))))))
        ?: sgi_erro('Escolha a categoria.'),
      'origem'=>sgi_txt($b, 'origem', 120),
      'validade'=>sgi_data($b, 'validade', false, 'validade'),
      'processo'=>sgi_txt($b, 'processo', 80),
      'normas'=>$normas ? implode(',', $normas) : null,
      'revisao_meses'=>max(1, min(60, (int)($b['revisao_meses'] ?? 12))),
      'exige_ciencia'=>!empty($b['exige_ciencia']) ? 1 : 0,
      'atualizado_em'=>sgi_agora(),
    );
    if(array_key_exists('indicadores', $b)) $c['indicadores'] = sgi_txt($b, 'indicadores', 2000) ?: null;
    /* Prazo para ler: dias contados da publicação de cada revisão. */
    if(array_key_exists('ciencia_dias', $b)){
      $cd = trim((string)$b['ciencia_dias']);
      if($cd !== '' && (!ctype_digit($cd) || (int)$cd < 1 || (int)$cd > 365)) sgi_erro('Prazo para a ciência: de 1 a 365 dias.');
      $c['ciencia_dias'] = $c['exige_ciencia'] && $cd !== '' ? (int)$cd : null;
    }
    /* Revisão que está sendo elaborada: maior que a última já registrada. */
    $rvp = trim((string)($b['revisao'] ?? ''));
    if($rvp !== ''){
      if(!preg_match('/^\d{1,4}$/', $rvp) || (int)$rvp < 1) sgi_erro('Revisão: use um número inteiro de 1 a 9999.');
      $c['revisao_prevista'] = (int)$rvp;
    }
    /* Quem participa: elaborador anexa o arquivo, consensadores avaliam,
       aprovador dá a palavra final. Sem aprovador, aprova o gestor do SGI. */
    $c['elaborador_id'] = sgi_usuario_valido($db, $b['elaborador_id'] ?? null);
    $c['aprovador_id'] = sgi_usuario_valido($db, $b['aprovador_id'] ?? null);
    $apL = sgi_cfg_ids($db, 'doc_aprovadores');
    if($c['aprovador_id'] && $apL && !in_array((int)$c['aprovador_id'], $apL, true))
      sgi_erro('O aprovador precisa estar na lista de aprovadores de documentos (Configurações).');
    $cons = array();
    foreach((array)($b['consensadores'] ?? array()) as $x){ $x = sgi_usuario_valido($db, $x); if($x && !in_array($x, $cons, true)) $cons[] = $x; }
    if(count($cons) > 20) sgi_erro('No máximo 20 consensadores.');
    $c['consensadores'] = $cons ? json_encode($cons) : null;
    $c['restrito'] = !empty($b['restrito']) ? 1 : 0;
    if(!$c['restrito'] && sgi_cfg($db)['doc_restricao_obrigatoria'] === '1') sgi_erro('Na sua empresa a restrição de acesso é obrigatória: diga quem pode consultar.');
    $ac = sgi_doc_acesso_limpo($db, $b['acesso'] ?? array());
    if($c['restrito'] && !$ac['ver']['todos'] && !$ac['ver']['niveis'] && !$ac['ver']['pessoas'])
      sgi_erro('Diga quem pode consultar o documento restrito (todos, um nível ou pessoas).');
    $c['acesso'] = $c['restrito'] ? json_encode($ac) : null;
    $prazoElab = sgi_data($b, 'prazo_elaboracao', false, 'prazo da elaboração');
    /* Sem código digitado: o próximo da sequência do tipo. */
    if($c['codigo'] === ''){
      if($id) sgi_erro('Informe o código.');
      $c['codigo'] = sgi_doc_proximo_codigo($db, $c['tipo']);
      if(!$c['codigo']) sgi_erro('Informe o código. O tipo '.$c['tipo'].' não tem prefixo automático em Configurações.');
    }
    if(!preg_match('/^[A-Z0-9._\-\/]+$/', $c['codigo'])) sgi_erro('Código: use letras, números, ponto, hífen ou barra (ex.: POP-MAN-001).');
    $dup = $db->valor("SELECT id FROM sgi_documentos WHERE UPPER(codigo)=UPPER(?) AND id<>?", array($c['codigo'], $id));
    if($dup) sgi_erro('Já existe um documento com o código '.$c['codigo'].'.');
    /* Cadastro novo com título igual ou quase igual a outro: a tela avisa e
       só grava se a pessoa confirmar. */
    if(!$id && empty($b['ignorar_parecido'])){
      $par = array();
      foreach($db->q("SELECT id, codigo, titulo, status FROM sgi_documentos") as $x)
        if(sgi_parecido($x['titulo'], $c['titulo'])) $par[] = $x;
      if($par) return array('parecidos'=>array_slice($par, 0, 5));
    }
    if($id){
      $d = sgi_doc_carregar($db, $me, $id);
      if($d['empresa_id'] === null) sgi_exige($me, 'gestor');
      if(isset($c['revisao_prevista']) && $c['revisao_prevista'] <= sgi_doc_ultima_rev($db, $d) && (int)$c['revisao_prevista'] !== (int)$d['revisao_prevista'])
        sgi_erro('A última revisão deste documento é a '.sgi_doc_ultima_rev($db, $d).'. A revisão nova precisa ser maior.');
      if($d['status'] === 'obsoleto') sgi_erro('Documento obsoleto não é editado.');
      /* Elaborador definido num documento parado: a elaboração começa. */
      if($c['elaborador_id'] && !$d['etapa'] && !$d['versao_vigente']){
        $c['etapa'] = 'elaboracao'; $c['etapa_prazo'] = $prazoElab ?: date('Y-m-d', strtotime('+30 days'));
      } elseif($d['etapa'] === 'elaboracao' && $prazoElab) $c['etapa_prazo'] = $prazoElab;
      $db->atualizar('sgi_documentos', $c, $id);
      sgi_hist($db, 'documento', $id, $me, 'Dados do documento atualizados.');
    } else {
      if($c['elaborador_id']){ $c['etapa'] = 'elaboracao'; $c['etapa_prazo'] = $prazoElab ?: date('Y-m-d', strtotime('+30 days')); }
      $id = $db->inserir('sgi_documentos', $c + array('status'=>'rascunho', 'criado_por'=>$me['id'], 'criado_em'=>sgi_agora()));
      $nm = sgi_nomes($db);
      sgi_hist($db, 'documento', $id, $me, 'Documento cadastrado.'.($c['elaborador_id']
        ? ' Elaboração com '.($nm[$c['elaborador_id']] ?? '?').' até '.date('d/m/Y', strtotime($c['etapa_prazo'])).'.' : ''));
    }
    return array('id'=>$id, 'codigo'=>$c['codigo']);
  }

  case 'doc_versao_enviar': {
    sgi_exige_modulo($me, 'doc');
    $d = sgi_doc_carregar($db, $me, $b['documento_id'] ?? 0);
    /* O elaborador do documento anexa mesmo sem a permissão geral. */
    if((int)$d['elaborador_id'] !== $me['id']){
      sgi_exige_perm($me, 'doc.substituir_arquivo', 'membro');
      if($d['empresa_id'] === null) sgi_exige($me, 'gestor');
    }
    if($d['status'] === 'obsoleto') sgi_erro('Documento obsoleto.');
    if($db->valor("SELECT id FROM sgi_doc_versoes WHERE documento_id=? AND status='pendente'", array((int)$d['id'])))
      sgi_erro('Já existe uma versão aguardando aprovação. Aprove ou reprove antes de enviar outra.');
    $alt = sgi_txt($b, 'alteracao', 2000, true, 'o que mudou nesta versão');
    $f = sgi_guardar_arquivo($arquivos['arquivo'] ?? null);
    /* O número da revisão é livre (documento que já existia fora do SGI
       entra, por exemplo, na rev. 15), mas sempre maior que a última. */
    $ult = sgi_doc_ultima_rev($db, $d);
    $rv = trim((string)($b['revisao'] ?? ''));
    if($rv === '') $v = sgi_doc_proxima_rev($db, $d);
    else {
      if(!preg_match('/^\d{1,4}$/', $rv) || (int)$rv < 1 || (int)$rv > 9999) sgi_erro('Número da revisão inválido: use um número inteiro de 1 a 9999.');
      $v = (int)$rv;
      if($v <= $ult) sgi_erro('A última revisão deste documento é a '.$ult.'. A nova precisa ser maior que '.$ult.'.');
    }
    $db->inserir('sgi_doc_versoes', $f + array('documento_id'=>(int)$d['id'], 'versao'=>$v, 'alteracao'=>$alt,
      'status'=>'pendente', 'enviado_por'=>$me['id'], 'enviado_em'=>sgi_agora()));
    $etapa = sgi_doc_ids($d['consensadores']) ? 'consenso' : 'aprovacao';
    $db->atualizar('sgi_documentos', array('etapa'=>$etapa, 'etapa_prazo'=>sgi_doc_prazo_etapa($db), 'atualizado_em'=>sgi_agora()), $d['id']);
    sgi_hist($db, 'documento', $d['id'], $me, 'Revisão '.$v.' elaborada e enviada para '.($etapa === 'consenso' ? 'consenso' : 'aprovação').': '.$alt);
    return array('versao'=>$v, 'etapa'=>$etapa);
  }

  /* Arquivo errado: quem enviou recolhe a revisão enquanto ninguém deu
     parecer, e o documento volta para a elaboração. */
  case 'doc_versao_recolher': {
    $v = $db->linha("SELECT * FROM sgi_doc_versoes WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$v || $v['status'] !== 'pendente') sgi_erro('Versão não encontrada ou já decidida.');
    $d = sgi_doc_carregar($db, $me, $v['documento_id']);
    if((int)$v['enviado_por'] !== $me['id'] && $me['papel'] !== 'gestor') sgi_erro('Só quem enviou recolhe a revisão.');
    if($db->valor("SELECT 1 FROM sgi_doc_pareceres WHERE versao_id=?", array((int)$v['id'])))
      sgi_erro('Alguém já deu parecer nesta revisão. Peça para devolverem, e envie outra.');
    $db->inicio();
    try {
      $db->q("DELETE FROM sgi_doc_versoes WHERE id=?", array((int)$v['id']));
      $db->atualizar('sgi_documentos', array('etapa'=>$d['elaborador_id'] ? 'elaboracao' : null,
        'etapa_prazo'=>$d['elaborador_id'] ? ($d['etapa_prazo'] ?: sgi_doc_prazo_etapa($db)) : null, 'atualizado_em'=>sgi_agora()), $d['id']);
      sgi_hist($db, 'documento', $d['id'], $me, 'Revisão '.$v['versao'].' recolhida por quem enviou ('.$v['nome_original'].').');
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    if(preg_match('/^[a-f0-9]{32}\.[a-z0-9]+$/', $v['arquivo'])) @unlink(sgi_pasta().'/'.$v['arquivo']);
    return array();
  }

  case 'doc_consenso': {
    $v = $db->linha("SELECT * FROM sgi_doc_versoes WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$v || $v['status'] !== 'pendente') sgi_erro('Versão não encontrada ou já decidida.');
    $d = sgi_doc_carregar($db, $me, $v['documento_id']);
    if($d['etapa'] !== 'consenso') sgi_erro('Este documento não está na etapa de consenso.');
    $cons = sgi_doc_ids($d['consensadores']);
    if(!in_array($me['id'], $cons, true)) sgi_erro('Você não é consensador deste documento.');
    if($db->valor("SELECT 1 FROM sgi_doc_pareceres WHERE versao_id=? AND usuario_id=? AND etapa='consenso'", array((int)$v['id'], $me['id'])))
      sgi_erro('Você já deu seu parecer nesta revisão.');
    $aceitar = !empty($b['aceitar']);
    $txt = sgi_txt($b, 'texto', 2000, !$aceitar, 'o que precisa mudar');
    $db->inicio();
    try {
      $db->inserir('sgi_doc_pareceres', array('documento_id'=>(int)$d['id'], 'versao_id'=>(int)$v['id'], 'etapa'=>'consenso',
        'usuario_id'=>$me['id'], 'decisao'=>$aceitar ? 'aceito' : 'devolvido', 'texto'=>$txt, 'em'=>sgi_agora()));
      if(!$aceitar){
        $db->atualizar('sgi_doc_versoes', array('status'=>'reprovada', 'decidido_por'=>$me['id'], 'decidido_em'=>sgi_agora(), 'parecer'=>$txt), $v['id']);
        $db->atualizar('sgi_documentos', array('etapa'=>$d['elaborador_id'] ? 'elaboracao' : null,
          'etapa_prazo'=>$d['elaborador_id'] ? sgi_doc_prazo_etapa($db) : null, 'atualizado_em'=>sgi_agora()), $d['id']);
        sgi_hist($db, 'documento', $d['id'], $me, 'Consenso: revisão '.$v['versao'].' devolvida para a elaboração. '.$txt);
      } else {
        $aceitos = array_map('intval', array_column($db->q("SELECT usuario_id FROM sgi_doc_pareceres WHERE versao_id=? AND etapa='consenso' AND decisao='aceito'",
          array((int)$v['id'])), 'usuario_id'));
        $faltam = array_diff($cons, $aceitos);
        if(!$faltam) $db->atualizar('sgi_documentos', array('etapa'=>'aprovacao', 'etapa_prazo'=>sgi_doc_prazo_etapa($db), 'atualizado_em'=>sgi_agora()), $d['id']);
        sgi_hist($db, 'documento', $d['id'], $me, 'Consenso: de acordo com a revisão '.$v['versao'].'.'.($txt ? ' '.$txt : '')
          .($faltam ? ' Faltam '.count($faltam).'.' : ' Consenso completo; segue para aprovação.'));
      }
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    return array();
  }

  case 'doc_versao_decidir': {
    $v = $db->linha("SELECT * FROM sgi_doc_versoes WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$v || $v['status'] !== 'pendente') sgi_erro('Versão não encontrada ou já decidida.');
    $d = sgi_doc_carregar($db, $me, $v['documento_id']);
    if($d['status'] === 'obsoleto') sgi_erro('Este documento é obsoleto: a revisão não é mais aprovada.');
    if($d['etapa'] === 'consenso') sgi_erro('A revisão ainda está em consenso.');
    if(!sgi_doc_aprovador_ok($db, $me, $d)){
      if($d['aprovador_id'] && (int)$d['aprovador_id'] !== (int)$me['id']) sgi_erro('Só o aprovador definido no documento aprova esta revisão.');
      sgi_erro(sgi_cfg_ids($db, 'doc_aprovadores') ? 'Só quem está na lista de aprovadores de documentos (Configurações) aprova.' : 'Só o gestor do SGI pode fazer isso.');
    }
    $aprovar = !empty($b['aprovar']);
    if($aprovar && (int)$v['enviado_por'] === (int)$me['id'] && $me['papel'] !== 'gestor' && empty($me['admin_hub']))
      sgi_erro('Quem enviou a revisão não pode aprovar a própria revisão. Peça para outra pessoa ser o aprovador.');
    $parecer = sgi_txt($b, 'parecer', 2000, !$aprovar, 'motivo da reprovação');
    $db->inicio();
    try {
      if($aprovar){
        $db->q("UPDATE sgi_doc_versoes SET status='substituida' WHERE documento_id=? AND status='aprovada'", array((int)$d['id']));
        $db->atualizar('sgi_doc_versoes', array('status'=>'aprovada', 'decidido_por'=>$me['id'],
          'decidido_em'=>sgi_agora(), 'parecer'=>$parecer), $v['id']);
        $db->atualizar('sgi_documentos', array('status'=>'vigente', 'versao_vigente'=>(int)$v['versao'],
          'revisar_em'=>date('Y-m-d', strtotime('+'.(int)$d['revisao_meses'].' months')),
          'etapa'=>null, 'etapa_prazo'=>null, 'atualizado_em'=>sgi_agora()), $d['id']);
        sgi_hist($db, 'documento', $d['id'], $me, 'Revisão '.$v['versao'].' aprovada e vigente.'.($parecer ? ' '.$parecer : ''));
      } else {
        $db->atualizar('sgi_doc_versoes', array('status'=>'reprovada', 'decidido_por'=>$me['id'],
          'decidido_em'=>sgi_agora(), 'parecer'=>$parecer), $v['id']);
        $db->atualizar('sgi_documentos', array('etapa'=>$d['elaborador_id'] ? 'elaboracao' : null,
          'etapa_prazo'=>$d['elaborador_id'] ? sgi_doc_prazo_etapa($db) : null, 'atualizado_em'=>sgi_agora()), $d['id']);
        sgi_hist($db, 'documento', $d['id'], $me, 'Revisão '.$v['versao'].' reprovada: '.$parecer);
      }
      $db->inserir('sgi_doc_pareceres', array('documento_id'=>(int)$d['id'], 'versao_id'=>(int)$v['id'], 'etapa'=>'aprovacao',
        'usuario_id'=>$me['id'], 'decisao'=>$aprovar ? 'aprovado' : 'devolvido', 'texto'=>$parecer, 'em'=>sgi_agora()));
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    if($aprovar){
      try { sgi_doc_aviso_publicado($db, $d['id'], $v, $me); } catch(Throwable $e){ error_log('[sgi] aviso de publicação: '.$e->getMessage()); }
    }
    return array();
  }

  case 'doc_obsoletar': {
    sgi_exige_perm($me, 'doc.excluir', 'gestor');
    $d = sgi_doc_carregar($db, $me, $b['id'] ?? 0);
    $motivo = sgi_txt($b, 'motivo', 1000, true, 'motivo');
    $db->atualizar('sgi_documentos', array('status'=>'obsoleto', 'etapa'=>null, 'etapa_prazo'=>null, 'atualizado_em'=>sgi_agora()), $d['id']);
    /* A revisão que estava em consenso ou aprovação morre junto. */
    $db->q("UPDATE sgi_doc_versoes SET status='reprovada', decidido_por=?, decidido_em=?, parecer=? WHERE documento_id=? AND status='pendente'",
      array((int)$me['id'], sgi_agora(), 'Documento tornado obsoleto: '.$motivo, (int)$d['id']));
    sgi_hist($db, 'documento', $d['id'], $me, 'Documento tornado obsoleto: '.$motivo);
    return array();
  }

  /* Pedido de revisão: revalidar sem mudar nada (a data anda mais um
     período) ou abrir uma revisão nova (volta para a elaboração). */
  case 'doc_revalidar': {
    $d = sgi_doc_carregar($db, $me, $b['id'] ?? 0);
    if($d['status'] !== 'vigente') sgi_erro('Só documento vigente é revalidado.');
    if($d['etapa'] || $db->valor("SELECT 1 FROM sgi_doc_versoes WHERE documento_id=? AND status='pendente'", array((int)$d['id'])))
      sgi_erro('Este documento já está em revisão.');
    if(!sgi_doc_resp_revisao_ok($me, $d)) sgi_erro('Só o responsável pela revisão deste documento, ou o gestor do SGI, revalida.');
    $obs = sgi_txt($b, 'obs', 1000, true, 'o que foi conferido');
    $nova = date('Y-m-d', strtotime('+'.(int)$d['revisao_meses'].' months'));
    $db->atualizar('sgi_documentos', array('revisar_em'=>$nova, 'atualizado_em'=>sgi_agora()), $d['id']);
    sgi_hist($db, 'documento', $d['id'], $me, 'Revalidado sem alteração (rev. '.$d['versao_vigente'].' continua vigente). Próxima revisão até '
      .date('d/m/Y', strtotime($nova)).'. '.$obs);
    return array('revisar_em'=>$nova);
  }
  case 'doc_revisao_abrir': {
    $d = sgi_doc_carregar($db, $me, $b['id'] ?? 0);
    if($d['status'] !== 'vigente') sgi_erro('Só documento vigente ganha revisão nova por aqui.');
    if($d['etapa'] || $db->valor("SELECT 1 FROM sgi_doc_versoes WHERE documento_id=? AND status='pendente'", array((int)$d['id'])))
      sgi_erro('Este documento já está em revisão.');
    if(!sgi_doc_resp_revisao_ok($me, $d)) sgi_erro('Só o responsável pela revisão deste documento, ou o gestor do SGI, abre a revisão.');
    $el = sgi_usuario_valido($db, $b['elaborador_id'] ?? null) ?: ((int)$d['elaborador_id'] ?: (int)$me['id']);
    $prazo = sgi_data($b, 'prazo', false, 'prazo') ?: date('Y-m-d', strtotime('+30 days'));
    if($prazo < sgi_hoje()) sgi_erro('O prazo não pode ser no passado.');
    $motivo = sgi_txt($b, 'motivo', 1000, true, 'o que vai mudar');
    $db->atualizar('sgi_documentos', array('elaborador_id'=>$el, 'etapa'=>'elaboracao', 'etapa_prazo'=>$prazo, 'atualizado_em'=>sgi_agora()), $d['id']);
    sgi_hist($db, 'documento', $d['id'], $me, 'Revisão nova aberta, elaboração com '.(sgi_nomes($db)[$el] ?? '?').' até '.date('d/m/Y', strtotime($prazo)).'. '.$motivo);
    return array();
  }

  /* Cópias controladas: onde há cópia (impressa) do documento. Cada
     revisão nova gera a tarefa de trocar a cópia e recolher a antiga. */
  case 'doc_copia_salvar': {
    sgi_exige_perm($me, 'doc.copias_controladas', 'membro');
    $id = (int)($b['id'] ?? 0);
    $x = $id ? $db->linha("SELECT * FROM sgi_doc_copias WHERE id=?", array($id)) : null;
    if($id && !$x) sgi_erro('Cópia não encontrada.');
    $d = sgi_doc_carregar($db, $me, $x ? $x['documento_id'] : ($b['documento_id'] ?? 0));
    if($d['status'] === 'obsoleto') sgi_erro('Documento obsoleto não recebe cópia.');
    $q = (int)($b['quantidade'] ?? 1);
    if($q < 1 || $q > 999) sgi_erro('Quantidade: de 1 a 999.');
    $c = array('setor'=>sgi_txt($b, 'setor', 120, true, 'setor'), 'quantidade'=>$q, 'local'=>sgi_txt($b, 'local', 200),
      'responsavel_id'=>sgi_usuario_valido($db, $b['responsavel_id'] ?? null));
    if($x) $db->atualizar('sgi_doc_copias', $c, $id);
    else {
      $c += array('documento_id'=>(int)$d['id'], 'versao'=>$d['versao_vigente'] !== null ? (int)$d['versao_vigente'] : null,
        'trocada_em'=>sgi_agora(), 'trocada_por'=>$me['id']);
      $id = $db->inserir('sgi_doc_copias', $c);
    }
    sgi_hist($db, 'documento', $d['id'], $me, ($x ? 'Cópia controlada alterada: ' : 'Cópia controlada: ').$c['setor'].' ('.$q.')'.($c['local'] ? ', '.$c['local'] : '').'.');
    return array('id'=>$id);
  }
  case 'doc_copia_excluir': {
    sgi_exige_perm($me, 'doc.copias_controladas', 'membro');
    $x = $db->linha("SELECT * FROM sgi_doc_copias WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$x) sgi_erro('Cópia não encontrada.');
    $d = sgi_doc_carregar($db, $me, $x['documento_id']);
    $db->q("DELETE FROM sgi_doc_copias WHERE id=?", array((int)$x['id']));
    sgi_hist($db, 'documento', $d['id'], $me, 'Cópia controlada retirada: '.$x['setor'].'.');
    return array();
  }
  case 'doc_copia_trocar': {
    $x = $db->linha("SELECT * FROM sgi_doc_copias WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$x) sgi_erro('Cópia não encontrada.');
    $d = sgi_doc_carregar($db, $me, $x['documento_id']);
    $resp = (int)($x['responsavel_id'] ?: $d['elaborador_id']);
    if($resp !== (int)$me['id'] && sgi_nivel($me['papel']) < 3 && empty($me['admin_hub']))
      sgi_erro('Só quem cuida desta cópia, ou o gestor do SGI, confirma a troca.');
    if($d['versao_vigente'] === null) sgi_erro('O documento ainda não tem revisão vigente.');
    $db->atualizar('sgi_doc_copias', array('versao'=>(int)$d['versao_vigente'], 'trocada_em'=>sgi_agora(), 'trocada_por'=>$me['id']), $x['id']);
    sgi_hist($db, 'documento', $d['id'], $me, 'Cópia de '.$x['setor'].' trocada pela rev. '.$d['versao_vigente'].' e a antiga recolhida.');
    return array();
  }

  case 'doc_ciencia': {
    $d = sgi_doc_carregar($db, $me, $b['id'] ?? 0);
    if($d['status'] !== 'vigente') sgi_erro('Só se dá ciência de documento vigente.');
    if(!$db->valor("SELECT 1 FROM sgi_doc_ciencias WHERE documento_id=? AND versao=? AND usuario_id=?",
                   array((int)$d['id'], (int)$d['versao_vigente'], $me['id'])))
      $db->inserir('sgi_doc_ciencias', array('documento_id'=>(int)$d['id'], 'versao'=>(int)$d['versao_vigente'],
        'usuario_id'=>$me['id'], 'em'=>sgi_agora()));
    return array();
  }

  /* ─────────────── INDICADORES ─────────────── */
  /* ── Importação de planilhas (dados que vieram do Qualyteam) ──
     A tela já leu a planilha e casou as colunas: aqui chegam linhas com
     os nomes de campo do SGI. Reimportar a mesma planilha não duplica:
     documento casa pelo código, indicador pelo nome, valor pelo trio
     indicador+empresa+mês e ocorrência pelo número original.
     simular=1 confere tudo e desfaz no fim. */
  case 'importar': {
    sgi_exige($me, 'gestor');
    $tipo = (string)($b['tipo'] ?? '');
    if(!in_array($tipo, array('documentos','indicadores','valores','ocorrencias','acoes'), true)) sgi_erro('Tipo de importação inválido.');
    $linhas = $b['linhas'] ?? array();
    if(!is_array($linhas) || !$linhas) sgi_erro('Nenhuma linha para importar.');
    if(count($linhas) > 500) sgi_erro('Mande no máximo 500 linhas por vez.');
    $emp = (int)($b['empresa_id'] ?? 0);
    if($emp) sgi_empresa_ok($me, $emp);
    elseif($tipo !== 'documentos' && $tipo !== 'acoes') sgi_erro('Escolha a empresa.');
    $simular = !empty($b['simular']);
    $base = (int)($b['inicio'] ?? 0);

    $r = array('criados'=>0, 'atualizados'=>0, 'ignorados'=>0, 'erros'=>array());
    $db->inicio();
    try {
      foreach($linhas as $n => $l){
        $num = $base + $n + 1;
        if(!is_array($l)){ $r['ignorados']++; continue; }
        try {
          $res = sgi_importar_linha($db, $me, $tipo, $emp, $l);
          $r[$res]++;
        } catch(SgiErro $e){
          $r['erros'][] = array('linha'=>$num, 'erro'=>$e->getMessage());
        }
      }
    } catch(Throwable $e){ $db->desfaz(); throw $e; }
    if($simular) $db->desfaz(); else $db->fim();
    $r['erros'] = array_slice($r['erros'], 0, 50);
    return $r;
  }

  /* Arquivo de um documento vindo do pacote do Qualyteam: entra como revisão
     já aprovada (vigente=1) ou como revisão antiga (substituída), sem passar
     pelo fluxo de elaboração, consenso e aprovação, que lá já aconteceu.
     A mesma revisão do mesmo documento não entra duas vezes. */
  case 'importar_arquivo': {
    sgi_exige($me, 'gestor');
    $cod = strtoupper(trim((string)($b['codigo'] ?? '')));
    $d = $cod !== '' ? $db->linha("SELECT * FROM sgi_documentos WHERE UPPER(codigo)=UPPER(?)", array($cod)) : null;
    if(!$d) sgi_erro('Documento '.$cod.' não está no SGI. Importe o cadastro antes.');
    $rv = trim((string)($b['revisao'] ?? ''));
    if(!preg_match('/^\d{1,4}$/', $rv)) sgi_erro('Revisão inválida em '.$cod.'.');
    $rv = (int)$rv;
    if($db->valor("SELECT id FROM sgi_doc_versoes WHERE documento_id=? AND versao=?", array((int)$d['id'], $rv)))
      return array('res'=>'ignorado');
    $vig = !empty($b['vigente']);
    $f = sgi_guardar_arquivo($arquivos['arquivo'] ?? null, array('vsd','vsdx','msg','rar','7z','tif','tiff','bmp','xlsm','dot','dotx'), 100 * 1024 * 1024); /* arquivos antigos: até 100 MB */
    $quando = imp_data($b['data'] ?? null);
    $quando = $quando ? $quando.' 00:00:00' : sgi_agora();
    $alt = mb_substr(trim((string)($b['alteracao'] ?? '')), 0, 2000, 'UTF-8') ?: 'Importado do Qualyteam.';
    $db->inicio();
    try {
      if($vig) $db->q("UPDATE sgi_doc_versoes SET status='substituida' WHERE documento_id=? AND status='aprovada'", array((int)$d['id']));
      $db->inserir('sgi_doc_versoes', $f + array('documento_id'=>(int)$d['id'], 'versao'=>$rv, 'alteracao'=>$alt,
        'status'=>$vig ? 'aprovada' : 'substituida', 'enviado_por'=>$me['id'], 'enviado_em'=>$quando,
        'decidido_por'=>$me['id'], 'decidido_em'=>$quando, 'origem'=>'qualyteam'));
      if($vig) $db->atualizar('sgi_documentos', array('status'=>'vigente', 'versao_vigente'=>$rv, 'etapa'=>null, 'etapa_prazo'=>null,
        'atualizado_em'=>sgi_agora()), $d['id']);
      sgi_hist($db, 'documento', $d['id'], $me, 'Arquivo da rev. '.$rv.' importado do Qualyteam ('.$f['nome_original'].').');
      $db->fim();
    } catch(Throwable $e){
      $db->desfaz();
      @unlink(sgi_pasta().'/'.$f['arquivo']);
      throw $e;
    }
    return array('res'=>'criado');
  }

  case 'ind_lista': {
    sgi_exige_modulo($me, 'ind');
    $ano = (int)($b['ano'] ?? date('Y'));
    if($ano < 2000 || $ano > 2100) sgi_erro('Ano inválido.');
    $ids = $me['empresas'];
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $ids = array((int)$b['empresa']); }
    list($in, $p) = sgi_in($ids);
    $inds = $db->q("SELECT * FROM sgi_indicadores ".(empty($b['inativos']) ? 'WHERE ativo=1 ' : '')."ORDER BY ordem, nome");
    /* Período livre (de/até em AAAA-MM), para o filtro da ficha do indicador. */
    $de = (string)($b['de'] ?? ''); $ate = (string)($b['ate'] ?? '');
    if($de !== '' || $ate !== ''){
      $re = '/^(20\d\d)-(0[1-9]|1[0-2])$/';
      if(!preg_match($re, $de) || !preg_match($re, $ate)) sgi_erro('Período inválido (use mês e ano).');
      if($de > $ate) sgi_erro('O início do período está depois do fim.');
      $meses = ((int)substr($ate, 0, 4) - (int)substr($de, 0, 4)) * 12 + (int)substr($ate, 5) - (int)substr($de, 5) + 1;
      if($meses > 60) sgi_erro('Escolha um período de até 5 anos.');
      $w = "competencia >= ? AND competencia <= ?"; $wp = array($de, $ate);
    } else { $w = "competencia LIKE ?"; $wp = array($ano.'-%'); }
    if(!empty($b['indicador'])){ $w .= " AND indicador_id = ?"; $wp[] = (int)$b['indicador']; }
    $vals = $db->q("SELECT indicador_id, empresa_id, competencia, valor, obs FROM sgi_ind_valores
      WHERE $w AND empresa_id IN $in ORDER BY competencia", array_merge($wp, $p));
    /* Quantas observações cada mês tem (as novas e a do lançamento importado). */
    $obsN = array();
    foreach($db->q("SELECT indicador_id, competencia, COUNT(*) n FROM sgi_ind_obs WHERE $w AND empresa_id IN $in GROUP BY indicador_id, competencia", array_merge($wp, $p)) as $x)
      $obsN[$x['indicador_id'].'|'.$x['competencia']] = (int)$x['n'];
    foreach($vals as $v) if(trim((string)$v['obs']) !== ''){ $k = $v['indicador_id'].'|'.$v['competencia']; $obsN[$k] = ($obsN[$k] ?? 0) + 1; }
    return array('indicadores'=>$inds, 'valores'=>$vals, 'ano'=>$ano, 'obs_n'=>(object)$obsN);
  }

  /* Observações do mês: o que aconteceu, a justificativa do resultado. */
  case 'ind_obs_lista': {
    sgi_exige_modulo($me, 'ind');
    $iid = (int)($b['indicador'] ?? 0); $comp = (string)($b['competencia'] ?? '');
    if(!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $comp)) sgi_erro('Mês inválido.');
    $ids = $me['empresas'];
    if(!empty($b['empresa'])){ sgi_empresa_ok($me, $b['empresa']); $ids = array((int)$b['empresa']); }
    list($in, $p) = sgi_in($ids);
    $n = sgi_nomes($db); $out = array();
    foreach($db->q("SELECT empresa_id, obs, lancado_por, lancado_em FROM sgi_ind_valores WHERE indicador_id=? AND competencia=? AND empresa_id IN $in AND obs IS NOT NULL AND obs<>''",
                   array_merge(array($iid, $comp), $p)) as $v)
      $out[] = array('id'=>0, 'empresa_id'=>(int)$v['empresa_id'], 'texto'=>$v['obs'], 'autor'=>$v['lancado_por'] ? ($n[(int)$v['lancado_por']] ?? '—') : 'Importado do Qualyteam',
        'em'=>$v['lancado_em'], 'pode_apagar'=>false, 'anexos'=>array());
    foreach($db->q("SELECT * FROM sgi_ind_obs WHERE indicador_id=? AND competencia=? AND empresa_id IN $in ORDER BY id DESC", array_merge(array($iid, $comp), $p)) as $o)
      $out[] = array('id'=>(int)$o['id'], 'empresa_id'=>(int)$o['empresa_id'], 'texto'=>$o['texto'], 'autor'=>$n[(int)$o['usuario_id']] ?? '—', 'em'=>$o['em'],
        'pode_apagar'=>(int)$o['usuario_id'] === $me['id'] || $me['papel'] === 'gestor',
        'anexos'=>$db->q("SELECT id, nome_original, bytes FROM sgi_anexos WHERE ref_tipo='ind_obs' AND ref_id=?", array((int)$o['id'])));
    usort($out, function($a, $b){ return strcmp((string)$b['em'], (string)$a['em']); });
    return array('obs'=>$out);
  }

  case 'ind_obs_salvar': {
    sgi_exige_modulo($me, 'ind'); sgi_exige_perm($me, 'ind.indicadores', 'membro');
    $iid = (int)($b['indicador'] ?? 0); $comp = (string)($b['competencia'] ?? ''); $emp = (int)($b['empresa_id'] ?? 0);
    if(!$db->valor("SELECT id FROM sgi_indicadores WHERE id=?", array($iid))) sgi_erro('Indicador não encontrado.');
    if(!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $comp)) sgi_erro('Mês inválido.');
    if($comp > date('Y-m')) sgi_erro('Esse mês ainda não começou.');
    if(!$emp) sgi_erro('Escolha a empresa.');
    sgi_empresa_ok($me, $emp);
    $texto = sgi_txt($b, 'texto', 4000, true, 'observação');
    /* O anexo é conferido antes: se for recusado, nada fica gravado. */
    $f = (!empty($arquivos['arquivo']) && ($arquivos['arquivo']['error'] ?? 4) !== 4) ? sgi_guardar_arquivo($arquivos['arquivo']) : null;
    $id = $db->inserir('sgi_ind_obs', array('indicador_id'=>$iid, 'empresa_id'=>$emp, 'competencia'=>$comp, 'texto'=>$texto, 'usuario_id'=>$me['id'], 'em'=>sgi_agora()));
    if($f){
      $db->inserir('sgi_anexos', $f + array('ref_tipo'=>'ind_obs', 'ref_id'=>$id, 'enviado_por'=>$me['id'], 'enviado_em'=>sgi_agora()));
    }
    return array('id'=>$id);
  }

  case 'ind_obs_excluir': {
    sgi_exige_modulo($me, 'ind');
    $o = $db->linha("SELECT * FROM sgi_ind_obs WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$o) sgi_erro('Observação não encontrada.');
    sgi_empresa_ok($me, $o['empresa_id']);
    if((int)$o['usuario_id'] !== $me['id'] && $me['papel'] !== 'gestor') sgi_erro('Só quem escreveu (ou o gestor) apaga a observação.');
    $db->q("DELETE FROM sgi_anexos WHERE ref_tipo='ind_obs' AND ref_id=?", array((int)$o['id']));
    $db->q("DELETE FROM sgi_ind_obs WHERE id=?", array((int)$o['id']));
    return array();
  }

  case 'ind_lancar': {
    sgi_exige_modulo($me, 'ind'); sgi_exige_perm($me, 'ind.indicadores', 'membro');
    $emp = (int)($b['empresa_id'] ?? 0);
    sgi_empresa_ok($me, $emp);
    $comp = (string)($b['competencia'] ?? '');
    if(!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $comp)) sgi_erro('Competência inválida (use AAAA-MM).');
    if($comp > date('Y-m')) sgi_erro('Não dá para lançar mês que ainda não começou.');
    /* Confere todos os valores antes de gravar: um errado não deixa o resto pela metade. */
    foreach((array)($b['valores'] ?? array()) as $val){
      $vv = is_string($val) ? str_replace(',', '.', trim($val)) : $val;
      if($vv !== '' && $vv !== null && !is_numeric($vv)) sgi_erro('Valor inválido em um dos indicadores ('.mb_substr((string)$val, 0, 20, 'UTF-8').'). Nada foi gravado.');
    }
    $n = 0;
    $db->inicio();
    try {
    foreach((array)($b['valores'] ?? array()) as $iid => $val){
      $iid = (int)$iid;
      if(!$db->valor("SELECT id FROM sgi_indicadores WHERE id=?", array($iid))) continue;
      $atual = $db->linha("SELECT id FROM sgi_ind_valores WHERE indicador_id=? AND empresa_id=? AND competencia=?", array($iid, $emp, $comp));
      $val = is_string($val) ? str_replace(',', '.', trim($val)) : $val;
      if($val === '' || $val === null){
        if($atual){ $db->q("DELETE FROM sgi_ind_valores WHERE id=?", array((int)$atual['id'])); $n++; }
        continue;
      }
      if(!is_numeric($val)) sgi_erro('Valor inválido em um dos indicadores.');
      $dados = array('valor'=>(float)$val, 'lancado_por'=>$me['id'], 'lancado_em'=>sgi_agora());
      if($atual) $db->atualizar('sgi_ind_valores', $dados, $atual['id']);
      else $db->inserir('sgi_ind_valores', $dados + array('indicador_id'=>$iid, 'empresa_id'=>$emp, 'competencia'=>$comp));
      $n++;
    }
    $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    return array('gravados'=>$n);
  }

  case 'ind_salvar': {
    sgi_exige_perm($me, 'ind.indicadores', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $meta = isset($b['meta']) && $b['meta'] !== '' ? str_replace(',', '.', (string)$b['meta']) : null;
    if($meta !== null && !is_numeric($meta)) sgi_erro('Meta inválida.');
    $c = array(
      'nome'=>sgi_txt($b, 'nome', 150, true, 'nome'),
      'descricao'=>sgi_txt($b, 'descricao', 1000),
      'unidade'=>sgi_txt($b, 'unidade', 20),
      'sentido'=>sgi_escolha($b, 'sentido', array('maior','menor'), 'maior'),
      'meta'=>$meta === null ? null : (float)$meta,
      'casas'=>max(0, min(6, (int)($b['casas'] ?? 1))),
      'norma'=>sgi_escolha($b, 'norma', array_map('strval', array_keys($L['normas']))),
      'processo'=>sgi_txt($b, 'processo', 80),
      'ativo'=>!isset($b['ativo']) || !empty($b['ativo']) ? 1 : 0,
    );
    if($id){
      if(!$db->valor("SELECT id FROM sgi_indicadores WHERE id=?", array($id))) sgi_erro('Indicador não encontrado.');
      $db->atualizar('sgi_indicadores', $c, $id);
    } else {
      $c['ordem'] = 1 + (int)$db->valor("SELECT MAX(ordem) FROM sgi_indicadores");
      $id = $db->inserir('sgi_indicadores', $c);
    }
    return array('id'=>$id);
  }

  /* ─────────────── CONFIGURAÇÃO ─────────────── */
  case 'empresa_salvar': {
    sgi_exige_perm($me, 'geral.empresa', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $c = array('nome'=>sgi_txt($b, 'nome', 120, true, 'nome'), 'sigla'=>sgi_txt($b, 'sigla', 20),
               'ativo'=>!isset($b['ativo']) || !empty($b['ativo']) ? 1 : 0);
    if($id){
      if(!$db->valor("SELECT id FROM sgi_empresas WHERE id=?", array($id))) sgi_erro('Empresa não encontrada.');
      $db->atualizar('sgi_empresas', $c, $id);
    } else {
      $c['ordem'] = 1 + (int)$db->valor("SELECT MAX(ordem) FROM sgi_empresas");
      $id = $db->inserir('sgi_empresas', $c);
    }
    return array('id'=>$id);
  }

  /* ── Níveis de acesso, processos e configuração dos módulos ── */
  case 'niveis_lista': {
    if($me['papel'] !== 'gestor' && empty($me['admin_hub']) && !sgi_pode($me, 'geral.niveis') && !sgi_pode($me, 'geral.usuarios'))
      sgi_erro('Seu nível de acesso não inclui os níveis de acesso.');
    $n = array();
    foreach($db->q("SELECT n.*, (SELECT COUNT(*) FROM sgi_acessos a WHERE a.nivel_id=n.id) pessoas FROM sgi_niveis n ORDER BY n.ordem, n.nome") as $r){
      $n[] = array('id'=>(int)$r['id'], 'nome'=>$r['nome'], 'pessoas'=>(int)$r['pessoas'],
                   'permissoes'=>sgi_limpar_perms(json_decode($r['permissoes'] ?: '[]', true)));
    }
    return array('niveis'=>$n, 'catalogo'=>sgi_permissoes());
  }

  case 'nivel_salvar': {
    sgi_exige_perm($me, 'geral.niveis', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $c = array('nome'=>sgi_txt($b, 'nome', 60, true, 'nome do nível'),
               'permissoes'=>json_encode(sgi_limpar_perms($b['permissoes'] ?? array())));
    $dup = $db->valor("SELECT id FROM sgi_niveis WHERE LOWER(nome)=LOWER(?) AND id<>?", array($c['nome'], $id));
    if($dup) sgi_erro('Já existe um nível com esse nome.');
    if($id){
      if(!$db->valor("SELECT id FROM sgi_niveis WHERE id=?", array($id))) sgi_erro('Nível não encontrado.');
      $db->atualizar('sgi_niveis', $c, $id);
    } else {
      $c['ordem'] = 1 + (int)$db->valor("SELECT MAX(ordem) FROM sgi_niveis");
      $id = $db->inserir('sgi_niveis', $c);
    }
    /* O papel resumido de quem está no nível acompanha a mudança. */
    $papel = sgi_papel_de_perms(json_decode($c['permissoes'], true)) ?: 'leitor';
    $db->q("UPDATE sgi_acessos SET papel=? WHERE nivel_id=?", array($papel, $id));
    return array('id'=>$id);
  }

  case 'nivel_excluir': {
    sgi_exige_perm($me, 'geral.niveis', 'gestor');
    $id = (int)($b['id'] ?? 0);
    if((int)$db->valor("SELECT COUNT(*) FROM sgi_acessos WHERE nivel_id=?", array($id)))
      sgi_erro('Há pessoas neste nível. Mude o nível delas antes de excluir.');
    $db->q("DELETE FROM sgi_niveis WHERE id=?", array($id));
    return array();
  }

  case 'processo_salvar': {
    sgi_exige_perm($me, 'geral.processos', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $antes = $id ? $db->linha("SELECT * FROM sgi_processos WHERE id=?", array($id)) : null;
    if($id && !$antes) sgi_erro('Processo não encontrado.');
    $c = array('nome'=>sgi_txt($b, 'nome', 80, true, 'nome do processo'), 'ativo'=>!isset($b['ativo']) || !empty($b['ativo']) ? 1 : 0);
    if($db->valor("SELECT id FROM sgi_processos WHERE LOWER(nome)=LOWER(?) AND id<>?", array($c['nome'], $id))) sgi_erro('Esse processo já existe.');
    /* Só grava a ficha quando ela vem (o chip de ativar/desativar manda só o nome). */
    if(isset($b['tipo'])) $c['tipo'] = sgi_escolha($b, 'tipo', array('gestao','principal','apoio'), 'principal');
    if(array_key_exists('dono_id', $b)){
      $dono = (int)$b['dono_id'];
      if($dono && !$db->valor("SELECT id FROM sgi_usuarios WHERE id=? AND ativo=1", array($dono))) sgi_erro('Dono do processo não encontrado.');
      $c['dono_id'] = $dono ?: null;
    }
    foreach(array('objetivo'=>'objetivo', 'entradas'=>'entradas', 'saidas'=>'saídas', 'recursos'=>'recursos') as $k => $rot)
      if(array_key_exists($k, $b)) $c[$k] = sgi_txt($b, $k, 3000) ?: null;
    if($id){
      $db->atualizar('sgi_processos', $c, $id);
      /* Renomear o processo leva junto o que já estava ligado ao nome antigo. */
      if($antes['nome'] !== $c['nome']){
        foreach(array('sgi_documentos', 'sgi_ocorrencias', 'sgi_indicadores', 'sgi_reg') as $tb)
          $db->q("UPDATE $tb SET processo=? WHERE processo=?", array($c['nome'], $antes['nome']));
      }
    }
    else { $c['ordem'] = 1 + (int)$db->valor("SELECT MAX(ordem) FROM sgi_processos"); $id = $db->inserir('sgi_processos', $c); }
    return array('id'=>$id);
  }

  /* Fluxograma do processo: um PDF ou imagem por processo. */
  case 'processo_diagrama': {
    sgi_exige_perm($me, 'geral.processos', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $p = $db->linha("SELECT * FROM sgi_processos WHERE id=?", array($id));
    if(!$p) sgi_erro('Processo não encontrado.');
    if(!empty($b['remover'])){
      if($p['diagrama']) @unlink(sgi_pasta().'/'.basename($p['diagrama']));
      $db->atualizar('sgi_processos', array('diagrama'=>null, 'diagrama_nome'=>null, 'diagrama_mime'=>null), $id);
      return array();
    }
    $f = $arquivos['arquivo'] ?? null;
    $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
    if(!in_array($ext, array('pdf','png','jpg','jpeg','webp','gif'), true)) sgi_erro('Envie o diagrama em PDF ou imagem (PNG, JPG).');
    $g = sgi_guardar_arquivo($f);
    if($p['diagrama']) @unlink(sgi_pasta().'/'.basename($p['diagrama']));
    $db->atualizar('sgi_processos', array('diagrama'=>$g['arquivo'], 'diagrama_nome'=>$g['nome_original'], 'diagrama_mime'=>$g['mime']), $id);
    return array();
  }

  /* Mapa de processos: todos os processos ativos com o que está ligado a cada um. */
  case 'processo_mapa': {
    $n = sgi_nomes($db);
    list($in, $pin) = sgi_in($me['empresas']);
    $conta = function($sql, $p) use ($db){ $r = array(); foreach($db->q($sql, $p) as $x) $r[$x['processo']] = (int)$x['n']; return $r; };
    $docs = sgi_pode_modulo($me, 'doc') ? $conta("SELECT processo, COUNT(*) n FROM sgi_documentos WHERE status='vigente' AND processo IS NOT NULL
      AND (empresa_id IS NULL OR empresa_id IN $in) GROUP BY processo", $pin) : array();
    $inds = sgi_pode_modulo($me, 'ind') ? $conta("SELECT processo, COUNT(*) n FROM sgi_indicadores WHERE ativo=1 AND processo IS NOT NULL GROUP BY processo", array()) : array();
    $ncs = sgi_pode_modulo($me, 'nc') ? $conta("SELECT processo, COUNT(*) n FROM sgi_ocorrencias WHERE status NOT IN ('encerrada','cancelada')
      AND processo IS NOT NULL AND empresa_id IN $in GROUP BY processo", $pin) : array();
    $rsc = sgi_pode_modulo($me, 'risco') ? $conta("SELECT processo, COUNT(*) n FROM sgi_reg WHERE modulo='risco' AND status<>'encerrado'
      AND processo IS NOT NULL AND empresa_id IN $in GROUP BY processo", $pin) : array();
    $r = array();
    foreach($db->q("SELECT * FROM sgi_processos WHERE ativo=1 ORDER BY ordem, nome") as $p){
      $nm = $p['nome'];
      $r[] = array('id'=>(int)$p['id'], 'nome'=>$nm, 'tipo'=>$p['tipo'] ?: 'principal', 'dono'=>$p['dono_id'] ? ($n[(int)$p['dono_id']] ?? null) : null,
        'tem_diagrama'=>(bool)$p['diagrama'], 'docs'=>$docs[$nm] ?? 0, 'indicadores'=>$inds[$nm] ?? 0, 'nc'=>$ncs[$nm] ?? 0, 'riscos'=>$rsc[$nm] ?? 0);
    }
    return array('processos'=>$r, 'pode_editar'=>empty($me['nivel_id']) ? $me['papel'] === 'gestor' : sgi_pode($me, 'geral.processos'));
  }

  case 'processo_detalhe': {
    $p = $db->linha("SELECT * FROM sgi_processos WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$p) sgi_erro('Processo não encontrado.');
    $n = sgi_nomes($db);
    list($in, $pin) = sgi_in($me['empresas']);
    $nm = $p['nome'];
    $docs = array();
    if(sgi_pode_modulo($me, 'doc'))
      foreach($db->q("SELECT * FROM sgi_documentos WHERE status='vigente' AND processo=? AND (empresa_id IS NULL OR empresa_id IN $in) ORDER BY codigo",
                     array_merge(array($nm), $pin)) as $d)
        if(sgi_doc_pode($me, $d, 'ver')) $docs[] = array('id'=>(int)$d['id'], 'codigo'=>$d['codigo'], 'titulo'=>$d['titulo'], 'tipo'=>$d['tipo'], 'versao'=>$d['versao_vigente']);
    $inds = sgi_pode_modulo($me, 'ind') ? $db->q("SELECT id, nome, unidade, meta, sentido, casas FROM sgi_indicadores WHERE ativo=1 AND processo=? ORDER BY ordem, nome", array($nm)) : array();
    $ncs = sgi_pode_modulo($me, 'nc') ? $db->q("SELECT id, numero, titulo, status, tipo FROM sgi_ocorrencias WHERE status NOT IN ('encerrada','cancelada')
      AND processo=? AND empresa_id IN $in ORDER BY id DESC", array_merge(array($nm), $pin)) : array();
    $rsc = sgi_pode_modulo($me, 'risco') ? $db->q("SELECT id, numero, titulo, status FROM sgi_reg WHERE modulo='risco' AND status<>'encerrado'
      AND processo=? AND empresa_id IN $in ORDER BY numero", array_merge(array($nm), $pin)) : array();
    $proc = array('id'=>(int)$p['id'], 'nome'=>$nm, 'ativo'=>(int)$p['ativo'], 'tipo'=>$p['tipo'] ?: 'principal',
      'dono_id'=>$p['dono_id'] ? (int)$p['dono_id'] : null, 'dono'=>$p['dono_id'] ? ($n[(int)$p['dono_id']] ?? null) : null,
      'objetivo'=>$p['objetivo'], 'entradas'=>$p['entradas'], 'saidas'=>$p['saidas'], 'recursos'=>$p['recursos'],
      'diagrama'=>$p['diagrama'] ? array('nome'=>$p['diagrama_nome'], 'imagem'=>strpos((string)$p['diagrama_mime'], 'image/') === 0) : null);
    return array('processo'=>$proc, 'documentos'=>$docs, 'indicadores'=>$inds, 'ocorrencias'=>$ncs, 'riscos'=>$rsc);
  }

  case 'nc_campos_salvar': {
    /* Lista inteira dos campos extras da NC. Campo que já tem valor
       gravado não pode sumir: desative em vez de excluir. */
    sgi_exige_perm($me, 'geral.empresa', 'gestor');
    $tipos = sgi_nc_tipos_campo();
    $antes = array(); foreach(sgi_nc_campos($db) as $c) $antes[$c['id']] = $c;
    $n = 0; foreach($antes as $id => $c) $n = max($n, (int)substr($id, 1));
    $novos = array(); $nomes = array();
    foreach(array_slice((array)($b['campos'] ?? array()), 0, 40) as $c){
      if(!is_array($c)) continue;
      $nome = trim(preg_replace('/\s+/u', ' ', (string)($c['nome'] ?? '')));
      if($nome === '') sgi_erro('Todo campo precisa de um nome.');
      $nome = mb_substr($nome, 0, 120, 'UTF-8');
      if(in_array(imp_sem_acento($nome), $nomes, true)) sgi_erro('Há dois campos chamados "'.$nome.'".');
      $nomes[] = imp_sem_acento($nome);
      $tipo = isset($tipos[$c['tipo'] ?? '']) ? $c['tipo'] : sgi_erro('Tipo inválido no campo "'.$nome.'".');
      $opc = array();
      if($tipo === 'lista'){
        foreach(array_slice((array)($c['opcoes'] ?? array()), 0, 50) as $x){ $x = mb_substr(trim((string)$x), 0, 80, 'UTF-8'); if($x !== '' && !in_array($x, $opc, true)) $opc[] = $x; }
        if(!$opc) sgi_erro('O campo "'.$nome.'" é uma lista: informe as opções.');
      }
      $id = (string)($c['id'] ?? '');
      if(!isset($antes[$id])) $id = 'c'.(++$n);
      $novos[] = array('id'=>$id, 'nome'=>$nome, 'tipo'=>$tipo, 'opcoes'=>$opc,
        'fase'=>($c['fase'] ?? '') === 'registro' ? 'registro' : 'analise',
        'obrigatorio'=>!empty($c['obrigatorio']) ? 1 : 0, 'ativo'=>!isset($c['ativo']) || !empty($c['ativo']) ? 1 : 0);
    }
    $ficam = array_column($novos, 'id');
    foreach($antes as $id => $c){
      if(in_array($id, $ficam, true)) continue;
      if($db->valor("SELECT COUNT(*) FROM sgi_ocorrencias WHERE extras LIKE ?", array('%"'.$id.'":%')))
        sgi_erro('O campo "'.$c['nome'].'" já tem respostas gravadas. Desative em vez de excluir.');
    }
    sgi_cfg_gravar($db, 'nc_campos', json_encode($novos, JSON_UNESCAPED_UNICODE));
    sgi_hist($db, 'config', 0, $me, 'Campos extras da NC atualizados ('.count($novos).').');
    return array('campos'=>$novos);
  }

  case 'config_salvar': {
    sgi_exige_perm($me, 'geral.empresa', 'gestor');
    $permitidas = array('nc_validar_plano','nc_validador','nc_dias_etapas','nc_obrigar_acoes_iniciais','ishikawa',
                        'doc_revisao','doc_restricao_obrigatoria','ind_dias_pendencia','ind_bsc','doc_prefixos',
                        'nc_verificadores','doc_aprovadores');
    foreach(array_keys(sgi_modulos_lista()) as $m) $permitidas[] = 'mod_'.$m;
    foreach((array)($b['cfg'] ?? array()) as $k => $v){
      if(!in_array($k, $permitidas, true)) continue;
      /* Quem verifica a eficácia e quem aprova documentos: só o gestor do
         SGI escolhe, senão quem cuida dos dados da empresa se põe na lista. */
      if(strpos($k, 'mod_') === 0){
        if(empty($me['admin_hub'])) sgi_erro('Só o administrador do SGI liga ou desliga módulos.');
        $v = $v === '0' || $v === 0 || $v === false ? '0' : '1';
      }
      if($k === 'doc_prefixos'){
        $lim = array(); $usados = array();
        foreach((array)$v as $tipo => $pre){
          if(!in_array((string)$tipo, sgi_doc_tipos($db), true)) continue;
          $pre = strtoupper(trim((string)$pre));
          if($pre === ''){ $lim[$tipo] = ''; continue; }
          if(!preg_match('/^[A-Z0-9][A-Z0-9._\-]{0,11}$/', $pre)) sgi_erro('Prefixo de "'.$tipo.'": use até 12 letras, números, ponto ou hífen.');
          $lim[$tipo] = $pre;
        }
        $todos = $lim + sgi_doc_prefixos($db);
        foreach($todos as $pre){
          if($pre !== '' && isset($usados[$pre])) sgi_erro('O prefixo '.$pre.' ficaria em dois tipos. Cada tipo precisa do seu.');
          $usados[$pre] = 1;
        }
        $v = json_encode($todos, JSON_UNESCAPED_UNICODE);
      } elseif(in_array($k, array('nc_verificadores','doc_aprovadores'), true)){
        /* Lista de pessoas (ids). Vazia: vale a regra antiga (gestor). */
        $ids = array();
        foreach(is_array($v) ? $v : explode(',', (string)$v) as $x){
          $x = sgi_usuario_valido($db, $x);
          if($x && !in_array($x, $ids, true)) $ids[] = $x;
        }
        if(count($ids) > 50) sgi_erro('No máximo 50 pessoas em cada lista.');
        $v = implode(',', $ids);
        /* Só o gestor do SGI muda quem valida; quem cuida dos dados da
           empresa salva o resto da tela sem mexer nas listas. */
        if($v !== (string)(sgi_cfg($db)[$k] ?? '') && $me['papel'] !== 'gestor' && empty($me['admin_hub']))
          sgi_erro('Só o gestor do SGI define quem verifica a eficácia e quem aprova documentos.');
      } else
      $v = mb_substr(trim((string)$v), 0, 300, 'UTF-8');
      if($k === 'ishikawa' && count(array_filter(explode('|', $v), 'strlen')) !== 6) sgi_erro('O Ishikawa precisa de 6 categorias.');
      if(in_array($k, array('nc_dias_etapas','ind_dias_pendencia'), true)) $v = (string)max(0, min(365, (int)$v));
      $chave = 'cfg_'.$k;
      if($db->valor("SELECT chave FROM sgi_config WHERE chave=?", array($chave)) !== null)
        $db->q("UPDATE sgi_config SET valor=? WHERE chave=?", array($v, $chave));
      else $db->q("INSERT INTO sgi_config (chave, valor) VALUES (?, ?)", array($chave, $v));
    }
    return array('cfg'=>sgi_cfg($db));
  }

  /* Cadastro de usuários do SGI. Usuário novo (ou com "nova senha"
     pedida) fica sem senha e cria a dele na tela de entrada. */
  case 'usuario_salvar': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $id = (int)($b['id'] ?? 0);
    /* Trocar e-mail ou login de quem tem mais acesso que eu daria a conta dele. */
    if($id && $id !== (int)$me['id']){
      $atA = $db->linha("SELECT papel, nivel_id FROM sgi_acessos WHERE usuario_id=?", array($id));
      sgi_cadastro_limite($db, $me, $id, (string)($atA['papel'] ?? ''), (int)($atA['nivel_id'] ?? 0), '');
    }
    $nome = sgi_txt($b, 'nome', 120, true, 'nome completo');
    $atual = $id ? $db->linha("SELECT * FROM sgi_usuarios WHERE id=?", array($id)) : null;
    if($id && !$atual) sgi_erro('Usuário não encontrado.');
    /* O usuário fica como foi digitado, com espaço e acento ("Andre Felipe").
       Para entrar, maiúsculas, acentos e espaço × ponto não importam. */
    $login = preg_replace('/\s+/u', ' ', trim((string)($b['usuario'] ?? '')));
    if(mb_strlen($login, 'UTF-8') < 3 || mb_strlen($login, 'UTF-8') > 60 || !preg_match('/^[\p{L}0-9 ._-]+$/u', $login) || strlen(sgi_login_normalizar($login)) < 3)
      sgi_erro('Usuário: de 3 a 60 caracteres, com letras, números, espaço, ponto ou hífen (ex.: Andre Felipe).');
    /* E-mail obrigatório no cadastro novo; quem veio do Hub sem e-mail pode
       ser editado e ganha o e-mail quando ele for informado. */
    $email = mb_strtolower(trim((string)($b['email'] ?? '')), 'UTF-8');
    if($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 160)) sgi_erro('E-mail inválido.');
    if($email === '' && (!$atual || !empty($atual['email']))) sgi_erro('Informe o e-mail.');
    $admin = !empty($b['admin']);
    if($admin && empty($me['admin_hub'])) sgi_erro('Só um administrador do SGI cria outro administrador.');
    if($atual && $atual['role'] === 'admin' && empty($me['admin_hub'])) sgi_erro('Só um administrador do SGI altera outro administrador.');
    if($atual && $id === (int)$me['id'] && $atual['role'] === 'admin') $admin = true;
    /* Usuário antigo desativado com o mesmo login volta a ser usado. */
    $outro = sgi_usuario_igual($db, $login, $id);
    if($outro && (int)$outro['ativo']) sgi_erro('Já existe alguém com o usuário "'.$login.'".');
    if($outro && !$id){ $id = (int)$outro['id']; $atual = $db->linha("SELECT * FROM sgi_usuarios WHERE id=?", array($id)); }
    elseif($outro) sgi_erro('O usuário "'.$login.'" pertence a uma conta desativada.');
    if($email !== '' && $db->valor("SELECT id FROM sgi_usuarios WHERE LOWER(email)=? AND id<>? AND ativo=1", array($email, $id))) sgi_erro('Já existe alguém com o e-mail '.$email.'.');
    $dados = array('name'=>$nome, 'username'=>$login, 'email'=>$email !== '' ? $email : null, 'role'=>$admin ? 'admin' : 'user', 'ativo'=>1);
    $emailNovo = $email !== '' && (!$atual || mb_strtolower((string)$atual['email'], 'UTF-8') !== $email);
    if($emailNovo) $dados += array('email_ok'=>null, 'email_token'=>null);
    $voltou = $atual && !(int)$atual['ativo'];
    if($atual){
      if($voltou){ $dados['senha_hash'] = password_hash(SGI_SENHA_INICIAL, PASSWORD_DEFAULT); $dados['trocar_senha'] = 1; $dados['senha_em'] = null; }
      $db->atualizar('sgi_usuarios', $dados, $id);
    } else {
      $id = $db->inserir('sgi_usuarios', $dados + array('senha_hash'=>password_hash(SGI_SENHA_INICIAL, PASSWORD_DEFAULT), 'trocar_senha'=>1, 'telefone'=>'', 'criado_em'=>sgi_agora()));
    }
    /* Boas-vindas: conta nova, reativada, ou que ganhou e-mail e ainda não criou a senha. */
    $bv = array(false, null);
    if($email !== '' && (!$atual || $voltou || ($emailNovo && sgi_conta_pendente($atual)))) $bv = sgi_boas_vindas($db, $id);
    $conf = $emailNovo && !$bv[0] ? sgi_email_conf_enviar($db, $id) : null;
    return array('id'=>$id, 'trocar'=>(bool)(int)$db->valor("SELECT trocar_senha FROM sgi_usuarios WHERE id=?", array($id)), 'email_conf'=>$conf ? $conf[1] : null, 'boas_vindas'=>$bv[1]);
  }

  /* "Resetar senha": volta para a de primeiro acesso (12345678) e a pessoa
     troca ao entrar. "Pedir troca" (troca=1) mantém a senha atual e só
     obriga a criar outra no próximo acesso. */
  case 'usuario_nova_senha': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $u = $db->linha("SELECT id, role FROM sgi_usuarios WHERE id=? AND ativo=1", array($id));
    if(!$u) sgi_erro('Usuário não encontrado.');
    if($id === (int)$me['id']) sgi_erro('Para a sua própria senha, use "Trocar minha senha".');
    if($u['role'] === 'admin' && empty($me['admin_hub'])) sgi_erro('Só um administrador do SGI pede nova senha para outro administrador.');
    /* Quem só cadastra pessoas não reseta a senha de quem tem mais acesso que ele. */
    $atA = $db->linha("SELECT papel, nivel_id FROM sgi_acessos WHERE usuario_id=?", array($id));
    sgi_cadastro_limite($db, $me, $id, (string)($atA['papel'] ?? ''), (int)($atA['nivel_id'] ?? 0), '');
    if(!empty($b['troca'])){ $db->q("UPDATE sgi_usuarios SET trocar_senha=1 WHERE id=?", array($id)); return array(); }
    /* Resetar: com e-mail, vai o link para criar a senha; sem e-mail, volta para 12345678. */
    $bv = sgi_boas_vindas($db, $id);
    if(!$bv[0] && $bv[1] === null) $db->q("UPDATE sgi_usuarios SET senha_hash=?, senha_em=NULL, trocar_senha=1, senha_token=NULL, senha_token_em=NULL WHERE id=?", array(password_hash(SGI_SENHA_INICIAL, PASSWORD_DEFAULT), $id));
    sgi_app_revogar($db, $id);
    return array('por_email'=>$bv[0], 'msg'=>$bv[1]);
  }


  /* Tira o acesso da pessoa ao SGI, sem apagar a conta (dá para devolver). */
  case 'pessoa_remover': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $id = (int)($b['usuario_id'] ?? 0);
    if($id === (int)$me['id']) sgi_erro('Você não pode remover o próprio acesso.');
    if($db->valor("SELECT role FROM sgi_usuarios WHERE id=?", array($id)) === 'admin') sgi_erro('Administrador do SGI sempre tem acesso.');
    $db->q("DELETE FROM sgi_acessos WHERE usuario_id=?", array($id));
    $db->q("UPDATE sgi_acessos SET superior_id=NULL WHERE superior_id=?", array($id));
    return array();
  }

  /* Apaga a conta da pessoa no SGI. Definitivo.
     Só administrador do SGI, nunca a própria conta nem a de outro admin.
     Ocorrências, ações e documentos que ela registrou continuam no SGI;
     onde aparecia o nome dela passa a aparecer só o número do usuário.
     Por isso a tela sugere "Remover do SGI" para o dia a dia. */
  case 'pessoa_excluir': {
    if(empty($me['admin_hub'])) sgi_erro('Só administradores do SGI podem excluir contas.');
    $id = (int)($b['usuario_id'] ?? 0);
    $u = $db->linha("SELECT id, username, name, role FROM sgi_usuarios WHERE id=?", array($id));
    if(!$u) sgi_erro('Pessoa não encontrada.');
    if($id === (int)$me['id']) sgi_erro('Você não pode excluir a própria conta.');
    if($u['role'] === 'admin') sgi_erro('Não é possível excluir outro administrador por aqui.');
    if(trim((string)($b['confirmar'] ?? '')) !== $u['username']) sgi_erro('Para confirmar, digite o usuário da pessoa ('.$u['username'].').');
    $db->q("DELETE FROM sgi_acessos WHERE usuario_id=?", array($id));
    $db->q("UPDATE sgi_acessos SET superior_id=NULL WHERE superior_id=?", array($id));
    $db->q("DELETE FROM sgi_usuarios WHERE id=?", array($id));
    error_log('[sgi] conta excluída: '.$u['username'].' por usuário '.$me['id']);
    return array();
  }

  /* Teste do e-mail (só administrador): mostra a configuração e a
     conversa com o servidor, para achar o motivo de não chegar. */
  case 'email_teste': {
    if(empty($me['admin_hub'])) sgi_erro('Só administrador do SGI.');
    $s = sgi_smtp();
    $para = mb_strtolower(trim((string)($b['para'] ?? '')), 'UTF-8') ?: (string)$db->valor("SELECT email FROM sgi_usuarios WHERE id=?", array((int)$me['id']));
    if(!filter_var($para, FILTER_VALIDATE_EMAIL)) sgi_erro('Informe para qual e-mail mandar o teste.');
    /* Uma mensagem por caixa de envio, cada uma direto pelo seu servidor. */
    if(!empty($b['caixas'])){
      $res = array();
      foreach(sgi_smtps() as $cx){
        $msg = 'Se você recebeu esta mensagem, a caixa '.$cx['usuario'].' do SGI está enviando normalmente.';
        $r = sgi_smtp_enviar($cx, $para, 'Teste da caixa '.$cx['usuario'].' (SGI Redentor)', $msg,
          '<p style="font-family:Segoe UI,Arial,sans-serif">'.htmlspecialchars($msg, ENT_QUOTES, 'UTF-8').'</p>', false, array());
        $res[] = array('caixa'=>$cx['usuario'], 'ok'=>(bool)$r[0], 'erro'=>$r[0] ? '' : strtok(sgi_trilha_segura((string)$r[1]), "\n"));
      }
      if(!$res) sgi_erro('Nenhuma caixa de envio configurada.');
      return array('para'=>$para, 'caixas'=>$res);
    }
    list($ok, $trilha) = sgi_mandar_email($para, 'Teste de envio do SGI Redentor', "Se você recebeu esta mensagem, o envio de e-mail do SGI está funcionando.",
      '<p style="font-family:Segoe UI,Arial,sans-serif">Se você recebeu esta mensagem, o envio de e-mail do SGI está funcionando.</p>', true);
    return array('config'=>array('host'=>$s['host'], 'porta'=>$s['porta'], 'usuario'=>$s['usuario'], 'senha_definida'=>$s['senha'] !== '', 'url'=>sgi_url_base()),
      'para'=>$para, 'enviado'=>$ok, 'trilha'=>sgi_trilha_segura($trilha));
  }

  /* Situação da fila de e-mails (só administrador): o que falhou e por quê. */
  case 'email_fila': {
    if(empty($me['admin_hub'])) sgi_erro('Só administrador do SGI.');
    if(!empty($b['tentar'])){
      $db->q("UPDATE sgi_email_fila SET status='pendente', tentativas=0 WHERE status='falhou'");
      sgi_email_fila_rodar($db, 0, true);
    }
    $cont = array();
    foreach($db->q("SELECT status, COUNT(*) n FROM sgi_email_fila GROUP BY status") as $c) $cont[$c['status']] = (int)$c['n'];
    return array('contagem'=>$cont, 'servidores'=>array_column(sgi_smtps(), 'usuario'),
      'problemas'=>$db->q("SELECT id, para, assunto, status, tentativas, erro, criado_em, proximo_em FROM sgi_email_fila
        WHERE status IN ('pendente','falhou') AND tentativas>0 ORDER BY id DESC LIMIT 30"));
  }

  /* ── Novidades do sistema ── */
  case 'novidades_lista': {
    $l = array();
    foreach($db->q("SELECT n.id, n.titulo, n.texto, n.empresas, n.modulo, n.em, n.emails, n.imagens, n.status, u.name por_nome FROM sgi_novidades n
                    LEFT JOIN sgi_usuarios u ON u.id=n.por ORDER BY n.em DESC, n.id DESC LIMIT 300") as $n){
      if(!sgi_novidade_ve($me, $n)) continue;
      $n['id'] = (int)$n['id']; $n['emails'] = (int)$n['emails']; $n['modulo'] = $n['modulo'] ?: 'geral';
      $n['empresas'] = $n['empresas'] ? array_map('intval', (array)json_decode($n['empresas'], true)) : array();
      $n['imagens'] = count(sgi_novidade_imagens($n));
      $n['rascunho'] = $n['status'] === 'rascunho'; unset($n['status']);
      $l[] = $n;
    }
    return array('novidades'=>$l, 'vista'=>(int)$db->valor("SELECT novidade_vista FROM sgi_usuarios WHERE id=?", array((int)$me['id'])),
      'pode'=>!empty($me['admin_hub']), 'modulos'=>sgi_novidade_modulos());
  }
  case 'novidade_vista': {
    $ult = (int)$db->valor("SELECT MAX(id) FROM sgi_novidades WHERE status IS NULL OR status<>'rascunho'");
    $db->q("UPDATE sgi_usuarios SET novidade_vista=? WHERE id=?", array($ult, (int)$me['id']));
    return array('vista'=>$ult);
  }
  case 'novidade_salvar': {
    if(empty($me['admin_hub'])) sgi_erro('Só o administrador do SGI publica novidades.');
    $tit = trim((string)($b['titulo'] ?? '')); $txt = trim((string)($b['texto'] ?? ''));
    if(mb_strlen($tit, 'UTF-8') < 3) sgi_erro('Escreva um título para a novidade.');
    if(mb_strlen($tit, 'UTF-8') > 150) sgi_erro('Título: no máximo 150 caracteres.');
    if($txt === '') sgi_erro('Escreva o texto da novidade.');
    if(mb_strlen($txt, 'UTF-8') > 5000) sgi_erro('Texto: no máximo 5000 caracteres.');
    $validas = array_map('intval', array_column($db->q("SELECT id FROM sgi_empresas"), 'id'));
    $empsB = $b['empresas'] ?? array();
    if(is_string($empsB)) $empsB = json_decode($empsB, true) ?: array();   /* vindo de formulário com imagens */
    $emps = array_values(array_intersect($validas, array_map('intval', (array)$empsB)));
    $imgs = sgi_novidade_guardar_imagens($arquivos['imagens'] ?? null);
    $rasc = !empty($b['rascunho']);
    $mod = (string)($b['modulo'] ?? 'geral');
    if(!isset(sgi_novidade_modulos()[$mod])) sgi_erro('Escolha o módulo da novidade.');
    $id = $db->inserir('sgi_novidades', array('titulo'=>$tit, 'texto'=>$txt, 'modulo'=>$mod, 'empresas'=>$emps ? json_encode($emps) : null,
      'por'=>(int)$me['id'], 'em'=>sgi_agora(), 'emails'=>0, 'imagens'=>$imgs ? json_encode($imgs, JSON_UNESCAPED_UNICODE) : null,
      'status'=>$rasc ? 'rascunho' : null));
    if($rasc) return array('id'=>$id, 'emails'=>0, 'rascunho'=>true);   /* rascunho: ninguém vê, nada sai */
    $n = !empty($b['email']) ? sgi_novidade_emails($db, $id) : 0;
    /* Quem publica já viu. */
    $db->q("UPDATE sgi_usuarios SET novidade_vista=? WHERE id=?", array($id, (int)$me['id']));
    return array('id'=>$id, 'emails'=>$n);
  }
  /* Rascunho: o administrador ajusta o título e o texto antes de publicar. */
  case 'novidade_editar': {
    if(empty($me['admin_hub'])) sgi_erro('Só o administrador do SGI edita novidades.');
    $n = $db->linha("SELECT * FROM sgi_novidades WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$n || $n['status'] !== 'rascunho') sgi_erro('Só dá para editar novidade em rascunho.');
    $tit = trim((string)($b['titulo'] ?? '')); $txt = trim((string)($b['texto'] ?? ''));
    if(mb_strlen($tit, 'UTF-8') < 3 || mb_strlen($tit, 'UTF-8') > 150) sgi_erro('Título: de 3 a 150 caracteres.');
    if($txt === '' || mb_strlen($txt, 'UTF-8') > 5000) sgi_erro('Texto: de 1 a 5000 caracteres.');
    $db->q("UPDATE sgi_novidades SET titulo=?, texto=? WHERE id=?", array($tit, $txt, (int)$n['id']));
    return array();
  }
  /* Publica o rascunho: vira uma novidade nova (número novo, para aparecer
     como não vista para todos) e, se pedido, sai por e-mail. */
  case 'novidade_publicar': {
    if(empty($me['admin_hub'])) sgi_erro('Só o administrador do SGI publica novidades.');
    $n = $db->linha("SELECT * FROM sgi_novidades WHERE id=?", array((int)($b['id'] ?? 0)));
    if(!$n || $n['status'] !== 'rascunho') sgi_erro('Esta novidade já foi publicada ou não existe.');
    $db->inicio();
    try {
      $id = $db->inserir('sgi_novidades', array('titulo'=>$n['titulo'], 'texto'=>$n['texto'], 'modulo'=>$n['modulo'], 'empresas'=>$n['empresas'],
        'por'=>(int)$me['id'], 'em'=>sgi_agora(), 'emails'=>0, 'imagens'=>$n['imagens'], 'status'=>null));
      $db->q("DELETE FROM sgi_novidades WHERE id=?", array((int)$n['id']));
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    $qtd = !empty($b['email']) ? sgi_novidade_emails($db, $id) : 0;
    $db->q("UPDATE sgi_usuarios SET novidade_vista=? WHERE id=?", array($id, (int)$me['id']));
    return array('id'=>$id, 'emails'=>$qtd);
  }
  case 'novidade_excluir': {
    if(empty($me['admin_hub'])) sgi_erro('Só o administrador do SGI exclui novidades.');
    $id = (int)($b['id'] ?? 0);
    $nx = $db->linha("SELECT imagens FROM sgi_novidades WHERE id=?", array($id));
    $db->q("DELETE FROM sgi_novidades WHERE id=?", array($id));
    if($nx) foreach(sgi_novidade_imagens($nx) as $im) sgi_novidade_apagar_img($im);
    return array();
  }

  /* Reenvia o link: a própria pessoa, ou quem cuida dos usuários. */
  case 'email_reenviar': {
    $id = (int)($b['id'] ?? 0) ?: (int)$me['id'];
    if($id !== (int)$me['id']) sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $ult = $db->valor("SELECT email_token_em FROM sgi_usuarios WHERE id=?", array($id));
    if($ult && strtotime($ult) > time() - 60) sgi_erro('Acabamos de enviar. Espere um minuto para pedir de novo.');
    list($ok, $msg) = sgi_email_conf_enviar($db, $id);
    if(!$ok) sgi_erro($msg);
    return array('msg'=>$msg);
  }

  /* Manda o link para todos os ativos com e-mail ainda não confirmado
     (pula quem recebeu na última hora). */
  case 'email_reenviar_pendentes': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $n = 0; $falha = '';
    foreach($db->q("SELECT id, email_token_em FROM sgi_usuarios WHERE ativo=1 AND email IS NOT NULL AND email<>'' AND email_ok IS NULL ORDER BY id LIMIT 300") as $u){
      if($u['email_token_em'] && strtotime($u['email_token_em']) > time() - 3600) continue;
      list($ok, $msg) = sgi_email_conf_enviar($db, $u['id']);
      if($ok) $n++; else { $falha = $msg; break; }
    }
    if(!$n && $falha) sgi_erro($falha);
    return array('n'=>$n, 'falha'=>$falha);
  }

  case 'acessos_lista': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $r = array();
    foreach($db->q("SELECT u.id, u.name, u.username, u.email, u.email_ok, u.role, u.ativo, u.senha_hash, u.trocar_senha, u.senha_em, a.papel, a.empresas, a.nivel_id, a.superior_id FROM sgi_usuarios u
                    LEFT JOIN sgi_acessos a ON a.usuario_id=u.id ORDER BY u.ativo DESC, u.name") as $u){
      $r[] = array('id'=>(int)$u['id'], 'ativo'=>(bool)(int)$u['ativo'], 'nome'=>$u['name'] ?: $u['username'], 'usuario'=>$u['username'], 'email'=>$u['email'], 'email_ok'=>!empty($u['email_ok']),
        'trocar'=>(bool)(int)$u['trocar_senha'], 'provisoria'=>(bool)(int)$u['trocar_senha'] && $u['senha_em'] === null,
        'admin_hub'=>$u['role'] === 'admin', 'papel'=>$u['role'] === 'admin' ? 'gestor' : $u['papel'],
        'nivel_id'=>$u['nivel_id'] ? (int)$u['nivel_id'] : null, 'superior_id'=>$u['superior_id'] ? (int)$u['superior_id'] : null,
        'empresas'=>array_map('intval', (array)json_decode($u['empresas'] ?: '[]', true)));
    }
    return array('usuarios'=>$r);
  }

  /* Janela "Cadastro de usuário": conta, nível, superior, empresas,
     status (permitir acesso / inativar) e senha numa gravação só.
     Senha em branco mantém a atual; usuário novo sem senha entra com a
     de primeiro acesso (12345678) e cria a dele. */
  case 'usuario_sugerir': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    return array('usuario'=>sgi_usuario_curto($db, (string)($b['nome'] ?? ''), (int)($b['id'] ?? 0)));
  }
  case 'usuario_cadastro': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $id = (int)($b['id'] ?? 0);
    $atual = $id ? $db->linha("SELECT * FROM sgi_usuarios WHERE id=?", array($id)) : null;
    if($id && !$atual) sgi_erro('Usuário não encontrado.');
    $nome = sgi_txt($b, 'nome', 120, true, 'nome');
    $email = mb_strtolower(trim((string)($b['email'] ?? '')), 'UTF-8');
    if($email === '' && (!$atual || !empty($atual['email']))) sgi_erro('Informe o e-mail.');
    if($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 160)) sgi_erro('E-mail inválido.');
    if($email !== '' && $db->valor("SELECT id FROM sgi_usuarios WHERE LOWER(email)=? AND id<>?", array($email, $id))) sgi_erro('Já existe alguém com o e-mail '.$email.'.');
    $ativo = !isset($b['ativo']) || !empty($b['ativo']);
    $nivel = trim((string)($b['nivel'] ?? ''));
    $adm = $nivel === 'adm';
    $nivel_id = 0; $papel = '';
    if($adm) $papel = 'gestor';
    elseif(preg_match('/^n:(\d+)$/', $nivel, $m)){
      $nivel_id = (int)$m[1];
      $nv = $db->linha("SELECT permissoes FROM sgi_niveis WHERE id=?", array($nivel_id));
      if(!$nv) sgi_erro('Nível de acesso não encontrado.');
      $papel = sgi_papel_de_perms(sgi_limpar_perms(json_decode($nv['permissoes'] ?: '[]', true))) ?: 'leitor';
    } elseif(in_array($nivel, array('gestor','membro','leitor'), true)) $papel = $nivel;
    else sgi_erro('Escolha o nível de acesso.');
    $eraAdm = $atual && $atual['role'] === 'admin';
    if(($adm || $eraAdm) && empty($me['admin_hub'])) sgi_erro('Só um administrador do SGI mexe no cadastro de um administrador.');
    if($atual && $id === (int)$me['id']){
      if(!$ativo) sgi_erro('Você não pode inativar a própria conta.');
      if($eraAdm && !$adm) sgi_erro('Você não pode tirar o seu próprio acesso de administrador.');
    }
    $sup = (int)($b['superior_id'] ?? 0);
    if($sup && !$db->valor("SELECT id FROM sgi_usuarios WHERE id=?", array($sup))) sgi_erro('Superior imediato não encontrado.');
    if($sup && $sup === $id) sgi_erro('A pessoa não pode ser superior dela mesma.');
    $s1 = (string)($b['senha'] ?? ''); $s2 = (string)($b['senha2'] ?? '');
    if($s1 !== '' || $s2 !== '') sgi_senha_valida($s1, $s2);
    sgi_cadastro_limite($db, $me, $id, $papel, $nivel_id, $s1 !== '');
    /* Empresas: com uma empresa só, ela vai sozinha. */
    $ativas = array_map('intval', array_column($db->q("SELECT id FROM sgi_empresas WHERE ativo=1"), 'id'));
    $emp = array_values(array_intersect(array_unique(array_map('intval', (array)($b['empresas'] ?? array()))), $ativas));
    if(!$emp && count($ativas) === 1) $emp = $ativas;
    if(!$emp && $atual) $emp = array_map('intval', (array)json_decode((string)$db->valor("SELECT empresas FROM sgi_acessos WHERE usuario_id=?", array($id)) ?: '[]', true));
    if($papel !== 'gestor' && !$emp) sgi_erro('Escolha pelo menos uma empresa para este usuário.');
    if($papel === 'gestor' && $adm) $emp = array();

    $db->inicio();
    try {
      $dados = array('name'=>$nome, 'email'=>$email !== '' ? $email : null, 'role'=>$adm ? 'admin' : 'user', 'ativo'=>$ativo ? 1 : 0);
      $emailNovo = $email !== '' && (!$atual || mb_strtolower((string)$atual['email'], 'UTF-8') !== $email);
      if($emailNovo) $dados += array('email_ok'=>null, 'email_token'=>null);
      if($s1 !== ''){ $dados['senha_hash'] = password_hash($s1, PASSWORD_DEFAULT); $dados['senha_em'] = sgi_agora(); $dados['trocar_senha'] = 0; }
      /* Usuário para entrar: o digitado ou, em branco, só o primeiro nome
         (sem repetir); a pessoa também entra pelo e-mail. */
      $digitado = trim((string)($b['usuario'] ?? ''));
      if($atual && $digitado !== '' && sgi_login_normalizar($digitado) !== sgi_login_normalizar($atual['username']))
        $dados['username'] = sgi_usuario_digitado($db, $digitado, $id);
      if($atual) $db->atualizar('sgi_usuarios', $dados, $id);
      else {
        $login = $digitado !== '' ? sgi_usuario_digitado($db, $digitado, 0) : sgi_usuario_curto($db, $nome);
        $dados += array('username'=>$login, 'telefone'=>'', 'criado_em'=>sgi_agora());
        if($s1 === '') $dados += array('senha_hash'=>password_hash(SGI_SENHA_INICIAL, PASSWORD_DEFAULT), 'trocar_senha'=>1);
        $id = $db->inserir('sgi_usuarios', $dados);
      }
      $db->q("DELETE FROM sgi_acessos WHERE usuario_id=?", array($id));
      $db->inserir('sgi_acessos', array('usuario_id'=>$id, 'papel'=>$papel, 'empresas'=>json_encode($emp),
        'nivel_id'=>$nivel_id ?: null, 'superior_id'=>$sup ?: null, 'atualizado_em'=>sgi_agora()));
      $db->fim();
    } catch(Exception $e){ $db->desfaz(); throw $e; }
    /* Boas-vindas: conta nova sem senha digitada pelo gestor, ou conta que
       ganhou e-mail e ainda não criou a senha. */
    $bv = array(false, null);
    if($ativo && $email !== '' && $s1 === '' && (!$atual || ($emailNovo && sgi_conta_pendente($atual)))) $bv = sgi_boas_vindas($db, $id);
    $u = $db->linha("SELECT username, trocar_senha FROM sgi_usuarios WHERE id=?", array($id));
    $conf = $emailNovo && $ativo && !$bv[0] ? sgi_email_conf_enviar($db, $id) : null;
    return array('id'=>$id, 'usuario'=>$u['username'], 'provisoria'=>(bool)(int)$u['trocar_senha'] && $s1 === '' && !$atual && !$bv[0],
      'email_conf'=>$conf ? $conf[1] : null, 'boas_vindas'=>$bv[1]);
  }

  case 'acesso_salvar': {
    sgi_exige_perm($me, 'geral.usuarios', 'gestor');
    $uid2 = (int)($b['usuario_id'] ?? 0);
    $u = $db->linha("SELECT id, role FROM sgi_usuarios WHERE id=?", array($uid2));
    if(!$u) sgi_erro('Usuário não encontrado.');
    /* Administrador do SGI é uma opção do nível de acesso: todos os
       usuários ficam na mesma linha, com nível, superior e empresas. */
    $eraAdm = $u['role'] === 'admin'; $adm = !empty($b['admin']);
    if($eraAdm !== $adm){
      if(empty($me['admin_hub'])) sgi_erro('Só um administrador do SGI dá ou tira o acesso de administrador.');
      if(!$adm && $uid2 === (int)$me['id']) sgi_erro('Você não pode tirar o seu próprio acesso de administrador.');
      $db->q("UPDATE sgi_usuarios SET role=? WHERE id=?", array($adm ? 'admin' : 'user', $uid2));
    }
    $papel = $adm ? 'gestor' : sgi_escolha($b, 'papel', array('gestor','membro','leitor',''), '');
    /* Com nível, o papel resumido sai das permissões do nível. */
    $nivel_id = $adm ? 0 : (int)($b['nivel_id'] ?? 0);
    if($nivel_id){
      $nv = $db->linha("SELECT permissoes FROM sgi_niveis WHERE id=?", array($nivel_id));
      if(!$nv) sgi_erro('Nível de acesso não encontrado.');
      $papel = sgi_papel_de_perms(sgi_limpar_perms(json_decode($nv['permissoes'] ?: '[]', true))) ?: 'leitor';
    }
    if($papel !== '' || $uid2 === (int)$me['id']) sgi_cadastro_limite($db, $me, $uid2, $papel, $nivel_id, false);
    elseif(empty($me['admin_hub']) && $me['papel'] !== 'gestor'){
      $at = $db->linha("SELECT papel, nivel_id FROM sgi_acessos WHERE usuario_id=?", array($uid2));
      if($at && array_diff(sgi_perms_acesso($db, $at['papel'], $at['nivel_id']), $me['perms'] ?? array()))
        sgi_erro('Esta pessoa tem acesso que você não tem. Só o gestor do SGI altera o cadastro dela.');
    }
    $sup = (int)($b['superior_id'] ?? 0);
    if($sup && !$db->valor("SELECT id FROM sgi_usuarios WHERE id=?", array($sup))) sgi_erro('Superior imediato não encontrado.');
    if($sup === $uid2) sgi_erro('A pessoa não pode ser superior dela mesma.');
    $db->q("DELETE FROM sgi_acessos WHERE usuario_id=?", array($uid2));
    if($papel !== ''){
      $emA = $db->valor("SELECT LOWER(email) FROM sgi_usuarios WHERE id=? AND ativo=0", array($uid2));
      if($emA && $db->valor("SELECT id FROM sgi_usuarios WHERE LOWER(email)=? AND id<>? AND ativo=1", array($emA, $uid2)))
        sgi_erro('Outra conta ativa já usa o e-mail '.$emA.'. Troque o e-mail de uma das duas antes de liberar o acesso.');
      $db->q("UPDATE sgi_usuarios SET ativo=1 WHERE id=?", array($uid2));
      $emp = array_values(array_unique(array_map('intval', (array)($b['empresas'] ?? array()))));
      if($papel !== 'gestor' && !$emp) sgi_erro('Escolha pelo menos uma empresa para este usuário.');
      if($adm) $emp = array();
      $db->inserir('sgi_acessos', array('usuario_id'=>$uid2, 'papel'=>$papel,
        'empresas'=>json_encode($emp), 'nivel_id'=>$nivel_id ?: null, 'superior_id'=>$sup ?: null,
        'atualizado_em'=>sgi_agora()));
    }
    return array();
  }

  }
  if(strpos($acao, 'reg_') === 0) return sgi_reg_executar($db, $me, $acao, $b, $arquivos);
  if(strpos($acao, 'chat_') === 0) return sgi_chat_executar($db, $me, $acao, $b);
  sgi_erro('Ação desconhecida: '.$acao);
}

function sgi_doc_carregar(SgiDb $db, $me, $id){
  $d = $db->linha("SELECT * FROM sgi_documentos WHERE id=?", array((int)$id));
  if(!$d) sgi_erro('Documento não encontrado.');
  if($d['empresa_id'] !== null) sgi_empresa_ok($me, $d['empresa_id']);
  if(!sgi_pode_perm_doc($me) && $d['status'] !== 'vigente' && !sgi_doc_envolvido($me, $d)) sgi_erro('Documento não disponível.');
  if(!sgi_doc_pode($me, $d, 'ver')) sgi_erro('Este documento tem acesso restrito.');
  return $d;
}

/* ── Fluxo e restrição de documentos ── */
function sgi_doc_ids($json){
  $l = is_array($json) ? $json : json_decode($json ?: '[]', true);
  return array_values(array_unique(array_filter(array_map('intval', (array)$l))));
}
function sgi_doc_envolvido($me, $d){
  $id = (int)$me['id'];
  return (int)($d['elaborador_id'] ?? 0) === $id || (int)($d['aprovador_id'] ?? 0) === $id
      || in_array($id, sgi_doc_ids($d['consensadores'] ?? null), true);
}
function sgi_pode_perm_doc($me){
  return empty($me['nivel_id']) ? sgi_nivel($me['papel']) >= 2 : sgi_pode($me, 'doc.substituir_arquivo');
}
function sgi_doc_prazo_etapa(SgiDb $db){
  return date('Y-m-d', strtotime('+'.max(1, (int)(sgi_cfg($db)['nc_dias_etapas'] ?: 7)).' days'));
}
/* Regras gravadas: {"ver":{todos,niveis,pessoas}, "imprimir":{...}, "baixar":{...}} */
function sgi_doc_acesso_ler($d){
  $a = is_array($d['acesso'] ?? null) ? $d['acesso'] : json_decode($d['acesso'] ?? '' ?: '{}', true);
  $r = array();
  foreach(array('ver','imprimir','baixar') as $k){
    $x = is_array($a[$k] ?? null) ? $a[$k] : array();
    $r[$k] = array('todos'=>!empty($x['todos']), 'niveis'=>sgi_doc_ids($x['niveis'] ?? array()), 'pessoas'=>sgi_doc_ids($x['pessoas'] ?? array()));
  }
  return $r;
}
function sgi_doc_acesso_limpo(SgiDb $db, $a){
  $r = sgi_doc_acesso_ler(array('acesso'=>is_array($a) ? $a : array()));
  $niveis = array_map('intval', array_column($db->q("SELECT id FROM sgi_niveis"), 'id'));
  $pessoas = array_map('intval', array_column($db->q("SELECT id FROM sgi_usuarios"), 'id'));
  foreach($r as $k => $x){
    $r[$k]['niveis'] = array_values(array_intersect($x['niveis'], $niveis));
    $r[$k]['pessoas'] = array_values(array_intersect($x['pessoas'], $pessoas));
  }
  return $r;
}
/* ver | imprimir | baixar. Documento sem restrição: todos com acesso ao
   módulo. Restrito: quem está na lista, quem participa do fluxo, quem
   cadastrou, o gestor do SGI e o administrador do Hub. Lista vazia de
   impressão ou download = ninguém além desses. */
/* Consultar, imprimir e baixar. Primeiro o nível de acesso da pessoa
   (Documentos internos/externos/registros, Imprimir cópia, Baixar o
   arquivo); depois, se o documento for restrito, a matriz dele. Gestor,
   administrador, quem cadastrou e quem participa do fluxo (elaborador,
   consensadores, aprovador) sempre podem: precisam do arquivo para revisar. */
function sgi_doc_ve_revisoes($me, $d){
  return $me['papel'] === 'gestor' || !empty($me['admin_hub']) || sgi_doc_envolvido($me, $d) || sgi_pode($me, 'doc.revisoes');
}
function sgi_doc_categoria_perm($d){
  $t = (string)($d['tipo'] ?? '');
  return $t === 'Documento externo' ? 'doc.externos' : ($t === 'Registro' ? 'doc.registros' : 'doc.internos');
}
function sgi_doc_pode($me, $d, $tipo){
  if(!empty($me['admin_hub']) || $me['papel'] === 'gestor' || sgi_doc_envolvido($me, $d) || (int)($d['criado_por'] ?? 0) === (int)$me['id']) return true;
  if(!sgi_pode($me, sgi_doc_categoria_perm($d))) return false;
  if($tipo === 'imprimir' && !sgi_pode($me, 'doc.imprimir_controlada') && !sgi_pode($me, 'doc.imprimir_nao_controlada')) return false;
  if($tipo === 'baixar' && !sgi_pode($me, 'doc.baixar')) return false;
  if(!(int)($d['restrito'] ?? 0)) return true;
  $regras = sgi_doc_acesso_ler($d);
  foreach($tipo === 'ver' ? array('ver') : array('ver', $tipo) as $k){
    $r = $regras[$k];
    $ok = $r['todos'] || in_array((int)$me['id'], $r['pessoas'], true)
       || (!empty($me['nivel_id']) && in_array((int)$me['nivel_id'], $r['niveis'], true));
    if(!$ok) return false;
  }
  return true;
}
/* O que o documento espera de mim agora (texto curto) ou null. */
/* Documentos parados com a pessoa: elaborar, dar consenso ou aprovar
   (com prazo da etapa) e ler e dar ciência. */
function sgi_doc_pendencias_minhas(SgiDb $db, $me){
  if(empty($me['empresas'])) return array(array(), array());
  list($inMe, $pinMe) = sgi_in($me['empresas']);
  $ciencia = $db->q("SELECT d.*,
      (SELECT MAX(v.decidido_em) FROM sgi_doc_versoes v WHERE v.documento_id=d.id AND v.versao=d.versao_vigente) publicado_em
    FROM sgi_documentos d
    WHERE d.status='vigente' AND d.exige_ciencia=1 AND (d.empresa_id IS NULL OR d.empresa_id IN $inMe)
    AND NOT EXISTS (SELECT 1 FROM sgi_doc_ciencias c WHERE c.documento_id=d.id AND c.versao=d.versao_vigente AND c.usuario_id=?)
    ORDER BY d.codigo LIMIT 200", array_merge($pinMe, array($me['id'])));
  $ciencia = array_slice(array_values(array_filter($ciencia, function($d) use ($me){ return sgi_doc_pode($me, $d, 'ver'); })), 0, 50);
  foreach($ciencia as &$c){
    $c = array_intersect_key($c, array_flip(array('id','codigo','titulo','versao_vigente','ciencia_dias','publicado_em')));
    $c['prazo'] = $c['ciencia_dias'] && $c['publicado_em'] ? date('Y-m-d', strtotime(substr($c['publicado_em'], 0, 10).' +'.(int)$c['ciencia_dias'].' days')) : null;
    unset($c['publicado_em']);
  }
  unset($c);
  $aprovar = array();
  foreach($db->q("SELECT d.*, v.id vid, v.versao vnum FROM sgi_documentos d
      LEFT JOIN sgi_doc_versoes v ON v.documento_id=d.id AND v.status='pendente'
      WHERE (d.empresa_id IS NULL OR d.empresa_id IN $inMe) AND d.status<>'obsoleto' AND (d.etapa IS NOT NULL OR v.id IS NOT NULL)
      ORDER BY (d.etapa_prazo IS NULL), d.etapa_prazo, d.codigo", $pinMe) as $d){
    $acao = sgi_doc_minha_vez($db, $me, $d, $d['vid'] ? (int)$d['vid'] : 0);
    if(!$acao) continue;
    $it = array('id'=>(int)$d['id'], 'codigo'=>$d['codigo'], 'titulo'=>$d['titulo'],
      'versao'=>$d['vnum'], 'acao'=>$acao, 'prazo'=>$d['etapa_prazo']);
    /* Elaborar de novo depois de devolvida: cada volta é uma tarefa nova
       (o aviso por e-mail sai de novo) e leva o motivo da devolução. */
    if($acao === 'Elaborar'){
      $it['ciclo'] = (int)$db->valor("SELECT COUNT(*) FROM sgi_doc_versoes WHERE documento_id=?", array((int)$d['id']));
      $ult = $db->linha("SELECT status, parecer FROM sgi_doc_versoes WHERE documento_id=? ORDER BY id DESC LIMIT 1", array((int)$d['id']));
      if($ult && $ult['status'] === 'reprovada') $it['devolvida'] = (string)$ult['parecer'];
    }
    $aprovar[] = $it;
  }
  /* Pedido de revisão: perto da data (30 dias), o responsável decide se
     revalida sem mudar nada ou abre uma revisão nova. */
  foreach(sgi_doc_revisar_lista($db, $inMe, $pinMe) as $d){
    if(!sgi_doc_resp_revisao_ok($me, $d, false)) continue;
    $aprovar[] = array('id'=>(int)$d['id'], 'codigo'=>$d['codigo'], 'titulo'=>$d['titulo'], 'versao'=>$d['versao_vigente'],
      'acao'=>'Revisar ou revalidar', 'prazo'=>$d['revisar_em']);
  }
  /* Cópias controladas: depois de uma revisão nova, quem cuida da cópia
     troca a do setor e recolhe a antiga. */
  foreach(sgi_doc_copias_velhas($db, $inMe, $pinMe) as $x){
    if((int)$x['resp'] !== (int)$me['id'] && !(!$x['resp'] && $me['papel'] === 'gestor')) continue;
    $aprovar[] = array('id'=>(int)$x['documento_id'], 'codigo'=>$x['codigo'], 'titulo'=>$x['titulo'], 'versao'=>$x['versao_vigente'],
      'acao'=>'Trocar cópia: '.$x['setor'], 'prazo'=>null, 'chave_extra'=>'copia'.$x['id'].'v'.$x['versao_vigente']);
  }
  return array($aprovar, $ciencia);
}
function sgi_doc_revisar_lista(SgiDb $db, $in, $pin){
  return $db->q("SELECT d.* FROM sgi_documentos d WHERE (d.empresa_id IS NULL OR d.empresa_id IN $in) AND d.status='vigente'
    AND d.etapa IS NULL AND d.revisar_em IS NOT NULL AND d.revisar_em <= ?
    AND NOT EXISTS (SELECT 1 FROM sgi_doc_versoes v WHERE v.documento_id=d.id AND v.status='pendente')
    ORDER BY d.revisar_em, d.codigo LIMIT 200", array_merge($pin, array(date('Y-m-d', strtotime('+30 days')))));
}
/* Quem responde pela revisão periódica: o elaborador; sem ele, o
   aprovador; sem os dois, o gestor do SGI. */
function sgi_doc_resp_revisao($d){
  return (int)($d['elaborador_id'] ?: ($d['aprovador_id'] ?: 0));
}
function sgi_doc_resp_revisao_ok($me, $d, $gestorPode = true){
  $r = sgi_doc_resp_revisao($d);
  if($r) return $r === (int)$me['id'] || ($gestorPode && ($me['papel'] === 'gestor' || !empty($me['admin_hub'])));
  return $me['papel'] === 'gestor' || !empty($me['admin_hub']);
}
function sgi_doc_copias_velhas(SgiDb $db, $in, $pin){
  return $db->q("SELECT c.*, d.codigo, d.titulo, d.versao_vigente, COALESCE(c.responsavel_id, d.elaborador_id) resp FROM sgi_doc_copias c
    JOIN sgi_documentos d ON d.id=c.documento_id
    WHERE (d.empresa_id IS NULL OR d.empresa_id IN $in) AND d.status='vigente' AND d.versao_vigente IS NOT NULL
    AND (c.versao IS NULL OR c.versao < d.versao_vigente) ORDER BY d.codigo, c.setor LIMIT 300", $pin);
}

/* ══════════════ FILA DE E-MAILS ══════════════
   Todo aviso entra numa fila antes de sair. Se o servidor principal
   falhar, tenta o reserva; se os dois falharem, o e-mail fica na fila e
   é tentado de novo (2 min, 10 min, 30 min, 1 h, 3 h, depois a cada 6 h)
   por até 3 dias. O que não sair fica como "falhou", com o motivo. */
define('SGI_FILA_ESPERA', '2,10,30,60,180,360,360,360,360,360,360,360,360,360');
function sgi_email_fila_add(SgiDb $db, $para, $assunto, $texto, $html, $anexos = array(), $canal = '', $ja = true){
  $id = $db->inserir('sgi_email_fila', array('para'=>$para, 'assunto'=>mb_substr($assunto, 0, 250, 'UTF-8'), 'texto'=>$texto, 'html'=>$html,
    'anexos'=>$anexos ? json_encode($anexos, JSON_UNESCAPED_UNICODE) : null, 'status'=>'pendente', 'tentativas'=>0,
    'criado_em'=>sgi_agora(), 'proximo_em'=>sgi_agora(), 'canal'=>$canal !== '' ? $canal : null));
  /* $ja=false: envio em massa, sai aos poucos (40 por rodada da fila). */
  if($ja) sgi_email_fila_rodar($db, $id);
  return $id;
}
function sgi_email_fila_rodar(SgiDb $db, $so = 0, $ja = false){
  $agora = sgi_agora(); $esp = explode(',', SGI_FILA_ESPERA);
  /* Quem travou e caiu no meio (servidor reiniciou) volta para a fila. */
  $db->q("UPDATE sgi_email_fila SET status='pendente', trava=NULL WHERE status='enviando' AND proximo_em < ?", array(date('Y-m-d H:i:s', time() - 600)));
  $r = array('enviados'=>0, 'falhas'=>0);
  $l = $so ? $db->q("SELECT id FROM sgi_email_fila WHERE id=? AND status='pendente'", array((int)$so))
           : $db->q("SELECT id FROM sgi_email_fila WHERE status='pendente'".($ja ? '' : " AND proximo_em <= ?")." ORDER BY id LIMIT 40", $ja ? array() : array($agora));
  foreach($l as $x){
    /* Trava a linha: dois pedidos ao mesmo tempo não mandam o mesmo e-mail duas vezes. */
    $tv = bin2hex(random_bytes(8));
    $db->q("UPDATE sgi_email_fila SET status='enviando', trava=?, proximo_em=? WHERE id=? AND status='pendente'", array($tv, sgi_agora(), (int)$x['id']));
    $e = $db->linha("SELECT * FROM sgi_email_fila WHERE id=? AND trava=?", array((int)$x['id'], $tv));
    if(!$e) continue;
    $res = sgi_mandar_email($e['para'], $e['assunto'], (string)$e['texto'], (string)$e['html'], false, $e['anexos'] ? (array)json_decode($e['anexos'], true) : array(), (string)($e['canal'] ?? ''));
    $t = (int)$e['tentativas'] + 1;
    if($res[0]){
      $db->q("UPDATE sgi_email_fila SET status='enviado', tentativas=?, via=?, enviado_em=?, erro=NULL, trava=NULL WHERE id=?", array($t, $res[2] ?? '', sgi_agora(), (int)$e['id']));
      $r['enviados']++;
    } else {
      $fim = $t > count($esp);
      $db->q("UPDATE sgi_email_fila SET status=?, tentativas=?, erro=?, proximo_em=?, trava=NULL WHERE id=?",
        array($fim ? 'falhou' : 'pendente', $t, mb_substr((string)$res[1], 0, 2000, 'UTF-8'), date('Y-m-d H:i:s', time() + 60 * (int)$esp[min($t - 1, count($esp) - 1)]), (int)$e['id']));
      error_log('[sgi] fila de e-mail #'.$e['id'].' para '.$e['para'].' falhou (tentativa '.$t.'): '.strtok((string)$res[1], "\n"));
      $r['falhas']++;
    }
  }
  /* Limpa o que já saiu há mais de 60 dias. */
  if(mt_rand(1, 50) === 1){
    $db->q("DELETE FROM sgi_email_fila WHERE status='enviado' AND enviado_em < ?", array(date('Y-m-d H:i:s', time() - 86400 * 60)));
    $db->q("DELETE FROM sgi_email_fila WHERE status='falhou' AND criado_em < ?", array(date('Y-m-d H:i:s', time() - 86400 * 90)));
  }
  return $r;
}

/* ══════════════ NOVIDADES DO SISTEMA ══════════════
   Sem empresa marcada: todos veem. Com empresas: só quem tem acesso a
   pelo menos uma delas. O e-mail vai só para quem confirmou o e-mail. */
function sgi_novidade_ve($me, $n){
  if(($n['status'] ?? '') === 'rascunho' && empty($me['admin_hub'])) return false;
  $mod = (string)($n['modulo'] ?? '');
  if($mod !== '' && $mod !== 'geral' && empty($me['admin_hub']) && !sgi_pode_modulo($me, $mod)) return false;
  $emps = $n['empresas'] ? array_map('intval', (array)json_decode($n['empresas'], true)) : array();
  return !$emps || !empty($me['admin_hub']) || (bool)array_intersect($emps, (array)$me['empresas']);
}
/* Imagens guardadas de uma novidade (linha do banco). */
function sgi_novidade_imagens($n){
  $l = json_decode((string)($n['imagens'] ?? ''), true);
  return is_array($l) ? array_values(array_filter($l, function($x){ return is_array($x) && !empty($x['arquivo']); })) : array();
}
/* Imagem leve para a tela: reduz a largura e grava em WebP (ou JPEG, se o
   PHP não tiver WebP). Devolve [arquivo, mime] ou null. O servidor entrega
   arquivos devagar (~100 KB/s), e os prints em PNG de 100 a 450 KB faziam
   cada novidade demorar segundos para aparecer. */
function sgi_img_leve($origem, $largura, $qualidade){
  if(!function_exists('imagecreatefromstring')) return null;
  $bin = @file_get_contents($origem);
  if($bin === false) return null;
  $im = @imagecreatefromstring($bin);
  if(!$im) return null;
  $w = imagesx($im); $h = imagesy($im);
  $nw = min($w, $largura); $nh = max(1, (int)round($h * $nw / $w));
  /* Fundo branco: print com transparência fica igual na tela e no JPEG. */
  $n = imagecreatetruecolor($nw, $nh);
  imagefill($n, 0, 0, imagecolorallocate($n, 255, 255, 255));
  imagecopyresampled($n, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
  imagedestroy($im);
  $webp = function_exists('imagewebp');
  $nome = bin2hex(random_bytes(16)).($webp ? '.webp' : '.jpg');
  $dest = sgi_pasta().'/'.$nome;
  $ok = $webp ? @imagewebp($n, $dest, $qualidade) : @imagejpeg($n, $dest, $qualidade);
  imagedestroy($n);
  if(!$ok || !is_file($dest) || !filesize($dest)){ @unlink($dest); return null; }
  return array($nome, $webp ? 'image/webp' : 'image/jpeg');
}
/* Versões leves dos prints de uma novidade: 'mini' (até 1100 px, a que
   aparece no texto) e 'grande' (até 1800 px, ao clicar). O 'arquivo'
   original fica para o e-mail, porque o Outlook não mostra WebP. */
function sgi_novidade_imgs_leves($imgs){
  foreach($imgs as &$im){
    if(!empty($im['mini']) || ($im['mime'] ?? '') === 'image/gif') continue;
    $orig = sgi_pasta().'/'.basename((string)$im['arquivo']);
    if(!is_file($orig) || filesize($orig) < 30 * 1024) continue;   /* já é leve */
    $m = sgi_img_leve($orig, 1100, 80);
    if(!$m) continue;
    /* Só vale a pena se ficou menor (imagem já pequena fica como está). */
    if(filesize(sgi_pasta().'/'.$m[0]) >= filesize($orig)){ @unlink(sgi_pasta().'/'.$m[0]); continue; }
    $g = sgi_img_leve($orig, 1800, 82);
    if($g && filesize(sgi_pasta().'/'.$g[0]) < filesize($orig)){ $im['grande'] = $g[0]; $im['grande_mime'] = $g[1]; }
    elseif($g) @unlink(sgi_pasta().'/'.$g[0]);
    $im['mini'] = $m[0]; $im['mini_mime'] = $m[1];
  }
  unset($im);
  return $imgs;
}
/* Apaga o print e as versões leves dele. */
function sgi_novidade_apagar_img($im){
  foreach(array('arquivo', 'mini', 'grande') as $k) if(!empty($im[$k])) @unlink(sgi_pasta().'/'.basename((string)$im[$k]));
}
/* Recebe até 4 imagens (PNG, JPG, WEBP ou GIF, até 5 MB cada). */
function sgi_novidade_guardar_imagens($f){
  if(!$f || !isset($f['name'])) return array();
  $lista = array();
  if(is_array($f['name'])){
    foreach($f['name'] as $i=>$nm) if(($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)
      $lista[] = array('name'=>$nm, 'tmp_name'=>$f['tmp_name'][$i], 'error'=>$f['error'][$i], 'size'=>$f['size'][$i]);
  } elseif(($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) $lista[] = $f;
  if(count($lista) > 4) sgi_erro('No máximo 4 imagens por novidade.');
  $out = array();
  foreach($lista as $x){
    $ext = strtolower(pathinfo((string)$x['name'], PATHINFO_EXTENSION));
    if(!in_array($ext, array('png','jpg','jpeg','webp','gif'), true)) sgi_erro('Imagem da novidade: use PNG, JPG, WEBP ou GIF.');
    if((int)$x['size'] > 5 * 1024 * 1024) sgi_erro('Imagem da novidade: no máximo 5 MB cada.');
    if(($x['error'] ?? 0) === UPLOAD_ERR_OK && !@getimagesize($x['tmp_name'])) sgi_erro('Um dos arquivos não é uma imagem válida.');
    $g = sgi_guardar_arquivo($x);
    if(strpos((string)$g['mime'], 'image/') !== 0){ @unlink(sgi_pasta().'/'.$g['arquivo']); sgi_erro('Um dos arquivos não é uma imagem válida.'); }
    $out[] = array('arquivo'=>$g['arquivo'], 'nome'=>$g['nome_original'], 'mime'=>$g['mime']);
  }
  return sgi_novidade_imgs_leves($out);
}
/* Novidade das melhorias de 16/12/2026: entra como rascunho, com os prints
   (img/novidades), para o administrador conferir e publicar. */
function sgi_novidade_rascunho_20261216(SgiDb $db){
  $imgs = array();
  foreach(array('2026-12-16-1-email.png'=>'Aviso por e-mail.png', '2026-12-16-2-leitura-travada.png'=>'Antes de ler até o fim.png',
                '2026-12-16-3-leitura-liberada.png'=>'Depois de ler até o fim.png', '2026-12-16-4-etapas.png'=>'Etapas do documento.png') as $orig=>$nome){
    $de = __DIR__.'/img/novidades/'.$orig;
    if(!is_file($de)) continue;
    $g = bin2hex(random_bytes(16)).'.png';
    if(@copy($de, sgi_pasta().'/'.$g)) $imgs[] = array('arquivo'=>$g, 'nome'=>$nome, 'mime'=>'image/png');
  }
  $texto = <<<'TXT'
O módulo de Documentos recebeu melhorias para deixar o fluxo de elaboração, consenso, aprovação e ciência mais claro e mais seguro.

AVISOS POR E-MAIL
• Quando uma revisão é devolvida no consenso ou na aprovação, o elaborador recebe um e-mail na hora, com o motivo da devolução.
• Quando o aprovador publica um documento, todos que têm acesso a ele recebem o aviso para ler. Se o documento exige ciência, o e-mail já pede a confirmação de leitura.
• Cada aviso chega como um e-mail separado, com a tarefa e o código do documento no assunto. Os e-mails não se misturam mais numa conversa só.
[imagem 1]

LEITURA ATÉ O FIM
• Os botões "Estou de acordo", "Aprovar e publicar" e "Li e estou ciente" só liberam depois que o documento é rolado até a última página. Assim, quem concorda, aprova ou dá ciência passou pelo documento inteiro.
• Antes de chegar ao fim, o botão fica apagado e aparece o aviso "Role o documento até o fim":
[imagem 2]
• Chegando ao fim, aparece "Você leu o documento até o fim" e o botão libera:
[imagem 3]
• "Devolver ao elaborador" continua liberado a qualquer momento. Quando o arquivo não abre na tela, basta baixar, ler e marcar "Li o documento inteiro".

ETAPAS DO DOCUMENTO
• As etapas (Cadastro, Elaboração, Consenso, Aprovação e Publicação) ficam verdes com um check quando concluídas, e a linha verde mostra até onde o processo chegou. A etapa atual aparece em azul.
[imagem 4]

TELAS MAIS SUAVES
• Janelas, menus e avisos agora abrem e fecham com transição suave em todo o sistema.

IMPORTANTE
Os avisos por e-mail só chegam para quem confirmou o e-mail no SGI. Quem não recebe os avisos deve procurar o administrador do SGI para conferir o cadastro.
TXT;
  $db->inserir('sgi_novidades', array('titulo'=>'Documentos: avisos por e-mail, leitura completa e etapas mais claras', 'texto'=>$texto,
    'modulo'=>'geral', 'empresas'=>null, 'por'=>null, 'em'=>sgi_agora(), 'emails'=>0,
    'imagens'=>$imgs ? json_encode($imgs, JSON_UNESCAPED_UNICODE) : null, 'status'=>'rascunho'));
}
/* Copia os prints de img/novidades para a pasta do SGI: [{arquivo, nome, mime}]. */
function sgi_novidade_copiar_prints($lista){
  $imgs = array();
  foreach($lista as $orig=>$nome){
    $de = __DIR__.'/img/novidades/'.$orig;
    if(!is_file($de)) continue;
    $g = bin2hex(random_bytes(16)).'.png';
    if(@copy($de, sgi_pasta().'/'.$g)) $imgs[] = array('arquivo'=>$g, 'nome'=>$nome, 'mime'=>'image/png');
  }
  return sgi_novidade_imgs_leves($imgs);
}
function sgi_novidades_20261221(){
  return array(
    array('doc', 'Documentos: revisão periódica, prazo de leitura e cópias controladas', <<<'TXT'
Os documentos ganharam o pedido de revisão periódica, prazo para a ciência de leitura e o controle das cópias impressas.

REVISÃO PERIÓDICA
• 30 dias antes da data de revisão, quem responde pelo documento recebe a pendência "Revisão periódica".
• No documento aparecem dois botões: "Revalidar sem alteração", quando ele continua valendo como está, e "Abrir revisão nova", quando precisa mudar. A revisão nova segue o fluxo de sempre (elaboração, consenso e aprovação).
[imagem 1]

PRAZO PARA LER
• No cadastro, junto de "Exigir ciência de leitura", há o campo "Prazo para ler (dias após publicar)". A ciência atrasada aparece como vencida.

CÓPIAS CONTROLADAS
• Cada documento pode registrar onde há cópia impressa: setor, quantidade e quem troca a cópia.
• Quando sai uma revisão nova, quem cuida da cópia recebe a pendência de trocar e marca "Troquei e recolhi a antiga".
[imagem 2]

VISUALIZAÇÃO
• O arquivo abre com zoom e busca de palavras dentro do PDF.
• Planilhas viram PDF para leitura e também podem ser vistas como planilha ("Ver como planilha").
[imagem 3]
TXT
    , array('2026-12-21-doc-1-revisao.png'=>'Revisão periódica.png', '2026-12-21-doc-2-copias.png'=>'Cópias controladas.png',
      '2026-12-21-doc-3-visualizador.png'=>'Visualizador com busca.png')),
    array('pasta', 'Registros: pastas com prazo de guarda', <<<'TXT'
Novo módulo Registros, para os registros do dia a dia (checklists, fichas, formulários preenchidos).

• Cada pasta tem o formulário de origem, o tempo de guarda em anos, onde fica o original, o responsável e o que fazer depois do prazo (fragmentar, reciclar, mandar ao arquivo morto ou apagar o arquivo digital).
[imagem 1]
• Em cada pasta, "Incluir registro" guarda a data, a identificação, a descrição e, se quiser, o arquivo digitalizado.
• A data "Conferir a pasta em" gera a pendência para o responsável.
[imagem 2]
TXT
    , array('2026-12-21-pasta-1-dados.png'=>'Pasta de registros.png', '2026-12-21-pasta-2-registros.png'=>'Registros da pasta.png')),
    array('nc', 'Não conformidades: plano 5W2H e adiar a verificação', <<<'TXT'
O plano de ação e a verificação de eficácia ficaram mais completos.

PLANO DE AÇÃO 5W2H
• Além do que fazer, quem e quando, cada ação pode ter onde, por quê, como e quanto custa.
[imagem 1]

QUEM VERIFICA A EFICÁCIA
• Ao enviar para verificação, escolhe-se quem vai verificar. Só essa pessoa (ou o gestor) encerra a NC.
• "Adiar verificação" muda a data com o motivo do adiamento e pode passar a verificação para outra pessoa.
[imagem 2]

ACESSO
• Quem tem "Acesso total NC" no nível cuida de todas as NC das empresas dele, como o gestor faz.
• Editar a ocorrência pede a permissão de análise de NC.
TXT
    , array('2026-12-21-nc-1-5w2h.png'=>'Plano de ação 5W2H.png', '2026-12-21-nc-2-adiar.png'=>'Adiar verificação.png')),
    array('geral', 'Níveis de acesso: baixar arquivo e cadastro de usuários', <<<'TXT'
Os documentos agora seguem exatamente o nível de acesso de cada pessoa.

• Permissão nova "Baixar o arquivo": sem ela, a pessoa vê o documento na tela, mas não baixa.
[imagem 1]
• Consultar internos, externos e registros, imprimir e ver revisões anteriores também seguem o nível.
• "Ver pendências dos outros" passou a valer também em NC, documentos e indicadores.
• Quem cadastra usuários sem ser gestor do SGI só dá níveis com permissões que ele também tem, não muda o próprio nível e não mexe em quem tem mais acesso. Para senha esquecida, a pessoa usa o "Esqueci minha senha".
TXT
    , array('2026-12-21-niveis-1-baixar.png'=>'Níveis de acesso.png')),
  );
}
/* Rascunhos de 21/12/2026, com os prints de img/novidades. $pular: títulos
   que já existem publicados. */
function sgi_novidade_rascunho_20261221(SgiDb $db, $pular = array()){
  foreach(sgi_novidades_20261221() as $x){
    if(in_array($x[1], $pular, true)) continue;
    $imgs = sgi_novidade_copiar_prints($x[3]);
    $db->inserir('sgi_novidades', array('titulo'=>$x[1], 'texto'=>$x[2], 'modulo'=>$x[0], 'empresas'=>null,
      'por'=>null, 'em'=>sgi_agora(), 'emails'=>0, 'imagens'=>$imgs ? json_encode($imgs, JSON_UNESCAPED_UNICODE) : null, 'status'=>'rascunho'));
  }
}
function sgi_novidade_rascunho_nc_20261218b(SgiDb $db){
  $imgs = sgi_novidade_copiar_prints(array('2026-12-18-nc-9-tentativa.png'=>'Nova tentativa e reincidência.png',
    '2026-12-18-nc-10-espinha.png'=>'Ishikawa em espinha de peixe.png', '2026-12-18-nc-11-tentativa-anterior.png'=>'Tentativa anterior.png',
    '2026-12-18-nc-12-painel.png'=>'Indicadores das NCs.png', '2026-12-18-nc-13-painel-causas.png'=>'Causas, processos e reincidências.png'));
  $texto = <<<'TXT'
O módulo de Não conformidades ganhou quatro melhorias: nova tentativa quando a verificação dá ineficaz, Ishikawa (6M) em espinha de peixe, alerta de reincidência e um painel de indicadores.

INEFICAZ ABRE UMA NOVA TENTATIVA
• Quando a verificação de eficácia dá "ineficaz", a não conformidade volta para a análise de causa como 2ª tentativa. O quadro "Agora" explica o que aconteceu e o que fazer.
• A causa raiz precisa ser marcada de novo (a análise anterior continua preenchida, para revisar) e o plano de ação novo começa vazio. As ações antigas não contam para a nova verificação.
• O responsável pela não conformidade recebe um e-mail avisando que precisa refazer a análise.
[imagem 1]
• Tudo o que foi feito antes fica guardado no quadro "Tentativa anterior": o que foi visto na verificação, por quem e quando, a causa raiz, a análise e o plano executado com as evidências.
[imagem 3]

ISHIKAWA (6M) EM ESPINHA DE PEIXE
• Na análise de causa, cada não conformidade usa um método: 5 porquês ou Ishikawa (6M). O 5 porquês continua como estava.
• O Ishikawa agora aparece como espinha de peixe: Método, Máquina e Mão de obra em cima, Material, Meio ambiente e Medição embaixo, todos apontando para o problema.
• Depois de anotar as causas possíveis, basta tocar em "É a causa raiz" na categoria certa: a causa raiz é preenchida sozinha e a categoria fica marcada em verde. Se a causa for outra, toque em "Digitar outra causa".
• A categoria da causa raiz alimenta o painel de indicadores.
[imagem 2]

ALERTA DE REINCIDÊNCIA
• Ao abrir uma não conformidade, aparece a faixa amarela "Possível reincidência" quando já houve outra parecida na mesma empresa nos 12 meses anteriores, com a causa raiz e o resultado da eficácia da anterior.
• A comparação entende o mesmo problema escrito de outro jeito e ignora o número do carro: "pneu careca no carro 1250" e "no carro 1288" contam como o mesmo problema.

PAINEL DE INDICADORES DAS NÃO CONFORMIDADES
• Nova aba "Indicadores" no módulo de Não conformidades, com período de 3, 6 ou 12 meses ou 2 anos, por tipo de ocorrência e pela empresa escolhida no alto da tela.
• No topo: em andamento, com prazo vencido, abertas e encerradas no período, tempo médio até encerrar, eficácia das ações e reincidências.
• Gráfico de abertas × encerradas por mês.
[imagem 4]
• Também mostra as não conformidades por fase, onde estão as causas (6M, das análises por Ishikawa), por processo e por origem, as ações vencidas por pessoa e a lista das reincidências, com acesso direto a cada uma.
[imagem 5]

IMPORTANTE
As não conformidades que já existiam continuam como estão (contam como 1ª tentativa), e as análises já feitas por 5 porquês ou Ishikawa não mudam.
TXT;
  $db->inserir('sgi_novidades', array('titulo'=>'Não conformidades: nova tentativa quando é ineficaz, Ishikawa em espinha de peixe, reincidência e indicadores', 'texto'=>$texto,
    'modulo'=>'nc', 'empresas'=>null, 'por'=>null, 'em'=>sgi_agora(), 'emails'=>0,
    'imagens'=>$imgs ? json_encode($imgs, JSON_UNESCAPED_UNICODE) : null, 'status'=>'rascunho'));
}
function sgi_novidade_rascunho_nc_20261218(SgiDb $db){
  $imgs = sgi_novidade_copiar_prints(array('2026-12-16-nc-6-plano-cores.png'=>'Plano de ação por cores.png',
    '2026-12-16-nc-7-evidencia-anexo.png'=>'Evidência e anexo na ação.png', '2026-12-16-nc-8-falta-evidencia.png'=>'Verificação só com todas as evidências.png',
    '2026-12-16-nc-4-data-verificacao.png'=>'Data da verificação de eficácia.png', '2026-12-16-nc-5-verificacao-com-data.png'=>'Verificação com data marcada.png',
    '2026-12-16-nc-2-porques.png'=>'5 porquês e causa raiz.png'));
  $texto = <<<'TXT'
O módulo de Não conformidades ganhou mais melhorias: plano de ação separado por cores, evidência e anexo na própria ação e data marcada para a verificação de eficácia.

PLANO DE AÇÃO SEPARADO POR CORES
• As ações do plano aparecem agrupadas por tipo, cada uma com a sua cor: Contenção em laranja, Corretiva em azul, Preventiva em roxo e Melhoria em verde-água. Cada grupo mostra quantas ações faltam.
• A ação concluída ganha um selo verde com check no canto, e a evidência aparece num quadro verde, com a data em que foi concluída.
[imagem 1]

EVIDÊNCIA E ANEXO NA PRÓPRIA AÇÃO
• Cada ação pendente tem a caixa "Evidência: o que foi feito", o botão "Anexar foto ou documento" (dá para mandar vários arquivos de uma vez) e o botão "Concluir ação".
• A ação só é concluída com a evidência escrita. O anexo é opcional.
• Só o responsável ou um corresponsável da ação registra a evidência, anexa e conclui. Ninguém responde pela ação do colega: para os outros, aparece "Aguardando (nome) registrar a evidência".
• Cancelar uma ação é só do gestor do SGI, com motivo. Editar a ação é só do gestor ou de quem a cadastrou.
[imagem 2]
• O envio para a verificação de eficácia só aparece quando todas as ações têm evidência. Até lá, o quadro "Agora" mostra em quantas ações falta evidência.
[imagem 3]

DATA PARA A VERIFICAÇÃO DE EFICÁCIA
• Ao enviar para a verificação de eficácia, o SGI pede a data em que o gestor vai conferir se o problema deixou de acontecer. Há atalhos de 30, 60 e 90 dias.
[imagem 4]
• A data aparece no quadro "Agora" e no registro. O botão "Mudar data da verificação" permite remarcar.
• Na verificação, o atraso conta por essa data, e não pelo prazo para tratar. Assim, a não conformidade não aparece como vencida para o gestor que vai verificar, nem fica nas pendências do responsável, que já fez a parte dele.
• As não conformidades que já estavam em verificação deixam de aparecer como vencidas e mostram o botão "Marcar data da verificação".
[imagem 5]

CAUSA RAIZ NA PRÓPRIA LINHA DO POR QUÊ
• Ao lado de cada resposta dos 5 porquês aparece o botão "É a causa raiz". A linha fica verde e a causa raiz é preenchida sozinha. Se a causa for outra, toque em "Digitar outra causa".
• Ao salvar a análise, a não conformidade passa sozinha para "Em análise" (se ainda estava "Aberta"), e a tela já mostra o próximo passo: "Aprovar causa e montar plano".
[imagem 6]
TXT;
  $db->inserir('sgi_novidades', array('titulo'=>'Não conformidades: plano por cores, evidência na ação e data da verificação', 'texto'=>$texto,
    'modulo'=>'nc', 'empresas'=>null, 'por'=>null, 'em'=>sgi_agora(), 'emails'=>0,
    'imagens'=>$imgs ? json_encode($imgs, JSON_UNESCAPED_UNICODE) : null, 'status'=>'rascunho'));
}
function sgi_novidade_rascunho_nc_20261216(SgiDb $db){
  $imgs = sgi_novidade_copiar_prints(array('2026-12-16-nc-1-fase-atual.png'=>'Só a fase atual.png',
    '2026-12-16-nc-2-porques.png'=>'5 porquês e causa raiz.png', '2026-12-16-nc-3-email.png'=>'Aviso da ação por e-mail.png',
    '2026-12-16-nc-4-data-verificacao.png'=>'Data da verificação de eficácia.png', '2026-12-16-nc-5-verificacao-com-data.png'=>'Verificação com data marcada.png',
    '2026-12-16-nc-6-plano-cores.png'=>'Plano de ação por cores.png', '2026-12-16-nc-7-evidencia-anexo.png'=>'Evidência e anexo na ação.png',
    '2026-12-16-nc-8-falta-evidencia.png'=>'Verificação só com todas as evidências.png'));
  $texto = <<<'TXT'
O módulo de Não conformidades ficou mais simples de usar e passou a avisar por e-mail quem tem ação para fazer.

SÓ A FASE ATUAL NA TELA
• Ao abrir uma não conformidade aparecem a linha do tempo, os botões da fase e a faixa "Agora", que diz o que fazer naquele momento.
• Logo abaixo vem um resumo da ocorrência e só o quadro da fase atual: o registro (aberta), a análise de causa (em análise), o plano de ação (em ação e na verificação de eficácia) ou o resultado da verificação (encerrada).
• O botão do próximo passo (por exemplo, "Iniciar análise de causa") fica no centro, em destaque.
• O botão "Ver todos os detalhes", no alto da tela, mostra tudo: registro, análise, plano, anexos e histórico.
[imagem 1]

5 PORQUÊS, UM DE CADA VEZ
• A análise começa com o 1º por quê. Depois de responder, o botão "+ Perguntar de novo: por quê?" (ou a tecla Enter) abre o próximo, até 5.
• Ao lado de cada resposta aparece o botão "É a causa raiz": basta tocar na resposta que é a causa. A linha fica verde e a causa raiz é preenchida sozinha.
• Se a causa for outra, toque em "Digitar outra causa" e escreva.
• Ao salvar a análise, a não conformidade passa sozinha para "Em análise" (se ainda estava "Aberta"), e a tela já mostra o próximo passo: "Aprovar causa e montar plano".
[imagem 2]

PLANO DE AÇÃO SEPARADO POR CORES
• As ações do plano aparecem agrupadas por tipo, cada uma com a sua cor: Contenção em laranja, Corretiva em azul, Preventiva em roxo e Melhoria em verde-água. Cada grupo mostra quantas ações faltam.
• A ação concluída ganha um selo verde com check no canto, e a evidência aparece num quadro verde, com a data em que foi concluída.
[imagem 6]

EVIDÊNCIA E ANEXO NA PRÓPRIA AÇÃO
• Cada ação pendente tem a caixa "Evidência: o que foi feito", o botão "Anexar foto ou documento" (dá para mandar vários arquivos de uma vez) e o botão "Concluir ação".
• A ação só é concluída com a evidência escrita. O anexo é opcional.
• Só o responsável ou um corresponsável da ação registra a evidência, anexa e conclui. Ninguém responde pela ação do colega: para os outros, aparece "Aguardando (nome) registrar a evidência".
• Cancelar uma ação é só do gestor do SGI, com motivo. Editar a ação é só do gestor ou de quem a cadastrou.
[imagem 7]
• O envio para a verificação de eficácia só aparece quando todas as ações têm evidência. Até lá, o quadro "Agora" mostra em quantas ações falta evidência.
[imagem 8]

DATA PARA A VERIFICAÇÃO DE EFICÁCIA
• Ao enviar para a verificação de eficácia, o SGI pede a data em que o gestor vai conferir se o problema deixou de acontecer. Há atalhos de 30, 60 e 90 dias.
[imagem 4]
• A data aparece no quadro "Agora" e no registro. O botão "Mudar data da verificação" permite remarcar.
• Na verificação, o atraso conta por essa data, e não pelo prazo para tratar. Assim, a não conformidade não aparece como vencida para o gestor que vai verificar, nem fica nas pendências do responsável, que já fez a parte dele.
• As não conformidades que já estavam em verificação deixam de aparecer como vencidas e mostram o botão "Marcar data da verificação".
[imagem 5]

AVISO DAS AÇÕES POR E-MAIL
• Quem recebe uma ação (responsável ou corresponsável) agora recebe um e-mail, com o número da não conformidade no assunto.
• O responsável pela não conformidade e o gestor que precisa verificar a eficácia também são avisados (o gestor, pela data da verificação).
• Sai um novo e-mail quando o prazo está perto de vencer e outro quando vence.
[imagem 3]

IMPORTANTE
Os avisos por e-mail só chegam para quem confirmou o e-mail no SGI. Quem não recebe os avisos deve procurar o administrador do SGI para conferir o cadastro.
TXT;
  $db->inserir('sgi_novidades', array('titulo'=>'Não conformidades: tela por fase, 5 porquês, plano por cores, evidência na ação e data da verificação', 'texto'=>$texto,
    'modulo'=>'nc', 'empresas'=>null, 'por'=>null, 'em'=>sgi_agora(), 'emails'=>0,
    'imagens'=>$imgs ? json_encode($imgs, JSON_UNESCAPED_UNICODE) : null, 'status'=>'rascunho'));
}
function sgi_novidade_modulos(){ return array('geral'=>'Geral') + sgi_modulos_lista(); }

/* O que já foi feito no SGI até a aba Novidades existir, módulo por módulo.
   Entra uma vez (tabela vazia); quem já usa o SGI vê só o aviso da aba nova. */
function sgi_novidades_iniciais(SgiDb $db){
  $l = array(
    array('2026-11-26', 'geral', 'SGI Redentor com endereço próprio',
      "O SGI ganhou endereço e entrada próprios: sgi.redentorhub.com.br.\n\nVocê entra com o seu usuário (ou o seu e-mail) e a senha do SGI. A senha do Hub não vale aqui."),
    array('2026-11-27', 'geral', 'Barra de módulos no topo',
      "No alto da tela fica a lista de módulos (Documentos, Indicadores, Não conformidades, Auditorias e os outros).\n\nCada módulo tem a aba Início, com as suas pendências daquele módulo, e a aba Consultas, com tudo o que foi registrado."),
    array('2026-11-27', 'geral', 'Importação das planilhas do Qualyteam',
      "Em Configurações > Importar planilhas, o administrador traz do Qualyteam os documentos, os indicadores com os valores de cada mês e as não conformidades.\n\nAssim ninguém precisa redigitar o histórico."),
    array('2026-11-27', 'geral', 'Níveis de acesso por módulo',
      "Cada pessoa tem um nível de acesso. O nível diz, módulo por módulo, o que ela pode ver e fazer: registrar, aprovar, excluir, ver pendências dos outros e assim por diante.\n\nQuem cuida dos usuários ajusta em Configurações > Níveis de acesso."),
    array('2026-11-30', 'geral', 'Início mostra primeiro o que está com você',
      "A Visão geral abre com \"Com você\": tudo o que depende de você, separado em Vencidos, Até 7 dias, Mais adiante e Sem prazo.\n\nLogo abaixo fica a Situação, com os números gerais. O número só fica colorido quando há atraso."),
    array('2026-12-01', 'geral', 'Mapa de processos',
      "Em Visão geral > Mapa de processos aparecem os processos de gestão (em cima), os principais (no meio) e os de apoio (embaixo).\n\nClique num processo para ver a ficha: dono, objetivo, entradas, saídas, recursos, o diagrama anexado e o que está ligado a ele no SGI."),
    array('2026-12-02', 'geral', 'Sino de pendências',
      "O sino no alto da tela mostra quantas pendências você tem. Clique nele para ver a lista e ir direto a cada uma.\n\nQuando chega pendência nova, o sino toca um aviso curto. Ao abrir o SGI, aparece um resumo do que está esperando você."),
    array('2026-12-02', 'geral', 'Espaço no servidor',
      "Em Configurações > Espaço no servidor dá para ver quanto do disco está em uso, quanto ocupam os arquivos do SGI, as cópias em PDF e o banco de dados."),
    array('2026-12-03', 'geral', 'Conversas entre colaboradores',
      "O botão Conversas, no canto de baixo, abre o chat com os colegas que usam o SGI.\n\nO ponto verde mostra quem está online. Os tiques mostram se a mensagem foi entregue e se já foi lida."),
    array('2026-12-03', 'geral', 'E-mail confirmado e esqueci minha senha',
      "Ao cadastrar o e-mail, a pessoa recebe um link para confirmar que o e-mail é dela. Só e-mail confirmado recebe os avisos do SGI.\n\nNa tela de entrada, o link \"Esqueci minha senha\" manda um e-mail para criar uma senha nova."),
    array('2026-12-03', 'geral', 'Avisos no Windows e SGI como aplicativo',
      "No Chrome ou no Edge, use o ícone de instalar, ao lado do endereço, para o SGI abrir na janela dele, como um programa.\n\nNo menu com o seu nome, clique em \"Avisos no Windows\" e depois em Ativar: as pendências novas aparecem no canto da tela, mesmo com o SGI fechado."),
    array('2026-12-03', 'geral', 'Primeiro acesso pelo e-mail de boas-vindas',
      "Quem é cadastrado com e-mail recebe um e-mail de boas-vindas com o usuário dele e um botão para criar a senha. O link vale 7 dias.\n\nQuem não tem e-mail entra com a senha 12345678 e o SGI pede para criar uma senha nova no primeiro acesso."),
    array('2026-12-03', 'geral', 'Usuário curto para entrar',
      "Os cadastros novos ganham um usuário curto, só com o primeiro nome (por exemplo: andre). Se o nome já existir, entra o sobrenome (andre.silva).\n\nNo cadastro, o campo \"Usuário para entrar\" se preenche sozinho e pode ser trocado. Também dá para entrar com o e-mail."),
    array('2026-12-03', 'geral', 'Mais segurança na entrada',
      "Muitas senhas erradas seguidas do mesmo computador pausam as tentativas por 15 minutos. A conta da pessoa não é trancada.\n\nQuando a senha é trocada ou resetada, o SGI desconecta os aplicativos que estavam abertos com a senha antiga."),
    array('2026-11-27', 'doc', 'Fluxo do documento: elaboração, consenso e aprovação',
      "O documento passa por elaboração, consenso e aprovação, e cada pessoa recebe a pendência na vez dela.\n\nO nível de acesso define quem pode consultar, imprimir e baixar cada tipo de documento."),
    array('2026-12-02', 'doc', 'Cadastro de documento mais simples',
      "O cadastro do documento pede só o essencial. O número da revisão é livre ao enviar uma revisão nova, e o arquivo da revisão aparece no consenso e na aprovação."),
    array('2026-12-02', 'doc', 'Word e PowerPoint aparecem na tela',
      "Arquivos do Word (inclusive o .doc antigo) e do PowerPoint são convertidos em PDF para ver direto na tela, sem baixar.\n\nA consulta mostra só os documentos publicados."),
    array('2026-12-03', 'doc', 'Avisos de documentos por e-mail',
      "Quem confirmou o e-mail recebe aviso quando chega um documento para elaborar, avaliar, aprovar ou ler, quando faltam 3 dias para o prazo e quando o prazo passa.\n\nOs avisos da mesma pessoa vão juntos, num e-mail só."),
    array('2026-11-27', 'ind', 'Gráficos dos indicadores',
      "Cada indicador mostra o gráfico mês a mês com a meta, com números grandes e fáceis de ler. Os valores aceitam até 6 casas decimais."),
    array('2026-12-03', 'ind', 'Observações do mês e filtro de período',
      "Ao lançar o valor do mês, dá para escrever uma observação explicando o resultado.\n\nNo indicador, o filtro de período mostra só os meses que você escolher."),
    array('2026-11-27', 'nc', 'Detalhe da ocorrência numa janela',
      "Ao clicar numa não conformidade, reclamação ou melhoria, os detalhes abrem numa janela no centro da tela, sem sair da lista."),
    array('2026-12-03', 'nc', 'Cadastro da RNC no formato do Qualyteam',
      "O cadastro da RNC segue o mesmo formato que a equipe já usava no Qualyteam.\n\nNos indicadores, o botão \"Abrir RNC\" cria a não conformidade já com os dados do indicador fora da meta."),
    array('2026-11-27', 'aud', 'Módulo de Auditorias',
      "Programa de auditorias, constatações de cada auditoria e não conformidades abertas a partir delas."),
    array('2026-12-03', 'aud', 'Auditoria marcada na Agenda vai para o módulo',
      "Quando alguém marca uma auditoria na Agenda, ela aparece também no módulo Auditorias.\n\nO responsável abre a auditoria e clica em \"Realizar auditoria\": informa a data em que foi auditado, a evidência e, se quiser, um anexo."),
    array('2026-12-03', 'aud', 'Aviso antes da auditoria',
      "No cadastro da auditoria tem o campo \"Avisar quantos dias antes\" (padrão 15). A partir desse dia, o responsável recebe o aviso todos os dias até realizar.\n\nO Início de Auditorias mostra as próximas auditorias: as suas e, para quem tem permissão, as de todos."),
    array('2026-11-27', 'cal', 'Módulo de Calibração',
      "Cadastro dos instrumentos de medição, calibrações feitas e vencimentos. O que está para vencer aparece nas pendências do responsável."),
    array('2026-11-27', 'risco', 'Módulo de Riscos',
      "Riscos por processo, com a matriz de probabilidade e impacto e o tratamento de cada risco."),
    array('2026-11-27', 'oport', 'Módulo de Oportunidades',
      "Oportunidades de melhoria avaliadas por benefício e viabilidade, e o acompanhamento da implantação."),
    array('2026-11-27', 'forn', 'Módulo de Fornecedores',
      "Qualificação, avaliação e bloqueio de fornecedores."),
    array('2026-12-03', 'agd', 'Agenda com o calendário do ano',
      "A Agenda mostra as reuniões e auditorias do ano, no modo Ano ou Mês, com as salas de reunião e os participantes escolhidos do cadastro.\n\nA aba Lista mostra todos os compromissos."),
    array('2026-12-03', 'agd', 'Convite da reunião e Ciente',
      "Os participantes recebem o convite por e-mail, com o arquivo para pôr no Outlook. Se mudar data, hora ou sala, ou se a reunião for cancelada, chega outro aviso.\n\nNo SGI, o aviso da reunião aparece até a pessoa clicar em Ciente, que fica direto na janela de pendências e no sino."),
    array('2026-12-03', 'geral', 'Novidades do sistema',
      "Esta aba reúne tudo o que mudou no SGI, separado por módulo. Ela fica em Visão geral > Novidades e também no menu com o seu nome.\n\nQuando sair uma novidade, ela aparece uma vez ao entrar no SGI. Algumas também chegam por e-mail."),
  );
  foreach($l as $x)
    $db->inserir('sgi_novidades', array('titulo'=>$x[2], 'texto'=>$x[3], 'modulo'=>$x[1], 'empresas'=>null,
      'por'=>null, 'em'=>$x[0].' 09:00:00', 'emails'=>0));
  /* Quem já usa o SGI vê só o aviso da aba nova (a última da lista). */
  $ult = (int)$db->valor("SELECT MAX(id) FROM sgi_novidades");
  $db->q("UPDATE sgi_usuarios SET novidade_vista=?", array($ult - 1));
}
function sgi_novidade_emails(SgiDb $db, $id){
  $n = $db->linha("SELECT * FROM sgi_novidades WHERE id=?", array((int)$id));
  if(!$n) return 0;
  $site = sgi_url_base().'/apps/sgi.html';
  $h = function($x){ return htmlspecialchars($x, ENT_QUOTES, 'UTF-8'); };
  /* Prints da novidade vão embutidos no e-mail (cid), sem depender de link,
     no ponto do texto onde aparece "[imagem N]" (as não citadas, no fim).
     Linha toda em MAIÚSCULAS vira título de seção. */
  $anexos = array(); $figs = array();
  foreach(sgi_novidade_imagens($n) as $i=>$im){
    if(!is_file(sgi_pasta().'/'.basename($im['arquivo']))) continue;
    $cid = 'nov'.(int)$n['id'].'img'.$i;
    $figs[$i] = '<img src="cid:'.$cid.'" alt="'.$h($im['nome']).'" width="520" style="display:block;width:100%;max-width:520px;height:auto;margin:12px 0 16px;border:1px solid #e5e7eb;border-radius:8px">';
    $anexos[] = array('cid'=>$cid, 'arquivo'=>$im['arquivo'], 'nome'=>$im['nome'], 'tipo'=>$im['mime']);
  }
  $linhas = array(); $txt = array();
  foreach(explode("\n", str_replace("\r", '', (string)$n['texto'])) as $lin){
    if(preg_match('/^\s*\[imagem\s*(\d+)\]\s*$/i', $lin, $m)){
      $i = (int)$m[1] - 1;
      if(isset($figs[$i])){ $linhas[] = $figs[$i]; unset($figs[$i]); }
      continue;
    }
    $t = trim($lin); $txt[] = $lin;
    $linhas[] = (mb_strlen($t, 'UTF-8') > 3 && preg_match('/\p{Lu}/u', $t) && $t === mb_strtoupper($t, 'UTF-8') && !preg_match('/^[•\-]/u', $t))
      ? '<span style="display:block;margin-top:8px;font-weight:bold;color:#3B4192">'.$h($t).'</span>' : $h($lin).'<br>';
  }
  $corpo = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:15px;line-height:22px;color:#1f2937">'
    .'<p style="margin:0 0 10px;font-size:18px;font-weight:bold;color:#3B4192">'.$h($n['titulo']).'</p>'
    .implode('', $linhas).implode('', $figs).'</div>';
  $n['texto'] = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $txt)));
  $qtd = 0;
  foreach($db->q("SELECT id, name, username, email FROM sgi_usuarios WHERE ativo=1 AND email_ok IS NOT NULL AND email IS NOT NULL AND email<>'' ORDER BY id") as $u){
    try { $me = sgi_eu($db, $u['id']); } catch(Throwable $e){ continue; }
    if(empty($me['papel']) || !sgi_novidade_ve($me, $n)) continue;
    $nome = $u['name'] ?: $u['username'];
    $html = sgi_email_molde($nome, 'Tem novidade no SGI Redentor:', 'Abrir o SGI', $site,
      'Você recebe este e-mail porque tem acesso ao SGI Redentor. Não responda: esta caixa só envia.', $corpo);
    sgi_email_fila_add($db, $u['email'], 'Novidade no SGI: '.$n['titulo'],
      "Olá, $nome.\n\nTem novidade no SGI Redentor:\n\n".$n['titulo']."\n\n".$n['texto']."\n\nAbrir o SGI: $site", $html, $anexos, 'novidades', false);
    $qtd++;
  }
  $db->q("UPDATE sgi_novidades SET emails=? WHERE id=?", array($qtd, (int)$id));
  return $qtd;
}

/* ══════════════ AVISOS POR E-MAIL ══════════════
   Só para quem tem e-mail confirmado.
   Documentos: cada pendência gera até três avisos — quando chega para a
   pessoa (nova), quando faltam 3 dias ou menos para o prazo (vence) e
   quando passa do prazo (vencida). Cada fase sai uma vez; se a pendência
   já nasce perto de vencer ou vencida, sai direto a fase atual. Os avisos
   da mesma pessoa vão juntos num e-mail.
   Agenda: convite com todos os dados e o arquivo para o Outlook; outro
   e-mail se mudar data, hora ou sala, e se for adiada ou cancelada. */
define('SGI_AVISO_DIAS', 3);
function sgi_avisos_pessoas(SgiDb $db, $mod){
  $out = array();
  foreach($db->q("SELECT id FROM sgi_usuarios WHERE ativo=1 AND email_ok IS NOT NULL AND email IS NOT NULL AND email<>'' ORDER BY id") as $x){
    try { $me = sgi_eu($db, $x['id']); } catch(Throwable $e){ continue; }
    if(!empty($me['papel']) && sgi_pode_modulo($me, $mod)) $out[] = $me;
  }
  return $out;
}
function sgi_aviso_marcar(SgiDb $db, $uid, $chave, $tipo){
  if(!$db->valor("SELECT 1 FROM sgi_avisos_env WHERE usuario_id=? AND chave=? AND tipo=?", array((int)$uid, $chave, $tipo)))
    try { $db->q("INSERT INTO sgi_avisos_env (usuario_id, chave, tipo, em) VALUES (?, ?, ?, ?)", array((int)$uid, $chave, $tipo, sgi_agora())); }
    catch(Throwable $e){ /* outra rodada já marcou: não repete */ }
}
function sgi_avisos_docs(SgiDb $db){
  $hoje = sgi_hoje(); $lim = date('Y-m-d', strtotime($hoje.' +'.SGI_AVISO_DIAS.' days'));
  $ordem = array('nova'=>1, 'vence'=>2, 'vencida'=>3);
  $n = 0; $pessoas = 0;
  foreach(sgi_avisos_pessoas($db, 'doc') as $me){
    list($aprovar, $ciencia) = sgi_doc_pendencias_minhas($db, $me);
    $itens = array();
    foreach($aprovar as $a) $itens[] = array('chave'=>'doc:'.$a['id'].':'.$a['acao'].':'.(int)($a['acao'] === 'Elaborar' ? ($a['ciclo'] ?? 0) : $a['versao']),
      'acao'=>isset($a['devolvida']) ? 'Elaborar de novo (revisão devolvida)' : $a['acao'],
      'doc'=>$a['codigo'].($a['versao'] ? ' rev. '.$a['versao'] : ''), 'titulo'=>$a['titulo'], 'prazo'=>$a['prazo'], 'obs'=>$a['devolvida'] ?? '');
    foreach($ciencia as $c) $itens[] = array('chave'=>'cien:'.$c['id'].':'.(int)$c['versao_vigente'], 'acao'=>'Ler e dar ciência',
      'doc'=>$c['codigo'].' rev. '.$c['versao_vigente'], 'titulo'=>$c['titulo'], 'prazo'=>null);
    $mandar = array();
    foreach($itens as $i){
      $fase = !$i['prazo'] ? 'nova' : ($i['prazo'] < $hoje ? 'vencida' : ($i['prazo'] <= $lim ? 'vence' : 'nova'));
      $ja = array_column($db->q("SELECT tipo FROM sgi_avisos_env WHERE usuario_id=? AND chave=?", array((int)$me['id'], $i['chave'])), 'tipo');
      $maior = 0; foreach($ja as $t) $maior = max($maior, $ordem[$t] ?? 0);
      if($ordem[$fase] <= $maior) continue;
      $i['fase'] = $fase; $mandar[] = $i;
    }
    if(!$mandar) continue;
    $u = $db->linha("SELECT name, username, email FROM sgi_usuarios WHERE id=?", array((int)$me['id']));
    $m = sgi_aviso_email_docs($u, $mandar);
    sgi_email_fila_add($db, $u['email'], $m[0], $m[1], $m[2]);
    foreach($mandar as $i) foreach($ordem as $t=>$o) if($o <= $ordem[$i['fase']]) sgi_aviso_marcar($db, $me['id'], $i['chave'], $t);
    $pessoas++; $n += count($mandar);
  }
  return array('pessoas'=>$pessoas, 'avisos'=>$n);
}
/* Ações de RNC/melhoria/reclamação, ocorrência sob minha responsabilidade
   e verificação de eficácia: mesmo esquema dos documentos (nova, vence,
   vencida; cada fase sai uma vez). Para quem confirmou o e-mail. */
function sgi_avisos_oc(SgiDb $db){
  $hoje = sgi_hoje(); $lim = date('Y-m-d', strtotime($hoje.' +'.SGI_AVISO_DIAS.' days'));
  $ordem = array('nova'=>1, 'vence'=>2, 'vencida'=>3);
  $tiposA = array('corretiva'=>'corretiva', 'preventiva'=>'preventiva', 'melhoria'=>'de melhoria', 'contencao'=>'de contenção');
  $fase = array('aberta'=>'Tratar', 'analise'=>'Fazer a análise de causa', 'acao'=>'Acompanhar o plano de ação', 'verificacao'=>'Acompanhar a verificação');
  $n = 0; $pessoas = 0;
  foreach($db->q("SELECT id FROM sgi_usuarios WHERE ativo=1 AND email_ok IS NOT NULL AND email IS NOT NULL AND email<>'' ORDER BY id") as $x){
    try { $me = sgi_eu($db, $x['id']); } catch(Throwable $e){ continue; }
    if(empty($me['papel'])) continue;
    list($acoes, $ocs, $verif) = sgi_oc_pendencias_minhas($db, $me);
    $itens = array();
    foreach($acoes as $a) $itens[] = array('chave'=>'acao:'.$a['id'], 'acao'=>'Ação '.($tiposA[$a['tipo']] ?? 'a fazer').': '.$a['descricao'],
      'doc'=>$a['numero'], 'titulo'=>$a['titulo'], 'prazo'=>$a['prazo']);
    foreach($ocs as $o) $itens[] = array('chave'=>'ocresp:'.$o['id'].((int)$o['ciclo'] > 1 ? ':c'.(int)$o['ciclo'] : ''),
      'acao'=>((int)$o['ciclo'] > 1 && $o['status'] === 'analise' ? 'Refazer a análise de causa: a verificação deu ineficaz' : ($fase[$o['status']] ?? 'Tratar')).' (você é o responsável)',
      'doc'=>$o['numero'], 'titulo'=>$o['titulo'], 'prazo'=>$o['prazo']);
    foreach($verif as $o) $itens[] = array('chave'=>'verif:'.$o['id'].((int)($o['ciclo'] ?? 1) > 1 ? ':c'.(int)$o['ciclo'] : ''), 'acao'=>'Verificar eficácia', 'doc'=>$o['numero'], 'titulo'=>$o['titulo'], 'prazo'=>$o['prazo']);
    $mandar = array();
    foreach($itens as $i){
      $f = !$i['prazo'] ? 'nova' : ($i['prazo'] < $hoje ? 'vencida' : ($i['prazo'] <= $lim ? 'vence' : 'nova'));
      $ja = array_column($db->q("SELECT tipo FROM sgi_avisos_env WHERE usuario_id=? AND chave=?", array((int)$me['id'], $i['chave'])), 'tipo');
      $maior = 0; foreach($ja as $t) $maior = max($maior, $ordem[$t] ?? 0);
      if($ordem[$f] <= $maior) continue;
      $i['fase'] = $f; $mandar[] = $i;
    }
    if(!$mandar) continue;
    $u = $db->linha("SELECT name, username, email FROM sgi_usuarios WHERE id=?", array((int)$me['id']));
    $m = sgi_aviso_email_docs($u, $mandar, 'Estas tarefas de Não conformidades e ações estão esperando por você no SGI:');
    sgi_email_fila_add($db, $u['email'], $m[0], $m[1], $m[2]);
    foreach($mandar as $i) foreach($ordem as $t=>$o) if($o <= $ordem[$i['fase']]) sgi_aviso_marcar($db, $me['id'], $i['chave'], $t);
    $pessoas++; $n += count($mandar);
  }
  return array('pessoas'=>$pessoas, 'avisos'=>$n);
}
/* Devolve [assunto, texto, html]. */
function sgi_aviso_email_docs($u, $itens, $intro = 'Estas tarefas de Documentos estão esperando por você no SGI:'){
  $nome = $u['name'] ?: $u['username'];
  $h = function($x){ return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
  $grupos = array('vencida'=>array('Vencidas', '#b91c1c'), 'vence'=>array('Vencem nos próximos dias', '#b45309'), 'nova'=>array('Novas', '#3B4192'));
  $lista = ''; $txt = ''; $nv = 0; $nb = 0;
  foreach($grupos as $f=>$g){
    $gi = array_values(array_filter($itens, function($i) use ($f){ return $i['fase'] === $f; }));
    if(!$gi) continue;
    if($f === 'vencida') $nv = count($gi);
    if($f === 'vence') $nb = count($gi);
    $lista .= '<p style="margin:18px 0 8px;font-size:13px;font-weight:bold;color:'.$g[1].';text-transform:uppercase;letter-spacing:.4px">'.$h($g[0]).'</p>';
    $txt .= "\n".mb_strtoupper($g[0], 'UTF-8')."\n";
    foreach($gi as $i){
      $pz = $i['prazo'] ? date('d/m/Y', strtotime($i['prazo'])) : '';
      $obs = (string)($i['obs'] ?? '');
      $lista .= sgi_email_cartao($g[1], '<b>'.$h($i['acao']).'</b> · '.$h($i['doc']).'<br><span style="color:#4b5563">'.$h($i['titulo']).'</span>'.
        ($obs !== '' ? '<br><span style="font-size:13px;color:#b91c1c">Motivo: '.$h($obs).'</span>' : '').
        ($pz ? '<br><span style="font-size:12px;color:'.$g[1].'">'.($f === 'vencida' ? 'Venceu em ' : 'Prazo: ').$pz.'</span>' : ''));
      $txt .= '- '.$i['acao'].' · '.$i['doc'].' — '.$i['titulo'].($pz ? ' ('.($f === 'vencida' ? 'venceu em ' : 'prazo ').$pz.')' : '')."\n".($obs !== '' ? '  Motivo: '.$obs."\n" : '');
    }
  }
  $n = count($itens);
  /* O assunto diz a tarefa e o documento: assim cada aviso vira um e-mail
     separado (o Gmail junta numa conversa só os de assunto igual). */
  $assunto = $nv ? 'SGI: '.$nv.' pendência'.($nv > 1 ? 's vencidas' : ' vencida')
    : ($nb ? 'SGI: pendência'.($nb > 1 ? 's' : '').' vencendo' : 'SGI: '.($n > 1 ? $n.' novas pendências' : 'nova pendência'));
  if($n === 1) $assunto .= ' — '.$itens[0]['acao'].' · '.$itens[0]['doc'];
  else {
    $docs = array_values(array_unique(array_map(function($i){ return $i['doc']; }, $itens)));
    $assunto .= ' — '.implode(', ', array_slice($docs, 0, 3)).(count($docs) > 3 ? ' e mais '.(count($docs) - 3) : '');
  }
  $link = sgi_url_base().'/apps/sgi.html';
  $html = sgi_email_molde($nome, $intro, 'Abrir o SGI', $link,
    'Você recebe este aviso porque confirmou o seu e-mail no SGI. Os avisos saem quando a tarefa chega para você, quando faltam '.SGI_AVISO_DIAS.' dias para o prazo e quando ele vence.', $lista);
  $texto = "Olá, $nome.\n\n$intro\n".$txt."\nAbrir o SGI: $link";
  return array($assunto, $texto, $html);
}
/* Documento publicado: avisa por e-mail todo mundo que enxerga o
   documento (módulo Documentos e a empresa dele), menos quem acabou de
   aprovar. Quem participou da revisão recebe o texto com o seu papel;
   os demais, o convite para ler (e dar ciência, quando exigida). Este
   e-mail já vale como o aviso de ciência, para não chegar dois. Só para
   quem confirmou o e-mail. Vai pela fila, sem segurar a resposta da tela. */
function sgi_doc_aviso_publicado(SgiDb $db, $doc_id, $v, $me){
  $d = $db->linha("SELECT * FROM sgi_documentos WHERE id=?", array((int)$doc_id));
  if(!$d) return 0;
  $part = array_merge(array((int)$d['elaborador_id'], (int)$d['aprovador_id'], (int)($v['enviado_por'] ?? 0), (int)$d['criado_por']), sgi_doc_ids($d['consensadores']));
  $part = array_values(array_unique(array_filter($part)));
  $leitores = array();
  foreach(sgi_avisos_pessoas($db, 'doc') as $p)
    if($d['empresa_id'] === null || $p['empresas'] === 'todas' || in_array((int)$d['empresa_id'], array_map('intval', (array)$p['empresas']), true)) $leitores[] = (int)$p['id'];
  $ids = array_values(array_diff(array_unique(array_merge($part, $leitores)), array((int)$me['id'])));
  if(!$ids) return 0;
  $h = function($x){ return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
  $quem = $me['nome'] ?? '';
  $doc = $d['codigo'].' rev. '.$v['versao'];
  $link = sgi_url_base().'/apps/sgi.html';
  $n = 0;
  foreach($db->q("SELECT id, name, username, email FROM sgi_usuarios WHERE ativo=1 AND email_ok IS NOT NULL AND email IS NOT NULL AND email<>'' AND id IN (".implode(',', array_map('intval', $ids)).")") as $u){
    $nome = $u['name'] ?: $u['username'];
    $papeis = array();
    if((int)$u['id'] === (int)$d['elaborador_id'] || (int)$u['id'] === (int)($v['enviado_por'] ?? 0)) $papeis[] = 'elaborou';
    if(in_array((int)$u['id'], sgi_doc_ids($d['consensadores']), true)) $papeis[] = 'deu consenso';
    if((int)$u['id'] === (int)$d['aprovador_id']) $papeis[] = 'é o aprovador';
    $participou = in_array((int)$u['id'], $part, true);
    $papel = $papeis ? 'Você '.implode(' e ', $papeis).' nesta revisão.' : ($participou ? 'Você participou deste documento.' : 'Leia a nova revisão para ficar por dentro.');
    $cartao = sgi_email_cartao('#047857', '<b>'.$h($doc).'</b><br><span style="color:#4b5563">'.$h($d['titulo']).'</span>'.
      '<br><span style="font-size:12px;color:#047857">Publicado em '.date('d/m/Y').($quem ? ' · aprovado por '.$h($quem) : '').'</span>');
    $intro = 'O documento abaixo foi aprovado e já está publicado (vigente) no SGI. '.$papel.
      (!empty($d['exige_ciencia']) ? ' Este documento pede ciência de leitura: abra o SGI, leia e clique em Dar ciência.' : '');
    $html = sgi_email_molde($nome, $intro, 'Abrir o SGI', $link,
      $participou ? 'Você recebe este aviso porque participou da revisão do documento e confirmou o seu e-mail no SGI.'
                  : 'Você recebe este aviso porque tem acesso aos documentos desta empresa e confirmou o seu e-mail no SGI.', $cartao);
    $texto = "Olá, $nome.\n\n$intro\n\n$doc — ".$d['titulo']."\nPublicado em ".date('d/m/Y').($quem ? " · aprovado por $quem" : '')."\n\nAbrir o SGI: $link";
    sgi_email_fila_add($db, $u['email'], 'SGI: documento publicado — '.$doc, $texto, $html, array(), '', false);
    if(!empty($d['exige_ciencia'])) sgi_aviso_marcar($db, $u['id'], 'cien:'.(int)$d['id'].':'.(int)$v['versao'], 'nova');
    $n++;
  }
  return $n;
}
function sgi_email_cartao($cor, $conteudo){
  return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 8px"><tr>'.
    '<td width="4" bgcolor="'.$cor.'" style="background:'.$cor.';width:4px;font-size:0">&nbsp;</td>'.
    '<td bgcolor="#f7f8fb" style="background:#f7f8fb;padding:10px 12px;font-family:Segoe UI,Arial,sans-serif;font-size:14px;line-height:20px;color:#1f2937">'.
    $conteudo.'</td></tr></table>';
}

/* ── Agenda ── */
function sgi_agd_assinatura($r){
  $d = json_decode((string)$r['dados'], true) ?: array();
  return 'c'.substr(md5($r['data_ref'].'|'.($d['hora_ini'] ?? '').'|'.($d['hora_fim'] ?? '').'|'.($d['local'] ?? '').'|'.$r['titulo']), 0, 10);
}
function sgi_avisos_agd(SgiDb $db){
  $desde = (string)$db->valor("SELECT valor FROM sgi_config WHERE chave='avisos_agd_desde'");
  $n = 0;
  foreach(sgi_avisos_pessoas($db, 'agd') as $me){
    $uid = (int)$me['id'];
    $regs = $db->q("SELECT DISTINCT r.* FROM sgi_reg r LEFT JOIN sgi_agd_pessoas p ON p.reg_id=r.id AND p.usuario_id=?
      WHERE r.modulo='agd' AND r.data_ref >= ? AND r.criado_em >= ? AND r.status IN ('agendada','adiada','cancelada')
        AND (r.responsavel_id=? OR p.usuario_id IS NOT NULL) ORDER BY r.data_ref, r.id", array($uid, sgi_hoje(), $desde, $uid));
    $novos = array();
    foreach($regs as $r){
      $chave = 'agd:'.$r['id'];
      $ja = $db->q("SELECT tipo FROM sgi_avisos_env WHERE usuario_id=? AND chave=? ORDER BY id", array($uid, $chave));
      $ult = $ja ? end($ja)['tipo'] : null; $sig = sgi_agd_assinatura($r);
      if($r['status'] === 'agendada'){
        if(!$ja){ $novos[$r['titulo'].'|'.$r['criado_por'].'|'.$r['criado_em']][] = $r; continue; }
        if(in_array($sig, array_column($ja, 'tipo'), true) && $ult !== 'adiada' && $ult !== 'cancel') continue;
        $tipo = 'alterada';
      } else {
        $tipo = $r['status'] === 'cancelada' ? 'cancel' : 'adiada';
        if(!$ja || $ult === $tipo || $ult === 'cancel') continue;
      }
      sgi_agd_aviso($db, $me, array($r), $tipo, count($ja));
      $n++;
    }
    /* Reunião repetida: um convite só, com todas as datas. */
    foreach($novos as $g){ sgi_agd_aviso($db, $me, $g, 'nova', 0); $n++; }
  }
  return array('avisos'=>$n);
}
function sgi_agd_aviso(SgiDb $db, $me, $regs, $tipo, $seq){
  $u = $db->linha("SELECT name, username, email FROM sgi_usuarios WHERE id=?", array((int)$me['id']));
  $m = sgi_agd_email($db, $u, $regs, $tipo, $seq);
  sgi_email_fila_add($db, $u['email'], $m[0], $m[1], $m[2], $m[3]);
  /* Apaga e grava de novo: a última linha é sempre o último aviso. */
  foreach($regs as $r){
    $t = $tipo === 'nova' || $tipo === 'alterada' ? sgi_agd_assinatura($r) : $tipo;
    $db->q("DELETE FROM sgi_avisos_env WHERE usuario_id=? AND chave=? AND tipo=?", array((int)$me['id'], 'agd:'.$r['id'], $t));
    sgi_aviso_marcar($db, $me['id'], 'agd:'.$r['id'], $t);
  }
}
function sgi_agd_hora($d){ return preg_match('/^\d{2}:\d{2}$/', (string)$d) ? $d : ''; }
/* Arquivo .ics (abre direto no Outlook, Google Agenda, celular). */
function sgi_agd_ics(SgiDb $db, $regs, $cancelar = false, $seq = 0){
  $esc = function($t){ return str_replace(array('\\', ';', ',', "\r\n", "\n"), array('\\\\', '\;', '\,', '\n', '\n'), (string)$t); };
  $dom = parse_url(sgi_url_base(), PHP_URL_HOST) ?: 'sgi.redentorhub.com.br';
  $l = array('BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//'.(sgi_cliente() ? '8ON' : 'Redentor').'//SGI//PT-BR', 'CALSCALE:GREGORIAN', 'METHOD:'.($cancelar ? 'CANCEL' : 'PUBLISH'),
    'BEGIN:VTIMEZONE', 'TZID:America/Sao_Paulo', 'BEGIN:STANDARD', 'DTSTART:19700101T000000', 'TZOFFSETFROM:-0300', 'TZOFFSETTO:-0300', 'TZNAME:-03', 'END:STANDARD', 'END:VTIMEZONE');
  foreach($regs as $r){
    $d = json_decode((string)$r['dados'], true) ?: array();
    $dia = str_replace('-', '', $r['data_ref']); $hi = sgi_agd_hora($d['hora_ini'] ?? ''); $hf = sgi_agd_hora($d['hora_fim'] ?? '');
    $l[] = 'BEGIN:VEVENT';
    $l[] = 'UID:agd-'.(int)$r['id'].'@'.$dom;
    $l[] = 'DTSTAMP:'.gmdate('Ymd\THis\Z');
    $l[] = 'SEQUENCE:'.(int)$seq;
    if($hi){
      if(!$hf) $hf = date('H:i', strtotime($hi) + 3600);
      $l[] = 'DTSTART;TZID=America/Sao_Paulo:'.$dia.'T'.str_replace(':', '', $hi).'00';
      $l[] = 'DTEND;TZID=America/Sao_Paulo:'.$dia.'T'.str_replace(':', '', $hf).'00';
    } else {
      $l[] = 'DTSTART;VALUE=DATE:'.$dia;
      $l[] = 'DTEND;VALUE=DATE:'.date('Ymd', strtotime($r['data_ref'].' +1 day'));
    }
    $l[] = 'SUMMARY:'.$esc($r['titulo']);
    if(!empty($d['local'])) $l[] = 'LOCATION:'.$esc($d['local']);
    $l[] = 'DESCRIPTION:'.$esc(sgi_agd_resumo($db, $r, $d));
    $l[] = 'STATUS:'.($cancelar ? 'CANCELLED' : 'CONFIRMED');
    if(!$cancelar) { $l[] = 'BEGIN:VALARM'; $l[] = 'ACTION:DISPLAY'; $l[] = 'DESCRIPTION:'.$esc($r['titulo']); $l[] = 'TRIGGER:-PT30M'; $l[] = 'END:VALARM'; }
    $l[] = 'END:VEVENT';
  }
  $l[] = 'END:VCALENDAR';
  /* Linhas de no máximo 75 bytes, como pede o padrão. */
  $out = '';
  foreach($l as $x){
    $parte = '';
    foreach(preg_split('//u', $x, -1, PREG_SPLIT_NO_EMPTY) as $ch){
      if(strlen($parte.$ch) > 74){ $out .= $parte."\r\n "; $parte = ''; }
      $parte .= $ch;
    }
    $out .= $parte."\r\n";
  }
  return $out;
}
function sgi_agd_pessoas_nomes(SgiDb $db, $r, $d){
  $ids = array_map('intval', array_merge(array((int)$r['responsavel_id']), (array)($d['pessoas'] ?? array())));
  if(!$ids) return array();
  list($in, $p) = sgi_in(array_values(array_unique($ids)));
  return array_column($db->q("SELECT COALESCE(NULLIF(name,''), username) n FROM sgi_usuarios WHERE id IN $in ORDER BY name", $p), 'n');
}
function sgi_agd_resumo(SgiDb $db, $r, $d){
  $t = array();
  if(!empty($d['tipo'])) $t[] = 'Tipo: '.$d['tipo'];
  $pes = sgi_agd_pessoas_nomes($db, $r, $d);
  if($pes) $t[] = 'Participantes: '.implode(', ', $pes);
  if(!empty($d['participantes'])) $t[] = 'Convidados de fora: '.$d['participantes'];
  if(!empty($d['pauta'])) $t[] = "Pauta:\n".$d['pauta'];
  $t[] = sgi_marca().' · '.$r['numero'];
  return implode("\n", $t);
}
/* Link assinado para baixar o .ics (o botão do e-mail abre sem login). */
function sgi_segredo(SgiDb $db){
  $s = (string)$db->valor("SELECT valor FROM sgi_config WHERE chave='segredo_links'");
  if($s === ''){ $s = bin2hex(random_bytes(24)); $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('segredo_links', ?)", array($s)); }
  return $s;
}
function sgi_agd_ics_link(SgiDb $db, $ids){
  $ids = implode('-', array_map('intval', $ids));
  return sgi_url_base().'/sgi.php?action=agd_ics&r='.$ids.'&s='.substr(hash_hmac('sha256', 'agd|'.$ids, sgi_segredo($db)), 0, 32);
}
function sgi_agd_ics_link_abrir(SgiDb $db, $g){
  $ids = preg_replace('/[^0-9-]/', '', (string)($g['r'] ?? ''));
  if($ids === '' || !hash_equals(substr(hash_hmac('sha256', 'agd|'.$ids, sgi_segredo($db)), 0, 32), (string)($g['s'] ?? ''))) return null;
  $l = array_slice(array_filter(array_map('intval', explode('-', $ids))), 0, 120);
  if(!$l) return null;
  list($in, $p) = sgi_in($l);
  $regs = $db->q("SELECT * FROM sgi_reg WHERE modulo='agd' AND status='agendada' AND id IN $in ORDER BY data_ref", $p);
  if(!$regs) return null;
  return array('reuniao-'.preg_replace('/[^A-Za-z0-9-]/', '', $regs[0]['numero']).'.ics', sgi_agd_ics($db, $regs));
}
/* Devolve [assunto, texto, html, anexos]. */
function sgi_agd_email(SgiDb $db, $u, $regs, $tipo, $seq){
  $h = function($x){ return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
  $nome = $u['name'] ?: $u['username'];
  $r = $regs[0]; $d = json_decode((string)$r['dados'], true) ?: array();
  $sem = array('domingo','segunda-feira','terça-feira','quarta-feira','quinta-feira','sexta-feira','sábado');
  $quando = function($x) use ($sem){ return $sem[(int)date('w', strtotime($x['data_ref']))].', '.date('d/m/Y', strtotime($x['data_ref'])); };
  $hi = sgi_agd_hora($d['hora_ini'] ?? ''); $hf = sgi_agd_hora($d['hora_fim'] ?? '');
  $horario = $hi ? $hi.($hf ? ' às '.$hf : '') : 'Dia todo';
  $cor = array('nova'=>'#3B4192', 'alterada'=>'#b45309', 'adiada'=>'#b45309', 'cancel'=>'#b91c1c')[$tipo];
  $intro = array('nova'=>'Você tem esta reunião na agenda do SGI. Confira os dados e coloque no seu calendário:',
    'alterada'=>'Esta reunião mudou. Confira os dados novos e atualize no seu calendário:',
    'adiada'=>'Esta reunião foi adiada. Uma nova data será avisada.',
    'cancel'=>'Esta reunião foi cancelada.')[$tipo];
  $assunto = array('nova'=>'Convite', 'alterada'=>'Reunião alterada', 'adiada'=>'Reunião adiada', 'cancel'=>'Reunião cancelada')[$tipo].
    ': '.$r['titulo'].' · '.date('d/m', strtotime($r['data_ref'])).($hi && count($regs) === 1 ? ' às '.$hi : '');
  $linhas = array();
  $linhas[] = array('Quando', count($regs) > 1 ? implode('<br>', array_map(function($x) use ($quando, $h){ return $h($quando($x)); }, $regs)) : $h($quando($r)), count($regs) > 1);
  $linhas[] = array('Horário', $h($horario));
  if(!empty($d['local'])) $linhas[] = array('Local', $h($d['local']));
  if(!empty($d['tipo'])) $linhas[] = array('Tipo', $h($d['tipo']));
  $resp = $db->valor("SELECT COALESCE(NULLIF(name,''), username) FROM sgi_usuarios WHERE id=?", array((int)$r['responsavel_id']));
  if($resp) $linhas[] = array('Responsável', $h($resp));
  $pes = sgi_agd_pessoas_nomes($db, $r, $d);
  if($pes) $linhas[] = array('Participantes', $h(implode(', ', $pes)));
  if(!empty($d['participantes'])) $linhas[] = array('Convidados de fora', $h($d['participantes']));
  if(!empty($d['pauta'])) $linhas[] = array('Pauta', nl2br($h($d['pauta'])));
  $tab = '';
  foreach($linhas as $x) $tab .= '<tr><td valign="top" style="padding:4px 12px 4px 0;font-size:13px;color:#6b7280;white-space:nowrap">'.$x[0].'</td>'.
    '<td valign="top" style="padding:4px 0;font-size:14px;color:#1f2937">'.$x[1].'</td></tr>';
  $lista = sgi_email_cartao($cor, '<b style="font-size:16px">'.$h($r['titulo']).'</b><span style="color:#6b7280"> · '.$h($r['numero']).'</span>'.
    '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:8px;font-family:Segoe UI,Arial,sans-serif">'.$tab.'</table>');
  $txt = $r['titulo'].' ('.$r['numero'].")\n";
  foreach($linhas as $x) $txt .= $x[0].': '.html_entity_decode(strip_tags(str_replace('<br />', "\n", str_replace('<br>', ', ', $x[1]))), ENT_QUOTES, 'UTF-8')."\n";
  $sgi = sgi_url_base().'/apps/sgi.html';
  $fim = $tipo === 'adiada' || $tipo === 'cancel';
  $nomeArq = 'reuniao-'.preg_replace('/[^A-Za-z0-9-]/', '', $r['numero']).'.ics';
  $anexos = array(array('nome'=>$fim ? 'cancelar-'.$nomeArq : $nomeArq, 'tipo'=>'text/calendar; charset=UTF-8; method='.($fim ? 'CANCEL' : 'PUBLISH'),
    'conteudo'=>sgi_agd_ics($db, $regs, $fim, $seq)));
  if($fim){
    $html = sgi_email_molde($nome, $intro, 'Abrir a agenda no SGI', $sgi,
      'Se você já tinha colocado no seu calendário, abra o anexo '.$anexos[0]['nome'].' para tirar de lá.', $lista);
    return array($assunto, "Olá, $nome.\n\n$intro\n\n$txt\nAbrir o SGI: $sgi", $html, $anexos);
  }
  $ics = sgi_agd_ics_link($db, array_column($regs, 'id'));
  $ini = $r['data_ref'].'T'.($hi ?: '08:00').':00-03:00'; $fimh = $r['data_ref'].'T'.($hf ?: ($hi ? date('H:i', strtotime($hi) + 3600) : '09:00')).':00-03:00';
  $web = 'https://outlook.office.com/calendar/0/deeplink/compose?'.http_build_query(array('subject'=>$r['titulo'], 'startdt'=>$ini, 'enddt'=>$fimh,
    'location'=>(string)($d['local'] ?? ''), 'body'=>sgi_agd_resumo($db, $r, $d), 'allday'=>$hi ? 'false' : 'true'), '', '&', PHP_QUERY_RFC3986);
  $goo = 'https://calendar.google.com/calendar/render?'.http_build_query(array('action'=>'TEMPLATE', 'text'=>$r['titulo'],
    'dates'=>$hi ? str_replace(array('-', ':'), '', substr($ini, 0, 16)).'00/'.str_replace(array('-', ':'), '', substr($fimh, 0, 16)).'00' : str_replace('-', '', $r['data_ref']).'/'.date('Ymd', strtotime($r['data_ref'].' +1 day')),
    'ctz'=>'America/Sao_Paulo', 'location'=>(string)($d['local'] ?? ''), 'details'=>sgi_agd_resumo($db, $r, $d)), '', '&', PHP_QUERY_RFC3986);
  $a = 'color:#3B4192;font-weight:bold';
  $extra = '<p style="margin:14px 0 0;font-size:13px;line-height:20px;color:#4b5563">Usa outro calendário? '.
    (count($regs) === 1 ? '<a href="'.$h($web).'" style="'.$a.'">Outlook na web</a> · <a href="'.$h($goo).'" style="'.$a.'">Google Agenda</a> · ' : '').
    '<a href="'.$h($sgi).'" style="'.$a.'">Abrir no SGI</a></p>';
  $html = sgi_email_molde($nome, $intro, 'Adicionar ao meu Outlook', $ics,
    'O arquivo da reunião também vai anexado ('.$nomeArq.'): é só abrir que ele entra no Outlook. Você recebe este aviso porque confirmou o seu e-mail no SGI.', $lista, $extra);
  return array($assunto, "Olá, $nome.\n\n$intro\n\n$txt\nAdicionar ao Outlook: $ics\nAbrir o SGI: $sgi", $html, $anexos);
}

/* ── Rodar ── */
function sgi_avisos_rodar(SgiDb $db){
  $r = array();
  try { $r['documentos'] = sgi_avisos_docs($db); } catch(Throwable $e){ $r['erro_documentos'] = $e->getMessage(); error_log('[sgi] avisos docs: '.$e->getMessage()); }
  try { $r['ocorrencias'] = sgi_avisos_oc($db); } catch(Throwable $e){ $r['erro_ocorrencias'] = $e->getMessage(); error_log('[sgi] avisos ocorrências: '.$e->getMessage()); }
  try { $r['agenda'] = sgi_avisos_agd($db); } catch(Throwable $e){ $r['erro_agenda'] = $e->getMessage(); error_log('[sgi] avisos agenda: '.$e->getMessage()); }
  try { $r['fila'] = sgi_email_fila_rodar($db); } catch(Throwable $e){ $r['erro_fila'] = $e->getMessage(); error_log('[sgi] fila: '.$e->getMessage()); }
  return $r;
}
/* Já é hora de rodar de novo (passaram 5 minutos)? */
function sgi_avisos_hora(SgiDb $db){
  if(defined('SGI_TESTE')) return false;
  try { return (int)$db->valor("SELECT valor FROM sgi_config WHERE chave='avisos_ult'") < time() - 300; } catch(Throwable $e){ return false; }
}
/* Roda aproveitando os pedidos de quem usa o sistema (o sino pede o
   painel a cada minuto). Uma trava impede duas rodadas ao mesmo tempo. */
function sgi_avisos_talvez(SgiDb $db, $agora = false){
  if(defined('SGI_TESTE')) return;
  if(!$agora && !sgi_avisos_hora($db)) return;
  try {
    $db->q("DELETE FROM sgi_config WHERE chave='avisos_trava' AND valor < ?", array((string)(time() - 180)));
    try { $db->q("INSERT INTO sgi_config (chave, valor) VALUES ('avisos_trava', ?)", array((string)time())); }
    catch(Throwable $e){ return; }
    try {
      sgi_cfg_valor($db, 'avisos_ult', (string)time());
      sgi_avisos_rodar($db);
    } finally { $db->q("DELETE FROM sgi_config WHERE chave='avisos_trava'"); }
  } catch(Throwable $e){ error_log('[sgi] avisos: '.$e->getMessage()); }
}
function sgi_cfg_valor(SgiDb $db, $k, $v){
  if($db->valor("SELECT chave FROM sgi_config WHERE chave=?", array($k)) !== null) $db->q("UPDATE sgi_config SET valor=? WHERE chave=?", array($v, $k));
  else $db->q("INSERT INTO sgi_config (chave, valor) VALUES (?, ?)", array($k, $v));
}
/* Manda a resposta para o navegador e continua trabalhando (os e-mails
   saem depois, sem a pessoa ficar esperando). */
function sgi_responder_e_seguir($corpo){
  ignore_user_abort(true); @set_time_limit(180);
  if(function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
  while(ob_get_level() > 0) @ob_end_clean();
  if(!headers_sent()){
    header('Content-Type: application/json; charset=utf-8'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
    header('Content-Length: '.strlen($corpo)); header('Connection: close');
  }
  echo $corpo; @flush();
  if(function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
  if(session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

function sgi_doc_minha_vez(SgiDb $db, $me, $d, $versao_pendente){
  $et = $d['etapa'] ?: ($versao_pendente ? 'aprovacao' : null);
  if($et === 'elaboracao' && (int)$d['elaborador_id'] === (int)$me['id'] && !$versao_pendente) return 'Elaborar';
  if($et === 'consenso' && $versao_pendente && in_array((int)$me['id'], sgi_doc_ids($d['consensadores']), true)
     && !$db->valor("SELECT 1 FROM sgi_doc_pareceres WHERE versao_id=? AND usuario_id=? AND etapa='consenso'", array($versao_pendente, (int)$me['id'])))
    return 'Dar consenso';
  $mm = $me; unset($mm['admin_hub']);
  if($et === 'aprovacao' && $versao_pendente && sgi_doc_aprovador_ok($db, $mm, $d))
    return 'Aprovar';
  return null;
}

/* Arquivos que a tela de revisão sabe mostrar além de PDF e imagem. */
/* Word antigo, PowerPoint e afins: o servidor converte para PDF com o
   LibreOffice na primeira vez que alguém abre e guarda a cópia. Sem o
   LibreOffice instalado (no PC de teste, por exemplo), continua só baixando. */
function sgi_soffice(){
  static $b = false;
  if($b !== false) return $b;
  $b = null;
  foreach(array('/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/lib/libreoffice/program/soffice', '/opt/libreoffice/program/soffice') as $c)
    if(@is_executable($c)){ $b = $c; break; }
  return $b;
}
function sgi_pdf_ok($nome){
  $ext = strtolower(pathinfo((string)$nome, PATHINFO_EXTENSION));
  /* Planilha e Visio também: diagrama de processo em Excel vira tabela solta
     no leitor do navegador; em PDF fica como foi desenhado (células
     mescladas, cores, setas). */
  return in_array($ext, array('doc','docx','rtf','odt','ppt','pptx','pps','ppsx','odp','xls','xlsx','xlsm','ods','vsd','vsdx'), true) && sgi_soffice() !== null;
}
function sgi_pdf_convertido($origem){
  $dir = sgi_pasta().'/pdf';
  if(!is_dir($dir)) @mkdir($dir, 0755, true);
  $planilha = in_array(strtolower(pathinfo($origem, PATHINFO_EXTENSION)), array('xls','xlsx','xlsm','ods'), true);
  /* Planilha: "-p2" no nome descarta as cópias feitas no modo antigo (uma
     página por aba), que deixava páginas em branco em algumas planilhas. */
  $dest = $dir.'/'.pathinfo($origem, PATHINFO_FILENAME).($planilha ? '-p2' : '').'.pdf';
  if($planilha) @unlink($dir.'/'.pathinfo($origem, PATHINFO_FILENAME).'.pdf');
  if(is_file($dest) && filesize($dest) > 0) return $dest;
  $bin = sgi_soffice();
  if(!$bin) sgi_erro('Este tipo de arquivo não abre na tela. Baixe para abrir.');
  /* Um de cada vez: o LibreOffice não gosta de duas conversões no mesmo perfil. */
  $trava = fopen($dir.'/.trava', 'c');
  if($trava) flock($trava, LOCK_EX);
  try {
    if(is_file($dest) && filesize($dest) > 0) return $dest;
    $tmp = sys_get_temp_dir().'/sgi_pdf_'.bin2hex(random_bytes(6));
    @mkdir($tmp, 0700, true);
    $cmd = (is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 120 ' : '').escapeshellarg($bin).
      ' --headless --norestore --nolockcheck -env:UserInstallation=file:///tmp/sgi_lo_perfil --convert-to pdf --outdir '.
      /* Planilha sai como o Excel imprime (área e escala de impressão da
         própria planilha). O modo "uma página por aba" foi testado nas 36
         planilhas do Qualyteam e deixou páginas em branco em 6 delas. */
      escapeshellarg($tmp).' '.escapeshellarg($origem).' 2>&1';
    $saida = array(); $cod = 0;
    exec('HOME=/tmp '.$cmd, $saida, $cod);
    $gerado = $tmp.'/'.pathinfo($origem, PATHINFO_FILENAME).'.pdf';
    if(!is_file($gerado) || !filesize($gerado)){
      error_log('[sgi] conversão para PDF falhou ('.$cod.'): '.implode(' ', $saida));
      @array_map('unlink', glob($tmp.'/*') ?: array()); @rmdir($tmp);
      sgi_erro('Não consegui converter o arquivo para mostrar na tela. Baixe para abrir.');
    }
    rename($gerado, $dest);
    @array_map('unlink', glob($tmp.'/*') ?: array()); @rmdir($tmp);
    return $dest;
  } finally {
    if($trava){ flock($trava, LOCK_UN); fclose($trava); }
  }
}
/* Logo depois de gravar uma planilha (ou Word antigo, PowerPoint, Visio),
   o PDF começa a ser feito em segundo plano: quem abrir depois não espera
   o LibreOffice. A resposta do envio não fica presa a isso. */
function sgi_converter_fundo($caminho){
  if(defined('SGI_TESTE') || !function_exists('exec') || !sgi_pdf_ok(basename($caminho))) return;
  $php = is_executable(PHP_BINDIR.'/php') ? PHP_BINDIR.'/php' : 'php';
  $nice = is_executable('/usr/bin/nice') ? '/usr/bin/nice -n 10 ' : '';
  @exec('nohup '.$nice.escapeshellarg($php).' '.escapeshellarg(__DIR__.'/sgi_converter.php').
    ' '.escapeshellarg('--pasta='.sgi_pasta()).' '.escapeshellarg($caminho).' > /dev/null 2>&1 &');
}
function sgi_previa_ok($nome){
  return in_array(strtolower(pathinfo((string)$nome, PATHINFO_EXTENSION)), array('docx','xlsx','xls','ods','csv','txt'), true);
}

/* Arquivo pedido para download: confere o acesso e devolve o caminho. */
function sgi_arquivo_permitido(SgiDb $db, $uid, $tipo, $id, $modo = 'ver'){
  $me = sgi_eu($db, $uid);
  if(!$me['papel']) sgi_erro('Sem acesso ao SGI.');
  /* Fluxograma do processo: qualquer pessoa com acesso ao SGI consulta. */
  if($tipo === 'processo'){
    $p = $db->linha("SELECT diagrama, diagrama_nome, diagrama_mime FROM sgi_processos WHERE id=?", array((int)$id));
    if(!$p || !$p['diagrama']) sgi_erro('Este processo não tem diagrama.');
    return array('arquivo'=>$p['diagrama'], 'nome_original'=>$p['diagrama_nome'], 'mime'=>$p['diagrama_mime']);
  }
  /* Imagem de novidade: quem vê a novidade vê a imagem. */
  if($tipo === 'novidade'){
    $n = $db->linha("SELECT * FROM sgi_novidades WHERE id=?", array((int)$id));
    if(!$n || !sgi_novidade_ve($me, $n)) sgi_erro('Imagem não encontrada.');
    $im = sgi_novidade_imagens($n)[(int)($_GET['i'] ?? 0)] ?? null;
    if(!$im) sgi_erro('Imagem não encontrada.');
    /* Na tela vai a versão leve: m=1 a pequena (no texto), sem m a grande (ao clicar). */
    $nm = pathinfo((string)$im['nome'], PATHINFO_FILENAME);
    if(!empty($_GET['m']) && !empty($im['mini']) && is_file(sgi_pasta().'/'.basename($im['mini'])))
      return array('arquivo'=>$im['mini'], 'nome_original'=>$nm.($im['mini_mime'] === 'image/webp' ? '.webp' : '.jpg'), 'mime'=>$im['mini_mime']);
    if(!empty($im['grande']) && is_file(sgi_pasta().'/'.basename($im['grande'])))
      return array('arquivo'=>$im['grande'], 'nome_original'=>$nm.($im['grande_mime'] === 'image/webp' ? '.webp' : '.jpg'), 'mime'=>$im['grande_mime']);
    return array('arquivo'=>$im['arquivo'], 'nome_original'=>$im['nome'], 'mime'=>$im['mime']);
  }
  if($tipo === 'versao'){
    $v = $db->linha("SELECT * FROM sgi_doc_versoes WHERE id=?", array((int)$id));
    if(!$v) sgi_erro('Arquivo não encontrado.');
    $d = sgi_doc_carregar($db, $me, $v['documento_id']);
    if((int)$v['versao'] !== (int)$d['versao_vigente'] && !sgi_doc_ve_revisoes($me, $d)) sgi_erro('Seu nível de acesso não inclui revisões anteriores deste documento.');
    /* Sem permissão de baixar, o arquivo só sai para o leitor da tela
       (pedido feito por script ou imagem), nunca aberto direto no
       navegador, onde viriam os botões de baixar e imprimir dele. */
    if(in_array($modo, array('ver','pdf','previa'), true) && !sgi_doc_pode($me, $d, 'baixar')){
      $dest = (string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '');
      if(!in_array($dest, array('empty', 'image'), true)) sgi_erro('Você pode consultar este documento na tela do SGI, mas não baixar.');
    }
    /* Prévia: a tela de revisão lê Word, planilha e texto e mostra na
       página; basta poder consultar. Fora dela, o que o navegador não mostra
       (Word, Excel...) só sai baixando. */
    if($modo === 'previa'){
      if(!sgi_previa_ok($v['nome_original'])) sgi_erro('Este tipo de arquivo não tem visualização. Baixe para abrir.');
      return $v;
    }
    /* Cópia em PDF para ver na tela: vale a mesma regra de consultar. */
    if($modo === 'pdf'){
      if(!sgi_pdf_ok($v['nome_original'])) sgi_erro('Este tipo de arquivo não abre na tela. Baixe para abrir.');
      return $v;
    }
    if($modo === 'ver' && !preg_match('#^(application/pdf|image/(png|jpeg|webp|gif))$#', (string)$v['mime'])) $modo = 'baixar';
    if($modo === 'baixar' && !sgi_doc_pode($me, $d, 'baixar')) sgi_erro('Você pode consultar este documento, mas não baixar.');
    if($modo === 'imprimir' && !sgi_doc_pode($me, $d, 'imprimir')) sgi_erro('Você pode consultar este documento, mas não imprimir.');
    /* Word e planilha são impressos em PDF. Sem o conversor sairia o arquivo
       original, e isso é baixar. */
    if($modo === 'imprimir' && !preg_match('#^(application/pdf|image/(png|jpeg|webp|gif))$#', (string)$v['mime'])
       && !sgi_pdf_ok($v['nome_original']) && !sgi_doc_pode($me, $d, 'baixar')) sgi_erro('Este tipo de arquivo não é impresso pelo SGI.');
    return $v;
  }
  $a = $db->linha("SELECT * FROM sgi_anexos WHERE id=?", array((int)$id));
  if(!$a) sgi_erro('Arquivo não encontrado.');
  if($a['ref_tipo'] === 'ind_obs'){
    $o = $db->linha("SELECT empresa_id FROM sgi_ind_obs WHERE id=?", array((int)$a['ref_id']));
    if(!$o) sgi_erro('Arquivo não encontrado.');
    sgi_exige_modulo($me, 'ind'); sgi_empresa_ok($me, $o['empresa_id']);
    return $a;
  }
  if($a['ref_tipo'] === 'reg_item'){
    $i = $db->linha("SELECT reg_id FROM sgi_reg_itens WHERE id=?", array((int)$a['ref_id']));
    if(!$i) sgi_erro('Arquivo não encontrado.');
    sgi_reg_carregar($db, $me, $i['reg_id']);
    return $a;
  }
  sgi_exige_modulo($me, 'nc');
  $ocId = $a['ref_id'];
  if($a['ref_tipo'] === 'acao') $ocId = $db->valor("SELECT ocorrencia_id FROM sgi_acoes WHERE id=?", array((int)$a['ref_id']));
  sgi_oc_carregar($db, $me, $ocId);
  return $a;
}

/* Resumo de pendências para o n8n avisar cada responsável. */
function sgi_alertas(SgiDb $db){
  $hoje = sgi_hoje(); $em3 = date('Y-m-d', strtotime('+3 days'));
  $tel = 'u.telefone, u.email';
  $por = array();
  $linhas = array_merge(
    $db->q("SELECT a.id, a.descricao, a.prazo, o.numero, u.id uid, u.name, $tel
                  FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
                  JOIN sgi_usuarios u ON u.id=a.responsavel_id
                  WHERE a.status='pendente' AND a.prazo <= ?", array($em3)),
    $db->q("SELECT a.id, a.descricao, a.prazo, o.numero, u.id uid, u.name, $tel
                  FROM sgi_acoes a JOIN sgi_ocorrencias o ON o.id=a.ocorrencia_id
                  JOIN sgi_acao_pessoas ap ON ap.acao_id=a.id JOIN sgi_usuarios u ON u.id=ap.usuario_id
                  WHERE a.status='pendente' AND a.prazo <= ?", array($em3)));
  usort($linhas, function($x, $y){ return strcmp($x['prazo'], $y['prazo']); });
  foreach($linhas as $r){
    $k = (int)$r['uid'];
    if(!isset($por[$k])) $por[$k] = array('nome'=>$r['name'], 'telefone'=>$r['telefone'], 'email'=>$r['email'], 'vencidas'=>array(), 'vencendo'=>array());
    $por[$k][$r['prazo'] < $hoje ? 'vencidas' : 'vencendo'][] = array('numero'=>$r['numero'], 'acao'=>$r['descricao'], 'prazo'=>$r['prazo']);
  }
  return array('gerado_em'=>sgi_agora(), 'pessoas'=>array_values($por));
}

/* ══════════════ BANCO PRÓPRIO DO SGI ══════════════
   Até 21/12/2026 o SGI da Redentor guardava os dados no MySQL do Hub, junto
   com as tabelas do Hub. Agora tem um banco só dele: um arquivo SQLite no
   armazenamento do próprio serviço (uploads/sgi/.banco/sgi.sqlite), o mesmo
   modelo do SGI dos clientes da 8ON.

   A mudança acontece sozinha no primeiro pedido feito pelo endereço do SGI:
   copia todas as tabelas sgi_* do MySQL, confere linha a linha a contagem e
   só então passa a usar o arquivo. Se algo falhar, continua no MySQL e
   tenta de novo no próximo pedido. As tabelas antigas ficam no MySQL como
   reserva (nada é apagado lá).

   Voltar para o MySQL: criar o arquivo uploads/sgi/.banco/USAR_MYSQL.
   (O que foi gravado no arquivo depois da mudança não volta junto.) */
function sgi_banco_pasta(){ return __DIR__.'/uploads/sgi/.banco'; }
function sgi_banco_pdo($arq){
  $pdo = new PDO('sqlite:'.$arq);
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->exec('PRAGMA busy_timeout=15000');
  $pdo->exec('PRAGMA journal_mode=WAL');
  $pdo->exec('PRAGMA synchronous=NORMAL');
  /* Pesquisa igual à do MySQL: LIKE sem diferença de maiúscula nem de acento
     ("manutencao" acha "Manutenção"). O LIKE do SQLite só ignora maiúscula sem acento. */
  if(method_exists($pdo, 'sqliteCreateFunction')){
    $like = function($padrao, $valor, $esc = null){
      if($padrao === null || $valor === null) return null;
      $re = ''; $n = mb_strlen($padrao, 'UTF-8');
      for($i = 0; $i < $n; $i++){
        $ch = mb_substr($padrao, $i, 1, 'UTF-8');
        if($esc !== null && $ch === $esc && $i + 1 < $n){ $re .= preg_quote(sgi_sem_acento(mb_substr($padrao, ++$i, 1, 'UTF-8')), '/'); continue; }
        $re .= $ch === '%' ? '.*' : ($ch === '_' ? '.' : preg_quote(sgi_sem_acento($ch), '/'));
      }
      return preg_match('/^'.$re.'$/su', sgi_sem_acento((string)$valor)) ? 1 : 0;
    };
    $pdo->sqliteCreateFunction('like', $like, 2);
    $pdo->sqliteCreateFunction('like', $like, 3);
  }
  return $pdo;
}
function sgi_sem_acento($t){
  return strtr(mb_strtolower((string)$t, 'UTF-8'), array('á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
    'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n'));
}
/* Tabelas sgi_* e as colunas de cada uma, no MySQL ou no SQLite. */
function sgi_banco_tabelas(SgiDb $db){
  if($db->drv === 'sqlite')
    return array_column($db->q("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'sgi\\_%' ESCAPE '\\' ORDER BY name"), 'name');
  return array_map(function($l){ return (string)reset($l); }, $db->q("SHOW TABLES LIKE 'sgi\\_%'"));
}
function sgi_banco_colunas(SgiDb $db, $tb){
  if($db->drv === 'sqlite') return array_column($db->q("PRAGMA table_info(".$tb.")"), 'name');
  return array_column($db->q("SHOW COLUMNS FROM `".$tb."`"), 'Field');
}
/* Copia todas as tabelas sgi_* de $de para um SQLite novo em $arq.
   Devolve o resumo {tabela: linhas}. Erro → exceção, e o arquivo não é criado. */
function sgi_banco_copiar(SgiDb $de, $arq){
  $tmp = $arq.'.novo';
  foreach(array('', '-wal', '-shm', '-journal') as $x) if(is_file($tmp.$x)) @unlink($tmp.$x);
  $pdo = new PDO('sqlite:'.$tmp);
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $para = new SgiDb($pdo);
  $resumo = array();
  try {
    sgi_estrutura($para);   // tabelas, índices e travas da versão atual
    $para->inicio();
    foreach(sgi_banco_tabelas($de) as $tb){
      if(!preg_match('/^sgi_[a-z0-9_]+$/', $tb)) continue;
      $colsDe = sgi_banco_colunas($de, $tb);
      $colsPara = sgi_banco_colunas($para, $tb);
      /* Tabela antiga que a versão atual não cria (módulo retirado): vai
         junto, com as mesmas colunas, para nada se perder. */
      if(!$colsPara){
        $tipos = $de->drv === 'sqlite' ? array_column($de->q("PRAGMA table_info(".$tb.")"), 'type', 'name')
                                       : array_column($de->q("SHOW COLUMNS FROM `".$tb."`"), 'Type', 'Field');
        $def = array();
        foreach($colsDe as $c){
          $t = strtolower((string)($tipos[$c] ?? ''));
          $def[] = '"'.$c.'" '.(preg_match('/int/', $t) ? 'INTEGER' : (preg_match('/dec|float|double|real|num/', $t) ? 'REAL' : 'TEXT'));
        }
        $pdo->exec('CREATE TABLE '.$tb.' ('.implode(', ', $def).')');
        $colsPara = $colsDe;
      }
      $cols = array_values(array_intersect($colsDe, $colsPara));
      $pdo->exec('DELETE FROM '.$tb);   // linhas-padrão que a estrutura cria
      $q = $de->drv === 'sqlite' ? '"' : '`';
      $linhas = $de->q('SELECT '.implode(',', array_map(function($c) use ($q){ return $q.$c.$q; }, $cols)).' FROM '.$q.$tb.$q);
      if($linhas){
        $st = $pdo->prepare('INSERT INTO '.$tb.' ('.implode(',', array_map(function($c){ return '"'.$c.'"'; }, $cols)).') VALUES ('.implode(',', array_fill(0, count($cols), '?')).')');
        foreach($linhas as $l) $st->execute(array_values($l));
        $st = null;
      }
      $n = (int)$para->valor('SELECT COUNT(*) FROM '.$tb);
      if($n !== count($linhas)) throw new Exception("Cópia de $tb: ".count($linhas)." linhas na origem, $n no arquivo.");
      $resumo[$tb] = $n;
    }
    $para->q("INSERT INTO sgi_config (chave, valor) VALUES ('banco_origem', ?)", array('copiado do MySQL em '.sgi_agora()));
    $para->fim();
    $ck = $pdo->query('PRAGMA integrity_check'); $okArq = $ck->fetchColumn(); $ck = null;
    if($okArq !== 'ok') throw new Exception('O arquivo novo não passou na conferência do SQLite.');
  } catch(Throwable $e){
    try { $para->desfaz(); } catch(Throwable $e2){}
    $pdo = null; $para = null;
    @unlink($tmp);
    throw $e;
  }
  $pdo = null; $para = null;
  if(!@rename($tmp, $arq)) { @unlink($tmp); throw new Exception('Não foi possível gravar '.$arq); }
  return $resumo;
}
/* Faz a mudança uma vez só, mesmo com vários pedidos chegando juntos. */
function sgi_banco_mudar(SgiDb $mysql){
  $dir = sgi_banco_pasta(); $arq = $dir.'/sgi.sqlite';
  if(!is_dir($dir) && !@mkdir($dir, 0770, true)) return null;
  $trava = @fopen($dir.'/.trava', 'c');
  if(!$trava) return null;
  @set_time_limit(300);
  flock($trava, LOCK_EX);
  try {
    if(!is_file($arq)){
      $resumo = sgi_banco_copiar($mysql, $arq);
      @file_put_contents($dir.'/mudanca.log', sgi_agora().' copiado do MySQL: '.json_encode($resumo)."\n", FILE_APPEND);
      /* Marca no MySQL: outra cópia do SGI ligada nele (endereço do Hub)
         não grava mais lá, onde ninguém veria. */
      try {
        $mysql->q("DELETE FROM sgi_config WHERE chave='banco_movido'");
        $mysql->q("INSERT INTO sgi_config (chave, valor) VALUES ('banco_movido', ?)", array(sgi_agora()));
      } catch(Throwable $e){}
    }
    return new SgiDb(sgi_banco_pdo($arq));
  } catch(Throwable $e){
    error_log('[sgi] mudança para o banco próprio falhou: '.$e->getMessage());
    @file_put_contents($dir.'/mudanca.log', sgi_agora().' FALHOU: '.$e->getMessage()."\n", FILE_APPEND);
    return null;
  } finally {
    flock($trava, LOCK_UN); fclose($trava);
  }
}
/* Cópia diária do arquivo (guarda 14 dias), no primeiro pedido do dia. */
function sgi_banco_copia_do_dia(PDO $pdo){
  $dir = sgi_banco_pasta().'/copias';
  $hoje = $dir.'/sgi-'.date('Y-m-d').'.sqlite';
  if(is_file($hoje)) return;
  if(!is_dir($dir) && !@mkdir($dir, 0770, true)) return;
  $tr = @fopen($dir.'/.trava', 'c');
  if(!$tr || !flock($tr, LOCK_EX | LOCK_NB)) return;
  try {
    if(!is_file($hoje)){
      $pdo->exec('VACUUM INTO '.$pdo->quote($hoje.'.tmp'));
      @rename($hoje.'.tmp', $hoje);
      $todas = glob($dir.'/sgi-*.sqlite') ?: array();
      sort($todas);
      foreach(array_slice($todas, 0, max(0, count($todas) - 14)) as $velha) @unlink($velha);
    }
  } catch(Throwable $e){ error_log('[sgi] cópia diária do banco: '.$e->getMessage()); @unlink($hoje.'.tmp'); }
  flock($tr, LOCK_UN); fclose($tr);
}
function sgi_endereco_do_sgi(){
  return (bool)preg_match('/^(sgi\.|[^.]+-sgi\.)/i', (string)($_SERVER['HTTP_HOST'] ?? ''));
}

/* ══════════════ ENTRADA HTTP ══════════════ */

/* SGI_BIBLIOTECA: central.php usa as funções sem atender pedido nenhum. */
if(!defined('SGI_TESTE') && !defined('SGI_BIBLIOTECA')){
  error_reporting(E_ALL);
  ini_set('display_errors', '0');
  if(function_exists('mysqli_report')) mysqli_report(MYSQLI_REPORT_OFF);

  $acao = isset($_GET['action']) ? (string)$_GET['action'] : '';
  $json = function($a){
    if(!headers_sent()){ header('Content-Type: application/json; charset=utf-8'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store'); }
    echo json_encode($a, JSON_UNESCAPED_UNICODE); exit;
  };
  register_shutdown_function(function() use ($json){
    $e = error_get_last();
    if($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR)))
      { error_log('[sgi] fatal: '.$e['message'].' em '.$e['file'].':'.$e['line']); $json(array('ok'=>false, 'erro'=>'Erro interno do SGI. Tente de novo; se continuar, avise o suporte.')); }
  });

  /* Servidor local de teste (testes/servidor_local.php) entrega um SQLite. */
  if(isset($GLOBALS['sgi_dev_pdo'])) $db = new SgiDb($GLOBALS['sgi_dev_pdo']);
  /* Cliente da 8ON (sgi_cliente.php): o SQLite da empresa. */
  elseif(isset($GLOBALS['sgi_cliente_pdo'])) $db = new SgiDb($GLOBALS['sgi_cliente_pdo']);
  else {
    /* Banco próprio do SGI (ver sgi_banco_mudar). */
    $arqBanco = sgi_banco_pasta().'/sgi.sqlite';
    $voltarMysql = is_file(sgi_banco_pasta().'/USAR_MYSQL');
    if(!$voltarMysql && is_file($arqBanco)){
      try { $db = new SgiDb(sgi_banco_pdo($arqBanco)); }
      catch(Throwable $e){ error_log('[sgi] banco próprio: '.$e->getMessage()); $json(array('ok'=>false, 'erro'=>'Sem conexão com o banco.')); }
      sgi_banco_copia_do_dia($db->pdo());
    } else {
      require __DIR__.'/db_config.php';
      $cx = portal_db();
      if(!$cx) $json(array('ok'=>false, 'erro'=>'Sem conexão com o banco.'));
      $cx->set_charset('utf8mb4');
      $db = new SgiDb($cx);
      if(!$voltarMysql && sgi_endereco_do_sgi()){
        $novo = sgi_banco_mudar($db);
        if($novo) $db = $novo;
      } elseif(!$voltarMysql){
        /* Outra cópia do SGI ligada no MySQL do Hub: os dados já foram embora. */
        $mov = null;
        try { $mov = $db->valor("SELECT valor FROM sgi_config WHERE chave='banco_movido'"); } catch(Throwable $e){}
        if($mov) $json(array('ok'=>false, 'erro'=>'O SGI agora funciona só em https://sgi.redentorhub.com.br.'));
      }
    }
  }

  try {
    sgi_estrutura($db);

    /* Link do e-mail de confirmação: abre sem sessão e mostra uma página simples. */
    if($acao === 'email_confirmar'){
      list($ok, $msg) = sgi_email_confirmar($db, $_GET['t'] ?? '');
      header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
      echo sgi_email_pagina($ok, $msg);
      exit;
    }

    /* QR Code da cópia impressa: qualquer pessoa confere se a revisão vale. */
    if(isset($_GET['qr'])){
      $s = sgi_doc_qr_situacao($db, $_GET['qr']);
      if($s['codigo'] === null) http_response_code(404);
      header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer');
      echo sgi_doc_qr_pagina($s);
      exit;
    }

    /* O n8n chama sem sessão, com a chave. */
    if($acao === 'alertas'){
      $sec = @include __DIR__.'/cron_secrets.php';
      $chave = getenv('SGI_CRON_CHAVE') ?: (is_array($sec) ? ($sec['sgi_alertas'] ?? ($sec['lembrete_backup'] ?? '')) : '');
      $veio = (string)($_GET['chave'] ?? ($_SERVER['HTTP_X_CRON_CHAVE'] ?? ''));
      if($chave === '' || !hash_equals($chave, $veio)){ http_response_code(403); $json(array('ok'=>false, 'erro'=>'Chave inválida.')); }
      $json(array('ok'=>true) + sgi_alertas($db));
    }
    /* Avisos do Windows (sgi_push.php): o n8n pode chamar a rodada com a mesma chave. */
    if($acao === 'push_rodada'){
      $sec = @include __DIR__.'/cron_secrets.php';
      $chave = getenv('SGI_CRON_CHAVE') ?: (is_array($sec) ? ($sec['sgi_alertas'] ?? ($sec['lembrete_backup'] ?? '')) : '');
      $veio = (string)($_GET['chave'] ?? ($_SERVER['HTTP_X_CRON_CHAVE'] ?? ''));
      if($chave === '' || !hash_equals($chave, $veio)){ http_response_code(403); $json(array('ok'=>false, 'erro'=>'Chave inválida.')); }
      $json(array('ok'=>true) + sgi_push_rodada($db));
    }

    /* Botão "Adicionar ao Outlook" do convite: arquivo .ics assinado. */
    if($acao === 'agd_ics'){
      $ics = sgi_agd_ics_link_abrir($db, $_GET);
      if(!$ics){ http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Este convite não vale mais.'; exit; }
      header('Content-Type: text/calendar; charset=utf-8'); header('Cache-Control: no-store');
      header('Content-Disposition: attachment; filename="'.$ics[0].'"');
      echo $ics[1]; exit;
    }

    /* Avisos por e-mail e fila: o n8n (ou um cron) pode chamar com a chave. */
    if($acao === 'avisos'){
      $sec = @include __DIR__.'/cron_secrets.php';
      $chave = getenv('SGI_CRON_CHAVE') ?: (is_array($sec) ? ($sec['sgi_alertas'] ?? ($sec['lembrete_backup'] ?? '')) : '');
      $veio = (string)($_GET['chave'] ?? ($_SERVER['HTTP_X_CRON_CHAVE'] ?? ''));
      if($chave === '' || !hash_equals($chave, $veio)){ http_response_code(403); $json(array('ok'=>false, 'erro'=>'Chave inválida.')); }
      $json(array('ok'=>true) + sgi_avisos_rodar($db));
    }

    /* App de avisos do PC (sgi_app.php): chave própria no cabeçalho, sem cookie. */
    if($acao === 'app_entrar' || $acao === 'app_sair' || isset($_SERVER['HTTP_X_SGI_APP'])){
      if($_SERVER['REQUEST_METHOD'] !== 'POST') $json(array('ok'=>false, 'erro'=>'Use POST.'));
      $j = json_decode(file_get_contents('php://input'), true);
      $corpo = is_array($j) ? $j : array();
      if($acao === 'app_entrar') $json(array('ok'=>true) + sgi_app_entrar($db, $corpo, sgi_ip_cliente()));
      $chave = (string)($_SERVER['HTTP_X_SGI_APP'] ?? '');
      if($acao === 'app_sair'){ sgi_app_sair($db, $chave); $json(array('ok'=>true)); }
      if(!sgi_app_pode($acao)) $json(array('ok'=>false, 'erro'=>'O app não faz isso.'));
      $uid = sgi_app_usuario($db, $chave);
      if(!$uid){ http_response_code(401); $json(array('ok'=>false, 'erro'=>'Entre novamente no app.', 'sessao'=>false)); }
      if($acao === 'app_abrir') $json(array('ok'=>true, 't'=>sgi_app_entrada_criar($db, $uid)));
      $json(array('ok'=>true) + sgi_executar($db, $uid, $acao, $corpo, array()));
    }

    if(session_status() !== PHP_SESSION_ACTIVE){
      $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
      session_set_cookie_params(array('lifetime'=>0,'path'=>'/','httponly'=>true,'secure'=>$secure,'samesite'=>'Lax'));
      session_start();
    }

    /* A sessão vale só para o SGI em que foi aberta (cada cliente /c/ é um
       SGI separado, com os mesmos números de usuário) e só enquanto a senha
       for a mesma: trocar ou resetar a senha derruba as outras sessões. */
    $sgiDono = sgi_cliente() ? (string)(sgi_cliente()['slug'] ?? '') : '';
    $sgiMarca = function($uid) use ($db, $sgiDono){
      $_SESSION['sgi_uid'] = (int)$uid; $_SESSION['sgi_dono'] = $sgiDono;
      $_SESSION['sgi_ver'] = substr(md5((string)$db->valor("SELECT senha_hash FROM sgi_usuarios WHERE id=?", array((int)$uid))), 0, 16);
    };
    if(!empty($_SESSION['sgi_uid'])){
      $ok = (string)($_SESSION['sgi_dono'] ?? '') === $sgiDono;
      if($ok && isset($_SESSION['sgi_ver']))
        $ok = $_SESSION['sgi_ver'] === substr(md5((string)$db->valor("SELECT senha_hash FROM sgi_usuarios WHERE id=?", array((int)$_SESSION['sgi_uid']))), 0, 16);
      if(!$ok) unset($_SESSION['sgi_uid'], $_SESSION['sgi_dono'], $_SESSION['sgi_ver']);
    }

    /* O app do PC abre a janela do SGI já logada: link de uso único (1 minuto). */
    if($acao === 'app_sessao'){
      $u = sgi_app_entrada_usar($db, (string)($_GET['t'] ?? ''));
      if($u){ session_regenerate_id(true); $sgiMarca($u); }
      header('Cache-Control: no-store'); header('Location: apps/sgi.html?pc=1'); exit;
    }

    /* Login próprio do SGI (usuário ou e-mail + senha), separado do Hub. */
    if(in_array($acao, array('entrar', 'criar_senha', 'sessao', 'sair', 'esqueci_senha', 'redefinir_info', 'redefinir_senha'), true)){
      if($acao !== 'sessao' && $_SERVER['REQUEST_METHOD'] !== 'POST') $json(array('ok'=>false, 'erro'=>'Use POST.'));
      $j = json_decode(file_get_contents('php://input'), true);
      $corpo = is_array($j) ? $j : $_POST;
      $ip = sgi_ip_cliente();
      if($acao === 'sessao') $json(array('ok'=>true, 'user'=>sgi_sessao_usuario($db, (int)($_SESSION['sgi_uid'] ?? 0))));
      if($acao === 'sair'){ unset($_SESSION['sgi_uid']); $json(array('ok'=>true)); }
      if($acao === 'esqueci_senha'){ if(!defined('SGI_TESTE')) usleep(300000); $json(array('ok'=>true) + sgi_esqueci_senha($db, $corpo)); }
      if($acao === 'redefinir_info') $json(array('ok'=>true) + sgi_redefinir_info($db, $corpo));
      $r = $acao === 'entrar' ? sgi_login($db, $corpo, $ip) : ($acao === 'redefinir_senha' ? sgi_redefinir_senha($db, $corpo) : sgi_criar_senha($db, $corpo, $ip));
      if(!empty($r['uid'])){ session_regenerate_id(true); $sgiMarca($r['uid']); unset($r['uid']); }
      $json(array('ok'=>true) + $r);
    }

    if(empty($_SESSION['sgi_uid'])) $json(array('ok'=>false, 'erro'=>'Sessão expirada. Entre novamente.', 'sessao'=>false));
    $uid = (int)$_SESSION['sgi_uid'];
    session_write_close(); /* libera a sessão: a tela faz vários pedidos em paralelo */

    if($acao === 'baixar'){
      $f = sgi_arquivo_permitido($db, $uid, (string)($_GET['tipo'] ?? ''), (int)($_GET['id'] ?? 0),
        !empty($_GET['baixar']) ? 'baixar' : (!empty($_GET['imprimir']) ? 'imprimir' : (!empty($_GET['previa']) ? 'previa' : (!empty($_GET['pdf']) ? 'pdf' : 'ver'))));
      $caminho = sgi_pasta().'/'.basename($f['arquivo']);
      if(!is_file($caminho)){ http_response_code(404); $json(array('ok'=>false, 'erro'=>'O arquivo sumiu do servidor.')); }
      $mime = $f['mime'] ?: 'application/octet-stream';
      $imprPdf = !empty($_GET['imprimir']) && ($_GET['tipo'] ?? '') === 'versao' && !preg_match('#^(application/pdf|image/(png|jpeg|webp|gif))$#', $mime) && sgi_pdf_ok($f['nome_original']);
      if(empty($_GET['baixar']) && ($imprPdf || (!empty($_GET['pdf']) && empty($_GET['imprimir']) && empty($_GET['previa'])))){
        $caminho = sgi_pdf_convertido($caminho); $mime = 'application/pdf';
        $f['nome_original'] = pathinfo((string)$f['nome_original'], PATHINFO_FILENAME).'.pdf';
      }
      $emLinha = preg_match('#^(application/pdf|image/(png|jpeg|webp|gif))$#', $mime) && empty($_GET['baixar']);
      $novidade = ($_GET['tipo'] ?? '') === 'novidade';
      $nome = str_replace(array('"', "\r", "\n"), '', $f['nome_original']);
      header('Content-Type: '.$mime);
      header('X-Content-Type-Options: nosniff');
      /* Só PDF e imagem abrem na tela; o resto sempre baixa. Sem "sandbox"
         na CSP: o Chrome recusa abrir PDF em página isolada. */
      if(strpos($mime, 'image/') === 0) header("Content-Security-Policy: default-src 'none'; img-src 'self'");
      if(!empty($_GET['previa'])){ $mime = 'application/octet-stream'; $emLinha = true; header('Content-Type: '.$mime); header("Content-Security-Policy: default-src 'none'"); }
      /* O navegador guarda a cópia, mas pergunta a cada abertura (no-cache):
         a permissão acima é conferida toda vez e, se o arquivo não mudou,
         a resposta é só um 304, sem baixar de novo. A VPS entrega devagar
         (~100 KB/s), e isso fazia toda abertura esperar o arquivo inteiro. */
      $etag = '"'.md5($caminho.'|'.filesize($caminho).'|'.filemtime($caminho).'|'.$mime).'"';
      /* Print de novidade não muda: o navegador guarda por 1 dia sem nem perguntar. */
      header('Cache-Control: '.($novidade ? 'private, max-age=86400' : 'private, no-cache'));
      header('ETag: '.$etag);
      if(trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag){ http_response_code(304); exit; }
      header('Content-Length: '.filesize($caminho));
      header('Content-Disposition: '.($emLinha ? 'inline' : 'attachment').'; filename="'.
        preg_replace('/[^\x20-\x7E]/', '_', $nome).'"; filename*=UTF-8\'\''.rawurlencode($nome));
      readfile($caminho);
      exit;
    }

    $corpo = $_POST;
    if(!$corpo){
      $j = json_decode(file_get_contents('php://input'), true);
      $corpo = is_array($j) ? $j : array();
    }
    if($acao !== 'eu' && $acao !== 'painel' && substr($acao, -6) !== '_lista' && substr($acao, -8) !== '_detalhe'
       && $_SERVER['REQUEST_METHOD'] !== 'POST') $json(array('ok'=>false, 'erro'=>'Use POST.'));

    if(substr($acao, 0, 5) === 'push_') $json(array('ok'=>true) + sgi_push_acao($db, $uid, $acao, $corpo));
    $res = sgi_executar($db, $uid, $acao, $corpo, $_FILES);
    /* Trocou a própria senha: esta sessão continua (as outras caem). */
    if($acao === 'minha_senha'){ @session_start(); $sgiMarca($uid); session_write_close(); }
    /* Mexeu num documento ou na agenda: os avisos saem logo depois da
       resposta; nos outros pedidos, no máximo a cada 5 minutos. */
    $mexeu = ((strpos($acao, 'doc_') === 0 || strpos($acao, 'reg_') === 0 || strpos($acao, 'oc_') === 0 || strpos($acao, 'acao_') === 0)
      && !preg_match('/_(lista|detalhe|agenda)$/', $acao)) || $acao === 'novidade_salvar';
    $push = sgi_push_vez($db, $acao);   /* avisos do Windows (sgi_push.php) */
    if(!$mexeu && !$push && !sgi_avisos_hora($db)) $json(array('ok'=>true) + $res);
    sgi_responder_e_seguir(json_encode(array('ok'=>true) + $res, JSON_UNESCAPED_UNICODE));
    if($push){ try { sgi_push_rodada($db); } catch(Throwable $e){ error_log('[sgi push] '.$e->getMessage()); } }
    sgi_avisos_talvez($db, $mexeu);
    exit;
  } catch(SgiErro $e){
    $json(array('ok'=>false, 'erro'=>$e->getMessage()));
  } catch(Throwable $e){
    error_log('[sgi] '.$e->getMessage().' em '.$e->getFile().':'.$e->getLine());
    $json(array('ok'=>false, 'erro'=>'Erro interno do SGI. Tente de novo; se continuar, avise o suporte (horário: '.date('d/m H:i').').'));
  }
}
