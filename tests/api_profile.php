<?php

declare(strict_types=1);

use function DartsMaster\Api\{connectApiDatabase,createSession,hashAccountPassword};

if (PHP_SAPI !== 'cli' || __DIR__ !== '/app') {
    exit(1);
}
const API_PORT = 8080;
require __DIR__ . '/api_http.php';
require __DIR__ . '/darts-private/api/Session.php';
require __DIR__ . '/darts-private/api/Password.php';

$db = connectApiDatabase();
check(in_array($db->query('SELECT DATABASE()')->fetchColumn(),
    ['darts_session_test','darts_registration_test'], true), 'base isolée');
$old = '  profil test 180  ';
$new = '  profil test 501  ';
$ids = [];
foreach (['Tir180','Autre180'] as $name) {
    $db->prepare('INSERT INTO accounts(email,password_hash,email_verified_at) VALUES (?,?,UTC_TIMESTAMP(6))')
        ->execute([$name.'@example.org',hashAccountPassword($old)]);
    $ids[] = $id = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO account_profiles(account_id,nickname) VALUES (?,?)')->execute([$id,$name]);
}
[$id,$other] = $ids;
$session = createSession($db, $id);
$second = createSession($db, $id);
$another = createSession($db, $other);
$route = 'profile.php';
$read = ['action'=>'read'];
callApi(null,405,'method_not_allowed',route:$route);
callApi($read,403,'invalid_origin',$session,$route,'https://other.example.org');
callApi($read,401,'session_expired',route:$route);
callApi($read + ['account_id'=>$other],422,'invalid_fields',$session,$route);
$profile = callApi($read,200,null,$session,$route);
check($profile['nickname']==='Tir180' && $profile['email']==='Tir180@example.org'
    && $profile['visibility']==='private' && $profile['nickname_available_at']===null
    && !isset($profile['avatar_key']) && !isset($profile['id']), 'fiche privée du titulaire');
$update = ['action'=>'update','version'=>$profile['version'],'nickname'=>'Tir180','country_code'=>'FR'];
foreach (['role','email','account_id','visibility','avatar_key'] as $key) {
    callApi($update+[$key=>'admin'],422,'invalid_fields',$session,$route);
}
callApi(['country_code'=>'ZZ']+$update,422,'invalid_country',$session,$route);
callApi(['nickname'=>'AB']+$update,422,'invalid_nickname',$session,$route);
callApi($update+['avatar'=>'invalide'],422,'invalid_avatar',$session,$route);
callApi($update,409,'profile_changed',$another,$route);
echo "OK profil privé, session, origine, champs et isolation entre comptes\n";

ob_start();
imagepng(imagecreatetruecolor(40,20));
$photo = 'data:image/png;base64,'.base64_encode(ob_get_clean());
$before = glob('/app/darts-private/avatars/*.jpg');
callApi(['nickname'=>'AUTRE180','avatar'=>$photo]+$update,409,'nickname_taken',$session,$route);
check(glob('/app/darts-private/avatars/*.jpg')===$before, 'aucune photo orpheline');
$saved = callApi(['nickname'=>" E\u{301}lo180 ",'avatar'=>$photo]+$update,200,null,$session,$route);
check($saved['nickname']==='Élo180' && $saved['country_code']==='FR'
    && str_starts_with($saved['avatar'],'data:image/jpeg;base64,')
    && abs(strtotime($saved['nickname_available_at'])-time()-2592000)<20, 'profil et date de prochain changement');
check(callApi($read,200,null,$another,$route)['avatar']===null, 'aucune photo de tiers');
callApi($update,409,'profile_changed',$second,$route);
$update['version'] = $saved['version'];
callApi($update,409,'nickname_locked',$session,$route);
$update['nickname'] = 'Élo180';
$update['country_code'] = null;
$kept = callApi($update,200,null,$second,$route);
check($kept['avatar']===$saved['avatar'] && $kept['country_code']===null, 'photo conservée');
$update['version'] = $kept['version'];
$db->exec("UPDATE account_profiles SET nickname_changed_at=UTC_TIMESTAMP(6)-INTERVAL 30 DAY WHERE account_id=$id");
$removed = callApi(['nickname'=>'Bull180','avatar'=>null]+$update,200,null,$session,$route);
check($removed['avatar']===null && glob('/app/darts-private/avatars/*.jpg')===$before, 'suppression de la photo');
echo "OK unicité, délai de 30 jours, conflit de version, pays et photo privée\n";

$db->exec("INSERT INTO password_reset_tokens(account_id,token_hash,expires_at)
    VALUES ($id,RANDOM_BYTES(32),UTC_TIMESTAMP(6)+INTERVAL 30 MINUTE)");
$change = ['action'=>'password','current_password'=>$old,'password'=>$new,'password_confirmation'=>$new];
callApi(['password'=>'court']+$change,422,'invalid_password',$session,$route);
callApi(['password_confirmation'=>'autre']+$change,422,'password_mismatch',$session,$route);
callApi(['current_password'=>trim($old)]+$change,403,'wrong_password',$session,$route);
callApi(['password'=>$old,'password_confirmation'=>$old]+$change,422,'unchanged_password',$session,$route);
callApi($change,200,null,$session,$route,clearCookie:true);
callApi($read,401,'session_expired',$session,$route);
callApi($read,401,'session_expired',$second,$route);
check(callApi($read,200,null,$another,$route)['nickname']==='Autre180', 'autre compte préservé');
check($db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE account_id=$id AND open_slot=1")->fetchColumn()===0,
    'lien de récupération révoqué');
check(password_verify($new,$db->query("SELECT password_hash FROM accounts WHERE id=$id")->fetchColumn()),'nouvelle empreinte');
for ($i=0; $i<8; $i++) {
    callApi(['current_password'=>'essai']+$change,403,'wrong_password',$another,$route);
}
callApi($change,429,'rate_limited',$another,$route);
echo "OK changement du mot de passe, sessions, liens et limitation par compte\n";
