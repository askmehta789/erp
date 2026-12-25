<?php
/* "Received" field for the Add Stock / Edit Batch pop-ups. Drop short_fields() into a
   form that already has a quantity input (name qty or qty_in = what the vendor charged
   for) and a rate input (name unit_cost). Choices only appear when fewer pcs arrived. */
function short_fields() { ?>
      <div><label>Received (pcs)</label><input type="number" name="recv" min="0" placeholder="same as ordered"></div>
<?php }
function short_choices() { ?>
      <div class="full sf-box" style="display:none">
        <div class="sf-h"></div>
        <label><input type="radio" name="short_mode" value="loss" checked><span><b>No refund, I bear the cost</b><small>Vendor keeps the full payment. The cost is spread over the pieces that arrived.</small></span></label>
        <label><input type="radio" name="short_mode" value="later"><span><b>Vendor will send them later</b><small>Vendor is billed for all. Add the pieces when they arrive.</small></span></label>
        <label><input type="radio" name="short_mode" value="credit"><span><b>Vendor refunds or adjusts them</b><small>Vendor is billed only for what arrived. Anything extra you paid stays as your credit.</small></span></label>
        <div class="sf-sum"></div>
      </div>
<?php }
function short_assets() { ?>
<style>
.sf-box{border:1px solid var(--border);border-radius:12px;padding:12px;background:var(--surface-2)}
.sf-h{font-size:12.5px;font-weight:800;color:var(--ink);margin-bottom:8px}
.sf-box label{display:flex!important;gap:9px;align-items:flex-start;margin:0 0 6px!important;padding:8px 10px;border:1px solid var(--border);border-radius:10px;background:var(--surface);cursor:pointer}
.sf-box label:has(input:checked){border-color:var(--brand)}
.sf-box input{width:auto!important;margin-top:2px;flex:none}
.sf-box span{display:flex;flex-direction:column;font-size:12.5px;color:var(--ink);text-transform:none;letter-spacing:0}
.sf-box small{font-weight:500;color:var(--muted);font-size:11.5px;line-height:1.35}
.sf-sum{font-size:12px;font-weight:700;color:var(--ink);margin-top:8px;line-height:1.5}
.sf-err{color:var(--red)}
</style>
<script>
function sfRs(n){ return 'Rs. '+(Math.round(n*100)/100).toLocaleString('en-IN'); }
function sfCalc(f){
  var qi=f.querySelector('[name=qty],[name=qty_in]'), ri=f.querySelector('[name=recv]'), box=f.querySelector('.sf-box');
  if(!qi||!ri||!box) return;
  var q=parseInt(qi.value)||0, r=ri.value===''?q:(parseInt(ri.value)||0), rate=parseFloat(f.querySelector('[name=unit_cost]').value)||0;
  ri.setCustomValidity(r>q ? "Received can't be more than ordered ("+q+")." : '');
  var s=q-r; box.style.display = s>0 ? '' : 'none'; if(s<=0) return;
  var loss=f.querySelector('[name=short_mode][value=loss]'); loss.disabled=r<=0;
  if(loss.disabled&&loss.checked) f.querySelector('[name=short_mode][value=later]').checked=true;
  f.querySelector('.sf-h').textContent=s+(s===1?' piece is':' pieces are')+' missing. What did the vendor say?';
  var m=f.querySelector('[name=short_mode]:checked').value, imp=f.getAttribute('data-import')==='1';
  var t='Stock +'+r+' pcs';
  if(imp) t+=' · landed cost is recalculated from the shipment';
  else if(m==='loss') t+=' · vendor bill '+sfRs(q*rate)+' · real cost '+sfRs(q*rate/r)+'/pc';
  else if(m==='later') t+=' now, '+s+' to come · vendor bill '+sfRs(q*rate)+' · cost '+sfRs(rate)+'/pc';
  else t+=' · vendor bill '+sfRs(r*rate)+' instead of '+sfRs(q*rate)+' · cost '+sfRs(rate)+'/pc';
  f.querySelector('.sf-sum').textContent=t;
}
document.querySelectorAll('.sf-box').forEach(function(b){ var f=b.closest('form');
  f.addEventListener('input',function(){sfCalc(f);}); f.addEventListener('change',function(){sfCalc(f);}); });
</script>
<?php }
