<?php
defined('ABSPATH') || exit;

function ff_guard(string $cap,string $nonce): void {
    if (!current_user_can($cap)) wp_die('Access denied.', '', ['response'=>403]);
    check_admin_referer($nonce);
}
function ff_input(string $key): string {
    return isset($_POST[$key]) && is_string($_POST[$key])?sanitize_textarea_field(wp_unslash($_POST[$key])):'';
}
function ff_notice(string $message): void { set_transient('ff_notice_' . get_current_user_id(),$message,120); }
function ff_show_notice(): void {
    $key='ff_notice_' . get_current_user_id();
    $message=get_transient($key);
    if ($message) { delete_transient($key); echo '<div class="notice notice-info"><p>' . esc_html($message) . '</p></div>'; }
}
function ff_redirect(string $query=''): never {
    wp_safe_redirect(admin_url('admin.php?page=financeflow' . $query)); exit;
}
add_action('admin_menu',static function () {
    $cap=current_user_can('ff_manage')?'ff_manage':'ff_view';
    add_menu_page('FinanceFlow','FinanceFlow',$cap,'financeflow','ff_admin','dashicons-media-spreadsheet');
    if (!current_user_can($cap) && current_user_can('ff_submit'))
        add_menu_page('Upload invoice','FinanceFlow','ff_submit','financeflow-upload','ff_upload_page','dashicons-media-spreadsheet');
    else add_submenu_page('financeflow','Upload invoice','Upload invoice','ff_submit','financeflow-upload','ff_upload_page');
    add_submenu_page('financeflow','FinanceFlow Settings','Settings','ff_integrations','financeflow-settings','ff_settings_page');
});
add_action('admin_enqueue_scripts',static function ($hook) {
    if (str_contains($hook,'financeflow')) wp_enqueue_style('ff-ui',plugins_url('assets/ui.css',FF_FILE),[], '1.0.0');
});
function ff_upload_page(): void { echo '<div class="wrap"><h1>Upload invoice</h1>' . ff_upload_form() . '</div>'; }
add_shortcode('financeflow_invoice_upload','ff_upload_form');
function ff_upload_form(): string {
    if (!current_user_can('ff_submit')) return '<p>Sign in with an invoice submission account to upload an invoice.</p>';
    wp_enqueue_style('ff-ui',plugins_url('assets/ui.css',FF_FILE),[],'1.0.0');
    wp_enqueue_script('ff-upload',plugins_url('assets/upload.js',FF_FILE),[],'1.0.4',true);
    ob_start();
    ?>
    <form class="ff-upload" data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('ff_invoice_intake')); ?>" data-max="<?php echo esc_attr(ff_max_bytes()); ?>">
        <div class="ff-intro"><strong>Invoice intake</strong><p>Take a photo or choose an invoice. Add any details you already have.</p></div>
        <div class="ff-actions">
            <button type="button" data-select="camera">Take Photo</button>
            <button type="button" data-select="attachment">Attach File</button>
            <input type="file" data-file="camera" accept="image/jpeg,image/png,image/webp" capture="environment" hidden>
            <input type="file" data-file="attachment" accept="image/jpeg,image/png,image/webp,application/pdf" hidden>
        </div>
        <p data-filename></p><img data-preview alt="Selected invoice preview" hidden>
        <details><summary>Enter invoice details manually</summary>
            <div class="ff-grid">
                <label>Invoice date<input type="date" name="invoice_date"></label>
                <label>Vendor<input type="text" name="vendor" maxlength="180"></label>
                <label>Description<input type="text" name="description"></label>
                <label>Amount<input type="text" inputmode="decimal" name="total"></label>
                <label>Currency code<input type="text" name="currency" placeholder="BDT" maxlength="5"></label>
            </div>
        </details>
        <label>Optional note<textarea name="notes" rows="2"></textarea></label>
        <div class="ff-actions"><button type="submit">Save invoice</button><progress max="100" value="0" hidden aria-label="Invoice upload progress"></progress></div>
        <p role="status" aria-live="polite" data-status></p><a data-link hidden>Open transaction</a>
    </form>
    <?php return ob_get_clean();
}
function ff_query(array $args,bool $global=true): array {
    global $wpdb;
    $terms=['trashed=%d']; $bind=[($args['state'] ?? '')==='trash'?1:0];
    if (!$global) { $terms[]='owner=%d'; $bind[]=get_current_user_id(); }
    $get=static fn($key)=>isset($args[$key]) && is_string($args[$key])?sanitize_text_field($args[$key]):'';
    $search=$get('q');
    if ($search!=='') {
        $terms[]='(invoice_number LIKE %s OR vendor LIKE %s OR description LIKE %s OR ref LIKE %s)';
        $like='%' . $wpdb->esc_like($search) . '%';
        array_push($bind,$like,$like,$like,$like);
    }
    foreach (['vendor','category','sync_state','currency'] as $key) if ($get($key)!=='') { $terms[]="$key=%s"; $bind[]=$get($key); }
    foreach (['invoice_from'=>['invoice_date','>=',false],'invoice_to'=>['invoice_date','<=',false],
        'upload_from'=>['created','>=',true],'upload_to'=>['created','<',true]] as $key=>[$field,$op,$utc]) {
        $date=ff_date($get($key));
        if (!$date) continue;
        if ($utc) {
            $time=new DateTimeImmutable($date,new DateTimeZone('Asia/Dhaka'));
            if ($op==='<') $time=$time->modify('+1 day');
            $date=$time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        $terms[]="$field $op %s"; $bind[]=$date;
    }
    foreach (['min'=>'>=','max'=>'<='] as $key=>$op) if (($n=ff_normal_decimal($get($key)))!==null) { $terms[]="total $op CAST(%s AS DECIMAL(20,2))"; $bind[]=$n; }
    return [$wpdb->prepare(implode(' AND ',$terms),$bind),$get];
}
function ff_admin(): void {
    global $wpdb;
    $manage=current_user_can('ff_manage');
    if (!$manage && !current_user_can('ff_view')) wp_die('Access denied.', '', ['response'=>403]);
    echo '<div class="wrap ff-admin"><h1>FinanceFlow transactions</h1>';
    ff_show_notice();
    if (!empty($_GET['id'])) { ff_detail(ff_get((int)$_GET['id']),$manage); echo '</div>'; return; }
    $args=wp_unslash($_GET);
    [$where,$get]=ff_query($args,$manage);
    $table=ff_table();
    $page=max(1,(int)($args['paged'] ?? 1));
    echo '<form method="get" class="ff-filters"><input type="hidden" name="page" value="financeflow">';
    foreach (['q'=>'Search','vendor'=>'Vendor','category'=>'Category','currency'=>'Currency','invoice_from'=>'Invoice date from','invoice_to'=>'Invoice date to',
        'upload_from'=>'Upload date from','upload_to'=>'Upload date to','min'=>'Minimum original amount','max'=>'Maximum original amount'] as $field=>$label) {
        $type=str_ends_with($field,'_from') || str_ends_with($field,'_to')?'date':'text';
        echo '<label>' . esc_html($label) . '<input type="' . esc_attr($type) . '" name="' . esc_attr($field) . '" value="' . esc_attr($get($field)) . '"></label>';
    }
    foreach (['state'=>[''=>'Active','trash'=>'Trash'],'sync_state'=>[''=>'Any sync status','disabled'=>'Disabled','queued'=>'Queued','processing'=>'Processing','synced'=>'Synced','failed'=>'Failed']] as $field=>$options) {
        echo '<label>' . ($field==='state'?'Record state':'Google sync') . '<select name="' . esc_attr($field) . '">';
        foreach ($options as $value=>$label) echo '<option value="' . esc_attr($value) . '"' . selected($get($field),$value,false) . '>' . esc_html($label) . '</option>';
        echo '</select></label>';
    }
    submit_button('Apply filters','secondary','',false); echo '</form><p>';
    if (current_user_can('ff_submit')) echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=financeflow-upload')) . '">Add invoice</a> ';
    if (current_user_can('ff_export')) {
        $export=admin_url('admin-post.php?action=ff_csv');
        $filters=array_intersect_key($args,array_flip(['q','vendor','category','currency','invoice_from','invoice_to','upload_from','upload_to','min','max','state','sync_state']));
        echo '<a class="button" href="' . esc_url(wp_nonce_url(add_query_arg($filters,$export),'ff_csv')) . '">Export filtered CSV</a> ';
        echo '<a class="button" href="' . esc_url(wp_nonce_url(add_query_arg('all','1',$export),'ff_csv')) . '">Export all CSV</a>';
    }
    echo '</p><div class="ff-scroll"><table class="widefat striped"><thead><tr>';
    foreach (['Reference','Invoice date','Vendor','Description','Total','Invoice','Extraction','Google sync'] as $heading) echo '<th>' . esc_html($heading) . '</th>';
    echo '</tr></thead><tbody>';
    $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT 25 OFFSET %d",($page-1)*25),ARRAY_A);
    foreach ($rows as $row) {
        $view=admin_url('admin.php?page=financeflow&id=' . $row['id']);
        $file=ff_file_url((int)$row['id']);
        echo '<tr><td><a href="' . esc_url($view) . '">' . esc_html($row['ref']) . '</a></td>';
        foreach ([$row['invoice_date'],$row['vendor'],wp_html_excerpt($row['description'],120,'…'),trim(($row['total'] ?? '') . ' ' . $row['currency'])] as $value)
            echo '<td>' . esc_html($value ?? '') . '</td>';
        echo '<td><a href="' . esc_url($file) . '" target="_blank" rel="noopener">';
        if ($row['mime']==='application/pdf') echo 'View PDF';
        else echo '<img class="ff-thumb" loading="lazy" src="' . esc_url($file) . '" alt="View invoice image">';
        echo '</a></td><td>' . esc_html(ucfirst($row['ai_state'])) . '</td><td>' . esc_html(ucfirst($row['sync_state'])) . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="8">No matching transactions.</td></tr>';
    echo '</tbody></table></div>';
    $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");
    echo wp_kses_post(paginate_links(['total'=>max(1,(int)ceil($total/25)),'current'=>$page,'format'=>'?paged=%#%']) ?: '');
    echo '</div>';
}
function ff_detail(?array $row,bool $manage): void {
    if (!ff_can_view($row)) { echo '<p>Invoice is unavailable.</p>'; return; }
    $id=(int)$row['id']; $file=ff_file_url($id);
    $data=$row+ff_decode($row['detail']);
    echo '<p><a href="' . esc_url(admin_url('admin.php?page=financeflow')) . '">Back to transactions</a></p><h2>' . esc_html($row['ref']) . '</h2>';
    echo '<p>Uploaded ' . esc_html(ff_local($row['created'])) . ' (Dhaka) · Extraction: ' . esc_html($row['ai_state']) . ' · Google sync: ' . esc_html($row['sync_state']) . '</p>';
    foreach (['ai_error','sync_error'] as $field) if ($row[$field]) echo '<p>' . esc_html($row[$field]) . '</p>';
    if (in_array($row['ai_state'],['queued','processing'],true) && !$row['trashed'] && !empty(ff_settings()['provider'])) {
        wp_enqueue_script('ff-upload',plugins_url('assets/upload.js',FF_FILE),[],'1.0.4',true);
        echo '<div data-ff-extraction-status data-url="' . esc_url(admin_url('admin-ajax.php')) . '" data-id="' . esc_attr($id) .
            '" data-nonce="' . esc_attr(wp_create_nonce('ff_invoice_intake')) . '"><button type="button" class="button">Process invoice now</button> <span role="status"></span></div>';
    }
    if ($row['duplicate']) echo '<p><strong>Possible duplicate.</strong> Compare the vendor, invoice number, and original before using this record.</p>';
    echo '<div class="ff-detail"><section><h3>Original invoice</h3><p><a href="' . esc_url($file) . '" target="_blank" rel="noopener">Open original file</a></p>';
    if ($row['mime']!=='application/pdf') echo '<img class="ff-original" src="' . esc_url($file) . '" alt="Original invoice">';
    echo '</section><section><h3>Invoice details</h3>';
    if ($manage) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ff_record"><input type="hidden" name="id" value="' . esc_attr($id) . '"><input type="hidden" name="revision" value="' . esc_attr($row['revision']) . '">';
        wp_nonce_field('ff_record_' . $id);
    }
    echo '<div class="ff-grid">';
    foreach (ff_fields() as $key) {
        $label=match($key) {'rate'=>'BDT per unit of original currency','line_items'=>'Line items (JSON)','tax'=>'VAT / tax',default=>ucfirst(str_replace('_',' ',$key))};
        $value=$data[$key] ?? '';
        if ($key==='line_items') $value=ff_json($value ?: []);
        if (!$manage) { echo '<p><strong>' . esc_html($label) . '</strong><br>' . esc_html($value) . '</p>'; continue; }
        echo '<label>' . esc_html($label);
        if (in_array($key,['line_items','notes','description'],true)) echo '<textarea name="' . esc_attr($key) . '" rows="3">' . esc_textarea($value) . '</textarea>';
        else echo '<input type="' . ($key==='invoice_date'?'date':'text') . '" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        echo '</label>';
    }
    echo '</div><p>Total in BDT: <strong>' . esc_html($data['bdt'] ?? '—') . '</strong></p>';
    if ($manage) {
        echo '<div class="ff-actions"><button class="button button-primary" name="operation" value="save">Save changes</button>';
        if (!$row['trashed'] && !empty(ff_settings()['provider'])) echo '<button class="button" name="operation" value="extract">Re-extract</button>';
        if (!empty(ff_settings()['sync'])) echo '<button class="button" name="operation" value="sync">Retry Google sync</button>';
        if (!$row['trashed']) echo '<button class="button" name="operation" value="trash">Move to Trash</button>';
        else echo '<button class="button" name="operation" value="restore">Restore</button><label><input type="checkbox" name="confirm_delete" value="1"> Confirm permanent deletion</label><button class="button" name="operation" value="delete">Delete permanently</button>';
        echo '</div></form>';
    }
    echo '</section></div>';
}
add_action('admin_post_ff_record',static function () {
    global $wpdb;
    $id=(int)($_POST['id'] ?? 0);
    ff_guard('ff_manage','ff_record_' . $id);
    $row=ff_get($id);
    if (!$row) ff_redirect();
    try {
        $op=ff_input('operation');
        if ($op==='delete') {
            if (!$row['trashed'] || ff_input('confirm_delete')!=='1') throw new RuntimeException('Move the invoice to Trash and confirm permanent deletion.');
            if (ff_input('revision')!==(string)$row['revision'] || in_array('processing',[$row['sync_state'],$row['ai_state']],true)) throw new RuntimeException('The invoice is being updated. Refresh and try again.');
            $wpdb->query('START TRANSACTION');
            if ($wpdb->delete(ff_table(),['id'=>$id,'revision'=>$row['revision']])!==1 ||
                $wpdb->delete(ff_table('_files'),['invoice_id'=>$id])===false) {
                $wpdb->query('ROLLBACK'); throw new RuntimeException('The invoice could not be deleted.');
            }
            $wpdb->query('COMMIT');
            ff_notice('Transaction and local attachment deleted. Any Google copies were preserved.');
            ff_redirect('&state=trash');
        }
        $data=['updated'=>ff_now(),'revision'=>(int)$row['revision']+1];
        if ($op==='save') {
            if (ff_input('revision')!==(string)$row['revision']) throw new RuntimeException('The invoice changed since you opened it. Reload and apply your changes to the latest record.');
            $current=$row+ff_decode($row['detail']);
            $fields=[];
            foreach (ff_fields() as $key) {
                $value=ff_normalize($key,ff_input($key));
                $old=$current[$key] ?? (in_array($key,['invoice_date','subtotal','tax','discount','total','amount_due','rate'],true)?null:($key==='line_items'?[]:''));
                if ($value!==$old) $fields[$key]=$value;
            }
            $data+=ff_merge($row,$fields,true);
            $data['duplicate']=(int)ff_duplicate($data+$row);
        } elseif ($op==='extract' && !$row['trashed']) $data+=['ai_state'=>'queued','ai_due'=>0,'ai_attempts'=>0,'ai_error'=>''];
        elseif ($op==='trash' || $op==='restore') {
            $data['trashed']=(int)($op==='trash');
            if ($op==='trash' && $row['ai_state']==='processing') $data['ai_state']='queued';
        } elseif ($op!=='sync') throw new RuntimeException('Invalid transaction action.');
        if ($op!=='extract' && !empty(ff_settings()['sync'])) $data+=['sync_state'=>'queued','sync_due'=>0,'sync_attempts'=>0,'sync_error'=>''];
        if ($wpdb->update(ff_table(),$data,['id'=>$id,'revision'=>$row['revision']])!==1) throw new RuntimeException('The transaction changed. Refresh and try again.');
        ff_notice($op==='extract'?'Extraction queued. Use Process invoice now to start it immediately.':'Transaction updated.');
    } catch (Throwable $e) { ff_notice($e->getMessage()); }
    ff_redirect('&id=' . $id);
});
function ff_csv_cell($value,bool $numeric=false): string {
    $value=(string)$value;
    if (!$numeric && preg_match('/^(?:[\t\r\n]|[\x00-\x20]*[=+\-@]|[\x00-\x20]*[＝＋－＠])/u',$value)) return "'" . $value;
    return $value;
}
add_action('admin_post_ff_csv',static function () {
    global $wpdb;
    ff_guard('ff_export','ff_csv');
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="financeflow-transactions.csv"');
    $out=fopen('php://output','wb');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,ff_sheet_headers(),',','"','');
    $all=($_GET['all'] ?? '')==='1';
    [$where]=ff_query($all?[]:wp_unslash($_GET),current_user_can('ff_manage'));
    if ($all) $where=current_user_can('ff_manage')?'1=1':$wpdb->prepare('trashed=0 AND owner=%d',get_current_user_id());
    $table=ff_table(); $last=0;
    do {
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where AND id>%d ORDER BY id LIMIT 250",$last),ARRAY_A);
        foreach ($rows as $row) {
            $last=(int)$row['id'];
            $values=ff_row_values($row,$row['drive_link'] ?: ff_file_url($last));
            foreach ($values as $i=>$value) $values[$i]=ff_csv_cell($value,in_array($i,[8,9,10,11,13,14,15],true));
            fputcsv($out,$values,',','"','');
        }
    } while (count($rows)===250);
    fclose($out); exit;
});
function ff_settings_page(): void {
    if (!current_user_can('ff_integrations')) wp_die('Access denied.', '', ['response'=>403]);
    $s=ff_settings(); $tab=($_GET['tab'] ?? '')==='google'?'google':'ai';
    $base=admin_url('admin.php?page=financeflow-settings');
    echo '<div class="wrap ff-admin"><h1>FinanceFlow settings</h1><nav class="nav-tab-wrapper"><a class="nav-tab' . ($tab==='ai'?' nav-tab-active':'') . '" href="' . esc_url($base) . '">AI &amp; uploads</a><a class="nav-tab' . ($tab==='google'?' nav-tab-active':'') . '" href="' . esc_url($base . '&tab=google') . '">Google Sync</a></nav>';
    ff_show_notice();
    echo '<form method="post" class="ff-settings"' . ($tab==='ai'?' data-ff-ai-settings data-ajax-url="' . esc_url(admin_url('admin-ajax.php')) . '"':'') . ' action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ff_settings_save"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
    wp_nonce_field('ff_settings_save');
    if ($tab==='ai') {
        wp_enqueue_script('ff-settings',plugins_url('assets/settings.js',FF_FILE),[],'1.0.2',true);
        $provider=$s['provider'] ?? '';
        echo '<label>Provider<select name="provider" data-ff-provider>';
        foreach ([''=>'Disabled / Manual','gemini'=>'Google Gemini API','openai'=>'OpenAI API','openrouter'=>'OpenRouter'] as $id=>$label)
            echo '<option value="' . esc_attr($id) . '"' . selected($provider,$id,false) . '>' . esc_html($label) . '</option>';
        echo '</select></label><label>Select an available model<select name="listed_model" data-ff-model><option value="">Use the model ID below</option>';
        foreach (['gemini','openai','openrouter'] as $p) foreach ((array)get_option('ff_catalog_' . $p,get_transient('ff_models_' . $p)) as $id=>$model) {
            $label=$id . ' · ' . implode(', ',array_filter([!empty($model['image'])?'images':'',!empty($model['pdf'])?'PDF':'',!empty($model['free'])?'verified zero-price listing':'',!empty($model['unverified'])?'document support unverified':'']));
            echo '<option data-provider="' . esc_attr($p) . '" value="' . esc_attr($id) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
        ff_setting_field('model','Model ID',$s['model'] ?? '');
        foreach (['gemini'=>'Gemini','openai'=>'OpenAI','openrouter'=>'OpenRouter'] as $key=>$label) {
            echo '<label>' . esc_html($label) . ' API key <span data-key-status="' . esc_attr($key) . '">' .
                (ff_secret($key)?'Configured':'Unconfigured') . '</span><input name="key_' . esc_attr($key) .
                '" type="password" autocomplete="new-password"></label>';
        }
        echo '<p>Saved keys stay hidden. Leave a key field blank to keep the existing key.</p>';
        echo '<p data-ff-feedback role="status" aria-live="polite"></p>';
        foreach (['max_mb'=>'Maximum upload MB','ai_max_mb'=>'Maximum AI document MB','timeout'=>'Request timeout in seconds'] as $key=>$label)
            ff_setting_field($key,$label,$s[$key] ?? ($key==='timeout'?45:8),'number');
        ff_checkbox('free_only','Free-only mode (currently verified OpenRouter image models)',$s);
        ff_checkbox('allow_metered','Allow metered requests to the selected provider/model',$s);
        ff_checkbox('custom_image','Confirm documented image input for a model entered manually',$s);
        ff_checkbox('custom_pdf','Confirm documented PDF input for a model entered manually',$s);
        echo '<p>Save a provider key, then use Test connection to refresh the model list. Gemini and OpenAI capabilities shown are conservative model-family defaults. Check custom IDs against the provider documentation. OpenAI API billing is separate from ChatGPT subscriptions.</p>';
        echo '<button class="button" name="operation" value="test">Save and test connection</button> ';
    } else {
        ff_setting_field('google_client','Google OAuth client ID',$s['google_client'] ?? '');
        ff_setting_field('google_secret','Google OAuth client secret' . (ff_secret('google_client')?' (configured)':''),'','password');
        echo '<p>OAuth redirect URI <code>' . esc_html(ff_google_redirect()) . '</code></p>';
        echo '<p>Connection: <strong>' . (ff_secret('google_refresh')?'Authorized':'Disconnected') . '</strong></p>';
        ff_setting_field('folder','Google Drive folder ID',$s['folder'] ?? '');
        ff_setting_field('sheet','Google spreadsheet ID',$s['sheet'] ?? '');
        ff_setting_field('sheet_tab','Spreadsheet tab',$s['tab'] ?? 'Transactions');
        ff_checkbox('sync','Enable automatic Google sync',$s);
        echo '<p>You can create private destinations here or enter previously app-authorized IDs. A folder shared to the signed-in user alone may still need a Google Picker grant for this app.</p>';
        ff_setting_field('picker_key','Google Picker browser API key (optional)',$s['picker_key'] ?? '');
        ff_setting_field('picker_project','Google Cloud project number for Picker',$s['picker_project'] ?? '');
        if (ff_secret('google_refresh') && !empty($s['picker_key']) && !empty($s['picker_project'])) {
            wp_enqueue_script('ff-picker-google','https://apis.google.com/js/api.js',[],null,true);
            wp_enqueue_script('ff-picker',plugins_url('assets/picker.js',FF_FILE),['ff-picker-google'],'1.0.0',true);
            echo '<p><button type="button" class="button" data-ff-pick="folder" data-url="' . esc_url(rest_url('financeflow/v1/picker')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '">Choose Drive folder</button> <button type="button" class="button" data-ff-pick="sheet">Choose spreadsheet</button> <span data-picker-status role="status"></span></p>';
        }
        foreach (['connect'=>'Save and connect Google','create'=>'Create dedicated destinations','test'=>'Save and test destinations','disconnect'=>'Disconnect Google'] as $key=>$label)
            echo '<button class="button" name="operation" value="' . esc_attr($key) . '">' . esc_html($label) . '</button> ';
    }
    ff_checkbox('purge','Delete local FinanceFlow data on plugin uninstall',$s);
    echo '<p><button class="button button-primary" name="operation" value="save">Save settings</button></p></form></div>';
}
function ff_setting_field(string $name,string $label,$value,string $type='text'): void {
    echo '<label>' . esc_html($label) . '<input name="' . esc_attr($name) . '" type="' . esc_attr($type) . '" value="' . esc_attr($value) . '" autocomplete="' . ($type==='password'?'new-password':'off') . '"></label>';
}
function ff_checkbox(string $key,string $label,array $s): void {
    echo '<label class="ff-check"><input type="checkbox" name="' . esc_attr($key) . '" value="1"' . checked(!empty($s[$key]),true,false) . '> ' . esc_html($label) . '</label>';
}
add_action('rest_api_init',static function () {
    register_rest_route('financeflow/v1','/picker',['methods'=>'POST','permission_callback'=>static fn()=>current_user_can('ff_integrations'),
        'callback'=>static function () {
            try {
                $s=ff_settings();
                $response=new WP_REST_Response(['token'=>ff_google_access(),'key'=>$s['picker_key'] ?? '','project'=>$s['picker_project'] ?? '']);
                $response->header('Cache-Control','private, no-store');
                return $response;
            } catch (Throwable $e) { return new WP_Error('ff_picker',$e->getMessage(),['status'=>400]); }
        }]);
});
function ff_save_ai_settings(array $s): array {
    $s['purge']=(bool)ff_input('purge');
    $s['provider']=in_array(ff_input('provider'),['openai','gemini','openrouter'],true)?ff_input('provider'):'';
    $s['model']=ff_input('listed_model') ?: ff_input('model');
    // A single entered key identifies the provider when testing from Manual mode.
    if (!$s['provider'] && ff_input('operation')==='test') {
        $entered=array_values(array_filter(['openai','gemini','openrouter'],static fn($p)=>ff_input('key_' . $p)!==''));
        if (count($entered)===1) {
            $s['provider']=$entered[0];
            $s['model']='';
            $s['allow_metered']=false;
        }
    }
    foreach (['gemini','openai','openrouter'] as $key) if (ff_input('key_' . $key)!=='') {
        ff_save_secret($key,ff_input('key_' . $key));
        delete_transient('ff_models_' . $key);
        delete_option('ff_catalog_' . $key);
    }
    foreach (['free_only','allow_metered','custom_image','custom_pdf'] as $key) $s[$key]=(bool)ff_input($key);
    foreach (['max_mb','ai_max_mb'] as $key) $s[$key]=max(1,min(20,(int)ff_input($key)));
    $s['timeout']=max(10,min(120,(int)ff_input('timeout')));
    update_option('ff_settings',$s,false);
    if (ff_settings() !== $s) throw new RuntimeException('WordPress could not save the AI settings.');
    return $s;
}
add_action('wp_ajax_ff_ai_settings_save',static function () {
    if (!current_user_can('ff_integrations') || !check_ajax_referer('ff_settings_save','_wpnonce',false)) {
        wp_send_json_error(['message'=>'Your session expired or you do not have permission. Reopen Settings and try again.'],403);
    }
    $stored=false;
    try {
        $s=ff_save_ai_settings(ff_settings());
        $stored=true;
        $models=[];
        $message='Settings saved.';
        if (ff_input('operation')==='test') {
            if (!$s['provider']) throw new RuntimeException('Choose an AI provider to test its connection.');
            $models=ff_models($s['provider'],true);
            $message=ff_ai_connection_message($s['provider'], $models);
        }
        wp_send_json_success(['message'=>$message,'keys'=>ff_ai_key_status(),'models'=>$models,'provider'=>$s['provider'],'model'=>$s['model']]);
    } catch (Throwable $e) {
        wp_send_json_error(['message'=>($stored?'Settings saved, but the connection test failed. ':'') . $e->getMessage(),
            'keys'=>ff_ai_key_status(),'settings_saved'=>$stored,'provider'=>$s['provider'] ?? null,'model'=>$s['model'] ?? null],400);
    }
});
function ff_ai_connection_message(string $provider,array $models): string {
    $name=['openai'=>'OpenAI','gemini'=>'Gemini','openrouter'=>'OpenRouter'][$provider] ?? 'Provider';
    return $name . ' connection successful. Settings saved. ' .
        ($models ? count($models) . ' model options loaded.' : 'The account returned no listed invoice model options.');
}
function ff_ai_key_status(): array {
    $status=[];
    foreach (['gemini','openai','openrouter'] as $provider) $status[$provider]=ff_secret($provider)!=='';
    return $status;
}
add_action('admin_post_ff_settings_save',static function () {
    ff_guard('ff_integrations','ff_settings_save');
    $s=ff_settings(); $tab=ff_input('tab')==='google'?'google':'ai';
    $op=ff_input('operation');
    try {
        $s['purge']=(bool)ff_input('purge');
        if ($tab==='ai') {
            $s=ff_save_ai_settings($s);
            if ($op==='test') {
                if (!$s['provider']) throw new RuntimeException('Settings saved. Choose an AI provider to test its connection.');
                try { ff_notice(ff_ai_connection_message($s['provider'],ff_models($s['provider'],true))); }
                catch (Throwable $e) { ff_notice('Settings saved, but the connection test failed. ' . $e->getMessage()); }
            } else ff_notice('Settings saved.');
        } else {
            if ($op==='disconnect') {
                $refresh=ff_secret('google_refresh');
                if ($refresh) {
                    try { ff_http('https://oauth2.googleapis.com/revoke','POST',null,http_build_query(['token'=>$refresh]),'application/x-www-form-urlencoded'); }
                    catch (RuntimeException $error) { if ($error->getCode()!==400) ff_notice('Disconnected locally. Revoke the Google grant in your account if needed.'); }
                }
                ff_save_secret('google_refresh',''); delete_transient('ff_google_access');
                $s['sync']=false; update_option('ff_settings',$s,false);
            } else {
                $client=ff_input('google_client');
                if ($client!==($s['google_client'] ?? '')) {
                    ff_save_secret('google_refresh','');
                    delete_transient('ff_google_access');
                    $s['sync']=false;
                }
                $s['google_client']=$client;
                if (ff_input('google_secret')!=='') ff_save_secret('google_client',ff_input('google_secret'));
                foreach (['folder','sheet'] as $key) {
                    $id=ff_input($key);
                    if ($id!=='' && !preg_match('/^[A-Za-z0-9_-]{1,220}$/D',$id)) throw new RuntimeException('Enter the destination ID, without the URL.');
                    $s[$key]=$id;
                }
                $s['tab']=ff_input('sheet_tab') ?: 'Transactions';
                $s['picker_key']=ff_input('picker_key');
                $s['picker_project']=preg_replace('/\D/','',ff_input('picker_project'));
                // Do not let the worker run against unverified changed destinations.
                $s['sync']=false;
                update_option('ff_settings',$s,false);
                if ($op==='connect') {
                    if (!$s['google_client'] || !ff_secret('google_client')) throw new RuntimeException('Enter both Google OAuth client credentials.');
                    $state=bin2hex(random_bytes(32));
                    set_transient('ff_oauth_' . hash('sha256',$state),get_current_user_id(),10*MINUTE_IN_SECONDS);
                    $url='https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                        'client_id'=>$s['google_client'],'redirect_uri'=>ff_google_redirect(),'response_type'=>'code',
                        'scope'=>'https://www.googleapis.com/auth/drive.file','access_type'=>'offline','prompt'=>'consent','state'=>$state
                    ]);
                    wp_redirect($url); exit;
                }
                if ($op==='create') {
                    $folder=ff_google('drive','files?fields=id','POST',['name'=>'FinanceFlow Invoices','mimeType'=>'application/vnd.google-apps.folder']);
                    $sheet=ff_google('sheets','spreadsheets','POST',['properties'=>['title'=>'FinanceFlow Transactions'],
                        'sheets'=>[['properties'=>['title'=>$s['tab']]]]]);
                    $s['folder']=$folder['id']; $s['sheet']=$sheet['spreadsheetId'];
                    update_option('ff_settings',$s,false);
                }
                if ($op==='test' || $op==='create' || ff_input('sync')) ff_google_verify($s);
                $s['sync']=(bool)ff_input('sync');
                update_option('ff_settings',$s,false);
                ff_notice($op==='create'?'Created and verified the dedicated Google destinations.':($op==='test'?'Google destinations verified.':'Google settings saved.'));
            }
        }
    } catch (Throwable $e) { ff_notice($e->getMessage()); }
    ff_redirect('-settings&tab=' . $tab);
});
add_action('admin_post_ff_google_callback',static function () {
    if (!current_user_can('ff_integrations')) wp_die('Access denied.', '', ['response'=>403]);
    $state=sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
    $key='ff_oauth_' . hash('sha256',$state);
    if (!$state || (int)get_transient($key)!==get_current_user_id()) wp_die('Invalid or expired Google authorization request.', '', ['response'=>403]);
    delete_transient($key);
    try {
        $code=sanitize_text_field(wp_unslash($_GET['code'] ?? ''));
        if (!$code) throw new RuntimeException('Google did not grant authorization.');
        $data=ff_google_token(['code'=>$code,'redirect_uri'=>ff_google_redirect(),'grant_type'=>'authorization_code']);
        if (empty($data['refresh_token'])) throw new RuntimeException('Google did not grant offline access. Reconnect and confirm consent.');
        ff_save_secret('google_refresh',$data['refresh_token']); delete_transient('ff_google_access');
        ff_notice('Google account connected. Configure and verify the sync destinations.');
    } catch (Throwable $e) { ff_notice($e->getMessage()); }
    ff_redirect('-settings&tab=google');
});
