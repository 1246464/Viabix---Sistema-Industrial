<?php
if (!defined('VIABIX_APP')) exit;
function firebaseAndroid(array $config): ?array {
    $project=$config['project_info']??[];
    foreach ($config['client']??[] as $client) {
        $info=$client['client_info']??[];
        if (($info['android_client_info']['package_name']??'')!=='com.viabix.app') continue;
        $app=$info['mobilesdk_app_id']??'';
        $key=$client['api_key'][0]['current_key']??'';
        $sender=$project['project_number']??'';
        if ($key && $sender && !empty($project['project_id']) && str_starts_with($app,"1:$sender:android:"))
            return ['app'=>$app,'project'=>$project['project_id'],'sender'=>$sender,'key'=>$key];
    }
    return null;
}
function firebaseSettings(): ?array {
    $config=mfaQuery('SELECT android FROM push_config WHERE id=1',[])->fetchColumn();
    return $config?json_decode($config,true):null;
}
