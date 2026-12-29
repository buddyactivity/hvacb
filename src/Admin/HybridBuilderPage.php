<?php
namespace HVACB\Admin;
use HVACB\Reputation\HybridBuilder;
use HVACB\Reputation\ServiceContext;
use HVACB\Storefront\Brand;
defined('ABSPATH') || exit;
final class HybridBuilderPage {
 const ACTION='hvacb_hybrid_builder_save';
 const NONCE='hvacb_hybrid_builder_v1';
 public static function register(): void {
  add_action('admin_post_'.self::ACTION,array(__CLASS__,'save'));
 }
 private static function url(string $section='templates',int $service=0,array $args=array()): string {
  return add_query_arg(array_merge(array('page'=>'hvacb-reputation','tab'=>'assistant','section'=>$section,'service'=>$service),$args),admin_url('admin.php'));
 }
 public static function save(): void {
  if(!current_user_can(ReputationPage::CAP)) { wp_die('Not allowed','',array('response'=>403));
  }
  check_admin_referer(self::NONCE);
  $section=sanitize_key((string)wp_unslash($_POST['section']??''));
  if(!in_array($section,array('templates','questions'),true)) { wp_die('Invalid section','',array('response'=>400));
  }
  $product='questions'=== $section ? absint($_POST['service_id']??0):0;
  if($product&&!ServiceContext::is_valid_product($product)) { wp_die('Invalid product','',array('response'=>400));
  }
  if(sanitize_key((string)wp_unslash($_POST['intent']??''))==='restore'){
   HybridBuilder::reset($section,$product);
   wp_safe_redirect(self::url($section,$product,array('restored'=>1)));exit;
  }
  $data=isset($_POST[$section])&&is_array($_POST[$section])?wp_unslash($_POST[$section]):array();
  $errors=$section==='templates'?HybridBuilder::save_templates($data):HybridBuilder::save_questions($product,$data);
  wp_safe_redirect(self::url($section,$product,array($errors?'invalid':'saved'=>1)));exit;
 }
 private static function scope(int $service,string $section): void {
  echo '<form class="hvacb-studio-scope" method="get"><input type="hidden" name="page" value="hvacb-reputation"><input type="hidden" name="tab" value="assistant"><input type="hidden" name="section" value="'.esc_attr($section).'"><label for="hvacb-builder-product">Choose service</label><select name="service" id="hvacb-builder-product"><option value="0">All services / industry defaults</option>';
  foreach(ServiceContext::products() as $id){
   $id=absint($id);
   echo '<option value="'.$id.'"'.selected($service,$id,false).'>'.esc_html( ServiceContext::plain( (string) get_the_title( $id ) ) ).'</option>';
  }
  echo '</select><button class="button" type="submit">Load service</button></form>';
 }
 private static function start_form(string $section,int $product=0): void {
  echo '<form method="post" id="hvacb-builder-form" action="'.esc_url(admin_url('admin-post.php')).'"><p id="hvacb-builder-error" role="alert" hidden></p>';
  wp_nonce_field(self::NONCE);
  echo '<input type="hidden" name="action" value="'.esc_attr(self::ACTION).'"><input type="hidden" name="section" value="'.esc_attr($section).'"><input type="hidden" name="service_id" value="'.$product.'">';
 }
 private static function end_form(): void {
  echo '<div class="hvacb-studio-actions"><button type="submit" class="button button-primary" name="intent" value="save">Save changes</button> <button type="submit" name="intent" value="restore" formnovalidate class="button" data-builder-restore>Restore defaults</button> <button type="button" class="button" data-builder-discard>Discard changes</button><span data-builder-unsaved hidden>Unsaved changes</span></div></form>';
 }
 public static function render(string $section,int $product): void {
  if(!in_array($section,array('templates','questions','preview'),true)) { $section='templates';
  }
  $product=$product&&ServiceContext::is_valid_product($product)?$product:0;
  echo '<section class="hvacb-studio hvacb-hybrid" id="hvacb-studio"><div class="hvacb-studio-hero"><div><span class="hvacb-studio-eyebrow">REPUTATION / REVIEW EXPERIENCE</span><h2>Hybrid Review Builder</h2><p>Combine customer-selected emotions, actual service details, business information and editable templates. Every claim must reflect a customer response.</p></div><a class="button" href="'.esc_url(self::url('preview',$product)).'">Preview customer journey</a></div>';
  echo '<nav class="hvacb-builder-tabs" aria-label="Review Builder"><a class="'.($section==='templates'?'is-current':'').'" href="'.esc_url(self::url('templates',$product)).'">1. Review suggestions</a><a class="'.($section==='questions'?'is-current':'').'" href="'.esc_url(self::url('questions',$product)).'">2. Questions and meanings</a><a class="'.($section==='preview'?'is-current':'').'" href="'.esc_url(self::url('preview',$product)).'">3. Live preview</a><a href="'.esc_url(self::url('invitation',$product)).'">Invitations</a><a href="'.esc_url(self::url('feedback',$product)).'">Private support</a></nav>';
  if(isset($_GET['saved'])) { echo '<div class="notice notice-success inline"><p>Saved.</p></div>';
  }
  if(isset($_GET['invalid'])) { echo '<div class="notice notice-error inline"><p>The settings were not saved. Check question answers, template placeholders and wording.</p></div>';
  }
  if(isset($_GET['restored'])) { echo '<div class="notice notice-success inline"><p>Industry defaults restored.</p></div>';
  }
  echo '<div class="hvac-studio-panel">';
  if($section==='templates') { self::templates();
  } elseif($section==='questions') { self::questions($product);
  } else { self::preview($product);
  }
  echo '</div></section>';
 }
 private static function templates(): void {
  echo '<span class="hvacb-studio-eyebrow">TEMPLATE LIBRARY</span><h3>Review suggestions</h3><p class="description">Ready-to-edit structures with verified placeholders. Eight of ten default examples contain the requested positive expressions. These expressions appear in a customer draft only when matching answers are selected.</p>';
  echo '<div class="hvacb-studio-tip"><strong>Tap to insert a placeholder</strong><div class="hvacb-studio-tokens">';
  foreach(array('business_name','service','area_name','category_name','location_clause','selected_sentences','customer_own_words') as $key){
   echo '<button class="button" type="button" data-hybrid-token="{{'.esc_attr($key).'}}">{{'.esc_html($key).'}}</button>';
  }
  echo '</div></div>';
  self::start_form('templates');
  echo '<div id="hvacb-hybrid-templates">';
  foreach(HybridBuilder::templates() as $t){
   echo '<div class="hvacb-hybrid-template" data-hybrid-template><input type="hidden" name="templates[][id]" value="'.esc_attr($t['id']).'">';
   echo '<div class="hvacb-studio-item-head"><input class="large-text" aria-label="Template title" name="unused-title" value="'.esc_attr($t['name']).'" data-hybrid-title><button type="button" class="button-link-delete" data-hybrid-remove>Remove</button></div>';
   echo '<textarea rows="4" maxlength="1000" data-hybrid-body aria-label="Review template body">'.esc_textarea($t['body']).'</textarea>';
   echo '<small>Required customer answers: '.esc_html(implode(', ',(array)$t['requires'])?:'None — supports any sentiment').'</small></div>';
  }
  echo '</div><button type="button" class="button" id="hvacb-hybrid-add-template">+ Add review suggestion</button>';
  $ids=ServiceContext::products();
  $demo_product=absint($ids[0]??0);
  $config=array('questions'=>HybridBuilder::questions($demo_product),
    'context'=>HybridBuilder::context(ServiceContext::preview($demo_product),Brand::get()));
  echo '<script type="application/json" id="hvacb-hybrid-editor-sample">'.wp_json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';
  echo '<div class="hvacb-studio-inline-preview"><strong>Live example from this template</strong><p class="description">Select a sample customer experience. This uses the real review composer, not placeholder text. No customer data is used.</p><label for="hvacb-hybrid-sample-sentiment">Sample answers</label><select id="hvacb-hybrid-sample-sentiment"><option value="positive">Positive experience</option><option value="mixed">Mixed experience</option><option value="negative">Negative experience</option></select><p id="hvacb-hybrid-template-preview" role="status" aria-live="polite">Choose a template to edit.</p><a class="button" href="'.esc_url(self::url('preview')).'">Open full customer preview</a></div>';
  self::end_form();
 }
 private static function questions(int $product): void {
  echo '<span class="hvacb-studio-eyebrow">INDUSTRY-AWARE QUESTION BANK</span><h3>Questions, answers and sentence meanings</h3><p class="description">Use single-choice, multiple-choice, or free-text. Every choice has an answer displayed to the customer, a meaning (positive, neutral, mixed, negative), and an exact sentence offered only when selected.</p>';
  self::scope($product,'questions');
  self::start_form('questions',$product);
  echo '<div id="hvacb-hybrid-question-cards">';
  $prior=array();
  $opened=0;
  foreach(HybridBuilder::questions($product) as $q){
   echo '<details class="hvacb-rep-question-card"'.( $opened++===0 ? ' open' : '' ).' data-hybrid-question><summary><strong>'.esc_html($q['question']).'</strong><span>'.esc_html($q['type']).'</span></summary><div class="hvacb-rep-question-fields">';
   echo '<input type="hidden" data-hq-id value="'.esc_attr($q['id']).'"><label>Question wording<input class="large-text" data-hq-text maxlength="180" value="'.esc_attr($q['question']).'"></label>';
   echo '<label>Answer type <select data-hq-type><option value="radio"'.selected($q['type'],'radio',false).'>Radio / single choice</option><option value="checkbox"'.selected($q['type'],'checkbox',false).'>Checkbox / multiple choices</option><option value="text"'.selected($q['type'],'text',false).'>Free-text response</option></select></label>';
   echo '<label>Show this question<select data-hq-when data-initial-when="'.esc_attr($q['show_when']??'').'"><option value="">Always</option>';
   foreach($prior as $pair) { echo '<option value="'.esc_attr($pair['id']).'"'.selected((string)($q['show_when']??''),(string)$pair['id'],false).'>'.esc_html($pair['text']).'</option>';
   }
   echo '</select></label>';
   echo '<div class="hvacb-hybrid-answer-list">';
   foreach((array)$q['options'] as $o){
    echo '<div class="hvacb-hybrid-answer" data-hybrid-answer><input type="hidden" data-ha-id value="'.esc_attr($o['id']).'"><label>Customer option<input data-ha-label maxlength="120" value="'.esc_attr($o['label']).'"></label><label>Meaning<select data-ha-meaning>';
    foreach(array('positive','neutral','mixed','negative') as $meaning) { echo '<option value="'.esc_attr($meaning).'"'.selected($o['meaning'],$meaning,false).'>'.esc_html(ucfirst($meaning)).'</option>';
    }
    echo '</select></label><label>Sentence in review<input data-ha-sentence maxlength="220" value="'.esc_attr($o['sentence']).'"><small class="hvacb-hybrid-word-count" data-ha-word-count>20 words recommended</small></label><button type="button" class="button-link-delete" data-ha-remove>Remove option</button></div>';
   }
   foreach((array)$q['options'] as $o) { $prior[]=array('id'=>$o['id'],'text'=>$q['question'].' — '.$o['label']);
   }
   echo '</div><div class="hvacb-hybrid-question-tools"><button type="button" class="button" data-ha-add>+ Add answer</button><button type="button" class="button-link-delete" data-hq-remove>Remove question</button></div></div></details>';
  }
  echo '</div><div class="hvacb-hybrid-question-tools"><button class="button" type="button" id="hvacb-hybrid-add-question">+ Add question</button></div>';
  self::end_form();
 }
 private static function preview(int $product): void {
  // service=0 is a navigation default, not an imaginary service.
  // Prefer an actual published FluentCart catalogue item for a meaningful simulation.
  $products = ServiceContext::products();
  $selected = $product ?: absint( $products[0] ?? 0 );
  if ( $selected && ! ServiceContext::is_valid_product( $selected ) ) { $selected=0;
  }
  self::scope( $selected, 'preview' );
  $ctx=HybridBuilder::context(ServiceContext::preview($selected),Brand::get());
  $data=array(
   'context'=>$ctx,'questions'=>HybridBuilder::questions($selected),
   'templates'=>HybridBuilder::templates(),
   'preview_only'=>true
  );
  echo '<span class="hvacb-studio-eyebrow">INTERACTIVE, SAFE SIMULATION</span><h3>Full customer experience preview</h3>';
  echo '<p class="description">Explore the complete customer journey from invitation to editing a review suggestion, copying and reaching Google, or requesting private support. Nothing is sent, saved, submitted, or posted.</p>';
  if(!$selected) { echo '<p class="notice notice-warning inline">No published services found. Catalogue-dependent preview is unavailable.</p>';
  }
  if(empty($ctx['area_name'])) { echo '<p class="notice notice-warning inline">No single store city is configured. The customer can optionally enter a city in the review assistant.</p>';
  }
  echo '<script type="application/json" id="hvacb-hybrid-preview-data">'.wp_json_encode($data,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';
  echo '<div class="hvacb-studio-device-switch" role="group" aria-label="Preview screen size"><button class="button button-primary" data-hybrid-device="mobile" type="button" aria-pressed="true">Mobile</button><button class="button" data-hybrid-device="desktop" type="button" aria-pressed="false">Desktop</button></div>';
  echo '<div class="hvacb-studio-simulator" id="hvacb-hybrid-preview-device" data-device="mobile" aria-label="Simulated customer screen">';
  echo '<div class="hvacb-studio-simbrand">'.esc_html($ctx['business_name']?:get_bloginfo('name')).'<small>Preview only · simulated customer</small></div>';
  echo '<div class="hvacb-studio-simservice"><small>SERVICE BEING REVIEWED</small><strong>'.esc_html($ctx['service']).'</strong><small>'.esc_html($ctx['category_name']).($ctx['area_name']?' · '.esc_html($ctx['area_name']):'').'</small><button type="button" class="button button-small" data-hybrid-show-service aria-expanded="false" aria-controls="hvacb-hybrid-service-picker">Change service</button><select id="hvacb-hybrid-service-picker" data-hybrid-service-picker aria-label="Choose a different service to preview" hidden>';
  foreach($products as $id){
   $id=absint($id);
   if(!ServiceContext::is_valid_product($id)) { continue;
   }
   echo '<option value="'.esc_attr(self::url('preview',$id)).'"'.selected($selected,$id,false).'>'.esc_html( ServiceContext::plain( (string) get_the_title( $id ) ) ).'</option>';
  }
  echo '</select></div>';
  echo '<section data-hybrid-step="start"><h4>Would you like to share your experience?</h4><p>Share your genuine experience with the business. You may use the assistant, write directly on Google, or contact the team privately.</p>';
  echo '<div class="hvacb-studio-simbuttons"><button type="button" data-hybrid-go="questions">Help me express my experience</button><button type="button" data-hybrid-go="google">Write directly on Google</button></div></section>';
  echo '<section data-hybrid-step="questions" hidden><h4>How was your experience?</h4><p>Choose what happened; no typing is required to receive review suggestions.</p>';
  echo '<div class="hvacb-preview-location"><label for="hvacb-preview-location-mode"><strong>Location in review (optional)</strong></label>';
  echo '<select id="hvacb-preview-location-mode"><option value="suggested">Use suggested city</option><option value="other">Choose another city / area</option><option value="none">Do not mention a location</option></select>';
  echo '<div id="hvacb-preview-location-other-wrap" hidden><label for="hvacb-preview-location-other">City or area</label><input id="hvacb-preview-location-other" maxlength="90" placeholder="e.g. Thane"></div>';
  echo '<small data-hybrid-location-hint></small></div><div data-hybrid-questions></div>';
  echo '<p data-hybrid-error class="hvacb-hybrid-error" role="status" aria-live="polite"></p>';
  echo '<button type="button" class="button button-primary" data-hybrid-generate>See review suggestions</button></section>';
  echo '<section data-hybrid-step="draft" hidden><h4>Your editable review suggestion</h4><p>Choose the words that reflect your experience. Edit freely before copying.</p><div data-hybrid-results></div>';
  echo '<label for="hvacb-preview-review-edit"><strong>Your final editable text</strong></label><textarea id="hvacb-preview-review-edit" rows="6" maxlength="3000"></textarea><button type="button" class="button" data-hybrid-shorten>Make this review shorter</button>';
  echo '<div class="hvacb-studio-simbuttons"><button type="button" data-hybrid-copy>Simulate copying</button><button type="button" data-hybrid-go="google">Preview Google destination</button></div>';
  echo '<p data-hybrid-copy-status role="status" aria-live="polite"></p><button type="button" class="button" data-hybrid-go="questions">Back to questions</button></section>';
  echo '<section data-hybrid-step="google" hidden><h4>Google review destination</h4><p>In the real experience, this opens the business Google review page whether the customer was pleased, dissatisfied, or skipped the assistant.</p><p>This preview never navigates to Google.</p></section>';
  echo '<section data-hybrid-step="help" hidden><h4>Private assistance</h4><p>The customer can independently send a service concern to the business team, linked to the verified booking. The preview never creates a case.</p></section>';
  echo '<div class="hvacb-studio-simfooter"><button type="button" data-hybrid-go="help">Contact our team privately</button><button type="button" data-hybrid-go="start">Restart preview</button></div></div>';
 }
}
