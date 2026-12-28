<?php
function remove_accents( $value ) { return $value; }
function apply_filters( $name, $value ) { return $value; }
define('ABSPATH', __DIR__ . '/');
class WP_Error { private $code; private $message; public function __construct($c,$m='',$d=[]) { $this->code=$c;$this->message=$m; } public function get_error_code(){return $this->code;} public function get_error_message(){return $this->message;} }
function is_wp_error($v){return $v instanceof WP_Error;} function wp_json_encode($v,$f=0){return json_encode($v,$f);} function wp_cache_delete($k,$g){} function get_option($k,$d=false){return $GLOBALS['options'][$k]??$d;} function add_option($k,$v,...$r){if(isset($GLOBALS['options'][$k]))return false;$GLOBALS['options'][$k]=$v;return true;} function update_option($k,$v,...$r){$GLOBALS['options'][$k]=$v;return true;}
function current_user_can($c,$id=0){return !in_array($c,$GLOBALS['denied_caps']??[],true);} function get_current_user_id(){return 1;} function home_url($path='/'){return 'https://example.test'.$path;} function get_post_type_object($type){return (object)['show_in_rest'=>true,'rest_base'=>$type,'cap'=>(object)['create_posts'=>'edit_posts','publish_posts'=>'publish_posts']];} function sanitize_text_field($v){return trim(strip_tags($v));} function sanitize_meta($key,$v,$kind,$type){return $v;} function get_registered_meta_keys($kind,$type){return ['sp_intro'=>['show_in_rest'=>true],'sp_image_1'=>['show_in_rest'=>true,'type'=>'integer'],'sp_image_2'=>['show_in_rest'=>true,'type'=>'integer'],'blog_intro'=>['show_in_rest'=>true],'sp_faq'=>['show_in_rest'=>true,'type'=>'array'],'blog_faqs'=>['show_in_rest'=>true,'type'=>'array'],'blog_key_takeaways'=>['show_in_rest'=>true,'type'=>'array']];} function wp_slash($v){return $v;} function clean_post_cache($id){} function get_post($id){return $GLOBALS['posts'][$id]??null;} function get_post_status($id){return get_post($id)->post_status??false;} function get_post_meta($id,$k,$single=true){$v=$GLOBALS['meta'][$id][$k]??'';return is_int($v)?(string)$v:$v;} function update_post_meta($id,$k,$v){$GLOBALS['meta'][$id][$k]=$v;return true;} function get_permalink($id){return 'https://example.test/'.get_post($id)->post_name.'/';} function get_sample_permalink($id){return ['https://example.test/%postname%/',get_post($id)->post_name];} function wp_unique_post_slug($slug,$id,$status,$type,$parent){foreach($GLOBALS['posts'] as $p){if($p->ID!==$id&&$p->post_name===$slug)return $slug.'-2';}return $slug;}
function add_filter($key,$fn,...$r){$GLOBALS['filters'][$key][]=$fn;} function remove_filter($key,$fn,...$r){$GLOBALS['filters'][$key]=array_values(array_filter($GLOBALS['filters'][$key]??[],function($v)use($fn){return $v!==$fn;}));} function wp_insert_post($data,$error=false){foreach($GLOBALS['filters']['wp_insert_post_data']??[] as $fn){$data=$fn($data,$data,$data);} $p=(object)($data+['post_parent'=>0]);$p->ID=count($GLOBALS['posts'])+10;$GLOBALS['posts'][$p->ID]=$p;$GLOBALS['inserts']++;if($GLOBALS['crash_insert']){$GLOBALS['crash_insert']=false;throw new RuntimeException('Lost response');}return $p->ID;}
class WP_REST_Request { public $route; public $params=[]; function __construct($method,$route){$this->route=$route;} function set_param($key,$value){$this->params[$key]=$value;} }
class Response { function get_status(){return 200;} }
function rest_do_request($request){$id=(int)basename($request->route);$p=get_post($id);foreach($request->params as $k=>$v){if($k==='meta')foreach($v as $key=>$value)$GLOBALS['meta'][$id][$key]=$value;elseif($k==='featured_media')$GLOBALS['meta'][$id]['_thumbnail_id']=$v;elseif($k==='title')$p->post_title=$v;elseif($k==='status')$p->post_status=$v;}$GLOBALS['saves']++;if($GLOBALS['crash_save']){$GLOBALS['crash_save']=false;throw new RuntimeException('Lost response');}return new Response();}
class Fake_DB { public $posts='wp_posts';public $postmeta='wp_postmeta';public $last_error='';function prepare($query,...$args){return [$query,$args];}function get_var($q){if(strpos($q[0],'p.post_name')!==false){foreach($GLOBALS['posts'] as $p){if($p->post_type===$q[1][0]&&(int)$p->post_parent===$q[1][1]&&$p->post_name===$q[1][2]&&$p->post_status!=='trash'&&(strpos($p->post_content_filtered,'nova.owned-cpt/v1:')===0||array_key_exists('_nova_owned_cpt_owner',$GLOBALS['meta'][$p->ID]??[])))return $p->ID;}return null;}return '1';}function get_col($q){$ids=[];$media=strpos($q[0],'post_type = %s AND post_content_filtered = %s')!==false;foreach($GLOBALS['posts'] as $p)if($p->post_content_filtered===$q[1][$media?1:0]&&$p->post_type===$q[1][$media?0:1])$ids[]=$p->ID;return $ids;} } $wpdb=new Fake_DB();
function wp_http_validate_url($url){return strpos($url,'https://images.example.test/')===0?$url:false;} function wp_tempnam($name){return tempnam(sys_get_temp_dir(),'nova-test-');} function wp_safe_remote_get($url,$args){$GLOBALS['downloads']++;if($GLOBALS['bad_download'])return new WP_Error('download','unavailable');file_put_contents($args['filename'],base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6Y6IAAAAASUVORK5CYII='));return ['status'=>200];} function wp_remote_retrieve_response_code($r){return $r['status']??0;} function wp_attachment_is_image($id){return (get_post($id)->post_type??'')==='attachment';} function wp_get_attachment_metadata($id){return ['width'=>1,'height'=>1];} function wp_generate_attachment_metadata($id,$file){return ['width'=>1];} function wp_update_attachment_metadata($id,$metadata){return true;} function get_attached_file($id){return '/tmp/test.png';}
function media_handle_sideload($file,$post_id,$desc,$data){$id=100+count($GLOBALS['attachments']);$GLOBALS['attachments'][]=$id;$GLOBALS['posts'][$id]=(object)['ID'=>$id,'post_type'=>'attachment','post_content_filtered'=>$data['post_content_filtered'],'post_name'=>'img-'.$id,'post_parent'=>$post_id,'post_status'=>'inherit','post_title'=>'image'];if($GLOBALS['crash_media']){$GLOBALS['crash_media']=false;throw new RuntimeException('Lost media response');}return $id;}
function metadata_exists($type,$id,$key){return array_key_exists($key,$GLOBALS['meta'][$id]??[]);}
class Nova_Bridge_Suite_Mapped_Content_Target { static function normalize_url($u){if(!preg_match('#^https://example[.]test(?:/[a-z-]+)*/?$#D',$u))return new WP_Error('url','invalid');$path=parse_url($u,PHP_URL_PATH)?:'/';return ['origin'=>'https://example.test','path'=>$path,'identity'=>rtrim($u,'/')];} static function resolve($url,$resource=null,$lang=null){$wanted=self::normalize_url($url);if(is_wp_error($wanted))return $wanted;foreach($GLOBALS['posts'] as $p){if(!empty($GLOBALS['unresolved_drafts'])&&$p->post_status==='draft')continue;if(rtrim(get_permalink($p->ID),'/')===$wanted['identity']){if($resource!==null&&$resource!=='post_type:'.$p->post_type)return new WP_Error('resource','wrong type');return ['reference_id'=>$p->ID,'requested_url'=>$wanted['identity']];}}return new WP_Error('nova_mapped_target_not_found','missing');} static function creation($resource,$url,$lang=null){$norm=self::normalize_url($url);if(is_wp_error($norm))return $norm;$found=self::resolve($url);if(!is_wp_error($found))return new WP_Error('occupied','occupied');return ['target_url'=>$norm['identity'],'slug'=>trim(parse_url($url,PHP_URL_PATH),'/'),'parent'=>0];}static function native_url($resource,$kind,$id){return get_permalink($id);} }
require_once dirname(__DIR__).'/includes/class-nova-bridge-suite-posting-protocol.php'; require_once dirname(__DIR__).'/includes/class-nova-bridge-suite-writing-adapter.php';require_once dirname(__DIR__).'/includes/class-nova-bridge-suite-owned-cpt-writer.php';
function check($v,$message){$GLOBALS['checks']++;if(!$v)throw new RuntimeException($message);} function ok($v){if(is_wp_error($v))throw new RuntimeException($v->get_error_code().': '.$v->get_error_message());return $v;}function uuid($n){return '11111111-1111-4111-8111-'.sprintf('%012d',$n);}function reset_fake(){$GLOBALS['options']=$GLOBALS['posts']=$GLOBALS['meta']=$GLOBALS['filters']=$GLOBALS['attachments']=[];$GLOBALS['inserts']=$GLOBALS['saves']=$GLOBALS['downloads']=0;$GLOBALS['crash_insert']=$GLOBALS['crash_save']=$GLOBALS['crash_media']=$GLOBALS['bad_download']=$GLOBALS['unresolved_drafts']=false;}
function fixture($type='service_page',$civ='501'){$key=$type==='service_page'?'sp_intro':'blog_intro';$fields=[];foreach(['/title'=>'text','/meta/'.$key=>'rich_text'] as $path=>$v)$fields[Nova_Bridge_Suite_Writing_Adapter::field_id($path)]=['target'=>$path,'value_type'=>$v];$local=['resource_id'=>'post_type:'.$type,'routing'=>['post_type'=>$type,'operation'=>'create','publication'=>'publish'],'fields'=>$fields];$template=['id'=>uuid(99),'revision'=>1,'definition'=>['version'=>3]];$conf=['mode'=>'owned_cpt_v3','site_id'=>uuid(88),'local'=>$local,'template'=>$template,'profile_digest'=>hash('sha256',Nova_Bridge_Suite_Writing_Adapter::canonical_json($local))];$values=[];foreach($fields as $id=>$field)$values[$id]=$field['target']==='/title'?'My title '.$civ:'<p>Fresh content '.$civ.'</p>';$content=['kind'=>'adaptation.delivery','schema_version'=>2,'site_id'=>uuid(88),'url_id'=>'42','content_item_id'=>'101','content_item_version_id'=>$civ,'version_number'=>(int)$civ-500,'configuration'=>$template,'url'=>'https://example.test/article/','language'=>'nl-NL','destination_values'=>$values];return [$content,$conf];}
function planned($type='service_page',$civ='501',$op=1){[$content,$conf]=fixture($type,$civ);return ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($content,$conf,['operation_id'=>uuid($op)]));}
$checks=0;foreach(['service_page','blog'] as $type){reset_fake();$p=planned($type);$result=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($inserts===1&&$saves===1&&$result['cms_post_status']==='publish','Fresh CPT publication');ok(Nova_Bridge_Suite_Owned_CPT_Writer::verify($p,$result));ok(Nova_Bridge_Suite_Owned_CPT_Writer::recover($p,uuid(1)));ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($inserts===1&&$saves===1,'Repeated operation did not recreate');$meta[10]['sp_global_cta']='preserve';$p2=planned($type,'502',2);$r2=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p2,uuid(2)));check($r2['post_id']===10&&$inserts===1&&$saves===2&&$meta[10]['sp_global_cta']==='preserve','Newer version updates same item and preserves unmapped metadata');}
foreach(['crash_insert','crash_save'] as $crash){reset_fake();$p=planned();$GLOBALS[$crash]=true;check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1))),'Lost response exposed');$proof=ok(Nova_Bridge_Suite_Owned_CPT_Writer::recover($p,uuid(1)));$result=$proof['state']==='not_committed'?ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1))):$proof;check($result['post_id']===10&&$inserts===1&&$saves===1,'Recovery reuses native item');}
reset_fake();[$c,$cfg]=fixture();$cfg['local']['routing']['post_type']='hijack';check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)])),'Profile tampering rejected');
reset_fake();[$c,$cfg]=fixture();unset($c['destination_values'][Nova_Bridge_Suite_Writing_Adapter::field_id('/meta/sp_intro')]);$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check(!isset($meta[10]['sp_intro']),'Absent optional field untouched');
reset_fake(); [$c,$cfg]=fixture(); $existing=(object)['ID'=>23,'post_type'=>'service_page','post_status'=>'publish','post_title'=>'Original','post_name'=>'article','post_parent'=>0,'post_content_filtered'=>'']; $posts[23]=$existing; $meta[23]=['sp_intro'=>'before','sp_global_cta'=>'keep']; $policy=ok(Nova_Bridge_Suite_Owned_CPT_Writer::policy($c,$cfg)); check($policy['reference']['reference_id']===23 && $policy['routing']['operation']==='update','Existing exact URL resolves to native CPT'); $p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)])); $r=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($r['post_id']===23&&$inserts===0&&$meta[23]['sp_global_cta']==='keep','Existing CPT updates and preserves CTA');
reset_fake(); [$c,$cfg]=fixture(); $posts[23]=(object)['ID'=>23,'post_type'=>'other_type','post_status'=>'publish','post_title'=>'Original','post_name'=>'article','post_parent'=>0,'post_content_filtered'=>''];check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)])) && $inserts===0,'URL owned by another CPT rejected');
foreach ( [ 'service_page', 'blog' ] as $type ) {
    reset_fake();
    [ $initial, $config ] = fixture( $type );
    $initial['publication_status'] = 'draft';
    $draft = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $initial, $config, [ 'operation_id' => uuid( 401 ) ] ) );
    $saved = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $draft, uuid( 401 ) ) );
    $id = $saved['post_id'];
    check( 'draft' === get_post_status( $id ), 'NOVA can create a custom post as a draft.' );
    [ $update, $config ] = fixture( $type, '502' );
    $update['publication_status'] = 'draft';
    $pending = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $update, $config, [ 'operation_id' => uuid( 402 ) ] ) );
    $posts[$id]->post_status = 'publish';
    $before = clone $posts[$id]; $fields = $meta;
    check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $pending, uuid( 402 ) ) ), 'Refuse an update when an editor has published the draft.' );
    $live = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $update, $config, [ 'operation_id' => uuid( 403 ) ] ) );
    check( 'publish' === $live['desired_status'], 'A fresh draft request preserves live custom post visibility.' );
    check( $before == get_post( $id ) && $fields === $meta && 1 === $saves && 1 === $inserts, 'Live content and custom fields remain untouched.' );
    unset( $update['publication_status'] );
    $config['local']['routing']['publication'] = 'draft';
    $config['profile_digest'] = hash( 'sha256', Nova_Bridge_Suite_Writing_Adapter::canonical_json( $config['local'] ) );
    $legacy = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $update, $config, [ 'operation_id' => uuid( 404 ) ] ) );
    $result = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $legacy, uuid( 404 ) ) );
    check( $result['post_id'] === $id && 'draft' === get_post_status( $id ), 'A legacy update follows the configured draft mapping.' );
}
foreach(['service_page','blog'] as $type){
    foreach(['/article/','article/'] as $relative){
        reset_fake();[$c,$cfg]=fixture($type);$c['url']=$relative;
        $p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));check($p['target']['target_url']==='https://example.test/article','Relative CPT URL resolves to the authenticated site');
        $result=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($result['post_id']===10&&$inserts===1,'Relative CPT URL creates exactly one item');
        [$new,$same_cfg]=fixture($type,'502');$new['url']='https://example.test/article/';$p2=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($new,$same_cfg,['operation_id'=>uuid(2)]));$r2=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p2,uuid(2)));check($r2['post_id']===10&&$inserts===1,'Absolute and relative versions share one retained CPT association');
    }
}
reset_fake();[$c,$cfg]=fixture();$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$crash_save=true;check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1))),'Pre-existing absolute plan can be interrupted');$r=ok(Nova_Bridge_Suite_Owned_CPT_Writer::recover($p,uuid(1)));check($r['post_id']===10&&$inserts===1,'Pre-existing absolute plan recovers without changing plan identity');
foreach(['service_page'=>'sp_faq','blog'=>'blog_faqs'] as $type=>$key){reset_fake();[$c,$cfg]=fixture($type);foreach(['/meta/'.$key.'/0/question'=>'Question','/meta/'.$key.'/0/answer'=>'<p>Answer</p>','/meta/'.$key.'/1/question'=>'Incomplete'] as $path=>$value){$id=Nova_Bridge_Suite_Writing_Adapter::field_id($path);$cfg['local']['fields'][$id]=['target'=>$path,'value_type'=>'text'];$c['destination_values'][$id]=$value;}$cfg['profile_digest']=hash('sha256',Nova_Bridge_Suite_Writing_Adapter::canonical_json($cfg['local']));$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$r=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($meta[10][$key]===[['question'=>'Question','answer'=>'<p>Answer</p>']],'Complete FAQ pair persisted and incomplete skipped');}
reset_fake();[$c,$cfg]=fixture('blog');foreach(['/meta/blog_key_takeaways/0'=>'One','/meta/blog_key_takeaways/1'=>'Two'] as $path=>$value){$id=Nova_Bridge_Suite_Writing_Adapter::field_id($path);$cfg['local']['fields'][$id]=['target'=>$path,'value_type'=>'text'];$c['destination_values'][$id]=$value;}$cfg['profile_digest']=hash('sha256',Nova_Bridge_Suite_Writing_Adapter::canonical_json($cfg['local']));$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($meta[10]['blog_key_takeaways']===['One','Two'],'Blog takeaways preserved in order');
function image_fixture($type='service_page',$url='https://images.example.test/image.png') { [$c,$cfg]=fixture($type);$paths=['/featured_media'=>'url','/image_alt'=>'text'];if($type==='service_page')$paths['/meta/sp_image_1']='url';foreach($paths as $path=>$value_type){$id=Nova_Bridge_Suite_Writing_Adapter::field_id($path);$cfg['local']['fields'][$id]=['target'=>$path,'value_type'=>$value_type];$c['destination_values'][$id]=$path==='/image_alt'?'Descriptive alt text':$url;}$cfg['profile_digest']=hash('sha256',Nova_Bridge_Suite_Writing_Adapter::canonical_json($cfg['local']));return [$c,$cfg]; }
foreach ( [ '', null, 'Manual' ] as $mapped ) {
    reset_fake();
    [ $c, $cfg ] = image_fixture();
    $c['primary_image'] = [ 'url_sha256' => hash( 'sha256', 'https://images.example.test/image.png' ), 'alt' => 'Hint' ];
    $field = Nova_Bridge_Suite_Writing_Adapter::field_id( '/image_alt' );
    if ( null === $mapped ) { unset( $c['destination_values'][ $field ] ); }
    else { $c['destination_values'][ $field ] = $mapped; }
    $p = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $c, $cfg, [ 'operation_id' => uuid( 1 ) ] ) );
    ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $p, uuid( 1 ) ) );
    check( ( $mapped ?? 'Hint' ) === (string) get_post_meta( 100, '_wp_attachment_image_alt', true ), 'Only an absent description can inherit the hint.' );
}
foreach(['service_page','blog'] as $type){reset_fake();[$c,$cfg]=image_fixture($type);$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$r=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));ok(Nova_Bridge_Suite_Owned_CPT_Writer::verify($p,$r));check(count($attachments)===1 && $downloads===1 && get_post_meta(10,'_thumbnail_id')==='100' && get_post_meta(100,'_wp_attachment_image_alt')==='Descriptive alt text','Image and alt saved once as featured media');if($type==='service_page')check(get_post_meta(10,'sp_image_1')==='100','Service inline image uses same attachment');ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check(count($attachments)===1&&$downloads===1,'Retried save reuses attachment');}
reset_fake();[$c,$cfg]=image_fixture();$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$crash_media=true;check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1))),'Interrupted media operation is recoverable');$proof=ok(Nova_Bridge_Suite_Owned_CPT_Writer::recover($p,uuid(1)));check($proof['safe_to_apply']===true,'Retained draft can safely resume');$result=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check(count($attachments)===1&&$downloads===1&&get_post_meta(10,'_thumbnail_id')==='100','Lost media acknowledgement does not duplicate attachment');
reset_fake();[$c,$cfg]=image_fixture('service_page','http://127.0.0.1/private');$posts[23]=(object)['ID'=>23,'post_type'=>'service_page','post_status'=>'publish','post_title'=>'Original','post_name'=>'article','post_parent'=>0,'post_content_filtered'=>''];$meta[23]=['_thumbnail_id'=>80,'sp_image_1'=>81];$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check($downloads===0&&get_post_meta(23,'_thumbnail_id')==='80'&&get_post_meta(23,'sp_image_1')==='81','Unsafe image URL is skipped and existing images retained');
function seo_fixture(){[$c,$cfg]=fixture();foreach(['/\x40nova/seo/title'=>'SEO page title','/\x40nova/seo/description'=>'SEO description'] as $escaped=>$value){$path=str_replace('\\x40','@',$escaped);$id=Nova_Bridge_Suite_Writing_Adapter::field_id($path);$cfg['local']['fields'][$id]=['target'=>$path,'value_type'=>'text'];$c['destination_values'][$id]=$value;}$cfg['profile_digest']=hash('sha256',Nova_Bridge_Suite_Writing_Adapter::canonical_json($cfg['local']));return [$c,$cfg];}
reset_fake();$options['active_plugins']=['wp-seopress/seopress.php'];[$c,$cfg]=seo_fixture();$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$r=ok(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)));check(get_post_meta(10,'_seopress_titles_title')==='SEO page title'&&get_post_meta(10,'_seopress_titles_desc')==='SEO description','SEO metadata written to active provider');ok(Nova_Bridge_Suite_Owned_CPT_Writer::verify($p,$r));
reset_fake();$options['active_plugins']=['wp-seopress/seopress.php'];[$c,$cfg]=seo_fixture();$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$crash_save=true;check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1))),'Interrupted native save exposes uncertainty');$r=ok(Nova_Bridge_Suite_Owned_CPT_Writer::recover($p,uuid(1)));check(get_post_meta(10,'_seopress_titles_desc')==='SEO description'&&$r['state']==='complete','SEO is applied on native save recovery');
reset_fake();$options['active_plugins']=['wp-seopress/seopress.php'];[$c,$cfg]=seo_fixture();$posts[23]=(object)['ID'=>23,'post_type'=>'service_page','post_status'=>'publish','post_title'=>'Original','post_name'=>'article','post_parent'=>0,'post_content_filtered'=>''];$meta[23]=['_seopress_titles_desc'=>'Original SEO'];$p=ok(Nova_Bridge_Suite_Owned_CPT_Writer::plan($c,$cfg,['operation_id'=>uuid(1)]));$meta[23]['_seopress_titles_desc']='Human edited SEO';check(is_wp_error(Nova_Bridge_Suite_Owned_CPT_Writer::apply($p,uuid(1)))&&get_post_meta(23,'_seopress_titles_desc')==='Human edited SEO','SEO edits made after planning are not overwritten');
foreach ( [ 'service_page', 'blog' ] as $type ) {
    reset_fake(); [ $legacy, $cfg ] = fixture( $type );
    $template = $cfg['template'] + [ 'name' => 'Owned CPT fixture', 'page_type' => $type === 'blog' ? 'informative' : 'service', 'mapping' => [ 'version' => 3 ] ];
    $template['definition']['fields'] = []; $template['definition']['groups'] = [];
    foreach ( $cfg['local']['fields'] as $id => $field ) { $template['definition']['fields'][] = [ 'id' => $id, 'label' => $field['target'], 'value_type' => $field['value_type'], 'required' => $field['target'] === '/title' ]; }
    $cfg['template'] = $template;
    $wire = $legacy; unset( $wire['kind'], $wire['schema_version'], $wire['destination_values'] );
    $wire['page_type_frontend'] = $template['page_type']; $wire['configuration'] = Nova_Bridge_Suite_Posting_Protocol::public_configuration( $template ); $wire['content'] = $legacy['destination_values'];
    $native = ok( Nova_Bridge_Suite_Posting_Protocol::writer_snapshot( $wire, $cfg ) );
    $p = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $native, $cfg, [ 'operation_id' => uuid( 1 ) ] ) );
    $r = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $p, uuid( 1 ) ) ); ok( Nova_Bridge_Suite_Owned_CPT_Writer::verify( $p, $r ) );
    $intro = $type === 'blog' ? 'blog_intro' : 'sp_intro';
    check( $inserts === 1 && $saves === 1 && $r['cms_post_status'] === 'publish' && $posts[10]->post_title === 'My title 501' && $meta[10][$intro] === '<p>Fresh content 501</p>', 'Unified destination fields publish exactly one native ' . $type . ' with expected title/body.' );
}
foreach ( [ 'service_page', 'blog' ] as $type ) {
    foreach ( [ 'crash_insert', 'crash_save' ] as $interruption ) {
        reset_fake(); $old = planned( $type, '501', 1 ); $GLOBALS[$interruption] = true;
        check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $old, uuid( 1 ) ) ), 'Interrupted CPT predecessor is retained.' );
        $before = $saves; $retired = ok( Nova_Bridge_Suite_Owned_CPT_Writer::supersede( $old, uuid( 1 ) ) );
        check( $retired['post_id'] === 10 && $saves === $before, 'Retirement never finishes the old CPT save.' );
        $new = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( planned( $type, '502', 2 ), uuid( 2 ) ) );
        check( $new['post_id'] === 10 && $inserts === 1 && $posts[10]->post_title === 'My title 502', 'Newer CPT content reuses the reserved native page.' );
    }
}
foreach ( [ 'edit_posts', 'publish_posts' ] as $cap ) {
    reset_fake(); $p = planned(); $denied_caps = [ $cap ];
    check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $p, uuid( 1 ) ) ) && 0 === $inserts, 'Revoking a target CPT capability after planning prevents draft reservation.' );
    $denied_caps = [];
}
reset_fake(); $options['active_plugins'] = [ 'wp-seopress/seopress.php' ]; [ $content, $config ] = seo_fixture();
$p = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $content, $config, [ 'operation_id' => uuid( 1 ) ] ) );
$crash_save = true; Nova_Bridge_Suite_Owned_CPT_Writer::apply( $p, uuid( 1 ) ); $denied_caps = [ 'edit_post' ];
check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::recover( $p, uuid( 1 ) ) ) && '' === get_post_meta( 10, '_seopress_titles_desc' ), 'Recovery cannot finish native SEO writes after target-edit permission is revoked.' );
$denied_caps = [];
foreach ( [ 'service_page', 'blog' ] as $type ) {
    foreach ( [ 'created', 'adopted', 'pending_legacy', 'pending_legacy_hidden', 'pending_localized_hidden' ] as $case ) {
        reset_fake(); [ $english, $cfg ] = fixture( $type ); $english['language'] = 'en-US';
        $pending = strpos( $case, 'pending' ) === 0; $GLOBALS['unresolved_drafts'] = strpos( $case, 'hidden' ) !== false;
        if ( $case === 'adopted' ) { $posts[23] = (object) [ 'ID' => 23, 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Unowned page', 'post_name' => 'article', 'post_parent' => 0, 'post_content_filtered' => '' ]; }
        $first = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $english, $cfg, [ 'operation_id' => uuid( 301 ) ] ) );
        if ( $pending ) { $crash_insert = true; check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $first, uuid( 301 ) ) ), 'Insert acknowledgement can be lost before the reservation ID is journaled.' ); }
        else { $saved = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $first, uuid( 301 ) ) ); }
        if ( $case === 'adopted' ) { check( $saved['post_id'] === 23 && $inserts === 0, 'A genuinely unowned existing CPT remains adoptable.' ); }
        if ( strpos( $case, 'pending_legacy' ) === 0 ) {
            $localized = 'nova_cpt_url_' . hash( 'sha256', $english['site_id'] . ':42:en-us' );
            $legacy = 'nova_cpt_url_' . hash( 'sha256', $english['site_id'] . ':42' );
            $options[$legacy] = $options[$localized]; unset( $options[$localized] );
            check( $options[$legacy]['post_id'] === 0, 'Legacy pending association has no returned native ID.' );
        }
        $before_posts = serialize( $posts ); $before_meta = serialize( $meta ); $before_saves = $saves;
        [ $dutch ] = fixture( $type, '502' ); $dutch['language'] = 'nl-NL'; $dutch['content_item_id'] = '202';
        check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::policy( $dutch, $cfg ) ) && is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $dutch, $cfg, [ 'operation_id' => uuid( 302 ) ] ) ), $case . ': another locale cannot adopt the same native URL.' );
        check( serialize( $posts ) === $before_posts && serialize( $meta ) === $before_meta && $saves === $before_saves, 'Rejected cross-locale adoption leaves native content and ownership unchanged.' );
        if ( $pending ) {
            $proof = ok( Nova_Bridge_Suite_Owned_CPT_Writer::recover( $first, uuid( 301 ) ) );
            $saved = $proof['state'] === 'not_committed' ? ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $first, uuid( 301 ) ) ) : $proof;
            check( $inserts === 1 && $saved['post_id'] === 10 && $options['nova_cpt_operation_' . hash( 'sha256', uuid( 301 ) )]['plan'] === $first, 'The original frozen legacy operation still recovers its one reservation.' );
        }
        [ $alias ] = fixture( $type, '502' ); $alias['language'] = 'EN_us';
        $next = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $alias, $cfg, [ 'operation_id' => uuid( 303 ) ] ) );
        check( ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $next, uuid( 303 ) ) )['post_id'] === $saved['post_id'], 'Canonical aliases retain the native owner for later versions.' );
    }
    reset_fake(); [ $english, $cfg ] = fixture( $type ); $english['language'] = 'en-US';
    $intro = $type === 'blog' ? 'blog_intro' : 'sp_intro';
    $posts[23] = (object) [ 'ID' => 23, 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'My title 501', 'post_name' => 'article', 'post_parent' => 0, 'post_content_filtered' => 'unrelated native data' ];
    $meta[23][$intro] = '<p>Fresh content 501</p>';
    $dutch = $english; $dutch['language'] = 'nl-NL'; $dutch['content_item_id'] = '202';
    $a = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $english, $cfg, [ 'operation_id' => uuid( 311 ) ] ) );
    $b = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $dutch, $cfg, [ 'operation_id' => uuid( 312 ) ] ) );
    ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $a, uuid( 311 ) ) ); $before_saves = $saves;
    check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $b, uuid( 312 ) ) ) && $saves === $before_saves && $posts[23]->post_content_filtered === 'unrelated native data', 'A competing locale plan cannot overwrite a newly claimed native page even when all fitted values match.' );
    foreach ( [ 'corrupt', [ 'language' => 'foreign' ] ] as $owner ) {
        $meta[23]['_nova_owned_cpt_owner'] = $owner;
        check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::recover( $a, uuid( 311 ) ) ) && $saves === $before_saves, 'Ambiguous or mismatched native owner data requires reconciliation before recovery.' );
    }
    reset_fake(); $old = planned( $type ); ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $old, uuid( 1 ) ) );
    $options = []; $meta = []; [ $orphan, $cfg ] = fixture( $type, '502' ); $orphan['language'] = 'en-US';
    check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $orphan, $cfg, [ 'operation_id' => uuid( 313 ) ] ) ) && $inserts === 1, 'An unassociated native creation marker cannot be adopted even when its operation journal is missing.' );
    reset_fake(); $unresolved_drafts = true; [ $english, $cfg ] = fixture( $type ); $english['language'] = 'en-US';
    $dutch = $english; $dutch['language'] = 'nl-NL'; $dutch['content_item_id'] = '202';
    $a = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $english, $cfg, [ 'operation_id' => uuid( 321 ) ] ) );
    $b = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $dutch, $cfg, [ 'operation_id' => uuid( 322 ) ] ) );
    $crash_insert = true; check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $a, uuid( 321 ) ) ), 'The first creation plan can lose its native draft reply.' );
    check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $b, uuid( 322 ) ) ) && $inserts === 1, 'The locked creation recheck refuses a competing locale plan without inserting a second draft.' );
}
require_once __DIR__ . '/locale-association-fixture.php';
foreach ( [ 'service_page', 'blog' ] as $type ) {
    check_locale_associations( Nova_Bridge_Suite_Owned_CPT_Writer::class, 'reset_fake', static function ( $version ) use ( $type ) { return fixture( $type, $version ); }, 'uuid', 'nova_cpt_url_' );
}
foreach ( [ 'service_page', 'blog' ] as $type ) {
    reset_fake(); [ $test_content, $test_configuration ] = fixture( $type );
    $test_content['url'] = 'https://example.test/lorem-ipsum-demo-informative/';
    $test_plan = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $test_content, $test_configuration, [ 'operation_id' => uuid( 401 ) ] ) );
    $test_result = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $test_plan, uuid( 401 ) ) );
    check( $test_plan['desired_status'] === 'draft' && $test_result['cms_post_status'] === 'draft', 'Application test items remain drafts in native CPT publication.' );
}
function is_multisite() { return ! empty( $GLOBALS['network_site'] ); }
function get_current_blog_id() { return 7; }
function get_site() { return (object) [ 'blog_id' => 7, 'domain' => 'example.test', 'path' => '/' ]; }
function get_site_by_path( $domain, $path ) { return (object) [ 'blog_id' => $GLOBALS['network_path_owner'] ]; }
function get_site_option( $key, $default ) { return $default; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }

reset_fake();
$network_site = true;
$network_path_owner = get_current_blog_id();
$options['home'] = 'http://example.test';
[ $content, $configuration ] = fixture();
$content['url'] = '/article/';
$plan = ok( Nova_Bridge_Suite_Owned_CPT_Writer::plan( $content, $configuration, [ 'operation_id' => uuid( 402 ) ] ) );
check( $plan['network_https_route'] === [ 'blog_id' => 7, 'home' => 'https://example.test/' ], 'The CPT plan retains the current blog and its verified HTTPS home.' );
$network_path_owner = 8;
check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $plan, uuid( 402 ) ) ) && ! $inserts && ! $saves, 'The CPT writer cannot reserve or save after another blog claims the planned path.' );
check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::recover( $plan, uuid( 402 ) ) ), 'An uncommitted CPT plan cannot authorize a retry on a remapped path.' );
$network_path_owner = 7;
$result = ok( Nova_Bridge_Suite_Owned_CPT_Writer::apply( $plan, uuid( 402 ) ) );
$network_path_owner = 8;
check( is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::verify( $plan, $result ) ) && is_wp_error( Nova_Bridge_Suite_Owned_CPT_Writer::recover( $plan, uuid( 402 ) ) ), 'Readback and recovery reject a committed CPT URL now owned by another blog.' );
echo "Owned CPT writer: $checks checks passed\n";
