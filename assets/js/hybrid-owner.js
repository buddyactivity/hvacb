(function(){
'use strict';
var root=document.getElementById('hvacb-studio');if(!root)return;
var templates=document.getElementById('hvacb-hybrid-templates'),questions=document.getElementById('hvacb-hybrid-question-cards'),form=document.getElementById('hvacb-builder-form');
var dirty=false,submitting=false;
function el(tag,attrs,text){var x=document.createElement(tag);Object.keys(attrs||{}).forEach(function(k){x.setAttribute(k,attrs[k]);});if(text!==undefined)x.textContent=text;return x;}
function newid(prefix){return prefix+'_'+Math.random().toString(36).slice(2,12);}
function markDirty(){dirty=true;var label=root.querySelector('[data-builder-unsaved]');if(label)label.hidden=false;}
function serialize(){
 form.querySelectorAll('[data-hybrid-generated]').forEach(function(x){x.remove();});
 function hidden(name,value){var i=el('input',{type:'hidden',name:name,'data-hybrid-generated':'1'});i.value=value||'';form.appendChild(i);}
 if(templates)Array.prototype.forEach.call(templates.querySelectorAll('[data-hybrid-template]'),function(row,i){
   hidden('templates['+i+'][id]',row.querySelector('input[type=hidden]').value);
   hidden('templates['+i+'][name]',row.querySelector('[data-hybrid-title]').value);
   hidden('templates['+i+'][body]',row.querySelector('[data-hybrid-body]').value);
 });
 if(questions)Array.prototype.forEach.call(questions.querySelectorAll('[data-hybrid-question]'),function(row,i){
   hidden('questions['+i+'][id]',row.querySelector('[data-hq-id]').value);
   hidden('questions['+i+'][type]',row.querySelector('[data-hq-type]').value);
   hidden('questions['+i+'][question]',row.querySelector('[data-hq-text]').value);
   hidden('questions['+i+'][show_when]',row.querySelector('[data-hq-when]')?.value||'');
   Array.prototype.forEach.call(row.querySelectorAll('[data-hybrid-answer]'),function(a,j){
     ['id','label','sentence','meaning'].forEach(function(key){
       var x=a.querySelector('[data-ha-'+key+']');
       hidden('questions['+i+'][options]['+j+']['+key+']',x?x.value:'');
     });
   });
 });
}
function validateEditor(){
 var bad='';
 if(templates){
   var count=0;
   templates.querySelectorAll('[data-hybrid-template]').forEach(function(row){
     count++;
     var body=(row.querySelector('[data-hybrid-body]')?.value||'').trim();
     if(!body){bad='Each template needs text.';return;}
     if(/\b(?:best (?:service|business|experience)|perfect|flawless|outstanding|exceptional|fantastic|great|superb|brilliant|phenomenal|incredible|terrific)\b/i.test(body)){
       bad='Review suggestions must use answer-mapped phrases, not unsupported promotional claims.';return;
     }
     if(/\b(?:five[\s-]*star|5[\s-]*star|discount|gift|reward)\b/i.test(body)){
       bad='Do not request ratings or incentives in review text.';return;
     }
     var fields=Array.from(body.matchAll(/\{\{([^}]+)\}\}/g));
     if(fields.some(function(match){return ['service','business_name','area_name','category_name','location_clause','selected_sentences','customer_own_words'].indexOf(match[1])===-1;})){
       bad='One of the template placeholders is not recognized.';
     }
   });
   if(!count)bad='Keep at least one review template.';
 }
 if(questions){
   var available={},seenQuestion={};
   questions.querySelectorAll('[data-hybrid-question]').forEach(function(card){
     var id=card.querySelector('[data-hq-id]')?.value;
     if(!id||seenQuestion[id]){bad='Each question needs a unique identifier.';return;}
     seenQuestion[id]=true;
     var text=(card.querySelector('[data-hq-text]')?.value||'').trim();
     if(!text)bad='Enter wording for each question.';
     var when=card.querySelector('[data-hq-when]')?.value;
     if(when&&!available[when])bad='A conditional question must depend on an earlier answer.';
     var type=card.querySelector('[data-hq-type]')?.value;
     if(type==='text')return;
     var count=0;
     card.querySelectorAll('[data-hybrid-answer]').forEach(function(answer){
       var oid=answer.querySelector('[data-ha-id]')?.value;
       var label=(answer.querySelector('[data-ha-label]')?.value||'').trim();
       var sentence=(answer.querySelector('[data-ha-sentence]')?.value||'').trim();
       if(!label||!sentence){bad='Each answer needs a label and sentence meaning.';return;}
       if(oid&&available[oid])bad='Each answer needs a unique identifier across all questions.';
       if(oid)available[oid]=true;
       count++;
     });
     if(count<2)bad='Single and multiple-choice questions need at least two answers.';
   });
   if(!questions.querySelector('[data-hybrid-question]'))bad='Keep at least one question.';
 }
 return bad;
}
if(form){
 form.addEventListener('input',markDirty);form.addEventListener('change',markDirty);
 form.addEventListener('submit',function(e){
   var isRestore=e.submitter&&e.submitter.value==='restore';
   if(isRestore){
     if(!window.confirm('Restore defaults for this section?')){e.preventDefault();return;}
   }else{
     var problem=validateEditor();
     var notice=document.getElementById('hvacb-builder-error');
     if(problem){
       e.preventDefault();
       if(notice){notice.textContent=problem;notice.hidden=false;notice.focus();}
       return;
     }
     if(notice)notice.hidden=true;
     serialize();
   }
   submitting=true;
 });
 window.addEventListener('beforeunload',function(e){
   if(dirty&&!submitting){e.preventDefault();e.returnValue='';}
 });
 var discard=root.querySelector('[data-builder-discard]');
 if(discard)discard.addEventListener('click',function(){
   if(dirty&&!window.confirm('Discard your unsaved changes?'))return;
   submitting=true;
   window.location.reload();
 });
}
var currentField=null;
function rowTemplate(name,body,id){
 var box=el('div',{'class':'hvacb-hybrid-template','data-hybrid-template':'1'});
 var hiddenId=el('input',{type:'hidden'});hiddenId.value=id||newid('custom');box.appendChild(hiddenId);
 var head=el('div',{'class':'hvacb-studio-item-head'});
 var title=el('input',{'class':'large-text','data-hybrid-title':'1','aria-label':'Template title'});title.value=name||'Custom suggestion';
 head.appendChild(title);var del=el('button',{type:'button','class':'button-link-delete','data-hybrid-remove':'1'},'Remove');head.appendChild(del);
 box.appendChild(head);
 var txt=el('textarea',{'rows':'4','maxlength':'1000','data-hybrid-body':'1','aria-label':'Review suggestion template'});txt.value=body||'I booked {{service}} with {{business_name}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}';
 box.appendChild(txt);box.appendChild(el('small',{},'Optional placeholders are filled from customer-approved answers. Praise requires matching selections.'));
 return box;
}
if(templates){
 templates.querySelectorAll('input[type=hidden]').forEach(function(x){x.removeAttribute('name');});
 templates.addEventListener('focusin',function(e){if(e.target.matches('[data-hybrid-body]'))currentField=e.target;});
 templates.addEventListener('click',function(e){
  var b=e.target.closest('[data-hybrid-remove]');if(!b)return;
  if(templates.querySelectorAll('[data-hybrid-template]').length<=1)return;
  b.closest('[data-hybrid-template]').remove();markDirty();
 });
 var addTemplateBtn=document.getElementById('hvacb-hybrid-add-template');
 if(addTemplateBtn)addTemplateBtn.addEventListener('click',function(){
  if(templates.querySelectorAll('[data-hybrid-template]').length>=20)return;
  var row=rowTemplate();templates.appendChild(row);markDirty();row.querySelector('textarea').focus();
 });
 root.querySelectorAll('[data-hybrid-token]').forEach(function(button){
  button.addEventListener('click',function(){
   var target=currentField||templates.querySelector('textarea');if(!target)return;
   var token=button.dataset.hybridToken,start=target.selectionStart,end=target.selectionEnd;
   target.value=target.value.slice(0,start)+token+target.value.slice(end);
   target.focus();target.setSelectionRange(start+token.length,start+token.length);markDirty();
  });
 });
 var preview=document.getElementById('hvacb-hybrid-template-preview');
 var sampleChoice=document.getElementById('hvacb-hybrid-sample-sentiment'),sampleData=null;
 try{var node=document.getElementById('hvacb-hybrid-editor-sample');if(node)sampleData=JSON.parse(node.textContent);}catch(_){}
 function showTemplate(){
  if(!preview)return;
  var target=currentField||templates.querySelector('[data-hybrid-body]');
  if(!target||!sampleData||!window.HVACBHybrid){
    preview.textContent='The sample composer is unavailable. Use the full preview to test your template.';return;
  }
  var row=target.closest('[data-hybrid-template]');
  if(!row)return;
  var template={id:row.querySelector('input[type=hidden]').value,
    name:row.querySelector('[data-hybrid-title]').value,body:target.value,requires:[]};
  var kind=sampleChoice?sampleChoice.value:'positive';
  var requirements=window.HVACBHybrid.templateRequirements(template).ids;
  var answers={},covered=0;
  (sampleData.questions||[]).forEach(function(q){
    if(q.type!=='radio'&&q.type!=='checkbox')return;
    var options=q.options||[];
    var required=options.find(function(o){return requirements.indexOf(o.id)!==-1;});
    var selection=required||null;
    if(!selection&&covered<4){
      var meaning=kind==='positive'?'positive':kind==='negative'?'negative':'mixed';
      selection=options.find(function(o){return o.meaning===meaning;})||
        (kind==='mixed'?options.find(function(o){return o.meaning==='neutral';}):null);
    }
    if(selection){
      answers[q.id]=q.type==='checkbox'?[selection.id]:selection.id;
      if(!required)covered++;
    }
  });
  if(kind==='positive')answers.additional='Sample detail: the technician explained the work clearly';
  else if(kind==='negative')answers.additional='Sample detail: the reported problem was not resolved';
  else answers.additional='Sample detail: some parts of the visit went well, but I had a concern';
  var result=window.HVACBHybrid.suggestDetailed([template],sampleData.questions,answers,sampleData.context);
  preview.textContent=result.suggestions.length ? result.suggestions[0].text :
    'This template is not compatible with these sample answers. Try another sentiment or edit its claims.';
 }
 templates.addEventListener('input',showTemplate);
 templates.addEventListener('focusin',showTemplate);
 if(sampleChoice)sampleChoice.addEventListener('change',showTemplate);
 showTemplate();
}
function answerRow(){
 var row=el('div',{'class':'hvacb-hybrid-answer','data-hybrid-answer':'1'});
 var id=el('input',{type:'hidden','data-ha-id':'1'});id.value=newid('answer');row.appendChild(id);
 [['label','Customer option',''],['sentence','Sentence when selected','']].forEach(function(fields){
  var attrs={'maxlength':fields[0]==='label'?'120':'220'};attrs['data-ha-'+fields[0]]='1';var l=el('label',{},fields[1]),inp=el('input',attrs);inp.value=fields[2];l.appendChild(inp);row.appendChild(l);
 });
 var label=el('label',{},'Meaning'),select=el('select',{'data-ha-meaning':'1'});
 ['positive','neutral','mixed','negative'].forEach(function(value){select.appendChild(el('option',{value:value},value));});
 label.appendChild(select);row.appendChild(label);
 var sentenceLabel=row.querySelector('[data-ha-sentence]')?.closest('label');
 if(sentenceLabel)sentenceLabel.appendChild(el('small',{'class':'hvacb-hybrid-word-count','data-ha-word-count':'1'},'0 / 20 words'));
 row.appendChild(el('button',{type:'button','class':'button-link-delete','data-ha-remove':'1'},'Remove option'));
 return row;
}
function questionRow(){
 var box=el('details',{'class':'hvacb-rep-question-card','data-hybrid-question':'1',open:'open'});
 var summary=el('summary',{});summary.appendChild(el('strong',{},'New experience question'));box.appendChild(summary);
 var body=el('div',{'class':'hvacb-rep-question-fields'});
 var id=el('input',{type:'hidden','data-hq-id':'1'});id.value=newid('question');body.appendChild(id);
 var label=el('label',{},'Question wording'),txt=el('input',{'data-hq-text':'1','class':'large-text','maxlength':'180'});
 label.appendChild(txt);body.appendChild(label);
 var typeL=el('label',{},'Answer type'),type=el('select',{'data-hq-type':'1'});
 [['radio','Radio / single choice'],['checkbox','Checkbox / multiple choices'],['text','Free-text response']].forEach(function(pair){type.appendChild(el('option',{value:pair[0]},pair[1]));});
 typeL.appendChild(type);body.appendChild(typeL);
 var whenLabel=el('label',{},'Show question'),when=el('select',{'data-hq-when':'1'});
 when.appendChild(el('option',{value:''},'Always'));
 whenLabel.appendChild(when);body.appendChild(whenLabel);
 var answers=el('div',{'class':'hvacb-hybrid-answer-list'});answers.appendChild(answerRow());answers.appendChild(answerRow());body.appendChild(answers);
 var tools=el('div',{'class':'hvacb-hybrid-question-tools'});
 tools.appendChild(el('button',{type:'button','class':'button','data-ha-add':'1'},'+ Add answer'));
 tools.appendChild(el('button',{type:'button','class':'button-link-delete','data-hq-remove':'1'},'Remove question'));
 body.appendChild(tools);box.appendChild(body);
 return box;
}
if(questions){
 function wordCount(value){var v=String(value||'').trim();return v?v.split(/\s+/).length:0;}
 function updateSentenceCount(input){
   var note=input?.closest('label')?.querySelector('[data-ha-word-count]');
   if(!note)return;
   var count=wordCount(input.value);
   note.textContent=count+' / 20 words'+(count===20?' · matches recommended length':'');
   note.classList.toggle('is-target',count===20);
 }
 questions.querySelectorAll('[data-ha-sentence]').forEach(updateSentenceCount);
 questions.addEventListener('input',function(e){
   if(e.target.matches('[data-ha-sentence]'))updateSentenceCount(e.target);
 });
 function rebuildConditions(){
   var before=[];
   questions.querySelectorAll('[data-hybrid-question]').forEach(function(card){
     var picker=card.querySelector('[data-hq-when]');
     if(!picker)return;
     var old=picker.value||picker.dataset.initialWhen||'';
     picker.textContent='';
     picker.appendChild(el('option',{value:''},'Always'));
     before.forEach(function(opt){picker.appendChild(el('option',{value:opt.value},opt.label));});
     if(before.some(function(opt){return opt.value===old}))picker.value=old;
     else picker.value='';
     delete picker.dataset.initialWhen;
     var qlabel=card.querySelector('[data-hq-text]')?.value||'Earlier question';
     var kind=card.querySelector('[data-hq-type]')?.value;
     if(kind!=='text')card.querySelectorAll('[data-hybrid-answer]').forEach(function(row){
       var id=row.querySelector('[data-ha-id]')?.value,label=row.querySelector('[data-ha-label]')?.value;
       if(id)before.push({value:id,label:qlabel+' — '+(label||'Answer')});
     });
   });
 }
 questions.addEventListener('input',function(e){
   if(e.target.matches('[data-ha-label],[data-hq-text]'))rebuildConditions();
 });
 questions.addEventListener('click',function(e){
  var removeAnswer=e.target.closest('[data-ha-remove]');
  if(removeAnswer){var r=removeAnswer.closest('[data-hybrid-answer]'),removeList=r.closest('.hvacb-hybrid-answer-list');
    if(removeList.querySelectorAll('[data-hybrid-answer]').length>2){r.remove();markDirty();rebuildConditions();}return;
  }
  var addAnswerBtn=e.target.closest('[data-ha-add]');
  if(addAnswerBtn){var addList=addAnswerBtn.closest('[data-hybrid-question]').querySelector('.hvacb-hybrid-answer-list');
   if(addList.querySelectorAll('[data-hybrid-answer]').length<8){var newAnswer=answerRow();addList.appendChild(newAnswer);updateSentenceCount(newAnswer.querySelector('[data-ha-sentence]'));markDirty();rebuildConditions();}return;
  }
  var rem=e.target.closest('[data-hq-remove]');
  if(rem){if(questions.querySelectorAll('[data-hybrid-question]').length>1){rem.closest('[data-hybrid-question]').remove();markDirty();rebuildConditions();}}
 });
 questions.addEventListener('change',function(e){
  if(e.target.matches('[data-hq-type]')){var list=e.target.closest('[data-hybrid-question]').querySelector('.hvacb-hybrid-answer-list');
   list.hidden=e.target.value==='text';rebuildConditions();
  }
 });
 questions.querySelectorAll('[data-hq-type]').forEach(function(x){var list=x.closest('[data-hybrid-question]').querySelector('.hvacb-hybrid-answer-list');list.hidden=x.value==='text';});
 rebuildConditions();
 var addQuestionBtn=document.getElementById('hvacb-hybrid-add-question');
 if(addQuestionBtn)addQuestionBtn.addEventListener('click',function(){
  if(questions.querySelectorAll('[data-hybrid-question]').length>=16)return;
  var row=questionRow();questions.appendChild(row);row.querySelectorAll('[data-ha-sentence]').forEach(updateSentenceCount);markDirty();rebuildConditions();row.querySelector('[data-hq-text]').focus();
 });
}
var dataNode=document.getElementById('hvacb-hybrid-preview-data'),cfg=null;
try{if(dataNode)cfg=JSON.parse(dataNode.textContent);}catch(e){}
if(!cfg)return;
var questionHost=root.querySelector('[data-hybrid-questions]');
var results=root.querySelector('[data-hybrid-results]');
var textarea=root.querySelector('#hvacb-preview-review-edit');
var error=root.querySelector('[data-hybrid-error]');
var state={},chosen='',autoDraft='',draftDirty=false;
var previewContext=Object.assign({},cfg.context||{});
var previewCity=String(previewContext.area_name||'').trim();
var previewLocationMode=root.querySelector('#hvacb-preview-location-mode');
var previewLocationOther=root.querySelector('#hvacb-preview-location-other');
var previewLocationWrap=root.querySelector('#hvacb-preview-location-other-wrap');
var previewLocationHint=root.querySelector('[data-hybrid-location-hint]');
function updatePreviewLocation(){
 if(!previewLocationMode)return;
 if(previewLocationMode.value==='suggested'&&!previewCity)previewLocationMode.value='none';
 if(previewLocationWrap)previewLocationWrap.hidden=previewLocationMode.value!=='other';
 var candidate=previewLocationMode.value==='suggested'?previewCity:
   previewLocationMode.value==='other'?String(previewLocationOther?.value||'').trim().slice(0,90):'';
 previewContext.area_name=/[,;|\\\/\r\n]/.test(candidate)?'':candidate;
 if(previewLocationHint)previewLocationHint.textContent=previewContext.area_name
   ?'Only '+previewContext.area_name+' will appear; no street or postal code.'
   :'No location will be added to your suggested review.';
}
if(previewLocationMode){
 var opt=previewLocationMode.querySelector('option[value="suggested"]');
 if(opt){opt.disabled=!previewCity;opt.textContent=previewCity?'Use '+previewCity+' (business city)':'No suggested city available';}
 previewLocationMode.addEventListener('change',updatePreviewLocation);
 if(previewLocationOther)previewLocationOther.addEventListener('input',updatePreviewLocation);
 updatePreviewLocation();
}
function go(step){
 root.querySelectorAll('[data-hybrid-step]').forEach(function(node){node.hidden=node.dataset.hybridStep!==step;});
 if(error&&step!=='questions')error.textContent='';
}
function setError(message){if(error)error.textContent=message||'';}
function syncPreviewConditions(){
  (cfg.questions||[]).forEach(function(q){
    if(!q.show_when)return;
    var field=questionHost.querySelector('[data-question-id="'+q.id+'"]');
    if(!field)return;
    var active=Object.keys(state).some(function(k){
      var value=state[k];return Array.isArray(value)?value.indexOf(q.show_when)!==-1:value===q.show_when;
    });
    field.hidden=!active;
    if(!active){
      delete state[q.id];
      field.querySelectorAll('input').forEach(function(x){x.checked=false;});
      field.querySelectorAll('textarea').forEach(function(x){x.value='';});
    }
  });
}
function formatQuestion(q,index){
 var fieldset=el('fieldset',{'class':'hvacb-hybrid-sim-question'});
 fieldset.dataset.questionId=q.id;
 fieldset.appendChild(el('legend',{},q.question));
 if(q.type==='text'){
  var input=el('textarea',{rows:'2',maxlength:'700','aria-label':q.question});
  input.addEventListener('input',function(){state[q.id]=input.value;});
  fieldset.appendChild(input);
 }else{
  (q.options||[]).forEach(function(option){
   var label=el('label',{'class':'hvacb-hybrid-sim-answer'});
   var input=el('input',{type:q.type,name:'hybrid_'+q.id,value:option.id});
   input.addEventListener('change',function(){
    if(q.type==='checkbox'){
      var values=Array.isArray(state[q.id])?state[q.id].slice():[];
      if(input.checked&&values.indexOf(option.id)===-1)values.push(option.id);
      else if(!input.checked)values=values.filter(function(v){return v!==option.id;});
      state[q.id]=values;
    }else state[q.id]=option.id;
    syncPreviewConditions();
   });
   label.appendChild(input);label.appendChild(document.createTextNode(' '+option.label));
   fieldset.appendChild(label);
  });
  if(q.type==='radio'){
   var skip=el('label',{'class':'hvacb-hybrid-sim-answer'});
   var radio=el('input',{type:'radio',name:'hybrid_'+q.id,value:''});
   radio.addEventListener('change',function(){delete state[q.id];syncPreviewConditions();});
   skip.appendChild(radio);skip.appendChild(document.createTextNode(' Prefer not to say'));
   fieldset.appendChild(skip);
  }
 }
 return fieldset;
}
if(questionHost){
 var more=el('details',{'class':'hvacb-hybrid-more'});
 more.appendChild(el('summary',{},'More optional questions'));
 var rank={emotion:0,industry_result:1,team:2,highlights:3,expectations:4,recommend:5,return:6,repeat:7,space:8};
 var sorted=(cfg.questions||[]).slice().sort(function(a,b){return (a.show_when?0.5:(rank[a.id]??20))-(b.show_when?0.5:(rank[b.id]??20));});
 var primary=0;
 sorted.forEach(function(q,index){
   var node=formatQuestion(q,index);
   if(q.show_when||primary<6){questionHost.appendChild(node);if(!q.show_when)primary++;}else more.appendChild(node);
 });
 if(more.querySelectorAll('fieldset').length)questionHost.appendChild(more);
 syncPreviewConditions();
}
function choose(item,button){
 if(draftDirty&&textarea&&textarea.value!==autoDraft&&
    !window.confirm('Replace your edited review with this suggestion?'))return;
 chosen=item.id;autoDraft=item.text;draftDirty=false;
 if(textarea)textarea.value=item.text;
 if(results)results.querySelectorAll('[data-hybrid-choice]').forEach(function(node){
   node.classList.toggle('is-selected',node===button);
   node.setAttribute('aria-pressed',String(node===button));
 });
}
if(textarea)textarea.addEventListener('input',function(){draftDirty=textarea.value!==autoDraft;});
var generate=root.querySelector('[data-hybrid-generate]');
if(generate)generate.addEventListener('click',function(){
 if(!window.HVACBHybrid){setError('Preview composer did not load. Please reload this screen.');return;}
 var outcome=window.HVACBHybrid.suggestDetailed(cfg.templates||[],cfg.questions||[],state,previewContext);
 if(!outcome.suggestions.length){setError(outcome.message);return;}
 if(draftDirty&&textarea&&textarea.value!==autoDraft&&
   !window.confirm('Regenerate suggestions and replace your edited text?'))return;
 results.textContent='';draftDirty=false;chosen='';
 outcome.suggestions.slice(0,3).forEach(function(item,index){
   var button=el('button',{type:'button','class':'hvacb-hybrid-result','data-hybrid-choice':'1',
     'aria-pressed':'false'});
   button.appendChild(el('strong',{},item.title));
   button.appendChild(el('span',{},item.text));
   button.addEventListener('click',function(){choose(item,button);});
   results.appendChild(button);
 });
 var first=results.querySelector('[data-hybrid-choice]');
 if(first)first.click();
 go('draft');
});
var shorten=root.querySelector('[data-hybrid-shorten]');
if(shorten)shorten.addEventListener('click',function(){
 if(draftDirty&&textarea&&textarea.value!==autoDraft&&!window.confirm('Replace your edited text with a shorter version?'))return;
 previewContext.review_length=previewContext.review_length==='short'?'standard':'short';
 draftDirty=false;
 if(generate)generate.click();
 shorten.textContent=previewContext.review_length==='short'?'Return to standard length':'Make this review shorter';
});
var copy=root.querySelector('[data-hybrid-copy]');
if(copy)copy.addEventListener('click',function(){
 var status=root.querySelector('[data-hybrid-copy-status]');
 if(status)status.textContent=textarea&&textarea.value.trim()
   ?'Simulation complete: in the real customer journey, these are the words copied.'
   :'Enter review text before copying.';
});
root.querySelectorAll('[data-hybrid-go]').forEach(function(button){
 button.addEventListener('click',function(){
   if(button.dataset.hybridGo==='start'){
     state={};autoDraft='';draftDirty=false;chosen='';
     if(questionHost)questionHost.querySelectorAll('input').forEach(function(x){x.checked=false;});
     if(questionHost)questionHost.querySelectorAll('textarea').forEach(function(x){x.value='';});
     if(textarea)textarea.value='';
   }
   go(button.dataset.hybridGo);
 });
});
var serviceToggle=root.querySelector('[data-hybrid-show-service]');
var servicePicker=root.querySelector('[data-hybrid-service-picker]');
if(serviceToggle&&servicePicker){
 serviceToggle.addEventListener('click',function(){
   servicePicker.hidden=!servicePicker.hidden;
   serviceToggle.setAttribute('aria-expanded',String(!servicePicker.hidden));
   if(!servicePicker.hidden)servicePicker.focus();
 });
 servicePicker.addEventListener('change',function(){
   var target=servicePicker.value;
   // Admin-controlled URLs only, created by WordPress for the selected catalogue item.
   if(target&&target.indexOf('/wp-admin/')!==-1)window.location.assign(target);
 });
}
root.querySelectorAll('[data-hybrid-device]').forEach(function(btn){
 btn.addEventListener('click',function(){
   var device=document.getElementById('hvacb-hybrid-preview-device');
   if(device)device.dataset.device=btn.dataset.hybridDevice;
   root.querySelectorAll('[data-hybrid-device]').forEach(function(b){
     b.classList.toggle('button-primary',b===btn);
     b.setAttribute('aria-pressed',String(b===btn));
   });
 });
});
go('start');
}());