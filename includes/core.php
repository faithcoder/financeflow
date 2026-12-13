<?php
defined('ABSPATH') || exit;

function ff_table(string $suffix = ''): string {
    global $wpdb;
    return $wpdb->prefix . 'financeflow' . $suffix;
}
function ff_install(): void {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = ff_table();
    $files = ff_table('_files');
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
id bigint unsigned NOT NULL AUTO_INCREMENT,
ref varchar(40) NOT NULL,
request_key char(64) NOT NULL,
owner bigint unsigned NOT NULL,
hash char(64) NOT NULL,
filename varchar(255) NOT NULL,
mime varchar(50) NOT NULL,
created datetime NOT NULL,
updated datetime NOT NULL,
invoice_date date DEFAULT NULL,
invoice_number varchar(190) NOT NULL DEFAULT '',
vendor varchar(190) NOT NULL DEFAULT '',
description text NOT NULL,
category varchar(190) NOT NULL DEFAULT '',
currency varchar(3) NOT NULL DEFAULT '',
total decimal(20,2) DEFAULT NULL,
detail longtext NOT NULL,
locked_fields text NOT NULL,
trashed tinyint NOT NULL DEFAULT 0,
duplicate tinyint NOT NULL DEFAULT 0,
ai_state varchar(16) NOT NULL DEFAULT 'disabled',
ai_attempts int NOT NULL DEFAULT 0,
ai_due bigint NOT NULL DEFAULT 0,
ai_error varchar(255) NOT NULL DEFAULT '',
sync_state varchar(16) NOT NULL DEFAULT 'disabled',
sync_attempts int NOT NULL DEFAULT 0,
sync_due bigint NOT NULL DEFAULT 0,
sync_error varchar(255) NOT NULL DEFAULT '',
drive_id varchar(220) NOT NULL DEFAULT '',
drive_link varchar(500) NOT NULL DEFAULT '',
folder_date varchar(10) NOT NULL DEFAULT '',
revision bigint NOT NULL DEFAULT 1,
PRIMARY KEY  (id),
UNIQUE KEY ref (ref),
UNIQUE KEY request_key (request_key),
KEY invoice_date (invoice_date),
KEY hash (hash),
KEY created (created)
) ENGINE=InnoDB $collation;");
    dbDelta("CREATE TABLE $files (
invoice_id bigint unsigned NOT NULL,
part int unsigned NOT NULL,
payload mediumblob NOT NULL,
PRIMARY KEY  (invoice_id,part)
) ENGINE=InnoDB $collation;");
    $caps = ['ff_submit', 'ff_view', 'ff_manage', 'ff_export', 'ff_integrations'];
    $admin = get_role('administrator');
    foreach ($caps as $cap) if ($admin) $admin->add_cap($cap);
    add_role('ff_invoice_staff', 'Invoice Staff', ['read'=>true, 'ff_submit'=>true, 'ff_view'=>true]);
    update_option('ff_schema', '1');
}

function ff_settings(): array {
    return (array)get_option('ff_settings', []);
}
function ff_now(): string { return gmdate('Y-m-d H:i:s'); }
function ff_local(string $utc, string $format = 'Y-m-d H:i:s'): string {
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Dhaka'))->format($format);
}
function ff_json($value): string { return wp_json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?: '{}'; }
function ff_decode(string $value): array { return (array)json_decode($value, true); }
function ff_get(int $id): ?array {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . ff_table() . ' WHERE id=%d', $id), ARRAY_A) ?: null;
}
function ff_can_view(?array $row): bool {
    return $row && (current_user_can('ff_manage') || (current_user_can('ff_view') && !$row['trashed'] && (int)$row['owner'] === get_current_user_id()));
}
function ff_update(int $id, array $data): void {
    global $wpdb;
    if ($wpdb->update(ff_table(), $data, ['id'=>$id]) === false) throw new RuntimeException('Could not save the transaction.');
}
function ff_date($value): ?string {
    $value = ff_digits(trim((string)$value));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)) return null;
    return (int)$m[1] >= 1000 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $value : null;
}
function ff_digits(string $value): string {
    return strtr($value, array_combine(preg_split('//u','০১২৩৪৫৬৭৮৯',-1,PREG_SPLIT_NO_EMPTY), str_split('0123456789')));
}
function ff_decimal($value, int $places = 2, int $whole = 12): ?string {
    $value = ff_digits(trim((string)$value));
    if (!preg_match('/^(-?)(\d{1,' . $whole . '})(?:\.(\d{1,' . $places . '}))?$/D', $value, $m)) return null;
    return $m[1] . (ltrim($m[2], '0') ?: '0') . '.' . str_pad($m[3] ?? '', $places, '0');
}
function ff_normal_decimal($v, int $p = 2, int $w = 12): ?string {
    return ff_decimal($v, $p, $w);
}
function ff_currency($value): string {
    $value = strtoupper(trim((string)$value));
    if (in_array($value, ['৳','টাকা','TK','TAKA'], true)) return 'BDT';
    $codes = 'AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VES VND VUV WST XAF XCD XOF XPF YER ZAR ZMW';
    return in_array($value, explode(' ', $codes), true) ? $value : '';
}
function ff_bdt(?string $total, string $currency, ?string $rate): ?string {
    if ($total === null || $currency === '') return null;
    if ($currency === 'BDT') return $total;
    if ($rate === null || str_starts_with($rate, '-') || !preg_match('/[1-9]/', $rate)) return null;
    $a = strrev(str_replace(['-','.'], '', $total));
    $b = strrev(str_replace('.', '', $rate));
    $digits = array_fill(0, strlen($a) + strlen($b) + 1, 0);
    for ($i=0; $i<strlen($a); $i++) for ($j=0; $j<strlen($b); $j++) $digits[$i+$j] += (int)$a[$i] * (int)$b[$j];
    $digits[5] += 5; // Round from six exchange-rate decimal places to cents.
    for ($i=0; $i<count($digits)-1; $i++) {
        $digits[$i+1] += intdiv($digits[$i], 10);
        $digits[$i] %= 10;
    }
    $cents = str_pad(ltrim(substr(implode('', array_reverse($digits)), 0, -6), '0'), 3, '0', STR_PAD_LEFT);
    return (str_starts_with($total, '-') && preg_match('/[1-9]/', $cents) ? '-' : '') . substr($cents, 0, -2) . '.' . substr($cents, -2);
}
function ff_fields(): array {
    return ['invoice_date','invoice_number','vendor','customer','description','category','currency','subtotal','tax','discount','total','amount_due','rate','notes','line_items'];
}
function ff_normalize(string $key, $value) {
    if ($key === 'line_items') {
        if (is_string($value)) {
            if (trim($value) === '') return [];
            $value = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        }
        if ($value === null) return [];
        if (!is_array($value) || !array_is_list($value) || count($value)>500) throw new RuntimeException('Line items must be a JSON list of up to 500 entries.');
        $items=[];
        foreach ($value as $item) {
            if (!is_array($item)) throw new RuntimeException('Invalid line item.');
            $items[]=['description'=>ff_normalize('description',$item['description'] ?? ''),'quantity'=>ff_normal_decimal($item['quantity'] ?? '',4),'unit_price'=>ff_normal_decimal($item['unit_price'] ?? '',4),'line_total'=>ff_normal_decimal($item['line_total'] ?? '')];
        }
        return $items;
    }
    if (!is_scalar($value) && $value !== null) throw new RuntimeException('Invalid invoice field.');
    $value = trim((string)$value);
    if ($key === 'invoice_date') return $value === '' ? null : (ff_date($value) ?? throw new RuntimeException('Use a valid invoice date in YYYY-MM-DD format.'));
    if ($key === 'currency') return $value === '' ? '' : (ff_currency($value) ?: throw new RuntimeException('Use a supported three-letter currency code.'));
    if (in_array($key, ['subtotal','tax','discount','total','amount_due','rate'], true)) {
        if ($value === '') return null;
        $number = $key === 'rate' ? ff_normal_decimal($value,6,8) : ff_normal_decimal($value);
        if ($number === null || ($key === 'rate' && ($number[0] === '-' || !preg_match('/[1-9]/',$number)))) throw new RuntimeException('Invalid decimal value for ' . $key . '.');
        return $number;
    }
    $clean = sanitize_textarea_field($value);
    return function_exists('mb_substr') ? mb_substr($clean, 0, in_array($key,['description','notes'],true) ? 12000 : 180) : wp_html_excerpt($clean, in_array($key,['description','notes'],true) ? 12000 : 180, '');
}
function ff_merge(array $row, array $fields, bool $manual): array {
    $detail = ff_decode($row['detail'] ?? '{}');
    $locked = ff_decode($row['locked_fields'] ?? '[]');
    $data = [];
    foreach (ff_fields() as $key) {
        if (!array_key_exists($key,$fields) || (!$manual && in_array($key,$locked,true))) continue;
        $value = ff_normalize($key,$fields[$key]);
        if (in_array($key,['invoice_date','invoice_number','vendor','description','category','currency','total'],true)) $data[$key]=$value;
        else $detail[$key]=$value;
        if ($manual) $locked[]=$key;
    }
    $merged=$data+$row;
    $detail['bdt']=ff_bdt($merged['total'] ?? null,$merged['currency'] ?? '',$detail['rate'] ?? null);
    return $data+['detail'=>ff_json($detail),'locked_fields'=>ff_json(array_values(array_unique($locked)))];
}
function ff_duplicate(array $row): bool {
    global $wpdb;
    $table=ff_table();
    return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE id<>%d AND trashed=0 AND (hash=%s OR (%s<>'' AND %s<>'' AND vendor=%s AND invoice_number=%s)) LIMIT 1",
        $row['id'] ?? 0,$row['hash'],$row['vendor'] ?? '',$row['invoice_number'] ?? '',$row['vendor'] ?? '',$row['invoice_number'] ?? ''));
}
function ff_max_bytes(): int { return max(1,min(20,(int)(ff_settings()['max_mb'] ?? 8)))*1024*1024; }
function ff_upload(WP_REST_Request $request) {
    global $wpdb;
    try {
        $owner=get_current_user_id();
        $token=(string)$request->get_param('request_key');
        if (!preg_match('/^[a-z0-9-]{20,80}$/iD',$token)) throw new RuntimeException('Missing upload reference. Refresh and try again.');
        $key=hash('sha256',$owner . ':' . $token);
        $table=ff_table();
        $existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE request_key=%s",$key),ARRAY_A);
        if ($existing) return ff_summary($existing);
        $files=$request->get_file_params();
        $file=$files['invoice'] ?? [];
        $path=$file['tmp_name'] ?? '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($path)) throw new RuntimeException('Choose an invoice within the site upload limit.');
        if (filesize($path)<1 || filesize($path)>ff_max_bytes()) throw new RuntimeException('The attachment exceeds the configured file size limit or is empty.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
        $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
        if (!isset($extensions[$mime]) || ($mime!=='application/pdf' && (getimagesize($path)['mime'] ?? '')!==$mime)) throw new RuntimeException('Upload a valid JPEG, PNG, WebP, or PDF.');
        $filename=sanitize_file_name(pathinfo($file['name'],PATHINFO_FILENAME));
        $filename=wp_html_excerpt($filename ?: 'invoice',140,'') . '.' . $extensions[$mime];
        $settings=ff_settings();
        $row=['ref'=>'FF-' . wp_generate_uuid4(),'request_key'=>$key,'owner'=>$owner,'hash'=>hash_file('sha256',$path),'filename'=>$filename,'mime'=>$mime,
            'created'=>ff_now(),'updated'=>ff_now(),'description'=>'','ai_state'=>empty($settings['provider'])?'disabled':'queued','sync_state'=>empty($settings['sync'])?'disabled':'queued'];
        $input=[];
        foreach (['invoice_date','vendor','description','total','currency','notes'] as $field) {
            $value=$request->get_param($field);
            if ($value!==null && $value!=='') $input[$field]=$value;
        }
        $row=ff_merge($row,$input,true)+$row;
        $row['duplicate']=(int)ff_duplicate($row);
        $handle=fopen($path,'rb');
        if (!$handle) throw new RuntimeException('Could not open the invoice.');
        if ($wpdb->query('START TRANSACTION')===false) {
            fclose($handle);
            throw new RuntimeException('The database could not start saving the invoice. Check the WordPress database error log.');
        }
        try {
            $previous=$wpdb->suppress_errors(true);
            $inserted=$wpdb->insert($table,$row);
            $wpdb->suppress_errors($previous);
            if (!$inserted) throw new RuntimeException('Could not create the transaction. Retry with the same upload.');
            $id=(int)$wpdb->insert_id;
            $part=0;
            while (!feof($handle)) {
                $bytes=fread($handle,256*1024);
                if ($bytes===false) throw new RuntimeException('Could not read the attachment.');
                if ($bytes!=='' && !$wpdb->insert(ff_table('_files'),['invoice_id'=>$id,'part'=>$part++,'payload'=>base64_encode($bytes)])) throw new RuntimeException('Could not save the attachment.');
            }
            if ($wpdb->query('COMMIT')===false) throw new RuntimeException('Could not commit the invoice.');
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            $existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE request_key=%s",$key),ARRAY_A);
            if ($existing) return ff_summary($existing);
            throw $e;
        } finally { fclose($handle); }
        $saved=ff_get($id);
        if (!$saved) throw new RuntimeException('The invoice was written but could not be read back. Retry the same upload or check the register.');
        return new WP_REST_Response(ff_summary($saved),201);
    } catch (Throwable $e) { return new WP_Error('ff_upload',$e->getMessage(),['status'=>400]); }
}
function ff_summary(array $row): array {
    $view=ff_can_view($row);
    return ['id'=>(int)$row['id'],'ref'=>$row['ref'],'duplicate'=>(bool)$row['duplicate'],'vendor'=>$view?$row['vendor']:'',
        'total'=>$view?$row['total']:null,'currency'=>$view?$row['currency']:'','extraction'=>$row['ai_state'],
        'extraction_error'=>$view?$row['ai_error']:'',
        'poll'=>$view?rest_url('financeflow/v1/invoices/' . $row['id']):'',
        'process'=>$view && !$row['trashed']?rest_url('financeflow/v1/invoices/' . $row['id'] . '/extract'):'',
        'link'=>$view?admin_url('admin.php?page=financeflow&id=' . $row['id']):''];
}
add_action('rest_api_init', static function () {
    register_rest_route('financeflow/v1','/invoices',['methods'=>'POST','callback'=>'ff_upload','permission_callback'=>static fn()=>current_user_can('ff_submit')]);
    register_rest_route('financeflow/v1','/invoices/(?P<id>\d+)',['methods'=>'GET','callback'=>static fn($r)=>ff_summary(ff_get((int)$r['id'])),
        'permission_callback'=>static fn($r)=>ff_can_view(ff_get((int)$r['id']))]);
    register_rest_route('financeflow/v1','/invoices/(?P<id>\d+)/extract',[
        'methods'=>'POST',
        'permission_callback'=>static function ($r) {
            $row=ff_get((int)$r['id']);
            return ff_can_view($row) && !$row['trashed'];
        },
        'callback'=>static function ($r) {
            $id=(int)$r['id'];
            // Resume an already queued extraction only; this does not enqueue a new billable job.
            ff_queue($id);
            $row=ff_get($id);
            return ff_can_view($row)?ff_summary($row):new WP_Error('ff_missing','Invoice is unavailable.',['status'=>404]);
        }
    ]);
});
// Use the authenticated WordPress AJAX endpoint for the browser intake.
add_action('wp_ajax_ff_invoice_upload',static function () {
    if (!current_user_can('ff_submit') || !check_ajax_referer('ff_invoice_intake','_ajax_nonce',false)) {
        wp_send_json_error(['message'=>'Your session expired or you cannot upload invoices. Sign in and reopen the upload page.'],403);
    }
    $request=new WP_REST_Request('POST');
    $request->set_body_params(wp_unslash($_POST));
    $request->set_file_params($_FILES);
    $result=ff_upload($request);
    if (is_wp_error($result)) wp_send_json_error(['message'=>$result->get_error_message()],400);
    wp_send_json_success($result instanceof WP_REST_Response?$result->get_data():$result,201);
});
add_action('wp_ajax_ff_invoice_status',static function () {
    $id=absint($_POST['id'] ?? 0);
    $row=ff_get($id);
    if (!check_ajax_referer('ff_invoice_intake','_ajax_nonce',false) || !ff_can_view($row)) {
        wp_send_json_error(['message'=>'Invoice status is unavailable for this session.'],403);
    }
    if (!$row['trashed'] && ($_POST['process'] ?? '')==='1') ff_queue($id);
    $row=ff_get($id);
    if (!ff_can_view($row)) wp_send_json_error(['message'=>'Invoice is unavailable.'],404);
    wp_send_json_success(ff_summary($row));
});
function ff_file_parts(int $id): Generator {
    global $wpdb;
    $table=ff_table('_files');
    for ($i=0;;$i++) {
        $part=$wpdb->get_var($wpdb->prepare("SELECT payload FROM $table WHERE invoice_id=%d AND part=%d",$id,$i));
        if ($part===null) break;
        yield base64_decode($part,true);
    }
    if ($i===0) throw new RuntimeException('Stored attachment is missing.');
}
function ff_file_url(int $id): string { return admin_url('admin-post.php?action=ff_file&id=' . $id); }
add_action('admin_post_ff_file',static function () {
    $row=ff_get((int)($_GET['id'] ?? 0));
    if (!ff_can_view($row)) wp_die('Invoice is unavailable.', '', ['response'=>403]);
    nocache_headers();
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    header('Content-Type: ' . $row['mime']);
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($row['filename']));
    foreach (ff_file_parts((int)$row['id']) as $part) echo $part;
    exit;
});
