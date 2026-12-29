/* Private service-feedback editor only. Never generates public review text. */
(function () {
  'use strict';
  var cards=document.getElementById('hvacb-rep-question-cards');
  var form=document.getElementById('hvacb-rep-question-form');
  if(!cards||!form)return;
  function id(prefix){return prefix+'_'+Math.random().toString(36).slice(2,12);}
  function all(){return Array.prototype.slice.call(cards.querySelectorAll('[data-question-id]'));}
  function renumber(){
    all().forEach(function(card,index){
      var inp=card.querySelector('input[name$="[order]"]');
      if(inp)inp.value=String((index+1)*10);
    });
    form.dispatchEvent(new Event('input',{bubbles:true}));
  }
  function move(card,direction){
    var neighbor=direction<0?card.previousElementSibling:card.nextElementSibling;
    if(!neighbor||!neighbor.hasAttribute('data-question-id'))return;
    if(direction<0)cards.insertBefore(card,neighbor);
    else cards.insertBefore(neighbor,card);
    renumber();
    var title=card.querySelector('summary');
    if(title)title.focus();
  }
  function toolbar(card){
    var body=card.querySelector('.hvacb-rep-question-fields');
    if(!body)return;
    var buttons=document.createElement('div');buttons.className='hvacb-rep-order-actions';
    [['Move up',-1],['Move down',1]].forEach(function(item){
      var b=document.createElement('button');b.type='button';b.className='button button-small';
      b.textContent=item[0];b.setAttribute('aria-label',item[0]+' question');
      b.addEventListener('click',function(){move(card,item[1]);});
      buttons.appendChild(b);
    });
    body.insertBefore(buttons,body.firstChild);
  }
  function answerRow(qid,aid){
    var row=document.createElement('div');row.className='hvacb-rep-answer';
    var input=document.createElement('input');input.type='text';input.maxLength=120;input.required=true;input.placeholder='Answer option';
    input.name='questions['+qid+'][options]['+aid+'][label]';
    input.setAttribute('aria-label','Private answer wording');row.appendChild(input);
    var label=document.createElement('label'),checkbox=document.createElement('input');
    checkbox.type='checkbox';checkbox.value='1';checkbox.name='questions['+qid+'][options]['+aid+'][concern]';
    label.appendChild(checkbox);label.appendChild(document.createTextNode(' May need follow-up'));row.appendChild(label);
    var del=document.createElement('button');del.type='button';del.className='button-link-delete';del.textContent='Remove';
    del.addEventListener('click',function(){
      var parent=row.parentNode;
      if(parent.querySelectorAll('.hvacb-rep-answer').length>2){row.remove();form.dispatchEvent(new Event('input',{bubbles:true}));}
    });
    row.appendChild(del);return row;
  }
  function addQuestion(){
    if(cards.querySelectorAll('[data-kind=custom]').length>=8){window.alert('Maximum eight custom private questions per service.');return;}
    var qid=id('c'),details=document.createElement('details');
    details.open=true;details.className='hvacb-rep-question-card';details.dataset.questionId=qid;details.dataset.kind='custom';
    var summary=document.createElement('summary');summary.setAttribute('tabindex','0');
    var strong=document.createElement('strong');strong.textContent='New private question';summary.appendChild(strong);
    var hint=document.createElement('span');hint.textContent='Custom';summary.appendChild(hint);details.appendChild(summary);
    var body=document.createElement('div');body.className='hvacb-rep-question-fields';
    var label=document.createElement('label'),enabled=document.createElement('input');
    enabled.type='checkbox';enabled.name='questions['+qid+'][enabled]';enabled.value='1';enabled.checked=true;
    label.appendChild(enabled);label.appendChild(document.createTextNode(' Show this private question'));body.appendChild(label);
    var question=document.createElement('label');question.textContent='Question';
    var text=document.createElement('input');text.className='large-text';text.type='text';text.required=true;text.maxLength=160;
    text.name='questions['+qid+'][question]';question.appendChild(text);body.appendChild(question);
    var order=document.createElement('label');order.textContent='Position';
    var pos=document.createElement('input');pos.type='number';pos.name='questions['+qid+'][order]';pos.min='0';pos.max='999';pos.value=String((all().length+1)*10);
    order.appendChild(pos);body.appendChild(order);
    var answers=document.createElement('div');answers.className='hvacb-rep-answers';
    var title=document.createElement('strong');title.textContent='Selectable answers';answers.appendChild(title);
    answers.appendChild(answerRow(qid,id('a')));answers.appendChild(answerRow(qid,id('a')));
    body.appendChild(answers);
    var add=document.createElement('button');add.type='button';add.className='button';add.textContent='+ Add answer';
    add.addEventListener('click',function(){
      if(answers.querySelectorAll('.hvacb-rep-answer').length<4)answers.appendChild(answerRow(qid,id('a')));
    });body.appendChild(add);
    var remove=document.createElement('button');remove.type='button';remove.className='button-link-delete';remove.textContent='Remove this question';
    remove.addEventListener('click',function(){details.remove();renumber();});
    body.appendChild(remove);details.appendChild(body);cards.appendChild(details);
    toolbar(details);renumber();text.focus();
    text.addEventListener('input',function(){strong.textContent=text.value||'New private question';});
  }
  all().forEach(toolbar);
  var add=document.querySelector('[data-add-question]');
  if(add)add.addEventListener('click',addQuestion);
  cards.addEventListener('click',function(e){
    var remove=e.target.closest('[data-remove-custom]');
    if(remove){var card=remove.closest('[data-question-id]');if(card){card.remove();renumber();}}
  });
  cards.addEventListener('input',function(e){
    if(e.target.matches('input[name$="[question]"]')){
      var card=e.target.closest('[data-question-id]'),title=card&&card.querySelector('summary strong');
      if(title)title.textContent=e.target.value||'New private question';
    }
  });
}());