/* HVACB Hybrid Review Builder: owner templates are gated by customer-chosen answer meanings. */
(function () {
  'use strict';
  var source=document.getElementById('review-page-data');
  var choices=document.getElementById('review-choices');
  if (!source || !choices) return;
  var cfg;
  try {cfg=JSON.parse(source.textContent);} catch (_) {return;}
  var panels={
    home:document.getElementById('review-intro'),
    writing:document.getElementById('review-writing'),
    draft:document.getElementById('review-draft'),
    help:document.getElementById('review-help')
  };
  var servicePicker=document.getElementById('review-service-picker');
  var serviceSelect=document.getElementById('review-service-select');
  var otherWrap=document.getElementById('review-other-service-wrap');
  var otherInput=document.getElementById('review-other-service');
  var serviceDisplay=document.getElementById('review-selected-service');
  var serviceKey=document.getElementById('review-service-key');
  var serviceName=document.getElementById('review-service-name');
  var locationMode=document.getElementById('review-location-mode');
  var locationOther=document.getElementById('review-location-other');
  var locationWrap=document.getElementById('review-location-other-wrap');
  var locationHint=document.getElementById('review-location-hint');
  var suggestedCity='';
  var story=document.getElementById('review-story');
  var hybridHost=document.getElementById('review-hybrid-questions');
  var suggestionsHost=document.getElementById('review-suggestion-choices');
  var hybridAnswers={};
  var currentServiceKey=serviceSelect?serviceSelect.value:'';
  var generatedDraft='',editedDraft=false,needsRefresh=false;
  var activeHybrid=[];
  var activeHybridContext={};
  var draft=document.getElementById('review-draft-text');
  var prompts=document.getElementById('review-writing-prompts');
  var status=document.getElementById('review-copy-status');
  var storyStatus=document.getElementById('review-story-status');
  var issueInput=document.getElementById('review-issue-keys');
  var issuePreview=document.getElementById('review-selected-issues');
  var groups=Array.isArray(cfg.groups)?cfg.groups:[];
  var selected=[], choiceMap={};
  var lastScreen='home';
  function show(name) {
    Object.keys(panels).forEach(function (key) {if (panels[key]) panels[key].hidden=(key!==name);});
    var header=panels[name]&&panels[name].querySelector('h1');
    if (header) {header.setAttribute('tabindex','-1');header.focus();}
    if (window.scrollTo) window.scrollTo({top:0,behavior:'smooth'});
  }
  function currentScreen() {
    return Object.keys(panels).find(function (key) {return panels[key]&&!panels[key].hidden;})||'home';
  }
  function track(kind) {
    if (!cfg.event_url||!cfg.token) return;
    var body=new URLSearchParams({action:'hvacb_reputation_event',token:cfg.token,kind:kind});
    if(navigator.sendBeacon) {
      try {navigator.sendBeacon(cfg.event_url,new Blob([body.toString()],{type:'application/x-www-form-urlencoded'}));return;}catch(_){}
    }
    if(window.fetch) window.fetch(cfg.event_url,{method:'POST',body:body,credentials:'same-origin',keepalive:true}).catch(function(){});
  }
  function updateSelected() {
    selected=[];
    choices.querySelectorAll('input[type=radio]:checked').forEach(function (input) {
      if (input.value && choiceMap[input.value]) selected.push(choiceMap[input.value]);
    });
    if(issueInput) issueInput.value=JSON.stringify(selected.map(function(x){return x.id;}));
    if(issuePreview) {
      issuePreview.textContent='';
      if (selected.length) {
        var head=document.createElement('strong');head.textContent=cfg.issues_selected||'You mentioned:';
        var list=document.createElement('ul');issuePreview.appendChild(head);issuePreview.appendChild(list);
        selected.forEach(function (x) {var li=document.createElement('li');li.textContent=x.label;list.appendChild(li);});
      } else {
        issuePreview.textContent=cfg.general_help||'I would like assistance with this service.';
      }
    }
  }
  function renderPrivate() {
    choices.textContent='';choiceMap={};selected=[];
    groups.forEach(function (group) {
      var fs=document.createElement('fieldset');fs.className='review-group';
      var legend=document.createElement('legend');legend.textContent=group.question;fs.appendChild(legend);
      (group.options||[]).forEach(function (option) {
        choiceMap[option.id]=option;
        var label=document.createElement('label');label.className='review-choice';
        var input=document.createElement('input');input.type='radio';input.name='private_'+group.id;input.value=option.id;input.addEventListener('change',updateSelected);
        var span=document.createElement('span');span.textContent=option.label;
        label.appendChild(input);label.appendChild(span);fs.appendChild(label);
      });
      var skip=document.createElement('label');skip.className='review-choice review-skip';
      var radio=document.createElement('input');radio.type='radio';radio.name='private_'+group.id;radio.value='';radio.addEventListener('change',updateSelected);
      var t=document.createElement('span');t.textContent=cfg.prefer_not||'Prefer not to say';
      skip.appendChild(radio);skip.appendChild(t);fs.appendChild(skip);choices.appendChild(fs);
    });
    updateSelected();
  }
  function renderPrompts(key) {
    if(!prompts) return;
    prompts.textContent='';
    var list=(cfg.prompts_by_service&&cfg.prompts_by_service[key])||cfg.prompts||[];
    list.forEach(function (question) {
      var button=document.createElement('button');button.type='button';button.className='review-prompt';
      button.textContent=question;
      button.addEventListener('click',function () {
        if(!story) return;
        story.setAttribute('placeholder',question);
        story.focus();
      });
      prompts.appendChild(button);
    });
  }

  function updateConditionalQuestions(){
    if(!hybridHost)return;
    activeHybrid.forEach(function(q){
      if(!q.show_when)return;
      var fs=Array.from(hybridHost.querySelectorAll('fieldset')).find(function(x){return x.dataset.hybridQuestion===q.id;});
      if(!fs)return;
      var visible=Object.keys(hybridAnswers).some(function(k){
        var response=hybridAnswers[k];
        return Array.isArray(response)?response.indexOf(q.show_when)!==-1:response===q.show_when;
      });
      fs.hidden=!visible;
      if(!visible){
        delete hybridAnswers[q.id];
        fs.querySelectorAll('input').forEach(function(x){x.checked=false;});
        fs.querySelectorAll('textarea').forEach(function(x){x.value='';});
      }
    });
  }
  function singleCity(value){
    var city=String(value||'').trim().slice(0,90);
    return /[,;|\\\/\r\n]/.test(city)?'':city;
  }
  function updateReviewLocation(){
    if(!activeHybridContext)return;
    var mode=locationMode?locationMode.value:'none';
    if(locationWrap)locationWrap.hidden=mode!=='other';
    var city=mode==='suggested'?suggestedCity:mode==='other'?singleCity(locationOther?.value):'';
    activeHybridContext.area_name=city;
    if(locationHint){
      var source=activeHybridContext.location_source;
      locationHint.textContent=mode==='suggested'&&city
        ?'Suggested '+city+(source==='booking'?' from your service booking.':' from the business location.')+' You can change or omit it.'
        :mode==='other'?'Only the city or area you enter will appear in your review. No street address is used.'
        :'Your review will not mention a location.';
    }
    if(draft&&draft.value.trim()){
      needsRefresh=true;
      if(status)status.textContent='Location changed. Review the city in your draft before copying.';
    }
  }
  function renderHybrid(key) {
    if(!hybridHost)return;
    hybridHost.textContent='';
    hybridAnswers={};
    activeHybrid=(cfg.hybrid_questions_by_service&&cfg.hybrid_questions_by_service[key])||[];
    activeHybridContext=Object.assign({},(cfg.hybrid_context_by_service&&cfg.hybrid_context_by_service[key])||{});
    suggestedCity=singleCity(activeHybridContext.area_name);
    if(locationMode){
      var option=locationMode.querySelector('option[value="suggested"]');
      if(option){option.disabled=!suggestedCity;option.textContent=suggestedCity?'Use '+suggestedCity+' (suggested)':'Booking city not available';}
      if(locationMode.value==='suggested'&&!suggestedCity)locationMode.value='none';
    }
    updateReviewLocation();
    var more=document.createElement('details');more.className='review-more-questions';
    var summary=document.createElement('summary');summary.textContent='More optional questions';more.appendChild(summary);
    var priority={emotion:0,industry_result:1,team:2,highlights:3,expectations:4,
      recommend:5,return:6,repeat:7,space:8,reason:9,own_words:10,additional:11};
    var display=activeHybrid.slice().sort(function(a,b){
      var av=a.show_when?0.5:(priority[a.id]??20);
      var bv=b.show_when?0.5:(priority[b.id]??20);
      return av-bv;
    });
    var primary=0;
    display.forEach(function(q,index) {
      var fs=document.createElement('fieldset');fs.className='review-hybrid-question';fs.dataset.hybridQuestion=q.id;
      var legend=document.createElement('legend');legend.textContent=q.question;fs.appendChild(legend);
      if(q.type==='text') {
        var ta=document.createElement('textarea');ta.rows=2;ta.maxLength=700;ta.placeholder='Your own words (optional)';
        ta.setAttribute('aria-label',q.question);
        ta.addEventListener('input',function(){hybridAnswers[q.id]=ta.value;updateConditionalQuestions();});
        fs.appendChild(ta);
      } else {
        (q.options||[]).forEach(function(o){
          var label=document.createElement('label');label.className='review-choice';
          var input=document.createElement('input');input.type=q.type;input.name='hybrid_'+q.id;input.value=o.id;
          input.addEventListener('change',function(){
            if(q.type==='checkbox'){
              var a=Array.isArray(hybridAnswers[q.id])?hybridAnswers[q.id].slice():[];
              if(input.checked&&a.indexOf(o.id)===-1)a.push(o.id);
              else if(!input.checked)a=a.filter(function(x){return x!==o.id;});
              hybridAnswers[q.id]=a;
            }else hybridAnswers[q.id]=o.id;
            updateConditionalQuestions();
          });
          label.appendChild(input);var span=document.createElement('span');span.textContent=o.label;label.appendChild(span);fs.appendChild(label);
        });
        if(q.type==='radio'){
          var skip=document.createElement('label');skip.className='review-choice review-skip';
          var radio=document.createElement('input');radio.type='radio';radio.name='hybrid_'+q.id;radio.value='';
          radio.addEventListener('change',function(){delete hybridAnswers[q.id];updateConditionalQuestions();});
          skip.appendChild(radio);skip.appendChild(document.createTextNode(' Prefer not to say'));
          fs.appendChild(skip);
        }
      }
      if(q.show_when||primary<6){
        hybridHost.appendChild(fs);
        if(!q.show_when)primary++;
      }else more.appendChild(fs);
    });
    if(more.querySelectorAll('fieldset').length)hybridHost.appendChild(more);
    updateConditionalQuestions();
  }
  function createSuggestions(){
    if(!window.HVACBHybrid)return {suggestions:[],reason:'unavailable',message:'The review assistant is unavailable. You can still write directly on Google.'};
    var answers=Object.assign({},hybridAnswers);
    if(story&&story.value.trim()){
      var extra=String(answers.additional||'').trim();
      answers.additional=extra?(extra+' '+story.value.trim()):story.value.trim();
    }
    return window.HVACBHybrid.suggestDetailed(cfg.hybrid_templates||[],activeHybrid,answers,activeHybridContext);
  }
  function replaceDraft(item,button,skipWarning){
    if(editedDraft&&!skipWarning&&draft&&draft.value!==generatedDraft &&
       !window.confirm('Replace your edited review with another suggestion?'))return;
    if(draft)draft.value=item.text;
    generatedDraft=item.text;editedDraft=false;needsRefresh=false;
    suggestionsHost.querySelectorAll('button').forEach(function(x){
      x.classList.toggle('is-selected',x===button);
      x.setAttribute('aria-pressed',String(x===button));
    });
    if(status)status.textContent='';
  }
  function listSuggestions(items){
    if(!suggestionsHost)return;
    suggestionsHost.textContent='';
    items.slice(0,3).forEach(function(item,i){
      var button=document.createElement('button');button.type='button';button.className='review-suggestion-choice';
      button.setAttribute('aria-label','Use suggestion '+(i+1)+': '+item.title);
      button.setAttribute('aria-pressed','false');
      var title=document.createElement('strong');title.textContent=item.title;
      var text=document.createElement('span');text.textContent=item.text;
      button.appendChild(title);button.appendChild(text);
      button.addEventListener('click',function(){replaceDraft(item,button,false);});
      suggestionsHost.appendChild(button);
    });
    var first=suggestionsHost.querySelector('button');
    if(first){
      var top=items[0];
      replaceDraft(top,first,true);
    }
  }
  if(draft) draft.addEventListener('input',function(){editedDraft=draft.value!==generatedDraft;});
  function serviceLabel(key){
    var options=Array.isArray(cfg.services)?cfg.services:[];
    var match=options.find(function(x){return x.key===key;});
    return key==='other'?((otherInput&&otherInput.value.trim())||'Another service'):
      (match?match.label:cfg.service);
  }
  function updateOtherName(){
    if(!serviceSelect||serviceSelect.value!=='other')return;
    var label=serviceLabel('other');
    if(serviceDisplay)serviceDisplay.textContent=label;
    if(serviceName)serviceName.value=otherInput?otherInput.value.trim():'';
    if(activeHybridContext)activeHybridContext.service=label;
    // Do not rebuild questions or delete customer answers on every keystroke.
    if(draft&&draft.value.trim()){
      needsRefresh=true;
      if(status)status.textContent='Service name updated. Review your draft or regenerate the suggestion before copying.';
    }
  }
  function changeService(){
    if(!serviceSelect)return;
    var key=serviceSelect.value;
    if(key===currentServiceKey){updateOtherName();return;}
    var hasProgress=Object.keys(hybridAnswers).some(function(k){
      var x=hybridAnswers[k];return Array.isArray(x)?!!x.length:!!String(x||'').trim();
    })||(story&&story.value.trim())||(draft&&draft.value.trim());
    if(hasProgress&&!window.confirm('Changing the service will reset the review questions and draft for the new service. Continue?')){
      serviceSelect.value=currentServiceKey;
      return;
    }
    currentServiceKey=key;
    if(otherWrap)otherWrap.hidden=key!=='other';
    var label=serviceLabel(key);
    if(serviceDisplay)serviceDisplay.textContent=label;
    if(serviceKey)serviceKey.value=key;
    if(serviceName)serviceName.value=key==='other'&&otherInput?otherInput.value.trim():'';
    groups=(cfg.groups_by_service&&cfg.groups_by_service[key])||cfg.groups||[];
    renderPrompts(key);
    renderPrivate();
    renderHybrid(key);
    activeHybridContext.service=label;
    if(story)story.value='';
    if(draft)draft.value='';
    if(suggestionsHost)suggestionsHost.textContent='';
    generatedDraft='';editedDraft=false;needsRefresh=false;
    if(status)status.textContent='';
    if(storyStatus)storyStatus.textContent='';
    if(currentScreen()==='draft')show('writing');
  }
  var changeToggle=document.querySelector('[data-change-service]');
  if(changeToggle&&servicePicker) changeToggle.addEventListener('click',function () {
    servicePicker.hidden=!servicePicker.hidden;
    changeToggle.setAttribute('aria-expanded',String(!servicePicker.hidden));
    if(!servicePicker.hidden&&serviceSelect) serviceSelect.focus();
  });
  if(serviceSelect) serviceSelect.addEventListener('change',changeService);
  if(otherInput) otherInput.addEventListener('input',updateOtherName);
  if(locationMode) locationMode.addEventListener('change',updateReviewLocation);
  if(locationOther) locationOther.addEventListener('input',updateReviewLocation);
  renderPrivate();renderPrompts(serviceSelect?serviceSelect.value:'');renderHybrid(serviceSelect?serviceSelect.value:'');
  document.querySelectorAll('[data-start-assistant]').forEach(function (el) {
    el.addEventListener('click',function () {track('assistant_opened');show('writing');if(story)story.focus();});
  });
  document.querySelectorAll('[data-go-home]').forEach(function (el) {
    el.addEventListener('click',function () {show('home');});
  });
  document.querySelectorAll('[data-back-writing]').forEach(function (el) {
    el.addEventListener('click',function () {show('writing');});
  });
  document.querySelectorAll('[data-continue-writing]').forEach(function (el) {
    el.addEventListener('click',function () {
      var outcome=createSuggestions();
      if(!outcome.suggestions.length){
        if(storyStatus)storyStatus.textContent=outcome.message;
        return;
      }
      if(editedDraft&&draft&&draft.value!==generatedDraft&&
         !window.confirm('Regenerate review suggestions and replace your edited draft?'))return;
      if(storyStatus)storyStatus.textContent='';
      if(status)status.textContent='';
      listSuggestions(outcome.suggestions);
      show('draft');
    });
  });
  var shortenButton=document.querySelector('[data-short-review]');
  if(shortenButton)shortenButton.addEventListener('click',function(){
    if(editedDraft&&draft&&draft.value!==generatedDraft&&!window.confirm('Replace your edited text with a different length suggestion?'))return;
    activeHybridContext.review_length=activeHybridContext.review_length==='short'?'standard':'short';
    var outcome=createSuggestions();
    if(!outcome.suggestions.length){
      if(status)status.textContent=outcome.message;return;
    }
    listSuggestions(outcome.suggestions);
    shortenButton.textContent=activeHybridContext.review_length==='short'?'Return to standard length':'Make this review shorter';
    if(status)status.textContent='Your editable review suggestion has been updated.';
  });
  document.querySelectorAll('[data-help]').forEach(function (el) {
    el.addEventListener('click',function () {lastScreen=currentScreen();updateSelected();show('help');});
  });
  document.querySelectorAll('[data-help-back]').forEach(function (el) {
    el.addEventListener('click',function () {show(lastScreen==='help'?'home':lastScreen);});
  });
  function confirmCorrectedService(){
    if(!needsRefresh)return true;
    if(!window.confirm('You changed the service description. Does the edited review use the correct service details?'))return false;
    needsRefresh=false;
    if(status)status.textContent='Service wording confirmed. Please verify the rest of your experience before posting.';
    return true;
  }
  var copy=document.querySelector('[data-copy]');
  if(copy) copy.addEventListener('click',async function () {
    if(!draft||!draft.value.trim()){if(draft)draft.focus();return;}
    if(!confirmCorrectedService()){if(draft)draft.focus();return;}
    try {
      if(!navigator.clipboard||!navigator.clipboard.writeText)throw new Error('Clipboard not available');
      await navigator.clipboard.writeText(draft.value);
      if(status)status.textContent=cfg.copy_ok||'Copied.';
      track('draft_copied');
    } catch (_) {
      draft.focus();draft.select();
      if(status)status.textContent=cfg.copy_fail||'Select and copy your text manually.';
    }
  });
  var combo=document.querySelector('[data-copy-open]');
  if(combo) combo.addEventListener('click',async function () {
    if(!draft||!draft.value.trim()){if(draft)draft.focus();return;}
    if(!confirmCorrectedService()){draft.focus();return;}
    var link=document.querySelector('#review-draft [data-google]');
    if(!link)return;
    // Open synchronously within the user's click. Clipboard permission is separate and
    // failures must never prevent the customer accessing Google.
    window.open(link.href,'_blank','noopener,noreferrer');
    track('google_opened');
    try {
      if(!navigator.clipboard||!navigator.clipboard.writeText)throw new Error('Clipboard unavailable');
      await navigator.clipboard.writeText(draft.value);
      track('draft_copied');
      if(status)status.textContent='Your words were copied. Paste them into the Google review field.';
    } catch (_) {
      draft.focus();draft.select();
      if(status)status.textContent='Google was opened. Please select and copy your words manually, then paste on Google.';
    }
  });
  document.querySelectorAll('[data-google]').forEach(function (link) {
    link.addEventListener('click',function () {track('google_opened');});
  });
  var form=document.getElementById('review-case-form');
  if(form) form.addEventListener('submit',function () {
    updateSelected();
    var submit=form.querySelector('button[type=submit]');
    if(submit){submit.disabled=true;submit.textContent=cfg.sending||'Sending…';}
  });
}());