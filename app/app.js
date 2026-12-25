'use strict';
const byId = id => document.getElementById(id);
const form = byId('preview');
const button = byId('test');
const live = byId('live');
const pendingButton = byId('pending');
const thaiDay = day => new Date(day+'T00:00:00').toLocaleDateString('th-TH',{dateStyle:'long'});
const states = {success:'ยืนยันสำเร็จ',acknowledged:'ตอบรับตาม VN',failed:'ไม่สำเร็จ',unknown:'ยังยืนยันไม่ได้',unsent:'ยังไม่ได้ส่ง'};
const statusBox = byId('status');
const files = [];
const number = n => n.toLocaleString('en-US');
const size = bytes => (bytes / 1024).toFixed(1) + ' KiB';
function clearResult() {
  while (files.length) URL.revokeObjectURL(files.pop());
  byId('rows').replaceChildren();
  byId('sample').textContent = '';
  byId('delivery').hidden = true;
  byId('outcomes').replaceChildren();
  byId('results').hidden = true;
  statusBox.className = '';
  statusBox.textContent = 'เลือกทดสอบในเครื่อง หรือส่งจริงหลังยืนยัน';
}
byId('day').addEventListener('change', clearResult);
byId('onlyPending').addEventListener('change', clearResult);
function filterRows() {
  const state = byId('filter').value;
  const text = byId('search').value.trim();
  for (const tr of byId('outcomes').rows) {
    tr.hidden = (state && tr.className !== state) || !tr.cells[1].textContent.includes(text);
  }
}
byId('filter').addEventListener('change',filterRows);
byId('search').addEventListener('input',filterRows);
function showDelivery(delivery) {
  const {counts,notices,rows} = delivery;
  byId('delivery').hidden = false;
  byId('notices').textContent = [...notices, ...(counts.unknown ? ['ตรวจสอบ VN ที่ยังยืนยันไม่ได้ก่อนส่งซ้ำ'] : [])].join(' • ');
  byId('ackNote').hidden = !counts.acknowledged;
  byId('search').value = '';
  const filter = byId('filter');
  filter.replaceChildren(new Option('ทุกสถานะ ('+rows.length+')',''));
  for (const [key,name] of Object.entries(states)) {
    filter.add(new Option(name+' ('+counts[key]+')',key));
  }
  for (const item of rows) {
    const tr = byId('outcomes').insertRow();
    tr.className = item.state;
    for (const value of [item.batch,item.vn,states[item.state],item.message || '–']) {
      tr.insertCell().textContent = value;
    }
  }
}
function render(result) {
  const date = thaiDay(result.day);
  if (!result.visits) {
    statusBox.textContent = date + (result.total ? ' • กันไว้ทั้งหมด '+result.total+' Visit • ยังไม่ได้ส่ง 0 • ไม่ได้ติดต่อ MOPH' : ' • ไม่พบ Visit ที่ผ่านเงื่อนไข');
    return;
  }
  byId('visits').textContent = number(result.visits);
  byId('events').textContent = number(result.events);
  byId('count').textContent = result.batches.length;
  byId('sent').textContent = number(result.sent);
  byId('stages').replaceChildren();
  for (const [stage,total] of Object.entries(result.stages)) {
    const cell = document.createElement('span');
    cell.textContent = stage + '  ' + number(total);
    byId('stages').append(cell);
  }
  byId('files').hidden = !result.batches[0].json;
  result.batches.forEach((batch,i) => {
    const tr = byId('rows').insertRow();
    for (const value of [i+1, batch.visits, batch.events, size(batch.bytes), size(batch.gzip)]) {
      tr.insertCell().textContent = value;
    }
    if (batch.json) {
      const link = document.createElement('a');
      link.href = URL.createObjectURL(new Blob([batch.json], {type:'application/json'}));
      files.push(link.href);
      link.download = (result.scope==='pending' ? 'opd-pending-' : 'opd-') + result.day + '-' + (i+1) + '.json';
      link.textContent = 'ชุดที่ ' + (i+1);
      tr.insertCell().append(link);
    }
  });
  byId('sample').textContent = JSON.stringify(result.example,null,2);
  byId('results').hidden = false;
  statusBox.className = 'ok';
  if (result.delivery) {
    showDelivery(result.delivery);
    const totals = result.delivery.counts;
    if (result.sent !== result.visits) statusBox.className = 'error';
    statusBox.textContent = date+' • '+Object.entries(states).map(([s,label])=>label+' '+totals[s]).join(' • ');
  } else {
    statusBox.textContent = date + ' • ทั้งหมด '+result.total+' Visit • กันไว้ '+(result.total-result.pending)+' • ยังไม่ได้ส่ง '+result.pending+' • ตรวจ JSON และ gzip ผ่านใน ' + result.seconds + ' วินาที • ไม่ได้ส่งไป MOPH';
  }
}
async function request(mode,body) {
  body.set('mode',mode);
  const response = await fetch('index.php', {method:'POST',body,headers:{'X-HIS-Action':mode}});
  const result = await response.json();
  if (!response.ok) throw new Error(result.error);
  return result;
}
async function run(real, pendingOnly=false, retry='') {
  if (button.disabled || !form.reportValidity()) return;
  clearResult();
  const body = new FormData(form);
  body.set('scope',retry || (pendingOnly ? 'pending' : 'first'));
  if (retry==='one') body.set('vn',byId('retryVn').value.trim());
  const active = retry ? byId(retry) : !real ? button : pendingOnly ? pendingButton : live;
  const label = active.textContent;
  for (const item of form.elements) item.disabled = true;
  active.textContent = real ? 'กำลังเตรียมข้อมูล…' : 'กำลังทดสอบ…';
  let confirmed = false;
  statusBox.textContent = 'กำลังดึงข้อมูลจาก HOSxP และตรวจสอบ JSON…';
  try {
    let result = await request(real ? 'prepare' : 'preview',body);
    if (retry && !result.visits) {
      statusBox.textContent='ไม่พบรายการที่ระบุได้สำหรับโหมดนี้ • ไม่มีการส่งข้อมูล';
      return;
    }
    if (real && result.visits) {
      const message = retry ? label+' • '+thaiDay(result.day)+'\n'+
        (retry==='one'?'VN '+body.get('vn')+'\n':'')+
        result.visits+' Visit • '+result.events+' Timestamp\nอาจเกิดข้อมูลซ้ำที่ MOPH ยืนยันส่งจริงหรือไม่?' :
        'ยืนยันส่งข้อมูลจริงไป MOPH?\n'+thaiDay(result.day)+'\n'+
        'ทั้งหมด '+result.total+' Visit • กันไว้ '+(result.total-result.pending)+' Visit\n'+
        'ส่งเฉพาะที่ยังไม่ได้ส่ง '+result.visits+' Visit • '+result.events+' Timestamp • '+result.batches.length+' ชุด';
      if (!window.confirm(message)) {
        render(result);
        statusBox.textContent = 'ยกเลิกแล้ว ไม่มีการขอ Token หรือส่งข้อมูลไป MOPH';
        return;
      }
      confirmed = true;
      active.textContent = 'กำลังส่งจริง…';
      statusBox.textContent = 'กำลังส่งข้อมูลไป MOPH กรุณาอย่าปิดหน้านี้';
      body.set('confirm',result.confirm);
      result = await request('send',body);
    }
    render(result);
  } catch (err) {
    clearResult();
    statusBox.className = 'error';
    statusBox.textContent = (err instanceof SyntaxError ? 'ตรวจสอบการทำงานของ Apache และ PHP' : err.message)
      + (confirmed ? ' • โปรดตรวจสอบผลที่ปลายทางก่อนส่งซ้ำ' : '');
  } finally {
    for (const item of form.elements) item.disabled = false;
    active.textContent = label;
  }
}
form.addEventListener('submit',e=>{e.preventDefault();run(false,byId('onlyPending').checked);});
live.addEventListener('click',()=>run(true));
pendingButton.addEventListener('click',()=>run(true,true));
for (const scope of ['one','timeout','all']) byId(scope).addEventListener('click',()=>run(true,false,scope));
byId('day').addEventListener('change',()=>{byId('retryVn').value='';});
