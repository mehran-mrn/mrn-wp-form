<?php
/** Standalone calendar transport and lifecycle checks. */
use MRN\Form\{Appointments,Appointment_API,Appointment_Admin,Validator};
define('ABSPATH',__DIR__);
define('DAY_IN_SECONDS',86400);
foreach (['database','validator','appointment-api','appointments','appointment-admin'] as $name) require __DIR__.'/../includes/class-'.$name.'.php';
function check_booking($value) { if (!$value) throw new RuntimeException('Calendar regression at '.debug_backtrace()[0]['line']); }
function wp_salt($key){return 'test';}
function wp_generate_uuid4(){return 'unit-test';}
function wp_date($format,$stamp,$tz){return (new DateTimeImmutable('@'.$stamp))->setTimezone($tz)->format($format);}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function wp_remote_retrieve_response_code($r){return $r['code'];}
function wp_remote_retrieve_body($r){return json_encode($r['body']);}
function is_wp_error($r){return false;}
function get_option($key,$default){return ['demo'=>$GLOBALS['profile']];}
function delete_transient($key){}
function get_transient($key){return false;}
function set_transient(...$args){}
function home_url(){return 'https://example.test/';}
function admin_url($url){return home_url().$url;}
function esc_url($url){return $url;}
function is_email($e){return filter_var($e,FILTER_VALIDATE_EMAIL);}
function __($s,$domain){return $s;}
function esc_html__($s,$domain){return $s;}
function esc_html_e($s,$domain){echo $s;}
function esc_html($s){return htmlspecialchars($s);}
function esc_attr($s){return htmlspecialchars($s);}
function sanitize_text_field($s){return trim($s);}
function wp_remote_request($url,$args){
 global $busy,$events;
 if(str_contains($url,'oauth2'))return ['code'=>200,'body'=>['access_token'=>'mock']];
 if(str_contains($url,'freeBusy'))return ['code'=>200,'body'=>['calendars'=>['primary'=>['busy'=>$busy]]]];
 $events[]=$args;
 if($args['method']==='DELETE')return ['code'=>204,'body'=>[]];
 return ['code'=>200,'body'=>['status'=>'confirmed','etag'=>'test']];
}
$wpdb=new class{
 public $row;
 function update($table,$args,$where,...$rest){$this->row=json_decode($args['appointment_json'],true);return 1;}
 public $prefix='test_';
 function prepare($sql,...$params){return $sql;}
 function get_var($sql){return 1;}
};
$profile=['label'=>'Test','title'=>'Meeting','email'=>'test@example.org','client'=>'demo','secret'=>Appointment_API::secret('private'),'refresh'=>Appointment_API::secret('test'),'calendar'=>'primary','active'=>true,'days'=>range(1,7),'start'=>'15:00','end'=>'16:00','duration'=>15,'notice'=>0,'gap'=>0,'horizon'=>14,'zone'=>'America/Toronto','exceptions'=>[]];
check_booking(Appointment_API::secret($profile['secret'],true)==='private');
$now=strtotime('2026-03-07 10:00 UTC');
$a=array_keys(Appointments::slots($profile,$now,[]));
check_booking(count($a)===56 && $a[4]-$a[0]===82800);
check_booking(count(Appointments::slots(array_replace($profile,['exceptions'=>['2026-03-07'],'gap'=>15]),$now,[]))===26);
check_booking(count(Appointments::slots($profile,$now,[[$a[0],$a[1]]]))===55);
$events=[];$busy=[];
$field=['label'=>'Time','type'=>'calendar','key'=>'booking','schedule'=>'demo','guestEmail'=>'email','guestPhone'=>'tel','required'=>true];
$values=['values'=>['email'=>'guest@example.com','tel'=>'1234567']];
$r=$values;
check_booking(!Appointments::validate([$field],[],$r,new Validator()) && isset($r['errors']['booking']));
$time=array_key_first(Appointments::available($profile));
$record=Appointments::validate([$field],['booking'=>$time],$values,new Validator());
check_booking($record && empty($values['errors']));
ob_start();Appointments::render($field,'example');$html=ob_get_clean();
check_booking(str_contains($html,'data-schedule-zone="' . $profile['zone'] . '"'));
check_booking(str_contains($html,'mrnf[booking]') && !str_contains($html,'private'));
check_booking(!Appointments::commit(0,$record));
$busy=null;
check_booking(!Appointments::commit(1,$record));
$busy=[['start'=>gmdate('c',$time),'end'=>gmdate('c',$time+900)]];
check_booking(!Appointments::commit(1,$record) && !$events);
check_booking($wpdb->row['status']==='pending' && $wpdb->row['label']===wp_date('D, M j, Y g:i A T',$time,new DateTimeZone($profile['zone'])));
$busy=[];
check_booking(Appointments::commit(1,$record) && $wpdb->row['status']==='confirmed');
check_booking(!str_contains($events[0]['body'],'1234567') && str_contains($events[0]['body'],'guest@example.com'));
$move=$wpdb->row;
$move['time']+=900;
check_booking(Appointments::commit(1,$move,'PATCH') && $events[1]['headers']['If-Match']==='test');
check_booking(Appointments::commit(1,$wpdb->row,'DELETE') && $wpdb->row['status']==='cancelled');
check_booking(str_contains(Appointment_Admin::guide(),'Booking pages') && str_contains(Appointment_Admin::guide(),'Calendar API'));
echo "Appointment tests passed.\n";
$custom = array_replace($profile,[
 'days'=>range(1,6),'horizon'=>7,'start'=>'15:00','end'=>'20:30',
 'windows'=>[1=>[['15:00','15:30'],['16:00','18:00'],['20:00','20:30']],3=>[['15:00','17:00']],6=>[['12:00','17:00']]],
]);
$weekly=Appointments::slots($custom,strtotime('2027-01-11 08:00 UTC'),[]);
check_booking(count($weekly)===106 && !isset($weekly[strtotime('2027-01-11 20:30 UTC')]) && isset($weekly[strtotime('2027-01-12 01:15 UTC')]));
check_booking(!isset($weekly[strtotime('2027-01-13 22:00 UTC')]) && isset($weekly[strtotime('2027-01-16 17:00 UTC')]));
echo "Weekly hours passed.\n";
