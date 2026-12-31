<?php
if (!defined('VIABIX_MASTER_PANEL')) exit;
if ($method==='GET') {
    $from=mfaQuery('SELECT remetente FROM perfil_remetente WHERE id=1',[])->fetchColumn();
    masterReply(['remetente'=>$from?:null]);
}
$input=json_decode(file_get_contents('php://input'),true);
if (!is_array($input)) masterDenied(422);
if (!empty($input['remover'])) {
    mfaQuery('DELETE FROM perfil_remetente WHERE id=1',[]);
    masterAudit('remetente_removido');
    masterReply(['message'=>'Configuração removida. O sistema voltou a usar o envio padrão do servidor.']);
}
$from=$input['remetente']??'';
$key=$input['chave']??'';
if (!is_string($from) || !is_string($key) || strlen($from)>254 || !filter_var($from,FILTER_VALIDATE_EMAIL)
    || !preg_match('/^SG\.[A-Za-z0-9_-]{10,100}\.[A-Za-z0-9_-]{20,200}$/D',$key)) {
    masterReply(['message'=>'Confira o remetente e a chave do SendGrid.'],422);
}
if (!viabixCheckIpRateLimit('master_envio',5,300)['allowed']) masterReply(['message'=>'Aguarde cinco minutos.'],429);
$to=mfaQuery('SELECT email FROM plataforma_master WHERE id=1 AND ativo=1',[])->fetchColumn();
if (!$to || !filter_var($to,FILTER_VALIDATE_EMAIL)) masterDenied();
$text='Teste de envio solicitado no painel Master do Via Bix para confirmar o remetente das alterações de e-mail.';
$sent=viabixSendEmailSendGrid(['to'=>$to,'from'=>$from,'from_name'=>'Via Bix','subject'=>'Via Bix - Teste de envio',
    'text'=>$text,'html'=>'<p>'.$text.'</p>'],$key);
if (!$sent['success']) masterReply(['message'=>'O SendGrid não confirmou o envio. Confira a chave, a permissão Mail Send e o remetente verificado. Nada foi alterado.'],502);
$nonce=random_bytes(24);
$box=$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($key,'perfil|'.$from,$nonce,mfaKey());
mfaQuery('INSERT INTO perfil_remetente(id,remetente,cofre) VALUES(1,?,?) ON DUPLICATE KEY UPDATE remetente=VALUES(remetente),cofre=VALUES(cofre)',[$from,$box]);
masterAudit('remetente_configurado');
masterReply(['message'=>'O SendGrid aceitou a mensagem e a configuração foi salva. Confira a caixa de entrada do Master.']);
