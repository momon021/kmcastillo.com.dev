const toast=message=>{const el=document.querySelector('#toast');el.textContent=message;el.classList.add('show');setTimeout(()=>el.classList.remove('show'),2600)};
document.querySelectorAll('.acknowledge').forEach(button=>button.addEventListener('click',async()=>{
 button.disabled=true;button.textContent='Confirming…';const body=new FormData();body.append('announcement_id',button.dataset.id);
 const response=await fetch('announcement_api.php?action=confirm',{method:'POST',headers:{'X-CSRF-Token':ANNOUNCEMENTS.csrf},body});const result=await response.json();
 if(response.ok){toast('Thank you. Your confirmation was recorded.');setTimeout(()=>location.reload(),650)}else{toast(result.error||'Unable to confirm');button.disabled=false;button.textContent='I have read this'}
}));
const form=document.querySelector('#announcementForm');if(form)form.addEventListener('submit',async event=>{
 event.preventDefault();const button=form.querySelector('button');button.disabled=true;button.textContent='Publishing…';
 const response=await fetch('announcement_api.php?action=create',{method:'POST',headers:{'X-CSRF-Token':ANNOUNCEMENTS.csrf},body:new FormData(form)});const result=await response.json();
 if(response.ok){toast(`Announcement sent to ${result.recipients} employees.`);setTimeout(()=>location.reload(),750)}else{toast(result.error||'Unable to publish');button.disabled=false;button.textContent='Publish to all employees'}
});
