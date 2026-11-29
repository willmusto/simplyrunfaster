<?php
require __DIR__.'/../src/StripeWebhook.php';
require __DIR__.'/../src/Billing.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
function rejects($fn){try{$fn();}catch(Throwable $e){return;}throw new RuntimeException('Expected rejection');}
$db=new PDO('mysql:host=127.0.0.1;dbname=srf_fixture','root','fixture-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE users (id INT PRIMARY KEY, n INT NOT NULL) ENGINE=InnoDB");
$db->exec("INSERT INTO users VALUES (1,0)");
$db->exec("CREATE TABLE stripe_webhook_log (event_id VARCHAR(255) PRIMARY KEY,event_type VARCHAR(128),payload TEXT,received_at DATETIME,processed TINYINT) ENGINE=InnoDB");
$effect=function()use($db){$db->exec('UPDATE users SET n=n+1 WHERE id=1');};
$bad=function()use($effect){$effect();throw new RuntimeException('fixture failure');};
rejects(fn()=>StripeWebhook::process($db,'evt_fixture','test','{}',$bad));
check((int)$db->query('SELECT n FROM users')->fetchColumn()===0,'failed effect rolled back');
check((int)$db->query('SELECT processed FROM stripe_webhook_log')->fetchColumn()===0,'failed receipt retained');
check(StripeWebhook::process($db,'evt_fixture','test','{}',$effect)==='ok','retry succeeded');
check(StripeWebhook::process($db,'evt_fixture','test','{}',$effect)==='duplicate','duplicate suppressed');
check((int)$db->query('SELECT n FROM users')->fetchColumn()===1,'exactly one DB effect');
rejects(fn()=>StripeWebhook::process($db,'evt_fixture','test','{"different":1}',$effect));
$db->exec("ALTER TABLE users ENGINE=MyISAM");
rejects(fn()=>StripeWebhook::process($db,'evt_other','test','{}',$effect));
$row=['id'=>7,'stripe_customer_id'=>'cus_7'];
$session=['customer'=>'cus_7','metadata'=>['srf_user_id'=>'7'],'mode'=>'subscription','status'=>'complete','payment_status'=>'paid'];
$sub=['customer'=>'cus_7','metadata'=>['srf_user_id'=>'7']];
check(Billing::checkoutMatchesAccount($session,$sub,$row,7),'correct tenant');
check(!Billing::checkoutMatchesAccount($session,$sub,['id'=>8,'stripe_customer_id'=>'cus_8'],8),'other tenant rejected');
check(!Billing::checkoutMatchesAccount(array_replace($session,['payment_status'=>'unpaid']),$sub,$row,7),'unpaid rejected');
check(!Billing::checkoutMatchesAccount($session,array_replace($sub,['customer'=>'cus_8']),$row,7),'wrong subscription rejected');
echo "Billing: rollback, retry, duplicate, identity mismatch, engine rejection and checkout tenant binding passed.\n";
