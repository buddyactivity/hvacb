<?php
namespace HVACB\Reputation;
use HVACB\Core\BusinessContext;
defined( 'ABSPATH' ) || exit;
final class HybridBuilder {
 const OPTION = 'hvacb_hybrid_review_v1';
 const DEFAULT_ANSWER_SENTENCE_WORDS = 20;
 public static function default_questions(): array {
  return array(
   array('id'=>'emotion','type'=>'radio','question'=>'How would you describe your experience?','options'=>array(
    array('id'=>'wonderful','label'=>'Wonderful','sentence'=>'My overall experience felt wonderful, and I came away genuinely happy with how this visit went from beginning to end.','meaning'=>'positive'),
    array('id'=>'impressed','label'=>'Very impressed','sentence'=>'I was genuinely impressed by this experience, particularly by the overall standard I noticed throughout my time with the business.','meaning'=>'positive'),
    array('id'=>'okay','label'=>'It was okay','sentence'=>'My experience was generally okay, without anything particularly memorable standing out to me during or immediately after the service visit.','meaning'=>'neutral'),
    array('id'=>'disappointed','label'=>'Disappointed','sentence'=>'I felt disappointed by the experience because it did not turn out the way I had originally hoped when booking.','meaning'=>'negative'))),
   array('id'=>'positive_detail','type'=>'text','question'=>'What personally stood out about the experience?','show_when'=>'wonderful','options'=>array()),
   array('id'=>'improvement_detail','type'=>'text','question'=>'What could have been improved about the visit?','show_when'=>'disappointed','options'=>array()),
   array('id'=>'expectations','type'=>'radio','question'=>'How did it compare with your expectations?','options'=>array(
    array('id'=>'exceeded','label'=>'Exceeded expectations','sentence'=>'The result exceeded my expectations, and I came away feeling more satisfied than I had anticipated before receiving the service.','meaning'=>'positive'),
    array('id'=>'met','label'=>'Met expectations','sentence'=>'The service met my expectations overall, and the experience was broadly in line with what I had expected when booking.','meaning'=>'neutral'),
    array('id'=>'below','label'=>'Below expectations','sentence'=>'The service fell below my expectations, and I was left feeling that the result did not match what I hoped.','meaning'=>'negative'))),
   array('id'=>'team','type'=>'radio','question'=>'What was your impression of the team?','options'=>array(
    array('id'=>'professional','label'=>'Professional, friendly, and skilled','sentence'=>'The team was professional, friendly, and skilled, which made a very positive impression on me throughout my interaction with them.','meaning'=>'positive'),
    array('id'=>'helpful','label'=>'Helpful','sentence'=>'I found the team helpful during my visit, and their willingness to assist made the experience easier for me overall.','meaning'=>'positive'),
    array('id'=>'neutral_team','label'=>'Nothing in particular','sentence'=>'My interaction with the team felt fairly ordinary, without any particular strengths or problems standing out during this service visit.','meaning'=>'neutral'),
    array('id'=>'concern_team','label'=>'Some issues','sentence'=>'I had concerns about communication with the team, and I would have appreciated clearer information during my service experience overall.','meaning'=>'negative'))),
   array('id'=>'result','type'=>'radio','question'=>'What happened after the service?','options'=>array(
    array('id'=>'amazing','label'=>'It turned out amazing','sentence'=>'The result turned out amazing to me, and I felt pleased with how the service worked out in the end.','meaning'=>'positive'),
    array('id'=>'improved','label'=>'There was improvement','sentence'=>'I noticed an improvement after the service, and that difference was something I personally appreciated when considering the overall experience.','meaning'=>'positive'),
    array('id'=>'partial','label'=>'Only partly improved','sentence'=>'The service brought some improvement, but the original concern was not fully resolved, so my experience felt mixed overall afterward.','meaning'=>'mixed'),
    array('id'=>'unresolved','label'=>'Problem unresolved','sentence'=>'The issue remained unresolved after the service, and I was disappointed that my original reason for booking had not improved.','meaning'=>'negative'))),
   array('id'=>'return','type'=>'radio','question'=>'Would you book with this business again?','options'=>array(
    array('id'=>'definitely','label'=>'Yes, definitely','sentence'=>'I\'ll definitely be back, because based on this experience I would feel happy choosing this business again in the future.','meaning'=>'positive'),
    array('id'=>'maybe','label'=>'Maybe','sentence'=>'I might book with this business, although I would want to consider my experience and circumstances before deciding next time.','meaning'=>'neutral'),
    array('id'=>'no','label'=>'No','sentence'=>'I would not book with this business again based on this experience, which did not meet my needs or expectations.','meaning'=>'negative'))),
   array('id'=>'recommend','type'=>'radio','question'=>'Would you recommend this business?','options'=>array(
    array('id'=>'recommend_yes','label'=>'Yes, highly recommend','sentence'=>'I highly recommend this business based on my experience, and I would feel comfortable suggesting it to others considering services.','meaning'=>'positive'),
    array('id'=>'recommend_maybe','label'=>'Possibly','sentence'=>'I might recommend this business in some circumstances, although my experience left me with a few things to think about.','meaning'=>'neutral'),
    array('id'=>'recommend_no','label'=>'No','sentence'=>'I would not recommend this business based on my experience, and I would want others to consider my concerns first.','meaning'=>'negative'))),
   array('id'=>'repeat','type'=>'radio','question'=>'Have you booked with this business previously?','options'=>array(
    array('id'=>'excellent_every','label'=>'Yes, excellent every time','sentence'=>'Excellent service every time has been my experience with this business, and that consistency is why I keep choosing them.','meaning'=>'positive'),
    array('id'=>'happy_every','label'=>'Yes, I always leave happy','sentence'=>'I have left happy after every visit to this business, and that repeated satisfaction is something I really value personally.','meaning'=>'positive'),
    array('id'=>'varied','label'=>'Yes, experiences varied','sentence'=>'My experiences with this business have varied between visits, and I have not felt the same way about every appointment.','meaning'=>'mixed'),
    array('id'=>'first','label'=>'No, first visit','sentence'=>'This was my first visit to the business, so my impressions are based entirely on this one particular service experience.','meaning'=>'neutral'))),
   array('id'=>'space','type'=>'radio','question'=>'How was the space or work area?','options'=>array(
    array('id'=>'welcoming','label'=>'Clean and welcoming','sentence'=>'I found a clean and welcoming space during my visit, which made the setting feel comfortable and pleasant to me.','meaning'=>'positive'),
    array('id'=>'fine','label'=>'Fine','sentence'=>'The space seemed fine to me during this service, and I did not notice anything that particularly affected my experience.','meaning'=>'neutral'),
    array('id'=>'untidy','label'=>'Needed attention','sentence'=>'I felt the work area needed more attention, and its condition was one aspect of the service that concerned me.','meaning'=>'negative'))),
   array('id'=>'highlights','type'=>'checkbox','question'=>'What stood out? Select any.','options'=>array(
    array('id'=>'on_time','label'=>'On time','sentence'=>'The appointment began on time as planned, and I appreciated that the timing matched what I had expected beforehand exactly.','meaning'=>'positive'),
    array('id'=>'explained','label'=>'Clear explanation','sentence'=>'I received a clear explanation of the work, which helped me understand what was happening during my service appointment better.','meaning'=>'positive'),
    array('id'=>'careful','label'=>'Careful service','sentence'=>'The service appeared to be handled carefully, and I appreciated the attention I noticed being given to the work itself.','meaning'=>'positive'),
    array('id'=>'late','label'=>'Delayed','sentence'=>'The appointment started later than expected, and the delay was an important part of how I experienced this service overall.','meaning'=>'negative'))),
   array('id'=>'own_words','type'=>'text','question'=>'What detail do you personally remember?','options'=>array()),
   array('id'=>'reason','type'=>'text','question'=>'What prompted you to book?','options'=>array()),
   array('id'=>'additional','type'=>'text','question'=>'Anything else you would like to add?','options'=>array())
  );
 }
 public static function phrase_rules(): array {
  return array(
   'wonderful'=>'wonderful','exceeded my expectations'=>'exceeded',
   'highly recommend'=>'recommend_yes','professional, friendly, and skilled'=>'professional',
   'turned out amazing'=>'amazing','excellent service every time'=>'excellent_every',
   'always makes sure i leave happy'=>'happy_every',
   'clean and welcoming space'=>'welcoming','definitely be back'=>'definitely'
  );
 }
 private static function template(string $id,string $name,string $body): array {
  return array('id'=>$id,'name'=>$name,'body'=>$body,'requires'=>self::required($body));
 }
 public static function default_templates(): array {
  return array(
   self::template('wonderful','Wonderful service','Had a wonderful {{service}} experience at {{business_name}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('exceeded','Exceeded expectations','{{business_name}} exceeded my expectations for {{service}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('recommend','Highly recommend','Highly recommend {{business_name}} for {{category_name}}{{location_clause}}! I booked {{service}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('professional','Professional and friendly','The team at {{business_name}} was professional, friendly, and skilled during my {{service}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('amazing','Amazing result','My {{service}} turned out amazing thanks to the team at {{business_name}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('everytime','Consistently excellent','Excellent service every time! I returned to {{business_name}} for {{service}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('always_happy','Always happy','{{business_name}} always makes sure I leave happy after my {{service}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('welcoming','Clean and welcoming','A clean and welcoming space at {{business_name}}{{location_clause}}. I booked {{service}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('balanced','Full experience','I booked {{service}} with {{business_name}}{{location_clause}} for {{category_name}}. {{selected_sentences}} {{customer_own_words}}'),
   self::template('short','Short experience','I booked {{service}} with {{business_name}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}')
  );
 }
 public static function required(string $body): array {
  $tags=array();
  foreach(self::phrase_rules() as $phrase=>$id) { if(false!==stripos($body,$phrase)) { $tags[]=$id;
  }
  }
  return array_values(array_unique($tags));
 }
 public static function stored(): array {
  $r=get_option(self::OPTION,array());return is_array($r)?$r:array();
 }
 public static function templates(): array {
  $all=self::stored();
  return isset($all['templates'])&&is_array($all['templates'])?$all['templates']:self::default_templates();
 }
 public static function industry_question(int $product=0): ?array {
  $industry=BusinessContext::type();
  $service=$product?ServiceContext::plain( (string) get_the_title($product) ):'';
  if($industry==='hvac'){
   // Diagnosis/inspection must never imply an AC was repaired or cooling improved.
   $diagnostic=(bool)preg_match('/diagnos|inspect|assessment|survey|fault.?finding|check.?up/i',$service);
   if($diagnostic){
    return array('id'=>'industry_result','type'=>'radio',
     'question'=>'What did the AC inspection or diagnosis help you understand?',
     'options'=>array(
      array('id'=>'diagnosis_clear','label'=>'Issue identified and explained',
       'sentence'=>'The technician identified the AC issue during the inspection and explained the findings clearly, helping me understand what needed attention.',
       'meaning'=>'positive'),
      array('id'=>'diagnosis_partial','label'=>'Some findings, more questions',
       'sentence'=>'The inspection helped me understand part of the AC problem, although I still had some unanswered questions afterward about it.',
       'meaning'=>'mixed'),
      array('id'=>'diagnosis_unclear','label'=>'The cause is still unclear',
       'sentence'=>'The inspection did not identify the AC issue, so I remained unsure what was causing the problem after the visit.',
       'meaning'=>'negative'),
      array('id'=>'diagnosis_no_fault','label'=>'No fault found and explained',
       'sentence'=>'The technician found no fault during the inspection and explained that result clearly, which was useful information for me afterward.',
       'meaning'=>'neutral')
     ));
   }
   $repair=(bool)preg_match('/repair|fix|troubleshoot/i',$service);
   $prompt=$repair?'What happened with the original AC problem?':'Did you notice a difference after the AC service?';
   $responses=$repair?array(
    array('id'=>'repair_resolved','label'=>'Fully resolved','sentence'=>'The AC issue was resolved after the visit, which was the outcome I had hoped for when booking the service.','meaning'=>'positive'),
    array('id'=>'repair_partial','label'=>'Partly resolved','sentence'=>'The original AC issue improved somewhat after the visit, although the problem was not fully resolved as I had hoped.','meaning'=>'mixed'),
    array('id'=>'repair_remains','label'=>'Still unresolved','sentence'=>'The original AC problem remained after the technician\'s visit, which left me without the result I was hoping to receive.','meaning'=>'negative')
   ):array(
    array('id'=>'ac_improved','label'=>'Cooling improved','sentence'=>'I noticed that the cooling improved after the service, and that was a difference in my experience with the AC.','meaning'=>'positive'),
    array('id'=>'ac_unchanged','label'=>'No significant change','sentence'=>'I did not notice a significant change in the cooling after the visit, which was worth mentioning about my experience.','meaning'=>'neutral'),
    array('id'=>'ac_issue','label'=>'Cooling issue remained','sentence'=>'The cooling issue remained after the service, and I did not experience the improvement I had been hoping for beforehand.','meaning'=>'negative')
   );
   return array('id'=>'industry_result','type'=>'radio','question'=>$prompt,'options'=>$responses);
  }
  $map=array(
   'salon'=>array('How was the finished look?','The finished look matched what I had requested, and I was satisfied that the outcome reflected my original preferences accurately.','The finished look did not match what I had requested, which left me disappointed with the result of this appointment.'),
   'plumber'=>array('How was the plumbing issue after the work?','The plumbing problem was resolved after the service, and I was glad that the issue I reported had been addressed.','The plumbing issue remained after the work, so I did not get the outcome I expected when booking the visit.'),
   'automotive'=>array('How was the vehicle after the work?','The vehicle issue I reported was resolved after the service, which was exactly what I hoped the appointment would provide.','The reported vehicle issue remained after the visit, and I was left concerned because the original problem had not changed.'),
   'electrician'=>array('How was the electrical issue after the visit?','The electrical issue was resolved after the visit, and I appreciated getting the result I had hoped for when booking.','The electrical issue remained after the visit, which meant the concern I originally reported was still unresolved for me afterward.'),
   'restaurant'=>array('How was your visit overall?','My restaurant visit met my expectations overall, and I felt the experience matched what I had anticipated before coming in.','Parts of my restaurant visit fell short of expectations, and those details affected how I felt about the experience overall.')
  );
  if(!isset($map[$industry])) { return null;
  }
  $parts=$map[$industry];
  return array('id'=>'industry_result','type'=>'radio','question'=>$parts[0],'options'=>array(
   array('id'=>'industry_good','label'=>'As expected','sentence'=>$parts[1],'meaning'=>'positive'),
   array('id'=>'industry_bad','label'=>'Not as expected','sentence'=>$parts[2],'meaning'=>'negative')
  ));
 }
 public static function questions(int $product=0): array {
  $all=self::stored();
  if($product && isset($all['by_product'][$product]) && is_array($all['by_product'][$product])) { return $all['by_product'][$product];
  }
  $hasGlobal=isset($all['questions']) && is_array($all['questions']);
  $defaults=$hasGlobal?$all['questions']:self::default_questions();
  $extra=self::industry_question($product);
  if(!$extra) { return $defaults;
  }
  $generic=self::industry_question(0);
  $found=false;
  foreach($defaults as &$group){
   if(($group['id']??'')!=='industry_result') { continue;
   }
   $found=true;
   // Preserve deliberately edited owner language, but never carry a generic AC
   // cleaning question into an AC repair product by accident.
   if(!$hasGlobal || ($generic && ($group['question']??'')===($generic['question']??''))) { $group=$extra;
   }
   break;
  }
  unset($group);
  if(!$found && !$hasGlobal) { array_splice($defaults,4,0,array($extra));
  }
  // A booked diagnosis/repair has its own result question. Do not also ask the
  // generic result question, which may incorrectly imply that work was repaired.
  if(!$hasGlobal){
   $defaults=array_values(array_filter($defaults,static function($question){
    return ($question['id']??'')!=='outcome';
   }));
  }
  return $defaults;
 }
 public static function reset(string $section,int $product=0): void {
  $all=self::stored();
  if($section==='templates') { unset($all['templates']);
  } elseif($product) { unset($all['by_product'][$product]);
  } else { unset($all['questions']);
  }
  update_option(self::OPTION,$all,false);
 }
 public static function field($v,int $max): string {
  $s=trim(sanitize_textarea_field((string)$v));
  return function_exists('mb_substr')?mb_substr($s,0,$max):substr($s,0,$max);
 }
 public static function save_templates(array $raw): array {
  $out=array();$seen=array();
  foreach($raw as $row){
   if(!is_array($row)) { continue;
   }
   $body=self::field($row['body']??'',1000);
   if(!$body) { continue;
   }
   if(preg_match('/(?:5[ -]*star|five[ -]*star|discount|reward|free gift)/i',$body)) { return array('Review templates cannot contain rating requests or incentives.');
   }
   if(preg_match('/\b(?:best (?:service|business|experience)|perfect|flawless|outstanding|exceptional|fantastic|great|superb|brilliant|phenomenal|incredible|terrific)\b/i',$body)) { return array('Use answer-mapped expressions rather than unsupported promotional claims.');
   }
   preg_match_all('/\{\{([^}]+)\}\}/',$body,$matches);
   foreach($matches[1] as $key) { if(!in_array($key,array('business_name','service','area_name','category_name','location_clause','selected_sentences','customer_own_words'),true)) { return array('Unknown review placeholder.');
   }
   }
   $id=sanitize_key((string)($row['id']??''));
   if(!$id||isset($seen[$id])) { $id='custom_'.substr(md5($body.count($out)),0,12);
   }
   $seen[$id]=true;
   $out[]=self::template($id,self::field($row['name']??'Custom suggestion',90),$body);
   if(count($out)>=20) { break;
   }
  }
  if(!$out) { return array('At least one review template is required.');
  }
  $all=self::stored();$all['templates']=$out;update_option(self::OPTION,$all,false);return array();
 }
 public static function save_questions(int $product,array $raw): array {
  $out=array();$ids=array();$priorOptions=array();
  foreach($raw as $row){
   if(!is_array($row)) { continue;
   }
   $id=sanitize_key((string)($row['id']??''));
   if(!$id||isset($ids[$id])) { continue;
   }
   $type=sanitize_key((string)($row['type']??''));
   if(!in_array($type,array('radio','checkbox','text'),true)) { continue;
   }
   $question=self::field($row['question']??'',180);
   if(!$question) { continue;
   }
   $when=sanitize_key((string)($row['show_when']??''));
   if($when && !isset($priorOptions[$when])) { return array('Conditional questions must refer to an answer from an earlier question.');
   }
   $options=array();$seen=array();
   if($type!=='text') { foreach((array)($row['options']??array()) as $o){
    if(!is_array($o)) { continue;
    }
    $oid=sanitize_key((string)($o['id']??''));
    if(!$oid||isset($seen[$oid])) { continue;
    }
    if(isset($priorOptions[$oid])) { return array('Answer identifiers must be unique across every question.');
    }
    $label=self::field($o['label']??'',120);
    $sentence=self::field($o['sentence']??'',220);
    if(!$label||!$sentence) { continue;
    }
    $meaning=sanitize_key((string)($o['meaning']??'neutral'));
    if(!in_array($meaning,array('positive','neutral','mixed','negative'),true)) { $meaning='neutral';
    }
    if(in_array($oid,array_values(self::phrase_rules()),true)){
     if($meaning!=='positive') { return array('Preset praise options must retain their positive meaning.');
     }
     $hints=array(
      'wonderful'=>'wonderful','exceeded'=>'exceed','recommend_yes'=>'recommend',
      'professional'=>'professional','amazing'=>'amazing','excellent_every'=>'excellent',
      'happy_every'=>'happy','welcoming'=>'welcoming','definitely'=>'definitely'
     );
     if(isset($hints[$oid]) && stripos($label.' '.$sentence,$hints[$oid])===false){
      return array('Preset praise options must still describe the meaning used by their review templates.');
     }
    }
    if(preg_match('/(?:five[ -]*star|5[ -]*star|discount|gift|reward)/i',$sentence)) { return array('Answer meanings cannot include incentive or rating requests.');
    }
    $options[]=array('id'=>$oid,'label'=>$label,'sentence'=>$sentence,'meaning'=>$meaning);
    $seen[$oid]=true;if(count($options)>=8) { break;
    }
   }
   }
   if($type!=='text'&&count($options)<2) { return array('Choice questions need at least two answer labels with mapped sentences.');
   }
   $out[]=array('id'=>$id,'type'=>$type,'question'=>$question,'options'=>$options,'show_when'=>$when);
   foreach($options as $option) { $priorOptions[$option['id']]=true;
   }
   $ids[$id]=true;if(count($out)>=16) { break;
   }
  }
  if(!$out) { return array('At least one question is required.');
  }
  $all=self::stored();
  if($product) { $all['by_product'][$product]=$out;
  } else { $all['questions']=$out;
  }
  update_option(self::OPTION,$all,false);return array();
 }
 public static function context(array $service,array $brand,?array $booking=null): array {
  $product=(int)($service['product_id']??0);$category='';
  if($product){
   $terms=get_the_terms($product,'product-categories');
   if(is_array($terms)&&!empty($terms[0]->name)) { $category=ServiceContext::plain( (string) $terms[0]->name );
   }
  }
  if(!$category){
   $labels=array('hvac'=>'HVAC services','salon'=>'salon services','plumber'=>'plumbing services','automotive'=>'automotive services','electrician'=>'electrical services','restaurant'=>'hospitality','cafe'=>'cafe services');
   $category=$labels[BusinessContext::type()]??'services';
  }
  $review_location=ReviewLocation::for_booking( $booking );
  $area=(string) ( $review_location['city'] ?? '' );
  return array(
   'business_name'=>ServiceContext::plain( (string) ( $brand['name'] ?? '' ) ),
   'service'=>ServiceContext::plain( (string) ( $service['label'] ?? '' ) ),
   'area_name'=>$area,'category_name'=>$category,
   'location_source'=>(string) ( $review_location['source'] ?? 'unknown' ),
   'service_kind'=>$product && preg_match('/diagnos|inspect|assessment|survey|fault.?finding/i',(string)($service['label']??'')) ? 'diagnosis' : 'general',
  );
 }
}
