<?php
// Standalone deterministic unit checks with minimal WordPress and HTTP doubles.
// Invoke from the shell: php tests/check.php
if (PHP_SAPI !== 'cli' && !defined('FF_TEST_RUNNER')) { http_response_code(404); exit; }
define('ABSPATH',__DIR__);
define('MINUTE_IN_SECONDS',60);
define('FINANCEFLOW_OPENROUTER','mock-key');
function add_action(...$args) {}
function add_shortcode(...$args) {}
function wp_json_encode($value,$flags=0) { return json_encode($value,$flags); }
function sanitize_textarea_field($value) { return strip_tags($value); }
function wp_html_excerpt($value,$length,$more='') {
    return strlen($value)>$length?substr($value,0,$length) . $more:$value;
}
function get_current_user_id() { return 41; }
function current_user_can($cap) { return in_array($cap,$GLOBALS['caps'] ?? [],true); }
function get_option($name,$fallback='') { return $GLOBALS['options'][$name] ?? $fallback; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key,$value,$expiry) { $GLOBALS['cache'][$key]=$value; }
function wp_safe_remote_request($url,$args) { return ($GLOBALS['http'])($url,$args); }
function is_wp_error($response) { return false; }
function wp_remote_retrieve_response_code($response) { return $response[0]; }
function wp_remote_retrieve_body($response) { return json_encode($response[1]); }
function check($condition,$name) {
    if (!$condition) throw new RuntimeException('FAILED: ' . $name);
    echo "PASS $name\n";
}
function rejects($call,$message) {
    try { $call(); } catch (Throwable $e) { check(str_contains($e->getMessage(),$message),$message); return; }
    check(false,$message);
}
require dirname(__DIR__) . '/includes/core.php';
require dirname(__DIR__) . '/includes/integrations.php';
require dirname(__DIR__) . '/includes/admin.php';
$example=file_get_contents(dirname(__DIR__) . '/examples/extraction.json');
$data=ff_parse_extraction($example);
check($data['total']==='1050.00' && $data['vendor']==='Example Office Supplies','mock invoice mapping');
check(ff_normal_decimal('১২৩.৫০')==='123.50','Bengali digits');
check(ff_normal_decimal('000.00')==='0.00','zero amount normalization');
check(ff_bdt('123.45','USD','126.700000')==='15641.12','fixed-point conversion and rounding');
check(ff_bdt('0.05','EUR','0.100000')==='0.01','half-cent rounding');
check(ff_bdt(null,'BDT',null)===null && ff_bdt('12.00','USD',null)===null,'missing amount or rate remains blank');
check(ff_date('2026-02-29')===null && ff_date('২০২৮-০২-২৯')==='2028-02-29','strict calendar dates');
$row=['id'=>1,'owner'=>41,'trashed'=>0,'vendor'=>'Admin correction','total'=>'12.00','currency'=>'BDT','detail'=>'{}','locked_fields'=>'["vendor","total"]'];
$m=ff_merge($row,$data,false)+$row;
check($m['vendor']==='Admin correction' && $m['total']==='12.00' && $m['invoice_number']==='TEST-001','manual fields survive late extraction');
check(ff_decode($m['detail'])['bdt']==='12.00','normalized BDT mapping');
check(ff_csv_cell('=1+1')==="'=1+1" && ff_csv_cell('-1.23',true)==='-1.23' && ff_csv_cell('অফিস')==='অফিস','CSV formula protection and Bengali text');
check(!ff_can_view($row),'unauthorized record denied');
$GLOBALS['caps']=['ff_view'];
check(ff_can_view($row) && !ff_can_view(['owner'=>2,'trashed'=>0]) && !ff_can_view(['owner'=>41,'trashed'=>1]),'staff sees only own active records');
$GLOBALS['caps']=['ff_manage'];
check(ff_can_view(['owner'=>17,'trashed'=>1]),'manager can view Trash');
rejects(fn()=>ff_parse_extraction('{"invoice_number":"test"}'),'incomplete schema');
rejects(fn()=>ff_normalize('currency','XYZ'),'supported three-letter currency');
$GLOBALS['options']['ff_settings']=['provider'=>'openrouter','model'=>'example/paid','free_only'=>true];
$calls=[];
$GLOBALS['http']=static function ($url,$args) use (&$calls) {
    $calls[]=$url;
    if (str_ends_with($url,'/key')) return [200,[]];
    if (str_ends_with($url,'/models')) return [200,['data'=>[
        ['id'=>'example/paid','architecture'=>['input_modalities'=>['image']],'pricing'=>['prompt'=>'1','completion'=>'1']],
        ['id'=>'example/model:free','architecture'=>['input_modalities'=>['image']],'pricing'=>['prompt'=>'0','completion'=>'0']]
    ]]];
    throw new RuntimeException('Unexpected paid inference.');
};
rejects(fn()=>ff_extract($row+['mime'=>'image/png']),'Free-only mode requires');
check(count($calls)===2,'free-only mode never submitted an inference request');

final class MockDatabase {
    public $prefix='wp_';
    public function update($table,$fields,$where) { $GLOBALS['drive_state']=array_merge($GLOBALS['drive_state'] ?? [],$fields); return 1; }
    public function prepare($sql,...$args) { return [$sql,$args]; }
    public function get_var($query) {
        if (($query[1][1] ?? null)===0) return base64_encode('dummy file bytes');
        return null;
    }
}
$GLOBALS['wpdb']=new MockDatabase();
$GLOBALS['cache']['ff_google_access']='test-access-token';
$GLOBALS['options']['ff_settings']=['folder'=>'folder123','sheet'=>'sheet123','tab'=>'Transactions'];
$GLOBALS['drive_state']=[];
$stored=false;
$rows=[['Transaction reference']];
$appends=0;
$uploads=0;
$GLOBALS['http']=static function($url,$args) use (&$stored,&$rows,&$appends,&$uploads) {
    $path=parse_url($url,PHP_URL_PATH);
    if (str_ends_with($path,'/generateIds')) return [200,['ids'=>['file123']]];
    if (str_contains($path,'/upload/')) { $stored=true; $uploads++; return [200,['id'=>'file123']]; }
    if (str_ends_with($path,'/files/file123')) return $stored?[200,['id'=>'file123']]:[404,[]];
    if (str_ends_with($path,'/drive/v3/files')) return [200,['files'=>[['id'=>'dateFolder']]]];
    if (str_ends_with(rawurldecode($path),'!A:A')) return [200,['values'=>$rows]];
    if (str_ends_with($path,':append')) {
        $appends++;
        $values=json_decode($args['body'],true)['values'][0];
        $rows[]=[$values[0]];
        return [504,[]]; // Google accepted the write before the connection failed.
    }
    if ($args['method']==='PUT' && str_ends_with(rawurldecode($path),'!A2:S2')) return [200,[]];
    if ($args['method']==='PUT' && str_ends_with(rawurldecode($path),'!Q2')) {
        $formula=json_decode($args['body'],true)['values'][0][0];
        check($formula==='=HYPERLINK("https://drive.google.com/open?id=file123","View invoice")','Google row has an explicit clickable invoice hyperlink');
        return [200,[]];
    }
    throw new RuntimeException('Unexpected test request.');
};
$invoice=$row+['ref'=>'FF-MOCK','filename'=>'test.pdf','mime'=>'application/pdf','created'=>'2026-12-13 00:00:00','invoice_number'=>'TEST-001','invoice_date'=>'2026-12-13','description'=>'Paper','category'=>'Office','drive_id'=>'','folder_date'=>''];
rejects(fn()=>ff_google_sync($invoice),'HTTP 504');
ff_google_sync($GLOBALS['drive_state']+$invoice);
check($uploads===1 && $appends===1 && count($rows)===2,'Google retry reuses the Drive file and updates the existing Sheets row');
