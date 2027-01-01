<?php
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../api/config.php';
require __DIR__.'/../api/lib/push.php';
$box=mfaQuery('SELECT cofre FROM push_config WHERE id=1',[])->fetchColumn();
if (!$box) exit;
$key=sodium_crypto_generichash('firebase-admin',mfaKey());
$account=json_decode(sodium_crypto_secretbox_open(substr($box,24),substr($box,0,24),$key),true,512,JSON_THROW_ON_ERROR);
pushBatch(fn($msg)=>pushSend($msg,$account));
