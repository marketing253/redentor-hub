<?php
/* ============================================================
   testes/servidor_clientes.php — o SGI de clientes da 8ON no PC,
   sem Apache: faz o papel da regra /c/<slug>/ do .htaccess.

     set SGI_CENTRAL_CHAVE=uma-chave-de-teste-com-24-caracteres
     set SGI_CLIENTES_DADOS=%TEMP%\sgi_clientes
     php -S 127.0.0.1:8091 testes/servidor_clientes.php

   Cadastro: POST http://127.0.0.1:8091/central.php (cabeçalho X-Central-Chave)
   Tela do cliente: http://127.0.0.1:8091/c/<slug>/
   ============================================================ */
$caminho = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
chdir(dirname(__DIR__));
if(preg_match('#^/c/[a-z0-9-]{1,40}(/.*)?$#', $caminho)){ require dirname(__DIR__).'/sgi_cliente.php'; return true; }
if($caminho === '/central.php'){ require dirname(__DIR__).'/central.php'; return true; }
http_response_code(404); echo 'Só /c/<slug>/ e /central.php neste servidor de teste.';
return true;
