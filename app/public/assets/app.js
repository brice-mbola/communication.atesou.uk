(() => {
 const form=document.getElementById('chat-form'); if(!form)return;
 const input=document.getElementById('prompt'), messages=document.getElementById('messages');
 document.querySelectorAll('[data-prompt]').forEach(b=>b.addEventListener('click',()=>{input.value=b.dataset.prompt;input.focus()}));
 function addMessage(role,text,provider=''){
  const article=document.createElement('article');article.className='message '+role;
  const bubble=document.createElement('div');bubble.className='bubble';bubble.textContent=text;bubble.style.whiteSpace='pre-wrap';
  if(provider){const small=document.createElement('small');small.className='provider-tag';small.textContent=provider.toUpperCase();bubble.appendChild(small)}
  article.appendChild(bubble);messages.appendChild(article);messages.scrollTop=messages.scrollHeight;
 }
 document.querySelectorAll('[data-function]').forEach(b=>b.addEventListener('click',async()=>{
  let param='';
  if(b.dataset.function==='solde'){param=(window.prompt('Nom du client ou du fournisseur :')||'').trim();if(!param)return}
  b.disabled=true;
  try{
   const response=await fetch('index.php?action=api-function',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':document.getElementById('csrf').value},body:JSON.stringify({function:b.dataset.function,month:document.getElementById('month').value,param,conversation_id:window.ATESOU?.conversationId||0})});
   const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Erreur inconnue');
   window.ATESOU.conversationId=data.conversation_id;addMessage('user',data.label);addMessage('assistant',data.answer);
  }catch(err){addMessage('assistant','Erreur : '+err.message)}
  finally{b.disabled=false}
 }));
 form.addEventListener('submit',async e=>{
  e.preventDefault();const message=input.value.trim();if(!message)return;
  addMessage('user',message);input.value='';const button=form.querySelector('button');button.disabled=true;button.textContent='…';
  try{
   const response=await fetch('index.php?action=api-chat',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':document.getElementById('csrf').value},body:JSON.stringify({message,conversation_id:window.ATESOU?.conversationId||0,provider:document.querySelector('input[name=provider]:checked')?.value||''})});
   const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Erreur inconnue');
   window.ATESOU.conversationId=data.conversation_id;addMessage('assistant',data.answer,data.provider_label+' · '+data.latency_ms+' ms');
   // Résumé de mémoire en arrière-plan, sans retarder la réponse.
   fetch('index.php?action=api-memory',{method:'POST',keepalive:true,headers:{'Content-Type':'application/json','X-CSRF-Token':document.getElementById('csrf').value},body:JSON.stringify({conversation_id:data.conversation_id})}).catch(()=>{});
  }catch(err){addMessage('assistant','Erreur : '+err.message);if(!input.value)input.value=message}
  finally{button.disabled=false;button.textContent='➤';messages.scrollTop=messages.scrollHeight}
 });
})();
