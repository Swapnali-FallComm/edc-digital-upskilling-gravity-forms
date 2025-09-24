<?php
/*
Plugin Name: GF Toolkit Signed Links - Countdown + Revalidation + Admin Notify
Description: Signed expiring links for Google Drive toolkits with inline countdown, auto-open, revalidation, and admin notifications.
Version: 1.6
Author: Swapnali Rasure | Fallcomm
*/

if (! defined('ABSPATH')) exit;

/* ---------------- CONFIG ---------------- */
global $gfts_cfg;
$gfts_cfg = array(
    1 => 'https://drive.google.com/drive/folders/1LCfV9TNwjmwOFgXUCSZJKBy-ibUNkaqp?usp=sharing',
    4 => 'https://drive.google.com/drive/folders/1LCfV9TNwjmwOFgXUCSZJKBy-ibUNkaqp?usp=sharing',
    2 => 'https://drive.google.com/drive/folders/1V460QFW_IaVfyCBP63EzdlJf5b9aSbRw?usp=sharing',
    5 => 'https://drive.google.com/drive/folders/1V460QFW_IaVfyCBP63EzdlJf5b9aSbRw?usp=sharing',

    'ttl_seconds' => 3 * DAY_IN_SECONDS,
    'max_opens'   => 5,
    'cookie_name' => 'gfts_last_entry',
    'cookie_ttl'  => 3600,
    'token_bytes' => 32,
    're_request_url'    => '/re-request-access/',
    're_request_url_es' => '/es/re-request-access/',
    'from_email'  => get_option('admin_email'),
    'from_name'   => get_bloginfo('name'),

    'admin_emails' => array(
        'jaime@example.com',
        'deborah.deras@gmail.com',
        'suzie@aspirecareereducation.com'
    ),
);

/* ---------------- Helpers ---------------- */
function gfts_now(){ return current_time('mysql'); }
function gfts_generate_token($bytes=32){ return bin2hex(random_bytes($bytes)); }
function gfts_table_name(){ global $wpdb; return $wpdb->prefix.'gf_toolkit_tokens'; }
function gfts_signed_url_for_token($token){ return add_query_arg('gfts_token',rawurlencode($token),home_url('/')); }

/* ---------------- DB Table ---------------- */
register_activation_hook(__FILE__, function(){
    global $wpdb;
    $table = gfts_table_name();
    $charset = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        token VARCHAR(128) NOT NULL UNIQUE,
        entry_id BIGINT UNSIGNED NULL,
        form_id INT NULL,
        drive_url TEXT NULL,
        email VARCHAR(255) NULL,
        created_at DATETIME NULL,
        expires_at DATETIME NULL,
        opens INT NOT NULL DEFAULT 0,
        max_opens INT NOT NULL DEFAULT 5,
        last_opened_at DATETIME NULL
    ) {$charset};";
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    dbDelta($sql);
});

/* ---------------- Token Handling ---------------- */
function gfts_insert_token($entry_id,$form_id,$email){
    global $wpdb,$gfts_cfg;
    $table=gfts_table_name();
    $token=gfts_generate_token($gfts_cfg['token_bytes']);
    $expires=date('Y-m-d H:i:s',time()+$gfts_cfg['ttl_seconds']);
    $wpdb->insert($table, array(
        'token'=>$token,'entry_id'=>$entry_id,'form_id'=>$form_id,
        'drive_url'=>$gfts_cfg[$form_id],'email'=>$email,
        'created_at'=>gfts_now(),'expires_at'=>$expires,
        'max_opens'=>$gfts_cfg['max_opens']
    ));
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE token=%s",$token),ARRAY_A);
}

function gfts_send_email($to_email,$token,$form_id){
    global $gfts_cfg;
    if(!$to_email) return;
    $link=gfts_signed_url_for_token($token);
    $ttl=round($gfts_cfg['ttl_seconds']/DAY_IN_SECONDS).' days';
    $max=$gfts_cfg['max_opens'];
    $is_es=in_array($form_id,[4,5]);
    $subject=$is_es?'Acceso a su kit de herramientas':'Your toolkit access';
    $body=$is_es?
      "Gracias por su interés.\n\nAbra aquí: {$link}\n\nExpira en {$ttl}, válido para {$max} usos.\n\nRe-solicite: ".site_url($gfts_cfg['re_request_url_es']):
      "Thanks for requesting the toolkit.\n\nOpen here: {$link}\n\nExpires in {$ttl}, valid for {$max} uses.\n\nRe-request: ".site_url($gfts_cfg['re_request_url']);
    add_filter('wp_mail_from', fn()=> $gfts_cfg['from_email']);
    add_filter('wp_mail_from_name', fn()=> $gfts_cfg['from_name']);
    wp_mail($to_email,$subject,$body);
}

/* ---------------- GF Hook: After Submission ---------------- */
add_action('gform_after_submission',function($entry,$form){
    global $gfts_cfg;
    $fid=intval($form['id']);
    if(empty($gfts_cfg[$fid])) return;
    $eid=intval($entry['id']);
    $email='';
    foreach($entry as $v){ if(is_string($v)&&filter_var($v,FILTER_VALIDATE_EMAIL)){ $email=$v; break; } }
    $row=gfts_insert_token($eid,$fid,$email);
    if($row&&$email){
        gfts_send_email($email,$row['token'],$fid);
        foreach($gfts_cfg['admin_emails'] as $to){
            wp_mail($to, "New Toolkit Request (Form {$fid})",
                "Form ID: {$fid}\nEntry ID: {$eid}\nUser Email: {$email}\n\nToken Link: ".gfts_signed_url_for_token($row['token']));
        }
    }
    setcookie($gfts_cfg['cookie_name'],$eid,time()+$gfts_cfg['cookie_ttl'],'/', '',is_ssl(),true);
},10,2);

/* ---------------- REST API: Get Token ---------------- */
add_action('rest_api_init',function(){
    register_rest_route('gfts/v1','/get-token',['methods'=>'GET','callback'=>function($req){
        global $wpdb,$gfts_cfg;
        $entry=intval($req['entry']);
        if(!$entry && !empty($_COOKIE[$gfts_cfg['cookie_name']])) $entry=intval($_COOKIE[$gfts_cfg['cookie_name']]);
        if(!$entry) return new WP_REST_Response(['error'=>'entry_missing'],400);
        $table=gfts_table_name(); $now=gfts_now();
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE entry_id=%d AND expires_at>=%s AND opens<max_opens ORDER BY id DESC LIMIT 1",$entry,$now),ARRAY_A);
        if(!$row) return new WP_REST_Response(['error'=>'no_valid_token'],404);
        return ['url'=>gfts_signed_url_for_token($row['token']),'token'=>$row['token']];
    },'permission_callback'=>'__return_true']);
});

/* ---------------- Redirect: Token Validation ---------------- */
add_action('parse_request',function($wp){
    global $wpdb,$gfts_cfg;
    $token=$_GET['gfts_token']??null;
    if(!$token) return;
    $table=gfts_table_name();
    $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE token=%s",$token),ARRAY_A);
    if(!$row){ wp_redirect(site_url($gfts_cfg['re_request_url'].'?r=invalid')); exit; }
    if(strtotime($row['expires_at'])<time()){ wp_redirect(site_url($gfts_cfg['re_request_url'].'?r=expired&entry='.$row['entry_id'])); exit; }
    if($row['opens']>=$row['max_opens']){ wp_redirect(site_url($gfts_cfg['re_request_url'].'?r=overused&entry='.$row['entry_id'])); exit; }
    $wpdb->update($table,['opens'=>$row['opens']+1,'last_opened_at'=>gfts_now()],['id'=>$row['id']]);
    wp_redirect($row['drive_url'],302); exit;
});

/* ---------------- Shortcode: Thank You Inline ---------------- */
add_shortcode('gfts_thankyou_inline',function($atts){
    $atts=shortcode_atts(['countdown'=>3],$atts);
    $count=intval($atts['countdown']);
    ob_start(); ?>
    <div style="text-align:center;padding:20px;">
      <h2>Thanks — your toolkit will open shortly</h2>
      <p>Redirecting in <span id="gfts-count"><?php echo $count; ?></span> seconds.
         <a id="gfts-open-link" href="#" target="_blank">Open now</a></p>
    </div>
    <script>
    (function(){
      var c=<?php echo $count; ?>;
      var countEl=document.getElementById('gfts-count');
      var linkEl=document.getElementById('gfts-open-link');
      fetch('<?php echo rest_url('gfts/v1/get-token'); ?>?entry=<?php echo isset($_GET['entry'])?intval($_GET['entry']):0; ?>',{credentials:'same-origin'})
      .then(r=>r.json()).then(data=>{
        if(data.url){ linkEl.href=data.url; var t=setInterval(function(){
            countEl.textContent=c; if(c<=0){ clearInterval(t); window.location=data.url; } c--; },1000);
        } else { countEl.innerText='-'; linkEl.innerText='Link unavailable'; }
      });
    })();
    </script>
    <?php return ob_get_clean();
});

/* ---------------- Shortcode: Revalidation ---------------- */
add_shortcode('gfts_revalidate',function(){
    $msg = '';
    if($_SERVER['REQUEST_METHOD']==='POST' && !empty($_POST['gfts_email'])){
        $email=sanitize_email($_POST['gfts_email']);
        if(class_exists('GFAPI')){
            $forms=[1,2,4,5]; $found=false; $entry_id=0; $fid=0;
            foreach($forms as $fid){
                $entries=GFAPI::get_entries($fid);
                if($entries && !is_wp_error($entries)){
                    foreach($entries as $entry){
                        foreach($entry as $field_val){
                            if(is_string($field_val) && strtolower($field_val)===strtolower($email)){
                                $entry_id=$entry['id']; $found=true; break 2;
                            }
                        }
                    }
                }
            }
            if($found){
                $row=gfts_insert_token($entry_id,$fid,$email);
                gfts_send_email($email,$row['token'],$fid);
                $msg = "<div style='color:green;text-align:center'><p>A new link has been sent to your email.</p></div>";
            } else {
                $msg = "<div style='color:red;text-align:center'><p>Email not found in submissions. Please try again.</p></div>";
            }
        }
    }
    ob_start();
    if(!empty($msg)) echo $msg; ?>
    <form method="post" style="text-align:center;padding:20px;">
        <h3>Revalidate your access</h3>
        <p>Enter the email you used before to get a fresh link.</p>
        <input type="email" name="gfts_email" required style="padding:8px;width:250px;" />
        <button type="submit" style="padding:8px 16px;">Revalidate</button>
    </form>
    <?php return ob_get_clean();
});
