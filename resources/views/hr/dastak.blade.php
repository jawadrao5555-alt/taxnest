@extends('hr.layout')
@section('title', 'Dastak attendance')
@section('content')
<style>
    .dk{--ink:#123733;--line:#d7e2df;--muted:#4b655f;color:var(--ink);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
    .dk h1{margin:.45rem 0;letter-spacing:-.035em}.dk h2{margin:0}.dk p{margin:.35rem 0;line-height:1.5}
    .dk .bar,.dk .switches,.dk .tools{display:flex;gap:.7rem;align-items:center;flex-wrap:wrap}
    .dk .bar{justify-content:space-between}.dk .tools{align-items:end}
    .dk button,.dk input,.dk select{min-height:2.7rem;border-radius:.52rem;min-width:0}
    .dk .quiet,.dk select{background:white;color:#195951;border:1px solid #b3cbc6}
    .dk .quiet:hover,.dk select:hover{background:#f1faf7}.dk button:hover{filter:brightness(.95)}
    .dk .kicker{font-size:.72rem;text-transform:uppercase;letter-spacing:.13em;font-weight:750}
    .dk small,.dk .sub{color:var(--muted);line-height:1.5;font-size:.86rem}
    .dk .mast{margin:1.45rem 0}.dk .feed{background:var(--ink);color:#fff;border-radius:1rem;padding:1.1rem 1.25rem}
    .dk .feed small{color:#cae1da}.dk .stamp{display:flex;align-items:center;gap:.5rem;font-weight:650}
    .dk .stamp:before{content:"";width:.63rem;height:.63rem;border-radius:50%;background:#f4bb69}
    .dk .stamp.online:before{background:#69e4b3;box-shadow:0 0 0 4px #bce4d520}
    .dk .metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(9rem,100%),1fr));gap:.65rem;margin:.8rem 0}
    .dk .metric{background:white;border:1px solid var(--line);border-radius:.85rem;padding:.85rem 1rem}
    .dk .metric b{font-size:1.9rem;font-weight:650;display:block;letter-spacing:-.035em}
    .dk .metric.inside,.dk .ok{background:#e0f6ec;color:#116342}.dk .metric.out,.dk .outNow{background:#fff1da;color:#874507}
    .dk .metric.review,.dk .warn{background:#ffebea;color:#902c2a}.dk .neutral{background:#edf2f1;color:#425a56}
    .dk .pill{border-radius:2rem;padding:.25rem .65rem;display:inline-block;font-size:.8rem;font-weight:650;line-height:1.4}
    .dk .panel{padding:0;overflow:hidden;border-radius:.85rem}.dk .pad{padding:1rem 1.1rem}
    .dk .entry{margin:0;border-top:1px solid var(--line)}.dk summary{list-style:none;display:grid;align-items:center;gap:1rem;padding:1.05rem;
        grid-template-columns:minmax(10rem,1.4fr) minmax(7rem,1fr) 1.1fr .9fr 1.3fr 1rem}
    .dk summary::-webkit-details-marker{display:none}.dk summary:focus-visible{outline:3px solid #bb6200;outline-offset:-4px}
    .dk summary:hover,.dk details[open] summary{background:#f5faf8}.dk summary small,.dk summary strong{display:block;margin-top:.13rem}
    .dk summary strong{font-size:.96rem}.dk summary:after{content:'+';font-size:1.4rem}.dk details[open] summary:after{content:'−'}
    .dk .path{display:flex;flex-wrap:wrap;gap:.4rem;padding:0;list-style:none;margin:.6rem 0}
    .dk .path li{font-size:.88rem;padding:.38rem .6rem;border-radius:.4rem}
    .dk .details{background:#f5faf8;padding:0 1.05rem 1.1rem}.dk .details strong{font-size:.9rem}
    .dk .note{padding:.8rem 1rem;border-radius:.6rem;margin:.7rem 0}.dk .tools form{max-width:100%}.dk [hidden]{display:none!important}
    .dk .outing{border-top:1px solid var(--line);display:grid;grid-template-columns:1fr 1fr;align-items:center;gap:1rem}
    .dk .outing>div,.dk .outing form{min-width:0}.dk .outing label{flex:1 1 100%}.dk .outing input{width:100%}
    .dk .outing .reject{background:white;color:#922c2a;border-color:#cdb6b2}
    .dk .outings h2{font-size:1.18rem}.dk .outings .tools{gap:.5rem}
    @media(max-width:58rem){
        .dk .outing{grid-template-columns:1fr}
        .dk summary{grid-template-columns:minmax(0,1fr) minmax(0,1fr) 1rem;gap:.7rem}
        .dk summary:after{grid-area:1 / 3}.dk summary span:nth-child(5){grid-column:1/-1}
        .dk .metrics{grid-template-columns:repeat(3,minmax(0,1fr))}
    }
    @media(max-width:38rem){
        .dk .metrics{grid-template-columns:repeat(2,minmax(0,1fr))}.dk .metric{padding:.75rem}
        .dk .tools,.dk .tools form,.dk .tools input,.dk .tools select,.dk .tools label{width:100%}
        .dk .tools button{flex:1}.dk .panel .tools label{flex:1 1 100%}.dk .pad,.dk summary{padding:.85rem}
        .dk summary{font-size:.9rem;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr) .8rem}
        .dk summary strong{font-size:.9rem}.dk summary small{font-size:.8rem}.dk .details{padding:0 .85rem 1rem}
    }
</style>
<div class="dk" id="dk" data-day="{{ $day }}" data-today="{{ $today }}">
    <div class="bar">
        <a href="{{ route('hr.organizations.show', ['organization' => $organization, 'from' => $day, 'to' => $day]) }}">← HR register</a>
        <span class="sub">{{ $membership->organization->name }} · {{ $site }}</span>
    </div>
    <div class="bar mast">
        <div>
            <div class="kicker">Dastak · {{ $day === $today ? 'Today' : 'History' }}</div>
            <h1>Office attendance</h1>
            <span class="sub">{{ $automatic ? 'Automatic HR attendance' : 'Compare with HR' }} · Pakistan time</span>
            @if ($linkedPay)
                <span class="sub"> · <a href="{{ route('hr.payroll.index', compact('organization')) }}">Payroll drafts</a>
                </span>
            @endif
        </div>
        <div class="tools">
            <form method="GET" action="{{ route('hr.dastak.index', compact('organization')) }}" class="tools">
                <label>Work date <input name="day" type="date" min="{{ $fromDay }}" max="{{ $toDay }}" value="{{ $day }}" required></label>
                <button type="submit">View day</button>
            </form>
            @if ($day < $today)
                <form method="POST" action="{{ route('hr.dastak.export', compact('organization')) }}" class="tools">
                    @csrf
                    <input name="day" type="hidden" value="{{ $day }}">
                    <button class="quiet" type="submit">Download shift file</button>
                </form>
            @endif
        </div>
    </div>
    <div id="dk-error" class="note warn" role="alert" hidden>
        Updates paused. Current positions are unavailable. <a href="{{ route('hr.dastak.index', ['organization' => $organization, 'day' => $day]) }}">Reload dashboard</a>
    </div>
    <div id="dk-status">
        <div class="bar feed">
            <div>
                <div class="stamp {{ $fresh ? 'online' : '' }}">{{ $day === $today ? $sourceState : 'Historical register' }}</div>
                <small>Latest complete sync · {{ $lastSync ?? 'None yet' }} PKT</small>
            </div>
            <small>{{ $day }} · {{ $counts['total'] }} linked staff · Viewed at {{ $asOf }} PKT</small>
        </div>
        @if ($unavailable)
            <p class="note warn">{{ $unavailable }} staff links unavailable. Check employee numbers, employment dates and active status.</p>
        @endif
        @if ($day === $today && !$fresh)
            <p class="note warn">Live positions are unavailable until the office reconnects and finishes syncing. A gap does not count as an exit.</p>
        @endif
        <div class="metrics">
            @foreach (($day === $today
                ? ['inside' => 'Inside', 'out' => 'Outside', 'done' => 'Checked out', 'unknown' => 'Unknown']
                : ['total' => 'Linked staff', 'done' => 'Final OUT', 'unknown' => 'Unconfirmed']) + ['late' => 'Late', 'review' => 'Needs review'] as $metric => $caption)
                <div class="metric {{ $metric }}"><small>{{ $caption }}</small><b>{{ $counts[$metric] }}</b></div>
            @endforeach
        </div>
    </div>
    <div id="dk-outings">
        @if ($acceptRequests)
            @include('hr.dastak-outings')
        @endif
    </div>
    <section class="panel" aria-labelledby="dk-title">
        <div class="bar pad">
            <div>
                <h2 id="dk-title">Staff movements</h2>
                <small id="dk-shown" aria-live="polite">Select a name to see every movement.</small>
            </div>
            <div class="tools" id="dk-tools" hidden>
                <label>Find staff <input type="search" placeholder="Name or staff ID" id="dk-search" autocomplete="off"></label>
                <label>Show
                    <select id="dk-filter">
                        <option value="">All staff</option>
                        @if ($day === $today)
                            <option value="inside">Inside</option>
                            <option value="out">Outside</option>
                        @endif
                        <option value="done">Checked out</option>
                        <option value="unknown">Unknown</option>
                        <option value="late">Late</option>
                        <option value="review">Needs review</option>
                        <option value="match">Matched</option>
                    </select>
                </label>
            </div>
        </div>
        <div id="dk-rows">
            @forelse ($rows as $id => $row)
                @php
                    $position = $row['position'];
                    $flag = in_array($row['state'], ['review', 'different', 'missing'], true);
                    $label = ['match'=>'Matched', 'review'=>'Review', 'different'=>'Difference', 'missing'=>'Missing', 'open'=>'Open'][$row['state']];
                    $place = ['inside'=>'Inside', 'out'=>'Outside', 'unknown'=>'Unknown', 'done'=>'Checked out'][$position];
                    $timeOutside = intdiv($row['away'], 60).' min'.($row['away'] % 60 ? ' '.($row['away'] % 60).' s' : '');
                @endphp
                <details class="entry" data-person="{{ $id }}" data-tags="{{ $position }} {{ $flag ? 'review' : $row['state'] }} {{ $row['late'] ? 'late' : '' }}">
                    <summary>
                        <span class="who"><strong>{{ $row['name'] }}</strong> <small>{{ $row['number'] }}</small></span>
                        <span><b class="pill {{ $position === 'inside' ? 'ok' : ($position === 'out' ? 'outNow' : 'neutral') }}">{{ $place }}</b>
                            <small>{{ $row['classification'] }}</small></span>
                        <span><small>First IN · Final OUT</small><strong>{{ $row['first'] ? substr($row['first'], 0, 5) : '—' }} · {{ $row['last'] ? substr($row['last'], 0, 5) : '—' }}</strong></span>
                        <span><small>{{ $row['trips'] }} {{ $row['trips'] === 1 ? 'outing' : 'outings' }}</small><strong>{{ $timeOutside }}</strong></span>
                        <span><b class="pill {{ $flag ? 'warn' : ($row['state'] === 'match' ? 'ok' : 'neutral') }}">{{ $label }}</b>
                            <small>{{ $row['reason'] }}</small></span>
                    </summary>
                    <div class="details">
                        @if ($automatic)
                            <p><strong>HR attendance</strong> · {{ match ($row['autoState']) {
                                'recorded' => 'Attendance recorded',
                                'pending' => 'Processing',
                                default => $row['autoReason'] ?? 'Waiting for a movement',
                            } }}</p>
                            @if ($row['autoIn'] ?? false)<span class="pill ok">Automatic IN</span>@endif
                            @if ($row['autoOut'] ?? false)<span class="pill ok">Automatic OUT</span>@endif
                        @endif
                        <strong>Movement history</strong>
                        <ol class="path">
                            @forelse ($row['events'] as $event)
                                <li class="{{ $event['direction'] === 'IN' ? 'ok' : 'outNow' }}"><b>{{ $event['direction'] }}</b> {{ $event['clock'] }}</li>
                            @empty
                                <li class="neutral">No active movements</li>
                            @endforelse
                        </ol>
                        <small>HR shift {{ $row['hours'] ?? 'unassigned' }} · Effective IN {{ $row['hrIn'] ?? '—' }} · OUT {{ $row['hrOut'] ?? '—' }}
                            @if ($row['corrected']) · Approved correction applied @endif
                        </small>
                    </div>
                </details>
            @empty
                <p class="pad">No linked employees are available on this date.</p>
            @endforelse
        </div>
        <p class="pad" id="dk-empty" hidden>No staff match that search. Clear the name or change the filter.</p>
    </section>
    <p class="sub">Outing time includes completed trips only. Arrival status uses the effective HR time when available. Review discrepancies in the <a href="{{ route('hr.organizations.show', ['organization' => $organization, 'from' => $day, 'to' => $day]) }}">HR register</a>. Approving a trip does not change a salary.</p>
</div>
<script>
(() => {
    const el = id => document.getElementById('dk-' + id);
    const root = document.getElementById('dk');
    const entries = () => [...el('rows').querySelectorAll('details')];
    const filter = () => {
        const term = el('search').value.trim().toLocaleLowerCase();
        const tag = el('filter').value;
        const all = entries();
        let shown = 0;
        all.forEach(item => {
            item.hidden = !item.querySelector('.who').textContent.toLocaleLowerCase().includes(term)
                || (tag && !item.dataset.tags.split(' ').includes(tag));
            if (!item.hidden) shown++;
        });
        el('shown').textContent = shown + ' of ' + all.length + ' · Select a name for details';
        el('empty').hidden = shown > 0 || !all.length;
    };
    el('search').addEventListener('input', filter);
    el('filter').addEventListener('change', filter);
    el('tools').hidden = false;
    filter();
    if (root.dataset.day !== root.dataset.today) return;

    let busy = false;
    async function update() {
        if (busy || document.hidden) return;
        busy = true;
        const signal = new AbortController();
        const timeout = setTimeout(() => signal.abort(), 15000);
        try {
            const response = await fetch(location.href, {cache:'no-store', redirect:'error', signal:signal.signal});
            if (!response.ok) throw Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const latest = page.getElementById('dk');
            if (!latest || latest.dataset.day !== root.dataset.day || latest.dataset.today !== root.dataset.today) throw Error();
            const open = new Set(entries().filter(item => item.open).map(item => item.dataset.person));
            const active = document.activeElement.closest('details')?.dataset.person;
            const typing = el('outings').contains(document.activeElement);
            const notes = new Map([...el('outings').querySelectorAll('[name="note"]')].map(input => [input.id, input.value]));
            const focused = typing && document.activeElement.id;
            for (const id of ['status', 'rows', 'outings']) el(id).replaceWith(page.getElementById('dk-' + id));
            for (const input of el('outings').querySelectorAll('[name="note"]')) {
                if (notes.has(input.id)) input.value = notes.get(input.id);
            }
            if (focused) document.getElementById(focused)?.focus({preventScroll:true});
            entries().forEach(item => {
                item.open = open.has(item.dataset.person);
                if (active === item.dataset.person) item.querySelector('summary').focus({preventScroll:true});
            });
            filter();
            el('error').hidden = true;
        } catch {
            el('error').hidden = false;
            el('status').hidden = true;
            el('outings').hidden = true;
            el('rows').hidden = true;
            el('empty').hidden = true;
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    }
    setInterval(update, 30000);
    document.addEventListener('visibilitychange', update);
})();
</script>
@endsection
