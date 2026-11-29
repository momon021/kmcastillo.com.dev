const $=(selector,parent=document)=>parent.querySelector(selector);
const $$=(selector,parent=document)=>[...parent.querySelectorAll(selector)];
const toast=message=>{const el=$('#toast');if(!el)return;el.textContent=message;el.classList.add('show');setTimeout(()=>el.classList.remove('show'),3000)};

const sidebar=$('#appSidebar')||$('#sidebar'),overlay=$('#sidebarOverlay'),hamburger=$('#hamburgerBtn'),closeButton=$('#sidebarCloseBtn');
function openSidebar(){sidebar?.classList.add('open');overlay?.classList.add('show')}
function closeSidebar(){sidebar?.classList.remove('open');overlay?.classList.remove('show')}
hamburger?.addEventListener('click',event=>{event.stopPropagation();sidebar?.classList.contains('open')?closeSidebar():openSidebar()});
closeButton?.addEventListener('click',closeSidebar);overlay?.addEventListener('click',closeSidebar);

function activateView(viewId, preserveScroll=false){
 if(!viewId)return;
 $$('.view-section').forEach(view=>view.classList.toggle('active',view.id===viewId));
 $$('[data-view]').forEach(link=>link.classList.toggle('active',link.dataset.view===viewId));
 const active=$(`[data-view="${viewId}"]`);active?.closest('.nav-group')?.classList.add('expanded');
 try{
  sessionStorage.setItem('hris_active_view',viewId);
  if(window.history&&window.history.replaceState){
   const u=new URL(window.location.href);
   u.hash=viewId;
   window.history.replaceState(null,'',u.toString());
  }
 }catch(e){}
 closeSidebar();
 if(!preserveScroll)window.scrollTo({top:0,behavior:'smooth'});
}

$$('.nav-link-item[data-view],.nav-group-btn[data-view],.nav-sub-item[data-view]').forEach(link=>link.addEventListener('click',event=>{
 event.preventDefault();
 activateView(link.dataset.view);
}));
$$('[data-jump]').forEach(link=>link.addEventListener('click',event=>{event.preventDefault();activateView(link.dataset.jump)}));
$$('[data-target-view]').forEach(link=>link.addEventListener('click',event=>{event.preventDefault();activateView(link.dataset.targetView)}));
$$('[data-toggle="group"]').forEach(button=>button.addEventListener('click',event=>{event.preventDefault();const group=button.closest('.nav-group');if(!group)return;group.classList.toggle('expanded');const arrow=group.querySelector('.nav-arrow');if(arrow)arrow.innerHTML=group.classList.contains('expanded')?'&#9660;':'&#9654;'}));

// Persist active tab & scroll position across all reloads (Leave Approval, DTR, Profile, Holidays, etc.)
window.addEventListener('beforeunload',()=>{
 try{
  const curActive=$('.view-section.active');
  if(curActive?.id)sessionStorage.setItem('hris_active_view',curActive.id);
  sessionStorage.setItem('hris_scroll_y',String(window.scrollY||0));
 }catch(e){}
});
(function restoreViewAndScroll(){
 try{
  const hashView=(location.hash&&location.hash.startsWith('#view-'))?location.hash.slice(1):'';
  const savedTab=sessionStorage.getItem('hris_reopen_tab')||sessionStorage.getItem('hris_reopen_view')||sessionStorage.getItem('hris_active_view')||'';
  sessionStorage.removeItem('hris_reopen_tab');
  sessionStorage.removeItem('hris_reopen_view');
  const targetView=(savedTab&&document.getElementById(savedTab))?savedTab:(hashView&&document.getElementById(hashView)?hashView:'');
  if(targetView){
   activateView(targetView,true);
  }
  const savedY=parseInt(sessionStorage.getItem('hris_scroll_y')||'',10);
  if(!isNaN(savedY)&&savedY>0){
   sessionStorage.removeItem('hris_scroll_y');
   requestAnimationFrame(()=>setTimeout(()=>window.scrollTo(0,savedY),40));
  }
 }catch(e){}
})();

function updateLiveClock(){const clock=$('#liveClock');if(clock)clock.textContent=new Date().toLocaleTimeString('en-US',{hour12:true})}
updateLiveClock();setInterval(updateLiveClock,1000);

const dialog=$('#editDialog'),employeeForm=$('#employeeForm'),photoInput=$('#profilePhoto'),photoPreview=$('#profilePhotoPreview');
photoInput?.addEventListener('change',()=>{
 const file=photoInput.files?.[0];
 if(file&&photoPreview){
  const reader=new FileReader();
  reader.onload=e=>{if(e.target?.result)photoPreview.src=e.target.result};
  reader.readAsDataURL(file);
 }
});
async function openEmployee(id){
 if(!dialog||!employeeForm)return;
 try{
  const response=await fetch(`api.php?action=employee&id=${id}`);
  const employee=await response.json();
  if(!response.ok){toast(employee.error||'Unable to load employee');return}
  Object.entries(employee).forEach(([key,value])=>{
   const input=employeeForm.elements.namedItem(key);
   if(input&&input.type!=='file')input.value=value??'';
  });
  if(photoInput)photoInput.value='';
  if(photoPreview){
   photoPreview.src=employee.profile_picture?`profile-photo.php?id=${id}&v=${encodeURIComponent(employee.profile_picture)}`:'assets/images/logo.png';
  }
  if(employeeForm.elements.id)employeeForm.elements.id.value=id;
  dialog.showModal();
 }catch(error){toast('Unable to load employee record')}
}
$$('.edit-me').forEach(button=>button.addEventListener('click',event=>{event.preventDefault();openEmployee(window.HRIS?.me||0)}));
$$('.edit-employee').forEach(button=>button.addEventListener('click',event=>{event.preventDefault();openEmployee(button.dataset.id)}));
$$('[data-close]').forEach(button=>button.addEventListener('click',()=>dialog?.close()));
if(employeeForm)employeeForm.addEventListener('submit',async event=>{
 event.preventDefault();
 const submitBtn=employeeForm.querySelector('button[type="submit"]');
 if(submitBtn){submitBtn.disabled=true;submitBtn.textContent='Saving…'}
 try{
  const formData=new FormData(employeeForm);
  const response=await fetch('api.php?action=employee',{
   method:'POST',
   headers:{'X-CSRF-Token':window.HRIS?.csrf||''},
   body:formData
  });
  const result=await response.json();
  if(response.ok){
   if(result.photo_url){
    $$('.profile-avatar-img,.user-pill-avatar').forEach(img=>{img.src=result.photo_url});
    const sideAvatar=$('.side-bottom .avatar');
    if(sideAvatar)sideAvatar.innerHTML=`<img src="${result.photo_url}" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">`;
   }
   toast('Profile & photo updated successfully');
   dialog?.close();
   setTimeout(()=>location.reload(),600);
  }else{
   toast(result.error||'Update failed');
  }
 }catch(err){
  toast('Network error while saving profile');
 }finally{
  if(submitBtn){submitBtn.disabled=false;submitBtn.textContent='Save Changes'}
 }
});

const uploadForm=$('#uploadForm');if(uploadForm)uploadForm.addEventListener('change',async event=>{if(event.target.type!=='file'||!event.target.files[0])return;toast('Uploading document securely…');const response=await fetch('api.php?action=upload',{method:'POST',headers:{'X-CSRF-Token':window.HRIS?.csrf||''},body:new FormData(uploadForm)});const result=await response.json();if(response.ok){toast('Document uploaded to the 201 File');setTimeout(()=>location.reload(),750)}else toast(result.error||'Upload failed')});

const globalSearch=$('#globalSearch');globalSearch?.addEventListener('input',event=>{const query=event.target.value.toLowerCase().trim();$$('.enterprise-table tbody tr,#employeesTable tbody tr').forEach(row=>row.style.display=!query||row.textContent.toLowerCase().includes(query)?'':'none')});
const hrSearch=$('#hrSearchInput'),hrStatus=$('#hrStatusFilter');function filterEmployees(){const query=hrSearch?.value.toLowerCase().trim()||'',status=hrStatus?.value.toLowerCase().trim()||'';$$('#employeesTable tbody tr').forEach(row=>{const matchesText=!query||row.textContent.toLowerCase().includes(query),matchesStatus=!status||(row.dataset.status||'').toLowerCase().includes(status);row.style.display=matchesText&&matchesStatus?'':'none'})}hrSearch?.addEventListener('input',filterEmployees);hrStatus?.addEventListener('change',filterEmployees);

const addEmployee=$('#addEmployee'),addDialog=$('#addEmployeeDialog'),addForm=$('#addEmployeeForm'),addPhotoInput=$('#addProfilePhoto'),addPhotoPreview=$('#addProfilePhotoPreview'),regenTempBtn=$('#regenTempPassBtn'),tempPassInput=$('#add_temp_password'),createdCredsDialog=$('#createdCredentialsDialog');
function generateTempPass(){
 const chars='ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
 let rnd='';
 for(let i=0;i<6;i++)rnd+=chars.charAt(Math.floor(Math.random()*chars.length));
 return `KMC-${new Date().getFullYear()}-${rnd}`;
}
regenTempBtn?.addEventListener('click',()=>{if(tempPassInput)tempPassInput.value=generateTempPass()});
addPhotoInput?.addEventListener('change',()=>{
 const file=addPhotoInput.files?.[0];
 if(file&&addPhotoPreview){
  const reader=new FileReader();
  reader.onload=e=>{if(e.target?.result)addPhotoPreview.src=e.target.result};
  reader.readAsDataURL(file);
 }
});
addEmployee?.addEventListener('click',()=>{
 if(!addDialog||!addForm)return;
 addForm.reset();
 if(addPhotoPreview)addPhotoPreview.src='assets/images/logo.png';
 if(tempPassInput)tempPassInput.value=generateTempPass();
 const existingCount=$$('#employeesTable tbody tr').length;
 const codeInput=$('#add_employee_code');
 if(codeInput&&!codeInput.value)codeInput.value=`KMC-${String(existingCount+1).padStart(3,'0')}`;
 addDialog.showModal();
});
$$('[data-close-add]').forEach(btn=>btn.addEventListener('click',()=>addDialog?.close()));
if(addForm)addForm.addEventListener('submit',async event=>{
 event.preventDefault();
 const submitBtn=addForm.querySelector('button[type="submit"]');
 if(submitBtn){submitBtn.disabled=true;submitBtn.textContent='Creating & Sending Email…'}
 try{
  const fd=new FormData(addForm);
  fd.set('send_credentials_email',$('#chk_send_email')?.checked?'1':'0');
  fd.set('require_password_change',$('#chk_require_pw_change')?.checked?'1':'0');
  const response=await fetch('api.php?action=create_employee',{
   method:'POST',
   headers:{'X-CSRF-Token':window.HRIS?.csrf||''},
   body:fd
  });
  const result=await response.json();
  if(response.ok&&result.ok){
   addDialog?.close();
   if(createdCredsDialog){
    const nEl=$('#cred_res_name'),cEl=$('#cred_res_code'),eEl=$('#cred_res_email'),pEl=$('#cred_res_pass'),bEl=$('#createdEmailBanner');
    if(nEl)nEl.textContent=result.full_name||'';
    if(cEl)cEl.textContent=result.employee_code||'';
    if(eEl)eEl.textContent=result.email||'';
    if(pEl)pEl.textContent=result.temporary_password||'';
    if(bEl)bEl.textContent='✉️ '+(result.email_message||`Login credentials emailed to ${result.email}`);
    createdCredsDialog.showModal();
   }else{
    toast('Employee created & credentials sent!');
    setTimeout(()=>location.reload(),800);
   }
  }else{
   toast(result.error||'Unable to create employee');
  }
 }catch(err){
  toast('Network error while creating employee');
 }finally{
  if(submitBtn){submitBtn.disabled=false;submitBtn.textContent='Create Employee & Send Credentials'}
 }
});
$('#copyCreatedCredsBtn')?.addEventListener('click',()=>{
 const txt=`KM Castillo HRIS Login Credentials\nEmployee Name: ${$('#cred_res_name')?.textContent||''}\nEmployee ID: ${$('#cred_res_code')?.textContent||''}\nEmail: ${$('#cred_res_email')?.textContent||''}\nTemporary Password: ${$('#cred_res_pass')?.textContent||''}`;
 navigator.clipboard?.writeText(txt);
 toast('Credentials copied to clipboard!');
});
$('#closeCreatedCredsBtn')?.addEventListener('click',()=>{createdCredsDialog?.close();location.reload()});
$('#doneCreatedCredsBtn')?.addEventListener('click',()=>{createdCredsDialog?.close();location.reload()});

async function initializeAnnouncements(){
 // Notification bell now opens the inline Notifications dropdown with Check All (does not jump away from active tab)
 try{
  const response=await fetch('announcement_api.php?action=summary');if(!response.ok)return;const result=await response.json();
  const announcementLink=$('[data-view="view-announcements-feed"]');
  if(announcementLink&&result.unread){let badge=announcementLink.querySelector('.announcement-count');if(!badge){badge=document.createElement('b');badge.className='announcement-count';announcementLink.appendChild(badge)}badge.textContent=result.unread}
  const dot=bell?.querySelector('.topbar-badge-dot');if(dot)dot.style.display=result.unread?'block':'none';
  if(bell)bell.title=result.unread?`${result.unread} announcement${result.unread===1?'':'s'} awaiting confirmation`:'No unconfirmed announcements';
  const style=document.createElement('style');style.textContent='.announcement-count{margin-left:auto;background:#ef4444;color:white;min-width:20px;height:20px;padding:0 5px;border-radius:999px;display:grid;place-items:center;font-size:10px}.topbar-badge-dot{display:none}';document.head.appendChild(style);
 }catch(error){/* Keep the rest of the HRIS available if notification polling fails. */}
}
initializeAnnouncements();

$$('.acknowledge').forEach(button=>button.addEventListener('click',async()=>{
 button.disabled=true;button.textContent='Confirming…';const body=new FormData();body.append('announcement_id',button.dataset.id);
 const response=await fetch('announcement_api.php?action=confirm',{method:'POST',headers:{'X-CSRF-Token':window.HRIS?.csrf||''},body});const result=await response.json();
 if(response.ok){toast('Thank you. Your confirmation was recorded.');setTimeout(()=>location.href='index.php?view=announcements',650)}else{toast(result.error||'Unable to confirm');button.disabled=false;button.textContent='I have read this'}
}));

const announcementForm=$('#announcementForm');announcementForm?.addEventListener('submit',async event=>{
 event.preventDefault();const button=announcementForm.querySelector('button');button.disabled=true;button.textContent='Publishing…';
 const response=await fetch('announcement_api.php?action=create',{method:'POST',headers:{'X-CSRF-Token':window.HRIS?.csrf||''},body:new FormData(announcementForm)});const result=await response.json();
 if(response.ok){toast(`Announcement sent to ${result.recipients} employees.`);setTimeout(()=>location.href='index.php?view=announcements',750)}else{toast(result.error||'Unable to publish');button.disabled=false;button.textContent='Publish to all employees'}
});

if(new URLSearchParams(location.search).get('view')==='announcements')activateView('view-announcements-feed');

const geoButton=$('.geo-attendance-button'),enableLocation=$('#enableLocationButton'),geoTitle=$('#locationStatusTitle'),geoText=$('#locationStatusText'),geoReadout=$('#locationReadout'),geoWarning=$('#geoWarning');
function locationFailure(message){if(geoTitle)geoTitle.textContent='Location not available';if(geoText)geoText.textContent='Attendance was not recorded.';if(geoWarning){geoWarning.textContent=message;geoWarning.classList.add('show')}toast(message)}
async function getClientMunicipality(lat, lng) {
 try {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), 2500);
  const r = await fetch(`https://api.bigdatacloud.net/data/reverse-geocode-client?latitude=${lat}&longitude=${lng}&localityLanguage=en`, { signal: ctrl.signal });
  clearTimeout(timer);
  if (r.ok) {
   const d = await r.json();
   const city = d.city || d.locality || '';
   const prov = d.principalSubdivision || '';
   if (city) return prov && !city.includes(prov) ? `${city}, ${prov}` : city;
  }
 } catch(e) {}
 try {
  const ctrl2 = new AbortController();
  const timer2 = setTimeout(() => ctrl2.abort(), 2500);
  const r2 = await fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${lat}&lon=${lng}`, { signal: ctrl2.signal, headers: { 'Accept': 'application/json' } });
  clearTimeout(timer2);
  if (r2.ok) {
   const d2 = await r2.json();
   const a = d2.address || {};
   const m = a.municipality || a.city || a.town || a.suburb || '';
   const s = a.state || a.region || '';
   if (m) return s && !m.includes(s) ? `${m}, ${s}` : m;
  }
 } catch(e) {}
 return '';
}

function locationSuccess(position){
 const {latitude,longitude,accuracy}=position.coords;
 if(geoTitle)geoTitle.textContent='Location access enabled';
 if(geoText)geoText.textContent='Your location will be verified when you time in or out.';
 if(geoReadout)geoReadout.textContent=`Location ready · accuracy ±${Math.round(accuracy)} m`;
 geoWarning?.classList.remove('show');
 getClientMunicipality(latitude, longitude).then(m => {
  if(m && geoReadout) geoReadout.textContent = `Location: ${m} · accuracy ±${Math.round(accuracy)} m`;
 });
 return position;
}
function requestDeviceLocation(){
 return new Promise((resolve,reject)=>{
  const loopback=['localhost','127.0.0.1','::1'].includes(location.hostname);
  if(!window.isSecureContext&&!loopback){const message='Location requires HTTPS on phones and non-localhost devices. Attendance was not recorded.';locationFailure(message);reject(new Error(message));return}
  if(!navigator.geolocation){const message='This browser does not support location services. Attendance was not recorded.';locationFailure(message);reject(new Error(message));return}
  if(geoTitle)geoTitle.textContent='Requesting precise location…';if(geoText)geoText.textContent='Approve the browser location prompt to continue.';geoWarning?.classList.remove('show');
  navigator.geolocation.getCurrentPosition(position=>resolve(locationSuccess(position)),error=>{let message='Unable to obtain your location. Attendance was not recorded.';if(error.code===error.PERMISSION_DENIED)message='Location permission was denied. Enable location for this site in browser settings; attendance was not recorded.';else if(error.code===error.POSITION_UNAVAILABLE)message='Your device could not determine its location. Enable GPS or precise location and try again.';else if(error.code===error.TIMEOUT)message='Location request timed out. Move to an open area and try again; attendance was not recorded.';locationFailure(message);reject(new Error(message))},{enableHighAccuracy:true,timeout:20000,maximumAge:0});
 });
}
enableLocation?.addEventListener('click',async()=>{enableLocation.disabled=true;try{await requestDeviceLocation();toast('Location access is ready.')}catch(error){}finally{enableLocation.disabled=false}});
geoButton?.addEventListener('click',async()=>{
 const original=geoButton.textContent;geoButton.disabled=true;geoButton.textContent='Getting location…';
 try{
  const position=await requestDeviceLocation();
  const lat=position.coords.latitude;
  const lng=position.coords.longitude;
  let muni='';
  try { muni = await getClientMunicipality(lat, lng); } catch(e) {}
  const body=new FormData();
  body.append('visit_action',geoButton.dataset.action);
  body.append('latitude',lat);
  body.append('longitude',lng);
  body.append('accuracy',position.coords.accuracy);
  body.append('municipality',muni);
  body.append('remarks',$('#visitRemarks')?.value.trim()||'');
  geoButton.textContent='Recording…';
  const response=await fetch('attendance_api.php',{method:'POST',headers:{'X-CSRF-Token':window.HRIS?.csrf||''},body});const result=await response.json();
  if(!response.ok)throw new Error(result.error||'Attendance was not recorded.');toast(result.message);setTimeout(()=>location.href='index.php?view=attendance',700);
 }catch(error){if(error.message&&!/permission|location|GPS|timed out|HTTPS|browser/i.test(error.message))locationFailure(error.message);geoButton.disabled=false;geoButton.textContent=original}
});
if(navigator.permissions?.query)navigator.permissions.query({name:'geolocation'}).then(status=>{if(status.state==='granted'){if(geoTitle)geoTitle.textContent='Location permission is enabled';if(geoText)geoText.textContent='Press Time In or Time Out to capture a fresh precise location.'}else if(status.state==='denied')locationFailure('Location is blocked for this site. Enable it in browser settings before recording attendance.')}).catch(()=>{});
if(new URLSearchParams(location.search).get('view')==='attendance')activateView('view-time-in-out');

// Attendance Sub-Tabs: Client Visit vs Request for OT
$$('.attendance-tab-btn').forEach(btn => {
 btn.addEventListener('click', () => {
  const target = btn.dataset.tabTarget;
  $$('.attendance-tab-btn').forEach(b => b.classList.remove('active'));
  $$('.attendance-tab-pane').forEach(p => p.classList.remove('active'));
  btn.classList.add('active');
  const pane = document.getElementById(target);
  if(pane) pane.classList.add('active');
  
  const titleEl = document.getElementById('attendanceMainTitle');
  const subTitleEl = document.getElementById('attendanceMainSubtitle');
  if (titleEl && subTitleEl) {
   if (target === 'tab-request-ot') {
    titleEl.textContent = 'Request for Overtime (OT)';
    subTitleEl.textContent = 'File and track overtime hours, scheduled timings, and supervisor approvals';
   } else {
    titleEl.textContent = 'Client Visit';
    subTitleEl.textContent = 'Location-verified time-in and time-out for off-site client activities';
   }
  }
 });
});

// Auto-compute OT hours from Scheduled Time (From -> To) & sync Quick Select pills
(function initOtAutoCompute() {
 const startEl = document.getElementById('otStartTime');
 const endEl = document.getElementById('otEndTime');
 const hoursEl = document.getElementById('otHours');
 const noteEl = document.getElementById('otAutoCalcNote');

 function parseTimeMins(val) {
  if (!val || !/^\d{2}:\d{2}/.test(val)) return null;
  const [h, m] = val.split(':').map(Number);
  if (isNaN(h) || isNaN(m)) return null;
  return h * 60 + m;
 }

 function formatMinsToHHMM(totalMins) {
  const m = ((totalMins % 1440) + 1440) % 1440;
  const hh = String(Math.floor(m / 60)).padStart(2, '0');
  const mm = String(m % 60).padStart(2, '0');
  return `${hh}:${mm}`;
 }

 function computeFromScheduledTime() {
  if (!startEl || !endEl || !hoursEl) return;
  const sMins = parseTimeMins(startEl.value);
  const eMins = parseTimeMins(endEl.value);
  if (sMins === null || eMins === null) {
   if (noteEl) noteEl.textContent = '';
   return;
  }
  let diff = eMins - sMins;
  let overnight = false;
  if (diff <= 0) {
   diff += 1440; // overnight OT (e.g. 10:00 PM -> 1:00 AM)
   overnight = true;
  }
  const hrsDec = Math.min(24, Math.round((diff / 60) * 100) / 100);
  const wholeH = Math.floor(diff / 60);
  const remM = diff % 60;
  hoursEl.value = hrsDec.toFixed(2);
  if (noteEl) {
   const hrLabel = `${wholeH} hr${wholeH === 1 ? '' : 's'}${remM > 0 ? ` ${remM} min${remM === 1 ? '' : 's'}` : ''}`;
   noteEl.textContent = `Auto-computed from Scheduled Time: ${hrLabel} (${hrsDec.toFixed(2)} hrs)${overnight ? ' · overnight' : ''}`;
  }
 }

 if (startEl && endEl) {
  ['input', 'change'].forEach(ev => {
   startEl.addEventListener(ev, computeFromScheduledTime);
   endEl.addEventListener(ev, computeFromScheduledTime);
  });
  computeFromScheduledTime();
 }

 if (hoursEl) {
  hoursEl.addEventListener('input', () => {
   if (noteEl) noteEl.textContent = 'Manual overtime hours entered';
  });
 }

 $$('.ot-quick-pill').forEach(pill => {
  pill.addEventListener('click', () => {
   const hrs = parseFloat(pill.dataset.hours || '0');
   if (!hoursEl || !(hrs > 0)) return;
   hoursEl.value = hrs.toFixed(2);
   if (startEl && endEl) {
    const sMins = parseTimeMins(startEl.value);
    if (sMins !== null) {
     endEl.value = formatMinsToHHMM(sMins + Math.round(hrs * 60));
     computeFromScheduledTime();
     return;
    }
   }
   if (noteEl) noteEl.textContent = `Quick selected: ${hrs.toFixed(2)} hrs`;
   hoursEl.focus();
  });
 });
})();

// Auto-switch to Request for OT if requested in URL
(function checkOtUrl(){
 const params = new URLSearchParams(location.search);
 if (params.get('tab') === 'ot' || params.get('view') === 'ot' || params.get('view') === 'request-ot') {
  activateView('view-request-ot');
 }
})();

// OT Request AJAX form submission
const otForm = document.getElementById('otRequestForm');
if (otForm) {
 otForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const btn = document.getElementById('btnSubmitOt');
  const alertBox = document.getElementById('otAlert');
  if (btn) { btn.disabled = true; btn.innerHTML = 'Submitting request…'; }
  if (alertBox) { alertBox.className = 'ot-alert'; alertBox.style.display = 'none'; }
  
  try {
   const fd = new FormData(otForm);
   fd.append('action', 'submit_ot');
   const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || window.KMC_HRIS?.csrf || '';
   
   const res = await fetch('ot_api.php', {
    method: 'POST',
    headers: { 'X-CSRF-Token': csrf },
    body: fd
   });
   const data = await res.json();
   if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to submit overtime request.');
   
   if (alertBox) {
    alertBox.className = 'ot-alert success';
    alertBox.textContent = data.message;
    alertBox.style.display = 'block';
   }
   toast(data.message);
   otForm.reset();
   setTimeout(() => {
    location.href = 'index.php?view=ot';
   }, 800);
  } catch (err) {
   if (alertBox) {
    alertBox.className = 'ot-alert error';
    alertBox.textContent = err.message;
    alertBox.style.display = 'block';
   }
   toast(err.message);
   if (btn) {
    btn.disabled = false;
    btn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:6px;"><path d="M22 2L11 13"></path><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg> Submit OT Request';
   }
  }
 });
}

// HR / Admin Reset Employee Password Dialog
(function initResetPasswordDialog() {
 const dlg = document.getElementById('resetPasswordDialog');
 const form = document.getElementById('resetPasswordForm');
 if (!dlg || !form) return;

 const empIdInp = document.getElementById('reset_pw_emp_id');
 const empNameEl = document.getElementById('reset_pw_emp_name');
 const empCodeEl = document.getElementById('reset_pw_emp_code');
 const empEmailEl = document.getElementById('reset_pw_emp_email');
 const customInp = document.getElementById('reset_pw_custom');
 const formFields = document.getElementById('resetPwFormFields');
 const resultBox = document.getElementById('resetPwResultBox');
 const emailBanner = document.getElementById('resetPwEmailBanner');
 const resEmailEl = document.getElementById('reset_res_email');
 const resPassEl = document.getElementById('reset_res_pass');
 const footerForm = document.getElementById('resetPwFooterForm');
 const footerDone = document.getElementById('resetPwFooterDone');
 const submitBtn = document.getElementById('submitResetPwBtn');

 let lastResetCopy = '';

 function openDialog(btn) {
  empIdInp.value = btn.dataset.id || '';
  empNameEl.textContent = btn.dataset.name || 'Employee';
  empCodeEl.textContent = btn.dataset.code || '';
  empEmailEl.textContent = btn.dataset.email || '';
  if (customInp) customInp.value = '';
  formFields.style.display = 'block';
  resultBox.style.display = 'none';
  footerForm.style.display = 'flex';
  footerDone.style.display = 'none';
  if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Reset Password'; }
  dlg.showModal();
 }

 $$('.reset-emp-pw').forEach(btn => btn.addEventListener('click', () => openDialog(btn)));

 ['closeResetPwBtn', 'cancelResetPwBtn', 'doneResetPwBtn'].forEach(id => {
  const el = document.getElementById(id);
  if (el) el.addEventListener('click', () => dlg.close());
 });

 const copyBtn = document.getElementById('copyResetPwBtn');
 if (copyBtn) {
  copyBtn.addEventListener('click', async () => {
   if (!lastResetCopy) return;
   try {
    await navigator.clipboard.writeText(lastResetCopy);
    toast('Temporary password copied to clipboard!');
   } catch (e) {
    toast('Copy failed — please highlight and copy manually.');
   }
  });
 }

 form.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Resetting…'; }
  try {
   const fd = new FormData(form);
   if (!form.querySelector('[name="require_password_change"]')?.checked) fd.set('require_password_change', '0');
   if (!form.querySelector('[name="send_reset_email"]')?.checked) fd.set('send_reset_email', '0');
   const res = await fetch('api.php?action=reset_employee_password', {
    method: 'POST',
    headers: { 'X-CSRF-Token': window.HRIS?.csrf || '' },
    body: fd
   });
   const data = await res.json();
   if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to reset password.');

   resEmailEl.textContent = data.email || '';
   resPassEl.textContent = data.temporary_password || '';
   emailBanner.textContent = data.email_message || 'Password reset successfully.';
   lastResetCopy = `KM Castillo HRIS Login\nEmail: ${data.email}\nTemporary Password: ${data.temporary_password}`;

   formFields.style.display = 'none';
   resultBox.style.display = 'block';
   footerForm.style.display = 'none';
   footerDone.style.display = 'flex';
   toast('Employee password reset successfully!');
  } catch (err) {
   toast(err.message || 'Unable to reset password.');
   if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Reset Password'; }
  }
 });
})();

/* Owner-Only Delete Employee Modal Logic */
(function initDeleteEmployeeModal() {
 const dlg = document.getElementById('deleteEmployeeDialog');
 const form = document.getElementById('deleteEmployeeForm');
 if (!dlg || !form) return;

 const idEl = document.getElementById('del_emp_id');
 const nameEl = document.getElementById('del_emp_name');
 const codeEl = document.getElementById('del_emp_code');
 const emailEl = document.getElementById('del_emp_email');
 const deptEl = document.getElementById('del_emp_dept');
 const confirmChk = document.getElementById('confirmDeleteEmpChk');
 const submitBtn = document.getElementById('submitDeleteEmpBtn');

 function syncDeleteBtnState() {
  const checked = !!confirmChk?.checked;
  if (submitBtn) {
   submitBtn.disabled = !checked;
   submitBtn.style.opacity = checked ? '1' : '0.55';
   submitBtn.style.cursor = checked ? 'pointer' : 'not-allowed';
  }
 }

 confirmChk?.addEventListener('change', syncDeleteBtnState);

 document.addEventListener('click', (e) => {
  const btn = e.target.closest('.delete-employee');
  if (!btn) return;
  idEl.value = btn.getAttribute('data-id') || '';
  nameEl.textContent = btn.getAttribute('data-name') || 'Employee';
  codeEl.textContent = btn.getAttribute('data-code') || '';
  emailEl.textContent = btn.getAttribute('data-email') || '';
  deptEl.textContent = btn.getAttribute('data-dept') || '';
  if (confirmChk) confirmChk.checked = false;
  if (submitBtn) submitBtn.textContent = 'Permanently Delete';
  syncDeleteBtnState();
  dlg.showModal();
 });

 ['closeDeleteEmpBtn', 'cancelDeleteEmpBtn'].forEach(id => {
  const el = document.getElementById(id);
  if (el) el.addEventListener('click', () => dlg.close());
 });

 form.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!confirmChk?.checked) {
   toast('Please check the confirmation box first.');
   return;
  }
  if (submitBtn) {
   submitBtn.disabled = true;
   submitBtn.textContent = 'Deleting…';
   submitBtn.style.opacity = '0.7';
  }
  try {
   const fd = new FormData(form);
   const res = await fetch('api.php?action=delete_employee', {
    method: 'POST',
    cache: 'no-store',
    headers: { 'X-CSRF-Token': window.HRIS?.csrf || '' },
    body: fd
   });
   const data = await res.json();
   if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to delete employee.');

   // Remove the deleted employee row from the table immediately
   const deletedId = String(data.employee_id || idEl.value || '');
   if (deletedId) {
    document.querySelectorAll(`.delete-employee[data-id="${deletedId}"]`).forEach(b => b.closest('tr')?.remove());
   }

   dlg.close();
   toast(`Deleted ${data.full_name || 'employee'} (${data.employee_code || ''})`);
   setTimeout(() => {
    window.location.replace(`index.php?_t=${Date.now()}#view-hr-dashboard`);
   }, 500);
  } catch (err) {
   toast(err.message || 'Unable to delete employee.');
   if (submitBtn) submitBtn.textContent = 'Permanently Delete';
   syncDeleteBtnState();
  }
 });
})();

/* Background session heartbeat: forces immediate sign-out on all devices if account is deleted */
(function initSessionGuard() {
 async function checkSessionAlive() {
  if (document.hidden) return;
  try {
   const res = await fetch('api.php?action=session_check', {
    method: 'GET',
    cache: 'no-store',
    headers: { 'Accept': 'application/json' }
   });
   if (res.status === 401) {
    window.location.replace('login.php?revoked=1');
    return;
   }
   const data = await res.json().catch(() => null);
   if (data && data.force_logout) {
    window.location.replace('login.php?revoked=1');
   }
  } catch (e) {}
 }
 setInterval(checkSessionAlive, 15000);
 document.addEventListener('visibilitychange', () => {
  if (!document.hidden) checkSessionAlive();
 });
})();
