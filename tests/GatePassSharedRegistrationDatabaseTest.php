<?php
// Real controller, password verifier and database; isolated fixtures, no delivery.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
define('FCPATH', getcwd() . DIRECTORY_SEPARATOR);
define('ENVIRONMENT', 'development');
define('CI_DEBUG', true);
require 'app/Config/Paths.php';
require 'system/Boot.php';
class SharedRegistrationBoot extends CodeIgniter\Boot {
    static function init(): void {
        static::definePathConstants(new Config\Paths()); static::loadConstants();
        static::loadCommonFunctions(); static::loadAutoloader();
    }
}
SharedRegistrationBoot::init();
helper(['general','plugin','date_time','safe_serialization','url','language','form']);
require_once APPPATH . 'ThirdParty/PHP-Hooks/php-hooks.php';
config('Rise')->app_settings_array = ['language'=>'english','sms_notifications_enabled'=>'0'];
putenv('PODC_RECAPTCHA_ENABLED=false');
$port = (int)(getenv('GATE_PASS_TEST_DB_PORT') ?: 3306);
$mysqli = new mysqli('127.0.0.1','root','','',$port);
$name = 'codex_gp_shared_' . bin2hex(random_bytes(6));
$mysqli->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($mysqli,$name): void {
    if (preg_match('/^codex_gp_shared_[a-f0-9]{12}$/D',$name)) { $mysqli->query("DROP DATABASE `$name`"); }
});
$mysqli->select_db($name);
foreach (['users','gate_pass_users','vendor_users','vendor_contacts','activity_logs'] as $table) {
    $mysqli->query("CREATE TABLE `pod_$table` LIKE bedotscpanel_poderp.`pod_$table`");
}
config('Database')->default = array_merge(config('Database')->default,
    ['hostname'=>'127.0.0.1','username'=>'root','password'=>'','database'=>$name,'port'=>$port,'DBPrefix'=>'pod_','DBDebug'=>true]);
$db = db_connect('default');
$checks = 0;
$check = static function (bool $ok,string $label) use (&$checks): void {
    $checks++; if (!$ok) { throw new RuntimeException($label); }
};
$password = 'SharedAccess!2026';
$addUser = static function (string $email,array $extra=[]) use ($db,$password): int {
    $db->table('users')->insert(array_merge(['first_name'=>'Original','last_name'=>'Person','email'=>$email,
        'phone'=>'+96800000000','password'=>password_hash($password,PASSWORD_DEFAULT),
        'user_type'=>'staff','role_id'=>0,'is_admin'=>0,'status'=>'active','disable_login'=>0,'deleted'=>0,'language'=>''],$extra));
    return (int)$db->insertID();
};
$testIp = '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
$save = static function (string $email,array $extra=[]) use ($db,$password,$testIp): array {
    $post = array_merge(['first_name'=>'Replacement','last_name'=>'Ignored','email'=>$email,
        'phone_country_code'=>'+968','phone_local'=>'00000001','emergency_country_code'=>'+968',
        'emergency_local'=>'00000002','otp_channel'=>'phone','password'=>$password,'password_confirm'=>''],$extra);
    if (!array_key_exists('captcha_answer', $extra)) {
        $challenge = (new App\Libraries\Gate_pass_captcha())->issue();
        $post['captcha_id'] = $challenge['id'];
        // The test plays the applicant. Only the server-side fixture can inspect the expected digits.
        $post['captcha_answer'] = session()->get('gate_pass_registration_challenges')[$challenge['id']]['answer'];
    }
    $app = config('App');
    $request = new CodeIgniter\HTTP\IncomingRequest($app,new CodeIgniter\HTTP\SiteURI($app),null,new CodeIgniter\HTTP\UserAgent());
    $request->setMethod('POST'); $request->setHeader('X-Requested-With','XMLHttpRequest');
    $request->setGlobal('server', ['REMOTE_ADDR' => $testIp]);
    $request->setGlobal('post',$post); $request->setGlobal('request',$post); $request->setLocale('english');
    Config\Services::injectMock('request',$request); Config\Services::resetSingle('validation');
    $controller = (new ReflectionClass(App\Controllers\Guest_gate_pass::class))->newInstanceWithoutConstructor();
    $controller->initController($request,new CodeIgniter\HTTP\Response($app),service('logger'));
    $property = new ReflectionProperty($controller,'db'); $property->setAccessible(true); $property->setValue($controller,$db);
    $controller->Users_model = new App\Models\Users_model();
    ob_start();
    try { $controller->save(); $output = ob_get_contents(); } finally { ob_end_clean(); }
    return json_decode($output,true,512,JSON_THROW_ON_ERROR);
};
$snapshot = static function () use ($db): array {
    $result=[];
    foreach (['users','gate_pass_users','vendor_users','vendor_contacts'] as $table) {
        $result[$table]=$db->table($table)->orderBy('id')->get()->getResultArray();
    }
    return $result;
};
$captcha = new App\Libraries\Gate_pass_captcha();
$challenge = $captcha->issue();
$digits = session()->get('gate_pass_registration_challenges')[$challenge['id']]['answer'];
$audio = $captcha->audio($challenge['id']);
$check(str_starts_with($audio, 'RIFF') && substr($audio, 8, 4) === 'WAVE', 'Spoken challenge is a WAV recording');
$check(unpack('V', substr($audio, 40, 4))[1] === strlen($audio) - 44, 'WAV length matches the generated samples');
$check($captcha->audio($challenge['id']) === $audio, 'Replaying a challenge preserves its spoken rendition');
$second = $captcha->issue();
$entries = session()->get('gate_pass_registration_challenges');
$entries[$second['id']]['answer'] = $digits;
session()->set('gate_pass_registration_challenges', $entries);
$check($captcha->audio($second['id']) !== $audio, 'Separate challenges render the same answer differently');
$check($captcha->verify($challenge['id'], $digits) === null, 'The supplied correct digits verify once');
$check($captcha->verify($challenge['id'], $digits) === 'gp_captcha_expired', 'A used challenge cannot be replayed');
$check($captcha->audio($challenge['id']) === null, 'Consumed challenge is no longer served');
$challenge = $captcha->issue();
$entries = session()->get('gate_pass_registration_challenges');
$entries[$challenge['id']]['until'] = time() - 1;
session()->set('gate_pass_registration_challenges', $entries);
$check($captcha->verify($challenge['id'], $entries[$challenge['id']]['answer']) === 'gp_captcha_expired', 'Expiry is checked by the server');
$challenge = $captcha->issue();
$check($captcha->verify($challenge['id'], 'wrong') === 'gp_captcha_incorrect', 'An incorrect answer is rejected');
$check($captcha->verify($challenge['id'], 'wrong') === 'gp_captcha_expired', 'An incorrect attempt also consumes its challenge');
$before = $snapshot();
$check(!$save('challenge@example.test', ['captcha_answer'=>'', 'captcha_id'=>''])['success'], 'A missing challenge cannot create an account');
$check($before === $snapshot(), 'Challenge failure leaves accounts and memberships untouched');
$check(!$save('optional@example.test', ['emergency_local'=>'abc'])['success'], 'Malformed supplied emergency number rejected');
$check($save('optional@example.test', ['emergency_local'=>'','password_confirm'=>$password])['success'], 'Emergency number can be omitted with the default country code');
$check($db->table('users')->where('email','optional@example.test')->get()->getRow()->alternative_phone === '', 'An omitted contact stores no country-code-only number');

foreach (['owner','contact'] as $kind) {
    $email="$kind@example.test"; $id=$addUser($email);
    $db->table('vendor_users')->insert(['vendor_id'=>101,'vendor_role_id'=>1,'user_id'=>$id,'is_owner'=>$kind==='owner'?1:0,'status'=>'active','deleted'=>0]);
    $db->table('vendor_users')->insert(['vendor_id'=>102,'vendor_role_id'=>1,'user_id'=>$id,'is_owner'=>0,'status'=>'active','deleted'=>0]);
    if ($kind==='contact') {
        $db->table('vendor_contacts')->insert(['vendor_id'=>101,'user_id'=>$id,'contacts_name'=>'Contact','email'=>$email,'status'=>'approved','is_active'=>1]);
    }
    $before=$snapshot();
    $check($save($email,['password'=>'Incorrect!2026'])['success']===false,'Wrong password cannot create access');
    $check($before===$snapshot(),'Failed linking leaves every account and membership unchanged');
    $check($save(strtoupper($email))['success']===true,"$kind can link with case-insensitive email");
    $after=$snapshot();
    foreach (['users','vendor_users','vendor_contacts'] as $table) {
        $check($before[$table]===$after[$table],"$kind preserves complete $table rows");
    }
    $membership=$db->table('gate_pass_users')->where('user_id',$id)->get()->getRow();
    $check($membership && $membership->status==='active',"$kind has active Gate Pass access");
    $before=$snapshot();
    $check($save($email,['otp_channel'=>'email'])['success']===true,'Repeat registration succeeds');
    $check($before===$snapshot(),'Repeat changes no rows or preferences');
    $check($save($email,['password'=>'Incorrect!2026'])['success']===false,'Wrong password rejected');
    $check($before===$snapshot(),'Wrong password writes nothing');
}
foreach ([['deleted'=>1],['status'=>'inactive'],['disable_login'=>1],['user_type'=>'client']] as $i=>$state) {
    $email="blocked$i@example.test"; $addUser($email,$state); $before=$snapshot();
    $check($save($email)['success']===false,'Unavailable identity rejected');
    $check($before===$snapshot(),'Unavailable identity remains unchanged');
}
foreach (['suspended','pending','deleted'] as $state) {
    $email="$state@example.test"; $id=$addUser($email);
    $db->table('gate_pass_users')->insert(['user_id'=>$id,'username'=>$state,'status'=>$state==='deleted'?'active':$state,'deleted'=>$state==='deleted'?1:0]);
    $before=$snapshot(); $check($save($email)['success']===false,"$state membership cannot reactivate");
    $check($before===$snapshot(),'Restricted membership writes nothing');
}
$id=$addUser('staff@example.test',['is_admin'=>1,'role_id'=>5]);
$before=$snapshot()['users'];
$check($save('staff@example.test')['success']===true,'Existing staff can add requester access with their password');
$check($before===$snapshot()['users'],'Existing staff permissions and profile remain unchanged');
$addUser('ambiguous@example.test'); $addUser(' ambiguous@example.test');
$before=$snapshot();
$check($save('ambiguous@example.test')['success']===false,'Ambiguous canonical email refused');
$check($before===$snapshot(),'Ambiguous identity writes nothing');
$id=$addUser('legacy@example.test',['password'=>md5('old123')]);
$check($save('legacy@example.test',['password'=>'old123'])['success']===true,'Existing password need not meet new-account policy');
$check(password_verify('old123',$db->table('users')->where('id',$id)->get()->getRow()->password),'Legacy password securely rehashed');
$before=$snapshot();
$check($save('new@example.test')['success']===false,'New account needs password confirmation');
$check($before===$snapshot(),'Missing confirmation writes nothing');
$check($save('new@example.test',['password'=>'weak','password_confirm'=>'weak'])['success']===false,'New password policy enforced');
$check($save('new@example.test',['password_confirm'=>$password])['success']===true,'Brand-new registration still works');
$new=$db->table('users')->where('email','new@example.test')->get()->getRow();
$check($new && $new->phone==='+96800000001' && password_verify($password,$new->password),'New account stores normalized phone and password hash');
echo "Gate Pass shared registration: $checks database checks passed.\n";

