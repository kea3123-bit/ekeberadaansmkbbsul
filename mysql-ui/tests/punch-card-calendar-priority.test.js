'use strict';
const fs=require('node:fs'),assert=require('node:assert/strict');
const js=fs.readFileSync('mysql-ui/Scripts.html','utf8');
const css=fs.readFileSync('mysql-ui/Styles.html','utf8');
new Function(js);
const start=js.indexOf('  function cardRowsHtml(');
const end=js.indexOf('  function compactCardReason(',start);
assert(start>0&&end>start,'Shared card renderer missing');
const esc=v=>String(v??'').replace(/&/g,'&amp;').replace(/</g,'&lt;')
  .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
const {cardRowsHtml}=new Function('esc','cardStatement',
  js.slice(start,end)+'return {cardRowsHtml};')(esc,r=>r.reason||'');
const data={daysInMonth:31,records:[
 {day:7,status:'KEBERADAAN',reason:'KURSUS 08:00–11:00',chiefVerification:{label:'LULUS',
   entries:[{type:'KEBERADAAN',reviewerName:'A',reviewerJobTitle:'Pengetua'}]}},
 {day:8,status:'HADIR',inTime:'07:40',outTime:'16:10',reason:'',chiefVerification:null},
 {day:9,status:'TIDAK HADIR',reason:'CUTI SAKIT',chiefVerification:null},
 {day:10,status:'SCHOOL_HOLIDAY',reason:'Cuti Penggal',chiefVerification:null},
 {day:11,status:'HADIR',inTime:'08:00',outTime:'16:15',reason:'KEBERADAAN: MESYUARAT'},
 {day:12,status:'HADIR',inTime2:'08:00',outTime2:'12:00'},
 {day:15,status:'PUBLIC_HOLIDAY',reason:'Hari Cuti',chiefVerification:null}
]};
for(const compact of [false,true]){
 const html=cardRowsHtml(data,1,compact);
 const row=n=>html.split(/(?=<tr )/).find(x=>x.includes('class="pc-day">'+n+'</td>'))||'';
 assert(row(7).includes('KEBERADAAN')&&row(7).includes('KURSUS'),'Presence request should override holiday');
 assert(row(7).includes('pc-sign'),'Full request must retain truthful TT Ketua cell');
 assert(row(8).includes('07:40')&&row(8).includes('16:10'),'Real first-session punch times were hidden');
 assert(row(9).includes('TIDAK HADIR')&&row(9).includes('CUTI SAKIT'),'Approved leave should override calendar');
 assert(row(10).includes('CUTI SEKOLAH')&&row(10).includes('Cuti Penggal')&&!row(10).includes('CUTI UMUM'),'School break must be labeled separately');
 assert(row(11).includes('08:00')&&row(11).includes('KEBERADAAN'),'Punch must stay visible alongside request note');
 assert(row(12).includes('08:00')&&row(12).includes('12:00'),'Second-session punches must stay visible');
 assert(row(15).includes('CUTI UMUM')&&row(15).includes('Hari Cuti'),'Public holiday must still render');
}
assert(js.includes('cardRowsHtml(d,state.myCardHalf)')&&js.includes('cardRowsHtml(d,state.adminCardHalf)'),'Own and admin cards must share renderer');
assert(js.includes('rows.innerHTML=cardRowsHtml(data,half,true)'),'Printed cards must use shared renderer');
assert(css.includes('.pc-row-presence td'),'Keberadaan requires distinct, printable color');
console.log('PUNCH_CARD_CALENDAR_PRIORITY_OWN_ADMIN_PRINT_OK');
