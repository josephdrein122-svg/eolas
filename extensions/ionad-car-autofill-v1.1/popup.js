'use strict';
const $ = id => document.getElementById(id);
const EXAMPLE = {
 vehicleRegistration:'', carPurchaseDate:'', ownership_not_owned:null, car_usage:'', personalMiles:null,
 carDayLocation:'', carNightLocation:'', carAtHomeOvernight:null, overnightAddress:{houseNumber:'',line1:'',line2:'',line3:'',line4:'',postcode:''},
 carsAtHousehold:null, proposerUseOfOtherVehicles:null, proposerWhatOtherVehicles:'', title:'', firstName:'', lastName:'', dob:'', relationshipStatus:'',
 address:{houseNumber:'',line1:'',line2:'',line3:'',line4:'',postcode:''}, homeOwner:null, childrenUnder16:null, proposerLivedInUkSinceBirth:null,
 proposerLivedInUkFromDate:'', proposerEmploymentStatus:'', proposerJobTitle:'', proposerIndustry:'', proposerStudentType:'',
 proposerLicenceType:'', proposerDrivingLicenceLocation:'', proposerLicenceHeldFor:'', proposerLicenceIssueDate:'',
 proposerHasDrivingQualifications:null, proposerQualificationType:'', proposerQualificationDate:'', proposerMedicalConditions:null,
 proposerDVLAAware:'', proposerPolicyCancelled:null, proposerUnspentConvictions:null, proposerHasClaims:null, proposerHasConvictions:null
};
const status = (message, error=false) => { $('status').textContent=message; $('status').className='status '+(error?'error':'ok'); };
const hasValue = v => v!==undefined && v!==null && v!=='';
const get = (obj,...names) => {for(const name of names) if(obj && hasValue(obj[name])) return obj[name]; return undefined;};
function normalise(api) {
  if (!api || typeof api!=='object' || Array.isArray(api)) throw Error('The server did not return a quote object.');
  // Both existing flat Ionad JSON and grouped Eòlas response structures are supported.
  const root = api.quote && typeof api.quote==='object' ? api.quote : api;
  const data = root.data && typeof root.data==='object' ? root.data : root;
  const q={...data};
  const v=data.vehicle||{}, p=data.proposer||data.driver||{}, d=data.driving||{}, c=data.cover||{};
  const a=p.address||data.address||{};
  const pairs={
   vehicleRegistration:get(v,'registration','vehicleRegistration','vrm'), carPurchaseDate:get(v,'purchaseDate','carPurchaseDate'),
   ownership_not_owned:get(v,'notOwnedYet','ownership_not_owned'),car_usage:get(v,'usage','car_usage'),
   personalMiles:get(v,'annualMileage','personalMiles'),carDayLocation:get(v,'dayParking','carDayLocation'),
   carNightLocation:get(v,'nightParking','carNightLocation'),carAtHomeOvernight:get(v,'atHomeOvernight','carAtHomeOvernight'),
   carsAtHousehold:get(v,'carsAtHousehold'),proposerUseOfOtherVehicles:get(p,'usesOtherVehicles','proposerUseOfOtherVehicles'),
   proposerWhatOtherVehicles:get(p,'otherVehicleType','proposerWhatOtherVehicles'),title:get(p,'title'),firstName:get(p,'firstName'),
   lastName:get(p,'surname','lastName'),dob:get(p,'dateOfBirth','dob'),relationshipStatus:get(p,'maritalStatus','relationshipStatus'),
   proposerEmploymentStatus:get(p,'employmentStatus'), proposerJobTitle:get(p,'occupationDescription','occupation','jobTitle'),
   occupationDescription:get(p,'occupationDescription'),
   proposerIndustry:get(p,'industryDescription','industry'),industryDescription:get(p,'industryDescription'),
   proposerLicenceType:get(d,'licenceType'),
   proposerLicenceHeldFor:get(d,'yearsLicenceHeld','licenceHeldFor'),
   ncdYears:get(d,'ncdYears','ncbYears'),
   hasAdditionalDrivers:get(p,'hasAdditionalDrivers'),
   carAtHomeOvernight:get(v,'atHomeOvernight','carAtHomeOvernight'),
   proposerHasClaims:Array.isArray(d.claims)?d.claims.length>0:undefined,
   proposerHasConvictions:Array.isArray(d.convictions)?d.convictions.length>0:undefined,
   voluntaryExcess:get(c,'voluntaryExcess')
  };
  for(const [key,val] of Object.entries(pairs)) if(!hasValue(q[key]) && hasValue(val)) q[key]=val;
  if(/^\d+$/.test(String(q.proposerJobTitle||'')) && hasValue(q.occupationDescription)) q.proposerJobTitle=q.occupationDescription;
  if(/^\d+$/.test(String(q.proposerIndustry||'')) && hasValue(q.industryDescription)) q.proposerIndustry=q.industryDescription;
  if(!hasValue(q.carPurchaseDate) && hasValue(v.purchaseMonth) && hasValue(v.purchaseYear)) q.carPurchaseDate=`${v.purchaseMonth}/${v.purchaseYear}`;
  if(!q.address && Object.keys(a).length) q.address=a;
  if(!q.address && hasValue(p.postcode)) q.address={postcode:p.postcode};
  if(!q.overnightAddress && v.overnightAddress) q.overnightAddress=v.overnightAddress;
  return q;
}
function allowedBase(value) {
 let parsed;
 try { parsed=new URL(value); } catch { return false; }
 if(parsed.username||parsed.password||parsed.search||parsed.hash) return false;
 if(parsed.protocol==='https:') return true;
 const local=parsed.hostname==='127.0.0.1'||parsed.hostname==='localhost';
 return parsed.protocol==='http:' && local;
}
const DEFAULT_BASE = globalThis.EOLAS_API_BASE || 'http://127.0.0.1:8100';
function customerName(data){
 const person=data?.proposer||data?.driver||{};
 return [person.firstName, person.surname||person.lastName].filter(Boolean).join(' ');
}
function vehicleName(data){
 const vehicle=data?.vehicle||{};
 return [vehicle.make, vehicle.model].filter(Boolean).join(' ');
}
function apiBase(){
 const override=$('apiUrl')?.value.trim()||'';
 return override||DEFAULT_BASE;
}
function showRetrieved(stored){
 const loaded=Boolean(stored.carQuote);
 if($('retrieved')) $('retrieved').hidden=!loaded;
 if($('fillBtn')) $('fillBtn').disabled=!loaded;
 const fields={
  quoteCustomer: stored.quoteCustomer||'Not recorded',
  quoteReference: stored.quoteReference||'Not recorded',
  quoteProduct: stored.quoteProduct||'Not recorded',
  quoteRegistration: stored.quoteRegistration||'Not recorded',
  quoteVehicle: stored.quoteVehicle||'Not recorded',
  quoteRetrieval: stored.quoteRetrieval||'Retrieved'
 };
 for(const [id,value] of Object.entries(fields)) if($(id)) $(id).textContent=value;
}
async function updateLoaded() {
 if(!globalThis.chrome?.storage?.session) return;
 const stored = await chrome.storage.session.get(['carQuote','quoteReference','quoteProduct','quoteRegistration','quoteVehicle','quoteCustomer','quoteRetrieval']);
 showRetrieved(stored);
}
async function saveQuote(data,reference,source) {
 const q=normalise(data);
 if(!Object.keys(q).length) throw Error('No usable quote answers returned.');
 const sourceData=data.quote||data;
 const stored={
  carQuote:q,
  quoteReference:reference||'',
  quoteSource:source,
  quoteVersion:get(data,'quoteVersion')||get(data.quote,'quoteVersion')||null,
  quoteBroker:get(data,'broker')||get(data.quote,'broker')||'',
  quoteCustomer:customerName(sourceData),
  quoteProduct:get(sourceData,'product')||'',
  quoteRegistration:get(sourceData.vehicle||{},'registration')||q.vehicleRegistration||'',
  quoteVehicle:vehicleName(sourceData),
  quoteRetrieval:'Retrieved'
 };
 if(globalThis.chrome?.storage?.session) await chrome.storage.session.set(stored);
 showRetrieved(stored);
}
function list(title, items){
 if(!items?.length) return '';
 return `${title} (${items.length})\n${items.slice(0,8).map(item=>'• '+item).join('\n')}${items.length>8?'\nAdditional items omitted.':''}\n`;
}
function summarise(result){
 const lines=[
  list('Already matching', result.matching),
  list('No answer from Eòlas', result.noAnswer),
  list('Unverified mapping', result.unverified),
  list('Manual review', result.review),
  result.page?`Page: ${result.page}`:'',
  list('Filled and verified', result.filled),
  list('Available but currently hidden', result.hidden),
  list('Destination option not found', result.optionNotFound),
  list('Semantic mismatch between providers', result.mismatch),
  list('Unsupported destination question', result.unsupported),
  list('Not on this page', result.missing),
  list('Left unchanged', (result.conflicts||[]).map(item=>`${item.name}: page has “${item.current}”, Eòlas has “${item.next}”`))
 ].filter(Boolean).join('\n');
 return lines||'No matching fields on this page.';
}
async function retrieveQuote() {
 const code=$('ionadCode').value.trim(); const url=apiBase();
 if(!code) return status('Paste the quotation code generated in Eòlas.',true);
 if(!allowedBase(url)) return status('The installed Eòlas address is not valid.',true);
 if(!/^[A-Za-z0-9]{30,80}$/.test(code)) return status('That Ionad code is not valid or has expired.',true);
 if(!globalThis.chrome?.permissions||!globalThis.chrome?.storage) return status('Open this page from the installed Ionad extension.',true);
 const endpoint=new URL(url).origin+'/api/integrations/ionad/redeem';
 $('retrieveBtn').disabled=true; $('retrieveBtn').textContent='Retrieving…'; status('Retrieving the quotation…');
 try {
  const allowed=await chrome.permissions.request({origins:[new URL(url).origin+'/*']});
  if(!allowed) throw Error('Browser access to Eòlas was not approved.');
  const response=await fetch(endpoint,{method:'POST',credentials:'omit',headers:{Accept:'application/json','Content-Type':'application/json'},body:JSON.stringify({code}),cache:'no-store',redirect:'error'});
  if(response.status===404) throw Error('That Ionad code is not valid, has expired, or has already been used.');
  if(!response.ok) throw Error('Eòlas returned HTTP '+response.status+'.');
  const contentType=response.headers.get('content-type')||'';
  if(!contentType.includes('application/json')) throw Error('Eòlas did not return JSON.');
  const json=await response.json();
  if(json.success===false) throw Error(json.message||'Eòlas could not retrieve this quotation.');
  const reference=get(json,'quoteReference')||get(json.quote,'quoteReference')||'';
  await saveQuote(json,reference,'Eòlas');
  $('ionadCode').value='';
  status('Quotation retrieved. Review it, then fill the current Ionad page yourself.');
 }catch(e){status(e.message||'The quotation could not be retrieved.',true);} finally {$('retrieveBtn').disabled=false; $('retrieveBtn').textContent='Retrieve quotation';}
}
$('retrieveBtn')?.addEventListener('click', retrieveQuote);
$('toggleCode')?.addEventListener('click', ()=>{
 const input=$('ionadCode');
 const showing=input.type==='text';
 input.type=showing?'password':'text';
 $('toggleCode').textContent=showing?'Show':'Hide';
 $('toggleCode').setAttribute('aria-pressed', showing?'false':'true');
});
$('saveSettings')?.addEventListener('click',async()=>{
 const u=$('apiUrl').value.trim();
 if(u && !allowedBase(u)) return status('A developer override must use HTTPS, or http://127.0.0.1 for local development.',true);
 if(globalThis.chrome?.storage?.local) await chrome.storage.local.set({eolasApiBase:u});
 status(u?'Developer address override saved on this browser.':'The installed Eòlas address will be used.');
});
$('templateBtn')?.addEventListener('click',async()=>{await navigator.clipboard.writeText(JSON.stringify(EXAMPLE,null,2));status('Blank JSON template copied.');});
$('loadBtn')?.addEventListener('click',()=>$('file').click());
$('file')?.addEventListener('change',async()=>{
 try {const f=$('file').files[0];if(!f)return; if(f.size>500000) throw Error('JSON file exceeds 500KB.');const raw=await f.text();$('payload').value=raw;await saveQuote(JSON.parse(raw),'','JSON file');status('JSON file loaded into this browser session.');} catch(e){status(e.message,true);}
});
$('pasteBtn')?.addEventListener('click',async()=>{
 try {const raw=$('payload').value;if(raw.length>500000)throw Error('JSON exceeds 500KB.');await saveQuote(JSON.parse(raw),'','pasted JSON');status('Pasted JSON loaded into this browser session.');}catch(e){status('Invalid JSON: '+e.message,true);}
});
$('clearBtn')?.addEventListener('click',async()=>{
 if(globalThis.chrome?.storage?.session) await chrome.storage.session.remove(['carQuote','quoteReference','quoteSource','quoteVersion','quoteBroker','quoteCustomer','quoteProduct','quoteRegistration','quoteVehicle','quoteRetrieval']);
 $('ionadCode').value=''; if($('payload')) $('payload').value=''; showRetrieved({}); status('Quote data cleared from this browser session.');
});
async function fillPage(replace){
 const btn=$('fillBtn');btn.disabled=true;
 try {
  const {carQuote}=await chrome.storage.session.get('carQuote');if(!carQuote)throw Error('Retrieve a quote or load JSON first.');
  const [tab]=await chrome.tabs.query({active:true,currentWindow:true});
  if(!tab?.id||!/^https?:/.test(tab.url||''))throw Error('Open an approved quotation webpage first.');
  await chrome.scripting.executeScript({target:{tabId:tab.id},files:['content.js']});
  const result=await chrome.tabs.sendMessage(tab.id,{type:'IONAD_CAR_FILL_PAGE',quote:carQuote,replace:replace===true});
  if(result?.error)throw Error(result.error);
  $('summary').textContent=summarise(result);
  $('replaceBtn').hidden=!(result.conflicts||[]).length;
  status('Review every answer before continuing. Nothing is submitted.');
 }catch(e){status(e.message||String(e),true);}finally{btn.disabled=false;}
}
$('fillBtn')?.addEventListener('click',()=>fillPage(false));
$('replaceBtn')?.addEventListener('click',()=>fillPage(true));
(async()=>{
 if($('installedBase')) $('installedBase').textContent=DEFAULT_BASE;
 if(globalThis.chrome?.storage?.local && $('apiUrl')){
  const {eolasApiBase}=await chrome.storage.local.get('eolasApiBase');
  if(eolasApiBase) $('apiUrl').value=eolasApiBase;
 }
 await updateLoaded();
})();
