/* HVACB Hybrid Review Builder — one deterministic, customer-grounded composer.
 * Owner templates control narrative structure, never an unsupported claim.
 * Shared by authenticated preview and signed customer journey.
 */
(function (root) {
  'use strict';
  var CLAIMS = [
    {match:/\b(?:wonderful|delightful)\b/i, ids:['wonderful']},
    {match:/\bexceed(?:ed|s|ing)?\s+(?:my\s+)?expectations\b/i, ids:['exceeded']},
    {match:/\bhighly\s+recommend\b/i, ids:['recommend_yes']},
    {match:/\bprofessional,\s*friendly,?\s*and\s*skilled\b/i, ids:['professional']},
    {match:/\b(?:turned?\s+out\s+amazing|amazing\s+(?:result|service|experience))\b/i, ids:['amazing']},
    {match:/\bexcellent\s+service\s+every\s+time\b/i, ids:['excellent_every']},
    {match:/\balways\s+makes?\s+sure\s+i\s+leave\s+happy\b/i, ids:['happy_every']},
    {match:/\bclean\s+and\s+welcoming\s+space\b/i, ids:['welcoming']},
    {match:/\bdefinitely\s+be\s+back\b/i, ids:['definitely']},
    {match:/\b(?:best\s+(?:service|business|experience)|perfect|flawless|outstanding|exceptional|fantastic|great|superb|brilliant|phenomenal|incredible|terrific)\b/i, ids:[]}
  ];
  var KNOWN_CONFLICTS = [
    ['on_time','late'],
    ['first','excellent_every'],
    ['first','happy_every'],
    ['amazing','unresolved'],
    ['repair_resolved','repair_remains'],
    ['ac_improved','ac_issue']
  ];
  function clean(v) {
    var s=String(v == null ? '' : v).trim();
    // WordPress/FluentCart may supply HTML-escaped titles such as "AC &#038; Inspection".
    // The composer owns plain text; the HTML renderer is responsible for safe escaping.
    for(var pass=0;pass<2;pass++){
      s=s.replace(/&(amp|quot|apos|lt|gt|nbsp);/gi,function(match,name){
        return {amp:'&',quot:'"',apos:"'",lt:'<',gt:'>',nbsp:' '}[name.toLowerCase()]||match;
      }).replace(/&#(?:x([0-9a-f]{1,6})|([0-9]{1,7}));?/gi,function(match,hex,decimal){
        var code=parseInt(hex||decimal,hex?16:10);
        return code>0&&code<=0x10ffff&&(code<0xd800||code>0xdfff)
          ?String.fromCodePoint(code):match;
      });
    }
    return s.trim();
  }
  function capitalize(v) { return v ? v.charAt(0).toUpperCase() + v.slice(1) : ''; }
  function sentence(v) {
    var x=clean(v);
    return x ? (/[.!?。！？]$/.test(x) ? x : x + '.') : '';
  }
  function pick(questions,answers) {
    var all=[], own=[];
    (questions||[]).forEach(function(q) {
      if(q.type==='text'){
        var raw=clean(answers[q.id]);
        if(raw)own.push({id:q.id,text:raw.slice(0,700)});
        return;
      }
      var selected=answers[q.id], ids=Array.isArray(selected)?selected:(selected?[selected]:[]);
      (q.options||[]).forEach(function(o) {
        if(ids.indexOf(o.id)!==-1)all.push({id:o.id,question:q.id,label:o.label,
          meaning:o.meaning||'neutral',sentence:clean(o.sentence)});
      });
    });
    return {options:all, own:own, ids:all.map(function(o){return o.id;})};
  }
  function analyze(questions,answers){
    var facts=pick(questions||[],answers||{});
    var conflicts=[];
    KNOWN_CONFLICTS.forEach(function(pair) {
      if(facts.ids.indexOf(pair[0])!==-1 && facts.ids.indexOf(pair[1])!==-1){
        var a=facts.options.find(function(x){return x.id===pair[0];});
        var b=facts.options.find(function(x){return x.id===pair[1];});
        conflicts.push('You selected both "'+(a?a.label:pair[0])+'" and "'+
          (b?b.label:pair[1])+'". Please choose the description that best matches your experience.');
      }
    });
    return {facts:facts, hasEvidence:!!(facts.options.length||facts.own.length), conflicts:conflicts};
  }
  function templateRequirements(template){
    var text=clean(template.body);
    var ids=(template.requires||[]).slice();
    var unsupported=false;
    CLAIMS.forEach(function(rule) {
      if(rule.match.test(text)){
        if(!rule.ids.length)unsupported=true;
        rule.ids.forEach(function(id){if(ids.indexOf(id)===-1)ids.push(id);});
      }
    });
    return {ids:ids,unsupported:unsupported};
  }
  function eligible(template, selected, diagnostics){
    if(diagnostics && (!diagnostics.hasEvidence || diagnostics.conflicts.length))return false;
    var req=templateRequirements(template);
    if(req.unsupported)return false;
    if(!req.ids.every(function(id){return selected.options.some(function(o){return o.id===id&&o.meaning==='positive';});}))return false;
    // A strongly positive introduction may not conceal contradictory/negative service findings.
    if(req.ids.length && selected.options.some(function(o){return o.meaning==='negative'||o.meaning==='mixed';}))return false;
    return true;
  }
  function conciseMeaning(value){
    var original=sentence(value);
    if(!original)return '';
    // Owners retain the original 20-word answer meaning. Shorten only redundant
    // explanatory tails, never "but/although" qualifications or mixed outcomes.
    if(/\b(?:but|although|however|not fully|partly|partially)\b/i.test(original))return original;
    var parts=original.match(/^(.{24,}?),\s+(?:and|which|so|particularly|while|because)\b/i);
    if(parts && parts[1].trim().split(/\s+/).length>=5)return sentence(parts[1].trim());
    return original;
  }
  function selectedMeanings(facts, required, maxClauses){
    var priority={industry_result:110,outcome:105,team:95,highlights:86,
      emotion:80,expectations:70,recommend:65,return:60,
      repeat:54,space:50};
    function family(question){
      if(question==='industry_result'||question==='outcome')return 'result';
      if(question==='emotion'||question==='expectations')return 'impression';
      if(question==='recommend'||question==='return')return 'recommendation';
      return question;
    }
    var used={},mapped=[],seen={};
    facts.options.forEach(function(opt,index){
      if(required.indexOf(opt.id)!==-1||!opt.sentence)return;
      var key=family(opt.question);
      mapped.push({opt:opt,sort:(priority[opt.question]||35)-index*.001,family:key});
    });
    mapped.sort(function(a,b){return b.sort-a.sort;});
    mapped.forEach(function(item){
      if(used[item.family])return;
      var clause=conciseMeaning(item.opt.sentence);
      var normalized=clause.toLowerCase().replace(/[^a-z0-9]/g,'');
      if(!clause||seen[normalized])return;
      used[item.family]=true;seen[normalized]=true;
      mapped.selected=mapped.selected||[];
      if(mapped.selected && mapped.selected.length<(maxClauses||4))mapped.selected.push(clause);
    });
    return mapped.selected||[];
  }
  function compose(template,questions,answers,context){
    var review=analyze(questions,answers);
    if(!eligible(template,review.facts,review))return '';
    var facts=review.facts,req=templateRequirements(template).ids;
    var ctx=context||{};
    // An inspection/diagnosis is not the repair outcome itself.
    if(ctx.service_kind==='diagnosis'&&/my\s+\{\{service\}\}\s+turned out amazing/i.test(clean(template.body)))return '';
    var personal=facts.own.slice(0,2).map(function(v){return sentence(v.text);}).join(' ');
    var clauses=selectedMeanings(facts,req,ctx.review_length==='short'?2:4);
    var area=clean(ctx.area_name),category=clean(ctx.category_name);
    if(/[,;|\r\n]/.test(area))area='';
    var service=clean(ctx.service)||'the service';
    var name=clean(ctx.business_name)||'the business';
    var vars={
      business_name:name,service:service,area_name:area,
      category_name:category,location_clause:area?' in '+area:'',
      selected_sentences:clauses.join(' '),customer_own_words:personal
    };
    var body=clean(template.body);
    if(!body)return '';
    if(!area)body=body.replace(/\b(?:in|at|near)\s+\{\{area_name\}\}/gi,'');
    if(!category)body=body.replace(/\b(?:for|in)\s+\{\{category_name\}\}/gi,'');
    var hasMeaning=/\{\{(?:selected_sentences|customer_own_words)\}\}/.test(body);
    var filled=body.replace(/\{\{([a-z_]+)\}\}/g,function(raw,key){
      return Object.prototype.hasOwnProperty.call(vars,key)?vars[key]:'';
    });
    if(!hasMeaning && (clauses.length||personal))filled+=' '+clauses.join(' ')+' '+personal;
    filled=filled.replace(/[ \t]+/g,' ').replace(/\s+([,.!?;:])/g,'$1')
      .replace(/\.\s*\./g,'.').replace(/:\s*(?=$|\.)/g,'.')
      .replace(/\s+\./g,'.').trim();
    if(/:$/.test(filled))filled=filled.slice(0,-1)+'.';
    if(!/[.!?。！？]$/.test(filled))filled+='.';
    return capitalize(filled).slice(0,3000);
  }
  function hashFacts(facts){
    var str=facts.ids.slice().sort().join('|')+'|'+facts.own.map(function(x){return x.text;}).join('|'),n=7;
    for(var i=0;i<str.length;i++)n=((n*31)+str.charCodeAt(i))>>>0;
    return n;
  }
  function suggestDetailed(templates,questions,answers,context){
    var diagnostics=analyze(questions||[],answers||{});
    if(!diagnostics.hasEvidence)return {suggestions:[],reason:'empty',message:'Select an experience detail or share something in your own words to create a suggestion.'};
    if(diagnostics.conflicts.length)return {suggestions:[],reason:'conflict',message:diagnostics.conflicts[0]};
    var items=(templates||[]).filter(function(t){return eligible(t,diagnostics.facts,diagnostics);});
    // Stable per-answer rotation avoids showing identical first drafts to every customer.
    var h=hashFacts(diagnostics.facts);
    items.sort(function(a,b){
      var ar=templateRequirements(a).ids.length,br=templateRequirements(b).ids.length;
      if(ar!==br)return br-ar;
      var as=clean(a.id),bs=clean(b.id);
      var score=function(str){var n=h;for(var i=0;i<str.length;i++)n=(n*33+str.charCodeAt(i))>>>0;return n;};
      return score(as)-score(bs);
    });
    var out=[],seen={};
    items.forEach(function(t){
      var body=compose(t,questions,answers,context);
      if(body&&!seen[body.toLowerCase()]){
        seen[body.toLowerCase()]=true;
        out.push({id:t.id,title:t.name||'Review suggestion',text:body});
      }
    });
    if(!out.length){
      // Safe neutral fallback is still customer-grounded, even when every owner template
      // demands unsupported praise. No silently invented compliments.
      var fallback={id:'neutral_fallback',name:'My experience',
        body:'I booked {{service}} with {{business_name}}{{location_clause}}. {{selected_sentences}} {{customer_own_words}}',requires:[]};
      var plain=compose(fallback,questions,answers,context);
      if(plain)out.push({id:fallback.id,title:fallback.name,text:plain});
    }
    return {suggestions:out,reason:out.length?'ok':'no_match',message:out.length?'':'No compatible template was available. Please describe your experience in your own words.'};
  }
  function suggest(templates,questions,answers,context){
    return suggestDetailed(templates,questions,answers,context).suggestions;
  }
  root.HVACBHybrid={analyze:analyze,eligible:eligible,compose:compose,suggest:suggest,suggestDetailed:suggestDetailed,
    templateRequirements:templateRequirements};
})(window);
