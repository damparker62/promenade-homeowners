(() => {
  const root = document.querySelector('[data-pb-event]');
  if (!root) return;
  const selected = new Map();
  const seatsInput = document.getElementById('pb-seat-ids');
  const list = document.getElementById('pb-selected-list');
  const guests = document.getElementById('pb-guests');

  function render(){
    seatsInput.value=[...selected.keys()].join(',');
    if(!selected.size){list.innerHTML='<p>No seats selected.</p>'; guests.innerHTML=''; return;}
    list.innerHTML='<ul>'+[...selected.values()].map(x=>`<li>${x}</li>`).join('')+'</ul>';
    guests.innerHTML=[...selected.entries()].map(([id,label],i)=>`<fieldset><legend>${label}</legend><label>Guest name<input required name="guest_name[${id}]" ${i===0?'data-copy-contact="1"':''}></label><label>Dietary requirements<textarea name="dietary[${id}]" rows="2" placeholder="None, gluten free, vegetarian…"></textarea></label><label>Accessibility or seating needs<textarea name="accessibility[${id}]" rows="2"></textarea></label></fieldset>`).join('');
  }
  root.querySelectorAll('.pb-seat:not(.is-booked)').forEach(btn=>btn.addEventListener('click',()=>{
    const id=btn.dataset.seat;
    if(selected.has(id)){selected.delete(id);btn.classList.remove('is-selected');}
    else {selected.set(id,btn.dataset.label);btn.classList.add('is-selected');}
    render();
  }));
  document.getElementById('pb-booking-form')?.addEventListener('submit',e=>{if(!selected.size){e.preventDefault();alert('Please select at least one seat.');}});
  const eventId=root.dataset.pbEvent;
  setInterval(()=>fetch(`${PB_DATA.ajax}?action=pb_seat_status&event=${eventId}&nonce=${PB_DATA.nonce}`).then(r=>r.json()).then(j=>{
    if(!j.success)return; const taken=new Set(j.data.map(String));
    root.querySelectorAll('.pb-seat').forEach(b=>{if(taken.has(b.dataset.seat)&&!b.classList.contains('is-selected')){b.classList.add('is-booked');b.disabled=true;}});
  }).catch(()=>{}),30000);
})();
