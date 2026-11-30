(()=>{
 if(window.__IONAD_CAR_INITIALIZED__) return;
 window.__IONAD_CAR_INITIALIZED__=true;
 const YESNO=['carAtHomeOvernight','proposerUseOfOtherVehicles','homeOwner','childrenUnder16','proposerLivedInUkSinceBirth','proposerHasDrivingQualifications','proposerMedicalConditions','proposerPolicyCancelled','proposerUnspentConvictions','proposerHasClaims','proposerHasConvictions','hasAdditionalDrivers'];
 const MAP={
  vehicleRegistration:['vehicleRegistration','registration','vehicleReg','vrm'],
  carPurchaseDate_month:['carPurchaseDate_month'],carPurchaseDate_year:['carPurchaseDate_year'],
  ownership_not_owned:['ownership_not_owned','carNotOwnedYet'],
  car_usage:['car_usage','carUsage','useOfVehicle','vehicleUse'],personalMiles:['personalMiles','annualMileage','mileage'],
  carDayLocation:['carDayLocation','dayParking','daytimeParking'],carNightLocation:['carNightLocation','overnightParking','nightParking'],
  carAtHomeOvernight:['carAtHomeOvernight','parkedAtHomeOvernight','atHomeOvernight'],
  carsAtHousehold:['carsAtHousehold','carsAtHouseholdDropdown','numberOfCarsAtHousehold'],
  proposerUseOfOtherVehicles:['proposerUseOfOtherVehicles','usesOtherVehicles'],proposerWhatOtherVehicles:['proposerWhatOtherVehicles','otherVehicleType'],
  title:['title','salutation'],firstName:['firstName','forename','first_name'],lastName:['lastName','surname','last_name'],
  dob_day:['dob_day'],dob_month:['dob_month'],dob_year:['dob_year'],relationshipStatus:['relationshipStatus','maritalStatus'],
  homeOwner:['homeOwner','ownsHome'],childrenUnder16:['childrenUnder16'],
  proposerLivedInUkSinceBirth:['proposerLivedInUkSinceBirth','livedInUkSinceBirth'],
  proposerLivedInUkFromDate_month:['proposerLivedInUkFromDate_month'],proposerLivedInUkFromDate_year:['proposerLivedInUkFromDate_year'],
  proposerEmploymentStatus:['proposerEmploymentStatus','proposerEmploymentStatusDropdown','employmentStatus'],
  proposerJobTitle:['proposerJobTitle','jobTitle','occupation'],proposerIndustry:['proposerIndustry','industry'],proposerStudentType:['proposerStudentType'],
  proposerLicenceType:['proposerLicenceType','licenceType'],proposerDrivingLicenceLocation:['proposerDrivingLicenceLocation','licenceLocation'],
  proposerLicenceHeldFor:['proposerLicenceHeldFor','licenceHeldFor','yearsLicenceHeld','licenceHeldFor'],
  ncdYears:['ncdYears','ncdYearsDropdown','ncbYears'],
  proposerLicenceIssueDate_day:['proposerLicenceIssueDate_day'],proposerLicenceIssueDate_month:['proposerLicenceIssueDate_month'],proposerLicenceIssueDate_year:['proposerLicenceIssueDate_year'],
  proposerHasDrivingQualifications:['proposerHasDrivingQualifications'],proposerQualificationType:['proposerQualificationType'],
  proposerQualificationDate_month:['proposerQualificationDate_month'],proposerQualificationDate_year:['proposerQualificationDate_year'],
  proposerMedicalConditions:['proposerMedicalConditions'],proposerDVLAAware:['proposerDVLAAware'],proposerPolicyCancelled:['proposerPolicyCancelled'],
  proposerUnspentConvictions:['proposerUnspentConvictions'],proposerHasClaims:['proposerHasClaims'],proposerHasConvictions:['proposerHasConvictions'],
  hasAdditionalDrivers:['hasAdditionalDrivers']
 };
 const OPTIONS={
  car_usage:{'social use only':'05NN','social':'05NN','social and commuting':'02YN','social commuting':'02YN','social, commuting and business':'SBU','business':'SBU'},
  carDayLocation:{'at home':'VKD1','office or factory car park':'VKD2','open public car park':'VKD3','secure public car park':'VKD4','street away from home':'VKD5','vkd1':'VKD1','vkd2':'VKD2','vkd3':'VKD3','vkd4':'VKD4','vkd5':'VKD5'},
  carNightLocation:{'drive':'4','driveway':'4','street outside home':'12','locked garage':'10','unlocked garage':'11','street away from home':'13','locked compound':'7'},
  proposerWhatOtherVehicles:{'own another car or van':'1VE','have use of another car':'UVE','company car including personal use':'COVE','company car (including personal use)':'COVE','company car excluding personal use':'CXVE','company car (excluding personal use)':'CXVE','1ve':'1VE','uve':'UVE','cove':'COVE','cxve':'CXVE'},
  proposerLicenceType:{'full':'F','provisional':'P'},
  proposerDrivingLicenceLocation:{'great britain':'GB','gb':'GB','northern ireland':'NI','ni':'NI'},
  proposerEmploymentStatus:{'employed':'E','unemployed':'U','self-employed':'S','self employed':'S','retired':'R','house person':'H','full/part time education':'F','not employed due to disability/illness':'N'}
 };
 const ADDONS=['personalAccidentCover','courtesyVehicle','breakdownCover'];
 function lookup(obj,key){if(!obj||typeof obj!=='object')return undefined;if(Object.prototype.hasOwnProperty.call(obj,key))return obj[key]; const lower=String(key).toLowerCase();const match=Object.keys(obj).find(k=>k.toLowerCase()===lower);return match?obj[match]:undefined;}
 function read(obj,aliases){for(const key of aliases){let val=lookup(obj,key);if(val!==undefined&&val!==null&&val!=='')return val;}return undefined;}
 function dateParts(raw){if(!raw)return null;const s=String(raw).trim();let m=s.match(/^(\d{4})-(\d{1,2})(?:-(\d{1,2}))?$/);if(m)return {year:m[1],month:m[2].padStart(2,'0'),day:(m[3]||'').padStart(2,'0')};m=s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);if(m)return{day:m[1].padStart(2,'0'),month:m[2].padStart(2,'0'),year:m[3]};m=s.match(/^(\d{1,2})\/(\d{4})$/);if(m)return{month:m[1].padStart(2,'0'),year:m[2]};return null;}
 function normalize(raw){return String(raw).trim().toLowerCase().replace(/\s+/g,' ')}
 function fieldKey(name){if(MAP[name])return name;for(const [key,aliases] of Object.entries(MAP)){if(aliases.includes(name))return key;}return name;}
 function canon(name,raw){const key=fieldKey(name);const k=normalize(raw);if(OPTIONS[key]&&Object.prototype.hasOwnProperty.call(OPTIONS[key],k))return OPTIONS[key][k];if(YESNO.includes(key)||key==='ownership_not_owned'){if(typeof raw==='boolean')return String(raw);if(['yes','y','true','1'].includes(k))return 'true';if(['no','n','false','0'].includes(k))return 'false';}return String(raw);}
 function visible(el){return el.getClientRects().length>0 && getComputedStyle(el).visibility!=='hidden' && !el.disabled;}
 function sendEvents(el){el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));el.dispatchEvent(new Event('blur',{bubbles:true}));}
 function controls(){return [...document.querySelectorAll('input,select,textarea')];}
 function byId(id){return typeof document.getElementById==='function'?document.getElementById(id):null;}
 function labelText(el){if(!el?.id||typeof document.querySelector!=='function')return '';const label=document.querySelector(`label[for="${CSS.escape(el.id)}"]`);return (label?.textContent||'').trim();}
 function answerFor(name,quote){const key=fieldKey(name);if(key==='proposerJobTitle'){const description=read(quote,['occupationDescription','proposerJobTitleDescription']);const stored=read(quote,MAP.proposerJobTitle);if(description && /^\d+$/.test(String(stored||'')))return description;return stored;}if(key==='proposerIndustry'){const description=read(quote,['industryDescription']);const stored=read(quote,MAP.proposerIndustry);if(description && /^\d+$/.test(String(stored||'')))return description;return stored;}return undefined;}
 function writeValue(el,val){let type=(el.type||'').toLowerCase();if(type==='checkbox'){let b=canon(el.name,val)==='true';if(el.checked!==b && typeof el.click==='function')el.click();return el.checked===b;}
  if(type==='radio'){const wanted=canon(el.name||el.id,val);let choices=controls().filter(r=>(r.type||'').toLowerCase()==='radio'&&r.name===el.name&&visible(r));let target=choices.find(r=>normalize(r.value)===normalize(wanted))||choices.find(r=>normalize(labelText(r))===normalize(wanted))||choices.find(r=>el.id===`${el.name}-${wanted}`&&r===el);if(!target)return false;if(!target.checked && typeof target.click==='function')target.click();sendEvents(target);return target.checked===true;}
  if(el.tagName==='SELECT'){const chosen=chooseOption(el,val);if(!chosen)return false;el.value=chosen.value;sendEvents(el);syncAutocomplete(el,chosen);return String(el.value)===String(chosen.value);}
  const proto=el.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;const setter=Object.getOwnPropertyDescriptor(proto,'value')?.set;if(setter)setter.call(el,String(val));else el.value=String(val);sendEvents(el);return true;
 }
 function chooseOption(el,raw){const wanted=canon(el.name||el.id,raw);const options=[...(el.options||[])].filter(o=>o&&o.value!==''&&!o.disabled);const exact=options.find(o=>normalize(o.value)===normalize(wanted))||options.find(o=>normalize(o.textContent||'')===normalize(wanted))||options.find(o=>normalize(o.textContent||'')===normalize(raw));return exact||null;}
 function optionCandidates(el){return [...(el.options||[])].filter(o=>o&&o.value!==''&&!o.disabled).map(o=>(o.textContent||o.value||'').trim()).filter(Boolean).slice(0,12);}
 function syncAutocomplete(select,option){const text=(option.textContent||option.value||'').trim();const root=select.parentElement;const input=root?.querySelector?.('input:not([type="hidden"])')||controls().find(el=>el.tagName!=='SELECT'&&el.id&&select.id&&el.id.includes(select.id)&&/autocomplete/i.test(el.id));if(!input)return;const proto=HTMLInputElement.prototype;const setter=Object.getOwnPropertyDescriptor(proto,'value')?.set;if(setter)setter.call(input,text);else input.value=text;sendEvents(input);}
 function getFieldValue(name,q){
   const answered=answerFor(name,q);if(answered!==undefined)return answered;
   const night=/car-storage|overnight/i.test(location.pathname)|| !!document.querySelector('#carstorage-next-button');
   let addr=night?(q.overnightAddress||q.address||{}):(q.address||{});
   const names={houseNumber:['houseNumber','house','buildingNumber'],line1:['line1','addressLine1'],line2:['line2','addressLine2'],line3:['line3','addressLine3'],line4:['line4','town','city'],postcode:['postcode','postCode','postalCode'],postcodeManual:['postcode','postCode','postalCode']};
   if(names[name]) return read(addr,names[name])??read(q,names[name]);
   const key=fieldKey(name);let aliases=MAP[key]||[name];let v=read(q,aliases);if(v!==undefined)return v;
   const group=/^(carPurchaseDate|dob|proposerLivedInUkFromDate|proposerLicenceIssueDate|proposerQualificationDate)_(day|month|year)$/.exec(key);
   if(group){const d=dateParts(read(q,[group[1],group[1]==='dob'?'dateOfBirth':group[1]]));return d?.[group[2]];}
   return undefined;
 }
 function displayed(el){
  const type=(el.type||'').toLowerCase();
  if(type==='checkbox') return el.checked?'true':'false';
  if(type==='radio'){const chosen=controls().find(r=>(r.type||'').toLowerCase()==='radio'&&r.name===el.name&&r.checked);return chosen?chosen.value:'';}
  if(el.tagName==='SELECT'){const option=el.selectedOptions?.[0];return !option||option.value===''?'':option.value;}
  return String(el.value||'').trim();
 }
 function comparison(el,raw){
  const wanted=canon(el.name||el.id,raw);
  const current=displayed(el);
  if(current==='') return 'empty';
  if(normalize(current)===normalize(wanted)) return 'same';
  if(el.tagName==='SELECT'){const option=el.selectedOptions?.[0];if(option&&(normalize(option.textContent||'')===normalize(String(raw))||normalize(option.value)===normalize(wanted))) return 'same';}
  return 'differs';
 }
 function detectPage(){
  const names=new Set(controls().map(el=>el.name||el.id).filter(Boolean));
  if(names.has('outbounding')||names.has('preferences-do-not-contact')) return 'Contact preferences';
  if([...names].some(name=>ADDONS.includes(name))) return 'Additional products';
  if(names.has('ncdYearsDropdown')||names.has('ncdYears')||names.has('proposerLicenceType')) return 'Licence and no-claims bonus';
  if(names.has('hasAdditionalDrivers')) return 'Additional drivers';
  if(names.has('proposerHasClaims')||names.has('proposerHasConvictions')||names.has('proposerMedicalConditions')||names.has('proposerPolicyCancelled')) return 'Claims and convictions';
  if(names.has('proposerJobTitle')||names.has('proposerEmploymentStatus')||names.has('proposerEmploymentStatusDropdown')) return 'Employment';
  if(names.has('carsAtHousehold')||names.has('carsAtHouseholdDropdown')||names.has('proposerUseOfOtherVehicles')) return 'Other cars';
  if(names.has('carDayLocation')||names.has('carNightLocation')||names.has('carAtHomeOvernight')) return 'Car storage';
  return 'Ionad page';
 }
 function note(result,bucket,line){result[bucket].push(line);}
 function applyChoice(result,name,value,source){
  const radios=controls().filter(el=>(el.type||'').toLowerCase()==='radio'&&(el.name===name||el.id===`${name}-${value}`));
  if(!radios.length) return;
  const target=radios.find(el=>normalize(el.value)===normalize(value)||el.id===`${name}-${value}`);
  if(!target){note(result,'optionNotFound',`${name}: destination option not found (${value})`);return;}
  if(!visible(target)){note(result,'hidden',`${name}: available but currently hidden. Source: ${source}`);return;}
  const chosen=radios.find(el=>el.checked);
  if(chosen&&normalize(chosen.value)===normalize(target.value)){result.matching.push(name);return;}
  if(chosen&&normalize(chosen.value)!==normalize(value)){note(result,'review',`${name}: existing choice kept. Source: ${source}`);return;}
  if(typeof target.click==='function') target.click();
  sendEvents(target);
  if(target.checked||normalize(displayed(target))===normalize(value)) result.filled.push(name);
  else note(result,'review',`${name}: the destination did not keep the selected value`);
 }
 function applyAddons(result){
  for(const name of ADDONS){
   const radios=controls().filter(el=>(el.type||'').toLowerCase()==='radio'&&el.name===name);
   if(!radios.length) continue;
   const later=radios.find(el=>/decide later/i.test(labelText(el)));
   if(!later){note(result,'unsupported',`${name}: I'll decide later is not one of the destination labels`);continue;}
   const chosen=radios.find(el=>el.checked);
   if(chosen&&chosen!==later){note(result,'review',`${name}: existing choice kept`);continue;}
   if(chosen===later){result.matching.push(name);continue;}
   if(!visible(later)){note(result,'hidden',`${name}: available but currently hidden`);continue;}
   if(typeof later.click==='function') later.click();
   sendEvents(later);
   result.filled.push(name);
  }
 }
 function applyContact(result){
  const outbound=controls().filter(el=>(el.type||'').toLowerCase()==='radio'&&el.name==='outbounding');
  if(outbound.length){
   const yes=outbound.find(el=>el.checked&&normalize(el.value)==='true');
   if(yes) note(result,'review','outbounding: existing Yes kept');
   else applyChoice(result,'outbounding','false','Authorised quotation workflow');
  }
  const optOut=byId('preferences-do-not-contact')||controls().find(el=>el.value==='do-not-contact');
  if(!optOut) return;
  const channels=controls().filter(el=>(el.type||'').toLowerCase()==='checkbox'&&/email|phone|text|post/i.test(el.name||el.id)&&el.checked&&el!==optOut);
  if(channels.length){note(result,'review','Marketing preference: an existing contact choice was left unchanged');return;}
  if(optOut.checked){result.matching.push('preferences-do-not-contact');return;}
  if(typeof optOut.click==='function') optOut.click();
  sendEvents(optOut);
  result.filled.push('preferences-do-not-contact');
 }
 function process(quote,replace){
  const result={page:detectPage(),filled:[],matching:[],noAnswer:[],unverified:[],review:[],missing:[],hidden:[],optionNotFound:[],mismatch:[],unsupported:[],conflicts:[]};
  const fields=controls().filter(el=>visible(el)&&!['hidden','submit','button'].includes((el.type||'').toLowerCase()));
  const done=new Set();
  for(const el of fields){const name=el.name||el.id;if(!name||name.startsWith('_')||done.has(name))continue;done.add(name);
    if(/^(next|submit|continue)$/i.test(name)||(el.tagName==='BUTTON')) continue;
    if(/DLN|licenceNumber|drivingLicenceNumber/i.test(name)){note(result,'review',`${name}: manual verification required`);continue;}
    let val=getFieldValue(name,quote);
    if(val===undefined || val===null || val===''){note(result,'noAnswer',`${name}: answer missing in Eòlas`);continue;}
    const state=comparison(el,val);
    if(state==='same'){result.matching.push(name);continue;}
    if(state==='differs' && !replace){result.conflicts.push({name,current:displayed(el),next:String(canon(name,val)).slice(0,40)});continue;}
    const written=canon(name,val);
    try{
      if(el.tagName==='SELECT' && !chooseOption(el,val)){note(result,'optionNotFound',`${name}: destination option not found (${String(written).slice(0,40)}). Candidates: ${optionCandidates(el).join(', ')||'none'}`);continue;}
      if(writeValue(el,val)){result.filled.push(name);el.dataset.ionadCarFilled='true';}
      else note(result,'optionNotFound',`${name}: destination option not found (${String(written).slice(0,40)})`);
    }catch{note(result,'review',`${name}: manual review required`);}
  }
  for(const item of Array.isArray(quote.manual)?quote.manual:[]){
    if(!item||!item.field) continue;
    const line=`${item.field}: ${item.source?item.source+' — ':''}${item.reason||'mapping not verified'}`;
    if(item.status==='unanswered') result.noAnswer.push(line);
    else if(item.status==='mismatch') result.mismatch.push(line);
    else if(item.status==='review') result.review.push(line);
    else if(item.status==='unsupported') result.unsupported.push(line);
    else result.unverified.push(line);
  }
  applyAddons(result);
  applyContact(result);
  for(const name of Object.keys(MAP)){
   const value=getFieldValue(name,quote);
   if(value===undefined||value===null||value==='') continue;
   const present=controls().find(el=>fieldKey(el.name||el.id)===name||(el.name||el.id)===name);
   if(!present){if(!done.has(name)) result.missing.push(name);continue;}
   if(!visible(present)&&!done.has(name)&&!done.has(present.name||present.id)) result.hidden.push(`${name}: available but currently hidden`);
  }
  ['line1','line2','line4','postcode'].forEach(name=>{
    const value=getFieldValue(name,quote);
    if(value!==undefined&&value!==null&&value!==''&&!done.has(name)) result.missing.push(name);
  });
  return result;
 }
 function blankResult(page){return {page,filled:[],matching:[],noAnswer:[],unverified:[],review:[],missing:[],hidden:[],optionNotFound:[],mismatch:[],unsupported:[],conflicts:[]};}
 function processOther(){
  const result=blankResult('Other insurer');
  result.review.push('Other insurer autofill is not available. Choose ERS and open https://etrade.ers.com/.');
  return result;
 }
 function ersSection(label){
  let node=label;
  while(node){
   let prev=node.previousElementSibling;
   while(prev){
    const heading=prev.classList?.contains('nzade-b')?prev:prev.querySelector?.('.nzade-b');
    const text=(heading?.textContent||'').trim();
    if(text) return text;
    prev=prev.previousElementSibling;
   }
   node=node.parentElement;
  }
  return '';
 }
 function ersInput(label){
  const box=label.closest?.('.nzap-b')||label.parentElement;
  return box?.querySelector?.('input,textarea,select')||null;
 }
 function ersValue(input,value){
  const type=(input.type||'').toLowerCase();
  if(type==='date'){const parts=dateParts(value); if(parts?.year&&parts.month&&parts.day) return `${parts.year}-${parts.month}-${parts.day}`;}
  if(type==='number') return String(value).replace(/[^\d]/g,'');
  return String(value);
 }
 function processErs(quote,replace){
  const result=blankResult('ERS');
  const host=location.hostname||'';
  if(host && host!=='etrade.ers.com'){
   result.unsupported.push('Open https://etrade.ers.com/ before filling. This page was not changed.');
   return result;
  }
  const wanted=(Array.isArray(quote?.ers?.fields)?quote.ers.fields:[]).filter(field=>field&&field.label&&field.value!==undefined&&field.value!==null&&field.value!=='');
  const labels=[...document.querySelectorAll('.nzap-f')];
  const used=new Set();
  for(const label of labels){
   const name=(label.textContent||'').trim();
   const section=ersSection(label);
   const input=ersInput(label);
   if(!name||!input) continue;
   const index=wanted.findIndex((field,position)=>!used.has(position)&&normalize(field.label)===normalize(name)&&( !field.section || normalize(field.section)===normalize(section)));
   if(index===-1) continue;
   const match=wanted[index];
   used.add(index);
   if(!visible(input)){result.hidden.push(`${name}: available but currently hidden`); continue;}
   const next=ersValue(input,match.value);
   const current=String(input.value||'').trim();
   if(current && normalize(current)===normalize(next)){result.matching.push(name); continue;}
   if(current && !replace){result.conflicts.push({name,current:current.slice(0,40),next:String(next).slice(0,40)}); continue;}
   const proto=input.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:input.tagName==='SELECT'?HTMLSelectElement.prototype:HTMLInputElement.prototype;
   const setter=Object.getOwnPropertyDescriptor(proto,'value')?.set;
   if(setter) setter.call(input,next); else input.value=next;
   sendEvents(input);
   result.filled.push(name);
  }
  for(const item of Array.isArray(quote.manual)?quote.manual:[]){
   if(!item||!item.field) continue;
   const line=`${item.field}: ${item.source?item.source+' — ':''}${item.reason||'mapping not verified'}`;
   if(item.status==='unanswered') result.noAnswer.push(line);
   else if(item.status==='mismatch') result.mismatch.push(line);
   else if(item.status==='review') result.review.push(line);
   else result.unverified.push(line);
  }
  return result;
 }
 chrome.runtime.onMessage.addListener((message,sender,respond)=>{
  if(message?.type!=='IONAD_CAR_FILL_PAGE')return;
  try{
   const portal=message.portal==='other'?'other':'ers';
   respond(portal==='ers'?processErs(message.quote||{},message.replace===true):processOther());
  }catch(e){respond({error:e.message||String(e)});}
 });
})();
