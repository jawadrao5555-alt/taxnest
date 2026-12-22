<style>
#rcptSettingsForm{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(0,1fr);gap:16px;align-items:start}
#rcptSettingsForm [hidden]{display:none!important}
.rd-pick,.rd-proof,.rd-more{border:1px solid #d7dce4;border-radius:16px;background:white;color:#172337;padding:16px;min-width:0}
.dark :is(.rd-pick,.rd-proof,.rd-more){background:#111827;border-color:#394456;color:#f1f5f9}
.rd-choices,.rd-actions,.rd-caption{display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:13px}
.rd-caption{justify-content:space-between;padding-bottom:12px}
.rd-choices [role=group]{display:flex;padding:3px;background:#edf0f6;border-radius:10px;color:#3b4758}
.rd-choices button,.rd-actions button{font-weight:600;padding:9px 11px;border-radius:8px}
.rd-choices button[aria-pressed=true],.rd-actions .rd-save{background:#6331b6;color:white}
.rd-choices button:disabled,.rd-actions button:disabled{opacity:.5;cursor:not-allowed}
.rd-actions{margin-top:16px;min-height:46px}
[data-dirty]{min-width:110px}
.rd-actions .rd-save{padding:11px 18px}
.rd-hint,[data-dirty],[data-progress]{font-size:12px;line-height:18px;opacity:.82}
.rd-hint{margin:10px 0 14px;min-height:36px}
.rd-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;min-width:0}
.rd-grid label{position:relative;cursor:pointer}
.rd-grid input{position:absolute;opacity:0;inset:0;width:100%;height:100%;margin:0;cursor:pointer}
.rd-grid span{display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;min-height:92px;text-align:center;font-size:12px;font-weight:600;border:1px solid #c8d0dc;border-radius:10px;padding:8px 3px;line-height:15px}
.rd-grid input:checked+span{border-color:#7040cc;box-shadow:inset 0 0 0 1px #7040cc;background:#f2ecff;color:#542398}
.rd-grid input:checked+span:after{content:'✓';position:absolute;top:4px;right:5px}
.rd-grid input:focus-visible+span,.rd-choices button:focus-visible{outline:3px solid #0c92c7;outline-offset:2px}
.rd-grid svg{height:54px;margin-bottom:5px;color:#263347}
.rd-grid text{font:700 6px sans-serif;fill:currentColor}
.rd-lines{stroke:currentColor;stroke-width:1.7}
.rd-bold_total .rd-sum,.rd-order_first .rd-header,.rd-table_first .rd-header{font-size:9px;font-weight:900}
.rd-bold_items .rd-lines,.rd-large_text .rd-lines{stroke-width:3.7}
.rd-compact .rd-lines,.rd-space_saver .rd-lines{transform:scaleY(.65) translateY(9px)}
.rd-minimal_ink .rd-lines,.rd-simple .rd-lines{stroke-width:.7}
.rd-classic .rd-header{text-decoration:underline}
.rd-clean .rd-header{font-weight:400}
.rd-quantity_first .rd-lines{transform:translateX(68px) scaleX(-1)}
.rd-checklist .rd-lines{stroke-dasharray:2 1 12}
.rd-proof{position:sticky;top:76px;grid-column:2;grid-row:1 / span 2}
[data-paper-view]{display:flex;justify-content:center;background:#e5eaf1;border-radius:10px;padding:12px 0;height:clamp(380px,68vh,720px)}
[data-paper-view] iframe{width:100%;height:100%;border:0;background:white;border-radius:4px}
.rd-more{grid-column:1}
.rd-more summary{cursor:pointer;font-weight:600;font-size:14px}
.rd-more>details,.rd-more>div{margin-top:12px}
.rd-more>details>summary{padding:10px 0;border-top:1px solid #cbd5e1}
@media(max-width:1023px){
#rcptSettingsForm{grid-template-columns:minmax(0,1fr);gap:12px}
.rd-proof{position:static;grid-column:1;grid-row:auto}
.rd-pick,.rd-proof,.rd-more{padding:10px}
.rd-grid{gap:6px}.rd-grid span{font-size:11px;min-height:78px}
.rd-grid svg{height:43px}.rd-hint{margin:8px 0}
.rd-actions{min-height:68px}.rd-choices{gap:5px;font-size:12px}.rd-choices button{padding:10px 7px}
[data-paper-view]{height:470px;margin-inline:-6px}
}
</style>
