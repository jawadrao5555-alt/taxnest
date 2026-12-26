"""Optional Dastak Live 5.1 channels. Run via sync.py with a trusted installation."""
import calendar
import importlib
import sqlite3
import sys
import time
from contextlib import closing, contextmanager
from pathlib import Path


def check(ok):
    if not ok:
        raise ValueError('Dastak source changed. Check the enrolled ledger.')


def modules(directory, names):
    # Never infer executable code from the ledger, a remote packet or a mapping.
    root = directory.resolve(strict=True)
    for name in names:
        file = root / (name + '.py')
        check(file.is_file() and not file.is_symlink())
    sys.path.insert(0, str(root))
    try:
        loaded = [importlib.import_module(name) for name in names]
        for name, module in zip(names, loaded):
            check(Path(module.__file__).resolve() == root / (name + '.py'))
        return loaded
    finally:
        sys.path.pop(0)


@contextmanager
def office(path, write=False):
    # mode=rw cannot create a second office if the original file goes away.
    check(not path.is_symlink())
    uri = path.resolve(strict=True).as_uri() + ('?mode=rw' if write else '?mode=ro')
    with closing(sqlite3.connect(uri, uri=True, timeout=5)) as db:
        db.row_factory = sqlite3.Row
        db.execute('PRAGMA trusted_schema=OFF')
        db.execute('PRAGMA foreign_keys=ON')
        with db:
            db.execute('BEGIN IMMEDIATE' if write else 'BEGIN')
            yield db


def mapped(db, links):
    staff = dict(db.execute('SELECT id,code FROM staff'))
    check(all(staff.get(person) == link['code'] for person, link in links.items()))


def trips(db, permissions, cfg, links, period):
    # Use the app's expiry rules, including voids, a return before an extension
    # decision, and the case of a staff member leaving while still pending.
    statuses = {}
    today = str(permissions.L.now().date())
    # Unanswered exits from earlier shifts are already expired. Only the
    # current month's live trips need to be reconstructed at every poll.
    for trip in permissions.summary(db, period) if period == today[:7] else ():
        if trip['id']:
            statuses['exit', trip['id']] = trip['status']
            for ext in trip['extensions']:
                statuses['extension', ext['id']] = ext['status']
    rows = db.execute("""
        SELECT 'exit' AS kind,id,0 AS parent,person,dt,requested,valid_until,minutes,purpose,
               reason,decision,decided,note FROM exit_requests WHERE dt BETWEEN ? AND ?
        UNION ALL
        SELECT 'extension',x.id,r.id,r.person,r.dt,x.requested,x.valid_until,x.minutes,r.purpose,
               x.reason,x.decision,x.decided,x.note FROM exit_extensions x
               JOIN exit_requests r ON x.request=r.id WHERE r.dt BETWEEN ? AND ?
        ORDER BY 3,2""", (period+'-01', period+'-31') * 2)
    result = {}
    for r in rows:
        person = r['person']
        if person not in links or not cfg['from'] <= r['dt'] <= cfg['until']:
            continue
        key = r['kind'], r['id']
        if r['decision'] is None:
            state = statuses[key] if r['dt'] == today else 'expired'
            check(state in ('pending', 'expired'))
        else:
            # A granted request remains approved even after return or expiry.
            state = 'approved' if r['decision'] else 'rejected'
        result[key] = dict(kind=r['kind'], person=person, employee_id=links[person]['employee_id'],
                           id=r['id'], parent=r['parent'], day=r['dt'], requested=r['requested'],
                           expires=r['valid_until'] or permissions.L.seconds(permissions.L.policy(db, period)['end']),
                           minutes=r['minutes'], purpose=r['purpose'],
                           reason=r['reason'], state=state, decided=r['decided'], note=r['note'])
    return result


def apply(path, permissions, cfg, links, period, key, original, decision):
    # The request may have expired, been reviewed at the office, or changed
    # while HR was responding. The local transaction is the final authority.
    with office(path, write=True) as db:
        mapped(db, links)
        current = trips(db, permissions, cfg, links, period)[key]
        if current == original:
            decide = permissions.decide if key[0] == 'exit' else permissions.decide_extension
            decide(db, key[1], decision['accept'], decision['note'])
            current = trips(db, permissions, cfg, links, period)[key]
        check(current['state'] != 'pending')
        return current


def salaries(db, cfg, links, ledger, app, paycheck, digest):
    today = str(ledger.now().date())
    grouped = {}
    for signoff in db.execute("""SELECT * FROM pay_signoffs WHERE id IN
            (SELECT MAX(id) FROM pay_signoffs GROUP BY person,period) ORDER BY period,person"""):
        person, period = signoff['person'], signoff['period']
        if person not in links or cfg['from'] > period+'-01' or period >= today[:7]:
            continue
        last = calendar.monthrange(*map(int, ledger.month(period).split('-')))[1]
        if period + '-%02d' % last <= cfg['until']:
            grouped.setdefault(period, {})[person] = signoff
    items = {}
    for period, entries in grouped.items():
        # app.attendance wraps ledger.report with unresolved camera, phone,
        # outing and leave reviews. Use exactly the same sign-off as the app.
        report, visits = app.attendance(db, period)
        staff = {e['id']: e for e in report['team']}
        for person, signoff in entries.items():
            emp = staff[person]
            status = paycheck.summary(db, report, emp, visits)
            approved = status['state'] == 'approved'
            revision = 2 * signoff['id'] + int(not approved)
            item = dict(kind='salary', person=person, employee_id=links[person]['employee_id'],
                        period=period, revision=revision, state='withdrawn', basic=0, allowances=0,
                        overtime=0, deductions=0, bonus=0, net=0,
                        fingerprint=digest(['withdrawn', signoff['fingerprint'], revision]))
            if approved:
                check(signoff['approved'] and signoff['net'] == emp['net'])
                extra = emp['extra']
                item.update(state='approved', fingerprint=status['version'], basic=emp['base'],
                            allowances=extra['allowance'], overtime=extra['overtime'], bonus=extra['bonus'],
                            deductions=emp['reduction'] + extra['advance'] + extra['other'], net=emp['net'])
            items['salary', '%d/%s' % (person, period)] = item
    return items


def run(channel, args, db, cfg, digest, send):
    """One complete sweep. Never hold a ledger transaction across the network."""
    links = {b['person']: b for b in cfg['bindings']}
    with db:
        db.execute("""CREATE TABLE IF NOT EXISTS main.exchanged (
            kind TEXT, entry TEXT, revision INTEGER, receipt TEXT, PRIMARY KEY(kind,entry))""")
    delivered = {(row[0], row[1]): (row[2], row[3]) for row in db.execute(
        'SELECT kind,entry,revision,receipt FROM main.exchanged') if (row[0] == 'salary') == (channel == 'payroll')}

    with office(args.ledger) as src:
        mapped(src, links)
        if channel == 'approvals':
            _, permissions = modules(args.dastak_dir, ('ledger', 'permissions'))
            periods = src.execute("""SELECT DISTINCT substr(dt,1,7) FROM exit_requests
                WHERE dt BETWEEN ? AND ? ORDER BY 1 DESC""", (cfg['from'], cfg['until']))
            items = {}
            for period, in periods:
                items.update(trips(src, permissions, cfg, links, period))
        else:
            ledger, app, paycheck = modules(args.dastak_dir, ('ledger', 'app', 'paycheck'))
            items = salaries(src, cfg, links, ledger, app, paycheck, digest)

    # Checkpoint stores hashes and identifiers only. Rollbacks must not
    # silently drop a prior salary or restore a withdrawn sign-off.
    check(delivered.keys() <= {(kind, str(key)) for kind, key in items})
    # Bound history replay so attendance gets regular heartbeats. Resume after
    # the last attempted item even if that employee is blocked by HR. A receipt
    # is still required for every changed item before salary_complete is sent.
    if not hasattr(args, 'last_attempt'):
        args.last_attempt = {}
    order = list(items)
    if channel == 'approvals':
        order.sort(key=lambda key: items[key]['day'], reverse=True)
    last = args.last_attempt.get(channel)
    if last in items:
        position = order.index(last) + 1
        order = order[position:] + order[:position]
    deadline = time.monotonic() + 15
    attempted = 0
    for key in order:
        item = items[key]
        idx = key[0], str(key[1])
        revision = item.get('revision', 0)
        if idx in delivered:
            old, prior = delivered[idx]
            if digest(item) == prior:
                continue
            if channel == 'payroll':
                check(revision > old)
            else:
                # Acknowledged terminal decisions are immutable in Dastak.
                check(item['state'] != 'pending')
        if not args.once and (attempted >= 64 or (attempted and time.monotonic() >= deadline)):
            return
        args.last_attempt[channel] = key
        attempted += 1
        response = send(item)
        if item['state'] == 'pending':
            if response is None:
                continue  # poll again on next heartbeat
            item = apply(args.ledger, permissions, cfg, links, item['day'][:7], key, item, response)
            send(item)  # local commit first, confirmation retried on lost reply
        with db:
            db.execute('INSERT OR REPLACE INTO main.exchanged VALUES(?,?,?,?)',
                       (*idx, revision, digest(item)))
    args.last_attempt.pop(channel, None)
    if channel == 'payroll':
        # A concurrent standalone edit must not refresh the HR approval gate.
        with office(args.ledger) as src:
            mapped(src, links)
            check(items == salaries(src, cfg, links, ledger, app, paycheck, digest))
        send({'kind': 'salary_complete'})
